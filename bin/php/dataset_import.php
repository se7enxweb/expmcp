#!/usr/bin/env php
<?php
/**
 * Import an anonymized dataset package (ZIP) into this installation: the CLI of exp_dataset_import.
 *
 * @description Import a dataset package into this installation (dry run first, then --confirm-objects and --confirm-package)
 *
 * Usage (long options only with "="):
 *   php extension/expmcp/bin/php/dataset_import.php -s <siteaccess> --file=<package.zip> [--dry-run]
 *   php extension/expmcp/bin/php/dataset_import.php -s <siteaccess> --file=<package.zip> --confirm-objects=<count>
 *       --confirm-package=<sha256> [--mode=preserve|remap] [--steps=1-4,6] [--skip-existing|--update-existing]
 *       [--rules=<rule file>] [--user=<login>]
 *   php extension/expmcp/bin/php/dataset_import.php -s <siteaccess> --resume=<run id>
 *   (or php bin/php/console ext:expmcp:dataset_import)
 *
 * Without --confirm-objects the run is a dry run: it checks the target (preflight) and counts per step, lists the
 * records of the target the import would update, and writes nothing. The real run needs --confirm-objects equal to
 * the object count and --confirm-package equal to the package sha256 the dry run reports. It runs every step
 * in this one process (no time slices), so it suits sets too large for the MCP tool. --resume continues a run that
 * stopped (for example a run of exp_dataset_import); the other options are then taken from the run.
 *
 * Gates: -s is required (the import writes to the database of that siteaccess; without -s it would silently
 * use the default siteaccess's database) and must be on [Security] AllowedSiteAccesses; [Dataset] AllowImport=true
 * in expmcp.ini; [Security] AllowRoleWrite=true when step 5 (roles) runs; the account (--user, else [Security]
 * WriteUserLogin) must hold the policy * / *, because the import creates classes, roles and policies. The package is
 * untrusted: see doc/dataset.md for what an import refuses. --skip-existing leaves records the target holds already
 * alone (the default in remap mode), --update-existing updates them (the default in preserve mode). --rules names a rule file of
 * [Dataset] RuleFiles[] (path or file name) for the [Import] options; without it the rule file the package was made
 * with is used when it is listed there.
 *
 * A preserve import keeps the ids of the package, so the target must be empty apart from the kernel data and use
 * the package's language ids: prepare a fresh installation with dataset_target_prepare.php first.
 *
 * Exit code 0 when the dry run is ready or the import is done, 1 when it is refused or failed, 2 on wrong usage.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "Import a dataset package (ZIP) into this installation.\n"
                      . "Dry run by default; the real run needs --confirm-objects=<object count> and --confirm-package=<sha256>\n"
                      . "of the dry run. -s is required. The account (--user, else [Security] WriteUserLogin) needs the policy */*.",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions(
    '[file:][mode:][steps:][dry-run][skip-existing][update-existing][confirm-objects:][confirm-package:][resume:][user:][rules:]',
    '',
    array(
        'file'            => 'The package (ZIP) to import',
        'mode'            => 'preserve (keep the package ids) or remap (the target allocates ids); default: the mode the package recommends (rule file [Dataset] Mode), else preserve',
        'steps'           => 'Run only these steps, e.g. 1-4,6 (1 meta, 2 classes, 3 tree, 4 relations, 5 roles, 6 test users, 7 tables, 8 finish)',
        'dry-run'         => 'Check and count only; the default without --confirm-objects',
        'skip-existing'   => 'Leave records the target holds already unchanged (default in remap mode)',
        'update-existing' => 'Update records the target holds already (default in preserve mode)',
        'confirm-objects' => 'The object count of the dry run; required for the real run',
        'confirm-package' => 'The package sha256 of the dry run; required for the real run',
        'resume'          => 'Continue the run with this id',
        'user'            => 'Import as this account (needs */*); default [Security] WriteUserLogin',
        'rules'           => 'Rule file for the [Import] options, from [Dataset] RuleFiles[] (path or file name)',
    )
);

// The import writes to the database of a siteaccess; it never falls back to
// the default one.
if ( !$options['siteaccess'] )
{
    $cli->error( 'Name the siteaccess to import into with -s <siteaccess> (or --siteaccess=<siteaccess>).' );
    $script->shutdown( 2 );
}
$script->initialize();

$ini        = eZINI::instance( 'expmcp.ini' );
$siteAccess = (string)$script->usedSiteAccess();
$root       = rtrim( eZSys::rootDir(), '/' );

// The siteaccess must be on [Security] AllowedSiteAccesses, as for every
// expmcp entry point.
try
{
    ( new expMcpSecurity( $ini, false, 'stdio' ) )->assertSiteAccessAllowed( $siteAccess );
}
catch ( RuntimeException $e )
{
    $cli->error( $e->getMessage() );
    $script->shutdown( 1 );
}

if ( !expMcpSettings::flag( $ini, 'Dataset', 'AllowImport', false ) )
{
    $cli->error( 'Dataset import is off: [Dataset] AllowImport is not true in expmcp.ini for siteaccess ' . $siteAccess . '.' );
    $script->shutdown( 1 );
}

// ----- the account -------------------------------------------------------

$login = $options['user'] ? trim( (string)$options['user'] ) : '';
if ( $login === '' && $ini->hasVariable( 'Security', 'WriteUserLogin' ) )
{
    $login = trim( (string)$ini->variable( 'Security', 'WriteUserLogin' ) );
}
if ( $login === '' )
{
    $cli->error( 'Name the importing account with --user=<login>, or set [Security] WriteUserLogin in expmcp.ini.' );
    $script->shutdown( 2 );
}
$user = eZUser::fetchByName( $login );
if ( !$user instanceof eZUser || !$user->isEnabled() )
{
    $cli->error( "The account '{$login}' does not exist or is disabled." );
    $script->shutdown( 1 );
}
$userId = (int)$user->attribute( 'contentobject_id' );
eZUser::setCurrentlyLoggedInUser( $user, $userId, eZUser::NO_SESSION_REGENERATE );
$access = $user->accessArray();
if ( !isset( $access['*']['*'] ) )
{
    $cli->error( "The account '{$login}' does not hold the policy */*; the import creates classes, roles and policies." );
    $script->shutdown( 1 );
}
// The account and the groups it takes its roles from: step 5 never changes a role they hold.
$identity   = array_map( 'intval', (array)$user->groups() );
$identity[] = $userId;

// ----- rule files ---------------------------------------------------------

$ruleFiles = array();
foreach ( expMcpSettings::listSetting( $ini, 'Dataset', 'RuleFiles' ) as $configured )
{
    $ruleFiles[$configured] = str_starts_with( $configured, '/' ) ? $configured : $root . '/' . ltrim( $configured, '/' );
}
$rules = null;
if ( $options['rules'] )
{
    $wanted = (string)$options['rules'];
    $real   = realpath( $wanted );
    foreach ( $ruleFiles as $configured => $path )
    {
        if ( $configured === $wanted || basename( $configured ) === $wanted || ( $real !== false && realpath( $path ) === $real ) )
        {
            $rules = $path;
            break;
        }
    }
    if ( $rules === null )
    {
        $cli->error( "The rule file '{$wanted}' is not listed in [Dataset] RuleFiles[]"
                     . ( $ruleFiles ? ' (' . implode( ', ', array_keys( $ruleFiles ) ) . ').' : ' (the list is empty).' ) );
        $script->shutdown( 2 );
    }
}

// ----- the request --------------------------------------------------------

$resume = $options['resume'] ? (string)$options['resume'] : null;
$file   = $options['file'] ? (string)$options['file'] : null;
if ( $resume === null && $file === null )
{
    $cli->error( 'Name the package with --file=<package.zip>, or continue a run with --resume=<run id>.' );
    $script->shutdown( 2 );
}
$package = null;
if ( $file !== null && $resume === null )
{
    $package = realpath( $file );
    if ( $package === false || !is_file( $package ) )
    {
        $cli->error( "The package '{$file}' does not exist." );
        $script->shutdown( 2 );
    }
}

$confirm = $options['confirm-objects'];
if ( $confirm !== null && $confirm !== false && !ctype_digit( (string)$confirm ) )
{
    $cli->error( '--confirm-objects takes the object count of the dry run, a number.' );
    $script->shutdown( 2 );
}
$confirm = ( $confirm === null || $confirm === false ) ? null : (int)$confirm;
$confirmPackage = $options['confirm-package'] ? strtolower( trim( (string)$options['confirm-package'] ) ) : null;
if ( $confirmPackage !== null && !preg_match( '/^[0-9a-f]{64}\z/', $confirmPackage ) )
{
    $cli->error( '--confirm-package takes the package sha256 of the dry run (64 hex digits).' );
    $script->shutdown( 2 );
}
if ( $options['skip-existing'] && $options['update-existing'] )
{
    $cli->error( 'Give either --skip-existing or --update-existing.' );
    $script->shutdown( 2 );
}

// Step 5 creates roles and policies: the same gate as for exp_dataset_import.
try
{
    $selectedSteps = expMcpDatasetImporter::normalizeSteps( $options['steps'] ? (string)$options['steps'] : null );
}
catch ( InvalidArgumentException $e )
{
    $cli->error( $e->getMessage() );
    $script->shutdown( 2 );
}
if ( $resume !== null )
{
    try
    {
        $stored        = expMcpDatasetRun::open( expMcpDatasetRun::defaultBaseDir(), $resume );
        $selectedSteps = array_map( 'intval', (array)$stored->param( 'steps', $selectedSteps ) );
    }
    catch ( RuntimeException $e )
    {
        $cli->error( $e->getMessage() );
        $script->shutdown( 1 );
    }
}
if ( in_array( expMcpDatasetTool::ROLE_STEP, $selectedSteps, true ) && !expMcpSettings::flag( $ini, 'Security', 'AllowRoleWrite', false ) )
{
    $cli->error( 'Step 5 creates roles and policies, and role changes are off: [Security] AllowRoleWrite is not true in expmcp.ini. '
                 . 'Leave step 5 out (--steps=1-4,6-8) or switch AllowRoleWrite on.' );
    $script->shutdown( 1 );
}

$request = array(
    'file'            => $file !== null ? basename( $file ) : null,
    'package'         => $package,
    'mode'            => $options['mode'] ? (string)$options['mode'] : null,
    // A new run without confirmation is a dry run; --dry-run forces one.
    'dry_run'         => $resume !== null ? ( $options['dry-run'] ? true : null ) : ( $options['dry-run'] || $confirm === null ),
    'steps'           => $options['steps'] ? (string)$options['steps'] : null,
    'skip_existing'   => $options['skip-existing'] ? true : ( $options['update-existing'] ? false : null ),
    'confirm_objects' => $confirm,
    'confirm_package' => $confirmPackage,
    'run_id'          => $resume,
    'rules'           => $rules,
);
$env = array(
    'entry'             => 'cli',
    'actor'             => $login,
    'user_id'           => $userId,
    'siteaccess'        => $siteAccess,
    'budget'            => null,
    'max_objects'       => 0,
    'write_account_all' => true,
    'rule_files'        => array_values( $ruleFiles ),
    'audit'             => new expMcpDatasetAudit(),
    'protected_identity' => array_values( array_unique( $identity ) ),
);

$cli->output( sprintf( 'Siteaccess %s, database %s, account %s.', $siteAccess, (string)eZDB::instance()->DB, $login ) );

// Without a budget the importer runs every step in one call; a step that
// stops with an error ends the loop instead of being retried forever.
$answer = expMcpDatasetTool::importExecute( $request, $env );
while ( empty( $answer['error'] ) && isset( $answer['done'] ) && $answer['done'] === false && isset( $answer['run_id'] ) )
{
    $answer = expMcpDatasetTool::importExecute( array( 'run_id' => $answer['run_id'] ), $env );
}

// ----- the report ---------------------------------------------------------

$json = static function ( $value )
{
    return json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
};
$printEntries = static function ( $title, array $entries ) use ( $cli, $json )
{
    if ( !$entries )
    {
        return;
    }
    $cli->output( $title . ':' );
    foreach ( $entries as $entry )
    {
        // Warnings carry their ids in "context", preflight entries beside code and message.
        $context = isset( $entry['context'] ) ? $entry['context'] : array_diff_key( $entry, array( 'code' => true, 'message' => true ) );
        $cli->output( '  - ' . ( isset( $entry['code'] ) ? $entry['code'] . ': ' : '' )
                      . ( isset( $entry['message'] ) ? $entry['message'] : $json( $entry ) )
                      . ( !empty( $context ) ? '  ' . $json( $context ) : '' ) );
    }
};
$printPreflight = static function ( $preflight ) use ( $cli, $printEntries )
{
    if ( !is_array( $preflight ) )
    {
        return;
    }
    $cli->output( 'Preflight: ' . ( $preflight['ok'] ? 'ok' : 'REFUSED' ) . ' (mode ' . $preflight['mode'] . ', database ' . $preflight['database'] . ')' );
    $printEntries( 'Preflight errors', (array)$preflight['errors'] );
    $printEntries( 'Preflight warnings', (array)$preflight['warnings'] );
};
$printSteps = static function ( array $steps, $key ) use ( $cli, $json )
{
    foreach ( $steps as $number => $step )
    {
        $cli->output( sprintf( '  %d %-10s %s', $number, $step['name'], $json( (object)$step[$key] ) ) );
    }
};

if ( !empty( $answer['error'] ) )
{
    $cli->error( 'Refused: ' . $answer['error'] );
    if ( isset( $answer['mismatch'] ) )
    {
        $cli->output( 'Differs from the run: ' . $json( $answer['mismatch'] ) );
    }
    if ( isset( $answer['hint'] ) )
    {
        $cli->output( $answer['hint'] );
    }
    $printPreflight( $answer['preflight'] ?? null );
    $printEntries( 'Warnings', (array)( $answer['warnings'] ?? array() ) );
    if ( isset( $answer['run_id'] ) )
    {
        $cli->output( 'Run: ' . $answer['run_id'] );
    }
    $script->shutdown( 1 );
}

if ( !empty( $answer['dry_run'] ) )
{
    $cli->output( sprintf( 'Dry run of %s (sha256 %s), mode %s (%s): %d objects. Nothing was written.',
                           $answer['file'], $answer['package_sha256'], $answer['mode'], $answer['mode_source'], $answer['objects'] ) );
    $cli->output( 'Rule file: ' . ( $answer['rules']['name'] ?? '(none)' ) . ' (' . $answer['rules']['source'] . ')' );
    $cli->output( 'Per step:' );
    $printSteps( $answer['planned'], 'counts' );
    $printPreflight( $answer['preflight'] );
    $printEntries( 'Warnings', (array)$answer['warnings'] );
    if ( !empty( $answer['existing']['count'] ) )
    {
        $cli->output( 'Existing records: ' . $answer['existing']['message'] );
        foreach ( (array)$answer['existing']['kinds'] as $kind => $entry )
        {
            $cli->output( sprintf( '  %-12s %d (ids %s%s)', $kind, $entry['count'], implode( ', ', $entry['ids'] ),
                                   $entry['count'] > count( $entry['ids'] ) ? ', ...' : '' ) );
        }
    }
    $cli->output( $answer['ready']
        ? sprintf( 'Ready. Import with: %s -s %s --file=%s --confirm-objects=%d --confirm-package=%s%s', $_SERVER['argv'][0], $siteAccess,
                   $file, $answer['objects'], $answer['package_sha256'],
                   strpos( $answer['mode_source'], 'request' ) === 0 ? ' --mode=' . $answer['mode'] : '' )
        : $answer['next'] );
    $script->shutdown( $answer['ready'] ? 0 : 1 );
}

$cli->output( sprintf( 'Imported %s, mode %s (%s), run %s%s.', $answer['file'], $answer['mode'], $answer['mode_source'], $answer['run_id'],
                       !empty( $answer['repeated'] ) ? ' (finished earlier; its stored result)' : '' ) );
$cli->output( 'Per step:' );
$printSteps( $answer['steps'], 'counts' );
$cli->output( 'Counts: ' . $json( (object)$answer['counts'] ) );
$printPreflight( $answer['preflight'] ?? null );
$printEntries( sprintf( 'Warnings (%d)', $answer['warnings_total'] ), (array)$answer['warnings'] );
if ( $answer['rejected'] )
{
    $cli->output( sprintf( 'Rejected values (%d):', $answer['rejected_total'] ) );
    foreach ( $answer['rejected'] as $rejected )
    {
        $cli->output( '  - ' . $json( $rejected ) );
    }
}
if ( $answer['mode'] === 'remap' )
{
    $sizes = array();
    foreach ( (array)$answer['mapping'] as $kind => $pairs )
    {
        $sizes[] = $kind . ' ' . ( isset( $pairs['total'] ) ? $pairs['total'] : count( (array)$pairs ) );
    }
    $cli->output( 'Id mapping: ' . implode( ', ', $sizes ) . ' (whole mapping in mapping.json beside the result file)' );
    if ( !empty( $answer['unmapped'] ) )
    {
        $cli->output( 'Not mapped (check by hand): ' . $json( $answer['unmapped'] ) );
    }
    if ( trim( (string)$answer['ini_override_proposal'] ) !== '' )
    {
        $cli->output( 'INI override proposal (not written):' );
        $cli->output( $answer['ini_override_proposal'] );
    }
}
if ( isset( $answer['index_hints'] ) )
{
    $cli->output( 'Search index: ' . $answer['index_note'] );
    foreach ( $answer['index_hints'] as $hint )
    {
        $cli->output( '  ' . $hint );
    }
}
$cli->output( 'Result: ' . $answer['result_file'] );

$script->shutdown( 0 );
