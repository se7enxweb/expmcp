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
 *       [--profile=<name>] [--active] [--native] [--generated] [--profiles]
 *   (or php bin/php/console ext:expmcp:tools)
 *   --help shows the options.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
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
$options = $script->getOptions( '[name:][schema][json][read-only][profile:][active][native][generated][profiles]', '', array(
    'profile'   => 'Say for this tool profile which tools a server registers and why (default [Tools] Profile)',
    'active'    => 'Only the tools the profile registers (write tools counted as if the write gate were open)',
    'native'    => 'Only the native tools',
    'generated' => 'Only the generated service tools (exp_svc_*)',
    'profiles'  => 'List the profiles with their tool counts and stop',
    'name'      => 'Show only this tool, with its full description',
    'schema'    => 'Print the JSON input schema of each tool under its arguments',
    'json'      => 'Print name, description, write flag and input schema as JSON',
    'read-only' => 'Leave out the write tools',
) );
$script->initialize();

$profile   = $options['profile'] ? (string)$options['profile'] : null;
$selection = new expMcpToolSelection( expMcpAdmin::ini(), $profile );
if ( $selection->error() !== '' )
{
    $cli->error( 'FAIL ' . $selection->error() );
    $script->shutdown( 1 );
}

if ( $options['profiles'] )
{
    foreach ( $selection->profiles() as $name => $definition )
    {
        $c = expMcpToolCatalog::counts( $name );
        $cli->output( sprintf( '%-10s %4d tools (%d read, %d write)%s', $name, $c['active_read'] + $c['active_write'],
            $c['active_read'], $c['active_write'], $name === $selection->profile() ? '  <- ' . $selection->source() : '' ) );
        $cli->output( '           ' . wordwrap( $definition['description'], 100, "\n           " ) );
    }
    $script->shutdown( 0 );
}

$tools = expMcpToolCatalog::annotate( $profile, true );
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
if ( $options['active'] )
{
    $tools = array_filter( $tools, static function ( $t ) { return $t['active']; } );
}
if ( $options['native'] )
{
    $tools = array_filter( $tools, static function ( $t ) { return !$t['generated']; } );
}
if ( $options['generated'] )
{
    $tools = array_filter( $tools, static function ( $t ) { return $t['generated']; } );
}

if ( $options['json'] )
{
    $out = array();
    foreach ( $tools as $tool )
    {
        $out[] = array( 'name' => $tool['name'], 'write' => $tool['write'], 'class' => $tool['class'],
                        'generated' => $tool['generated'], 'active' => $tool['active'], 'reason' => $tool['reason'],
                        'description' => $tool['description'], 'inputSchema' => $tool['schema'] );
    }
    $cli->output( expMcpAdmin::prettyJson( $out ) );
    $script->shutdown( 0 );
}

foreach ( $tools as $tool )
{
    // A tool outside the write gate is not read-only by that alone: one with
    // side effects (exp_render compiles templates and fills caches) carries
    // readOnlyHint false and is labelled as such.
    if ( $tool['write'] )
    {
        $label = '  [write, gated]';
    }
    else if ( isset( $tool['annotations']['readOnlyHint'] ) && $tool['annotations']['readOnlyHint'] === false )
    {
        $label = '  [side effects]';
    }
    else
    {
        $label = '  [read-only]';
    }
    $cli->output( $tool['name'] . $label
                  . ( $tool['generated'] ? '  [generated]' : '' )
                  . ( $tool['active'] ? '  registered: ' : '  not registered: ' ) . $tool['reason'] );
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
$active = count( array_filter( $tools, static function ( $t ) { return $t['active']; } ) );
$cli->output( sprintf( '%d tool(s), %d registered by profile %s (%s); * = required argument. Run one with ext:expmcp:call (write tools need --allow-write).',
    count( $tools ), $active, $selection->profile(), $selection->source() ) );

$script->shutdown( 0 );
