#!/usr/bin/env php
<?php
/**
 * Remove files the admin module left behind when a request was killed mid-way (self-test output, half-written
 * state), older than [AdminSettings] PruneAge seconds. The cronjob part "mcp" does the same.
 *
 * @description Remove stale self-test and state files of the MCP admin module (--dry-run shows them)
 *
 * Usage:
 *   php extension/expmcp/bin/php/prune.php --siteaccess=<name> [--age=<seconds>] [--dry-run]
 *   (or php bin/php/console ext:expmcp:prune)
 *   --help shows the options.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "Remove stale files from the MCP admin module's state directory (<var dir>/mcp):\n"
                      . "self-test output files and half-written state files older than [AdminSettings] PruneAge.\n"
                      . "The stored results (last self-test, resolved settings, tool lists) are kept.",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions( '[age:][dry-run]', '', array(
    'age'     => 'Minimum age in seconds, default [AdminSettings] PruneAge',
    'dry-run' => 'Only list what would be removed',
) );
$script->initialize();

$r = expMcpMaintenance::prune( $options['age'] !== null ? (int)$options['age'] : null, (bool)$options['dry-run'] );
foreach ( $r['removed'] as $name )
{
    $cli->output( '  ' . ( $r['dry_run'] ? 'would remove ' : 'removed ' ) . $r['dir'] . '/' . $name );
}
$cli->output( sprintf( 'PASS %d file(s) %s, %d kept, in %s (age >= %d s)', count( $r['removed'] ),
    $r['dry_run'] ? 'to remove' : 'removed', $r['kept'], $r['dir'], $r['max_age'] ) );

$script->shutdown( 0 );
