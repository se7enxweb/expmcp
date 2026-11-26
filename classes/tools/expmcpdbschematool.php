<?php
/**
 * exp_db_schema — the database schema as the kernel's schema handler reads
 * it, one table with its fields, indexes and DDL, and the difference to the
 * schema the installation ships (expSchemaConsistencyReport, the upgrade
 * check of the administration).
 *
 * Read-only. The DDL and the upgrade SQL are text; nothing here runs them.
 * Connection settings (server, user, password) are never part of an answer.
 */
class expMcpDbSchemaTool extends expMcpToolBase
{
    const ACTIONS = array( 'tables', 'table', 'diff' );

    /** Actions that need an optional part (a key of expMcpToolBase::FEATURES). */
    const ACTION_FEATURES = array( 'diff' => 'schemaconsistency' );

    /**
     * The actions this installation can run: the schema advertises no action
     * whose part is missing, so a client is not offered one that always
     * answers "not available".
     *
     * @return string[]
     */
    public static function availableActions()
    {
        return self::actionsWithFeatures( self::ACTIONS, self::ACTION_FEATURES );
    }

    public static function description()
    {
        return 'The database schema. "tables" lists the tables with field and index counts (filter by name); '
             . '"table" one table with its fields, indexes and the CREATE statement as text (table); "diff" compares '
             . 'the database with the schema the installation and its active extensions ship (missing, extra and '
             . 'changed tables, with the upgrade SQL as text, cut; needs the kernel class expSchemaConsistencyReport and is '
             . 'not offered where it is missing). Never executes SQL.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array( 'type' => 'string', 'enum' => self::availableActions(), 'description' => 'Default "tables".' ),
                'table'  => array( 'type' => 'string', 'description' => 'table: the table name.' ),
                'filter' => array( 'type' => 'string', 'description' => 'tables: only names containing this text.' ),
                'limit'  => array( 'type' => 'integer', 'description' => 'tables: rows per page.' ),
                'offset' => array( 'type' => 'integer', 'description' => 'tables: rows to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $table = null, $filter = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $table, $filter, $limit, $offset ) {
            switch ( $action ?? 'tables' )
            {
                case 'tables':
                case 'table':
                    $handler = eZDbSchema::instance();
                    if ( !$handler )
                    {
                        return array( 'error' => 'The database engine has no schema handler ([SchemaSettings] of dbschema.ini).',
                                      'engine' => eZDB::instance()->databaseName() );
                    }
                    $schema = (array)$handler->schema( array( 'format' => 'local' ) );
                    unset( $schema['_info'] );

                    return ( $action ?? 'tables' ) === 'tables'
                        ? $this->tables( $schema, $filter, $limit, $offset )
                        : $this->table( $handler, $schema, $table );
                case 'diff':
                    return $this->diff();
                default:
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => self::availableActions() );
            }
        } );
    }

    private function tables( array $schema, $filter, $limit, $offset )
    {
        $limit  = $this->clampLimit( $limit );
        $offset = max( 0, (int)$offset );
        ksort( $schema );
        $rows = array();
        foreach ( $schema as $name => $def )
        {
            if ( $filter !== null && $filter !== '' && stripos( (string)$name, (string)$filter ) === false )
            {
                continue;
            }
            $rows[] = array(
                'name'    => (string)$name,
                'fields'  => count( (array)( $def['fields'] ?? array() ) ),
                'indexes' => count( (array)( $def['indexes'] ?? array() ) ),
            );
        }

        return array( 'engine' => eZDB::instance()->databaseName() )
             + $this->page( array_slice( $rows, $offset, $limit ), count( $rows ), $offset, $limit );
    }

    private function table( $handler, array $schema, $table )
    {
        if ( $table === null || $table === '' )
        {
            return array( 'error' => '"table" needs table.', 'hint' => 'action "tables" lists them.' );
        }
        if ( !isset( $schema[$table] ) )
        {
            return array( 'error' => "There is no table '{$table}'." );
        }
        $def = $schema[$table];
        $ddl = $handler->generateTableSchema( $table, $def, array() );
        if ( !is_string( $ddl ) || $ddl === '' )
        {
            $ddl = (string)$handler->generateSchemaFile( array( $table => $def ) );
        }

        return array(
            'name'    => (string)$table,
            'engine'  => eZDB::instance()->databaseName(),
            'fields'  => (array)( $def['fields'] ?? array() ),
            'indexes' => (array)( $def['indexes'] ?? array() ),
            'ddl'     => $this->truncate( $ddl, 8000 ),
            'note'    => 'DDL as text; expmcp never runs it.',
        );
    }

    private function diff()
    {
        if ( !class_exists( 'expSchemaConsistencyReport' ) )
        {
            return $this->unavailable( 'expSchemaConsistencyReport (Exponential 6)', 'The schema comparison' );
        }
        $result = (array)expSchemaConsistencyReport::collect()->result();
        $tables = array();
        foreach ( (array)( $result['tables'] ?? array() ) as $t )
        {
            $tables[] = array(
                'name'        => (string)( $t['name'] ?? '' ),
                'kind'        => (string)( $t['kind'] ?? '' ),
                'source'      => (string)( $t['source'] ?? '' ),
                'destructive' => (bool)( $t['destructive'] ?? false ),
                'items'       => array_slice( (array)( $t['items'] ?? array() ), 0, 20 ),
            );
        }

        return array(
            'status'       => (string)( $result['status'] ?? '' ),
            'failure'      => (string)( $result['failure'] ?? '' ),
            'engine'       => (string)( $result['engine'] ?? '' ),
            'counts'       => (array)( $result['counts'] ?? array() ),
            'tables'       => array_slice( $tables, 0, 100 ),
            'tables_total' => count( $tables ),
            'schema_files' => array_map( function ( $f ) {
                return array( 'name' => (string)$f['name'], 'file' => $this->relativePath( (string)$f['file'] ), 'tables' => (int)$f['tables'] );
            }, (array)( $result['schema_files'] ?? array() ) ),
            'sql'          => $this->truncate( (string)( $result['sql'] ?? '' ), 6000 ),
            'seconds'      => $result['seconds'] ?? null,
            'note'         => 'The SQL is text to read; expmcp never runs it.',
        );
    }
}
