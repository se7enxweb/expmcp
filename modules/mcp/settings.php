<?php
/**
 * mcp/settings: expmcp.ini as the server resolves it on each allowed
 * siteaccess, with the file each value comes from.
 */

// The refresh is a POST with the form token; an old ?refresh address shows the view.
expMcpAdmin::redirectQuery( 'settings', array( 'refresh' => null ) );

$tpl  = eZTemplate::factory();
$http = eZHTTPTool::instance();

// Resolving starts one server process per allowed siteaccess. A plain GET
// only shows what is stored; a refresh needs a POST with the form token and
// the mcp/console policy, like every other view that starts the server.
$access = eZUser::currentUser()->hasAccessTo( 'mcp', 'console' );
$canRun = ( $access['accessWord'] ?? 'no' ) !== 'no';
$force  = $canRun
       && $_SERVER['REQUEST_METHOD'] === 'POST'
       && $http->hasPostVariable( 'RefreshButton' )
       && expMcpWriteGuard::formTokenProtects();

$results = array();
// this administration's database only (see mcp/console)
foreach ( expMcpAdmin::consoleSiteAccesses() as $siteAccess )
{
    $results[] = expMcpSettingsResolver::resolve( $siteAccess, $force, $force );
}

$tpl->setVariable( 'can_run', $canRun );
$tpl->setVariable( 'legacy_settings', expMcpSettings::legacyApplied() );
$tpl->setVariable( 'results', $results );
$tpl->setVariable( 'refreshed', $force );
$tpl->setVariable( 'ttl', (int)expMcpAdmin::setting( 'AdminSettings', 'SettingsCacheTTL', 600 ) );

$Result = expMcpAdmin::result( 'settings', $tpl->fetch( 'design:mcp/settings.tpl' ),
                               array( ezpI18n::tr( 'extension/mcp', 'Settings' ) ) );
