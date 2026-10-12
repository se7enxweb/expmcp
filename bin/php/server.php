#!/usr/bin/env php
<?php
/**
 * expmcp — MCP server entry point.
 *
 * @description Start the MCP server for one siteaccess (stdio for a local AI client, or HTTP); see --help
 *
 *   php extension/expmcp/bin/php/server.php --siteaccess=<name>
 *   php extension/expmcp/bin/php/server.php --siteaccess=<name> --transport=http --port=<n>
 *   ./console ext:expmcp:server --siteaccess=<name>
 *
 * Options:
 *   --siteaccess=<name>     Siteaccess to run under. Required; must be on [Security] AllowedSiteAccesses.
 *   --transport=stdio|http  Defaults to [TransportSettings] DefaultTransport.
 *   --host=<ip>             HTTP only. Loopback only; see README. Default [TransportSettings] Host.
 *   --port=<n>              HTTP only. Default [TransportSettings] Port (8080 when unset).
 *   --path=<path>           HTTP only. MCP endpoint path, default [TransportSettings] Path (/mcp when unset).
 *   --allow-write           Arms write tools. Also requires [Security] AllowWrite=true and the stdio transport.
 *   --profile=<name>        Tool profile to register ([ToolProfile_<name>] of expmcp.ini); default [Tools] Profile.
 *   --help
 *
 * Nothing but JSON-RPC is written to stdout; logging goes to [LogSettings] LogFile.
 * The commands ext:expmcp:status, tools, call and selftest check and drive this server.
 * Both transports serve the same tool set; only the framing differs.
 */

declare( strict_types=1 );

// stdout belongs to the JSON-RPC stream. This has to be set before anything
// else gets a chance to print.
ini_set( 'display_errors', 'stderr' );
ini_set( 'html_errors', '0' );

$rootDir = dirname( __FILE__, 5 );

// Composer first: the SDK and PSR interfaces must be available before any
// expmcp class is declared, since they appear in type hints and parent classes.
$composerAutoload = $rootDir . '/vendor/autoload.php';
if ( !file_exists( $composerAutoload ) )
{
    fwrite( STDERR, "expmcp: vendor/autoload.php missing — run 'composer install'.\n" );
    exit( 2 );
}
require_once $composerAutoload;

// The MCP SDK may be installed into the extension's own vendor directory
// instead of the root one -- but only one of the two is used. Loading both
// would let the root copy win for every class it knows and the extension's
// fill the gaps, a mix of two SDK versions that nothing reports.
if ( !class_exists( \PhpMcp\Server\Server::class )
     && file_exists( $rootDir . '/extension/expmcp/vendor/autoload.php' ) )
{
    require_once $rootDir . '/extension/expmcp/vendor/autoload.php';
}

// The extension's own classes are loaded explicitly rather than through eZ's
// autoloader: the bootstrap class is needed *before* the kernel — and with it
// the autoloader — exists at all.
foreach ( array(
    'classes/expmcplogger.php',
    'classes/expmcpbootstrap.php',
    'classes/expmcpsettings.php',
    'classes/expmcpsecurity.php',
    'classes/expmcpidentity.php',
    'classes/expmcptoolselection.php',
    'classes/expmcpwriteguard.php',
    'classes/expmcpredactor.php',
    'classes/tools/expmcptoolbase.php',
) as $classFile )
{
    require_once $rootDir . '/extension/expmcp/' . $classFile;
}
// The generated service tools (expservices bridge).
require_once $rootDir . '/extension/expmcp/classes/expmcpservicecatalog.php';
// Every tool class; a tool that extends another one comes after it
// (expmcpservicewritetool.php sorts after expmcpservicetool.php).
foreach ( glob( $rootDir . '/extension/expmcp/classes/tools/expmcp*tool.php' ) ?: array() as $classFile )
{
    require_once $classFile;
}
require_once $rootDir . '/extension/expmcp/classes/expmcpserverfactory.php';

$options = getopt( '', array(
    'siteaccess:',
    'transport:',
    'host:',
    'port:',
    'path:',
    'allow-write',
    'profile:',
    'help',
) );

if ( isset( $options['help'] ) )
{
    fwrite( STDERR, expmcp_usage() );
    exit( 0 );
}

$siteAccess = isset( $options['siteaccess'] ) ? (string)$options['siteaccess'] : '';
if ( $siteAccess === '' )
{
    fwrite( STDERR, "error: --siteaccess is required.\n\n" . expmcp_usage() );
    exit( 2 );
}

// A logger has to exist before the kernel boots, because bootstrap output is
// routed into it. Its path is resolved without eZINI, which is not readable yet.
$logger = new expMcpLogger( $rootDir . '/var/log/expmcp.log' );

try
{
    expMcpBootstrap::boot( $rootDir, $siteAccess, $logger );

    // expmcp.ini, with the values of a not yet renamed expmcp.ini applied
    // where expmcp.ini sets nothing itself ([Compatibility] LegacySettings).
    $ini = expMcpSettings::ini();

    // Now that INI is readable, honour the configured log destination and level.
    $logFile = $ini->hasVariable( 'LogSettings', 'LogFile' )
        ? (string)$ini->variable( 'LogSettings', 'LogFile' )
        : 'var/log/expmcp.log';
    $logLevel = $ini->hasVariable( 'LogSettings', 'LogLevel' )
        ? (string)$ini->variable( 'LogSettings', 'LogLevel' )
        : 'info';

    $logger = new expMcpLogger(
        str_starts_with( $logFile, '/' ) ? $logFile : $rootDir . '/' . $logFile,
        $logLevel,
        expMcpRedactor::fromIni( $ini )
    );

    // Names from before the rename still work, but say once per start what
    // is left to rename, so the log is the place an operator finds it.
    foreach ( expMcpSettings::legacyApplied() as $legacySetting )
    {
        $logger->warning( 'Deprecated: setting read from expmcp.ini; rename the file to expmcp.ini.append.php', array(
            'setting' => '[' . $legacySetting['block'] . '] ' . $legacySetting['setting'],
            'files'   => implode( ', ', $legacySetting['files'] ),
        ) );
    }
    $legacyEntry = getenv( 'EXPMCP_LEGACY_ENTRY' );
    if ( is_string( $legacyEntry ) && $legacyEntry !== '' )
    {
        $logger->warning( 'Deprecated: started through the old entry point; register extension/expmcp/bin/php/server.php with the client instead', array(
            'entry' => $legacyEntry,
        ) );
    }

    // The transport has to be known before the security gate is built: write
    // tools are only available on a transport that can authenticate callers.
    $transportName = isset( $options['transport'] )
        ? (string)$options['transport']
        : ( $ini->hasVariable( 'TransportSettings', 'DefaultTransport' )
            ? (string)$ini->variable( 'TransportSettings', 'DefaultTransport' )
            : 'stdio' );

    $wantsWrite = isset( $options['allow-write'] );

    // Fail loudly rather than silently downgrading to read-only: an operator
    // who asked for write access must not be left believing they have it.
    if ( $wantsWrite && $transportName !== 'stdio' )
    {
        throw new RuntimeException(
            "--allow-write cannot be combined with the '{$transportName}' transport. This SDK version "
            . 'authenticates no HTTP caller and validates no Origin header, so any web page open in a '
            . 'browser could reach the endpoint; granting that write access to the CMS is not '
            . 'defensible. Use the stdio transport for write access.'
        );
    }

    $security = new expMcpSecurity( $ini, $wantsWrite, $transportName );
    $security->assertSiteAccessAllowed( $siteAccess );

    $profile = isset( $options['profile'] ) ? (string)$options['profile'] : null;
    $factory = new expMcpServerFactory( $ini, $logger, $security, $siteAccess, $profile );
    $server  = $factory->build();

    $transport = expmcp_make_transport( $transportName, $options, $ini, $logger );

    $logger->info( 'Listening', array(
        'transport'  => $transportName,
        'siteaccess' => $siteAccess,
        'write'      => $security->writeEnabled(),
        'profile'    => $factory->selection()->profile(),
    ) );

    $server->listen( $transport );

    expMcpBootstrap::shutdown( 0 );
    exit( 0 );
}
catch ( Throwable $e )
{
    // Never to stdout: a stdio client is parsing that stream.
    fwrite( STDERR, 'expmcp: ' . $e->getMessage() . "\n" );
    $logger->error( 'Server terminated', array( 'exception' => $e ) );

    if ( expMcpBootstrap::isBooted() )
    {
        expMcpBootstrap::shutdown( 1 );
    }
    exit( 1 );
}

/**
 * Builds the transport.
 *
 * HTTP is refused on anything but loopback. The MCP specification prohibits
 * binding 0.0.0.0, and this SDK version exposes no middleware hook — its
 * request handler is private — so the server cannot authenticate callers by
 * itself. Remote access therefore belongs behind a reverse proxy that
 * terminates TLS and checks credentials. See README.md.
 */
function expmcp_make_transport( string $name, array $options, eZINI $ini, Psr\Log\LoggerInterface $logger )
{
    switch ( $name )
    {
        case 'stdio':
            return new PhpMcp\Server\Transports\StdioServerTransport();

        case 'http':
            $host = isset( $options['host'] )
                ? (string)$options['host']
                : ( $ini->hasVariable( 'TransportSettings', 'Host' )
                    ? (string)$ini->variable( 'TransportSettings', 'Host' )
                    : '127.0.0.1' );

            if ( !in_array( $host, array( '127.0.0.1', '::1', 'localhost' ), true ) )
            {
                throw new RuntimeException(
                    "Refusing to bind {$host}. This SDK version has no middleware hook, so expmcp "
                    . 'cannot authenticate HTTP callers itself; binding a routable interface would '
                    . 'expose unauthenticated access to the CMS. Bind 127.0.0.1 and put a reverse '
                    . 'proxy in front that terminates TLS and checks credentials.'
                );
            }

            $port = isset( $options['port'] )
                ? (int)$options['port']
                : ( $ini->hasVariable( 'TransportSettings', 'Port' )
                    ? (int)$ini->variable( 'TransportSettings', 'Port' )
                    : 8080 );

            $path = isset( $options['path'] )
                ? (string)$options['path']
                : ( $ini->hasVariable( 'TransportSettings', 'Path' )
                    ? (string)$ini->variable( 'TransportSettings', 'Path' )
                    : '/mcp' );

            $jsonResponse = !$ini->hasVariable( 'TransportSettings', 'EnableJsonResponse' )
                || $ini->variable( 'TransportSettings', 'EnableJsonResponse' ) !== 'false';

            $stateless = $ini->hasVariable( 'TransportSettings', 'Stateless' )
                && $ini->variable( 'TransportSettings', 'Stateless' ) === 'true';

            $logger->info( 'HTTP transport', array(
                'host' => $host, 'port' => $port, 'path' => $path,
                'json_response' => $jsonResponse, 'stateless' => $stateless,
            ) );

            return new PhpMcp\Server\Transports\StreamableHttpServerTransport(
                host: $host,
                port: $port,
                mcpPath: $path,
                enableJsonResponse: $jsonResponse,
                stateless: $stateless
            );

        default:
            throw new RuntimeException( "Unknown transport '{$name}'. Use 'stdio' or 'http'." );
    }
}

function expmcp_usage(): string
{
    return <<<TXT
expmcp — MCP server for Exponential

  php extension/expmcp/bin/php/server.php --siteaccess=<name> [options]

  --siteaccess=<name>       Siteaccess to run under (required, must be on
                            [Security] AllowedSiteAccesses in expmcp.ini)
  --transport=stdio|http    Transport, default [TransportSettings] DefaultTransport
  --host=<ip>               HTTP only, loopback addresses only,
                            default [TransportSettings] Host
  --port=<n>                HTTP only, default [TransportSettings] Port (8080 when unset)
  --path=<path>             HTTP only, default [TransportSettings] Path (/mcp when unset)
  --allow-write             Arm write tools (also needs [Security] AllowWrite=true
                            and the stdio transport)
  --profile=<name>          Tool profile ([ToolProfile_<name>] of expmcp.ini),
                            default [Tools] Profile
  --help                    This text

TXT;
}
