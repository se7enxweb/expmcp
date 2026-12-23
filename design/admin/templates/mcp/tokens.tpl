{* Setup > MCP > Tokens (mcp/tokens): agent tokens, the create form and the show-once answer.
   Input: $tokens (allowlisted rows: id, user_login, name, prefix, scopes, created, expires, last_used, revoked,
          created_by_login, status), $scope (self|any), $form (name, user, scopes, days), $profiles, $default_days,
          $max_days, $nonce, $reauth_mode (kernel|password), $new_token (string or false), $new_token_row, $errors,
          $message, $form_token, $schema_warning (missing table names).
   The full token is printed only from $new_token, in the answer of the request that issued it. *}
{include uri='design:mcp/parts/header.tpl' view='tokens' title='Tokens'|i18n( 'extension/mcp' )
         intro='Agent tokens let an MCP client act as one user of this installation, with that user\'s rights and optionally fewer tools. A token is shown once, when it is issued; afterwards only its prefix is listed.'|i18n( 'extension/mcp/tokens' )}

{if $schema_warning}
<div class="a4-notice is-warn"><p>{'Tables missing: %tables. Install the schema of expmcp (ext:expmcp:schema --check).'|i18n( 'extension/mcp/tokens',, hash( '%tables', $schema_warning|implode( ', ' ) ) )|wash}</p></div>
{/if}

{if $errors}<div class="a4-notice is-bad" role="alert"><ul class="a4-mcp-token-errors">{foreach $errors as $text}<li>{$text|wash}</li>{/foreach}</ul></div>{/if}

{if $new_token}
<section class="a4-section a4-mcp-token-once" aria-labelledby="mcp-token-new">
    <div class="a4-notice is-ok" role="status">
        <h2 class="a4-h2" id="mcp-token-new">{$message|wash}</h2>
        <p>{'Copy the token now. It cannot be shown again; this page keeps only its prefix.'|i18n( 'extension/mcp/tokens' )}</p>
    </div>
    <div class="a4-mcp-command">
        <code id="mcp-token-value">{$new_token|wash}</code>
        <button type="button" class="a4-btn a4-btn-small" hidden data-exp-mcp-copy="mcp-token-value" data-exp-mcp-copied="{'Copied'|i18n( 'extension/mcp' )|wash}">{'Copy'|i18n( 'extension/mcp' )}</button>
    </div>
    {if $new_token_row}<p class="a4-meta a4-mcp-mt-2">{'%name for %user, valid until %expires.'|i18n( 'extension/mcp/tokens',, hash( '%name', $new_token_row.name, '%user', $new_token_row.user_login, '%expires', $new_token_row.expires|l10n( 'shortdatetime' ) ) )|wash}</p>{/if}
</section>
{/if}

<section class="a4-section" aria-labelledby="mcp-token-list">
    <h2 class="a4-h2" id="mcp-token-list">{if eq( $scope, 'self' )}{'Your tokens'|i18n( 'extension/mcp/tokens' )}{else}{'All tokens'|i18n( 'extension/mcp/tokens' )}{/if}</h2>
    {if $tokens}
    <div class="a4-table-wrap" role="region" tabindex="0" aria-labelledby="mcp-token-list">
    <table class="a4-table">
        <thead><tr>
            <th scope="col">{'Name'|i18n( 'extension/mcp/tokens' )}</th>
            <th scope="col">{'User'|i18n( 'extension/mcp/tokens' )}</th>
            <th scope="col">{'Prefix'|i18n( 'extension/mcp/tokens' )}</th>
            <th scope="col">{'Tool profiles'|i18n( 'extension/mcp/tokens' )}</th>
            <th scope="col">{'Created'|i18n( 'extension/mcp/tokens' )}</th>
            <th scope="col">{'Expires'|i18n( 'extension/mcp/tokens' )}</th>
            <th scope="col">{'Last used'|i18n( 'extension/mcp/tokens' )}</th>
            <th scope="col">{'Status'|i18n( 'extension/mcp/tokens' )}</th>
            <th scope="col">{'Actions'|i18n( 'extension/mcp/tokens' )}</th>
        </tr></thead>
        <tbody>
        {foreach $tokens as $t}
        <tr>
            <td>{$t.name|wash}</td>
            <td>{$t.user_login|wash}</td>
            <td class="a4-nowrap"><code>{$t.prefix|wash}</code></td>
            <td>{if $t.scopes}{$t.scopes|implode( ', ' )|wash}{else}{'all allowed'|i18n( 'extension/mcp/tokens' )}{/if}</td>
            <td class="a4-nowrap">{$t.created|l10n( 'shortdatetime' )}{if $t.created_by_login} <span class="a4-meta">({$t.created_by_login|wash})</span>{/if}</td>
            <td class="a4-nowrap">{$t.expires|l10n( 'shortdatetime' )}</td>
            <td class="a4-nowrap">{if $t.last_used}{$t.last_used|l10n( 'shortdatetime' )}{else}{'never'|i18n( 'extension/mcp/tokens' )}{/if}</td>
            <td>{if eq( $t.status, 'active' )}<span class="a4-badge is-ok">{'active'|i18n( 'extension/mcp/tokens' )}</span>{elseif eq( $t.status, 'expired' )}<span class="a4-badge is-warn">{'expired'|i18n( 'extension/mcp/tokens' )}</span>{else}<span class="a4-badge is-bad">{'revoked'|i18n( 'extension/mcp/tokens' )}</span>{/if}</td>
            <td class="a4-nowrap">{if and( eq( $t.status, 'active' ), $form_token )}<a href={concat( '/mcp/tokens/(rotate)/', $t.id )|ezurl}>{'Rotate…'|i18n( 'extension/mcp/tokens' )}</a> · <a href={concat( '/mcp/tokens/(revoke)/', $t.id )|ezurl}>{'Revoke…'|i18n( 'extension/mcp/tokens' )}</a>{/if}</td>
        </tr>
        {/foreach}
        </tbody>
    </table>
    </div>
    {else}
    <p class="a4-empty">{'No tokens yet.'|i18n( 'extension/mcp/tokens' )}</p>
    {/if}
</section>

<section class="a4-section" aria-labelledby="mcp-token-create">
    <h2 class="a4-h2" id="mcp-token-create">{'Issue a token'|i18n( 'extension/mcp/tokens' )}</h2>
    {if $form_token|not}
    <div class="a4-notice is-warn"><p>{'Changes need the form token protection (ezformtoken), which is not active. Nothing was changed.'|i18n( 'extension/mcp/tokens' )}</p></div>
    {else}
    <form method="post" action={'/mcp/tokens'|ezurl} class="a4-mcp-token-form" autocomplete="off">
        <input type="hidden" name="Nonce" value="{$nonce|wash}" />
        <div class="a4-field">
            <label for="mcp-token-name">{'Name'|i18n( 'extension/mcp/tokens' )}</label>
            <input type="text" id="mcp-token-name" name="TokenName" value="{$form.name|wash}" maxlength="100" required="required" />
        </div>
        <div class="a4-field">
            <label for="mcp-token-user">{'User login'|i18n( 'extension/mcp/tokens' )}</label>
            {if eq( $scope, 'any' )}
            <input type="text" id="mcp-token-user" name="TokenUser" value="{$form.user|wash}" required="required" spellcheck="false" />
            {else}
            <input type="text" id="mcp-token-user" value="{$form.user|wash}" readonly="readonly" />
            <span class="a4-meta">{'You may issue tokens for your own account only.'|i18n( 'extension/mcp/tokens' )}</span>
            {/if}
        </div>
        <div class="a4-field">
            <label for="mcp-token-days">{'Lifetime in days'|i18n( 'extension/mcp/tokens' )}</label>
            <input type="number" id="mcp-token-days" name="TokenDays" value="{$form.days|wash}" min="1" max="{$max_days|wash}" placeholder="{$default_days|wash}" />
            <span class="a4-meta">{'Empty: %default days; at most %max.'|i18n( 'extension/mcp/tokens',, hash( '%default', $default_days, '%max', $max_days ) )|wash}</span>
        </div>
        {if $profiles}
        <fieldset class="a4-field a4-field-wide">
            <legend>{'Tool profiles'|i18n( 'extension/mcp/tokens' )}</legend>
            {foreach $profiles as $profile}
            <label class="a4-mcp-token-check"><input type="checkbox" name="TokenScopes[]" value="{$profile|wash}"{if $form.scopes|contains( $profile )} checked="checked"{/if} /> {$profile|wash}</label>
            {/foreach}
            <span class="a4-meta">{'None checked: every tool the user\'s mcp/use policies allow.'|i18n( 'extension/mcp/tokens' )}</span>
        </fieldset>
        {/if}
        {if eq( $reauth_mode, 'password' )}
        <div class="a4-field">
            <label for="mcp-token-password">{'Your password'|i18n( 'extension/mcp/tokens' )}</label>
            <input type="password" id="mcp-token-password" name="McpTokenPassword" autocomplete="current-password" required="required" />
            <span class="a4-meta">{'Every change asks for it again.'|i18n( 'extension/mcp/tokens' )}</span>
        </div>
        {/if}
        <div class="a4-field a4-field-wide">
            <button type="submit" class="a4-btn a4-btn-primary" name="CreateButton" value="1">{'Issue token'|i18n( 'extension/mcp/tokens' )}</button>
        </div>
    </form>
    {/if}
</section>
