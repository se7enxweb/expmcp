<?php
/**
 * exp_role_describe — reads the permission system.
 *
 * "Why was that refused?" is one of the hardest questions to answer in this
 * CMS by reading files, because the answer lives in roles, policies, policy
 * limitations and role assignments — none of which are in the source tree.
 *
 * It is also the natural companion to the Phase 2 write gate: when
 * exp_content_write reports that the write account may not do something, this
 * is the tool that explains what that account *can* do.
 *
 * Read-only, so it is always available.
 */
class expMcpRoleTool extends expMcpToolBase
{
    public static function description()
    {
        return 'Reads the permission system: roles with their policies, or the effective access of one '
             . 'user. Without arguments, lists all roles. With "role", lists that role\'s policies. '
             . 'With "login", reports which roles that account holds and — if "module" and "function" '
             . 'are given — whether it may perform that operation, including policy limitations. Use '
             . 'this to explain why a write was refused.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'role' => array(
                    'type'        => 'string',
                    'description' => 'Role name to describe. Omit to list all roles.',
                ),
                'login' => array(
                    'type'        => 'string',
                    'description' => 'eZ login to report effective access for, e.g. "admin".',
                ),
                'module' => array(
                    'type'        => 'string',
                    'description' => 'With "login": module to check, e.g. "content".',
                ),
                'function' => array(
                    'type'        => 'string',
                    'description' => 'With "login" and "module": function to check, e.g. "create".',
                ),
                'limit' => array( 'type' => 'integer', 'description' => 'Maximum rows to return.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $role = null, $login = null, $module = null, $function = null, $limit = null )
    {
        return $this->guard( function () use ( $role, $login, $module, $function, $limit ) {
            $limit = $this->clampLimit( $limit );

            if ( $login !== null && $login !== '' )
            {
                return $this->describeUser( (string)$login, $module, $function, $limit );
            }

            if ( $role !== null && $role !== '' )
            {
                return $this->describeRole( (string)$role, $limit );
            }

            return $this->listRoles( $limit );
        } );
    }

    private function listRoles( $limit )
    {
        $roles = eZRole::fetchList();
        if ( !is_array( $roles ) )
        {
            return array( 'error' => 'Could not read the role list.' );
        }

        $rows = array();
        foreach ( $roles as $entry )
        {
            if ( !$entry instanceof eZRole )
            {
                continue;
            }

            $policies = $entry->policyList();

            $rows[] = array(
                'id'           => (int)$entry->attribute( 'id' ),
                'name'         => (string)$entry->attribute( 'name' ),
                'policy_count' => is_array( $policies ) ? count( $policies ) : 0,
            );
        }

        return array(
            'total'     => count( $rows ),
            'returned'  => min( count( $rows ), $limit ),
            'roles'     => array_slice( $rows, 0, $limit ),
            'hint'      => 'Pass "role" for its policies, or "login" for a user\'s effective access.',
        );
    }

    private function describeRole( $roleName, $limit )
    {
        $role = eZRole::fetchByName( $roleName );
        if ( !$role instanceof eZRole )
        {
            return array(
                'error'     => "No role named '{$roleName}'.",
                'available' => array_column( $this->listRoles( 200 )['roles'] ?? array(), 'name' ),
            );
        }

        $policies = $this->policyRows( $role, $limit );

        return array(
            'id'           => (int)$role->attribute( 'id' ),
            'name'         => (string)$role->attribute( 'name' ),
            'policy_count' => $policies['total'],
            'policies'     => $policies['rows'],
        ) + ( $policies['truncated'] ? array( 'policies_truncated' => $policies['total'] - count( $policies['rows'] ) ) : array() );
    }

    /**
     * A policy with no module restriction grants everything; that is easy to
     * miss when reading raw rows, so it is spelled out.
     */
    private function policyRows( eZRole $role, $limit )
    {
        $policies = $role->policyList();
        $rows     = array();

        foreach ( is_array( $policies ) ? $policies : array() as $policy )
        {
            $moduleName   = (string)$policy->attribute( 'module_name' );
            $functionName = (string)$policy->attribute( 'function_name' );

            $row = array(
                'module'   => $moduleName,
                'function' => $functionName,
            );

            if ( $moduleName === '*' )
            {
                $row['grants'] = 'everything in every module';
            }
            elseif ( $functionName === '*' )
            {
                $row['grants'] = "every function in module '{$moduleName}'";
            }

            $limitations = $policy->attribute( 'limitations' );
            if ( is_array( $limitations ) && $limitations !== array() )
            {
                $row['limitations'] = $this->limitationRows( $limitations );
            }

            $rows[] = $row;
        }

        return array(
            'total'     => count( $rows ),
            'rows'      => array_slice( $rows, 0, $limit ),
            'truncated' => count( $rows ) > $limit,
        );
    }

    private function limitationRows( array $limitations )
    {
        $described = array();

        foreach ( $limitations as $limitation )
        {
            if ( !is_object( $limitation ) || !method_exists( $limitation, 'attribute' ) )
            {
                continue;
            }

            $values = $limitation->attribute( 'values' );
            $list   = array();

            foreach ( is_array( $values ) ? $values : array() as $value )
            {
                $list[] = is_object( $value ) && method_exists( $value, 'attribute' )
                    ? (string)$value->attribute( 'value' )
                    : (string)$value;
            }

            $described[] = array(
                'identifier' => (string)$limitation->attribute( 'identifier' ),
                'values'     => $list,
            );
        }

        return $described;
    }

    private function describeUser( $login, $module, $function, $limit )
    {
        $user = eZUser::fetchByName( $login );
        if ( !$user instanceof eZUser )
        {
            return array( 'error' => "No eZ account with login '{$login}'." );
        }

        $roles     = $user->roles();
        $roleNames = array();

        foreach ( is_array( $roles ) ? $roles : array() as $entry )
        {
            if ( $entry instanceof eZRole )
            {
                $roleNames[] = (string)$entry->attribute( 'name' );
            }
        }

        $result = array(
            'login'   => $login,
            'user_id' => (int)$user->attribute( 'contentobject_id' ),
            'roles'   => $roleNames,
        );

        if ( $module === null || $module === '' )
        {
            $result['hint'] = 'Pass "module" and "function" to check a concrete operation.';

            return $result;
        }

        $access = $user->hasAccessTo( (string)$module, $function !== null && $function !== '' ? (string)$function : false );

        $result['checked'] = array(
            'module'   => (string)$module,
            'function' => $function === null ? '*' : (string)$function,
        );

        $accessWord = is_array( $access ) ? ( $access['accessWord'] ?? 'unknown' ) : 'unknown';
        $result['access'] = $accessWord;

        // "limited" is the interesting case: allowed, but only within the
        // limitations, which is exactly what surprises people.
        if ( $accessWord === 'limited' && isset( $access['policies'] ) && is_array( $access['policies'] ) )
        {
            $result['limitations'] = array_slice( $access['policies'], 0, $limit );
            $result['note'] = 'Access is granted only within these policy limitations.';
        }

        return $result;
    }
}
