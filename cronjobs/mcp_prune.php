<?php
/**
 * Cronjob mcp_prune.php (part "mcp")
 *
 * @description Remove self-test and state files the MCP admin module left behind, older than [AdminSettings] PruneAge
 *
 * @copyright Copyright (C) 2026 the expmcp contributors.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

$r = expMcpMaintenance::prune();
if ( !$isQuiet )
{
    $cli->output( 'expmcp state ' . $r['dir'] . ': ' . count( $r['removed'] ) . ' stale file(s) removed, ' . $r['kept'] . ' kept' );
}
