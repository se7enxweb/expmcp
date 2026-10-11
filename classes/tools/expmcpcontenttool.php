<?php
/**
 * exp_content_query and exp_content_get — reading actual content.
 *
 * Both are strictly read-only. Responses are capped: a subtree query on a large
 * site would otherwise flood the agent's context, and attribute values such as
 * XML text can be very long, so individual values are truncated with a visible
 * marker rather than silently cut.
 */
class expMcpContentTool extends expMcpToolBase
{
    // ── exp_content_query ─────────────────────────────────────────────────────

    public static function queryDescription()
    {
        return 'Queries the content tree below a node and returns matching nodes with id, name, class '
             . 'and path. Filter by content class and depth, and page with limit/offset. Reports the '
             . 'total match count separately from the returned rows. Use this to find out what content '
             . 'actually exists rather than assuming from class definitions.';
    }

    public static function queryInputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'parent_node_id' => array(
                    'type'        => 'integer',
                    'description' => 'Root of the subtree to search. Defaults to 2 (Content top level).',
                ),
                'class_identifier' => array(
                    'type'        => 'array',
                    'items'       => array( 'type' => 'string' ),
                    'description' => 'Restrict to these content class identifiers.',
                ),
                'depth' => array(
                    'type'        => 'integer',
                    'description' => 'Maximum depth below the parent. 0 or omitted means unlimited.',
                ),
                'limit'  => array( 'type' => 'integer', 'description' => 'Maximum nodes to return.' ),
                'offset' => array( 'type' => 'integer', 'description' => 'Rows to skip, for paging.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function runQuery( $parent_node_id = null, $class_identifier = null, $depth = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $parent_node_id, $class_identifier, $depth, $limit, $offset ) {
            $parent = $parent_node_id === null ? 2 : (int)$parent_node_id;
            $limit  = $this->clampLimit( $limit );
            $offset = max( 0, (int)$offset );

            $params = array(
                'Limit'            => $limit,
                'Offset'           => $offset,
                'AsObject'         => true,
                'LoadDataMap'      => false,
                'IgnoreVisibility' => true,
            );

            if ( $depth !== null && (int)$depth > 0 )
            {
                $params['Depth'] = (int)$depth;
            }

            if ( is_array( $class_identifier ) && $class_identifier !== array() )
            {
                $params['ClassFilterType']  = 'include';
                $params['ClassFilterArray'] = array_values( $class_identifier );
            }

            $countParams = $params;
            unset( $countParams['Limit'], $countParams['Offset'], $countParams['AsObject'] );

            $nodes = eZContentObjectTreeNode::subTreeByNodeID( $params, $parent );
            $total = eZContentObjectTreeNode::subTreeCountByNodeID( $countParams, $parent );

            if ( !is_array( $nodes ) )
            {
                return array(
                    'error' => "Could not read the subtree below node {$parent}.",
                    'hint'  => 'Check that the node id exists.',
                );
            }

            $rows = array();
            foreach ( $nodes as $node )
            {
                $rows[] = array(
                    'node_id'          => (int)$node->attribute( 'node_id' ),
                    'object_id'        => (int)$node->attribute( 'contentobject_id' ),
                    'name'             => (string)$node->attribute( 'name' ),
                    'class_identifier' => (string)$node->attribute( 'class_identifier' ),
                    'path_string'      => (string)$node->attribute( 'path_string' ),
                    'depth'            => (int)$node->attribute( 'depth' ),
                );
            }

            return array(
                'parent_node_id' => $parent,
                'total'          => (int)$total,
                'returned'       => count( $rows ),
                'offset'         => $offset,
                'limit'          => $limit,
                'has_more'       => ( $offset + count( $rows ) ) < (int)$total,
                'nodes'          => $rows,
            );
        } );
    }

    // ── exp_content_get ───────────────────────────────────────────────────────

    public static function getDescription()
    {
        return 'Fetches one content object with its full attribute data map: every attribute with its '
             . 'identifier, datatype and current value. Identify the object by node_id, object_id or '
             . 'remote_id. Long values are truncated with a visible marker.';
    }

    public static function getInputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'node_id'   => array( 'type' => 'integer', 'description' => 'Tree node id.' ),
                'object_id' => array( 'type' => 'integer', 'description' => 'Content object id.' ),
                'remote_id' => array( 'type' => 'string',  'description' => 'Content object remote id.' ),
                'max_value_length' => array(
                    'type'        => 'integer',
                    'description' => 'Truncate each attribute value to this many characters. Default 2000.',
                ),
            ),
            'additionalProperties' => false,
        );
    }

    public function runGet( $node_id = null, $object_id = null, $remote_id = null, $max_value_length = null )
    {
        return $this->guard( function () use ( $node_id, $object_id, $remote_id, $max_value_length ) {
            $maxLen = ( $max_value_length === null || (int)$max_value_length <= 0 )
                ? 2000
                : (int)$max_value_length;

            $object = null;
            $node   = null;

            if ( $node_id !== null )
            {
                $node = eZContentObjectTreeNode::fetch( (int)$node_id );
                if ( $node instanceof eZContentObjectTreeNode )
                {
                    $object = $node->attribute( 'object' );
                }
            }
            elseif ( $object_id !== null )
            {
                $object = eZContentObject::fetch( (int)$object_id );
            }
            elseif ( $remote_id !== null )
            {
                $object = eZContentObject::fetchByRemoteID( (string)$remote_id );
            }
            else
            {
                return array( 'error' => 'Provide one of "node_id", "object_id" or "remote_id".' );
            }

            if ( !$object instanceof eZContentObject )
            {
                return array( 'error' => 'No content object found for the given identifier.' );
            }

            $attributes = array();
            foreach ( $object->fetchDataMap() as $identifier => $attribute )
            {
                $attributes[] = array(
                    'identifier' => (string)$identifier,
                    'datatype'   => (string)$attribute->attribute( 'data_type_string' ),
                    'value'      => $this->truncate( $attribute->toString(), $maxLen ),
                );
            }

            $result = array(
                'object_id'        => (int)$object->attribute( 'id' ),
                'name'             => (string)$object->attribute( 'name' ),
                'class_identifier' => (string)$object->attribute( 'class_identifier' ),
                'remote_id'        => (string)$object->attribute( 'remote_id' ),
                'current_version'  => (int)$object->attribute( 'current_version' ),
                'attributes'       => $attributes,
            );

            if ( $node instanceof eZContentObjectTreeNode )
            {
                $result['node_id']     = (int)$node->attribute( 'node_id' );
                $result['path_string'] = (string)$node->attribute( 'path_string' );
                $result['depth']       = (int)$node->attribute( 'depth' );
            }
            else
            {
                $mainNode = $object->attribute( 'main_node' );
                if ( $mainNode instanceof eZContentObjectTreeNode )
                {
                    $result['main_node_id'] = (int)$mainNode->attribute( 'node_id' );
                }
            }

            return $result;
        } );
    }
}
