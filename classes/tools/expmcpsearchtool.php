<?php
/**
 * exp_search — the site search, through whatever engine the installation
 * uses (eZSearch: the built-in engine, eZ Find/Solr, ...).
 *
 * Read-only. A search answers what a user may see, so it runs as
 * [Services] ServiceUserLogin (the anonymous user when empty) and the
 * previous user is put back afterwards: an agent sees what that account
 * would see in the site search, never more.
 */
class expMcpSearchTool extends expMcpToolBase
{
    public static function description()
    {
        return 'Runs the site search (the configured engine, e.g. the built-in one or Solr) for a text, '
             . 'optionally below subtree node ids, for class identifiers and a section, paged. Runs as '
             . '[Services] ServiceUserLogin (anonymous when empty), so the hits are what that account may '
             . 'read. Reports the engine, the total and the hits with node id, name, class and URL alias.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'text'             => array( 'type' => 'string', 'description' => 'The search text.' ),
                'subtree'          => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ),
                                             'description' => 'Only below these node ids.' ),
                'class_identifier' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ),
                                             'description' => 'Only these content classes.' ),
                'section_id'       => array( 'type' => 'integer', 'description' => 'Only this section.' ),
                'sort'             => array( 'type' => 'string', 'enum' => array( 'relevance', 'published', 'modified', 'name' ),
                                             'description' => 'Sort order where the engine supports it (default relevance).' ),
                'limit'            => array( 'type' => 'integer', 'description' => 'Hits to return.' ),
                'offset'           => array( 'type' => 'integer', 'description' => 'Hits to skip.' ),
            ),
            'required'             => array( 'text' ),
            'additionalProperties' => false,
        );
    }

    public function run( string $text, $subtree = null, $class_identifier = null, $section_id = null, $sort = null,
                         $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $text, $subtree, $class_identifier, $section_id, $sort, $limit, $offset ) {
            if ( trim( $text ) === '' )
            {
                return array( 'error' => 'The search text is empty.' );
            }

            $engine = eZSearch::getEngine();
            if ( !is_object( $engine ) )
            {
                return array( 'error' => 'No search engine is configured (site.ini [SearchSettings] SearchEngine).' );
            }

            $limit  = $this->clampLimit( $limit );
            $offset = max( 0, (int)$offset );
            $params = array( 'SearchOffset' => $offset, 'SearchLimit' => $limit );

            if ( is_array( $subtree ) && $subtree !== array() )
            {
                $params['SearchSubTreeArray'] = array_values( array_map( 'intval', $subtree ) );
            }
            if ( is_array( $class_identifier ) && $class_identifier !== array() )
            {
                $ids     = array();
                $unknown = array();
                foreach ( $class_identifier as $identifier )
                {
                    $id = eZContentClass::classIDByIdentifier( (string)$identifier );
                    if ( $id )
                    {
                        $ids[] = (int)$id;
                    }
                    else
                    {
                        $unknown[] = (string)$identifier;
                    }
                }
                if ( $unknown !== array() )
                {
                    return array( 'error' => 'Unknown class identifier(s): ' . implode( ', ', $unknown ) . '.',
                                  'hint'  => 'exp_class_list lists them.' );
                }
                $params['SearchContentClassID'] = count( $ids ) === 1 ? $ids[0] : $ids;
            }
            if ( $section_id !== null )
            {
                $params['SearchSectionID'] = (int)$section_id;
            }
            $sortName = $sort ?? 'relevance';
            if ( $sortName !== 'relevance' )
            {
                $field = $sortName === 'name' ? 'name' : $sortName;
                $order = $sortName === 'name' ? 'asc' : 'desc';
                $params['SortArray'] = array( array( $field, $order === 'asc' ? 1 : 0 ) );
                $params['SortBy']    = array( $field => $order );
            }

            $login = expMcpIdentity::serviceLogin( $this->ini );
            try
            {
                $result = $this->asServiceUser( static function () use ( $text, $params ) {
                    return eZSearch::search( $text, $params );
                } );
            }
            catch ( RuntimeException $e )
            {
                return array( 'error' => $e->getMessage(), 'hint' => 'Check [Services] ServiceUserLogin in expmcp.ini.' );
            }

            if ( !is_array( $result ) )
            {
                return array( 'error' => 'The search engine gave no answer.', 'engine' => get_class( $engine ) );
            }

            $rows = array();
            foreach ( (array)( $result['SearchResult'] ?? array() ) as $hit )
            {
                $rows[] = $this->hit( $hit );
            }
            $total = (int)( $result['SearchCount'] ?? count( $rows ) );

            return array(
                'engine'  => get_class( $engine ),
                'text'    => $text,
                'as_user' => $login === '' ? '(anonymous)' : $login,
                'sort'    => $sortName,
            ) + $this->page( $rows, $total, $offset, $limit )
              + ( !empty( $result['StopWordArray'] ) ? array( 'stop_words' => array_values( (array)$result['StopWordArray'] ) ) : array() );
        } );
    }

    private function hit( $hit )
    {
        if ( $hit instanceof eZContentObjectTreeNode )
        {
            return array(
                'node_id'          => (int)$hit->attribute( 'node_id' ),
                'object_id'        => (int)$hit->attribute( 'contentobject_id' ),
                'name'             => (string)$hit->attribute( 'name' ),
                'class_identifier' => (string)$hit->attribute( 'class_identifier' ),
                'url'              => (string)$hit->attribute( 'url_alias' ),
            );
        }
        if ( is_array( $hit ) )
        {
            return array(
                'node_id'          => isset( $hit['node_id'] ) ? (int)$hit['node_id'] : ( isset( $hit['main_node_id'] ) ? (int)$hit['main_node_id'] : null ),
                'object_id'        => isset( $hit['contentobject_id'] ) ? (int)$hit['contentobject_id'] : ( isset( $hit['id'] ) ? (int)$hit['id'] : null ),
                'name'             => isset( $hit['name'] ) ? (string)$hit['name'] : null,
                'class_identifier' => isset( $hit['class_identifier'] ) ? (string)$hit['class_identifier'] : null,
                'url'              => isset( $hit['url_alias'] ) ? (string)$hit['url_alias'] : null,
            );
        }

        return array( 'value' => is_scalar( $hit ) ? (string)$hit : null );
    }
}
