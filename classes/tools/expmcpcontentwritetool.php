<?php
/**
 * exp_content_write — creates, updates and deletes content.
 *
 * Every operation runs as the configured write account and is checked against
 * that account's own eZUser/eZRole policies before anything is touched.
 *
 * Deletion has an extra rail: removing a node removes its whole subtree, and
 * the size of that subtree is not obvious from the node itself. The tool
 * therefore counts first and refuses to delete more than a threshold unless
 * the caller confirms the count it was told.
 */
class expMcpContentWriteTool extends expMcpToolBase
{
    /** Subtree size above which deletion needs explicit confirmation. */
    private const DELETE_CONFIRM_THRESHOLD = 1;

    /** @var expMcpWriteGuard */
    private $guardian;

    public function __construct(
        expMcpSecurity $security,
        Psr\Log\LoggerInterface $logger,
        $siteAccess,
        eZINI $ini,
        expMcpWriteGuard $guardian
    ) {
        parent::__construct( $security, $logger, $siteAccess, $ini, $guardian );
        $this->guardian = $guardian;
    }

    public static function description()
    {
        return 'Creates, updates or deletes content. WRITES TO THE CMS. Runs as the configured write '
             . 'account and is refused if that account lacks the permission. Deleting a node deletes '
             . 'its entire subtree: the tool reports the node count and requires "confirm_nodes" to '
             . 'match before removing more than one node. Use exp_content_get first to see current values.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array(
                    'type'        => 'string',
                    'enum'        => array( 'create', 'update', 'delete' ),
                    'description' => 'Operation to perform.',
                ),
                'parent_node_id' => array(
                    'type'        => 'integer',
                    'description' => 'create: node to create below.',
                ),
                'class_identifier' => array(
                    'type'        => 'string',
                    'description' => 'create: content class identifier.',
                ),
                'node_id'   => array( 'type' => 'integer', 'description' => 'update/delete: target node.' ),
                'object_id' => array( 'type' => 'integer', 'description' => 'update: target object.' ),
                'remote_id' => array( 'type' => 'string',  'description' => 'update: target by remote id, or create: remote id to assign.' ),
                'attributes' => array(
                    'type'                 => 'object',
                    'description'          => 'create/update: attribute values keyed by attribute identifier.',
                    'additionalProperties' => true,
                ),
                'language' => array(
                    'type'        => 'string',
                    'description' => 'create: language code, e.g. "ger-DE". Defaults to the siteaccess language.',
                ),
                'move_to_trash' => array(
                    'type'        => 'boolean',
                    'description' => 'delete: move to trash instead of removing permanently. Default true.',
                ),
                'confirm_nodes' => array(
                    'type'        => 'integer',
                    'description' => 'delete: the node count reported by a previous unconfirmed call. '
                                   . 'Required when the subtree holds more than one node.',
                ),
            ),
            'required'             => array( 'action' ),
            'additionalProperties' => false,
        );
    }

    public function run(
        $action,
        $parent_node_id = null,
        $class_identifier = null,
        $node_id = null,
        $object_id = null,
        $remote_id = null,
        $attributes = null,
        $language = null,
        $move_to_trash = null,
        $confirm_nodes = null
    ) {
        return $this->guard( function () use (
            $action, $parent_node_id, $class_identifier, $node_id, $object_id,
            $remote_id, $attributes, $language, $move_to_trash, $confirm_nodes
        ) {
            try
            {
                switch ( $action )
                {
                    case 'create':
                        return $this->create( $parent_node_id, $class_identifier, (array)$attributes, $language, $remote_id );

                    case 'update':
                        return $this->update( $node_id, $object_id, $remote_id, (array)$attributes );

                    case 'delete':
                        return $this->delete( $node_id, $move_to_trash, $confirm_nodes );

                    default:
                        return array( 'error' => "Unknown action '{$action}'. Use create, update or delete." );
                }
            }
            catch ( RuntimeException $e )
            {
                // Permission and validation failures are ordinary outcomes and
                // are reported as data, so the agent can adjust rather than
                // treat them as a transport error.
                return array( 'error' => $e->getMessage() );
            }
        } );
    }

    // ── create ───────────────────────────────────────────────────────────────

    private function create( $parentNodeId, $classIdentifier, array $attributes, $language, $remoteId )
    {
        if ( $parentNodeId === null || $classIdentifier === null )
        {
            return array( 'error' => 'create requires "parent_node_id" and "class_identifier".' );
        }

        if ( $attributes === array() )
        {
            return array( 'error' => 'create requires at least one entry in "attributes".' );
        }

        $parentNode = eZContentObjectTreeNode::fetch( (int)$parentNodeId );
        if ( !$parentNode instanceof eZContentObjectTreeNode )
        {
            return array( 'error' => "Parent node {$parentNodeId} does not exist." );
        }

        $class = eZContentClass::fetchByIdentifier( (string)$classIdentifier );
        if ( !$class instanceof eZContentClass )
        {
            return array( 'error' => "Unknown content class '{$classIdentifier}'." );
        }

        $unknown = $this->unknownAttributes( $class, $attributes );
        if ( $unknown !== array() )
        {
            return array(
                'error'     => 'Unknown attributes for class ' . $classIdentifier . ': ' . implode( ', ', $unknown ),
                'available' => $this->attributeIdentifiers( $class ),
            );
        }

        // The policy is checked for the language the object is created in,
        // as content/edit does; the kernel's default when none is given.
        $checkLanguage = ( $language !== null && $language !== '' ) ? (string)$language : eZContentObject::defaultLanguage();
        $this->guardian->assertCanCreate( $parentNode, $class, $checkLanguage );

        $params = array(
            'parent_node_id'   => (int)$parentNodeId,
            'class_identifier' => (string)$classIdentifier,
            'creator_id'       => $this->guardian->userId(),
            'attributes'       => $attributes,
        );

        if ( $language !== null && $language !== '' )
        {
            $params['language'] = (string)$language;
        }

        if ( $remoteId !== null && $remoteId !== '' )
        {
            $params['remote_id'] = (string)$remoteId;
        }

        $object = eZContentFunctions::createAndPublishObject( $params );

        if ( !$object instanceof eZContentObject )
        {
            return array(
                'error' => 'Publishing failed. Check var/log/error.log — a required attribute may be missing '
                         . 'or an attribute value may have been rejected by its datatype.',
            );
        }

        $objectId = (int)$object->attribute( 'id' );
        $mainNode = $object->attribute( 'main_node' );

        $this->guardian->audit( 'content.create', array(
            'object_id' => $objectId,
            'class'     => (string)$classIdentifier,
            'parent'    => (int)$parentNodeId,
        ) );
        $this->guardian->invalidate( array( $objectId ) );

        return array(
            'action'    => 'create',
            'object_id' => $objectId,
            'node_id'   => $mainNode instanceof eZContentObjectTreeNode
                ? (int)$mainNode->attribute( 'node_id' )
                : null,
            'name'      => (string)$object->attribute( 'name' ),
            'remote_id' => (string)$object->attribute( 'remote_id' ),
        );
    }

    // ── update ───────────────────────────────────────────────────────────────

    private function update( $nodeId, $objectId, $remoteId, array $attributes )
    {
        if ( $attributes === array() )
        {
            return array( 'error' => 'update requires at least one entry in "attributes".' );
        }

        $object = $this->findObject( $nodeId, $objectId, $remoteId );
        if ( !$object instanceof eZContentObject )
        {
            return array( 'error' => 'No content object found for the given identifier.' );
        }

        $class = eZContentClass::fetch( (int)$object->attribute( 'contentclass_id' ) );
        if ( $class instanceof eZContentClass )
        {
            $unknown = $this->unknownAttributes( $class, $attributes );
            if ( $unknown !== array() )
            {
                return array(
                    'error'     => 'Unknown attributes: ' . implode( ', ', $unknown ),
                    'available' => $this->attributeIdentifiers( $class ),
                );
            }
        }

        // updateAndPublishObject() edits the object's initial language, so
        // that is the language the edit right has to cover.
        $initial = eZContentLanguage::fetch( (int)$object->attribute( 'initial_language_id' ) );
        $this->guardian->assertCan( $object, 'edit',
            $initial instanceof eZContentLanguage ? (string)$initial->attribute( 'locale' ) : null );

        $id      = (int)$object->attribute( 'id' );
        $before  = (int)$object->attribute( 'current_version' );
        $success = eZContentFunctions::updateAndPublishObject( $object, array( 'attributes' => $attributes ) );

        if ( $success !== true )
        {
            return array(
                'error' => 'Update failed. Check var/log/error.log — an attribute value may have been '
                         . 'rejected by its datatype.',
            );
        }

        $this->guardian->audit( 'content.update', array(
            'object_id'  => $id,
            'attributes' => array_keys( $attributes ),
        ) );
        $this->guardian->invalidate( array( $id ) );

        $reloaded = eZContentObject::fetch( $id );

        return array(
            'action'          => 'update',
            'object_id'       => $id,
            'name'            => $reloaded instanceof eZContentObject ? (string)$reloaded->attribute( 'name' ) : null,
            'version_before'  => $before,
            'version_after'   => $reloaded instanceof eZContentObject
                ? (int)$reloaded->attribute( 'current_version' )
                : null,
            'updated_attributes' => array_keys( $attributes ),
        );
    }

    // ── delete ───────────────────────────────────────────────────────────────

    private function delete( $nodeId, $moveToTrash, $confirmNodes )
    {
        if ( $nodeId === null )
        {
            return array( 'error' => 'delete requires "node_id".' );
        }

        $node = eZContentObjectTreeNode::fetch( (int)$nodeId );
        if ( !$node instanceof eZContentObjectTreeNode )
        {
            return array( 'error' => "Node {$nodeId} does not exist." );
        }

        $object = $node->attribute( 'object' );
        if ( !$object instanceof eZContentObject )
        {
            return array( 'error' => "Node {$nodeId} has no content object." );
        }

        $this->guardian->assertCan( $object, 'remove' );
        // Removing the write account, or a group its roles come from, takes
        // the account's rights with it. Updating its own object is allowed:
        // it changes no role or group.
        $this->guardian->assertNotWriteAccount( (int)$object->attribute( 'id' ), 'deletes', true );

        $toTrash = $moveToTrash === null ? true : (bool)$moveToTrash;

        // Counting first is the whole point: a node id gives no hint of how
        // much hangs below it, and removal takes the subtree with it.
        $subtreeCount = 1 + (int)$node->subTreeCount( array( 'IgnoreVisibility' => true ) );

        if ( $subtreeCount > self::DELETE_CONFIRM_THRESHOLD && (int)$confirmNodes !== $subtreeCount )
        {
            return array(
                'action'         => 'delete',
                'node_id'        => (int)$nodeId,
                'name'           => (string)$node->attribute( 'name' ),
                'affected_nodes' => $subtreeCount,
                'performed'      => false,
                'confirmation_required' => true,
                'message'        => sprintf(
                    'Deleting node %d would remove %d nodes including its subtree. Repeat the call with '
                    . '"confirm_nodes": %d to proceed.',
                    (int)$nodeId,
                    $subtreeCount,
                    $subtreeCount
                ),
            );
        }

        // What content/removeobject asks before it offers the button: every
        // node of the subtree removable, no object pending, and no more
        // descendants than [RemoveSettings] MaxNodesRemoveSubtree.
        $info    = eZContentObjectTreeNode::subtreeRemovalInformation( array( (int)$nodeId ) );
        $refusal = self::removalRefusal( is_array( $info ) ? $info : array(), self::maxNodesRemoveSubtree() );
        if ( $refusal !== null )
        {
            return array(
                'action'         => 'delete',
                'node_id'        => (int)$nodeId,
                'affected_nodes' => $subtreeCount,
                'performed'      => false,
                'error'          => $refusal,
            );
        }

        $objectId = (int)$object->attribute( 'id' );
        $name     = (string)$node->attribute( 'name' );

        eZContentObjectTreeNode::removeSubtrees( array( (int)$nodeId ), $toTrash );

        $this->guardian->audit( 'content.delete', array(
            'node_id'        => (int)$nodeId,
            'object_id'      => $objectId,
            'affected_nodes' => $subtreeCount,
            'move_to_trash'  => $toTrash,
        ) );
        $this->guardian->invalidate( array( $objectId ) );

        return array(
            'action'         => 'delete',
            'node_id'        => (int)$nodeId,
            'object_id'      => $objectId,
            'name'           => $name,
            'affected_nodes' => $subtreeCount,
            'move_to_trash'  => $toTrash,
            'performed'      => true,
        );
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * Why the kernel's removal information forbids the removal, or null.
     *
     * @param array $info eZContentObjectTreeNode::subtreeRemovalInformation()
     * @param int   $max  [RemoveSettings] MaxNodesRemoveSubtree
     */
    public static function removalRefusal( array $info, $max )
    {
        if ( !empty( $info['has_pending_object'] ) )
        {
            return 'An object in this subtree is being published right now (pending); try again once it is done.';
        }

        $items = isset( $info['delete_list'] ) && is_array( $info['delete_list'] ) ? $info['delete_list'] : array();
        if ( $items === array() )
        {
            return 'The kernel reports nothing it could remove here.';
        }

        foreach ( $items as $item )
        {
            $name = (string)( $item['node_name'] ?? '' );
            if ( empty( $item['can_remove'] ) )
            {
                return "The write account may not remove '{$name}'.";
            }
            if ( array_key_exists( 'can_remove_subtree', $item ) && !$item['can_remove_subtree'] )
            {
                return "The write account may not remove every node below '{$name}'.";
            }
            if ( (int)( $item['child_count'] ?? 0 ) > (int)$max )
            {
                return sprintf(
                    "'%s' has %d nodes below it, more than content.ini [RemoveSettings] MaxNodesRemoveSubtree (%d) "
                    . 'allows to remove at once. Remove smaller parts of the subtree first.',
                    $name,
                    (int)$item['child_count'],
                    (int)$max
                );
            }
        }

        return null;
    }

    private static function maxNodesRemoveSubtree()
    {
        $ini = eZINI::instance( 'content.ini' );

        return $ini->hasVariable( 'RemoveSettings', 'MaxNodesRemoveSubtree' )
            ? (int)$ini->variable( 'RemoveSettings', 'MaxNodesRemoveSubtree' )
            : 100;
    }

    private function findObject( $nodeId, $objectId, $remoteId )
    {
        if ( $nodeId !== null )
        {
            $node = eZContentObjectTreeNode::fetch( (int)$nodeId );

            return $node instanceof eZContentObjectTreeNode ? $node->attribute( 'object' ) : null;
        }

        if ( $objectId !== null )
        {
            return eZContentObject::fetch( (int)$objectId );
        }

        if ( $remoteId !== null )
        {
            return eZContentObject::fetchByRemoteID( (string)$remoteId );
        }

        return null;
    }

    /**
     * Catching unknown identifiers up front turns a silent no-op — eZ ignores
     * attributes it does not recognise — into an explicit error.
     */
    private function unknownAttributes( eZContentClass $class, array $attributes )
    {
        $known   = $this->attributeIdentifiers( $class );
        $unknown = array();

        foreach ( array_keys( $attributes ) as $identifier )
        {
            if ( !in_array( (string)$identifier, $known, true ) )
            {
                $unknown[] = (string)$identifier;
            }
        }

        return $unknown;
    }

    private function attributeIdentifiers( eZContentClass $class )
    {
        $identifiers = array();
        foreach ( $class->fetchAttributes() as $attribute )
        {
            $identifiers[] = (string)$attribute->attribute( 'identifier' );
        }

        return $identifiers;
    }
}
