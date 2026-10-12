<?php
/**
 * exp_cache_info — the caches of the installation, read-only.
 *
 * The cache list (eZCache) existed in expmcp only on a write server, as the
 * vocabulary of exp_cache_clear. This tool reports it on every server, with
 * the size on disk of a cache (files and bytes, counted up to
 * [ToolSettings] ScanMaxFiles; the kernel has no size API, gap G7) and the
 * state of the PHP opcode and user caches. Nothing is cleared.
 *
 * The counts are those of the local file system. On a cluster the files may
 * live in the cluster store instead; such caches are marked "clustered".
 */
class expMcpCacheInfoTool extends expMcpToolBase
{
    public static function description()
    {
        return 'Reports the caches. "list" (default): every cache with id, name, tags, whether it is enabled '
             . 'and clustered, and its directory, plus the OPcache and APCu state of this PHP. "describe": one '
             . 'cache (cache_id) or every cache of a tag (tag) with the number of files and bytes on disk, '
             . 'counted up to [ToolSettings] ScanMaxFiles ("truncated" when the limit was hit). Read-only; '
             . 'clearing is exp_cache_clear.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'   => array( 'type' => 'string', 'enum' => array( 'list', 'describe' ), 'description' => 'list (default) or describe.' ),
                'cache_id' => array( 'type' => 'string', 'description' => 'describe: the cache id, e.g. content, template, ini.' ),
                'tag'      => array( 'type' => 'string', 'description' => 'describe: every cache with this tag, e.g. content.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $cache_id = null, $tag = null )
    {
        return $this->guard( function () use ( $action, $cache_id, $tag ) {
            switch ( $action ?? 'list' )
            {
                case 'list':
                    $rows = array();
                    foreach ( (array)eZCache::fetchList() as $entry )
                    {
                        $rows[] = $this->entry( $entry, false );
                    }
                    return array( 'total' => count( $rows ), 'caches' => $rows, 'runtime' => $this->runtime() );

                case 'describe':
                    if ( $cache_id !== null && $cache_id !== '' )
                    {
                        $entry = eZCache::fetchByID( (string)$cache_id );
                        if ( !is_array( $entry ) || $entry === array() )
                        {
                            return array( 'error' => "There is no cache '{$cache_id}'.", 'available' => $this->ids() );
                        }
                        $entries = array( $entry );
                    }
                    elseif ( $tag !== null && $tag !== '' )
                    {
                        $entries = (array)eZCache::fetchByTag( (string)$tag );
                        if ( $entries === array() )
                        {
                            return array( 'error' => "No cache has the tag '{$tag}'.", 'available' => $this->tags() );
                        }
                    }
                    else
                    {
                        return array( 'error' => 'describe needs "cache_id" or "tag".', 'available' => $this->ids() );
                    }

                    $budget = max( 1, (int)$this->setting( 'ToolSettings', 'ScanMaxFiles', 20000 ) );
                    $rows   = array();
                    foreach ( $entries as $entry )
                    {
                        $rows[] = $this->entry( $entry, true, $budget );
                    }
                    return array( 'scan_max_files' => (int)$this->setting( 'ToolSettings', 'ScanMaxFiles', 20000 ),
                                  'total' => count( $rows ), 'caches' => $rows );

                default:
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => array( 'list', 'describe' ) );
            }
        } );
    }

    private function ids()
    {
        return array_values( array_map( static function ( $e ) { return (string)$e['id']; }, (array)eZCache::fetchList() ) );
    }

    private function tags()
    {
        $tags = array();
        foreach ( (array)eZCache::fetchList() as $entry )
        {
            foreach ( (array)( $entry['tag'] ?? array() ) as $t )
            {
                $tags[$t] = true;
            }
        }
        ksort( $tags );

        return array_keys( $tags );
    }

    /**
     * The directory of a cache entry, or null when it has none of its own.
     */
    private function directory( array $entry )
    {
        $path = $entry['path'] ?? false;
        if ( !is_string( $path ) || $path === '' )
        {
            return null;
        }
        if ( $path[0] === '/' )
        {
            return $path;
        }
        $root = expMcpBootstrap::rootDir() !== '' ? expMcpBootstrap::rootDir() : rtrim( (string)eZSys::rootDir(), '/' );
        if ( str_starts_with( $path, 'var/' ) )
        {
            return $root . '/' . $path;
        }
        $cacheDir = eZSys::cacheDirectory();
        if ( $cacheDir !== '' && $cacheDir[0] !== '/' )
        {
            $cacheDir = $root . '/' . $cacheDir;
        }

        return rtrim( $cacheDir, '/' ) . '/' . $path;
    }

    private function entry( array $entry, $measure, &$budget = 0 )
    {
        $dir = $this->directory( $entry );
        $row = array(
            'id'        => (string)( $entry['id'] ?? '' ),
            'name'      => (string)( $entry['name'] ?? '' ),
            'tags'      => array_values( (array)( $entry['tag'] ?? array() ) ),
            'enabled'   => (bool)( $entry['enabled'] ?? true ),
            'clustered' => (bool)( $entry['is-clustered'] ?? false ),
            'path'      => $dir !== null ? $this->relativePath( $dir ) : null,
            'exists'    => $dir !== null ? is_dir( $dir ) || is_file( $dir ) : null,
        );

        if ( $measure )
        {
            $row += $this->measure( $dir, $budget );
        }

        return $row;
    }

    /**
     * Files and bytes below $dir, at most $budget files over all calls.
     */
    private function measure( $dir, &$budget )
    {
        if ( $dir === null )
        {
            return array( 'files' => null, 'bytes' => null, 'truncated' => false,
                          'note' => 'This cache has no directory of its own (kept in memory, the database or elsewhere).' );
        }
        if ( is_file( $dir ) )
        {
            $budget--;
            return array( 'files' => 1, 'bytes' => (int)@filesize( $dir ), 'truncated' => false );
        }
        if ( !is_dir( $dir ) )
        {
            return array( 'files' => 0, 'bytes' => 0, 'truncated' => false );
        }

        $files = 0;
        $bytes = 0;
        $truncated = false;
        try
        {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ( $iterator as $file )
            {
                if ( $budget <= 0 )
                {
                    $truncated = true;
                    break;
                }
                if ( $file->isFile() )
                {
                    $files++;
                    $bytes += (int)$file->getSize();
                    $budget--;
                }
            }
        }
        catch ( Throwable $e )
        {
            return array( 'files' => $files, 'bytes' => $bytes, 'truncated' => true, 'note' => $e->getMessage() );
        }

        return array( 'files' => $files, 'bytes' => $bytes, 'truncated' => $truncated );
    }

    private function runtime()
    {
        $opcache = null;
        if ( function_exists( 'opcache_get_status' ) )
        {
            $status = @opcache_get_status( false );
            $opcache = is_array( $status ) ? array(
                'enabled'        => (bool)( $status['opcache_enabled'] ?? false ),
                'cached_scripts' => (int)( $status['opcache_statistics']['num_cached_scripts'] ?? 0 ),
                'hit_rate'       => isset( $status['opcache_statistics']['opcache_hit_rate'] )
                    ? round( (float)$status['opcache_statistics']['opcache_hit_rate'], 2 ) : null,
                'used_memory'    => (int)( $status['memory_usage']['used_memory'] ?? 0 ),
                'free_memory'    => (int)( $status['memory_usage']['free_memory'] ?? 0 ),
            ) : array( 'enabled' => false );
        }

        $apcu = null;
        if ( function_exists( 'apcu_enabled' ) )
        {
            $apcu = array( 'enabled' => (bool)apcu_enabled() );
            if ( $apcu['enabled'] && function_exists( 'apcu_cache_info' ) )
            {
                $info = @apcu_cache_info( true );
                if ( is_array( $info ) )
                {
                    $apcu += array( 'entries' => (int)( $info['num_entries'] ?? 0 ), 'memory' => (int)( $info['mem_size'] ?? 0 ) );
                }
            }
        }

        return array(
            'sapi'    => PHP_SAPI,
            'note'    => 'The state of the PHP that runs this server (command line); the web server\'s PHP has its own.',
            'opcache' => $opcache,
            'apcu'    => $apcu,
        );
    }
}
