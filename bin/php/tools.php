#!/usr/bin/env php
<?php
/**
 * List every tool the MCP server registers, with description and input schema, read from the server's own
 * registrations and tool classes (the admin view Setup > MCP > Tools).
 *
 * @description List the MCP tools with their arguments (--name=<tool> for one, --schema or --json for the input schemas)
 *
 * Usage:
 *   php extension/expmcp/bin/php/tools.php --siteaccess=<name> [--name=<tool>] [--schema] [--json] [--read-only]
 *   (or ./console ext:expmcp:tools)
 *   --help shows the options.
 *
 * @copyright Copyright (C) 2026 the expmcp contributors.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "List every tool the MCP server registers, with its description and input schema.\n"
                      . "Write tools exist in a running server only when the write gate is open; they are listed and marked.",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions( '[name:][schema][json][read-only]', '', array(
    'name'      => 'Show only this tool, with its full description',
    'schema'    => 'Print the JSON input schema of each tool under its arguments',
    'json'      => 'Print name, description, write flag and input schema as JSON',
    'read-only' => 'Leave out the write tools',
) );
$script->initialize();

$tools = expMcpToolCatalog::all();
if ( !$tools )
{
    $cli->error( 'FAIL no tools found: ' . expMcpToolCatalog::error() );
    $script->shutdown( 1 );
}
if ( $options['name'] )
{
    if ( !isset( $tools[$options['name']] ) )
    {
        $cli->error( "FAIL there is no tool '{$options['name']}'. Known: " . implode( ', ', array_keys( $tools ) ) );
        $script->shutdown( 1 );
    }
    $tools = array( $options['name'] => $tools[$options['name']] );
}
if ( $options['read-only'] )
{
    $tools = array_filter( $tools, static function ( $t ) { return !$t['write']; } );
}

if ( $options['json'] )
{
    $out = array();
    foreach ( $tools as $tool )
    {
        $out[] = array( 'name' => $tool['name'], 'write' => $tool['write'], 'class' => $tool['class'],
                        'description' => $tool['description'], 'inputSchema' => $tool['schema'] );
    }
    $cli->output( expMcpAdmin::prettyJson( $out ) );
    $script->shutdown( 0 );
}

foreach ( $tools as $tool )
{
    $cli->output( $tool['name'] . ( $tool['write'] ? '  [write, gated]' : '  [read-only]' ) );
    $description = $tool['description'];
    if ( !$options['name'] && mb_strlen( $description ) > 110 )
    {
        $description = mb_substr( $description, 0, 107 ) . '...';
    }
    $cli->output( '  ' . wordwrap( $description, 110, "\n  " ) );
    foreach ( $tool['properties'] as $p )
    {
        $cli->output( sprintf( '    %-22s %-16s %s', $p['name'] . ( $p['required'] ? ' *' : '' ), $p['type_label'],
            $options['name'] ? $p['description'] . ( $p['enum'] ? ' (one of: ' . implode( ', ', $p['enum'] ) . ')' : '' ) : '' ) );
    }
    if ( $options['schema'] )
    {
        $cli->output( '    inputSchema:' );
        $cli->output( '    ' . str_replace( "\n", "\n    ", expMcpAdmin::prettyJson( $tool['schema'] ) ) );
    }
    $cli->output();
}
$cli->output( count( $tools ) . ' tool(s); * = required argument. Run one with ext:expmcp:call (write tools need --allow-write).' );

$script->shutdown( 0 );
