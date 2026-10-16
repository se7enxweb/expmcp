<?php
/**
 * exp_user_get and exp_user_write — the user accounts themselves.
 *
 * A user account is not ordinary content. It is a content object of the class
 * named by [UserSettings] UserClassID whose ezuser attribute carries a row in
 * a separate table, and whose group membership is expressed as tree locations.
 * exp_content_write cannot reach any of that: the ezuser datatype's fromString
 * takes "login|email|hash|hash_type" and refuses a plain password, so an agent
 * using it would have to hash by hand and would silently pick the wrong hash
 * type. This tool owns that sequence instead.
 *
 * Passwords enter here and go no further. They are never logged, never put in
 * an audit line, never echoed back in a result, and never named in an error —
 * an audit line identifies the account by login and user id, which is what an
 * auditor needs, and the password is what they must not find.
 */
class expMcpUserTool extends expMcpToolBase
{
    /** @var expMcpWriteGuard|null Null on a read-only server. */
    private $guardian;

    public function __construct(
        expMcpSecurity $security,
        Psr\Log\LoggerInterface $logger,
        $siteAccess,
        eZINI $ini,
        ?expMcpWriteGuard $guardian = null
    ) {
        parent::__construct( $security, $logger, $siteAccess, $ini, $guardian );
        $this->guardian = $guardian;
    }

    // ── exp_user_get ──────────────────────────────────────────────────────────

    public static function getDescription()
    {
        return 'Reads one user account by "login" or "user_id": its email (redacted while [Privacy] RedactPersonalData is on; '
             . 'so are the login and the name, unless the account was looked up by exactly that login), whether it is enabled, the '
             . 'user groups it sits in (node id and name), the roles it holds and which password hash '
             . 'type it uses. The password hash itself is never returned. Use exp_role_describe for the '
             . 'policies behind those roles, and this tool to check the result of an exp_user_write.';
    }

    public static function getInputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'login' => array(
                    'type'        => 'string',
                    'description' => 'Login name, e.g. "admin".',
                ),
                'user_id' => array(
                    'type'        => 'integer',
                    'description' => 'Content object id of the account. Alternative to "login".',
                ),
            ),
            'additionalProperties' => false,
        );
    }

    public function runGet( $login = null, $user_id = null )
    {
        return $this->guard( function () use ( $login, $user_id ) {
            try
            {
                $user = $this->resolveUser( $login, $user_id );
            }
            catch ( RuntimeException $e )
            {
                return array( 'error' => $e->getMessage() );
            }

            $userId = (int)$user->attribute( 'contentobject_id' );
            $object = eZContentObject::fetch( $userId );

            $result = array(
                'user_id'   => $userId,
                'login'     => (string)$user->attribute( 'login' ),
                'email'     => (string)$user->attribute( 'email' ),
                'enabled'   => (bool)$user->isEnabled( false ),
                'hash_type' => (string)eZUser::passwordHashTypeName( $user->attribute( 'password_hash_type' ) ),
            );

            if ( $object instanceof eZContentObject )
            {
                $result['name']             = (string)$object->attribute( 'name' );
                $result['class_identifier'] = (string)$object->attribute( 'class_identifier' );
                $result['groups']           = $this->groupRows( $object );
            }

            $result['roles'] = $this->roleRows( $user );

            // The e-mail address is personal data like everywhere else
            // ([Privacy] RedactPersonalData). So is the login -- often a
            // name or an e-mail address itself -- unless the caller looked
            // the account up by exactly that login and knows it already;
            // looked up by user_id (or by a login that matched only
            // case-insensitively) it would hand out the login of any id.
            // The object name of a user is the person's full name, so it
            // follows the same rule.
            if ( $this->redacting() && !self::loginKnownToCaller( $login, $result['login'] ) )
            {
                $result['login'] = $result['login'] === '' ? '' : '[redacted]';
                if ( isset( $result['name'] ) && $result['name'] !== '' )
                {
                    $result['name'] = '[redacted]';
                }
            }

            return $this->redact( $result, array( 'email' ) );
        } );
    }

    /**
     * Whether the caller named the account by exactly this login (byte for
     * byte), so returning it tells them nothing new.
     */
    public static function loginKnownToCaller( $requestedLogin, $login )
    {
        return $requestedLogin !== null && (string)$requestedLogin !== '' && (string)$requestedLogin === (string)$login;
    }

    // ── exp_user_write ────────────────────────────────────────────────────────

    public static function writeDescription()
    {
        return 'Creates accounts and changes them. WRITES TO THE CMS. Actions: "create" (needs login, '
             . 'password, email and parent_node_id — the user group node to create under; the content '
             . 'class comes from [UserSettings] UserClassID and the password is hashed with the hash '
             . 'type this installation is configured for), "set_password", "assign_group", '
             . '"remove_group", "set_enabled", "kill_sessions" (ends every session of the account) and '
             . '"unlock" (resets the failed-login counter that locks an account); both need "confirm": true, '
             . 'kill_sessions the setup/administrate policy and unlock user/preferences, as the kernel views. '
             . 'Target an existing account with "login" or "user_id". The groups of the write account itself '
             . 'are never changed here. '
             . 'Removing the last group is refused, because an account with no location is unreachable '
             . 'from the administration interface. Runs as the configured write account and is refused '
             . 'if that account lacks the permission. Passwords never appear in the result, the log or '
             . 'the audit trail.';
    }

    public static function writeInputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array(
                    'type'        => 'string',
                    'enum'        => array( 'create', 'set_password', 'assign_group', 'remove_group', 'set_enabled',
                                            'kill_sessions', 'unlock' ),
                    'description' => 'Operation to perform.',
                ),
                'login' => array(
                    'type'        => 'string',
                    'description' => 'create: the login to give the new account. Other actions: the '
                                   . 'account to act on, unless "user_id" is given.',
                ),
                'user_id' => array(
                    'type'        => 'integer',
                    'description' => 'Content object id of the account to act on. Alternative to "login".',
                ),
                'password' => array(
                    'type'        => 'string',
                    'description' => 'create/set_password: the plain password. It is hashed with '
                                   . '[UserSettings] HashType and is never stored or echoed in clear.',
                ),
                'email' => array(
                    'type'        => 'string',
                    'description' => 'create: email address of the new account.',
                ),
                'parent_node_id' => array(
                    'type'        => 'integer',
                    'description' => 'create: node id of the user group to create the account under.',
                ),
                'group_node_id' => array(
                    'type'        => 'integer',
                    'description' => 'assign_group/remove_group: node id of the user group.',
                ),
                'enabled' => array(
                    'type'        => 'boolean',
                    'description' => 'set_enabled: true enables the account, false disables it and '
                                   . 'drops its sessions.',
                ),
                'attributes' => array(
                    'type'                 => 'object',
                    'description'          => 'create: values for the remaining attributes of the user '
                                            . 'class, keyed by attribute identifier, e.g. first_name '
                                            . 'and last_name. Run exp_class_describe on the user class '
                                            . 'to see them. The account attribute itself is set from '
                                            . 'login, password and email and must not be listed here.',
                    'additionalProperties' => true,
                ),
                'confirm' => array(
                    'type'        => 'boolean',
                    'description' => 'kill_sessions/unlock: must be true.',
                ),
            ),
            'required'             => array( 'action' ),
            'additionalProperties' => false,
        );
    }

    public function runWrite(
        $action,
        $login = null,
        $user_id = null,
        $password = null,
        $email = null,
        $parent_node_id = null,
        $group_node_id = null,
        $enabled = null,
        $attributes = null,
        $confirm = null
    ) {
        return $this->guard( function () use (
            $action, $login, $user_id, $password, $email, $parent_node_id, $group_node_id, $enabled, $attributes, $confirm
        ) {
            try
            {
                $this->assertWritable( $action );

                switch ( $action )
                {
                    case 'create':
                        return $this->create( $login, $password, $email, $parent_node_id, (array)$attributes );

                    case 'set_password':
                        return $this->setPassword( $login, $user_id, $password );

                    case 'assign_group':
                        return $this->assignGroup( $login, $user_id, $group_node_id );

                    case 'remove_group':
                        return $this->removeGroup( $login, $user_id, $group_node_id );

                    case 'set_enabled':
                        return $this->setEnabled( $login, $user_id, $enabled );

                    case 'kill_sessions':
                    case 'unlock':
                        return $this->sessionAction( $action, $login, $user_id, $confirm );

                    default:
                        return array(
                            'error' => "Unknown action '{$action}'. Use create, set_password, "
                                     . 'assign_group, remove_group, set_enabled, kill_sessions or unlock.',
                        );
                }
            }
            catch ( RuntimeException $e )
            {
                // Permission and validation failures are ordinary outcomes and
                // are reported as data, so the agent can adjust rather than
                // treat them as a transport error. Nothing thrown from here
                // carries a password: every message names login or user id.
                return array( 'error' => $e->getMessage() );
            }
        } );
    }

    // ── create ───────────────────────────────────────────────────────────────

    /**
     * Creation follows kernel/user/register.php in shape — user class from
     * [UserSettings] UserClassID, instantiated under a group node — but goes
     * through eZContentFunctions rather than the HTTP edit flow, and hands the
     * ezuser attribute an already-hashed value via its fromString format.
     *
     * The is_enabled field of that format is deliberately left off: fromString
     * would then fetch an ezuser_setting row that does not exist yet for a
     * brand new object. The row is created afterwards instead, exactly as
     * eZUserType::storeObjectAttribute would have.
     */
    private function create( $login, $password, $email, $parentNodeId, array $attributes )
    {
        if ( $login === null || $login === '' || $password === null || $password === ''
            || $email === null || $email === '' || $parentNodeId === null )
        {
            return array( 'error' => 'create requires "login", "password", "email" and "parent_node_id".' );
        }

        $login = trim( (string)$login );
        $email = trim( (string)$email );

        $parentNode = eZContentObjectTreeNode::fetch( (int)$parentNodeId );
        if ( !$parentNode instanceof eZContentObjectTreeNode )
        {
            return array( 'error' => "Parent node {$parentNodeId} does not exist." );
        }

        $class = $this->userClass();
        if ( !$class instanceof eZContentClass )
        {
            return array(
                'error' => 'The content class named by [UserSettings] UserClassID in site.ini could not '
                         . 'be loaded, so there is no class to create an account from.',
            );
        }

        $accountIdentifier = $this->accountAttributeIdentifier( $class );
        if ( $accountIdentifier === null )
        {
            return array(
                'error' => sprintf(
                    "The configured user class '%s' has no attribute of datatype 'ezuser', so it cannot "
                    . 'hold an account.',
                    (string)$class->attribute( 'identifier' )
                ),
            );
        }

        if ( array_key_exists( $accountIdentifier, $attributes ) )
        {
            return array(
                'error' => "Do not pass '{$accountIdentifier}' in \"attributes\" — it takes a raw password "
                         . 'hash. Use "login", "password" and "email", which hash with the configured '
                         . 'hash type.',
            );
        }

        $unknown = $this->unknownAttributes( $class, $attributes );
        if ( $unknown !== array() )
        {
            return array(
                'error'     => 'Unknown attributes for class ' . (string)$class->attribute( 'identifier' )
                             . ': ' . implode( ', ', $unknown ),
                'available' => $this->attributeIdentifiers( $class ),
            );
        }

        $rejection = $this->validateAccount( $login, $email, $password, null );
        if ( $rejection !== null )
        {
            return array( 'error' => $rejection );
        }

        // Creation is a content/create on the group node, the same policy the
        // administration interface passes through. user/register gates the
        // public self-registration view and does not apply here.
        $this->guardian->assertCanCreate( $parentNode, $class );

        $hashType = eZUser::hashType();
        $hash     = eZUser::createHash( $login, (string)$password, eZUser::site(), $hashType );
        if ( $hash === false )
        {
            return array(
                'error' => sprintf(
                    'Could not hash the password: [UserSettings] HashType resolves to %d, which this '
                    . 'kernel does not hash with.',
                    (int)$hashType
                ),
            );
        }

        $attributes[$accountIdentifier] = implode( '|', array(
            $login,
            $email,
            $hash,
            eZUser::passwordHashTypeName( $hashType ),
        ) );

        $object = eZContentFunctions::createAndPublishObject( array(
            'parent_node_id'   => (int)$parentNodeId,
            'class_identifier' => (string)$class->attribute( 'identifier' ),
            'creator_id'       => $this->guardian->userId(),
            'attributes'       => $attributes,
        ) );

        if ( !$object instanceof eZContentObject )
        {
            return array(
                'error' => 'Publishing the account failed. Check var/log/error.log — an attribute value '
                         . 'may have been rejected by its datatype.',
            );
        }

        $userId = (int)$object->attribute( 'id' );
        $user   = eZUser::fetch( $userId );

        if ( !$user instanceof eZUser )
        {
            return array(
                'error' => "Object {$userId} was published but carries no account row. The user class "
                         . 'attribute may not have been written; inspect it with exp_content_get.',
            );
        }

        // A published account has an ezuser_setting row in the administration
        // interface; without one set_enabled has nothing to write to.
        if ( !eZUserSetting::fetch( $userId ) instanceof eZUserSetting )
        {
            eZUserSetting::create( $userId, 1 )->store();
        }

        $this->guardian->audit( 'user.create', array(
            'user_id'        => $userId,
            'login'          => $login,
            'parent_node_id' => (int)$parentNodeId,
            'class'          => (string)$class->attribute( 'identifier' ),
        ) );
        $this->invalidateUser( $userId );

        $mainNode = $object->attribute( 'main_node' );

        return array(
            'action'    => 'create',
            'user_id'   => $userId,
            'login'     => $login,
            'email'     => $email,
            'name'      => (string)$object->attribute( 'name' ),
            'node_id'   => $mainNode instanceof eZContentObjectTreeNode
                ? (int)$mainNode->attribute( 'node_id' )
                : null,
            'enabled'   => true,
            'hash_type' => (string)eZUser::passwordHashTypeName( $hashType ),
            'groups'    => $this->groupRows( $object ),
            'performed' => true,
        );
    }

    // ── set_password ─────────────────────────────────────────────────────────

    /**
     * eZUserOperationCollection::password() is the kernel's own password
     * change; it rehashes with the configured type and keeps the ezuser
     * attribute's serialised draft in sync, which a bare setAttribute() would
     * leave pointing at the old hash.
     *
     * It is called directly rather than through eZOperationHandler because the
     * user/password operation lists new_password among its keys: a workflow
     * that halts the operation would persist the plain password into
     * ezoperation_memento. The direct call is what the kernel itself falls back
     * to when the operation is unavailable.
     */
    private function setPassword( $login, $userId, $password )
    {
        if ( $password === null || $password === '' )
        {
            return array( 'error' => 'set_password requires "password".' );
        }

        $user   = $this->resolveUser( $login, $userId );
        $id     = (int)$user->attribute( 'contentobject_id' );
        $object = eZContentObject::fetch( $id );

        if ( !$object instanceof eZContentObject )
        {
            return array( 'error' => "Account {$id} has no content object." );
        }

        $rejection = $this->validatePassword( (string)$password );
        if ( $rejection !== null )
        {
            return array( 'error' => $rejection );
        }

        // Changing another account's password is a content edit on the user
        // object — that is where the administration interface does it. The
        // user/password policy gates the self-service view in kernel/user,
        // which refuses any target but the current user, so checking it here
        // would check the wrong thing.
        $this->guardian->assertCan( $object, 'edit' );

        $result = eZUserOperationCollection::password( $id, (string)$password );

        if ( !is_array( $result ) || ( $result['status'] ?? false ) !== true )
        {
            return array( 'error' => "The kernel refused to change the password of account {$id}." );
        }

        $this->guardian->audit( 'user.set_password', array(
            'user_id' => $id,
            'login'   => (string)$user->attribute( 'login' ),
        ) );
        $this->invalidateUser( $id );

        $reloaded = eZUser::fetch( $id );

        return array(
            'action'    => 'set_password',
            'user_id'   => $id,
            'login'     => (string)$user->attribute( 'login' ),
            'hash_type' => $reloaded instanceof eZUser
                ? (string)eZUser::passwordHashTypeName( $reloaded->attribute( 'password_hash_type' ) )
                : null,
            'performed' => true,
        );
    }

    // ── assign_group ─────────────────────────────────────────────────────────

    private function assignGroup( $login, $userId, $groupNodeId )
    {
        if ( $groupNodeId === null )
        {
            return array( 'error' => 'assign_group requires "group_node_id".' );
        }

        $user   = $this->resolveUser( $login, $userId );
        $id     = (int)$user->attribute( 'contentobject_id' );
        $object = eZContentObject::fetch( $id );

        if ( !$object instanceof eZContentObject )
        {
            return array( 'error' => "Account {$id} has no content object." );
        }

        $groupNode = eZContentObjectTreeNode::fetch( (int)$groupNodeId );
        if ( !$groupNode instanceof eZContentObjectTreeNode )
        {
            return array( 'error' => "Group node {$groupNodeId} does not exist." );
        }

        if ( $this->locationInGroup( $object, (int)$groupNodeId ) instanceof eZContentObjectTreeNode )
        {
            return array(
                'error'     => sprintf(
                    "Account %d is already in group node %d ('%s').",
                    $id,
                    (int)$groupNodeId,
                    (string)$groupNode->attribute( 'name' )
                ),
                'groups'    => $this->groupRows( $object ),
                'performed' => false,
            );
        }

        $class = eZContentClass::fetch( (int)$object->attribute( 'contentclass_id' ) );
        if ( !$class instanceof eZContentClass )
        {
            return array( 'error' => "Could not load the content class of account {$id}." );
        }

        // The account's groups decide its roles: the write account may not
        // put itself into another group.
        $this->guardian->assertNotWriteAccount( $id, 'changes the groups of' );

        // As content/action AddAssignment: edit on the account or the
        // content/manage_locations policy ...
        $this->assertLocationRight( $object );

        // ... and creating its class below the group, because
        // eZContentOperationCollection::addAssignment silently skips nodes the
        // account may not create in, which would report success and change
        // nothing. Check first so a refusal is a refusal.
        $this->guardian->assertCanCreate( $groupNode, $class );

        $mainNodeId = (int)$object->attribute( 'main_node_id' );
        eZContentOperationCollection::addAssignment( $mainNodeId, $id, array( (int)$groupNodeId ) );

        $object = eZContentObject::fetch( $id );
        $added  = $object instanceof eZContentObject
            ? $this->locationInGroup( $object, (int)$groupNodeId )
            : null;

        if ( !$added instanceof eZContentObjectTreeNode )
        {
            return array( 'error' => "The kernel did not add a location for account {$id} under node {$groupNodeId}." );
        }

        $this->guardian->audit( 'user.assign_group', array(
            'user_id'       => $id,
            'login'         => (string)$user->attribute( 'login' ),
            'group_node_id' => (int)$groupNodeId,
            'node_id'       => (int)$added->attribute( 'node_id' ),
        ) );
        $this->invalidateUser( $id );

        return array(
            'action'        => 'assign_group',
            'user_id'       => $id,
            'login'         => (string)$user->attribute( 'login' ),
            'group_node_id' => (int)$groupNodeId,
            'node_id'       => (int)$added->attribute( 'node_id' ),
            'groups'        => $this->groupRows( $object ),
            'performed'     => true,
        );
    }

    // ── remove_group ─────────────────────────────────────────────────────────

    /**
     * Removal drops one location, following kernel/content/action.php's
     * RemoveAssignment: edit on the account or content/manage_locations,
     * then canRemove() or canRemoveLocation() on that location; mechanics from
     * eZContentOperationCollection::removeNodes(), which promotes a new main
     * node and purges the user's policy cache.
     */
    private function removeGroup( $login, $userId, $groupNodeId )
    {
        if ( $groupNodeId === null )
        {
            return array( 'error' => 'remove_group requires "group_node_id".' );
        }

        $user   = $this->resolveUser( $login, $userId );
        $id     = (int)$user->attribute( 'contentobject_id' );
        $object = eZContentObject::fetch( $id );

        if ( !$object instanceof eZContentObject )
        {
            return array( 'error' => "Account {$id} has no content object." );
        }

        $location = $this->locationInGroup( $object, (int)$groupNodeId );
        if ( !$location instanceof eZContentObjectTreeNode )
        {
            return array(
                'error'     => "Account {$id} is not in group node {$groupNodeId}.",
                'groups'    => $this->groupRows( $object ),
                'performed' => false,
            );
        }

        $this->guardian->assertNotWriteAccount( $id, 'changes the groups of' );

        $locations = $object->assignedNodes();
        $remaining = ( is_array( $locations ) ? count( $locations ) : 0 ) - 1;

        // An account with no location is orphaned: it still authenticates, but
        // nothing in the administration interface lists it, so putting it back
        // means hand-editing the tree. Refusing is cheaper than recovering.
        if ( $remaining < 1 )
        {
            return array(
                'action'        => 'remove_group',
                'user_id'       => $id,
                'login'         => (string)$user->attribute( 'login' ),
                'group_node_id' => (int)$groupNodeId,
                'groups'        => $this->groupRows( $object ),
                'performed'     => false,
                'error'         => sprintf(
                    'Node %d is the only group of account %d. Removing it would leave the account with '
                    . 'no location, which the administration interface cannot show or undo. Use '
                    . 'assign_group to add the new group first, or exp_content_write with action '
                    . '"delete" to remove the account altogether.',
                    (int)$groupNodeId,
                    $id
                ),
            );
        }

        // The kernel sends a location that still has children to the full
        // delete confirmation instead of removing it; a user node normally has
        // none, and if it does the caller wants exp_content_write, not this.
        $childCount = (int)$location->childrenCount( false );
        if ( $childCount > 0 )
        {
            return array(
                'action'        => 'remove_group',
                'user_id'       => $id,
                'group_node_id' => (int)$groupNodeId,
                'child_nodes'   => $childCount,
                'performed'     => false,
                'error'         => sprintf(
                    'Node %d holds %d child node(s) below the account. Removing the location would '
                    . 'remove them too, so this is a deletion: use exp_content_write with action '
                    . '"delete" on node %d, which counts and confirms the subtree.',
                    (int)$location->attribute( 'node_id' ),
                    $childCount,
                    (int)$location->attribute( 'node_id' )
                ),
            );
        }

        $this->assertLocationRight( $object );
        if ( !$location->canRemove() && !$location->canRemoveLocation() )
        {
            throw new RuntimeException( sprintf(
                "The write account '%s' may not remove the location %d.",
                $this->guardian->login(),
                (int)$location->attribute( 'node_id' )
            ) );
        }

        $removedNodeId = (int)$location->attribute( 'node_id' );
        eZContentOperationCollection::removeNodes( array( $removedNodeId ) );

        $this->guardian->audit( 'user.remove_group', array(
            'user_id'         => $id,
            'login'           => (string)$user->attribute( 'login' ),
            'group_node_id'   => (int)$groupNodeId,
            'removed_node_id' => $removedNodeId,
            'groups_left'     => $remaining,
        ) );
        $this->invalidateUser( $id );

        $object = eZContentObject::fetch( $id );

        return array(
            'action'          => 'remove_group',
            'user_id'         => $id,
            'login'           => (string)$user->attribute( 'login' ),
            'group_node_id'   => (int)$groupNodeId,
            'removed_node_id' => $removedNodeId,
            'groups'          => $object instanceof eZContentObject ? $this->groupRows( $object ) : array(),
            'performed'       => true,
        );
    }

    // ── set_enabled ──────────────────────────────────────────────────────────

    private function setEnabled( $login, $userId, $enabled )
    {
        if ( $enabled === null )
        {
            return array( 'error' => 'set_enabled requires "enabled".' );
        }

        $enabled = (bool)$enabled;
        $user    = $this->resolveUser( $login, $userId );
        $id      = (int)$user->attribute( 'contentobject_id' );
        $object  = eZContentObject::fetch( $id );

        if ( !$object instanceof eZContentObject )
        {
            return array( 'error' => "Account {$id} has no content object." );
        }

        // Disabling the account the server writes as would take the tool
        // offline with it, and it could not be used to undo the change.
        if ( !$enabled && strcasecmp( (string)$user->attribute( 'login' ), $this->guardian->login() ) === 0 )
        {
            return array(
                'action'    => 'set_enabled',
                'user_id'   => $id,
                'login'     => (string)$user->attribute( 'login' ),
                'performed' => false,
                'error'     => sprintf(
                    "Account '%s' is the write account this server acts as. Disabling it would remove "
                    . 'the only way to re-enable it through these tools. Do it in the administration '
                    . 'interface if that is really the intent.',
                    (string)$user->attribute( 'login' )
                ),
            );
        }

        $this->guardian->assertCan( $object, 'edit' );

        $setting = eZUserSetting::fetch( $id );
        if ( !$setting instanceof eZUserSetting )
        {
            $setting = eZUserSetting::create( $id, $enabled ? 1 : 0 );
        }

        $before = (bool)$setting->attribute( 'is_enabled' );

        // setAttribute() drops the account's sessions and purges its policy
        // cache on the way down; the view cache is ours to clear.
        $setting->setAttribute( 'is_enabled', $enabled ? 1 : 0 );
        $setting->store();

        if ( $before !== $enabled )
        {
            eZContentCacheManager::clearContentCacheIfNeeded( $id );
        }

        $this->guardian->audit( 'user.set_enabled', array(
            'user_id' => $id,
            'login'   => (string)$user->attribute( 'login' ),
            'enabled' => $enabled,
        ) );
        $this->invalidateUser( $id );

        return array(
            'action'         => 'set_enabled',
            'user_id'        => $id,
            'login'          => (string)$user->attribute( 'login' ),
            'enabled'        => $enabled,
            'enabled_before' => $before,
            'performed'      => true,
        );
    }

    // ── kill_sessions / unlock ───────────────────────────────────────────────

    /**
     * kill_sessions ends every session of the account, as the session view
     * setup/session does (policy setup/administrate); unlock resets the
     * failed-login counter as the "Reset" of the view user/setting does
     * (policy user/preferences -- "setting" is a view, not a policy function).
     */
    private function sessionAction( $action, $login, $userId, $confirm )
    {
        $user = $this->resolveUser( $login, $userId );
        $id   = (int)$user->attribute( 'contentobject_id' );
        $name = (string)$user->attribute( 'login' );
        if ( $action === 'kill_sessions' )
        {
            $this->guardian->assertPolicy( 'setup', 'administrate' );
        }
        else
        {
            $this->guardian->assertPolicy( 'user', 'preferences' );
        }

        if ( $action === 'kill_sessions' && strcasecmp( $name, $this->guardian->login() ) === 0 )
        {
            return array( 'action' => $action, 'user_id' => $id, 'login' => $name, 'performed' => false,
                          'error' => "Account '{$name}' is the write account this server acts as; its sessions are not ended from here." );
        }

        $before = $action === 'unlock' ? eZUser::failedLoginAttemptsByUserID( $id ) : null;
        if ( $confirm !== true )
        {
            return array(
                'action'    => $action,
                'user_id'   => $id,
                'login'     => $name,
                'performed' => false,
                'failed_login_attempts' => $before,
                'confirmation_required' => true,
                'message'   => $action === 'kill_sessions'
                    ? "Ending every session of '{$name}' signs the account out everywhere. Repeat with \"confirm\": true."
                    : "Unlocking '{$name}' resets its failed-login counter ({$before}). Repeat with \"confirm\": true.",
            );
        }

        if ( $action === 'kill_sessions' )
        {
            eZSession::getHandlerInstance()->deleteByUserIDs( array( $id ) );
            $this->guardian->audit( 'user.kill_sessions', array( 'user_id' => $id, 'login' => $name ) );
            $this->invalidateUser( $id );

            return array( 'action' => $action, 'user_id' => $id, 'login' => $name, 'performed' => true );
        }

        eZUser::setFailedLoginAttempts( $id, 0, true );
        $this->guardian->audit( 'user.unlock', array( 'user_id' => $id, 'login' => $name, 'failed_before' => $before ) );
        $this->invalidateUser( $id );

        return array( 'action' => $action, 'user_id' => $id, 'login' => $name, 'performed' => true,
                      'failed_login_attempts_before' => $before,
                      'failed_login_attempts' => eZUser::failedLoginAttemptsByUserID( $id ),
                      'locked' => eZUser::fetch( $id )->isLocked() );
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * Locations of an account change with edit on its object or the
     * content/manage_locations policy, as content/action checks them for
     * AddAssignment and RemoveAssignment.
     */
    private function assertLocationRight( eZContentObject $object )
    {
        $user = $this->guardian->user();
        if ( $object->checkAccess( 'edit' ) !== 1 && !$user->hasManageLocations() )
        {
            throw new RuntimeException( sprintf(
                "The write account '%s' may change the groups of account %d neither by edit nor by content/manage_locations.",
                $this->guardian->login(),
                (int)$object->attribute( 'id' )
            ) );
        }
    }

    /**
     * @return eZUser
     * @throws RuntimeException when neither identifier resolves to an account.
     */
    private function resolveUser( $login, $userId )
    {
        if ( $login !== null && $login !== '' )
        {
            $user = eZUser::fetchByName( (string)$login );
            if ( !$user instanceof eZUser )
            {
                throw new RuntimeException( "No user account with login '{$login}'." );
            }

            return $user;
        }

        if ( $userId !== null )
        {
            $user = eZUser::fetch( (int)$userId );
            if ( !$user instanceof eZUser )
            {
                throw new RuntimeException( "No user account with user id {$userId}." );
            }

            return $user;
        }

        throw new RuntimeException( 'Give either "login" or "user_id" to identify the account.' );
    }

    /**
     * The user class is configuration, not a constant: an installation may
     * carry several classes that hold accounts, and [UserSettings] UserClassID
     * names the one new accounts are made from.
     *
     * @return eZContentClass|null
     */
    private function userClass()
    {
        $siteIni = eZINI::instance();
        if ( !$siteIni->hasVariable( 'UserSettings', 'UserClassID' ) )
        {
            return null;
        }

        $class = eZContentClass::fetch( (int)$siteIni->variable( 'UserSettings', 'UserClassID' ) );

        return $class instanceof eZContentClass ? $class : null;
    }

    /**
     * @return string|null Identifier of the class's ezuser attribute.
     */
    private function accountAttributeIdentifier( eZContentClass $class )
    {
        foreach ( $class->fetchAttributes() as $attribute )
        {
            if ( (string)$attribute->attribute( 'data_type_string' ) === 'ezuser' )
            {
                return (string)$attribute->attribute( 'identifier' );
            }
        }

        return null;
    }

    /**
     * Runs the same checks eZUserType applies to an edit form, before anything
     * is written. Doing it here turns a half-created object into a refusal.
     *
     * @return string|null Reason, or null when the account data is acceptable.
     */
    private function validateAccount( $login, $email, $password, $existingUserId )
    {
        $errorText = '';
        if ( !eZUser::validateLoginName( $login, $errorText ) )
        {
            return "Login '{$login}' is rejected by [UserSettings] UserNameValidationRegex: {$errorText}";
        }

        $existing = eZUser::fetchByName( $login );
        if ( $existing instanceof eZUser
            && (int)$existing->attribute( 'contentobject_id' ) !== (int)$existingUserId )
        {
            return sprintf(
                "Login '%s' already belongs to account %d. Logins are unique; pick another one.",
                $login,
                (int)$existing->attribute( 'contentobject_id' )
            );
        }

        if ( !eZMail::validate( $email ) )
        {
            return "'{$email}' is not a valid email address.";
        }

        if ( eZUser::requireUniqueEmail() )
        {
            $byEmail = eZUser::fetchByEmail( $email );
            if ( $byEmail instanceof eZUser
                && (int)$byEmail->attribute( 'contentobject_id' ) !== (int)$existingUserId )
            {
                return sprintf(
                    "Email '%s' already belongs to account %d, and [UserSettings] RequireUniqueEmail is on.",
                    $email,
                    (int)$byEmail->attribute( 'contentobject_id' )
                );
            }
        }

        return $this->validatePassword( $password );
    }

    /**
     * @return string|null Reason, or null when the password is acceptable.
     *                     The password itself is never named in the reason.
     */
    private function validatePassword( $password )
    {
        if ( !eZUser::validatePassword( $password ) )
        {
            $minimum = eZINI::instance()->hasVariable( 'UserSettings', 'MinPasswordLength' )
                ? (int)eZINI::instance()->variable( 'UserSettings', 'MinPasswordLength' )
                : 3;

            return "The password is shorter than [UserSettings] MinPasswordLength ({$minimum} characters).";
        }

        if ( strtolower( (string)$password ) === 'password' )
        {
            return 'The kernel rejects "password" as a password.';
        }

        return null;
    }

    /**
     * Group membership is read from the tree rather than from eZUser::groups(),
     * which answers from the user policy cache and can lag a write in this
     * long-lived process.
     */
    private function groupRows( eZContentObject $object )
    {
        $rows = array();

        foreach ( (array)$object->assignedNodes() as $node )
        {
            if ( !$node instanceof eZContentObjectTreeNode )
            {
                continue;
            }

            $parent = $node->attribute( 'parent' );
            if ( !$parent instanceof eZContentObjectTreeNode )
            {
                continue;
            }

            $rows[] = array(
                'node_id'   => (int)$parent->attribute( 'node_id' ),
                'object_id' => (int)$parent->attribute( 'contentobject_id' ),
                'name'      => (string)$parent->attribute( 'name' ),
                'user_node_id' => (int)$node->attribute( 'node_id' ),
                'is_main'   => (int)$node->attribute( 'node_id' ) === (int)$object->attribute( 'main_node_id' ),
            );
        }

        return $rows;
    }

    /**
     * @return eZContentObjectTreeNode|null The account's location under $groupNodeId.
     */
    private function locationInGroup( eZContentObject $object, $groupNodeId )
    {
        foreach ( (array)$object->assignedNodes() as $node )
        {
            if ( $node instanceof eZContentObjectTreeNode
                && (int)$node->attribute( 'parent_node_id' ) === (int)$groupNodeId )
            {
                return $node;
            }
        }

        return null;
    }

    private function roleRows( eZUser $user )
    {
        $rows = array();

        foreach ( (array)$user->roles() as $role )
        {
            if ( $role instanceof eZRole )
            {
                $rows[] = array(
                    'id'   => (int)$role->attribute( 'id' ),
                    'name' => (string)$role->attribute( 'name' ),
                );
            }
        }

        return $rows;
    }

    /**
     * Catching unknown identifiers up front turns a silent no-op — eZ ignores
     * attributes it does not recognise — into an explicit error.
     */
    private function unknownAttributes( eZContentClass $class, array $attributes )
    {
        $known   = $this->attributeIdentifiers( $class );
        $unknown = array();

        foreach ( array_keys( $attributes ) as $identifier )
        {
            if ( !in_array( (string)$identifier, $known, true ) )
            {
                $unknown[] = (string)$identifier;
            }
        }

        return $unknown;
    }

    private function attributeIdentifiers( eZContentClass $class )
    {
        $identifiers = array();
        foreach ( $class->fetchAttributes() as $attribute )
        {
            $identifiers[] = (string)$attribute->attribute( 'identifier' );
        }

        return $identifiers;
    }

    /**
     * Drops what a user write invalidates.
     *
     * expMcpWriteGuard::invalidate() covers the content object and its view
     * caches, but an account has two more layers it does not know about: the
     * per-user policy cache under var/cache (the "user-info" cache), and the
     * $GLOBALS handle the ezuser datatype parks its eZUser instance in. Both
     * outlive a single tool call in this long-lived process, so a later read
     * would otherwise answer with the pre-write account.
     */
    private function invalidateUser( $userId )
    {
        $userId = (int)$userId;

        $this->guardian->invalidate( array( $userId ) );

        eZUser::purgeUserCacheByUserId( $userId );
        unset( $GLOBALS['eZUserObject_' . $userId] );
    }
}
