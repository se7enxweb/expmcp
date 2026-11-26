<?php
/**
 * exp_module — the modules of the installation: their views and the policy
 * functions a role grants on them.
 *
 * Read-only. Reads each module's module.php through eZModule, the way the
 * kernel loads it for a request; nothing is run.
 */
class expMcpModuleTool extends expMcpToolBase
{
    public static function description()
    {
        return 'Lists modules and describes one. "list" (default): every module on the module search path, '
             . 'with the extension it comes from and its view and policy function counts. "describe": the '
             . 'views of one module (script, required policy functions, parameters, navigation part) and its '
             . 'policy functions with their limitations — what a role has to grant to reach a view.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array( 'type' => 'string', 'enum' => array( 'list', 'describe' ), 'description' => 'list (default) or describe.' ),
                'module' => array( 'type' => 'string', 'description' => 'describe: the module name, e.g. content. list: only names containing this.' ),
                'limit'  => array( 'type' => 'integer', 'description' => 'list: rows to return.' ),
                'offset' => array( 'type' => 'integer', 'description' => 'list: rows to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $module = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $module, $limit, $offset ) {
            switch ( $action ?? 'list' )
            {
                case 'list':
                    return $this->listModules( (string)$module, $this->clampLimit( $limit ), max( 0, (int)$offset ) );
                case 'describe':
                    if ( $module === null || $module === '' )
                    {
                        return array( 'error' => 'describe needs "module".' );
                    }
                    return $this->describe( (string)$module );
                default:
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => array( 'list', 'describe' ) );
            }
        } );
    }

    private function searchPath()
    {
        $paths = eZModule::globalPathList();
        if ( !is_array( $paths ) || $paths === array() )
        {
            $paths = eZModule::activeModuleRepositories( true );
        }

        return array_values( array_unique( (array)$paths ) );
    }

    /**
     * @return array name => path, the first path wins as in eZModule::findModule()
     */
    private function modules()
    {
        $found = array();
        foreach ( $this->searchPath() as $path )
        {
            $entries = @scandir( $path );
            foreach ( is_array( $entries ) ? $entries : array() as $entry )
            {
                if ( $entry[0] === '.' || isset( $found[$entry] ) || !is_file( "{$path}/{$entry}/module.php" ) )
                {
                    continue;
                }
                $found[$entry] = $path;
            }
        }
        ksort( $found );

        return $found;
    }

    private static function extensionOf( $path )
    {
        return preg_match( '#(?:^|/)extension/([^/]+)/#', $path . '/', $m ) ? $m[1] : null;
    }

    private function listModules( $filter, $limit, $offset )
    {
        $all = $this->modules();
        if ( $filter !== '' )
        {
            $all = array_filter( $all, static function ( $name ) use ( $filter ) { return str_contains( $name, $filter ); }, ARRAY_FILTER_USE_KEY );
        }

        $rows = array();
        foreach ( array_slice( $all, $offset, $limit, true ) as $name => $path )
        {
            $module = eZModule::exists( $name );
            $rows[] = array(
                'module'           => (string)$name,
                'extension'        => self::extensionOf( $path ),
                'path'             => $this->relativePath( $path . '/' . $name ),
                'views'            => $module instanceof eZModule ? count( (array)$module->attribute( 'views' ) ) : null,
                'policy_functions' => $module instanceof eZModule ? count( (array)$module->attribute( 'available_functions' ) ) : null,
            );
        }

        return array( 'search_path' => array_map( array( $this, 'relativePath' ), $this->searchPath() ) )
             + $this->page( $rows, count( $all ), $offset, $limit );
    }

    private function describe( $name )
    {
        $module = eZModule::exists( $name );
        if ( !$module instanceof eZModule )
        {
            return array(
                'error'     => "There is no module '{$name}'.",
                'hint'      => 'action "list" names them.',
            );
        }

        $views = array();
        foreach ( (array)$module->attribute( 'views' ) as $view => $definition )
        {
            $functions = $definition['functions'] ?? array();
            $views[] = array(
                'view'             => (string)$view,
                'uri'              => '/' . $name . '/' . $view,
                'script'           => $definition['script'] ?? null,
                'functions'        => is_array( $functions ) ? array_values( $functions ) : array( (string)$functions ),
                'params'           => array_values( (array)( $definition['params'] ?? array() ) ),
                'unordered_params' => array_keys( (array)( $definition['unordered_params'] ?? array() ) ),
                'navigation_part'  => $definition['default_navigation_part'] ?? null,
                'post_actions'     => array_values( array_unique( array_merge(
                    array_keys( (array)( $definition['single_post_actions'] ?? array() ) ),
                    array_values( (array)( $definition['post_actions'] ?? array() ) )
                ) ) ),
            );
        }

        $policies = array();
        foreach ( (array)$module->attribute( 'available_functions' ) as $function => $limitations )
        {
            $policies[] = array(
                'function'    => (string)$function,
                'limitations' => array_keys( (array)$limitations ),
            );
        }

        $info = $module->attribute( 'info' );

        return array(
            'module'           => $name,
            'name'             => is_array( $info ) && isset( $info['name'] ) ? (string)$info['name'] : null,
            'extension'        => self::extensionOf( (string)$module->attribute( 'path' ) ),
            'path'             => $this->relativePath( (string)$module->attribute( 'path' ) . '/' . $name ),
            'views'            => $views,
            'policy_functions' => $policies,
            'note'             => $policies === array()
                ? 'The module declares no policy functions: its views need module/* or are open as their functions say.'
                : null,
        );
    }
}
