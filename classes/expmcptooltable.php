<?php
/**
 * The native tools of the expmcp server, declared once.
 *
 * One row per tool name: the tool class and the static methods that give its
 * description and input schema, whether it writes, how its annotations read
 * (title, destructive, idempotent) and which optional part of the
 * installation it needs. expMcpServerFactory registers from this table,
 * expMcpToolCatalog (admin module, ext:expmcp:tools, ext:expmcp:call) lists
 * from it, so the server and what the admin module shows cannot drift apart.
 *
 * The handlers stay in the factory: they are closures whose parameter names
 * are the binding contract with the SDK, and ExpMcpRedactionCoverageTest
 * checks their shape there.
 *
 * Row keys:
 *   class        tool class (extends expMcpToolBase)
 *   description  static method on class returning the description
 *   schema       static method on class returning the input schema
 *   title        human-readable title (MCP annotation "title")
 *   write        true: registered only behind the write gate
 *   destructive  write tools: may delete or overwrite (destructiveHint)
 *   idempotent   write tools: a repeated call changes nothing more (idempotentHint)
 *   side_effects read tools that still change state (caches, counters): no readOnlyHint
 *   feature      expMcpToolBase::featureAvailable() key the tool needs, or null
 *   enums        property => allowed values, added to the schema
 *
 * Needs neither the kernel nor the SDK: everything here is arrays and
 * static methods returning arrays.
 */
class expMcpToolTable
{
    const TOOLS = array(
        // Read-only tools, in the order the factory registers them.
        'exp_system_info'       => array( 'class' => 'expMcpSystemInfoTool', 'title' => 'System information' ),
        'exp_ini_resolve'       => array( 'class' => 'expMcpIniResolveTool', 'title' => 'Resolve INI settings' ),
        'exp_template_resolve'  => array( 'class' => 'expMcpTemplateResolveTool', 'title' => 'Resolve a template' ),
        'exp_class_list'        => array( 'class' => 'expMcpClassTool', 'description' => 'listDescription', 'schema' => 'listInputSchema',
                                          'title' => 'List content classes' ),
        'exp_class_describe'    => array( 'class' => 'expMcpClassTool', 'description' => 'describeDescription', 'schema' => 'describeInputSchema',
                                          'title' => 'Describe a content class' ),
        'exp_content_query'     => array( 'class' => 'expMcpContentTool', 'description' => 'queryDescription', 'schema' => 'queryInputSchema',
                                          'title' => 'Query content' ),
        'exp_content_get'       => array( 'class' => 'expMcpContentTool', 'description' => 'getDescription', 'schema' => 'getInputSchema',
                                          'title' => 'Get a content object' ),
        'exp_fetch'             => array( 'class' => 'expMcpFetchTool', 'title' => 'Template fetch functions' ),
        'exp_solr_query'        => array( 'class' => 'expMcpSolrQueryTool', 'title' => 'Query the Solr index' ),
        'exp_log_tail'          => array( 'class' => 'expMcpLogTailTool', 'title' => 'Tail a log file' ),
        'exp_role_describe'     => array( 'class' => 'expMcpRoleTool', 'title' => 'Describe roles and policies' ),
        'exp_trash'             => array( 'class' => 'expMcpTrashTool', 'title' => 'List the trash' ),
        'exp_content_job'       => array( 'class' => 'expMcpContentJobTool', 'title' => 'Content jobs', 'feature' => 'contentjobs' ),
        'exp_user_get'          => array( 'class' => 'expMcpUserTool', 'description' => 'getDescription', 'schema' => 'getInputSchema',
                                          'title' => 'Get a user account' ),
        'exp_service'           => array( 'class' => 'expMcpServiceTool', 'title' => 'Remote services (read)', 'feature' => 'expservices' ),
        'exp_content_versions'  => array( 'class' => 'expMcpContentVersionsTool', 'title' => 'Content versions and drafts' ),
        'exp_content_relations' => array( 'class' => 'expMcpContentRelationsTool', 'title' => 'Content relations' ),
        'exp_url'               => array( 'class' => 'expMcpUrlTool', 'title' => 'URL aliases and links' ),
        'exp_content_meta'      => array( 'class' => 'expMcpContentMetaTool', 'title' => 'Sections, states, languages and tags' ),
        'exp_siteaccess'        => array( 'class' => 'expMcpSiteAccessTool', 'title' => 'Siteaccesses' ),
        'exp_access_check'      => array( 'class' => 'expMcpAccessCheckTool', 'title' => 'Check content access', 'feature' => 'accessreport',
                                          'enums' => array( 'function' => array( 'read', 'edit', 'remove', 'pdf', 'diff', 'view_embed', 'translate',
                                                                                 'manage_locations', 'hide' ) ) ),
        'exp_module'            => array( 'class' => 'expMcpModuleTool', 'title' => 'Modules and views' ),
        'exp_extension'         => array( 'class' => 'expMcpExtensionTool', 'title' => 'Extensions' ),
        'exp_cache_info'        => array( 'class' => 'expMcpCacheInfoTool', 'title' => 'Cache information' ),
        'exp_search'            => array( 'class' => 'expMcpSearchTool', 'title' => 'Search content' ),
        'exp_workflow'          => array( 'class' => 'expMcpWorkflowTool', 'title' => 'Workflows and processes' ),
        'exp_workflow_instance' => array( 'class' => 'expMcpWorkflowInstanceTool', 'title' => 'Workflow instances and history',
                                          'feature' => 'expworkflow' ),
        'exp_cronjob'           => array( 'class' => 'expMcpCronjobTool', 'title' => 'Cronjob parts' ),
        'exp_catalog'           => array( 'class' => 'expMcpCatalogTool', 'title' => 'Datatypes, operators and functions' ),
        'exp_template_inspect'  => array( 'class' => 'expMcpTemplateInspectTool', 'title' => 'Inspect templates and overrides' ),
        // Rendering fills the view cache and runs template code with side
        // effects (view counters, cache blocks): not read-only, not a write.
        'exp_render'            => array( 'class' => 'expMcpRenderTool', 'title' => 'Render a node or template', 'side_effects' => true ),
        'exp_db_schema'         => array( 'class' => 'expMcpDbSchemaTool', 'title' => 'Database schema' ),
        'exp_system_check'      => array( 'class' => 'expMcpSystemCheckTool', 'title' => 'System checks' ),
        'exp_audit'             => array( 'class' => 'expMcpAuditTool', 'title' => 'Audit trail', 'feature' => 'audit',
                                          'enums' => array(
                                              'channel'  => array( 'content', 'access', 'system', 'commerce', 'read' ),
                                              'severity' => array( 'debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency' ),
                                          ) ),
        'exp_media'             => array( 'class' => 'expMcpMediaTool', 'title' => 'Images and binary files' ),
        'exp_commerce'          => array( 'class' => 'expMcpCommerceTool', 'title' => 'Shop orders and products' ),
        'exp_info_collection'   => array( 'class' => 'expMcpInfoCollectionTool', 'title' => 'Information collections' ),
        'exp_inventory'         => array( 'class' => 'expMcpInventoryTool', 'title' => 'Sessions, baskets and other inventories' ),
        // Writes a package file below the var directory, never CMS data: not
        // read-only, not a write. Off by default ([Tools] Disabled[]).
        'exp_dataset_export'    => array( 'class' => 'expMcpDatasetTool', 'description' => 'exportDescription', 'schema' => 'exportInputSchema',
                                          'title' => 'Export an anonymized dataset', 'side_effects' => true ),
        'exp_dataset_inspect'   => array( 'class' => 'expMcpDatasetTool', 'description' => 'inspectDescription', 'schema' => 'inspectInputSchema',
                                          'title' => 'Inspect a dataset package' ),
        'exp_index_check'       => array( 'class' => 'expMcpIndexTool', 'description' => 'checkDescription', 'schema' => 'checkInputSchema',
                                          'title' => 'Compare database and search index', 'feature' => 'solr' ),

        // Write tools: registered only behind the write gate.
        'exp_content_write'      => array( 'class' => 'expMcpContentWriteTool', 'title' => 'Create, update, upsert, delete or prune content',
                                           'write' => true, 'destructive' => true, 'idempotent' => false ),
        'exp_cache_clear'        => array( 'class' => 'expMcpMaintenanceTool', 'description' => 'cacheDescription', 'schema' => 'cacheInputSchema',
                                           'title' => 'Clear caches', 'write' => true, 'destructive' => false, 'idempotent' => true ),
        'exp_autoload_regen'     => array( 'class' => 'expMcpMaintenanceTool', 'description' => 'autoloadDescription', 'schema' => 'autoloadInputSchema',
                                           'title' => 'Regenerate autoloads', 'write' => true, 'destructive' => false, 'idempotent' => true ),
        'exp_class_write'        => array( 'class' => 'expMcpClassWriteTool', 'title' => 'Change content classes',
                                           'write' => true, 'destructive' => true, 'idempotent' => false ),
        'exp_user_write'         => array( 'class' => 'expMcpUserTool', 'description' => 'writeDescription', 'schema' => 'writeInputSchema',
                                           'title' => 'Create or change user accounts', 'write' => true, 'destructive' => true, 'idempotent' => false ),
        'exp_service_write'      => array( 'class' => 'expMcpServiceWriteTool', 'description' => 'writeDescription', 'schema' => 'writeInputSchema',
                                           'title' => 'Remote services (write)', 'write' => true, 'destructive' => true, 'idempotent' => false,
                                           'feature' => 'expservices' ),
        'exp_trash_write'        => array( 'class' => 'expMcpTrashTool', 'description' => 'writeDescription', 'schema' => 'writeInputSchema',
                                           'title' => 'Restore or purge trashed content', 'write' => true, 'destructive' => true, 'idempotent' => false ),
        'exp_content_job_write'  => array( 'class' => 'expMcpContentJobTool', 'description' => 'writeDescription', 'schema' => 'writeInputSchema',
                                           'title' => 'Cancel a content job', 'write' => true, 'destructive' => true, 'idempotent' => true,
                                           'feature' => 'contentjobs' ),
        'exp_location_write'     => array( 'class' => 'expMcpLocationWriteTool', 'title' => 'Move, copy, hide or reorder content',
                                           'write' => true, 'destructive' => true, 'idempotent' => false ),
        'exp_content_meta_write' => array( 'class' => 'expMcpContentMetaWriteTool', 'title' => 'Change sections, states, translations, versions and relations',
                                           'write' => true, 'destructive' => true, 'idempotent' => false ),
        'exp_url_write'          => array( 'class' => 'expMcpUrlWriteTool', 'title' => 'Change URL aliases and wildcards',
                                           'write' => true, 'destructive' => true, 'idempotent' => false ),
        'exp_role_write'         => array( 'class' => 'expMcpRoleWriteTool', 'title' => 'Change roles and policies',
                                           'write' => true, 'destructive' => true, 'idempotent' => false ),
        'exp_dataset_import'     => array( 'class' => 'expMcpDatasetTool', 'description' => 'importDescription', 'schema' => 'importInputSchema',
                                           'title' => 'Import a dataset package', 'write' => true, 'destructive' => true, 'idempotent' => true ),
        'exp_section_write'      => array( 'class' => 'expMcpSectionWriteTool', 'title' => 'Create, change or delete sections',
                                           'write' => true, 'destructive' => true, 'idempotent' => false ),
        'exp_state_write'        => array( 'class' => 'expMcpStateWriteTool', 'title' => 'Create, change or delete object states',
                                           'write' => true, 'destructive' => true, 'idempotent' => false ),
        'exp_index_write'        => array( 'class' => 'expMcpIndexTool', 'description' => 'writeDescription', 'schema' => 'writeInputSchema',
                                           'title' => 'Reindex objects or remove orphan index documents', 'write' => true,
                                           'destructive' => true, 'idempotent' => false, 'feature' => 'solr' ),
        'exp_workflow_instance_write'
                                 => array( 'class' => 'expMcpWorkflowInstanceWriteTool', 'title' => 'Fire or vote on a workflow transition',
                                           'write' => true, 'destructive' => false, 'idempotent' => false, 'feature' => 'expworkflow' ),
    );

    /**
     * @return string[] Every native tool name, read-only ones first.
     */
    public static function names()
    {
        return array_keys( self::TOOLS );
    }

    /**
     * Every native tool name plus every generated service tool name that a
     * [ToolProfile_<name>] block of expmcp.ini lists in Tools[]. Generated
     * tools (prefix expMcpServiceCatalog::PREFIX) exist only while the
     * bridge runs, so a profile naming one is not broken; a misspelt native
     * name still is.
     *
     * @param eZINI|null $ini expmcp.ini, default expMcpSettings::ini()
     * @return string[] Unique, sorted.
     */
    public static function profileToolNames( ?eZINI $ini = null )
    {
        $selection = new expMcpToolSelection( $ini ?? expMcpSettings::ini() );
        $names     = self::names();
        $prefix    = expMcpServiceCatalog::PREFIX;

        foreach ( $selection->profiles() as $profile )
        {
            foreach ( $profile['tools'] as $tool )
            {
                if ( is_string( $tool ) && str_starts_with( $tool, $prefix ) )
                {
                    $names[] = $tool;
                }
            }
        }

        $names = array_values( array_unique( $names ) );
        sort( $names );

        return $names;
    }

    public static function has( $name )
    {
        return isset( self::TOOLS[(string)$name] );
    }

    /**
     * @return array The row with every key set.
     * @throws LogicException for a name the table does not know
     */
    public static function entry( $name )
    {
        $name = (string)$name;
        if ( !isset( self::TOOLS[$name] ) )
        {
            throw new LogicException( "expMcpToolTable has no row for '{$name}'." );
        }

        $row   = self::TOOLS[$name];
        $write = !empty( $row['write'] );

        return array(
            'name'         => $name,
            'class'        => $row['class'],
            'description'  => $row['description'] ?? 'description',
            'schema'       => $row['schema'] ?? 'inputSchema',
            'title'        => $row['title'],
            'write'        => $write,
            'destructive'  => $write && !empty( $row['destructive'] ),
            'idempotent'   => $write ? !empty( $row['idempotent'] ) : true,
            'side_effects' => !$write && !empty( $row['side_effects'] ),
            'feature'      => $row['feature'] ?? null,
            'enums'        => $row['enums'] ?? array(),
        );
    }

    public static function isWrite( $name )
    {
        return self::has( $name ) && self::entry( $name )['write'];
    }

    /**
     * @return string[] The write tools.
     */
    public static function writeNames()
    {
        return array_values( array_filter( self::names(), array( __CLASS__, 'isWrite' ) ) );
    }

    /**
     * @return string The tool's description, from its class.
     */
    public static function description( $name )
    {
        $entry = self::entry( $name );
        $value = self::callStatic( $entry['class'], $entry['description'] );

        return is_string( $value ) ? $value : '';
    }

    /**
     * The tool's input schema as the server hands it to the client: the
     * class's own schema, plus the bounds every list tool shares (limit
     * between 1 and [ToolSettings] MaxLimit, default DefaultLimit; offset
     * from 0) and the enums of the table, each only where the class does
     * not state it itself.
     *
     * @param int|null $defaultLimit [ToolSettings] DefaultLimit (null: leave out)
     * @param int|null $maxLimit     [ToolSettings] MaxLimit (null: leave out)
     * @return array
     */
    public static function schema( $name, $defaultLimit = null, $maxLimit = null )
    {
        $entry  = self::entry( $name );
        $schema = self::callStatic( $entry['class'], $entry['schema'] );
        if ( !is_array( $schema ) )
        {
            return array( 'type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false );
        }

        if ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) )
        {
            foreach ( $schema['properties'] as $property => $definition )
            {
                if ( !is_array( $definition ) )
                {
                    continue;
                }
                if ( $property === 'limit' && ( $definition['type'] ?? null ) === 'integer' )
                {
                    $definition += array( 'minimum' => 1 );
                    if ( $maxLimit !== null && (int)$maxLimit > 0 )
                    {
                        $definition += array( 'maximum' => (int)$maxLimit );
                    }
                    if ( $defaultLimit !== null && (int)$defaultLimit > 0 )
                    {
                        $definition += array( 'default' => (int)$defaultLimit );
                    }
                }
                if ( $property === 'offset' && ( $definition['type'] ?? null ) === 'integer' )
                {
                    $definition += array( 'minimum' => 0 );
                }
                if ( isset( $entry['enums'][$property] ) && !isset( $definition['enum'] ) && ( $definition['type'] ?? null ) === 'string' )
                {
                    $definition['enum'] = $entry['enums'][$property];
                }
                $schema['properties'][$property] = $definition;
            }
        }

        return $schema;
    }

    /**
     * The MCP annotations of the tool, as the plain array the protocol
     * carries (ToolAnnotations::toArray()).
     *
     * Read-only tools: readOnlyHint true. A write tool never claims it. Every
     * tool acts on this installation only, so openWorldHint is false.
     *
     * @return array title, readOnlyHint, destructiveHint, idempotentHint, openWorldHint
     */
    public static function annotations( $name )
    {
        $entry = self::entry( $name );

        return array(
            'title'           => $entry['title'],
            'readOnlyHint'    => !$entry['write'] && !$entry['side_effects'],
            'destructiveHint' => $entry['destructive'],
            'idempotentHint'  => $entry['idempotent'],
            'openWorldHint'   => false,
        );
    }

    /**
     * @return string|null Why the tool cannot work in this installation, or
     *                     null when the part it needs is there (or it needs none).
     */
    public static function missingFeature( $name )
    {
        $feature = self::entry( $name )['feature'];
        if ( $feature === null || expMcpToolBase::featureAvailable( $feature ) )
        {
            return null;
        }

        return 'needs ' . expMcpToolBase::featureLabel( $feature ) . ', which this installation does not have';
    }

    private static function callStatic( $class, $method )
    {
        if ( !class_exists( $class ) || !method_exists( $class, $method ) )
        {
            return null;
        }

        $reflection = new ReflectionMethod( $class, $method );
        if ( !$reflection->isStatic() || !$reflection->isPublic() || $reflection->getNumberOfRequiredParameters() > 0 )
        {
            return null;
        }

        return $reflection->invoke( null );
    }
}
