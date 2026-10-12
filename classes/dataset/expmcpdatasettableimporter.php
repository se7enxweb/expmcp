<?php
/**
 * Writes the extra tables of a dataset package into the target (import
 * step 7) and empties the tables of [Import] PostImportTruncate[] (step 8).
 *
 * Only tables the package and the rule file name are touched, and only
 * through generic SQL on the eZDB handle: identifiers are checked against
 * a strict pattern before they reach a statement, values go through
 * escapeString(). No LIMIT, no backticks, no driver-specific syntax, so the
 * same code runs on MySQL/MariaDB, PostgreSQL, SQLite and Oracle. A mongo
 * target is refused.
 *
 * Modes (the rule file's [Table_<name>] Mode):
 *   copy       rows from the package (anonymized at export), id columns
 *              translated through expMcpDatasetRemap (IdColumn[]);
 *   synthetic  rows from the package or the rule file's Row[] entries,
 *              id columns translated the same way;
 *   empty      the table is emptied (DELETE FROM, portable).
 *
 * Idempotency: a row is identified by its key columns (the package's "key"
 * list, else "id" when the table has such a column). An existing row is
 * updated, or left alone with skip_existing. A table without key columns is
 * only filled while it is empty; a second run reports "table-not-empty"
 * instead of duplicating rows.
 *
 * Kernel tables are refused: every table of the kernel schema
 * (kernel/sql/mysql/kernel_schema.sql, read once; KERNEL_TABLES when it
 * cannot be read, and then every ez* table), so neither a package nor a rule
 * file can empty or fill ezuser, ezpending_actions or any other kernel
 * table. The content model is written through the kernel classes, never by
 * row.
 *
 * The database handle is duck-typed (databaseName(), arrayQuery(), query(),
 * escapeString(), optionally relationList(), begin(), commit(), rollback(),
 * setErrorHandling()), so the unit tests pass a fake.
 */
class expMcpDatasetTableImporter
{
    const NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{0,63}\z/';

    /** The kernel schema the kernel table list is read from, relative to the installation root. */
    const KERNEL_SCHEMA = 'kernel/sql/mysql/kernel_schema.sql';

    /** @var string[]|null lower case table names of the kernel schema; null when unreadable */
    private static $kernelSchemaTables = false;

    /** Kernel tables an extra-table rule may never write or empty. */
    const KERNEL_TABLES = array(
        'ezcontentobject', 'ezcontentobject_tree', 'ezcontentobject_version', 'ezcontentobject_attribute',
        'ezcontentobject_name', 'ezcontentobject_link', 'eznode_assignment', 'ezcontentclass',
        'ezcontentclass_attribute', 'ezcontentclass_name', 'ezcontentclass_classgroup', 'ezcontentclassgroup',
        'ezcontent_language', 'ezsection', 'ezcobj_state', 'ezcobj_state_group', 'ezcobj_state_link',
        'ezcobj_state_language', 'ezcobj_state_group_language', 'ezrole', 'ezpolicy', 'ezpolicy_limitation',
        'ezpolicy_limitation_value', 'ezuser_role', 'ezuser', 'ezuser_setting', 'ezuser_accountkey',
        'ezurlalias_ml', 'ezurlalias_ml_incr', 'ezurlwildcard', 'ezbinaryfile', 'ezimagefile', 'ezmedia',
        'ezsite_data', 'ezpackage',
    );

    /** @var object eZDB-like handle */
    private $db;

    /** @var expMcpDatasetRemap */
    private $remap;

    /** @var bool */
    private $skipExisting;

    /**
     * @param object $db eZDB-like handle
     * @param array $options 'skip_existing' (bool)
     */
    public function __construct( $db, expMcpDatasetRemap $remap, array $options = array() )
    {
        $this->db           = $db;
        $this->remap        = $remap;
        $this->skipExisting = !empty( $options['skip_existing'] );
    }

    /**
     * True when $name may be written by an extra-table rule.
     */
    public static function isAllowedName( $name )
    {
        return is_string( $name ) && preg_match( self::NAME_PATTERN, $name ) && !self::isKernelTable( $name );
    }

    /**
     * Whether $name is a table of the kernel schema (or, when the schema
     * cannot be read, any ez* table or one of KERNEL_TABLES).
     */
    public static function isKernelTable( $name )
    {
        $name = strtolower( (string)$name );
        if ( in_array( $name, self::KERNEL_TABLES, true ) )
        {
            return true;
        }
        $tables = self::kernelSchemaTables();
        if ( $tables === null )
        {
            return strncmp( $name, 'ez', 2 ) === 0;
        }
        return in_array( $name, $tables, true );
    }

    /**
     * @return string[]|null the table names of the kernel schema, null when it cannot be read
     */
    public static function kernelSchemaTables( ?string $schemaFile = null )
    {
        if ( $schemaFile === null && self::$kernelSchemaTables !== false )
        {
            return self::$kernelSchemaTables;
        }
        $file = $schemaFile;
        if ( $file === null )
        {
            $root = class_exists( 'eZSys', false ) ? rtrim( (string)eZSys::rootDir(), '/' ) : '';
            if ( $root === '' || !is_file( $root . '/' . self::KERNEL_SCHEMA ) )
            {
                $root = dirname( __FILE__, 5 );
            }
            $file = $root . '/' . self::KERNEL_SCHEMA;
        }
        $tables = null;
        $sql    = is_file( $file ) && is_readable( $file ) ? file_get_contents( $file ) : false;
        if ( is_string( $sql ) && preg_match_all( '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $sql, $m ) )
        {
            $tables = array_values( array_unique( array_map( 'strtolower', $m[1] ) ) );
        }
        if ( $schemaFile === null )
        {
            self::$kernelSchemaTables = $tables;
        }
        return $tables;
    }

    /**
     * Imports one table.
     *
     * @param string $name table name
     * @param array $spec 'mode' (copy|synthetic|empty), 'columns' (string[]), 'rows'
     *                    (list of column => value), 'id_column' (column => kind), 'key' (string[])
     * @return array 'table', 'mode', 'inserted', 'updated', 'skipped', 'deleted', 'warnings'
     * @throws RuntimeException on a refused table (name, kernel table, mongo, missing table)
     */
    public function import( $name, array $spec )
    {
        $this->assertWritable( $name );
        $mode = isset( $spec['mode'] ) ? (string)$spec['mode'] : 'copy';
        $result = array( 'table' => $name, 'mode' => $mode, 'inserted' => 0, 'updated' => 0, 'skipped' => 0,
                         'deleted' => 0, 'warnings' => array() );

        if ( $mode === 'empty' )
        {
            $result['deleted'] = $this->truncate( $name );
            return $result;
        }
        if ( $mode !== 'copy' && $mode !== 'synthetic' )
        {
            throw new RuntimeException( "Unknown table mode '{$mode}' for table {$name}." );
        }

        $columns = array();
        foreach ( isset( $spec['columns'] ) ? (array)$spec['columns'] : array() as $column )
        {
            $columns[] = $this->assertColumn( $column );
        }
        $idColumns = isset( $spec['id_column'] ) ? (array)$spec['id_column'] : array();
        foreach ( array_keys( $idColumns ) as $column )
        {
            $this->assertColumn( $column );
        }
        $rows = isset( $spec['rows'] ) ? (array)$spec['rows'] : array();

        $key = array();
        if ( isset( $spec['key'] ) && $spec['key'] )
        {
            foreach ( (array)$spec['key'] as $column )
            {
                $key[] = $this->assertColumn( $column );
            }
        }
        elseif ( in_array( 'id', $columns, true ) || ( !$columns && $rows && array_key_exists( 'id', reset( $rows ) ) ) )
        {
            $key = array( 'id' );
        }

        if ( !$key && $rows && $this->rowCount( $name ) > 0 )
        {
            $result['skipped'] = count( $rows );
            $result['warnings'][] = array( 'code' => 'table-not-empty',
                                           'message' => 'The table has no key columns and is not empty; rows were not inserted again.',
                                           'context' => array( 'table' => $name, 'rows' => count( $rows ) ) );
            return $result;
        }

        $this->withExceptions( function () use ( $name, $rows, $columns, $idColumns, $key, &$result )
        {
            foreach ( $rows as $index => $row )
            {
                if ( !is_array( $row ) || !$row )
                {
                    $result['skipped']++;
                    $result['warnings'][] = array( 'code' => 'table-row-invalid', 'message' => 'A table row is not a column => value object.',
                                                   'context' => array( 'table' => $name, 'row' => (int)$index ) );
                    continue;
                }
                $unknown = $columns ? array_diff( array_keys( $row ), $columns ) : array();
                if ( $unknown )
                {
                    $result['skipped']++;
                    $result['warnings'][] = array( 'code' => 'table-row-unknown-column',
                                                   'message' => 'A table row names a column outside Column[]; the row was not written.',
                                                   'context' => array( 'table' => $name, 'row' => (int)$index ) );
                    continue;
                }
                foreach ( array_keys( $row ) as $column )
                {
                    $this->assertColumn( $column );
                }
                $row = $this->remap->row( $row, $idColumns );

                $where = null;
                if ( $key )
                {
                    $missing = array_diff( $key, array_keys( $row ) );
                    if ( $missing )
                    {
                        $result['skipped']++;
                        $result['warnings'][] = array( 'code' => 'table-row-no-key', 'message' => 'A table row lacks a key column; the row was not written.',
                                                       'context' => array( 'table' => $name, 'row' => (int)$index ) );
                        continue;
                    }
                    $where = $this->whereClause( $row, $key );
                    $found = $this->db->arrayQuery( 'SELECT COUNT(*) AS c FROM ' . $name . ' WHERE ' . $where );
                    if ( isset( $found[0]['c'] ) && (int)$found[0]['c'] > 0 )
                    {
                        if ( $this->skipExisting )
                        {
                            $result['skipped']++;
                            continue;
                        }
                        $set = array();
                        foreach ( $row as $column => $value )
                        {
                            if ( !in_array( $column, $key, true ) )
                            {
                                $set[] = $column . ' = ' . $this->literal( $value );
                            }
                        }
                        if ( $set )
                        {
                            $this->db->query( 'UPDATE ' . $name . ' SET ' . implode( ', ', $set ) . ' WHERE ' . $where );
                        }
                        $result['updated']++;
                        continue;
                    }
                }

                $values = array();
                foreach ( $row as $value )
                {
                    $values[] = $this->literal( $value );
                }
                $this->db->query( 'INSERT INTO ' . $name . ' (' . implode( ', ', array_keys( $row ) ) . ') VALUES ('
                                  . implode( ', ', $values ) . ')' );
                $result['inserted']++;
            }
        } );

        return $result;
    }

    /**
     * Empties a table (PostImportTruncate[], Mode=empty). DELETE FROM, not
     * TRUNCATE: portable, and it does not commit implicitly on MySQL.
     *
     * @return int rows that were in the table
     */
    public function truncate( $name )
    {
        $this->assertWritable( $name );
        $count = $this->rowCount( $name );
        $this->withExceptions( function () use ( $name )
        {
            $this->db->query( 'DELETE FROM ' . $name );
        } );
        return $count;
    }

    private function rowCount( $name )
    {
        $rows = $this->db->arrayQuery( 'SELECT COUNT(*) AS c FROM ' . $name );
        return isset( $rows[0]['c'] ) ? (int)$rows[0]['c'] : 0;
    }

    private function whereClause( array $row, array $key )
    {
        $parts = array();
        foreach ( $key as $column )
        {
            $parts[] = $row[$column] === null ? $column . ' IS NULL' : $column . ' = ' . $this->literal( $row[$column] );
        }
        return implode( ' AND ', $parts );
    }

    private function literal( $value )
    {
        if ( $value === null )
        {
            return 'NULL';
        }
        if ( is_bool( $value ) )
        {
            return $value ? '1' : '0';
        }
        if ( is_int( $value ) )
        {
            return (string)$value;
        }
        if ( is_float( $value ) )
        {
            return is_finite( $value ) ? var_export( $value, true ) : 'NULL';
        }
        if ( is_array( $value ) || is_object( $value ) )
        {
            $value = json_encode( $value );
        }
        return "'" . $this->db->escapeString( (string)$value ) . "'";
    }

    private function assertWritable( $name )
    {
        if ( !is_string( $name ) || !preg_match( self::NAME_PATTERN, $name ) )
        {
            throw new RuntimeException( 'Refused: ' . json_encode( $name ) . ' is not a valid table name.' );
        }
        if ( self::isKernelTable( $name ) )
        {
            throw new RuntimeException( "Refused: {$name} is a kernel table; it is written through the kernel only." );
        }
        if ( $this->db->databaseName() === 'mongo' )
        {
            throw new RuntimeException( 'Refused: extra tables are not supported on a mongo target.' );
        }
        if ( method_exists( $this->db, 'relationList' ) )
        {
            $tables = $this->db->relationList();
            if ( is_array( $tables ) && !in_array( $name, $tables, true ) && !in_array( strtolower( $name ), array_map( 'strtolower', $tables ), true ) )
            {
                throw new RuntimeException( "Refused: table {$name} does not exist in the target; create it first (extension SQL)." );
            }
        }
    }

    private function assertColumn( $column )
    {
        if ( !is_string( $column ) || !preg_match( self::NAME_PATTERN, $column ) )
        {
            throw new RuntimeException( 'Refused: ' . json_encode( $column ) . ' is not a valid column name.' );
        }
        return $column;
    }

    /**
     * Runs $fn in a transaction with eZDB in exception mode (when the handle
     * supports it), so a failing statement becomes an exception and a
     * rollback instead of a fatal report; the previous error mode is
     * restored afterwards.
     */
    private function withExceptions( callable $fn )
    {
        $db = $this->db;
        try
        {
            expMcpDatasetImportGuard::withDbExceptions( $db, function () use ( $db, $fn )
            {
                if ( method_exists( $db, 'begin' ) )
                {
                    expMcpDatasetImportGuard::transaction( $db, $fn );
                }
                else
                {
                    $fn();
                }
            } );
        }
        catch ( Throwable $e )
        {
            throw new RuntimeException( 'Writing the extra table failed: ' . $e->getMessage(), 0, $e );
        }
    }
}
