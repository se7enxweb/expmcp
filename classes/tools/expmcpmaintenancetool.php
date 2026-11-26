<?php
/**
 * exp_cache_clear and exp_autoload_regen — the two maintenance operations that
 * an agent working on this codebase actually needs to trigger.
 *
 * Neither destroys content, but both change what the running system serves, so
 * they sit behind the same write gate as content changes.
 */
class expMcpMaintenanceTool extends expMcpToolBase
{
    /** @var expMcpWriteGuard */
    private $guardian;

    public function __construct(
        expMcpSecurity $security,
        Psr\Log\LoggerInterface $logger,
        $siteAccess,
        eZINI $ini,
        expMcpWriteGuard $guardian
    ) {
        parent::__construct( $security, $logger, $siteAccess, $ini, $guardian );
        $this->guardian = $guardian;
    }

    // ── exp_cache_clear ───────────────────────────────────────────────────────

    public static function cacheDescription()
    {
        return 'Clears Exponential caches. Called without arguments it lists the available cache ids '
             . 'and tags and clears nothing, which is the way to discover them. Pass "cache_id" to clear '
             . 'specific caches, "tag" to clear every cache with a tag (e.g. content, template, ini), '
             . '"node_id" to clear the view cache of one node\'s object and what depends on it (as a '
             . 'publish does), "image_aliases_for_object" to remove the generated image aliases of one '
             . 'object (originals are kept; aliases are made again when next shown), or "all": true for '
             . 'everything. Needs the setup/managecache policy. Clearing content cache on a busy site '
             . 'causes a rebuild load spike.';
    }

    public static function cacheInputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'cache_id' => array(
                    'type'        => 'array',
                    'items'       => array( 'type' => 'string' ),
                    'description' => 'Cache ids to clear, e.g. ["content","template"]. Omit to list them.',
                ),
                'all' => array(
                    'type'        => 'boolean',
                    'description' => 'Clear every cache. Equivalent to ezcache.php --clear-all.',
                ),
                'tag' => array(
                    'type'        => 'array',
                    'items'       => array( 'type' => 'string' ),
                    'description' => 'Cache tags to clear, e.g. ["template"]. Equivalent to ezcache.php --clear-tag.',
                ),
                'node_id' => array(
                    'type'        => 'integer',
                    'description' => 'Clear the view cache of this node\'s object and the nodes that depend on it.',
                ),
                'image_aliases_for_object' => array(
                    'type'        => 'integer',
                    'description' => 'Object id: remove the generated image aliases of its image attributes (originals stay).',
                ),
            ),
            'additionalProperties' => false,
        );
    }

    public function runCacheClear( $cache_id = null, $all = null, $tag = null, $node_id = null, $image_aliases_for_object = null )
    {
        return $this->guard( function () use ( $cache_id, $all, $tag, $node_id, $image_aliases_for_object ) {
            $available = $this->availableCaches();

            // No arguments means "tell me what there is", not "clear everything".
            if ( ( $cache_id === null || $cache_id === array() ) && !$all && ( $tag === null || $tag === array() )
                 && $node_id === null && $image_aliases_for_object === null )
            {
                return array(
                    'cleared'         => false,
                    'available_caches'=> $available,
                    'available_tags'  => $this->availableTags(),
                    'hint'            => 'Pass "cache_id" with ids from this list, "tag", "node_id", '
                                       . '"image_aliases_for_object", or "all": true.',
                );
            }

            try
            {
                // The policy the cache view (setup/managecache) needs.
                $this->guardian->assertPolicy( 'setup', 'managecache' );

                if ( $node_id !== null )
                {
                    return $this->clearNode( (int)$node_id );
                }

                if ( $image_aliases_for_object !== null )
                {
                    return $this->clearImageAliases( (int)$image_aliases_for_object );
                }

                if ( $tag !== null && $tag !== array() && !$all )
                {
                    $tags    = array_values( array_map( 'strval', (array)$tag ) );
                    $unknown = array_values( array_diff( $tags, $this->availableTags() ) );
                    if ( $unknown !== array() )
                    {
                        return array( 'cleared' => false, 'error' => 'Unknown cache tags: ' . implode( ', ', $unknown ),
                                      'available_tags' => $this->availableTags() );
                    }
                    foreach ( $tags as $one )
                    {
                        eZCache::clearByTag( $one );
                    }
                    $this->guardian->audit( 'cache.clear', array( 'tags' => $tags ) );

                    return array( 'cleared' => true, 'tags' => $tags );
                }

                if ( $all )
                {
                    eZCache::clearAll();
                    $this->guardian->audit( 'cache.clear', array( 'scope' => 'all' ) );

                    return array( 'cleared' => true, 'scope' => 'all' );
                }

                $requested = array_values( array_map( 'strval', (array)$cache_id ) );
                $known     = array_column( $available, 'id' );
                $unknown   = array_values( array_diff( $requested, $known ) );

                if ( $unknown !== array() )
                {
                    return array(
                        'cleared'          => false,
                        'error'            => 'Unknown cache ids: ' . implode( ', ', $unknown ),
                        'available_caches' => $available,
                    );
                }

                eZCache::clearByID( $requested );
                $this->guardian->audit( 'cache.clear', array( 'scope' => $requested ) );

                return array( 'cleared' => true, 'scope' => $requested );
            }
            catch ( Throwable $e )
            {
                return array( 'cleared' => false, 'error' => 'Cache clear failed: ' . $e->getMessage() );
            }
        } );
    }

    /**
     * The view cache of one node's object, and of what depends on it, as a
     * publish clears it (eZContentCacheManager::clearContentCacheIfNeeded).
     */
    private function clearNode( $nodeId )
    {
        $node = eZContentObjectTreeNode::fetch( $nodeId );
        if ( !$node instanceof eZContentObjectTreeNode )
        {
            return array( 'cleared' => false, 'error' => "Node {$nodeId} does not exist." );
        }
        $objectId = (int)$node->attribute( 'contentobject_id' );
        eZContentCacheManager::clearContentCacheIfNeeded( $objectId );
        $this->guardian->audit( 'cache.clear', array( 'node_id' => $nodeId, 'object_id' => $objectId ) );
        $this->guardian->invalidate( array( $objectId ) );

        return array( 'cleared' => true, 'scope' => 'node', 'node_id' => $nodeId, 'object_id' => $objectId );
    }

    /**
     * The generated aliases of every image attribute of an object, in every
     * version and language; the original files stay and the aliases are made
     * again when an image is shown next.
     */
    private function clearImageAliases( $objectId )
    {
        $object = eZContentObject::fetch( $objectId );
        if ( !$object instanceof eZContentObject )
        {
            return array( 'cleared' => false, 'error' => "Object {$objectId} does not exist." );
        }
        $this->guardian->assertCan( $object, 'edit' );

        $attributes = 0;
        foreach ( eZContentObjectAttribute::fetchObjectList( eZContentObjectAttribute::definition(), null,
                      array( 'contentobject_id' => $objectId, 'data_type_string' => 'ezimage' ) ) as $attribute )
        {
            $handler = $attribute->attribute( 'content' );
            if ( $handler instanceof eZImageAliasHandler )
            {
                $handler->purgeAllAliases();
                $attributes++;
            }
        }
        if ( $attributes === 0 )
        {
            return array( 'cleared' => false, 'object_id' => $objectId, 'error' => "Object {$objectId} has no image attribute." );
        }
        eZContentCacheManager::clearContentCacheIfNeeded( $objectId );
        $this->guardian->audit( 'cache.clear', array( 'image_aliases_for_object' => $objectId, 'attributes' => $attributes ) );
        $this->guardian->invalidate( array( $objectId ) );

        return array( 'cleared' => true, 'scope' => 'image_aliases', 'object_id' => $objectId, 'attributes' => $attributes );
    }

    private function availableTags()
    {
        $tags = array();
        foreach ( eZCache::fetchList() as $cache )
        {
            foreach ( (array)( $cache['tag'] ?? array() ) as $one )
            {
                $tags[(string)$one] = true;
            }
        }
        ksort( $tags );

        return array_keys( $tags );
    }

    private function availableCaches()
    {
        $caches = array();

        foreach ( eZCache::fetchList() as $cache )
        {
            if ( !isset( $cache['id'] ) )
            {
                continue;
            }

            $caches[] = array(
                'id'      => (string)$cache['id'],
                'name'    => isset( $cache['name'] ) ? (string)$cache['name'] : '',
                'enabled' => !empty( $cache['enabled'] ),
            );
        }

        return $caches;
    }

    // ── exp_autoload_regen ────────────────────────────────────────────────────

    public static function autoloadDescription()
    {
        return 'Regenerates the extension class autoload map by running bin/php/ezpgenerateautoloads.php -e. '
             . 'Required after adding or renaming extension classes, otherwise the new classes stay '
             . 'invisible to the kernel. Needs the setup/setup policy, as the extensions view of the admin. '
             . 'Returns the generator output.';
    }

    public static function autoloadInputSchema()
    {
        return array(
            'type'                 => 'object',
            'properties'           => new stdClass(),
            'additionalProperties' => false,
        );
    }

    public function runAutoloadRegen()
    {
        return $this->guard( function () {
            $root   = expMcpBootstrap::rootDir();
            $script = $root . '/bin/php/ezpgenerateautoloads.php';

            if ( !file_exists( $script ) )
            {
                return array( 'error' => 'bin/php/ezpgenerateautoloads.php not found.' );
            }

            // The policy of the view that regenerates the autoload arrays in
            // the admin (setup/extensions, "Regenerate autoload arrays").
            try
            {
                $this->guardian->assertPolicy( 'setup', 'setup' );
            }
            catch ( RuntimeException $e )
            {
                return array( 'success' => false, 'error' => $e->getMessage() );
            }

            // Run out of process: the generator writes autoload files and
            // scans the tree, and doing that inside the long-lived server
            // would leave its own class map half-stale.
            $command = sprintf(
                '%s %s -e 2>&1',
                escapeshellarg( PHP_BINARY ),
                escapeshellarg( $script )
            );

            $output   = array();
            $exitCode = 0;
            exec( $command, $output, $exitCode );

            $text = $this->truncate( implode( "\n", $output ), 4000 );

            $this->guardian->audit( 'autoload.regen', array( 'exit_code' => $exitCode ) );

            return array(
                'exit_code' => $exitCode,
                'success'   => $exitCode === 0,
                // The generator colours its output; strip the escapes so the
                // agent reads text rather than terminal control codes.
                'output'    => preg_replace( '/\e\[[0-9;]*m/', '', $text ),
                'note'      => 'Classes added by this run are not visible to the current server process. '
                             . 'Restart expmcp if you need to use them here.',
            );
        } );
    }
}
