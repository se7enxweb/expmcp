<?php
/**
 * Housekeeping for expmcp: rotating the server log and removing stale files
 * of the admin module. Used by the CLI commands ext:expmcp:log-rotate and
 * ext:expmcp:prune and by the cronjob part "mcp".
 *
 * Settings: [LogSettings] RotateSize, RotateKeep and [AdminSettings]
 * PruneAge in expmcp.ini.
 */
class expMcpMaintenance
{
    /**
     * Rotates the log when it has reached [LogSettings] RotateSize bytes (or
     * always with $force): expmcp.log becomes expmcp.log.1, older copies move
     * up by one, and copies beyond RotateKeep are removed. A new, empty log is
     * created writable for every user, so a server started by the web server
     * and one started from the command line can both log.
     *
     * @return array file, size, rotated (bool), reason, removed (string[]), dry_run
     */
    public static function rotateLog( $force = false, $dryRun = false )
    {
        $file   = expMcpAdmin::logFile();
        $limit  = max( 0, (int)expMcpAdmin::setting( 'LogSettings', 'RotateSize', 10485760 ) );
        $keep   = max( 1, (int)expMcpAdmin::setting( 'LogSettings', 'RotateKeep', 5 ) );
        clearstatcache( true, $file );
        $size   = is_file( $file ) ? (int)filesize( $file ) : 0;
        $report = array(
            'file'    => expMcpAdmin::relativePath( $file ),
            'size'    => $size,
            'limit'   => $limit,
            'keep'    => $keep,
            'rotated' => false,
            'reason'  => '',
            'removed' => array(),
            'moved'   => array(),
            'dry_run' => (bool)$dryRun,
        );

        if ( !is_file( $file ) )
        {
            $report['reason'] = 'no log file';
            return $report;
        }
        if ( !$force && ( $limit === 0 || $size < $limit ) )
        {
            $report['reason'] = $limit === 0 ? 'RotateSize=0 disables rotation' : 'below RotateSize';
            return $report;
        }

        // Drop the copies that fall off the end, then move the others up.
        foreach ( glob( $file . '.*' ) ?: array() as $old )
        {
            if ( preg_match( '/\.(\d+)$/', $old, $m ) && (int)$m[1] >= $keep )
            {
                $report['removed'][] = expMcpAdmin::relativePath( $old );
                if ( !$dryRun )
                {
                    @unlink( $old );
                }
            }
        }
        for ( $n = $keep - 1; $n >= 1; $n-- )
        {
            if ( is_file( $file . '.' . $n ) )
            {
                $report['moved'][] = basename( $file ) . '.' . $n . ' -> ' . basename( $file ) . '.' . ( $n + 1 );
                if ( !$dryRun )
                {
                    @rename( $file . '.' . $n, $file . '.' . ( $n + 1 ) );
                }
            }
        }
        $report['moved'][] = basename( $file ) . ' -> ' . basename( $file ) . '.1';

        if ( !$dryRun )
        {
            if ( !@rename( $file, $file . '.1' ) )
            {
                $report['reason'] = 'the log could not be renamed';
                return $report;
            }
            @touch( $file );
            // The same permissions expMcpLogger gives a new log: no bits for others.
            $ini = eZINI::instance();
            @chmod( $file, $ini->hasVariable( 'FileSettings', 'LogFilePermissions' )
                ? octdec( $ini->variable( 'FileSettings', 'LogFilePermissions' ) ) & 0770
                : 0640 );
        }

        $report['rotated'] = true;
        $report['reason']  = $force ? 'forced' : 'RotateSize reached';

        return $report;
    }

    /**
     * Removes files the admin module leaves behind when a request is killed
     * mid-way: the self-test's output files and half-written state files,
     * older than [AdminSettings] PruneAge seconds.
     *
     * @return array dir, removed (string[]), kept (int), dry_run
     */
    public static function prune( $maxAge = null, $dryRun = false )
    {
        $maxAge = $maxAge === null ? (int)expMcpAdmin::setting( 'AdminSettings', 'PruneAge', 3600 ) : (int)$maxAge;
        $dir    = expMcpAdmin::stateDir();
        $report = array( 'dir' => expMcpAdmin::relativePath( $dir ), 'max_age' => $maxAge, 'removed' => array(), 'kept' => 0, 'dry_run' => (bool)$dryRun );
        $now    = time();

        foreach ( glob( $dir . '/*' ) ?: array() as $path )
        {
            $name  = basename( $path );
            $stale = preg_match( '/^selftest-\d+-\d+\.(out|err)$/', $name ) || preg_match( '/(\.tmp|^state-[A-Za-z0-9]+)$/', $name );
            if ( !$stale || !is_file( $path ) || $now - (int)filemtime( $path ) < $maxAge )
            {
                $report['kept']++;
                continue;
            }
            $report['removed'][] = $name;
            if ( !$dryRun )
            {
                @unlink( $path );
            }
        }

        return $report;
    }

    /**
     * Removes dataset export runs and their packages older than
     * [Dataset] KeepPackagesHours (expMcpDatasetTool::exportPrune()), in the
     * var directory of every siteaccess of the installation
     * ([SiteAccessSettings] AvailableSiteAccessList[] and the current one),
     * each with the [Dataset] settings of its own siteaccess. Siteaccesses
     * that share a var directory are pruned once. Packages placed in a
     * package directory for an import are not touched.
     *
     * @return array dir (of the current siteaccess), dirs (every base directory pruned), keep_hours, removed (run ids), dry_run
     */
    public static function pruneDatasetExports( $dryRun = false )
    {
        $root    = expMcpAdmin::rootDir();
        $current = expMcpDatasetTool::exportSettings( expMcpAdmin::ini(), $root );
        $targets = array( $current['base_dir'] => $current );
        foreach ( self::installationSiteAccesses() as $siteAccess )
        {
            try
            {
                $varDir = trim( (string)eZSiteAccess::getIni( $siteAccess, 'site.ini' )->variable( 'FileSettings', 'VarDir' ), '/' );
                if ( $varDir === '' )
                {
                    continue;
                }
                $baseDir  = ( strncmp( $varDir, '/', 1 ) === 0 ? '' : $root . '/' ) . $varDir . '/expmcp/dataset';
                $settings = expMcpDatasetTool::exportSettings( eZSiteAccess::getIni( $siteAccess, 'expmcp.ini' ), $root, $baseDir );
            }
            catch ( Throwable $e )
            {
                continue;
            }
            if ( !isset( $targets[$settings['base_dir']] ) )
            {
                $targets[$settings['base_dir']] = $settings;
            }
        }

        $removed = array();
        $dirs    = array();
        foreach ( $targets as $baseDir => $settings )
        {
            $dirs[]  = expMcpAdmin::relativePath( $baseDir );
            $removed = array_merge( $removed, expMcpDatasetTool::exportPrune( $baseDir, $settings['package_dir'], $settings['keep_hours'], (bool)$dryRun ) );
        }

        return array(
            'dir'        => expMcpAdmin::relativePath( $current['base_dir'] ),
            'dirs'       => $dirs,
            'keep_hours' => $current['keep_hours'],
            'removed'    => $removed,
            'dry_run'    => (bool)$dryRun,
        );
    }

    /**
     * The siteaccesses of this installation: AvailableSiteAccessList[] of
     * site.ini, plus the current one.
     *
     * @return string[]
     */
    private static function installationSiteAccesses()
    {
        $list = array();
        if ( class_exists( 'eZINI' ) )
        {
            $ini = eZINI::instance();
            if ( $ini->hasVariable( 'SiteAccessSettings', 'AvailableSiteAccessList' ) )
            {
                $list = (array)$ini->variable( 'SiteAccessSettings', 'AvailableSiteAccessList' );
            }
        }
        $list[] = expMcpAdmin::currentSiteAccess();

        return array_values( array_unique( array_filter( array_map( 'strval', $list ), static function ( $sa ) {
            return (bool)preg_match( '/^[A-Za-z0-9_-]+$/', $sa );
        } ) ) );
    }

    /**
     * The siteaccess a periodic self-test runs for: [AdminSettings]
     * CronSelfTestSiteAccess, else the current siteaccess when it is allowed,
     * else the first allowed one.
     *
     * @return string Empty when nothing is allowed.
     */
    public static function selfTestSiteAccess()
    {
        $allowed    = expMcpAdmin::allowedSiteAccesses();
        $configured = trim( (string)expMcpAdmin::setting( 'AdminSettings', 'CronSelfTestSiteAccess', '' ) );
        if ( $configured !== '' )
        {
            return in_array( $configured, $allowed, true ) ? $configured : '';
        }
        $current = expMcpAdmin::currentSiteAccess();
        if ( in_array( $current, $allowed, true ) )
        {
            return $current;
        }

        return $allowed ? $allowed[0] : '';
    }
}
