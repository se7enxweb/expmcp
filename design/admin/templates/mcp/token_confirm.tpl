{* Setup > MCP > Tokens, confirmation step of (revoke)/<id> and (rotate)/<id>.
   Input: $action (revoke|rotate), $token (allowlisted row: id, name, prefix, user_login, expires, status),
          $nonce, $reauth_mode (kernel|password), $form_token. *}
{include uri='design:mcp/parts/header.tpl' view='tokens' title='Tokens'|i18n( 'extension/mcp' )}

<section class="exp-mcp-section" aria-labelledby="mcp-token-confirm">
    <h2 class="exp-mcp-h2" id="mcp-token-confirm">{if eq( $action, 'rotate' )}{'Rotate token'|i18n( 'extension/mcp/tokens' )}{else}{'Revoke token'|i18n( 'extension/mcp/tokens' )}{/if}</h2>
    <p>{'%name (%prefix) for %user, valid until %expires.'|i18n( 'extension/mcp/tokens',, hash( '%name', $token.name, '%prefix', $token.prefix, '%user', $token.user_login, '%expires', $token.expires|l10n( 'shortdatetime' ) ) )|wash}</p>
    <div class="exp-mcp-feedback is-warn"><p>{if eq( $action, 'rotate' )}{'The current token stops working at once; a new one is issued and shown once.'|i18n( 'extension/mcp/tokens' )}{else}{'The token stops working at once. This cannot be undone.'|i18n( 'extension/mcp/tokens' )}{/if}</p></div>
    {if $form_token|not}
    <div class="exp-mcp-feedback is-warn"><p>{'Changes need the form token protection (ezformtoken), which is not active. Nothing was changed.'|i18n( 'extension/mcp/tokens' )}</p></div>
    {/if}
    <form method="post" action={'/mcp/tokens'|ezurl} class="exp-mcp-token-form" autocomplete="off">
        <input type="hidden" name="TokenID" value="{$token.id|wash}" />
        <input type="hidden" name="Nonce" value="{$nonce|wash}" />
        {if eq( $reauth_mode, 'password' )}
        <div class="exp-mcp-field">
            <label for="mcp-token-password">{'Your password'|i18n( 'extension/mcp/tokens' )}</label>
            <input type="password" id="mcp-token-password" name="McpTokenPassword" autocomplete="current-password" required="required" />
        </div>
        {/if}
        <div class="exp-mcp-field exp-mcp-field-wide">
            {if $form_token}
            {if eq( $action, 'rotate' )}
            <button type="submit" class="exp-mcp-btn exp-mcp-btn-primary" name="RotateButton" value="1">{'Rotate token'|i18n( 'extension/mcp/tokens' )}</button>
            {else}
            <button type="submit" class="exp-mcp-btn exp-mcp-btn-primary" name="RevokeButton" value="1">{'Revoke token'|i18n( 'extension/mcp/tokens' )}</button>
            {/if}
            {/if}
            <button type="submit" class="exp-mcp-btn" name="CancelButton" value="1" formnovalidate="formnovalidate">{'Cancel'|i18n( 'extension/mcp/tokens' )}</button>
        </div>
    </form>
</section>
