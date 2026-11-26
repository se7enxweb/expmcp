{* Opening of every Setup > MCP page: the stylesheet, the title and the tabs between the views.
   Input: $view (dashboard, tools, console, log, settings, selftest, dataset), $title, $intro (optional).
   Closed by mcp/parts/footer.tpl. *}
{* A file, not an inline <style>: the pages work under a Content-Security-Policy without 'unsafe-inline'. *}
{ezcss_require( 'expmcp.css' )}
<div class="context-block exp-mcp-page">

<div class="box-header"><div class="box-ml">
<h1 class="context-title">{$title|wash}</h1>
</div></div>

<div class="box-bc"><div class="box-ml"><div class="box-content">

<nav aria-label="{'MCP server'|i18n( 'extension/mcp' )|wash}">
<ul class="exp-mcp-tabs">
    <li><a href={'/mcp/dashboard'|ezurl}{if eq( $view, 'dashboard' )} aria-current="page"{/if}>{'Dashboard'|i18n( 'extension/mcp' )}</a></li>
    <li><a href={'/mcp/tools'|ezurl}{if eq( $view, 'tools' )} aria-current="page"{/if}>{'Tools'|i18n( 'extension/mcp' )}</a></li>
    {if fetch( 'user', 'has_access_to', hash( 'module', 'mcp', 'function', 'console' ) )}
    <li><a href={'/mcp/console'|ezurl}{if eq( $view, 'console' )} aria-current="page"{/if}>{'Console'|i18n( 'extension/mcp' )}</a></li>
    {/if}
    <li><a href={'/mcp/log'|ezurl}{if eq( $view, 'log' )} aria-current="page"{/if}>{'Log'|i18n( 'extension/mcp' )}</a></li>
    <li><a href={'/mcp/settings'|ezurl}{if eq( $view, 'settings' )} aria-current="page"{/if}>{'Settings'|i18n( 'extension/mcp' )}</a></li>
    {if fetch( 'user', 'has_access_to', hash( 'module', 'mcp', 'function', 'dataset_export' ) )}
    <li><a href={'/mcp/dataset'|ezurl}{if eq( $view, 'dataset' )} aria-current="page"{/if}>{'Dataset export'|i18n( 'extension/mcp' )}</a></li>
    {/if}
    {if fetch( 'user', 'has_access_to', hash( 'module', 'mcp', 'function', 'console' ) )}
    <li><a href={'/mcp/selftest'|ezurl}{if eq( $view, 'selftest' )} aria-current="page"{/if}>{'Self-test'|i18n( 'extension/mcp' )}</a></li>
    {/if}
</ul>
</nav>

{if is_set( $intro )}<p class="exp-mcp-intro">{$intro|wash}</p>{/if}
