<?php
/**
 * exp_index_check and exp_index_write — whether the database and the Solr
 * core of this siteaccess agree, and the repairs.
 *
 * ezfind writes one parent document per object and translation
 * (content_type_s=ezcontentobject, id = $solr->guid( $object, $language ))
 * and, through the index plugins, child documents that carry the parent's
 * guid in meta_guid_ms (ezcontentobject_chunk, pdf_page, external_chunk).
 * A parent is expected for every published object with a main node whose
 * class is not in ezfind.ini [IndexExclude] ClassIdentifierList, in every
 * translation of its current version -- hidden and invisible nodes
 * included, as eZSolr::addObject() indexes them with meta_is_invisible_b.
 *
 * The check reads; the write tool reindexes through eZSearch::addObject()
 * and removes only documents of this installation (meta_installation_id_ms)
 * whose object is gone, unpublished, without a location, excluded from
 * indexing or no longer translated -- each candidate is checked again right
 * before it is deleted. Documents of user-account classes are left out of
 * both tools: the core holds them, this tool neither lists nor touches them.
 *
 * Everything that touches the database or Solr is in the protected methods
 * at the end ("kernel access"), so the rules run in the unit tests against a
 * subclass without a kernel.
 */
class expMcpIndexTool extends expMcpToolBase
{
    const CHECK_ACTIONS = array( 'object', 'drift' );
    const WRITE_ACTIONS = array( 'reindex', 'remove_orphans', 'remove_document' );

    /** content_type_s of a parent document. */
    const PARENT_TYPE = 'ezcontentobject';

    /** The child document types the index plugins write (content_type_s). */
    const CHILD_TYPES = array( 'ezcontentobject_chunk', 'pdf_page', 'external_chunk' );

    /** Objects per drift batch when no limit is given. */
    const DEFAULT_BATCH = 100;

    /** Default of [ToolSettings] IndexSolrMaxRows: Solr rows read per batch and kind. */
    const DEFAULT_SOLR_ROWS = 5000;

    /** Default of [ToolSettings] IndexReindexMax: objects reindexed in one call. */
    const DEFAULT_REINDEX_MAX = 50;

    /** Entries listed per finding (the counts are always complete). */
    const SAMPLE = 20;

    /** Candidates listed by a dry run of remove_orphans. */
    const DRY_RUN_LIST = 200;

    const NOT_LOOKED_AT = 'Only the Solr core of this siteaccess was read, and in it only documents of this installation '
                        . '(meta_installation_id_ms); other siteaccesses and their cores were not looked at. Documents of '
                        . 'user-account classes are left out.';

    // ── descriptions and schemas ─────────────────────────────────────────────

    public static function checkDescription()
    {
        return 'Compares the database with the Solr core of this siteaccess (read-only). "object" (node_id, object_id or '
             . 'remote_id): per translation whether the parent document is in the core, its document id against '
             . '$solr->guid(), indexed modification time and version against the object (stale?), the child documents '
             . '(pdf_page, ezcontentobject_chunk, external_chunk) and pending delayed indexing; an object_id that no '
             . 'longer exists lists the documents left of it. "drift" (optional parent_node_id and class_identifier, '
             . 'paged by limit/offset over the object ids): counts and samples of missing documents (published, should be '
             . 'indexed, not in the core), stale ones (indexed before the last change, or under an old location), orphans '
             . '(documents of this installation whose object is gone, unpublished, without a location, excluded from '
             . 'indexing or no longer translated) and orphan child documents whose parent document is gone, per class. '
             . 'Follows what ezfind indexes: [IndexExclude] ClassIdentifierList, every translation of the current '
             . 'version, hidden nodes included. Every answer names the siteaccess and the core; user-account documents '
             . 'are left out. Repairs: exp_index_write.';
    }

    public static function checkInputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'           => array( 'type' => 'string', 'enum' => self::CHECK_ACTIONS,
                                             'description' => 'object: one object in detail. drift: a batch of a subtree or class.' ),
                'node_id'          => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'object: the object of this node.' ),
                'object_id'        => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'object: the object (may no longer exist).' ),
                'remote_id'        => array( 'type' => 'string', 'description' => 'object: the object with this remote id.' ),
                'parent_node_id'   => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'drift: only this subtree (main locations).' ),
                'class_identifier' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ),
                                             'description' => 'drift: only these classes.' ),
                'limit'            => array( 'type' => 'integer', 'default' => self::DEFAULT_BATCH,
                                             'description' => 'drift: objects per batch (default 100).' ),
                'offset'           => array( 'type' => 'integer', 'description' => 'drift: objects to skip, in object id order; the answer gives next_offset.' ),
            ),
            'required'             => array( 'action' ),
            'additionalProperties' => false,
        );
    }

    public static function writeDescription()
    {
        return 'Repairs the Solr index of this siteaccess. WRITES TO THE INDEX. "reindex": object_ids, or node_id '
             . '(with subtree: true the whole subtree, which needs confirm_count = the number of objects a first call '
             . 'reports); through eZSearch::addObject(), at most [ToolSettings] IndexReindexMax objects per call. '
             . '"remove_orphans": the orphans exp_index_check drift finds in the same batch (parent_node_id, '
             . 'class_identifier, limit, offset) -- without confirm_count a dry run that lists them, with confirm_count '
             . 'equal to its count each one is checked again and deleted with its child documents. "remove_document": one '
             . 'document by its Solr id, "confirm": true; refused when its object is published and indexed in that '
             . 'language (use reindex). Only documents of this installation, never of user-account classes. Needs the '
             . 'write gate and the policy mcp/index of the write account.';
    }

    public static function writeInputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'           => array( 'type' => 'string', 'enum' => self::WRITE_ACTIONS, 'description' => 'Operation to perform.' ),
                'object_ids'       => array( 'type' => 'array', 'items' => array( 'type' => 'integer', 'minimum' => 1 ),
                                             'description' => 'reindex: these objects.' ),
                'node_id'          => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'reindex: the object of this node, or its subtree.' ),
                'subtree'          => array( 'type' => 'boolean', 'description' => 'reindex: every published object below node_id (main locations).' ),
                'parent_node_id'   => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'remove_orphans: the batch as exp_index_check drift.' ),
                'class_identifier' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ),
                                             'description' => 'remove_orphans: the batch as exp_index_check drift.' ),
                'limit'            => array( 'type' => 'integer', 'default' => self::DEFAULT_BATCH,
                                             'description' => 'remove_orphans: objects per batch (default 100).' ),
                'offset'           => array( 'type' => 'integer', 'description' => 'remove_orphans: the batch as exp_index_check drift.' ),
                'document_id'      => array( 'type' => 'string', 'description' => 'remove_document: the Solr id of the document.' ),
                'confirm_count'    => array( 'type' => 'integer', 'minimum' => 0,
                                             'description' => 'remove_orphans: the count of the dry run. reindex with subtree: the number of objects.' ),
                'confirm'          => array( 'type' => 'boolean', 'description' => 'remove_document: must be true.' ),
            ),
            'required'             => array( 'action' ),
            'additionalProperties' => false,
        );
    }

    // ── entry points ─────────────────────────────────────────────────────────

    public function runCheck( $action, $node_id = null, $object_id = null, $remote_id = null, $parent_node_id = null,
                              $class_identifier = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $node_id, $object_id, $remote_id, $parent_node_id, $class_identifier, $limit, $offset ) {
            // It reads the index unfiltered by the current user's rights.
            if ( $this->runAsCurrentUser )
            {
                return array( 'error' => 'exp_index_check is not available through the in-process bridge.' );
            }
            if ( !in_array( $action, self::CHECK_ACTIONS, true ) )
            {
                return array( 'error' => "Unknown action '{$action}'.", 'available' => self::CHECK_ACTIONS );
            }
            try
            {
                $context = $this->context();
                if ( $action === 'object' )
                {
                    return $this->checkObject( $context, $node_id, $object_id, $remote_id );
                }

                $drift = $this->detect( $context, $parent_node_id, $class_identifier, $limit, $offset );

                return $this->driftAnswer( $context, $drift );
            }
            catch ( RuntimeException $e )
            {
                return array( 'action' => (string)$action, 'siteaccess' => $this->siteAccess, 'error' => $e->getMessage() );
            }
        } );
    }

    public function runWrite( $action, $object_ids = null, $node_id = null, $subtree = null, $parent_node_id = null,
                              $class_identifier = null, $limit = null, $offset = null, $document_id = null,
                              $confirm_count = null, $confirm = null )
    {
        return $this->guard( function () use ( $action, $object_ids, $node_id, $subtree, $parent_node_id, $class_identifier,
                                               $limit, $offset, $document_id, $confirm_count, $confirm ) {
            try
            {
                $this->assertWritable( (string)$action );
                if ( !in_array( $action, self::WRITE_ACTIONS, true ) )
                {
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => self::WRITE_ACTIONS );
                }
                $this->writeGuard->assertPolicy( 'mcp', 'index' );
                $context = $this->context();

                switch ( $action )
                {
                    case 'reindex':
                        return $this->reindex( $context, $object_ids, $node_id, $subtree, $confirm_count );
                    case 'remove_orphans':
                        return $this->removeOrphans( $context, $parent_node_id, $class_identifier, $limit, $offset, $confirm_count );
                    case 'remove_document':
                        return $this->removeDocument( $context, $document_id, $confirm );
                }
            }
            catch ( RuntimeException $e )
            {
                return array( 'action' => (string)$action, 'siteaccess' => $this->siteAccess, 'performed' => false, 'error' => $e->getMessage() );
            }

            return array( 'error' => 'Unreachable.' );
        } );
    }

    // ── context ──────────────────────────────────────────────────────────────

    /**
     * What every answer is about: the siteaccess, the core, the
     * installation id, and the rules of ezfind that decide what is expected.
     *
     * @throws RuntimeException without ezfind, or before this installation indexed anything
     */
    private function context()
    {
        if ( !$this->solrAvailable() )
        {
            throw new RuntimeException( 'The extension ezfind (eZSolr) is not active for this siteaccess; there is no index to compare.' );
        }
        $endpoint = $this->solrEndpoint();
        $id       = $this->installationId();
        if ( $id === null || $id === '' )
        {
            throw new RuntimeException( 'This installation has no ezfind installation id yet (ezsite_data ezfind_site_id): it has never '
                                        . 'indexed anything, so no document in the core can be its own. Nothing was compared.' );
        }

        $context = array(
            'installation_id' => (string)$id,
            'uri'             => (string)$endpoint['uri'],
            'core'            => self::coreName( (string)$endpoint['uri'] ),
            'multicore'       => !empty( $endpoint['multicore'] ),
            'excluded'        => array_values( array_unique( array_map( 'strval', $this->excludedClasses() ) ) ),
            'user_classes'    => array_values( array_unique( array_map( 'strval', $this->userClasses() ) ) ),
        );

        return $context;
    }

    private function envelope( array $context )
    {
        $envelope = array(
            'siteaccess'      => $this->siteAccess,
            'solr'            => array( 'core' => $context['core'], 'server_uri' => $context['uri'] ),
            'installation_id' => $context['installation_id'],
            'not_looked_at'   => self::NOT_LOOKED_AT,
        );
        if ( $context['multicore'] )
        {
            $envelope['warning'] = 'ezfind.ini [LanguageSearch] MultiCore is enabled; only the core of [SolrBase] SearchServerURI '
                                 . 'was read, not the language shards.';
        }

        return $envelope;
    }

    /**
     * The considered rules, said in the answer.
     */
    private static function considered( array $context )
    {
        return array(
            'expected'           => 'published objects with a main node, one parent document per translation of the current version',
            'index_exclude'      => $context['excluded'],
            'user_classes_left_out' => $context['user_classes'],
            'hidden_nodes'       => 'indexed by ezfind (meta_is_invisible_b), so expected in the core',
            'stale'              => 'meta_modified_dt older than the object, meta_current_version_si not the current version, or a '
                                  . 'document outside the scope it was indexed for (moved since)',
            'child_types'        => self::CHILD_TYPES,
        );
    }

    // ── object ───────────────────────────────────────────────────────────────

    private function checkObject( array $context, $nodeId, $objectId, $remoteId )
    {
        $id  = $this->resolveObjectId( $nodeId, $objectId, $remoteId );
        $row = $this->objectRows( array( $id ) )[$id] ?? null;
        if ( $row !== null && in_array( (string)$row['class_identifier'], $context['user_classes'], true ) )
        {
            throw new RuntimeException( "Object {$id} is a user account (class '{$row['class_identifier']}'); this tool does not "
                                        . 'inspect the index documents of user accounts.' );
        }

        $docs = $this->solrDocs( array(
            self::parentFilter(),
            self::installationFilter( $context ),
            'meta_id_si:' . $id,
            self::userExclusion( $context ),
        ), array( 'id', 'meta_id_si', 'meta_language_code_ms', 'meta_modified_dt', 'meta_current_version_si', 'meta_class_identifier_ms',
                  'meta_main_node_id_si', 'timestamp' ), 100 );

        $byLanguage = array();
        foreach ( $docs['docs'] as $doc )
        {
            $byLanguage[self::first( $doc, 'meta_language_code_ms' )] = $doc;
        }

        $expected   = array();
        $whyNot     = null;
        if ( $row === null )
        {
            $whyNot = 'object_missing';
        }
        else
        {
            $whyNot   = self::notIndexedReason( $row, $context['excluded'] );
            $expected = $whyNot === null ? array_values( array_map( 'strval', $row['languages'] ) ) : array();
        }

        $languages    = array_values( array_unique( array_merge( $expected, array_keys( $byLanguage ) ) ) );
        $translations = array();
        $presentIds   = array();
        foreach ( $languages as $language )
        {
            $doc   = $byLanguage[$language] ?? null;
            $entry = array(
                'language' => $language,
                'expected' => in_array( $language, $expected, true ),
                'indexed'  => $doc !== null,
            );
            if ( $doc !== null )
            {
                $docId         = (string)( $doc['id'] ?? '' );
                $presentIds[]  = $docId;
                $entry['document_id']      = $docId;
                $entry['guid_matches']     = $docId === $this->guidFor( $id, $language );
                $entry['indexed_modified'] = self::first( $doc, 'meta_modified_dt' );
                $entry['indexed_at']       = self::first( $doc, 'timestamp' );
                $entry['indexed_version']  = self::intOrNull( self::first( $doc, 'meta_current_version_si' ) );
                $entry['children']         = $this->childCounts( $context, $docId );
                if ( $entry['expected'] )
                {
                    $stale = self::staleReason( $doc, $row, null );
                    $entry['stale'] = $stale !== null;
                    if ( $stale !== null )
                    {
                        $entry['stale_reason'] = $stale;
                    }
                }
                else
                {
                    $entry['orphan_reason'] = self::orphanReason( $row, $language, $context['excluded'] );
                }
            }
            $translations[] = $entry;
        }

        // Children of this object whose parent document is not in the core.
        $groups = $this->solrFacet( array(
            self::childFilter(),
            self::installationFilter( $context ),
            'meta_id_si:' . $id,
            self::userExclusion( $context ),
        ), 'meta_guid_ms', 1000 );
        $orphanChildren = 0;
        foreach ( $groups['counts'] as $guid => $count )
        {
            if ( !in_array( (string)$guid, $presentIds, true ) )
            {
                $orphanChildren += (int)$count;
            }
        }

        $pending = $row !== null && in_array( $id, $this->pendingIndexIds( array( $id ) ), true );

        $summary = array();
        foreach ( $translations as $entry )
        {
            if ( $entry['expected'] && !$entry['indexed'] )
            {
                $summary[] = "{$entry['language']} missing";
            }
            elseif ( !empty( $entry['stale'] ) )
            {
                $summary[] = "{$entry['language']} stale";
            }
            elseif ( !$entry['expected'] && $entry['indexed'] )
            {
                $summary[] = "{$entry['language']} orphan";
            }
        }
        if ( $orphanChildren > 0 )
        {
            $summary[] = "{$orphanChildren} orphan child document(s)";
        }

        return array(
            'action'            => 'object',
            'object_id'         => $id,
            'exists'            => $row !== null,
            'status'            => $row !== null ? self::statusName( (int)$row['status'] ) : null,
            'class_identifier'  => $row['class_identifier'] ?? null,
            'main_node_id'      => isset( $row['main_node_id'] ) ? (int)$row['main_node_id'] : null,
            'modified'          => isset( $row['modified'] ) ? gmdate( 'Y-m-d\TH:i:s\Z', (int)$row['modified'] ) : null,
            'current_version'   => isset( $row['current_version'] ) ? (int)$row['current_version'] : null,
            'should_be_indexed' => $whyNot === null,
            'not_indexed_because' => $whyNot,
            'pending_index'     => $pending,
            'translations'      => $translations,
            'orphan_child_documents' => $orphanChildren,
            'in_sync'           => $summary === array(),
            'summary'           => $summary === array() ? 'Database and index agree for this object.' : implode( '; ', $summary ) . '.',
            'considered'        => self::considered( $context ),
        ) + $this->envelope( $context );
    }

    /**
     * Child documents of one parent document, by type.
     */
    private function childCounts( array $context, $parentId )
    {
        if ( !self::isGuid( $parentId ) )
        {
            return array( 'total' => null, 'note' => 'The document id is not a guid; children are not counted.' );
        }
        $base   = array( self::installationFilter( $context ), 'meta_guid_ms:"' . $parentId . '"' );
        $counts = array( 'total' => $this->solrCount( array_merge( $base, array( self::childFilter() ) ) ) );
        foreach ( self::CHILD_TYPES as $type )
        {
            $counts[$type] = $this->solrCount( array_merge( $base, array( 'content_type_s:' . $type ) ) );
        }

        return $counts;
    }

    // ── drift ────────────────────────────────────────────────────────────────

    /**
     * One batch compared in both directions. The batch is a slice of the
     * objects in scope by id; the Solr side reads the same id range, from
     * just above the last id of the previous batch up to the last id of this
     * one (no upper bound for the last batch), so consecutive batches leave
     * no document out.
     *
     * @return array counts and full lists (missing, stale, orphans, orphan_children, by_class)
     */
    private function detect( array $context, $parentNodeId, $classIdentifiers, $limit, $offset )
    {
        // No limit, 0 or less: the documented default (100, never above
        // MaxLimit). A positive limit is clamped to MaxLimit and reported.
        $limit  = ( $limit === null || (int)$limit <= 0 )
            ? min( self::DEFAULT_BATCH, max( 1, (int)$this->setting( 'ToolSettings', 'MaxLimit', 200 ) ) )
            : $this->clampLimit( $limit );
        $offset = max( 0, (int)$offset );

        $path = null;
        if ( $parentNodeId !== null )
        {
            $path = $this->nodePathString( (int)$parentNodeId );
            if ( $path === null )
            {
                throw new RuntimeException( "Node {$parentNodeId} does not exist." );
            }
        }
        $classes = null;
        if ( is_array( $classIdentifiers ) && $classIdentifiers !== array() )
        {
            $classes = array();
            foreach ( $classIdentifiers as $identifier )
            {
                if ( !preg_match( '/^[A-Za-z0-9_]+$/', (string)$identifier ) )
                {
                    throw new RuntimeException( "Class identifier '{$identifier}' is invalid." );
                }
                $classes[] = (string)$identifier;
            }
        }
        $skip = array_values( array_unique( array_merge( $context['excluded'], $context['user_classes'] ) ) );

        $total = $this->scopeTotal( $path, $classes, $skip );
        $from  = $offset > 0 ? $offset - 1 : 0;
        $rows  = $this->scopeObjects( $path, $classes, $skip, $from, $limit + ( $offset > 0 ? 2 : 1 ) );
        $after = 0;
        if ( $offset > 0 )
        {
            if ( $rows === array() )
            {
                // Past the end: the last batch had no upper bound and covered the rest.
                return $this->emptyBatch( $offset, $limit, $total, $parentNodeId, $path, $classes );
            }
            $after = (int)array_shift( $rows )['id'];
        }
        $hasMore = count( $rows ) > $limit;
        $batch   = array_slice( $rows, 0, $limit );
        $upTo    = $hasMore ? (int)$batch[count( $batch ) - 1]['id'] : null;

        $scopeFilters = self::scopeFilters( $context, $after, $upTo, $path, $classes, false );
        $maxRows      = $this->solrMaxRows();

        // Database side: what should be there.
        $expected = array();
        $byClass  = array();
        $batchIds = array();
        foreach ( $batch as $row )
        {
            $objectId   = (int)$row['id'];
            $batchIds[] = $objectId;
            $class      = (string)$row['class_identifier'];
            self::bump( $byClass, $class, 'objects' );
            foreach ( (array)$row['languages'] as $language )
            {
                $expected[$objectId . '|' . $language] = $row;
                self::bump( $byClass, $class, 'translations' );
            }
        }

        // Solr side: what is there.
        $parents = $this->solrDocs( array_merge( array( self::parentFilter() ), self::scopeFilters( $context, $after, $upTo, $path, $classes, true ) ),
            array( 'id', 'meta_id_si', 'meta_language_code_ms', 'meta_modified_dt', 'meta_current_version_si', 'meta_class_identifier_ms' ),
            $maxRows );

        $missing = array();
        $stale   = array();
        $orphans = array();
        $seen    = array();
        $unknown = array();
        foreach ( $parents['docs'] as $doc )
        {
            $objectId = (int)self::first( $doc, 'meta_id_si' );
            $key      = $objectId . '|' . self::first( $doc, 'meta_language_code_ms' );
            if ( isset( $expected[$key] ) )
            {
                $seen[$key] = true;
                $reason     = self::staleReason( $doc, $expected[$key], null );
                if ( $reason !== null )
                {
                    $stale[] = self::staleRow( $doc, $expected[$key], $reason );
                    self::bump( $byClass, (string)$expected[$key]['class_identifier'], 'stale' );
                }
                continue;
            }
            $unknown[] = $doc;
        }

        // Documents not matched by the batch: orphans, or live objects
        // indexed under a scope they have left since.
        $rowsOfUnknown = $unknown === array() ? array() : $this->objectRows( array_values( array_unique( array_map( static function ( $doc ) {
            return (int)self::first( $doc, 'meta_id_si' );
        }, $unknown ) ) ) );
        $leftOut = 0;
        foreach ( $unknown as $doc )
        {
            $objectId = (int)self::first( $doc, 'meta_id_si' );
            $row      = $rowsOfUnknown[$objectId] ?? null;
            if ( $row !== null && in_array( (string)$row['class_identifier'], $context['user_classes'], true ) )
            {
                $leftOut++;
                continue;
            }
            $reason = self::orphanReason( $row, self::first( $doc, 'meta_language_code_ms' ), $context['excluded'] );
            $class  = self::first( $doc, 'meta_class_identifier_ms' );
            if ( $reason === null )
            {
                $stale[] = self::staleRow( $doc, $row, 'scope_changed' );
                self::bump( $byClass, (string)$row['class_identifier'], 'stale' );
                continue;
            }
            $orphans[] = array(
                'document_id'      => (string)( $doc['id'] ?? '' ),
                'object_id'        => $objectId,
                'language'         => self::first( $doc, 'meta_language_code_ms' ),
                'class_identifier' => $class,
                'reason'           => $reason,
            );
            self::bump( $byClass, $class, 'orphans' );
        }

        $missingIds = array();
        foreach ( $expected as $key => $row )
        {
            if ( !isset( $seen[$key] ) )
            {
                list( $objectId, $language ) = explode( '|', $key, 2 );
                $missing[]    = array(
                    'object_id'        => (int)$objectId,
                    'language'         => $language,
                    'class_identifier' => (string)$row['class_identifier'],
                    'main_node_id'     => isset( $row['main_node_id'] ) ? (int)$row['main_node_id'] : null,
                );
                $missingIds[] = (int)$objectId;
                self::bump( $byClass, (string)$row['class_identifier'], 'missing' );
            }
        }
        $pending = $missingIds === array() ? array() : array_flip( $this->pendingIndexIds( array_values( array_unique( $missingIds ) ) ) );
        foreach ( $missing as $i => $entry )
        {
            $missing[$i]['pending_index'] = isset( $pending[$entry['object_id']] );
        }

        // Child documents whose parent document is gone.
        $groups       = $this->solrFacet( array_merge( array( self::childFilter() ), $scopeFilters ), 'meta_guid_ms', $maxRows );
        $parentIds    = array();
        foreach ( $parents['docs'] as $doc )
        {
            $parentIds[(string)( $doc['id'] ?? '' )] = true;
        }
        $candidates = array();
        foreach ( $groups['counts'] as $guid => $count )
        {
            if ( !isset( $parentIds[(string)$guid] ) )
            {
                $candidates[(string)$guid] = (int)$count;
            }
        }
        // A parent outside the scope fields (moved since) still counts as there.
        foreach ( $this->existingParentIds( $context, array_keys( $candidates ) ) as $guid )
        {
            unset( $candidates[$guid] );
        }
        $orphanChildren = $this->describeChildGroups( $context, $candidates );
        foreach ( $orphanChildren as $group )
        {
            self::bump( $byClass, (string)$group['class_identifier'], 'orphan_child_documents', (int)$group['children'] );
        }

        ksort( $byClass );

        return array(
            'scope'   => array(
                'parent_node_id'   => $parentNodeId !== null ? (int)$parentNodeId : null,
                'path_string'      => $path,
                'class_identifier' => $classes,
            ),
            'batch'   => array(
                'offset'          => $offset,
                'limit'           => $limit,
                'objects'         => count( $batch ),
                'total_in_scope'  => $total,
                'has_more'        => $hasMore,
                'next_offset'     => $hasMore ? $offset + $limit : null,
                'object_id_range' => array( 'after' => $after, 'up_to' => $upTo ),
            ),
            'counts'  => array(
                'expected_documents'     => count( $expected ),
                'indexed_documents'      => count( $seen ),
                'missing'                => count( $missing ),
                'missing_pending_index'  => count( array_filter( $missing, static function ( $m ) { return $m['pending_index']; } ) ),
                'stale'                  => count( $stale ),
                'orphan_documents'       => count( $orphans ),
                'orphan_child_groups'    => count( $orphanChildren ),
                'orphan_child_documents' => array_sum( array_column( $orphanChildren, 'children' ) ),
                'user_account_documents_left_out' => $leftOut,
            ),
            'truncated'       => $parents['truncated'] || $groups['truncated'],
            'missing'         => $missing,
            'stale'           => $stale,
            'orphans'         => $orphans,
            'orphan_children' => $orphanChildren,
            'by_class'        => $byClass,
        );
    }

    private function emptyBatch( $offset, $limit, $total, $parentNodeId, $path, $classes )
    {
        return array(
            'scope'   => array( 'parent_node_id' => $parentNodeId !== null ? (int)$parentNodeId : null, 'path_string' => $path,
                                'class_identifier' => $classes ),
            'batch'   => array( 'offset' => $offset, 'limit' => $limit, 'objects' => 0, 'total_in_scope' => $total,
                                'has_more' => false, 'next_offset' => null, 'object_id_range' => null,
                                'note' => 'The offset is past the last object; the last batch covered every document above it.' ),
            'counts'  => array( 'expected_documents' => 0, 'indexed_documents' => 0, 'missing' => 0, 'missing_pending_index' => 0,
                                'stale' => 0, 'orphan_documents' => 0, 'orphan_child_groups' => 0, 'orphan_child_documents' => 0,
                                'user_account_documents_left_out' => 0 ),
            'truncated'       => false,
            'missing'         => array(),
            'stale'           => array(),
            'orphans'         => array(),
            'orphan_children' => array(),
            'by_class'        => array(),
        );
    }

    private function driftAnswer( array $context, array $drift )
    {
        $answer = array(
            'action'          => 'drift',
            'scope'           => $drift['scope'],
            'batch'           => $drift['batch'],
            'counts'          => $drift['counts'],
            'missing'         => array_slice( $drift['missing'], 0, self::SAMPLE ),
            'stale'           => array_slice( $drift['stale'], 0, self::SAMPLE ),
            'orphans'         => array_slice( $drift['orphans'], 0, self::SAMPLE ),
            'orphan_children' => array_slice( $drift['orphan_children'], 0, self::SAMPLE ),
            'samples'         => 'At most ' . self::SAMPLE . ' entries per finding; the counts are complete for this batch.',
            'by_class'        => $drift['by_class'],
            'considered'      => self::considered( $context ),
        );
        if ( $drift['truncated'] )
        {
            $answer['truncated'] = true;
            $answer['truncated_note'] = 'More Solr documents fall into this batch than [ToolSettings] IndexSolrMaxRows reads; '
                                      . 'counts are lower bounds. Use a smaller limit.';
        }
        if ( $drift['batch']['has_more'] )
        {
            $answer['hint'] = 'Continue with offset ' . $drift['batch']['next_offset'] . '.';
        }

        return $answer + $this->envelope( $context );
    }

    /**
     * The groups of orphan child documents, with what the children say of
     * their object (id, language, class, types).
     *
     * @param array $candidates guid => number of children
     * @return array[]
     */
    private function describeChildGroups( array $context, array $candidates )
    {
        if ( $candidates === array() )
        {
            return array();
        }
        $described = array();
        foreach ( array_chunk( array_keys( $candidates ), 100 ) as $chunk )
        {
            $guids = array_values( array_filter( $chunk, array( __CLASS__, 'isGuid' ) ) );
            if ( $guids === array() )
            {
                continue;
            }
            $docs = $this->solrDocs( array(
                self::childFilter(),
                self::installationFilter( $context ),
                'meta_guid_ms:(' . implode( ' OR ', array_map( static function ( $g ) { return '"' . $g . '"'; }, $guids ) ) . ')',
            ), array( 'meta_guid_ms', 'meta_id_si', 'meta_language_code_ms', 'meta_class_identifier_ms', 'content_type_s' ),
                min( $this->solrMaxRows(), array_sum( array_intersect_key( $candidates, array_flip( $guids ) ) ) ) );
            foreach ( $docs['docs'] as $doc )
            {
                $guid = self::first( $doc, 'meta_guid_ms' );
                if ( !isset( $described[$guid] ) )
                {
                    $described[$guid] = array(
                        'object_id'        => (int)self::first( $doc, 'meta_id_si' ),
                        'language'         => self::first( $doc, 'meta_language_code_ms' ),
                        'class_identifier' => self::first( $doc, 'meta_class_identifier_ms' ),
                        'types'            => array(),
                    );
                }
                $described[$guid]['types'][self::first( $doc, 'content_type_s' )] = true;
            }
        }

        $groups = array();
        foreach ( $candidates as $guid => $count )
        {
            $about = $described[$guid] ?? array( 'object_id' => null, 'language' => null, 'class_identifier' => '', 'types' => array() );
            if ( in_array( (string)$about['class_identifier'], $context['user_classes'], true ) )
            {
                continue;
            }
            $groups[] = array(
                'parent_document_id' => (string)$guid,
                'object_id'          => $about['object_id'],
                'language'           => $about['language'],
                'class_identifier'   => (string)$about['class_identifier'],
                'children'           => (int)$count,
                'types'              => array_keys( $about['types'] ),
            );
        }

        return $groups;
    }

    /**
     * @param string[] $guids
     * @return string[] those that are the id of a parent document of this installation
     */
    private function existingParentIds( array $context, array $guids )
    {
        $found = array();
        foreach ( array_chunk( array_values( array_filter( $guids, array( __CLASS__, 'isGuid' ) ) ), 100 ) as $chunk )
        {
            $docs = $this->solrDocs( array(
                self::parentFilter(),
                self::installationFilter( $context ),
                'id:(' . implode( ' OR ', array_map( static function ( $g ) { return '"' . $g . '"'; }, $chunk ) ) . ')',
            ), array( 'id' ), count( $chunk ) );
            foreach ( $docs['docs'] as $doc )
            {
                $found[] = (string)( $doc['id'] ?? '' );
            }
        }

        return $found;
    }

    // ── writes ───────────────────────────────────────────────────────────────

    private function reindex( array $context, $objectIds, $nodeId, $subtree, $confirmCount )
    {
        $max = $this->reindexMax();
        if ( is_array( $objectIds ) && $objectIds !== array() )
        {
            if ( $nodeId !== null )
            {
                throw new RuntimeException( 'Give either "object_ids" or "node_id", not both.' );
            }
            $ids = array_values( array_unique( array_map( 'intval', $objectIds ) ) );
            if ( count( $ids ) > $max )
            {
                throw new RuntimeException( sprintf( '%d objects named; at most %d are reindexed in one call ([ToolSettings] IndexReindexMax). '
                                                     . 'Split the list.', count( $ids ), $max ) );
            }
        }
        elseif ( $nodeId !== null )
        {
            $path = $this->nodePathString( (int)$nodeId );
            if ( $path === null )
            {
                throw new RuntimeException( "Node {$nodeId} does not exist." );
            }
            if ( $subtree === true )
            {
                // What ezfind indexes, without user accounts: the same
                // objects drift expects.
                $skip  = array_values( array_unique( array_merge( $context['excluded'], $context['user_classes'] ) ) );
                $count = $this->scopeTotal( $path, null, $skip );
                if ( $count > $max && !$this->reindexJobAvailable() )
                {
                    throw new RuntimeException( sprintf(
                        'The subtree of node %d holds %d published objects; at most %d are reindexed in one call ([ToolSettings] '
                        . 'IndexReindexMax) and content jobs cannot reindex here. Find what is missing or stale with exp_index_check '
                        . 'drift and reindex those by "object_ids", or run extension/ezfind/bin/php/updatesearchindexsolr.php for the '
                        . 'whole installation.', (int)$nodeId, $count, $max ) );
                }
                // Confirmed before anything runs, a background job included.
                if ( $count > 1 && $confirmCount !== $count )
                {
                    return array(
                        'action'                => 'reindex',
                        'performed'             => false,
                        'node_id'               => (int)$nodeId,
                        'objects'               => $count,
                        'confirmation_required' => true,
                        'as_job'                => $count > $max,
                        'message'               => "The subtree holds {$count} published objects ezfind indexes (user accounts left out). "
                                                 . "Repeat the call with \"confirm_count\": {$count} to reindex them"
                                                 . ( $count > $max ? ' in a background content job.' : '.' ),
                    ) + $this->envelope( $context );
                }
                if ( $count > $max )
                {
                    // The job reindexes the whole subtree by node; it cannot
                    // leave user accounts out the way the list above does.
                    if ( $context['user_classes'] !== array()
                         && $this->scopeTotal( $path, $context['user_classes'], array() ) > 0 )
                    {
                        throw new RuntimeException( sprintf(
                            'The subtree of node %d holds user accounts, which a background reindex job would index as well. '
                            . 'Reindex a subtree without accounts, or name the objects by "object_ids".', (int)$nodeId ) );
                    }
                    return $this->reindexJob( (int)$nodeId, $count ) + $this->envelope( $context );
                }
                $ids = array_map( static function ( $row ) { return (int)$row['id']; }, $this->scopeObjects( $path, null, $skip, 0, $count ) );
            }
            else
            {
                $ids = array( $this->resolveObjectId( (int)$nodeId, null, null ) );
            }
        }
        else
        {
            throw new RuntimeException( 'reindex needs "object_ids" or "node_id".' );
        }

        $rows    = $this->objectRows( $ids );
        $results = array();
        $done    = array();
        foreach ( $ids as $id )
        {
            $row    = $rows[$id] ?? null;
            $reason = $row === null ? 'object_missing' : self::notIndexedReason( $row, $context['excluded'] );
            if ( $reason === null && in_array( (string)$row['class_identifier'], $context['user_classes'], true ) )
            {
                $results[] = array( 'object_id' => $id, 'performed' => false, 'skipped' => 'user_account',
                                    'hint' => 'This tool does not touch the index documents of user accounts.' );
                continue;
            }
            if ( $reason !== null )
            {
                $results[] = array( 'object_id' => $id, 'performed' => false, 'skipped' => $reason,
                                    'hint' => 'ezfind would not index it; a document left of it is an orphan (remove_orphans or remove_document).' );
                continue;
            }
            $ok        = $this->reindexObject( $id );
            $results[] = array( 'object_id' => $id, 'performed' => $ok ) + ( $ok ? array() : array( 'error' => 'eZSearch::addObject() returned false; the error log of the siteaccess has the reason.' ) );
            if ( $ok )
            {
                $done[] = $id;
            }
        }
        $committed = $done === array() ? null : $this->solrCommit();

        $this->writeGuard->audit( 'index.reindex', array( 'object_ids' => $done, 'core' => $context['core'], 'siteaccess' => $this->siteAccess ) );

        return array(
            'action'    => 'reindex',
            'performed' => $done !== array(),
            'reindexed' => count( $done ),
            'skipped'   => count( $ids ) - count( $done ),
            'committed' => $committed,
            'results'   => $results,
        ) + $this->envelope( $context );
    }

    private function removeOrphans( array $context, $parentNodeId, $classIdentifiers, $limit, $offset, $confirmCount )
    {
        $drift = $this->detect( $context, $parentNodeId, $classIdentifiers, $limit, $offset );
        $count = count( $drift['orphans'] ) + count( $drift['orphan_children'] );
        $base  = array(
            'action' => 'remove_orphans',
            'scope'  => $drift['scope'],
            'batch'  => $drift['batch'],
        );

        if ( $confirmCount === null || $count === 0 )
        {
            $candidates = array_merge(
                array_map( static function ( $o ) { return array( 'kind' => 'document' ) + $o; }, $drift['orphans'] ),
                array_map( static function ( $g ) { return array( 'kind' => 'child_documents' ) + $g; }, $drift['orphan_children'] )
            );

            return $base + array(
                'performed'             => false,
                'dry_run'               => true,
                'count'                 => $count,
                'orphan_documents'      => count( $drift['orphans'] ),
                'orphan_child_groups'   => count( $drift['orphan_children'] ),
                'candidates'            => array_slice( $candidates, 0, self::DRY_RUN_LIST ),
                'confirmation_required' => $count > 0,
                'message'               => $count > 0
                    ? "{$count} orphan(s) in this batch. Repeat the call with the same batch and \"confirm_count\": {$count} to delete them "
                      . '(each one is checked again right before).'
                    : 'No orphans in this batch.',
            ) + ( $drift['truncated'] ? array( 'truncated' => true ) : array() ) + $this->envelope( $context );
        }

        if ( (int)$confirmCount !== $count )
        {
            return $base + array(
                'performed' => false,
                'count'     => $count,
                'error'     => "confirm_count is {$confirmCount}, but the batch now has {$count} orphan(s). Run the dry run again and confirm its count.",
            ) + $this->envelope( $context );
        }

        $deleted = array();
        $kept    = array();
        foreach ( $drift['orphans'] as $orphan )
        {
            $why = $this->deleteOrphanDocument( $context, (string)$orphan['document_id'] );
            if ( $why === null )
            {
                $deleted[] = array( 'kind' => 'document', 'document_id' => $orphan['document_id'], 'object_id' => $orphan['object_id'],
                                    'reason' => $orphan['reason'] );
            }
            else
            {
                $kept[] = array( 'kind' => 'document', 'document_id' => $orphan['document_id'], 'kept_because' => $why );
            }
        }
        foreach ( $drift['orphan_children'] as $group )
        {
            $why = $this->deleteOrphanChildren( $context, (string)$group['parent_document_id'] );
            if ( $why === null )
            {
                $deleted[] = array( 'kind' => 'child_documents', 'parent_document_id' => $group['parent_document_id'],
                                    'children' => $group['children'] );
            }
            else
            {
                $kept[] = array( 'kind' => 'child_documents', 'parent_document_id' => $group['parent_document_id'], 'kept_because' => $why );
            }
        }
        $committed = $deleted === array() ? null : $this->solrCommit();

        $this->writeGuard->audit( 'index.remove_orphans', array(
            'documents' => array_values( array_filter( array_column( $deleted, 'document_id' ) ) ),
            'child_groups' => array_values( array_filter( array_column( $deleted, 'parent_document_id' ) ) ),
            'core' => $context['core'], 'siteaccess' => $this->siteAccess,
        ) );

        return $base + array(
            'performed' => $deleted !== array(),
            'deleted'   => count( $deleted ),
            'kept'      => count( $kept ),
            'committed' => $committed,
            'items'     => array_merge( $deleted, $kept ),
        ) + $this->envelope( $context );
    }

    private function removeDocument( array $context, $documentId, $confirm )
    {
        $documentId = (string)$documentId;
        if ( !preg_match( '/^[A-Za-z0-9_\-]{1,128}$/', $documentId ) )
        {
            throw new RuntimeException( 'remove_document needs "document_id", a Solr document id (letters, digits, "_" and "-").' );
        }
        $doc = $this->fetchDocument( $documentId );
        if ( $doc === null )
        {
            throw new RuntimeException( "No document '{$documentId}' in the core {$context['core']}." );
        }
        if ( !in_array( $context['installation_id'], (array)( $doc['meta_installation_id_ms'] ?? array() ), true ) )
        {
            throw new RuntimeException( "Document '{$documentId}' belongs to another installation; this tool never touches it." );
        }
        $class = self::first( $doc, 'meta_class_identifier_ms' );
        if ( in_array( $class, $context['user_classes'], true ) )
        {
            throw new RuntimeException( "Document '{$documentId}' is of the user-account class '{$class}'; this tool does not remove those." );
        }

        // Parent or child by id and guid, not by content_type_s alone:
        // parents indexed before ezfind set that field carry none.
        $isParent = self::isParentDocument( $doc );
        $objectId = (int)self::first( $doc, 'meta_id_si' );
        $language = self::first( $doc, 'meta_language_code_ms' );

        if ( $isParent )
        {
            $row    = $objectId > 0 ? ( $this->objectRows( array( $objectId ) )[$objectId] ?? null ) : null;
            $reason = self::orphanReason( $row, $language, $context['excluded'] );
            if ( $reason === null )
            {
                throw new RuntimeException( "Object {$objectId} is published and indexed in {$language}: document '{$documentId}' is no orphan. "
                                            . 'Use action "reindex" to refresh it.' );
            }
        }
        elseif ( self::isChildDocument( $doc ) )
        {
            // A child is judged by its parent document alone: its own
            // language and object fields are copies the plugins may leave
            // out. While the parent is in the core, the child stays.
            $parentId = self::first( $doc, 'meta_guid_ms' );
            if ( !self::isGuid( $parentId ) || $this->existingParentIds( $context, array( $parentId ) ) !== array() )
            {
                throw new RuntimeException( "Document '{$documentId}' is a child of '{$parentId}', which is in the core. Remove that parent "
                                            . 'if it is an orphan (its children go with it), or use action "reindex" for its object; it '
                                            . 'rebuilds the child documents.' );
            }
            $reason = 'parent_document_missing';
        }
        else
        {
            throw new RuntimeException( "Document '{$documentId}' is neither a parent document nor a child of the known types ("
                                        . implode( ', ', self::CHILD_TYPES ) . '); this tool does not remove it.' );
        }

        $what = array(
            'document_id' => $documentId,
            'type'        => self::first( $doc, 'content_type_s' ),
            'object_id'   => $objectId,
            'language'    => $language,
            'reason'      => $reason,
        );
        if ( $confirm !== true )
        {
            return array(
                'action'                => 'remove_document',
                'performed'             => false,
                'document'              => $what,
                'children'              => $isParent && self::isGuid( $documentId ) ? $this->childCounts( $context, $documentId )['total'] : 0,
                'confirmation_required' => true,
                'message'               => 'Repeat the call with "confirm": true to delete it' . ( $isParent ? ' with its child documents.' : '.' ),
            ) + $this->envelope( $context );
        }

        if ( $isParent )
        {
            $why = $this->deleteOrphanDocument( $context, $documentId );
            if ( $why !== null )
            {
                throw new RuntimeException( "Document '{$documentId}' was not deleted: {$why}" );
            }
        }
        else
        {
            // Checked again right before the delete: the parent may be back.
            if ( $this->existingParentIds( $context, array( self::first( $doc, 'meta_guid_ms' ) ) ) !== array() )
            {
                throw new RuntimeException( "Document '{$documentId}' was not deleted: its parent document is in the core again." );
            }
            if ( !$this->solrDeleteIds( array( $documentId ) ) )
            {
                throw new RuntimeException( "Solr did not confirm the delete of '{$documentId}'." );
            }
        }
        $committed = $this->solrCommit();
        $this->writeGuard->audit( 'index.remove_document', $what + array( 'core' => $context['core'], 'siteaccess' => $this->siteAccess ) );

        return array(
            'action'    => 'remove_document',
            'performed' => true,
            'document'  => $what,
            'committed' => $committed,
        ) + $this->envelope( $context );
    }

    /**
     * Deletes one orphan parent document and its children after checking
     * again that it is there, of this installation and still an orphan.
     *
     * @return string|null why it was kept, null when deleted
     */
    private function deleteOrphanDocument( array $context, $documentId )
    {
        if ( !self::isGuid( $documentId ) )
        {
            return 'its id is not a guid, so its children cannot be told apart safely';
        }
        $doc = $this->fetchDocument( $documentId );
        if ( $doc === null )
        {
            return 'it is no longer in the core';
        }
        if ( !self::isParentDocument( $doc ) )
        {
            return 'it is not a parent document';
        }
        if ( !in_array( $context['installation_id'], (array)( $doc['meta_installation_id_ms'] ?? array() ), true ) )
        {
            return 'it belongs to another installation';
        }
        if ( in_array( self::first( $doc, 'meta_class_identifier_ms' ), $context['user_classes'], true ) )
        {
            return 'it is of a user-account class';
        }
        $objectId = (int)self::first( $doc, 'meta_id_si' );
        $row      = $objectId > 0 ? ( $this->objectRows( array( $objectId ) )[$objectId] ?? null ) : null;
        if ( self::orphanReason( $row, self::first( $doc, 'meta_language_code_ms' ), $context['excluded'] ) === null )
        {
            return 'its object is published and indexed in this language again';
        }

        $installation = self::quoted( $context['installation_id'] );
        $ok = $this->solrDeleteByQuery( '+meta_guid_ms:"' . $documentId . '" +meta_installation_id_ms:' . $installation
                                        . ' +' . self::childFilter() )
           && $this->solrDeleteByQuery( '+_root_:"' . $documentId . '" +meta_installation_id_ms:' . $installation )
           && $this->solrDeleteIds( array( $documentId ) );

        return $ok ? null : 'Solr did not confirm the delete';
    }

    /**
     * Deletes the children of a parent document that is not in the core,
     * after checking again that it is still not there.
     *
     * @return string|null why they were kept, null when deleted
     */
    private function deleteOrphanChildren( array $context, $parentId )
    {
        if ( !self::isGuid( $parentId ) )
        {
            return 'the parent id is not a guid';
        }
        if ( $this->existingParentIds( $context, array( $parentId ) ) !== array() )
        {
            return 'the parent document is in the core again';
        }
        $ok = $this->solrDeleteByQuery( '+meta_guid_ms:"' . $parentId . '" +meta_installation_id_ms:' . self::quoted( $context['installation_id'] )
                                        . ' +' . self::childFilter() );

        return $ok ? null : 'Solr did not confirm the delete';
    }

    /**
     * Whether the installation has a content job type for reindexing.
     */
    protected function reindexJobAvailable()
    {
        return class_exists( 'expContentJob' ) && isset( expContentJob::types()['reindex'] );
    }

    /**
     * A large subtree as a content job (reindexJobAvailable() checked by the caller).
     *
     * @return array the job answer
     */
    protected function reindexJob( $nodeId, $count )
    {
        return array( 'action' => 'reindex', 'objects' => $count ) + expMcpContentJobTool::runOrJob(
            'reindex', array( 'node_id' => (int)$nodeId ), 'job', $this->writeGuard->user(),
            static function () { return array( 'performed' => false ); }
        );
    }

    // ── rules (static, no kernel) ────────────────────────────────────────────

    /**
     * Why ezfind would not index this object at all, or null.
     *
     * @param array $row id, status, class_identifier, main_node_id
     */
    public static function notIndexedReason( array $row, array $excluded )
    {
        if ( (int)$row['status'] !== 1 )
        {
            return 'object_not_published (' . self::statusName( (int)$row['status'] ) . ')';
        }
        if ( empty( $row['main_node_id'] ) )
        {
            return 'no_location';
        }
        if ( in_array( (string)$row['class_identifier'], $excluded, true ) )
        {
            return 'class_excluded';
        }

        return null;
    }

    /**
     * Why a parent document of this object and language is an orphan, or
     * null when ezfind would index exactly that document.
     *
     * @param array|null $row the object, null when it does not exist
     */
    public static function orphanReason( $row, $language, array $excluded )
    {
        if ( !is_array( $row ) )
        {
            return 'object_missing';
        }
        $reason = self::notIndexedReason( $row, $excluded );
        if ( $reason !== null )
        {
            return $reason;
        }
        if ( !in_array( (string)$language, array_map( 'strval', (array)$row['languages'] ), true ) )
        {
            return 'translation_removed';
        }

        return null;
    }

    /**
     * Why an indexed document of a live object is stale, or null.
     */
    public static function staleReason( array $doc, array $row, $default )
    {
        $indexed = self::first( $doc, 'meta_modified_dt' );
        $time    = $indexed !== '' ? strtotime( $indexed ) : false;
        if ( $time !== false && $time < (int)$row['modified'] )
        {
            return 'modified_after_indexing';
        }
        $version = self::intOrNull( self::first( $doc, 'meta_current_version_si' ) );
        if ( $version !== null && $version !== (int)$row['current_version'] )
        {
            return 'version_changed';
        }

        return $default;
    }

    private static function staleRow( array $doc, array $row, $reason )
    {
        return array(
            'document_id'      => (string)( $doc['id'] ?? '' ),
            'object_id'        => (int)$row['id'],
            'language'         => self::first( $doc, 'meta_language_code_ms' ),
            'class_identifier' => (string)$row['class_identifier'],
            'reason'           => $reason,
            'indexed_modified' => self::first( $doc, 'meta_modified_dt' ),
            'modified'         => gmdate( 'Y-m-d\TH:i:s\Z', (int)$row['modified'] ),
            'indexed_version'  => self::intOrNull( self::first( $doc, 'meta_current_version_si' ) ),
            'current_version'  => (int)$row['current_version'],
        );
    }

    /**
     * The filters of one batch on the Solr side: this installation, the id
     * range, the scope and the exclusion of user-account documents.
     *
     * The subtree: for parent documents ($mainLocation) by the main
     * location, as the database side selects (ezfind writes
     * meta_main_path_element_<depth index>_si for each element of the main
     * path); meta_path_si holds every location and would count a document
     * whose object has only a secondary location in the subtree as out of
     * scope. Child documents carry no main path fields, only meta_path_si,
     * so they are filtered by that (a superset; their orphan check does not
     * depend on the scope).
     *
     * @param string|null $path the path string of the subtree's top node
     */
    public static function scopeFilters( array $context, $after, $upTo, $path, $classes, $mainLocation )
    {
        $filters = array(
            self::installationFilter( $context ),
            'meta_id_si:{' . (int)$after . ' TO ' . ( $upTo === null ? '*' : (int)$upTo ) . ']',
        );
        if ( $path !== null )
        {
            $elements = array_values( array_filter( explode( '/', trim( (string)$path, '/' ) ), 'strlen' ) );
            $nodeId   = (int)end( $elements );
            $filters[] = $mainLocation
                ? 'meta_main_path_element_' . ( count( $elements ) - 1 ) . '_si:' . $nodeId
                : 'meta_path_si:' . $nodeId;
        }
        if ( is_array( $classes ) && $classes !== array() )
        {
            $filters[] = 'meta_class_identifier_ms:(' . implode( ' OR ', array_map( array( __CLASS__, 'quoted' ), $classes ) ) . ')';
        }
        $filters[] = self::userExclusion( $context );

        return $filters;
    }

    public static function installationFilter( array $context )
    {
        return 'meta_installation_id_ms:' . self::quoted( $context['installation_id'] );
    }

    public static function userExclusion( array $context )
    {
        return expMcpSolrQueryTool::userDocsExclusion( $context['user_classes'] );
    }

    /**
     * The child documents: named positively by the types the index plugins
     * write, so neither a parent nor a document of an unknown kind is ever
     * taken for one.
     */
    public static function childFilter()
    {
        return 'content_type_s:(' . implode( ' OR ', array_map( array( __CLASS__, 'quoted' ), self::CHILD_TYPES ) ) . ')';
    }

    /**
     * The parent documents: content_type_s=ezcontentobject, and the parents
     * written before ezfind set that field, which carry no content_type_s at
     * all.
     */
    public static function parentFilter()
    {
        return '(content_type_s:' . self::PARENT_TYPE . ' OR (*:* -content_type_s:[* TO *]))';
    }

    /**
     * Whether a document is a parent: its id is its own guid (meta_guid_ms)
     * and its type is ezcontentobject or missing.
     */
    public static function isParentDocument( array $doc )
    {
        $type = $doc['content_type_s'] ?? null;
        if ( is_array( $type ) )
        {
            $type = $type === array() ? null : reset( $type );
        }
        $id   = (string)( $doc['id'] ?? '' );
        $guid = self::first( $doc, 'meta_guid_ms' );

        return ( $type === null || $type === '' || $type === self::PARENT_TYPE ) && ( $guid === '' || $guid === $id );
    }

    /**
     * Whether a document is a child of a parent document: one of the child
     * types, with a parent guid other than its own id.
     */
    public static function isChildDocument( array $doc )
    {
        $guid = self::first( $doc, 'meta_guid_ms' );

        return in_array( self::first( $doc, 'content_type_s' ), self::CHILD_TYPES, true ) && $guid !== '' && $guid !== (string)( $doc['id'] ?? '' );
    }

    /** A Solr phrase of $value. */
    public static function quoted( $value )
    {
        return '"' . addcslashes( (string)$value, '"\\' ) . '"';
    }

    /** The core name: the last path segment of the server URI. */
    public static function coreName( $uri )
    {
        $path = (string)parse_url( (string)$uri, PHP_URL_PATH );

        return basename( rtrim( $path, '/' ) );
    }

    public static function isGuid( $value )
    {
        return is_string( $value ) && preg_match( '/^[0-9a-f]{32}$/', $value ) === 1;
    }

    public static function statusName( $status )
    {
        switch ( (int)$status )
        {
            case 0:
                return 'draft';
            case 1:
                return 'published';
            case 2:
                return 'archived (in the trash)';
        }

        return 'status ' . (int)$status;
    }

    /** The first value of a field that may be multi-valued, as a string. */
    private static function first( array $doc, $field )
    {
        $value = $doc[$field] ?? '';
        if ( is_array( $value ) )
        {
            $value = $value === array() ? '' : reset( $value );
        }

        return is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string)$value;
    }

    private static function intOrNull( $value )
    {
        return ( $value === '' || $value === null || !is_numeric( $value ) ) ? null : (int)$value;
    }

    private static function bump( array &$byClass, $class, $key, $by = 1 )
    {
        $class = $class === '' ? '(unknown)' : $class;
        if ( !isset( $byClass[$class] ) )
        {
            $byClass[$class] = array( 'objects' => 0, 'translations' => 0, 'missing' => 0, 'stale' => 0, 'orphans' => 0,
                                      'orphan_child_documents' => 0 );
        }
        $byClass[$class][$key] += $by;
    }

    // ── Solr reads built on solrSelect() ─────────────────────────────────────

    /**
     * @param string[] $filters fq; the pseudo filter "type:<t>" stands for content_type_s:<t>
     * @return array docs, num_found, truncated
     */
    private function solrDocs( array $filters, array $fields, $rows )
    {
        $rows     = max( 1, (int)$rows );
        $response = $this->solrSelect( array(
            'q'    => '*:*',
            'fq'   => self::expandFilters( $filters ),
            'fl'   => implode( ',', $fields ),
            'rows' => $rows,
            'wt'   => 'json',
        ) );
        $docs     = (array)( $response['response']['docs'] ?? array() );
        $numFound = (int)( $response['response']['numFound'] ?? count( $docs ) );

        return array( 'docs' => array_values( array_filter( $docs, 'is_array' ) ), 'num_found' => $numFound, 'truncated' => $numFound > $rows );
    }

    private function solrCount( array $filters )
    {
        $response = $this->solrSelect( array( 'q' => '*:*', 'fq' => self::expandFilters( $filters ), 'fl' => 'id', 'rows' => 0, 'wt' => 'json' ) );

        return (int)( $response['response']['numFound'] ?? 0 );
    }

    /**
     * @return array counts (value => number of documents), truncated
     */
    private function solrFacet( array $filters, $field, $max )
    {
        $response = $this->solrSelect( array(
            'q'              => '*:*',
            'fq'             => self::expandFilters( $filters ),
            'fl'             => 'id',
            'rows'           => 0,
            'wt'             => 'json',
            'json.nl'        => 'map',
            'facet'          => 'true',
            'facet.field'    => $field,
            // One more than the cap: exactly $max groups is no truncation.
            'facet.limit'    => (int)$max + 1,
            'facet.mincount' => 1,
            'facet.sort'     => 'index',
        ) );
        $counts = (array)( $response['facet_counts']['facet_fields'][$field] ?? array() );
        // json.nl=map; a flat list [value, count, ...] where Solr ignores it.
        if ( array_is_list( $counts ) )
        {
            $map = array();
            for ( $i = 0; $i + 1 < count( $counts ); $i += 2 )
            {
                $map[(string)$counts[$i]] = (int)$counts[$i + 1];
            }
            $counts = $map;
        }

        $truncated = count( $counts ) > (int)$max;

        return array( 'counts' => array_map( 'intval', array_slice( $counts, 0, (int)$max, true ) ), 'truncated' => $truncated );
    }

    private function fetchDocument( $documentId )
    {
        $docs = $this->solrDocs( array( 'id:' . self::quoted( $documentId ) ), array(
            'id', 'content_type_s', 'meta_id_si', 'meta_guid_ms', 'meta_language_code_ms', 'meta_installation_id_ms', 'meta_class_identifier_ms',
        ), 1 );

        return $docs['docs'][0] ?? null;
    }

    private static function expandFilters( array $filters )
    {
        return array_values( array_map( static function ( $filter ) {
            return str_starts_with( (string)$filter, 'type:' ) ? 'content_type_s:' . substr( (string)$filter, 5 ) : (string)$filter;
        }, $filters ) );
    }

    private function solrMaxRows()
    {
        return max( 1, (int)$this->setting( 'ToolSettings', 'IndexSolrMaxRows', self::DEFAULT_SOLR_ROWS ) );
    }

    private function reindexMax()
    {
        return max( 1, (int)$this->setting( 'ToolSettings', 'IndexReindexMax', self::DEFAULT_REINDEX_MAX ) );
    }

    // ── kernel access (overridden in the unit tests) ─────────────────────────

    protected function solrAvailable()
    {
        return class_exists( 'eZSolrBase' ) && self::featureAvailable( 'solr' );
    }

    /**
     * The ezfind installation id, read without creating one:
     * eZSolr::installationID() inserts a new id when there is none, which a
     * check must not do.
     *
     * @return string|null
     */
    protected function installationId()
    {
        $rows = eZDB::instance()->arrayQuery( "SELECT value FROM ezsite_data WHERE name='ezfind_site_id'" );
        $row  = is_array( $rows ) && $rows !== array() ? array_change_key_case( $rows[0], CASE_LOWER ) : null;

        return $row !== null && (string)$row['value'] !== '' ? (string)$row['value'] : null;
    }

    /**
     * @return array uri, multicore
     */
    protected function solrEndpoint()
    {
        $solrIni = eZINI::instance( 'solr.ini' );
        $findIni = eZINI::instance( 'ezfind.ini' );

        return array(
            'uri'       => $solrIni->hasVariable( 'SolrBase', 'SearchServerURI' ) ? (string)$solrIni->variable( 'SolrBase', 'SearchServerURI' ) : '',
            'multicore' => $findIni->hasVariable( 'LanguageSearch', 'MultiCore' ) && $findIni->variable( 'LanguageSearch', 'MultiCore' ) === 'enabled',
        );
    }

    /**
     * @return array the decoded answer of /select
     * @throws RuntimeException when Solr gives no usable answer or rejects the query
     */
    protected function solrSelect( array $params )
    {
        $base     = new eZSolrBase();
        $response = $base->rawSearch( $params );
        if ( $response === false || $response === null )
        {
            throw new RuntimeException( 'Solr did not return a usable response. '
                                        . expMcpSolrQueryTool::failureHint( expMcpSolrQueryTool::lastHttpStatus( $base ) ) );
        }
        if ( is_string( $response ) )
        {
            $response = json_decode( $response, true );
        }
        if ( !is_array( $response ) )
        {
            throw new RuntimeException( 'Solr answered with something that is not JSON.' );
        }
        if ( isset( $response['error'] ) && !isset( $response['response'] ) )
        {
            throw new RuntimeException( 'Solr rejected the query: ' . ( $response['error']['msg'] ?? json_encode( $response['error'] ) ) );
        }

        return $response;
    }

    protected function solrDeleteByQuery( $query )
    {
        return (bool)( new eZSolrBase() )->deleteDocs( array(), (string)$query, false );
    }

    protected function solrDeleteIds( array $ids )
    {
        return (bool)( new eZSolrBase() )->deleteDocs( array_values( array_map( 'strval', $ids ) ), false, false );
    }

    /**
     * @return bool whether Solr confirmed the commit
     */
    protected function solrCommit()
    {
        $answer = ( new eZSolrBase() )->commit();

        return is_string( $answer ) && $answer !== '' && eZSolrBase::validateUpdateResult( $answer ) !== false;
    }

    /**
     * @return string[]
     */
    protected function excludedClasses()
    {
        $ini = eZINI::instance( 'ezfind.ini' );
        if ( !$ini->hasVariable( 'IndexExclude', 'ClassIdentifierList' ) )
        {
            return array();
        }

        return array_values( array_filter( array_map( 'strval', (array)$ini->variable( 'IndexExclude', 'ClassIdentifierList' ) ) ) );
    }

    /**
     * @return string[]
     */
    protected function userClasses()
    {
        return expMcpSolrQueryTool::userClassIdentifiers();
    }

    /**
     * @return int the object id named by node, object or remote id; an
     *             object id is taken as given (the object may be gone)
     */
    protected function resolveObjectId( $nodeId, $objectId, $remoteId )
    {
        if ( $nodeId === null && $objectId !== null )
        {
            return (int)$objectId;
        }

        return (int)$this->resolveObject( $nodeId, null, $remoteId )['object']->attribute( 'id' );
    }

    /**
     * @return string|null the path string of a node
     */
    protected function nodePathString( $nodeId )
    {
        $rows = eZDB::instance()->arrayQuery( 'SELECT path_string FROM ezcontentobject_tree WHERE node_id=' . (int)$nodeId );

        return is_array( $rows ) && $rows !== array() ? (string)array_change_key_case( $rows[0], CASE_LOWER )['path_string'] : null;
    }

    /**
     * Objects by id with what decides indexing: status, class, modified,
     * current version, main node and the translations of the current
     * version. Read past every in-process cache.
     *
     * @param int[] $ids
     * @return array id => row
     */
    protected function objectRows( array $ids )
    {
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
        if ( $ids === array() )
        {
            return array();
        }
        $db   = eZDB::instance();
        $rows = array();
        foreach ( array_chunk( $ids, 500 ) as $chunk )
        {
            $in = $db->generateSQLINStatement( $chunk, 'o.id', false, true, 'int' );
            foreach ( (array)$db->arrayQuery(
                'SELECT o.id, o.status, o.modified, o.current_version, c.identifier AS class_identifier, t.node_id AS main_node_id '
                . 'FROM ezcontentobject o '
                . 'LEFT JOIN ezcontentclass c ON c.id = o.contentclass_id AND c.version = 0 '
                . 'LEFT JOIN ezcontentobject_tree t ON t.contentobject_id = o.id AND t.node_id = t.main_node_id '
                . 'WHERE ' . $in ) as $row )
            {
                $row = array_change_key_case( $row, CASE_LOWER );
                $rows[(int)$row['id']] = array(
                    'id'               => (int)$row['id'],
                    'status'           => (int)$row['status'],
                    'modified'         => (int)$row['modified'],
                    'current_version'  => (int)$row['current_version'],
                    'class_identifier' => (string)$row['class_identifier'],
                    'main_node_id'     => $row['main_node_id'] !== null ? (int)$row['main_node_id'] : null,
                    'languages'        => array(),
                );
            }
        }

        return $this->withLanguages( $rows );
    }

    /**
     * The total of objects in scope: published, with a main node in the
     * subtree (when given), of the classes (when given), not of $skip.
     */
    protected function scopeTotal( $path, $classes, array $skip )
    {
        $rows = eZDB::instance()->arrayQuery( 'SELECT COUNT(*) AS n ' . $this->scopeSql( $path, $classes, $skip ) );

        return is_array( $rows ) && $rows !== array() ? (int)array_change_key_case( $rows[0], CASE_LOWER )['n'] : 0;
    }

    /**
     * A slice of the objects in scope, in id order, rows as objectRows().
     *
     * @return array[]
     */
    protected function scopeObjects( $path, $classes, array $skip, $offset, $limit )
    {
        $result = eZDB::instance()->arrayQuery(
            'SELECT o.id, o.status, o.modified, o.current_version, c.identifier AS class_identifier, t.node_id AS main_node_id '
            . $this->scopeSql( $path, $classes, $skip ) . ' ORDER BY o.id',
            array( 'offset' => (int)$offset, 'limit' => (int)$limit )
        );
        $rows = array();
        foreach ( (array)$result as $row )
        {
            $row = array_change_key_case( $row, CASE_LOWER );
            $rows[(int)$row['id']] = array(
                'id'               => (int)$row['id'],
                'status'           => (int)$row['status'],
                'modified'         => (int)$row['modified'],
                'current_version'  => (int)$row['current_version'],
                'class_identifier' => (string)$row['class_identifier'],
                'main_node_id'     => (int)$row['main_node_id'],
                'languages'        => array(),
            );
        }

        return array_values( $this->withLanguages( $rows ) );
    }

    private function scopeSql( $path, $classes, array $skip )
    {
        $db  = eZDB::instance();
        $sql = 'FROM ezcontentobject o '
             . 'JOIN ezcontentclass c ON c.id = o.contentclass_id AND c.version = 0 '
             . 'JOIN ezcontentobject_tree t ON t.contentobject_id = o.id AND t.node_id = t.main_node_id '
             . 'WHERE o.status = 1';
        if ( $path !== null )
        {
            $sql .= " AND t.path_string LIKE '" . $db->escapeString( (string)$path ) . "%'";
        }
        if ( is_array( $classes ) && $classes !== array() )
        {
            $sql .= ' AND ' . self::stringIn( $db, $classes, 'c.identifier', false );
        }
        if ( $skip !== array() )
        {
            $sql .= ' AND ' . self::stringIn( $db, $skip, 'c.identifier', true );
        }

        return $sql;
    }

    /**
     * "column [NOT] IN ( 'a', 'b' )" with every value escaped and quoted:
     * generateSQLINStatement() quotes nothing.
     */
    private static function stringIn( $db, array $values, $column, $not )
    {
        $quoted = array_map( static function ( $value ) use ( $db ) {
            return "'" . $db->escapeString( (string)$value ) . "'";
        }, array_values( array_unique( array_map( 'strval', $values ) ) ) );

        return $column . ( $not ? ' NOT IN ( ' : ' IN ( ' ) . implode( ', ', $quoted ) . ' )';
    }

    /**
     * The translations of the current version (as
     * eZContentObjectVersion::translationList() reads them), added to rows.
     */
    private function withLanguages( array $rows )
    {
        if ( $rows === array() )
        {
            return $rows;
        }
        $db = eZDB::instance();
        foreach ( array_chunk( array_keys( $rows ), 500 ) as $chunk )
        {
            $in = $db->generateSQLINStatement( $chunk, 'o.id', false, true, 'int' );
            foreach ( (array)$db->arrayQuery(
                'SELECT a.contentobject_id, a.language_code FROM ezcontentobject_attribute a '
                . 'JOIN ezcontentobject o ON o.id = a.contentobject_id AND a.version = o.current_version '
                . 'WHERE ' . $in . ' GROUP BY a.contentobject_id, a.language_code' ) as $row )
            {
                $row = array_change_key_case( $row, CASE_LOWER );
                $rows[(int)$row['contentobject_id']]['languages'][] = (string)$row['language_code'];
            }
        }

        return $rows;
    }

    /**
     * @param int[] $ids
     * @return int[] those with a delayed indexing action queued (ezpending_actions)
     */
    protected function pendingIndexIds( array $ids )
    {
        if ( $ids === array() )
        {
            return array();
        }
        $db   = eZDB::instance();
        $in   = self::stringIn( $db, array_map( 'intval', $ids ), 'param', false );
        $rows = $db->arrayQuery( "SELECT DISTINCT param FROM ezpending_actions WHERE action IN ('index_object', 'index_moved_node') AND {$in}" );

        return array_map( static function ( $row ) { return (int)array_change_key_case( $row, CASE_LOWER )['param']; }, (array)$rows );
    }

    /**
     * The id ezfind gives the parent document of this object and language:
     * eZSolr::guid(), called on the instance (it is not static).
     */
    protected function guidFor( $objectId, $language )
    {
        $engine = class_exists( 'eZSearch' ) ? eZSearch::getEngine() : null;
        $solr   = $engine instanceof eZSolr ? $engine : new eZSolr();

        return (string)$solr->guid( (int)$objectId, (string)$language );
    }

    /**
     * @return bool whether eZSearch::addObject() indexed it (no commit; the caller commits once)
     */
    protected function reindexObject( $objectId )
    {
        eZContentObject::clearCache( array( (int)$objectId ) );
        $object = eZContentObject::fetch( (int)$objectId );
        if ( !$object instanceof eZContentObject )
        {
            return false;
        }

        return (bool)eZSearch::addObject( $object, false );
    }
}
