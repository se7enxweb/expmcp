<?php
/**
 * exp_content_relations — where an object lives in the tree, what it points
 * to, and what points to it.
 *
 * Read-only. "reverse" answers the question to ask before deleting or
 * moving anything: which other objects embed, link or relate to this one.
 */
class expMcpContentRelationsTool extends expMcpToolBase
{
    const TYPES = array(
        'common'    => 1,
        'embed'     => 2,
        'link'      => 4,
        'attribute' => 8,
    );

    /** Above this many related objects the relation types are not worked out per object. */
    const TYPE_DETAIL_MAX = 1000;

    /** Bridge mode: at most this many related objects are read and checked for one answer. */
    const BRIDGE_SCAN_MAX = 2000;

    /**
     * Bridge-safe: in bridge mode the object must be readable, locations
     * and related objects the current user may not read are left out, and
     * the totals count only what is left.
     */
    public static function bridgeSafe()
    {
        return array( 'exp_content_relations' => array( 'run', 'description', 'inputSchema' ) );
    }

    public static function description()
    {
        return 'Reports the tree locations and relations of one object (node_id, object_id or remote_id). '
             . '"locations" (default): every node of the object with parent, main flag, visibility, path and '
             . 'URL alias. "relations": objects this one relates to (common, embed, link or attribute '
             . 'relations, with the attribute). "reverse": objects that relate to this one — what breaks if '
             . 'it is removed. Filter by relation_type; lists are paged.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'        => array( 'type' => 'string', 'enum' => array( 'locations', 'relations', 'reverse' ),
                                          'description' => 'locations (default), relations or reverse.' ),
                'node_id'       => array( 'type' => 'integer', 'description' => 'The object by one of its nodes.' ),
                'object_id'     => array( 'type' => 'integer', 'description' => 'The object by id.' ),
                'remote_id'     => array( 'type' => 'string', 'description' => 'The object by remote id.' ),
                'relation_type' => array( 'type' => 'string', 'enum' => array( 'all', 'common', 'embed', 'link', 'attribute' ),
                                          'description' => 'relations/reverse: only this kind of relation (default all).' ),
                'limit'         => array( 'type' => 'integer', 'description' => 'Rows to return.' ),
                'offset'        => array( 'type' => 'integer', 'description' => 'Rows to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $node_id = null, $object_id = null, $remote_id = null, $relation_type = null,
                         $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $node_id, $object_id, $remote_id, $relation_type, $limit, $offset ) {
            $action = $action ?? 'locations';
            if ( !in_array( $action, array( 'locations', 'relations', 'reverse' ), true ) )
            {
                return array( 'error' => "Unknown action '{$action}'.", 'available' => array( 'locations', 'relations', 'reverse' ) );
            }

            try
            {
                $object = $this->resolveObject( $node_id, $object_id, $remote_id )['object'];
            }
            catch ( RuntimeException $e )
            {
                return array( 'error' => $e->getMessage() );
            }

            if ( $action === 'locations' )
            {
                return $this->locations( $object );
            }

            $type = $relation_type ?? 'all';
            if ( $type !== 'all' && !isset( self::TYPES[$type] ) )
            {
                return array( 'error' => "Unknown relation_type '{$type}'.", 'available' => array_merge( array( 'all' ), array_keys( self::TYPES ) ) );
            }

            return $this->relations( $object, $action === 'reverse', $type, $this->clampLimit( $limit ), max( 0, (int)$offset ) );
        } );
    }

    private function locations( eZContentObject $object )
    {
        $mainNodeId = (int)$object->mainNodeID();
        $rows       = array();
        foreach ( (array)$object->assignedNodes( true ) as $node )
        {
            if ( !$node instanceof eZContentObjectTreeNode )
            {
                continue;
            }
            if ( $this->runAsCurrentUser && !$this->userMayReadNode( $node ) )
            {
                continue;
            }
            $rows[] = array(
                'node_id'        => (int)$node->attribute( 'node_id' ),
                'parent_node_id' => (int)$node->attribute( 'parent_node_id' ),
                'is_main'        => (int)$node->attribute( 'node_id' ) === $mainNodeId,
                'hidden'         => (bool)$node->attribute( 'is_hidden' ),
                'invisible'      => (bool)$node->attribute( 'is_invisible' ),
                'depth'          => (int)$node->attribute( 'depth' ),
                'path_string'    => (string)$node->attribute( 'path_string' ),
                'url'            => (string)$node->urlAlias(),
            );
        }

        return array(
            'object_id'    => (int)$object->attribute( 'id' ),
            'name'         => (string)$object->attribute( 'name' ),
            'main_node_id' => $this->runAsCurrentUser && !in_array( $mainNodeId, array_column( $rows, 'node_id' ), true ) ? null : $mainNodeId,
            'total'        => count( $rows ),
            'locations'    => $rows,
        );
    }

    private function relations( eZContentObject $object, $reverse, $type, $limit, $offset )
    {
        $mask   = $type === 'all' ? true : self::TYPES[$type];
        $params = array( 'AllRelations' => $mask, 'IgnoreVisibility' => $this->showsHiddenNodes() );

        $scanCapped = false;
        if ( $this->runAsCurrentUser )
        {
            // Bridge mode: the kernel's counts and pages know nothing of the
            // user, so the related objects are read (up to a cap), checked
            // one by one, and paged here.
            $scan = $params + array( 'Limit' => self::BRIDGE_SCAN_MAX, 'Offset' => 0 );
            $all  = $reverse
                ? $object->reverseRelatedObjectList( false, 0, false, $scan )
                : $object->relatedObjects( false, false, 0, false, $scan );
            $all        = is_array( $all ) ? $all : array();
            $scanCapped = count( $all ) >= self::BRIDGE_SCAN_MAX;
            $readable   = array();
            foreach ( $all as $related )
            {
                if ( $related instanceof eZContentObject && $this->userMayReadObject( $related ) )
                {
                    $readable[] = $related;
                }
            }
            $total = count( $readable );
            $list  = array_slice( $readable, $offset, $limit );
        }
        else
        {
            $total = $reverse
                ? (int)$object->reverseRelatedObjectCount( false, 0, $params )
                : (int)$object->relatedObjectCount( false, 0, false, $params );

            $paged = $params + array( 'Limit' => $limit, 'Offset' => $offset );
            $list  = $reverse
                ? $object->reverseRelatedObjectList( false, 0, false, $paged )
                : $object->relatedObjects( false, false, 0, false, $paged );
        }

        // Which kinds each returned object stands in: one query per kind,
        // since the list itself carries none. Skipped for very large sets.
        $kinds      = array();
        $attributes = array();
        if ( $total <= self::TYPE_DETAIL_MAX )
        {
            foreach ( self::TYPES as $name => $bit )
            {
                if ( $type !== 'all' && $type !== $name )
                {
                    continue;
                }
                $kindParams = array( 'AllRelations' => $bit, 'IgnoreVisibility' => $this->showsHiddenNodes(), 'AsObject' => true );
                if ( $name === 'attribute' )
                {
                    $grouped = $reverse
                        ? $object->reverseRelatedObjectList( false, 0, true, $kindParams )
                        : $object->relatedObjects( false, false, 0, true, $kindParams );
                    foreach ( (array)$grouped as $classAttributeId => $objects )
                    {
                        $identifier = $this->attributeIdentifier( (int)$classAttributeId );
                        foreach ( (array)$objects as $related )
                        {
                            if ( $related instanceof eZContentObject )
                            {
                                $id = (int)$related->attribute( 'id' );
                                $kinds[$id]['attribute'] = true;
                                $attributes[$id][$identifier] = true;
                            }
                        }
                    }
                    continue;
                }
                $kindList = $reverse
                    ? $object->reverseRelatedObjectList( false, 0, false, $kindParams )
                    : $object->relatedObjects( false, false, 0, false, $kindParams );
                foreach ( (array)$kindList as $related )
                {
                    if ( $related instanceof eZContentObject )
                    {
                        $kinds[(int)$related->attribute( 'id' )][$name] = true;
                    }
                }
            }
        }

        $rows = array();
        foreach ( (array)$list as $related )
        {
            if ( !$related instanceof eZContentObject )
            {
                continue;
            }
            $id     = (int)$related->attribute( 'id' );
            $rows[] = array(
                'object_id'             => $id,
                'name'                  => (string)$related->attribute( 'name' ),
                'class_identifier'      => (string)$related->attribute( 'class_identifier' ),
                'main_node_id'          => (int)$related->mainNodeID() ?: null,
                'relation_types'        => $total <= self::TYPE_DETAIL_MAX ? array_keys( $kinds[$id] ?? array() ) : null,
                'attribute_identifiers' => array_keys( $attributes[$id] ?? array() ),
            );
        }

        return array(
            'object_id'     => (int)$object->attribute( 'id' ),
            'direction'     => $reverse ? 'reverse' : 'relations',
            'relation_type' => $type,
        ) + $this->page( $rows, $total, $offset, $limit )
          + ( $scanCapped ? array( 'scan_capped' => self::BRIDGE_SCAN_MAX ) : array() );
    }

    private function attributeIdentifier( $classAttributeId )
    {
        $attribute = eZContentClassAttribute::fetch( $classAttributeId );

        return $attribute instanceof eZContentClassAttribute ? (string)$attribute->attribute( 'identifier' ) : (string)$classAttributeId;
    }
}
