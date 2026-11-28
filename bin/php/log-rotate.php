#!/usr/bin/env php
<?php
/**
 * Rotate the MCP server log when it has reached [LogSettings] RotateSize: expmcp.log becomes expmcp.log.1 and
 * [LogSettings] RotateKeep copies are kept. The cronjob part "mcp" does the same.
 *
 * @description Rotate the MCP server log at [LogSettings] RotateSize (--force rotates now, --dry-run shows)
 *
 * Usage:
 *   php extension/expmcp/bin/php/log-rotate.php --siteaccess=<name> [--force] [--dry-run]
 *   (or php bin/php/console ext:expmcp:log-rotate)
 *   --help shows the options.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "Rotate the MCP server log once it has reached [LogSettings] RotateSize bytes:\n"
                      . "expmcp.log becomes expmcp.log.1, older copies move up, copies beyond RotateKeep are removed,\n"
                      . "and a new empty log writable for every user is created.",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions( '[force][dry-run]', '', array(
    'force'   => 'Rotate now, whatever the size',
    'dry-run' => 'Only say what would be done',
) );
$script->initialize();

$r = expMcpMaintenance::rotateLog( (bool)$options['force'], (bool)$options['dry-run'] );
$cli->output( sprintf( '%s: %s, RotateSize %s, RotateKeep %d', $r['file'], expMcpAdmin::formatBytes( $r['size'] ),
    $r['limit'] ? expMcpAdmin::formatBytes( $r['limit'] ) : 'off', $r['keep'] ) );
foreach ( $r['moved'] as $m )
{
    $cli->output( '  ' . ( $r['dry_run'] ? 'would move ' : 'moved ' ) . $m );
}
foreach ( $r['removed'] as $m )
{
    $cli->output( '  ' . ( $r['dry_run'] ? 'would remove ' : 'removed ' ) . $m );
}
$failed = !$r['rotated'] && $r['reason'] === 'the log could not be renamed';
$cli->output( ( $failed ? 'FAIL ' : 'PASS ' ) . ( $r['rotated'] ? ( $r['dry_run'] ? 'would rotate' : 'rotated' ) : 'not rotated' ) . ': ' . $r['reason'] );

$script->shutdown( $failed ? 1 : 0 );
