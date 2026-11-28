#!/usr/bin/env php
<?php
/**
 * Revoke one MCP access token, named by its prefix, from the command line.
 *
 * @description Revoke an MCP token (--prefix=<prefix>)
 *
 * Usage:
 *   php extension/expmcp/bin/php/token_revoke.php -s <siteaccess> --prefix=<prefix>
 *   (or php bin/php/console ext:expmcp:token_revoke)
 *
 * The prefix is the public part shown by token_list and in Setup > MCP > Tokens.
 * An unknown prefix ends with FAIL and exit code 1.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "Revoke one MCP access token of one siteaccess's database, named by its prefix.",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions(
    '[prefix:]',
    '',
    array(
        'prefix' => 'Prefix of the token to revoke (required)',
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

$prefix = trim( (string)$options['prefix'] );
if ( $prefix === '' )
{
    $cli->error( 'FAIL --prefix=<prefix> is required' );
    $script->shutdown( 1 );
}

$service = new expMcpTokenService();
$row     = $service->fetchByPrefix( $prefix );
if ( !is_array( $row ) )
{
    $cli->error( 'FAIL there is no token with prefix ' . $prefix );
    $script->shutdown( 1 );
}

// Shell access is the authority here: no re-authentication, actor 0.
$answer = expMcpTokenAdmin::revoke( $service, new expMcpTokenAudit(), (int)$row['id'],
    expMcpTokenAdmin::SCOPE_ANY, 0, time(), array( 'transport' => 'cli', 'os_user' => get_current_user() ) );

if ( !$answer['ok'] )
{
    foreach ( $answer['errors'] as $text )
    {
        $cli->error( (string)$text );
    }
    $cli->error( 'FAIL token ' . $prefix . ' was not revoked' );
    $script->shutdown( 1 );
}
$cli->output( 'PASS token ' . $prefix . ' revoked' );
$script->shutdown( 0 );
