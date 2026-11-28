<?php
/**
 * exp_url_write — custom URL aliases and URL wildcards.
 *
 * Follows the kernel views content/urlalias (a node's own aliases, content/
 * edit on its object), content/urltranslator (global aliases to a system
 * URL) and content/urlwildcards (wildcards); the last two need the
 * content/urltranslator policy.
 *
 * Nothing is overwritten silently: adding an alias or a wildcard whose path
 * is taken is refused unless "force" is true, and even then only another
 * custom alias or wildcard is replaced -- the generated name of a node never.
 * Only custom aliases can be removed; a node's generated names follow its
 * name and are changed by renaming it.
 */
class expMcpUrlWriteTool extends expMcpToolBase
{
    const ACTIONS = array( 'alias_add', 'alias_remove', 'wildcard_add', 'wildcard_remove' );

    public static function description()
    {
        return 'Adds and removes custom URL aliases and URL wildcards. WRITES TO THE CMS. "alias_add": "path" '
             . 'for "node_id" (needs edit on the node\'s object) or for a system URL "destination" such as '
             . 'content/search (needs content/urltranslator); "language" (default the top priority one), '
             . '"redirect" (true: the alias redirects to the main URL). "alias_remove": the custom alias at '
             . '"path" (generated names of nodes cannot be removed). "wildcard_add": "source" pattern with * and '
             . '"destination" with {1}, {2} ..., "type" forward (redirect) or direct. "wildcard_remove": the '
             . 'wildcard with that "source". A path or source that is taken is never replaced unless "force": '
             . 'true, and then only when what holds it is a custom alias or wildcard.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'      => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Operation to perform.' ),
                'path'        => array( 'type' => 'string', 'description' => 'alias_add / alias_remove: the URL path, e.g. about/team.' ),
                'node_id'     => array( 'type' => 'integer', 'description' => 'alias_add: the node the alias leads to.' ),
                'destination' => array( 'type' => 'string', 'description' => 'alias_add: a system URL instead of a node, e.g. content/search; wildcard_add: the destination.' ),
                'language'    => array( 'type' => 'string', 'description' => 'alias_add: language code of the alias.' ),
                'redirect'    => array( 'type' => 'boolean', 'description' => 'alias_add: redirect to the main URL instead of showing the page (default false).' ),
                'source'      => array( 'type' => 'string', 'description' => 'wildcard_add / wildcard_remove: the pattern, e.g. old/*.' ),
                'type'        => array( 'type' => 'string', 'enum' => array( 'forward', 'direct' ), 'description' => 'wildcard_add: forward (redirect, default) or direct.' ),
                'force'       => array( 'type' => 'boolean', 'description' => 'alias_add / wildcard_add: replace a custom alias or wildcard that holds the path.' ),
            ),
            'required'             => array( 'action' ),
            'additionalProperties' => false,
        );
    }

    public function run( $action, $path = null, $node_id = null, $destination = null, $language = null, $redirect = null,
                         $source = null, $type = null, $force = null )
    {
        return $this->guard( function () use ( $action, $path, $node_id, $destination, $language, $redirect, $source, $type, $force ) {
            try
            {
                $this->assertWritable( (string)$action );
                switch ( $action )
                {
                    case 'alias_add':
                        return $this->aliasAdd( $path, $node_id, $destination, $language, (bool)$redirect, (bool)$force );
                    case 'alias_remove':
                        return $this->aliasRemove( $path );
                    case 'wildcard_add':
                        return $this->wildcardAdd( $source, $destination, $type, (bool)$force );
                    case 'wildcard_remove':
                        return $this->wildcardRemove( $source );
                    default:
                        return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
                }
            }
            catch ( RuntimeException $e )
            {
                return array( 'action' => (string)$action, 'performed' => false, 'error' => $e->getMessage() );
            }
        } );
    }

    private function aliasAdd( $path, $nodeId, $destination, $languageCode, $redirect, $force )
    {
        $path = eZURLAliasML::cleanURL( (string)$path );
        if ( $path === '' )
        {
            throw new RuntimeException( 'alias_add requires "path".' );
        }
        $language = $languageCode !== null && $languageCode !== ''
            ? eZContentLanguage::fetchByLocale( (string)$languageCode )
            : eZContentLanguage::fetchByLocale( eZContentLanguage::topPriorityLanguage()->attribute( 'locale' ) );
        if ( !$language instanceof eZContentLanguage )
        {
            throw new RuntimeException( "Language {$languageCode} is not configured." );
        }

        if ( $nodeId !== null )
        {
            $node = eZContentObjectTreeNode::fetch( (int)$nodeId );
            if ( !$node instanceof eZContentObjectTreeNode )
            {
                throw new RuntimeException( "Node {$nodeId} does not exist." );
            }
            $this->writeGuard->assertCan( $node->object(), 'edit' );
            $action     = 'eznode:' . (int)$node->attribute( 'node_id' );
            $alwaysMask = (int)$node->object()->attribute( 'language_mask' ) & 1;
            // As content/urlalias: the alias links to the node's own name entry.
            $filter = new eZURLAliasQuery();
            $filter->actions = array( $action );
            $filter->type    = 'name';
            $filter->limit   = false;
            $names  = $filter->fetchAll();
            $linkID = $names ? (int)$names[0]->attribute( 'id' ) : true;
        }
        elseif ( $destination !== null && $destination !== '' )
        {
            $this->writeGuard->assertPolicy( 'content', 'urltranslator' );
            $action = eZURLAliasML::urlToAction( (string)$destination );
            $linkID = true;
            if ( !$action )
            {
                $elements = eZURLAliasML::fetchByPath( (string)$destination );
                if ( $elements )
                {
                    $action = $elements[0]->attribute( 'action' );
                    $linkID = (int)$elements[0]->attribute( 'link' ) ?: true;
                }
            }
            if ( !$action )
            {
                throw new RuntimeException( "'{$destination}' is no system URL or alias an alias could lead to." );
            }
            $alwaysMask = 0;
        }
        else
        {
            throw new RuntimeException( 'alias_add needs "node_id" or "destination".' );
        }

        // A "nop:" entry is only a path element that holds others below it;
        // storePath() takes it over by itself.
        $existing = array_values( array_filter( self::fullElements( $path ), static function ( $e ) {
            return (string)$e->attribute( 'action' ) !== 'nop:';
        } ) );
        $replaced        = false;
        $replacedActions = array();
        if ( $existing )
        {
            foreach ( $existing as $element )
            {
                if ( !(int)$element->attribute( 'is_alias' ) )
                {
                    throw new RuntimeException( "The path '{$path}' is the generated URL of " . $element->attribute( 'action' )
                                              . ' and is never replaced; rename that node or choose another path.' );
                }
            }
            if ( !$force )
            {
                throw new RuntimeException( "The path '{$path}' is taken by the alias to " . $existing[0]->attribute( 'action' )
                                          . '. Repeat with "force": true to replace that alias.' );
            }
            // Replacing removes the old alias: the same right as alias_remove
            // on every target the path held, checked before anything changes.
            $replacedActions = self::actionsOf( $existing );
            foreach ( $replacedActions as $old )
            {
                $this->assertMayRemoveAliasTo( $old, $path );
            }
            $this->removeElements( $existing );
            $replaced = true;
        }

        $result = eZURLAliasML::storePath( $path, $action, $language, $linkID, $alwaysMask, 0, true, false, false, $redirect );
        if ( !is_array( $result ) || $result['status'] !== true )
        {
            throw new RuntimeException( "The alias '{$path}' could not be stored (status "
                                      . json_encode( is_array( $result ) ? $result['status'] : $result ) . ').' );
        }
        $this->expire( $action );
        foreach ( $replacedActions as $old )
        {
            if ( $old !== $action )
            {
                $this->expire( $old );
            }
        }
        $stored = (string)$result['path'];
        $this->writeGuard->audit( 'url.alias_add', array( 'path' => $stored, 'action' => $action, 'language' => $language->attribute( 'locale' ),
                                                          'replaced' => $replaced ) );

        return array( 'action' => 'alias_add', 'performed' => true, 'path' => $stored, 'requested_path' => $path,
                      'leads_to' => $action, 'language' => (string)$language->attribute( 'locale' ), 'redirect' => $redirect,
                      'replaced' => $replaced );
    }

    private function aliasRemove( $path )
    {
        $path = eZURLAliasML::cleanURL( (string)$path );
        if ( $path === '' )
        {
            throw new RuntimeException( 'alias_remove requires "path".' );
        }
        $elements = self::fullElements( $path );
        if ( !$elements )
        {
            throw new RuntimeException( "There is no URL alias '{$path}'." );
        }
        foreach ( $elements as $element )
        {
            if ( !(int)$element->attribute( 'is_alias' ) )
            {
                throw new RuntimeException( "'{$path}' is a generated URL of " . $element->attribute( 'action' )
                                          . ', not a custom alias; it follows the node name.' );
            }
        }
        $action = (string)$elements[0]->attribute( 'action' );
        foreach ( self::actionsOf( $elements ) as $target )
        {
            $this->assertMayRemoveAliasTo( $target, $path );
        }
        $this->removeElements( $elements );
        $this->expire( $action );
        $this->writeGuard->audit( 'url.alias_remove', array( 'path' => $path, 'action' => $action ) );

        return array( 'action' => 'alias_remove', 'performed' => true, 'path' => $path, 'led_to' => $action );
    }

    private function wildcardAdd( $source, $destination, $type, $force )
    {
        $this->writeGuard->assertPolicy( 'content', 'urltranslator' );
        $source      = trim( (string)$source, " /" );
        $destination = trim( (string)$destination, " /" );
        if ( $source === '' || $destination === '' )
        {
            throw new RuntimeException( 'wildcard_add requires "source" and "destination".' );
        }
        if ( strpos( $source, '*' ) === false )
        {
            throw new RuntimeException( 'A wildcard "source" contains at least one *.' );
        }
        $stars = substr_count( $source, '*' );
        if ( preg_match_all( '/\{(\d+)\}/', $destination, $m ) )
        {
            foreach ( $m[1] as $n )
            {
                if ( (int)$n < 1 || (int)$n > $stars )
                {
                    throw new RuntimeException( "The destination names {{$n}}, but the source has {$stars} *." );
                }
            }
        }
        $replaced = false;
        $existing = eZURLWildcard::fetchBySourceURL( $source, false );
        if ( $existing )
        {
            if ( !$force )
            {
                throw new RuntimeException( "A wildcard for '{$source}' exists (to '{$existing['destination_url']}'). Repeat with \"force\": true to replace it." );
            }
            eZURLWildcard::removeByIDs( array( (int)$existing['id'] ) );
            $replaced = true;
        }
        $wildcard = new eZURLWildcard( array(
            'source_url'      => $source,
            'destination_url' => $destination,
            'type'            => ( $type === 'direct' ) ? eZURLWildcard::TYPE_DIRECT : eZURLWildcard::TYPE_FORWARD,
        ) );
        $wildcard->store();
        eZURLWildcard::expireCache();
        $this->writeGuard->audit( 'url.wildcard_add', array( 'source' => $source, 'destination' => $destination, 'replaced' => $replaced ) );

        return array( 'action' => 'wildcard_add', 'performed' => true, 'id' => (int)$wildcard->attribute( 'id' ), 'source' => $source,
                      'destination' => $destination, 'type' => $type === 'direct' ? 'direct' : 'forward', 'replaced' => $replaced );
    }

    private function wildcardRemove( $source )
    {
        $this->writeGuard->assertPolicy( 'content', 'urltranslator' );
        $source = trim( (string)$source, " /" );
        $existing = $source === '' ? null : eZURLWildcard::fetchBySourceURL( $source, false );
        if ( !$existing )
        {
            throw new RuntimeException( "There is no wildcard '{$source}'." );
        }
        eZURLWildcard::removeByIDs( array( (int)$existing['id'] ) );
        eZURLWildcard::expireCache();
        $this->writeGuard->audit( 'url.wildcard_remove', array( 'source' => $source, 'destination' => $existing['destination_url'] ) );

        return array( 'action' => 'wildcard_remove', 'performed' => true, 'source' => $source, 'destination' => (string)$existing['destination_url'] );
    }

    /**
     * Removing an alias needs edit on the node it leads to; an alias to a
     * module URL or to a node that is gone needs content/urltranslator, as
     * the global alias list of content/urltranslator.
     *
     * @throws RuntimeException when the write account lacks that right.
     */
    private function assertMayRemoveAliasTo( $action, $path )
    {
        $action = (string)$action;
        $node   = str_starts_with( $action, 'eznode:' ) ? eZContentObjectTreeNode::fetch( (int)substr( $action, 7 ) ) : null;
        try
        {
            if ( $node instanceof eZContentObjectTreeNode )
            {
                $this->writeGuard->assertCan( $node->object(), 'edit' );
            }
            else
            {
                $this->writeGuard->assertPolicy( 'content', 'urltranslator' );
            }
        }
        catch ( RuntimeException $e )
        {
            throw new RuntimeException( "The alias '{$path}' to {$action} may not be removed or replaced: " . $e->getMessage() );
        }
    }

    /**
     * @return string[] the distinct targets of $elements, in order.
     */
    private static function actionsOf( array $elements )
    {
        $actions = array();
        foreach ( $elements as $element )
        {
            $actions[] = (string)$element->attribute( 'action' );
        }

        return array_values( array_unique( $actions ) );
    }

    /**
     * The entries at a path with every column: fetchByPath() leaves out
     * is_alias and is_original, which decide what may be replaced.
     *
     * @return eZURLAliasML[]
     */
    private static function fullElements( $path )
    {
        $out = array();
        foreach ( (array)eZURLAliasML::fetchByPath( $path ) as $element )
        {
            $rows = eZPersistentObject::fetchObjectList( eZURLAliasML::definition(), null,
                array( 'parent'   => (int)$element->attribute( 'parent' ),
                       'text_md5' => md5( eZURLAliasML::strtolower( (string)$element->attribute( 'text' ) ) ) ) );
            foreach ( (array)$rows as $row )
            {
                $out[(int)$row->attribute( 'id' ) . ':' . (int)$row->attribute( 'parent' )] = $row;
            }
        }

        return array_values( $out );
    }

    /**
     * Removes the entries of a path in every language they hold.
     */
    private function removeElements( array $elements )
    {
        $languages = eZContentLanguage::fetchList();
        expMcpDatasetImportGuard::transactionWithExceptions( eZDB::instance(), static function () use ( $elements, $languages )
        {
            foreach ( $elements as $element )
            {
                $mask = (int)$element->attribute( 'lang_mask' );
                foreach ( $languages as $language )
                {
                    if ( $mask & (int)$language->attribute( 'id' ) )
                    {
                        eZURLAliasML::removeSingleEntry( (int)$element->attribute( 'parent' ), (string)$element->attribute( 'text_md5' ), $language );
                    }
                }
            }
        } );
    }

    private function expire( $action )
    {
        if ( str_starts_with( (string)$action, 'eznode:' ) )
        {
            $node = eZContentObjectTreeNode::fetch( (int)substr( $action, 7 ) );
            if ( $node )
            {
                ezpEvent::getInstance()->notify( 'content/cache', array( array( (int)$node->attribute( 'node_id' ) ) ) );
                $this->writeGuard->invalidate( array( (int)$node->attribute( 'contentobject_id' ) ) );
            }
        }
    }
}
