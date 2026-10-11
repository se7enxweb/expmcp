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
             . 'and clears nothing, which is the way to discover them. Pass "cache_id" to clear '
             . 'specific caches or "all": true for everything. Clearing content cache on a busy site '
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
            ),
            'additionalProperties' => false,
        );
    }

    public function runCacheClear( $cache_id = null, $all = null )
    {
        return $this->guard( function () use ( $cache_id, $all ) {
            $available = $this->availableCaches();

            // No arguments means "tell me what there is", not "clear everything".
            if ( ( $cache_id === null || $cache_id === array() ) && !$all )
            {
                return array(
                    'cleared'         => false,
                    'available_caches'=> $available,
                    'hint'            => 'Pass "cache_id" with ids from this list, or "all": true.',
                );
            }

            try
            {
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
             . 'invisible to the kernel. Returns the generator output.';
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
