#!/usr/bin/env php
<?php
/**
 * Run the protocol probe (tests/probe_stdio.php) for a siteaccess and keep the result for the admin dashboard.
 *
 * @description Run the MCP self-test (protocol probe) for a siteaccess and record the result for the dashboard
 *
 * Usage:
 *   php extension/expmcp/bin/php/selftest.php --siteaccess=<name> [--summary]   (or php bin/php/console ext:expmcp:selftest)
 *   --help shows the options.
 *
 * Exit code 0 when every check passed, 1 otherwise.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "Run the protocol probe of expmcp (tests/probe_stdio.php) for the --siteaccess of this command:\n"
                      . "it starts the server read-only and checks it against the tool contract tests/acceptance-cases.json\n"
                      . "and the closed write gate. The result is stored where Setup > MCP shows it.",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions( '[summary]', '', array( 'summary' => 'Print only the summary line, not every check' ) );
$script->initialize();

$siteAccess = expMcpAdmin::currentSiteAccess();
$result     = expMcpSelfTest::run( $siteAccess, 'cli' );

if ( $result['error'] !== '' )
{
    $cli->error( 'FAIL ' . $result['error'] );
    $script->shutdown( 1 );
}
if ( !$options['summary'] )
{
    foreach ( $result['lines'] as $line )
    {
        $cli->output( ( in_array( $line['kind'], array( 'ok', 'fail', 'skip' ), true ) ? '  ' : '' ) . $line['text'] );
    }
    $cli->output();
}
$cli->output( sprintf( '%s self-test on %s: %d ok, %d failed, %d skipped, %.1f s%s',
    $result['passed'] ? 'PASS' : 'FAIL', $siteAccess, $result['ok'], $result['failed'], $result['skipped'], $result['elapsed_ms'] / 1000,
    $result['timed_out'] ? ', TIMED OUT' : '' ) );

$script->shutdown( $result['passed'] ? 0 : 1 );
