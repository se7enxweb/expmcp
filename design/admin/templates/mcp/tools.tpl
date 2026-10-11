{* Setup > MCP > Tools (mcp/tools): every tool the server registers, read from expMcpServerFactory and the tool classes. *}
{def $can_console = fetch( 'user', 'has_access_to', hash( 'module', 'mcp', 'function', 'console' ) )
     $read_count = 0
     $write_count = 0}
{foreach $tools as $tool}{if $tool.write}{set $write_count = inc( $write_count )}{else}{set $read_count = inc( $read_count )}{/if}{/foreach}

{include uri='design:mcp/parts/header.tpl' view='tools' title='Tools'|i18n( 'extension/mcp' )
         intro='Every tool the server registers, with the description and the input schema the AI client receives. The list is read from the server and its tool classes, so it always matches the installed version.'|i18n( 'extension/mcp/tools' )}

{if $catalog_error}
<div class="exp-mcp-feedback is-bad" role="alert"><p>{$catalog_error|wash}</p></div>
{/if}

<ul class="exp-mcp-figures">
    <li class="exp-mcp-figure"><strong>{$read_count}</strong><span>{'Read-only, always registered'|i18n( 'extension/mcp/tools' )}</span></li>
    <li class="exp-mcp-figure is-warn"><strong>{$write_count}</strong><span>{'Write, behind the write gate'|i18n( 'extension/mcp/tools' )}</span></li>
    {foreach $live as $item}
    <li class="exp-mcp-figure"><strong>{$item.names|count}</strong><span>{'Registered on %siteaccess, %time'|i18n( 'extension/mcp/tools',, hash( '%siteaccess', $item.siteaccess, '%time', $item.time|l10n( 'shortdatetime' ) ) )|wash}</span></li>
    {/foreach}
</ul>

{if $live|count|eq( 0 )}
<div class="exp-mcp-feedback is-info"><p>{'Which tools a running server really registers is shown here after the console, the settings page or the self-test has started it once.'|i18n( 'extension/mcp/tools' )}</p></div>
{/if}

<ul class="exp-mcp-tool-list">
{foreach $tools as $tool}
<li class="exp-mcp-tool{if $tool.write} is-write{/if}" id="tool-{$tool.name|wash}">
    <div class="exp-mcp-tool-head">
        <h3><code>{$tool.name|wash}</code></h3>
        <ul class="exp-mcp-badges">
            {if $tool.write}<li class="exp-mcp-badge is-warn">{'Write, gated'|i18n( 'extension/mcp/tools' )}</li>{else}<li class="exp-mcp-badge is-ok">{'Read-only'|i18n( 'extension/mcp/tools' )}</li>{/if}
            {foreach $live as $item}
                {if $item.names|contains( $tool.name )}<li class="exp-mcp-badge is-info">{'registered on %siteaccess'|i18n( 'extension/mcp/tools',, hash( '%siteaccess', $item.siteaccess ) )|wash}</li>
                {elseif $tool.write}<li class="exp-mcp-badge">{'absent on %siteaccess (gate closed)'|i18n( 'extension/mcp/tools',, hash( '%siteaccess', $item.siteaccess ) )|wash}</li>
                {else}<li class="exp-mcp-badge is-bad">{'missing on %siteaccess'|i18n( 'extension/mcp/tools',, hash( '%siteaccess', $item.siteaccess ) )|wash}</li>{/if}
            {/foreach}
        </ul>
        {if and( $can_console, $tool.write|not )}
        <div class="exp-mcp-actions"><a class="exp-mcp-btn exp-mcp-btn-small" href={concat( '/mcp/console/(tool)/', $tool.name )|ezurl}>{'Run in the console'|i18n( 'extension/mcp/tools' )}</a></div>
        {/if}
    </div>
    <p class="exp-mcp-tool-desc">{$tool.description|wash}</p>
    <p class="exp-mcp-meta" style="margin-top: 4px">{'Class'|i18n( 'extension/mcp/tools' )}: <code>{$tool.class|wash}</code></p>

    {if $tool.properties}
    <div class="exp-mcp-table-wrap">
    <table class="exp-mcp-table">
        <thead><tr>
            <th scope="col">{'Argument'|i18n( 'extension/mcp/tools' )}</th>
            <th scope="col">{'Type'|i18n( 'extension/mcp/tools' )}</th>
            <th scope="col">{'Description'|i18n( 'extension/mcp/tools' )}</th>
        </tr></thead>
        <tbody>
        {foreach $tool.properties as $property}
        <tr>
            <td class="exp-mcp-nowrap"><code>{$property.name|wash}</code>{if $property.required} <span class="exp-mcp-badge is-info">{'required'|i18n( 'extension/mcp/tools' )}</span>{/if}</td>
            <td class="exp-mcp-nowrap"><code>{$property.type_label|wash}</code></td>
            <td>{$property.description|wash}
                {if $property.enum}<br /><span class="exp-mcp-meta">{'One of'|i18n( 'extension/mcp/tools' )}: {foreach $property.enum as $value}<code>{$value|wash}</code>{delimiter}, {/delimiter}{/foreach}</span>{/if}
                {if $property.default}<br /><span class="exp-mcp-meta">{'Default'|i18n( 'extension/mcp/tools' )}: <code>{$property.default|wash}</code></span>{/if}
                {if $property.limits}<br /><span class="exp-mcp-meta">{$property.limits|wash}</span>{/if}</td>
        </tr>
        {/foreach}
        </tbody>
    </table>
    </div>
    {else}
    <p class="exp-mcp-meta" style="margin-top: 6px">{'No arguments.'|i18n( 'extension/mcp/tools' )}</p>
    {/if}

    <details class="exp-mcp-more">
        <summary>{'Input schema as JSON'|i18n( 'extension/mcp/tools' )}</summary>
        <div class="exp-mcp-code is-short"><pre>{$tool.schema_json|wash}</pre></div>
    </details>
</li>
{/foreach}
</ul>

{include uri='design:mcp/parts/footer.tpl'}
{undef $can_console $read_count $write_count}
