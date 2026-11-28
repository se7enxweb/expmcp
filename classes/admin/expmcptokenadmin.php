<?php
/**
 * Decisions shared by the token view and the token command line scripts:
 * who may manage which tokens, how a change is confirmed, input validation,
 * the list row shown to people, the show-once nonce, the sequence
 * validate -> service -> audit record, and the token file.
 *
 * Kernel-free: the token service and the audit recorder are passed in, the
 * caller reads users, policies and settings and hands them over as arrays.
 * The full token only ever leaves through the return value of create() and
 * rotate(); recorder facts carry the prefix at most.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
class expMcpTokenAdmin
{
    const SCOPE_ANY  = 'any';
    const SCOPE_SELF = 'self';
    const SCOPE_NONE = 'none';

    const MODE_KERNEL   = 'kernel';
    const MODE_PASSWORD = 'password';

    /** Owner limitation values of the policy mcp/tokens. */
    const OWNER_SELF = '1';
    const OWNER_ANY  = '2';

    /** Name of the "Verify it's you" group shipped with expmcp. */
    const REAUTH_GROUP = 'mcp';

    const NAME_MAX = 100;

    /** Keys of a list row that may reach a template or the command line. */
    const PRESENT_KEYS = array(
        'id', 'user_id', 'user_login', 'name', 'prefix', 'scopes', 'created', 'expires',
        'last_used', 'revoked', 'created_by', 'created_by_login',
    );

    /**
     * @param array $access result of hasAccessTo( 'mcp', 'tokens' )
     * @return string any, self or none
     */
    public static function ownerScope( array $access )
    {
        $word = isset( $access['accessWord'] ) ? $access['accessWord'] : 'no';
        if ( $word === 'yes' )
        {
            return self::SCOPE_ANY;
        }
        if ( $word !== 'limited' || empty( $access['policies'] ) )
        {
            return self::SCOPE_NONE;
        }
        $scope = self::SCOPE_NONE;
        foreach ( (array)$access['policies'] as $policy )
        {
            if ( !is_array( $policy ) )
            {
                continue;
            }
            // A policy without the Owner limitation is unlimited.
            if ( !isset( $policy['Owner'] ) )
            {
                return self::SCOPE_ANY;
            }
            $values = array_map( 'strval', (array)$policy['Owner'] );
            if ( in_array( self::OWNER_ANY, $values, true ) )
            {
                return self::SCOPE_ANY;
            }
            if ( in_array( self::OWNER_SELF, $values, true ) )
            {
                $scope = self::SCOPE_SELF;
            }
        }
        return $scope;
    }

    /**
     * @return bool whether a manager with $scope may act on a token of $tokenUserId
     */
    public static function canManage( $scope, $actorId, $tokenUserId )
    {
        if ( $scope === self::SCOPE_ANY )
        {
            return true;
        }
        return $scope === self::SCOPE_SELF && (int)$actorId > 0 && (int)$actorId === (int)$tokenUserId;
    }

    /**
     * The tool profiles a user's mcp/use policies allow, read as the token
     * service reads them when it verifies a token.
     *
     * @param array $access result of the user's access to mcp/use
     * @return string[]|null null for every profile
     * @throws InvalidArgumentException when the user does not hold mcp/use
     */
    public static function profilesFromAccess( array $access )
    {
        $word = isset( $access['accessWord'] ) ? $access['accessWord'] : 'no';
        if ( $word === 'yes' )
        {
            return null;
        }
        if ( $word !== 'limited' || empty( $access['policies'] ) )
        {
            throw new InvalidArgumentException( 'The user may not use the MCP server (no mcp/use policy).' );
        }
        $profiles = array();
        foreach ( (array)$access['policies'] as $policy )
        {
            if ( !is_array( $policy ) )
            {
                throw new InvalidArgumentException( 'The user may not use the MCP server (no mcp/use policy).' );
            }
            if ( !isset( $policy['Profile'] ) )
            {
                return null;
            }
            foreach ( (array)$policy['Profile'] as $profile )
            {
                $profiles[(string)$profile] = (string)$profile;
            }
        }
        return array_values( $profiles );
    }

    /**
     * @param array|null $settings expReauth::settings(), null where the kernel has no "Verify it's you"
     * @param int[] $userGroupIds groups the acting user belongs to
     * @return string kernel or password
     */
    public static function reauthMode( $settings, array $userGroupIds )
    {
        if ( !is_array( $settings ) || empty( $settings['enabled'] ) )
        {
            return self::MODE_PASSWORD;
        }
        $group = isset( $settings['groups'][self::REAUTH_GROUP] ) ? $settings['groups'][self::REAUTH_GROUP] : null;
        if ( !is_array( $group ) || empty( $group['enabled'] ) )
        {
            return self::MODE_PASSWORD;
        }
        $limit = isset( $group['user_groups'] ) ? array_map( 'intval', (array)$group['user_groups'] ) : array();
        if ( $limit && !array_intersect( $limit, array_map( 'intval', $userGroupIds ) ) )
        {
            return self::MODE_PASSWORD;
        }
        return self::MODE_KERNEL;
    }

    /**
     * @param bool|null $fresh expReauth::isFresh() in kernel mode
     * @param bool|null $passwordOk result of the password check in password mode
     */
    public static function confirmed( $mode, $fresh, $passwordOk )
    {
        if ( $mode === self::MODE_KERNEL )
        {
            return $fresh === true;
        }
        if ( $mode === self::MODE_PASSWORD )
        {
            return $passwordOk === true;
        }
        return false;
    }

    /**
     * @param array $input name, scopes (comma list or array), days
     * @param array $context user_exists, user_enabled, user_can_use, profiles (defined profile names),
     *                       allowed_profiles (null for every profile), default_days, max_days
     * @return array errors (string[]), values (name, scopes, days)
     */
    public static function validateCreate( array $input, array $context )
    {
        $errors = array();

        $name = trim( (string)( isset( $input['name'] ) ? $input['name'] : '' ) );
        $length = mb_strlen( $name, 'UTF-8' );
        if ( $length < 1 || $length > self::NAME_MAX )
        {
            $errors[] = 'The token name must have 1 to ' . self::NAME_MAX . ' characters.';
        }
        elseif ( preg_match( '/[\x00-\x1F\x7F]/u', $name ) )
        {
            $errors[] = 'The token name must not contain control characters.';
        }

        $raw = isset( $input['scopes'] ) ? $input['scopes'] : array();
        $raw = is_array( $raw ) ? $raw : explode( ',', (string)$raw );
        $scopes = array();
        foreach ( $raw as $scope )
        {
            $scope = trim( (string)$scope );
            if ( $scope !== '' )
            {
                $scopes[$scope] = $scope;
            }
        }
        $scopes = array_values( $scopes );
        $defined = isset( $context['profiles'] ) ? array_map( 'strval', (array)$context['profiles'] ) : array();
        $allowed = array_key_exists( 'allowed_profiles', $context ) ? $context['allowed_profiles'] : null;
        foreach ( $scopes as $scope )
        {
            if ( !in_array( $scope, $defined, true ) )
            {
                $errors[] = 'Unknown tool profile "' . $scope . '".';
            }
            elseif ( is_array( $allowed ) && !in_array( $scope, array_map( 'strval', $allowed ), true ) )
            {
                $errors[] = 'The tool profile "' . $scope . '" is not allowed by the user\'s mcp/use policies.';
            }
        }

        $max = isset( $context['max_days'] ) ? (int)$context['max_days'] : 365;
        $daysRaw = trim( (string)( isset( $input['days'] ) ? $input['days'] : '' ) );
        $days = isset( $context['default_days'] ) ? (int)$context['default_days'] : 90;
        if ( $daysRaw !== '' )
        {
            if ( !ctype_digit( $daysRaw ) || (int)$daysRaw < 1 || (int)$daysRaw > $max )
            {
                $errors[] = 'The lifetime must be a whole number of days from 1 to ' . $max . '.';
            }
            else
            {
                $days = (int)$daysRaw;
            }
        }

        if ( empty( $context['user_exists'] ) )
        {
            $errors[] = 'There is no such user.';
        }
        elseif ( empty( $context['user_enabled'] ) )
        {
            $errors[] = 'The user is disabled.';
        }
        elseif ( empty( $context['user_can_use'] ) )
        {
            $errors[] = 'The user may not use the MCP server (no mcp/use policy).';
        }

        return array( 'errors' => $errors, 'values' => array( 'name' => $name, 'scopes' => $scopes, 'days' => $days ) );
    }

    /**
     * A list row with allowlisted keys only, plus its status.
     *
     * @return array
     */
    public static function present( array $row, $now )
    {
        $out = array();
        foreach ( self::PRESENT_KEYS as $key )
        {
            if ( array_key_exists( $key, $row ) )
            {
                $out[$key] = $row[$key];
            }
        }
        $out['status'] = self::status( $row, $now );
        return $out;
    }

    /** @return string active, expired or revoked */
    public static function status( array $row, $now )
    {
        if ( !empty( $row['revoked'] ) && (int)$row['revoked'] > 0 )
        {
            return 'revoked';
        }
        if ( isset( $row['expires'] ) && (int)$row['expires'] <= (int)$now )
        {
            return 'expired';
        }
        return 'active';
    }

    /** @return string a fresh form nonce (hex) */
    public static function newNonce()
    {
        return bin2hex( random_bytes( 16 ) );
    }

    /** @return bool whether the posted nonce is the stored one; empty values never match */
    public static function nonceMatches( $stored, $posted )
    {
        if ( !is_string( $stored ) || !is_string( $posted ) || $stored === '' )
        {
            return false;
        }
        return hash_equals( $stored, $posted );
    }

    /**
     * Validates, issues through the service and records the outcome.
     *
     * @param object $service create( userId, name, ?days, scopes, createdBy )
     * @param object $recorder record( action, facts )
     * @param array $context validateCreate() context plus user_id (the token's user)
     * @param array $extraFacts added to the audit facts (e.g. os_user)
     * @return array ok, errors, token, row
     */
    public static function create( $service, $recorder, array $input, array $context, $scope, $actorId, array $extraFacts = array() )
    {
        $userId = isset( $context['user_id'] ) ? (int)$context['user_id'] : 0;
        if ( !self::canManage( $scope, $actorId, $userId ) )
        {
            return self::result( false, array( self::notYoursMessage() ) );
        }
        $check = self::validateCreate( $input, $context );
        if ( $check['errors'] )
        {
            return self::result( false, $check['errors'] );
        }
        $values = $check['values'];
        $facts = $extraFacts + array(
            'actor' => (int)$actorId, 'token_user' => $userId, 'name' => $values['name'],
            'scopes' => $values['scopes'], 'days' => $values['days'],
        );
        try
        {
            $issued = $service->create( $userId, $values['name'], $values['days'], $values['scopes'], (int)$actorId );
        }
        catch ( Exception $e )
        {
            self::record( $recorder, 'token.create', $facts + array( 'outcome' => 'refused', 'reason' => $e->getMessage() ) );
            return self::result( false, array( $e->getMessage() ) );
        }
        $row = $issued['row'];
        self::record( $recorder, 'token.create', $facts + array(
            'outcome' => 'done', 'prefix' => (string)$row['prefix'], 'token_id' => (int)$row['id'],
        ) );
        return self::result( true, array(), $issued['token'], $row );
    }

    /**
     * Rotates an active token the manager may act on.
     *
     * @return array ok, errors, token, row
     */
    public static function rotate( $service, $recorder, $id, $scope, $actorId, $now, array $extraFacts = array() )
    {
        $row = $service->fetch( (int)$id );
        $refusal = self::refusalFor( $row, $scope, $actorId );
        if ( $refusal !== null )
        {
            return self::result( false, array( $refusal ), null, $row );
        }
        $status = self::status( $row, $now );
        if ( $status !== 'active' )
        {
            return self::result( false, array( 'Token ' . $row['prefix'] . ' is ' . $status . ' and cannot be rotated.' ), null, $row );
        }
        $facts = $extraFacts + self::rowFacts( $row, $actorId );
        try
        {
            $issued = $service->rotate( (int)$id, (int)$actorId );
        }
        catch ( Exception $e )
        {
            self::record( $recorder, 'token.rotate', $facts + array( 'outcome' => 'refused', 'reason' => $e->getMessage() ) );
            return self::result( false, array( $e->getMessage() ), null, $row );
        }
        $new = $issued['row'];
        self::record( $recorder, 'token.rotate', $facts + array(
            'outcome' => 'done', 'new_prefix' => (string)$new['prefix'], 'new_token_id' => (int)$new['id'],
        ) );
        return self::result( true, array(), $issued['token'], $new );
    }

    /**
     * Revokes a token the manager may act on; an already revoked token is
     * left as it is, with its original revocation time.
     *
     * @return array ok, errors, token (always null), row
     */
    public static function revoke( $service, $recorder, $id, $scope, $actorId, $now, array $extraFacts = array() )
    {
        $row = $service->fetch( (int)$id );
        $refusal = self::refusalFor( $row, $scope, $actorId );
        if ( $refusal !== null )
        {
            return self::result( false, array( $refusal ), null, $row );
        }
        if ( (int)$row['revoked'] > 0 )
        {
            return self::result( false, array( 'Token ' . $row['prefix'] . ' is already revoked.' ), null, $row );
        }
        $facts = $extraFacts + self::rowFacts( $row, $actorId );
        try
        {
            if ( !$service->revoke( (int)$id ) )
            {
                throw new InvalidArgumentException( 'There is no token with id ' . (int)$id . '.' );
            }
        }
        catch ( Exception $e )
        {
            self::record( $recorder, 'token.revoke', $facts + array( 'outcome' => 'refused', 'reason' => $e->getMessage() ) );
            return self::result( false, array( $e->getMessage() ), null, $row );
        }
        self::record( $recorder, 'token.revoke', $facts + array( 'outcome' => 'done' ) );
        $after = $service->fetch( (int)$id );
        return self::result( true, array(), null, is_array( $after ) ? $after : $row );
    }

    /**
     * Writes the token into a new file readable only by its owner.
     *
     * @throws RuntimeException when the file exists or cannot be written
     */
    public static function writeTokenFile( $path, $token )
    {
        $handle = @fopen( $path, 'x' );
        if ( $handle === false )
        {
            throw new RuntimeException( file_exists( $path )
                ? 'The file ' . $path . ' exists; it is not overwritten.'
                : 'The file ' . $path . ' cannot be created.' );
        }
        // Restrict before the secret is written.
        $ok = chmod( $path, 0600 );
        $ok = $ok && fwrite( $handle, $token . "\n" ) === strlen( $token ) + 1;
        $ok = fclose( $handle ) && $ok;
        if ( !$ok )
        {
            throw new RuntimeException( 'The token could not be written to ' . $path . '.' );
        }
    }

    public static function notYoursMessage()
    {
        return 'This token is not one you may manage.';
    }

    private static function refusalFor( $row, $scope, $actorId )
    {
        if ( !is_array( $row ) )
        {
            return 'There is no such token.';
        }
        if ( !self::canManage( $scope, $actorId, (int)$row['user_id'] ) )
        {
            return self::notYoursMessage();
        }
        return null;
    }

    private static function rowFacts( array $row, $actorId )
    {
        return array(
            'actor' => (int)$actorId, 'token_user' => (int)$row['user_id'], 'prefix' => (string)$row['prefix'],
            'token_id' => (int)$row['id'], 'name' => (string)$row['name'],
            'scopes' => isset( $row['scopes'] ) ? $row['scopes'] : array(),
        );
    }

    private static function record( $recorder, $action, array $facts )
    {
        $recorder->record( $action, $facts );
    }

    private static function result( $ok, array $errors, $token = null, $row = null )
    {
        return array( 'ok' => (bool)$ok, 'errors' => $errors, 'token' => $token, 'row' => $row );
    }
}
