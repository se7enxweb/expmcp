<?php
/**
 * mcp/settings: expmcp.ini as the server resolves it on each allowed
 * siteaccess, with the file each value comes from.
 */

// The refresh is a POST with the form token; an old ?refresh address shows the view.
expMcpAdmin::redirectQuery( 'settings', array( 'refresh' => null ) );

$tpl  = eZTemplate::factory();
$http = eZHTTPTool::instance();

$force = $_SERVER['REQUEST_METHOD'] === 'POST' && $http->hasPostVariable( 'RefreshButton' );
if ( $force && !class_exists( 'ezxFormToken' ) )
{
    $force = false;
}

$results = array();
foreach ( expMcpAdmin::allowedSiteAccesses() as $siteAccess )
{
    $results[] = expMcpSettingsResolver::resolve( $siteAccess, $force );
}

$tpl->setVariable( 'results', $results );
$tpl->setVariable( 'refreshed', $force );
$tpl->setVariable( 'ttl', (int)expMcpAdmin::setting( 'AdminSettings', 'SettingsCacheTTL', 600 ) );

$Result = expMcpAdmin::result( 'settings', $tpl->fetch( 'design:mcp/settings.tpl' ),
                               array( ezpI18n::tr( 'extension/mcp', 'Settings' ) ) );
