<?php
/**
 * Cronjob mcp_log_rotate.php (part "mcp")
 *
 * @description Rotate var/log/expmcp.log once it reaches [LogSettings] RotateSize, keeping RotateKeep copies
 *
 * @copyright Copyright (C) 2026 the expmcp contributors.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

$r = expMcpMaintenance::rotateLog();
if ( !$isQuiet )
{
    $cli->output( 'expmcp log ' . $r['file'] . ' (' . expMcpAdmin::formatBytes( $r['size'] ) . '): '
                  . ( $r['rotated'] ? 'rotated' : 'not rotated' ) . ', ' . $r['reason'] );
}
