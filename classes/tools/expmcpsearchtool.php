<?php
/**
 * exp_search — full-text search through eZSearch::search(), the call behind
 * content/search, with whatever engine the installation uses (the built-in
 * engine, eZ Find/Solr, ...). Not the ezfind/search page: its vector
 * re-ranking is not applied. Solr child documents are folded into their
 * object with ezfind's 'ezfindcollapse' filter where it exists.
 *
 * Read-only. A search answers what a user may see, so it runs as
 * [Services] ServiceUserLogin (the anonymous user when empty) and the
 * previous user is put back afterwards: an agent sees what that account
 * would see in the site search, never more.
 */
class expMcpSearchTool extends expMcpToolBase
{
    /**
     * Bridge-safe: in bridge mode the search runs as the current user (the
     * engine applies his policies), and every hit is checked once more
     * against his read access before it is returned.
     */
    public static function bridgeSafe()
    {
        return array( 'exp_search' => array( 'run', 'description', 'inputSchema' ) );
    }

    /** Characters of a hit's snippet. */
    const SNIPPET_LENGTH = 200;

    public static function description()
    {
        return 'Full-text search through eZSearch::search(), the same call as content/search, with the configured '
             . 'engine (eZ Find/Solr or the built-in one) — without the vector re-ranking of ezfind/search, so the '
             . 'order can differ from the site\'s search page. Optionally below subtree node ids, for class '
             . 'identifiers and a section, sorted and paged. Text syntax with Solr: plain words; "a phrase" in '
             . 'quotes; fuzzy word~; wildcard wor*; AND, OR and -word. Quotes, ~, *, AND/OR and a leading - switch '
             . 'the query parser, so use them deliberately. Child documents (PDF pages, text chunks) are folded '
             . 'into their object (collapse, default true), so every object appears once and total counts objects. '
             . 'Runs as [Services] ServiceUserLogin (anonymous when empty): the hits are what that account may read. '
             . 'Each hit has node id, object id, name, class, URL alias, language, modified and, with Solr, '
             . 'score_percent and a snippet. Use exp_content_query for a structured listing without full text '
             . '(by parent, class, attribute filter), and exp_solr_query for raw index diagnostics.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'text'             => array( 'type' => 'string', 'description' => 'The search text. Solr: "phrase", word~, wor*, AND/OR/-word.' ),
                'subtree'          => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ),
                                             'description' => 'Only below these node ids.' ),
                'class_identifier' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ),
                                             'description' => 'Only these content classes.' ),
                'section_id'       => array( 'type' => 'integer', 'description' => 'Only this section.' ),
                'sort'             => array( 'type' => 'string', 'enum' => array( 'relevance', 'published', 'modified', 'name' ),
                                             'description' => 'Sort order where the engine supports it (default relevance).' ),
                'collapse'         => array( 'type' => 'boolean',
                                             'description' => 'Fold child documents (PDF pages, chunks) into their object (default true; Solr only).' ),
                'limit'            => array( 'type' => 'integer', 'description' => 'Hits to return.' ),
                'offset'           => array( 'type' => 'integer', 'description' => 'Hits to skip.' ),
            ),
            'required'             => array( 'text' ),
            'additionalProperties' => false,
        );
    }

    public function run( string $text, $subtree = null, $class_identifier = null, $section_id = null, $sort = null,
                         $limit = null, $offset = null, $collapse = null )
    {
        return $this->guard( function () use ( $text, $subtree, $class_identifier, $section_id, $sort, $limit, $offset, $collapse ) {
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
                $nodeIds = array_values( array_unique( array_map( 'intval', $subtree ) ) );
                $unknown = array();
                foreach ( $nodeIds as $nodeId )
                {
                    $node = eZContentObjectTreeNode::fetch( $nodeId );
                    if ( !$node instanceof eZContentObjectTreeNode || ( $this->runAsCurrentUser && !$this->userMayReadNode( $node ) ) )
                    {
                        $unknown[] = $nodeId;
                    }
                }
                if ( $unknown !== array() )
                {
                    return array( 'error' => 'Unknown subtree node id(s): ' . implode( ', ', $unknown ) . '.',
                                  'hint'  => 'exp_content_query or exp_fetch finds node ids.' );
                }
                $params['SearchSubTreeArray'] = $nodeIds;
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
                if ( !eZSection::fetch( (int)$section_id ) instanceof eZSection )
                {
                    return array( 'error' => "Unknown section id: {$section_id}.",
                                  'hint'  => 'exp_content_meta with action sections lists them.' );
                }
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

            // Child documents (pdf_page, ezcontentobject_chunk) are separate
            // Solr documents of the same object; without folding, an article
            // with six matching chunks is six hits. ezfind/search sets the
            // same filter behind [SearchFilters] CollapseChildDocs; here it is
            // on unless the caller says no, wherever the filter exists.
            $collapsed = $collapse !== false && self::collapseAvailable( $engine );
            if ( $collapsed )
            {
                $params['ExtendedAttributeFilter'] = array( 'id' => 'ezfindcollapse', 'params' => array() );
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
                return array( 'error' => $e->getMessage(),
                              'hint'  => $this->runAsCurrentUser ? 'The search failed for the current user.' : 'Check [Services] ServiceUserLogin in expmcp.ini.' );
            }

            $evaluated = self::evaluateResult( $result );
            if ( $evaluated['error'] !== null )
            {
                return array(
                    'error'  => 'The search failed: ' . $evaluated['error'],
                    'engine' => get_class( $engine ),
                    'text'   => $text,
                    'hint'   => 'With Solr: check that it runs (extension/ezfind_server/solr.sh status) and try the query '
                              . 'with exp_solr_query, which reports Solr\'s own error message. Unbalanced quotes or '
                              . 'brackets in the text can also make the parser fail.',
                );
            }

            $personal = $this->redacting();
            $rows     = array();
            $withheld = 0;
            foreach ( $evaluated['hits'] as $hit )
            {
                $row = $this->hit( $hit, $personal );
                if ( $this->runAsCurrentUser && !$this->hitReadable( $hit, $row ) )
                {
                    $withheld++;
                    continue;
                }
                $rows[] = $row;
            }
            // The engine's count stays the total: a hit withheld on this page
            // says nothing about the other pages, so it is reported per page.
            $total  = $evaluated['count'] ?? count( $rows );
            $answer = array(
                'engine'    => get_class( $engine ),
                'text'      => $text,
                'as_user'   => $this->runAsCurrentUser ? '(current user)' : ( $login === '' ? '(anonymous)' : $login ),
                'sort'      => $sortName,
                'collapsed' => $collapsed,
            ) + $this->page( $rows, $total, $offset, $limit );
            $answer['has_more'] = $offset + count( $rows ) + $withheld < $total;

            if ( $withheld > 0 )
            {
                $answer['withheld'] = $withheld;
            }
            if ( !empty( $result['StopWordArray'] ) )
            {
                $answer['stop_words'] = array_values( (array)$result['StopWordArray'] );
            }
            if ( $total === 0 )
            {
                $answer['hint'] = 'No hits. Try a fuzzy word~ or a wildcard wor*, leave out subtree/class_identifier/section_id, '
                                . 'or check the index with exp_solr_query.';
            }

            return $answer;
        } );
    }

    /**
     * What eZSearch::search() answered: the hits, the count, or the error.
     *
     * eZSolr::search() reports a failure (Solr down, a query Solr rejected)
     * as SearchResult=false, SearchCount=0 and SearchExtras with hasError and
     * error; (array)false would be one phantom hit. Only an array counts as
     * hits, and an error in the extras wins over an empty result.
     *
     * @return array{hits: array, count: int|null, error: string|null}
     */
    public static function evaluateResult( $result )
    {
        if ( !is_array( $result ) )
        {
            return array( 'hits' => array(), 'count' => null, 'error' => 'the search engine gave no answer.' );
        }

        $extras = $result['SearchExtras'] ?? null;
        $error  = null;
        if ( is_object( $extras ) && method_exists( $extras, 'attribute' ) && $extras->attribute( 'hasError' ) )
        {
            $error = $extras->attribute( 'error' );
            $error = is_array( $error ) ? (string)( $error['msg'] ?? json_encode( $error ) ) : (string)$error;
            $error = $error === '' ? 'the engine reported an error without a message.' : $error;
        }
        elseif ( array_key_exists( 'SearchResult', $result ) && !is_array( $result['SearchResult'] ) )
        {
            $error = 'the engine returned no result list.';
        }

        if ( $error !== null )
        {
            return array( 'hits' => array(), 'count' => null, 'error' => $error );
        }

        return array(
            'hits'  => is_array( $result['SearchResult'] ?? null ) ? array_values( $result['SearchResult'] ) : array(),
            'count' => isset( $result['SearchCount'] ) ? max( 0, (int)$result['SearchCount'] ) : null,
            'error' => null,
        );
    }

    /**
     * Whether the child-document collapse filter of ezfind can be used: the
     * engine is eZ Find and the filter 'ezfindcollapse' is registered.
     */
    private static function collapseAvailable( $engine )
    {
        if ( !class_exists( 'eZSolr' ) || !$engine instanceof eZSolr
             || !class_exists( 'eZFindExtendedAttributeFilterFactory' ) )
        {
            return false;
        }

        return (bool)eZFindExtendedAttributeFilterFactory::getInstance( 'ezfindcollapse' );
    }

    /**
     * A snippet from the engine's highlight: tags removed, entities decoded,
     * blanks folded, cut at SNIPPET_LENGTH characters.
     */
    public static function snippet( $highlight, $length = self::SNIPPET_LENGTH )
    {
        if ( !is_string( $highlight ) || trim( $highlight ) === '' )
        {
            return null;
        }

        $text = html_entity_decode( strip_tags( $highlight ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = trim( (string)preg_replace( '#\s+#u', ' ', $text ) );
        if ( $text === '' )
        {
            return null;
        }

        return mb_strlen( $text ) > $length ? rtrim( mb_substr( $text, 0, $length ) ) . '…' : $text;
    }

    /**
     * Bridge mode: whether the current user may read a hit. A hit that names
     * no node or object is withheld, since it cannot be checked.
     */
    private function hitReadable( $hit, array $row )
    {
        if ( $hit instanceof eZContentObjectTreeNode )
        {
            return $this->userMayReadNode( $hit );
        }
        if ( !empty( $row['node_id'] ) )
        {
            $node = eZContentObjectTreeNode::fetch( (int)$row['node_id'] );

            return $node instanceof eZContentObjectTreeNode && $this->userMayReadNode( $node );
        }
        if ( !empty( $row['object_id'] ) )
        {
            $object = eZContentObject::fetch( (int)$row['object_id'] );

            return $object instanceof eZContentObject && $this->userMayReadObject( $object );
        }

        return false;
    }

    private function hit( $hit, $personal )
    {
        if ( $hit instanceof eZContentObjectTreeNode )
        {
            $row = array(
                'node_id'          => (int)$hit->attribute( 'node_id' ),
                'object_id'        => (int)$hit->attribute( 'contentobject_id' ),
                'name'             => (string)$hit->attribute( 'name' ),
                'class_identifier' => (string)$hit->attribute( 'class_identifier' ),
                'url'              => (string)$hit->attribute( 'url_alias' ),
            );

            $object = $hit->attribute( 'object' );
            $isFind = class_exists( 'eZFindResultNode' ) && $hit instanceof eZFindResultNode;
            $language = $isFind ? $hit->attribute( 'language_code' ) : null;
            if ( ( $language === null || $language === '' ) && $hit->hasAttribute( 'current_language' ) )
            {
                $language = $hit->attribute( 'current_language' );
            }
            $row['language'] = is_string( $language ) && $language !== '' ? $language : null;
            $modified = $object instanceof eZContentObject ? (int)$object->attribute( 'modified' ) : 0;
            $row['modified'] = $modified > 0 ? gmdate( 'c', $modified ) : null;

            if ( $isFind )
            {
                $score = $hit->attribute( 'score_percent' );
                $row['score_percent'] = $score === null ? null : (int)$score;
                $snippet = self::snippet( $hit->attribute( 'highlight' ) );
                $row['snippet'] = ( $snippet !== null && $personal ) ? $this->redactor()->redactEmails( $snippet ) : $snippet;
            }

            return $row;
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
