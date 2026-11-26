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
    /** Rows without an explicit limit: documents are wide, ten is plenty to look at. */
    const DEFAULT_ROWS = 10;

    /** Default ceiling on the JSON size of the returned documents ([ToolSettings] SolrMaxResponseBytes). */
    const DEFAULT_MAX_BYTES = 60000;

    /** Characters kept of one string value, and of all strings of one multi-valued field together. */
    const MAX_STRING = 1000;
    const MAX_FIELD  = 4000;

    /** Elements kept of one multi-valued field. */
    const MAX_ELEMENTS = 50;

    /**
     * The fields returned when "fl" is left out: the identity of a document,
     * what it is and where it lives. All of them exist on the parent
     * documents and on the pdf_page / ezcontentobject_chunk children
     * (checked against a live core); a field a document lacks is simply
     * not in its row.
     */
    const DEFAULT_FIELDS = array(
        'id', 'content_type_s', 'meta_id_si', 'meta_main_node_id_si', 'meta_node_id_si', 'meta_name_t',
        'meta_class_identifier_ms', 'meta_language_code_ms', 'meta_main_url_alias_ms', 'meta_page_i_i',
        'meta_chunk_i_i',
    );

    /**
     * Pseudo fields allowed in "fl". Every other entry with "[", "]" or "{"
     * is refused: transformers like [subquery fromIndex=…] or [child] and
     * function queries with local params read other cores or run parsers
     * this tool does not vouch for.
     */
    const ALLOWED_PSEUDO_FIELDS = array( 'score', '[explain]' );

    /**
     * Fields that are never returned of a document of a user class while
     * [Privacy] RedactPersonalData is on: everything except these and the
     * meta_* / main_node_meta_* fields (which carry name, ids and location,
     * as exp_content_query does). The account attribute (attr_user_account_*) and the catch-all
     * text (ezf_df_text*) hold login and e-mail.
     */
    const USER_DOC_KEPT_FIELDS = array( 'id', 'content_type_s', 'timestamp', '_version_', 'score' );

    /**
     * The query parsers ({!type ...}) allowed while personal data is
     * redacted: each of them matches only the documents it returns, so the
     * filter on user documents holds. join, graph, parent, child and the
     * like run an inner query over every document and are refused; so are
     * the function parsers (frange, func, boost), whose functions read
     * scores and index statistics.
     */
    const REDACTED_PARSERS = array(
        'lucene', 'edismax', 'dismax', 'field', 'term', 'terms', 'prefix', 'raw',
        'knn', 'bool', 'complexphrase',
    );

    /**
     * The order while personal data is redacted and no sort is given: index
     * order. Relevance is computed from term statistics over the whole
     * index, user documents included, so an order by score would tell how
     * often a term occurs in them.
     */
    const REDACTED_SORT = '_docid_ asc';

    /**
     * Whitespace as Solr skips it (Java's Character.isWhitespace), as a
     * superset: every Unicode separator, not only ASCII blanks. The
     * patterns below run with /u; text that is not valid UTF-8 is refused.
     */
    const WS = '[\\s\\p{Z}\\x{1C}-\\x{1F}\\x{85}]';

    public static function description()
    {
        return 'Runs a read-only query against the Solr core used by ezfind and returns the matching '
             . 'documents. "q" goes to the /select handler, which parses it with edismax (field:value, '
             . 'AND/OR, phrases, ranges). Local params are allowed in one form only, a KNN filter in "fq" '
             . 'exactly like '
             . 'fq=["{!knn f=chunk_vector_4096_dv topK=3}[0.1, ...]"] with q="*:*" (the vector needs the '
             . 'full dimension of the field). Filter queries in "fq", field selection in "fl" (default: a '
             . 'narrow set of id, type, object/node id, name, class, language and URL alias; ["*"] for all '
             . 'stored fields; pseudo fields only score and [explain]), and paging (default 10 rows). Long '
             . 'and multi-valued values are cut, vector fields are reported by dimension only, and the '
             . 'answer is capped in size (truncated:true then). Use this to check what is actually indexed '
             . '— e.g. whether a document produced pdf_page child documents. For a search as the site '
             . 'runs it use exp_search. Vector fields are not stored in the Solr 10 setup; check one with a '
             . '{!knn} fq restricted by another fq=id:(...). While [Privacy] RedactPersonalData is on, '
             . 'e-mail addresses are masked, documents of user classes are left out of the query, and the answer '
             . 'carries no relevance: no score or [explain], sort by fields only (index order by default), no '
             . 'functions. A KNN filter then finds its topK nearest among the documents that are not of a user '
             . 'class, and its hits come back in index order, not by similarity (no score).';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'q' => array(
                    'type'        => 'string',
                    'description' => 'Solr query for the edismax parser, e.g. "*:*", "content_type_s:pdf_page" or '
                                   . '"meta_class_identifier_ms:file AND Bruch". No local params here.',
                ),
                'fq' => array(
                    'type'        => 'array',
                    'items'       => array( 'type' => 'string' ),
                    'description' => 'Filter queries; the only place for local params, and only as "{!knn f=<field> topK=<n>}[<numbers>]".',
                ),
                'fl' => array(
                    'type'        => 'array',
                    'items'       => array( 'type' => 'string' ),
                    'description' => 'Fields to return. Default: id, content_type_s, meta_id_si, meta_main_node_id_si, '
                                   . 'meta_node_id_si, meta_name_t, meta_class_identifier_ms, meta_language_code_ms, '
                                   . 'meta_main_url_alias_ms, meta_page_i_i, meta_chunk_i_i. ["*"] returns every stored '
                                   . 'field (wide: pdf_page docs carry the full page text). Globs like "attr_*" work; '
                                   . 'pseudo fields only score and [explain].',
                ),
                'sort'  => array( 'type' => 'string',  'description' => 'Sort spec, e.g. "meta_modified_dt desc". Sorting on id fails if id is an analysed field.' ),
                'limit' => array( 'type' => 'integer', 'default' => 10, 'description' => 'Rows to return. Default 10.' ),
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

            $limit  = ( $limit === null || (int)$limit <= 0 ) ? min( self::DEFAULT_ROWS, $this->clampLimit( null ) ) : $this->clampLimit( $limit );
            $offset = max( 0, (int)$offset );

            $fields = ( is_array( $fl ) && $fl !== array() ) ? array_values( array_map( 'strval', $fl ) ) : self::DEFAULT_FIELDS;
            $refused = self::refusedFieldEntries( $fields );
            if ( $refused !== array() )
            {
                return array(
                    'error' => 'Refused fl entries: ' . implode( ', ', $refused ) . '.',
                    'hint'  => 'fl takes field names and globs; of the pseudo fields only score and [explain] are allowed '
                             . '(transformers such as [subquery] or [child], local params, functions, $references and name:field aliases are not).',
                );
            }

            $filters = is_array( $fq ) ? array_values( array_map( 'strval', $fq ) ) : array();
            $parts   = array_merge( array( (string)$q, (string)$sort ), $filters );
            $crossCore = self::crossCoreParts( $parts );
            if ( $crossCore !== array() )
            {
                return array(
                    'error' => 'Refused: the query reaches into another core (' . implode( ', ', $crossCore ) . ').',
                    'hint'  => 'This tool reads the core of this siteaccess only.',
                );
            }

            // Local params are not parsed here and second-guessed; they are
            // allowed in one exact form, a KNN filter. Every other {!...},
            // _query_ or _val_ -- in whatever spelling Solr would still
            // read -- is refused.
            $localParams = self::localParamParts( (string)$q, (string)$sort, $filters );
            if ( $localParams !== array() )
            {
                return array(
                    'error' => 'Refused local params: ' . implode( ', ', $localParams ) . '.',
                    'hint'  => 'Local params are allowed only as a KNN filter of exactly this form: '
                             . 'fq=["{!knn f=<vector field> topK=<n>}[<numbers>]"].',
                );
            }

            // While personal data is redacted, user documents are filtered out
            // below. A parser that maps the hits of an inner query onto other
            // documents (join, graph, block join) or a function over the whole
            // index (docfreq, ttf, ...) would still read them; only parsers
            // that match the documents they return are let through.
            $personal = $this->redacting();
            if ( $personal )
            {
                $unsafe = array_merge( self::unsafeQueryParts( $parts ), self::scoreFieldEntries( $fields ) );
                if ( $sort !== null && $sort !== '' && !self::plainSort( (string)$sort ) )
                {
                    $unsafe[] = 'sort ' . $sort;
                }
                if ( $unsafe !== array() )
                {
                    return array(
                        'error' => 'Refused while personal data is redacted: ' . implode( ', ', $unsafe ) . '.',
                        'hint'  => 'Allowed local params: ' . implode( ', ', self::REDACTED_PARSERS )
                                 . '; no functions, no score or [explain] in fl, sort only by fields ("meta_modified_dt desc"). '
                                 . 'Each of them would read documents of user classes past the filter, or the term statistics they feed.',
                    );
                }
            }

            $params = array(
                'q'     => (string)$q,
                'rows'  => $limit,
                'start' => $offset,
                'wt'    => 'json',
                // An explicit field list always: without one this core's
                // request handler returns documents with no fields at all,
                // which reads as "found but empty".
                'fl'    => implode( ',', $fields ),
            );

            // Whether a document belongs to a user class is read from its
            // class field, so that field is always fetched while personal
            // data is redacted -- otherwise an fl without it would let the
            // full text of user documents through -- and dropped again when
            // it was not asked for.
            $addedClass = $personal && !self::fieldRequested( $fields, 'meta_class_identifier_ms' );
            if ( $addedClass )
            {
                $params['fl'] .= ',meta_class_identifier_ms';
            }

            // Redacting only the answer would leave user documents open to
            // the query itself: q, fq and sort on their account or text
            // fields, read back through num_found and the order of ids, give
            // the data away one letter at a time. They are left out instead.
            //
            // A {!knn} filter is not narrowed by the other filters: Solr
            // collects its topK nearest over the whole index first, and a
            // plain exclusion fq then removes the user documents among them
            // (topK=500 gave 499 hits). num_found would tell how many user
            // documents lie near a vector. The exclusion therefore becomes
            // the KNN filter's preFilter, rebuilt here from the one form
            // KNN_FILTER lets through; a client cannot name a preFilter.
            if ( $personal )
            {
                $exclusion = self::userDocsExclusion( self::userClassIdentifiers() );
                $prefilter = self::withKnnPrefilter( $filters, self::KNN_PREFILTER_PARAM );
                if ( $prefilter !== $filters )
                {
                    $params[self::KNN_PREFILTER_PARAM] = $exclusion;
                }
                $filters   = $prefilter;
                $filters[] = $exclusion;
            }

            if ( $filters !== array() )
            {
                $params['fq'] = $filters;
            }

            if ( $sort !== null && $sort !== '' )
            {
                $params['sort'] = (string)$sort;
            }
            elseif ( $personal )
            {
                $params['sort'] = self::REDACTED_SORT;
            }

            $solrIni    = eZINI::instance( 'solr.ini' );
            $serverUri  = $solrIni->hasVariable( 'SolrBase', 'SearchServerURI' )
                ? $solrIni->variable( 'SolrBase', 'SearchServerURI' )
                : null;

            $base     = new eZSolrBase();
            $response = $base->rawSearch( $params );

            // rawSearch returns false on transport failure rather than throwing,
            // and also when Solr answered with something other than JSON
            // (the HTML page of a 404 for a core that does not exist).
            if ( $response === false || $response === null )
            {
                return array(
                    'error'       => 'Solr did not return a usable response.',
                    'server_uri'  => $serverUri,
                    'http_status' => self::lastHttpStatus( $base ),
                    'hint'        => self::failureHint( self::lastHttpStatus( $base ) ),
                    'query'       => $this->echoParams( $params ),
                );
            }

            if ( is_string( $response ) )
            {
                $decoded  = json_decode( $response, true );
                $response = $decoded === null ? array( 'raw' => $this->truncate( $response, 4000 ) ) : $decoded;
            }

            // Solr reports a rejected query (sort on a field without
            // docValues, an existence query on a vector field, a parser
            // error) as an error block with HTTP 400. Without passing it on
            // only num_found=null and an empty list arrived.
            if ( isset( $response['error'] ) && !isset( $response['response'] ) )
            {
                return array(
                    'error'      => 'Solr rejected the query: ' . ( $response['error']['msg'] ?? json_encode( $response['error'] ) ),
                    'server_uri' => $serverUri,
                    'query'      => $params,
                );
            }

            $docs     = (array)( $response['response']['docs'] ?? array() );
            $numFound = $response['response']['numFound'] ?? null;

            $rows = array();
            // Still redacted here: a document carrying attr_user_account_*
            // whose class field the filter above did not catch.
            $userClasses = $personal ? self::userClassIdentifiers() : array();
            foreach ( $docs as $doc )
            {
                if ( !is_array( $doc ) )
                {
                    $rows[] = $doc;
                    continue;
                }
                if ( $personal )
                {
                    $doc = self::redactPersonalDoc( $doc, $this->redactor(), $userClasses );
                    if ( $addedClass )
                    {
                        unset( $doc['meta_class_identifier_ms'] );
                    }
                }
                $rows[] = $this->trimDoc( $doc );
            }

            // Unset: DEFAULT_MAX_BYTES. 0 (or less): no cap of this tool, as
            // with ResponseMaxBytes; expMcpPresenter's limit still applies.
            $maxBytes = (int)$this->setting( 'ToolSettings', 'SolrMaxResponseBytes', self::DEFAULT_MAX_BYTES );
            $echo     = $this->echoParams( $params );
            $cut      = 0;
            if ( $maxBytes > 0 )
            {
                // The envelope (query echo, counts, hint) counts against the cap too.
                $envelope = strlen( (string)json_encode( array( $serverUri, $echo, $numFound ) ) ) + 600;
                list( $rows, $cut ) = self::capDocs( $rows, max( 0, $maxBytes - $envelope ) );
            }

            return array(
                'server_uri' => $serverUri,
                'query'      => $echo,
                'num_found'  => $numFound,
                'returned'   => count( $rows ),
                'offset'     => $offset,
                'has_more'   => $numFound !== null && ( $offset + count( $rows ) ) < (int)$numFound,
                'docs'       => $rows,
            ) + ( $cut > 0 ? array(
                'truncated' => true,
                'omitted'   => $cut,
                'hint'      => "The answer was capped at {$maxBytes} bytes; {$cut} document(s) of this page were left out. "
                             . 'Narrow fl or lower limit (or page on with offset).',
            ) : array() );
        } );
    }

    /**
     * The request as it is echoed in the answer: a KNN filter carries the
     * whole vector (thousands of numbers), so long q/fq values are cut.
     */
    private function echoParams( array $params )
    {
        $params['q'] = $this->truncate( $params['q'], 300 );
        if ( isset( $params['fq'] ) )
        {
            $params['fq'] = array_map( function ( $filter ) {
                return $this->truncate( $filter, 300 );
            }, $params['fq'] );
        }

        return $params;
    }

    /**
     * The fl entries (after splitting on commas and blanks) that are refused:
     * every one with "[", "]" or "{" that is not an allowed pseudo field.
     *
     * @param string[] $fields
     * @return string[]
     */
    public static function refusedFieldEntries( array $fields )
    {
        $refused = array();
        foreach ( $fields as $entry )
        {
            // A transformer with arguments ([subquery fromIndex=x]) is cut
            // apart by the split; each piece still carries a bracket.
            foreach ( preg_split( '#[\s,]+#', (string)$entry, -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $token )
            {
                if ( in_array( strtolower( $token ), self::ALLOWED_PSEUDO_FIELDS, true ) )
                {
                    continue;
                }
                // Only field names and globs. Everything else Solr reads in fl
                // is refused: transformers and local params ([...], {!...}),
                // functions (...(...)), parameter references ($x) and aliases
                // (name:field) -- an alias could put any field under a meta_*
                // name, which the redaction of user documents keeps, or hide
                // the class field it relies on.
                if ( !preg_match( '#^[A-Za-z0-9_*?.\-]+$#', $token ) )
                {
                    $refused[] = $token;
                }
            }
        }

        return array_values( array_unique( $refused ) );
    }

    /**
     * Parts of q, fq or sort that name another core: {!join fromIndex=…},
     * a [subquery] transformer's fromIndex, or shards.
     *
     * @param string[] $parts
     * @return string[]
     */
    public static function crossCoreParts( array $parts )
    {
        $found = array();
        foreach ( $parts as $part )
        {
            // Read as Solr reads it: a quoted _query_ value is unescaped
            // before its local params are parsed, so fromInde\x= or
            // fromInde\u0078= is fromIndex= there. Every level of nesting
            // unescapes once more.
            $part = self::unescapeFully( (string)$part );
            if ( $part === null )
            {
                $found[] = 'unresolvable escapes';
                continue;
            }
            // Every way Solr offers into another core or collection: the
            // join's fromIndex, distributed search (shards), the
            // cross-collection join (method=crossCollection, the xcjf
            // parser, collection/zkHost/solrUrl).
            $hits = preg_match_all( '#(?<![\w.])(fromIndex|shards|collection|zkHost|solrUrl)' . self::WS . '*=|\b(crossCollection|xcjf)\b#iu', (string)$part, $m, PREG_SET_ORDER );
            if ( $hits === false )
            {
                $found[] = 'unreadable text';
                continue;
            }
            if ( $hits )
            {
                foreach ( $m as $match )
                {
                    $found[] = $match[1] !== '' ? $match[1] : $match[2];
                }
            }
        }

        return array_values( array_unique( $found ) );
    }

    /**
     * A query string with Lucene's escapes resolved (\uXXXX and \c), as
     * often as they nest.
     *
     * @return string|null null when they cannot be resolved (a regex
     *         failure, or nesting deeper than any real query): the caller
     *         refuses then instead of checking still escaped text.
     */
    public static function unescapeFully( $text )
    {
        for ( $i = 0; $i < 16; $i++ )
        {
            $next = preg_replace_callback( '#\\\\(?:u([0-9A-Fa-f]{4})|(.))#su', function ( $m ) {
                $char = ( $m[1] ?? '' ) !== '' ? mb_chr( hexdec( $m[1] ), 'UTF-8' ) : $m[2];

                return $char === false ? '' : $char;
            }, $text );
            if ( $next === null )
            {
                return null;
            }
            if ( $next === $text )
            {
                return $text;
            }
            $text = $next;
        }

        return null;
    }

    /**
     * Parts of q, fq or sort that would read documents of user classes past
     * the filter: a local-params parser outside REDACTED_PARSERS (every
     * {!name and every type=name, at any depth), or a function.
     *
     * @param string[] $parts
     * @return string[]
     */
    public static function unsafeQueryParts( array $parts )
    {
        $found = array();
        foreach ( $parts as $part )
        {
            $part = self::unescapeFully( (string)$part );
            if ( $part === null )
            {
                $found[] = 'unresolvable escapes';
                continue;
            }
            $ws = self::WS;
            // What follows {! must read plainly as a name or a key; anything
            // else is refused rather than guessed at.
            $starts = preg_match_all( "#\\{!{$ws}*+(?![A-Za-z_}])#u", $part );
            $named  = preg_match_all( "#\\{!{$ws}*+([A-Za-z_][\\w.]*+)(?!{$ws}*=)#u", $part, $m );
            $typed  = preg_match_all( "#(?<![\\w.])type{$ws}*={$ws}*['\"]?([^\\s'\"}]*)#iu", $part, $t );
            $funcs  = preg_match_all( "#(?<![\\w.])([A-Za-z_]\\w*){$ws}*\\(#u", $part, $f );
            if ( $starts === false || $named === false || $typed === false || $funcs === false )
            {
                $found[] = 'unreadable text';
                continue;
            }
            if ( $starts > 0 )
            {
                $found[] = 'unreadable local params';
            }
            $types = array_merge( $m[1], $t[1] );
            foreach ( $types as $type )
            {
                if ( !in_array( strtolower( $type ), self::REDACTED_PARSERS, true ) )
                {
                    $found[] = '{!' . $type . '}';
                }
            }
            // Any function: query() gives a score, docfreq(), ttf(), idf()
            // and the like count over the whole index.
            if ( $funcs > 0 )
            {
                foreach ( $f[1] as $function )
                {
                    if ( !in_array( strtoupper( $function ), array( 'AND', 'OR', 'NOT' ), true ) )
                    {
                        $found[] = strtolower( $function ) . '()';
                    }
                }
            }
        }

        return array_values( array_unique( $found ) );
    }

    /**
     * The filter query that leaves out the documents of the user classes.
     *
     * @param string[] $userClasses
     */
    public static function userDocsExclusion( array $userClasses )
    {
        $terms = array_map( function ( $identifier ) {
            return '"' . addcslashes( (string)$identifier, '"\\' ) . '"';
        }, $userClasses !== array() ? array_values( $userClasses ) : array( 'user' ) );

        return '-meta_class_identifier_ms:(' . implode( ' OR ', $terms ) . ')';
    }

    /** The one form of local params allowed: a KNN filter on a vector. */
    const KNN_FILTER = '#^\\{!knn f=[A-Za-z0-9_]+ topK=[1-9][0-9]{0,3}\\}\\[[0-9eE.,+\\- ]*\\]$#D';

    /** The request parameter that carries the user-document exclusion into a KNN filter's preFilter. */
    const KNN_PREFILTER_PARAM = 'expmcp_ux';

    /**
     * The filters with every KNN filter (KNN_FILTER) rebuilt to take its
     * preFilter from the request parameter $param; all other filters are
     * returned unchanged. Only the exact form KNN_FILTER describes is
     * rewritten, so the result never carries a preFilter of the client's.
     *
     * @param string[] $filters
     * @return string[]
     */
    public static function withKnnPrefilter( array $filters, $param )
    {
        $param = preg_replace( '#[^A-Za-z0-9_]#', '', (string)$param );
        foreach ( $filters as $i => $filter )
        {
            if ( preg_match( self::KNN_FILTER, (string)$filter ) )
            {
                $filters[$i] = preg_replace( '#^(\\{!knn f=[A-Za-z0-9_]+ topK=[0-9]+)\\}#', '$1 preFilter=\\$' . $param . '}', (string)$filter, 1 );
            }
        }

        return $filters;
    }

    /**
     * The HTTP status of the last request of $base, or null when there was
     * no answer at all (eZSolrBase keeps it in a protected property).
     */
    public static function lastHttpStatus( $base )
    {
        if ( !is_object( $base ) || !property_exists( $base, 'LastHTTPStatusCode' ) )
        {
            return null;
        }
        $status = ( new ReflectionProperty( $base, 'LastHTTPStatusCode' ) )->getValue( $base );

        return is_int( $status ) && $status > 0 ? $status : null;
    }

    /**
     * What a failed request most likely means, by its HTTP status: no
     * status is no connection, 404 or 405 a core (or path) that does not
     * exist -- Solr 10 answers a POST to /solr/<unknown core>/select with
     * 405 (measured), not 404 --, 401/403 the credentials.
     */
    public static function failureHint( $status )
    {
        if ( $status === null )
        {
            return 'No HTTP answer: the Solr instance may be down or unreachable. Check with '
                 . 'extension/ezfind_server/solr.sh status.';
        }
        if ( $status === 404 || $status === 405 )
        {
            return "Solr answered HTTP {$status}: it runs, but the core (or path) in [SolrBase] SearchServerURI does not "
                 . 'exist. Check the core name for this siteaccess.';
        }
        if ( $status === 401 || $status === 403 )
        {
            return "Solr answered HTTP {$status}: the credentials ([SolrBase] SearchServerUserPass) were refused.";
        }

        return "Solr answered HTTP {$status} without a readable JSON body; the Solr log has the details.";
    }

    /**
     * The parts of a request that carry local params other than one KNN
     * filter (KNN_FILTER, compared with the raw fq). Checked on the
     * unescaped text, so an escaped or encoded {! counts too; text whose
     * escapes cannot be resolved is refused.
     *
     * @param string[] $filters
     * @return string[] labels of the refused parts
     */
    public static function localParamParts( $q, $sort, array $filters )
    {
        $found = array();
        $parts = array( 'q' => $q, 'sort' => $sort );
        foreach ( array_values( $filters ) as $i => $filter )
        {
            $parts["fq[{$i}]"] = $filter;
        }
        foreach ( $parts as $label => $part )
        {
            $part = (string)$part;
            if ( str_starts_with( $label, 'fq[' ) && preg_match( self::KNN_FILTER, $part ) )
            {
                continue;
            }
            $plain = self::unescapeFully( $part );
            if ( $plain === null || preg_match( '#\\{!|(?<![\\w.])_(?:query|val)_(?![\\w.])#i', $plain ) )
            {
                $found[] = $label;
            }
        }

        return $found;
    }

    /**
     * The fl entries that carry a score while personal data is redacted.
     *
     * @param string[] $fields
     * @return string[]
     */
    public static function scoreFieldEntries( array $fields )
    {
        $found = array();
        foreach ( $fields as $entry )
        {
            foreach ( preg_split( '#[\s,]+#', (string)$entry, -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $token )
            {
                if ( in_array( strtolower( $token ), array( 'score', '[explain]' ), true ) )
                {
                    $found[] = $token;
                }
            }
        }

        return array_values( array_unique( $found ) );
    }

    /**
     * Whether a sort spec orders by stored fields only: "field asc|desc",
     * comma-separated, never score.
     */
    public static function plainSort( $sort )
    {
        foreach ( explode( ',', (string)$sort ) as $clause )
        {
            if ( !preg_match( '#^\s*([A-Za-z_][\w.]*)\s+(?:asc|desc)\s*$#i', $clause, $m ) || strtolower( $m[1] ) === 'score' )
            {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a field list (names and globs; "*" is a glob) returns the
     * given field.
     *
     * @param string[] $fields
     */
    public static function fieldRequested( array $fields, $name )
    {
        foreach ( $fields as $entry )
        {
            foreach ( preg_split( '#[\s,]+#', (string)$entry, -1, PREG_SPLIT_NO_EMPTY ) as $part )
            {
                if ( $part === $name || fnmatch( $part, $name ) )
                {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a field holds a dense vector. By name: the convention here is
     * <prefix>_<dim>_dv; anything with "vector" in it counts as well.
     */
    public static function isVectorField( $name )
    {
        $name = strtolower( (string)$name );

        return str_ends_with( $name, '_dv' ) || str_contains( $name, 'vector' );
    }

    /**
     * Personal data in one Solr document ([Privacy] RedactPersonalData):
     * a document of a user class (or one carrying an attr_user_account_*
     * field) keeps only its meta_* / main_node_meta_* fields and
     * USER_DOC_KEPT_FIELDS, every
     * other non-empty value becomes "[redacted]"; in every document e-mail
     * addresses in the strings are masked.
     *
     * @param string[] $userClasses Identifiers of the classes with an ezuser attribute.
     */
    public static function redactPersonalDoc( array $doc, expMcpRedactor $redactor, array $userClasses )
    {
        $classes = (array)( $doc['meta_class_identifier_ms'] ?? array() );
        $isUser  = array_intersect( array_map( 'strval', $classes ), $userClasses ) !== array();
        if ( !$isUser )
        {
            foreach ( array_keys( $doc ) as $field )
            {
                if ( str_starts_with( (string)$field, 'attr_user_account_' ) )
                {
                    $isUser = true;
                    break;
                }
            }
        }

        foreach ( $doc as $field => $value )
        {
            $field = (string)$field;
            if ( $isUser && !preg_match( '#^(?:main_node_)?meta_#', $field ) && !in_array( $field, self::USER_DOC_KEPT_FIELDS, true )
                 && $value !== null && $value !== '' && $value !== array() && !is_bool( $value ) )
            {
                $doc[$field] = '[redacted]';
                continue;
            }
            $doc[$field] = $redactor->redactEmailsDeep( $value );
        }

        return $doc;
    }

    /**
     * Identifiers of the content classes that carry a user account
     * (ezuser) attribute; "user" when the kernel cannot be asked.
     *
     * @return string[]
     */
    public static function userClassIdentifiers()
    {
        $identifiers = array( 'user' );
        if ( !class_exists( 'eZContentClassAttribute' ) || !class_exists( 'eZContentClass' ) )
        {
            return $identifiers;
        }

        try
        {
            $attributes = eZContentClassAttribute::fetchFilteredList( array( 'data_type_string' => 'ezuser', 'version' => 0 ), false );
            foreach ( is_array( $attributes ) ? $attributes : array() as $row )
            {
                $identifier = eZContentClass::classIdentifierByID( (int)$row['contentclass_id'] );
                if ( is_string( $identifier ) && $identifier !== '' )
                {
                    $identifiers[] = $identifier;
                }
            }
        }
        catch ( Throwable $e )
        {
            // The fallback is the stock user class.
        }

        return array_values( array_unique( $identifiers ) );
    }

    /**
     * Keeps whole documents while the JSON of all of them stays within
     * $maxBytes; the rest of the page is left out.
     *
     * @return array array( docs kept, number left out )
     */
    public static function capDocs( array $docs, $maxBytes )
    {
        $kept  = array();
        $bytes = 2;
        foreach ( $docs as $doc )
        {
            // Measured as the client may get it: slashes and non-ASCII escaped.
            $size = strlen( (string)json_encode( $doc ) ) + 1;
            if ( $bytes + $size > $maxBytes )
            {
                break;
            }
            $bytes += $size;
            $kept[] = $doc;
        }

        return array( $kept, count( $docs ) - count( $kept ) );
    }

    /**
     * One document cut to size. Vector fields hold hundreds of floats each
     * and are replaced by their dimension — the part anyone needs to check —
     * whatever their name or the shape of the values. Strings are cut at
     * MAX_STRING characters; a multi-valued field keeps at most MAX_ELEMENTS
     * values and MAX_FIELD characters in all.
     */
    private function trimDoc( array $doc )
    {
        $row = array();
        foreach ( $doc as $field => $value )
        {
            if ( is_array( $value ) && ( self::isVectorField( $field ) || ( count( $value ) > 32 && $this->looksNumeric( $value ) ) ) )
            {
                $row[$field] = sprintf( '<vector, %d dimensions>', count( $value ) );
                continue;
            }
            if ( self::isVectorField( $field ) && is_string( $value ) && strlen( $value ) > 64 )
            {
                $row[$field] = sprintf( '<vector, %d chars>', strlen( $value ) );
                continue;
            }

            if ( is_string( $value ) )
            {
                $row[$field] = $this->truncate( $value, self::MAX_STRING );
                continue;
            }

            if ( is_array( $value ) )
            {
                $row[$field] = $this->trimList( $value );
                continue;
            }

            $row[$field] = $value;
        }

        return $row;
    }

    private function trimList( array $values )
    {
        $kept   = array();
        $budget = self::MAX_FIELD;
        $count  = count( $values );
        $i      = 0;

        foreach ( $values as $value )
        {
            if ( $i >= self::MAX_ELEMENTS || $budget <= 0 )
            {
                break;
            }
            if ( is_string( $value ) )
            {
                $value   = $this->truncate( $value, max( 1, min( self::MAX_STRING, $budget ) ) );
                $budget -= mb_strlen( $value );
            }
            $kept[] = $value;
            $i++;
        }

        if ( $i < $count )
        {
            $kept[] = sprintf( '… [%d more values]', $count - $i );
        }

        return $kept;
    }

    /**
     * A vector by its values: numbers, at least one of them a float. A long
     * list of integers (node ids, path elements) is not one.
     */
    private function looksNumeric( array $value )
    {
        $float = false;
        foreach ( array_slice( $value, 0, 5 ) as $entry )
        {
            if ( !is_int( $entry ) && !is_float( $entry ) )
            {
                return false;
            }
            $float = $float || is_float( $entry );
        }

        return $float;
    }
}
