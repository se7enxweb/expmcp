<?php
/**
 * Boots the Exponential kernel for the MCP server process.
 *
 * The single most important job of this class is output discipline. The MCP
 * stdio transport requires that stdout carry nothing but newline-delimited
 * JSON-RPC messages; one stray notice or echo from kernel code corrupts the
 * stream and the client disconnects. Everything the kernel prints during
 * startup is therefore captured and rerouted to the log.
 *
 * The bootstrap sequence itself follows eep (eep.php, GPL-3) in shape, which
 * is the arrangement known to work for CLI use of this kernel.
 */
class expMcpBootstrap
{
    /** @var bool */
    private static $booted = false;

    /** @var string */
    private static $rootDir = '';

    /** @var eZScript|null */
    private static $script = null;

    /**
     * Boots the kernel. Safe to call more than once; later calls are no-ops.
     *
     * @param string $rootDir    Absolute path to the Exponential root.
     * @param string $siteAccess Siteaccess to run under.
     * @param Psr\Log\LoggerInterface $logger Receives anything the kernel prints.
     *
     * @throws RuntimeException when the kernel cannot be initialised.
     */
    public static function boot( $rootDir, $siteAccess, Psr\Log\LoggerInterface $logger )
    {
        if ( self::$booted )
        {
            return;
        }

        self::$rootDir = rtrim( $rootDir, '/' );

        // Errors must never reach stdout, whichever transport is in use.
        ini_set( 'display_errors', 'stderr' );
        ini_set( 'html_errors', '0' );

        $autoload = self::$rootDir . '/autoload.php';
        if ( !file_exists( $autoload ) )
        {
            throw new RuntimeException( "Exponential autoload.php not found at {$autoload}" );
        }

        // Everything from here until initialize() returns is swallowed.
        ob_start();
        try
        {
            require_once $autoload;
            chdir( self::$rootDir );

            if ( !class_exists( 'eZScript', true ) )
            {
                throw new RuntimeException( 'eZScript not available after loading autoload.php' );
            }

            // Not initialised by the kernel in every code path; setting it up
            // front avoids a warning during class attribute access.
            $GLOBALS['eZContentClassAttributeCacheListFull'] = null;

            self::$script = eZScript::instance( array(
                'description'    => 'expmcp — MCP server for Exponential',
                'use-session'    => false,
                'use-modules'    => true,
                'use-extensions' => true,
                'site-access'    => $siteAccess,
            ) );
            self::$script->setUseSiteAccess( $siteAccess );
            self::$script->initialize();
        }
        catch ( Throwable $e )
        {
            $stray = ob_get_clean();
            if ( $stray !== '' )
            {
                $logger->warning( 'Kernel output captured during failed bootstrap', array( 'output' => $stray ) );
            }
            throw new RuntimeException( 'Kernel bootstrap failed: ' . $e->getMessage(), 0, $e );
        }

        $stray = ob_get_clean();
        if ( $stray !== false && trim( $stray ) !== '' )
        {
            $logger->warning( 'Kernel wrote to stdout during bootstrap; captured', array( 'output' => $stray ) );
        }

        self::$booted = true;
        $logger->info( 'Kernel booted', array( 'siteaccess' => $siteAccess, 'root' => self::$rootDir ) );
    }

    /**
     * Runs a callable with stdout captured, so that kernel code which prints
     * cannot corrupt the JSON-RPC stream. Anything printed is logged instead.
     *
     * @param callable $fn
     * @return mixed The callable's return value.
     */
    public static function guardOutput( callable $fn, Psr\Log\LoggerInterface $logger )
    {
        ob_start();
        try
        {
            $result = $fn();
        }
        catch ( Throwable $e )
        {
            $stray = ob_get_clean();
            if ( $stray !== false && trim( $stray ) !== '' )
            {
                $logger->warning( 'Stray output during tool call', array( 'output' => $stray ) );
            }
            throw $e;
        }

        $stray = ob_get_clean();
        if ( $stray !== false && trim( $stray ) !== '' )
        {
            $logger->warning( 'Stray output during tool call', array( 'output' => $stray ) );
        }

        return $result;
    }

    public static function rootDir()
    {
        return self::$rootDir;
    }

    public static function isBooted()
    {
        return self::$booted;
    }

    /**
     * Shuts the kernel down without inheriting eep's unconditional exit code 1.
     */
    public static function shutdown( $exitCode = 0 )
    {
        if ( self::$script instanceof eZScript )
        {
            self::$script->setExitCode( $exitCode );
            self::$script->shutdown( $exitCode );
        }
    }
}
