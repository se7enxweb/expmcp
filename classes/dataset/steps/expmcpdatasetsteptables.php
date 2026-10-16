<?php
/**
 * Import step 7: extra tables.
 *
 * Package files: tables/<name>.json
 *
 *   {"mode": "copy", "columns": ["id", "owner_id", "message"], "key": ["id"],
 *    "id_column": {"owner_id": "user"}, "rows": [{"id": 1, "owner_id": 14, "message": "..."}]}
 *
 * Which tables: only those the rule file of the run names ([Table_<name>]);
 * without a rule file no table is touched. The package is untrusted, so the
 * mode always comes from the rule file (a package cannot turn a copy into
 * "empty"), and the rule file's IdColumn[] win over the package's. A rule
 * table the package does not carry is still handled when it needs no
 * package data: Mode=empty empties it, Mode=synthetic writes its Row[]
 * entries.
 *
 * The writing itself is expMcpDatasetTableImporter: generic eZDB SQL,
 * escapeString(), every kernel table refused, idempotent by key columns.
 */
class expMcpDatasetStepTables extends expMcpDatasetStepBase
{
    const STEP = 7;

    public function run( expMcpDatasetImportContext $context, $budgetSeconds = null )
    {
        $result   = new expMcpDatasetStepResult( self::STEP, 'tables', $context );
        $importer = new expMcpDatasetTableImporter( $this->env->db(), expMcpDatasetRemap::fromAllocator( $context->allocator() ),
                                                    array( 'skip_existing' => (bool)$context->option( 'SkipExisting', false ) ) );

        foreach ( self::plan( $this->packageTables(), $this->env->rules() ) as $name => $entry )
        {
            if ( $entry['spec'] === null )
            {
                $result->warn( $entry['code'], $entry['message'], array( 'table' => $name ) );
                continue;
            }
            try
            {
                $done = $importer->import( $name, $entry['spec'] );
            }
            catch ( RuntimeException $e )
            {
                $result->warn( 'table-refused', 'The extra table was not written.',
                               array( 'table' => $name, 'error' => substr( $e->getMessage(), 0, 200 ) ) );
                continue;
            }
            foreach ( array( 'inserted', 'updated', 'skipped', 'deleted' ) as $key )
            {
                $result->count( 'table_rows_' . $key, $done[$key] );
            }
            foreach ( $done['warnings'] as $warning )
            {
                $result->warn( $warning['code'], $warning['message'], $warning['context'] );
            }
            $result->count( 'tables' );
        }
        return $result->toArray();
    }

    /**
     * Decides per table what to write. Kernel-free.
     *
     * @param array $packageTables name => decoded tables/<name>.json
     * @param array $rules expMcpDatasetRuleFile::values() (may be empty)
     * @return array name => array( 'spec' => array|null, 'code' => string, 'message' => string )
     */
    public static function plan( array $packageTables, array $rules )
    {
        $ruleTables = isset( $rules['tables'] ) && is_array( $rules['tables'] ) ? $rules['tables'] : array();
        $useRules   = $rules !== array();
        $names      = array_unique( array_merge( array_keys( $packageTables ), array_keys( $ruleTables ) ) );
        sort( $names );

        $plan = array();
        foreach ( $names as $name )
        {
            $package = isset( $packageTables[$name] ) && is_array( $packageTables[$name] ) ? $packageTables[$name] : null;
            $rule    = isset( $ruleTables[$name] ) && is_array( $ruleTables[$name] ) ? $ruleTables[$name] : null;
            if ( !$useRules )
            {
                $plan[$name] = array( 'spec' => null, 'code' => 'table-no-rule-file',
                                      'message' => 'No rule file applies; extra tables are written only as a rule file names them. The table was not touched.' );
                continue;
            }
            if ( $rule === null )
            {
                $plan[$name] = array( 'spec' => null, 'code' => 'table-not-in-rules',
                                      'message' => 'The package carries a table the rule file does not name; it was not written.' );
                continue;
            }
            if ( !is_string( $name ) || !expMcpDatasetTableImporter::isAllowedName( $name ) )
            {
                $plan[$name] = array( 'spec' => null, 'code' => 'table-refused',
                                      'message' => 'The table is a kernel table or has no valid name; it is never written by an import.' );
                continue;
            }
            // The rule file decides the mode; the package's "mode" is ignored.
            $mode = isset( $rule['mode'] ) && is_string( $rule['mode'] ) && $rule['mode'] !== '' ? $rule['mode'] : 'copy';
            $spec = array(
                'mode'      => $mode,
                // The rule file's Column[] limits what a row may name; the package's list only without one.
                'columns'   => !empty( $rule['columns'] ) ? (array)$rule['columns']
                             : ( $package !== null && isset( $package['columns'] ) ? (array)$package['columns'] : array() ),
                'id_column' => array_merge( $package !== null && isset( $package['id_column'] ) ? (array)$package['id_column'] : array(),
                                            $rule !== null && isset( $rule['id_column'] ) ? (array)$rule['id_column'] : array() ),
                'key'       => $package !== null && isset( $package['key'] ) ? (array)$package['key'] : array(),
                'rows'      => $package !== null && isset( $package['rows'] ) ? (array)$package['rows'] : array(),
            );
            if ( $mode === 'synthetic' && !$spec['rows'] && $rule !== null && !empty( $rule['rows'] ) )
            {
                $spec['rows'] = (array)$rule['rows'];
            }
            if ( $mode === 'copy' && $package === null )
            {
                $plan[$name] = array( 'spec' => null, 'code' => 'table-missing-in-package',
                                      'message' => 'The rule file names a copied table the package does not carry.' );
                continue;
            }
            $plan[$name] = array( 'spec' => $spec, 'code' => '', 'message' => '' );
        }
        return $plan;
    }

    /**
     * @return array name => decoded tables/<name>.json
     */
    private function packageTables()
    {
        $tables = array();
        foreach ( glob( $this->env->package()->directory() . '/tables/*.json' ) ?: array() as $file )
        {
            $name = basename( $file, '.json' );
            if ( !preg_match( expMcpDatasetTableImporter::NAME_PATTERN, $name ) )
            {
                continue;
            }
            $data = json_decode( (string)file_get_contents( $file ), true );
            if ( is_array( $data ) )
            {
                $tables[$name] = $data;
            }
        }
        return $tables;
    }
}
