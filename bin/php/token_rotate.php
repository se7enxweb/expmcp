#!/usr/bin/env php
<?php
/**
 * Rotate one MCP access token, named by its prefix, from the command line.
 *
 * @description Rotate an MCP token (--prefix=<prefix> [--output=<file>]): new token, old one revoked
 *
 * Usage:
 *   php extension/expmcp/bin/php/token_rotate.php -s <siteaccess> --prefix=<prefix> [--output=<file>]
 *   (or php bin/php/console ext:expmcp:token_rotate)
 *
 * Issues a successor with the same user, name and scopes and revokes the old
 * token. Without --output the new token appears once on its own line; with
 * --output it goes into a new file with mode 0600 (an existing file is never
 * overwritten) and only the new prefix is shown. An unknown prefix ends with
 * FAIL and exit code 1.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "Rotate one MCP access token of one siteaccess's database, named by its prefix.\n"
                      . "The new token is shown once (or written to --output); the old one is revoked.",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions(
    '[prefix:][output:]',
    '',
    array(
        'prefix' => 'Prefix of the token to rotate (required)',
        'output' => 'Write the new token to this new file (mode 0600) instead of standard output',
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
$output = trim( (string)$options['output'] );
if ( $prefix === '' )
{
    $cli->error( 'FAIL --prefix=<prefix> is required' );
    $script->shutdown( 1 );
}
// Checked before rotating so a refused file does not leave an unsaved token behind.
if ( $output !== '' && file_exists( $output ) )
{
    $cli->error( 'FAIL the file ' . $output . ' exists; it is not overwritten' );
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
$answer = expMcpTokenAdmin::rotate( $service, new expMcpTokenAudit(), (int)$row['id'],
    expMcpTokenAdmin::SCOPE_ANY, 0, time(), array( 'transport' => 'cli', 'os_user' => get_current_user() ) );

if ( !$answer['ok'] )
{
    foreach ( $answer['errors'] as $text )
    {
        $cli->error( (string)$text );
    }
    $cli->error( 'FAIL token ' . $prefix . ' was not rotated' );
    $script->shutdown( 1 );
}

$token     = (string) $answer['token'];
$new       = expMcpTokenAdmin::present( (array)$answer['row'], time() );
$newPrefix = (string)$new['prefix'];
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
        $cli->error( 'FAIL token ' . $newPrefix . ' was issued but not saved; revoke it in Setup > MCP > Tokens' );
        $script->shutdown( 1 );
    }
    $cli->output( 'Token written to ' . $output );
}
$cli->output( 'PASS token ' . $prefix . ' rotated to ' . $newPrefix . ', expires ' . date( 'Y-m-d', (int)$new['expires'] ) );
$script->shutdown( 0 );
