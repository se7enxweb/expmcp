#!/usr/bin/env php
<?php
/**
 * Show the write-ahead audit trail of the MCP server (table expmcp_audit), or prune it by an explicit age.
 *
 * @description Show the MCP write audit (filters, --unfinished, --json) or prune it (--prune --older-than-days=<n>)
 *
 * Usage:
 *   php extension/expmcp/bin/php/audit.php -s <siteaccess> [--phase=<p>] [--unfinished] [--json]   (or php bin/php/console ext:expmcp:audit)
 *   php extension/expmcp/bin/php/audit.php -s <siteaccess> --prune --older-than-days=<n> [--dry-run]
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "Show the write-ahead audit trail of the MCP server (expmcp_audit) of one siteaccess's database,\n"
                      . "or remove entries older than an explicit number of days. Nothing prunes automatically.",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions(
    '[limit:][phase:][user:][tool:][since:][unfinished][json][prune][older-than-days:][dry-run]',
    '',
    array(
        'limit'           => 'Maximum number of entries, default 50',
        'phase'           => 'started, done, failed, refused or auth_failed',
        'user'            => 'User login or id',
        'tool'            => 'Tool name',
        'since'           => 'Entries from this day on (Y-m-d)',
        'unfinished'      => 'Started writes without an outcome entry (older than 60 s)',
        'json'            => 'Print JSON',
        'prune'           => 'Remove entries older than --older-than-days',
        'older-than-days' => 'With --prune: the age in days',
        'dry-run'         => 'With --prune: only count, remove nothing',
    )
);
// No silent fall back to the default siteaccess: it may be another customer's database.
if ( empty( $options['siteaccess'] ) )
{
    $cli->error( 'FAIL -s <siteaccess> is required: the audit lives in the database of exactly one siteaccess' );
    $script->shutdown( 1 );
}
$script->setUseSiteAccess( $options['siteaccess'] );
$script->initialize();

$store = new expMcpAuditStore( (string)$options['siteaccess'] );
$script->shutdown( $store->runCommand( $options, $cli ) );
