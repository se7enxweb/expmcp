{* Setup > MCP > Settings (mcp/settings): expmcp.ini as the server resolves it on each allowed siteaccess. *}
{include uri='design:mcp/parts/header.tpl' view='settings' title='Settings'|i18n( 'extension/mcp' )
         intro='expmcp.ini as the server itself resolves it on each allowed siteaccess, with the file every value comes from. The values are read by the server tool exp_ini_resolve, started for that siteaccess.'|i18n( 'extension/mcp/settings' )}

{if $can_run}
<form method="post" action={'/mcp/settings'|ezurl} class="a4-section">
    <div class="a4-actions">
        <button type="submit" class="a4-btn" name="RefreshButton" value="1">{'Resolve again'|i18n( 'extension/mcp/settings' )}</button>
        <span class="a4-meta">{'A result is kept for %seconds seconds, or until an INI file changes.'|i18n( 'extension/mcp/settings',, hash( '%seconds', $ttl ) )}</span>
    </div>
</form>
{else}
<div class="a4-notice is-warn"><p>{'Resolving starts the server for each siteaccess and needs the policy mcp/console. Shown is what was resolved last.'|i18n( 'extension/mcp/settings' )}</p></div>
{/if}

{if $legacy_settings}
<div class="a4-notice is-warn">
    <p>{'The values below come from expmcp.ini only. On this siteaccess these settings are still taken from an old ezmcp.ini and apply as well:'|i18n( 'extension/mcp/settings' )}</p>
    <ul>
    {foreach $legacy_settings as $legacy}
        <li><code>[{$legacy.block|wash}] {$legacy.setting|wash}</code>: <code>{$legacy.files|implode( ', ' )|wash}</code></li>
    {/foreach}
    </ul>
</div>
{/if}

{if $results|count|eq( 0 )}
<div class="a4-notice is-warn"><p>{'The allowlist is empty, so there is no siteaccess to resolve the settings for.'|i18n( 'extension/mcp/settings' )}</p></div>
{/if}

{foreach $results as $result}
<section class="a4-section" aria-labelledby="mcp-settings-{$result.siteaccess|wash}">
    <h2 class="a4-h2" id="mcp-settings-{$result.siteaccess|wash}">{'Siteaccess %siteaccess'|i18n( 'extension/mcp/settings',, hash( '%siteaccess', $result.siteaccess ) )|wash}
        {if $result.pending}<span class="a4-badge">{'Not resolved yet'|i18n( 'extension/mcp/settings' )}</span>{elseif $result.ok}<span class="a4-badge is-ok">{'Resolved'|i18n( 'extension/mcp/settings' )}</span>{else}<span class="a4-badge is-bad">{'Failed'|i18n( 'extension/mcp/settings' )}</span>{/if}
        {if $result.stale}<span class="a4-badge is-warn">{'outdated'|i18n( 'extension/mcp/settings' )}</span>{/if}
        {if $result.pending|not}<span class="a4-badge">{if $result.cached}{'kept from %time'|i18n( 'extension/mcp/settings',, hash( '%time', $result.time|l10n( 'shortdatetime' ) ) )|wash}{else}{'just now, %ms ms'|i18n( 'extension/mcp/settings',, hash( '%ms', $result.elapsed_ms ) )}{/if}</span>{/if}</h2>

    {if $result.error}<div class="a4-notice is-bad"><p>{$result.error|wash}</p></div>{/if}

    {foreach $result.blocks as $block => $data}
    <h3 class="a4-h3 a4-mcp-block-title" id="mcp-settings-{$result.siteaccess|wash}-{$block|wash}"><code>[{$block|wash}]</code></h3>
    {if $data.error}
    <div class="a4-notice is-warn"><p>{$data.error|wash}</p></div>
    {else}
    <div class="a4-table-wrap" role="region" tabindex="0" aria-labelledby="mcp-settings-{$result.siteaccess|wash}-{$block|wash}">
    <table class="a4-table">
        <thead><tr>
            <th scope="col" class="a4-mcp-col-setting">{'Setting'|i18n( 'extension/mcp/settings' )}</th>
            <th scope="col" class="a4-mcp-col-value">{'Value'|i18n( 'extension/mcp/settings' )}</th>
            <th scope="col">{'Defined in'|i18n( 'extension/mcp/settings' )}</th>
        </tr></thead>
        <tbody>
        {foreach $data.rows as $row}
        <tr>
            <td><code>{$row.name|wash}</code>{if $row.is_array}<code>[]</code>{/if}</td>
            <td>{if $row.is_array}{if $row.value|count|eq( 0 )}<span class="a4-meta">{'empty list'|i18n( 'extension/mcp/settings' )}</span>{else}{foreach $row.value as $item}<code>{$item|wash}</code>{delimiter}<br />{/delimiter}{/foreach}{/if}{elseif eq( $row.value, '' )}<span class="a4-meta">{'empty'|i18n( 'extension/mcp/settings' )}</span>{else}<code>{$row.value|wash}</code>{/if}</td>
            <td>{foreach $row.files as $file}<code>{$file|wash}</code>{delimiter}<br />{/delimiter}{/foreach}
                {if $row.note}<br /><span class="a4-meta">{$row.note|wash}</span>{/if}</td>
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
