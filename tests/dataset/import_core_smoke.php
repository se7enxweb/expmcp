<?php
/**
 * Integration smoke test of the dataset import core (object factory,
 * publisher, id allocator, preflight) against a THROWAWAY MySQL/MariaDB
 * database.
 *
 * It boots the kernel for a siteaccess, then switches eZDB to the target
 * database given with --target-db and refuses any name that does not start
 * with "expmcp_ds_". The var directory is moved to a scratch directory for
 * the run (in memory only, through eZINI::setVariable()), so the language,
 * class and alias caches of the throwaway database never land in the
 * siteaccess's own cache.
 *
 * Prepare the database (it must be empty apart from the kernel data):
 *
 *   mysql -e "CREATE DATABASE expmcp_ds_smoke CHARACTER SET utf8mb4"
 *   mysql expmcp_ds_smoke < kernel/sql/mysql/kernel_schema.sql
 *   mysql expmcp_ds_smoke < kernel/sql/common/cleandata.sql
 *
 * Run from the installation root (long options only with "="):
 *
 *   php extension/expmcp/tests/dataset/import_core_smoke.php -s <siteaccess> \
 *       --target-db=expmcp_ds_smoke --scratch=/path/to/empty/dir \
 *       [--db-user=<login>] [--db-password=<password>] [--db-socket=/tmp/mysql.sock] [--db-server=localhost]
 *
 * Without --db-user the siteaccess's own database account is used. Drop
 * the database afterwards; the script never does that itself.
 *
 * Exit code 0 when every check passed, 1 otherwise, 2 on a refused setup.
 */

require_once 'autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array( 'description' => 'expmcp dataset import core smoke test',
                                     'use-session' => false,
                                     'use-modules' => true,
                                     'use-extensions' => true ) );
$script->startup();
$options = $script->getOptions( '[target-db:][scratch:][db-user:][db-password:][db-socket:][db-server:]', '',
                                array( 'target-db' => 'Throwaway database, name must start with expmcp_ds_',
                                       'scratch'   => 'Empty directory used as the var directory of this run' ) );
$script->initialize();

$base = dirname( __DIR__, 2 ) . '/classes/dataset/';
foreach ( array( 'expmcpdatasetidallocator.php', 'expmcpdatasetimportcontext.php', 'expmcpdatasetpreflight.php',
                 'expmcpdatasetpublisher.php', 'expmcpdatasetobjectfactory.php' ) as $file )
{
    require_once $base . $file;
}

$targetDb = (string)$options['target-db'];
$scratch  = (string)$options['scratch'];
if ( !preg_match( '/^expmcp_ds_[A-Za-z0-9_]+$/', $targetDb ) )
{
    $cli->error( 'Refusing: --target-db must name a throwaway database starting with expmcp_ds_.' );
    $script->shutdown( 2 );
}
if ( $scratch === '' || !is_dir( $scratch ) || array_diff( scandir( $scratch ), array( '.', '..' ) ) )
{
    $cli->error( 'Refusing: --scratch must be an existing, empty directory.' );
    $script->shutdown( 2 );
}

// --- isolate caches and storage: var directory of this run ------------------
eZINI::instance()->setVariable( 'FileSettings', 'VarDir', rtrim( $scratch, '/' ) );
foreach ( array( 'eZContentLanguageList', 'eZContentLanguageMask', 'eZContentLanguagePrioritizedLanguages',
                 'eZContentClassObjectCache', 'eZContentObjectContentObjectCache', 'eZContentObjectDataMapCache',
                 'eZContentObjectVersionCache', 'eZContentClassAttributeCache' ) as $global )
{
    unset( $GLOBALS[$global] );
}

// --- switch eZDB to the throwaway database ----------------------------------
$params = array( 'database' => $targetDb );
foreach ( array( 'db-user' => 'user', 'db-password' => 'password', 'db-socket' => 'socket', 'db-server' => 'server' ) as $opt => $key )
{
    if ( $options[$opt] !== null && $options[$opt] !== false )
    {
        $params[$key] = (string)$options[$opt];
    }
}
if ( isset( $params['user'] ) && !isset( $params['password'] ) )
{
    $params['password'] = '';
}
$db = eZDB::instance( false, $params, true );
eZDB::setInstance( $db );
if ( !$db->isConnected() )
{
    $cli->error( 'Could not connect to the target database.' );
    $script->shutdown( 2 );
}

$failures = 0;
$check = function ( $label, $ok, $detail = '' ) use ( $cli, &$failures )
{
    $cli->output( ( $ok ? 'ok   ' : 'FAIL ' ) . $label . ( $detail !== '' ? '  [' . $detail . ']' : '' ) );
    if ( !$ok )
    {
        $failures++;
    }
};
$assertTarget = function () use ( $cli, $script, $targetDb )
{
    $name = eZDB::instance()->DB;
    if ( !preg_match( '/^expmcp_ds_/', (string)$name ) || $name !== $targetDb )
    {
        $cli->error( 'Refusing to write: eZDB points at ' . json_encode( $name ) . '.' );
        $script->shutdown( 2 );
    }
};
$row = function ( $sql ) use ( $assertTarget )
{
    $assertTarget();
    $rows = eZDB::instance()->arrayQuery( $sql );
    return $rows ? $rows[0] : null;
};
$autoIncrement = function ( $table ) use ( $row, $targetDb )
{
    $r = $row( "SELECT AUTO_INCREMENT AS ai FROM information_schema.TABLES WHERE TABLE_SCHEMA='"
               . eZDB::instance()->escapeString( $targetDb ) . "' AND TABLE_NAME='" . $table . "'" );
    return (int)$r['ai'];
};

$assertTarget();
$cli->output( 'Target database: ' . $targetDb . ' (' . $db->databaseName() . ')' );

$objectCount = $row( 'SELECT COUNT(*) AS c FROM ezcontentobject' );
if ( (int)$objectCount['c'] !== count( expMcpDatasetPreflight::KERNEL_DEFAULT_OBJECT_IDS ) )
{
    $cli->error( 'Refusing: the target database is not a fresh cleandata installation.' );
    $script->shutdown( 2 );
}

// --- a second language, as dataset_target_prepare would add it --------------
$assertTarget();
$german = eZContentLanguage::fetchByLocale( 'ger-DE' );
if ( !$german )
{
    $german = eZContentLanguage::addLanguage( 'ger-DE', 'German' );
}
$check( 'ger-DE added with bit id 4', (int)$german->attribute( 'id' ) === 4, 'id ' . $german->attribute( 'id' ) );
$languages = array();
foreach ( eZContentLanguage::fetchList( true ) as $language )
{
    $languages[(int)$language->attribute( 'id' )] = $language->attribute( 'locale' );
}
$check( 'language list read from the target', $languages === array( 2 => 'eng-GB', 4 => 'ger-DE' ), json_encode( $languages ) );

$admin = eZUser::fetch( 14 );
eZUser::setCurrentlyLoggedInUser( $admin, 14, eZUser::NO_SESSION_REGENERATE );

// --- preflight before the import --------------------------------------------
$probe     = new expMcpDatasetDbTargetProbe();
$preflight = new expMcpDatasetPreflight( $probe );
$object1   = eZContentObject::fetch( 1 );
$inventory = array(
    'objects'   => array( 1 => $object1->attribute( 'remote_id' ), 500 => 'expmcp-ds-core-folder-500', 501 => 'expmcp-ds-core-folder-501' ),
    'nodes'     => array( 600 => array( 'remote_id' => 'expmcp-ds-core-node-600' ),
                          601 => array( 'remote_id' => 'expmcp-ds-core-node-601' ),
                          602 => array( 'remote_id' => 'expmcp-ds-core-node-602' ) ),
    'languages' => array( 2 => 'eng-GB', 4 => 'ger-DE' ),
    'sections'  => array( 1 => 'standard' ),
    'datatypes' => array( 'ezstring' => 'kernel', 'ezxmltext' => 'kernel' ),
);
$result = $preflight->check( $inventory, array( 'mode' => 'preserve' ) );
$check( 'preflight passes on the fresh target', $result['ok'], json_encode( $result['errors'] ) );
$check( 'preflight matches kernel object 1 by remote_id',
        isset( $result['matched']['objects'] ) && $result['matched']['objects'] === array( 1 ) );

// --- import: two objects with fixed ids, three pre-created nodes -------------
$allocator = new expMcpDatasetIdAllocator( 'preserve', $db );
$context   = new expMcpDatasetImportContext( 'preserve', $allocator, array( 'OwnerId' => 14 ) );
$factory   = new expMcpDatasetObjectFactory( $context );
$publisher = new expMcpDatasetPublisher( $context );

$aiBefore = array( 'ezcontentobject' => $autoIncrement( 'ezcontentobject' ),
                   'ezcontentobject_tree' => $autoIncrement( 'ezcontentobject_tree' ) );

$assertTarget();
$created = $factory->create( array(
    'id'               => 500,
    'remote_id'        => 'expmcp-ds-core-folder-500',
    'class_identifier' => 'folder',
    'section_id'       => 1,
    'initial_language' => 'eng-GB',
    'always_available' => true,
    'published'        => 1600000000,
    'states'           => array( 1 ),
    'attributes'       => array(
        'eng-GB' => array( 'name' => array( 'string' => 'Imported folder' ), 'short_name' => array( 'string' => 'Imp' ) ),
        'ger-DE' => array( 'name' => array( 'string' => 'Importierter Ordner' ) ),
    ),
    'nodes' => array(
        array( 'node_id' => 600, 'parent_node_id' => 2, 'remote_id' => 'expmcp-ds-core-node-600', 'is_main' => true,
               'priority' => 7, 'sort_field' => 9, 'sort_order' => 0 ),
        array( 'node_id' => 601, 'parent_node_id' => 43, 'remote_id' => 'expmcp-ds-core-node-601', 'is_main' => false,
               'priority' => 3, 'sort_field' => 2, 'sort_order' => 1 ),
    ),
) );
$check( 'object 500 created as 500', $created['object_id'] === 500 );
$check( 'nodes 600 and 601 pre-created', $created['node_ids'] === array( 600, 601 ) );
$check( 'no rejected values for object 500', $created['rejected'] === 0, json_encode( $context->rejected() ) );

$pre = $row( 'SELECT contentobject_is_published, path_string FROM ezcontentobject_tree WHERE node_id=600' );
$check( 'node 600 unpublished before publish', (int)$pre['contentobject_is_published'] === 0 && $pre['path_string'] === '/1/2/600/' );

$assertTarget();
$published = $publisher->publish( 500, 1, array( 'published' => 1600000000, 'modified' => 1600000500 ) );
$check( 'publish 500 returns main node 600', $published['main_node_id'] === 600 );
$check( 'publish performed exactly the documented steps',
        $published['steps'] === expMcpDatasetPublisher::performedSteps(), implode( ',', $published['steps'] ) );

$assertTarget();
$factory->create( array(
    'id'               => 501,
    'remote_id'        => 'expmcp-ds-core-folder-501',
    'class_identifier' => 'folder',
    'section_id'       => 1,
    'initial_language' => 'eng-GB',
    'always_available' => false,
    'attributes'       => array( 'eng-GB' => array( 'name' => array( 'string' => 'Child folder' ) ) ),
    'nodes'            => array( array( 'node_id' => 602, 'parent_node_id' => 600, 'remote_id' => 'expmcp-ds-core-node-602',
                                        'is_main' => true ) ),
) );
$publisher->publish( 501, 1, array( 'published' => 1600001000, 'modified' => 1600001000 ) );

// --- verify ids, paths, masks, names -----------------------------------------
$o500 = $row( 'SELECT id, remote_id, current_version, status, language_mask, initial_language_id, name, published, modified, owner_id, section_id FROM ezcontentobject WHERE id=500' );
$o501 = $row( 'SELECT id, language_mask, name, status FROM ezcontentobject WHERE id=501' );
$n600 = $row( 'SELECT * FROM ezcontentobject_tree WHERE node_id=600' );
$n601 = $row( 'SELECT * FROM ezcontentobject_tree WHERE node_id=601' );
$n602 = $row( 'SELECT * FROM ezcontentobject_tree WHERE node_id=602' );
$v500 = $row( 'SELECT status, creator_id FROM ezcontentobject_version WHERE contentobject_id=500 AND version=1' );
$name500de = $row( "SELECT name FROM ezcontentobject_name WHERE contentobject_id=500 AND content_version=1 AND content_translation='ger-DE'" );
$state500 = $row( 'SELECT COUNT(*) AS c FROM ezcobj_state_link WHERE contentobject_id=500 AND contentobject_state_id=1' );
$alias600 = $row( "SELECT COUNT(*) AS c FROM ezurlalias_ml WHERE action='eznode:600' AND is_original=1" );

$check( 'object 500 published, version 1', (int)$o500['status'] === 1 && (int)$o500['current_version'] === 1 && (int)$v500['status'] === 1 );
$check( 'object 500 keeps its remote_id', $o500['remote_id'] === 'expmcp-ds-core-folder-500' );
$check( 'object 500 language_mask = eng-GB|ger-DE|always available = 7', (int)$o500['language_mask'] === 7, $o500['language_mask'] );
$check( 'object 500 initial_language_id = 2', (int)$o500['initial_language_id'] === 2 );
$check( 'object 500 name from the class pattern <short_name|name>', $o500['name'] === 'Imp', $o500['name'] );
$check( 'object 500 German name', $name500de && $name500de['name'] === 'Importierter Ordner' );
$check( 'object 500 published/modified restored', (int)$o500['published'] === 1600000000 && (int)$o500['modified'] === 1600000500,
        $o500['published'] . '/' . $o500['modified'] );
$check( 'object 500 owner and creator = placeholder 14', (int)$o500['owner_id'] === 14 && (int)$v500['creator_id'] === 14 );
$check( 'object 500 state link to state 1', (int)$state500['c'] === 1 );
$check( 'node 600 path_string /1/2/600/', $n600['path_string'] === '/1/2/600/', $n600['path_string'] );
$check( 'node 600 main_node_id 600, published, depth 2', (int)$n600['main_node_id'] === 600 && (int)$n600['contentobject_is_published'] === 1 && (int)$n600['depth'] === 2 );
$check( 'node 600 priority/sort kept', (int)$n600['priority'] === 7 && (int)$n600['sort_field'] === 9 && (int)$n600['sort_order'] === 0 );
$check( 'node 600 remote_id kept', $n600['remote_id'] === 'expmcp-ds-core-node-600' );
$check( 'node 601 path_string /1/43/601/', $n601['path_string'] === '/1/43/601/', $n601['path_string'] );
$check( 'node 601 main_node_id 600 (secondary location)', (int)$n601['main_node_id'] === 600 && (int)$n601['contentobject_is_published'] === 1 );
$check( 'node 601 priority kept', (int)$n601['priority'] === 3 );
$check( 'node 600 has a URL alias', (int)$alias600['c'] >= 1 );
$check( 'node 602 path_string /1/2/600/602/', $n602['path_string'] === '/1/2/600/602/', $n602['path_string'] );
$check( 'node 602 main_node_id 602', (int)$n602['main_node_id'] === 602 );
$check( 'object 501 language_mask = 2 (not always available)', (int)$o501['language_mask'] === 2, $o501['language_mask'] );
$check( 'object 501 name', $o501['name'] === 'Child folder' );

// --- refusals ----------------------------------------------------------------
$refused = false;
try
{
    $factory->create( array( 'id' => 500, 'remote_id' => 'expmcp-ds-core-other', 'class_identifier' => 'folder',
                             'initial_language' => 'eng-GB',
                             'nodes' => array( array( 'node_id' => 650, 'parent_node_id' => 2, 'is_main' => true ) ) ) );
}
catch ( RuntimeException $e )
{
    $refused = strpos( $e->getMessage(), 'Object id 500 is taken' ) !== false;
}
$check( 'factory refuses a taken object id', $refused );
$o500after = $row( "SELECT remote_id FROM ezcontentobject WHERE id=500" );
$check( 'object 500 untouched by the refused create', $o500after['remote_id'] === 'expmcp-ds-core-folder-500' );

$collision = $preflight->check( array( 'objects' => array( 500 => 'a-different-remote-id' ),
                                       'nodes'   => array( 602 => array( 'remote_id' => 'expmcp-ds-core-node-602' ) ) ),
                                array( 'mode' => 'preserve' ) );
$codes = array();
foreach ( $collision['errors'] as $error )
{
    $codes[] = $error['code'];
}
$idEntry = null;
foreach ( $collision['errors'] as $error )
{
    if ( $error['code'] === 'id-collision' )
    {
        $idEntry = $error;
    }
}
$check( 'preflight refuses: target not empty + id collision', !$collision['ok'] && in_array( 'id-collision', $codes, true )
        && in_array( 'target-not-empty', $codes, true ), implode( ',', $codes ) );
$check( 'collision lists id 500 with both remote ids',
        $idEntry && $idEntry['ids'][0] === array( 'id' => 500, 'package_key' => 'a-different-remote-id',
                                                  'target_key' => 'expmcp-ds-core-folder-500' ),
        json_encode( $idEntry ) );

// --- sequences ---------------------------------------------------------------
$assertTarget();
$aiPre = array( 'ezcontentobject' => $autoIncrement( 'ezcontentobject' ),
                'ezcontentobject_tree' => $autoIncrement( 'ezcontentobject_tree' ) );
$cli->output( 'AUTO_INCREMENT before correction (engine-advanced): ' . json_encode( $aiPre ) );
$touched   = $allocator->touchedTables();
$corrected = $allocator->correctSequences();
$check( 'touched tables corrected', array_keys( $corrected ) === $touched && in_array( 'ezcontentobject', $touched, true ),
        json_encode( $corrected ) );
$aiAfter = array( 'ezcontentobject' => $autoIncrement( 'ezcontentobject' ),
                  'ezcontentobject_tree' => $autoIncrement( 'ezcontentobject_tree' ) );
$check( 'AUTO_INCREMENT ezcontentobject = 502', $aiAfter['ezcontentobject'] === 502,
        'before ' . $aiBefore['ezcontentobject'] . ', after ' . $aiAfter['ezcontentobject'] );
$check( 'AUTO_INCREMENT ezcontentobject_tree = 603', $aiAfter['ezcontentobject_tree'] === 603,
        'before ' . $aiBefore['ezcontentobject_tree'] . ', after ' . $aiAfter['ezcontentobject_tree'] );

// A kernel-allocated insert after the import: plain instantiate + addChild via publishNode.
$assertTarget();
$db->begin();
$class  = eZContentClass::fetchByIdentifier( 'folder' );
$plain  = $class->instantiate( 14, 1, false, 'eng-GB' );
$dataMap = $plain->dataMap();
$dataMap['name']->fromString( 'Kernel allocated' );
$dataMap['name']->store();
eZNodeAssignment::create( array( 'contentobject_id' => $plain->attribute( 'id' ), 'contentobject_version' => 1,
                                 'parent_node' => 600, 'is_main' => 1 ) )->store();
$db->commit();
$remap   = new expMcpDatasetPublisher();
$plainPublished = $remap->publish( $plain->attribute( 'id' ), 1 );
$plainId   = (int)$plain->attribute( 'id' );
$plainNode = $plainPublished['main_node_id'];
$plainRow  = $row( 'SELECT path_string FROM ezcontentobject_tree WHERE node_id=' . (int)$plainNode );
$check( 'kernel-allocated object id 502, no collision', $plainId === 502, 'id ' . $plainId );
$check( 'kernel-allocated node id 603 under 600', $plainNode === 603 && $plainRow['path_string'] === '/1/2/600/603/',
        $plainNode . ' ' . $plainRow['path_string'] );
$dupes = $row( 'SELECT COUNT(*) AS c FROM (SELECT node_id FROM ezcontentobject_tree GROUP BY node_id HAVING COUNT(*) > 1) d' );
$check( 'no duplicate node ids', (int)$dupes['c'] === 0 );

$cli->output( $failures === 0 ? 'ALL CHECKS PASSED' : $failures . ' CHECK(S) FAILED' );
$script->shutdown( $failures === 0 ? 0 : 1 );
