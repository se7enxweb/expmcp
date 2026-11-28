<?php
/**
 * mcp/tokens: list and issue agent tokens.
 *
 * GET lists the tokens the user may manage (policy mcp/tokens, limitation
 * Owner: Self = own account only, Any = every account) and shows the create
 * form. Viewing asks for no confirmation.
 *
 * POST CreateButton needs the form token (ezformtoken), the one-time form
 * nonce (session key ExpMcpTokenNonce, consumed on use, so a reload issues
 * nothing) and a confirmation of who the user is: the kernel's "Verify it's
 * you" where it is switched on for the group mcp, otherwise the password in
 * the form. The answer shows the full token once and is sent with
 * Cache-Control: no-store; the token goes to the template only, never into
 * the session, the log or the audit.
 *
 * (revoke)/<id> and (rotate)/<id> show a confirmation step; RevokeButton and
 * RotateButton then check ownership, the form token, who the user is and,
 * for rotate, the nonce. A rotated token's successor is shown once like a new
 * one. CancelButton returns to the list.
 */

$Module = $Params['Module'];
$http   = eZHTTPTool::instance();

$user   = eZUser::currentUser();
$scope  = expMcpTokenAdmin::ownerScope( (array)$user->hasAccessTo( 'mcp', 'tokens' ) );
if ( $scope === expMcpTokenAdmin::SCOPE_NONE )
{
    return $Module->handleError( eZError::KERNEL_ACCESS_DENIED, 'kernel' );
}

$actorId = (int)$user->attribute( 'contentobject_id' );
$ini     = expMcpAdmin::ini();
$defaultDays = (int)$ini->variable( 'TokenSettings', 'DefaultLifetimeDays' );
$maxDays     = (int)$ini->variable( 'TokenSettings', 'MaxLifetimeDays' );
$profiles    = array();
foreach ( expMcpPrincipal::profileLimitationValues() as $profile )
{
    $profiles[] = (string)$profile['name'];
}

$reauthSettings = class_exists( 'expReauth' ) ? expReauth::settings() : null;
$reauthMode     = expMcpTokenAdmin::reauthMode( $reauthSettings, array_map( 'intval', (array)$user->groups() ) );

$schemaWarning = array();
try
{
    $schemaWarning = array_values( array_intersect( array( 'expmcp_token', 'expmcp_audit' ), expMcpSchema::missingTables() ) );
}
catch ( Exception $e )
{
    eZDebug::writeError( 'expmcp: cannot read the table list: ' . $e->getMessage(), __METHOD__ );
}

$errors      = array();
$message     = '';
$newToken    = null;
$newTokenRow = null;
$form = array(
    'name'   => '',
    'user'   => $scope === expMcpTokenAdmin::SCOPE_SELF ? (string)$user->attribute( 'login' ) : '',
    'scopes' => array(),
    'days'   => '',
);

// ── POST: create ────────────────────────────────────────────────────────────

if ( $_SERVER['REQUEST_METHOD'] === 'POST' && $Module->isCurrentAction( 'Create' ) )
{
    $form['name']   = (string)$http->postVariable( 'TokenName', '' );
    $form['days']   = (string)$http->postVariable( 'TokenDays', '' );
    $posted         = $http->postVariable( 'TokenScopes', array() );
    $form['scopes'] = is_array( $posted ) ? array_values( array_map( 'strval', $posted ) ) : array();
    if ( $scope === expMcpTokenAdmin::SCOPE_ANY )
    {
        $form['user'] = trim( (string)$http->postVariable( 'TokenUser', '' ) );
    }

    $recorder = new expMcpTokenAudit();
    $stored   = $http->hasSessionVariable( 'ExpMcpTokenNonce' ) ? $http->sessionVariable( 'ExpMcpTokenNonce' ) : null;
    $nonceOk  = expMcpTokenAdmin::nonceMatches( $stored, (string)$http->postVariable( 'Nonce', '' ) );

    if ( !expMcpWriteGuard::formTokenProtects() )
    {
        $errors[] = ezpI18n::tr( 'extension/mcp/tokens', 'Changes need the form token protection (ezformtoken), which is not active. Nothing was changed.' );
    }
    elseif ( !$nonceOk )
    {
        $errors[] = ezpI18n::tr( 'extension/mcp/tokens', 'This form was already sent. No token was issued.' );
    }
    else
    {
        // One use only: a reload of this request finds no nonce.
        $http->removeSessionVariable( 'ExpMcpTokenNonce' );

        $passwordOk = null;
        if ( $reauthMode === expMcpTokenAdmin::MODE_PASSWORD )
        {
            $password   = $http->postVariable( 'McpTokenPassword', '' );
            $passwordOk = is_string( $password ) && $password !== '' && eZUser::authenticateHash(
                (string)$user->attribute( 'login' ), $password, eZUser::site(),
                $user->attribute( 'password_hash_type' ), $user->attribute( 'password_hash' ) );
        }
        $fresh = $reauthMode === expMcpTokenAdmin::MODE_KERNEL ? expReauth::isFresh( $user ) : null;

        if ( !expMcpTokenAdmin::confirmed( $reauthMode, $fresh, $passwordOk ) )
        {
            $recorder->record( 'token.reauth_refused', array(
                'outcome' => 'refused', 'reason' => 'reauth_failed', 'actor' => $actorId, 'transport' => 'admin',
                'action' => 'token.create', 'name' => $form['name'],
            ) );
            $errors[] = $reauthMode === expMcpTokenAdmin::MODE_PASSWORD
                ? ezpI18n::tr( 'extension/mcp/tokens', 'The password was wrong. No token was issued.' )
                : ezpI18n::tr( 'extension/mcp/tokens', 'Confirm who you are first. No token was issued.' );
        }
        else
        {
            $target  = $form['user'] !== '' ? eZUser::fetchByName( $form['user'] ) : null;
            $context = array(
                'user_id' => $target instanceof eZUser ? (int)$target->attribute( 'contentobject_id' ) : 0,
                'user_exists' => $target instanceof eZUser,
                'user_enabled' => $target instanceof eZUser && $target->isEnabled(),
                'user_can_use' => false, 'allowed_profiles' => array(),
                'profiles' => $profiles, 'default_days' => $defaultDays, 'max_days' => $maxDays,
            );
            if ( $target instanceof eZUser )
            {
                try
                {
                    $context['allowed_profiles'] = expMcpTokenAdmin::profilesFromAccess( (array)$target->hasAccessTo( 'mcp', 'use' ) );
                    $context['user_can_use'] = true;
                }
                catch ( InvalidArgumentException $e )
                {
                    $context['user_can_use'] = false;
                }
            }

            $answer = expMcpTokenAdmin::create( new expMcpTokenService(), $recorder, array(
                'name' => $form['name'], 'scopes' => $form['scopes'], 'days' => $form['days'],
            ), $context, $scope, $actorId, array( 'transport' => 'admin' ) );

            if ( $answer['ok'] )
            {
                $newToken    = (string)$answer['token'];
                $newTokenRow = expMcpTokenAdmin::present( (array)$answer['row'], time() );
                $form        = array( 'name' => '', 'user' => $form['user'], 'scopes' => array(), 'days' => '' );
                $message     = ezpI18n::tr( 'extension/mcp/tokens', 'The token was issued.' );
            }
            else
            {
                foreach ( $answer['errors'] as $text )
                {
                    $errors[] = ezpI18n::tr( 'extension/mcp/tokens', (string)$text );
                }
            }
        }
    }
}

// ── POST: cancel, revoke, rotate ────────────────────────────────────────────

if ( $_SERVER['REQUEST_METHOD'] === 'POST' && $Module->isCurrentAction( 'Cancel' ) )
{
    return $Module->redirectTo( '/mcp/tokens' );
}

// Asks for the password (password mode) or the kernel's fresh confirmation.
$confirmIdentity = static function () use ( $http, $user, $reauthMode ) {
    $passwordOk = null;
    if ( $reauthMode === expMcpTokenAdmin::MODE_PASSWORD )
    {
        $password   = $http->postVariable( 'McpTokenPassword', '' );
        $passwordOk = is_string( $password ) && $password !== '' && eZUser::authenticateHash(
            (string)$user->attribute( 'login' ), $password, eZUser::site(),
            $user->attribute( 'password_hash_type' ), $user->attribute( 'password_hash' ) );
    }
    $fresh = $reauthMode === expMcpTokenAdmin::MODE_KERNEL ? expReauth::isFresh( $user ) : null;
    return array( $fresh, $passwordOk );
};

if ( $_SERVER['REQUEST_METHOD'] === 'POST' && $Module->isCurrentAction( 'Revoke' ) )
{
    $tokenId  = (int)$http->postVariable( 'TokenID', 0 );
    $recorder = new expMcpTokenAudit();
    $service  = new expMcpTokenService();
    $row      = $tokenId > 0 ? $service->fetch( $tokenId ) : null;

    if ( !expMcpWriteGuard::formTokenProtects() )
    {
        $errors[] = ezpI18n::tr( 'extension/mcp/tokens', 'Changes need the form token protection (ezformtoken), which is not active. Nothing was changed.' );
    }
    elseif ( !is_array( $row ) || !expMcpTokenAdmin::canManage( $scope, $actorId, (int)$row['user_id'] ) )
    {
        $errors[] = ezpI18n::tr( 'extension/mcp/tokens', expMcpTokenAdmin::notYoursMessage() );
    }
    else
    {
        list( $fresh, $passwordOk ) = $confirmIdentity();
        if ( !expMcpTokenAdmin::confirmed( $reauthMode, $fresh, $passwordOk ) )
        {
            $recorder->record( 'token.reauth_refused', array(
                'outcome' => 'refused', 'reason' => 'reauth_failed', 'actor' => $actorId, 'transport' => 'admin',
                'action' => 'token.revoke', 'token_id' => $tokenId, 'prefix' => (string)$row['prefix'],
            ) );
            $errors[] = $reauthMode === expMcpTokenAdmin::MODE_PASSWORD
                ? ezpI18n::tr( 'extension/mcp/tokens', 'The password was wrong. Nothing was changed.' )
                : ezpI18n::tr( 'extension/mcp/tokens', 'Confirm who you are first. Nothing was changed.' );
        }
        else
        {
            $answer = expMcpTokenAdmin::revoke( $service, $recorder, $tokenId, $scope, $actorId, time(), array( 'transport' => 'admin' ) );
            if ( $answer['ok'] )
            {
                $message = ezpI18n::tr( 'extension/mcp/tokens', 'The token was revoked.' );
            }
            else
            {
                foreach ( $answer['errors'] as $text )
                {
                    $errors[] = ezpI18n::tr( 'extension/mcp/tokens', (string)$text );
                }
            }
        }
    }
}

if ( $_SERVER['REQUEST_METHOD'] === 'POST' && $Module->isCurrentAction( 'Rotate' ) )
{
    $tokenId  = (int)$http->postVariable( 'TokenID', 0 );
    $recorder = new expMcpTokenAudit();
    $service  = new expMcpTokenService();
    $row      = $tokenId > 0 ? $service->fetch( $tokenId ) : null;
    $stored   = $http->hasSessionVariable( 'ExpMcpTokenNonce' ) ? $http->sessionVariable( 'ExpMcpTokenNonce' ) : null;
    $nonceOk  = expMcpTokenAdmin::nonceMatches( $stored, (string)$http->postVariable( 'Nonce', '' ) );

    if ( !expMcpWriteGuard::formTokenProtects() )
    {
        $errors[] = ezpI18n::tr( 'extension/mcp/tokens', 'Changes need the form token protection (ezformtoken), which is not active. Nothing was changed.' );
    }
    elseif ( !is_array( $row ) || !expMcpTokenAdmin::canManage( $scope, $actorId, (int)$row['user_id'] ) )
    {
        $errors[] = ezpI18n::tr( 'extension/mcp/tokens', expMcpTokenAdmin::notYoursMessage() );
    }
    elseif ( !$nonceOk )
    {
        $errors[] = ezpI18n::tr( 'extension/mcp/tokens', 'This form was already sent. No token was issued.' );
    }
    else
    {
        // One use only: a reload of this request finds no nonce.
        $http->removeSessionVariable( 'ExpMcpTokenNonce' );

        list( $fresh, $passwordOk ) = $confirmIdentity();
        if ( !expMcpTokenAdmin::confirmed( $reauthMode, $fresh, $passwordOk ) )
        {
            $recorder->record( 'token.reauth_refused', array(
                'outcome' => 'refused', 'reason' => 'reauth_failed', 'actor' => $actorId, 'transport' => 'admin',
                'action' => 'token.rotate', 'token_id' => $tokenId, 'prefix' => (string)$row['prefix'],
            ) );
            $errors[] = $reauthMode === expMcpTokenAdmin::MODE_PASSWORD
                ? ezpI18n::tr( 'extension/mcp/tokens', 'The password was wrong. Nothing was changed.' )
                : ezpI18n::tr( 'extension/mcp/tokens', 'Confirm who you are first. Nothing was changed.' );
        }
        else
        {
            $answer = expMcpTokenAdmin::rotate( $service, $recorder, $tokenId, $scope, $actorId, time(), array( 'transport' => 'admin' ) );
            if ( $answer['ok'] )
            {
                $newToken    = (string)$answer['token'];
                $newTokenRow = expMcpTokenAdmin::present( (array)$answer['row'], time() );
                $message     = ezpI18n::tr( 'extension/mcp/tokens', 'The token was rotated; the old one no longer works.' );
            }
            else
            {
                foreach ( $answer['errors'] as $text )
                {
                    $errors[] = ezpI18n::tr( 'extension/mcp/tokens', (string)$text );
                }
            }
        }
    }
}

// ── confirmation step: (revoke)/<id>, (rotate)/<id> ─────────────────────────

$userParameters = isset( $Params['UserParameters'] ) ? (array)$Params['UserParameters'] : array();
$confirmAction  = null;
$confirmId      = 0;
foreach ( array( 'revoke', 'rotate' ) as $candidate )
{
    if ( isset( $userParameters[$candidate] ) && (int)$userParameters[$candidate] > 0 )
    {
        $confirmAction = $candidate;
        $confirmId     = (int)$userParameters[$candidate];
        break;
    }
}

if ( $confirmAction !== null && $_SERVER['REQUEST_METHOD'] !== 'POST' )
{
    $confirmRow = null;
    try
    {
        $row = ( new expMcpTokenService() )->fetch( $confirmId );
        if ( is_array( $row ) && expMcpTokenAdmin::canManage( $scope, $actorId, (int)$row['user_id'] ) )
        {
            $account = eZUser::fetch( (int)$row['user_id'] );
            $row['user_login'] = $account instanceof eZUser ? (string)$account->attribute( 'login' ) : '#' . (int)$row['user_id'];
            $confirmRow = expMcpTokenAdmin::present( $row, time() );
        }
    }
    catch ( Exception $e )
    {
        eZDebug::writeError( 'expmcp: cannot read the token: ' . $e->getMessage(), __METHOD__ );
    }

    if ( $confirmRow !== null )
    {
        $nonce = expMcpTokenAdmin::newNonce();
        $http->setSessionVariable( 'ExpMcpTokenNonce', $nonce );

        $confirmTpl = eZTemplate::factory();
        $confirmTpl->setVariable( 'action', $confirmAction );
        $confirmTpl->setVariable( 'token', $confirmRow );
        $confirmTpl->setVariable( 'nonce', $nonce );
        $confirmTpl->setVariable( 'reauth_mode', $reauthMode );
        $confirmTpl->setVariable( 'form_token', expMcpWriteGuard::formTokenProtects() );
        return $Result = expMcpAdmin::result( 'tokens', $confirmTpl->fetch( 'design:mcp/token_confirm.tpl' ),
                                              array( ezpI18n::tr( 'extension/mcp', 'Tokens' ) ) );
    }
    $errors[] = ezpI18n::tr( 'extension/mcp/tokens', expMcpTokenAdmin::notYoursMessage() );
}

// ── page ────────────────────────────────────────────────────────────────────

$tokens = array();
try
{
    $service = new expMcpTokenService();
    $rows    = $service->listTokens( $scope === expMcpTokenAdmin::SCOPE_SELF ? $actorId : null );
    $logins  = array();
    $loginOf = static function ( $id ) use ( &$logins ) {
        $id = (int)$id;
        if ( $id <= 0 )
        {
            return '';
        }
        if ( !array_key_exists( $id, $logins ) )
        {
            $account = eZUser::fetch( $id );
            $logins[$id] = $account instanceof eZUser ? (string)$account->attribute( 'login' ) : '#' . $id;
        }
        return $logins[$id];
    };
    $now = time();
    foreach ( $rows as $row )
    {
        $row['user_login']       = $loginOf( $row['user_id'] ?? 0 );
        $row['created_by_login'] = $loginOf( $row['created_by'] ?? 0 );
        $tokens[] = expMcpTokenAdmin::present( $row, $now );
    }
}
catch ( Exception $e )
{
    eZDebug::writeError( 'expmcp: cannot list the tokens: ' . $e->getMessage(), __METHOD__ );
    $errors[] = ezpI18n::tr( 'extension/mcp/tokens', 'The tokens cannot be listed.' );
}

// A fresh nonce for every rendered form.
$nonce = expMcpTokenAdmin::newNonce();
$http->setSessionVariable( 'ExpMcpTokenNonce', $nonce );

$tpl = eZTemplate::factory();
$tpl->setVariable( 'tokens', $tokens );
$tpl->setVariable( 'scope', $scope );
$tpl->setVariable( 'form', $form );
$tpl->setVariable( 'profiles', $profiles );
$tpl->setVariable( 'default_days', $defaultDays );
$tpl->setVariable( 'max_days', $maxDays );
$tpl->setVariable( 'nonce', $nonce );
$tpl->setVariable( 'reauth_mode', $reauthMode );
$tpl->setVariable( 'new_token', $newToken );
$tpl->setVariable( 'new_token_row', $newTokenRow );
$tpl->setVariable( 'errors', $errors );
$tpl->setVariable( 'message', $message );
$tpl->setVariable( 'form_token', expMcpWriteGuard::formTokenProtects() );
$tpl->setVariable( 'schema_warning', $schemaWarning );

if ( $newToken !== null )
{
    // The answer holds the token: no cache may keep it.
    header( 'Cache-Control: no-store' );
    header( 'Pragma: no-cache' );
}

$Result = expMcpAdmin::result( 'tokens', $tpl->fetch( 'design:mcp/tokens.tpl' ),
                               array( ezpI18n::tr( 'extension/mcp', 'Tokens' ) ) );
