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
    /** exp_content_get: characters per attribute value when the caller names no length. */
    const DEFAULT_VALUE_LENGTH = 2000;

    /** exp_content_get: most characters per attribute value. */
    const MAX_VALUE_LENGTH = 100000;

    /**
     * Both tools are bridge-safe: the query applies the current user's read
     * limitation and the siteaccess's hidden-node rule, the get answers only
     * an object the user may read.
     */
    public static function bridgeSafe()
    {
        return array(
            'exp_content_query' => array( 'runQuery', 'queryDescription', 'queryInputSchema' ),
            'exp_content_get'   => array( 'runGet', 'getDescription', 'getInputSchema' ),
        );
    }

    // ── exp_content_query ─────────────────────────────────────────────────────

    public static function queryDescription()
    {
        return 'Queries the content tree below a node and returns matching nodes with id, name, class '
             . 'and path. Filter by content class and depth, and page with limit/offset. Reports the '
             . 'total match count separately from the returned rows. Sort with sort_by ("published desc"), '
             . 'filter attributes with attribute_filter, match names with name_contains, keep only main '
             . 'locations with main_node_only, and add children counts with with_child_count. Use this to '
             . 'find out what content actually exists rather than assuming from class definitions.';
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
                    'minimum'     => 0,
                    'default'     => 0,
                    'description' => 'Maximum depth below the parent. 0 or omitted means unlimited.',
                ),
                'limit'  => array( 'type' => 'integer', 'description' => 'Maximum nodes to return.' ),
                'offset' => array( 'type' => 'integer', 'description' => 'Rows to skip, for paging.' ),
                'sort_by' => array(
                    'type'        => 'string',
                    'description' => 'Sort field and optional direction, e.g. "published desc", "name", "priority asc", '
                                   . '"modified desc", "path", "class_identifier", or "attribute:<class>/<identifier> desc". '
                                   . 'Default: the tree order of the database.',
                ),
                'attribute_filter' => array(
                    'type'        => 'array',
                    'items'       => array( 'type' => 'array' ),
                    'description' => 'Kernel attribute filter: a list of [attribute, operator, value] triples, combined with '
                                   . 'AND, e.g. [["folder/name", "like", "*news*"], ["published", ">", 1700000000]]. '
                                   . 'Operators: =, !=, <, >, <=, >=, in, not_in, like, not_like, between.',
                ),
                'name_contains' => array( 'type' => 'string', 'description' => 'Only nodes whose name contains this text.' ),
                'main_node_only' => array( 'type' => 'boolean', 'description' => 'Only the main location of each object.' ),
                'with_child_count' => array( 'type' => 'boolean', 'description' => 'Add the number of children to each node.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function runQuery( $parent_node_id = null, $class_identifier = null, $depth = null, $limit = null, $offset = null,
                              $sort_by = null, $attribute_filter = null, $name_contains = null, $main_node_only = null,
                              $with_child_count = null )
    {
        return $this->guard( function () use ( $parent_node_id, $class_identifier, $depth, $limit, $offset, $sort_by,
                                               $attribute_filter, $name_contains, $main_node_only, $with_child_count ) {
            $parent = $parent_node_id === null ? 2 : (int)$parent_node_id;
            $limit  = $this->clampLimit( $limit );
            $offset = max( 0, (int)$offset );

            $params = array(
                'Limit'            => $limit,
                'Offset'           => $offset,
                'AsObject'         => true,
                'LoadDataMap'      => false,
                'IgnoreVisibility' => $this->showsHiddenNodes(),
            );

            // Bridge mode: the current user's read limitation, asked fresh
            // and passed explicitly (the kernel's own lookup is memoized per
            // request), applies to the rows and to the total alike.
            if ( $this->runAsCurrentUser )
            {
                $limitation = $this->readLimitation();
                if ( $limitation === null )
                {
                    return array(
                        'parent_node_id' => $parent, 'total' => 0, 'returned' => 0, 'offset' => $offset,
                        'limit' => $limit, 'has_more' => false, 'nodes' => array(),
                    );
                }
                $params['Limitation'] = $limitation;
            }

            if ( $depth !== null && (int)$depth > 0 )
            {
                $params['Depth'] = (int)$depth;
            }

            if ( is_array( $class_identifier ) && $class_identifier !== array() )
            {
                $params['ClassFilterType']  = 'include';
                $params['ClassFilterArray'] = array_values( $class_identifier );
            }

            if ( $sort_by !== null && trim( (string)$sort_by ) !== '' )
            {
                $parts = preg_split( '/\s+/', trim( (string)$sort_by ) );
                $field = (string)$parts[0];
                $dir   = strtolower( (string)( $parts[1] ?? 'asc' ) );
                $valid = array( 'path', 'path_string', 'published', 'modified', 'section', 'depth', 'class_identifier',
                                'class_name', 'priority', 'name', 'node_id', 'contentobject_id' );
                if ( str_starts_with( $field, 'attribute:' ) )
                {
                    $params['SortBy'] = array( array( 'attribute', $dir !== 'desc', substr( $field, strlen( 'attribute:' ) ) ) );
                }
                elseif ( in_array( $field, $valid, true ) && in_array( $dir, array( 'asc', 'desc' ), true ) )
                {
                    $params['SortBy'] = array( array( $field, $dir !== 'desc' ) );
                }
                else
                {
                    return array(
                        'error'     => "Cannot sort by '{$sort_by}'.",
                        'hint'      => 'Give a field and optionally asc or desc, e.g. "published desc".',
                        'available' => array_merge( $valid, array( 'attribute:<class>/<identifier>' ) ),
                    );
                }
            }

            $filter = array();
            if ( is_array( $attribute_filter ) && $attribute_filter !== array() )
            {
                foreach ( $attribute_filter as $condition )
                {
                    if ( !is_array( $condition ) || count( $condition ) !== 3 || !is_string( $condition[0] ?? null ) || !is_string( $condition[1] ?? null ) )
                    {
                        return array(
                            'error' => 'Every attribute_filter entry is a list of three: [attribute, operator, value].',
                            'hint'  => 'e.g. [["folder/name", "like", "*news*"]]',
                        );
                    }
                    $filter[] = array_values( $condition );
                }
            }
            if ( $name_contains !== null && trim( (string)$name_contains ) !== '' )
            {
                $filter[] = array( 'name', 'like', '*' . str_replace( '*', '', (string)$name_contains ) . '*' );
            }
            if ( $filter !== array() )
            {
                $params['AttributeFilter'] = array_merge( array( 'and' ), $filter );
            }
            if ( $main_node_only )
            {
                $params['MainNodeOnly'] = true;
            }

            $countParams = $params;
            unset( $countParams['Limit'], $countParams['Offset'], $countParams['AsObject'], $countParams['SortBy'] );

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
                $row = array(
                    'node_id'          => (int)$node->attribute( 'node_id' ),
                    'object_id'        => (int)$node->attribute( 'contentobject_id' ),
                    'name'             => (string)$node->attribute( 'name' ),
                    'class_identifier' => (string)$node->attribute( 'class_identifier' ),
                    'path_string'      => (string)$node->attribute( 'path_string' ),
                    'depth'            => (int)$node->attribute( 'depth' ),
                );
                if ( $with_child_count )
                {
                    $row['child_count'] = (int)$node->childrenCount( false );
                }
                $rows[] = $row;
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
                    'minimum'     => 1,
                    'maximum'     => self::MAX_VALUE_LENGTH,
                    'default'     => self::DEFAULT_VALUE_LENGTH,
                    'description' => 'Truncate each attribute value to this many characters, 1 to '
                                   . self::MAX_VALUE_LENGTH . '. Default ' . self::DEFAULT_VALUE_LENGTH . '.',
                ),
            ),
            'additionalProperties' => false,
        );
    }

    public function runGet( $node_id = null, $object_id = null, $remote_id = null, $max_value_length = null )
    {
        return $this->guard( function () use ( $node_id, $object_id, $remote_id, $max_value_length ) {
            $maxLen = $this->clampCount( $max_value_length, self::DEFAULT_VALUE_LENGTH, self::MAX_VALUE_LENGTH );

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
                return array( 'error' => $this->runAsCurrentUser ? self::NOT_READABLE : 'No content object found for the given identifier.' );
            }

            // Bridge mode: only what the current user may read, and a node
            // only as the siteaccess shows it; a refusal reads like a miss.
            if ( $this->runAsCurrentUser
                 && ( $node instanceof eZContentObjectTreeNode ? !$this->userMayReadNode( $node ) : !$this->userMayReadObject( $object ) ) )
            {
                return array( 'error' => self::NOT_READABLE );
            }

            $attributes = array();
            foreach ( $object->fetchDataMap() as $identifier => $attribute )
            {
                $datatype = (string)$attribute->attribute( 'data_type_string' );
                // attributeValue() always masks the password hash of an
                // account attribute, and login and e-mail while personal
                // data is redacted. In bridge mode the answer leaves the
                // process for a model provider, so there the whole account
                // value is withheld.
                $value = ( $this->runAsCurrentUser && $datatype === 'ezuser' && $this->redacting() )
                    ? '[redacted]'
                    : $this->truncate( $this->attributeValue( $attribute, $datatype ), $maxLen );
                $attributes[] = array(
                    'identifier' => (string)$identifier,
                    'datatype'   => $datatype,
                    'value'      => $value,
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

    /**
     * The attribute as text, without the password hash and, while
     * [Privacy] RedactPersonalData is on, without the login and e-mail of an
     * account and the address of an e-mail attribute.
     */
    private function attributeValue( $attribute, $datatype )
    {
        return self::attributeText( $attribute, $datatype, $this->redactor(), $this->redacting() );
    }

    /**
     * The text form of an attribute as every content-reading tool returns it
     * (exp_content_get, exp_content_versions).
     *
     * eZUserType::toString() is "login|email|password_hash|hash_type|enabled"
     * — the import format of the datatype, hash included. For the md5-based
     * hash types that hash looks like any remote_id, so no pattern downstream
     * could catch it; it has to go here, where the field position is known.
     * expMcpRedactor::redactUserAccount() masks it always, login and e-mail
     * with $personal. An ezemail value is masked with $personal.
     *
     * @param object $attribute eZContentObjectAttribute (anything with toString())
     */
    public static function attributeText( $attribute, $datatype, expMcpRedactor $redactor, $personal )
    {
        $value = (string)$attribute->toString();

        if ( $datatype === 'ezuser' )
        {
            return $redactor->redactUserAccount( $value, (bool)$personal );
        }
        if ( $datatype === 'ezemail' && $personal && $value !== '' )
        {
            return expMcpRedactor::EMAIL_REDACTED;
        }

        return $value;
    }
}
