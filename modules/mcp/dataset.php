<?php
/**
 * mcp/dataset: the anonymized dataset export for installations
 * without a shell and without an MCP client.
 *
 * GET shows the rule files of [Dataset] RuleFiles[], the recent export runs
 * and the report of one run (mcp/dataset/(run)/<run_id>): counts, the
 * attributes exported in clear text, the leak findings (masked), the cut
 * relations and the rejected values. Content values are never shown; the
 * report holds none.
 *
 * POST (StartButton, DryRunButton, ContinueButton) needs the form token
 * (ezformtoken) and advances the run by [Dataset] WebSliceSeconds; until the
 * run is done the page shows its progress and a Continue button. Nothing
 * posts by itself.
 *
 * mcp/dataset/(download)/<run_id> streams the package of a finished run.
 *
 * There is no override of the leak scan here: a package with findings is
 * not built. The rule file dismisses single false positives
 * ([Anonymize] LeakAllow[], LeakAllowLocation[], LeakAllowEmailDomain[]);
 * the global override is dataset_export.php --allow-findings on the shell.
 *
 * Gates: the policy mcp/dataset_export (also checked here, not only by the
 * kernel's view check) and [Dataset] AllowExport=true, for every request of
 * this view. Rule files come from RuleFiles[] only; there is no free path
 * and no upload. Runs on the engine directly; the MCP SDK is not needed.
 */

$Module = $Params['Module'];
$http   = eZHTTPTool::instance();

$user   = eZUser::currentUser();
$access = $user->hasAccessTo( 'mcp', 'dataset_export' );
if ( !isset( $access['accessWord'] ) || $access['accessWord'] === 'no' )
{
    return $Module->handleError( eZError::KERNEL_ACCESS_DENIED, 'kernel' );
}

$settings = expMcpDatasetTool::exportSettings( expMcpAdmin::ini(), expMcpAdmin::rootDir() );
$baseDir  = $settings['base_dir'];
$actor    = (string)$user->attribute( 'login' );

// ── download ────────────────────────────────────────────────────────────────

$download = expMcpAdmin::viewParameter( $Params, 'download' );
if ( $download !== null )
{
    if ( !$settings['allow_export'] || !preg_match( expMcpDatasetRun::ID_PATTERN, $download ) )
    {
        return $Module->handleError( eZError::KERNEL_NOT_AVAILABLE, 'kernel' );
    }
    expMcpDatasetTool::exportPrune( $baseDir, $settings['package_dir'], $settings['keep_hours'] );
    $path = expMcpDatasetTool::exportPackageFile( $baseDir, $settings['package_dir'], $download );
    if ( $path === null )
    {
        return $Module->handleError( eZError::KERNEL_NOT_AVAILABLE, 'kernel' );
    }

    $info = expMcpDatasetTool::exportRunInfo( $baseDir, $download, $settings['package_dir'] );
    $audit = new expMcpDatasetAudit();
    $audit->record( 'dataset.export.download', array(
        'run_id' => $download, 'package' => basename( $path ), 'package_sha256' => (string)$info['package']['sha256'],
        'entry' => 'admin', 'actor' => $actor, 'siteaccess' => expMcpAdmin::currentSiteAccess(), 'result' => 'ok',
    ) );

    while ( ob_get_level() > 0 )
    {
        ob_end_clean();
    }
    foreach ( expMcpDatasetTool::exportDownloadHeaders( $path ) as $header )
    {
        header( $header );
    }
    readfile( $path );
    eZExecution::cleanExit();
}

// ── POST: start, dry run, continue ──────────────────────────────────────────

$error  = '';
$errors = array();
$runId  = (string)expMcpAdmin::viewParameter( $Params, 'run' );
if ( $runId !== '' && !preg_match( expMcpDatasetRun::ID_PATTERN, $runId ) )
{
    $runId = '';
}

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST'
       && ( $Module->isCurrentAction( 'Start' ) || $Module->isCurrentAction( 'DryRun' ) || $Module->isCurrentAction( 'Continue' ) );
$chosen = $isPost ? (string)$http->postVariable( 'RuleFile', '' ) : '';

if ( $isPost )
{
    $continue = $Module->isCurrentAction( 'Continue' );
    if ( !expMcpWriteGuard::formTokenProtects() )
    {
        $error = ezpI18n::tr( 'extension/mcp', 'The form token extension (ezformtoken) is not active, so nothing is run.' );
    }
    elseif ( !$settings['allow_export'] )
    {
        $error = ezpI18n::tr( 'extension/mcp/dataset', 'The dataset export is off: [Dataset] AllowExport is not true in expmcp.ini.' );
    }
    elseif ( $continue )
    {
        $posted = (string)$http->postVariable( 'RunID', '' );
        if ( !preg_match( expMcpDatasetRun::ID_PATTERN, $posted ) )
        {
            $error = ezpI18n::tr( 'extension/mcp/dataset', 'A run id is 16 hexadecimal digits.' );
        }
        else
        {
            $runId  = $posted;
            $answer = expMcpDatasetTool::exportExecute( array( 'run_id' => $runId ), array(
                'base_dir' => $baseDir, 'package_dir' => $settings['package_dir'], 'entry' => 'admin', 'actor' => $actor,
                'siteaccess' => expMcpAdmin::currentSiteAccess(), 'budget' => $settings['web_slice'],
                'keep_hours' => $settings['keep_hours'], 'rule_files' => array_values( $settings['rule_paths'] ),
            ) );
        }
    }
    else
    {
        $rulesPath = expMcpDatasetTool::exportRuleFileFor( $settings['rule_paths'], $chosen );
        if ( $rulesPath === null )
        {
            $error = ezpI18n::tr( 'extension/mcp/dataset', 'Choose a rule file from [Dataset] RuleFiles[].' );
        }
        else
        {
            // No allow_findings from here: a leak finding blocks the package,
            // and only an operator on the shell can override that.
            $answer = expMcpDatasetTool::exportExecute( array(
                'rules'   => $rulesPath,
                'dry_run' => $Module->isCurrentAction( 'DryRun' ),
            ), array(
                'base_dir' => $baseDir, 'package_dir' => $settings['package_dir'], 'entry' => 'admin', 'actor' => $actor,
                'siteaccess' => expMcpAdmin::currentSiteAccess(), 'budget' => $settings['web_slice'],
                'keep_hours' => $settings['keep_hours'], 'rule_files' => array_values( $settings['rule_paths'] ),
            ) );
        }
    }

    if ( $error === '' && isset( $answer ) )
    {
        if ( isset( $answer['run_id'] ) )
        {
            // Post/redirect/get: a reload shows the run, it does not advance it.
            expMcpAdmin::redirect( 'dataset', array( 'run' => $answer['run_id'] ), '303 See Other' );
        }
        $error  = (string)( $answer['error'] ?? ezpI18n::tr( 'extension/mcp/dataset', 'The export did not start.' ) );
        $errors = isset( $answer['errors'] ) && is_array( $answer['errors'] ) ? $answer['errors'] : array();
    }
}

// ── page ────────────────────────────────────────────────────────────────────

// Expired packages go on every visit, not only by the cronjob.
expMcpDatasetTool::exportPrune( $baseDir, $settings['package_dir'], $settings['keep_hours'] );

$runs = $settings['allow_export'] ? expMcpDatasetTool::exportRuns( $baseDir, $settings['package_dir'], 10 ) : array();
if ( $runId === '' && $runs )
{
    $runId = $runs[0]['run_id'];
}

$run    = null;
$report = null;
if ( $runId !== '' && $settings['allow_export'] )
{
    try
    {
        $run    = expMcpDatasetTool::exportRunInfo( $baseDir, $runId, $settings['package_dir'] );
        $report = expMcpDatasetTool::exportReport( $baseDir, $runId );
    }
    catch ( RuntimeException $e )
    {
        $run = null;
        if ( $error === '' )
        {
            $error = ezpI18n::tr( 'extension/mcp/dataset', 'There is no export run %run.', null, array( '%run' => $runId ) );
        }
    }
}

// Sizes for display.
$label = static function ( array $info ) {
    $info['estimate_label'] = expMcpAdmin::formatBytes( $info['bytes_estimate'] );
    $info['package_label']  = is_array( $info['package'] ) ? expMcpAdmin::formatBytes( $info['package']['bytes'] ) : '';

    return $info;
};
$runs = array_map( $label, $runs );
if ( $run !== null )
{
    $run = $label( $run );
}

$ruleFiles = array();
foreach ( $settings['rule_paths'] as $entry => $path )
{
    $ruleFiles[] = array( 'value' => (string)$entry, 'name' => basename( (string)$entry ), 'exists' => is_file( $path ) );
}

$tpl = eZTemplate::factory();
$tpl->setVariable( 'allow_export', $settings['allow_export'] );
$tpl->setVariable( 'form_token', expMcpWriteGuard::formTokenProtects() );
$tpl->setVariable( 'rule_files', $ruleFiles );
$tpl->setVariable( 'chosen', $chosen );
$tpl->setVariable( 'web_slice', $settings['web_slice'] );
$tpl->setVariable( 'keep_hours', $settings['keep_hours'] );
$tpl->setVariable( 'package_dir', expMcpAdmin::relativePath( $settings['package_dir'] ) );
$tpl->setVariable( 'runs', $runs );
$tpl->setVariable( 'run', $run );
$tpl->setVariable( 'report', $report );
$tpl->setVariable( 'error', $error );
$tpl->setVariable( 'errors', $errors );

$Result = expMcpAdmin::result( 'dataset', $tpl->fetch( 'design:mcp/dataset.tpl' ),
                               array( ezpI18n::tr( 'extension/mcp', 'Dataset export' ) ) );
