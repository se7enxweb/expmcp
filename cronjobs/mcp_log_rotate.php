<?php
/**
 * Cronjob mcp_log_rotate.php (part "mcp")
 *
 * @description Rotate var/log/expmcp.log once it reaches [LogSettings] RotateSize, keeping RotateKeep copies
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

$r = expMcpMaintenance::rotateLog();
if ( !$isQuiet )
{
    $cli->output( 'expmcp log ' . $r['file'] . ' (' . expMcpAdmin::formatBytes( $r['size'] ) . '): '
                  . ( $r['rotated'] ? 'rotated' : 'not rotated' ) . ', ' . $r['reason'] );
}
