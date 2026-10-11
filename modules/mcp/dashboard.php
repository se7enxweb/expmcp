<?php
/**
 * mcp/dashboard: the MCP server at a glance. The same report is printed by
 * the CLI command ext:expmcp:status.
 */

$tpl = eZTemplate::factory();

foreach ( expMcpAdmin::statusReport() as $name => $value )
{
    $tpl->setVariable( $name, $value );
}

$Result = expMcpAdmin::result( 'dashboard', $tpl->fetch( 'design:mcp/dashboard.tpl' ),
                               array( ezpI18n::tr( 'extension/mcp', 'Dashboard' ) ) );
