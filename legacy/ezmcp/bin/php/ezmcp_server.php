#!/usr/bin/env php
<?php
/**
 * The entry point of the MCP server under its name from before the rename:
 * extension/ezmcp/bin/php/ezmcp_server.php.
 *
 * @description Deprecated old entry point of the MCP server; starts extension/expmcp/bin/php/server.php
 *
 * AI clients registered with ezmcp 0.2.0 or earlier start that path, for
 * example
 *
 *   claude mcp add exponential -- php extension/ezmcp/bin/php/ezmcp_server.php --siteaccess=admin
 *
 * The extension is now extension/expmcp and its server bin/php/server.php.
 * So that such registrations keep working, copy this file to the old place:
 *
 *   mkdir -p extension/ezmcp/bin/php
 *   cp extension/expmcp/legacy/ezmcp/bin/php/ezmcp_server.php extension/ezmcp/bin/php/
 *
 * extension/ezmcp then holds nothing but this file; do not activate it as an
 * extension. It replaces itself with the real server (same process, same
 * standard input and output, same arguments), so a stdio client cannot tell
 * the difference. The server logs a deprecation warning on every start
 * through here. Re-register the client with the new path and remove the old
 * directory when convenient; doc/upgrading.md has the steps.
 *
 * Nothing but JSON-RPC may reach stdout, so everything this script says goes
 * to stderr.
 */

ini_set( 'display_errors', 'stderr' );
ini_set( 'html_errors', '0' );

/**
 * @return string|null Absolute path of extension/expmcp/bin/php/server.php,
 *                     looked for above the path this script was started as
 *                     (which may be a symbolic link) and above its real path.
 */
function expmcp_legacy_find_server()
{
    $starts = array();
    $script = $_SERVER['SCRIPT_FILENAME'] ?? '';
    if ( is_string( $script ) && $script !== '' )
    {
        $starts[] = dirname( str_starts_with( $script, '/' ) ? $script : getcwd() . '/' . $script );
    }
    $starts[] = __DIR__;

    foreach ( $starts as $dir )
    {
        for ( $i = 0; $i < 8 && $dir !== '/' && $dir !== '.'; $i++ )
        {
            $candidate = $dir . '/extension/expmcp/bin/php/server.php';
            if ( is_file( $candidate ) )
            {
                return $candidate;
            }
            $dir = dirname( $dir );
        }
    }

    return null;
}

$server = expmcp_legacy_find_server();
if ( $server === null )
{
    fwrite( STDERR, "ezmcp_server.php: extension/expmcp/bin/php/server.php was not found. "
                  . "The extension ezmcp is now called expmcp; install it as extension/expmcp.\n" );
    exit( 2 );
}

$arguments = array_slice( $_SERVER['argv'] ?? array(), 1 );
$entry     = (string)( $_SERVER['SCRIPT_FILENAME'] ?? __FILE__ );

fwrite( STDERR, "ezmcp_server.php is deprecated: start {$server} instead (doc/upgrading.md of expmcp).\n" );

$environment = getenv();
$environment['EXPMCP_LEGACY_ENTRY'] = $entry;

// Replace this process: the client keeps talking to the same pid over the
// same pipes, and signals reach the server directly.
if ( function_exists( 'pcntl_exec' ) )
{
    @pcntl_exec( PHP_BINARY, array_merge( array( $server ), $arguments ), $environment );
    // Only reached when the exec failed; fall back to a child process.
}

$process = proc_open(
    array_merge( array( PHP_BINARY, $server ), $arguments ),
    array( 0 => STDIN, 1 => STDOUT, 2 => STDERR ),
    $pipes,
    null,
    $environment
);
if ( !is_resource( $process ) )
{
    fwrite( STDERR, "ezmcp_server.php: could not start {$server}.\n" );
    exit( 1 );
}

exit( proc_close( $process ) );
