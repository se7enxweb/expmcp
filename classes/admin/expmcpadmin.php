<?php
/**
 * Status, configuration and stored state for the admin module "mcp".
 *
 * Everything here describes the MCP server from the outside: what is
 * installed, how expmcp.ini is set, where the server would run and what the
 * last self-test said. The server itself is never booted in the web request;
 * the console, the settings view and the self-test start it as a separate
 * process (expMcpStdioClient), so the answer is the one an AI client gets.
 */
class expMcpAdmin
{
    /** Directory below the var directory that keeps the module's state. */
    const STATE_DIR = 'var/mcp';

    /** The MCP library expmcp is built on. */
    const SDK_PACKAGE = 'mcp/sdk';

    /**
     * @return string Absolute installation root, without a trailing slash.
     */
    public static function rootDir()
    {
        $root = eZSys::rootDir();
        if ( !is_string( $root ) || $root === '' )
        {
            $root = getcwd();
        }

        return rtrim( $root, '/' );
    }

    /**
     * @return eZINI expmcp.ini of the current siteaccess, read as the server
     *               reads it (legacy ezmcp.ini values included, see
     *               expMcpSettings).
     */
    public static function ini()
    {
        return expMcpSettings::ini();
    }

    public static function setting( $block, $key, $default = null )
    {
        $ini = self::ini();
        if ( !$ini->hasVariable( $block, $key ) )
        {
            return $default;
        }

        $value = $ini->variable( $block, $key );

        return ( $value === '' || $value === null ) ? $default : $value;
    }

    /**
     * @return expMcpSecurity The server's own gate, read with this request's expmcp.ini.
     */
    public static function security()
    {
        return new expMcpSecurity( self::ini(), false, self::defaultTransport() );
    }

    /**
     * @return string[] [Security] AllowedSiteAccesses, as the server reads it.
     */
    public static function allowedSiteAccesses()
    {
        return self::security()->allowedSiteAccesses();
    }

    /**
     * The allowlisted siteaccesses the administration may run the server
     * for: those that read the database of the current siteaccess. The
     * allowlist is the server's gate for an AI client started by hand; the
     * console of one installation must not reach another installation that
     * happens to share the tree and the allowlist.
     *
     * @return string[]
     */
    public static function consoleSiteAccesses()
    {
        $current = self::databaseSettings( eZINI::instance( 'site.ini' ) );

        return expMcpSecurity::sameDatabaseSiteAccesses(
            self::allowedSiteAccesses(),
            $current,
            static function ( $siteAccess ) {
                $ini = eZSiteAccess::getIni( $siteAccess, 'site.ini' );
                return $ini instanceof eZINI ? self::databaseSettings( $ini ) : null;
            }
        );
    }

    /**
     * @return array site.ini [DatabaseSettings] values that name the database
     */
    private static function databaseSettings( eZINI $ini )
    {
        $settings = array();
        foreach ( expMcpSecurity::DATABASE_KEYS as $key )
        {
            $settings[$key] = $ini->hasVariable( 'DatabaseSettings', $key ) ? (string)$ini->variable( 'DatabaseSettings', $key ) : '';
        }

        return $settings;
    }

    public static function currentSiteAccess()
    {
        $current = eZSiteAccess::current();

        return is_array( $current ) && isset( $current['name'] ) ? (string)$current['name'] : '';
    }

    public static function defaultTransport()
    {
        return (string)self::setting( 'TransportSettings', 'DefaultTransport', 'stdio' );
    }

    public static function serverScript()
    {
        return self::rootDir() . '/extension/expmcp/bin/php/server.php';
    }

    public static function probeScript()
    {
        return self::rootDir() . '/extension/expmcp/tests/probe_stdio.php';
    }

    /**
     * The PHP command line binary the server is started with. The PHP that
     * serves this request may be FPM, whose PHP_BINARY is not a CLI; its CLI
     * twin lives in PHP_BINDIR.
     *
     * @return string|false Absolute path, or false when none is executable.
     */
    public static function phpBinary()
    {
        $configured = trim( (string)self::setting( 'AdminSettings', 'PhpBinary', 'auto' ) );
        $candidates = array();
        if ( $configured !== '' && $configured !== 'auto' )
        {
            $candidates[] = $configured;
        }
        else
        {
            $candidates[] = PHP_BINDIR . '/php';
            if ( PHP_SAPI === 'cli' && PHP_BINARY !== '' )
            {
                $candidates[] = PHP_BINARY;
            }
            $candidates[] = '/usr/bin/php';
            $candidates[] = '/usr/local/bin/php';
        }

        foreach ( $candidates as $candidate )
        {
            if ( is_file( $candidate ) && is_executable( $candidate ) )
            {
                return $candidate;
            }
        }

        return false;
    }

    /**
     * @return string[] Command prefix that lowers the priority, or an empty array.
     */
    public static function nicePrefix()
    {
        $nice = (int)self::setting( 'AdminSettings', 'Nice', 15 );
        if ( $nice <= 0 )
        {
            return array();
        }

        foreach ( array( '/usr/bin/nice', '/bin/nice' ) as $binary )
        {
            if ( is_file( $binary ) && is_executable( $binary ) )
            {
                return array( $binary, '-n', (string)min( 19, $nice ) );
            }
        }

        return array();
    }

    /**
     * Environment for a started process: no variable of the web server is
     * passed on, only a PATH on which "php" is the binary chosen above (the
     * self-test starts the server by that name).
     */
    public static function processEnvironment()
    {
        $php  = self::phpBinary();
        $path = ( $php ? dirname( $php ) . ':' : '' ) . '/usr/local/bin:/usr/bin:/bin';

        return array(
            'PATH' => $path,
            'HOME' => self::rootDir(),
            'LANG' => 'C.UTF-8',
        );
    }

    /**
     * The SDK (mcp/sdk): present in the extension's own vendor directory or
     * the root one, and its installed version.
     */
    public static function sdkInfo()
    {
        $root = self::rootDir();
        $info = array(
            'installed'       => false,
            'package'         => self::SDK_PACKAGE,
            'autoload'        => '',
            'server_version'  => '',
            'packages'        => 0,
        );

        foreach ( array( 'extension/expmcp/vendor', 'vendor' ) as $vendor )
        {
            if ( !is_file( $root . '/' . $vendor . '/' . self::SDK_PACKAGE . '/composer.json' ) )
            {
                continue;
            }

            $info['installed'] = is_file( $root . '/' . $vendor . '/autoload.php' );
            $info['autoload']  = $vendor . '/autoload.php';

            $installed = $root . '/' . $vendor . '/composer/installed.json';
            if ( is_file( $installed ) )
            {
                $data     = json_decode( (string)file_get_contents( $installed ), true );
                $packages = isset( $data['packages'] ) ? $data['packages'] : ( is_array( $data ) ? $data : array() );
                $info['packages'] = count( $packages );
                foreach ( $packages as $package )
                {
                    if ( ( $package['name'] ?? '' ) === self::SDK_PACKAGE )
                    {
                        $info['server_version'] = ltrim( (string)$package['version'], 'v' );
                    }
                }
            }
            break;
        }

        return $info;
    }

    /**
     * Where expmcp is active: globally (ActiveExtensions) or per siteaccess
     * (ActiveAccessExtensions), for every siteaccess of the installation.
     *
     * @return array[] One row per siteaccess: name, active, how, allowed.
     */
    public static function extensionActivity()
    {
        $site    = eZINI::instance( 'site.ini' );
        $global  = in_array( 'expmcp', (array)$site->variable( 'ExtensionSettings', 'ActiveExtensions' ), true );
        $allowed = self::allowedSiteAccesses();
        $rows    = array();

        $list = (array)$site->variable( 'SiteAccessSettings', 'AvailableSiteAccessList' );
        foreach ( array_values( array_unique( $list ) ) as $siteAccess )
        {
            $access = false;
            $file   = 'settings/siteaccess/' . $siteAccess . '/site.ini.append.php';
            if ( is_file( self::rootDir() . '/' . $file ) )
            {
                // Read the siteaccess file itself: loading every siteaccess's
                // merged INI in one request is slow and changes nothing here.
                $access = self::fileActivatesAccessExtension( self::rootDir() . '/' . $file, 'expmcp' );
            }

            $rows[] = array(
                'name'    => $siteAccess,
                'active'  => $global || $access,
                'how'     => $global ? 'global' : ( $access ? 'access' : '' ),
                'allowed' => in_array( $siteAccess, $allowed, true ),
            );
        }

        return $rows;
    }

    private static function fileActivatesAccessExtension( $file, $extension )
    {
        $lines = @file( $file, FILE_IGNORE_NEW_LINES );
        if ( !is_array( $lines ) )
        {
            return false;
        }

        $active = false;
        $block  = '';
        foreach ( $lines as $line )
        {
            $line = trim( $line );
            if ( preg_match( '/^\[(.+)\]$/', $line, $m ) )
            {
                $block = $m[1];
                continue;
            }
            if ( $block !== 'ExtensionSettings' )
            {
                continue;
            }
            if ( $line === 'ActiveAccessExtensions[]' )
            {
                $active = false;
            }
            elseif ( $line === 'ActiveAccessExtensions[]=' . $extension )
            {
                $active = true;
            }
        }

        return $active;
    }

    /**
     * The write gates, as the servers check them: stdio needs the ini switch
     * and the flag, http needs AllowWrite and AllowHttpWrite and serves token
     * callers only.
     */
    public static function writeGate()
    {
        $iniAllows = self::setting( 'Security', 'AllowWrite', 'false' ) === 'true';
        $transport = self::defaultTransport();

        return array(
            'ini'               => $iniAllows,
            'ini_value'         => (string)self::setting( 'Security', 'AllowWrite', 'false' ),
            'flag'              => false,
            'transport'         => $transport === 'stdio',
            'transport_name'    => $transport,
            'http_ini'          => self::setting( 'Security', 'AllowHttpWrite', 'false' ) === 'true',
            'http_open'         => $iniAllows && self::setting( 'Security', 'AllowHttpWrite', 'false' ) === 'true',
            'write_user'        => trim( (string)self::setting( 'Security', 'WriteUserLogin', '' ) ),
            'open'              => false,
            'audit_store'       => self::auditStoreState(),
        );
    }

    /**
     * The audit table as the write gate panel shows it: "present", or what
     * a missing table means for writes under [Audit] RequireAuditStore, or
     * "unknown (database not reachable)".
     */
    public static function auditStoreState()
    {
        $missing = expMcpServerFactory::missingTablesOrNull();
        if ( $missing === null )
        {
            return 'unknown (database not reachable)';
        }
        if ( !in_array( 'expmcp_audit', $missing, true ) )
        {
            return 'present';
        }
        return strtolower( trim( (string)self::setting( 'Audit', 'RequireAuditStore', 'true' ) ) ) === 'false'
            ? 'audit store missing: writes may run unrecorded'
            : 'audit store missing: writes are refused';
    }

    public static function transportInfo()
    {
        return array(
            'default'   => self::defaultTransport(),
            'host'      => (string)self::setting( 'TransportSettings', 'Host', '127.0.0.1' ),
            'port'      => (int)self::setting( 'TransportSettings', 'Port', 8080 ),
            'path'      => (string)self::setting( 'TransportSettings', 'Path', '/mcp' ),
            'allow_http' => self::setting( 'TransportSettings', 'AllowHttp', 'false' ) === 'true',
            'http_token' => self::setting( 'TransportSettings', 'HttpToken', '' ) !== '',
            'name'      => (string)self::setting( 'ServerSettings', 'Name', 'exponential-expmcp' ),
            'version'   => (string)self::setting( 'ServerSettings', 'Version', '8.0.0' ),
            'endpoint'  => self::endpointInfo(),
        );
    }

    /**
     * The web endpoint (module view mcp/endpoint) of the current siteaccess:
     * on or off, the accepted hosts and its address.
     */
    public static function endpointInfo()
    {
        $ini = self::ini();

        return array(
            'enabled'       => expMcpSettings::flag( $ini, 'HttpEndpoint', 'Enabled', false ),
            'allowed_hosts' => expMcpSettings::listSetting( $ini, 'HttpEndpoint', 'AllowedHosts' ),
            'address'       => '/' . self::currentSiteAccess() . '/mcp/endpoint',
        );
    }

    /**
     * Everything the dashboard shows, as one array: the admin view mcp/dashboard
     * and the CLI command ext:expmcp:status (also as --json) read the same.
     */
    public static function statusReport()
    {
        $log        = expMcpLogReader::read();
        $counts    = expMcpToolCatalog::counts();
        $selection = new expMcpToolSelection( self::ini() );
        $php = self::phpBinary();

        return array(
            'sdk'                => self::sdkInfo(),
            'activity'           => self::extensionActivity(),
            'allowed'            => self::allowedSiteAccesses(),
            'current_siteaccess' => self::currentSiteAccess(),
            'gate'               => self::writeGate(),
            'transport'          => self::transportInfo(),
            'log'                => array(
                'file'      => $log['file'],
                'exists'    => $log['exists'],
                'writable'  => $log['writable'],
                'size'      => $log['size'],
                'size_text' => $log['size_text'],
                'mtime'     => $log['mtime'],
                'counts'    => $log['counts'],
                'audit'     => $log['audit'],
                'recent'    => array_slice( $log['entries'], 0, 6 ),
            ),
            'selftest'           => expMcpSelfTest::last(),
            'connect'            => self::connectCommands(),
            'server_script'      => self::relativePath( self::serverScript() ),
            'php_binary'         => $php === false ? '' : $php,
            'tool_counts'        => array(
                'read'            => $counts['native_read'],
                'write'           => $counts['native_write'],
                'generated_read'  => $counts['generated_read'],
                'generated_write' => $counts['generated_write'],
                'total'           => $counts['total'],
                'active_read'     => $counts['active_read'],
                'active_write'    => $counts['active_write'],
            ),
            'tools'              => $selection->summary() + array(
                'error'              => $selection->error(),
                'services_available' => class_exists( 'expMcpServiceCatalog' ) && expMcpServiceCatalog::available(),
                'services_enabled'   => class_exists( 'expMcpServiceCatalog' ) && expMcpServiceCatalog::enabled( self::ini() ),
                'service_user'       => expMcpIdentity::serviceLogin( self::ini() ),
                'redact'             => expMcpSettings::flag( self::ini(), 'Privacy', 'RedactPersonalData', true ),
                'role_write'         => expMcpSettings::flag( self::ini(), 'Security', 'AllowRoleWrite', false ),
            ),
            'compatibility'      => array(
                'legacy_tool_names' => expMcpSettings::legacyToolNames(),
                'legacy_settings'   => expMcpSettings::legacyApplied(),
            ),
        );
    }

    /**
     * @return string Absolute path of the server log.
     */
    public static function logFile()
    {
        $file = (string)self::setting( 'LogSettings', 'LogFile', 'var/log/expmcp.log' );

        return str_starts_with( $file, '/' ) ? $file : self::rootDir() . '/' . $file;
    }

    public static function relativePath( $path )
    {
        $root = self::rootDir() . '/';

        return str_starts_with( (string)$path, $root ) ? substr( $path, strlen( $root ) ) : (string)$path;
    }

    /**
     * How an MCP client starts the server, one entry per allowed siteaccess:
     * the stdio command line ('command') and the JSON client configuration
     * ('config') with the same command. They start the same stdio server the
     * console uses.
     */
    public static function connectCommands()
    {
        $commands = array();
        $script   = self::serverScript();
        foreach ( self::allowedSiteAccesses() as $siteAccess )
        {
            $name = 'expmcp-' . preg_replace( '/[^a-z0-9_-]+/i', '-', $siteAccess );
            $commands[] = array(
                'siteaccess' => $siteAccess,
                'name'       => $name,
                'command'    => sprintf( 'php %s --siteaccess=%s', $script, $siteAccess ),
                'config'     => json_encode(
                    array(
                        'mcpServers' => array(
                            $name => array(
                                'command' => 'php',
                                'args'    => array( $script, '--siteaccess=' . $siteAccess ),
                            ),
                        ),
                    ),
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
                ),
            );
        }

        return $commands;
    }

    // ── stored state ─────────────────────────────────────────────────────────

    /** @var callable|null Replaces the "running as root" check. */
    private static $isRootHook = null;

    /** @var callable|null Replaces the change of owner and group. */
    private static $changeOwnerHook = null;

    /** @var callable|null Replaces the lookup of a path's owner and group. */
    private static $ownerOfHook = null;

    /** @var string|null Replaces the installation root for the state directory. */
    private static $stateRoot = null;

    /** @var string[] Warnings about ownership changes that failed in this process. */
    private static $ownershipWarnings = array();

    /**
     * For tests: replaces the root check, the change of owner and the owner
     * lookup, so ownership handling can be verified without running as root.
     * A null argument restores its default. Also forgets the warnings
     * recorded so far.
     *
     * @param callable|null $isRoot      fn(): bool
     * @param callable|null $changeOwner fn( string $path, int $uid, int $gid ): bool
     * @param callable|null $ownerOf     fn( string $path ): ?array  [uid, gid], null on failure
     */
    public static function setOwnershipHooks( ?callable $isRoot = null, ?callable $changeOwner = null, ?callable $ownerOf = null ): void
    {
        self::$isRootHook       = $isRoot;
        self::$changeOwnerHook  = $changeOwner;
        self::$ownerOfHook      = $ownerOf;
        self::$ownershipWarnings = array();
    }

    /**
     * For tests: keeps the state directory below another root. A null
     * argument restores the installation root.
     */
    public static function setStateRoot( ?string $root ): void
    {
        self::$stateRoot = $root;
    }

    /**
     * @return bool True when the process runs with the effective user id 0.
     *              False where the posix extension is missing.
     */
    private static function isRoot(): bool
    {
        if ( self::$isRootHook !== null )
        {
            return (bool)( self::$isRootHook )();
        }

        return function_exists( 'posix_geteuid' ) && posix_geteuid() === 0;
    }

    /**
     * Changes owner and group of a path itself, never of what a link points
     * to.
     *
     * @return bool False when either change failed or is not possible here.
     */
    private static function changeOwner( string $path, int $uid, int $gid ): bool
    {
        if ( self::$changeOwnerHook !== null )
        {
            return (bool)( self::$changeOwnerHook )( $path, $uid, $gid );
        }

        return @lchown( $path, $uid ) && @lchgrp( $path, $gid );
    }

    /**
     * @param bool $follow follow a link at $path (the owner of its target,
     *                     as for a var/ that is a symlink into a shared
     *                     directory); false reads the link itself
     * @return array|null array( uid, gid ), null when it cannot be read.
     */
    private static function ownerOf( string $path, bool $follow = false ): ?array
    {
        if ( self::$ownerOfHook !== null )
        {
            return ( self::$ownerOfHook )( $path );
        }

        $stat = $follow ? @stat( $path ) : @lstat( $path );

        return $stat === false ? null : array( $stat['uid'], $stat['gid'] );
    }

    /**
     * One directory for the whole installation, not one per VarDir: the
     * admin of one siteaccess, the cron run of another and the console of a
     * third must all see the same self-test and the same cached tool lists.
     * eZSys::varDirectory() differs per siteaccess where siteaccesses set
     * their own [FileSettings] VarDir.
     */
    public static function stateDir()
    {
        $dir = ( self::$stateRoot ?? self::rootDir() ) . '/' . self::STATE_DIR;
        self::prepareStateDir( $dir );

        return $dir;
    }

    /**
     * Creates the state directory $dir when it is missing, group-writable
     * ([FileSettings] StorageDirPermissions within 0770, with the group's
     * read, write and search bits always set), and gives it the owner and
     * group of the directory that holds it (var/, the site's).
     *
     * The web server (PHP-FPM as the site user) and a CLI run or Velocity's
     * workers as root write here alike. A directory or file that root
     * creates belongs to root, and the web server could no longer write it.
     * Run as root, this method therefore hands the directory and every file
     * in it that root owns to the site's owner and group, as expLogRotator
     * does with a rotated log; anyone else cannot change an owner and relies
     * on the shared group and mode.
     *
     * @return bool Whether $dir is a directory afterwards.
     */
    public static function prepareStateDir( $dir )
    {
        if ( !is_dir( $dir ) )
        {
            // Shared with the group the web server and the CLI have in
            // common, never with others -- also where StorageDirPermissions
            // is still the stock 0777.
            $perm = self::dirPermissions();
            if ( class_exists( 'eZDir' ) )
            {
                eZDir::mkdir( $dir, $perm, true );
            }
            else
            {
                $umask = umask( 0 );
                @mkdir( $dir, $perm, true );
                umask( $umask );
            }
        }
        if ( !is_dir( $dir ) )
        {
            return false;
        }
        // Only a real directory: mkdir() fails silently when a file already
        // sits at this path, and a symlink must not be chowned.
        if ( is_link( $dir ) || !self::isRoot() )
        {
            return true;
        }
        $owner = self::siteOwner( $dir );
        if ( $owner === null )
        {
            return true;
        }
        self::adoptOwner( $dir, $owner, self::dirPermissions() );
        // the files root left here before (a CLI run, Velocity's workers)
        foreach ( glob( $dir . '/*' ) ?: array() as $path )
        {
            $current = self::ownerOf( $path );
            if ( $current !== null && (int)$current[0] === 0 && is_file( $path ) && !is_link( $path ) )
            {
                self::adoptOwner( $path, $owner, self::filePermissions() );
            }
        }

        return true;
    }

    /**
     * The owner and group the state belongs to: those of the directory that
     * holds the state directory (var/). Null when that cannot be read or is
     * root's itself (nothing to hand over then).
     *
     * @return array|null array( uid, gid )
     */
    public static function siteOwner( $dir )
    {
        $owner = self::ownerOf( dirname( rtrim( $dir, '/' ) ), true );
        if ( $owner === null || (int)$owner[0] === 0 )
        {
            return null;
        }

        return array( (int)$owner[0], (int)$owner[1] );
    }

    /**
     * Gives $path to $owner (array( uid, gid )) and adds the group bits of
     * $mode, when running as root and it belongs to someone else. A symlink
     * is never followed. A failed change of owner is warned about once per
     * process (ownershipWarnings()).
     *
     * @return bool Whether every change that was needed succeeded.
     */
    public static function adoptOwner( $path, $owner, $mode )
    {
        if ( !self::isRoot() || !is_array( $owner ) || is_link( $path ) )
        {
            return false;
        }
        $current = self::ownerOf( $path );
        if ( $current === null )
        {
            return false;
        }
        $ok = true;
        if ( (int)$current[0] !== (int)$owner[0] || (int)$current[1] !== (int)$owner[1] )
        {
            $ok = self::changeOwner( $path, (int)$owner[0], (int)$owner[1] );
            if ( !$ok && self::$ownershipWarnings === array() )
            {
                // Once per process: a cron run must not fill the log.
                $message = "Could not hand {$path} to {$owner[0]}:{$owner[1]}";
                self::$ownershipWarnings[] = $message;
                if ( class_exists( 'eZDebug', false ) )
                {
                    eZDebug::writeWarning( $message, 'expMcpAdmin' );
                }
            }
        }
        $stat = @lstat( $path );
        if ( is_array( $stat ) )
        {
            $have = (int)$stat['mode'] & 0777;
            $want = $have | ( $mode & 0070 );
            if ( $have !== $want )
            {
                $ok = @chmod( $path, $want ) && $ok;
            }
        }
        clearstatcache( true, $path );

        return $ok;
    }

    /**
     * [FileSettings] StorageDirPermissions within 0770, always
     * group-writable; 0770 when unset.
     */
    public static function dirPermissions()
    {
        $perm = 0770;
        $ini  = eZINI::instance();
        if ( $ini->hasVariable( 'FileSettings', 'StorageDirPermissions' ) )
        {
            $perm = octdec( $ini->variable( 'FileSettings', 'StorageDirPermissions' ) ) & 0770;
        }

        return $perm | 0070;
    }

    /**
     * After a run as root, gives a path in the state directory (or the
     * directory itself) to the owner of the state directory's parent, so the
     * web server and the deploy user can still write. Nothing happens for a
     * normal user, for a link, when the parent belongs to root or cannot be
     * read, or when the owner already matches.
     */
    private static function handOver( string $path, ?string $stateDir = null ): void
    {
        if ( !self::isRoot() || is_link( $path ) )
        {
            return;
        }

        // The parent of the state directory, not of $path: a file inside
        // follows the same owner as the directory.
        $owner = self::siteOwner( $stateDir ?? ( self::$stateRoot ?? self::rootDir() ) . '/' . self::STATE_DIR );
        if ( $owner === null )
        {
            return;
        }

        self::adoptOwner( $path, $owner, is_dir( $path ) ? self::dirPermissions() : self::filePermissions() );
    }

    /**
     * @return string[] The warning about a failed ownership change in this process
     *                  (at most one).
     */
    public static function ownershipWarnings(): array
    {
        return self::$ownershipWarnings;
    }

    /**
     * @return array|null The stored value, or null when there is none.
     */
    public static function readState( $name )
    {
        $file = self::stateDir() . '/' . self::stateName( $name ) . '.json';
        if ( !is_file( $file ) )
        {
            return null;
        }

        $data = json_decode( (string)@file_get_contents( $file ), true );

        return is_array( $data ) ? $data : null;
    }

    /**
     * Written with [FileSettings] StorageFilePermissions, so the web server
     * and a CLI user of the same group can both write next, others cannot.
     * The temporary file gets an unpredictable name and is created by
     * tempnam(), which refuses to follow a planted symlink.
     */
    public static function writeState( $name, array $data )
    {
        return self::writeStateFile( self::stateDir(), $name, $data );
    }

    /**
     * writeState() into the directory $dir (prepared by prepareStateDir()).
     * Run as root, the file is given to the directory's owner and group
     * before it takes its place, so the web server can replace it next.
     */
    public static function writeStateFile( $dir, $name, array $data )
    {
        $file = $dir . '/' . self::stateName( $name ) . '.json';
        $json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
        $tmp  = @tempnam( $dir, 'state-' );
        if ( $json === false || $tmp === false || @file_put_contents( $tmp, $json ) === false )
        {
            if ( $tmp !== false )
            {
                @unlink( $tmp );
            }
            return false;
        }
        @chmod( $tmp, self::filePermissions() );
        // Before the rename, so the file never shows up root-owned. Only a
        // file of its own in the state directory: tempnam() falls back to
        // the system temp directory, and a hard link means the name was
        // swapped for another file.
        $stat = @lstat( $tmp );
        if ( !is_link( $dir ) && realpath( dirname( $tmp ) ) === realpath( $dir ) && $stat !== false && $stat['nlink'] === 1 )
        {
            self::handOver( $tmp, $dir );
        }
        if ( !@rename( $tmp, $file ) )
        {
            @unlink( $tmp );
            return false;
        }

        return true;
    }

    /**
     * [FileSettings] StorageFilePermissions within 0770, always
     * group-writable; 0660 when unset.
     */
    public static function filePermissions()
    {
        $ini = eZINI::instance();
        if ( $ini->hasVariable( 'FileSettings', 'StorageFilePermissions' ) )
        {
            return ( octdec( $ini->variable( 'FileSettings', 'StorageFilePermissions' ) ) & 0770 ) | 0060;
        }

        return 0660;
    }

    private static function stateName( $name )
    {
        return preg_replace( '/[^a-z0-9_-]+/i', '_', (string)$name );
    }

    /**
     * Pretty JSON for display.
     */
    public static function prettyJson( $value )
    {
        $json = json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );

        return $json === false ? '' : $json;
    }

    public static function formatBytes( $bytes )
    {
        $bytes = (int)$bytes;
        if ( $bytes < 1024 )
        {
            return $bytes . ' B';
        }
        if ( $bytes < 1048576 )
        {
            return number_format( $bytes / 1024, 1 ) . ' KB';
        }

        return number_format( $bytes / 1048576, 1 ) . ' MB';
    }

    /**
     * The address of a view of the module with its view parameters:
     * mcp/<view>/(name)/value/... Empty values are left out.
     *
     * The kernel decodes a request path twice (eZSys and eZURI), so every
     * part of a value between slashes is percent-encoded twice, as the
     * kernel's own views do. A "/" stays as it is: the URI parser joins the
     * parts after a view parameter back into its value, and an encoded slash
     * is refused by Apache.
     *
     * @param string $view
     * @param array $parameters name => value, in the order they appear
     * @return string Without a leading slash, for ezurl or redirect().
     */
    public static function viewUrl( $view, array $parameters = array() )
    {
        $url = 'mcp/' . $view;
        foreach ( $parameters as $name => $value )
        {
            $value = (string)$value;
            if ( $value === '' )
            {
                continue;
            }
            $parts = array();
            foreach ( explode( '/', $value ) as $part )
            {
                $parts[] = rawurlencode( rawurlencode( $part ) );
            }
            $url .= '/(' . $name . ')/' . implode( '/', $parts );
        }

        return $url;
    }

    /**
     * One view parameter of the request, from $Params['UserParameters'].
     *
     * @return string|null The value, or null when the URL does not carry it.
     */
    public static function viewParameter( array $Params, $name )
    {
        if ( !isset( $Params['UserParameters'] ) || !is_array( $Params['UserParameters'] )
             || !array_key_exists( $name, $Params['UserParameters'] ) )
        {
            return null;
        }
        $value = $Params['UserParameters'][$name];

        return is_scalar( $value ) ? (string)$value : null;
    }

    /**
     * Redirects to a view of the module with view parameters and ends the
     * request.
     *
     * Not eZModule::redirectTo(): the kernel adds the request's query string
     * to every module redirect, so an old ?query address would be sent back
     * to itself.
     *
     * @param string $view
     * @param array $parameters See viewUrl().
     * @param string $status For example "301 Moved Permanently".
     */
    public static function redirect( $view, array $parameters, $status )
    {
        $target = self::viewUrl( $view, $parameters );
        eZURI::transformURI( $target, false, 'full', false );
        eZHTTPTool::redirect( $target, array(), $status, false );
        eZExecution::cleanExit();
    }

    /**
     * Redirects an address of the old form (mcp/log?level=warning) once to
     * the same view with view parameters (mcp/log/(level)/warning). Returns
     * only when the request carries none of the old query names.
     *
     * @param string $view
     * @param array $map query name => view parameter name (null: dropped), in URL order
     */
    public static function redirectQuery( $view, array $map )
    {
        if ( ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) !== 'GET' || !$_GET )
        {
            return;
        }

        $found      = false;
        $parameters = array();
        foreach ( $map as $query => $name )
        {
            if ( !array_key_exists( $query, $_GET ) )
            {
                continue;
            }
            $found = true;
            if ( $name !== null && is_scalar( $_GET[$query] ) )
            {
                $parameters[$name] = self::cleanValue( (string)$_GET[$query] );
            }
        }
        if ( $found )
        {
            self::redirect( $view, $parameters, '301 Moved Permanently' );
        }
    }

    /**
     * A value fit for a view parameter: no control characters and no
     * backslash (both are refused in a redirect address), at most 200
     * characters, trimmed.
     */
    public static function cleanValue( $value )
    {
        $value = preg_replace( '/[\x00-\x1F\x7F\\\\]+/u', ' ', (string)$value );

        return mb_substr( trim( (string)$value ), 0, 200 );
    }

    /**
     * The view's tabs, for the shared navigation template.
     */
    public static function result( $view, $template, array $title )
    {
        $Result = array();
        $Result['content'] = $template;
        $Result['path'] = array(
            array( 'url' => 'setup/cache', 'text' => ezpI18n::tr( 'design/admin/parts/setup/menu', 'Setup' ) ),
            array( 'url' => 'mcp/dashboard', 'text' => 'MCP' ),
        );
        foreach ( $title as $text )
        {
            $Result['path'][] = array( 'url' => false, 'text' => $text );
        }

        return $Result;
    }
}
