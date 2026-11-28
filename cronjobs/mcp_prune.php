<?php
/**
 * Cronjob mcp_prune.php (part "mcp")
 *
 * @description Remove self-test and state files the MCP admin module left behind, older than [AdminSettings] PruneAge, dataset export runs older than [Dataset] KeepPackagesHours (every siteaccess's var directory), and expired web endpoint sessions in the database of the running siteaccess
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

// Expired web endpoint sessions of every token, in the database of the
// siteaccess this part runs with; skipped while the table is not installed.
$access = eZSiteAccess::current();
$accessName = is_array( $access ) && isset( $access['name'] ) ? (string)$access['name'] : '-';
if ( in_array( 'expmcp_session', expMcpSchema::missingTables(), true ) )
{
    if ( !$isQuiet )
    {
        $cli->output( 'expmcp sessions on ' . $accessName . ': skipped, table expmcp_session not installed' );
    }
}
else
{
    // token id 0: a collector that only runs gc() over all tokens; the ttl is unused there
    $gone = ( new expMcpDatabaseSessionStore( 0, 0 ) )->gc();
    if ( !$isQuiet )
    {
        $cli->output( 'expmcp sessions on ' . $accessName . ': ' . count( $gone ) . ' expired session(s) removed' );
    }
}
