#!/usr/bin/env php
<?php
/**
 * Show the state of the MCP server: the admin dashboard (Setup > MCP) as text, or as JSON with --json.
 *
 * @description Show the MCP server status: SDK, siteaccesses, allowlist, write gate, transport, log, last self-test
 *
 * Usage:
 *   php extension/expmcp/bin/php/status.php --siteaccess=<name> [--json]   (or php bin/php/console ext:expmcp:status)
 *   --help shows the options.
 *
 * Exit code 0 when the SDK is installed and the --siteaccess is on [Security] AllowedSiteAccesses, 1 otherwise
 * (the reasons are printed as FAIL lines, and as "problems" with --json).
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "Show the state of the MCP server (the admin dashboard Setup > MCP as text).\n"
                      . "Run it with the --siteaccess the server is used with, so expmcp.ini resolves as it does there.\n"
                      . "Exit code 1 (with FAIL lines) when the SDK is missing or the siteaccess is not on the allowlist.",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions( '[json]', '', array( 'json' => 'Print the report as JSON' ) );
$script->initialize();

$report = expMcpAdmin::statusReport();
// What makes the server unusable for this siteaccess: exit code 1.
$problems = array();
if ( !$report['sdk']['installed'] )
{
    $problems[] = 'the MCP SDK is not installed (composer install in the installation root)';
}
if ( !$report['allowed'] )
{
    $problems[] = 'the allowlist [Security] AllowedSiteAccesses is empty: every siteaccess is refused';
}
elseif ( !in_array( $report['current_siteaccess'], $report['allowed'], true ) )
{
    $problems[] = "siteaccess '" . $report['current_siteaccess'] . "' is not on the allowlist (" . implode( ', ', $report['allowed'] )
                . '); run with --siteaccess=<allowed siteaccess>';
}
$ok = !$problems;
$report['ok']       = $ok;
$report['problems'] = $problems;

if ( $options['json'] )
{
    $cli->output( expMcpAdmin::prettyJson( $report ) );
    $script->shutdown( $ok ? 0 : 1 );
}

$row = static function ( $label, $value ) use ( $cli ) { $cli->output( sprintf( '  %-22s %s', $label, $value ) ); };
$t   = $report['transport'];
$g   = $report['gate'];
$l   = $report['log'];

$cli->output( 'MCP server (' . $t['name'] . ' ' . $t['version'] . '), siteaccess ' . $report['current_siteaccess'] );
$cli->output();
$cli->output( 'Server software' );
$row( 'SDK', $report['sdk']['installed'] ? $report['sdk']['package'] . ' ' . $report['sdk']['server_version'] : 'NOT INSTALLED (composer install in the installation root)' );
$row( 'Autoloader', $report['sdk']['autoload'] ?: '-' );
$row( 'Entry point', $report['server_script'] );
$row( 'PHP binary', $report['php_binary'] ?: 'none found' );
$row( 'Tools', $report['tool_counts']['read'] . ' read-only, ' . $report['tool_counts']['write'] . ' write (gated)' );
$row( 'Generated tools', $report['tool_counts']['generated_read'] . ' read, ' . $report['tool_counts']['generated_write'] . ' write'
      . ( $report['tools']['services_enabled'] ? '' : ' ([Services] Enabled is off; none registered)' ) );
$row( 'Profile', $report['tools']['profile'] . ' (' . $report['tools']['source'] . '), '
      . ( $report['tool_counts']['active_read'] + $report['tool_counts']['active_write'] ) . ' tools'
      . ( $report['tools']['error'] !== '' ? ' -- ' . $report['tools']['error'] : '' ) );
$cli->output();
$cli->output( 'Transport' );
$row( 'Default', $t['default'] );
$row( 'HTTP', !$t['allow_http']
    ? 'off ([TransportSettings] AllowHttp=false)'
    : $t['host'] . ':' . $t['port'] . $t['path'] . ', plain JSON, with sessions'
      . ( $t['http_token'] ? ', bearer token required' : ', NO token' ) );
$row( 'Web endpoint', ( $t['endpoint']['enabled'] ? 'on' : 'off ([HttpEndpoint] Enabled=false)' ) . ', ' . $t['endpoint']['address'] );
$row( 'Endpoint hosts', $t['endpoint']['allowed_hosts'] ? implode( ', ', $t['endpoint']['allowed_hosts'] ) : 'none, every host is refused' );
$cli->output();
$c = $report['compatibility'];
$cli->output( 'Compatibility with ezmcp 0.2.0' );
$row( 'Old tool names ez_*', $c['legacy_tool_names'] ? 'registered as deprecated aliases' : 'not registered' );
$row( 'From ezmcp.ini', $c['legacy_settings'] ? count( $c['legacy_settings'] ) . ' setting(s); rename these files to expmcp.ini.append.php' : 'nothing' );
foreach ( $c['legacy_settings'] as $legacySetting )
{
    $row( '', '[' . $legacySetting['block'] . '] ' . $legacySetting['setting'] . ' from ' . implode( ', ', $legacySetting['files'] ) );
}
$cli->output();
$cli->output( 'Siteaccesses' );
foreach ( $report['activity'] as $sa )
{
    if ( $sa['active'] || $sa['allowed'] )
    {
        $row( $sa['name'], ( $sa['how'] === 'global' ? 'active everywhere' : ( $sa['how'] === 'access' ? 'access extension' : 'extension inactive' ) )
                           . ', ' . ( $sa['allowed'] ? 'allowed' : 'not allowed' ) );
    }
}
$row( 'Allowlist', $report['allowed'] ? implode( ', ', $report['allowed'] ) : 'EMPTY: every siteaccess is refused' );
$cli->output();
$cli->output( 'Write gate (all three must hold)' );
$row( '1 AllowWrite=true', $g['ini'] ? 'met' : 'not met (AllowWrite=' . $g['ini_value'] . ')' );
$row( '2 --allow-write', 'given per process' );
$row( '3 stdio transport', $g['transport'] ? 'met' : 'not met (default ' . $g['transport_name'] . ')' );
$row( 'Audit store', $g['audit_store'] );
$row( 'Write account', $g['write_user'] !== '' ? $g['write_user'] : 'none' );
$cli->output();
$cli->output( 'Log' );
$row( 'File', $l['file'] . ( $l['exists'] ? ', ' . $l['size_text'] : ', not created yet' ) . ( $l['writable'] ? '' : ', NOT writable for this user' ) );
if ( $l['exists'] )
{
    $row( 'Entries', $l['counts']['info'] . ' info, ' . $l['counts']['warning'] . ' warnings, '
        . ( $l['counts']['error'] + $l['counts']['critical'] + $l['counts']['alert'] + $l['counts']['emergency'] ) . ' errors, ' . $l['audit'] . ' AUDIT' );
}
$cli->output();
$s = $report['selftest'];
$cli->output( 'Last self-test' );
if ( $s )
{
    $row( 'Result', ( $s['passed'] ? 'PASSED' : 'FAILED' ) . ', ' . $s['ok'] . ' ok, ' . $s['failed'] . ' failed, ' . (int)( $s['skipped'] ?? 0 ) . ' skipped, ' . round( $s['elapsed_ms'] / 1000, 1 ) . ' s' );
    $row( 'When', date( 'Y-m-d H:i:s', (int)$s['time'] ) . ', siteaccess ' . $s['siteaccess'] . ( isset( $s['source'] ) ? ', ' . $s['source'] : '' ) );
}
else
{
    $row( 'Result', 'none yet (ext:expmcp:selftest)' );
}
$cli->output();
$cli->output( 'Connect an MCP client' );
foreach ( $report['connect'] as $c )
{
    $cli->output( '  ' . $c['name'] . ': ' . $c['command'] );
}
$cli->output();
if ( $ok )
{
    $cli->output( 'PASS the server can run for siteaccess ' . $report['current_siteaccess'] );
}
foreach ( $problems as $problem )
{
    $cli->error( 'FAIL ' . $problem );
}

$script->shutdown( $ok ? 0 : 1 );
