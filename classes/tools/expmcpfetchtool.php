<?php
/**
 * exp_fetch — introspects and runs template fetch functions.
 *
 * Fetch definitions are spread across function_definition.php files in every
 * module of the kernel and of each active extension, which makes "what can I
 * fetch, and with which parameters" an annoying question to answer by reading.
 *
 * Execution is restricted to functions whose declared operation_types are
 * read-only (an array or a plain string 'read'). That is the module author's
 * own classification, and honouring it keeps this tool inside the read-only
 * half of expmcp. Raw fetches such as ezfind/rawSolrRequest are refused
 * regardless: they would bypass exp_solr_query's restrictions.
 */
class expMcpFetchTool extends expMcpToolBase
{
    public static function description()
    {
        return 'Introspects and executes Exponential template fetch functions. Without "function", '
             . 'lists the fetches a module offers; with it, reports the parameter definition; with '
             . '"execute" set, runs the fetch and returns the result. Only fetches declared read-only '
             . 'may be executed. Refused in any case: raw fetches (ezfind/rawSolrRequest) and every fetch of '
             . 'the search modules (ezfind, ezfindrag, ezfindpdfdeepsearch, ezfindai, cjw_search); use '
             . 'exp_search or exp_solr_query for search. Use this to check what a fetch really returns '
             . 'instead of guessing from template code.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'module' => array(
                    'type'        => 'string',
                    'description' => 'Module name, e.g. "content", "user", "ezfind". Omit to list modules '
                                   . 'that define fetch functions.',
                ),
                'function' => array(
                    'type'        => 'string',
                    'description' => 'Fetch function name, e.g. "list", "node", "object".',
                ),
                'execute' => array(
                    'type'        => 'boolean',
                    'description' => 'Run the fetch instead of only describing it. Pass "parameters" for the required parameters of the fetch.',
                ),
                'parameters' => array(
                    'type'                 => 'object',
                    'description'          => 'Parameters for execution, keyed by parameter name.',
                    'additionalProperties' => true,
                ),
                'limit' => array( 'type' => 'integer', 'description' => 'Maximum result rows to return.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $module = null, $function = null, $execute = null, $parameters = null, $limit = null )
    {
        return $this->guard( function () use ( $module, $function, $execute, $parameters, $limit ) {
            $limit = $this->clampLimit( $limit );

            if ( $module === null )
            {
                return array(
                    'modules' => $this->modulesWithFetches(),
                    'hint'    => 'Pass "module" to list its fetch functions.',
                );
            }

            $definitions = $this->loadDefinitions( (string)$module );
            if ( $definitions === null )
            {
                return array(
                    'error'   => "Module '{$module}' defines no fetch functions.",
                    'modules' => $this->modulesWithFetches(),
                );
            }

            if ( $function === null )
            {
                $summary = array();
                foreach ( $definitions as $name => $definition )
                {
                    $summary[] = array(
                        'name'            => (string)$name,
                        'operation_types' => $definition['operation_types'] ?? array(),
                        'parameters'      => array_map(
                            static function ( $p ) { return $p['name'] ?? '?'; },
                            $definition['parameters'] ?? array()
                        ),
                    );
                }

                return array( 'module' => $module, 'functions' => $summary );
            }

            if ( !isset( $definitions[$function] ) )
            {
                return array(
                    'error'     => "Module '{$module}' has no fetch function '{$function}'.",
                    'available' => array_keys( $definitions ),
                );
            }

            $definition = $definitions[$function];

            $described = array(
                'module'          => $module,
                'function'        => $function,
                'operation_types' => $definition['operation_types'] ?? array(),
                'call_method'     => $definition['call_method'] ?? null,
                'parameters'      => $definition['parameters'] ?? array(),
            );

            if ( !$execute )
            {
                return $described;
            }

            $refusal = self::refusal( (string)$module, (string)$function, $definition );
            if ( $refusal !== null )
            {
                return $described + array( 'error' => "Refusing to execute '{$module}/{$function}': {$refusal}" );
            }

            $missing = $this->missingRequiredParameters( $definition, (array)$parameters );
            if ( $missing !== array() )
            {
                return $described + array(
                    'error' => 'Missing required parameters: ' . implode( ', ', $missing ),
                );
            }

            try
            {
                $result = eZFunctionHandler::execute( (string)$module, (string)$function, (array)$parameters );
            }
            catch ( Throwable $e )
            {
                return $described + array( 'error' => 'Fetch failed: ' . $e->getMessage() );
            }

            return array(
                'module'   => $module,
                'function' => $function,
                'result'   => $this->summariseResult( $result, $limit ),
            );
        } );
    }

    /**
     * Reduces fetch results to something an agent can read. Persistent objects
     * are rendered as their attribute names plus a few identifying values
     * rather than dumped whole, which would be unusable and enormous.
     */
    private function summariseResult( $result, $limit )
    {
        if ( is_array( $result ) )
        {
            $total = count( $result );
            $rows  = array();

            foreach ( array_slice( $result, 0, $limit, true ) as $key => $item )
            {
                $rows[$key] = $this->summariseItem( $item );
            }

            return array(
                'type'      => 'array',
                'total'     => $total,
                'returned'  => count( $rows ),
                'truncated' => $total > $limit,
                'items'     => $rows,
            );
        }

        return array( 'type' => gettype( $result ), 'value' => $this->summariseItem( $result ) );
    }

    private function summariseItem( $item )
    {
        if ( $item instanceof eZContentObjectTreeNode )
        {
            return array(
                'node_id'          => (int)$item->attribute( 'node_id' ),
                'object_id'        => (int)$item->attribute( 'contentobject_id' ),
                'name'             => (string)$item->attribute( 'name' ),
                'class_identifier' => (string)$item->attribute( 'class_identifier' ),
            );
        }

        if ( $item instanceof eZContentObject )
        {
            return array(
                'object_id'        => (int)$item->attribute( 'id' ),
                'name'             => (string)$item->attribute( 'name' ),
                'class_identifier' => (string)$item->attribute( 'class_identifier' ),
            );
        }

        if ( is_object( $item ) )
        {
            $described = array( 'class' => get_class( $item ) );
            if ( method_exists( $item, 'attributes' ) )
            {
                $described['attributes'] = $item->attributes();
            }

            return $described;
        }

        if ( is_array( $item ) )
        {
            return array_map( function ( $v ) {
                return is_scalar( $v ) || $v === null ? $v : $this->summariseItem( $v );
            }, $item );
        }

        return is_scalar( $item ) || $item === null ? $item : gettype( $item );
    }

    /** Modules whose fetches query the search engine; none of them is executed. */
    const SEARCH_MODULES = array( 'ezfind', 'ezfindrag', 'ezfindpdfdeepsearch', 'ezfindai', 'cjw_search' );

    /**
     * Fetches that are refused although their module declares them as reads:
     * they hand a caller-chosen request to a backend and would bypass the
     * hardening of a dedicated tool. Any fetch named raw* is refused too.
     */
    const REFUSED_FETCHES = array(
        'ezfind/rawSolrRequest' => 'it sends a free Solr request to a caller-chosen base URL, without the field, handler and filter restrictions of exp_solr_query; use exp_solr_query instead.',
    );

    /**
     * Why a fetch may not be executed, or null when it may.
     *
     * operation_types is declared either as an array (array( 'read' )) or,
     * in ezfind and others, as a plain string ('read'); both count. Missing
     * or empty means unknown, and unknown is not read-only.
     */
    public static function refusal( $module, $function, array $definition )
    {
        $key = $module . '/' . $function;
        if ( isset( self::REFUSED_FETCHES[$key] ) )
        {
            return self::REFUSED_FETCHES[$key];
        }
        // The fetches of the search modules take free query, filter and
        // parameter arguments that reach Solr unchecked: a filter could join
        // another core or match the documents of user accounts, which
        // exp_solr_query refuses and exp_search filters out.
        if ( in_array( strtolower( (string)$module ), self::SEARCH_MODULES, true ) )
        {
            return 'search fetches pass queries and filters to the search engine unchecked; use exp_search '
                 . '(the site search, with its filters) or exp_solr_query (the index, with its restrictions).';
        }
        if ( stripos( (string)$function, 'raw' ) === 0 )
        {
            return 'raw fetches pass requests to a backend unchecked; expmcp does not execute them.';
        }

        $types = $definition['operation_types'] ?? null;
        if ( is_string( $types ) )
        {
            $types = preg_split( '/[\s,]+/', trim( $types ), -1, PREG_SPLIT_NO_EMPTY );
        }
        if ( !is_array( $types ) || $types === array() )
        {
            return 'it declares no operation_types. expmcp only executes fetches the module itself marks as reads.';
        }
        $other = array_values( array_diff( array_map( 'strval', $types ), array( 'read' ) ) );
        if ( $other !== array() )
        {
            return "its operation_types include '" . implode( "', '", $other ) . "', not only 'read'. "
                 . 'expmcp only executes fetches the module itself marks as reads.';
        }

        return null;
    }

    private function missingRequiredParameters( array $definition, array $supplied )
    {
        $missing = array();
        foreach ( $definition['parameters'] ?? array() as $parameter )
        {
            $name = $parameter['name'] ?? null;
            if ( $name === null )
            {
                continue;
            }

            if ( !empty( $parameter['required'] ) && !array_key_exists( $name, $supplied ) )
            {
                $missing[] = $name;
            }
        }

        return $missing;
    }

    /**
     * @return array|null Fetch definitions keyed by name, or null when the
     *                    module defines none.
     */
    private function loadDefinitions( $module )
    {
        $path = $this->definitionPath( $module );
        if ( $path === null )
        {
            return null;
        }

        // function_definition.php files populate $FunctionList by inclusion.
        $FunctionList = array();
        include $path;

        return is_array( $FunctionList ) && $FunctionList !== array() ? $FunctionList : null;
    }

    private function definitionPath( $module )
    {
        $module = basename( (string)$module );
        $root   = expMcpBootstrap::rootDir();

        $candidates = array( $root . '/kernel/' . $module . '/function_definition.php' );

        foreach ( eZExtension::activeExtensions() as $extension )
        {
            $candidates[] = $root . '/extension/' . $extension . '/modules/' . $module . '/function_definition.php';
        }

        foreach ( $candidates as $candidate )
        {
            if ( file_exists( $candidate ) )
            {
                return $candidate;
            }
        }

        return null;
    }

    private function modulesWithFetches()
    {
        $root    = expMcpBootstrap::rootDir();
        $modules = array();

        foreach ( glob( $root . '/kernel/*/function_definition.php' ) ?: array() as $path )
        {
            $modules[] = basename( dirname( $path ) );
        }

        foreach ( eZExtension::activeExtensions() as $extension )
        {
            $pattern = $root . '/extension/' . $extension . '/modules/*/function_definition.php';
            foreach ( glob( $pattern ) ?: array() as $path )
            {
                $modules[] = basename( dirname( $path ) );
            }
        }

        $modules = array_values( array_unique( $modules ) );
        sort( $modules );

        return $modules;
    }
}
