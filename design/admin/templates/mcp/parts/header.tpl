{* Opening of every Setup > MCP page: the title and the tabs between the views.
   Input: $view (dashboard, tools, console, log, audit, tokens, settings, selftest, dataset), $title, $intro (optional).
   Closed by mcp/parts/footer.tpl.

   The pages are built from the shared components of the administration (components.css, .a4-*; doc/bc/6.0/admin4-styling.md)
   and take its tokens, so they follow admin4's light and dark mode. What the components cannot do is in
   stylesheets/expmcp.css (.a4-mcp-*), loaded with the script javascript/expmcp.js through design.ini
   [StylesheetSettings] BackendCSSFileList[] and [JavaScriptSettings] BackendJavaScriptList[], so the packer bundles
   them. No inline CSS and no inline script: the pages work under a Content-Security-Policy without 'unsafe-inline'. *}
{def $mcp_tabs = array( hash( 'key', 'dashboard', 'label', 'Dashboard'|i18n( 'extension/mcp' ), 'function', '' ),
                        hash( 'key', 'tools', 'label', 'Tools'|i18n( 'extension/mcp' ), 'function', '' ),
                        hash( 'key', 'console', 'label', 'Console'|i18n( 'extension/mcp' ), 'function', 'console' ),
                        hash( 'key', 'log', 'label', 'Log'|i18n( 'extension/mcp' ), 'function', '' ),
                        hash( 'key', 'audit', 'label', 'Audit'|i18n( 'extension/mcp' ), 'function', 'audit' ),
                        hash( 'key', 'tokens', 'label', 'Tokens'|i18n( 'extension/mcp' ), 'function', 'tokens' ),
                        hash( 'key', 'settings', 'label', 'Settings'|i18n( 'extension/mcp' ), 'function', '' ),
                        hash( 'key', 'dataset', 'label', 'Dataset export'|i18n( 'extension/mcp' ), 'function', 'dataset_export' ),
                        hash( 'key', 'selftest', 'label', 'Self-test'|i18n( 'extension/mcp' ), 'function', 'console' ) )}
<div class="context-block a4-page a4-mcp-page">

<div class="box-header"><div class="box-ml">
<h1 class="context-title">{$title|wash}</h1>
</div></div>

<div class="box-bc"><div class="box-ml"><div class="box-content">

<nav class="a4-mcp-nav" aria-label="{'MCP server'|i18n( 'extension/mcp' )|wash}">
<ul class="a4-tabs">
    {foreach $mcp_tabs as $mcp_tab}
    {if or( eq( $mcp_tab.function, '' ), fetch( 'user', 'has_access_to', hash( 'module', 'mcp', 'function', $mcp_tab.function ) ) )}
    <li><a href={concat( '/mcp/', $mcp_tab.key )|ezurl}{if eq( $view, $mcp_tab.key )} class="current" aria-current="page"{/if}>{$mcp_tab.label|wash}</a></li>
    {/if}
    {/foreach}
</ul>
</nav>
{undef $mcp_tabs}

{if is_set( $intro )}<p class="a4-intro">{$intro|wash}</p>{/if}
