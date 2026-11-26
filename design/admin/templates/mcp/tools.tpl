{* Setup > MCP > Tools (mcp/tools): every tool the server can register, read from expMcpServerFactory, the tool classes and
   the expservices catalogue, with what the chosen profile registers and why. *}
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
    <li class="exp-mcp-figure"><strong>{$read_count}</strong><span>{'Native read-only tools'|i18n( 'extension/mcp/tools' )}</span></li>
    <li class="exp-mcp-figure is-warn"><strong>{$write_count}</strong><span>{'Native write tools, behind the write gate'|i18n( 'extension/mcp/tools' )}</span></li>
    <li class="exp-mcp-figure"><strong>{$counts.generated_read}</strong><span>{'Generated service tools, read'|i18n( 'extension/mcp/tools' )}</span></li>
    <li class="exp-mcp-figure is-warn"><strong>{$counts.generated_write}</strong><span>{'Generated service tools, write'|i18n( 'extension/mcp/tools' )}</span></li>
    <li class="exp-mcp-figure"><strong>{sum( $counts.active_read, $counts.active_write )}</strong><span>{'Registered by the profile %profile'|i18n( 'extension/mcp/tools',, hash( '%profile', $profile ) )|wash}</span></li>
    {foreach $live as $item}
    <li class="exp-mcp-figure"><strong>{$item.names|count}</strong><span>{'Registered on %siteaccess, %time'|i18n( 'extension/mcp/tools',, hash( '%siteaccess', $item.siteaccess, '%time', $item.time|l10n( 'shortdatetime' ) ) )|wash}</span></li>
    {/foreach}
</ul>

{if $live|count|eq( 0 )}
<div class="exp-mcp-feedback is-info"><p>{'Which tools a running server really registers is shown here after the console, the settings page or the self-test has started it once.'|i18n( 'extension/mcp/tools' )}</p></div>
{/if}

<h2 class="exp-mcp-h2" id="mcp-tools-profiles">{'Profiles'|i18n( 'extension/mcp/tools' )}</h2>
<p class="exp-mcp-meta">{'A server registers one profile: [Tools] Profile in expmcp.ini, or the --profile option of the server. [Tools] Enabled[] adds tools to it, Disabled[] removes them. Write tools also need the write gate, the generated tools [Services] Enabled.'|i18n( 'extension/mcp/tools' )}
{if $selection.enabled} {'Enabled[]'|i18n( 'extension/mcp/tools' )}: {foreach $selection.enabled as $entry}<code>{$entry|wash}</code>{delimiter}, {/delimiter}{/foreach}.{/if}
{if $selection.disabled} {'Disabled[]'|i18n( 'extension/mcp/tools' )}: {foreach $selection.disabled as $entry}<code>{$entry|wash}</code>{delimiter}, {/delimiter}{/foreach}.{/if}</p>
<div class="exp-mcp-table-wrap" role="region" tabindex="0" aria-labelledby="mcp-tools-profiles">
<table class="exp-mcp-table">
    <thead><tr>
        <th scope="col">{'Profile'|i18n( 'extension/mcp/tools' )}</th>
        <th scope="col">{'Read'|i18n( 'extension/mcp/tools' )}</th>
        <th scope="col">{'Write'|i18n( 'extension/mcp/tools' )}</th>
        <th scope="col">{'Description'|i18n( 'extension/mcp/tools' )}</th>
    </tr></thead>
    <tbody>
    {foreach $profiles as $item}
    <tr{if $item.current} class="is-current"{/if}>
        <td class="exp-mcp-nowrap"><a href={concat( '/mcp/tools/(profile)/', $item.name )|ezurl}><code>{$item.name|wash}</code></a>
            {if $item.configured} <span class="a4-badge is-info">{'configured'|i18n( 'extension/mcp/tools' )}</span>{/if}
            {if $item.current} <span class="a4-badge is-ok">{'shown'|i18n( 'extension/mcp/tools' )}</span>{/if}</td>
        <td>{$item.read}</td>
        <td>{$item.write}</td>
        <td>{$item.description|wash}</td>
    </tr>
    {/foreach}
    </tbody>
</table>
</div>

<h2 class="exp-mcp-h2">{'Native tools'|i18n( 'extension/mcp/tools' )}</h2>
<ul class="exp-mcp-tool-list">
{foreach $tools as $tool}
<li class="exp-mcp-tool{if $tool.write} is-write{/if}" id="tool-{$tool.name|wash}">
    <div class="exp-mcp-tool-head">
        <h3 id="tool-{$tool.name|wash}-title"><code>{$tool.name|wash}</code></h3>
        <ul class="exp-mcp-badges">
            {if $tool.write}<li class="a4-badge is-warn">{'Write, gated'|i18n( 'extension/mcp/tools' )}</li>{else}<li class="a4-badge is-ok">{'Read-only'|i18n( 'extension/mcp/tools' )}</li>{/if}
            {if $tool.active}<li class="a4-badge is-info" title="{$tool.reason|wash}">{'in profile %profile'|i18n( 'extension/mcp/tools',, hash( '%profile', $profile ) )|wash}</li>
            {else}<li class="a4-badge" title="{$tool.reason|wash}">{'not registered: %reason'|i18n( 'extension/mcp/tools',, hash( '%reason', $tool.reason ) )|wash}</li>{/if}
            {foreach $live as $item}
                {if $item.names|contains( $tool.name )}<li class="a4-badge is-info">{'registered on %siteaccess'|i18n( 'extension/mcp/tools',, hash( '%siteaccess', $item.siteaccess ) )|wash}</li>
                {elseif $tool.write}<li class="a4-badge">{'absent on %siteaccess (gate closed)'|i18n( 'extension/mcp/tools',, hash( '%siteaccess', $item.siteaccess ) )|wash}</li>
                {else}<li class="a4-badge is-bad">{'missing on %siteaccess'|i18n( 'extension/mcp/tools',, hash( '%siteaccess', $item.siteaccess ) )|wash}</li>{/if}
            {/foreach}
        </ul>
        {if and( $can_console, $tool.write|not )}
        <div class="exp-mcp-actions"><a class="exp-mcp-btn exp-mcp-btn-small" href={concat( '/mcp/console/(tool)/', $tool.name )|ezurl}>{'Run in the console'|i18n( 'extension/mcp/tools' )}</a></div>
        {/if}
    </div>
    <p class="exp-mcp-tool-desc">{$tool.description|wash}</p>
    <p class="exp-mcp-meta exp-mcp-mt-4">{'Class'|i18n( 'extension/mcp/tools' )}: <code>{$tool.class|wash}</code></p>

    {if $tool.properties}
    <div class="exp-mcp-table-wrap" role="region" tabindex="0" aria-labelledby="tool-{$tool.name|wash}-title">
    <table class="exp-mcp-table">
        <thead><tr>
            <th scope="col">{'Argument'|i18n( 'extension/mcp/tools' )}</th>
            <th scope="col">{'Type'|i18n( 'extension/mcp/tools' )}</th>
            <th scope="col">{'Description'|i18n( 'extension/mcp/tools' )}</th>
        </tr></thead>
        <tbody>
        {foreach $tool.properties as $property}
        <tr>
            <td class="exp-mcp-nowrap"><code>{$property.name|wash}</code>{if $property.required} <span class="a4-badge is-info">{'required'|i18n( 'extension/mcp/tools' )}</span>{/if}</td>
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
    <p class="exp-mcp-meta exp-mcp-mt-6">{'No arguments.'|i18n( 'extension/mcp/tools' )}</p>
    {/if}

    <details class="exp-mcp-more">
        <summary>{'Input schema as JSON'|i18n( 'extension/mcp/tools' )}</summary>
        <div class="exp-mcp-code is-short"><pre>{$tool.schema_json|wash}</pre></div>
    </details>
</li>
{/foreach}
</ul>

<h2 class="exp-mcp-h2">{'Generated service tools'|i18n( 'extension/mcp/tools' )}</h2>
{if $services_available|not}
<div class="exp-mcp-feedback is-info"><p>{'The extension expservices is not active, so there are no generated tools.'|i18n( 'extension/mcp/tools' )}</p></div>
{else}
<p class="exp-mcp-meta">{'One tool per expservices service, exp_svc_<domain>_<method>. Read services run as [Services] ServiceUserLogin; write services only behind the write gate and when listed in [Services] AllowedWriteServices[].'|i18n( 'extension/mcp/tools' )|wash}
{if $services_enabled|not} <strong>{'[Services] Enabled is not true: no generated tool is registered.'|i18n( 'extension/mcp/tools' )}</strong>{/if}</p>
{foreach $domains as $domain}
<details class="exp-mcp-more">
    <summary id="mcp-domain-{$domain.domain|wash}"><code>{$domain.domain|wash}</code> &ndash; {'%count tools, %active registered by %profile'|i18n( 'extension/mcp/tools',, hash( '%count', $domain.count, '%active', $domain.active, '%profile', $profile ) )|wash}</summary>
    <div class="exp-mcp-table-wrap" role="region" tabindex="0" aria-labelledby="mcp-domain-{$domain.domain|wash}">
    <table class="exp-mcp-table">
        <tbody>
        {foreach $domain.tools as $row}
        <tr>
            <td class="exp-mcp-nowrap"><code>{$row.name|wash}</code></td>
            <td class="exp-mcp-nowrap">{if $row.write}<span class="a4-badge is-warn">{'Write, gated'|i18n( 'extension/mcp/tools' )}</span>{else}<span class="a4-badge is-ok">{'Read-only'|i18n( 'extension/mcp/tools' )}</span>{/if}</td>
            <td class="exp-mcp-nowrap">{if $row.active}{'registered'|i18n( 'extension/mcp/tools' )}{else}{$row.reason|wash}{/if}</td>
            <td>{$row.description|wash}</td>
        </tr>
        {/foreach}
        </tbody>
    </table>
    </div>
</details>
{/foreach}
{/if}

{include uri='design:mcp/parts/footer.tpl'}
{undef $can_console $read_count $write_count}
