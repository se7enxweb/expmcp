{* Setup > MCP > Self-test (mcp/selftest): runs tests/probe_stdio.php for one allowed siteaccess. *}
{include uri='design:mcp/parts/header.tpl' view='selftest' title='Self-test'|i18n( 'extension/mcp' )
         intro='Runs the protocol probe of the extension (tests/probe_stdio.php) against the live kernel: it starts the server read-only and checks it against the tool contract tests/acceptance-cases.json: the handshake, the registered tools, every case of the contract and that the write gate is closed. Tools the contract excludes from positive cases are listed as skipped, with the reason. It takes a few seconds and runs at low priority.'|i18n( 'extension/mcp/selftest' )}

{if $error}<div class="a4-notice is-bad" role="alert"><p>{$error|wash}</p></div>{/if}

{if $allowed}
<form method="post" action={'/mcp/selftest'|ezurl} class="a4-filterbar">
    <div class="a4-field">
        <label for="mcp-selftest-sa">{'Siteaccess'|i18n( 'extension/mcp' )}</label>
        <select id="mcp-selftest-sa" name="SiteAccess">
            {foreach $allowed as $name}<option value="{$name|wash}"{if eq( $name, $siteaccess )} selected="selected"{/if}>{$name|wash}</option>{/foreach}
        </select>
    </div>
    <div class="a4-field">
        <button type="submit" class="a4-btn a4-btn-primary" name="RunButton" value="1">{'Run the self-test'|i18n( 'extension/mcp/selftest' )}</button>
    </div>
</form>
{else}
<div class="a4-notice is-warn"><p>{'The allowlist is empty, so there is no siteaccess to test.'|i18n( 'extension/mcp/selftest' )}</p></div>
{/if}

{def $shown = cond( $result, $result, $last, $last, false() )}
{if $shown}
<section class="a4-section" aria-labelledby="mcp-selftest-result">
    <h2 class="a4-h2" id="mcp-selftest-result">{if $result}{'Result'|i18n( 'extension/mcp/selftest' )}{else}{'Last result'|i18n( 'extension/mcp/selftest' )}{/if}
        {if $shown.passed}<span class="a4-badge is-ok">{'Passed'|i18n( 'extension/mcp/selftest' )}</span>{else}<span class="a4-badge is-bad">{'Failed'|i18n( 'extension/mcp/selftest' )}</span>{/if}
        {if $shown.timed_out}<span class="a4-badge is-bad">{'Timed out'|i18n( 'extension/mcp/selftest' )}</span>{/if}</h2>
    <ul class="a4-figures">
        <li class="a4-figure is-ok"><strong>{$shown.ok}</strong><span>{'Checks passed'|i18n( 'extension/mcp/selftest' )}</span></li>
        <li class="a4-figure{if $shown.failed|gt( 0 )} is-bad{/if}"><strong>{$shown.failed}</strong><span>{'Checks failed'|i18n( 'extension/mcp/selftest' )}</span></li>
        <li class="a4-figure"><strong>{cond( is_set( $shown.skipped ), $shown.skipped, 0 )}</strong><span>{'Checks skipped'|i18n( 'extension/mcp/selftest' )}</span></li>
        <li class="a4-figure"><strong>{div( $shown.elapsed_ms, 1000 )|l10n( 'number' )} s</strong><span>{'Duration'|i18n( 'extension/mcp/selftest' )}</span></li>
        <li class="a4-figure"><strong>{$shown.siteaccess|wash}</strong><span>{$shown.time|l10n( 'shortdatetime' )}</span></li>
    </ul>
    {if $shown.error}<div class="a4-notice is-bad"><p>{$shown.error|wash}</p></div>{/if}
    {if $shown.lines}
    <ul class="a4-mcp-probe">
        {foreach $shown.lines as $line}<li class="is-{$line.kind|wash}">{$line.text|wash}</li>{/foreach}
    </ul>
    {/if}
    <p class="a4-meta a4-mcp-mt-2">{'Exit code: %code'|i18n( 'extension/mcp/selftest',, hash( '%code', cond( or( is_null( $shown.exit_code ), lt( $shown.exit_code, 0 ) ), '-', $shown.exit_code ) ) )}</p>
</section>
{else}
<p class="a4-empty">{'No self-test has been run from this page yet.'|i18n( 'extension/mcp/dashboard' )}</p>
{/if}
{undef $shown}

{include uri='design:mcp/parts/footer.tpl'}
