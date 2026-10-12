<?php
/**
 * exp_location_write — where content sits in the tree: move, copy, add and
 * remove locations, choose the main location, hide and reveal, swap, and
 * the order of children (priority, sort).
 *
 * Each action checks the write account's rights the way the matching kernel
 * view does (content/move, content/copy, content/action for locations,
 * content/hide, content/swap, content/action for sorting and priorities) and
 * runs through the content operations, so workflows, caches, the search
 * index and the audit trail see the same as for a change in the admin.
 *
 * Moves, subtree copies and hide/reveal touch every node below the one
 * named. Above one node they need "confirm_nodes" equal to that count, and
 * from content.ini [ContentJobSettings] SynchronousLimit nodes on they run
 * as a background content job (the answer carries its job_id).
 */
class expMcpLocationWriteTool extends expMcpToolBase
{
    const ACTIONS = array( 'move', 'copy', 'add_location', 'remove_location', 'set_main', 'hide', 'unhide', 'swap',
                           'set_priority', 'set_sort' );

    const SORT_FIELDS = array( 'path', 'published', 'modified', 'section', 'depth', 'class_identifier', 'class_name',
                               'priority', 'name', 'modified_subnode', 'node_id', 'contentobject_id' );

    public static function description()
    {
        return 'Changes where content sits in the tree. WRITES TO THE CMS. Actions: "move" (node_id under '
             . 'target_node_id), "copy" (node_id below target_node_id; "subtree": true copies its descendants '
             . 'too), "add_location" (another location of the object of node_id, below target_node_id), '
             . '"remove_location" (node_id, a location without children that is not the object\'s last), '
             . '"set_main" (node_id becomes its object\'s main location), "hide" / "unhide" (node_id and its '
             . 'subtree), "swap" (node_id with other_node_id), "set_priority" (node_id, priority) and '
             . '"set_sort" (how the children of node_id are sorted: sort_field, sort_order). Operations on a '
             . 'subtree of more than one node need "confirm_nodes" equal to its size (a call without it '
             . 'reports the size); from content.ini [ContentJobSettings] SynchronousLimit nodes on they run '
             . 'as a background job ("mode" auto|now|job) and answer with a job_id for exp_content_job. '
             . 'Runs as the write account and is refused where it lacks the right.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'         => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Operation to perform.' ),
                'node_id'        => array( 'type' => 'integer', 'description' => 'The node acted on.' ),
                'target_node_id' => array( 'type' => 'integer', 'description' => 'move/copy/add_location: the new parent node.' ),
                'other_node_id'  => array( 'type' => 'integer', 'description' => 'swap: the node to swap with.' ),
                'subtree'        => array( 'type' => 'boolean', 'description' => 'copy: also copy every descendant (default false: the node alone).' ),
                'priority'       => array( 'type' => 'integer', 'minimum' => -2147483648, 'maximum' => 2147483647, 'description' => 'set_priority: the new priority.' ),
                'sort_field'     => array( 'type' => 'string', 'enum' => self::SORT_FIELDS, 'description' => 'set_sort: field the children are sorted by.' ),
                'sort_order'     => array( 'type' => 'string', 'enum' => array( 'asc', 'desc' ), 'description' => 'set_sort: asc (default) or desc.' ),
                'confirm_nodes'  => array( 'type' => 'integer', 'description' => 'move/copy subtree/hide/unhide: the number of nodes affected, as reported by a call without it.' ),
                'mode'           => array( 'type' => 'string', 'enum' => array( 'auto', 'now', 'job' ),
                                           'description' => 'auto (default): a background job from SynchronousLimit nodes on; now: in this call; job: always a job.' ),
            ),
            'required'             => array( 'action' ),
            'additionalProperties' => false,
        );
    }

    public function run( $action, $node_id = null, $target_node_id = null, $other_node_id = null, $subtree = null,
                         $priority = null, $sort_field = null, $sort_order = null, $confirm_nodes = null, $mode = null )
    {
        return $this->guard( function () use ( $action, $node_id, $target_node_id, $other_node_id, $subtree, $priority,
                                               $sort_field, $sort_order, $confirm_nodes, $mode ) {
            try
            {
                $this->assertWritable( (string)$action );
                if ( !in_array( $action, self::ACTIONS, true ) )
                {
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
                }
                $node = $this->node( $node_id, 'node_id' );

                switch ( $action )
                {
                    case 'move':
                        return $this->move( $node, $target_node_id, $confirm_nodes, $mode );
                    case 'copy':
                        return $this->copy( $node, $target_node_id, (bool)$subtree, $confirm_nodes, $mode );
                    case 'add_location':
                        return $this->addLocation( $node, $target_node_id );
                    case 'remove_location':
                        return $this->removeLocation( $node );
                    case 'set_main':
                        return $this->setMain( $node );
                    case 'hide':
                    case 'unhide':
                        return $this->visibility( $node, $action === 'hide', $confirm_nodes, $mode );
                    case 'swap':
                        return $this->swap( $node, $other_node_id );
                    case 'set_priority':
                        return $this->setPriority( $node, $priority );
                    case 'set_sort':
                        return $this->setSort( $node, $sort_field, $sort_order );
                }
            }
            catch ( RuntimeException $e )
            {
                return array( 'action' => (string)$action, 'performed' => false, 'error' => $e->getMessage() );
            }

            return array( 'error' => 'Unreachable.' );
        } );
    }

    // ── actions ──────────────────────────────────────────────────────────────

    private function move( eZContentObjectTreeNode $node, $targetId, $confirm, $mode )
    {
        $target = $this->node( $targetId, 'target_node_id' );
        $this->writeGuard->assertNotWriteAccount( (int)$node->attribute( 'contentobject_id' ), 'moves', true );
        $this->writeGuard->assertCanNode( $node, 'moveFrom' );
        $this->assertCanPlace( $target, $node );
        $this->assertNotInside( $node, $target, 'moved' );
        if ( (int)$node->attribute( 'parent_node_id' ) === (int)$target->attribute( 'node_id' ) )
        {
            throw new RuntimeException( 'The node is under that parent already.' );
        }
        if ( (int)$node->attribute( 'depth' ) <= 1 )
        {
            throw new RuntimeException( 'A top level node cannot be moved.' );
        }

        $size = expMcpContentJobTool::subtreeSize( $node );
        $refused = $this->confirmNodes( 'move', $node, $size, $confirm );
        if ( $refused !== null )
        {
            return $refused;
        }

        $nodeId   = (int)$node->attribute( 'node_id' );
        $objectId = (int)$node->attribute( 'contentobject_id' );
        $targetNodeId = (int)$target->attribute( 'node_id' );

        $result = expMcpContentJobTool::runOrJob( 'move',
            array( 'node_id' => $nodeId, 'new_parent_node_id' => $targetNodeId, 'object_id' => $objectId ),
            $mode, $this->writeGuard->user(),
            function () use ( $nodeId, $objectId, $targetNodeId ) {
                self::operation( 'move', array( 'node_id' => $nodeId, 'object_id' => $objectId, 'new_parent_node_id' => $targetNodeId ),
                    static function () use ( $nodeId, $objectId, $targetNodeId ) {
                        return eZContentOperationCollection::moveNode( $nodeId, $objectId, $targetNodeId );
                    } );
                $moved = eZContentObjectTreeNode::fetch( $nodeId );
                if ( !$moved || (int)$moved->attribute( 'parent_node_id' ) !== $targetNodeId )
                {
                    throw new RuntimeException( 'The kernel did not move the node (a workflow may have stopped it).' );
                }

                return array( 'performed' => true, 'node' => self::row( $moved ) );
            } );

        return $this->finish( 'move', $result, array( $objectId ),
            array( 'node_id' => $nodeId, 'target_node_id' => $targetNodeId, 'nodes' => $size ) );
    }

    private function copy( eZContentObjectTreeNode $node, $targetId, $subtree, $confirm, $mode )
    {
        $target = $this->node( $targetId, 'target_node_id' );
        $this->writeGuard->assertCanNode( $node, 'read' );
        $this->assertCanPlace( $target, $node );
        $this->assertNotInside( $node, $target, 'copied' );

        $nodeId       = (int)$node->attribute( 'node_id' );
        $objectId     = (int)$node->attribute( 'contentobject_id' );
        $targetNodeId = (int)$target->attribute( 'node_id' );

        if ( !$subtree )
        {
            // One object: kernel/content/copy.php, through the operation the
            // copy view ends in (eZContentObjectTreeNodeOperations::copy).
            $result = eZContentOperationCollection::copyNode( $nodeId, $objectId, $targetNodeId );
            if ( !$result )
            {
                throw new RuntimeException( 'The copy failed.' );
            }
            $new = self::newestChild( $targetNodeId );

            return $this->finish( 'copy', array( 'mode' => 'now', 'performed' => true, 'node' => $new ? self::row( $new ) : null ),
                array( $objectId ), array( 'node_id' => $nodeId, 'target_node_id' => $targetNodeId, 'subtree' => false ) );
        }

        $size = expMcpContentJobTool::subtreeSize( $node );
        $refused = $this->confirmNodes( 'copy', $node, $size, $confirm );
        if ( $refused !== null )
        {
            return $refused;
        }
        $allVersions = eZINI::instance( 'content.ini' )->variable( 'CopySettings', 'CopyVersions' ) === 'enabled';
        $result = expMcpContentJobTool::runOrJob( 'copy',
            array( 'source_node_id' => $nodeId, 'destination_node_id' => $targetNodeId, 'all_versions' => $allVersions,
                   'keep_creator' => false, 'keep_time' => false ),
            $mode, $this->writeGuard->user(),
            static function () use ( $nodeId, $targetNodeId, $allVersions ) {
                $notifications = array();
                eZContentObjectTreeNodeOperations::copySubtree( $nodeId, $targetNodeId, $notifications, $allVersions, false, false );
                if ( empty( $notifications['Result'] ) )
                {
                    throw new RuntimeException( 'The copy failed: ' . implode( '; ', (array)( $notifications['Errors'] ?? array() ) ) );
                }
                $new = self::newestChild( $targetNodeId );

                return array( 'performed' => true, 'node' => $new ? self::row( $new ) : null );
            } );

        return $this->finish( 'copy', $result, array( $objectId ),
            array( 'node_id' => $nodeId, 'target_node_id' => $targetNodeId, 'subtree' => true, 'nodes' => $size ) );
    }

    private function addLocation( eZContentObjectTreeNode $node, $targetId )
    {
        $target = $this->node( $targetId, 'target_node_id' );
        $object = $node->object();
        $this->writeGuard->assertNotWriteAccount( (int)$object->attribute( 'id' ), 'adds locations to', true );
        $this->assertLocationRight( $object );
        $this->assertCanPlace( $target, $node );
        foreach ( $object->assignedNodes() as $assigned )
        {
            if ( (int)$assigned->attribute( 'parent_node_id' ) === (int)$target->attribute( 'node_id' ) )
            {
                throw new RuntimeException( 'The object has a location below that node already.' );
            }
        }
        foreach ( $object->assignedNodes() as $assigned )
        {
            $this->assertNotInside( $assigned, $target, 'placed' );
        }

        $nodeId       = (int)$node->attribute( 'node_id' );
        $objectId     = (int)$object->attribute( 'id' );
        $targetNodeId = (int)$target->attribute( 'node_id' );
        self::operation( 'addlocation', array( 'node_id' => $nodeId, 'object_id' => $objectId, 'select_node_id_array' => array( $targetNodeId ) ),
            static function () use ( $nodeId, $objectId, $targetNodeId ) {
                return eZContentOperationCollection::addAssignment( $nodeId, $objectId, array( $targetNodeId ) );
            } );
        $new = null;
        foreach ( eZContentObject::fetch( $objectId )->assignedNodes() as $assigned )
        {
            if ( (int)$assigned->attribute( 'parent_node_id' ) === $targetNodeId )
            {
                $new = $assigned;
            }
        }
        if ( !$new )
        {
            throw new RuntimeException( 'The kernel did not add the location.' );
        }

        return $this->finish( 'add_location', array( 'mode' => 'now', 'performed' => true, 'node' => self::row( $new ) ),
            array( $objectId ), array( 'object_id' => $objectId, 'target_node_id' => $targetNodeId, 'new_node_id' => (int)$new->attribute( 'node_id' ) ) );
    }

    private function removeLocation( eZContentObjectTreeNode $node )
    {
        $object = $node->object();
        $this->writeGuard->assertNotWriteAccount( (int)$object->attribute( 'id' ), 'removes locations of', true );
        $this->assertLocationRight( $object );
        $this->writeGuard->activate();
        if ( !$node->canRemove() && !$node->canRemoveLocation() )
        {
            throw new RuntimeException( sprintf( "The write account '%s' may not remove the location %d.", $this->writeGuard->login(), (int)$node->attribute( 'node_id' ) ) );
        }
        if ( count( $object->assignedNodes( false ) ) <= 1 )
        {
            throw new RuntimeException( 'This is the last location of its object: remove the object instead (exp_content_write delete).' );
        }
        if ( (int)$node->childrenCount( false ) > 0 )
        {
            throw new RuntimeException( 'The location has children: move them first, or remove the subtree with exp_content_write delete.' );
        }

        $nodeId   = (int)$node->attribute( 'node_id' );
        $objectId = (int)$object->attribute( 'id' );
        self::operation( 'removelocation', array( 'node_list' => array( $nodeId ) ),
            static function () use ( $nodeId ) { return eZContentOperationCollection::removeNodes( array( $nodeId ) ); } );
        if ( eZContentObjectTreeNode::fetch( $nodeId ) )
        {
            throw new RuntimeException( 'The kernel did not remove the location.' );
        }
        $object = eZContentObject::fetch( $objectId );

        return $this->finish( 'remove_location', array( 'mode' => 'now', 'performed' => true, 'removed_node_id' => $nodeId,
                                                         'main_node_id' => (int)$object->attribute( 'main_node_id' ) ),
            array( $objectId ), array( 'node_id' => $nodeId, 'object_id' => $objectId ) );
    }

    private function setMain( eZContentObjectTreeNode $node )
    {
        $object = $node->object();
        $this->writeGuard->assertCan( $object, 'edit' );
        $nodeId   = (int)$node->attribute( 'node_id' );
        $objectId = (int)$object->attribute( 'id' );
        if ( (int)$object->attribute( 'main_node_id' ) === $nodeId )
        {
            throw new RuntimeException( 'The node is the main location already.' );
        }
        $parentId = (int)$node->attribute( 'parent_node_id' );
        self::operation( 'updatemainassignment', array( 'main_assignment_id' => $nodeId, 'object_id' => $objectId, 'main_assignment_parent_id' => $parentId ),
            static function () use ( $nodeId, $objectId, $parentId ) {
                return eZContentOperationCollection::updateMainAssignment( $nodeId, $objectId, $parentId );
            } );
        eZContentObject::clearCache( array( $objectId ) );

        return $this->finish( 'set_main', array( 'mode' => 'now', 'performed' => true,
                                                  'main_node_id' => (int)eZContentObject::fetch( $objectId )->attribute( 'main_node_id' ) ),
            array( $objectId ), array( 'node_id' => $nodeId, 'object_id' => $objectId ) );
    }

    private function visibility( eZContentObjectTreeNode $node, $hide, $confirm, $mode )
    {
        $this->writeGuard->assertCanNode( $node, 'hide' );
        if ( (bool)$node->attribute( 'is_hidden' ) === $hide )
        {
            throw new RuntimeException( $hide ? 'The node is hidden already.' : 'The node is not hidden.' );
        }
        $action = $hide ? 'hide' : 'unhide';
        $size   = expMcpContentJobTool::subtreeSize( $node );
        $refused = $this->confirmNodes( $action, $node, $size, $confirm );
        if ( $refused !== null )
        {
            return $refused;
        }

        $nodeId   = (int)$node->attribute( 'node_id' );
        $objectId = (int)$node->attribute( 'contentobject_id' );
        $result = expMcpContentJobTool::runOrJob( $hide ? 'hide' : 'reveal', array( 'node_id' => $nodeId ), $mode, $this->writeGuard->user(),
            static function () use ( $nodeId ) {
                // content/hide: one operation toggles the state.
                self::operation( 'hide', array( 'node_id' => $nodeId ),
                    static function () use ( $nodeId ) { return eZContentOperationCollection::changeHideStatus( $nodeId ); } );

                return array( 'performed' => true, 'node' => self::row( eZContentObjectTreeNode::fetch( $nodeId ) ) );
            } );

        return $this->finish( $action, $result, array( $objectId ), array( 'node_id' => $nodeId, 'nodes' => $size ) );
    }

    private function swap( eZContentObjectTreeNode $node, $otherId )
    {
        $other = $this->node( $otherId, 'other_node_id' );
        $this->writeGuard->assertNotWriteAccount( (int)$node->attribute( 'contentobject_id' ), 'swaps', true );
        $this->writeGuard->assertNotWriteAccount( (int)$other->attribute( 'contentobject_id' ), 'swaps', true );
        $this->writeGuard->assertCanNode( $node, 'swap' );
        $this->writeGuard->assertCanNode( $other, 'swap' );
        $a = (int)$node->attribute( 'node_id' );
        $b = (int)$other->attribute( 'node_id' );
        if ( $a === $b )
        {
            throw new RuntimeException( 'A node cannot be swapped with itself.' );
        }
        if ( in_array( $a, array_map( 'intval', $other->pathArray() ), true ) || in_array( $b, array_map( 'intval', $node->pathArray() ), true ) )
        {
            throw new RuntimeException( 'A node cannot be swapped with one of its own ancestors or descendants.' );
        }
        $objects = array( (int)$node->attribute( 'contentobject_id' ), (int)$other->attribute( 'contentobject_id' ) );
        self::operation( 'swap', array( 'node_id' => $a, 'selected_node_id' => $b, 'node_id_list' => array( $a, $b ) ),
            static function () use ( $a, $b ) { return eZContentOperationCollection::swapNode( $a, $b, array( $a, $b ) ); } );

        return $this->finish( 'swap', array( 'mode' => 'now', 'performed' => true,
                                              'nodes' => array( self::row( eZContentObjectTreeNode::fetch( $a ) ), self::row( eZContentObjectTreeNode::fetch( $b ) ) ) ),
            $objects, array( 'node_id' => $a, 'other_node_id' => $b ) );
    }

    private function setPriority( eZContentObjectTreeNode $node, $priority )
    {
        if ( $priority === null )
        {
            throw new RuntimeException( 'set_priority requires "priority".' );
        }
        // content/action UpdatePriorityButton: priorities are a property of
        // the parent's list of children, so edit on the parent node.
        $parentNode = $this->node( (int)$node->attribute( 'parent_node_id' ), 'parent of node_id' );
        $this->writeGuard->assertCanNode( $parentNode, 'edit' );
        $id     = (int)$node->attribute( 'node_id' );
        $parent = (int)$node->attribute( 'parent_node_id' );
        $prio   = (int)$priority;
        self::operation( 'updatepriority', array( 'node_id' => $parent, 'priority' => array( $prio ), 'priority_id' => array( $id ) ),
            static function () use ( $parent, $prio, $id ) { return eZContentOperationCollection::updatePriority( $parent, array( $prio ), array( $id ) ); } );

        return $this->finish( 'set_priority', array( 'mode' => 'now', 'performed' => true, 'node' => self::row( eZContentObjectTreeNode::fetch( $id ) ) ),
            array( (int)$node->attribute( 'contentobject_id' ) ), array( 'node_id' => $id, 'priority' => $prio ) );
    }

    private function setSort( eZContentObjectTreeNode $node, $field, $order )
    {
        if ( $field === null || !in_array( (string)$field, self::SORT_FIELDS, true ) )
        {
            throw new RuntimeException( 'set_sort requires "sort_field", one of ' . implode( ', ', self::SORT_FIELDS ) . '.' );
        }
        $order = $order === null ? 'asc' : (string)$order;
        if ( !in_array( $order, array( 'asc', 'desc' ), true ) )
        {
            throw new RuntimeException( '"sort_order" is asc or desc.' );
        }
        $this->writeGuard->assertCanNode( $node, 'edit' );
        $id      = (int)$node->attribute( 'node_id' );
        $fieldId = (int)eZContentObjectTreeNode::sortFieldID( (string)$field );
        $dir     = $order === 'asc' ? 1 : 0;
        self::operation( 'sort', array( 'node_id' => $id, 'sorting_field' => $fieldId, 'sorting_order' => $dir ),
            static function () use ( $id, $fieldId, $dir ) { return eZContentOperationCollection::changeSortOrder( $id, $fieldId, $dir ); } );
        $fresh = eZContentObjectTreeNode::fetch( $id );

        return $this->finish( 'set_sort', array( 'mode' => 'now', 'performed' => true, 'node' => self::row( $fresh ) ),
            array( (int)$node->attribute( 'contentobject_id' ) ), array( 'node_id' => $id, 'sort_field' => $field, 'sort_order' => $order ) );
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function node( $id, $argument )
    {
        if ( $id === null )
        {
            throw new RuntimeException( "Give \"{$argument}\"." );
        }
        $node = eZContentObjectTreeNode::fetch( (int)$id );
        if ( !$node instanceof eZContentObjectTreeNode )
        {
            throw new RuntimeException( "Node {$id} ({$argument}) does not exist." );
        }

        return $node;
    }

    /**
     * Creating the node's class below the target, as content/move and
     * content/copy check it.
     */
    private function assertCanPlace( eZContentObjectTreeNode $target, eZContentObjectTreeNode $node )
    {
        $this->writeGuard->activate();
        $classId = (int)$node->object()->attribute( 'contentclass_id' );
        if ( !$target->canMoveTo( $classId ) )
        {
            throw new RuntimeException( sprintf( "The write account '%s' may not place this kind of content (%s) below node %d.",
                $this->writeGuard->login(), (string)$node->object()->attribute( 'class_identifier' ), (int)$target->attribute( 'node_id' ) ) );
        }
    }

    private function assertNotInside( eZContentObjectTreeNode $node, eZContentObjectTreeNode $target, $verb )
    {
        $id = (int)$node->attribute( 'node_id' );
        if ( $id === (int)$target->attribute( 'node_id' ) || in_array( $id, array_map( 'intval', $target->pathArray() ), true ) )
        {
            throw new RuntimeException( "A node cannot be {$verb} into itself or its own subtree." );
        }
    }

    /**
     * Locations are changed with edit on the object or the
     * content/manage_locations policy, as content/action and the location
     * jobs check them.
     */
    private function assertLocationRight( eZContentObject $object )
    {
        $user = $this->writeGuard->user();
        if ( $object->checkAccess( 'edit' ) !== 1 && !$user->hasManageLocations() )
        {
            throw new RuntimeException( sprintf( "The write account '%s' may change the locations of object %d neither by edit nor by content/manage_locations.",
                $this->writeGuard->login(), (int)$object->attribute( 'id' ) ) );
        }
    }

    /**
     * @return array|null The refusal when a subtree of more than one node is
     *                    acted on without the matching confirm_nodes.
     */
    private function confirmNodes( $action, eZContentObjectTreeNode $node, $size, $confirm )
    {
        if ( $size <= 1 || ( $confirm !== null && (int)$confirm === $size ) )
        {
            return null;
        }

        return array(
            'action'         => $action,
            'node_id'        => (int)$node->attribute( 'node_id' ),
            'affected_nodes' => $size,
            'performed'      => false,
            'confirmation_required' => true,
            'message'        => sprintf( '%s affects %d nodes (the node and its subtree). Repeat the call with "confirm_nodes": %d to proceed.',
                                         $action, $size, $size ),
        );
    }

    private function finish( $action, array $result, array $objectIds, array $details )
    {
        $this->writeGuard->audit( 'location.' . $action, $details + array( 'mode' => $result['mode'] ?? 'now',
                                                                             'job_id' => $result['job_id'] ?? null ) );
        $this->writeGuard->invalidate( $objectIds );

        return array( 'action' => $action ) + $result;
    }

    /**
     * Through the operation when it is available (workflows and triggers run),
     * else the operation collection directly -- as the kernel views do.
     */
    public static function operation( $name, array $params, Closure $fallback )
    {
        if ( eZOperationHandler::operationIsAvailable( 'content_' . $name ) )
        {
            return eZOperationHandler::execute( 'content', $name, $params, null, true );
        }

        return $fallback();
    }

    public static function newestChild( $parentNodeId )
    {
        $parent = eZContentObjectTreeNode::fetch( (int)$parentNodeId );
        if ( !$parent )
        {
            return null;
        }
        $list = $parent->subTree( array( 'Depth' => 1, 'DepthOperator' => 'eq', 'Limit' => 1, 'SortBy' => array( array( 'node_id', false ) ),
                                         'IgnoreVisibility' => true, 'Limitation' => array() ) );

        return $list ? $list[0] : null;
    }

    public static function row( $node )
    {
        if ( !$node instanceof eZContentObjectTreeNode )
        {
            return null;
        }

        return array(
            'node_id'        => (int)$node->attribute( 'node_id' ),
            'parent_node_id' => (int)$node->attribute( 'parent_node_id' ),
            'object_id'      => (int)$node->attribute( 'contentobject_id' ),
            'name'           => (string)$node->attribute( 'name' ),
            'is_main'        => (int)$node->attribute( 'node_id' ) === (int)$node->attribute( 'main_node_id' ),
            'hidden'         => (bool)$node->attribute( 'is_hidden' ),
            'invisible'      => (bool)$node->attribute( 'is_invisible' ),
            'priority'       => (int)$node->attribute( 'priority' ),
            'sort_field'     => eZContentObjectTreeNode::sortFieldName( (int)$node->attribute( 'sort_field' ) ),
            'sort_order'     => (int)$node->attribute( 'sort_order' ) === 1 ? 'asc' : 'desc',
            'path_string'    => (string)$node->attribute( 'path_string' ),
            'url_alias'      => (string)$node->attribute( 'url_alias' ),
        );
    }
}
