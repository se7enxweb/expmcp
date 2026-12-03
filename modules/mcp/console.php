<?php
/**
 * mcp/console: runs one read-only tool on one allowed siteaccess through the
 * real server over stdio, and shows the JSON it returns.
 *
 * Only tools registered as read-only are offered or accepted; a write tool
 * name posted by hand is refused here, and the server is started without
 * --allow-write, so it would not know the tool either. Running needs a POST
 * with the form token (ezformtoken).
 */

$Module  = $Params['Module'];
$tpl     = eZTemplate::factory();
$http    = eZHTTPTool::instance();
// Only the allowlisted siteaccesses on this administration's database: on a
// host that serves several installations from one tree, the console must not
// read another installation (admin review 16.10.2026).
$allowed = expMcpAdmin::consoleSiteAccesses();
$current = expMcpAdmin::currentSiteAccess();
$names   = expMcpToolCatalog::readOnlyNames();

expMcpAdmin::redirectQuery( 'console', array( 'tool' => 'tool', 'siteaccess' => 'siteaccess' ) );

// Preselection: mcp/console/(tool)/<name>/(siteaccess)/<name>. Both are checked
// against the read-only tools and the allowlist below.
$toolName   = (string)expMcpAdmin::viewParameter( $Params, 'tool' );
$siteAccess = (string)expMcpAdmin::viewParameter( $Params, 'siteaccess' );

$error       = '';
$fieldErrors = array();
$report      = null;
$mode        = 'form';
$jsonText    = '';
$fields      = array();
$isPost      = $_SERVER['REQUEST_METHOD'] === 'POST' && $http->hasPostVariable( 'RunButton' );

if ( $isPost )
{
    $toolName   = (string)$http->postVariable( 'Tool', '' );
    $siteAccess = (string)$http->postVariable( 'SiteAccess', '' );
    $mode       = $http->postVariable( 'Mode', 'form' ) === 'json' ? 'json' : 'form';
    $jsonText   = (string)$http->postVariable( 'ArgumentsJson', '' );
    $fields     = $http->hasPostVariable( 'Arg' ) && is_array( $http->postVariable( 'Arg' ) ) ? $http->postVariable( 'Arg' ) : array();
}

$siteAccessValid = in_array( $siteAccess, $allowed, true );
if ( !$isPost && !$siteAccessValid )
{
    $siteAccess = in_array( $current, $allowed, true ) ? $current : ( $allowed ? $allowed[0] : '' );
    $siteAccessValid = $siteAccess !== '';
}

$requested = $toolName;
$tool      = expMcpToolCatalog::find( $toolName );
// A preselected tool must be one the console offers.
if ( !$isPost && !in_array( $toolName, $names, true ) )
{
    $tool = null;
}
if ( $isPost )
{
    if ( !expMcpWriteGuard::formTokenProtects() )
    {
        $error = ezpI18n::tr( 'extension/mcp', 'The form token extension (ezformtoken) is not active, so nothing is run.' );
    }
    elseif ( $tool === null )
    {
        $error = ezpI18n::tr( 'extension/mcp/console', 'There is no tool %tool.', null, array( '%tool' => $requested ) );
    }
    elseif ( $tool['write'] || !in_array( $toolName, $names, true ) )
    {
        eZDebug::writeWarning( 'Refused write tool ' . $toolName . ' in the MCP console', 'mcp/console' );
        $error = ezpI18n::tr( 'extension/mcp/console', '%tool is a write tool. The console runs read-only tools only, and the server it starts has no write tools.', null,
                              array( '%tool' => $toolName ) );
    }
    elseif ( !$siteAccessValid )
    {
        $error = in_array( $siteAccess, expMcpAdmin::allowedSiteAccesses(), true )
            ? ezpI18n::tr( 'extension/mcp', 'The siteaccess %siteaccess uses another database than this administration; its console and self-test run in its own administration.', null, array( '%siteaccess' => $siteAccess ) )
            : ezpI18n::tr( 'extension/mcp', 'The siteaccess %siteaccess is not on the allowlist of expmcp.ini.', null,
                           array( '%siteaccess' => $siteAccess ) );
    }
}

// The page always shows a read-only tool.
if ( $tool === null || $tool['write'] )
{
    $toolName = in_array( 'exp_system_info', $names, true ) ? 'exp_system_info' : ( $names ? $names[0] : '' );
    $tool     = $toolName !== '' ? expMcpToolCatalog::find( $toolName ) : null;
    $fields   = array();
    $jsonText = '';
}

$arguments = array();
if ( $isPost && $error === '' && $tool !== null )
{
    if ( $mode === 'json' )
    {
        $trimmed = trim( $jsonText );
        $decoded = $trimmed === '' ? array() : json_decode( $trimmed, true );
        if ( !is_array( $decoded ) || ( $decoded !== array() && array_is_list( $decoded ) ) )
        {
            $error = ezpI18n::tr( 'extension/mcp/console', 'The arguments are not a JSON object.' );
        }
        else
        {
            $arguments = $decoded;
        }
    }
    else
    {
        $parsed      = expMcpToolCatalog::argumentsFromForm( $tool, $fields );
        $arguments   = $parsed['arguments'];
        $fieldErrors = $parsed['errors'];
        if ( $fieldErrors )
        {
            $error = ezpI18n::tr( 'extension/mcp/console', 'Some arguments are not valid.' );
        }
    }

    if ( $error === '' )
    {
        // A tool outside the configured profile is run on a server started
        // with the profile "all" (still read-only, still the same gates).
        $profile = expMcpStdioClient::profileFor( $tool['legacy_of'] ?? $toolName );
        $client  = new expMcpStdioClient( $siteAccess, (int)expMcpAdmin::setting( 'AdminSettings', 'ConsoleTimeout', 30 ), false, $profile );
        $report  = $client->run( array( array( 'name' => $toolName, 'arguments' => $arguments ) ), true );
        if ( is_array( $report['tools'] ) && $profile === null )
        {
            expMcpAdmin::writeState( 'tools-' . $siteAccess, array( 'time' => time(), 'tools' => $report['tools'] ) );
        }
    }
}

// What the form shows: the posted values, or the example arguments.
if ( !$isPost || $tool === null || $requested !== $toolName )
{
    $example = $tool !== null ? expMcpToolCatalog::exampleArguments( $toolName ) : array();
    $fields  = array();
    foreach ( $example as $key => $value )
    {
        $fields[$key] = is_array( $value ) ? implode( ', ', $value ) : ( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string)$value );
    }
    $jsonText = $example ? expMcpAdmin::prettyJson( $example ) : '{}';
}
elseif ( $mode === 'form' && !$fieldErrors )
{
    $jsonText = $arguments ? expMcpAdmin::prettyJson( $arguments ) : '{}';
}

$call = null;
if ( is_array( $report ) )
{
    $first = isset( $report['results'][0] ) ? $report['results'][0] : null;
    $call  = array(
        'ok'          => $report['ok'] && $first !== null,
        'error'       => $report['error'],
        'is_error'    => $first !== null ? $first['is_error'] : true,
        'request'     => $first !== null ? expMcpAdmin::prettyJson( $first['request'] ) : '',
        'result'      => $first !== null
            ? ( $first['payload'] !== null ? expMcpAdmin::prettyJson( $first['payload'] ) : $first['text'] )
            : '',
        'result_size' => $first !== null ? expMcpAdmin::formatBytes( strlen( $first['text'] ) ) : '',
        'call_ms'     => $first !== null ? $first['elapsed_ms'] : 0,
        'total_ms'    => $report['elapsed_ms'],
        'server'      => $report['server'],
        'tool_count'  => is_array( $report['tools'] ) ? count( $report['tools'] ) : 0,
        'stderr'      => $report['stderr'],
        'command'     => expMcpAdmin::relativePath( $report['command'] ),
        'siteaccess'  => $siteAccess,
    );
    // A very large answer is cut for display; the copy keeps the shown part.
    $max = 400000;
    if ( strlen( $call['result'] ) > $max )
    {
        $call['result']    = substr( $call['result'], 0, $max );
        $call['truncated'] = true;
    }
}

$tpl->setVariable( 'tools', array_values( array_filter( expMcpToolCatalog::all(), static function ( $t ) use ( $names ) { return in_array( $t['name'], $names, true ); } ) ) );
$tpl->setVariable( 'tool', $tool );
$tpl->setVariable( 'tool_name', $toolName );
$tpl->setVariable( 'allowed', $allowed );
$tpl->setVariable( 'siteaccess', $siteAccess );
$tpl->setVariable( 'mode', $mode );
$tpl->setVariable( 'fields', $fields );
$tpl->setVariable( 'field_errors', $fieldErrors );
$tpl->setVariable( 'json_text', $jsonText );
$tpl->setVariable( 'error', $error );
$tpl->setVariable( 'call', $call );
$tpl->setVariable( 'timeout', (int)expMcpAdmin::setting( 'AdminSettings', 'ConsoleTimeout', 30 ) );

$Result = expMcpAdmin::result( 'console', $tpl->fetch( 'design:mcp/console.tpl' ),
                               array( ezpI18n::tr( 'extension/mcp', 'Console' ) ) );
