<?php
/**
 * Publishes an imported object version without the side effects of the
 * kernel's content/publish operation.
 *
 * **Why not eZOperationHandler::execute( 'content', 'publish' ).** The
 * operation runs the pre_publish/post_publish workflow triggers, may hand
 * the version to the asynchronous publishing queue, clears and pre-generates
 * view caches, registers the object with the search engine and creates
 * notification events (kernel/content/operation_definition.php,
 * $OperationList['publish']). An import must do none of that per object.
 * Switching triggers off through execute( ..., false ) is no way out either:
 * eZOperationHandler::moduleOperationInfo() caches the module operation
 * info, including that flag, in $GLOBALS['eZGlobalModuleOperationList'] for
 * the lifetime of the process (lib/ezutils/classes/ezoperationhandler.php),
 * so a long-running server would keep the first value it saw.
 *
 * **What it does instead.** It walks the kernel's publish body step by step
 * (STEPS mirrors $OperationList['publish']['body'] in order) and calls the
 * same eZContentOperationCollection methods for every step marked 'run'.
 * Steps marked 'skip' are left out on purpose, each with its reason; step 8
 * of the importer does the search/cache part once for the whole run.
 * ExpMcpDatasetPublisherContractTest parses operation_definition.php and
 * fails when the kernel's list and STEPS drift apart, so a kernel change
 * cannot slip past this class.
 *
 * Differences to the kernel walk, all deliberate:
 *   - begin/commit: the kernel counts nested publish operations in a
 *     private static of eZContentOperationCollection; here the whole walk
 *     is one eZDB transaction with a rollback on any exception.
 *   - loop-nodes: the operation handler calls publishNode() for each
 *     non-main assignment with the main node id that loopNodeAssignment()
 *     returned; this class does the same loop directly.
 *   - publish-object-extension-handler runs only with the context option
 *     RunEditHandlers=true (default false): edit handlers of extensions may
 *     index, mail or queue.
 *   - setObjectStatusPublished() sets 'modified' to time() and keeps a
 *     non-zero 'published'. publish() restores both from $timestamps when
 *     given.
 */
class expMcpDatasetPublisher
{
    /**
     * The kernel's publish body, in order. 'type' and 'method' as in
     * operation_definition.php; 'action' is 'run' or 'skip'.
     */
    const STEPS = array(
        array( 'name' => 'begin-transaction',                'type' => 'method',  'method' => 'beginTransaction',               'action' => 'run' ),
        array( 'name' => 'check-review-hold',                'type' => 'method',  'method' => 'checkReviewHold',                'action' => 'skip',
               'reason' => 'the review hold (expReviewHold) is not applied to imported content: an import reproduces the source as published' ),
        array( 'name' => 'set-version-pending',              'type' => 'method',  'method' => 'setVersionStatus',               'action' => 'run' ),
        array( 'name' => 'send-to-publishing-queue',         'type' => 'method',  'method' => 'sendToPublishingQueue',          'action' => 'skip',
               'reason' => 'asynchronous publishing would defer the import; the import publishes in-process' ),
        array( 'name' => 'update-section-id',                'type' => 'method',  'method' => 'updateSectionID',                'action' => 'run' ),
        array( 'name' => 'pre_publish',                      'type' => 'trigger', 'method' => null,                             'action' => 'skip',
               'reason' => 'workflow triggers are never run by an import' ),
        array( 'name' => 'check-review-hold-after-workflow', 'type' => 'method',  'method' => 'checkReviewHold',                'action' => 'skip',
               'reason' => 'the review hold (expReviewHold) is not applied to imported content: an import reproduces the source as published' ),
        array( 'name' => 'copy-translations',                'type' => 'method',  'method' => 'copyTranslations',               'action' => 'run' ),
        array( 'name' => 'set-version-archived',             'type' => 'method',  'method' => 'setVersionStatus',               'action' => 'run' ),
        array( 'name' => 'loop-nodes',                       'type' => 'loop',    'method' => 'loopNodeAssignment',             'action' => 'run' ),
        array( 'name' => 'publish-node',                     'type' => 'method',  'method' => 'publishNode',                    'action' => 'run' ),
        array( 'name' => 'set-version-published',            'type' => 'method',  'method' => 'setVersionStatus',               'action' => 'run' ),
        array( 'name' => 'set-object-published',             'type' => 'method',  'method' => 'setObjectStatusPublished',       'action' => 'run' ),
        array( 'name' => 'auto-review-hold',                 'type' => 'method',  'method' => 'autoReviewHold',                 'action' => 'skip',
               'reason' => 'an import reproduces the source as published; the content write tool calls the auto-hold itself after publish()' ),
        array( 'name' => 'publish-object-extension-handler', 'type' => 'method',  'method' => 'publishObjectExtensionHandler',  'action' => 'optional',
               'reason' => 'runs only with RunEditHandlers=true; extension edit handlers may index, mail or queue' ),
        array( 'name' => 'remove-old-nodes',                 'type' => 'method',  'method' => 'removeOldNodes',                 'action' => 'run' ),
        array( 'name' => 'attribute-publish-action',         'type' => 'method',  'method' => 'attributePublishAction',         'action' => 'run' ),
        array( 'name' => 'update-nontranslatable-attributes','type' => 'method',  'method' => 'updateNontranslatableAttributes','action' => 'run' ),
        array( 'name' => 'reset-nodeassignment-opcodes',     'type' => 'method',  'method' => 'resetNodeassignmentOpcodes',     'action' => 'run' ),
        array( 'name' => 'commit-transaction',               'type' => 'method',  'method' => 'commitTransaction',              'action' => 'run' ),
        array( 'name' => 'clear-object-view-cache',          'type' => 'method',  'method' => 'clearObjectViewCache',           'action' => 'skip',
               'reason' => 'caches are cleared once at the end of the import (step 8)' ),
        array( 'name' => 'generate-object-view-cache',       'type' => 'method',  'method' => 'generateObjectViewCache',        'action' => 'skip',
               'reason' => 'no view cache pre-generation during an import' ),
        array( 'name' => 'register-search-object',           'type' => 'method',  'method' => 'registerSearchObject',           'action' => 'skip',
               'reason' => 'step 8 queues every imported object in ezpending_actions once' ),
        array( 'name' => 'create-notification',              'type' => 'method',  'method' => 'createNotificationEvent',        'action' => 'skip',
               'reason' => 'an import must not notify anybody' ),
        array( 'name' => 'remove-temporary-drafts',          'type' => 'method',  'method' => 'removeTemporaryDrafts',          'action' => 'skip',
               'reason' => 'an imported object has no temporary drafts' ),
        array( 'name' => 'post_publish',                     'type' => 'trigger', 'method' => null,                             'action' => 'skip',
               'reason' => 'workflow triggers are never run by an import' ),
    );

    /** @var expMcpDatasetImportContext|null */
    private $context;

    public function __construct( ?expMcpDatasetImportContext $context = null )
    {
        $this->context = $context;
    }

    /**
     * The step names this publisher performs, in order (optional steps
     * included when $withOptional).
     *
     * @return string[]
     */
    public static function performedSteps( $withOptional = false )
    {
        $out = array();
        foreach ( self::STEPS as $step )
        {
            if ( $step['action'] === 'run' || ( $withOptional && $step['action'] === 'optional' ) )
            {
                $out[] = $step['name'];
            }
        }
        return $out;
    }

    /**
     * @return array name => reason, for every step left out (optional ones included)
     */
    public static function skippedSteps()
    {
        $out = array();
        foreach ( self::STEPS as $step )
        {
            if ( $step['action'] !== 'run' )
            {
                $out[$step['name']] = $step['reason'];
            }
        }
        return $out;
    }

    /**
     * Publishes version $versionNum of object $objectId.
     *
     * @param int $objectId
     * @param int $versionNum
     * @param array $timestamps optional 'published', 'modified' (unix time) to restore afterwards
     * @return array 'object_id', 'version', 'main_node_id', 'steps' (performed step names)
     * @throws RuntimeException when the object or version is missing or a step fails
     */
    public function publish( $objectId, $versionNum, array $timestamps = array() )
    {
        $objectId   = (int)$objectId;
        $versionNum = (int)$versionNum;

        $object = eZContentObject::fetch( $objectId );
        if ( !$object instanceof eZContentObject )
        {
            throw new RuntimeException( "Object {$objectId} does not exist." );
        }
        if ( !$object->version( $versionNum ) instanceof eZContentObjectVersion )
        {
            throw new RuntimeException( "Object {$objectId} has no version {$versionNum}." );
        }

        $runOptional = $this->context !== null && (bool)$this->context->option( 'RunEditHandlers', false );
        $db          = eZDB::instance();
        $performed   = array();
        $mainNodeId  = null;
        $open        = false;

        try
        {
            foreach ( self::STEPS as $step )
            {
                if ( $step['action'] === 'skip' || ( $step['action'] === 'optional' && !$runOptional ) )
                {
                    continue;
                }
                switch ( $step['name'] )
                {
                    case 'begin-transaction':
                        $db->begin();
                        $open = true;
                        break;

                    case 'set-version-pending':
                        eZContentOperationCollection::setVersionStatus( $objectId, $versionNum, eZContentObjectVersion::STATUS_PENDING );
                        break;

                    case 'update-section-id':
                        $this->assertNotCancelled( $step['name'], eZContentOperationCollection::updateSectionID( $objectId, $versionNum ) );
                        break;

                    case 'copy-translations':
                        $this->assertNotCancelled( $step['name'], eZContentOperationCollection::copyTranslations( $objectId, $versionNum ) );
                        break;

                    case 'set-version-archived':
                        // version false = the object's current version, as in the kernel
                        eZContentOperationCollection::setVersionStatus( $objectId, false, eZContentObjectVersion::STATUS_ARCHIVED );
                        break;

                    case 'loop-nodes':
                        $mainNodeId = $this->loopNodes( $objectId, $versionNum );
                        break;

                    case 'publish-node':
                        // performed inside loop-nodes, as the operation handler does
                        break;

                    case 'set-version-published':
                        eZContentOperationCollection::setVersionStatus( $objectId, $versionNum, eZContentObjectVersion::STATUS_PUBLISHED );
                        break;

                    case 'set-object-published':
                        eZContentOperationCollection::setObjectStatusPublished( $objectId, $versionNum );
                        break;

                    case 'publish-object-extension-handler':
                        $collection = new eZContentOperationCollection();
                        $collection->publishObjectExtensionHandler( $objectId, $versionNum );
                        break;

                    case 'remove-old-nodes':
                        eZContentOperationCollection::removeOldNodes( $objectId, $versionNum );
                        break;

                    case 'attribute-publish-action':
                        eZContentOperationCollection::attributePublishAction( $objectId, $versionNum );
                        break;

                    case 'update-nontranslatable-attributes':
                        eZContentOperationCollection::updateNontranslatableAttributes( $objectId, $versionNum );
                        break;

                    case 'reset-nodeassignment-opcodes':
                        eZContentOperationCollection::resetNodeassignmentOpcodes( $objectId, $versionNum );
                        break;

                    case 'commit-transaction':
                        $this->restoreTimestamps( $objectId, $timestamps );
                        $db->commit();
                        $open = false;
                        break;

                    default:
                        throw new LogicException( "Publisher step '{$step['name']}' has no implementation." );
                }
                $performed[] = $step['name'];
            }
        }
        catch ( Throwable $e )
        {
            if ( $open )
            {
                $db->rollback();
            }
            throw new RuntimeException( "Publishing object {$objectId} failed: " . $e->getMessage(), 0, $e );
        }

        eZContentObject::clearCache( array( $objectId ) );
        if ( $this->context !== null )
        {
            $this->context->count( 'objects_published' );
        }

        return array(
            'object_id'    => $objectId,
            'version'      => $versionNum,
            'main_node_id' => (int)$mainNodeId,
            'steps'        => $performed,
        );
    }

    /**
     * loopNodeAssignment() publishes the main assignment and returns the
     * others with the main node id; publishNode() is then called for each,
     * as the operation handler does for 'loop' bodies.
     *
     * @return int|null the main node id
     */
    private function loopNodes( $objectId, $versionNum )
    {
        $loop       = eZContentOperationCollection::loopNodeAssignment( $objectId, $versionNum );
        $parameters = isset( $loop['parameters'] ) ? $loop['parameters'] : array();
        foreach ( $parameters as $parameter )
        {
            eZContentOperationCollection::publishNode( $parameter['parent_node_id'], $objectId, $versionNum,
                                                       $parameter['main_node_id'] );
        }

        $object = eZContentObject::fetch( $objectId );
        $main   = $object instanceof eZContentObject ? $object->mainNode() : null;
        if ( !$main instanceof eZContentObjectTreeNode )
        {
            throw new RuntimeException( "Object {$objectId} has no main node after publishing its node assignments "
                                        . '(no is_main assignment, or its parent node is missing).' );
        }
        return (int)$main->attribute( 'node_id' );
    }

    private function restoreTimestamps( $objectId, array $timestamps )
    {
        $fields = array();
        $object = eZContentObject::fetch( $objectId );
        foreach ( array( 'published', 'modified' ) as $field )
        {
            if ( isset( $timestamps[$field] ) && (int)$timestamps[$field] > 0 )
            {
                $object->setAttribute( $field, (int)$timestamps[$field] );
                $fields[] = $field;
            }
        }
        if ( $fields )
        {
            $object->sync( $fields );
        }
    }

    private function assertNotCancelled( $step, $result )
    {
        if ( is_array( $result ) && isset( $result['status'] )
             && $result['status'] === eZModuleOperationInfo::STATUS_CANCELLED )
        {
            throw new RuntimeException( "Kernel step '{$step}' cancelled the publish." );
        }
    }
}
