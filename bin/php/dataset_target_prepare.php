#!/usr/bin/env php
<?php
/**
 * Give an empty installation the language ids of a dataset package, so the package can be imported in preserve mode.
 *
 * @description Set the languages of an empty target to those of a dataset package (dry run; --apply writes)
 *
 * Usage (long options only with "="):
 *   php extension/expmcp/bin/php/dataset_target_prepare.php -s <siteaccess> --file=<package.zip> [--apply]
 *   (or php bin/php/console ext:expmcp:dataset_target_prepare)
 *
 * Language ids are bits in language_mask and initial_language_id, so a preserve import needs the target to use the
 * package's id for each locale. A fresh installation (kernel cleandata) has eng-GB as id 2; a package made from a
 * German-first site has ger-DE there, and the preflight refuses the import. This script rewrites the target's
 * ezcontent_language and every language id and mask of the kernel's own records (objects, versions, attributes,
 * names, classes, states, URL aliases), the way installing the target with the package's languages would have done:
 *
 *   - a target language whose locale the package has moves to the package's id;
 *   - the target's primary language, when the package lacks its locale and the target lacks the package's primary
 *     locale, becomes the package's primary language (id and locale, also in the kernel records' translations);
 *   - other target languages keep their locale and move to a free id when the package uses theirs;
 *   - package languages still missing are added.
 *
 * It runs only on an otherwise empty target: it refuses when any content object other than the kernel's own ones
 * exists (kernel/sql/common/cleandata.sql), when the siteaccess is not on [Security] AllowedSiteAccesses or when
 * [Dataset] AllowImport is not true. A locale of the package that is not of the form xxx-XX is refused. The writes
 * run in one transaction with database errors as exceptions (rolled back, not a stopped process). Without --apply
 * it only prints the plan. Clear the caches afterwards
 * and set [RegionalSettings] of the siteaccess to the package's languages (the script prints the lines).
 *
 * Exit code 0 when the plan is applied or nothing is to do (or, without --apply, when there is a plan), 1 when
 * refused, 2 on wrong usage.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

require_once dirname( __FILE__ ) . '/../../../../autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array(
    'description'    => "Give an empty installation the language ids of a dataset package (for a preserve import).\n"
                      . "Prints the plan; --apply writes it. -s is required; refuses a target with content.",
    'use-session'    => false,
    'use-modules'    => true,
    'use-extensions' => true,
) );
$script->startup();
$options = $script->getOptions( '[file:][apply]', '', array(
    'file'  => 'The package (ZIP) whose languages the target gets',
    'apply' => 'Write the plan; without it nothing is changed',
) );

if ( !$options['siteaccess'] )
{
    $cli->error( 'Name the siteaccess of the target with -s <siteaccess> (or --siteaccess=<siteaccess>).' );
    $script->shutdown( 2 );
}
if ( !$options['file'] )
{
    $cli->error( 'Name the package with --file=<package.zip>.' );
    $script->shutdown( 2 );
}
$script->initialize();

$siteAccess = (string)$script->usedSiteAccess();
$db         = eZDB::instance();
$apply      = (bool)$options['apply'];
$ini        = eZINI::instance( 'expmcp.ini' );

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
    $cli->error( 'Dataset import is off: [Dataset] AllowImport is not true in expmcp.ini for siteaccess ' . $siteAccess
                 . '; preparing a target is part of an import.' );
    $script->shutdown( 1 );
}

$cli->output( sprintf( 'Siteaccess %s, database %s%s.', $siteAccess, (string)$db->DB, $apply ? '' : ' (dry run: nothing is written)' ) );

if ( $db->databaseName() === 'mongo' )
{
    $cli->error( 'Refused: the target runs on mongo; preserve imports are not supported there, use remap.' );
    $script->shutdown( 1 );
}

// ----- the package's languages ------------------------------------------------

$file = realpath( (string)$options['file'] );
if ( $file === false || !is_file( $file ) )
{
    $cli->error( "The package '" . (string)$options['file'] . "' does not exist." );
    $script->shutdown( 2 );
}
$scratch = expMcpDatasetRun::defaultBaseDir() . '/prepare-' . bin2hex( random_bytes( 8 ) );
$failure = null;
try
{
    $reader    = expMcpDatasetPackageReader::open( $file, $scratch );
    $manifest  = $reader->manifest();
    $languages = (array)$reader->readJson( 'languages.json', array() );
}
catch ( RuntimeException $e )
{
    $failure = $e->getMessage();
}
finally
{
    if ( is_dir( $scratch ) )
    {
        $items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $scratch, FilesystemIterator::SKIP_DOTS ),
                                                RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $items as $item )
        {
            $item->isDir() && !$item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
        }
        rmdir( $scratch );
    }
}
if ( $failure !== null )
{
    $cli->error( 'The package failed verification: ' . $failure );
    $script->shutdown( 1 );
}

$package      = array();
$packageNames = array();
foreach ( $languages as $row )
{
    if ( !is_array( $row ) || !isset( $row['id'], $row['locale'] ) )
    {
        continue;
    }
    if ( !is_string( $row['locale'] ) || !preg_match( '/^[a-z]{3}-[A-Z]{2}(@[A-Za-z0-9]+)?\z/', $row['locale'] ) || !is_numeric( $row['id'] ) )
    {
        $cli->error( 'Refused: languages.json of the package holds a language that is not a numeric id with a locale like eng-GB.' );
        $script->shutdown( 1 );
    }
    $package[(int)$row['id']]         = $row['locale'];
    $packageNames[$row['locale']] = isset( $row['name'] ) && is_scalar( $row['name'] ) && $row['name'] !== ''
                                    ? mb_substr( (string)$row['name'], 0, 255 ) : $row['locale'];
}
$packagePrimary = isset( $manifest['languages'][0] ) ? (string)$manifest['languages'][0] : '';

// ----- the target must be empty -----------------------------------------------

$foreign = array();
foreach ( $db->arrayQuery( 'SELECT id FROM ezcontentobject' ) as $row )
{
    if ( !in_array( (int)$row['id'], expMcpDatasetPreflight::KERNEL_DEFAULT_OBJECT_IDS, true ) )
    {
        $foreign[] = (int)$row['id'];
    }
}
if ( $foreign )
{
    sort( $foreign );
    $cli->error( sprintf( 'Refused: the target holds %d content objects besides the kernel ones (ids %s%s). '
                          . 'Languages are only rewritten on an otherwise empty installation.',
                          count( $foreign ), implode( ', ', array_slice( $foreign, 0, 20 ) ), count( $foreign ) > 20 ? ', ...' : '' ) );
    $script->shutdown( 1 );
}

// ----- the plan ---------------------------------------------------------------

$target      = array();
$targetNames = array();
foreach ( $db->arrayQuery( 'SELECT id, locale, name FROM ezcontent_language' ) as $row )
{
    $target[(int)$row['id']]      = (string)$row['locale'];
    $targetNames[(int)$row['id']] = (string)$row['name'];
}
$primaryRows   = $db->arrayQuery( 'SELECT initial_language_id FROM ezcontentobject WHERE id = 1' );
$targetPrimary = isset( $primaryRows[0]['initial_language_id'] ) ? ( (int)$primaryRows[0]['initial_language_id'] & ~1 ) : 0;

$plan = expMcpDatasetTool::importLanguagePlan( $target, $package, $packagePrimary, $targetPrimary );
if ( $plan['errors'] )
{
    foreach ( $plan['errors'] as $error )
    {
        $cli->error( 'Refused: ' . $error );
    }
    $script->shutdown( 1 );
}

$describe = static function ( array $list )
{
    $out = array();
    foreach ( $list as $id => $locale )
    {
        $out[] = $locale . '=' . $id;
    }
    return $out ? implode( ', ', $out ) : '(none)';
};
$cli->output( 'Target languages:  ' . $describe( $target ) );
$cli->output( 'Package languages: ' . $describe( $package ) . ( $packagePrimary !== '' ? " (primary {$packagePrimary})" : '' ) );
$cli->output( 'Result:            ' . $describe( $plan['result'] ) );

if ( !$plan['map'] && !$plan['insert'] && $plan['rename'] === null )
{
    $cli->output( 'Nothing to do: the target already uses the package\'s language ids.' );
    $script->shutdown( 0 );
}
foreach ( $plan['map'] as $old => $new )
{
    $cli->output( sprintf( '  move   %s: id %d -> %d', $target[$old], $old, $new ) );
}
if ( $plan['rename'] !== null )
{
    $cli->output( sprintf( '  rename %s -> %s (the language of the kernel records)', $plan['rename']['from'], $plan['rename']['to'] ) );
}
foreach ( $plan['insert'] as $id => $locale )
{
    $cli->output( sprintf( '  add    %s as id %d', $locale, $id ) );
}

// Every language id and mask column of the kernel schema. Values are
// rewritten through a negative intermediate, so an id swap never meets a
// primary key holding the other value.
$columns = array(
    'ezcontent_language'          => array( 'id' ),
    'ezcontentobject'             => array( 'initial_language_id', 'language_mask' ),
    'ezcontentobject_version'     => array( 'initial_language_id', 'language_mask' ),
    'ezcontentobject_attribute'   => array( 'language_id' ),
    'ezcontentobject_name'        => array( 'language_id' ),
    'ezcontentclass'              => array( 'initial_language_id', 'language_mask' ),
    'ezcontentclass_name'         => array( 'language_id' ),
    'ezcobj_state'                => array( 'default_language_id', 'language_mask' ),
    'ezcobj_state_group'          => array( 'default_language_id', 'language_mask' ),
    'ezcobj_state_group_language' => array( 'language_id', 'real_language_id' ),
    'ezcobj_state_language'       => array( 'language_id' ),
    'ezurlalias_ml'               => array( 'lang_mask' ),
);
// Locale strings of the kernel records, for the rename of the primary language.
$localeColumns = array(
    'ezcontentobject_attribute' => array( 'language_code' ),
    'ezcontentobject_name'      => array( 'content_translation', 'real_translation' ),
    'ezcontentclass_name'       => array( 'language_locale' ),
    'ezsection'                 => array( 'locale' ),
);
// Serialized name lists keyed by locale ("always-available" names one).
$serializedColumns = array(
    'ezcontentclass'           => array( 'serialized_name_list', 'serialized_description_list' ),
    'ezcontentclass_attribute' => array( 'serialized_name_list', 'serialized_description_list' ),
);

$changes = array();
foreach ( $columns as $table => $list )
{
    foreach ( $list as $column )
    {
        foreach ( $db->arrayQuery( "SELECT DISTINCT {$column} AS v FROM {$table}" ) as $row )
        {
            $old = (int)$row['v'];
            $new = expMcpDatasetTool::importLanguageMask( $old, $plan['map'] );
            if ( $old > 0 && $new !== $old )
            {
                $changes[] = array( $table, $column, $old, $new );
            }
        }
    }
}
$cli->output( sprintf( '%d id/mask values in %d columns change.', count( $changes ), count( array_unique( array_map(
    static function ( $c ) { return $c[0] . '.' . $c[1]; }, $changes ) ) ) ) );

if ( !$apply )
{
    $cli->output( 'Dry run: run again with --apply to write this.' );
    $script->shutdown( 0 );
}

// ----- apply --------------------------------------------------------------------

try
{
    expMcpDatasetImportGuard::withDbExceptions( $db, function () use ( $db, $changes, $plan, $packageNames, $localeColumns, $serializedColumns )
    {
        expMcpDatasetImportGuard::transaction( $db, function () use ( $db, $changes, $plan, $packageNames, $localeColumns, $serializedColumns )
        {
            foreach ( $changes as list( $table, $column, $old, $new ) )
            {
                $db->query( "UPDATE {$table} SET {$column} = " . ( -$new ) . " WHERE {$column} = {$old}" );
            }
            foreach ( $changes as list( $table, $column ) )
            {
                $db->query( "UPDATE {$table} SET {$column} = -{$column} WHERE {$column} < 0" );
            }

            if ( $plan['rename'] !== null )
            {
                $from = $db->escapeString( $plan['rename']['from'] );
                $to   = $db->escapeString( $plan['rename']['to'] );
                $name = $db->escapeString( $packageNames[$plan['rename']['to']] ?? $plan['rename']['to'] );
                $db->query( "UPDATE ezcontent_language SET locale = '{$to}', name = '{$name}' WHERE locale = '{$from}'" );
                foreach ( $localeColumns as $table => $list )
                {
                    foreach ( $list as $column )
                    {
                        $db->query( "UPDATE {$table} SET {$column} = '{$to}' WHERE {$column} = '{$from}'" );
                    }
                }
                foreach ( $serializedColumns as $table => $list )
                {
                    foreach ( $list as $column )
                    {
                        $rows = $db->arrayQuery( "SELECT id, version, {$column} AS v FROM {$table}" );
                        foreach ( $rows as $row )
                        {
                            $value = @unserialize( (string)$row['v'], array( 'allowed_classes' => false ) );
                            if ( !is_array( $value ) || ( !array_key_exists( $plan['rename']['from'], $value )
                                                          && ( $value['always-available'] ?? null ) !== $plan['rename']['from'] ) )
                            {
                                continue;
                            }
                            $renamed = array();
                            foreach ( $value as $key => $text )
                            {
                                $renamed[$key === $plan['rename']['from'] ? $plan['rename']['to'] : $key] = $text;
                            }
                            if ( ( $renamed['always-available'] ?? null ) === $plan['rename']['from'] )
                            {
                                $renamed['always-available'] = $plan['rename']['to'];
                            }
                            $db->query( "UPDATE {$table} SET {$column} = '" . $db->escapeString( serialize( $renamed ) ) . "'"
                                        . ' WHERE id = ' . (int)$row['id'] . ' AND version = ' . (int)$row['version'] );
                        }
                    }
                }
            }

            foreach ( $plan['insert'] as $id => $locale )
            {
                $db->query( 'INSERT INTO ezcontent_language (id, locale, name, disabled) VALUES (' . (int)$id . ", '"
                            . $db->escapeString( $locale ) . "', '" . $db->escapeString( $packageNames[$locale] ?? $locale ) . "', 0)" );
            }
        } );
    } );
}
catch ( Throwable $e )
{
    $cli->error( 'Refused: writing the languages failed and was rolled back: ' . $e->getMessage() );
    $script->shutdown( 1 );
}

eZContentLanguage::expireCache();

$written = array();
foreach ( $db->arrayQuery( 'SELECT id, locale FROM ezcontent_language' ) as $row )
{
    $written[(int)$row['id']] = (string)$row['locale'];
}
ksort( $written );
$cli->output( 'Written. Target languages now: ' . $describe( $written ) );
if ( $written !== $plan['result'] )
{
    $cli->error( 'The languages read back differ from the plan.' );
    $script->shutdown( 1 );
}

$ordered = array();
if ( $packagePrimary !== '' )
{
    $ordered[] = $packagePrimary;
}
foreach ( $package as $locale )
{
    if ( !in_array( $locale, $ordered, true ) )
    {
        $ordered[] = $locale;
    }
}
$cli->output( 'Next:' );
$cli->output( '  1. Clear the caches: rm -f var/cache/ini/*.php && php bin/php/ezcache.php --clear-all -s ' . $siteAccess );
$cli->output( '  2. Set the languages of the siteaccess (settings/siteaccess/' . $siteAccess . '/site.ini.append.php):' );
$cli->output( '       [RegionalSettings]' );
$cli->output( '       Locale=' . $ordered[0] );
$cli->output( '       ContentObjectLocale=' . $ordered[0] );
foreach ( $ordered as $locale )
{
    $cli->output( '       SiteLanguageList[]=' . $locale );
}
$cli->output( '  3. Import: php extension/expmcp/bin/php/dataset_import.php -s ' . $siteAccess . ' --file=' . (string)$options['file'] );

$script->shutdown( 0 );
