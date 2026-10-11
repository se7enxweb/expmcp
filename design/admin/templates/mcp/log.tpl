{* Setup > MCP > Log (mcp/log): the end of the server log, newest first. *}
{include uri='design:mcp/parts/header.tpl' view='log' title='Log'|i18n( 'extension/mcp' )
         intro='What the MCP server wrote to its log, newest first. Every completed write is an AUDIT line; they are highlighted.'|i18n( 'extension/mcp/log' )}

<ul class="exp-mcp-figures">
    <li class="exp-mcp-figure"><strong>{$log.size_text|wash}</strong><span><code>{$log.file|wash}</code></span></li>
    <li class="exp-mcp-figure"><strong>{$log.counts.info}</strong><span>{'Info'|i18n( 'extension/mcp/log' )}</span></li>
    <li class="exp-mcp-figure{if $log.counts.warning|gt( 0 )} is-warn{/if}"><strong>{$log.counts.warning}</strong><span>{'Warnings'|i18n( 'extension/mcp/log' )}</span></li>
    <li class="exp-mcp-figure{if sum( $log.counts.error, $log.counts.critical, $log.counts.alert, $log.counts.emergency )|gt( 0 )} is-bad{/if}"><strong>{sum( $log.counts.error, $log.counts.critical, $log.counts.alert, $log.counts.emergency )}</strong><span>{'Errors'|i18n( 'extension/mcp/log' )}</span></li>
    <li class="exp-mcp-figure{if $log.audit|gt( 0 )} is-warn{/if}"><strong>{$log.audit}</strong><span>{'AUDIT lines'|i18n( 'extension/mcp/log' )}</span></li>
</ul>

{if $log.exists|not}
<div class="exp-mcp-feedback is-info"><p>{'The server has not written a log yet. It does so on its first start.'|i18n( 'extension/mcp/log' )}</p></div>
{elseif $log.readable|not}
<div class="exp-mcp-feedback is-bad"><p>{'The log exists but cannot be read by the web server.'|i18n( 'extension/mcp/log' )}</p></div>
{else}
{if $log.writable|not}
<div class="exp-mcp-feedback is-warn"><p>{'The web server cannot write to the log, so servers started from the console, the settings page or the self-test run without logging. A server started from the command line logs as usual.'|i18n( 'extension/mcp/log' )}</p></div>
{/if}
{if $log.truncated}
<div class="exp-mcp-feedback is-info"><p>{'The log is large; only its end is read ([AdminSettings] LogReadBytes in expmcp.ini).'|i18n( 'extension/mcp/log' )}</p></div>
{/if}

<form method="post" action={'/mcp/log'|ezurl} class="exp-mcp-toolbar">
    <fieldset class="exp-mcp-field exp-mcp-field-wide">
        <legend>{'Lowest level'|i18n( 'extension/mcp/log' )}</legend>
        <div class="exp-mcp-chips">
            {foreach $levels as $name}
            {if array( 'critical', 'alert', 'emergency' )|contains( $name )|not}
            <label class="exp-mcp-chip"><input type="radio" name="Level" value="{$name|wash}"{if eq( $level, $name )} checked="checked"{/if} /><span>{$name|wash}</span></label>
            {/if}
            {/foreach}
        </div>
    </fieldset>
    <div class="exp-mcp-field">
        <label for="mcp-log-q">{'Search'|i18n( 'extension/mcp/log' )}</label>
        <input type="search" id="mcp-log-q" name="Search" value="{$query|wash}" autocomplete="off" spellcheck="false" />
    </div>
    <div class="exp-mcp-field">
        <span class="exp-mcp-label">{'AUDIT'|i18n( 'extension/mcp/log' )}</span>
        <label class="exp-mcp-chip"><input type="checkbox" name="Audit" value="1"{if $audit_only} checked="checked"{/if} /><span>{'Only AUDIT lines'|i18n( 'extension/mcp/log' )}</span></label>
    </div>
    <div class="exp-mcp-field">
        <button type="submit" class="exp-mcp-btn exp-mcp-btn-primary" name="FilterButton" value="1">{'Show'|i18n( 'extension/mcp/log' )}</button>
    </div>
</form>

<div class="exp-mcp-pager">
    <p class="exp-mcp-meta">{if $total|gt( 0 )}{'Entries %first to %last of %total, newest first'|i18n( 'extension/mcp/log',, hash( '%first', $first, '%last', $last, '%total', $total ) )}{else}{'No entry matches.'|i18n( 'extension/mcp/log' )}{/if}</p>
    <div class="exp-mcp-actions" style="margin: 0">
        {if $prev_url}<a class="exp-mcp-btn exp-mcp-btn-small" href={$prev_url|ezurl}>{'Newer'|i18n( 'extension/mcp/log' )}</a>{/if}
        {if $next_url}<a class="exp-mcp-btn exp-mcp-btn-small" href={$next_url|ezurl}>{'Older'|i18n( 'extension/mcp/log' )}</a>{/if}
    </div>
</div>

{if $entries}
<div class="exp-mcp-logwrap">
<ul class="exp-mcp-log">
    {foreach $entries as $entry}
    <li class="is-{$entry.level|wash}{if $entry.audit} is-audit{/if}">
        <span class="exp-mcp-log-time">{$entry.time|wash}</span>
        <span class="exp-mcp-log-level">{$entry.level|wash}</span>
        <span class="exp-mcp-log-msg">{if $entry.audit}<strong>{$entry.message|wash}</strong>{else}{$entry.message|wash}{/if}
            {if $entry.context}<span class="exp-mcp-log-ctx">{$entry.context|wash}</span>{/if}
            {if $entry.extra}<span class="exp-mcp-log-extra">{$entry.extra|wash}</span>{/if}</span>
    </li>
    {/foreach}
</ul>
</div>
<div class="exp-mcp-pager">
    <span></span>
    <div class="exp-mcp-actions" style="margin: 0">
        {if $prev_url}<a class="exp-mcp-btn exp-mcp-btn-small" href={$prev_url|ezurl}>{'Newer'|i18n( 'extension/mcp/log' )}</a>{/if}
        {if $next_url}<a class="exp-mcp-btn exp-mcp-btn-small" href={$next_url|ezurl}>{'Older'|i18n( 'extension/mcp/log' )}</a>{/if}
    </div>
</div>
{/if}
{/if}

{include uri='design:mcp/parts/footer.tpl'}
