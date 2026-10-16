<?php
/**
 * The admin module "mcp" (Setup > MCP): the dashboard, tools, console, log,
 * settings and self-test of the expmcp MCP server.
 *
 * Policies: mcp/dashboard (every view that only reads), mcp/console (the
 * console and the self-test, which start the server process) and
 * mcp/dataset_export (the dataset export and the download of its packages).
 * Only the Administrator role, which holds every policy, has them in a new
 * installation.
 *
 * The module exists only on the siteaccesses that activate expmcp (an access
 * extension of admin and editor on alpha).
 */

$Module = array( 'name' => 'MCP',
                 'variable_params' => false );

$ViewList = array();

$ViewList['dashboard'] = array(
    'default_navigation_part' => 'ezsetupnavigationpart',
    'script' => 'dashboard.php',
    'functions' => array( 'dashboard' ),
    'params' => array(),
    'unordered_params' => array() );

$ViewList['tools'] = array(
    'default_navigation_part' => 'ezsetupnavigationpart',
    'script' => 'tools.php',
    'functions' => array( 'dashboard' ),
    'params' => array(),
    'unordered_params' => array( 'profile' => 'Profile' ) );

$ViewList['console'] = array(
    'default_navigation_part' => 'ezsetupnavigationpart',
    'script' => 'console.php',
    'functions' => array( 'console' ),
    'params' => array(),
    'unordered_params' => array( 'tool' => 'Tool', 'siteaccess' => 'SiteAccess' ) );

$ViewList['log'] = array(
    'default_navigation_part' => 'ezsetupnavigationpart',
    'script' => 'log.php',
    'functions' => array( 'dashboard' ),
    'params' => array(),
    'unordered_params' => array( 'level' => 'Level', 'audit' => 'Audit', 'search' => 'Search', 'offset' => 'Offset' ) );

$ViewList['settings'] = array(
    'default_navigation_part' => 'ezsetupnavigationpart',
    'script' => 'settings.php',
    'functions' => array( 'dashboard' ),
    'params' => array(),
    'unordered_params' => array() );

$ViewList['selftest'] = array(
    'default_navigation_part' => 'ezsetupnavigationpart',
    'script' => 'selftest.php',
    'functions' => array( 'console' ),
    'params' => array(),
    'unordered_params' => array( 'siteaccess' => 'SiteAccess' ) );

// The anonymized dataset export: rule file, runs in time slices
// (run), the finished package (download).
$ViewList['dataset'] = array(
    'default_navigation_part' => 'ezsetupnavigationpart',
    'script' => 'dataset.php',
    'functions' => array( 'dataset_export' ),
    'params' => array(),
    'single_post_actions' => array( 'StartButton' => 'Start',
                                    'DryRunButton' => 'DryRun',
                                    'ContinueButton' => 'Continue' ),
    'unordered_params' => array( 'run' => 'Run', 'download' => 'Download' ) );

$FunctionList = array();
$FunctionList['dashboard'] = array();
$FunctionList['console'] = array();
$FunctionList['dataset_export'] = array();
// Not a view: the policy exp_index_write checks before it reindexes or
// removes documents from the Solr index.
$FunctionList['index'] = array();

?>
