<?php
/**
 * exp_role_write — who may do what: assign and unassign roles, add and
 * remove policies, create roles.
 *
 * The most sensitive write there is, so it has more gates than any other:
 *  - [Security] AllowRoleWrite must be true in expmcp.ini, on top of the
 *    write gate; otherwise every action is refused;
 *  - the write account's own roles are never changed: no assignment to or
 *    from the write account or a group it belongs to, and no policy change
 *    on a role it holds (it could otherwise widen its own rights);
 *  - every action needs "confirm": true, and an assignment to or from a
 *    group also "confirm_users" equal to the number of accounts in it;
 *  - the kernel's PreventPrivilegeEscalation check (expRoleGrantCheck)
 *    applies as in role/assign and role/edit: the write account can only
 *    grant what it holds itself; where the kernel has no such check, only a
 *    write account with full access may change roles at all;
 *  - the policies role/assign, role/create and role/update of the write
 *    account, then the role caches are expired and the content view cache
 *    cleared, as the role views do.
 */
class expMcpRoleWriteTool extends expMcpToolBase
{
    const ACTIONS = array( 'assign', 'unassign', 'add_policy', 'remove_policy', 'create_role' );

    public static function description()
    {
        return 'Changes roles and their assignments. WRITES TO THE CMS AND ITS PERMISSIONS. Refused entirely '
             . 'unless [Security] AllowRoleWrite=true in expmcp.ini. Actions: "assign" / "unassign" a role '
             . '("role" name or "role_id") to or from a user or user group ("target_object_id", or "login"), '
             . 'optionally limited ("limit_identifier" Subtree or Section, "limit_value"); "add_policy" '
             . '("module", "function", "limitations" as identifier => values) and "remove_policy" ("policy_id") '
             . 'on a role; "create_role" ("role" as the new name). Never changes the roles of the write account '
             . 'or its groups, nor a role it holds. Every action needs "confirm": true, and a group target '
             . '"confirm_users" equal to its number of accounts. The write account cannot grant more than it '
             . 'holds itself.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'           => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Operation to perform.' ),
                'role'             => array( 'type' => 'string', 'description' => 'The role by name (create_role: the new name).' ),
                'role_id'          => array( 'type' => 'integer', 'description' => 'The role by id.' ),
                'target_object_id' => array( 'type' => 'integer', 'description' => 'assign/unassign: content object id of the user or user group.' ),
                'login'            => array( 'type' => 'string', 'description' => 'assign/unassign: the user by login instead of target_object_id.' ),
                'limit_identifier' => array( 'type' => 'string', 'enum' => array( 'Subtree', 'Section' ), 'description' => 'assign: limit the assignment.' ),
                'limit_value'      => array( 'type' => 'string', 'description' => 'assign: node id (Subtree) or section id (Section).' ),
                'module'           => array( 'type' => 'string', 'description' => 'add_policy: module, or * for every module.' ),
                'function'         => array( 'type' => 'string', 'description' => 'add_policy: function, or * for every function.' ),
                'limitations'      => array( 'type' => 'object', 'description' => 'add_policy: limitation identifier => list of values, e.g. {"Section": [1]}.' ),
                'policy_id'        => array( 'type' => 'integer', 'description' => 'remove_policy: the policy.' ),
                'confirm'          => array( 'type' => 'boolean', 'description' => 'Must be true for every action.' ),
                'confirm_users'    => array( 'type' => 'integer', 'description' => 'assign/unassign to a group: the number of accounts in it.' ),
            ),
            'required'             => array( 'action' ),
            'additionalProperties' => false,
        );
    }

    public function run( $action, $role = null, $role_id = null, $target_object_id = null, $login = null, $limit_identifier = null,
                         $limit_value = null, $module = null, $function = null, $limitations = null, $policy_id = null,
                         $confirm = null, $confirm_users = null )
    {
        return $this->guard( function () use ( $action, $role, $role_id, $target_object_id, $login, $limit_identifier, $limit_value,
                                               $module, $function, $limitations, $policy_id, $confirm, $confirm_users ) {
            try
            {
                $this->assertWritable( (string)$action );
                if ( !expMcpSettings::flag( $this->ini, 'Security', 'AllowRoleWrite', false ) )
                {
                    return array(
                        'action'    => (string)$action,
                        'performed' => false,
                        'error'     => 'Role changes are off: [Security] AllowRoleWrite is not true in expmcp.ini.',
                        'hint'      => 'Changing roles changes who may do what; it is switched on per installation, see doc/security.md.',
                    );
                }
                if ( !in_array( $action, self::ACTIONS, true ) )
                {
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
                }

                switch ( $action )
                {
                    case 'assign':
                    case 'unassign':
                        return $this->assignment( $action === 'assign', $role, $role_id, $target_object_id, $login,
                                                  $limit_identifier, $limit_value, $confirm, $confirm_users );
                    case 'add_policy':
                        return $this->addPolicy( $role, $role_id, $module, $function, $limitations, $confirm );
                    case 'remove_policy':
                        return $this->removePolicy( $role, $role_id, $policy_id, $confirm );
                    case 'create_role':
                        return $this->createRole( $role, $confirm );
                }
            }
            catch ( RuntimeException $e )
            {
                return array( 'action' => (string)$action, 'performed' => false, 'error' => $e->getMessage() );
            }

            return array( 'error' => 'Unreachable.' );
        } );
    }

    // ── actions ──────────────────────────────────────────────────────────────

    private function assignment( $assign, $roleName, $roleId, $targetId, $login, $limitIdentArg, $limitValueArg, $confirm, $confirmUsers )
    {
        $action = $assign ? 'assign' : 'unassign';
        $this->writeGuard->assertPolicy( 'role', 'assign' );
        $role   = $this->role( $roleName, $roleId );
        $target = $this->target( $targetId, $login );
        $targetObjectId = (int)$target->attribute( 'id' );

        $own = $this->ownIdentity();
        if ( in_array( $targetObjectId, $own, true ) )
        {
            throw new RuntimeException( sprintf( "Object %d is the write account '%s' or one of its groups; expmcp never changes the roles of the account it acts as.",
                $targetObjectId, $this->writeGuard->login() ) );
        }

        $isGroup = !in_array( (int)$target->attribute( 'contentclass_id' ), array_map( 'intval', eZUser::contentClassIDs() ), true );
        $users   = $isGroup ? $this->groupUserCount( $target ) : 1;

        $limitIdent = '';
        $limitValue = '';
        $limitPath  = '';
        if ( $assign && $limitIdentArg !== null && $limitIdentArg !== '' )
        {
            $limitIdent = (string)$limitIdentArg;
            $limitValue = (string)$limitValueArg;
            if ( !in_array( $limitIdent, array( 'Subtree', 'Section' ), true ) || $limitValue === '' )
            {
                throw new RuntimeException( '"limit_identifier" is Subtree or Section and needs "limit_value".' );
            }
            if ( $limitIdent === 'Subtree' )
            {
                $node = eZContentObjectTreeNode::fetch( (int)$limitValue );
                if ( !$node )
                {
                    throw new RuntimeException( "Node {$limitValue} does not exist." );
                }
                $limitPath = (string)$node->attribute( 'path_string' );
            }
            elseif ( !eZSection::fetch( (int)$limitValue ) )
            {
                throw new RuntimeException( "Section {$limitValue} does not exist." );
            }
        }

        $refusal = $this->confirmation( $action, $confirm, $isGroup ? $users : null, $confirmUsers,
            array( 'role' => (string)$role->attribute( 'name' ), 'target_object_id' => $targetObjectId, 'is_group' => $isGroup, 'users' => $users ) );
        if ( $refusal !== null )
        {
            return $refusal;
        }

        $check = $assign ? $this->grantCheck() : null;
        if ( is_array( $check ) )
        {
            return array( 'action' => $action, 'performed' => false ) + $check;
        }
        if ( $assign && $check !== true )
        {
            $refused = $check->uncovered( expRoleGrantCheck::narrowByAssignment( expRoleGrantCheck::grantsOfRole( $role ),
                                          strtolower( $limitIdent ), $limitIdent === 'Subtree' ? $limitPath : $limitValue ) );
            if ( $refused )
            {
                return array( 'action' => $action, 'performed' => false, 'refused_grants' => array_values( $refused ),
                              'error' => 'The role grants more than the write account holds itself (PreventPrivilegeEscalation).' );
            }
        }

        $db = eZDB::instance();
        $db->begin();
        if ( $assign )
        {
            $role->assignToUser( $targetObjectId, strtolower( $limitIdent ), $limitValue );
        }
        else
        {
            $role->removeUserAssignment( $targetObjectId );
        }
        eZRole::expireCache();
        $db->commit();
        $this->expire( array( $targetObjectId ) );

        $this->writeGuard->audit( 'role.' . $action, array( 'role_id' => (int)$role->attribute( 'id' ), 'role' => (string)$role->attribute( 'name' ),
                                                            'target_object_id' => $targetObjectId, 'is_group' => $isGroup, 'users' => $users,
                                                            'limit' => $limitIdent !== '' ? array( $limitIdent => $limitValue ) : null ) );

        return array( 'action' => $action, 'performed' => true, 'role_id' => (int)$role->attribute( 'id' ), 'role' => (string)$role->attribute( 'name' ),
                      'target_object_id' => $targetObjectId, 'is_group' => $isGroup, 'users' => $users,
                      'limit_identifier' => $limitIdent ?: null, 'limit_value' => $limitValue ?: null );
    }

    private function addPolicy( $roleName, $roleId, $module, $function, $limitations, $confirm )
    {
        $this->writeGuard->assertPolicy( 'role', 'update' );
        $role = $this->role( $roleName, $roleId );
        $this->assertNotOwnRole( $role );
        $module   = trim( (string)$module );
        $function = trim( (string)$function );
        if ( $module === '' || $function === '' )
        {
            throw new RuntimeException( 'add_policy requires "module" and "function" (* for all).' );
        }
        if ( $module !== '*' && eZModule::exists( $module ) === null )
        {
            throw new RuntimeException( "There is no module '{$module}'." );
        }
        $limits = array();
        foreach ( (array)$limitations as $identifier => $values )
        {
            $limits[(string)$identifier] = array_values( array_map( 'strval', (array)$values ) );
        }
        if ( $limits && ( $module === '*' || $function === '*' ) )
        {
            throw new RuntimeException( 'Limitations need one module and one function.' );
        }

        $refusal = $this->confirmation( 'add_policy', $confirm, null, null,
            array( 'role' => (string)$role->attribute( 'name' ), 'module' => $module, 'function' => $function, 'limitations' => $limits ) );
        if ( $refusal !== null )
        {
            return $refusal;
        }

        $check = $this->grantCheck();
        if ( is_array( $check ) )
        {
            return array( 'action' => 'add_policy', 'performed' => false ) + $check;
        }
        if ( $check !== true )
        {
            if ( !$check->covers( $module, $function, $limits ) )
            {
                return array( 'action' => 'add_policy', 'performed' => false,
                              'error' => "The write account cannot grant {$module}/{$function} with these limitations: it does not hold it itself (PreventPrivilegeEscalation)." );
            }
        }

        $policy = $role->appendPolicy( $module === '*' ? '*' : $module, $function === '*' ? '*' : $function, $limits );
        eZRole::expireCache();
        $this->expire( array() );
        $this->writeGuard->audit( 'role.add_policy', array( 'role_id' => (int)$role->attribute( 'id' ), 'policy_id' => (int)$policy->attribute( 'id' ),
                                                            'module' => $module, 'function' => $function, 'limitations' => $limits ) );

        return array( 'action' => 'add_policy', 'performed' => true, 'role_id' => (int)$role->attribute( 'id' ),
                      'policy_id' => (int)$policy->attribute( 'id' ), 'module' => $module, 'function' => $function, 'limitations' => $limits );
    }

    private function removePolicy( $roleName, $roleId, $policyId, $confirm )
    {
        $this->writeGuard->assertPolicy( 'role', 'update' );
        $role = $this->role( $roleName, $roleId );
        $this->assertNotOwnRole( $role );
        $policy = $policyId ? eZPolicy::fetch( (int)$policyId ) : null;
        if ( !$policy instanceof eZPolicy || (int)$policy->attribute( 'role_id' ) !== (int)$role->attribute( 'id' ) )
        {
            throw new RuntimeException( "Role '{$role->attribute( 'name' )}' has no policy {$policyId}." );
        }
        $refusal = $this->confirmation( 'remove_policy', $confirm, null, null,
            array( 'role' => (string)$role->attribute( 'name' ), 'policy_id' => (int)$policyId,
                   'module' => (string)$policy->attribute( 'module_name' ), 'function' => (string)$policy->attribute( 'function_name' ) ) );
        if ( $refusal !== null )
        {
            return $refusal;
        }
        $db = eZDB::instance();
        $db->begin();
        $policy->removeThis();
        $db->commit();
        eZRole::expireCache();
        $this->expire( array() );
        $this->writeGuard->audit( 'role.remove_policy', array( 'role_id' => (int)$role->attribute( 'id' ), 'policy_id' => (int)$policyId ) );

        return array( 'action' => 'remove_policy', 'performed' => true, 'role_id' => (int)$role->attribute( 'id' ), 'policy_id' => (int)$policyId );
    }

    private function createRole( $name, $confirm )
    {
        $this->writeGuard->assertPolicy( 'role', 'create' );
        $name = trim( (string)$name );
        if ( $name === '' || mb_strlen( $name ) > 255 )
        {
            throw new RuntimeException( 'create_role requires "role", the new name (at most 255 characters).' );
        }
        if ( eZRole::fetchByName( $name ) )
        {
            throw new RuntimeException( "A role '{$name}' exists already." );
        }
        $refusal = $this->confirmation( 'create_role', $confirm, null, null, array( 'role' => $name ) );
        if ( $refusal !== null )
        {
            return $refusal;
        }
        $role = eZRole::create( $name );
        $role->store();
        $this->writeGuard->audit( 'role.create_role', array( 'role_id' => (int)$role->attribute( 'id' ), 'role' => $name ) );

        return array( 'action' => 'create_role', 'performed' => true, 'role_id' => (int)$role->attribute( 'id' ), 'role' => $name,
                      'note' => 'The role has no policies and no assignments yet.' );
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function role( $name, $id )
    {
        $role = null;
        if ( $id !== null )
        {
            $role = eZRole::fetch( (int)$id );
        }
        elseif ( $name !== null && $name !== '' )
        {
            $role = eZRole::fetchByName( (string)$name );
        }
        else
        {
            throw new RuntimeException( 'Name the role with "role" or "role_id".' );
        }
        if ( !$role instanceof eZRole )
        {
            throw new RuntimeException( 'No such role: ' . ( $id !== null ? $id : $name ) . '.' );
        }

        return $role;
    }

    private function target( $objectId, $login )
    {
        if ( $login !== null && $login !== '' )
        {
            $user = eZUser::fetchByName( (string)$login );
            if ( !$user instanceof eZUser )
            {
                throw new RuntimeException( "No account with login '{$login}'." );
            }
            $objectId = (int)$user->attribute( 'contentobject_id' );
        }
        if ( $objectId === null )
        {
            throw new RuntimeException( 'Give "target_object_id" (user or user group) or "login".' );
        }
        $object = eZContentObject::fetch( (int)$objectId );
        if ( !$object instanceof eZContentObject )
        {
            throw new RuntimeException( "Object {$objectId} does not exist." );
        }
        $isUser = in_array( (int)$object->attribute( 'contentclass_id' ), array_map( 'intval', eZUser::contentClassIDs() ), true );
        if ( !$isUser && !$this->isUserGroup( $object ) )
        {
            throw new RuntimeException( "Object {$objectId} is neither a user nor a user group." );
        }

        return $object;
    }

    /**
     * A user group: an object in the users tree that holds accounts below
     * it, or of the class [UserSettings] UserGroupClassID.
     */
    private function isUserGroup( eZContentObject $object )
    {
        $ini = eZINI::instance();
        $groupClass = $ini->hasVariable( 'UserSettings', 'UserGroupClassID' ) ? (int)$ini->variable( 'UserSettings', 'UserGroupClassID' ) : 0;
        if ( $groupClass > 0 && (int)$object->attribute( 'contentclass_id' ) === $groupClass )
        {
            return true;
        }
        $node = $object->attribute( 'main_node' );
        $userRoot = (int)eZINI::instance( 'content.ini' )->variable( 'NodeSettings', 'UserRootNode' );

        return $node instanceof eZContentObjectTreeNode && in_array( $userRoot, array_map( 'intval', $node->pathArray() ), true );
    }

    private function groupUserCount( eZContentObject $group )
    {
        $node = $group->attribute( 'main_node' );
        if ( !$node instanceof eZContentObjectTreeNode )
        {
            return 0;
        }

        return (int)$node->subTreeCount( array( 'ClassFilterType' => 'include', 'ClassFilterArray' => eZUser::contentClassIDs(),
                                                'IgnoreVisibility' => true, 'Limitation' => array() ) );
    }

    /**
     * @return int[] The write account and every group it belongs to.
     */
    private function ownIdentity()
    {
        $user = $this->writeGuard->user();
        $ids  = array_map( 'intval', (array)$user->groups() );
        $ids[] = (int)$user->attribute( 'contentobject_id' );

        return array_values( array_unique( $ids ) );
    }

    private function assertNotOwnRole( eZRole $role )
    {
        $held = array_map( 'intval', (array)eZRole::fetchIDListByUser( $this->ownIdentity() ) );
        if ( in_array( (int)$role->attribute( 'id' ), $held, true ) )
        {
            throw new RuntimeException( sprintf( "The write account '%s' holds the role '%s' itself; expmcp never changes the policies of a role the account it acts as holds.",
                $this->writeGuard->login(), (string)$role->attribute( 'name' ) ) );
        }
    }

    private function confirmation( $action, $confirm, $users, $confirmUsers, array $details )
    {
        if ( $confirm !== true )
        {
            return array( 'action' => $action, 'performed' => false ) + $details + array(
                'confirmation_required' => true,
                'message' => "Role changes need \"confirm\": true. Check the details above, then repeat the call with it." );
        }
        if ( $users !== null && ( $confirmUsers === null || (int)$confirmUsers !== (int)$users ) )
        {
            return array( 'action' => $action, 'performed' => false ) + $details + array(
                'confirmation_required' => true,
                'message' => sprintf( 'The target is a group with %d account(s). Repeat the call with "confirm_users": %d.', $users, $users ) );
        }

        return null;
    }

    /**
     * What the role views do after a change: role caches, the accounts'
     * policy caches, the content view cache.
     */
    private function expire( array $objectIds )
    {
        eZRole::expireCache();
        foreach ( $objectIds as $id )
        {
            eZUser::purgeUserCacheByUserId( (int)$id );
        }
        if ( class_exists( 'eZContentCacheManager' ) )
        {
            eZContentCacheManager::clearAllContentCache();
        }
        $this->writeGuard->invalidate( $objectIds );
    }

    /**
     * The PreventPrivilegeEscalation check for the write account.
     *
     * @return object|true|array The kernel's check; true when the write
     *         account has full access (module and function "*"), so it cannot grant more than it has;
     *         an error array when neither applies. Where the kernel has no
     *         check (expRoleGrantCheck missing, or no check for this user),
     *         a limited write account could otherwise add full access to a role and
     *         assign it -- so it is refused instead of skipped.
     */
    private function grantCheck()
    {
        if ( class_exists( 'expRoleGrantCheck' ) )
        {
            $check = expRoleGrantCheck::forCurrentUser();
            if ( $check )
            {
                return $check;
            }
        }

        $access = eZUser::currentUser()->accessArray();
        if ( isset( $access['*']['*'] ) )
        {
            return true;
        }

        return array( 'error' => 'Role changes need the kernel\'s privilege escalation check (expRoleGrantCheck), '
                               . 'or a write account that holds */* itself. Neither applies, so nothing was changed.' );
    }
}
