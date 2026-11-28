<?php
/**
 * Establishes and enforces the identity that write tools act under.
 *
 * expmcp implements no permission model of its own. Write operations run as a
 * configured user account and are checked with that account's own eZUser/eZRole
 * policies, which is the same gate the admin interface passes through. A
 * separate model would only be a second, weaker one.
 *
 * Activation is lazy: read-only servers never touch the user context.
 */
class expMcpWriteGuard
{
    /** @var expMcpSecurity */
    private $security;

    /** @var Psr\Log\LoggerInterface */
    private $logger;

    /** @var eZUser|null The acting user of the last activate(). */
    private $user = null;

    /** @var eZUser|null The write account, resolved once; token users are fetched on every activate(). */
    private $writeUser = null;

    /** @var expMcpAuditStore|null The store the actions of a write are reported to. */
    private $auditStore = null;

    /** @var bool Whether the acting user is switched without a session. */
    private static $sessionFree = false;

    /** @var array[] installUser() states of the session-free switches, in order. */
    private static $installed = array();

    public function __construct( expMcpSecurity $security, Psr\Log\LoggerInterface $logger )
    {
        $this->security = $security;
        $this->logger   = $logger;
    }

    /**
     * Switches session-free mode on or off. A web request must never start a
     * session (and send a cookie) for the acting user, so while it is on the
     * user is installed in the kernel's user globals only. Switching it off
     * restores the user that was current before, exactly.
     *
     * The acting user stays installed until the mode is switched off (the end
     * of the request). Do not call activate() inside an expMcpIdentity::runAs()
     * callback while the mode is on: the two restores would run out of order.
     */
    public static function sessionFree( bool $on ): void
    {
        self::$sessionFree = $on;
        if ( $on )
        {
            return;
        }
        // Taken first, so a failing restore cannot carry a user into the next request.
        $installed       = self::$installed;
        self::$installed = array();
        while ( $installed !== array() )
        {
            expMcpIdentity::restoreUser( array_pop( $installed ) );
        }
    }

    public static function sessionFreeActive(): bool
    {
        return self::$sessionFree;
    }

    /**
     * How the acting user is switched: 'globals' (user globals only) or
     * 'session' (eZUser::setCurrentlyLoggedInUser()).
     */
    public static function switchMode( bool $sessionFree ): string
    {
        return $sessionFree ? 'globals' : 'session';
    }

    public function setAuditStore( ?expMcpAuditStore $store ): void
    {
        $this->auditStore = $store;
    }

    /**
     * The token principal the current call runs for, or null when the call
     * acts as the configured write account (stdio without a token, shared
     * and legacy principals).
     */
    private function tokenPrincipal()
    {
        $principal = class_exists( 'expMcpPrincipal' ) ? expMcpPrincipal::current() : null;

        return $principal !== null && $principal->isToken() ? $principal : null;
    }

    /**
     * Makes the acting user the logged-in user of this process: the current
     * principal's user for a token principal, otherwise the account named by
     * [Security] WriteUserLogin. A token user is fetched afresh on every call,
     * so a role or group change (or a disabled account) applies at once; the
     * write account is resolved once. The kernel's current user is set again,
     * and the in-process object cache cleared, only when the acting user
     * differs from the kernel's current user, so a long-lived server serving
     * several callers never leaves one caller's rights active for the next.
     *
     * NO_SESSION_REGENERATE is passed because the server boots with
     * 'use-session' => false; regenerating a session that does not exist is
     * pointless and noisy.
     *
     * @throws RuntimeException when the account is missing or unusable, or
     *                          the caller may not write at all.
     */
    public function activate()
    {
        $principal = $this->tokenPrincipal();
        if ( $principal === null && !$this->security->callerMayWrite() )
        {
            throw new RuntimeException( 'This caller may not write: only a per-agent token writes over HTTP.' );
        }

        if ( $principal !== null )
        {
            $user = $this->fetchTokenUser( $principal );
        }
        else
        {
            $user = $this->writeUser ?? ( $this->writeUser = $this->fetchWriteUser() );
        }
        $userID = (int)$user->attribute( 'contentobject_id' );

        if ( self::switchMode( self::$sessionFree ) === 'globals' )
        {
            // installUser() clears the object cache itself.
            self::$installed[] = expMcpIdentity::installUser( $user );
            $this->user = $user;

            return;
        }

        $changed = (int)eZUser::currentUserID() !== $userID;
        if ( $changed )
        {
            eZContentObject::clearCache();
        }
        // A token user is a new instance on every call, and the kernel keeps
        // memoised access data on the instance it holds: install it each time,
        // not only when the user id changes.
        if ( $changed || $principal !== null )
        {
            eZUser::setCurrentlyLoggedInUser( $user, $userID, eZUser::NO_SESSION_REGENERATE );
        }
        if ( $changed )
        {
            $this->logger->info( 'Write account activated', array( 'login' => $this->login(), 'user_id' => $userID ) );
        }
        $this->user = $user;
    }

    private function fetchWriteUser()
    {
        $login = $this->security->writeUserLogin();
        if ( $login === '' )
        {
            throw new RuntimeException(
                'No write account configured. Set [Security] WriteUserLogin in expmcp.ini to the '
                . 'login whose permissions write operations should be limited to.'
            );
        }

        $user = eZUser::fetchByName( $login );
        if ( !$user instanceof eZUser )
        {
            throw new RuntimeException( "The configured write account '{$login}' does not exist." );
        }
        // A disabled account cannot sign in to the admin, so it acts nowhere
        // else either (as expMcpIdentity::user() for the read accounts).
        if ( !$user->isEnabled() )
        {
            throw new RuntimeException( "The configured write account '{$login}' is disabled." );
        }

        return $user;
    }

    private function fetchTokenUser( expMcpPrincipal $principal )
    {
        $user = eZUser::fetch( $principal->userId() );
        if ( !$user instanceof eZUser )
        {
            throw new RuntimeException( "The write account '{$principal->login()}' does not exist." );
        }
        if ( !$user->isEnabled() )
        {
            throw new RuntimeException( "The write account '{$principal->login()}' is disabled." );
        }

        return $user;
    }

    public function userId()
    {
        $this->activate();

        return (int)$this->user->attribute( 'contentobject_id' );
    }

    public function login()
    {
        $principal = $this->tokenPrincipal();

        return $principal !== null ? $principal->login() : $this->security->writeUserLogin();
    }

    /**
     * Whether $objectId is the content object of the write account itself.
     * Changing its locations changes its groups and with them its roles, so
     * the tools refuse that, as exp_role_write refuses the account's roles.
     */
    public function isWriteAccount( $objectId )
    {
        return self::inIdentity( $objectId, array( $this->userId() ) );
    }

    /**
     * The write account's object and every object its roles come from: the
     * groups above each of its locations, up the whole path, as
     * eZUser::groups() collects them.
     *
     * @return int[]
     */
    public function ownIdentity()
    {
        $user = $this->user();
        $ids  = array_map( 'intval', (array)$user->groups() );
        $ids[] = (int)$user->attribute( 'contentobject_id' );

        return array_values( array_unique( $ids ) );
    }

    /**
     * @param bool $withGroups also refuse the groups and ancestors the
     *                         account's roles are inherited from
     * @throws RuntimeException when $objectId is the write account (or one
     *                          of its groups).
     */
    public function assertNotWriteAccount( $objectId, $what, $withGroups = false )
    {
        $ids = $withGroups ? $this->ownIdentity() : array( $this->userId() );
        if ( self::inIdentity( $objectId, $ids ) )
        {
            throw new RuntimeException( sprintf(
                "Object %d is the write account '%s'%s; expmcp never %s it, because that would change "
                . 'the groups the account takes its roles from. Do it in the administration interface.',
                (int)$objectId,
                $this->login(),
                $withGroups ? ' or a group above it' : ' itself',
                $what
            ) );
        }
    }

    /**
     * Whether $objectId (a positive id) is one of $identity.
     */
    public static function inIdentity( $objectId, array $identity )
    {
        return (int)$objectId > 0 && in_array( (int)$objectId, array_map( 'intval', $identity ), true );
    }

    /**
     * The language a policy check is made for: false (any language, as the
     * kernel's default) when none is known.
     */
    public static function checkLanguage( $language )
    {
        return ( $language === null || $language === '' || $language === false ) ? false : (string)$language;
    }

    /**
     * Whether ezformtoken actually checks the form token of a POST in this
     * request: the extension is active, its request/input listener is
     * registered, and it is not switched off. The class alone proves
     * nothing -- the autoload map knows it also when the extension is
     * inactive. The admin views refuse every POST action when this is false.
     */
    public static function formTokenProtects()
    {
        $listeners = class_exists( 'eZINI' ) ? (array)eZINI::instance( 'site.ini' )->variable( 'Event', 'Listeners' ) : array();

        return self::formTokenActive(
            class_exists( 'eZExtension' ) ? (array)eZExtension::activeExtensions() : array(),
            $listeners,
            class_exists( 'ezxFormToken' ) && ezxFormToken::isEnabled()
        );
    }

    /**
     * The decision behind formTokenProtects(), from its three inputs.
     */
    public static function formTokenActive( array $activeExtensions, array $listeners, $tokenEnabled )
    {
        if ( !$tokenEnabled || !in_array( 'ezformtoken', array_map( 'strval', $activeExtensions ), true ) )
        {
            return false;
        }
        foreach ( $listeners as $listener )
        {
            if ( preg_replace( '/\s+/', '', (string)$listener ) === 'request/input@ezxFormToken::input' )
            {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks one policy function against an object.
     *
     * @throws RuntimeException when the write account lacks the permission.
     */
    public function assertCan( eZContentObject $object, $function, $language = null )
    {
        $this->activate();

        $language = self::checkLanguage( $language );
        if ( $object->checkAccess( $function, false, false, false, $language ) !== 1 )
        {
            throw new RuntimeException( sprintf(
                "The write account '%s' has no '%s' permission on object %d (%s)%s.",
                $this->login(),
                $function,
                (int)$object->attribute( 'id' ),
                (string)$object->attribute( 'class_identifier' ),
                $language === false ? '' : " in {$language}"
            ) );
        }
    }

    /**
     * Checks whether the account may create $classIdentifier under $parentNode.
     *
     * Creation is checked against the parent, because that is where eZ locates
     * the relevant policy limitations.
     *
     * @throws RuntimeException when creation is not permitted.
     */
    public function assertCanCreate( eZContentObjectTreeNode $parentNode, eZContentClass $class, $language = null )
    {
        $this->activate();

        $parentObject = $parentNode->attribute( 'object' );
        if ( !$parentObject instanceof eZContentObject )
        {
            throw new RuntimeException( 'Could not load the parent object for a permission check.' );
        }

        $language = self::checkLanguage( $language );
        $access   = $parentObject->checkAccess(
            'create',
            (int)$class->attribute( 'id' ),
            (int)$parentObject->attribute( 'contentclass_id' ),
            false,
            $language
        );

        if ( $access !== 1 )
        {
            throw new RuntimeException( sprintf(
                "The write account '%s' may not create '%s' under node %d%s.",
                $this->login(),
                (string)$class->attribute( 'identifier' ),
                (int)$parentNode->attribute( 'node_id' ),
                $language === false ? '' : " in {$language}"
            ) );
        }
    }

    /**
     * Records a completed write. Kept separate from the ordinary log calls so
     * that the audit trail is greppable as one thing.
     */
    public function audit( $action, array $details )
    {
        $principal = $this->tokenPrincipal();
        $details   = array_merge( $details + array( 'account' => $this->login() ),
                                  array( 'token_prefix' => $principal !== null ? $principal->prefix() : '' ) );
        $this->logger->warning( 'AUDIT ' . $action, $details );
        // Without a store the call is not recorded beyond the log and the event.
        if ( $this->auditStore !== null )
        {
            $this->auditStore->noteAction( (string)$action, $details );
        }

        // The installation's own audit trail, where there is one: the event
        // system.mcp.<action> (registered by expMcpAuditBranch). A failing
        // audit never fails the write that already happened.
        if ( class_exists( 'expAudit' ) )
        {
            try
            {
                expAudit::event( self::auditName( $action ), array(
                    'verb' => 'mcp',
                    'x'    => array( 'action' => (string)$action, 'details' => $details, 'via' => 'expmcp',
                                     'correlation' => $this->auditStore !== null ? $this->auditStore->currentCorrelation() : '' ),
                ) );
            }
            catch ( Throwable $e )
            {
                $this->logger->warning( 'expAudit event failed', array( 'action' => $action, 'error' => $e->getMessage() ) );
            }
        }
    }

    /**
     * The audit taxonomy name of an action: system.mcp.<action>, ranks in
     * lower case letters, digits and "_", at most six ranks.
     */
    public static function auditName( $action )
    {
        $ranks = array();
        foreach ( explode( '.', strtolower( (string)$action ) ) as $rank )
        {
            $rank = trim( preg_replace( '/[^a-z0-9_]+/', '_', $rank ), '_' );
            if ( $rank === '' )
            {
                continue;
            }
            if ( !preg_match( '/^[a-z]/', $rank ) )
            {
                $rank = 'x' . $rank;
            }
            $ranks[] = $rank;
        }
        if ( $ranks === array() )
        {
            $ranks[] = 'write';
        }
        if ( count( $ranks ) > 4 )
        {
            $ranks = array_merge( array_slice( $ranks, 0, 3 ), array( implode( '_', array_slice( $ranks, 3 ) ) ) );
        }

        return 'system.mcp.' . implode( '.', $ranks );
    }

    /**
     * Checks a module/function policy of the write account, as a kernel view
     * does before it acts.
     *
     * @return array the policy check (accessWord yes or limited, policies)
     * @throws RuntimeException when the account has no such policy.
     */
    public function assertPolicy( $module, $function )
    {
        $this->activate();

        $access = $this->user->hasAccessTo( (string)$module, (string)$function );
        if ( !isset( $access['accessWord'] ) || $access['accessWord'] === 'no' )
        {
            throw new RuntimeException( sprintf(
                "The write account '%s' has no '%s/%s' policy.",
                $this->login(),
                $module,
                $function
            ) );
        }

        return $access;
    }

    /**
     * Checks a node right of the write account: read, edit, remove, hide,
     * move, create, ... (eZContentObjectTreeNode::can<Function>()).
     *
     * @throws RuntimeException when the account lacks it.
     */
    public function assertCanNode( eZContentObjectTreeNode $node, $function )
    {
        $this->activate();

        $method = 'can' . ucfirst( (string)$function );
        if ( !method_exists( $node, $method ) )
        {
            throw new RuntimeException( "Unknown node right '{$function}'." );
        }
        if ( !$node->$method() )
        {
            throw new RuntimeException( sprintf(
                "The write account '%s' has no '%s' right on node %d.",
                $this->login(),
                $function,
                (int)$node->attribute( 'node_id' )
            ) );
        }
    }

    /**
     * @return eZUser The write account (activated).
     */
    public function user()
    {
        $this->activate();

        return $this->user;
    }

    /**
     * Drops in-process caches that a write has just invalidated.
     *
     * The server is long-lived, so an object left in eZContentObject's static
     * cache would be served stale to the next read. Content view caches are
     * cleared too, since a write through expmcp bypasses the paths that would
     * normally trigger that.
     */
    public function invalidate( array $objectIds )
    {
        $objectIds = array_values( array_unique( array_map( 'intval', $objectIds ) ) );
        if ( $objectIds === array() )
        {
            return;
        }

        eZContentObject::clearCache( $objectIds );

        if ( class_exists( 'eZContentCacheManager' ) )
        {
            eZContentCacheManager::clearObjectViewCacheArray( $objectIds );
        }

        $this->logger->info( 'Invalidated caches after write', array( 'object_ids' => $objectIds ) );
    }
}
