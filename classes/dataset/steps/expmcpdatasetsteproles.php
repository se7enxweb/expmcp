<?php
/**
 * Import step 5: roles, policies, limitations and role assignments.
 *
 * Package file roles.json:
 *
 *   [{"id": 7, "name": "Editor",
 *     "policies": [{"id": 340, "module": "content", "function": "read",
 *                   "limitations": {"Subtree": ["/1/2/600/"], "Class": ["50"]}}],
 *     "assignments": [{"contentobject_id": 12, "limit_identifier": "Subtree", "limit_value": "/1/2/600/"}]}]
 *
 * Roles are found again by id and name (preserve) or by name (remap):
 *
 *   - same id, same name: matched. Unless SkipExisting, its policies are
 *     replaced by the package's; a "* / *" policy the target role has and the
 *     package lacks (or that is left out, see below) is kept (the import
 *     account must not lock itself out).
 *   - same id, other name; or the name under another id (preserve): refused.
 *   - otherwise created, with the package id in preserve mode.
 *
 * The package is untrusted, so this step does less than exp_role_write
 * could:
 *
 *   - a "* / *" policy of the package is left out (warning), unless the rule
 *     file says [Import] AllowFullAccessRoles=true;
 *   - an assignment to a user or group the package does not carry (an
 *     account of the target such as the anonymous user or the
 *     administrator) is left out (warning), under the same switch;
 *   - a role the importing account holds itself (expMcpWriteGuard::
 *     ownIdentity(), context option ProtectedIdentity) is never changed:
 *     no policy replaced, no assignment added;
 *   - a limitation value or assignment limit that names a record the
 *     package carries but the import did not map (refused or skipped) is
 *     dropped with a warning, never kept as an id that could mean another
 *     record; a limitation that loses every value, or has an identifier
 *     that is not a plain name, refuses its whole policy (dropping the
 *     limitation would widen it).
 *
 * Policy ids are preserved when free; a taken policy id is never written
 * over: that policy is refused with a warning. Limitation and limitation
 * value ids are always kernel ids. A Subtree or Node value whose node does
 * not exist in the target is warned about ('limitation-target-missing').
 *
 * Assignments go to the target object of the package's user group through
 * eZRole::assignToUser(), which skips an assignment that exists already.
 * The step never removes an assignment.
 */
class expMcpDatasetStepRoles extends expMcpDatasetStepBase
{
    const STEP = 5;

    /** Inventory kind => remap kind, for the ids the package carries. */
    const CARRIED_KINDS = array(
        'objects'  => 'object',
        'nodes'    => 'node',
        'classes'  => 'class',
        'sections' => 'section',
        'states'   => 'state',
    );

    public function run( expMcpDatasetImportContext $context, $budgetSeconds = null )
    {
        $result    = new expMcpDatasetStepResult( self::STEP, 'roles', $context );
        $inventory = $this->env->package()->inventory();
        $mapping   = $context->allocator()->mapping();
        if ( $context->isPreserve() )
        {
            $mapping = self::matchPreserved( $mapping, $inventory, new expMcpDatasetDbTargetProbe() );
        }
        $remap = new expMcpDatasetRemap( $mapping, $context->mode() );
        $remap->setCarried( self::carried( $inventory ) );
        $roles = $this->packageList( 'roles.json' );

        $allowFull = (bool)$this->env->rule( 'import', 'allow_full_access_roles', false );
        $held      = $this->heldRoleIds( (array)$context->option( 'ProtectedIdentity', array() ) );
        $packageObjects = array_flip( $this->env->package()->objectIds() );
        foreach ( $roles as $row )
        {
            $this->importRole( $context, $result, $remap, $row, $packageObjects, $allowFull, $held );
        }

        eZRole::expireCache();
        if ( class_exists( 'eZExpiryHandler' ) )
        {
            $handler = eZExpiryHandler::instance();
            $handler->setTimestamp( 'user-info-cache', time() );
            $handler->setTimestamp( 'user-access-cache', time() );
            $handler->store();
        }
        foreach ( $remap->unmapped() as $kind => $ids )
        {
            $result->warn( 'limitation-id-kept', 'Limitation values name ids the package did not carry; they were kept as they are.',
                           array( 'kind' => $kind, 'ids' => array_slice( $ids, 0, 50 ) ) );
        }
        foreach ( $remap->dropped() as $kind => $ids )
        {
            $result->warn( 'limitation-id-dropped', 'Limitation values or assignment limits name records of the package the import did not write; they were left out.',
                           array( 'kind' => $kind, 'ids' => array_slice( $ids, 0, 50 ) ) );
        }
        return $result->toArray();
    }

    /**
     * kind => ids the package carries. Kernel-free.
     */
    public static function carried( array $inventory )
    {
        $out = array();
        foreach ( self::CARRIED_KINDS as $inventoryKind => $kind )
        {
            $out[$kind] = array_keys( isset( $inventory[$inventoryKind] ) ? (array)$inventory[$inventoryKind] : array() );
        }
        return $out;
    }

    /**
     * Preserve mode, a run without the steps that mapped the records: a
     * package id counts as imported when the target holds it with the
     * package's key (remote_id, identifier).
     *
     * @param expMcpDatasetTargetProbe $probe
     */
    public static function matchPreserved( array $mapping, array $inventory, $probe )
    {
        $probeKinds = array( 'object' => 'object', 'node' => 'node', 'class' => 'class', 'section' => 'section', 'state' => 'state' );
        foreach ( self::CARRIED_KINDS as $inventoryKind => $kind )
        {
            $records = isset( $inventory[$inventoryKind] ) ? (array)$inventory[$inventoryKind] : array();
            $open    = array();
            foreach ( $records as $id => $record )
            {
                if ( !isset( $mapping[$kind][(int)$id] ) )
                {
                    $open[(int)$id] = self::keyOf( $inventoryKind, $record );
                }
            }
            if ( !$open )
            {
                continue;
            }
            foreach ( $probe->keysById( $probeKinds[$kind], array_keys( $open ) ) as $id => $key )
            {
                if ( $open[(int)$id] !== '' && (string)$key === $open[(int)$id] )
                {
                    $mapping[$kind][(int)$id] = (int)$id;
                }
            }
        }
        return $mapping;
    }

    private static function keyOf( $kind, $record )
    {
        if ( $kind === 'states' )
        {
            return (int)$record['group_id'] . '/' . (string)$record['identifier'];
        }
        if ( is_array( $record ) )
        {
            return (string)( $record['remote_id'] ?? $record['identifier'] ?? '' );
        }
        return (string)$record;
    }

    /**
     * The limitations of a package policy with remapped values. Kernel-free.
     * Values the remap drops are left out; see policyLimitations() for
     * whether the policy may be written at all.
     *
     * @return array identifier => string[]
     */
    public static function mapLimitations( array $limitations, expMcpDatasetRemap $remap )
    {
        return self::policyLimitations( $limitations, $remap )['limitations'];
    }

    /**
     * The limitations of a package policy with remapped values, and whether
     * the policy must be refused: an identifier that is not a plain name, or
     * a limitation whose every value was dropped, would make the written
     * policy wider than the package's. Kernel-free.
     *
     * @return array 'limitations' (identifier => string[]), 'refused' (string|null, why), 'dropped' (int)
     */
    public static function policyLimitations( array $limitations, expMcpDatasetRemap $remap )
    {
        $out     = array();
        $refused = null;
        $dropped = 0;
        foreach ( $limitations as $identifier => $values )
        {
            if ( !preg_match( '/^[A-Za-z][A-Za-z0-9_]*\z/', (string)$identifier ) )
            {
                $refused = 'a limitation identifier is not a plain name';
                continue;
            }
            $out[$identifier] = array();
            $given = 0;
            foreach ( (array)$values as $value )
            {
                if ( !is_scalar( $value ) )
                {
                    $refused = 'a limitation value is not a text';
                    continue;
                }
                $given++;
                $mapped = $remap->limitationValue( $identifier, $value );
                if ( $mapped === null )
                {
                    $dropped++;
                    continue;
                }
                $out[$identifier][] = $mapped;
            }
            if ( $given > 0 && $out[$identifier] === array() )
            {
                $refused = "every value of the limitation {$identifier} names a record the import did not write";
            }
        }
        return array( 'limitations' => $out, 'refused' => $refused, 'dropped' => $dropped );
    }

    /**
     * Whether a package policy row is "* / *".
     */
    public static function isFullAccess( array $policy )
    {
        return isset( $policy['module'], $policy['function'] ) && $policy['module'] === '*' && $policy['function'] === '*';
    }

    private function importRole( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result,
                                 expMcpDatasetRemap $remap, array $row, array $packageObjects, $allowFull, array $held )
    {
        $id   = isset( $row['id'] ) ? (int)$row['id'] : 0;
        $name = isset( $row['name'] ) && is_scalar( $row['name'] ) ? (string)$row['name'] : '';
        if ( $id <= 0 || $name === '' )
        {
            $result->warn( 'role-invalid', 'A role of the package has no id or name.', array( 'role_id' => $id ) );
            return;
        }
        $def    = eZRole::definition();
        $byName = self::rawRow( $def, array( 'name' => $name, 'version' => 0 ) );
        $existing = null;
        if ( $context->isPreserve() )
        {
            $byId = self::rawRow( $def, array( 'id' => $id ) );
            if ( $byId && ( $byId['name'] !== $name || (int)$byId['version'] !== 0 ) )
            {
                $result->warn( 'role-id-taken', 'The role id is used by another role in the target; nothing written.', array( 'role_id' => $id ) );
                return;
            }
            if ( !$byId && $byName )
            {
                $result->warn( 'role-name-taken', 'The role name exists under another id in the target; nothing written.',
                               array( 'role_id' => $id, 'target_id' => (int)$byName['id'] ) );
                return;
            }
            $existing = $byId;
        }
        else
        {
            $existing = $byName;
        }

        if ( $existing && in_array( (int)$existing['id'], $held, true ) )
        {
            $context->allocator()->record( 'role', $id, (int)$existing['id'] );
            $result->warn( 'role-held-by-import-account', 'The importing account holds this role itself; it was left unchanged (no policies, no assignments).',
                           array( 'role_id' => (int)$existing['id'] ) );
            $result->count( 'roles_protected' );
            return;
        }

        $policies = array();
        $leftOut  = 0;
        foreach ( isset( $row['policies'] ) ? (array)$row['policies'] : array() as $policyRow )
        {
            if ( !is_array( $policyRow ) )
            {
                continue;
            }
            if ( self::isFullAccess( $policyRow ) && !$allowFull )
            {
                $leftOut++;
                continue;
            }
            $policies[] = $policyRow;
        }
        if ( $leftOut )
        {
            $result->warn( 'role-full-access-refused', 'The package role grants */*; that policy was left out ([Import] AllowFullAccessRoles is not true).',
                           array( 'role_id' => $id, 'role' => $name ) );
            $result->count( 'policies_refused', $leftOut );
        }

        try
        {
            $role = expMcpDatasetImportGuard::transaction( eZDB::instance(), function () use ( $context, $result, $remap, $existing, $id, $name, $policies, $allowFull )
            {
                if ( $existing )
                {
                    $role = eZRole::fetch( (int)$existing['id'] );
                    if ( $context->option( 'SkipExisting', false ) )
                    {
                        $result->count( 'roles_skipped' );
                        return $role;
                    }
                    $packageFull = false;
                    foreach ( $policies as $policyRow )
                    {
                        $packageFull = $packageFull || self::isFullAccess( $policyRow );
                    }
                    $keepAll = $this->hasAllPolicy( $role ) && !$packageFull;
                    foreach ( $role->policyList() as $policy )
                    {
                        if ( $keepAll && $policy->attribute( 'module_name' ) === '*' && $policy->attribute( 'function_name' ) === '*' )
                        {
                            continue;
                        }
                        $policy->removeThis();
                    }
                    if ( $keepAll )
                    {
                        $result->warn( 'role-all-policy-kept', 'The target role grants */*, the imported role does not; the */* policy was kept.',
                                       array( 'role_id' => (int)$existing['id'] ) );
                    }
                    $result->count( 'roles_matched' );
                }
                else
                {
                    $role = eZRole::create( $name );
                    $presetId = $context->allocator()->targetId( 'role', $id );
                    if ( $presetId !== null )
                    {
                        $role->setAttribute( 'id', $presetId );
                    }
                    $role->store();
                    if ( $presetId !== null )
                    {
                        if ( (int)$role->attribute( 'id' ) !== $presetId )
                        {
                            throw new RuntimeException( "The role was stored as {$role->attribute( 'id' )} instead of {$presetId}." );
                        }
                        $context->allocator()->touch( 'ezrole' );
                    }
                    $result->count( 'roles_created' );
                }

                foreach ( $policies as $policyRow )
                {
                    $this->importPolicy( $context, $result, $remap, $role, $policyRow, $existing !== null );
                }
                return $role;
            } );
        }
        catch ( Throwable $e )
        {
            $result->warn( 'role-failed', 'The role could not be written; nothing of it was changed.',
                           array( 'role_id' => $id, 'error' => substr( $e->getMessage(), 0, 200 ) ) );
            $result->count( 'roles_failed' );
            return;
        }
        $context->allocator()->record( 'role', $id, (int)$role->attribute( 'id' ) );
        if ( $existing && $context->option( 'SkipExisting', false ) )
        {
            $this->assign( $context, $result, $remap, $role, $row, $packageObjects, $allowFull );
            return;
        }
        $role = eZRole::fetch( (int)$role->attribute( 'id' ) );

        $this->assign( $context, $result, $remap, $role, $row, $packageObjects, $allowFull );
    }

    private function importPolicy( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result,
                                   expMcpDatasetRemap $remap, eZRole $role, array $row, $replacing )
    {
        $policyId = isset( $row['id'] ) ? (int)$row['id'] : 0;
        $module   = isset( $row['module'] ) && is_string( $row['module'] ) ? $row['module'] : '';
        $function = isset( $row['function'] ) && is_string( $row['function'] ) ? $row['function'] : '';
        if ( !preg_match( '/^(\*|[a-z0-9_]+)\z/', $module ) || !preg_match( '/^(\*|[a-z0-9_]+)\z/', $function ) )
        {
            $result->warn( 'policy-invalid', 'A policy of the package has no valid module or function.', array( 'policy_id' => $policyId ) );
            return;
        }
        $mapped = self::policyLimitations( isset( $row['limitations'] ) && is_array( $row['limitations'] ) ? $row['limitations'] : array(), $remap );
        if ( $mapped['refused'] !== null )
        {
            $result->warn( 'policy-refused', 'A policy was left out: ' . $mapped['refused'] . '; writing it would grant more than the package says.',
                           array( 'policy_id' => $policyId, 'role_id' => (int)$role->attribute( 'id' ) ) );
            $result->count( 'policies_refused' );
            return;
        }
        $policy = eZPolicy::create( (int)$role->attribute( 'id' ), $module, $function );
        $policy->setAttribute( 'original_id', 0 );
        $presetId = $policyId > 0 ? $context->allocator()->targetId( 'policy', $policyId ) : null;
        if ( $presetId !== null )
        {
            if ( self::rawRow( eZPolicy::definition(), array( 'id' => $presetId ) ) )
            {
                $result->warn( 'policy-id-taken', 'The policy id is used in the target; the policy was not written.',
                               array( 'policy_id' => $policyId, 'role_id' => (int)$role->attribute( 'id' ) ) );
                return;
            }
            $policy->setAttribute( 'id', $presetId );
        }
        $policy->store();
        if ( $presetId !== null )
        {
            $context->allocator()->touch( 'ezpolicy' );
        }
        if ( $policyId > 0 )
        {
            $context->allocator()->record( 'policy', $policyId, (int)$policy->attribute( 'id' ) );
        }
        foreach ( $mapped['limitations'] as $identifier => $values )
        {
            if ( !$values )
            {
                continue;
            }
            $policy->appendLimitation( $identifier, $values );
            $this->checkNodeValues( $result, $identifier, $values, $policyId );
        }
        // a matched role gets its policies replaced: not a new record of the dataset
        $result->count( $replacing ? 'policies_replaced' : 'policies_created' );
    }

    private function checkNodeValues( expMcpDatasetStepResult $result, $identifier, array $values, $policyId )
    {
        $kind = expMcpDatasetRemap::limitationKind( $identifier );
        if ( $kind !== 'node' && $kind !== 'subtree' )
        {
            return;
        }
        foreach ( $values as $value )
        {
            $nodeId = ( $kind === 'node' ) ? (int)$value : (int)basename( rtrim( (string)$value, '/' ) );
            $row = $nodeId > 0 ? self::rawRow( eZContentObjectTreeNode::definition(), array( 'node_id' => $nodeId ) ) : null;
            if ( !$row || ( $kind === 'subtree' && $row['path_string'] !== (string)$value ) )
            {
                $result->warn( 'limitation-target-missing', 'A Node or Subtree limitation names a location that does not exist in the target.',
                               array( 'policy_id' => (int)$policyId, 'identifier' => (string)$identifier, 'node_id' => $nodeId ) );
            }
        }
    }

    private function assign( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result,
                             expMcpDatasetRemap $remap, eZRole $role, array $row, array $packageObjects, $allowFull )
    {
        foreach ( isset( $row['assignments'] ) ? (array)$row['assignments'] : array() as $assignment )
        {
            if ( !is_array( $assignment ) )
            {
                continue;
            }
            $oldObject = isset( $assignment['contentobject_id'] ) ? (int)$assignment['contentobject_id'] : 0;
            $roleCtx   = array( 'role_id' => (int)$role->attribute( 'id' ), 'object_id' => $oldObject );
            if ( !isset( $packageObjects[$oldObject] ) && !$allowFull )
            {
                $result->warn( 'assignment-outside-dataset', 'A role assignment names a user or group the package does not carry; '
                               . 'an import never assigns roles to accounts of the target. It was left out.', $roleCtx );
                $result->count( 'assignments_refused' );
                continue;
            }
            $target = isset( $packageObjects[$oldObject] ) ? $remap->idOrDrop( 'object', $oldObject ) : $oldObject;
            $object = $target ? eZContentObject::fetch( $target ) : null;
            if ( !$object instanceof eZContentObject )
            {
                $result->warn( 'assignment-target-missing', 'A role assignment names a user or group that is not in the target; it was skipped.',
                               $roleCtx );
                continue;
            }
            if ( self::isAccountClass( $object->contentClass() ) && !$allowFull )
            {
                $result->warn( 'assignment-to-account', 'A role assignment names a user account; it was left out.', $roleCtx );
                $result->count( 'assignments_refused' );
                continue;
            }
            $identifier = isset( $assignment['limit_identifier'] ) && is_scalar( $assignment['limit_identifier'] ) ? (string)$assignment['limit_identifier'] : '';
            $value      = isset( $assignment['limit_value'] ) && is_scalar( $assignment['limit_value'] ) ? (string)$assignment['limit_value'] : '';
            $ident      = '';
            $limit      = '';
            if ( strcasecmp( $identifier, 'Subtree' ) === 0 )
            {
                $path   = $remap->pathString( $value );
                $nodeId = $path === null ? 0 : (int)basename( rtrim( $path, '/' ) );
                $node   = $nodeId > 0 ? self::rawRow( eZContentObjectTreeNode::definition(), array( 'node_id' => $nodeId ) ) : null;
                if ( !$node || $node['path_string'] !== $path )
                {
                    $result->warn( 'assignment-subtree-missing', 'A Subtree role assignment names a location that does not exist in the target; it was skipped.',
                                   array( 'role_id' => (int)$role->attribute( 'id' ), 'node_id' => $nodeId ) );
                    continue;
                }
                $ident = 'subtree';
                $limit = $nodeId;
            }
            elseif ( strcasecmp( $identifier, 'Section' ) === 0 )
            {
                $section = ctype_digit( $value ) ? $remap->idOrDrop( 'section', (int)$value ) : null;
                if ( $section === null )
                {
                    $result->warn( 'assignment-section-missing', 'A Section role assignment names a section the import did not write; it was skipped.',
                                   array( 'role_id' => (int)$role->attribute( 'id' ) ) );
                    continue;
                }
                $ident = 'section';
                $limit = $section;
            }
            elseif ( $identifier !== '' )
            {
                $result->warn( 'assignment-limit-unknown', 'A role assignment has an unknown limitation; it was skipped.',
                               array( 'role_id' => (int)$role->attribute( 'id' ), 'identifier' => $identifier ) );
                continue;
            }
            try
            {
                expMcpDatasetImportGuard::transaction( eZDB::instance(), function () use ( $role, $object, $ident, $limit )
                {
                    $role->assignToUser( (int)$object->attribute( 'id' ), $ident, $limit );
                } );
            }
            catch ( Throwable $e )
            {
                $result->warn( 'assignment-failed', 'A role assignment could not be stored.',
                               $roleCtx + array( 'error' => substr( $e->getMessage(), 0, 200 ) ) );
                continue;
            }
            $result->count( 'assignments' );
        }
    }

    /**
     * The role ids held by the given objects (the importing account and its groups).
     *
     * @param int[] $objectIds
     * @return int[]
     */
    private function heldRoleIds( array $objectIds )
    {
        $objectIds = array_values( array_filter( array_map( 'intval', $objectIds ) ) );
        if ( !$objectIds )
        {
            return array();
        }
        $rows = $this->env->db()->arrayQuery( 'SELECT DISTINCT role_id FROM ezuser_role WHERE contentobject_id IN ('
                                              . implode( ', ', $objectIds ) . ')' );
        $ids = array();
        foreach ( $rows ?: array() as $row )
        {
            $ids[] = (int)$row['role_id'];
        }
        return array_values( array_unique( $ids ) );
    }

    private function hasAllPolicy( eZRole $role )
    {
        foreach ( $role->policyList() as $policy )
        {
            if ( $policy->attribute( 'module_name' ) === '*' && $policy->attribute( 'function_name' ) === '*' )
            {
                return true;
            }
        }
        return false;
    }
}
