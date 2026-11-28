#!/usr/bin/env php
<?php
/**
 * Export an anonymized dataset of this installation as a ZIP package.
 *
 * @description Export an anonymized dataset as a ZIP package (rule file; --dry-run only counts)
 *
 * The same engine as the admin view mcp/dataset and the MCP tool
 * exp_dataset_export; the MCP SDK is not needed. Reads the installation
 * only; writes the run directory (<VarDir>/expmcp/dataset/<run_id>) and the
 * package ([Dataset] PackageDir, or --out). Runs to completion in this
 * process and prints the report summary and the package path. Every run is
 * written to the audit log (rule file, counts, checksum; never a value).
 *
 * Usage (long options only with "="):
 *   php extension/expmcp/bin/php/dataset_export.php -s <siteaccess> --rules=<name or path>
 *       [--out=<zip>] [--dry-run] [--allow-findings] [--resume=<run_id>] [--user=<login>]
 *   (or php bin/php/console ext:expmcp:dataset_export)
 *
 *   -s                 required: the siteaccess whose database, var directory and settings are exported
 *   --rules            a rule file named in [Dataset] RuleFiles[] (entry or file name), or a path to one
 *   --out              move the finished package to this file (must not exist; its directory must)
 *   --dry-run          select and count only, write no package
 *   --allow-findings   build the package even when the leak scan finds personal data (the only override
 *                      of the scan; the admin view and the MCP tool have none - prefer dismissing a single
 *                      false positive with [Anonymize] LeakAllow[] in the rule file)
 *   --resume           continue an interrupted run; the rule file is taken from the run
 *   --user             the account the run is recorded for; it needs the policy mcp/dataset_export
 *
 * Gates: [Dataset] AllowExport=true in expmcp.ini of the siteaccess, and the
 * siteaccess must be on [Security] AllowedSiteAccesses, as for every expmcp
 * entry point. Without --user the run is recorded for "shell" (the shell
 * account is the gate). Expired runs of every siteaccess's var directory are
 * pruned first ([Dataset] KeepPackagesHours).
 *
 * Exit codes: 0 package built or dry run done, 1 aborted or failed, 2 refused
 * (setup, gate, rule file), 3 --user unknown or without the policy.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "Export an anonymized dataset of this installation as a ZIP package.\n"
                      . "Reads only; writes the run directory and the package. Needs [Dataset] AllowExport=true.",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions( '[rules:][out:][dry-run][allow-findings][resume:][user:]', '', array(
    'rules'          => 'Rule file: a name from [Dataset] RuleFiles[] or a path',
    'out'            => 'Move the finished package to this file',
    'dry-run'        => 'Select and count only; write no package',
    'allow-findings' => 'Build the package even with leak findings',
    'resume'         => 'Continue the run with this id',
    'user'           => 'Login the run is recorded for (needs mcp/dataset_export)',
) );
$script->initialize();

$refuse = static function ( $message, $code = 2 ) use ( $cli, $script )
{
    $cli->error( 'REFUSED ' . $message );
    $script->shutdown( $code );
};

if ( empty( $options['siteaccess'] ) )
{
    $refuse( 'Name the siteaccess with -s <siteaccess>: it decides which database and var directory are exported.' );
}

$siteAccess = (string)$script->usedSiteAccess();
$root       = rtrim( eZSys::rootDir(), '/' );
$settings   = expMcpDatasetTool::exportSettings( expMcpSettings::ini(), $root );
if ( !$settings['allow_export'] )
{
    $refuse( "Dataset export is off: [Dataset] AllowExport is not true in expmcp.ini of siteaccess '{$siteAccess}'." );
}
try
{
    ( new expMcpSecurity( expMcpSettings::ini(), false, 'stdio' ) )->assertSiteAccessAllowed( $siteAccess );
}
catch ( RuntimeException $e )
{
    $refuse( $e->getMessage() );
}

// Expired runs and packages, in the var directory of every siteaccess.
try
{
    $pruned = expMcpMaintenance::pruneDatasetExports();
    if ( $pruned['removed'] )
    {
        $cli->output( sprintf( 'Removed %d expired export run(s).', count( $pruned['removed'] ) ) );
    }
}
catch ( Throwable $e )
{
    $cli->warning( 'Expired export runs could not be pruned: ' . get_class( $e ) );
}

// The account the run is recorded for.
$actor = 'shell';
if ( $options['user'] )
{
    $user = eZUser::fetchByName( (string)$options['user'] );
    if ( !$user instanceof eZUser )
    {
        $refuse( "There is no user '" . $options['user'] . "'.", 3 );
    }
    $access = $user->hasAccessTo( 'mcp', 'dataset_export' );
    if ( !isset( $access['accessWord'] ) || $access['accessWord'] === 'no' )
    {
        $refuse( "The user '" . $options['user'] . "' has no 'mcp/dataset_export' policy.", 3 );
    }
    $actor = (string)$user->attribute( 'login' );
}

// The rule file: a configured name, else a path (relative to the working
// directory, then to the installation root). Ignored with --resume.
$resume    = $options['resume'] ? (string)$options['resume'] : null;
$rulesPath = null;
if ( $resume === null )
{
    $name = trim( (string)$options['rules'] );
    if ( $name === '' )
    {
        $refuse( 'Name a rule file with --rules=<name or path>. Configured: '
                 . ( $settings['rule_files'] ? implode( ', ', $settings['rule_files'] ) : '(none)' ) );
    }
    $rulesPath = expMcpDatasetTool::exportRuleFileFor( $settings['rule_paths'], $name );
    if ( $rulesPath === null )
    {
        foreach ( array( $name, $root . '/' . ltrim( $name, '/' ) ) as $candidate )
        {
            if ( is_file( $candidate ) )
            {
                $rulesPath = realpath( $candidate );
                break;
            }
        }
    }
    if ( $rulesPath === null || !is_file( $rulesPath ) )
    {
        $refuse( "The rule file '{$name}' is neither in [Dataset] RuleFiles[] nor a readable file." );
    }
}

$out = $options['out'] ? (string)$options['out'] : null;
if ( $out !== null )
{
    $outDir = realpath( dirname( $out ) );
    if ( $outDir === false || !is_dir( $outDir ) || !is_writable( $outDir ) )
    {
        $refuse( "The directory of --out does not exist or is not writable: " . dirname( $out ) );
    }
    $out = $outDir . '/' . basename( $out );
    if ( file_exists( $out ) )
    {
        $refuse( "--out names an existing file; it is not overwritten: {$out}" );
    }
}

$env = array(
    'base_dir'    => $settings['base_dir'],
    'package_dir' => $settings['package_dir'],
    'entry'       => 'cli',
    'actor'       => $actor,
    'siteaccess'  => $siteAccess,
    'budget'      => 30,           // slices only to print progress; the loop runs to the end
    'keep_hours'  => $settings['keep_hours'],
    'rule_files'  => null,         // the operator on the shell may name any rule file
);

$db = eZDB::instance();
$cli->output( sprintf( 'Export from siteaccess %s, database %s (%s), rule file %s%s', $siteAccess, (string)$db->DB,
                       $db->databaseName(), $rulesPath !== null ? basename( $rulesPath ) : '(from run ' . $resume . ')',
                       $options['dry-run'] ? ', dry run' : '' ) );

$info = expMcpDatasetTool::exportExecute( array(
    'rules' => $rulesPath, 'dry_run' => (bool)$options['dry-run'], 'allow_findings' => (bool)$options['allow-findings'],
    'run_id' => $resume,
), $env );
while ( isset( $info['run_id'] ) && !$info['done'] )
{
    $cli->output( sprintf( '  run %s: phase %s (%d/%d), %d of %d objects, %d%%', $info['run_id'], $info['phase'],
                           $info['progress']['phase_index'], $info['progress']['phases'], $info['progress']['objects_done'],
                           $info['progress']['objects_total'], $info['progress']['percent'] ) );
    $info = expMcpDatasetTool::exportExecute( array( 'run_id' => $info['run_id'] ), $env );
}

if ( !isset( $info['run_id'] ) )
{
    $cli->error( 'REFUSED ' . (string)( $info['error'] ?? 'the export did not start' ) );
    foreach ( (array)( $info['errors'] ?? array() ) as $message )
    {
        $cli->error( '  ' . $message );
    }
    $script->shutdown( 2 );
}

// --out: move the package out of the package directory.
if ( $out !== null && $info['result'] === 'ok' && is_array( $info['package'] ) && $info['package']['available'] )
{
    $from = $info['package']['path'];
    if ( !@rename( $from, $out ) )
    {
        if ( !@copy( $from, $out ) || hash_file( 'sha256', $out ) !== $info['package']['sha256'] )
        {
            @unlink( $out );
            $cli->error( "Could not move the package to {$out}; it stays at {$from}." );
            $out = null;
        }
        else
        {
            @unlink( $from );
        }
    }
    if ( $out !== null )
    {
        $packageJson = $settings['base_dir'] . '/' . $info['run_id'] . '/package.json';
        $package     = json_decode( (string)@file_get_contents( $packageJson ), true );
        if ( is_array( $package ) )
        {
            $package['path'] = $out;
            @file_put_contents( $packageJson, json_encode( $package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
        }
        $info['package']['path'] = $out;
    }
}

// Report summary.
$cli->output( '' );
$cli->output( sprintf( 'Run %s: %s', $info['run_id'], strtoupper( (string)$info['result'] ) ) );
$counts = array();
foreach ( $info['counts'] as $name => $n )
{
    $counts[] = $name . '=' . $n;
}
$cli->output( '  selected: ' . ( $counts ? implode( ', ', $counts ) : '-' ) . ', estimate ' . $info['bytes_estimate'] . ' bytes' );
$cli->output( sprintf( '  report: %d warning(s), %d attribute(s) in clear text, %d cut relation(s), %d rejected value(s), %d leak finding(s)',
                       $info['summary']['warnings'], $info['summary']['clear_text_attributes'], $info['summary']['cut_relations'],
                       $info['summary']['rejected_values'], $info['summary']['leak_findings'] ) );

$report = expMcpDatasetTool::exportReport( $settings['base_dir'], $info['run_id'], 50 );
if ( is_array( $report ) )
{
    foreach ( $report['clear_text_attributes']['items'] as $row )
    {
        $cli->output( sprintf( '    clear text  %s/%s in %d object(s): %s', $row['class'], $row['attribute'], $row['objects'], $row['reason'] ) );
    }
    foreach ( $report['leak_findings']['items'] as $row )
    {
        $cli->output( sprintf( '    leak        %s %s %s', $row['kind'], $row['location'], $row['masked'] ) );
    }
    foreach ( $report['warnings']['items'] as $row )
    {
        $cli->output( sprintf( '    warning     %s (%dx): %s', $row['code'], $row['count'], $row['message'] ) );
    }
    foreach ( array( 'clear_text_attributes', 'leak_findings', 'warnings' ) as $list )
    {
        if ( $report[$list]['total'] > count( $report[$list]['items'] ) )
        {
            $cli->output( sprintf( '    (%s: %d of %d shown)', $list, count( $report[$list]['items'] ), $report[$list]['total'] ) );
        }
    }
}
$cli->output( '  report files: ' . $settings['base_dir'] . '/' . $info['run_id'] . '/report.md (and report.json)' );

if ( isset( $info['error'] ) )
{
    $cli->error( '  ' . $info['error'] );
}
if ( is_array( $info['package'] ) )
{
    $cli->output( sprintf( '  package: %s (%d bytes, sha256 %s)', $info['package']['path'], $info['package']['bytes'], $info['package']['sha256'] ) );
}

$script->shutdown( in_array( $info['result'], array( 'ok', 'dry-run' ), true ) ? 0 : 1 );
