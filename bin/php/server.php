#!/usr/bin/env php
<?php
/**
 * expmcp — MCP server entry point.
 *
 * @description Start the MCP server for one siteaccess (stdio for a local AI client, or HTTP); see --help
 *
 *   php extension/expmcp/bin/php/server.php --siteaccess=<name>
 *   php extension/expmcp/bin/php/server.php --siteaccess=<name> --transport=http --port=<n>
 *   php bin/php/console ext:expmcp:server --siteaccess=<name>
 *
 * Options:
 *   --siteaccess=<name>     Siteaccess to run under. Required; must be on [Security] AllowedSiteAccesses.
 *   --transport=stdio|http  Defaults to [TransportSettings] DefaultTransport. HTTP needs [TransportSettings] AllowHttp=true.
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
    fwrite( STDERR, "expmcp: vendor/autoload.php missing — run 'composer install' in the installation root.\n" );
    exit( 2 );
}
require_once $composerAutoload;

// The MCP SDK may be installed into the extension's own vendor directory
// instead of the root one -- but only one of the two is used. Loading both
// would let the root copy win for every class it knows and the extension's
// fill the gaps, a mix of two SDK versions that nothing reports.
if ( !class_exists( \Mcp\Server::class )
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
    'classes/expmcptooltable.php',
    'classes/expmcpwriteguard.php',
    'classes/expmcpredactor.php',
    'classes/expmcprichtextconverter.php',
    'classes/expmcpfilesource.php',
    'classes/expmcpcontentwritefiles.php',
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
foreach ( array(
    'classes/expmcppresenter.php',
    'classes/expmcpreferencehandler.php',
    'classes/expmcpservicetoolhandler.php',
    'classes/expmcpsdklogger.php',
    'classes/expmcphttpgate.php',
    'classes/expmcphttptransport.php',
    'classes/expmcpserverfactory.php',
) as $classFile )
{
    require_once $rootDir . '/extension/expmcp/' . $classFile;
}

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
        expMcpRedactor::fromIni( $ini ),
        $ini->hasVariable( 'LogSettings', 'RotateSize' ) ? (int)$ini->variable( 'LogSettings', 'RotateSize' ) : 10485760,
        $ini->hasVariable( 'LogSettings', 'RotateKeep' ) ? (int)$ini->variable( 'LogSettings', 'RotateKeep' ) : 5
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

    // The HTTP transport only on request: the SDK's endpoint authenticates
    // nobody by itself (expMcpHttpGate checks Host, Origin and the token in
    // front of it, but an operator has to want the endpoint at all).
    if ( $transportName === 'http' && !expMcpSettings::flag( $ini, 'TransportSettings', 'AllowHttp', false ) )
    {
        throw new RuntimeException(
            'The HTTP transport is off. Set [TransportSettings] AllowHttp=true in expmcp.ini to start it, and '
            . 'preferably [TransportSettings] HttpToken; it is reachable by every local process and, without '
            . 'the Host/Origin check, by web pages in a browser. The stdio transport needs neither.'
        );
    }

    // Fail loudly rather than silently downgrading to read-only: an operator
    // who asked for write access must not be left believing they have it.
    if ( $wantsWrite && $transportName !== 'stdio' )
    {
        throw new RuntimeException(
            "--allow-write cannot be combined with the '{$transportName}' transport. Over HTTP the server "
            . 'knows no caller identity -- at most a shared token ([TransportSettings] HttpToken) -- and '
            . 'every local process can reach the port; granting that write access to the CMS is not '
            . 'defensible. Use the stdio transport for write access.'
        );
    }

    $security = new expMcpSecurity( $ini, $wantsWrite, $transportName );
    $security->assertSiteAccessAllowed( $siteAccess );

    $profile = isset( $options['profile'] ) ? (string)$options['profile'] : null;
    $factory = new expMcpServerFactory( $ini, $logger, $security, $siteAccess, $profile );
    $server  = $factory->build();

    $transport = expmcp_make_transport( $transportName, $options, $ini, $logger, $server );

    $logger->info( 'Listening', array(
        'transport'  => $transportName,
        'siteaccess' => $siteAccess,
        'write'      => $security->writeEnabled(),
        'profile'    => $factory->selection()->profile(),
    ) );

    if ( $transport instanceof expMcpHttpTransport )
    {
        $transport->listen();
    }
    else
    {
        $server->run( $transport );
    }

    expMcpBootstrap::shutdown( 0 );
    exit( 0 );
}
catch ( Throwable $e )
{
    // Never to stdout: a stdio client is parsing that stream. Redacted
    // like any other message that leaves the server: a boot error can carry
    // a DSN or a token, and the client shows stderr to whoever runs it.
    // Without a readable expmcp.ini personal data is redacted as well.
    $stderrIni = isset( $ini ) && $ini instanceof eZINI ? $ini : null;
    $redactor  = $stderrIni !== null ? expMcpRedactor::fromIni( $stderrIni ) : new expMcpRedactor();
    $personal  = $stderrIni === null || expMcpSettings::flag( $stderrIni, 'Privacy', 'RedactPersonalData', true );
    fwrite( STDERR, 'expmcp: ' . $redactor->redactMessage( $e->getMessage(), $personal ) . "\n" );
    $logger->error( 'Server terminated', array( 'exception' => $e ) );

    if ( expMcpBootstrap::isBooted() )
    {
        expMcpBootstrap::shutdown( 1 );
    }
    exit( 1 );
}

/**
 * Builds the transport: the SDK's StdioTransport, or for HTTP the
 * expMcpHttpTransport listener, which runs the SDK's StreamableHttpTransport
 * per request with expMcpHttpGate as its middleware.
 *
 * HTTP needs [TransportSettings] AllowHttp=true (checked by the caller) and
 * is refused on anything but loopback. The MCP specification prohibits
 * binding 0.0.0.0. expMcpHttpGate refuses requests whose Host header
 * names a host outside [TransportSettings] AllowedHosts[], requests with an
 * Origin header not on [TransportSettings] AllowedOrigins[] (empty by
 * default) and, with HttpToken set, requests without that bearer token. Remote access
 * still belongs behind a reverse proxy that terminates TLS. See README.md.
 */
function expmcp_make_transport( string $name, array $options, eZINI $ini, Psr\Log\LoggerInterface $logger, Mcp\Server $server )
{
    switch ( $name )
    {
        case 'stdio':
            return new Mcp\Server\Transport\StdioTransport( STDIN, STDOUT, new expMcpSdkLogger( $logger ) );

        case 'http':
            $host = isset( $options['host'] )
                ? (string)$options['host']
                : ( $ini->hasVariable( 'TransportSettings', 'Host' )
                    ? (string)$ini->variable( 'TransportSettings', 'Host' )
                    : '127.0.0.1' );

            if ( !in_array( $host, array( '127.0.0.1', '::1', 'localhost' ), true ) )
            {
                throw new RuntimeException(
                    "Refusing to bind {$host}. expmcp checks Host, Origin and the bearer token, but "
                    . 'it speaks plain HTTP; on a routable interface the token would cross the network '
                    . 'in clear text. Bind 127.0.0.1 and put a reverse proxy in front that terminates TLS.'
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

            // Settings of the php-mcp/server transport of expmcp 0.3.x. The
            // SDK answers in JSON (Server-Sent Events only for requests the
            // server sends the client, which no tool does) and keeps a
            // session per initialize; there is nothing left to switch.
            foreach ( array( 'EnableJsonResponse', 'Stateless' ) as $obsolete )
            {
                if ( $ini->hasVariable( 'TransportSettings', $obsolete ) )
                {
                    $logger->notice( "[TransportSettings] {$obsolete} has no effect since expmcp 3.0.0 and can be removed." );
                }
            }

            $allowedHosts = expMcpSettings::listSetting( $ini, 'TransportSettings', 'AllowedHosts' );
            if ( $allowedHosts === array() )
            {
                $allowedHosts = array( 'localhost', '127.0.0.1', '[::1]' );
            }
            $allowedOrigins = expMcpSettings::listSetting( $ini, 'TransportSettings', 'AllowedOrigins' );
            $token = trim( (string)expMcpSettings::value( $ini, 'TransportSettings', 'HttpToken', '' ) );

            $logger->info( 'HTTP transport', array(
                'host' => $host, 'port' => $port, 'path' => $path,
                'allowed_hosts' => implode( ', ', $allowedHosts ), 'allowed_origins' => implode( ', ', $allowedOrigins ),
                'token' => $token !== '',
            ) );
            if ( $token === '' )
            {
                $logger->warning( 'HTTP transport without [TransportSettings] HttpToken: every local process can call the tools' );
                fwrite( STDERR, "expmcp: warning: HTTP transport without [TransportSettings] HttpToken; every local process can call the tools.\n" );
            }

            $requestFactory  = Http\Discovery\Psr17FactoryDiscovery::findServerRequestFactory();
            $responseFactory = Http\Discovery\Psr17FactoryDiscovery::findResponseFactory();
            $streamFactory   = Http\Discovery\Psr17FactoryDiscovery::findStreamFactory();

            $gate = new expMcpHttpGate( $allowedHosts, $token, $allowedOrigins, $path, $responseFactory, $streamFactory, $logger );

            return new expMcpHttpTransport( $server, $gate, $host, $port, $path, $requestFactory, $responseFactory, $streamFactory, $logger );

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
  --transport=stdio|http    Transport, default [TransportSettings] DefaultTransport;
                            http needs [TransportSettings] AllowHttp=true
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
