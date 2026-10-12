<?php
/**
 * Integration smoke test of the dataset export against a source
 * installation. READ-ONLY on the source: it writes only into --scratch.
 *
 * What it checks:
 *
 *   1. dry run: counts and byte estimate, no package;
 *   2. MaxObjects: a rule file with MaxObjects=5 aborts with a report entry;
 *   3. a full export in time slices (resumed with the run id), with one
 *      datatype made unloadable (--unloadable=<datatype>, default ezkeyword)
 *      and one relation target hidden from the selector (simulated orphan):
 *      the value is emptied and reported, the orphan is reported, no fatal;
 *   4. the package: path closure complete (every node's parent is in the
 *      package or is the root node 1), exactly one main node per object;
 *   5. no original file: the sha1 of every ZIP entry is compared with the
 *      sha1 of every file below --storage of the same size;
 *   6. leak scan: clean, or the findings are listed masked;
 *   7. the ZIP opens with expMcpDatasetPackageReader::open() and passes
 *      expMcpDatasetPreflight with a fake target probe;
 *   8. the source is unchanged: MAX(id) of ezcontentobject,
 *      ezcontentobject_version, ezpending_actions, ezcontentobject_tree
 *      before and after.
 *
 * Run from the installation root (long options only with "="):
 *
 *   php extension/expmcp/tests/dataset/export_smoke.php -s <siteaccess> \
 *       --scratch=/path/to/empty/dir [--storage=<var dir>/storage] \
 *       [--rules=extension/expmcp/tests/dataset/rules/demo.ini.append.php] \
 *       [--unloadable=ezkeyword] [--dry-run-only]
 *
 * --dry-run-only runs step 1 and the source check only; use it for any
 * installation whose content must not be exported, not even anonymized.
 *
 * Exit code 0 when every check passed, 1 otherwise, 2 on a refused setup.
 */

require_once 'autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array( 'description' => 'expmcp dataset export smoke test',
                                     'use-session' => false,
                                     'use-modules' => true,
                                     'use-extensions' => true ) );
$script->startup();
$options = $script->getOptions( '[scratch:][storage:][rules:][unloadable:][dry-run-only]', '',
                                array( 'scratch'      => 'Empty directory for runs, packages and logs',
                                       'storage'      => 'Storage directory of the source, compared with the package',
                                       'rules'        => 'Rule file (default: tests/dataset/rules/demo.ini.append.php)',
                                       'unloadable'   => 'Datatype treated as unloadable in the full run',
                                       'dry-run-only' => 'Only count; write no package' ) );
$script->initialize();

$base = dirname( __DIR__, 2 ) . '/classes/dataset/';
$files = array(
    'expMcpDatasetValue' => 'expmcpdatasetvalue.php', 'expMcpDatasetHandler' => 'expmcpdatasethandler.php',
    'expMcpDatasetWords' => 'expmcpdatasetwords.php', 'expMcpDatasetPdf' => 'expmcpdatasetpdf.php',
    'expMcpDatasetFileFactory' => 'expmcpdatasetfilefactory.php', 'expMcpDatasetContext' => 'expmcpdatasetcontext.php',
    'expMcpDatasetPackageShim' => 'expmcpdatasetpackageshim.php', 'expMcpDatasetLeakScanner' => 'expmcpdatasetleakscanner.php',
    'expMcpDatasetHandlerBase' => 'handlers/expmcpdatasethandlerbase.php',
);
foreach ( $files as $class => $file )
{
    if ( !class_exists( $class ) && !interface_exists( $class ) )
    {
        require_once $base . $file;
    }
}
foreach ( glob( $base . 'handlers/*.php' ) as $file )
{
    $class = 'expMcpDataset' . ucfirst( substr( basename( $file, '.php' ), strlen( 'expmcpdataset' ) ) );
    if ( !class_exists( $class ) )
    {
        require_once $file;
    }
}
foreach ( array(
    'expMcpDatasetAnonymizer' => 'expmcpdatasetanonymizer.php', 'expMcpDatasetRuleFile' => 'expmcpdatasetrulefile.php',
    'expMcpDatasetIniResolver' => 'expmcpdatasetiniresolver.php', 'expMcpDatasetReport' => 'expmcpdatasetreport.php',
    'expMcpDatasetRun' => 'expmcpdatasetrun.php', 'expMcpDatasetAudit' => 'expmcpdatasetaudit.php',
    'expMcpDatasetClassCodec' => 'expmcpdatasetclassexporter.php', 'expMcpDatasetSelector' => 'expmcpdatasetselector.php',
    'expMcpDatasetTable' => 'expmcpdatasettable.php', 'expMcpDatasetSerializer' => 'expmcpdatasetserializer.php',
    'expMcpDatasetPackageWriter' => 'expmcpdatasetpackagewriter.php', 'expMcpDatasetExporter' => 'expmcpdatasetexporter.php',
    'expMcpDatasetPackageReader' => 'expmcpdatasetpackagereader.php', 'expMcpDatasetPreflight' => 'expmcpdatasetpreflight.php',
    'expMcpDatasetImportGuard' => 'expmcpdatasetimportguard.php',
) as $class => $file )
{
    if ( !class_exists( $class ) )
    {
        require_once $base . $file;
    }
}
require_once dirname( __DIR__ ) . '/phpunit/support/DatasetStubsImportCore.php';

$scratch    = rtrim( (string)$options['scratch'], '/' );
$rulesPath  = $options['rules'] ? (string)$options['rules'] : dirname( __FILE__ ) . '/rules/demo.ini.append.php';
$storage    = $options['storage'] ? rtrim( (string)$options['storage'], '/' ) : '';
$unloadable = $options['unloadable'] ? (string)$options['unloadable'] : 'ezkeyword';
$dryOnly    = (bool)$options['dry-run-only'];
$siteaccess = (string)$script->usedSiteAccess();

if ( $scratch === '' || ( is_dir( $scratch ) && array_diff( scandir( $scratch ), array( '.', '..' ) ) ) )
{
    $cli->error( 'Refusing: --scratch must name an empty or new directory.' );
    $script->shutdown( 2 );
}
$root = rtrim( eZSys::rootDir(), '/' );
if ( strpos( realpath( dirname( $scratch ) ) . '/', $root . '/' ) === 0 )
{
    $cli->error( 'Refusing: --scratch must be outside the installation.' );
    $script->shutdown( 2 );
}
@mkdir( $scratch, 0750, true );

$failures = 0;
$check = function ( $label, $ok, $detail = '' ) use ( $cli, &$failures )
{
    $cli->output( ( $ok ? 'ok   ' : 'FAIL ' ) . $label . ( $detail !== '' ? '  [' . $detail . ']' : '' ) );
    if ( !$ok )
    {
        $failures++;
    }
};

$db = eZDB::instance();
$cli->output( 'Source: siteaccess ' . $siteaccess . ', database ' . $db->DB . ' (' . $db->databaseName() . ')' );
$watermarks = function () use ( $db )
{
    $out = array();
    foreach ( array( 'ezcontentobject' => 'id', 'ezcontentobject_version' => 'id', 'ezpending_actions' => 'id', 'ezcontentobject_tree' => 'node_id' ) as $table => $column )
    {
        $rows = $db->arrayQuery( "SELECT MAX({$column}) AS m, COUNT(*) AS c FROM {$table}" );
        $out[$table] = (int)$rows[0]['m'] . '/' . (int)$rows[0]['c'];
    }

    return $out;
};
$before = $watermarks();
$cli->output( 'Source watermarks (max/count): ' . json_encode( $before ) );

$rules = expMcpDatasetRuleFile::fromFile( $rulesPath );
$rules->assertValid();
$audit = new expMcpDatasetAudit( new expMcpLogger( $scratch . '/audit.log', 'info' ) );
$common = array( 'base_dir' => $scratch . '/runs', 'out_dir' => $scratch . '/packages', 'entry' => 'cli',
                 'actor' => 'smoke', 'siteaccess' => $siteaccess, 'audit' => $audit );

// --- 1. dry run ----------------------------------------------------------------
$dry = ( new expMcpDatasetExporter( $rules, array( 'dry_run' => true ) + $common ) )->run();
$check( 'dry run finished as dry-run', $dry['result'] === 'dry-run' && $dry['package'] === null, (string)$dry['result'] . ' ' . (string)$dry['error'] );
$cli->output( '     counts: ' . json_encode( $dry['counts'] ) . ', estimate ' . $dry['bytes_estimate'] . ' bytes' );
$check( 'dry run selected objects', ( $dry['counts']['objects'] ?? 0 ) > 0 );

if ( !$dryOnly )
{
    // --- 2. MaxObjects aborts ------------------------------------------------------
    $small = expMcpDatasetRuleFile::fromString( preg_replace( '/^MaxObjects=.*$/m', 'MaxObjects=5', file_get_contents( $rulesPath ) ), $rulesPath );
    $limited = ( new expMcpDatasetExporter( $small, $common ) )->run();
    $reportJson = json_decode( (string)file_get_contents( $limited['report']['json'] ), true );
    $codes = array_map( function ( $w ) { return $w['code']; }, $reportJson['warnings'] );
    $check( 'MaxObjects=5 aborts with a report and no package',
            $limited['result'] === 'aborted' && $limited['package'] === null && in_array( 'max-objects', $codes, true ),
            json_encode( $limited['aborted'] ) );

    // --- 3. full export, sliced, unloadable datatype, simulated orphan -------------
    // The selection of a run is removed when the run ends; a run paused right
    // after the select phase still has it.
    $peek = ( new expMcpDatasetExporter( $rules, $common ) )->run( null, 0.0 );
    for ( $i = 0; $i < 5 && $peek['phase'] !== 'meta' && !$peek['done']; $i++ )
    {
        $peek = ( new expMcpDatasetExporter( $rules, $common ) )->run( $peek['run_id'], 0.0 );
    }
    $dryRun = json_decode( (string)file_get_contents( $scratch . '/runs/' . $peek['run_id'] . '/selection.json' ), true );
    // A relation target that is nobody's ancestor, so hiding it breaks no path.
    $parents = array();
    foreach ( $dryRun['nodes'] as $node )
    {
        $parents[(int)$node['parent_node_id']] = true;
    }
    $hidden = 0;
    foreach ( $dryRun['nodes'] as $node )
    {
        $object = $dryRun['objects'][(int)$node['contentobject_id']] ?? null;
        if ( $object !== null && $object['origin'] === 'relation' && !isset( $parents[(int)$node['node_id']] ) )
        {
            $hidden = (int)$node['contentobject_id'];
            break;
        }
    }
    $source = new class( $hidden ) extends expMcpDatasetKernelSource
    {
        private $hidden;

        public function __construct( $hidden )
        {
            $this->hidden = (int)$hidden;
        }

        public function objectRows( array $objectIds )
        {
            $rows = parent::objectRows( $objectIds );
            unset( $rows[$this->hidden] );

            return $rows;
        }
    };
    $resolver = function ( $datatype, $attribute ) use ( $unloadable )
    {
        return $datatype === $unloadable ? null : $attribute->dataType();
    };
    $full = array( 'source' => $source, 'datatype_resolver' => $resolver ) + $common;
    $result = ( new expMcpDatasetExporter( $rules, $full ) )->run( null, 0.25 );
    $slices = 1;
    while ( !$result['done'] && $slices < 500 )
    {
        $result = ( new expMcpDatasetExporter( $rules, $full ) )->run( $result['run_id'], 0.25 );
        $slices++;
    }
    $check( 'full export finished', $result['done'] && in_array( $result['result'], array( 'ok', 'aborted' ), true ),
            $result['result'] . ' after ' . $slices . ' slices ' . (string)$result['error'] );
    $report = json_decode( (string)file_get_contents( $result['report']['json'] ), true );
    $codes = array_count_values( array_map( function ( $w ) { return $w['code']; }, $report['warnings'] ) );
    $cli->output( '     counts: ' . json_encode( $report['counts'] ) );
    $cli->output( '     warning codes: ' . json_encode( $codes ) );
    if ( $hidden > 0 )
    {
        $orphans = array_filter( $report['cut_relations'], function ( $c ) use ( $hidden ) { return (int)$c['to'] === $hidden; } );
        $check( 'simulated orphan relation reported, no fatal', count( $orphans ) > 0, 'object ' . $hidden );
    }
    else
    {
        $cli->output( 'skip no relation target in the selection to hide' );
    }
    $usesUnloadable = (int)$db->arrayQuery( "SELECT COUNT(*) AS c FROM ezcontentclass_attribute WHERE version=0 AND data_type_string='" . $db->escapeString( $unloadable ) . "'" )[0]['c'] > 0;
    if ( $usesUnloadable && isset( $report['counts']['values_emptied'] ) )
    {
        $check( 'unloadable datatype emptied and reported', isset( $codes['datatype-unloadable'] ), $unloadable . ': ' . (int)$report['counts']['values_emptied'] . ' values' );
    }
    else
    {
        $cli->output( 'skip no value of ' . $unloadable . ' in the package' );
    }
    if ( $report['leak_findings'] )
    {
        $cli->output( '     leak findings (masked): ' );
        foreach ( array_slice( $report['leak_findings'], 0, 20 ) as $finding )
        {
            $cli->output( '       ' . $finding['kind'] . ' ' . $finding['location'] . ' ' . $finding['masked'] );
        }
    }

    if ( $result['result'] === 'aborted' && isset( $codes['leak-findings'] ) )
    {
        $cli->output( 'The leak scan blocked the package; repeating with allow_findings (entry cli) to check the format.' );
        $result = ( new expMcpDatasetExporter( $rules, array( 'allow_findings' => true ) + $full ) )->run();
    }
    $check( 'leak scan clean', !$report['leak_findings'], count( $report['leak_findings'] ) . ' findings' );

    $package = $result['package'];
    $check( 'package written', is_array( $package ) && is_file( $package['path'] ), json_encode( $package ) );
    if ( is_array( $package ) )
    {
        $cli->output( '     package: ' . basename( $package['path'] ) . ', ' . $package['bytes'] . ' bytes, ' . $package['entries'] . ' entries' );

        // --- 4. structure ------------------------------------------------------------
        $zip = new ZipArchive();
        $zip->open( $package['path'] );
        $names = array();
        for ( $i = 0; $i < $zip->numFiles; $i++ )
        {
            $names[] = $zip->getNameIndex( $i );
        }
        $prefixes = array();
        foreach ( $names as $name )
        {
            $prefixes[strpos( $name, '/' ) !== false ? substr( $name, 0, strpos( $name, '/' ) + 1 ) : $name] = ( $prefixes[strpos( $name, '/' ) !== false ? substr( $name, 0, strpos( $name, '/' ) + 1 ) : $name] ?? 0 ) + 1;
        }
        $cli->output( '     entries: ' . json_encode( $prefixes ) );
        foreach ( array( 'manifest.json', 'nodes.json', 'nodes.jsonl', 'sections.json', 'languages.json', 'states.json', 'roles.json', 'ini_refs.json', 'report.json', 'report.md' ) as $required )
        {
            $check( "entry {$required}", in_array( $required, $names, true ) );
        }
        $nodes = array();
        foreach ( explode( "\n", trim( (string)$zip->getFromName( 'nodes.jsonl' ) ) ) as $line )
        {
            $node = json_decode( $line, true );
            $nodes[(int)$node['node_id']] = $node;
        }
        $broken = 0;
        $mains = array();
        foreach ( $nodes as $node )
        {
            if ( (int)$node['parent_node_id'] !== 1 && !isset( $nodes[(int)$node['parent_node_id']] ) )
            {
                $broken++;
            }
            if ( $node['is_main'] )
            {
                $mains[(int)$node['contentobject_id']] = ( $mains[(int)$node['contentobject_id']] ?? 0 ) + 1;
            }
        }
        $objectEntries = preg_grep( '#^objects/\d+\.json$#', $names );
        $check( 'path closure complete', $broken === 0, count( $nodes ) . ' nodes, ' . $broken . ' without parent' );
        $check( 'one main node per object', count( $mains ) === count( $objectEntries ) && max( $mains ?: array( 1 ) ) === 1,
                count( $objectEntries ) . ' objects, ' . count( $mains ) . ' with main node' );

        // --- 5. no original ------------------------------------------------------------
        if ( $storage !== '' && is_dir( $storage ) )
        {
            $entryHashes = array();
            $sizes = array();
            foreach ( $names as $name )
            {
                $content = (string)$zip->getFromName( $name );
                $entryHashes[sha1( $content )] = $name;
                $sizes[strlen( $content )] = true;
            }
            $compared = 0;
            $hits = array();
            $all = 0;
            foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $storage, FilesystemIterator::SKIP_DOTS ) ) as $file )
            {
                if ( !$file->isFile() )
                {
                    continue;
                }
                $all++;
                if ( !isset( $sizes[$file->getSize()] ) )
                {
                    continue;
                }
                $compared++;
                $hash = sha1_file( $file->getPathname() );
                if ( isset( $entryHashes[$hash] ) )
                {
                    $hits[] = $entryHashes[$hash];
                }
            }
            $check( 'no storage original in the package', $hits === array(),
                    $all . ' storage files, ' . $compared . ' of equal size hashed, ' . count( $hits ) . ' equal' );
        }
        else
        {
            $cli->output( 'skip --storage not given or not a directory' );
        }
        $zip->close();

        // --- 7. reader and preflight --------------------------------------------------
        try
        {
            $reader = expMcpDatasetPackageReader::open( $package['path'], $scratch . '/extract' );
            $inventory = $reader->inventory();
            $check( 'package reader opens the ZIP', true, count( $inventory['objects'] ) . ' objects, ' . count( $inventory['nodes'] ) . ' nodes, '
                    . count( $inventory['classes'] ) . ' classes' );
            $check( 'reader object ids equal the package', count( $inventory['objects'] ) === count( $objectEntries ) );
            $probe = new expMcpDatasetImportFakeProbe();
            $probe->languageList = $inventory['languages'];
            $probe->datatypes = array_keys( $inventory['datatypes'] );
            $preflight = ( new expMcpDatasetPreflight( $probe ) )->check( $inventory, array( 'mode' => 'preserve', 'package_bytes' => $package['bytes'] ) );
            $check( 'preflight accepts the package on an empty fake target', $preflight['ok'],
                    json_encode( array_map( function ( $e ) { return $e['code']; }, $preflight['errors'] ) ) );
            $cli->output( '     preflight warnings: ' . json_encode( array_map( function ( $e ) { return $e['code']; }, $preflight['warnings'] ) ) );
            $object = $reader->object( $inventory['objects'] ? array_keys( $inventory['objects'] )[0] : 0 );
            $check( 'object document carries the factory spec keys',
                    is_array( $object ) && !array_diff( array( 'id', 'remote_id', 'class_identifier', 'section_id', 'initial_language', 'always_available', 'states', 'attributes', 'nodes' ), array_keys( $object ) ) );
        }
        catch ( Throwable $e )
        {
            $check( 'package reader opens the ZIP', false, get_class( $e ) . ': ' . $e->getMessage() );
        }
    }
    $auditLines = preg_grep( '/AUDIT dataset\.export/', file( $scratch . '/audit.log' ) ?: array() );
    $check( 'one audit line per run', count( $auditLines ) >= 3, count( $auditLines ) . ' lines' );
}

// --- 8. source unchanged -----------------------------------------------------------
$after = $watermarks();
$check( 'source unchanged (max id and row count of four tables)', $after === $before, json_encode( $after ) );

$cli->output( $failures === 0 ? 'All checks passed.' : $failures . ' check(s) failed.' );
$script->shutdown( $failures === 0 ? 0 : 1 );
