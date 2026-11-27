<?php
/**
 * The account a read runs as.
 *
 * Most read-only tools ask the kernel directly and see everything (see
 * doc/security.md). The reads that only mean something for a user -- the
 * search, which filters by the user's policies, and every expservices
 * service, whose own access check decides -- run as [Services]
 * ServiceUserLogin, or as the anonymous user when that is empty. The switch
 * lasts for one call: the previous user is put back in a finally block, so
 * a write account activated earlier in the same process stays the current
 * user for the write tools.
 */
class expMcpIdentity
{
    /**
     * @return string [Services] ServiceUserLogin, '' for the anonymous user.
     */
    public static function serviceLogin( eZINI $ini )
    {
        return trim( (string)expMcpSettings::value( $ini, 'Services', 'ServiceUserLogin', '' ) );
    }

    /**
     * The account a user-dependent read runs as: the user of the current
     * token principal, otherwise the service account (serviceLogin()). A
     * legacy or shared principal, or no principal at all, keeps the service
     * account.
     *
     * @return string a login, '' for the anonymous user.
     */
    public static function readLogin( eZINI $ini )
    {
        $principal = class_exists( 'expMcpPrincipal' ) ? expMcpPrincipal::current() : null;
        if ( $principal !== null && $principal->isToken() )
        {
            return $principal->login();
        }

        return self::serviceLogin( $ini );
    }

    /**
     * The account for $login; the anonymous user for ''.
     *
     * @throws RuntimeException when the login does not exist or cannot sign in.
     */
    public static function user( $login )
    {
        if ( $login === '' )
        {
            $id   = (int)eZINI::instance( 'site.ini' )->variable( 'UserSettings', 'AnonymousUserID' );
            $user = eZUser::fetch( $id );
            if ( !$user instanceof eZUser )
            {
                throw new RuntimeException( "The anonymous user ({$id}) does not exist." );
            }

            return $user;
        }

        $user = eZUser::fetchByName( $login );
        if ( !$user instanceof eZUser )
        {
            throw new RuntimeException( "The configured account '{$login}' does not exist." );
        }
        if ( !$user->isEnabled() )
        {
            throw new RuntimeException( "The configured account '{$login}' is disabled." );
        }

        return $user;
    }

    /**
     * Runs $fn with $login as the current user and puts the previous user
     * back afterwards, also when $fn throws.
     *
     * @return mixed what $fn returns
     */
    public static function runAs( $login, callable $fn )
    {
        $saved = self::installUser( self::user( (string)$login ) );
        try
        {
            return $fn( $GLOBALS['eZUserGlobalInstance_'] );
        }
        finally
        {
            self::restoreUser( $saved );
        }
    }

    /**
     * Makes $user the current user of this process through the kernel's
     * user globals only, never through the session. Returns what
     * restoreUser() needs to put the previous state back exactly.
     */
    public static function installUser( eZUser $user ): array
    {
        $id    = (int)$user->attribute( 'contentobject_id' );
        $saved = array(
            'id'       => $id,
            'previous' => array_key_exists( 'eZUserGlobalInstance_', $GLOBALS ) ? array( $GLOBALS['eZUserGlobalInstance_'] ) : null,
            'own'      => array_key_exists( "eZUserGlobalInstance_{$id}", $GLOBALS ) ? array( $GLOBALS["eZUserGlobalInstance_{$id}"] ) : null,
        );

        // eZContentObject remembers canRead()/canEdit() on the object, and the
        // kernel keeps the objects in an in-memory cache for the life of the
        // process. Without dropping it, an answer computed for one account
        // would be reused for the other -- in both directions.
        self::clearObjectCache();
        $GLOBALS['eZUserGlobalInstance_']      = $user;
        $GLOBALS["eZUserGlobalInstance_{$id}"] = $user;

        return $saved;
    }

    /**
     * Undoes one installUser().
     */
    public static function restoreUser( array $saved ): void
    {
        self::clearObjectCache();
        $id = (int)$saved['id'];
        if ( $saved['previous'] === null )
        {
            unset( $GLOBALS['eZUserGlobalInstance_'] );
        }
        else
        {
            $GLOBALS['eZUserGlobalInstance_'] = $saved['previous'][0];
        }
        if ( $saved['own'] === null )
        {
            unset( $GLOBALS["eZUserGlobalInstance_{$id}"] );
        }
        else
        {
            $GLOBALS["eZUserGlobalInstance_{$id}"] = $saved['own'][0];
        }
    }

    /**
     * Whether $user may use the web route the services answer on
     * (ezjscore/call). The bridge never grants more than that route: a user
     * without the policy is refused here as he would be there. expservices
     * declares no FunctionList limitation, so a limited policy counts as
     * granted, as the router reads it.
     */
    public static function canCallServices( eZUser $user )
    {
        $access = $user->hasAccessTo( 'ezjscore', 'call' );

        return isset( $access['accessWord'] ) && $access['accessWord'] !== 'no';
    }

    private static function clearObjectCache()
    {
        if ( class_exists( 'eZContentObject' ) )
        {
            eZContentObject::clearCache();
        }
    }
}
