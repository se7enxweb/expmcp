<?php
/**
 * mcp/tools: every tool the server registers, from the tool classes themselves.
 */

$tpl = eZTemplate::factory();

$live = array();
foreach ( expMcpAdmin::allowedSiteAccesses() as $siteAccess )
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

$tpl->setVariable( 'tools', array_values( expMcpToolCatalog::all() ) );
$tpl->setVariable( 'catalog_error', expMcpToolCatalog::error() );
$tpl->setVariable( 'live', $live );
$tpl->setVariable( 'gate', expMcpAdmin::writeGate() );

$Result = expMcpAdmin::result( 'tools', $tpl->fetch( 'design:mcp/tools.tpl' ),
                               array( ezpI18n::tr( 'extension/mcp', 'Tools' ) ) );
