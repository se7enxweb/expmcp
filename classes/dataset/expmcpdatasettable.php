<?php
/**
 * Extra database tables of a dataset export (`[Table_<name>]` blocks of the
 * rule file). Export side only; the import is expMcpDatasetTableImporter.
 *
 * No table leaves the source unless a rule names it, and then only in one
 * of three forms:
 *
 *   - `Mode=copy`: the rows, but only the columns listed in `Column[]` (a
 *     whitelist; a copy without one is refused). A column with a
 *     `Replace[<col>]` rule is replaced (keep, empty, null, const:<v>, email,
 *     name, words, int-range:a-b, hash); a whitelisted column without one is
 *     copied as it is and reported as clear text. `IdColumn[<col>]` columns
 *     are copied as they are (the import remaps them).
 *   - `Mode=empty`: no rows, the column list only (schema only).
 *   - `Mode=synthetic`: the rows written in the rule file (`Row[]`), nothing
 *     read from the source table.
 *
 * **Copy needs a unique order.** Rows are read in pages, and paging over a
 * column that is not unique can skip or repeat rows. The order is `Key[]`
 * of the rule, else the table's primary key from the schema; without
 * either the copy is refused. The key columns must be in `Column[]`; they
 * are the package's "key", which the import uses to find rows again.
 *
 * **Copy is bounded.** At most `MaxRows` rows (default 10000): the rows are
 * counted first and a larger table is refused, nothing is cut silently.
 * Tables that hold accounts, sessions, orders, form submissions,
 * notifications, logs, the attribute store and the URL alias store
 * (SENSITIVE_TABLES, SENSITIVE_PATTERN) are never copied, whatever the rule
 * says; Mode=empty and Mode=synthetic stay possible for them.
 *
 * **Copy streams.** Rows go straight into tables/<name>.json through a
 * temporary file, a page at a time; the run can pause between pages and go
 * on with the cursor exportTo() returns. The file has the same form as
 * before: name, mode, columns, key, id_column, rows.
 *
 * Reads through eZDB with generic SQL only: the column list from
 * eZDbSchema where available, else from one row; rows with
 * `arrayQuery( $sql, array( 'limit', 'offset' ) )`. The table and column
 * names are validated against the actual table before any SQL is built.
 * Refused on the mongo database type.
 */
class expMcpDatasetTable
{
    const BATCH = 500;

    /** Kernel tables that are never copied. */
    const SENSITIVE_TABLES = array(
        'ezuser', 'ezuser_setting', 'ezuser_accountkey', 'ezuser_discountrule', 'ezuservisit', 'ezuser_role',
        'ezsession', 'ezforgot_password', 'ezcontentobject_attribute', 'ezcontentobject_name',
        'ezcontentobject_version', 'ezcontentobject_trash', 'ezurlalias', 'ezurlalias_ml', 'ezurlalias_ml_incr',
        'ezurlwildcard', 'ezpending_actions', 'ezpreferences', 'ezcontentbrowsebookmark', 'ezcontentbrowserecent',
        'ezsubtree_notification_rule', 'ezgeneral_digest_user_settings', 'ezwishlist', 'ezpaymentobject',
        'ezproductcollection', 'ezproductcollection_item', 'ezproductcollection_item_opt', 'ezworkflow_process',
        'ezoperation_memento', 'ezsearch_search_phrase', 'ezsearch_object_word_link', 'ezsearch_word',
        'ezbinaryfile', 'ezimagefile', 'ezmedia', 'ezdfsfile', 'ezdbfile', 'ezdbfile_data',
    );

    /** Table name prefixes and parts that are never copied either. */
    const SENSITIVE_PATTERN = '/^(ezorder|ezbasket|ezinfocollection|ezcollab|eznotification|ezaudit|ezuser|ezsession|ezmail|ezmessage|ezsearch_)|(^|_)(log|logs|audit|session|sessions|token|tokens)(_|$)/';

    /** @var object eZDB or compatible (arrayQuery, escapeString, databaseName) */
    private $db;

    /** @var expMcpDatasetContext */
    private $context;

    /** @var expMcpDatasetReport */
    private $report;

    /** @var callable|null function ( string $table ): string[]|null; tests replace the schema lookup */
    private $columnLookup;

    /** @var callable|null function ( string $table ): string[]; tests replace the primary key lookup */
    private $keyLookup;

    /**
     * @param object               $db           eZDB::instance() or a compatible object
     * @param expMcpDatasetContext $context      for the deterministic replacements
     * @param expMcpDatasetReport  $report
     * @param callable|null        $columnLookup table => column names, or null when the table does not exist
     * @param callable|null        $keyLookup    table => primary key columns (empty: none)
     */
    public function __construct( $db, expMcpDatasetContext $context, expMcpDatasetReport $report, $columnLookup = null, $keyLookup = null )
    {
        $this->db = $db;
        $this->context = $context;
        $this->report = $report;
        $this->columnLookup = $columnLookup;
        $this->keyLookup = $keyLookup;
    }

    /**
     * Whether a table is one that is never copied.
     *
     * @param string $table
     * @return bool
     */
    public static function isSensitive( $table )
    {
        $table = strtolower( (string)$table );

        return in_array( $table, self::SENSITIVE_TABLES, true ) || (bool)preg_match( self::SENSITIVE_PATTERN, $table );
    }

    /**
     * Exports one table rule into tables/<name>.json of $writer, or a page
     * of it.
     *
     * @param string                     $table  the table name ([Table_<name>])
     * @param array                      $rule   the normalised block (expMcpDatasetRuleFile::tables())
     * @param expMcpDatasetPackageWriter $writer
     * @param array|null                 $cursor null to start; what the last call returned to go on
     * @param callable|null              $pause  function (): bool, asked after every page; true pauses
     * @return array 'done' => bool, 'cursor' => array|null, 'rows' => int (rows written so far)
     * @throws RuntimeException when the rule cannot be applied
     */
    public function exportTo( $table, array $rule, expMcpDatasetPackageWriter $writer, ?array $cursor = null, $pause = null )
    {
        $table = (string)$table;
        $mode = (string)( $rule['mode'] ?? 'copy' );
        $relative = 'tables/' . $table . '.json';
        if ( $mode !== 'copy' )
        {
            $writer->writeJson( $relative, $this->export( $table, $rule ), false );

            return array( 'done' => true, 'cursor' => null, 'rows' => count( (array)( $rule['rows'] ?? array() ) ) );
        }

        $plan = $this->copyPlan( $table, $rule, $cursor === null );
        $part = $writer->path( $relative . '.rows.tmp' );
        if ( $cursor === null )
        {
            $total = $this->rowCount( $table );
            if ( $total > $plan['max_rows'] )
            {
                throw new RuntimeException( "[Table_{$table}] has {$total} rows, more than MaxRows={$plan['max_rows']}; nothing of it was written." );
            }
            $dir = dirname( $part );
            if ( !is_dir( $dir ) && !@mkdir( $dir, 0750, true ) && !is_dir( $dir ) )
            {
                throw new RuntimeException( "Cannot create the directory for '{$relative}'." );
            }
            $head = substr( json_encode( array(
                'name' => $table, 'mode' => 'copy', 'columns' => $plan['columns'], 'key' => $plan['key'],
                'id_column' => $plan['id_columns'], 'rows' => array(),
            ), expMcpDatasetPackageWriter::JSON_FLAGS | JSON_THROW_ON_ERROR ), 0, -2 ) . "\n";
            if ( file_put_contents( $part, $head ) === false )
            {
                throw new RuntimeException( "Cannot write '{$relative}'." );
            }
            $writer->addWritten( strlen( $head ) );
            $cursor = array( 'offset' => 0, 'bytes' => strlen( $head ), 'rows' => 0 );
        }
        else
        {
            // A page written after the last saved cursor is written again.
            $handle = @fopen( $part, 'r+b' );
            if ( $handle === false || !ftruncate( $handle, (int)$cursor['bytes'] ) )
            {
                throw new RuntimeException( "Cannot continue '{$relative}': its partial file is gone; start a new run." );
            }
            fclose( $handle );
        }

        $sql = 'SELECT ' . implode( ', ', $plan['columns'] ) . ' FROM ' . $table . ' ORDER BY ' . implode( ', ', $plan['key'] );
        while ( true )
        {
            $rows = (array)$this->db->arrayQuery( $sql, array( 'offset' => (int)$cursor['offset'], 'limit' => self::BATCH ) );
            $chunk = '';
            foreach ( $rows as $row )
            {
                $cursor['rows']++;
                if ( $cursor['rows'] > $plan['max_rows'] )
                {
                    throw new RuntimeException( "[Table_{$table}] grew beyond MaxRows={$plan['max_rows']} while it was read." );
                }
                $out = $this->replaceRow( $table, $row, $plan['columns'], $plan['replace'], (int)$cursor['rows'] );
                $chunk .= ( $cursor['rows'] > 1 ? ",\n" : '' ) . json_encode( $out, expMcpDatasetPackageWriter::JSON_FLAGS | JSON_THROW_ON_ERROR );
            }
            if ( $chunk !== '' )
            {
                if ( file_put_contents( $part, $chunk, FILE_APPEND ) !== strlen( $chunk ) )
                {
                    throw new RuntimeException( "Cannot write '{$relative}'." );
                }
                $writer->addWritten( strlen( $chunk ) );
            }
            $cursor['offset'] += count( $rows );
            $cursor['bytes'] += strlen( $chunk );
            if ( count( $rows ) < self::BATCH )
            {
                break;
            }
            if ( $pause !== null && call_user_func( $pause ) )
            {
                return array( 'done' => false, 'cursor' => $cursor, 'rows' => (int)$cursor['rows'] );
            }
        }
        $tail = "\n]}\n";
        if ( file_put_contents( $part, $tail, FILE_APPEND ) !== strlen( $tail ) || !rename( $part, $writer->path( $relative ) ) )
        {
            throw new RuntimeException( "Cannot write '{$relative}'." );
        }
        $writer->addWritten( strlen( $tail ) );
        $this->report->count( 'table_rows', (int)$cursor['rows'] );

        return array( 'done' => true, 'cursor' => null, 'rows' => (int)$cursor['rows'] );
    }

    /**
     * Exports one table rule as an array: synthetic and empty tables, and
     * copied tables for callers that hold the rows in memory (small
     * tables, tests). The bounds and checks of exportTo() apply.
     *
     * @param string $table the table name ([Table_<name>])
     * @param array  $rule  the normalised block (expMcpDatasetRuleFile::tables())
     * @return array name, mode, columns, key, id_column, rows
     * @throws RuntimeException when the rule cannot be applied
     */
    public function export( $table, array $rule )
    {
        $table = (string)$table;
        if ( !preg_match( '/^[A-Za-z][A-Za-z0-9_]*$/', $table ) )
        {
            throw new RuntimeException( "'{$table}' is not a table name." );
        }
        $mode = (string)( $rule['mode'] ?? 'copy' );
        $idColumns = (array)( $rule['id_column'] ?? array() );
        $out = array( 'name' => $table, 'mode' => $mode, 'columns' => array(), 'key' => array(), 'id_column' => $idColumns, 'rows' => array() );

        if ( $mode === 'synthetic' )
        {
            $columns = array();
            foreach ( (array)$rule['rows'] as $row )
            {
                foreach ( array_keys( $row ) as $column )
                {
                    $columns[$column] = true;
                }
            }
            $out['columns'] = array_keys( $columns );
            $out['rows'] = array_values( (array)$rule['rows'] );
            $this->report->count( 'table_rows', count( $out['rows'] ) );

            return $out;
        }

        $this->assertSupported();
        $actual = $this->columns( $table );
        if ( $actual === null )
        {
            throw new RuntimeException( "The table {$table} does not exist on the source." );
        }

        if ( $mode === 'empty' )
        {
            $out['columns'] = (array)$rule['columns'] !== array() ? $this->checkColumns( $table, (array)$rule['columns'], $actual ) : $actual;

            return $out;
        }

        $plan = $this->copyPlan( $table, $rule, true );
        $total = $this->rowCount( $table );
        if ( $total > $plan['max_rows'] )
        {
            throw new RuntimeException( "[Table_{$table}] has {$total} rows, more than MaxRows={$plan['max_rows']}; nothing of it was written." );
        }
        $out['columns'] = $plan['columns'];
        $out['key'] = $plan['key'];
        $sql = 'SELECT ' . implode( ', ', $plan['columns'] ) . ' FROM ' . $table . ' ORDER BY ' . implode( ', ', $plan['key'] );
        $rowNumber = 0;
        for ( $offset = 0; ; $offset += self::BATCH )
        {
            $rows = (array)$this->db->arrayQuery( $sql, array( 'offset' => $offset, 'limit' => self::BATCH ) );
            foreach ( $rows as $row )
            {
                if ( ++$rowNumber > $plan['max_rows'] )
                {
                    throw new RuntimeException( "[Table_{$table}] grew beyond MaxRows={$plan['max_rows']} while it was read." );
                }
                $out['rows'][] = $this->replaceRow( $table, $row, $plan['columns'], $plan['replace'], $rowNumber );
            }
            if ( count( $rows ) < self::BATCH )
            {
                break;
            }
        }
        $this->report->count( 'table_rows', count( $out['rows'] ) );

        return $out;
    }

    /**
     * Checks a copy rule and works out what to read: columns, key, replace
     * rules, the row cap. Reports the whitelisted columns copied in clear.
     *
     * @param bool $report whether to report the columns copied in clear (once per table)
     * @return array columns, key, id_columns, replace, max_rows
     * @throws RuntimeException
     */
    private function copyPlan( $table, array $rule, $report )
    {
        if ( !preg_match( '/^[A-Za-z][A-Za-z0-9_]*$/', $table ) )
        {
            throw new RuntimeException( "'{$table}' is not a table name." );
        }
        if ( self::isSensitive( $table ) )
        {
            throw new RuntimeException( "[Table_{$table}] Mode=copy is refused: the table holds accounts, sessions, orders, form data, logs or other "
                . 'personal data and is never copied (Mode=empty or Mode=synthetic are possible).' );
        }
        $this->assertSupported();
        $actual = $this->columns( $table );
        if ( $actual === null )
        {
            throw new RuntimeException( "The table {$table} does not exist on the source." );
        }
        $idColumns = (array)( $rule['id_column'] ?? array() );
        $whitelist = (array)( $rule['columns'] ?? array() );
        if ( $whitelist === array() )
        {
            throw new RuntimeException( "[Table_{$table}] Mode=copy needs Column[]: a table is never copied whole." );
        }
        foreach ( array_keys( $idColumns ) as $column )
        {
            if ( !in_array( $column, $whitelist, true ) )
            {
                $whitelist[] = $column;
            }
        }
        $columns = $this->checkColumns( $table, $whitelist, $actual );
        foreach ( array_keys( (array)( $rule['replace'] ?? array() ) ) as $column )
        {
            if ( !in_array( $column, $columns, true ) )
            {
                throw new RuntimeException( "[Table_{$table}] Replace[{$column}] names a column that is not in Column[]." );
            }
        }

        $key = array_values( (array)( $rule['key'] ?? array() ) );
        if ( $key === array() )
        {
            $key = $this->primaryKey( $table );
            if ( $key === array() )
            {
                throw new RuntimeException( "[Table_{$table}] Mode=copy needs a unique order: name the key columns in Key[] (the table has no primary key)." );
            }
        }
        foreach ( $key as $column )
        {
            if ( !in_array( $column, $columns, true ) )
            {
                throw new RuntimeException( "[Table_{$table}] the key column {$column} must be in Column[]: the rows are read in its order and found again by it." );
            }
        }

        foreach ( $report ? $columns : array() as $column )
        {
            if ( !isset( $rule['replace'][$column] ) && !isset( $idColumns[$column] ) )
            {
                $this->report->clearTextAttribute( 'table_' . $table, $column, 'Column[] without Replace[]' );
            }
        }

        return array(
            'columns'    => $columns,
            'key'        => $key,
            'id_columns' => $idColumns,
            'replace'    => (array)( $rule['replace'] ?? array() ),
            'max_rows'   => max( 1, (int)( $rule['max_rows'] ?? expMcpDatasetRuleFile::DEFAULT_MAX_ROWS ) ),
        );
    }

    /**
     * Applies the Replace rules to one row.
     *
     * @param string $table
     * @param array  $row
     * @param string[] $columns
     * @param array  $replace column => array( rule, arg )
     * @param int    $rowNumber
     * @return array
     */
    public function replaceRow( $table, array $row, array $columns, array $replace, $rowNumber )
    {
        $out = array();
        foreach ( $columns as $column )
        {
            $value = $row[$column] ?? null;
            if ( isset( $replace[$column] ) )
            {
                $value = $this->replaceValue( $table, $column, $value, $replace[$column], $rowNumber );
            }
            $out[$column] = $value;
        }

        return $out;
    }

    /**
     * @param string $table
     * @param string $column
     * @param mixed  $value
     * @param array  $rule array( 'rule' => ..., 'arg' => ... )
     * @param int    $rowNumber
     * @return mixed
     */
    public function replaceValue( $table, $column, $value, array $rule, $rowNumber )
    {
        $key = 'table/' . $table . '/' . $column . '/' . (int)$rowNumber;
        switch ( $rule['rule'] )
        {
            case 'keep':
                return $value;
            case 'empty':
                return '';
            case 'null':
                return null;
            case 'const':
                return (string)$rule['arg'];
            case 'email':
                return $value === null || $value === '' ? $value : $this->context->placeholderEmail( (string)$value );
            case 'name':
            case 'words':
                if ( $value === null || $value === '' )
                {
                    return $value;
                }

                return $this->context->replaceText( (string)$value, $this->context->words( $key ) );
            case 'int-range':
                list( $low, $high ) = $rule['arg'];
                $n = hexdec( substr( hash_hmac( 'sha256', $key, $this->context->seed() ), 0, 7 ) );

                return $low + ( $n % ( $high - $low + 1 ) );
            case 'hash':
                // Keyed with the run secret: equal values stay equal within the
                // package, nobody without the secret can test candidates. With an
                // explicit [Dataset] Seed the rule file must allow this
                // (AllowReproducibleHash), see expMcpDatasetRuleFile.
                return $value === null ? null : substr( hash_hmac( 'sha256', 'hash/' . (string)$value, $this->context->seed() ), 0, 32 );
        }

        throw new RuntimeException( "Unknown Replace rule '{$rule['rule']}'." );
    }

    /**
     * Column names of a table, or null when it does not exist.
     *
     * @param string $table
     * @return string[]|null
     */
    public function columns( $table )
    {
        if ( $this->columnLookup !== null )
        {
            return call_user_func( $this->columnLookup, $table );
        }
        $schema = $this->schema( $table );
        if ( isset( $schema['fields'] ) )
        {
            return array_keys( $schema['fields'] );
        }
        try
        {
            $rows = $this->db->arrayQuery( 'SELECT * FROM ' . $table, array( 'offset' => 0, 'limit' => 1 ) );
        }
        catch ( Throwable $e )
        {
            return null;
        }
        if ( !is_array( $rows ) )
        {
            return null;
        }

        return $rows === array() ? array() : array_keys( $rows[0] );
    }

    /**
     * The primary key columns of a table from the schema; empty when there
     * is none or the schema cannot be read.
     *
     * @param string $table
     * @return string[]
     */
    public function primaryKey( $table )
    {
        if ( $this->keyLookup !== null )
        {
            return array_values( (array)call_user_func( $this->keyLookup, $table ) );
        }
        $schema = $this->schema( $table );
        foreach ( (array)( $schema['indexes'] ?? array() ) as $index )
        {
            if ( is_array( $index ) && ( $index['type'] ?? '' ) === 'primary' )
            {
                $fields = array();
                foreach ( (array)( $index['fields'] ?? array() ) as $field )
                {
                    $fields[] = is_array( $field ) ? (string)( $field['name'] ?? '' ) : (string)$field;
                }

                return array_values( array_filter( $fields, 'strlen' ) );
            }
        }

        return array();
    }

    /**
     * @return array|null the generic eZDbSchema definition of one table
     */
    private function schema( $table )
    {
        if ( !class_exists( 'eZDbSchema' ) )
        {
            return null;
        }
        try
        {
            $schema = eZDbSchema::instance();
            if ( is_object( $schema ) )
            {
                $data = $schema->schema( array( 'table_include' => array( $table ), 'format' => 'generic' ) );
                if ( isset( $data[$table] ) && is_array( $data[$table] ) )
                {
                    return $data[$table];
                }
            }
        }
        catch ( Throwable $e )
        {
            // no schema: the callers fall back or refuse
        }

        return null;
    }

    private function rowCount( $table )
    {
        $rows = $this->db->arrayQuery( 'SELECT COUNT(*) AS c FROM ' . $table );

        return isset( $rows[0]['c'] ) ? (int)$rows[0]['c'] : 0;
    }

    private function assertSupported()
    {
        if ( method_exists( $this->db, 'databaseName' ) && $this->db->databaseName() === 'mongo' )
        {
            throw new RuntimeException( 'Extra tables are not supported on the mongo database type.' );
        }
    }

    private function checkColumns( $table, array $wanted, array $actual )
    {
        $out = array();
        foreach ( $wanted as $column )
        {
            if ( !preg_match( '/^[A-Za-z][A-Za-z0-9_]*$/', (string)$column ) || ( $actual !== array() && !in_array( $column, $actual, true ) ) )
            {
                throw new RuntimeException( "[Table_{$table}] names a column that the table does not have." );
            }
            $out[] = (string)$column;
        }
        if ( $actual === array() )
        {
            $this->report->warn( 'table-columns-unverified', 'the columns of an empty table could not be verified', array( 'table' => $table ) );
        }

        return $out;
    }
}
