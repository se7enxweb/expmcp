{* Setup > MCP > Dashboard (mcp/dashboard): the MCP server at a glance. *}
{def $can_console = fetch( 'user', 'has_access_to', hash( 'module', 'mcp', 'function', 'console' ) )
     $active_count = 0}
{foreach $activity as $row}{if $row.active}{set $active_count = inc( $active_count )}{/if}{/foreach}

{include uri='design:mcp/parts/header.tpl' view='dashboard' title='MCP server'|i18n( 'extension/mcp' )
         intro='expmcp lets an AI client (any MCP client) inspect this installation through the Model Context Protocol: resolved settings, content, classes, templates, roles and logs. The client starts the server itself, on this machine, for one siteaccess.'|i18n( 'extension/mcp/dashboard' )}

<section aria-labelledby="mcp-overview-title">
<h2 class="a4-sr-only" id="mcp-overview-title">{'Overview'|i18n( 'extension/mcp/dashboard' )}</h2>
<ul class="a4-figures">
    <li class="a4-figure{if $sdk.installed} is-ok{else} is-bad{/if}"><strong>{if $sdk.installed}{$sdk.server_version|wash}{else}{'Missing'|i18n( 'extension/mcp/dashboard' )}{/if}</strong><span>{$sdk.package|wash}</span></li>
    <li class="a4-figure"><strong>{$tool_counts.read}</strong><span>{'Read-only tools'|i18n( 'extension/mcp/dashboard' )}</span></li>
    <li class="a4-figure"><strong>{$tool_counts.write}</strong><span>{'Write tools (gated)'|i18n( 'extension/mcp/dashboard' )}</span></li>
    <li class="a4-figure{if $tools.services_enabled|not} is-warn{/if}"><strong>{sum( $tool_counts.generated_read, $tool_counts.generated_write )}</strong><span>{if $tools.services_enabled}{'Generated service tools'|i18n( 'extension/mcp/dashboard' )}{else}{'Generated service tools (off)'|i18n( 'extension/mcp/dashboard' )}{/if}</span></li>
    <li class="a4-figure{if $tools.error} is-bad{/if}"><strong>{$tools.profile|wash}</strong><span>{'Tool profile, %count tools'|i18n( 'extension/mcp/dashboard',, hash( '%count', sum( $tool_counts.active_read, $tool_counts.active_write ) ) )|wash}</span></li>
    <li class="a4-figure{if $allowed|count|eq( 0 )} is-bad{/if}"><strong>{$allowed|count}</strong><span>{'Allowed siteaccesses'|i18n( 'extension/mcp/dashboard' )}</span></li>
    <li class="a4-figure{if $gate.ini} is-warn{else} is-ok{/if}"><strong>{if $gate.ini}{'%met of 3'|i18n( 'extension/mcp/dashboard',, hash( '%met', cond( $gate.transport, 2, 1 ) ) )}{else}{'Closed'|i18n( 'extension/mcp/dashboard' )}{/if}</strong><span>{if $gate.ini}{'Write gate conditions met'|i18n( 'extension/mcp/dashboard' )}{else}{'Write gate'|i18n( 'extension/mcp/dashboard' )}{/if}</span></li>
    <li class="a4-figure{if $selftest}{if $selftest.passed} is-ok{else} is-bad{/if}{else} is-warn{/if}"><strong>{if $selftest}{if $selftest.passed}{'Passed'|i18n( 'extension/mcp/dashboard' )}{else}{'Failed'|i18n( 'extension/mcp/dashboard' )}{/if}{else}&ndash;{/if}</strong><span>{'Last self-test'|i18n( 'extension/mcp/dashboard' )}</span></li>
</ul>
</section>

{if $tools.error}
<div class="a4-notice is-bad" role="alert"><p>{$tools.error|wash}</p></div>
{/if}
<p class="a4-meta">{'Profile %profile (%source). Read identity of the services: %user. Personal data redacted: %redact. Role write: %role.'|i18n( 'extension/mcp/dashboard',, hash(
    '%profile', $tools.profile, '%source', $tools.source,
    '%user', cond( $tools.service_user, $tools.service_user, 'anonymous' ),
    '%redact', cond( $tools.redact, 'yes'|i18n( 'extension/mcp/dashboard' ), 'no'|i18n( 'extension/mcp/dashboard' ) ),
    '%role', cond( $tools.role_write, 'allowed'|i18n( 'extension/mcp/dashboard' ), 'refused'|i18n( 'extension/mcp/dashboard' ) ) ) )|wash}
<a href={'/mcp/tools'|ezurl}>{'Profiles and tools'|i18n( 'extension/mcp/dashboard' )}</a></p>

{if $compatibility.legacy_settings}
<div class="a4-notice is-warn">
    <p>{'These settings still come from ezmcp.ini, the settings file of the extension before it was renamed to expmcp. Rename the files to expmcp.ini.append.php; until then they are read while [Compatibility] LegacySettings is enabled.'|i18n( 'extension/mcp/dashboard' )}</p>
    <ul>
    {foreach $compatibility.legacy_settings as $legacy}
        <li><code>[{$legacy.block|wash}] {$legacy.setting|wash}</code>: <code>{$legacy.files|implode( ', ' )|wash}</code></li>
    {/foreach}
    </ul>
</div>
{/if}

<div class="a4-grid is-wide">

{* SDK and runtime *}
<section class="a4-card{if $sdk.installed|not} is-bad{/if}" aria-labelledby="mcp-sdk-title">
    <div class="a4-card-head"><h2 class="a4-h2" id="mcp-sdk-title">{'Server software'|i18n( 'extension/mcp/dashboard' )}</h2>
        {if $sdk.installed}<span class="a4-badge is-ok">{'Installed'|i18n( 'extension/mcp/dashboard' )}</span>{else}<span class="a4-badge is-bad">{'Not installed'|i18n( 'extension/mcp/dashboard' )}</span>{/if}</div>
    <div class="a4-card-body">
    <dl class="a4-facts is-rows">
        <dt>{'SDK'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd>{$sdk.package|wash} {$sdk.server_version|wash}</dd>
        <dt>{'Autoloader'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd>{if $sdk.autoload}<code>{$sdk.autoload|wash}</code> ({'%count packages'|i18n( 'extension/mcp/dashboard',, hash( '%count', $sdk.packages ) )}){else}{'None found. Run composer install in the installation root.'|i18n( 'extension/mcp/dashboard' )}{/if}</dd>
        <dt>{'Server'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd>{$transport.name|wash} {$transport.version|wash}</dd>
        <dt>{'Entry point'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd><code>{$server_script|wash}</code></dd>
        <dt>{'PHP binary'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd>{if $php_binary}<code>{$php_binary|wash}</code>{else}<span class="a4-badge is-bad">{'None found'|i18n( 'extension/mcp/dashboard' )}</span>{/if}</dd>
    </dl>
    </div>
</section>

{* Transport *}
<section class="a4-card" aria-labelledby="mcp-transport-title">
    <div class="a4-card-head"><h2 class="a4-h2" id="mcp-transport-title">{'Transport'|i18n( 'extension/mcp/dashboard' )}</h2>
        <span class="a4-badge is-info">{$transport.default|wash}</span></div>
    <div class="a4-card-body">
    <dl class="a4-facts is-rows">
        <dt>{'Default'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd><code>{$transport.default|wash}</code> &ndash; {if eq( $transport.default, 'stdio' )}{'the client starts the server and talks to it over stdin and stdout; no network port is opened.'|i18n( 'extension/mcp/dashboard' )}{else}{'streamable HTTP; keep it behind a reverse proxy that checks credentials.'|i18n( 'extension/mcp/dashboard' )}{/if}</dd>
        <dt>{'HTTP transport'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd>{if $transport.allow_http}{if $transport.http_token}{'On, with bearer token and Host/Origin check'|i18n( 'extension/mcp/dashboard' )}{else}<span class="a4-badge is-warn">{'On without a bearer token'|i18n( 'extension/mcp/dashboard' )}</span>{/if}{else}{'Off ([TransportSettings] AllowHttp=false)'|i18n( 'extension/mcp/dashboard' )}{/if}</dd>
        <dt>{'HTTP host'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd><code>{$transport.host|wash}</code></dd>
        <dt>{'HTTP port'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd><code>{$transport.port|wash}</code></dd>
        <dt>{'HTTP path'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd><code>{$transport.path|wash}</code></dd>
        <dt>{'Web endpoint'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd>{if $transport.endpoint.enabled}<span class="a4-badge is-ok">{'On'|i18n( 'extension/mcp/dashboard' )}</span>{else}<span class="a4-badge is-info">{'Off'|i18n( 'extension/mcp/dashboard' )}</span>{/if} <code>{$transport.endpoint.address|wash}</code></dd>
        <dt>{'Endpoint hosts'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd>{if $transport.endpoint.allowed_hosts}<code>{$transport.endpoint.allowed_hosts|implode( ', ' )|wash}</code>{else}{'None: every host is refused ([HttpEndpoint] AllowedHosts)'|i18n( 'extension/mcp/dashboard' )}{/if}</dd>
        <dt>{'Responses'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd>{'Plain JSON'|i18n( 'extension/mcp/dashboard' )}, {'with sessions'|i18n( 'extension/mcp/dashboard' )}</dd>
    </dl>
    </div>
</section>

{* Where it is active and allowed *}
<section class="a4-card" aria-labelledby="mcp-access-title">
    <div class="a4-card-head"><h2 class="a4-h2" id="mcp-access-title">{'Siteaccesses'|i18n( 'extension/mcp/dashboard' )}</h2></div>
    <div class="a4-card-body">
    <p class="a4-meta">{'The extension is active on %active of %total siteaccesses. The server only runs for a siteaccess on the allowlist ([Security] AllowedSiteAccesses), even for read-only tools.'|i18n( 'extension/mcp/dashboard',, hash( '%active', $active_count, '%total', $activity|count ) )|wash}</p>
    <div class="a4-table-wrap a4-mcp-mt-2" role="region" tabindex="0" aria-labelledby="mcp-access-title">
    <table class="a4-table">
        <thead><tr><th scope="col">{'Siteaccess'|i18n( 'extension/mcp/dashboard' )}</th><th scope="col">{'Extension'|i18n( 'extension/mcp/dashboard' )}</th><th scope="col">{'Allowlist'|i18n( 'extension/mcp/dashboard' )}</th></tr></thead>
        <tbody>
        {foreach $activity as $row}{if or( $row.active, $row.allowed )}
        <tr>
            <td><code>{$row.name|wash}</code>{if eq( $row.name, $current_siteaccess )} <span class="a4-badge">{'this page'|i18n( 'extension/mcp/dashboard' )}</span>{/if}</td>
            <td>{if eq( $row.how, 'global' )}<span class="a4-badge is-ok">{'Active everywhere'|i18n( 'extension/mcp/dashboard' )}</span>{elseif eq( $row.how, 'access' )}<span class="a4-badge is-ok">{'Access extension'|i18n( 'extension/mcp/dashboard' )}</span>{else}<span class="a4-badge">{'Inactive'|i18n( 'extension/mcp/dashboard' )}</span>{/if}</td>
            <td>{if $row.allowed}<span class="a4-badge is-ok">{'Allowed'|i18n( 'extension/mcp/dashboard' )}</span>{else}<span class="a4-badge">{'Not allowed'|i18n( 'extension/mcp/dashboard' )}</span>{/if}</td>
        </tr>
        {/if}{/foreach}
        </tbody>
    </table>
    </div>
    <p class="a4-meta a4-mcp-mt-2">{'Siteaccesses where the extension is inactive and that are not allowed are not listed.'|i18n( 'extension/mcp/dashboard' )}</p>
    </div>
</section>

{* Write gate *}
<section class="a4-card{if $gate.ini} is-warn{else} is-ok{/if}" aria-labelledby="mcp-gate-title">
    <div class="a4-card-head"><h2 class="a4-h2" id="mcp-gate-title">{'Write gate'|i18n( 'extension/mcp/dashboard' )}</h2>
        {if $gate.ini}<span class="a4-badge is-warn">{'Can be opened with --allow-write'|i18n( 'extension/mcp/dashboard' )}</span>{else}<span class="a4-badge is-ok">{'Closed'|i18n( 'extension/mcp/dashboard' )}</span>{/if}</div>
    <div class="a4-card-body">
    <p class="a4-meta">{'Write tools are registered only when the gate of the transport is open. Otherwise they do not exist for the client.'|i18n( 'extension/mcp/dashboard' )}</p>
    <ol class="a4-mcp-checks a4-mcp-mt-2">
        <li class="{if $gate.ini}is-ok{else}is-unmet{/if}">{'[Security] AllowWrite=true in expmcp.ini'|i18n( 'extension/mcp/dashboard' )}: <strong>{if $gate.ini}{'met'|i18n( 'extension/mcp/dashboard' )}{else}{'not met'|i18n( 'extension/mcp/dashboard' )}{/if}</strong> (<code>AllowWrite={$gate.ini_value|wash}</code>)</li>
        <li class="is-unmet">{'stdio: the --allow-write flag on the command line'|i18n( 'extension/mcp/dashboard' )}: <strong>{'given per process'|i18n( 'extension/mcp/dashboard' )}</strong>. {'This admin never passes it.'|i18n( 'extension/mcp/dashboard' )}</li>
        <li class="{if $gate.http_open}is-ok{else}is-unmet{/if}">{'http: [Security] AllowHttpWrite=true in expmcp.ini, for per-agent token callers only'|i18n( 'extension/mcp/dashboard' )}: <strong>{if $gate.http_open}{'open'|i18n( 'extension/mcp/dashboard' )}{else}{'closed'|i18n( 'extension/mcp/dashboard' )}{/if}</strong></li>
    </ol>
    <dl class="a4-facts is-rows a4-mcp-mt-3">
        <dt>{'Write account'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd>{if $gate.write_user}<code>{$gate.write_user|wash}</code> <span class="a4-meta">([Security] WriteUserLogin)</span>{else}{'none'|i18n( 'extension/mcp/dashboard' )}{/if}</dd>
        <dt>{'Audit store'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd>{if eq( $gate.audit_store, 'present' )}{'present'|i18n( 'extension/mcp/dashboard' )}{elseif eq( $gate.audit_store, 'audit store missing: writes are refused' )}<strong>{'audit store missing: writes are refused'|i18n( 'extension/mcp/dashboard' )}</strong>{elseif eq( $gate.audit_store, 'audit store missing: writes may run unrecorded' )}<strong>{'audit store missing: writes may run unrecorded'|i18n( 'extension/mcp/dashboard' )}</strong>{else}<strong>{'unknown (database not reachable)'|i18n( 'extension/mcp/dashboard' )}</strong>{/if}</dd>
    </dl>
    {if $gate.ini}
    <p class="a4-meta a4-mcp-mt-2">{'A server started from the command line with --allow-write registers the write tools and acts as the write account, within its roles and policies. Servers started by this admin (console, settings, self-test) never do.'|i18n( 'extension/mcp/dashboard' )}</p>
    {/if}
    </div>
</section>

{* Log *}
<section class="a4-card" aria-labelledby="mcp-log-title">
    <div class="a4-card-head"><h2 class="a4-h2" id="mcp-log-title">{'Log'|i18n( 'extension/mcp' )}</h2>
        {if $log.exists}<span class="a4-badge">{$log.size_text|wash}</span>{else}<span class="a4-badge is-warn">{'No log yet'|i18n( 'extension/mcp/dashboard' )}</span>{/if} {if $log.audit|gt( 0 )}<span class="a4-badge is-warn">{'%count AUDIT'|i18n( 'extension/mcp/dashboard',, hash( '%count', $log.audit ) )}</span>{/if}</div>
    <div class="a4-card-body">
    <dl class="a4-facts is-rows">
        <dt>{'File'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd><code>{$log.file|wash}</code>{if $log.writable|not} <span class="a4-badge is-warn" title="{'A server started by the web server cannot write to it; it runs, but does not log.'|i18n( 'extension/mcp/dashboard' )|wash}">{'Not writable for the web server'|i18n( 'extension/mcp/dashboard' )}</span>{/if}</dd>
        {if $log.exists}
        <dt>{'Last write'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd>{$log.mtime|l10n( 'shortdatetime' )}</dd>
        <dt>{'Entries'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd>{'%info info, %warning warnings, %error errors'|i18n( 'extension/mcp/dashboard',, hash( '%info', $log.counts.info, '%warning', $log.counts.warning, '%error', sum( $log.counts.error, $log.counts.critical, $log.counts.alert, $log.counts.emergency ) ) )}</dd>
        {/if}
    </dl>
    {if $log.recent}
    <div class="a4-mcp-logwrap a4-mcp-mt-3">
    <ul class="a4-mcp-log">
        {foreach $log.recent as $entry}
        <li class="is-{$entry.level|wash}{if $entry.audit} is-audit{/if}"><span class="a4-mcp-log-time">{$entry.time|explode( ' ' )[1]|wash}</span><span class="a4-mcp-log-level">{$entry.level|wash}</span><span class="a4-mcp-log-msg">{if $entry.audit}<strong>{$entry.message|wash}</strong>{else}{$entry.message|wash}{/if}</span></li>
        {/foreach}
    </ul>
    </div>
    {/if}
    <div class="a4-actions a4-mcp-actions"><a class="a4-btn a4-btn-small" href={'/mcp/log'|ezurl}>{'Open the log'|i18n( 'extension/mcp/dashboard' )}</a></div>
    </div>
</section>

{* Self-test *}
<section class="a4-card{if $selftest}{if $selftest.passed} is-ok{else} is-bad{/if}{/if}" aria-labelledby="mcp-selftest-title">
    <div class="a4-card-head"><h2 class="a4-h2" id="mcp-selftest-title">{'Last self-test'|i18n( 'extension/mcp/dashboard' )}</h2>
        {if $selftest}{if $selftest.passed}<span class="a4-badge is-ok">{'Passed'|i18n( 'extension/mcp/dashboard' )}</span>{else}<span class="a4-badge is-bad">{'Failed'|i18n( 'extension/mcp/dashboard' )}</span>{/if}{/if}</div>
    <div class="a4-card-body">
    {if $selftest}
    <dl class="a4-facts is-rows">
        <dt>{'When'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd>{$selftest.time|l10n( 'shortdatetime' )}</dd>
        <dt>{'Siteaccess'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd><code>{$selftest.siteaccess|wash}</code>{if is_set( $selftest.source )} <span class="a4-badge">{if eq( $selftest.source, 'cron' )}{'by the cronjob'|i18n( 'extension/mcp/dashboard' )}{elseif eq( $selftest.source, 'cli' )}{'from the command line'|i18n( 'extension/mcp/dashboard' )}{else}{'from this admin'|i18n( 'extension/mcp/dashboard' )}{/if}</span>{/if}</dd>
        <dt>{'Result'|i18n( 'extension/mcp/dashboard' )}</dt>
        <dd>{'%ok checks passed, %failed failed, in %seconds s'|i18n( 'extension/mcp/dashboard',, hash( '%ok', $selftest.ok, '%failed', $selftest.failed, '%seconds', div( $selftest.elapsed_ms, 1000 )|round ) )}</dd>
    </dl>
    {else}
    <p class="a4-meta">{'No self-test has been run from this page yet.'|i18n( 'extension/mcp/dashboard' )}</p>
    {/if}
    {if $can_console}<div class="a4-actions a4-mcp-actions"><a class="a4-btn a4-btn-small" href={'/mcp/selftest'|ezurl}>{'Run the self-test'|i18n( 'extension/mcp/dashboard' )}</a></div>{/if}
    </div>
</section>

{* Connect an MCP client *}
<section class="a4-card a4-mcp-span" aria-labelledby="mcp-connect-title">
    <div class="a4-card-head"><h2 class="a4-h2" id="mcp-connect-title">{'Connect an MCP client'|i18n( 'extension/mcp/dashboard' )}</h2></div>
    <div class="a4-card-body">
    <p class="a4-meta">{'Let your MCP client start the server with one of these commands, on this server and as a user who can read the installation. The server starts read-only over stdio and reports runtime state of the chosen siteaccess.'|i18n( 'extension/mcp/dashboard' )}</p>
    {if $connect}
    {foreach $connect as $index => $item}
    <div class="a4-mcp-command">
        <span class="a4-badge is-info">{$item.siteaccess|wash}</span>
        <code id="mcp-connect-{$index}">{$item.command|wash}</code>
        <button type="button" class="a4-btn a4-btn-small" hidden data-exp-mcp-copy="mcp-connect-{$index}" data-exp-mcp-copied="{'Copied'|i18n( 'extension/mcp' )|wash}" data-exp-mcp-copy-failed="{'Copy failed, press Ctrl+C'|i18n( 'extension/mcp' )|wash}">{'Copy'|i18n( 'extension/mcp' )}</button>
    </div>
    <div class="a4-mcp-command">
        <code id="mcp-connect-config-{$index}">{$item.config|wash}</code>
        <button type="button" class="a4-btn a4-btn-small" hidden data-exp-mcp-copy="mcp-connect-config-{$index}" data-exp-mcp-copied="{'Copied'|i18n( 'extension/mcp' )|wash}" data-exp-mcp-copy-failed="{'Copy failed, press Ctrl+C'|i18n( 'extension/mcp' )|wash}">{'Copy'|i18n( 'extension/mcp' )}</button>
    </div>
    {/foreach}
    <p class="a4-meta a4-mcp-mt-3">{'Each entry shows the command line and the same server as JSON client configuration. Where this configuration goes depends on the MCP client.'|i18n( 'extension/mcp/dashboard' )}</p>
    {if $gate.ini}
    <p class="a4-meta a4-mcp-mt-2">{'For write access, register a second server with --allow-write appended to the command. It acts as the write account %account, and every completed write is logged as an AUDIT line.'|i18n( 'extension/mcp/dashboard',, hash( '%account', cond( $gate.write_user, $gate.write_user, '-' ) ) )|wash}</p>
    {/if}
    {else}
    <div class="a4-notice is-warn"><p>{'The allowlist is empty, so the server refuses every siteaccess. Add one to [Security] AllowedSiteAccesses in settings/override/expmcp.ini.append.php.'|i18n( 'extension/mcp/dashboard' )}</p></div>
    {/if}

    <h3 class="a4-mcp-mt-3">{'What to ask'|i18n( 'extension/mcp/dashboard' )}</h3>
    <ol class="a4-mcp-asks">
        <li>{'Which file sets SiteDesign for the admin siteaccess, and what does it resolve to?'|i18n( 'extension/mcp/dashboard' )}</li>
        <li>{'Which template renders the full view of a folder, and which override wins?'|i18n( 'extension/mcp/dashboard' )}</li>
        <li>{'Describe the attributes of the article class.'|i18n( 'extension/mcp/dashboard' )}</li>
        <li>{'What is below node 2, two levels deep?'|i18n( 'extension/mcp/dashboard' )}</li>
        <li>{'Why may the Editors group not create a folder under the media library?'|i18n( 'extension/mcp/dashboard' )}</li>
        <li>{'Show the last errors in var/log/error.log.'|i18n( 'extension/mcp/dashboard' )}</li>
    </ol>
    {if $can_console}<div class="a4-actions a4-mcp-actions"><a class="a4-btn a4-btn-primary" href={'/mcp/console'|ezurl}>{'Try a tool in the console'|i18n( 'extension/mcp/dashboard' )}</a> <a class="a4-btn" href={'/mcp/tools'|ezurl}>{'All tools'|i18n( 'extension/mcp/dashboard' )}</a></div>{/if}
    </div>
</section>

</div>

{include uri='design:mcp/parts/footer.tpl'}
{undef $can_console $active_count}
