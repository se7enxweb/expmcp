<?php
/**
 * Cronjob mcp_prune.php (part "mcp")
 *
 * @description Remove self-test and state files the MCP admin module left behind, older than [AdminSettings] PruneAge, and dataset export runs older than [Dataset] KeepPackagesHours (every siteaccess's var directory)
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

$r = expMcpMaintenance::prune();
if ( !$isQuiet )
{
    $cli->output( 'expmcp state ' . $r['dir'] . ': ' . count( $r['removed'] ) . ' stale file(s) removed, ' . $r['kept'] . ' kept' );
}

// Dataset export runs and packages older than [Dataset] KeepPackagesHours,
// in the var directory of every siteaccess of the installation.
$d = expMcpMaintenance::pruneDatasetExports();
if ( !$isQuiet )
{
    $cli->output( 'expmcp dataset ' . implode( ', ', $d['dirs'] ) . ': ' . count( $d['removed'] ) . ' expired export run(s) removed' );
}
