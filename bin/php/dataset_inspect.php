#!/usr/bin/env php
<?php
/**
 * Inspect a dataset package without importing it: the same answer as
 * the MCP tool exp_dataset_inspect, as JSON.
 *
 * @description Inspect a dataset package (manifest, checksums, counts, report summary, leak re-scan, preflight)
 *
 * Usage (long options only with "="):
 *   php extension/expmcp/bin/php/dataset_inspect.php -s <siteaccess> [--file=<zip>] [--mode=preserve|remap]
 *       [--no-preflight]
 *   (or php bin/php/console ext:expmcp:dataset_inspect)
 *
 *   -s              required: the siteaccess checked as import target by the preflight
 *   --file          a package: a name inside [Dataset] PackageDir or a path to a ZIP; without it the
 *                   packages in PackageDir are listed
 *   --mode          the import mode the preflight checks for (default preserve)
 *   --no-preflight  only verify and describe the package
 *
 * Reads only: the package is extracted to a scratch directory below the var
 * directory and removed again. The MCP SDK is not needed. The siteaccess
 * must be on [Security] AllowedSiteAccesses, as for the tool.
 *
 * Exit codes: 0 the package is valid (or the list was printed), 1 invalid
 * or refused, 2 setup refused.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "Inspect a dataset package without importing it (the answer of exp_dataset_inspect, as JSON).",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions( '[file:][mode:][no-preflight]', '', array(
    'file'         => 'Package: a name inside [Dataset] PackageDir or a path to a ZIP',
    'mode'         => 'Import mode the preflight checks for: preserve (default) or remap',
    'no-preflight' => 'Skip the preflight against this installation',
) );
$script->initialize();

if ( empty( $options['siteaccess'] ) )
{
    $cli->error( 'REFUSED Name the siteaccess with -s <siteaccess>: the preflight checks its database.' );
    $script->shutdown( 2 );
}

$siteAccess = (string)$script->usedSiteAccess();
$ini        = expMcpSettings::ini();
$file       = $options['file'] ? (string)$options['file'] : null;

// A path outside [Dataset] PackageDir: the operator on the shell may name
// any ZIP, so the tool runs with the file's own directory as package
// directory. The tool's path checks apply unchanged inside it.
$directory = null;
if ( $file !== null && str_contains( $file, '/' ) )
{
    $real = realpath( $file );
    if ( $real === false || !is_file( $real ) )
    {
        $cli->error( "REFUSED The file '{$file}' does not exist." );
        $script->shutdown( 2 );
    }
    $directory = dirname( $real );
    $file      = basename( $real );
}

// The siteaccess must be on [Security] AllowedSiteAccesses, as for every
// expmcp entry point; say so instead of failing with a bare exception.
try
{
    $security = new expMcpSecurity( $ini, false, 'stdio' );
}
catch ( RuntimeException $e )
{
    $cli->error( $e->getMessage() );
    $script->shutdown( 2 );
}

$tool = new class( $security, null, $siteAccess, $ini, null, $directory ) extends expMcpDatasetTool
{
    /** @var string|null */
    private $directory;

    public function __construct( ?expMcpSecurity $security, $logger, $siteAccess, ?eZINI $ini, ?expMcpWriteGuard $writeGuard, $directory )
    {
        parent::__construct( $security ?? new expMcpSecurity( $ini, false, 'stdio' ), $logger, $siteAccess, $ini, $writeGuard );
        $this->directory = $directory;
    }

    protected function packageDir()
    {
        return $this->directory ?? parent::packageDir();
    }
};

$answer = $tool->runInspect( $file, $options['no-preflight'] ? false : true, $options['mode'] ? (string)$options['mode'] : null );

$cli->output( json_encode( $answer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR ) );

$ok = !isset( $answer['error'] ) && ( $file === null || ( $answer['valid'] ?? false ) === true );
$script->shutdown( $ok ? 0 : 1 );
