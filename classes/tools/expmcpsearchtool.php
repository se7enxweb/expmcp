<?php
/**
 * exp_search — full-text search through eZSearch::search(), the call behind
 * content/search, with whatever engine the installation uses (the built-in
 * engine, eZ Find/Solr, ...). Not the ezfind/search page: its vector
 * re-ranking is not applied. Solr child documents are searched and folded
 * into their object with ezfind's 'ezfindcollapse' filter where it exists;
 * query elevation is off (see search()).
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

    /**
     * Words a plain-text query keeps. With Solr every word becomes one clause
     * per query field (about 80 on a measured core), and Solr refuses a query
     * above maxClauseCount (1024): measured, 14 words failed on one core, 19 on
     * two others. Ten words leave room for a class filter
     * changing the field list and for the phrase boosts.
     */
    const MAX_WORDS = 10;

    /** Letter-only words up to this length are dropped first when shortening. */
    const SHORT_WORD_LENGTH = 3;

    /** The Solr field that carries a document's language. */
    const LANGUAGE_FIELD = 'meta_language_code_ms';

    public static function description()
    {
        return 'Full-text search through eZSearch::search(), the same call as content/search, with the configured '
             . 'engine (eZ Find/Solr or the built-in one) — without the vector re-ranking of ezfind/search, so the '
             . 'order can differ from the site\'s search page. Optionally below subtree node ids, for class '
             . 'identifiers and a section, sorted and paged. Text: plain words are lowercased and stripped of '
             . 'punctuation (a trailing ? is not a wildcard then), duplicates removed, and a text above '
             . self::MAX_WORDS . ' words is shortened (short words dropped first; the answer says so), because '
             . 'Solr refuses queries with more than maxClauseCount clauses. Operators keep the text as given: '
             . '"a phrase" in quotes, fuzzy word~, wildcard wor* or wo?d, AND/OR/NOT, +word/-word. With Solr the '
             . 'site\'s language filter applies (ezfind.ini [LanguageSearch]); every answer names it in '
             . 'language_filter. language: a locale such as ger-DE, or "all" for no language filter. Child '
             . 'documents (PDF pages, text chunks) are searched and folded into their object (collapse, default '
             . 'true: every object once, total counts objects; false lists each matching page or chunk). A hit '
             . 'found through a child document has page (PDF page number) or chunk (chunk index from 0) and its '
             . 'snippet. Query elevation (elevate.xml) is not applied. Runs as [Services] ServiceUserLogin '
             . '(anonymous when empty): the hits are what that account may read. Each hit has node id, object id, '
             . 'name, class, URL alias, language, modified and, with Solr, score_percent and a snippet. Use '
             . 'exp_content_query for a structured listing without full text, and exp_solr_query for raw index '
             . 'diagnostics.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'text'             => array( 'type' => 'string', 'description' => 'The search text. Plain words (at most ' . self::MAX_WORDS . ' are kept), or Solr syntax: "phrase", word~, wor*, AND/OR/NOT, +word/-word.' ),
                'subtree'          => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ),
                                             'description' => 'Only below these node ids.' ),
                'class_identifier' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ),
                                             'description' => 'Only these content classes.' ),
                'section_id'       => array( 'type' => 'integer', 'description' => 'Only this section.' ),
                'sort'             => array( 'type' => 'string', 'enum' => array( 'relevance', 'published', 'modified', 'name' ),
                                             'description' => 'Sort order where the engine supports it (default relevance).' ),
                'collapse'         => array( 'type' => 'boolean',
                                             'description' => 'Fold child documents (PDF pages, chunks) into their object (default true; Solr only). false lists every matching page or chunk as its own hit.' ),
                'language'         => array( 'type' => 'string',
                                             'description' => 'Solr only: search this language (a locale such as ger-DE) or "all" languages instead of the site\'s language filter.' ),
                'limit'            => array( 'type' => 'integer', 'description' => 'Hits to return.' ),
                'offset'           => array( 'type' => 'integer', 'description' => 'Hits to skip.' ),
            ),
            'required'             => array( 'text' ),
            'additionalProperties' => false,
        );
    }

    public function run( string $text, $subtree = null, $class_identifier = null, $section_id = null, $sort = null,
                         $limit = null, $offset = null, $collapse = null, $language = null )
    {
        return $this->guard( function () use ( $text, $subtree, $class_identifier, $section_id, $sort, $limit, $offset, $collapse, $language ) {
            if ( trim( $text ) === '' )
            {
                return array( 'error' => 'The search text is empty.' );
            }

            $engine = eZSearch::getEngine();
            if ( !is_object( $engine ) )
            {
                return array( 'error' => 'No search engine is configured (site.ini [SearchSettings] SearchEngine).' );
            }
            $isSolr = class_exists( 'eZSolr' ) && $engine instanceof eZSolr;

            $prepared = self::prepareText( $text );
            if ( $prepared['text'] === '' )
            {
                return array( 'error' => 'Nothing searchable is left of the text once punctuation is removed.',
                              'text'  => $text );
            }

            $languageMode = null;
            if ( $language !== null && trim( (string)$language ) !== '' )
            {
                if ( !$isSolr )
                {
                    return array( 'error' => 'language is only supported with eZ Find/Solr; the engine is ' . get_class( $engine ) . '.' );
                }
                $languageMode = self::languageMode( (string)$language );
                if ( $languageMode === null )
                {
                    return array( 'error' => "Invalid language: {$language}.",
                                  'hint'  => 'Pass a locale such as ger-DE or eng-GB, or "all".' );
                }
                if ( $languageMode !== 'all' && !eZContentLanguage::fetchByLocale( $languageMode ) instanceof eZContentLanguage )
                {
                    return array( 'error' => "Unknown language: {$languageMode}.",
                                  'hint'  => 'exp_content_meta with action languages lists the locales of this installation, or pass "all".' );
                }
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

            $collapseAvailable = self::collapseAvailable( $engine );
            $collapsed         = $collapse !== false && $collapseAvailable;
            $params            = self::solrParams( $params, $isSolr, $collapseAvailable, $collapsed, $languageMode );

            $siteIni = eZINI::instance();
            $findIni = $isSolr ? eZINI::instance( 'ezfind.ini' ) : null;
            $languageFilter = $isSolr ? self::describeLanguageFilter( $siteIni, $findIni, $languageMode ) : null;

            $login    = expMcpIdentity::serviceLogin( $this->ini );
            $restore  = $languageMode !== null ? self::liftLanguageFilter( $siteIni, $findIni ) : array();
            $searched = $prepared['text'];
            try
            {
                $result = $this->asServiceUser( static function () use ( $searched, $params ) {
                    return eZSearch::search( $searched, $params );
                } );
            }
            catch ( RuntimeException $e )
            {
                return array( 'error' => $e->getMessage(),
                              'hint'  => $this->runAsCurrentUser ? 'The search failed for the current user.' : 'Check [Services] ServiceUserLogin in expmcp.ini.' );
            }
            finally
            {
                self::restoreSettings( $restore );
            }

            $evaluated = self::evaluateResult( $result );
            if ( $evaluated['error'] !== null )
            {
                $failed = array(
                    'error'  => 'The search failed: ' . $evaluated['error'],
                    'engine' => get_class( $engine ),
                    'text'   => $text,
                ) + self::textReport( $prepared );
                if ( $languageFilter !== null )
                {
                    $failed['language_filter'] = $languageFilter;
                }
                $failed['hint'] = self::errorHint( $evaluated['error'], $prepared );

                return $failed;
            }

            $childHits = $isSolr ? self::childHighlights( self::highlighting( $result ), self::hitGuids( $evaluated['hits'], $engine ) ) : array();

            $personal = $this->redacting();
            $rows     = array();
            $withheld = 0;
            foreach ( $evaluated['hits'] as $index => $hit )
            {
                $row = $this->hit( $hit, $personal, $childHits[$index] ?? null );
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
            ) + self::textReport( $prepared ) + array(
                'as_user'   => $this->runAsCurrentUser ? '(current user)' : ( $login === '' ? '(anonymous)' : $login ),
                'sort'      => $sortName,
                'collapsed' => $collapsed,
            );
            if ( $languageFilter !== null )
            {
                $answer['language_filter'] = $languageFilter;
            }
            $answer += $this->page( $rows, $total, $offset, $limit );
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
                $answer['hint'] = self::noHitsHint( $languageFilter );
            }

            return $answer;
        } );
    }

    /**
     * The search text as it goes to the engine.
     *
     * Without operators the text is normalised like the site search does it
     * (extension/ezfind/modules/ezfind/search.php): lowercased, everything but
     * letters, digits and blanks replaced by a blank. That keeps a question
     * mark from becoming a wildcard (measured: "fraction?" 0 hits,
     * "fraction" over a thousand without collapse). A text above MAX_WORDS words is then
     * shortened: duplicates out, then letter-only words up to
     * SHORT_WORD_LENGTH characters, then the longest MAX_WORDS words are
     * kept in their order.
     *
     * With operators (quotes, ~, *, AND/OR/NOT, a leading + or -) the text
     * goes through as given: rewriting it would change what the caller asked.
     *
     * @return array{text: string, operators: bool, normalised: bool, shortened: bool, dropped: string[], words: int}
     */
    public static function prepareText( $text )
    {
        $text = trim( (string)$text );
        if ( self::hasOperators( $text ) )
        {
            return array( 'text' => $text, 'operators' => true, 'normalised' => false, 'shortened' => false,
                          'dropped' => array(), 'words' => count( self::words( $text ) ) );
        }

        $normalised = (string)preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', mb_strtolower( $text, 'UTF-8' ) );
        $words      = self::words( $normalised );
        $count      = count( $words );
        $dropped    = array();

        if ( $count > self::MAX_WORDS )
        {
            $kept = array_values( array_unique( $words ) );
            if ( count( $kept ) > self::MAX_WORDS )
            {
                $long = array_values( array_filter( $kept, static function ( $word ) {
                    return !preg_match( '/^\p{L}+$/u', $word ) || mb_strlen( $word, 'UTF-8' ) > self::SHORT_WORD_LENGTH;
                } ) );
                // Only short words: dropping them all would leave nothing.
                $kept = $long !== array() ? $long : $kept;
            }
            if ( count( $kept ) > self::MAX_WORDS )
            {
                $positions = array_keys( $kept );
                usort( $positions, static function ( $a, $b ) use ( $kept ) {
                    $byLength = mb_strlen( $kept[$b], 'UTF-8' ) <=> mb_strlen( $kept[$a], 'UTF-8' );
                    return $byLength !== 0 ? $byLength : $a <=> $b;
                } );
                $positions = array_slice( $positions, 0, self::MAX_WORDS );
                sort( $positions );
                $kept = array_map( static function ( $position ) use ( $kept ) { return $kept[$position]; }, $positions );
            }
            $dropped = array_values( array_diff( array_unique( $words ), $kept ) );
            $words   = $kept;
        }

        $searched = implode( ' ', $words );

        return array(
            'text'       => $searched,
            'operators'  => false,
            'normalised' => $searched !== $text,
            'shortened'  => count( $words ) < $count,
            'dropped'    => $dropped,
            'words'      => $count,
        );
    }

    /**
     * Whether the text uses query syntax the caller meant: quotes, ~, *,
     * AND/OR/NOT in capitals, or a word with a leading + or -.
     */
    public static function hasOperators( $text )
    {
        $text = (string)$text;

        return strpbrk( $text, '"~*' ) !== false
            || preg_match( '/(^|\s)(AND|OR|NOT)(\s|$)/u', $text ) === 1
            || preg_match( '/(^|\s)[+-][\p{L}\p{N}"(]/u', $text ) === 1;
    }

    private static function words( $text )
    {
        return preg_split( '/\s+/u', trim( (string)$text ), -1, PREG_SPLIT_NO_EMPTY ) ?: array();
    }

    /**
     * What the answer says about the text: the text that was searched when
     * it differs from the one given, and why.
     */
    private static function textReport( array $prepared )
    {
        $report = array();
        if ( $prepared['normalised'] )
        {
            $report['searched_text'] = $prepared['text'];
        }
        if ( $prepared['shortened'] )
        {
            $report['shortened'] = 'The text had ' . $prepared['words'] . ' words; it was shortened to '
                                 . count( self::words( $prepared['text'] ) ) . ' (at most ' . self::MAX_WORDS
                                 . '): with Solr every word is searched in every query field, and Solr refuses a '
                                 . 'query with more clauses than maxClauseCount. Dropped: '
                                 . implode( ', ', $prepared['dropped'] ) . '.';
        }

        return $report;
    }

    /**
     * The language argument: 'all', a locale (xxx-XX), or null when invalid.
     */
    public static function languageMode( $language )
    {
        $language = trim( (string)$language );
        if ( strcasecmp( $language, 'all' ) === 0 )
        {
            return 'all';
        }

        return preg_match( '/^[a-z]{3}-[A-Z]{2}$/', $language ) ? $language : null;
    }

    /**
     * The search parameters only eZ Find knows.
     *
     * - EnableElevation false: query elevation is not what a diagnosis asks
     *   for, and a stale elevate.xml entry (a document id the core does not
     *   hold) made Solr answer every matching query with a
     *   NullPointerException (measured with a plain one-word query).
     * - The collapse filter also adds the page text field to qf and hl.fl;
     *   without it PDF pages are not searched at all. collapse false keeps
     *   the fields and only switches the folding off.
     * - A language locale becomes a filter on LANGUAGE_FIELD; the site's own
     *   language filter is lifted for the call (liftLanguageFilter()).
     */
    public static function solrParams( array $params, $isSolr, $collapseAvailable, $collapsed, $languageMode )
    {
        if ( !$isSolr )
        {
            return $params;
        }
        $params['EnableElevation'] = false;
        if ( $collapseAvailable )
        {
            $params['ExtendedAttributeFilter'] = array(
                'id'     => 'ezfindcollapse',
                'params' => $collapsed ? array() : array( 'collapse' => 'disabled' ),
            );
        }
        if ( $languageMode !== null && $languageMode !== 'all' )
        {
            $params['Filter'] = array( self::LANGUAGE_FIELD . ':' . $languageMode );
        }

        return $params;
    }

    /**
     * The language filter eZ Find applies for these settings, as the query
     * builder derives it (ezfeZPSolrQueryBuilder::buildLanguageFilterQuery()).
     *
     * @return array{languages: string[]|string, source: string}
     */
    public static function describeLanguageFilter( $siteIni, $findIni, $languageMode = null )
    {
        if ( $languageMode === 'all' )
        {
            return array( 'languages' => 'all', 'source' => 'language parameter' );
        }
        if ( $languageMode !== null )
        {
            return array( 'languages' => array( $languageMode ), 'source' => 'language parameter' );
        }

        $languages = $siteIni->hasVariable( 'RegionalSettings', 'SiteLanguageList' )
            ? array_values( (array)$siteIni->variable( 'RegionalSettings', 'SiteLanguageList' ) ) : array();
        $mainOnly  = $findIni->hasVariable( 'LanguageSearch', 'SearchMainLanguageOnly' )
            && $findIni->variable( 'LanguageSearch', 'SearchMainLanguageOnly' ) === 'enabled';
        $untranslated = $siteIni->hasVariable( 'RegionalSettings', 'ShowUntranslatedObjects' )
            && $siteIni->variable( 'RegionalSettings', 'ShowUntranslatedObjects' ) === 'enabled';

        if ( $mainOnly && $languages !== array() )
        {
            return array( 'languages' => array( $languages[0] ),
                          'source'    => 'ezfind.ini [LanguageSearch] SearchMainLanguageOnly=enabled: the first of site.ini [RegionalSettings] SiteLanguageList' );
        }
        if ( !$untranslated )
        {
            return array( 'languages' => $languages,
                          'source'    => 'site.ini [RegionalSettings] SiteLanguageList, plus objects marked always available' );
        }

        return array( 'languages' => 'all', 'source' => 'site.ini [RegionalSettings] ShowUntranslatedObjects=enabled' );
    }

    /**
     * Switches eZ Find's own language filter off for one call, in memory
     * only: SearchMainLanguageOnly=disabled and ShowUntranslatedObjects=
     * enabled make buildLanguageFilterQuery() return no filter. Nothing is
     * written; restoreSettings() puts the previous values back.
     *
     * @return array list of array( ini, block, name, had, value )
     */
    public static function liftLanguageFilter( $siteIni, $findIni )
    {
        $changes = array(
            array( $findIni, 'LanguageSearch', 'SearchMainLanguageOnly', 'disabled' ),
            array( $siteIni, 'RegionalSettings', 'ShowUntranslatedObjects', 'enabled' ),
        );
        $restore = array();
        foreach ( $changes as list( $ini, $block, $name, $value ) )
        {
            $had       = $ini->hasVariable( $block, $name );
            $restore[] = array( $ini, $block, $name, $had, $had ? $ini->variable( $block, $name ) : null );
            $ini->setVariable( $block, $name, $value );
        }

        return $restore;
    }

    public static function restoreSettings( array $restore )
    {
        foreach ( array_reverse( $restore ) as list( $ini, $block, $name, $had, $value ) )
        {
            if ( $had )
            {
                $ini->setVariable( $block, $name, $value );
            }
            elseif ( method_exists( $ini, 'removeSetting' ) )
            {
                $ini->removeSetting( $block, $name );
            }
        }
    }

    /**
     * The hint of a failed search. A clause-limit error names the limit;
     * other Solr errors point at the syntax; only a missing answer points at
     * the server.
     */
    public static function errorHint( $error, array $prepared )
    {
        $error = (string)$error;
        if ( preg_match( '/maxClauseCount is set to (\d+)/i', $error, $match )
             || preg_match( '/too ?many (nested )?clauses/i', $error ) )
        {
            $limit = isset( $match[1] ) ? $match[1] : 'maxClauseCount';
            return "Solr allows at most {$limit} clauses per query (maxClauseCount in solr.xml), and every word counts "
                 . 'once per query field. Use fewer words, or a class_identifier filter (fewer fields). Plain text is '
                 . 'shortened to ' . self::MAX_WORDS . ' words automatically'
                 . ( $prepared['operators'] ? '; this text uses operators and was passed unchanged.' : '.' );
        }
        if ( stripos( $error, 'Solr error' ) === 0 )
        {
            return 'Solr rejected the query. Check the syntax (unbalanced quotes or brackets, a lone operator); '
                 . 'exp_solr_query runs raw queries against the same core.';
        }

        return 'With Solr: check that it runs (extension/ezfind_server/solr.sh status) and try the query with '
             . 'exp_solr_query, which reports Solr\'s own error message.';
    }

    public static function noHitsHint( $languageFilter )
    {
        $hint = 'No hits. Try a fuzzy word~ or a wildcard wor*, leave out subtree/class_identifier/section_id, '
              . 'or check the index with exp_solr_query.';
        if ( is_array( $languageFilter ) && $languageFilter['languages'] !== 'all' )
        {
            $hint .= ' The language filter is ' . implode( ', ', (array)$languageFilter['languages'] )
                   . ' (' . $languageFilter['source'] . '); if the index holds the content in another language, '
                   . 'pass language "all" or a locale such as ger-DE.';
        }

        return $hint;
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
            // The engine's own message, when it has one (eZ Find keeps it out
            // of 'error', which site templates show to visitors).
            $detail = ( method_exists( $extras, 'hasAttribute' ) && $extras->hasAttribute( 'error_detail' ) ) ? $extras->attribute( 'error_detail' ) : null;
            $error  = ( is_string( $detail ) && $detail !== '' ) ? $detail : $extras->attribute( 'error' );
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
     * The raw highlighting of an eZ Find answer, keyed by Solr document id
     * in the order of the result documents; empty when there is none.
     */
    private static function highlighting( $result )
    {
        $extras = is_array( $result ) ? ( $result['SearchExtras'] ?? null ) : null;
        if ( !is_object( $extras ) || !method_exists( $extras, 'attribute' ) )
        {
            return array();
        }
        $highlighting = $extras->attribute( 'highlighting' );

        return is_array( $highlighting ) ? $highlighting : array();
    }

    /**
     * The parent guid of each hit (eZSolr::guid() of object and language),
     * null for hits that are no local eZ Find result.
     */
    private static function hitGuids( array $hits, $engine )
    {
        $guids = array();
        foreach ( $hits as $index => $hit )
        {
            $guids[$index] = null;
            if ( class_exists( 'eZFindResultNode' ) && $hit instanceof eZFindResultNode
                 && $hit->attribute( 'is_local_installation' ) )
            {
                $language = (string)$hit->attribute( 'language_code' );
                $objectId = (int)$hit->attribute( 'contentobject_id' );
                if ( $objectId > 0 && $language !== '' )
                {
                    $guids[$index] = $engine->guid( $objectId, $language );
                }
            }
        }

        return $guids;
    }

    /**
     * Which Solr document each hit came from, with its highlight.
     *
     * eZSolr::buildResultObjects() looks a hit's highlight up by the parent
     * guid, but Solr keys the highlighting by the id of the document that
     * matched. When that is a child document ({guid}_page_N of a PDF page,
     * {guid}_chunk_N of a text chunk; with collapse the head of the group),
     * the hit had no snippet and no word of which page matched. The
     * highlighting lists the documents in result order, so the entries of
     * one guid are taken in turn by the hits of that object.
     *
     * @param array $highlighting Solr highlighting, id => field => snippets
     * @param array $guids        hit index => parent guid (or null)
     * @return array hit index => array( 'highlight' => string|null, 'page' => int|null, 'chunk' => int|null )
     */
    public static function childHighlights( array $highlighting, array $guids )
    {
        $queues = array();
        foreach ( $highlighting as $id => $fields )
        {
            if ( !preg_match( '/^([0-9a-f]{32})(?:_(page|chunk)_(\d+))?$/', (string)$id, $match ) )
            {
                continue;
            }
            $snippets = array();
            foreach ( (array)$fields as $values )
            {
                $snippets[] = implode( ' ', array_map( 'strval', (array)$values ) );
            }
            $kind = $match[2] ?? '';
            $queues[$match[1]][] = array(
                'highlight' => $snippets === array() ? null : implode( ' ... ', $snippets ),
                'page'      => $kind === 'page' ? (int)$match[3] : null,
                'chunk'     => $kind === 'chunk' ? (int)$match[3] : null,
            );
        }

        $matched = array();
        foreach ( $guids as $index => $guid )
        {
            if ( $guid !== null && !empty( $queues[$guid] ) )
            {
                $matched[$index] = array_shift( $queues[$guid] );
            }
        }

        return $matched;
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

    /**
     * @param array|null $child the document the hit came from (childHighlights())
     */
    private function hit( $hit, $personal, $child = null )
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
                $snippet = self::snippet( $child['highlight'] ?? null ) ?? self::snippet( $hit->attribute( 'highlight' ) );
                $row['snippet'] = ( $snippet !== null && $personal ) ? $this->redactor()->redactEmails( $snippet ) : $snippet;
                if ( isset( $child['page'] ) )
                {
                    $row['page'] = $child['page'];
                }
                if ( isset( $child['chunk'] ) )
                {
                    $row['chunk'] = $child['chunk'];
                }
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
