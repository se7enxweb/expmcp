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

    /** @var eZUser|null */
    private $user = null;

    /** @var bool */
    private $activated = false;

    public function __construct( expMcpSecurity $security, Psr\Log\LoggerInterface $logger )
    {
        $this->security = $security;
        $this->logger   = $logger;
    }

    /**
     * Logs the write account in for this process.
     *
     * NO_SESSION_REGENERATE is passed because the server boots with
     * 'use-session' => false; regenerating a session that does not exist is
     * pointless and noisy.
     *
     * @throws RuntimeException when the account is missing or unusable.
     */
    public function activate()
    {
        if ( $this->activated )
        {
            return;
        }

        $login = $this->security->writeUserLogin();
        if ( $login === '' )
        {
            throw new RuntimeException(
                'No write account configured. Set [Security] WriteUserLogin in expmcp.ini to the eZ '
                . 'login whose permissions write operations should be limited to.'
            );
        }

        $user = eZUser::fetchByName( $login );
        if ( !$user instanceof eZUser )
        {
            throw new RuntimeException( "The configured write account '{$login}' does not exist." );
        }

        $userID = (int)$user->attribute( 'contentobject_id' );
        eZUser::setCurrentlyLoggedInUser( $user, $userID, eZUser::NO_SESSION_REGENERATE );

        $this->user      = $user;
        $this->activated = true;

        $this->logger->info( 'Write account activated', array( 'login' => $login, 'user_id' => $userID ) );
    }

    public function userId()
    {
        $this->activate();

        return (int)$this->user->attribute( 'contentobject_id' );
    }

    public function login()
    {
        return $this->security->writeUserLogin();
    }

    /**
     * Checks one policy function against an object.
     *
     * @throws RuntimeException when the write account lacks the permission.
     */
    public function assertCan( eZContentObject $object, $function )
    {
        $this->activate();

        if ( $object->checkAccess( $function ) !== 1 )
        {
            throw new RuntimeException( sprintf(
                "The write account '%s' has no '%s' permission on object %d (%s).",
                $this->login(),
                $function,
                (int)$object->attribute( 'id' ),
                (string)$object->attribute( 'class_identifier' )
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
    public function assertCanCreate( eZContentObjectTreeNode $parentNode, eZContentClass $class )
    {
        $this->activate();

        $parentObject = $parentNode->attribute( 'object' );
        if ( !$parentObject instanceof eZContentObject )
        {
            throw new RuntimeException( 'Could not load the parent object for a permission check.' );
        }

        $access = $parentObject->checkAccess(
            'create',
            (int)$class->attribute( 'id' ),
            (int)$parentObject->attribute( 'contentclass_id' )
        );

        if ( $access !== 1 )
        {
            throw new RuntimeException( sprintf(
                "The write account '%s' may not create '%s' under node %d.",
                $this->login(),
                (string)$class->attribute( 'identifier' ),
                (int)$parentNode->attribute( 'node_id' )
            ) );
        }
    }

    /**
     * Records a completed write. Kept separate from the ordinary log calls so
     * that the audit trail is greppable as one thing.
     */
    public function audit( $action, array $details )
    {
        $this->logger->warning( 'AUDIT ' . $action, $details + array( 'account' => $this->login() ) );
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
