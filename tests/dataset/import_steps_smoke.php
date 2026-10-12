<?php
/**
 * Integration smoke test of the dataset import steps against
 * two THROWAWAY MySQL/MariaDB databases.
 *
 * It builds a small hand-made package (2 languages, 1 section, 1 state
 * group, 2 classes - one with an ezobjectrelationlist and an ezxmltext
 * attribute -, 6 objects in a tree with a relation, an embed, an external
 * link and a second location, a user group, 1 role with a Subtree
 * limitation assigned to that group, 1 synthetic extra table, a test user),
 * then:
 *
 *   1. imports it in preserve mode into --target-db and checks ids, paths,
 *      relations, embeds, the role limitation, the extra table and the user;
 *   2. imports the same package again: nothing is created a second time;
 *   3. imports it in remap mode into --remap-db and checks the id mapping
 *      and the INI override proposal.
 *
 * Both database names must start with "expmcp_ds_"; every write is guarded.
 * The var directory is moved to a scratch directory per database (in memory
 * only), so the caches of the throwaway databases never mix with the
 * siteaccess's own.
 *
 * Prepare each database (empty apart from the kernel data):
 *
 *   mysql -e "CREATE DATABASE expmcp_ds_steps_a CHARACTER SET utf8mb4"
 *   mysql expmcp_ds_steps_a < kernel/sql/mysql/kernel_schema.sql
 *   mysql expmcp_ds_steps_a < kernel/sql/common/cleandata.sql
 *
 * Run from the installation root (long options only with "="):
 *
 *   php extension/expmcp/tests/dataset/import_steps_smoke.php -s <siteaccess> \
 *       --target-db=expmcp_ds_steps_a --remap-db=expmcp_ds_steps_b --scratch=/path/to/empty/dir \
 *       [--db-user=<login>] [--db-password=<password>] [--db-socket=/tmp/mysql.sock] [--db-server=localhost]
 *
 * The script creates its two extra tables in the throwaway databases; it
 * never drops a database. Exit code 0 when every check passed, 1 otherwise,
 * 2 on a refused setup.
 */

require_once 'autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array( 'description' => 'expmcp dataset import steps smoke test',
                                     'use-session' => false,
                                     'use-modules' => true,
                                     'use-extensions' => true ) );
$script->startup();
$options = $script->getOptions( '[target-db:][remap-db:][scratch:][db-user:][db-password:][db-socket:][db-server:]', '',
                                array( 'target-db' => 'Throwaway database for preserve mode, name must start with expmcp_ds_',
                                       'remap-db'  => 'Throwaway database for remap mode, name must start with expmcp_ds_',
                                       'scratch'   => 'Empty directory for packages, runs and var directories' ) );
$script->initialize();

$base = dirname( __DIR__, 2 ) . '/classes/dataset/';
foreach ( array( 'expmcpdatasetidallocator.php', 'expmcpdatasetimportcontext.php', 'expmcpdatasetpreflight.php',
                 'expmcpdatasetpublisher.php', 'expmcpdatasetobjectfactory.php', 'expmcpdatasetpackagereader.php',
                 'expmcpdatasetpackageshim.php', 'expmcpdatasetrulefile.php', 'expmcpdatasetremap.php',
                 'expmcpdatasetinioverride.php', 'expmcpdatasettableimporter.php', 'expmcpdatasetuseraccounts.php',
                 'steps/expmcpdatasetstep.php', 'steps/expmcpdatasetstepmeta.php', 'steps/expmcpdatasetstepclasses.php',
                 'steps/expmcpdatasetsteptree.php', 'steps/expmcpdatasetsteprelations.php', 'steps/expmcpdatasetsteproles.php',
                 'steps/expmcpdatasetstepusers.php', 'steps/expmcpdatasetsteptables.php', 'steps/expmcpdatasetstepfinish.php',
                 'expmcpdatasetimporter.php' ) as $file )
{
    require_once $base . $file;
}

$targetDb = (string)$options['target-db'];
$remapDb  = (string)$options['remap-db'];
$scratch  = rtrim( (string)$options['scratch'], '/' );
foreach ( array( $targetDb, $remapDb ) as $name )
{
    if ( !preg_match( '/^expmcp_ds_[A-Za-z0-9_]+$/', $name ) )
    {
        $cli->error( 'Refusing: --target-db and --remap-db must name throwaway databases starting with expmcp_ds_.' );
        $script->shutdown( 2 );
    }
}
if ( $targetDb === $remapDb )
{
    $cli->error( 'Refusing: --target-db and --remap-db must differ.' );
    $script->shutdown( 2 );
}
if ( $scratch === '' || !is_dir( $scratch ) || array_diff( scandir( $scratch ), array( '.', '..' ) ) )
{
    $cli->error( 'Refusing: --scratch must be an existing, empty directory.' );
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

$current = null;
$assertTarget = function () use ( $cli, $script, &$current )
{
    $name = eZDB::instance()->DB;
    if ( !preg_match( '/^expmcp_ds_/', (string)$name ) || $name !== $current )
    {
        $cli->error( 'Refusing to write: eZDB points at ' . json_encode( $name ) . '.' );
        $script->shutdown( 2 );
    }
};
$rows = function ( $sql ) use ( $assertTarget )
{
    $assertTarget();
    return eZDB::instance()->arrayQuery( $sql ) ?: array();
};
$row = function ( $sql ) use ( $rows )
{
    $all = $rows( $sql );
    return $all ? $all[0] : null;
};
$exec = function ( $sql ) use ( $assertTarget )
{
    $assertTarget();
    eZDB::instance()->query( $sql );
};

/**
 * Switches eZDB and the var directory to a throwaway database.
 */
$connect = function ( $dbName ) use ( $options, $cli, $script, $scratch, &$current, $assertTarget )
{
    $varDir = $scratch . '/var_' . $dbName;
    if ( !is_dir( $varDir ) )
    {
        mkdir( $varDir, 0770, true );
    }
    eZINI::instance()->setVariable( 'FileSettings', 'VarDir', $varDir );
    foreach ( array( 'eZContentLanguageList', 'eZContentLanguageMask', 'eZContentLanguagePrioritizedLanguages',
                     'eZContentClassObjectCache', 'eZContentObjectContentObjectCache', 'eZContentObjectDataMapCache',
                     'eZContentObjectVersionCache', 'eZContentClassAttributeCache', 'eZContentClassAttributeCacheListFull',
                     'eZContentObjectStateDefaults', 'eZRoleCache' ) as $global )
    {
        unset( $GLOBALS[$global] );
    }
    $params = array( 'database' => $dbName );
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
        $cli->error( 'Could not connect to ' . $dbName . '.' );
        $script->shutdown( 2 );
    }
    $current = $dbName;
    $assertTarget();
    eZContentLanguage::expireCache();
    eZContentClass::expireCache();
    eZContentObject::clearCache();
    eZContentObjectState::cleanDefaultsCache();
    $count = $db->arrayQuery( 'SELECT COUNT(*) AS c FROM ezcontentobject' );
    if ( (int)$count[0]['c'] !== count( expMcpDatasetPreflight::KERNEL_DEFAULT_OBJECT_IDS ) )
    {
        $cli->error( 'Refusing: ' . $dbName . ' is not a fresh cleandata installation.' );
        $script->shutdown( 2 );
    }
    $admin = eZUser::fetch( 14 );
    eZUser::setCurrentlyLoggedInUser( $admin, 14, eZUser::NO_SESSION_REGENERATE );
    return $db;
};

/**
 * Creates the two extra tables of the test in the current throwaway database.
 */
$prepareTables = function () use ( $exec )
{
    $exec( 'CREATE TABLE expmcp_ds_steps_extra (id INT NOT NULL PRIMARY KEY, owner_id INT NULL, label VARCHAR(100) NULL)' );
    $exec( 'CREATE TABLE expmcp_ds_steps_log (id INT NOT NULL PRIMARY KEY, message VARCHAR(100) NULL)' );
    $exec( "INSERT INTO expmcp_ds_steps_log (id, message) VALUES (1, 'a'), (2, 'b'), (3, 'c')" );
};

// ----- the package --------------------------------------------------------

$names = function ( array $names )
{
    $list = $names;
    $locales = array_keys( $names );
    $list['always-available'] = $locales[0];
    return serialize( $list );
};
$classAttribute = function ( $id, $identifier, $datatype, $placement, $name, array $extra = array() ) use ( $names )
{
    return $extra + array(
        'id' => $id, 'identifier' => $identifier, 'data_type_string' => $datatype, 'placement' => $placement,
        'is_required' => 0, 'is_searchable' => 1, 'can_translate' => 1, 'is_information_collector' => 0, 'category' => '',
        'serialized_name_list' => $names( array( 'eng-GB' => $name ) ), 'serialized_description_list' => '',
        'serialized_data_text' => '',
        'data_int1' => 0, 'data_int2' => 0, 'data_int3' => 0, 'data_int4' => 0,
        'data_float1' => 0, 'data_float2' => 0, 'data_float3' => 0, 'data_float4' => 0,
        'data_text1' => '', 'data_text2' => '', 'data_text3' => '', 'data_text4' => '', 'data_text5' => '',
    );
};
$rid = function ( $kind, $id )
{
    return 'expmcp-ds-steps-' . $kind . '-' . $id;
};
$xml = function ( $inner )
{
    return '<ezobject:attribute xmlns:ezobject="http://ez.no/object/">'
         . '<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/"'
         . ' xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/">' . $inner . '</section></ezobject:attribute>';
};

$files = array();
$files['languages.json'] = array(
    array( 'id' => 2, 'locale' => 'eng-GB', 'name' => 'English (United Kingdom)' ),
    array( 'id' => 4, 'locale' => 'ger-DE', 'name' => 'German' ),
);
$files['sections.json'] = array(
    array( 'id' => 6, 'identifier' => 'dataset_media', 'name' => 'Dataset media', 'navigation_part_identifier' => 'ezcontentnavigationpart' ),
);
$files['states.json'] = array(
    array( 'id' => 3, 'identifier' => 'dataset_review', 'default_language' => 'eng-GB',
           'translations' => array( 'eng-GB' => array( 'name' => 'Review', 'description' => '' ) ),
           'states' => array(
               array( 'id' => 3, 'identifier' => 'draft', 'priority' => 0,
                      'translations' => array( 'eng-GB' => array( 'name' => 'Draft', 'description' => '' ) ) ),
               array( 'id' => 4, 'identifier' => 'approved', 'priority' => 1,
                      'translations' => array( 'eng-GB' => array( 'name' => 'Approved', 'description' => '' ) ) ),
           ) ),
);
$files['classes/100.json'] = array(
    'id' => 100, 'remote_id' => $rid( 'class', 100 ), 'identifier' => 'ds_article', 'contentobject_name' => '<title>',
    'url_alias_name' => '', 'is_container' => 0, 'always_available' => 0, 'sort_field' => 1, 'sort_order' => 1,
    'serialized_name_list' => $names( array( 'eng-GB' => 'Dataset article' ) ), 'serialized_description_list' => '',
    'groups' => array( array( 'id' => 1, 'name' => 'Content' ) ),
    'attributes' => array(
        $classAttribute( 1000, 'title', 'ezstring', 1, 'Title', array( 'is_required' => 1 ) ),
        $classAttribute( 1001, 'body', 'ezxmltext', 2, 'Body', array( 'data_int1' => 10 ) ),
        $classAttribute( 1002, 'related', 'ezobjectrelationlist', 3, 'Related' ),
    ),
);
$files['classes/101.json'] = array(
    'id' => 101, 'remote_id' => $rid( 'class', 101 ), 'identifier' => 'ds_folder', 'contentobject_name' => '<name>',
    'url_alias_name' => '', 'is_container' => 1, 'always_available' => 1, 'sort_field' => 1, 'sort_order' => 1,
    'serialized_name_list' => $names( array( 'eng-GB' => 'Dataset folder' ) ), 'serialized_description_list' => '',
    'groups' => array( array( 'id' => 1, 'name' => 'Content' ) ),
    'attributes' => array( $classAttribute( 1010, 'name', 'ezstring', 1, 'Name', array( 'is_required' => 1 ) ) ),
);

$object = function ( $id, $class, $parentless, array $attributes, array $extra = array() ) use ( $rid )
{
    return $extra + array(
        'id' => $id, 'remote_id' => $rid( 'obj', $id ), 'class_identifier' => $class, 'section_id' => 1,
        'initial_language' => 'eng-GB', 'always_available' => true, 'published' => 1600000000 + $id,
        'modified' => 1600000500 + $id, 'states' => array(), 'attributes' => $attributes,
    );
};
$files['objects/500.json'] = $object( 500, 'ds_folder', true, array(
    'eng-GB' => array( 'name' => array( 'string' => 'Root folder' ) ),
    'ger-DE' => array( 'name' => array( 'string' => 'Wurzelordner' ) ),
) );
$files['objects/501.json'] = $object( 501, 'ds_folder', false, array( 'eng-GB' => array( 'name' => array( 'string' => 'Sub folder' ) ) ) );
$files['objects/502.json'] = $object( 502, 'ds_article', false, array( 'eng-GB' => array(
    'title'   => array( 'string' => 'Article A' ),
    'body'    => array( 'serialized' => $xml( '<paragraph>See <link href="https://example.invalid/steps">this</link>'
                                              . ' and <embed view="embed" size="medium" object_remote_id="' . $rid( 'obj', 503 ) . '"/></paragraph>' ) ),
    'related' => array( 'serialized' => '<ezobject:attribute xmlns:ezobject="http://ez.no/object/"><related-objects><relation-list>'
                                        . '<relation-item priority="1" contentobject-remote-id="' . $rid( 'obj', 504 ) . '"/>'
                                        . '<relation-item priority="2" contentobject-remote-id="expmcp-ds-steps-not-there"/>'
                                        . '</relation-list></related-objects></ezobject:attribute>' ),
) ), array( 'states' => array( 4 ) ) );
$files['objects/503.json'] = $object( 503, 'ds_article', false, array( 'eng-GB' => array(
    'title' => array( 'string' => 'Article B' ),
    'body'  => array( 'serialized' => $xml( '<paragraph>Plain text.</paragraph>' ) ),
) ), array( 'section_id' => 6 ) );
$files['objects/504.json'] = $object( 504, 'ds_folder', false, array( 'eng-GB' => array( 'name' => array( 'string' => 'Folder C' ) ) ) );
$files['objects/505.json'] = $object( 505, 'user_group', false, array( 'eng-GB' => array(
    'name' => array( 'string' => 'Dataset editors' ), 'description' => array( 'string' => 'Test group' ) ) ),
    array( 'section_id' => 2 ) );

$node = function ( $id, $parent, $object, $isMain = true, array $extra = array() ) use ( $rid )
{
    return $extra + array( 'node_id' => $id, 'parent_node_id' => $parent, 'contentobject_id' => $object,
                           'remote_id' => $rid( 'node', $id ), 'is_main' => $isMain,
                           'priority' => 0, 'sort_field' => 1, 'sort_order' => 1, 'is_hidden' => false );
};
// path order
$nodeLines = array(
    $node( 606, 5, 505 ),                                  // /1/5/606/
    $node( 600, 2, 500, true, array( 'priority' => 7 ) ),  // /1/2/600/
    $node( 601, 600, 501 ),                                // /1/2/600/601/
    $node( 602, 601, 502 ),                                // /1/2/600/601/602/
    $node( 605, 601, 504, false, array( 'priority' => 3 ) ), // /1/2/600/601/605/ (second location, before its main node)
    $node( 603, 600, 503 ),                                // /1/2/600/603/
    $node( 604, 600, 504 ),                                // /1/2/600/604/
);
$files['roles.json'] = array(
    array( 'id' => 10, 'name' => 'Dataset editor',
           'policies' => array(
               array( 'id' => 500, 'module' => 'content', 'function' => 'read',
                      'limitations' => array( 'Subtree' => array( '/1/2/600/' ), 'Class' => array( '100', '101' ) ) ),
               array( 'id' => 501, 'module' => 'content', 'function' => 'edit',
                      'limitations' => array( 'Section' => array( '6' ), 'Node' => array( '603' ) ) ),
           ),
           'assignments' => array(
               array( 'contentobject_id' => 505, 'limit_identifier' => '', 'limit_value' => '' ),
               array( 'contentobject_id' => 505, 'limit_identifier' => 'Subtree', 'limit_value' => '/1/2/600/' ),
           ) ),
);
$files['tables/expmcp_ds_steps_extra.json'] = array(
    'mode' => 'synthetic', 'columns' => array( 'id', 'owner_id', 'label' ), 'key' => array( 'id' ),
    'id_column' => array( 'owner_id' => 'object' ),
    'rows' => array( array( 'id' => 1, 'owner_id' => 505, 'label' => 'first' ),
                     array( 'id' => 2, 'owner_id' => 14, 'label' => 'second' ) ),
);
$files['ini_refs.json'] = array(
    'refs' => array(
        array( 'node_id' => 600, 'origin' => 'content.ini/NodeSettings/RootNode@site' ),
        array( 'node_id' => 603, 'origin' => 'override.ini/full_article/Match[node]@site' ),
        array( 'node_id' => 2, 'origin' => 'content.ini/NodeSettings/MediaRootNode@site' ),
    ),
    'unresolved' => array(),
);

$ruleText = <<<'INI'
<?php /* #?ini charset="utf-8"?
[Dataset]
Name=steps
Mode=preserve
[Seeds]
NodeID[]=600
[Table_expmcp_ds_steps_extra]
Mode=synthetic
IdColumn[owner_id]=object
Row[]={"id":1,"owner_id":505,"label":"first"}
[Import]
DisableWorkflows=true
PostImportTruncate[]=expmcp_ds_steps_log
TestUser[]=dsuser;606;Steps-Secret-Pass
*/ ?>
INI;
$rules = expMcpDatasetRuleFile::fromString( $ruleText, 'steps.ini.append.php' );
$rules->assertValid();

$stage = $scratch . '/stage';
mkdir( $stage . '/classes', 0770, true );
mkdir( $stage . '/objects', 0770, true );
mkdir( $stage . '/tables', 0770, true );
foreach ( $files as $path => $data )
{
    file_put_contents( $stage . '/' . $path, json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
}
$jsonl = '';
foreach ( $nodeLines as $line )
{
    $jsonl .= json_encode( $line, JSON_UNESCAPED_SLASHES ) . "\n";
}
file_put_contents( $stage . '/nodes.jsonl', $jsonl );

$manifest = array( 'format' => 1, 'files' => array(), 'datatypes' => array(
    'ezstring' => 'kernel', 'ezxmltext' => 'kernel', 'ezobjectrelationlist' => 'kernel' ) );
$zipPath = $scratch . '/steps-package.zip';
$zip = new ZipArchive();
$zip->open( $zipPath, ZipArchive::CREATE );
foreach ( array_merge( array_keys( $files ), array( 'nodes.jsonl' ) ) as $path )
{
    $manifest['files'][$path] = array( 'sha256' => hash_file( 'sha256', $stage . '/' . $path ), 'bytes' => filesize( $stage . '/' . $path ) );
    $zip->addFile( $stage . '/' . $path, $path );
}
$zip->addFromString( 'manifest.json', json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
$zip->close();
$cli->output( 'Package: ' . count( $manifest['files'] ) . ' files, sha256 ' . hash_file( 'sha256', $zipPath ) );

/**
 * One import call: open the package into a fresh run directory and run all steps.
 */
$runCount = 0;
$import = function ( $mode ) use ( $zipPath, $scratch, $rules, &$runCount )
{
    $runDir = $scratch . '/run' . ( ++$runCount );
    mkdir( $runDir, 0770 );
    $package   = expMcpDatasetPackageReader::open( $zipPath, $runDir . '/package' );
    $db        = eZDB::instance();
    $allocator = new expMcpDatasetIdAllocator( $mode, $db );
    $values    = $rules->values();
    $context   = new expMcpDatasetImportContext( $mode, $allocator, array(
        'OwnerId'          => 14,
        'DisableWorkflows' => $values['import']['disable_workflows'],
        'RunEditHandlers'  => $values['import']['run_edit_handlers'],
        'TestUsers'        => $values['import']['test_user'],
    ) );
    $context->setPackage( new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_IMPORT, $package->directory() ) );
    $importer = new expMcpDatasetImporter( $package, $context, array( 'rules' => $rules, 'db' => $db ) );
    $result   = $importer->run();
    file_put_contents( $runDir . '/state.json', json_encode( $importer->state(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
    file_put_contents( $runDir . '/result.json', json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
    return $result;
};
$stepCount = function ( array $result, $step, $key )
{
    return isset( $result['steps'][$step]['counts'][$key] ) ? (int)$result['steps'][$step]['counts'][$key] : 0;
};
$warningCodes = function ( array $result )
{
    $codes = array();
    foreach ( $result['warnings'] as $warning )
    {
        $codes[] = $warning['code'];
    }
    return $codes;
};

// ===== 1. preserve import =================================================

$connect( $targetDb );
$prepareTables();
$cli->output( '--- preserve import into ' . $targetDb );
$first = $import( 'preserve' );
$codes = $warningCodes( $first );
$cli->output( 'warnings: ' . json_encode( array_count_values( $codes ) ) );
$check( 'import done', $first['done'] && $first['refused'] === null, json_encode( $first['refused'] ) . ' next ' . json_encode( $first['next_step'] ) );
$check( 'preflight passed', $first['preflight']['ok'], json_encode( $first['preflight']['errors'] ) );
$check( 'all 8 steps completed', $first['steps_completed'] === array( 1, 2, 3, 4, 5, 6, 7, 8 ), json_encode( $first['steps_completed'] ) );
$check( 'no step failed', !in_array( 'step-failed', $codes, true ), json_encode( $first['warnings'] ) );

$check( 'step 1: ger-DE created with id 4',
        ( $r = $row( "SELECT id FROM ezcontent_language WHERE locale='ger-DE'" ) ) && (int)$r['id'] === 4 );
$check( 'step 1: section 6 dataset_media', ( $r = $row( 'SELECT identifier FROM ezsection WHERE id=6' ) ) && $r['identifier'] === 'dataset_media' );
$check( 'step 1: state group 3 with states 3 (priority 0) and 4 (priority 1)',
        count( $rows( "SELECT id FROM ezcobj_state WHERE group_id=3 AND ((id=3 AND priority=0) OR (id=4 AND priority=1))" ) ) === 2 );
$kernelLinked = $row( 'SELECT COUNT(*) AS c FROM ezcobj_state_link WHERE contentobject_state_id=3 AND contentobject_id IN (1,4,10,14)' );
$check( 'step 1: kernel objects linked to the default state of the new group', (int)$kernelLinked['c'] === 4 );

$check( 'step 2: classes 100 and 101 with their identifiers',
        count( $rows( "SELECT id FROM ezcontentclass WHERE version=0 AND ((id=100 AND identifier='ds_article') OR (id=101 AND identifier='ds_folder'))" ) ) === 2 );
$attrs = $rows( 'SELECT id, identifier, data_type_string FROM ezcontentclass_attribute WHERE contentclass_id=100 AND version=0 ORDER BY id' );
$check( 'step 2: class attribute ids 1000-1002 preserved',
        array_map( function ( $a ) { return (int)$a['id']; }, $attrs ) === array( 1000, 1001, 1002 ), json_encode( $attrs ) );
$check( 'step 2: class 100 in group 1', (bool)$row( 'SELECT * FROM ezcontentclass_classgroup WHERE contentclass_id=100 AND group_id=1' ) );

$tree = array();
foreach ( $rows( 'SELECT node_id, contentobject_id, path_string, main_node_id, priority, contentobject_is_published FROM ezcontentobject_tree WHERE node_id BETWEEN 600 AND 606 ORDER BY node_id' ) as $r )
{
    $tree[(int)$r['node_id']] = $r;
}
$expected = array( 600 => '/1/2/600/', 601 => '/1/2/600/601/', 602 => '/1/2/600/601/602/', 603 => '/1/2/600/603/',
                   604 => '/1/2/600/604/', 605 => '/1/2/600/601/605/', 606 => '/1/5/606/' );
$paths = array();
foreach ( $tree as $id => $r )
{
    $paths[$id] = $r['path_string'];
}
$check( 'step 3: node ids and path strings preserved', $paths === $expected, json_encode( $paths ) );
$check( 'step 3: node 605 is a second location of 504 (main 604)',
        isset( $tree[605] ) && (int)$tree[605]['contentobject_id'] === 504 && (int)$tree[605]['main_node_id'] === 604
        && (int)$tree[605]['priority'] === 3 );
$check( 'step 3: node 600 priority 7', isset( $tree[600] ) && (int)$tree[600]['priority'] === 7 );
$objects = $rows( 'SELECT id, status, current_version, name, published, modified, section_id FROM ezcontentobject WHERE id BETWEEN 500 AND 505 ORDER BY id' );
$check( 'step 3: objects 500-505 published as version 1',
        count( $objects ) === 6 && count( array_filter( $objects, function ( $o ) { return (int)$o['status'] === 1 && (int)$o['current_version'] === 1; } ) ) === 6,
        json_encode( $objects ) );
$o502 = $row( 'SELECT name, published, modified FROM ezcontentobject WHERE id=502' );
$check( 'step 3: names and timestamps', $o502 && $o502['name'] === 'Article A' && (int)$o502['published'] === 1600000502
        && (int)$o502['modified'] === 1600001002, json_encode( $o502 ) );
$check( 'step 3: object 503 in section 6', ( $r = $row( 'SELECT section_id FROM ezcontentobject WHERE id=503' ) ) && (int)$r['section_id'] === 6 );
$check( 'step 3: German name of 500',
        (bool)$row( "SELECT name FROM ezcontentobject_name WHERE contentobject_id=500 AND content_translation='ger-DE' AND name='Wurzelordner'" ) );
$check( 'step 3: object 502 has state 4 (approved)',
        (bool)$row( 'SELECT * FROM ezcobj_state_link WHERE contentobject_id=502 AND contentobject_state_id=4' ) );
$check( 'step 3: object 501 has the default state 3',
        (bool)$row( 'SELECT * FROM ezcobj_state_link WHERE contentobject_id=501 AND contentobject_state_id=3' ) );
$check( 'step 3: URL alias of node 602', (bool)$row( "SELECT * FROM ezurlalias_ml WHERE action='eznode:602' AND is_original=1" ) );
$check( 'step 3: external link registered (ezurl + object link)',
        (bool)$row( "SELECT l.* FROM ezurl u, ezurl_object_link l WHERE u.url='https://example.invalid/steps' AND l.url_id=u.id" ) );

$links = $rows( 'SELECT to_contentobject_id, relation_type FROM ezcontentobject_link WHERE from_contentobject_id=502 ORDER BY to_contentobject_id' );
$linkMap = array();
foreach ( $links as $l )
{
    $linkMap[(int)$l['to_contentobject_id']] = (int)$l['relation_type'];
}
$check( 'step 4: relation 502 -> 504 (attribute relation, type 8)', isset( $linkMap[504] ) && ( $linkMap[504] & 8 ) === 8, json_encode( $links ) );
$check( 'step 4: embed 502 -> 503 (embed relation, type 2)', isset( $linkMap[503] ) && ( $linkMap[503] & 2 ) === 2, json_encode( $links ) );
$body = $row( "SELECT a.data_text FROM ezcontentobject_attribute a WHERE a.contentobject_id=502 AND a.contentclassattribute_id=1001" );
$check( 'step 4: embed resolved to object_id 503 in the XML', $body && strpos( $body['data_text'], 'object_id="503"' ) !== false
        && strpos( $body['data_text'], 'object_remote_id' ) === false );
$related = $row( "SELECT a.data_text FROM ezcontentobject_attribute a WHERE a.contentobject_id=502 AND a.contentclassattribute_id=1002" );
$check( 'step 4: relation list holds 504 only', $related && strpos( $related['data_text'], 'contentobject-id="504"' ) !== false
        && substr_count( $related['data_text'], '<relation-item' ) === 1 );
$check( 'step 4: the missing relation target was reported', in_array( 'relation-target-missing', $codes, true ) );

$policy = $rows( "SELECT l.identifier, v.value FROM ezpolicy p, ezpolicy_limitation l, ezpolicy_limitation_value v
                  WHERE p.id=500 AND p.role_id=10 AND l.policy_id=p.id AND v.limitation_id=l.id ORDER BY l.identifier, v.value" );
$check( 'step 5: role 10, policy 500 with Class 100/101 and Subtree /1/2/600/',
        array_map( function ( $p ) { return $p['identifier'] . '=' . $p['value']; }, $policy ) === array( 'Class=100', 'Class=101', 'Subtree=/1/2/600/' ),
        json_encode( $policy ) );
$check( 'step 5: Subtree limitation names an existing path', (bool)$row( "SELECT * FROM ezcontentobject_tree WHERE path_string='/1/2/600/'" ) );
$assign = $rows( 'SELECT limit_identifier, limit_value FROM ezuser_role WHERE role_id=10 AND contentobject_id=505 ORDER BY limit_identifier' );
$check( 'step 5: role 10 assigned to group 505 (plain and Subtree /1/2/600/)',
        count( $assign ) === 2 && $assign[1]['limit_identifier'] === 'Subtree' && $assign[1]['limit_value'] === '/1/2/600/', json_encode( $assign ) );
$check( 'step 5: no limitation target missing', !in_array( 'limitation-target-missing', $codes, true ) );

$user = $row( "SELECT u.contentobject_id, t.parent_node_id FROM ezuser u, ezcontentobject_tree t WHERE u.login='dsuser' AND t.contentobject_id=u.contentobject_id" );
$check( 'step 6: test user dsuser below node 606', $user && (int)$user['parent_node_id'] === 606, json_encode( $user ) );
$check( 'step 6: counts users_created=1', $stepCount( $first, 6, 'users_created' ) === 1, json_encode( $first['steps'][6]['counts'] ?? null ) );

$extra = $rows( 'SELECT id, owner_id, label FROM expmcp_ds_steps_extra ORDER BY id' );
$check( 'step 7: extra table rows written', count( $extra ) === 2 && (int)$extra[0]['owner_id'] === 505 && $extra[1]['label'] === 'second',
        json_encode( $extra ) );

$log = $row( 'SELECT COUNT(*) AS c FROM expmcp_ds_steps_log' );
$check( 'step 8: PostImportTruncate[] emptied expmcp_ds_steps_log', (int)$log['c'] === 0 );
$pending = $row( "SELECT COUNT(*) AS c FROM ezpending_actions WHERE action='index_object' AND param IN ('500','501','502','503','504','505')" );
$check( 'step 8: imported objects queued for indexing', (int)$pending['c'] === 6 );
$ai = $row( "SELECT AUTO_INCREMENT AS ai FROM information_schema.TABLES WHERE TABLE_SCHEMA='" . $targetDb . "' AND TABLE_NAME='ezcontentclass_attribute'" );
$maxAttr = $row( 'SELECT MAX(id) AS m FROM ezcontentclass_attribute' );
$check( 'step 8: AUTO_INCREMENT past the preserved ids', (int)$ai['ai'] === (int)$maxAttr['m'] + 1, $ai['ai'] . ' / ' . $maxAttr['m'] );
$check( 'no rejected values besides none expected', $first['rejected'] === array(), json_encode( $first['rejected'] ) );

// ===== 2. the same package again ==========================================

$cli->output( '--- second import of the same package (idempotency)' );
$counts = function () use ( $row )
{
    $out = array();
    foreach ( array( 'ezcontentobject', 'ezcontentobject_tree', 'ezcontentclass', 'ezcontentclass_attribute', 'ezsection',
                     'ezcobj_state', 'ezrole', 'ezpolicy', 'ezuser_role', 'ezcontentobject_link', 'expmcp_ds_steps_extra',
                     'ezcontent_language', 'ezuser', 'ezpending_actions' ) as $table )
    {
        $r = $row( 'SELECT COUNT(*) AS c FROM ' . $table );
        $out[$table] = (int)$r['c'];
    }
    return $out;
};
$before = $counts();
$second = $import( 'preserve' );
$after  = $counts();
$check( 'second import done', $second['done'] && $second['refused'] === null, json_encode( $second['preflight']['errors'] ?? null ) );
$created = 0;
foreach ( $second['steps'] as $step )
{
    foreach ( $step['counts'] as $key => $value )
    {
        if ( preg_match( '/_created$/', $key ) )
        {
            $created += $value;
        }
    }
}
$check( 'second import created nothing (all *_created counts 0)', $created === 0, json_encode( array_map( function ( $s ) { return $s['counts']; }, $second['steps'] ) ) );
$check( 'second import: row counts unchanged', $before === $after, json_encode( array_diff_assoc( $after, $before ) ) );
$check( 'second import: objects updated', $stepCount( $second, 3, 'objects_updated' ) === 6 );
$check( 'second import: users_existing=1', $stepCount( $second, 6, 'users_existing' ) === 1 );
$check( 'second import: extra rows updated, none inserted', $stepCount( $second, 7, 'table_rows_updated' ) === 2
        && $stepCount( $second, 7, 'table_rows_inserted' ) === 0 );
$body2 = $row( "SELECT a.data_text FROM ezcontentobject_attribute a WHERE a.contentobject_id=502 AND a.contentclassattribute_id=1001" );
$check( 'second import: embed resolved again', $body2 && strpos( $body2['data_text'], 'object_id="503"' ) !== false );
$policies = $row( 'SELECT COUNT(*) AS c FROM ezpolicy WHERE role_id=10' );
$check( 'second import: role 10 still has 2 policies', (int)$policies['c'] === 2 );

// ===== 3. remap import =====================================================

$connect( $remapDb );
$prepareTables();
$cli->output( '--- remap import into ' . $remapDb );
$remap = $import( 'remap' );
$check( 'remap import done', $remap['done'] && $remap['refused'] === null, json_encode( $remap['preflight']['errors'] ?? null ) );
$map = $remap['mapping'];
$cli->output( 'mapping: ' . json_encode( array_intersect_key( $map, array_flip( array( 'object', 'node', 'class', 'section', 'state', 'role', 'policy' ) ) ) ) );
$check( 'remap: objects got kernel ids (500 -> 57 ...)', isset( $map['object'][500] ) && $map['object'][500] !== 500 && $map['object'][500] < 100,
        json_encode( $map['object'] ?? null ) );
$check( 'remap: nodes mapped', isset( $map['node'][600], $map['node'][603], $map['node'][606] ) && $map['node'][600] !== 600 );
$check( 'remap: classes mapped', isset( $map['class'][100] ) && $map['class'][100] !== 100 );
$newRoot = $map['node'][600] ?? 0;
$newPath = $row( 'SELECT path_string FROM ezcontentobject_tree WHERE node_id=' . (int)$newRoot );
$check( 'remap: root node under node 2', $newPath && $newPath['path_string'] === '/1/2/' . $newRoot . '/', json_encode( $newPath ) );
$newRole = $map['role'][10] ?? 0;
$sub = $row( "SELECT v.value FROM ezpolicy p, ezpolicy_limitation l, ezpolicy_limitation_value v
              WHERE p.role_id=" . (int)$newRole . " AND l.policy_id=p.id AND l.identifier='Subtree' AND v.limitation_id=l.id" );
$check( 'remap: Subtree limitation follows the new node id', $sub && $sub['value'] === '/1/2/' . $newRoot . '/', json_encode( $sub ) );
$newGroup = $map['object'][505] ?? 0;
$extraRemap = $row( 'SELECT owner_id FROM expmcp_ds_steps_extra WHERE id=1' );
$check( 'remap: extra table id column remapped (505 -> new id)', $extraRemap && (int)$extraRemap['owner_id'] === (int)$newGroup, json_encode( $extraRemap ) );
$o502 = $map['object'][502] ?? 0;
$link = $row( 'SELECT COUNT(*) AS c FROM ezcontentobject_link WHERE from_contentobject_id=' . (int)$o502 . ' AND to_contentobject_id=' . (int)( $map['object'][504] ?? 0 ) );
$check( 'remap: relation resolved by remote id', (int)$link['c'] >= 1 );
$proposal = $remap['ini_override_proposal'];
$cli->output( "INI override proposal:\n" . $proposal );
$check( 'remap: INI proposal sets RootNode to the new id', strpos( $proposal, 'RootNode=' . $newRoot ) !== false );
$check( 'remap: INI proposal sets Match[node] of full_article', strpos( $proposal, 'Match[node]=' . ( $map['node'][603] ?? -1 ) ) !== false );
$check( 'remap: node 2 (not in the package) is named as unmapped, never guessed',
        strpos( $proposal, 'MediaRootNode=' ) === false && strpos( $proposal, '# MediaRootNode: node 2 is not part of the import' ) !== false
        && $remap['ini_override']['unmapped'] === array( array( 'origin' => 'content.ini/NodeSettings/MediaRootNode@site', 'node_id' => 2 ) ) );
$user = $row( "SELECT t.parent_node_id FROM ezuser u, ezcontentobject_tree t WHERE u.login='dsuser' AND t.contentobject_id=u.contentobject_id" );
$check( 'remap: test user below the remapped group node', $user && (int)$user['parent_node_id'] === (int)( $map['node'][606] ?? 0 ) );

$cli->output( $failures === 0 ? 'ALL CHECKS PASSED' : $failures . ' CHECK(S) FAILED' );
$script->shutdown( $failures === 0 ? 0 : 1 );
