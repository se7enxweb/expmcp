<?php
/**
 * The admin module "mcp" (Setup > MCP): the dashboard, tools, console, log,
 * settings and self-test of the expmcp MCP server.
 *
 * Policies: mcp/dashboard (every view that only reads), mcp/console (the
 * console and the self-test, which start the server process),
 * mcp/dataset_export (the dataset export and the download of its packages),
 * mcp/audit (the write-ahead audit trail, which shows client arguments),
 * mcp/tokens (issuing, rotating and revoking agent tokens; the limitation
 * Owner narrows it to the user's own tokens, Self, or allows every
 * account's, Any),
 * mcp/index (checked by exp_index_write) and mcp/use (no view: a call made
 * with an agent token is accepted only while the token's user holds it; the
 * limitation Profile narrows it to [ToolProfile_<name>] blocks of
 * expmcp.ini). Only the Administrator role, which holds every policy, has
 * them in a new installation.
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

// The write-ahead audit trail, newest first, with filters and paging.
$ViewList['audit'] = array(
    'default_navigation_part' => 'ezsetupnavigationpart',
    'script' => 'audit.php',
    'functions' => array( 'audit' ),
    'params' => array(),
    'unordered_params' => array( 'phase' => 'Phase', 'user' => 'User', 'tool' => 'Tool',
                                 'transport' => 'Transport', 'since' => 'Since', 'until' => 'Until',
                                 'unfinished' => 'Unfinished', 'offset' => 'Offset' ) );

// Agent tokens: list, issue, rotate and revoke. The changing actions ask
// the user to confirm who they are first.
$ViewList['tokens'] = array(
    'default_navigation_part' => 'ezsetupnavigationpart',
    'script' => 'tokens.php',
    'functions' => array( 'tokens' ),
    'params' => array(),
    'single_post_actions' => array( 'CreateButton' => 'Create',
                                    'RotateButton' => 'Rotate',
                                    'RevokeButton' => 'Revoke',
                                    'CancelButton' => 'Cancel' ),
    'unordered_params' => array( 'revoke' => 'Revoke', 'rotate' => 'Rotate' ) );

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

// The MCP endpoint of the web stack. No policy and no navigation part: the
// per-agent bearer token is the permission (the token's user must hold
// mcp/use), and the view refuses every request without a valid one. It is
// listed in [RoleSettings] PolicyOmitList and [SiteAccessSettings]
// AnonymousAccessList, so a client is never sent to the login page.
$ViewList['endpoint'] = array(
    'script' => 'endpoint.php',
    'params' => array(),
    'unordered_params' => array() );

$FunctionList = array();
$FunctionList['dashboard'] = array();
$FunctionList['console'] = array();
$FunctionList['dataset_export'] = array();
$FunctionList['audit'] = array();
// Self: only tokens of the user's own account. Any: tokens of every
// account, as powerful as the most powerful account it can issue for.
$FunctionList['tokens'] = array(
    'Owner' => array(
        'name' => 'Owner',
        'values' => array(
            array( 'Name' => 'Self', 'value' => '1' ),
            array( 'Name' => 'Any', 'value' => '2' ) ) ) );
// Not a view: the policy exp_index_write checks before it reindexes or
// removes documents from the Solr index.
$FunctionList['index'] = array();
// Not a view: agent tokens act only for users who hold it. Without the
// limitation every tool profile is allowed. The role editor instantiates
// 'class' with array(), hence expMcpPolicy rather than expMcpPrincipal.
$FunctionList['use'] = array(
    'Profile' => array(
        'name' => 'Profile',
        'values' => array(),
        'class' => 'expMcpPolicy',
        'function' => 'profileLimitationValues',
        'parameter' => array() ) );

?>
