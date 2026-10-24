{* Setup > MCP > Console (mcp/console): runs one read-only tool on one allowed siteaccess through the real server
   over stdio and shows the JSON it returns. Write tools are never offered. *}
{include uri='design:mcp/parts/header.tpl' view='console' title='Console'|i18n( 'extension/mcp' )
         intro='Run a read-only tool exactly as an AI client would: the server is started for the chosen siteaccess, answers the handshake and one tools/call, and stops again. Write tools are not available here; the server is started without --allow-write.'|i18n( 'extension/mcp/console' )}

{if $error}<div class="a4-notice is-bad" role="alert"><p>{$error|wash}</p></div>{/if}

{if $allowed|count|eq( 0 )}
<div class="a4-notice is-warn"><p>{'The allowlist is empty, so the server refuses every siteaccess.'|i18n( 'extension/mcp/console' )}</p></div>
{/if}

<section class="a4-section" aria-labelledby="mcp-console-tools">
    <h2 class="a4-h2" id="mcp-console-tools">{'Tool'|i18n( 'extension/mcp/console' )}</h2>
    <ul class="a4-tabs a4-mcp-tool-pick">
        {foreach $tools as $item}
        <li><a href={concat( '/mcp/console/(tool)/', $item.name, '/(siteaccess)/', $siteaccess )|ezurl}{if eq( $item.name, $tool_name )} class="current" aria-current="true"{/if}><code>{$item.name|wash}</code></a></li>
        {/foreach}
    </ul>
</section>

{if $tool}
<form method="post" action={'/mcp/console'|ezurl} class="a4-section">
<input type="hidden" name="Tool" value="{$tool_name|wash}" />

<div class="a4-card">
    <div class="a4-card-head">
        <h2 class="a4-h2"><code>{$tool.name|wash}</code></h2> <span class="a4-badge is-ok">{'Read-only'|i18n( 'extension/mcp/tools' )}</span>
        <p>{$tool.description|wash}</p>
    </div>

    <div class="a4-filterbar is-plain">
        <div class="a4-field">
            <label for="mcp-console-sa">{'Siteaccess'|i18n( 'extension/mcp' )}</label>
            <select id="mcp-console-sa" name="SiteAccess">
                {foreach $allowed as $name}<option value="{$name|wash}"{if eq( $name, $siteaccess )} selected="selected"{/if}>{$name|wash}</option>{/foreach}
            </select>
        </div>
        <fieldset class="a4-field">
            <legend>{'Arguments from'|i18n( 'extension/mcp/console' )}</legend>
            <div class="a4-chips">
                <label class="a4-chip"><input type="radio" name="Mode" value="form"{if eq( $mode, 'form' )} checked="checked"{/if} /><span>{'The fields'|i18n( 'extension/mcp/console' )}</span></label>
                <label class="a4-chip"><input type="radio" name="Mode" value="json"{if eq( $mode, 'json' )} checked="checked"{/if} /><span>{'JSON'|i18n( 'extension/mcp/console' )}</span></label>
            </div>
        </fieldset>
    </div>

    {if $tool.properties}
    <div class="a4-filterbar is-soft" id="mcp-console-fields">
        {foreach $tool.properties as $property}
        {def $value = cond( is_set( $fields[$property.name] ), $fields[$property.name], '' )
             $field_id = concat( 'mcp-arg-', $property.name )}
        <div class="a4-field{if array( 'json', 'list' )|contains( $property.input )} a4-field-wide{/if}">
            <label for="{$field_id|wash}"><code>{$property.name|wash}</code> <span class="a4-meta">{$property.type_label|wash}{if $property.required}, {'required'|i18n( 'extension/mcp/tools' )}{/if}</span></label>
            {switch match=$property.input}
            {case match='select'}
            <select id="{$field_id|wash}" name="Arg[{$property.name|wash}]">
                <option value="">{'(not set)'|i18n( 'extension/mcp/console' )}</option>
                {foreach $property.enum as $option}<option value="{$option|wash}"{if eq( $option, $value )} selected="selected"{/if}>{$option|wash}</option>{/foreach}
            </select>
            {/case}
            {case match='boolean'}
            <select id="{$field_id|wash}" name="Arg[{$property.name|wash}]">
                <option value="">{'(not set)'|i18n( 'extension/mcp/console' )}</option>
                <option value="true"{if eq( $value, 'true' )} selected="selected"{/if}>true</option>
                <option value="false"{if eq( $value, 'false' )} selected="selected"{/if}>false</option>
            </select>
            {/case}
            {case match='number'}
            <input type="number" id="{$field_id|wash}" name="Arg[{$property.name|wash}]" value="{$value|wash}" step="{if eq( $property.type, 'integer' )}1{else}any{/if}" />
            {/case}
            {case match='json'}
            <textarea id="{$field_id|wash}" name="Arg[{$property.name|wash}]" rows="3" spellcheck="false">{$value|wash}</textarea>
            {/case}
            {case}
            <input type="text" id="{$field_id|wash}" name="Arg[{$property.name|wash}]" value="{$value|wash}" spellcheck="false" autocomplete="off" />
            {/case}
            {/switch}
            {if $property.description}<span class="a4-help">{$property.description|wash}{if eq( $property.input, 'list' )} {'Separate values with commas, or write a JSON list.'|i18n( 'extension/mcp/console' )}{/if}</span>{/if}
            {if is_set( $field_errors[$property.name] )}<span class="a4-field-error">{$field_errors[$property.name]|wash}</span>{/if}
        </div>
        {undef $value $field_id}
        {/foreach}
    </div>
    {else}
    <p class="a4-meta a4-mcp-mt-3">{'This tool takes no arguments.'|i18n( 'extension/mcp/console' )}</p>
    {/if}

    <div class="a4-field a4-mcp-mt-3">
        <label for="mcp-console-json">{'Arguments as JSON (used when JSON is chosen above)'|i18n( 'extension/mcp/console' )}</label>
        <textarea id="mcp-console-json" name="ArgumentsJson" rows="5" spellcheck="false">{$json_text|wash}</textarea>
    </div>

    <div class="a4-actions a4-mcp-actions">
        <button type="submit" class="a4-btn a4-btn-primary" name="RunButton" value="1"{if $allowed|count|eq( 0 )} disabled="disabled"{/if}>{'Run %tool'|i18n( 'extension/mcp/console',, hash( '%tool', $tool.name ) )|wash}</button>
        <span class="a4-meta">{'Stops after %seconds seconds.'|i18n( 'extension/mcp/console',, hash( '%seconds', $timeout ) )}</span>
    </div>
</div>
</form>
{/if}

{if $call}
<section class="a4-section" aria-labelledby="mcp-console-result" id="result">
    <h2 class="a4-h2" id="mcp-console-result">{'Result'|i18n( 'extension/mcp/console' )}
        {if $call.ok|not}<span class="a4-badge is-bad">{'No answer'|i18n( 'extension/mcp/console' )}</span>
        {elseif $call.is_error}<span class="a4-badge is-bad">{'Tool error'|i18n( 'extension/mcp/console' )}</span>
        {else}<span class="a4-badge is-ok">{'OK'|i18n( 'extension/mcp/console' )}</span>{/if}
        <span class="a4-badge is-info">{$call.siteaccess|wash}</span></h2>
    <ul class="a4-figures">
        <li class="a4-figure"><strong>{$call.call_ms} ms</strong><span>{'tools/call'|i18n( 'extension/mcp/console' )}</span></li>
        <li class="a4-figure"><strong>{$call.total_ms} ms</strong><span>{'Start to stop'|i18n( 'extension/mcp/console' )}</span></li>
        <li class="a4-figure"><strong>{$call.result_size|wash}</strong><span>{'Answer'|i18n( 'extension/mcp/console' )}</span></li>
        {if $call.server}<li class="a4-figure"><strong>{$call.tool_count}</strong><span>{'Tools registered'|i18n( 'extension/mcp/console' )}</span></li>{/if}
    </ul>
    {if $call.error}<div class="a4-notice is-bad"><p>{$call.error|wash}</p></div>{/if}
    {if $call.result}
    <div class="a4-actions">
        <button type="button" class="a4-btn a4-btn-small" hidden data-exp-mcp-copy="mcp-console-output" data-exp-mcp-copied="{'Copied'|i18n( 'extension/mcp' )|wash}" data-exp-mcp-copy-failed="{'Copy failed, press Ctrl+C'|i18n( 'extension/mcp' )|wash}">{'Copy the result'|i18n( 'extension/mcp/console' )}</button>
        {if is_set( $call.truncated )}<span class="a4-meta">{'The answer is long; only its beginning is shown.'|i18n( 'extension/mcp/console' )}</span>{/if}
    </div>
    <pre class="a4-pre" id="mcp-console-output">{$call.result|wash}</pre>
    {/if}
    <details class="a4-fold">
        <summary>{'Request and process'|i18n( 'extension/mcp/console' )}</summary>
    <div class="a4-fold-body">
        {if $call.server}<p class="a4-meta">{'Server %name %version, protocol %protocol'|i18n( 'extension/mcp/console',, hash( '%name', $call.server.name, '%version', $call.server.version, '%protocol', $call.server.protocolVersion ) )|wash}</p>{/if}
        <p class="a4-meta a4-mcp-mt-1">{'Command'|i18n( 'extension/mcp/console' )}: <code>{$call.command|wash}</code></p>
        {if $call.request}<pre class="a4-pre a4-mcp-short">{$call.request|wash}</pre>{/if}
        {if $call.stderr}<p class="a4-meta a4-mcp-mt-2">{'Standard error'|i18n( 'extension/mcp/console' )}</p><pre class="a4-pre a4-mcp-short">{$call.stderr|wash}</pre>{/if}
    </div>
    </details>
</section>
{/if}

{include uri='design:mcp/parts/footer.tpl'}
