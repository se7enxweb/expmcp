<?php
/**
 * Cronjob mcp_log_rotate.php (part "mcp")
 *
 * @description Rotate var/log/ezmcp.log once it reaches [LogSettings] RotateSize, keeping RotateKeep copies
 *
 * @copyright Copyright (C) 2026 the ezmcp contributors.
 * @license GNU General Public License v2.0 (or any later version)
 * @package ezmcp
 */

$r = expMcpMaintenance::rotateLog();
if ( !$isQuiet )
{
    $cli->output( 'ezmcp log ' . $r['file'] . ' (' . expMcpAdmin::formatBytes( $r['size'] ) . '): '
                  . ( $r['rotated'] ? 'rotated' : 'not rotated' ) . ', ' . $r['reason'] );
}
