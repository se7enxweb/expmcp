<?php
/**
 * The report of a dataset run: what was done, what was left readable, what
 * was cut and what was rejected.
 *
 * The report is meant to be read, shared and attached to a ticket, so it
 * must never be a second copy of the data. The API therefore has no
 * parameter for a value: attributes are named by class and identifier,
 * objects by id, findings by their location and a pre-masked fragment.
 * Free text (messages, reasons) comes from the callers' fixed wording; the
 * context of an entry accepts only integers, booleans and identifier-like
 * strings, and everything else is dropped and counted.
 *
 * Each list is capped (MAX_ENTRIES) so a run over a million objects cannot
 * grow the report without bound; the overflow is counted under "truncated".
 *
 * A cut relation is listed once per source and target (and reason, when
 * the target id is not known): the selector and the datatype handler both
 * see the same relation, and it must not count twice.
 *
 * A run in time slices keeps the report between slices as toArray() and
 * continues it with fromArray().
 */
class expMcpDatasetReport
{
    const MAX_ENTRIES = 1000;

    const LEAK_KINDS = array( 'email', 'iban', 'phone', 'ipv4', 'ipv6', 'denylist', 'other' );

    /** @var array */
    private $counts = array();

    /** @var array */
    private $warnings = array();

    /** @var array */
    private $clearText = array();

    /** @var array */
    private $cutRelations = array();

    /** @var array */
    private $rejected = array();

    /** @var array */
    private $leaks = array();

    /** @var array list name => int */
    private $truncated = array();

    /** @var int */
    private $droppedContext = 0;

    /** @var array<string, bool> keys of the cut relations listed (or counted as truncated) */
    private $cutKeys = array();

    /** @var array<int, bool> source objects with at least one cut relation */
    private $cutSources = array();

    /** @var array */
    private $meta = array();

    /**
     * Free-form header facts (rule file name and checksum, mode, entry
     * point, package sha256). Scalars only; strings are length-limited.
     */
    public function setMeta( $key, $value )
    {
        if ( preg_match( '/^[a-z0-9_]+$/', (string)$key ) && ( is_int( $value ) || is_bool( $value ) || is_string( $value ) ) )
        {
            $this->meta[$key] = is_string( $value ) ? substr( $value, 0, 200 ) : $value;
        }
    }

    public function count( $key, $amount = 1 )
    {
        $this->counts[$key] = ( $this->counts[$key] ?? 0 ) + (int)$amount;
    }

    public function counts()
    {
        ksort( $this->counts );

        return $this->counts;
    }

    public function warn( $code, $message, array $context = array() )
    {
        $this->push( 'warnings', array(
            'code'    => $this->token( $code ),
            'message' => substr( (string)$message, 0, 300 ),
            'context' => $this->cleanContext( $context ),
        ) );
    }

    /**
     * An attribute that was exported unchanged. Deduplicated per
     * class/attribute: the report says that it happened, not how often.
     */
    public function clearTextAttribute( $classIdentifier, $attributeIdentifier, $reason )
    {
        $key = $this->token( $classIdentifier ) . '/' . $this->token( $attributeIdentifier );
        if ( !isset( $this->clearText[$key] ) )
        {
            if ( count( $this->clearText ) >= self::MAX_ENTRIES )
            {
                $this->truncated['clear_text_attributes'] = ( $this->truncated['clear_text_attributes'] ?? 0 ) + 1;

                return;
            }
            $this->clearText[$key] = array( 'attribute' => $key, 'reason' => substr( (string)$reason, 0, 100 ), 'objects' => 0 );
        }
        $this->clearText[$key]['objects']++;
    }

    /**
     * Continues a report saved with toArray() (the state between slices),
     * including the truncation counters and the dropped context count.
     *
     * @param array $state
     * @return expMcpDatasetReport
     */
    public static function fromArray( array $state )
    {
        $report = new self();
        foreach ( (array)( $state['meta'] ?? array() ) as $key => $value )
        {
            $report->setMeta( (string)$key, $value );
        }
        foreach ( (array)( $state['counts'] ?? array() ) as $key => $n )
        {
            $report->counts[(string)$key] = (int)$n;
        }
        foreach ( array( 'warnings' => 'warnings', 'cut_relations' => 'cutRelations', 'rejected_values' => 'rejected', 'leak_findings' => 'leaks' ) as $name => $list )
        {
            $report->$list = array_values( array_filter( (array)( $state[$name] ?? array() ), 'is_array' ) );
        }
        foreach ( (array)( $state['clear_text_attributes'] ?? array() ) as $entry )
        {
            if ( is_array( $entry ) && isset( $entry['attribute'] ) )
            {
                $report->clearText[(string)$entry['attribute']] = array(
                    'attribute' => (string)$entry['attribute'], 'reason' => (string)( $entry['reason'] ?? '' ), 'objects' => (int)( $entry['objects'] ?? 0 ),
                );
            }
        }
        foreach ( $report->cutRelations as $entry )
        {
            $report->cutKeys[self::cutKey( (int)( $entry['from'] ?? 0 ), (int)( $entry['to'] ?? 0 ), (string)( $entry['reason'] ?? '' ) )] = true;
        }
        foreach ( (array)( $state['cut_keys'] ?? array() ) as $key )
        {
            $report->cutKeys[(string)$key] = true;
        }
        foreach ( array_keys( $report->cutKeys ) as $key )
        {
            $report->cutSources[(int)strtok( (string)$key, '>' )] = true;
        }
        foreach ( (array)( $state['truncated'] ?? array() ) as $list => $n )
        {
            $report->truncated[(string)$list] = (int)$n;
        }
        $report->droppedContext = (int)( $state['dropped_context'] ?? 0 );

        return $report;
    }

    /**
     * A relation that was not exported: the target is outside the dataset or
     * missing. Listed once per source and target. A cut with an unknown
     * target (0: a handler that saw only a remote id) is listed only when the
     * source has no cut yet, since the selector has already listed the
     * relations of the source with their targets.
     */
    public function cutRelation( $fromObjectId, $toObjectId, $reason )
    {
        $key = self::cutKey( (int)$fromObjectId, (int)$toObjectId, (string)$reason );
        if ( isset( $this->cutKeys[$key] ) || ( (int)$toObjectId === 0 && isset( $this->cutSources[(int)$fromObjectId] ) ) )
        {
            return;
        }
        $this->cutKeys[$key] = true;
        $this->cutSources[(int)$fromObjectId] = true;
        $this->push( 'cutRelations', array(
            'from' => (int)$fromObjectId, 'to' => (int)$toObjectId, 'reason' => substr( (string)$reason, 0, 100 ),
        ) );
    }

    /** A value an import or a write refused. The value itself is not recorded. */
    public function rejectedValue( $objectId, $classIdentifier, $attributeIdentifier, $reason )
    {
        $this->push( 'rejected', array(
            'object'    => (int)$objectId,
            'attribute' => $this->token( $classIdentifier ) . '/' . $this->token( $attributeIdentifier ),
            'reason'    => substr( (string)$reason, 0, 200 ),
        ) );
    }

    /**
     * A leak scan hit.
     *
     * @param string $location e.g. objects/123.json#attributes.body
     * @param string $kind     one of LEAK_KINDS
     * @param string $masked   the fragment already masked by the scanner (ma***@d***.de)
     */
    public function leakFinding( $location, $kind, $masked )
    {
        $this->push( 'leaks', array(
            'location' => substr( preg_replace( '/[^A-Za-z0-9_.\/#\[\]-]/', '?', (string)$location ), 0, 160 ),
            'kind'     => in_array( $kind, self::LEAK_KINDS, true ) ? $kind : 'other',
            'masked'   => substr( (string)$masked, 0, 60 ),
        ) );
    }

    public function hasLeakFindings()
    {
        return $this->leaks !== array() || isset( $this->truncated['leaks'] );
    }

    /** Sizes only, for tool answers: the lists stay in the report files. */
    public function summary()
    {
        return array(
            'counts'                => $this->counts(),
            'warnings'              => count( $this->warnings ),
            'clear_text_attributes' => count( $this->clearText ),
            'cut_relations'         => count( $this->cutRelations ),
            'rejected_values'       => count( $this->rejected ),
            'leak_findings'         => count( $this->leaks ) + (int)( $this->truncated['leaks'] ?? 0 ),
        );
    }

    public function toArray()
    {
        return array(
            'meta'                  => $this->meta,
            'counts'                => $this->counts(),
            'warnings'              => $this->warnings,
            'clear_text_attributes' => array_values( $this->clearText ),
            'cut_relations'         => $this->cutRelations,
            'rejected_values'       => $this->rejected,
            'leak_findings'         => $this->leaks,
            'truncated'             => $this->truncated,
            'dropped_context'       => $this->droppedContext,
        );
    }

    /**
     * The state between slices: toArray() plus what fromArray() needs to
     * keep deduplicating cut relations beyond the listed ones.
     *
     * @return array
     */
    public function state()
    {
        return $this->toArray() + array( 'cut_keys' => array_keys( $this->cutKeys ) );
    }

    private static function cutKey( $from, $to, $reason )
    {
        return $to > 0 ? $from . '>' . $to : $from . '>0>' . $reason;
    }

    public function toMarkdown()
    {
        $out = "# Dataset report\n\n";
        foreach ( $this->meta as $key => $value )
        {
            $out .= '- ' . $key . ': ' . ( is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : $this->md( $value ) ) . "\n";
        }
        $out .= "\n## Counts\n\n";
        foreach ( $this->counts() as $key => $n )
        {
            $out .= "- {$key}: {$n}\n";
        }
        if ( $this->counts === array() )
        {
            $out .= "- none\n";
        }

        $out .= $this->mdList( 'Leak findings', $this->leaks, function ( $e ) {
            return "{$e['kind']} at {$e['location']}: {$e['masked']}";
        } );
        $out .= $this->mdList( 'Attributes exported in clear text', array_values( $this->clearText ), function ( $e ) {
            return "{$e['attribute']} ({$e['reason']}, {$e['objects']} objects)";
        } );
        $out .= $this->mdList( 'Rejected values', $this->rejected, function ( $e ) {
            return "object {$e['object']}, {$e['attribute']}: {$e['reason']}";
        } );
        $out .= $this->mdList( 'Cut relations', $this->cutRelations, function ( $e ) {
            return "{$e['from']} -> {$e['to']}: {$e['reason']}";
        } );
        $out .= $this->mdList( 'Warnings', $this->warnings, function ( $e ) {
            $ctx = array();
            foreach ( $e['context'] as $k => $v )
            {
                $ctx[] = $k . '=' . ( is_bool( $v ) ? ( $v ? 'true' : 'false' ) : $v );
            }

            return "[{$e['code']}] {$this->md( $e['message'] )}" . ( $ctx ? ' (' . implode( ', ', $ctx ) . ')' : '' );
        } );
        if ( $this->truncated !== array() )
        {
            $out .= "\n## Truncated\n\n";
            foreach ( $this->truncated as $list => $n )
            {
                $out .= "- {$list}: {$n} more entries not listed\n";
            }
        }

        return $out;
    }

    /**
     * Writes report.json and report.md into $dir.
     *
     * @return string[] the two paths
     * @throws RuntimeException
     */
    public function write( $dir )
    {
        if ( !is_dir( $dir ) && !@mkdir( $dir, 0750, true ) && !is_dir( $dir ) )
        {
            throw new RuntimeException( "Cannot create the report directory '{$dir}'." );
        }
        $json = json_encode( $this->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
        $paths = array( 'json' => rtrim( $dir, '/' ) . '/report.json', 'md' => rtrim( $dir, '/' ) . '/report.md' );
        if ( file_put_contents( $paths['json'], $json . "\n", LOCK_EX ) === false
            || file_put_contents( $paths['md'], $this->toMarkdown(), LOCK_EX ) === false )
        {
            throw new RuntimeException( "Cannot write the report into '{$dir}'." );
        }
        @chmod( $paths['json'], 0640 );
        @chmod( $paths['md'], 0640 );

        return array_values( $paths );
    }

    private function push( $list, array $entry )
    {
        if ( count( $this->$list ) >= self::MAX_ENTRIES )
        {
            $name = array( 'warnings' => 'warnings', 'cutRelations' => 'cut_relations', 'rejected' => 'rejected_values', 'leaks' => 'leaks' )[$list];
            $this->truncated[$name] = ( $this->truncated[$name] ?? 0 ) + 1;

            return;
        }
        $this->{$list}[] = $entry;
    }

    private function token( $value )
    {
        return substr( preg_replace( '/[^A-Za-z0-9_*-]/', '_', (string)$value ), 0, 80 );
    }

    private function cleanContext( array $context )
    {
        $out = array();
        foreach ( $context as $key => $value )
        {
            if ( is_int( $value ) || is_bool( $value ) )
            {
                $out[$this->token( $key )] = $value;
            }
            elseif ( is_string( $value ) && preg_match( '/^[A-Za-z0-9_.\/:#@*-]{1,80}$/', $value ) )
            {
                $out[$this->token( $key )] = $value;
            }
            else
            {
                $this->droppedContext++;
            }
        }

        return $out;
    }

    private function md( $text )
    {
        return str_replace( array( "\n", "\r" ), ' ', (string)$text );
    }

    private function mdList( $title, array $entries, callable $line )
    {
        $out = "\n## {$title}\n\n";
        if ( $entries === array() )
        {
            return $out . "- none\n";
        }
        foreach ( $entries as $entry )
        {
            $out .= '- ' . $this->md( $line( $entry ) ) . "\n";
        }

        return $out;
    }
}
