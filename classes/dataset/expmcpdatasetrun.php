<?php
/**
 * A resumable dataset run: one directory, one state file, one lock.
 *
 * This kernel has no content-job queue, so long exports and imports work in
 * time-sliced steps. Every entry point (admin view, CLI, MCP tool) holds a
 * run directory <base>/<run_id>/ with state.json -- phase, cursor, counters,
 * the parameters of the run -- and continues from it when called again with
 * the run id. The phases themselves are idempotent; this class only keeps the
 * book.
 *
 * Run ids are 16 random hex digits. They name a directory, so open() accepts
 * nothing else: an id can never be a path.
 *
 * The lock is an flock() on run.lock (and optionally on a target lock file
 * beside the run directories), so it is released by the kernel when the
 * process ends, however it ends. A stale file does not block anything.
 *
 * The base directory usually lies below the var directory, and the var
 * directory below the document root: every directory this class creates
 * gets a deny file (protectDirectory()), so a misconfigured web server does
 * not hand out run files or packages.
 *
 * A run can hold a secret (secret.key, mode 0600): the key of the export's
 * pseudonyms. It is never copied into a package, a report, the state or the
 * audit line.
 */
class expMcpDatasetRun
{
    const STATE_FILE = 'state.json';

    const LOCK_FILE = 'run.lock';

    const ID_PATTERN = '/^[0-9a-f]{16}$/';

    const VERSION = 1;

    const SECRET_FILE = 'secret.key';

    /** The deny file written into every directory protectDirectory() covers. */
    const HTACCESS = "# Written by expmcp: nothing in here is served.\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";

    /** @var string */
    private $baseDir;

    /** @var string */
    private $runId;

    /** @var array */
    private $state;

    /** @var resource[] */
    private $locks = array();

    /** @var callable */
    private $clock;

    /** @var float|null */
    private $deadline = null;

    private function __construct( $baseDir, $runId, array $state )
    {
        $this->baseDir = rtrim( $baseDir, '/' );
        $this->runId   = $runId;
        $this->state   = $state;
        $this->clock   = 'microtime';
    }

    /**
     * The default parent directory: <var dir>/expmcp/dataset below the
     * installation root. Needs the kernel; tests and callers pass their own.
     *
     * @throws RuntimeException without the kernel
     */
    public static function defaultBaseDir()
    {
        if ( !class_exists( 'eZSys' ) )
        {
            throw new RuntimeException( 'No base directory given and eZSys is not available.' );
        }

        return rtrim( eZSys::rootDir(), '/' ) . '/' . trim( eZSys::varDirectory(), '/' ) . '/expmcp/dataset';
    }

    /**
     * Starts a run.
     *
     * @param string $baseDir parent of the run directories
     * @param string $kind    export or import
     * @param array  $params  the run's parameters (rule file name, checksum, mode, ...); scalars and arrays of them
     * @throws RuntimeException
     */
    public static function create( $baseDir, $kind, array $params = array() )
    {
        if ( !in_array( $kind, array( 'export', 'import' ), true ) )
        {
            throw new InvalidArgumentException( "Unknown run kind '{$kind}'." );
        }
        self::ensureDir( $baseDir );
        for ( $try = 0; $try < 5; $try++ )
        {
            $id  = bin2hex( random_bytes( 8 ) );
            $dir = rtrim( $baseDir, '/' ) . '/' . $id;
            if ( @mkdir( $dir, 0750 ) )
            {
                self::protectDirectory( $dir );
                $now = gmdate( 'c' );
                $run = new self( $baseDir, $id, array(
                    'version' => self::VERSION, 'run_id' => $id, 'kind' => $kind, 'created' => $now, 'updated' => $now,
                    'phase' => 'new', 'done' => false, 'cursor' => array(), 'counters' => array(), 'params' => $params,
                ) );
                $run->save();

                return $run;
            }
        }
        throw new RuntimeException( "Cannot create a run directory in '{$baseDir}'." );
    }

    /**
     * Opens an existing run.
     *
     * @throws RuntimeException when the id is malformed, the run is unknown or its state unreadable
     */
    public static function open( $baseDir, $runId )
    {
        $runId = (string)$runId;
        if ( !preg_match( self::ID_PATTERN, $runId ) )
        {
            throw new RuntimeException( 'A run id is 16 hexadecimal digits.' );
        }
        $file = rtrim( $baseDir, '/' ) . '/' . $runId . '/' . self::STATE_FILE;
        if ( !is_file( $file ) )
        {
            throw new RuntimeException( "Unknown run '{$runId}'." );
        }
        $state = json_decode( (string)file_get_contents( $file ), true );
        if ( !is_array( $state ) || ( $state['run_id'] ?? null ) !== $runId )
        {
            throw new RuntimeException( "The state of run '{$runId}' is unreadable." );
        }

        return new self( $baseDir, $runId, $state );
    }

    /**
     * Run ids below $baseDir, newest first, each with kind, phase, done and updated.
     *
     * @return array[]
     */
    public static function listRuns( $baseDir )
    {
        $runs = array();
        foreach ( (array)glob( rtrim( $baseDir, '/' ) . '/*/' . self::STATE_FILE ) as $file )
        {
            $state = json_decode( (string)file_get_contents( $file ), true );
            if ( is_array( $state ) && preg_match( self::ID_PATTERN, (string)( $state['run_id'] ?? '' ) ) )
            {
                $runs[] = array(
                    'run_id' => $state['run_id'], 'kind' => $state['kind'] ?? '', 'phase' => $state['phase'] ?? '',
                    'done' => (bool)( $state['done'] ?? false ), 'updated' => $state['updated'] ?? '',
                );
            }
        }
        usort( $runs, function ( $a, $b ) { return strcmp( $b['updated'], $a['updated'] ); } );

        return $runs;
    }

    public function runId()
    {
        return $this->runId;
    }

    public function dir()
    {
        return $this->baseDir . '/' . $this->runId;
    }

    /** A path inside the run directory; refuses to leave it. */
    public function path( $relative = '' )
    {
        $relative = trim( (string)$relative, '/' );
        if ( $relative !== '' && ( strpos( $relative, '..' ) !== false || strpos( $relative, "\0" ) !== false ) )
        {
            throw new InvalidArgumentException( 'A path inside a run must not contain "..".' );
        }

        return $this->dir() . ( $relative === '' ? '' : '/' . $relative );
    }

    public function kind()
    {
        return $this->state['kind'];
    }

    public function state()
    {
        return $this->state;
    }

    public function param( $name, $default = null )
    {
        return $this->state['params'][$name] ?? $default;
    }

    /** Sets a parameter of the run (saved with the next save()). */
    public function setParam( $name, $value )
    {
        $this->state['params'][$name] = $value;
    }

    public function phase()
    {
        return $this->state['phase'];
    }

    public function setPhase( $phase )
    {
        $this->state['phase'] = (string)$phase;
        $this->save();
    }

    public function isDone()
    {
        return (bool)$this->state['done'];
    }

    public function markDone()
    {
        $this->state['done'] = true;
        $this->state['phase'] = 'done';
        $this->save();
    }

    /** Where a phase stopped; any JSON-able value, null when it has not started. */
    public function cursor( $phase )
    {
        return $this->state['cursor'][$phase] ?? null;
    }

    public function setCursor( $phase, $cursor )
    {
        $this->state['cursor'][$phase] = $cursor;
        $this->save();
    }

    public function counter( $name )
    {
        return (int)( $this->state['counters'][$name] ?? 0 );
    }

    public function increment( $name, $by = 1 )
    {
        $this->state['counters'][$name] = $this->counter( $name ) + (int)$by;
    }

    public function counters()
    {
        return $this->state['counters'];
    }

    /** Atomic: written beside the state file and renamed over it. */
    public function save()
    {
        $this->state['updated'] = gmdate( 'c' );
        $file = $this->path( self::STATE_FILE );
        $tmp  = $file . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
        $json = json_encode( $this->state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
        if ( file_put_contents( $tmp, $json . "\n" ) === false || !rename( $tmp, $file ) )
        {
            @unlink( $tmp );
            throw new RuntimeException( "Cannot save the state of run '{$this->runId}'." );
        }
        @chmod( $file, 0640 );
    }

    /**
     * Takes the run's lock, and with $targetKey also the lock of that target
     * (any string naming it: a database and siteaccess, a directory), so two
     * runs cannot write the same place. Not blocking.
     *
     * @throws RuntimeException when somebody else holds either lock
     */
    public function lock( $targetKey = null )
    {
        $this->acquire( $this->path( self::LOCK_FILE ), 'This run is already being processed.' );
        if ( $targetKey !== null && $targetKey !== '' )
        {
            try
            {
                $this->acquire( $this->baseDir . '/target-' . sha1( (string)$targetKey ) . '.lock', 'Another run is working on the same target.' );
            }
            catch ( RuntimeException $e )
            {
                $this->unlock();
                throw $e;
            }
        }
    }

    public function unlock()
    {
        foreach ( $this->locks as $handle )
        {
            flock( $handle, LOCK_UN );
            fclose( $handle );
        }
        $this->locks = array();
    }

    public function isLocked()
    {
        return $this->locks !== array();
    }

    // ----- time budget -----

    /** Replaces the clock (float seconds); for tests. */
    public function setClock( callable $clock )
    {
        $this->clock = $clock;
    }

    /** Starts a slice of $seconds from now. */
    public function startBudget( $seconds )
    {
        $this->deadline = $this->now() + max( 0.0, (float)$seconds );
    }

    /** Seconds left in the slice; never negative; unlimited (INF) before startBudget(). */
    public function budgetLeft()
    {
        return $this->deadline === null ? INF : max( 0.0, $this->deadline - $this->now() );
    }

    public function budgetExceeded()
    {
        return $this->deadline !== null && $this->now() >= $this->deadline;
    }

    /**
     * The run's secret: 64 hex digits, created on first use with mode 0600.
     *
     * @param bool $create create it when missing
     * @return string|null null when missing and not created
     * @throws RuntimeException when it cannot be written
     */
    public function secret( $create = false )
    {
        $file = $this->path( self::SECRET_FILE );
        if ( is_file( $file ) )
        {
            $secret = trim( (string)file_get_contents( $file ) );
            if ( preg_match( '/^[0-9a-f]{64}$/', $secret ) )
            {
                return $secret;
            }
        }
        if ( !$create )
        {
            return null;
        }
        $secret = bin2hex( random_bytes( 32 ) );
        $old = umask( 0077 );
        $written = file_put_contents( $file, $secret . "\n" );
        umask( $old );
        if ( $written === false )
        {
            throw new RuntimeException( "Cannot write the secret of run '{$this->runId}'." );
        }
        @chmod( $file, 0600 );

        return $secret;
    }

    /**
     * Removes files and directories of the run (paths inside it), quietly.
     *
     * @param string[] $relatives
     */
    public function removePaths( array $relatives )
    {
        foreach ( $relatives as $relative )
        {
            $path = $this->path( $relative );
            if ( is_dir( $path ) && !is_link( $path ) )
            {
                self::removeTree( $path );
            }
            elseif ( file_exists( $path ) || is_link( $path ) )
            {
                @unlink( $path );
            }
        }
    }

    /**
     * Writes the deny files (.htaccess, an empty index.html) into $dir when
     * they are missing. Quiet: a directory that cannot take them still works.
     *
     * @param string $dir
     */
    public static function protectDirectory( $dir )
    {
        $dir = rtrim( (string)$dir, '/' );
        if ( $dir === '' || !is_dir( $dir ) )
        {
            return;
        }
        if ( !file_exists( $dir . '/.htaccess' ) )
        {
            @file_put_contents( $dir . '/.htaccess', self::HTACCESS );
            @chmod( $dir . '/.htaccess', 0644 );
        }
        if ( !file_exists( $dir . '/index.html' ) )
        {
            @file_put_contents( $dir . '/index.html', '' );
            @chmod( $dir . '/index.html', 0644 );
        }
    }

    /**
     * Creates $dir (with parents) when missing and protects it.
     *
     * @param string $dir
     * @throws RuntimeException
     */
    public static function ensureProtectedDir( $dir )
    {
        self::ensureDir( $dir );
        self::protectDirectory( $dir );
    }

    /** Removes the run directory and everything in it. */
    public function delete()
    {
        $this->unlock();
        $dir = $this->dir();
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ( $items as $item )
        {
            $item->isDir() && !$item->isLink() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
        }
        @rmdir( $dir );
    }

    private static function removeTree( $dir )
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ( $items as $item )
        {
            $item->isDir() && !$item->isLink() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
        }
        @rmdir( $dir );
    }

    private function now()
    {
        return (float)call_user_func( $this->clock, true );
    }

    private function acquire( $file, $message )
    {
        $handle = @fopen( $file, 'c' );
        if ( $handle === false )
        {
            throw new RuntimeException( "Cannot open the lock file '" . basename( $file ) . "'." );
        }
        if ( !flock( $handle, LOCK_EX | LOCK_NB ) )
        {
            fclose( $handle );
            throw new RuntimeException( $message );
        }
        $this->locks[] = $handle;
    }

    private static function ensureDir( $dir )
    {
        if ( !is_dir( $dir ) && !@mkdir( $dir, 0750, true ) && !is_dir( $dir ) )
        {
            throw new RuntimeException( "Cannot create the directory '{$dir}'." );
        }
        self::protectDirectory( $dir );
    }
}
