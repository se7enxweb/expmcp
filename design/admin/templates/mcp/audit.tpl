{* Setup > MCP > Audit (mcp/audit): the write-ahead audit trail, newest first.
   Arguments and outcomes are client input: every value goes through |wash. *}
{include uri='design:mcp/parts/header.tpl' view='audit' title='Audit'|i18n( 'extension/mcp' )
         intro='Every write call of the MCP server, recorded before it changes anything, with its outcome; refused calls and refused sign-ins as well.'|i18n( 'extension/mcp' )}

{if $store_missing}
<div class="exp-mcp-feedback is-bad"><p>{'The audit table expmcp_audit does not exist. Install the schema of expmcp; until then every write call is refused.'|i18n( 'extension/mcp' )}</p></div>
{else}

<form method="post" action={'/mcp/audit'|ezurl} class="exp-mcp-toolbar">
    <div class="exp-mcp-field">
        <label for="mcp-audit-phase">{'Phase'|i18n( 'extension/mcp' )}</label>
        <select id="mcp-audit-phase" name="Phase">
            <option value="">{'All'|i18n( 'extension/mcp' )}</option>
            {foreach $phases as $name}
            <option value="{$name|wash}"{if eq( $current.phase, $name )} selected="selected"{/if}>{$name|wash}</option>
            {/foreach}
        </select>
    </div>
    <div class="exp-mcp-field">
        <label for="mcp-audit-user">{'User ID'|i18n( 'extension/mcp' )}</label>
        <input type="text" id="mcp-audit-user" name="User" value="{$current.user|wash}" inputmode="numeric" autocomplete="off" />
    </div>
    <div class="exp-mcp-field">
        <label for="mcp-audit-tool">{'Tool'|i18n( 'extension/mcp' )}</label>
        <input type="text" id="mcp-audit-tool" name="Tool" value="{$current.tool|wash}" autocomplete="off" spellcheck="false" />
    </div>
    <div class="exp-mcp-field">
        <label for="mcp-audit-transport">{'Transport'|i18n( 'extension/mcp' )}</label>
        <input type="text" id="mcp-audit-transport" name="Transport" value="{$current.transport|wash}" autocomplete="off" spellcheck="false" />
    </div>
    <div class="exp-mcp-field">
        <label for="mcp-audit-since">{'From (UTC)'|i18n( 'extension/mcp' )}</label>
        <input type="date" id="mcp-audit-since" name="Since" value="{$current.since|wash}" />
    </div>
    <div class="exp-mcp-field">
        <label for="mcp-audit-until">{'To (UTC)'|i18n( 'extension/mcp' )}</label>
        <input type="date" id="mcp-audit-until" name="Until" value="{$current.until|wash}" />
    </div>
    <div class="exp-mcp-field">
        <span class="exp-mcp-label">{'Unfinished'|i18n( 'extension/mcp' )}</span>
        <label class="exp-mcp-chip"><input type="checkbox" name="Unfinished" value="1"{if $unfinished} checked="checked"{/if} /><span>{'Only writes without an outcome'|i18n( 'extension/mcp' )}</span></label>
    </div>
    <div class="exp-mcp-field">
        <button type="submit" class="exp-mcp-btn exp-mcp-btn-primary" name="FilterButton" value="1">{'Show'|i18n( 'extension/mcp' )}</button>
    </div>
</form>

<div class="exp-mcp-pager">
    <p class="exp-mcp-meta" id="mcp-audit-entries">{if $total|gt( 0 )}{'Entries %first to %last of %total, newest first'|i18n( 'extension/mcp',, hash( '%first', $first, '%last', $last, '%total', $total ) )}{else}{'No entry matches.'|i18n( 'extension/mcp' )}{/if}</p>
    <div class="exp-mcp-actions exp-mcp-m-0">
        {if $prev_url}<a class="exp-mcp-btn exp-mcp-btn-small" href={$prev_url|ezurl}>{'Newer'|i18n( 'extension/mcp' )}</a>{/if}
        {if $next_url}<a class="exp-mcp-btn exp-mcp-btn-small" href={$next_url|ezurl}>{'Older'|i18n( 'extension/mcp' )}</a>{/if}
    </div>
</div>

{if $rows}
<div class="exp-mcp-table-wrap" role="region" tabindex="0" aria-labelledby="mcp-audit-entries">
<table class="exp-mcp-table">
    <thead><tr>
        <th scope="col">{'Time'|i18n( 'extension/mcp' )}</th>
        <th scope="col">{'Phase'|i18n( 'extension/mcp' )}</th>
        <th scope="col">{'Tool'|i18n( 'extension/mcp' )}</th>
        <th scope="col">{'User'|i18n( 'extension/mcp' )}</th>
        <th scope="col">{'Transport'|i18n( 'extension/mcp' )}</th>
        <th scope="col">{'Arguments'|i18n( 'extension/mcp' )}</th>
        <th scope="col">{'Outcome'|i18n( 'extension/mcp' )}</th>
    </tr></thead>
    <tbody>
    {foreach $rows as $row}
    <tr>
        <td class="exp-mcp-nowrap">{$row.created_text|wash}<br /><code>{$row.correlation|wash}</code></td>
        <td><span class="a4-badge{if eq( $row.phase, 'done' )} is-ok{elseif eq( $row.phase, 'started' )} is-info{elseif eq( $row.phase, 'failed' )} is-bad{else} is-warn{/if}">{$row.phase|wash}</span></td>
        <td><code>{$row.tool|wash}</code>{if $row.action} <code>{$row.action|wash}</code>{/if}</td>
        <td class="exp-mcp-nowrap">{$row.user_id|wash}{if $row.login} ({$row.login|wash}){/if}{if $row.token_id|gt( 0 )}<br />{'Token'|i18n( 'extension/mcp' )} {$row.token_id|wash}{/if}</td>
        <td>{$row.transport|wash}</td>
        <td><code>{$row.arguments|wash}</code></td>
        <td><code>{$row.outcome|wash}</code></td>
    </tr>
    {/foreach}
    </tbody>
</table>
</div>
{/if}
{/if}

{include uri='design:mcp/parts/footer.tpl'}
