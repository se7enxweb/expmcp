<?php
/**
 * exp_trash — lists, restores and purges trashed content.
 *
 * This is the recovery path for exp_content_write's delete, which defaults to
 * moving to trash. Listing is read-only and always available; restoring and
 * purging change content and therefore sit behind the write gate.
 *
 * The restore sequence follows kernel/content/restore.php: reassign the
 * version to a parent node, put object and version back into draft, restore
 * the attributes, republish through the operation handler, then drop the trash
 * entry. Doing less than that leaves an object that exists but is not reachable.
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
        parent::__construct( $security, $logger, $siteAccess, $ini );
        $this->guardian = $guardian;
    }

    public static function description()
    {
        return 'Lists trashed content, and restores or purges it. "list" is read-only. "restore" puts '
             . 'an object back into the tree — give "parent_node_id" to choose where, otherwise its '
             . 'original parent is used. "purge" deletes permanently and cannot be undone, so it '
             . 'requires "confirm": true. Restore and purge need write access.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array(
                    'type'        => 'string',
                    'enum'        => array( 'list', 'restore', 'purge' ),
                    'description' => 'Defaults to "list".',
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
                'limit'  => array( 'type' => 'integer', 'description' => 'list: maximum rows.' ),
                'offset' => array( 'type' => 'integer', 'description' => 'list: rows to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $object_id = null, $parent_node_id = null, $confirm = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $object_id, $parent_node_id, $confirm, $limit, $offset ) {
            $action = $action === null ? 'list' : (string)$action;

            try
            {
                switch ( $action )
                {
                    case 'list':
                        return $this->listTrash( $limit, $offset );

                    case 'restore':
                        $this->assertWritable( 'restore' );

                        return $this->restore( $object_id, $parent_node_id );

                    case 'purge':
                        $this->assertWritable( 'purge' );

                        return $this->purge( $object_id, $confirm );

                    default:
                        return array( 'error' => "Unknown action '{$action}'. Use list, restore or purge." );
                }
            }
            catch ( RuntimeException $e )
            {
                return array( 'error' => $e->getMessage() );
            }
        } );
    }

    /**
     * @throws RuntimeException when the server is read-only.
     */
    private function assertWritable( $action )
    {
        if ( $this->guardian instanceof expMcpWriteGuard )
        {
            return;
        }

        throw new RuntimeException( sprintf(
            "'%s' needs write access, which is off: %s.",
            $action,
            implode( '; ', $this->security->writeBlockedReasons() )
        ) );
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

        $name = (string)$trashNode->attribute( 'name' );

        if ( $confirm !== true )
        {
            return array(
                'action'    => 'purge',
                'object_id' => $objectId,
                'name'      => $name,
                'performed' => false,
                'error'     => "Purging object {$objectId} ('{$name}') is irreversible. Repeat the call "
                             . 'with "confirm": true to proceed.',
            );
        }

        $object = eZContentObject::fetch( $objectId );
        if ( $object instanceof eZContentObject )
        {
            $this->guardian->assertCan( $object, 'remove' );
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
}
