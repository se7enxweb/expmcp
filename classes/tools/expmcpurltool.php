<?php
/**
 * exp_url — URL aliases, wildcards and the link list.
 *
 * Read-only. "resolve" runs the kernel's own translation (URL alias, then
 * wildcards) on a path and says where it leads; "node" lists the aliases of
 * a node; "wildcards" lists the wildcard rules; "links" lists the external
 * links (ezurl), optionally only the ones the link checker marked invalid.
 *
 * eZURLAliasML::translate() and eZURLWildcard::translate() rewrite the
 * eZURI they are given (gap G3), so each call gets a fresh object and the
 * request's own URI is never touched.
 */
class expMcpUrlTool extends expMcpToolBase
{
    /**
     * Bridge-safe: in bridge mode "resolve" and "node" answer only for
     * nodes the current user may read (anything else reads like an unknown
     * path), "wildcards" needs content/urltranslator and "links" the url
     * module, as in the administration interface.
     */
    public static function bridgeSafe()
    {
        return array( 'exp_url' => array( 'run', 'description', 'inputSchema' ) );
    }

    public static function description()
    {
        return 'Answers URL questions. "resolve" (default) translates a path the way a request would '
             . '(URL alias, then wildcards) and reports the system URL, the node id and whether it '
             . 'redirects; "node" lists the URL aliases of a node (with history entries when '
             . 'include_history is true); "wildcards" lists the wildcard rules; "links" lists external links, '
             . 'only the invalid ones with invalid_only.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'          => array( 'type' => 'string', 'enum' => array( 'resolve', 'node', 'wildcards', 'links' ),
                                            'description' => 'resolve (default), node, wildcards or links.' ),
                'path'            => array( 'type' => 'string', 'description' => 'resolve: the path, e.g. "/About-us" ("/" is the index page).' ),
                'node_id'         => array( 'type' => 'integer', 'description' => 'node: the node.' ),
                'include_history' => array( 'type' => 'boolean', 'description' => 'node: also old aliases that now redirect.' ),
                'invalid_only'    => array( 'type' => 'boolean', 'description' => 'links: only links marked invalid.' ),
                'limit'           => array( 'type' => 'integer', 'description' => 'Rows to return.' ),
                'offset'          => array( 'type' => 'integer', 'description' => 'Rows to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $path = null, $node_id = null, $include_history = null, $invalid_only = null,
                         $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $path, $node_id, $include_history, $invalid_only, $limit, $offset ) {
            $limit  = $this->clampLimit( $limit );
            $offset = max( 0, (int)$offset );

            switch ( $action ?? 'resolve' )
            {
                case 'resolve':
                    if ( $path === null )
                    {
                        return array( 'error' => 'resolve needs "path".', 'hint' => 'Use "/" for the index page.' );
                    }
                    return $this->runAsCurrentUser ? $this->resolveForUser( (string)$path ) : $this->resolve( (string)$path );

                case 'node':
                    if ( $node_id === null )
                    {
                        return array( 'error' => 'node needs "node_id".' );
                    }
                    return $this->nodeAliases( (int)$node_id, (bool)$include_history );

                case 'wildcards':
                    if ( $this->runAsCurrentUser && !$this->userHasAccessTo( 'content', 'urltranslator' ) )
                    {
                        return array( 'error' => 'The current user may not read the wildcard rules (policy content/urltranslator).' );
                    }
                    return $this->wildcards( $limit, $offset );

                case 'links':
                    if ( $this->runAsCurrentUser && !$this->userHasAccessTo( 'url', 'list' ) )
                    {
                        return array( 'error' => 'The current user may not read the link list (policy url).' );
                    }
                    return $this->links( (bool)$invalid_only, $limit, $offset );

                default:
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => array( 'resolve', 'node', 'wildcards', 'links' ) );
            }
        } );
    }

    private function resolve( $path )
    {
        $clean = trim( $path, '/' );
        $index = false;
        if ( $clean === '' )
        {
            $index = true;
            $clean = trim( (string)eZINI::instance( 'site.ini' )->variable( 'SiteSettings', 'IndexPage' ), '/' );
        }

        $answer = array(
            'path'           => $path,
            'index_page'     => $index ? $clean : null,
            'found'          => false,
            'matched_by'     => null,
            'system_url'     => null,
            'node_id'        => null,
            'is_redirect'    => false,
            'redirect_to'    => null,
            'wildcard_match' => false,
        );

        // A system URL needs no translation.
        if ( preg_match( '#^content/view/[a-z]+/(\d+)#', $clean, $m ) )
        {
            $answer['found']      = eZContentObjectTreeNode::fetch( (int)$m[1] ) instanceof eZContentObjectTreeNode;
            $answer['matched_by'] = 'system_url';
            $answer['system_url'] = $clean;
            $answer['node_id']    = (int)$m[1];

            return $answer;
        }

        $uri    = new eZURI( $clean );
        $result = eZURLAliasML::translate( $uri );
        if ( $result !== false )
        {
            $internal = (string)$uri->elements();
            $answer['found']      = true;
            $answer['matched_by'] = 'url_alias';
            if ( is_string( $result ) )
            {
                $answer['is_redirect'] = true;
                $answer['redirect_to'] = '/' . ltrim( $result, '/' );
                $target = new eZURI( $result );
                eZURLAliasML::translate( $target );
                $internal = (string)$target->elements();
            }
            $answer['system_url'] = $internal;
            $answer['node_id']    = self::nodeIdOf( $internal );

            return $answer;
        }

        $uri    = new eZURI( $clean );
        $result = eZURLWildcard::translate( $uri );
        if ( $result !== false && $result !== null )
        {
            $answer['found']          = true;
            $answer['matched_by']     = 'wildcard';
            $answer['wildcard_match'] = true;
            if ( (string)$uri->elements() === 'error/301' )
            {
                $answer['is_redirect'] = true;
                $answer['redirect_to'] = is_string( $result ) ? '/' . ltrim( $result, '/' ) : null;
            }
            else
            {
                $answer['system_url'] = (string)$uri->elements();
                $answer['node_id']    = self::nodeIdOf( $answer['system_url'] );
            }

            return $answer;
        }

        // Not an alias: a module URL (user/login) is still a valid address.
        $module = explode( '/', $clean )[0];
        if ( $module !== '' && eZModule::exists( $module ) )
        {
            $answer['found']      = true;
            $answer['matched_by'] = 'module';
            $answer['system_url'] = $clean;
        }

        return $answer;
    }

    /**
     * Bridge mode: resolve() for the current user. A path that leads to a
     * node he may not read is answered exactly like a path that leads
     * nowhere.
     */
    private function resolveForUser( $path )
    {
        $answer = $this->resolve( $path );
        if ( $answer['node_id'] === null )
        {
            return $answer;
        }

        $node = eZContentObjectTreeNode::fetch( (int)$answer['node_id'] );
        if ( $node instanceof eZContentObjectTreeNode && $this->userMayReadNode( $node ) )
        {
            return $answer;
        }

        return array_merge( $answer, array(
            'found'          => false,
            'matched_by'     => null,
            'system_url'     => null,
            'node_id'        => null,
            'is_redirect'    => false,
            'redirect_to'    => null,
            'wildcard_match' => false,
        ) );
    }

    private static function nodeIdOf( $internal )
    {
        return preg_match( '#^content/view/[a-z]+/(\d+)#', (string)$internal, $m ) ? (int)$m[1] : null;
    }

    private function nodeAliases( $nodeId, $history )
    {
        $node = eZContentObjectTreeNode::fetch( $nodeId );
        if ( $this->runAsCurrentUser && ( !$node instanceof eZContentObjectTreeNode || !$this->userMayReadNode( $node ) ) )
        {
            return array( 'error' => self::NOT_READABLE );
        }
        if ( !$node instanceof eZContentObjectTreeNode )
        {
            return array( 'error' => "Node {$nodeId} does not exist." );
        }

        $rows = array();
        foreach ( (array)eZURLAliasML::fetchByAction( 'eznode', $nodeId, false, false, $history ) as $alias )
        {
            if ( !$alias instanceof eZURLAliasML )
            {
                continue;
            }
            $rows[] = array(
                'id'        => (int)$alias->attribute( 'id' ),
                'path'      => '/' . ltrim( (string)$alias->getPath(), '/' ),
                'text'      => (string)$alias->attribute( 'text' ),
                'languages' => array_values( (array)( eZContentLanguage::decodeLanguageMask( (int)$alias->attribute( 'lang_mask' ), true )['language_list'] ?? array() ) ),
                'is_original' => (bool)$alias->attribute( 'is_original' ),
                'is_alias'  => (bool)$alias->attribute( 'is_alias' ),
                'redirects' => (bool)$alias->attribute( 'alias_redirects' ),
            );
        }

        $custom = eZURLAliasML::fetchByAction( 'eznode', $nodeId, false, false, true );
        $customRows = array();
        foreach ( (array)$custom as $alias )
        {
            if ( $alias instanceof eZURLAliasML && (int)$alias->attribute( 'is_alias' ) === 1 )
            {
                $customRows[] = '/' . ltrim( (string)$alias->getPath(), '/' );
            }
        }

        return array(
            'node_id'         => $nodeId,
            'url_alias'       => (string)$node->urlAlias(),
            'include_history' => $history,
            'total'           => count( $rows ),
            'aliases'         => $rows,
            'custom_aliases'  => array_values( array_unique( $customRows ) ),
        );
    }

    private function wildcards( $limit, $offset )
    {
        $rows = array();
        foreach ( (array)eZURLWildcard::fetchList( $offset, $limit ) as $wildcard )
        {
            if ( !$wildcard instanceof eZURLWildcard )
            {
                continue;
            }
            $type   = (int)$wildcard->attribute( 'type' );
            $rows[] = array(
                'id'              => (int)$wildcard->attribute( 'id' ),
                'source_url'      => (string)$wildcard->attribute( 'source_url' ),
                'destination_url' => (string)$wildcard->attribute( 'destination_url' ),
                'type'            => $type === eZURLWildcard::TYPE_FORWARD ? 'forward' : ( $type === eZURLWildcard::TYPE_DIRECT ? 'direct' : 'none' ),
            );
        }

        return $this->page( $rows, (int)eZURLWildcard::fetchListCount(), $offset, $limit );
    }

    private function links( $invalidOnly, $limit, $offset )
    {
        $params = array( 'is_valid' => $invalidOnly ? false : null );
        $total  = (int)eZURL::fetchListCount( $params );
        $list   = eZURL::fetchList( $params + array( 'offset' => $offset, 'limit' => $limit ) );

        $rows = array();
        foreach ( (array)$list as $url )
        {
            if ( !$url instanceof eZURL )
            {
                continue;
            }
            $checked = (int)$url->attribute( 'last_checked' );
            $rows[]  = array(
                'id'           => (int)$url->attribute( 'id' ),
                'url'          => $this->truncate( (string)$url->attribute( 'url' ), 500 ),
                'is_valid'     => (bool)$url->attribute( 'is_valid' ),
                'last_checked' => $checked ? gmdate( 'c', $checked ) : null,
            );
        }

        return array( 'invalid_only' => $invalidOnly ) + $this->page( $rows, $total, $offset, $limit );
    }
}
