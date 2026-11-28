<?php
/**
 * exp_trash and exp_trash_write — trashed content.
 *
 * exp_trash lists the trash and is read-only. exp_trash_write restores and
 * purges; it changes content and is therefore registered only behind the
 * write gate. Up to 0.3.1 both were one tool whose write actions refused
 * themselves on a read-only server; a client could not tell from the tool
 * list which calls would change something.
 *
 * This is the recovery path for exp_content_write's delete, which defaults to
 * moving to trash.
 *
 * The restore sequence follows kernel/content/restore.php: check that the
 * write account may create the object's class below the target node, reassign
 * the version to that parent node, put object and version back into draft,
 * restore the attributes, republish through the operation handler, then drop
 * the trash entry. Doing less than that leaves an object that exists but is
 * not reachable.
 */
class expMcpTrashTool extends expMcpToolBase
{
    /** @var expMcpWriteGuard|null Null on a read-only server. */
    private $guardian;

    public function __construct(
        expMcpSecurity $security,
        Psr\Log\LoggerInterface $logger,
        $siteAccess,
        eZINI $ini,
        ?expMcpWriteGuard $guardian = null
    ) {
        parent::__construct( $security, $logger, $siteAccess, $ini, $guardian );
        $this->guardian = $guardian;
    }

    public static function description()
    {
        return 'Lists trashed content: object id, name, class and the node it was deleted from, paged '
             . 'with "limit"/"offset". Read-only. Restoring and purging is exp_trash_write, which '
             . 'exists only on a server with write access.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array(
                    'type'        => 'string',
                    'enum'        => array( 'list' ),
                    'description' => 'Always "list" (the default).',
                ),
                'limit'  => array( 'type' => 'integer', 'description' => 'Maximum rows.' ),
                'offset' => array( 'type' => 'integer', 'description' => 'Rows to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public static function writeDescription()
    {
        return 'Restores or purges trashed content. "restore" puts an object back into the tree -- give '
             . '"parent_node_id" to choose where, otherwise its original parent is used; the write account '
             . 'needs content/restore on the object and content/create for its class below that node. '
             . '"purge" deletes one object permanently and cannot be undone, so it requires "confirm": true. '
             . '"purge_all" empties the whole trash in batches; it needs the content/cleantrash policy and '
             . '"confirm_objects" equal to the number of trashed objects (a call without it reports the '
             . 'number). exp_trash lists what is there.';
    }

    public static function writeInputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array(
                    'type'        => 'string',
                    'enum'        => array( 'restore', 'purge', 'purge_all' ),
                    'description' => 'restore, purge or purge_all.',
                ),
                'object_id' => array(
                    'type'        => 'integer',
                    'description' => 'restore/purge: the trashed content object.',
                ),
                'parent_node_id' => array(
                    'type'        => 'integer',
                    'description' => 'restore: node to restore below. Defaults to the original parent.',
                ),
                'confirm' => array(
                    'type'        => 'boolean',
                    'description' => 'purge: must be true. Purging is irreversible.',
                ),
                'confirm_objects' => array(
                    'type'        => 'integer',
                    'description' => 'purge_all: the number of objects in the trash, as reported by a call without it.',
                ),
            ),
            'required'             => array( 'action' ),
            'additionalProperties' => false,
        );
    }

    /**
     * exp_trash: the listing.
     */
    public function run( $action = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $limit, $offset ) {
            $action = $action === null ? 'list' : (string)$action;
            if ( $action !== 'list' )
            {
                return array(
                    'error' => "exp_trash only lists the trash. '{$action}' is an action of exp_trash_write.",
                    'hint'  => 'exp_trash_write is registered only on a server with write access.',
                );
            }

            return $this->listTrash( $limit, $offset );
        } );
    }

    /**
     * exp_trash_write: restore, purge, purge_all.
     */
    public function runWrite( $action, $object_id = null, $parent_node_id = null, $confirm = null, $confirm_objects = null )
    {
        return $this->guard( function () use ( $action, $object_id, $parent_node_id, $confirm, $confirm_objects ) {
            $action = (string)$action;

            try
            {
                switch ( $action )
                {
                    case 'restore':
                        $this->assertWritable( 'restore' );

                        return $this->restore( $object_id, $parent_node_id );

                    case 'purge':
                        $this->assertWritable( 'purge' );

                        return $this->purge( $object_id, $confirm );

                    case 'purge_all':
                        $this->assertWritable( 'purge_all' );

                        return $this->purgeAll( $confirm_objects );

                    default:
                        return array( 'error' => "Unknown action '{$action}'. Use restore, purge or purge_all." );
                }
            }
            catch ( RuntimeException $e )
            {
                return array( 'error' => $e->getMessage() );
            }
        } );
    }

    private function listTrash( $limit, $offset )
    {
        $limit  = $this->clampLimit( $limit );
        $offset = max( 0, (int)$offset );

        $nodes = eZContentObjectTrashNode::trashList( array( 'Limit' => $limit, 'Offset' => $offset ) );
        $total = (int)eZContentObjectTrashNode::trashListCount( array() );

        $rows = array();
        foreach ( is_array( $nodes ) ? $nodes : array() as $node )
        {
            if ( !$node instanceof eZContentObjectTrashNode )
            {
                continue;
            }

            $object = $node->attribute( 'object' );

            $rows[] = array(
                'object_id'        => $object instanceof eZContentObject ? (int)$object->attribute( 'id' ) : null,
                'name'             => (string)$node->attribute( 'name' ),
                'class_identifier' => $object instanceof eZContentObject
                    ? (string)$object->attribute( 'class_identifier' )
                    : null,
                'original_parent_node_id' => (int)$node->attribute( 'parent_node_id' ),
            );
        }

        return array(
            'total'    => $total,
            'returned' => count( $rows ),
            'offset'   => $offset,
            'has_more' => ( $offset + count( $rows ) ) < $total,
            'items'    => $rows,
        );
    }

    private function restore( $objectId, $parentNodeId )
    {
        if ( $objectId === null )
        {
            return array( 'error' => 'restore requires "object_id". Use action "list" to find it.' );
        }

        $objectId  = (int)$objectId;
        $trashNode = eZContentObjectTrashNode::fetchByContentObjectID( $objectId );

        if ( !$trashNode instanceof eZContentObjectTrashNode )
        {
            return array( 'error' => "Object {$objectId} is not in the trash." );
        }

        $object = eZContentObject::fetch( $objectId );
        if ( !$object instanceof eZContentObject )
        {
            return array( 'error' => "Object {$objectId} no longer exists." );
        }

        $this->guardian->assertCan( $object, 'restore' );

        $target = $parentNodeId === null
            ? (int)$trashNode->attribute( 'parent_node_id' )
            : (int)$parentNodeId;

        $parent = eZContentObjectTreeNode::fetch( $target );
        if ( !$parent instanceof eZContentObjectTreeNode )
        {
            return array(
                'error' => "Target parent node {$target} does not exist."
                         . ( $parentNodeId === null ? ' The original parent is gone; pass "parent_node_id".' : '' ),
            );
        }

        // kernel/content/restore.php lets a user restore only below a node
        // where he may create the object's class; content/restore alone is
        // not enough.
        $class = $object->contentClass();
        if ( !$class instanceof eZContentClass )
        {
            return array( 'error' => "The class of object {$objectId} no longer exists." );
        }
        $this->guardian->assertCanCreate( $parent, $class );

        $version = $object->version( (int)$object->attribute( 'current_version' ) );
        if ( !$version instanceof eZContentObjectVersion )
        {
            return array( 'error' => "Object {$objectId} has no usable version to restore." );
        }

        // Existing assignments point at the location the object was deleted
        // from; they have to go before the new one is added, or the object
        // comes back in two places.
        foreach ( $version->attribute( 'node_assignments' ) as $assignment )
        {
            $assignment->purge();
        }
        $version->assignToNode( $target, true );

        $object->setAttribute( 'status', eZContentObject::STATUS_DRAFT );
        $object->store();
        $version->setAttribute( 'status', eZContentObjectVersion::STATUS_DRAFT );
        $version->store();
        $object->restoreObjectAttributes();

        $operationResult = eZOperationHandler::execute( 'content', 'publish', array(
            'object_id' => $objectId,
            'version'   => (int)$version->attribute( 'version' ),
        ) );

        $status = is_array( $operationResult ) ? ( $operationResult['status'] ?? null ) : null;
        if ( $status !== null && $status !== eZModuleOperationInfo::STATUS_CONTINUE )
        {
            return array(
                'error' => 'Republishing was halted or cancelled by a workflow; the object stays in the trash.',
                'status' => $status,
            );
        }

        eZContentObjectTrashNode::purgeForObject( $objectId );

        $restored = eZContentObject::fetch( $objectId );
        $nodeId   = $restored instanceof eZContentObject ? (int)$restored->attribute( 'main_node_id' ) : null;

        $this->guardian->audit( 'trash.restore', array(
            'object_id'      => $objectId,
            'parent_node_id' => $target,
            'node_id'        => $nodeId,
        ) );
        $this->guardian->invalidate( array( $objectId ) );

        return array(
            'action'         => 'restore',
            'object_id'      => $objectId,
            'node_id'        => $nodeId,
            'parent_node_id' => $target,
            'name'           => $restored instanceof eZContentObject ? (string)$restored->attribute( 'name' ) : null,
            'performed'      => true,
        );
    }

    private function purge( $objectId, $confirm )
    {
        if ( $objectId === null )
        {
            return array( 'error' => 'purge requires "object_id".' );
        }

        $objectId  = (int)$objectId;
        $trashNode = eZContentObjectTrashNode::fetchByContentObjectID( $objectId );

        if ( !$trashNode instanceof eZContentObjectTrashNode )
        {
            return array( 'error' => "Object {$objectId} is not in the trash." );
        }

        // The permission is checked before anything else, the confirmation
        // preview included, and it fails closed: content/remove on the
        // object, or -- when only the trash row is left and the object
        // cannot be loaded -- content/cleantrash, the policy that empties
        // the trash. Before, a trash row without its object was purged with
        // no check at all.
        $object = eZContentObject::fetch( $objectId );
        if ( $object instanceof eZContentObject )
        {
            $this->guardian->assertCan( $object, 'remove' );
        }
        else
        {
            $this->guardian->assertPolicy( 'content', 'cleantrash' );
        }

        $name = (string)$trashNode->attribute( 'name' );

        if ( $confirm !== true )
        {
            return array(
                'action'    => 'purge',
                'object_id' => $objectId,
                'name'      => $name,
                'performed' => false,
                'confirmation_required' => true,
                'message'   => "Purging object {$objectId} ('{$name}') is irreversible. Repeat the call "
                             . 'with "confirm": true to proceed.',
            );
        }

        if ( $object instanceof eZContentObject )
        {
            $object->purge();
        }

        eZContentObjectTrashNode::purgeForObject( $objectId );

        $this->guardian->audit( 'trash.purge', array( 'object_id' => $objectId, 'name' => $name ) );

        return array(
            'action'    => 'purge',
            'object_id' => $objectId,
            'name'      => $name,
            'performed' => true,
        );
    }

    /**
     * Empties the trash in batches, as bin/php/trashpurge.php and the trash
     * view's Empty button do (Exponential\Service\Trash::purgeInBatches():
     * each batch one transaction). The count the caller confirms has to be
     * the current count: a trash that changed since is not emptied blind.
     */
    private function purgeAll( $confirmObjects )
    {
        $this->guardian->assertPolicy( 'content', 'cleantrash' );

        $count = (int)eZContentObjectTrashNode::trashListCount();
        if ( $count === 0 )
        {
            return array( 'action' => 'purge_all', 'trashed_objects' => 0, 'performed' => false, 'note' => 'The trash is empty.' );
        }
        if ( $confirmObjects === null || (int)$confirmObjects !== $count )
        {
            return array(
                'action'          => 'purge_all',
                'trashed_objects' => $count,
                'performed'       => false,
                'confirmation_required' => true,
                'message'         => sprintf( 'Emptying the trash deletes %d object(s) permanently. Repeat the call with "confirm_objects": %d.', $count, $count ),
            );
        }

        $service = expMcpBootstrap::rootDir() . '/kernel/private/classes/services/trash.php';
        if ( !class_exists( 'Exponential\\Service\\Trash' ) && is_file( $service ) )
        {
            require_once $service;
        }

        if ( class_exists( 'Exponential\\Service\\Trash' ) )
        {
            $result = \Exponential\Service\Trash::purgeInBatches( 50, 0, null );
            $purged = (int)( $result['purged'] ?? 0 );
            $ok     = (bool)( $result['ok'] ?? false );
        }
        else
        {
            // Older kernels: the same loop, a batch at a time.
            $purged = 0;
            $ok     = true;
            while ( $purged <= $count && ( $batch = eZContentObjectTrashNode::trashList( array( 'Limit' => 50, 'Offset' => 0 ), false ) ) )
            {
                $purged += expMcpDatasetImportGuard::transactionWithExceptions( eZDB::instance(), static function () use ( $batch )
                {
                    $done = 0;
                    foreach ( $batch as $trashNode )
                    {
                        $object = $trashNode->attribute( 'object' );
                        if ( $object instanceof eZContentObject )
                        {
                            $object->purge();
                        }
                        eZContentObjectTrashNode::purgeForObject( (int)$trashNode->attribute( 'contentobject_id' ) );
                        $done++;
                    }

                    return $done;
                } );
            }
        }

        $this->guardian->audit( 'trash.purge_all', array( 'confirmed' => $count, 'purged' => $purged, 'ok' => $ok ) );

        return array(
            'action'          => 'purge_all',
            'performed'       => $ok,
            'purged'          => $purged,
            'trashed_objects' => (int)eZContentObjectTrashNode::trashListCount(),
        );
    }
}
