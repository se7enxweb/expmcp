<?php
/**
 * Import step 8: the work after the content is in.
 *
 *   1. PostImportTruncate[] of the rule file: the named tables are emptied
 *      (expMcpDatasetTableImporter::truncate(); kernel tables refused).
 *   2. Notifications: with DisableWorkflows (default) the notification
 *      events created during the import (id above the watermark the importer
 *      took at its start, step state 'notification_watermark') are removed.
 *   3. URL aliases: the nodes of objects whose name changed after publishing
 *      (step state 'renamed_objects') get their aliases rebuilt
 *      (updateSubTreePath()); manual aliases of url_aliases.json
 *      ([{"node_id", "path", "language", "always_available"}]) and wildcards
 *      of wildcards.json ([{"source_url", "destination_url", "type"}]) are
 *      stored, both idempotently. A wildcard whose destination leaves the
 *      installation (a scheme, "//host") is refused: the package must not
 *      turn site URLs into redirects to another host.
 *   4. Search: every imported object is queued in ezpending_actions
 *      (action index_object), once; the installation's indexcontent cronjob
 *      indexes them. Nothing is sent to the search engine here.
 *   5. Sequences of every fixed-id table are moved past their highest id
 *      (outside any transaction: ALTER TABLE commits on MySQL).
 *   6. Caches: view cache expiry, class, language, role, state and wildcard
 *      caches.
 */
class expMcpDatasetStepFinish extends expMcpDatasetStepBase
{
    const STEP = 8;

    public function run( expMcpDatasetImportContext $context, $budgetSeconds = null )
    {
        $result = new expMcpDatasetStepResult( self::STEP, 'finish', $context );
        $db     = $this->env->db();

        $this->truncateTables( $context, $result, $db );
        $this->removeNotifications( $context, $result, $db );
        $this->urlAliases( $context, $result );
        $this->wildcards( $context, $result );
        $this->queueSearch( $context, $result );

        $allocator = $context->allocator();
        $allocator->setDb( $db );
        try
        {
            $corrected = $allocator->correctSequences( array_keys( expMcpDatasetIdAllocator::TABLE_KEYS ) );
            $result->count( 'sequences_corrected', count( $corrected ) );
        }
        catch ( RuntimeException $e )
        {
            $result->warn( 'sequences-not-corrected', 'The sequences could not be corrected.',
                           array( 'error' => substr( $e->getMessage(), 0, 200 ) ) );
        }

        eZContentObject::expireAllViewCache();
        eZContentClass::expireCache();
        eZContentLanguage::expireCache();
        eZRole::expireCache();
        eZContentObjectState::cleanDefaultsCache();
        eZContentObject::clearCache();
        $result->count( 'caches_cleared' );

        return $result->toArray();
    }

    /**
     * The commands that index the queued objects, for the answer of the entry points.
     */
    public static function indexHints( $siteAccess = '<siteaccess>' )
    {
        return array(
            'php runcronjobs.php -s ' . $siteAccess . ' indexcontent',
            'php extension/ezfind/bin/php/updatesearchindexsolr.php -s ' . $siteAccess . ' (when eZ Find is active)',
        );
    }

    private function truncateTables( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result, $db )
    {
        $tables = (array)$this->env->rule( 'import', 'post_import_truncate', array() );
        if ( !$tables )
        {
            return;
        }
        $importer = new expMcpDatasetTableImporter( $db, expMcpDatasetRemap::fromAllocator( $context->allocator() ) );
        foreach ( $tables as $table )
        {
            try
            {
                $result->count( 'truncated_rows', $importer->truncate( (string)$table ) );
                $result->count( 'tables_truncated' );
            }
            catch ( RuntimeException $e )
            {
                $result->warn( 'truncate-refused', 'A PostImportTruncate[] table was not emptied.',
                               array( 'table' => (string)$table, 'error' => substr( $e->getMessage(), 0, 200 ) ) );
            }
        }
    }

    private function removeNotifications( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result, $db )
    {
        if ( !$context->option( 'DisableWorkflows', true ) )
        {
            return;
        }
        $watermark = $this->env->get( 'notification_watermark' );
        if ( $watermark === null )
        {
            $result->warn( 'notification-watermark-missing',
                           'No notification watermark was taken at the start of the import; notification events were not checked.' );
            return;
        }
        $rows = $db->arrayQuery( 'SELECT COUNT(*) AS c FROM eznotificationevent WHERE id > ' . (int)$watermark );
        $count = isset( $rows[0]['c'] ) ? (int)$rows[0]['c'] : 0;
        if ( $count > 0 )
        {
            $db->query( 'DELETE FROM eznotificationevent WHERE id > ' . (int)$watermark );
        }
        $result->count( 'notification_events_removed', $count );
    }

    private function urlAliases( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result )
    {
        foreach ( (array)$this->env->get( 'renamed_objects', array() ) as $objectId )
        {
            $object = eZContentObject::fetch( (int)$objectId );
            if ( !$object instanceof eZContentObject )
            {
                continue;
            }
            foreach ( $object->assignedNodes() as $node )
            {
                $node->updateSubTreePath();
                $result->count( 'url_aliases_rebuilt' );
            }
        }
        $this->env->set( 'renamed_objects', null );

        $remap = expMcpDatasetRemap::fromAllocator( $context->allocator() );
        foreach ( (array)$this->env->package()->readJson( 'url_aliases.json', array() ) as $alias )
        {
            if ( !is_array( $alias ) )
            {
                continue;
            }
            $old  = isset( $alias['node_id'] ) ? (int)$alias['node_id'] : 0;
            $path = isset( $alias['path'] ) && is_scalar( $alias['path'] ) ? trim( (string)$alias['path'], '/' ) : '';
            $node = $old > 0 ? $remap->id( 'node', $old ) : null;
            if ( $node === null || $path === '' || !eZContentObjectTreeNode::fetch( $node ) )
            {
                $result->warn( 'url-alias-target-missing', 'A manual URL alias names a node that is not in the target; it was not stored.',
                               array( 'node_id' => $old ) );
                continue;
            }
            $language = isset( $alias['language'] ) && is_string( $alias['language'] ) && $alias['language'] !== '' ? $alias['language'] : false;
            $stored = eZURLAliasML::storePath( $path, 'eznode:' . $node, $language, false,
                                               !empty( $alias['always_available'] ), false, true, false, false );
            if ( is_array( $stored ) && isset( $stored['status'] ) && $stored['status'] !== true )
            {
                $result->warn( 'url-alias-refused', 'The kernel refused a manual URL alias.', array( 'node_id' => $old ) );
                continue;
            }
            $result->count( 'url_aliases_stored' );
        }
    }

    private function wildcards( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result )
    {
        $wildcards = (array)$this->env->package()->readJson( 'wildcards.json', array() );
        if ( !$wildcards )
        {
            return;
        }
        foreach ( $wildcards as $row )
        {
            if ( !is_array( $row ) )
            {
                continue;
            }
            $source      = isset( $row['source_url'] ) && is_scalar( $row['source_url'] ) ? (string)$row['source_url'] : '';
            $destination = isset( $row['destination_url'] ) && is_scalar( $row['destination_url'] ) ? (string)$row['destination_url'] : '';
            if ( $source === '' || $destination === '' )
            {
                continue;
            }
            if ( expMcpDatasetImportGuard::isExternalUrl( $destination ) || expMcpDatasetImportGuard::isExternalUrl( $source ) )
            {
                $result->warn( 'wildcard-external-refused', 'A URL wildcard points outside the installation; it was not stored.' );
                $result->count( 'wildcards_refused' );
                continue;
            }
            if ( eZURLWildcard::fetchBySourceURL( $source ) )
            {
                $result->count( 'wildcards_existing' );
                continue;
            }
            $wildcard = new eZURLWildcard( array( 'source_url' => $source, 'destination_url' => $destination,
                                                  'type' => isset( $row['type'] ) && in_array( (int)$row['type'], array( 1, 2 ), true ) ? (int)$row['type'] : 1 ) );
            $wildcard->store();
            $result->count( 'wildcards_stored' );
        }
        eZURLWildcard::expireCache();
    }

    private function queueSearch( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result )
    {
        $mapping = $context->allocator()->mapping();
        $ids = isset( $mapping['object'] ) ? array_values( array_unique( array_map( 'intval', $mapping['object'] ) ) ) : array();
        sort( $ids );
        $queued = 0;
        foreach ( $ids as $id )
        {
            $exists = self::rawRow( eZPendingActions::definition(), array( 'action' => 'index_object', 'param' => (string)$id ) );
            if ( $exists )
            {
                continue;
            }
            $row = new eZPendingActions( array( 'action' => 'index_object', 'created' => time(), 'param' => (string)$id ) );
            $row->store();
            $queued++;
        }
        $result->count( 'search_queued', $queued );
    }
}
