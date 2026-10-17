<?php
/**
 * mcp/tools: every tool the server registers, from the tool classes themselves.
 */

expMcpAdmin::redirectQuery( 'tools', array( 'profile' => 'profile' ) );

$tpl = eZTemplate::factory();

$live = array();
// this administration's database only (see mcp/console)
foreach ( expMcpAdmin::consoleSiteAccesses() as $siteAccess )
{
    $state = expMcpAdmin::readState( 'tools-' . $siteAccess );
    if ( is_array( $state ) && isset( $state['tools'] ) )
    {
        $names = array();
        foreach ( (array)$state['tools'] as $tool )
        {
            $name = (string)( $tool['name'] ?? '' );
            // The old ez_* names are aliases of the exp_* tools
            // ([Compatibility] LegacyToolNames), not tools of their own.
            if ( str_starts_with( $name, 'ez_' ) )
            {
                continue;
            }
            $names[] = $name;
        }
        $live[] = array( 'siteaccess' => $siteAccess, 'time' => (int)$state['time'], 'names' => $names );
    }
}

// Which profile the view explains: the one asked for in the URL, else
// [Tools] Profile. An unknown name falls back to the configured one.
$ini       = expMcpAdmin::ini();
$requested = expMcpAdmin::viewParameter( $Params, 'profile' );
if ( $requested === '' )
{
    $requested = null;
}
$selection = new expMcpToolSelection( $ini, $requested );
if ( $selection->error() !== '' )
{
    $selection = new expMcpToolSelection( $ini );
    $requested = null;
}
$annotated = expMcpToolCatalog::annotate( $requested, false );

$native    = array();
$generated = array();
foreach ( $annotated as $tool )
{
    if ( $tool['generated'] )
    {
        $generated[$tool['domain']][] = array(
            'name'        => $tool['name'],
            'write'       => $tool['write'],
            'active'      => $tool['active'],
            'reason'      => $tool['reason'],
            'description' => $tool['description'],
        );
    }
    else
    {
        $native[] = $tool;
    }
}
ksort( $generated );
$domains = array();
foreach ( $generated as $domain => $rows )
{
    $active = 0;
    foreach ( $rows as $row )
    {
        $active += $row['active'] ? 1 : 0;
    }
    $domains[] = array( 'domain' => $domain, 'tools' => $rows, 'count' => count( $rows ), 'active' => $active );
}

$profiles = array();
foreach ( $selection->profiles() as $name => $definition )
{
    $counts     = expMcpToolCatalog::counts( $name );
    $profiles[] = array(
        'name'        => $name,
        'description' => $definition['description'],
        'read'        => $counts['active_read'],
        'write'       => $counts['active_write'],
        'current'     => $name === $selection->profile(),
        'configured'  => $name === ( new expMcpToolSelection( $ini ) )->profile(),
    );
}

$tpl->setVariable( 'tools', $native );
$tpl->setVariable( 'domains', $domains );
$tpl->setVariable( 'profiles', $profiles );
$tpl->setVariable( 'profile', $selection->profile() );
$tpl->setVariable( 'selection', $selection->summary() );
$tpl->setVariable( 'counts', expMcpToolCatalog::counts( $requested ) );
$bridge = class_exists( 'expMcpServiceCatalog' );
$tpl->setVariable( 'services_enabled', $bridge && expMcpServiceCatalog::enabled( $ini ) );
$tpl->setVariable( 'services_available', $bridge && expMcpServiceCatalog::available() );
$tpl->setVariable( 'catalog_error', expMcpToolCatalog::error() );
$tpl->setVariable( 'live', $live );
$tpl->setVariable( 'gate', expMcpAdmin::writeGate() );

$Result = expMcpAdmin::result( 'tools', $tpl->fetch( 'design:mcp/tools.tpl' ),
                               array( ezpI18n::tr( 'extension/mcp', 'Tools' ) ) );
