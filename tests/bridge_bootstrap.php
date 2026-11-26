<?php
/**
 * Shared start of the bridge tests (tests/bridge_unit.php,
 * tests/bridge_inprocess.php): boots the kernel of the installation the
 * command runs in and loads the expmcp classes from the extension this file
 * belongs to, so a test always checks the code next to it (a working copy
 * outside the installation as much as extension/expmcp).
 *
 * The installation is the current directory when it holds autoload.php,
 * otherwise the one four levels above this file (extension/expmcp/tests/).
 *
 * Not a command of its own; it is included.
 */

$expMcpTestRoot = is_file( getcwd() . '/autoload.php' ) && is_dir( getcwd() . '/kernel' )
    ? getcwd()
    : dirname( __FILE__, 4 );
chdir( $expMcpTestRoot );
require_once $expMcpTestRoot . '/autoload.php';

// The classes of this working copy win over the installation's autoload map.
$expMcpTestClasses = array();
$expMcpTestIterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__ ) . '/classes', FilesystemIterator::SKIP_DOTS ) );
foreach ( $expMcpTestIterator as $file )
{
    if ( $file->getExtension() === 'php' )
    {
        $expMcpTestClasses[strtolower( $file->getBasename( '.php' ) )] = $file->getPathname();
    }
}
spl_autoload_register( static function ( $class ) use ( $expMcpTestClasses ) {
    $key = strtolower( (string)$class );
    if ( isset( $expMcpTestClasses[$key] ) )
    {
        require_once $expMcpTestClasses[$key];
    }
}, true, true );

/**
 * A tiny assertion counter: PASS/FAIL lines and an exit code.
 */
final class expMcpBridgeTestRun
{
    public static $failures = 0;
    public static $passes   = 0;

    public static function check( $label, $condition, $detail = '' )
    {
        if ( $condition )
        {
            self::$passes++;
            echo "PASS {$label}\n";
            return true;
        }
        self::$failures++;
        echo "FAIL {$label}" . ( $detail !== '' ? " -- {$detail}" : '' ) . "\n";
        return false;
    }

    public static function throws( $label, callable $fn, $class = 'Throwable' )
    {
        try
        {
            $fn();
        }
        catch ( Throwable $e )
        {
            return self::check( $label, $e instanceof $class, get_class( $e ) . ': ' . $e->getMessage() );
        }

        return self::check( $label, false, 'nothing was thrown' );
    }

    public static function finish()
    {
        echo sprintf( "%s %d passed, %d failed\n", self::$failures ? 'FAIL' : 'PASS', self::$passes, self::$failures );

        return self::$failures ? 1 : 0;
    }
}
