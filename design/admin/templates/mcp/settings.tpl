{* Setup > MCP > Settings (mcp/settings): expmcp.ini as the server resolves it on each allowed siteaccess. *}
{include uri='design:mcp/parts/header.tpl' view='settings' title='Settings'|i18n( 'extension/mcp' )
         intro='expmcp.ini as the server itself resolves it on each allowed siteaccess, with the file every value comes from. The values are read by the server tool exp_ini_resolve, started for that siteaccess.'|i18n( 'extension/mcp/settings' )}

{if $can_run}
<form method="post" action={'/mcp/settings'|ezurl} class="exp-mcp-section">
    <div class="exp-mcp-actions exp-mcp-m-0">
        <button type="submit" class="exp-mcp-btn" name="RefreshButton" value="1">{'Resolve again'|i18n( 'extension/mcp/settings' )}</button>
        <span class="exp-mcp-meta">{'A result is kept for %seconds seconds, or until an INI file changes.'|i18n( 'extension/mcp/settings',, hash( '%seconds', $ttl ) )}</span>
    </div>
</form>
{else}
<div class="exp-mcp-feedback is-warn"><p>{'Resolving starts the server for each siteaccess and needs the policy mcp/console. Shown is what was resolved last.'|i18n( 'extension/mcp/settings' )}</p></div>
{/if}

{if $legacy_settings}
<div class="exp-mcp-feedback is-warn">
    <p>{'The values below come from expmcp.ini only. On this siteaccess these settings are still taken from an old ezmcp.ini and apply as well:'|i18n( 'extension/mcp/settings' )}</p>
    <ul>
    {foreach $legacy_settings as $legacy}
        <li><code>[{$legacy.block|wash}] {$legacy.setting|wash}</code>: <code>{$legacy.files|implode( ', ' )|wash}</code></li>
    {/foreach}
    </ul>
</div>
{/if}

{if $results|count|eq( 0 )}
<div class="exp-mcp-feedback is-warn"><p>{'The allowlist is empty, so there is no siteaccess to resolve the settings for.'|i18n( 'extension/mcp/settings' )}</p></div>
{/if}

{foreach $results as $result}
<section class="exp-mcp-section" aria-labelledby="mcp-settings-{$result.siteaccess|wash}">
    <h2 class="exp-mcp-h2" id="mcp-settings-{$result.siteaccess|wash}">{'Siteaccess %siteaccess'|i18n( 'extension/mcp/settings',, hash( '%siteaccess', $result.siteaccess ) )|wash}
        {if $result.pending}<span class="a4-badge">{'Not resolved yet'|i18n( 'extension/mcp/settings' )}</span>{elseif $result.ok}<span class="a4-badge is-ok">{'Resolved'|i18n( 'extension/mcp/settings' )}</span>{else}<span class="a4-badge is-bad">{'Failed'|i18n( 'extension/mcp/settings' )}</span>{/if}
        {if $result.stale}<span class="a4-badge is-warn">{'outdated'|i18n( 'extension/mcp/settings' )}</span>{/if}
        {if $result.pending|not}<span class="a4-badge">{if $result.cached}{'kept from %time'|i18n( 'extension/mcp/settings',, hash( '%time', $result.time|l10n( 'shortdatetime' ) ) )|wash}{else}{'just now, %ms ms'|i18n( 'extension/mcp/settings',, hash( '%ms', $result.elapsed_ms ) )}{/if}</span>{/if}</h2>

    {if $result.error}<div class="exp-mcp-feedback is-bad"><p>{$result.error|wash}</p></div>{/if}

    {foreach $result.blocks as $block => $data}
    <h3 class="exp-mcp-block-title" id="mcp-settings-{$result.siteaccess|wash}-{$block|wash}"><code>[{$block|wash}]</code></h3>
    {if $data.error}
    <div class="exp-mcp-feedback is-warn"><p>{$data.error|wash}</p></div>
    {else}
    <div class="exp-mcp-table-wrap" role="region" tabindex="0" aria-labelledby="mcp-settings-{$result.siteaccess|wash}-{$block|wash}">
    <table class="exp-mcp-table">
        <thead><tr>
            <th scope="col" class="exp-mcp-col-setting">{'Setting'|i18n( 'extension/mcp/settings' )}</th>
            <th scope="col" class="exp-mcp-col-value">{'Value'|i18n( 'extension/mcp/settings' )}</th>
            <th scope="col">{'Defined in'|i18n( 'extension/mcp/settings' )}</th>
        </tr></thead>
        <tbody>
        {foreach $data.rows as $row}
        <tr>
            <td><code>{$row.name|wash}</code>{if $row.is_array}<code>[]</code>{/if}</td>
            <td>{if $row.is_array}{if $row.value|count|eq( 0 )}<span class="exp-mcp-meta">{'empty list'|i18n( 'extension/mcp/settings' )}</span>{else}{foreach $row.value as $item}<code>{$item|wash}</code>{delimiter}<br />{/delimiter}{/foreach}{/if}{elseif eq( $row.value, '' )}<span class="exp-mcp-meta">{'empty'|i18n( 'extension/mcp/settings' )}</span>{else}<code>{$row.value|wash}</code>{/if}</td>
            <td>{foreach $row.files as $file}<code>{$file|wash}</code>{delimiter}<br />{/delimiter}{/foreach}
                {if $row.note}<br /><span class="exp-mcp-meta">{$row.note|wash}</span>{/if}</td>
        </tr>
        {/foreach}
        </tbody>
    </table>
    </div>
    {/if}
    {/foreach}
</section>
{/foreach}

{include uri='design:mcp/parts/footer.tpl'}
