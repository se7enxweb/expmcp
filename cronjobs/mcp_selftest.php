<?php
/**
 * Cronjob mcp_selftest.php (part "mcp")
 *
 * @description Run the MCP self-test for [AdminSettings] CronSelfTestSiteAccess and record the result for the dashboard
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

$siteAccess = expMcpMaintenance::selfTestSiteAccess();
if ( $siteAccess === '' )
{
    $cli->warning( 'expmcp self-test skipped: no allowed siteaccess ([Security] AllowedSiteAccesses, [AdminSettings] CronSelfTestSiteAccess)' );
    return;
}

$r = expMcpSelfTest::run( $siteAccess, 'cron' );
$line = sprintf( 'expmcp self-test on %s: %s, %d ok, %d failed, %d skipped, %.1f s', $siteAccess, $r['passed'] ? 'passed' : 'FAILED',
                 $r['ok'], $r['failed'], $r['skipped'], $r['elapsed_ms'] / 1000 );
if ( $r['passed'] )
{
    if ( !$isQuiet )
    {
        $cli->output( $line );
    }
}
else
{
    $cli->error( $line . ( $r['error'] !== '' ? ': ' . $r['error'] : '' ) );
    eZDebug::writeError( $line, 'expmcp' );
}
