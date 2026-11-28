#!/usr/bin/env php
<?php
/**
 * Run one MCP tool through the real server over stdio, exactly as an AI client would, and print its JSON result.
 *
 * @description Run one MCP tool on a siteaccess through the real stdio server and print the JSON result
 *
 * Usage:
 *   php extension/expmcp/bin/php/call.php --siteaccess=<name> --tool=<tool> [--args='<json>'] [--raw] [--allow-write]
 *   (or php bin/php/console ext:expmcp:call)
 *   --help shows the options.
 *
 * The server is started for the siteaccess given with --siteaccess, which must be on the allowlist. Write tools
 * need --allow-write here AND [Security] AllowWrite=true in expmcp.ini; without both the server does not register
 * them and the call is refused. Exit code 0 when the tool answered without an error, 1 otherwise (refused,
 * timed out, protocol error, or a result carrying an "error" key).
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "Run one MCP tool through the real server over stdio and print its JSON result.\n"
                      . "The server runs for the --siteaccess of this command. Write tools need --allow-write and\n"
                      . "[Security] AllowWrite=true in expmcp.ini; they then act as [Security] WriteUserLogin.\n"
                      . "Example: --tool=exp_ini_resolve --args='{\"file\":\"site.ini\",\"block\":\"SiteSettings\",\"setting\":\"SiteName\"}'",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions( '[tool:][args:][raw][allow-write][timeout:][profile:]', '', array(
    'profile'     => 'Tool profile the server starts with; default: [Tools] Profile when it has the tool, else all',
    'tool'        => 'The tool to run, e.g. exp_system_info (list them with php extension/expmcp/bin/php/tools.php)',
    'args'        => 'Arguments as a JSON object, default {}',
    'raw'         => 'Print the whole JSON-RPC response instead of the tool result',
    'allow-write' => 'Start the server with --allow-write (write tools; needs [Security] AllowWrite=true)',
    'timeout'     => 'Seconds the call may take, default [AdminSettings] ConsoleTimeout',
) );
$script->initialize();

$siteAccess = expMcpAdmin::currentSiteAccess();
$toolName   = (string)$options['tool'];
$tool       = $toolName !== '' ? expMcpToolCatalog::find( $toolName ) : null;

if ( $tool === null )
{
    $cli->error( 'FAIL ' . ( $toolName === '' ? 'no --tool given.' : "there is no tool '{$toolName}'." )
                 . ' Known: ' . implode( ', ', array_keys( expMcpToolCatalog::all() ) ) );
    $script->shutdown( 1 );
}
if ( $tool['write'] && !$options['allow-write'] )
{
    $cli->error( "FAIL {$toolName} is a write tool. Pass --allow-write (and set [Security] AllowWrite=true) to run it." );
    $script->shutdown( 1 );
}
if ( $tool['write'] && !expMcpAdmin::writeGate()['ini'] )
{
    $cli->error( "FAIL {$toolName} is a write tool and [Security] AllowWrite is not true in expmcp.ini, so the server would not register it." );
    $script->shutdown( 1 );
}

// A tool the configuration switches off ([Tools] Disabled[]), or whose
// optional part is missing, is not registered by any profile; the server
// would only answer "not found".
$currentName = $tool['legacy_of'] ?? $toolName;
$decision    = ( new expMcpToolSelection( expMcpAdmin::ini(), $options['profile'] ? (string)$options['profile'] : 'all' ) )->decide( $currentName );
if ( !$decision['active'] && str_starts_with( $decision['reason'], '[Tools] Disabled[]' ) )
{
    $cli->error( "FAIL {$toolName} is switched off by {$decision['reason']} in expmcp.ini, so no server registers it. "
                 . 'Remove that entry (settings/override/expmcp.ini.append.php) to call it.' );
    $script->shutdown( 1 );
}
$missing = !$tool['generated'] && expMcpToolTable::has( $currentName ) ? expMcpToolTable::missingFeature( $currentName ) : null;
if ( $missing !== null )
{
    $cli->error( "FAIL {$toolName} is not registered: it {$missing}." );
    $script->shutdown( 1 );
}

$arguments = array();
if ( $options['args'] !== null && trim( (string)$options['args'] ) !== '' )
{
    $arguments = json_decode( (string)$options['args'], true );
    if ( !is_array( $arguments ) || ( $arguments !== array() && array_is_list( $arguments ) ) )
    {
        $cli->error( 'FAIL --args is not a JSON object.' );
        $script->shutdown( 1 );
    }
}

$timeout = $options['timeout'] ? (int)$options['timeout'] : (int)expMcpAdmin::setting( 'AdminSettings', 'ConsoleTimeout', 30 );
$profile = $options['profile'] ? (string)$options['profile'] : expMcpStdioClient::profileFor( $tool['legacy_of'] ?? $toolName );
$client  = new expMcpStdioClient( $siteAccess, $timeout, (bool)$options['allow-write'], $profile );
$report  = $client->run( array( array( 'name' => $toolName, 'arguments' => $arguments ) ), true );
// The dashboard shows the read-only tool list; a run with --allow-write is not stored.
if ( is_array( $report['tools'] ) && !$options['allow-write'] && $profile === null )
{
    expMcpAdmin::writeState( 'tools-' . $siteAccess, array( 'time' => time(), 'tools' => $report['tools'] ) );
}

if ( !$report['ok'] || !isset( $report['results'][0] ) )
{
    $cli->error( 'FAIL ' . $report['error'] );
    if ( $report['stderr'] !== '' )
    {
        // Already redacted by expMcpStdioClient; once more, as this is the
        // last stop before the terminal.
        $cli->error( expMcpStdioClient::redactStderr( $report['stderr'] ) );
    }
    $script->shutdown( 1 );
}

$result = $report['results'][0];
if ( $options['raw'] )
{
    $cli->output( expMcpAdmin::prettyJson( $result['response'] ) );
}
else
{
    $cli->output( $result['payload'] !== null ? expMcpAdmin::prettyJson( $result['payload'] ) : $result['text'] );
    // Notes after the answer (the deprecation note of an old ez_* name), on
    // their own lines and not glued to the JSON.
    foreach ( $result['notes'] ?? array() as $note )
    {
        $cli->output( '' );
        $cli->output( $note );
    }
}
// A tool reports a domain error (unknown class, bad argument) as a result with
// a top-level "error" key, which the server sends with isError: true.
$failed = $result['is_error'] || ( is_array( $result['payload'] ) && isset( $result['payload']['error'] ) );
fwrite( STDERR, sprintf( "%s %s on %s: %d ms call, %d ms start to stop, %d tools registered%s%s\n",
    $failed ? 'FAIL' : 'PASS', $toolName, $siteAccess, $result['elapsed_ms'], $report['elapsed_ms'],
    is_array( $report['tools'] ) ? count( $report['tools'] ) : 0,
    ( $options['allow-write'] ? ', --allow-write' : '' ) . ( $profile !== null ? ", --profile={$profile}" : '' ),
    $failed && !$result['is_error'] ? ', the tool reported an error' : '' ) );

$script->shutdown( $failed ? 1 : 0 );
