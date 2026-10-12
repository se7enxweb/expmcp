<?php
/**
 * exp_solr_query — raw read-only queries against the Solr core.
 *
 * The index is the part of this system least visible from the source tree: it
 * holds parent documents (content_type_s=ezcontentobject) and page-level child
 * documents (content_type_s=pdf_page), and questions like "was this actually
 * indexed" or "which fields exist on that document" can only be answered here.
 *
 * Solr being unreachable is an ordinary outcome, not an exception — it is
 * reported as a result so the agent can act on it.
 */
class expMcpSolrQueryTool extends expMcpToolBase
{
    public static function description()
    {
        return 'Runs a read-only query against the Solr core used by ezfind and returns the matching '
             . 'documents. Supports Solr query syntax in "q", filter queries in "fq", field selection '
             . 'in "fl", and paging. Use this to check what is actually indexed — for example whether '
             . 'a document produced pdf_page child documents. Vector fields only show up if the core stores '
             . 'them (stored="true"); with stored="false" (Solr 10 setup) use a '
             . '{!knn} query restricted by fq=id:(...) to check whether a document has a vector.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'q' => array(
                    'type'        => 'string',
                    'description' => 'Solr query, e.g. "*:*" or "content_type_s:pdf_page".',
                ),
                'fq' => array(
                    'type'        => 'array',
                    'items'       => array( 'type' => 'string' ),
                    'description' => 'Filter queries.',
                ),
                'fl' => array(
                    'type'        => 'array',
                    'items'       => array( 'type' => 'string' ),
                    'description' => 'Fields to return. Defaults to all stored fields. Narrow this on '
                                   . 'wide documents — pdf_page docs carry the full page text.',
                ),
                'sort'  => array( 'type' => 'string',  'description' => 'Sort spec, e.g. "meta_modified_dt desc". Sorting on id fails if id is an analysed field.' ),
                'limit' => array( 'type' => 'integer', 'description' => 'Rows to return.' ),
                'offset'=> array( 'type' => 'integer', 'description' => 'Rows to skip.' ),
            ),
            'required'             => array( 'q' ),
            'additionalProperties' => false,
        );
    }

    public function run( $q, $fq = null, $fl = null, $sort = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $q, $fq, $fl, $sort, $limit, $offset ) {
            if ( !class_exists( 'eZSolrBase' ) )
            {
                return array(
                    'error' => 'eZSolrBase is unavailable — the ezfind extension is not active for this siteaccess.',
                );
            }

            $limit  = $this->clampLimit( $limit );
            $offset = max( 0, (int)$offset );

            $params = array(
                'q'     => (string)$q,
                'rows'  => $limit,
                'start' => $offset,
                'wt'    => 'json',
            );

            if ( is_array( $fq ) && $fq !== array() )
            {
                $params['fq'] = array_values( $fq );
            }

            // Without an explicit field list this core's request handler
            // returns documents with no fields at all, which reads as "found
            // but empty" and is badly misleading. Default to everything stored.
            $params['fl'] = ( is_array( $fl ) && $fl !== array() )
                ? implode( ',', $fl )
                : '*';

            if ( $sort !== null && $sort !== '' )
            {
                $params['sort'] = (string)$sort;
            }

            $solrIni    = eZINI::instance( 'solr.ini' );
            $serverUri  = $solrIni->hasVariable( 'SolrBase', 'SearchServerURI' )
                ? $solrIni->variable( 'SolrBase', 'SearchServerURI' )
                : null;

            $base     = new eZSolrBase();
            $response = $base->rawSearch( $params );

            // rawSearch returns false on transport failure rather than throwing.
            if ( $response === false || $response === null )
            {
                return array(
                    'error'      => 'Solr did not return a usable response.',
                    'server_uri' => $serverUri,
                    'hint'       => 'The Solr instance may be down. Check with '
                                  . 'extension/ezfind_server/solr.sh status.',
                    'query'      => $params,
                );
            }

            if ( is_string( $response ) )
            {
                $decoded  = json_decode( $response, true );
                $response = $decoded === null ? array( 'raw' => $this->truncate( $response, 4000 ) ) : $decoded;
            }

            // Solr meldet eine abgelehnte Abfrage (z. B. sort auf ein Feld ohne
            // docValues, Existenzabfrage auf ein Vektorfeld) als error-Block mit
            // HTTP 400. Ohne diese Weitergabe kam nur num_found=null und eine
            // leere Liste an.
            if ( isset( $response['error'] ) && !isset( $response['response'] ) )
            {
                return array(
                    'error'      => 'Solr rejected the query: ' . ( $response['error']['msg'] ?? json_encode( $response['error'] ) ),
                    'server_uri' => $serverUri,
                    'query'      => $params,
                );
            }

            $docs     = $response['response']['docs'] ?? array();
            $numFound = $response['response']['numFound'] ?? null;

            return array(
                'server_uri' => $serverUri,
                'query'      => $params,
                'num_found'  => $numFound,
                'returned'   => is_array( $docs ) ? count( $docs ) : 0,
                'offset'     => $offset,
                'has_more'   => $numFound !== null && ( $offset + count( (array)$docs ) ) < (int)$numFound,
                'docs'       => $this->trimDocs( (array)$docs ),
            );
        } );
    }

    /**
     * Vector fields hold hundreds of floats each and would swamp the response,
     * so they are replaced by their dimensionality — which is the part anyone
     * actually needs to check.
     */
    private function trimDocs( array $docs )
    {
        $trimmed = array();

        foreach ( $docs as $doc )
        {
            if ( !is_array( $doc ) )
            {
                $trimmed[] = $doc;
                continue;
            }

            $row = array();
            foreach ( $doc as $field => $value )
            {
                if ( is_array( $value ) && count( $value ) > 32 && $this->looksNumeric( $value ) )
                {
                    $row[$field] = sprintf( '<vector, %d dimensions>', count( $value ) );
                    continue;
                }

                $row[$field] = is_string( $value ) ? $this->truncate( $value, 1000 ) : $value;
            }

            $trimmed[] = $row;
        }

        return $trimmed;
    }

    private function looksNumeric( array $value )
    {
        foreach ( array_slice( $value, 0, 5 ) as $entry )
        {
            if ( !is_int( $entry ) && !is_float( $entry ) )
            {
                return false;
            }
        }

        return true;
    }
}
