<?php
/**
 * Every tool the expmcp server can register, from the same table the server
 * registers from.
 *
 * The native tools come from expMcpToolTable: name, tool class, description
 * and input schema (the class's static methods), whether it writes, its MCP
 * annotations and the optional part it needs. expMcpServerFactory registers
 * exactly these rows, so the tools view, the console and the CLI commands
 * show what a server registers -- without reading the factory's source.
 * The generated service tools come from expMcpServiceCatalog.
 *
 * Calling the static methods needs no kernel boot and no SDK: they return
 * plain arrays and strings.
 *
 * The mode the tool contract tests/acceptance-cases.json gives a tool is
 * kept next to it ("contract"): a tool the contract calls a write tool is
 * treated as one, whatever the table says, so the console never runs it.
 */
class expMcpToolCatalog
{
    /** @var array[]|null */
    private static $tools = null;

    /** @var string */
    private static $error = '';

    /** @var string[]|null Tool name => mode, from tests/acceptance-cases.json */
    private static $contract = null;

    /**
     * @return array[] name, class, title, description, schema, write, annotations, feature, properties, required.
     */
    public static function all()
    {
        if ( self::$tools !== null )
        {
            return self::$tools;
        }

        self::$tools = array();
        self::$error = '';
        $ini          = expMcpAdmin::ini();
        $defaultLimit = (int)expMcpSettings::value( $ini, 'ToolSettings', 'DefaultLimit', 25 );
        $maxLimit     = (int)expMcpSettings::value( $ini, 'ToolSettings', 'MaxLimit', 200 );

        foreach ( expMcpToolTable::names() as $name )
        {
            $entry    = expMcpToolTable::entry( $name );
            $contract = self::contractMode( $name );
            $schema   = json_decode( json_encode( expMcpToolTable::schema( $name, $defaultLimit, $maxLimit ) ), true );
            if ( !is_array( $schema ) )
            {
                $schema = array( 'type' => 'object' );
            }
            $schema = self::emptyObjects( $schema );

            self::$tools[$name] = array(
                'name'        => $name,
                'class'       => $entry['class'],
                'title'       => $entry['title'],
                'description' => expMcpToolTable::description( $name ),
                'schema'      => $schema,
                'schema_json' => expMcpAdmin::prettyJson( $schema ),
                // Registered among the write tools, or contracted as one:
                // either is enough to keep a tool out of the console.
                'write'       => $entry['write'] || $contract === 'write',
                'annotations' => expMcpToolTable::annotations( $name ),
                'feature'     => $entry['feature'],
                'contract'    => $contract,
                'properties'  => self::properties( $schema ),
                'required'    => isset( $schema['required'] ) ? (array)$schema['required'] : array(),
                'generated'   => false,
                'domain'      => '',
            );
        }
        if ( self::$tools === array() )
        {
            self::$error = 'expMcpToolTable lists no tool.';
        }

        // The generated tools, one per expservices service. Listed whether or
        // not [Services] Enabled is on; annotate() says which a server
        // registers.
        if ( class_exists( 'expMcpServiceCatalog' ) && expMcpServiceCatalog::available() )
        {
            foreach ( expMcpServiceCatalog::definitions() as $name => $definition )
            {
                $schema = self::emptyObjects( (array)json_decode( json_encode( $definition['schema'] ), true ) );
                self::$tools[$name] = array(
                    'name'        => $name,
                    'class'       => 'expMcpServiceCatalog',
                    'title'       => '',
                    'description' => $definition['description'],
                    'schema'      => $schema,
                    'schema_json' => expMcpAdmin::prettyJson( $definition['schema'] ),
                    'write'       => $definition['write'],
                    'annotations' => array(
                        'readOnlyHint'    => !$definition['write'],
                        'destructiveHint' => $definition['write'] ? (bool)$definition['destructive'] : false,
                        'idempotentHint'  => !$definition['write'],
                        'openWorldHint'   => false,
                    ),
                    'feature'     => 'expservices',
                    'contract'    => 'generated',
                    'properties'  => self::properties( $schema ),
                    'required'    => isset( $schema['required'] ) ? (array)$schema['required'] : array(),
                    'generated'   => true,
                    'domain'      => $definition['domain'],
                );
            }
        }

        return self::$tools;
    }

    /**
     * Every tool with whether a server would register it, and why:
     * the profile ($profile, else [Tools] Profile), Enabled[]/Disabled[],
     * the write gate (write tools need it; a server started from here never
     * has it) and, for the generated tools, [Services].
     *
     * @return array[] The tools of all(), each with active (bool) and reason.
     */
    public static function annotate( ?string $profile = null, $writeOpen = false )
    {
        $ini       = expMcpAdmin::ini();
        $selection = new expMcpToolSelection( $ini, $profile );
        $services  = null;
        $out       = array();

        foreach ( self::all() as $name => $tool )
        {
            $decision = $selection->decide( $name );
            $active   = $decision['active'];
            $reason   = $decision['reason'];

            // The optional part the tool needs, as the server checks it.
            if ( $active && !$tool['generated'] )
            {
                $missing = expMcpToolTable::missingFeature( $name );
                if ( $missing !== null )
                {
                    $active = false;
                    $reason = $missing;
                }
            }

            if ( $active && $tool['generated'] )
            {
                if ( !expMcpServiceCatalog::enabled( $ini ) )
                {
                    $active = false;
                    $reason = '[Services] Enabled is not true';
                }
                else
                {
                    if ( $services === null )
                    {
                        $services = expMcpServiceCatalog::forServer( $ini, true );
                    }
                    if ( isset( $services[$name] ) && !$services[$name]['allowed'] )
                    {
                        $active = false;
                        $reason = $services[$name]['reason'];
                    }
                }
            }
            if ( $active && $tool['write'] && !$writeOpen )
            {
                $active = false;
                $reason = $reason . '; needs the write gate';
            }

            $out[$name] = $tool + array( 'active' => $active, 'reason' => $reason );
        }

        return $out;
    }

    /**
     * @return array Counts for the dashboard and ext:expmcp:tools.
     */
    public static function counts( ?string $profile = null )
    {
        $counts = array( 'native_read' => 0, 'native_write' => 0, 'generated_read' => 0, 'generated_write' => 0,
                         'active_read' => 0, 'active_write' => 0 );
        foreach ( self::annotate( $profile, true ) as $tool )
        {
            $counts[( $tool['generated'] ? 'generated_' : 'native_' ) . ( $tool['write'] ? 'write' : 'read' )]++;
            if ( $tool['active'] )
            {
                $counts['active_' . ( $tool['write'] ? 'write' : 'read' )]++;
            }
        }
        $counts['native']    = $counts['native_read'] + $counts['native_write'];
        $counts['generated'] = $counts['generated_read'] + $counts['generated_write'];
        $counts['total']     = $counts['native'] + $counts['generated'];

        return $counts;
    }

    public static function error()
    {
        return self::$error;
    }

    /**
     * The mode tests/acceptance-cases.json gives a tool: "read_only", "write",
     * or "" when the contract does not name it (the self-test then fails on
     * it, since every registered tool must be in the contract).
     *
     * @return string
     */
    public static function contractMode( $name )
    {
        if ( self::$contract === null )
        {
            self::$contract = array();
            $file    = expMcpAdmin::rootDir() . '/extension/expmcp/tests/acceptance-cases.json';
            $decoded = is_file( $file ) ? json_decode( (string)file_get_contents( $file ), true ) : null;
            if ( is_array( $decoded ) && isset( $decoded['tools'] ) && is_array( $decoded['tools'] ) )
            {
                foreach ( $decoded['tools'] as $tool => $entry )
                {
                    self::$contract[(string)$tool] = (string)( $entry['mode'] ?? '' );
                }
            }
        }

        return self::$contract[(string)$name] ?? '';
    }

    /**
     * A tool by its name. An old ez_* name is found too while the server
     * registers those ([Compatibility] LegacyToolNames): the entry is the
     * current tool's, under the old name and marked 'legacy_of'.
     *
     * @return array|null
     */
    public static function find( $name )
    {
        $all  = self::all();
        $name = (string)$name;

        if ( isset( $all[$name] ) )
        {
            return $all[$name];
        }

        $current = expMcpToolSelection::currentName( $name );
        if ( $current !== null && expMcpSettings::legacyToolNames() )
        {
            if ( isset( $all[$current] ) )
            {
                $tool              = $all[$current];
                $tool['name']      = $name;
                $tool['legacy_of'] = $current;

                return $tool;
            }
        }

        return null;
    }

    /**
     * @return string[] Tools the console may run: only those registered as
     *                  read-only. A read tool with side effects (exp_render
     *                  fills caches; annotated without readOnlyHint) is left
     *                  out as well: the console promises tools that change
     *                  nothing.
     */
    public static function readOnlyNames()
    {
        $names     = array();
        $services  = class_exists( 'expMcpServiceCatalog' ) && expMcpServiceCatalog::enabled( expMcpAdmin::ini() );
        // The console starts the server with --profile=all: what it registers
        // then is everything except Disabled[] and tools whose optional part
        // is missing. Offering those would only end in "Method not found".
        $selection = new expMcpToolSelection( expMcpAdmin::ini(), 'all' );
        foreach ( self::all() as $name => $tool )
        {
            // Generated read tools only when the bridge is on: the server
            // the console starts would not know them otherwise.
            if ( $tool['write'] || ( $tool['generated'] && !$services ) )
            {
                continue;
            }
            if ( ( $tool['annotations']['readOnlyHint'] ?? true ) !== true )
            {
                continue;
            }
            if ( !$tool['generated']
                 && ( !$selection->decide( $name )['active'] || expMcpToolTable::missingFeature( $name ) !== null ) )
            {
                continue;
            }
            $names[] = $name;
        }

        return $names;
    }

    /**
     * The native tools the server registers, as name => tool class, read from
     * the tool table (expMcpToolTable::TOOLS) the factory registers from: no
     * tool class is loaded and no generated service tool is listed (those are
     * the services of expservices, counted there). The registry
     * "expmcp_tools" of settings/rad.ini.append.php (Setup > RAD tools >
     * Extension point survey) reads this list.
     *
     * @return array name => class
     */
    public static function nativeClasses()
    {
        $classes = array();
        if ( class_exists( 'expMcpToolTable' ) )
        {
            foreach ( expMcpToolTable::TOOLS as $name => $row )
            {
                $classes[(string)$name] = (string)$row['class'];
            }
        }
        ksort( $classes );

        return $classes;
    }

    public static function isReadOnly( $name )
    {
        return in_array( (string)$name, self::readOnlyNames(), true );
    }

    /**
     * Turns every empty "properties" back into an object. Decoding a schema
     * into arrays makes {} an empty array, which a JSON encoder writes as [] -
     * not a valid JSON Schema "properties" for a tool without arguments.
     *
     * @param array $schema
     * @return array
     */
    private static function emptyObjects( array $schema )
    {
        foreach ( $schema as $key => $value )
        {
            if ( $key === 'properties' && $value === array() )
            {
                $schema[$key] = new stdClass();
            }
            else if ( is_array( $value ) )
            {
                $schema[$key] = self::emptyObjects( $value );
            }
        }
        return $schema;
    }

    /**
     * Flattens a JSON Schema's properties into rows for the templates and the
     * console form.
     */
    private static function properties( array $schema )
    {
        $rows     = array();
        $required = isset( $schema['required'] ) ? (array)$schema['required'] : array();

        foreach ( (array)( $schema['properties'] ?? array() ) as $name => $property )
        {
            $property = (array)$property;
            $type     = $property['type'] ?? 'string';
            if ( is_array( $type ) )
            {
                $type = implode( '|', $type );
            }
            $itemsType = '';
            if ( isset( $property['items'] ) && is_array( $property['items'] ) )
            {
                $itemsType = (string)( $property['items']['type'] ?? '' );
            }

            $enum = isset( $property['enum'] ) ? array_map( 'strval', (array)$property['enum'] ) : array();
            if ( !$enum && isset( $property['items']['enum'] ) )
            {
                $enum = array_map( 'strval', (array)$property['items']['enum'] );
            }

            $limits = array();
            foreach ( array( 'minimum', 'maximum', 'minItems', 'maxItems', 'minLength', 'maxLength', 'pattern' ) as $key )
            {
                if ( isset( $property[$key] ) )
                {
                    $limits[] = $key . ' ' . ( is_scalar( $property[$key] ) ? (string)$property[$key] : json_encode( $property[$key] ) );
                }
            }

            $rows[] = array(
                'name'        => (string)$name,
                'type'        => (string)$type,
                'type_label'  => $type === 'array' && $itemsType !== '' ? 'array<' . $itemsType . '>' : (string)$type,
                'items_type'  => $itemsType,
                'description' => (string)( $property['description'] ?? '' ),
                'required'    => in_array( $name, $required, true ),
                'enum'        => $enum,
                'default'     => array_key_exists( 'default', $property )
                    ? ( is_scalar( $property['default'] ) ? var_export( $property['default'], true ) : json_encode( $property['default'] ) )
                    : '',
                'limits'      => implode( ', ', $limits ),
                'input'       => self::inputKind( (string)$type, $enum ),
            );
        }

        return $rows;
    }

    private static function inputKind( $type, array $enum )
    {
        if ( $enum && $type !== 'array' )
        {
            return 'select';
        }
        switch ( $type )
        {
            case 'integer':
            case 'number':
                return 'number';
            case 'boolean':
                return 'boolean';
            case 'array':
                return 'list';
            case 'object':
            case 'object|array':
            case 'object|array|string':
                return 'json';
            default:
                return 'text';
        }
    }

    /**
     * Turns the console form's fields into tool arguments, typed by the schema.
     * An empty field is left out, so the tool's own default applies.
     *
     * @return array arguments, errors (field => message)
     */
    public static function argumentsFromForm( array $tool, array $fields )
    {
        $arguments = array();
        $errors    = array();

        foreach ( $tool['properties'] as $property )
        {
            $name = $property['name'];
            if ( !isset( $fields[$name] ) )
            {
                continue;
            }
            $raw = trim( (string)$fields[$name] );
            if ( $raw === '' )
            {
                continue;
            }

            switch ( $property['input'] )
            {
                case 'number':
                    if ( !is_numeric( $raw ) )
                    {
                        $errors[$name] = ezpI18n::tr( 'extension/mcp/console', 'Not a number.' );
                        break;
                    }
                    $arguments[$name] = $property['type'] === 'integer' ? (int)$raw : (float)$raw;
                    break;

                case 'boolean':
                    $arguments[$name] = ( $raw === 'true' || $raw === '1' );
                    break;

                case 'list':
                    if ( $raw[0] === '[' )
                    {
                        $decoded = json_decode( $raw, true );
                        if ( !is_array( $decoded ) )
                        {
                            $errors[$name] = ezpI18n::tr( 'extension/mcp/console', 'Not a JSON list.' );
                            break;
                        }
                        $arguments[$name] = array_values( $decoded );
                        break;
                    }
                    $items = array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ), 'strlen' ) );
                    if ( $property['items_type'] === 'integer' )
                    {
                        $items = array_map( 'intval', $items );
                    }
                    $arguments[$name] = $items;
                    break;

                case 'json':
                    $decoded = json_decode( $raw, true );
                    if ( !is_array( $decoded ) )
                    {
                        $errors[$name] = ezpI18n::tr( 'extension/mcp/console', 'Not a JSON object.' );
                        break;
                    }
                    $arguments[$name] = $decoded;
                    break;

                default:
                    $arguments[$name] = $raw;
            }
        }

        return array( 'arguments' => $arguments, 'errors' => $errors );
    }

    /**
     * Arguments the console starts a tool with, so a first run shows something.
     */
    public static function exampleArguments( $name )
    {
        $examples = array(
            'exp_ini_resolve'      => array( 'file' => 'site.ini', 'block' => 'SiteSettings', 'setting' => 'SiteName' ),
            'exp_template_resolve' => array( 'template' => 'node/view/full.tpl' ),
            'exp_class_list'       => array( 'limit' => 10 ),
            'exp_class_describe'   => array( 'identifier' => 'folder' ),
            'exp_content_query'    => array( 'parent_node_id' => 2, 'depth' => 1, 'limit' => 5 ),
            'exp_content_get'      => array( 'node_id' => 2 ),
            'exp_fetch'            => array( 'module' => 'content' ),
            'exp_solr_query'       => array( 'q' => '*:*', 'limit' => 3 ),
            'exp_log_tail'         => array( 'file' => 'expmcp.log', 'lines' => 20 ),
            'exp_role_describe'    => array( 'limit' => 10 ),
            'exp_trash'            => array( 'limit' => 10 ),
            'exp_user_get'         => array( 'login' => 'anonymous' ),
            'exp_content_versions' => array( 'action' => 'list', 'node_id' => 2 ),
            'exp_content_relations' => array( 'action' => 'reverse', 'node_id' => 2 ),
            'exp_url' => array( 'action' => 'resolve', 'path' => '/' ),
            'exp_content_meta' => array( 'action' => 'object', 'node_id' => 2 ),
            'exp_siteaccess' => array( 'action' => 'list' ),
            'exp_access_check' => array( 'login' => 'anonymous', 'node_id' => 2, 'function' => 'read' ),
            'exp_module' => array( 'action' => 'describe', 'module' => 'content' ),
            'exp_extension' => array( 'action' => 'list' ),
            'exp_cache_info' => array( 'action' => 'list' ),
            'exp_search' => array( 'text' => 'news', 'limit' => 5 ),
            'exp_workflow' => array( 'action' => 'processes', 'limit' => 10 ),
            'exp_cronjob' => array( 'action' => 'parts' ),
            'exp_catalog' => array( 'action' => 'datatypes' ),
            'exp_template_inspect' => array( 'action' => 'overrides', 'template' => 'node/view/full.tpl' ),
            'exp_render' => array( 'action' => 'node', 'node_id' => 2, 'view_mode' => 'line' ),
            'exp_db_schema' => array( 'action' => 'tables', 'filter' => 'ezcontentobject' ),
            'exp_system_check' => array( 'action' => 'php' ),
            'exp_audit' => array( 'action' => 'recent', 'limit' => 10 ),
            'exp_media' => array( 'action' => 'image', 'node_id' => 2 ),
            'exp_commerce' => array( 'action' => 'orders', 'limit' => 10 ),
            'exp_info_collection' => array( 'action' => 'objects' ),
            'exp_inventory' => array( 'action' => 'sessions' ),
            'exp_content_job' => array( 'action' => 'list', 'limit' => 10 ),
            // Write tools: never run by the console; the examples are for the tools view.
            'exp_trash_write' => array( 'action' => 'purge_all' ),
            'exp_content_job_write' => array( 'action' => 'cancel', 'job_id' => '' ),
            'exp_location_write' => array( 'action' => 'move', 'node_id' => 0, 'target_node_id' => 0 ),
            'exp_content_meta_write' => array( 'action' => 'reindex', 'node_id' => 0 ),
            'exp_url_write' => array( 'action' => 'alias_add', 'path' => 'my-alias', 'node_id' => 0 ),
            'exp_role_write' => array( 'action' => 'create_role', 'role' => 'Editors', 'confirm' => true ),
            'exp_service' => array( 'action' => 'domains' ),
        );

        if ( isset( $examples[$name] ) )
        {
            return $examples[$name];
        }

        // A generated tool: the root node for a required node id, nothing else.
        $tool = self::all()[$name] ?? null;
        if ( $tool !== null && $tool['generated'] )
        {
            $args = array();
            foreach ( $tool['required'] as $required )
            {
                if ( in_array( $required, array( 'node_id', 'parent_node_id' ), true ) )
                {
                    $args[$required] = 2;
                }
            }

            return $args;
        }

        return array();
    }
}
