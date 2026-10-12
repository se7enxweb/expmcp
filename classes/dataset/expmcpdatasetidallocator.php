<?php
/**
 * Id decisions of one dataset import: which id a record gets in the target,
 * the old id / remote_id -> new id map, and the sequence correction after
 * fixed-id inserts.
 *
 * **Preserve mode.** Every record keeps its package id. The kernel inserts a
 * preset key as it is (eZPersistentObject::storeObject() only leaves out
 * keys that are null), so the database sequence does not see those ids:
 * PostgreSQL and Oracle sequences stay where they were, and the next
 * kernel-allocated insert (an attribute row, a user node in a later step)
 * would collide. correctSequences() fixes that and must run after EVERY step
 * that inserted fixed ids, not only at the end of the run.
 *
 * **Remap mode.** targetId() returns null, the kernel allocates, and the
 * caller records the result with record(); newId() answers later lookups.
 *
 * **Sequences per database:**
 *   - mysql (mysqli, MariaDB): InnoDB advances AUTO_INCREMENT on explicit
 *     inserts already; we still set `ALTER TABLE t AUTO_INCREMENT = max+1`
 *     per touched table when the counter (SHOW TABLE STATUS, with MySQL 8's
 *     statistics cache switched off for the session) is lower, so the state
 *     does not depend on the engine or on innodb_autoinc_lock_mode. A
 *     counter above max+1 is kept: lowering it would hand out ids of rows
 *     deleted at the top again. ALTER TABLE commits implicitly on MySQL, so
 *     this refuses to run inside an open eZDB transaction.
 *   - postgresql: per touched table, setval() of its sequence
 *     (<table>_<key>_seq) to the greater of max(key) and the sequence's
 *     last value: never lowered (the driver's correctSequenceValues() sets
 *     every sequence of the database to max(key), which can lower one).
 *   - oracle: the driver's correctSequenceValues() (detected with
 *     method_exists, as eZDbSchemaInterface does).
 *   - sqlite: rowid is max+1 anyway; nothing to do.
 *   - mongo: nextSeqID() uses max+1; nothing to do (preserve is refused on
 *     mongo by the preflight anyway).
 *
 * The database handle is duck-typed (databaseName(), arrayQuery(), query(),
 * optionally transactionCounter() and correctSequenceValues()), so the unit
 * tests pass a fake instead of eZDB.
 *
 * State round-trips through toArray()/fromArray() so a resumable run
 * (expMcpDatasetRun) can persist it in state.json.
 */
class expMcpDatasetIdAllocator
{
    const MODE_PRESERVE = 'preserve';
    const MODE_REMAP    = 'remap';

    /**
     * Tables a dataset import may insert with fixed ids, and their key
     * column. Only these are ever named in SQL here; the list is also the
     * whitelist that keeps table names out of the injection surface.
     */
    const TABLE_KEYS = array(
        'ezcontentobject'           => 'id',
        'ezcontentobject_tree'      => 'node_id',
        'ezcontentobject_version'   => 'id',
        'ezcontentobject_attribute' => 'id',
        'eznode_assignment'         => 'id',
        'ezcontentclass'            => 'id',
        'ezcontentclass_attribute'  => 'id',
        'ezcontentclassgroup'       => 'id',
        'ezsection'                 => 'id',
        'ezcobj_state'              => 'id',
        'ezcobj_state_group'        => 'id',
        'ezrole'                    => 'id',
        'ezpolicy'                  => 'id',
        'ezpolicy_limitation'       => 'id',
        'ezpolicy_limitation_value' => 'id',
        'ezuser_role'               => 'id',
        'ezurlwildcard'             => 'id',
    );

    /** Kinds of ids the map knows. */
    const KINDS = array( 'object', 'node', 'class', 'class_attribute', 'class_group', 'section',
                         'state', 'state_group', 'role', 'policy', 'language', 'user' );

    /** @var string */
    private $mode;

    /** @var object|null eZDB-like handle */
    private $db;

    /** @var array kind => array( oldId => newId ) */
    private $map = array();

    /** @var array kind => array( remoteId => newId ) */
    private $remoteMap = array();

    /** @var array table => true */
    private $touched = array();

    /**
     * @param string $mode 'preserve' or 'remap'
     * @param object|null $db eZDB-like handle; null until sequences are corrected
     */
    public function __construct( $mode, $db = null )
    {
        if ( $mode !== self::MODE_PRESERVE && $mode !== self::MODE_REMAP )
        {
            throw new InvalidArgumentException( "Unknown id mode '{$mode}'; expected 'preserve' or 'remap'." );
        }
        $this->mode = $mode;
        $this->db   = $db;
    }

    public function mode()
    {
        return $this->mode;
    }

    public function isPreserve()
    {
        return $this->mode === self::MODE_PRESERVE;
    }

    public function setDb( $db )
    {
        $this->db = $db;
    }

    /**
     * The id to preset before the first store(), or null to let the kernel
     * allocate (remap mode).
     *
     * @return int|null
     */
    public function targetId( $kind, $oldId )
    {
        $this->assertKind( $kind );
        if ( !$this->isPreserve() )
        {
            return null;
        }
        $oldId = (int)$oldId;
        if ( $oldId <= 0 )
        {
            throw new InvalidArgumentException( "A {$kind} id to preserve must be a positive integer." );
        }
        return $oldId;
    }

    /**
     * Records where a package record landed in the target.
     */
    public function record( $kind, $oldId, $newId, $remoteId = '' )
    {
        $this->assertKind( $kind );
        $oldId = (int)$oldId;
        $newId = (int)$newId;
        if ( $this->isPreserve() && $oldId > 0 && $oldId !== $newId )
        {
            throw new RuntimeException( "Preserve mode: {$kind} {$oldId} was stored as {$newId}." );
        }
        if ( isset( $this->map[$kind][$oldId] ) && $this->map[$kind][$oldId] !== $newId )
        {
            throw new RuntimeException( "{$kind} {$oldId} is already mapped to {$this->map[$kind][$oldId]}, not {$newId}." );
        }
        $this->map[$kind][$oldId] = $newId;
        if ( (string)$remoteId !== '' )
        {
            $this->remoteMap[$kind][(string)$remoteId] = $newId;
        }
    }

    /**
     * @return int|null the target id of a package id, null when unknown
     */
    public function newId( $kind, $oldId )
    {
        $this->assertKind( $kind );
        $oldId = (int)$oldId;
        return isset( $this->map[$kind][$oldId] ) ? $this->map[$kind][$oldId] : null;
    }

    /**
     * @return int|null
     */
    public function idForRemoteId( $kind, $remoteId )
    {
        $this->assertKind( $kind );
        return isset( $this->remoteMap[$kind][(string)$remoteId] ) ? $this->remoteMap[$kind][(string)$remoteId] : null;
    }

    /**
     * @return array kind => array( oldId => newId )
     */
    public function mapping()
    {
        return $this->map;
    }

    /**
     * Notes that $table received rows with preset ids in this step.
     */
    public function touch( $table )
    {
        if ( !isset( self::TABLE_KEYS[$table] ) )
        {
            throw new InvalidArgumentException( "Table '{$table}' is not a known fixed-id table." );
        }
        $this->touched[$table] = true;
    }

    public function touchedTables()
    {
        return array_keys( $this->touched );
    }

    /**
     * The table's current AUTO_INCREMENT counter (MySQL/MariaDB), or null
     * when it cannot be read. SHOW TABLE STATUS, after switching MySQL 8's
     * information_schema_stats_expiry off for the session: the cached value
     * may be older than the last inserts.
     *
     * @param string $table a whitelisted table name
     * @return int|null
     */
    private function currentAutoIncrement( $table )
    {
        if ( !isset( self::TABLE_KEYS[$table] ) )
        {
            throw new InvalidArgumentException( "Table '{$table}' is not a known fixed-id table." );
        }
        $this->freshTableStatistics();
        $rows = $this->db->arrayQuery( "SHOW TABLE STATUS LIKE '" . $this->db->escapeString( (string)$table ) . "'" );
        if ( !is_array( $rows ) || !isset( $rows[0] ) )
        {
            return null;
        }
        $row = array_change_key_case( $rows[0], CASE_LOWER );

        return isset( $row['auto_increment'] ) && $row['auto_increment'] !== null ? (int)$row['auto_increment'] : null;
    }

    /** @var bool */
    private $statisticsFresh = false;

    /**
     * MySQL 8 caches table statistics (AUTO_INCREMENT among them) for
     * information_schema_stats_expiry seconds; MariaDB has no such cache.
     */
    private function freshTableStatistics()
    {
        if ( $this->statisticsFresh )
        {
            return;
        }
        $this->statisticsFresh = true;
        $rows = $this->db->arrayQuery( 'SELECT VERSION() AS v' );
        $version = is_array( $rows ) && isset( $rows[0]['v'] ) ? (string)$rows[0]['v'] : '';
        if ( $version !== '' && stripos( $version, 'mariadb' ) === false && version_compare( $version, '8.0', '>=' ) )
        {
            $this->db->query( 'SET SESSION information_schema_stats_expiry = 0' );
        }
    }

    /**
     * The id the database would hand out next for a fixed-id table, or null
     * when it cannot tell (sqlite, oracle, mongo).
     *
     * @return int|null
     */
    public function nextKernelId( $table )
    {
        if ( !isset( self::TABLE_KEYS[$table] ) )
        {
            throw new InvalidArgumentException( "Table '{$table}' is not a known fixed-id table." );
        }
        if ( $this->db === null )
        {
            return null;
        }
        $type = $this->db->databaseName();
        if ( $type === 'mysql' )
        {
            return $this->currentAutoIncrement( $table );
        }
        if ( $type === 'postgresql' )
        {
            $rows = $this->db->arrayQuery( 'SELECT last_value, is_called FROM ' . self::sequenceName( $table ) );
            if ( !is_array( $rows ) || !isset( $rows[0]['last_value'] ) )
            {
                return null;
            }
            $called = $rows[0]['is_called'] ?? 't';
            return (int)$rows[0]['last_value'] + ( ( $called === true || $called === 't' || $called === '1' || $called === 1 ) ? 1 : 0 );
        }

        return null;
    }

    /**
     * The PostgreSQL sequence of a fixed-id table (serial naming).
     */
    public static function sequenceName( $table )
    {
        return $table . '_' . self::TABLE_KEYS[$table] . '_seq';
    }

    /**
     * Moves the sequences of the touched (or the given) tables past their
     * highest id; a sequence is never lowered. Returns per table what was
     * done, for the report.
     *
     * @param string[]|null $tables null = the tables touched since the last call
     * @return array table => array( 'max' => int, 'next' => int|null, 'action' => string )
     */
    public function correctSequences( $tables = null )
    {
        if ( $this->db === null )
        {
            throw new RuntimeException( 'No database handle to correct sequences on.' );
        }
        $tables = ( $tables === null ) ? $this->touchedTables() : array_values( (array)$tables );
        foreach ( $tables as $table )
        {
            if ( !isset( self::TABLE_KEYS[$table] ) )
            {
                throw new InvalidArgumentException( "Table '{$table}' is not a known fixed-id table." );
            }
        }

        $type   = $this->db->databaseName();
        $result = array();

        if ( $type === 'mysql' )
        {
            if ( method_exists( $this->db, 'transactionCounter' ) && $this->db->transactionCounter() > 0 )
            {
                throw new RuntimeException( 'Sequence correction on MySQL runs ALTER TABLE, which commits implicitly; '
                                            . 'it must not run inside an open transaction.' );
            }
            foreach ( $tables as $table )
            {
                $max     = $this->maxId( $table );
                $next    = $max + 1;
                $current = $this->currentAutoIncrement( $table );
                // Only ever raise it: a counter above max+1 (rows deleted at
                // the top of the table) must stay, or ids would be reused.
                if ( $current !== null && $current >= $next )
                {
                    $result[$table] = array( 'max' => $max, 'next' => $current, 'action' => 'kept' );
                    continue;
                }
                $this->db->query( 'ALTER TABLE ' . $table . ' AUTO_INCREMENT = ' . (int)$next );
                $result[$table] = array( 'max' => $max, 'next' => $next, 'action' => 'auto_increment' );
            }
        }
        elseif ( $type === 'postgresql' )
        {
            foreach ( $tables as $table )
            {
                $column   = self::TABLE_KEYS[$table];
                $sequence = self::sequenceName( $table );
                $rows = $this->db->arrayQuery( "SELECT setval( '{$sequence}', GREATEST( "
                                               . "( SELECT COALESCE( MAX( {$column} ), 0 ) FROM {$table} ), "
                                               . "( SELECT last_value FROM {$sequence} ), 1 ) ) AS next_value" );
                if ( !is_array( $rows ) || !isset( $rows[0]['next_value'] ) )
                {
                    throw new RuntimeException( "The sequence of {$table} could not be corrected." );
                }
                $result[$table] = array( 'max' => $this->maxId( $table ), 'next' => (int)$rows[0]['next_value'] + 1, 'action' => 'setval' );
            }
        }
        elseif ( $type === 'oracle' )
        {
            if ( !method_exists( $this->db, 'correctSequenceValues' ) )
            {
                throw new RuntimeException( "The {$type} driver has no correctSequenceValues()." );
            }
            if ( !$this->db->correctSequenceValues() )
            {
                throw new RuntimeException( "correctSequenceValues() failed on {$type}." );
            }
            foreach ( $tables as $table )
            {
                $result[$table] = array( 'max' => $this->maxId( $table ), 'next' => null, 'action' => 'driver' );
            }
        }
        elseif ( $type === 'sqlite' || $type === 'mongo' )
        {
            foreach ( $tables as $table )
            {
                $result[$table] = array( 'max' => null, 'next' => null, 'action' => 'none' );
            }
        }
        else
        {
            throw new RuntimeException( "Unknown database type '{$type}': cannot correct sequences." );
        }

        foreach ( $tables as $table )
        {
            unset( $this->touched[$table] );
        }
        return $result;
    }

    /**
     * Puts the map back to a toArray() state of this allocator (a unit of
     * work whose transaction was rolled back must not leave its ids behind).
     */
    public function restore( array $data )
    {
        if ( ( $data['mode'] ?? null ) !== $this->mode )
        {
            throw new InvalidArgumentException( 'The snapshot belongs to another mode.' );
        }
        $restored        = self::fromArray( $data, $this->db );
        $this->map       = $restored->map;
        $this->remoteMap = $restored->remoteMap;
        $this->touched   = $restored->touched + $this->touched;
    }

    public function toArray()
    {
        return array(
            'mode'    => $this->mode,
            'map'     => $this->map,
            'remote'  => $this->remoteMap,
            'touched' => array_keys( $this->touched ),
        );
    }

    /**
     * @return expMcpDatasetIdAllocator
     */
    public static function fromArray( array $data, $db = null )
    {
        $allocator = new self( isset( $data['mode'] ) ? $data['mode'] : '', $db );
        foreach ( isset( $data['map'] ) ? $data['map'] : array() as $kind => $pairs )
        {
            $allocator->assertKind( $kind );
            foreach ( $pairs as $old => $new )
            {
                $allocator->map[$kind][(int)$old] = (int)$new;
            }
        }
        foreach ( isset( $data['remote'] ) ? $data['remote'] : array() as $kind => $pairs )
        {
            $allocator->assertKind( $kind );
            foreach ( $pairs as $remote => $new )
            {
                $allocator->remoteMap[$kind][(string)$remote] = (int)$new;
            }
        }
        foreach ( isset( $data['touched'] ) ? $data['touched'] : array() as $table )
        {
            $allocator->touch( $table );
        }
        return $allocator;
    }

    private function maxId( $table )
    {
        $column = self::TABLE_KEYS[$table];
        $rows   = $this->db->arrayQuery( 'SELECT MAX(' . $column . ') AS max_id FROM ' . $table );
        return ( isset( $rows[0]['max_id'] ) && $rows[0]['max_id'] !== null ) ? (int)$rows[0]['max_id'] : 0;
    }

    private function assertKind( $kind )
    {
        if ( !in_array( $kind, self::KINDS, true ) )
        {
            throw new InvalidArgumentException( "Unknown id kind '{$kind}'." );
        }
    }
}
