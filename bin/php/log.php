#!/usr/bin/env php
<?php
/**
 * Show the end of the MCP server log (var/log/expmcp.log), filtered by level, AUDIT lines or a search text.
 *
 * @description Show the end of the MCP server log, filtered by --level, --audit, --grep or --regex
 *
 * Usage:
 *   php extension/expmcp/bin/php/log.php --siteaccess=<name> [--lines=50] [--level=warning] [--audit] [--grep=<text>] [--regex=<pattern>] [--json]
 *   (or php bin/php/console ext:expmcp:log)
 *   --help shows the options.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "Show the end of the MCP server log, oldest of the shown entries first.\n"
                      . "Every completed write is an AUDIT line (--audit shows only those).",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions( '[lines:][level:][audit][grep:][regex:][json]', '', array(
    'lines' => 'Number of entries, default 50',
    'level' => 'Lowest level: debug, info, notice, warning, error, critical, alert, emergency (default debug)',
    'audit' => 'Only AUDIT lines (completed writes)',
    'grep'  => 'Only entries containing this text (case-insensitive)',
    'regex' => 'Only entries matching this PCRE pattern, with delimiters, e.g. "/exp_(class|ini)_/i"',
    'json'  => 'Print the entries as JSON',
) );
$script->initialize();

$level = $options['level'] ? strtolower( (string)$options['level'] ) : 'debug';
if ( !in_array( $level, expMcpLogReader::LEVELS, true ) )
{
    $cli->error( 'FAIL unknown --level. Use one of: ' . implode( ', ', expMcpLogReader::LEVELS ) );
    $script->shutdown( 1 );
}
$lines = $options['lines'] ? max( 1, (int)$options['lines'] ) : 50;
$regex = (string)$options['regex'];
if ( $regex !== '' && @preg_match( $regex, '' ) === false )
{
    $cli->error( 'FAIL --regex is not a valid PCRE pattern (give it with delimiters, e.g. "/text/i").' );
    $script->shutdown( 1 );
}

$log = expMcpLogReader::read();
if ( !$log['exists'] )
{
    $cli->output( 'No log yet: ' . $log['file'] );
    $script->shutdown( 0 );
}
$entries = expMcpLogReader::filter( $log['entries'], $level, (bool)$options['audit'], (string)$options['grep'] );
if ( $regex !== '' )
{
    $entries = array_values( array_filter( $entries, static function ( $e ) use ( $regex ) {
        return preg_match( $regex, $e['message'] . ' ' . $e['context'] . ' ' . $e['extra'] ) === 1;
    } ) );
}
$entries = array_reverse( array_slice( $entries, 0, $lines ) );

if ( $options['json'] )
{
    $cli->output( expMcpAdmin::prettyJson( $entries ) );
    $script->shutdown( 0 );
}
foreach ( $entries as $e )
{
    $cli->output( sprintf( '[%s] %-9s %s%s', $e['time'], strtoupper( $e['level'] ), $e['message'], $e['context'] !== '' ? ' ' . $e['context'] : '' ) );
    if ( $e['extra'] !== '' )
    {
        $cli->output( rtrim( $e['extra'] ) );
    }
}
fwrite( STDERR, sprintf( "%d of %d entries shown, %s, %s\n", count( $entries ), count( $log['entries'] ), $log['file'], $log['size_text'] ) );

$script->shutdown( 0 );
