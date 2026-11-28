#!/usr/bin/env php
<?php
/**
 * List the MCP access tokens of one siteaccess's database.
 *
 * @description List MCP tokens ([--user=<login>] [--json]): prefix, name, user, scopes, dates, status
 *
 * Usage:
 *   php extension/expmcp/bin/php/token_list.php -s <siteaccess> [--user=<login>] [--json]
 *   (or php bin/php/console ext:expmcp:token_list)
 *
 * Shows prefix, name, user, scopes, created, expires, last used and status;
 * never a secret.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "List the MCP access tokens of one siteaccess's database, optionally for one user.",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions(
    '[user:][json]',
    '',
    array(
        'user' => 'Only the tokens of this login',
        'json' => 'Print JSON',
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

$userId = null;
$login  = trim( (string)$options['user'] );
if ( $login !== '' )
{
    $account = eZUser::fetchByName( $login );
    if ( !$account instanceof eZUser )
    {
        $cli->error( 'FAIL there is no user ' . $login );
        $script->shutdown( 1 );
    }
    $userId = (int)$account->attribute( 'contentobject_id' );
}

$logins  = array();
$loginOf = static function ( $id ) use ( &$logins ) {
    $id = (int)$id;
    if ( $id <= 0 )
    {
        return '';
    }
    if ( !array_key_exists( $id, $logins ) )
    {
        $account = eZUser::fetch( $id );
        $logins[$id] = $account instanceof eZUser ? (string)$account->attribute( 'login' ) : '#' . $id;
    }
    return $logins[$id];
};

try
{
    $rows = ( new expMcpTokenService() )->listTokens( $userId );
}
catch ( Exception $e )
{
    $cli->error( 'FAIL the tokens cannot be listed: ' . $e->getMessage() );
    $script->shutdown( 1 );
}

$now    = time();
$tokens = array();
foreach ( $rows as $row )
{
    $row['user_login']       = $loginOf( $row['user_id'] ?? 0 );
    $row['created_by_login'] = $loginOf( $row['created_by'] ?? 0 );
    $tokens[] = expMcpTokenAdmin::present( $row, $now );
}

$day = static function ( $time ) {
    return (int)$time > 0 ? date( 'Y-m-d H:i', (int)$time ) : '-';
};
if ( $options['json'] )
{
    $cli->output( json_encode( $tokens, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
}
else
{
    foreach ( $tokens as $token )
    {
        $scopes = implode( ',', (array)( $token['scopes'] ?? array() ) );
        $cli->output( sprintf( '%-18s %-8s %-20s %-30s scopes=%s created=%s expires=%s last_used=%s',
            $token['prefix'], $token['status'], $token['user_login'], $token['name'],
            $scopes === '' ? '-' : $scopes,
            $day( $token['created'] ?? 0 ), $day( $token['expires'] ?? 0 ), $day( $token['last_used'] ?? 0 ) ) );
    }
}
$cli->output( 'PASS ' . count( $tokens ) . ' token(s)' . ( $login !== '' ? ' for ' . $login : '' ) );
$script->shutdown( 0 );
