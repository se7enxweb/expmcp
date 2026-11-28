#!/usr/bin/env php
<?php
/**
 * Create the tables of expmcp (idempotent): --check reports, --install creates, --dry-run lists the statements,
 * --write-files rewrites share/db_schema.dba and sql/<engine>/schema.sql.
 *
 * @description Create the expmcp tables for one siteaccess's database (--check, --install, --dry-run, --write-files)
 *
 * Usage:
 *   php extension/expmcp/bin/php/schema.php -s <siteaccess> --install [--dry-run]   (or php bin/php/console ext:expmcp:schema)
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "Create the tables of expmcp in the database of one siteaccess (idempotent).\n"
                      . "The siteaccess is required; the command names it and its database, and looks at no other.",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions(
    '[check][install][dry-run][write-files]',
    '',
    array(
        'check'       => 'Only report which tables are missing (the default)',
        'install'     => 'Create the missing tables',
        'dry-run'     => 'With --install: print the statements, change nothing',
        'write-files' => 'Rewrite share/db_schema.dba and sql/<engine>/schema.sql, no database needed',
    )
);
// No silent fall back to the default siteaccess: it may be another customer's database. --write-files needs none.
if ( empty( $options['siteaccess'] ) && empty( $options['write-files'] ) )
{
    $cli->error( 'FAIL -s <siteaccess> is required: the tables are created in the database of exactly one siteaccess' );
    $script->shutdown( 1 );
}
if ( empty( $options['siteaccess'] ) )
{
    // Without a siteaccess nothing connects to a database: the files come from the schema class alone.
    $script->shutdown( expMcpSchema::writeFiles( $cli ) );
}
$script->setUseSiteAccess( $options['siteaccess'] );
$script->initialize();

$script->shutdown( expMcpSchema::run( $options, $cli ) );
