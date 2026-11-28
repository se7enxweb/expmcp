#!/usr/bin/env php
<?php
/**
 * Issue an MCP access token for one user from the command line.
 *
 * @description Issue an MCP token (--user=<login> --name=<name> [--scopes=a,b] [--days=<n>] [--output=<file>])
 *
 * Usage:
 *   php extension/expmcp/bin/php/token_create.php -s <siteaccess> --user=<login> --name=<name> [--scopes=core,admin] [--days=90] [--output=<file>]
 *   (or php bin/php/console ext:expmcp:token_create)
 *
 * Without --output the token appears once on its own line; with --output it
 * goes into a new file with mode 0600 (an existing file is never overwritten)
 * and only the prefix is shown.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "Issue an MCP access token for one user of one siteaccess's database.\n"
                      . "The token is shown once (or written to --output); only its hash is stored.",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions(
    '[user:][name:][scopes:][days:][output:]',
    '',
    array(
        'user'   => 'Login of the token user (required)',
        'name'   => 'Token name (required)',
        'scopes' => 'Comma separated tool profiles, default none (every profile the user may use)',
        'days'   => 'Lifetime in days, default [TokenSettings] DefaultLifetimeDays',
        'output' => 'Write the token to this new file (mode 0600) instead of standard output',
    )
);
// No silent fall back to the default siteaccess: it may be another customer's database.
if ( empty( $options['siteaccess'] ) )
{
    $cli->error( 'FAIL -s <siteaccess> is required: tokens live in the database of exactly one siteaccess' );
    $script->shutdown( 1 );
}
$script->setUseSiteAccess( $options['siteaccess'] );
$script->initialize();

$cli->output( 'Siteaccess ' . $script->usedSiteAccess() . ', database ' . eZDB::instance()->DB );

$login  = trim( (string)$options['user'] );
$output = trim( (string)$options['output'] );
if ( $login === '' || trim( (string)$options['name'] ) === '' )
{
    $cli->error( 'FAIL --user=<login> and --name=<name> are required' );
    $script->shutdown( 1 );
}
// Checked before issuing so a refused file does not leave an unsaved token behind.
if ( $output !== '' && file_exists( $output ) )
{
    $cli->error( 'FAIL the file ' . $output . ' exists; it is not overwritten' );
    $script->shutdown( 1 );
}

$ini      = expMcpAdmin::ini();
$profiles = array();
foreach ( expMcpPrincipal::profileLimitationValues() as $profile )
{
    $profiles[] = (string)$profile['name'];
}

$target  = eZUser::fetchByName( $login );
$context = array(
    'user_id' => $target instanceof eZUser ? (int)$target->attribute( 'contentobject_id' ) : 0,
    'user_exists' => $target instanceof eZUser,
    'user_enabled' => $target instanceof eZUser && $target->isEnabled(),
    'user_can_use' => false, 'allowed_profiles' => array(),
    'profiles' => $profiles,
    'default_days' => (int)$ini->variable( 'TokenSettings', 'DefaultLifetimeDays' ),
    'max_days' => (int)$ini->variable( 'TokenSettings', 'MaxLifetimeDays' ),
);
if ( $target instanceof eZUser )
{
    try
    {
        $context['allowed_profiles'] = expMcpTokenAdmin::profilesFromAccess( (array)$target->hasAccessTo( 'mcp', 'use' ) );
        $context['user_can_use'] = true;
    }
    catch ( InvalidArgumentException $e )
    {
        $context['user_can_use'] = false;
    }
}

// Shell access is the authority here: no re-authentication, actor 0.
$answer = expMcpTokenAdmin::create( new expMcpTokenService(), new expMcpTokenAudit(), array(
    'name' => (string)$options['name'], 'scopes' => (string)$options['scopes'], 'days' => (string)$options['days'],
), $context, expMcpTokenAdmin::SCOPE_ANY, 0, array( 'transport' => 'cli', 'os_user' => get_current_user() ) );

if ( !$answer['ok'] )
{
    foreach ( $answer['errors'] as $text )
    {
        $cli->error( (string)$text );
    }
    $cli->error( 'FAIL no token was issued' );
    $script->shutdown( 1 );
}

$token = (string) $answer['token'];
$row    = expMcpTokenAdmin::present( (array)$answer['row'], time() );
$prefix = (string)$row['prefix'];
if ( $output === '' )
{
    $cli->output( $token );
}
else
{
    try
    {
        expMcpTokenAdmin::writeTokenFile( $output, $token );
    }
    catch ( RuntimeException $e )
    {
        $cli->error( $e->getMessage() );
        $cli->error( 'FAIL token ' . $prefix . ' was issued but not saved; revoke it in Setup > MCP > Tokens' );
        $script->shutdown( 1 );
    }
    $cli->output( 'Token written to ' . $output );
}
$cli->output( 'PASS token ' . $prefix . ' for ' . $login . ', expires ' . date( 'Y-m-d', (int)$row['expires'] ) );
$script->shutdown( 0 );
