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
 *
 * Fixed ids (a dataset import keeps the ids of the source): "create_role"
 * with "role_id" and "add_policy" with "policy_id" use that id only when it
 * is free. eZPersistentObject::storeObject() UPDATEs a row whose key exists,
 * so a taken id would silently overwrite another role or policy: the id is
 * looked up raw first and refused. After a fixed-id insert the sequence is
 * corrected (expMcpDatasetIdAllocator::correctSequences()), outside any
 * transaction.
 *
 * Limitations of "add_policy" are checked against the module's
 * function_definition (the FunctionList of its module.php), as role/edit
 * offers them: the identifier must be one the function knows (Class,
 * ParentClass, Section, Subtree, Node, StateGroup_<identifier>, Owner,
 * Group, Language, SiteAccess, ParentOwner, ParentGroup, ParentDepth,
 * NewSection, NewState, UserSection, ...), and each value must be one the
 * kernel would list for it. Subtree values are given as node ids and
 * stored as the node's path string, as role/policyedit does after browsing;
 * Node values stay node ids, as the kernel stores them.
 *
 * Everything that touches the kernel is in the protected methods at the end
 * ("kernel access"), so the rules above run in the unit tests against a
 * subclass without a database.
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
             . '("module", "function", "limitations" as identifier => values, checked against the identifiers and '
             . 'values the function allows; Subtree and Node values are node ids; optional "policy_id", only '
             . 'when that id is free) and "remove_policy" ("policy_id") on a role; "create_role" ("role" as the '
             . 'new name, optional "role_id", only when that id is free). Never changes the roles of the write '
             . 'account or its groups, nor a role it holds. Every action needs "confirm": true, and a group target '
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
                'role_id'          => array( 'type' => 'integer', 'description' => 'The role by id. create_role: the id to use, only if free.' ),
                'target_object_id' => array( 'type' => 'integer', 'description' => 'assign/unassign: content object id of the user or user group.' ),
                'login'            => array( 'type' => 'string', 'description' => 'assign/unassign: the user by login instead of target_object_id.' ),
                'limit_identifier' => array( 'type' => 'string', 'enum' => array( 'Subtree', 'Section' ), 'description' => 'assign: limit the assignment.' ),
                'limit_value'      => array( 'type' => 'string', 'description' => 'assign: node id (Subtree) or section id (Section).' ),
                'module'           => array( 'type' => 'string', 'description' => 'add_policy: module, or * for every module.' ),
                'function'         => array( 'type' => 'string', 'description' => 'add_policy: function, or * for every function.' ),
                'limitations'      => array( 'type' => 'object', 'description' => 'add_policy: limitation identifier => list of values, e.g. '
                                                                                  . '{"Section": [1], "Subtree": [2], "Class": [1, 16]}. Subtree and Node take node ids.' ),
                'policy_id'        => array( 'type' => 'integer', 'description' => 'remove_policy: the policy. add_policy: the id to use, only if free.' ),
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
                        return $this->addPolicy( $role, $role_id, $module, $function, $limitations, $policy_id, $confirm );
                    case 'remove_policy':
                        return $this->removePolicy( $role, $role_id, $policy_id, $confirm );
                    case 'create_role':
                        return $this->createRole( $role, $role_id, $confirm );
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
        $targetObjectId = (int)$target['id'];

        $own = $this->writeGuard->ownIdentity();
        if ( in_array( $targetObjectId, $own, true ) )
        {
            throw new RuntimeException( sprintf( "Object %d is the write account '%s' or one of its groups; expmcp never changes the roles of the account it acts as.",
                $targetObjectId, $this->writeGuard->login() ) );
        }

        $isGroup = (bool)$target['is_group'];
        $users   = $isGroup ? (int)$target['users'] : 1;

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
                $limitPath = ctype_digit( $limitValue ) ? $this->nodePath( (int)$limitValue ) : null;
                if ( $limitPath === null )
                {
                    throw new RuntimeException( "Node {$limitValue} does not exist." );
                }
            }
            elseif ( !ctype_digit( $limitValue ) || !$this->sectionExists( (int)$limitValue ) )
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

        if ( $assign )
        {
            $this->assignToUser( $role, $targetObjectId, strtolower( $limitIdent ), $limitValue );
        }
        else
        {
            $this->removeUserAssignment( $role, $targetObjectId );
        }
        $this->expire( array( $targetObjectId ) );

        $this->writeGuard->audit( 'role.' . $action, array( 'role_id' => (int)$role->attribute( 'id' ), 'role' => (string)$role->attribute( 'name' ),
                                                            'target_object_id' => $targetObjectId, 'is_group' => $isGroup, 'users' => $users,
                                                            'limit' => $limitIdent !== '' ? array( $limitIdent => $limitValue ) : null ) );

        return array( 'action' => $action, 'performed' => true, 'role_id' => (int)$role->attribute( 'id' ), 'role' => (string)$role->attribute( 'name' ),
                      'target_object_id' => $targetObjectId, 'is_group' => $isGroup, 'users' => $users,
                      'limit_identifier' => $limitIdent ?: null, 'limit_value' => $limitValue ?: null );
    }

    private function addPolicy( $roleName, $roleId, $module, $function, $limitations, $policyId, $confirm )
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
        $functions = $module === '*' ? null : $this->moduleFunctions( $module );
        if ( $module !== '*' && $functions === null )
        {
            throw new RuntimeException( "There is no module '{$module}'." );
        }
        if ( $functions !== null && $function !== '*' && !array_key_exists( $function, $functions ) )
        {
            throw new RuntimeException( sprintf( "Module '%s' has no function '%s'. Its functions: %s.",
                $module, $function, $functions ? implode( ', ', array_keys( $functions ) ) : '(none)' ) );
        }
        if ( $limitations !== null && !is_array( $limitations ) )
        {
            throw new RuntimeException( '"limitations" is an object of limitation identifier => list of values.' );
        }
        $limitations = (array)$limitations;
        if ( $limitations && ( $module === '*' || $function === '*' ) )
        {
            throw new RuntimeException( 'Limitations need one module and one function.' );
        }

        $presetId = null;
        if ( $policyId !== null )
        {
            $presetId = (int)$policyId;
            if ( $presetId < 1 )
            {
                throw new RuntimeException( '"policy_id" must be a positive integer.' );
            }
            $taken = $this->policyRow( $presetId );
            if ( $taken !== null )
            {
                throw new RuntimeException( sprintf(
                    'Policy id %d is taken (role %d, %s/%s); refusing to overwrite it. Leave out "policy_id" to get a new id.',
                    $presetId, (int)( $taken['role_id'] ?? 0 ), (string)( $taken['module_name'] ?? '' ), (string)( $taken['function_name'] ?? '' )
                ) );
            }
        }

        $warnings = array();
        $limits   = $limitations ? $this->validLimitations( $module, $function, (array)$functions[$function], $limitations, $warnings ) : array();

        $details = array( 'role' => (string)$role->attribute( 'name' ), 'module' => $module, 'function' => $function, 'limitations' => $limits );
        if ( $presetId !== null )
        {
            $details['policy_id'] = $presetId;
        }
        $refusal = $this->confirmation( 'add_policy', $confirm, null, null, $details );
        if ( $refusal !== null )
        {
            return $warnings ? $refusal + array( 'warnings' => $warnings ) : $refusal;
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

        $newId = $this->appendPolicy( $role, $module, $function, $limits, $presetId );
        if ( $presetId !== null && $newId !== $presetId )
        {
            throw new RuntimeException( "The policy was stored as {$newId} instead of {$presetId}." );
        }
        // Only after the insert is committed: on MySQL the correction is an
        // ALTER TABLE, which commits implicitly.
        $sequences = $presetId !== null ? $this->correctSequences( array( 'ezpolicy' ) ) : null;

        $this->expire( array() );
        $this->writeGuard->audit( 'role.add_policy', array( 'role_id' => (int)$role->attribute( 'id' ), 'policy_id' => $newId,
                                                            'preset_id' => $presetId !== null,
                                                            'module' => $module, 'function' => $function, 'limitations' => $limits ) );

        $answer = array( 'action' => 'add_policy', 'performed' => true, 'role_id' => (int)$role->attribute( 'id' ),
                         'policy_id' => $newId, 'module' => $module, 'function' => $function, 'limitations' => $limits );
        if ( $sequences !== null )
        {
            $answer['sequences'] = $sequences;
        }
        if ( $warnings )
        {
            $answer['warnings'] = $warnings;
        }

        return $answer;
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
        self::inTransaction( static function () use ( $policy )
        {
            $policy->removeThis();
        } );
        $this->expire( array() );
        $this->writeGuard->audit( 'role.remove_policy', array( 'role_id' => (int)$role->attribute( 'id' ), 'policy_id' => (int)$policyId ) );

        return array( 'action' => 'remove_policy', 'performed' => true, 'role_id' => (int)$role->attribute( 'id' ), 'policy_id' => (int)$policyId );
    }

    private function createRole( $name, $roleId, $confirm )
    {
        $this->writeGuard->assertPolicy( 'role', 'create' );
        $name = trim( (string)$name );
        if ( $name === '' || mb_strlen( $name ) > 255 )
        {
            throw new RuntimeException( 'create_role requires "role", the new name (at most 255 characters).' );
        }
        if ( $this->roleByName( $name ) )
        {
            throw new RuntimeException( "A role '{$name}' exists already." );
        }
        $presetId = null;
        if ( $roleId !== null )
        {
            $presetId = (int)$roleId;
            if ( $presetId < 1 )
            {
                throw new RuntimeException( '"role_id" must be a positive integer.' );
            }
            $taken = $this->roleRow( $presetId );
            if ( $taken !== null )
            {
                throw new RuntimeException( sprintf(
                    "Role id %d is taken by role '%s'; refusing to overwrite it. Leave out \"role_id\" to get a new id.",
                    $presetId, (string)( $taken['name'] ?? '' )
                ) );
            }
        }
        $details = array( 'role' => $name );
        if ( $presetId !== null )
        {
            $details['role_id'] = $presetId;
        }
        $refusal = $this->confirmation( 'create_role', $confirm, null, null, $details );
        if ( $refusal !== null )
        {
            return $refusal;
        }
        $newRole = $this->newRole( $name, $presetId );
        $newRole->store();
        $newId = (int)$newRole->attribute( 'id' );
        if ( $presetId !== null && $newId !== $presetId )
        {
            throw new RuntimeException( "The role was stored as {$newId} instead of {$presetId}." );
        }
        $sequences = $presetId !== null ? $this->correctSequences( array( 'ezrole' ) ) : null;

        $this->writeGuard->audit( 'role.create_role', array( 'role_id' => $newId, 'role' => $name, 'preset_id' => $presetId !== null ) );

        $answer = array( 'action' => 'create_role', 'performed' => true, 'role_id' => $newId, 'role' => $name,
                         'note' => 'The role has no policies and no assignments yet.' );
        if ( $sequences !== null )
        {
            $answer['sequences'] = $sequences;
        }

        return $answer;
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * Checks limitations against what the function defines and converts
     * Subtree values (node ids) into path strings.
     *
     * @param array    $defined     the function's limitations, identifier => definition (module.php)
     * @param array    $limitations identifier => value or list of values
     * @param string[] $warnings    receives values that could not be checked
     * @return array identifier => list of values as they are stored
     * @throws RuntimeException naming the first identifier or value the function does not allow
     */
    private function validLimitations( $module, $function, array $defined, array $limitations, array &$warnings )
    {
        $limits = array();
        foreach ( $limitations as $identifier => $values )
        {
            $identifier = (string)$identifier;
            if ( !array_key_exists( $identifier, $defined ) )
            {
                throw new RuntimeException( sprintf( "%s/%s has no limitation '%s'. It allows: %s.",
                    $module, $function, $identifier, $defined ? implode( ', ', array_keys( $defined ) ) : '(none)' ) );
            }
            $list = array();
            foreach ( is_array( $values ) ? $values : array( $values ) as $value )
            {
                if ( !is_scalar( $value ) || trim( (string)$value ) === '' )
                {
                    throw new RuntimeException( "Limitation '{$identifier}': every value must be a number or a string." );
                }
                $list[] = trim( (string)$value );
            }
            $list = array_values( array_unique( $list ) );
            if ( !$list )
            {
                throw new RuntimeException( "Limitation '{$identifier}' needs at least one value." );
            }

            $definition = is_array( $defined[$identifier] ) ? $defined[$identifier] : array();
            if ( $identifier === 'Subtree' )
            {
                $list = $this->subtreePaths( $list );
            }
            elseif ( $identifier === 'Node' )
            {
                foreach ( $list as $value )
                {
                    if ( !ctype_digit( $value ) || $this->nodePath( (int)$value ) === null )
                    {
                        throw new RuntimeException( "Limitation 'Node': node {$value} does not exist." );
                    }
                }
            }
            else
            {
                $allowed = $this->allowedValues( $definition );
                if ( $allowed === null && ( isset( $definition['class'] ) || isset( $definition['function'] ) ) )
                {
                    $warnings[] = "The values of limitation '{$identifier}' could not be listed; they were not checked.";
                }
                elseif ( $allowed !== null )
                {
                    $unknown = array_values( array_diff( $list, $allowed ) );
                    if ( $unknown )
                    {
                        throw new RuntimeException( sprintf( "Limitation '%s' does not allow %s. Allowed: %s.",
                            $identifier, implode( ', ', $unknown ), implode( ', ', array_slice( $allowed, 0, 50 ) )
                            . ( count( $allowed ) > 50 ? ', ...' : '' ) ) );
                    }
                }
            }
            $limits[$identifier] = $list;
        }

        return $limits;
    }

    /**
     * Subtree values as path strings. A node id is converted (as
     * role/policyedit does); a path string is accepted when it is the path
     * of an existing node.
     *
     * @param string[] $values
     * @return string[]
     */
    private function subtreePaths( array $values )
    {
        $paths = array();
        foreach ( $values as $value )
        {
            if ( ctype_digit( $value ) )
            {
                $path = $this->nodePath( (int)$value );
                if ( $path === null )
                {
                    throw new RuntimeException( "Limitation 'Subtree': node {$value} does not exist." );
                }
            }
            elseif ( preg_match( '#^/(\d+/)+$#', $value ) )
            {
                $nodeId = (int)basename( rtrim( $value, '/' ) );
                $path   = $this->nodePath( $nodeId );
                if ( $path !== $value )
                {
                    throw new RuntimeException( "Limitation 'Subtree': no node has the path {$value}." );
                }
            }
            else
            {
                throw new RuntimeException( "Limitation 'Subtree': {$value} is neither a node id nor a path string." );
            }
            $paths[] = $path;
        }

        return array_values( array_unique( $paths ) );
    }

    /**
     * The values a limitation allows, as role/edit lists them: the fixed
     * "values" of its definition, or what its class/function returns.
     *
     * @return string[]|null null when the definition names no values (Node,
     *                       Subtree, or a free-form limitation) or listing them failed
     */
    private function allowedValues( array $definition )
    {
        if ( !empty( $definition['values'] ) && is_array( $definition['values'] ) )
        {
            $values = array();
            foreach ( $definition['values'] as $pair )
            {
                if ( is_array( $pair ) && isset( $pair['value'] ) )
                {
                    $values[] = (string)$pair['value'];
                }
            }

            return $values;
        }
        if ( isset( $definition['class'], $definition['function'] ) )
        {
            return $this->limitationValueIds( $definition );
        }

        return null;
    }

    private function role( $name, $id )
    {
        $role = null;
        if ( $id !== null )
        {
            $role = $this->roleById( (int)$id );
        }
        elseif ( $name !== null && $name !== '' )
        {
            $role = $this->roleByName( (string)$name );
        }
        else
        {
            throw new RuntimeException( 'Name the role with "role" or "role_id".' );
        }
        if ( !$role )
        {
            throw new RuntimeException( 'No such role: ' . ( $id !== null ? $id : $name ) . '.' );
        }

        return $role;
    }

    private function assertNotOwnRole( $role )
    {
        $held = array_map( 'intval', $this->heldRoleIds( $this->writeGuard->ownIdentity() ) );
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

    // ── kernel access ────────────────────────────────────────────────────────

    /** @return eZRole|null */
    protected function roleById( $id )
    {
        $role = eZRole::fetch( (int)$id );

        return $role instanceof eZRole ? $role : null;
    }

    /** @return eZRole|null */
    protected function roleByName( $name )
    {
        $role = eZRole::fetchByName( (string)$name );

        return $role instanceof eZRole ? $role : null;
    }

    /**
     * The raw ezrole row with this id, any version, or null. Raw on purpose:
     * eZRole::fetch() only sees version 0, but a preset key would UPDATE a
     * row of any version.
     */
    protected function roleRow( $id )
    {
        $row = eZPersistentObject::fetchObject( eZRole::definition(), null, array( 'id' => (int)$id ), false );

        return is_array( $row ) ? $row : null;
    }

    /** The raw ezpolicy row with this id, or null. */
    protected function policyRow( $id )
    {
        $row = eZPersistentObject::fetchObject( eZPolicy::definition(), null, array( 'id' => (int)$id ), false );

        return is_array( $row ) ? $row : null;
    }

    /** @return int[] the roles held by these content objects (users and groups) */
    protected function heldRoleIds( array $objectIds )
    {
        return (array)eZRole::fetchIDListByUser( $objectIds );
    }

    /**
     * The functions of a module and their limitations (FunctionList of its
     * module.php, as role/edit reads it), or null when there is no such module.
     *
     * @return array|null function => array( limitation identifier => definition )
     */
    protected function moduleFunctions( $module )
    {
        $mod = eZModule::exists( (string)$module );
        if ( !$mod instanceof eZModule )
        {
            return null;
        }
        $functions = $mod->attribute( 'available_functions' );

        return is_array( $functions ) ? $functions : array();
    }

    /**
     * The ids role/edit offers for a limitation with a class/function
     * definition (Class, Section, Language, SiteAccess, StateGroup_*, ...).
     *
     * @return string[]|null null when the list cannot be built
     */
    protected function limitationValueIds( array $definition )
    {
        $class = (string)$definition['class'];
        if ( !class_exists( $class ) )
        {
            return null;
        }
        try
        {
            $object = new $class( array() );
            $list   = call_user_func_array( array( $object, (string)$definition['function'] ),
                                            isset( $definition['parameter'] ) ? (array)$definition['parameter'] : array() );
        }
        catch ( Throwable $e )
        {
            return null;
        }
        if ( !is_array( $list ) )
        {
            return null;
        }
        $ids = array();
        foreach ( $list as $entry )
        {
            if ( is_array( $entry ) && isset( $entry['id'] ) )
            {
                $ids[] = (string)$entry['id'];
            }
            elseif ( is_object( $entry ) && method_exists( $entry, 'attribute' ) )
            {
                $ids[] = (string)$entry->attribute( 'id' );
            }
        }

        return $ids;
    }

    /** The path string of a node, or null when it does not exist. */
    protected function nodePath( $nodeId )
    {
        $row = eZContentObjectTreeNode::fetch( (int)$nodeId, false, false );

        return is_array( $row ) && isset( $row['path_string'] ) ? (string)$row['path_string'] : null;
    }

    protected function sectionExists( $sectionId )
    {
        return eZSection::fetch( (int)$sectionId ) instanceof eZSection;
    }

    /**
     * The user or user group an assignment is about.
     *
     * @return array 'id', 'is_group', 'users' (accounts below a group)
     */
    protected function target( $objectId, $login )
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

        return array( 'id' => (int)$object->attribute( 'id' ), 'is_group' => !$isUser,
                      'users' => $isUser ? 1 : $this->groupUserCount( $object ) );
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
     * Assigns the role to the object, as role/assign does.
     *
     * @param string $limitIdent '' or subtree/section
     * @param string $limitValue node id (subtree; eZRole::assignToUser() resolves the path) or section id
     */
    protected function assignToUser( $role, $targetObjectId, $limitIdent, $limitValue )
    {
        self::inTransaction( static function () use ( $role, $targetObjectId, $limitIdent, $limitValue )
        {
            $role->assignToUser( $targetObjectId, $limitIdent, $limitValue );
            eZRole::expireCache();
        } );
    }

    /** Removes every assignment of the role to the object. */
    protected function removeUserAssignment( $role, $targetObjectId )
    {
        self::inTransaction( static function () use ( $role, $targetObjectId )
        {
            $role->removeUserAssignment( $targetObjectId );
            eZRole::expireCache();
        } );
    }

    /**
     * Runs $fn in one transaction with database errors as exceptions: a
     * failing statement rolls back and answers an error instead of stopping
     * the process.
     */
    private static function inTransaction( callable $fn )
    {
        expMcpDatasetImportGuard::withDbExceptions( null, static function () use ( $fn )
        {
            expMcpDatasetImportGuard::transaction( eZDB::instance(), $fn );
        } );
    }

    /**
     * A new, unstored role, with $presetId as its id when given (checked to
     * be free by the caller).
     *
     * @return eZRole
     */
    protected function newRole( $name, $presetId )
    {
        $role = eZRole::create( (string)$name );
        if ( $presetId !== null )
        {
            $role->setAttribute( 'id', (int)$presetId );
        }

        return $role;
    }

    /**
     * Stores a policy with its limitations, as eZRole::appendPolicy() does,
     * with $presetId as its id when given (checked to be free by the caller).
     *
     * @return int the id of the new policy
     */
    protected function appendPolicy( $role, $module, $function, array $limits, $presetId )
    {
        if ( $presetId === null )
        {
            return (int)$role->appendPolicy( $module, $function, $limits )->attribute( 'id' );
        }
        $policy = eZPolicy::create( (int)$role->attribute( 'id' ), $module, $function );
        $policy->setAttribute( 'original_id', 0 );
        $policy->setAttribute( 'id', (int)$presetId );
        self::inTransaction( static function () use ( $policy, $limits )
        {
            $policy->store();
            foreach ( $limits as $identifier => $values )
            {
                $policy->appendLimitation( $identifier, $values );
            }
        } );

        return (int)$policy->attribute( 'id' );
    }

    /**
     * Moves the sequences of $tables past their highest id. Runs outside
     * any transaction (ALTER TABLE commits implicitly on MySQL).
     *
     * @return array per table what was done
     */
    protected function correctSequences( array $tables )
    {
        $allocator = new expMcpDatasetIdAllocator( expMcpDatasetIdAllocator::MODE_PRESERVE, eZDB::instance() );

        return $allocator->correctSequences( $tables );
    }

    /**
     * What the role views do after a change: role caches, the accounts'
     * policy caches, the content view cache.
     */
    protected function expire( array $objectIds )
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
    protected function grantCheck()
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
