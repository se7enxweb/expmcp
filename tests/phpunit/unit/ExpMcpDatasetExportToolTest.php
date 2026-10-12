<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';
require_once dirname( __DIR__ ) . '/support/DatasetStubsExport.php';

/**
 * The export entry points: exportExecute() and the helpers the
 * admin view mcp/dataset, bin/php/dataset_export.php and exp_dataset_export
 * share, and the tool method itself.
 *
 * Runs the real exporter over the in-memory source of the export stubs, so
 * nothing needs a kernel:
 *
 *  - a run builds the package in the package directory, records its rule
 *    file and answers the same shape for every entry point;
 *  - a dry run writes no package;
 *  - a run continues by run_id in time slices, with the rule file taken
 *    from the run, and a finished run answers its stored state again;
 *  - only allowed rule files are accepted, also on continuation;
 *  - a package is handed out only for a finished run and only from inside
 *    the package directory; the download headers forbid sniffing and caching;
 *  - expired runs and their packages are pruned, foreign packages are not;
 *  - the tool answer carries a relative path and no content value.
 */
final class ExpMcpDatasetExportToolTest extends TestCase
{
    private string $dir = '';

    private ExpMcpDatasetExportLogger $log;

    public static function setUpBeforeClass(): void
    {
        ExpMcpTestSupport::load();
    }

    protected function setUp(): void
    {
        $this->dir = expMcpDatasetExportTempDir( 'tool-export' );
        mkdir( $this->dir . '/packages', 0750, true );
        $this->log = new ExpMcpDatasetExportLogger();
    }

    protected function tearDown(): void
    {
        expMcpDatasetExportRemoveDir( $this->dir );
    }

    public function dir(): string
    {
        return $this->dir;
    }

    // ── fixtures ───────────────────────────────────────────────────────────

    private static function source(): ExpMcpDatasetExportFakeSource
    {
        $s = new ExpMcpDatasetExportFakeSource();
        $s->klass( 1, 'folder' )->klass( 2, 'article', false, array( 'ezstring' ) );
        $s->object( 1, 1, 2, 1 )->object( 10, 1, 60, 2 )->object( 11, 2, 61, 60 )->object( 12, 2, 62, 60 );

        return $s;
    }

    /** One ezstring value per object, through the real anonymizer. */
    private static function reader( ExpMcpDatasetExportFakeSource $source ): callable
    {
        return function ( $objectId, array $selected, array $nodes, array $nodeRemoteIds, expMcpDatasetSerializer $serializer ) use ( $source )
        {
            $row   = $source->objects[$objectId];
            $class = $source->classes[$row['contentclass_id']]['identifier'];
            $value = new expMcpDatasetValue( 'ezstring',
                '<ezobject:attribute xmlns:ezobject="http://ez.no/object/" xmlns:ezremote="http://ez.no/ezobject" ezremote:identifier="name" type="ezstring"><text>Secret title ' . $objectId . '</text></ezobject:attribute>',
                'Secret title ' . $objectId,
                array( 'class' => $class, 'attribute' => 'name', 'object_id' => $objectId, 'language' => 'eng-GB', 'node_ids' => array_column( $nodes, 'node_id' ) ) );

            return $serializer->buildDocument(
                array( 'id' => $objectId, 'remote_id' => $row['remote_id'], 'class_id' => $row['contentclass_id'], 'section_id' => $row['section_id'],
                       'published' => $row['published'], 'modified' => $row['modified'], 'language_mask' => $row['language_mask'],
                       'initial_language' => 'eng-GB', 'languages' => array( 'eng-GB' ), 'states' => array( 1 ), 'origin' => $selected['origin'] ),
                $nodes, array( 'eng-GB' => array( 'name' => $serializer->processValue( $value ) ) ), $nodeRemoteIds
            );
        };
    }

    private function ruleFile( string $name = 'unit.ini.append.php', string $extra = '', string $dataset = '' ): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents( $path, "<?php /* #?ini charset=\"utf-8\"?\n[Dataset]\nName=unit\nSeed=7\nLanguages[]=eng-GB\n" . $dataset
                                  . "[Seeds]\nNodeID[]=61\n" . $extra . "\n*/ ?>\n" );

        return $path;
    }

    public function environment( array $extra = array() ): array
    {
        $source = self::source();

        return $extra + array(
            'base_dir'    => $this->dir . '/runs',
            'package_dir' => $this->dir . '/packages',
            'entry'       => 'cli',
            'actor'       => 'tester',
            'siteaccess'  => 'sa',
            'budget'      => null,
            'keep_hours'  => 24,
            'rule_files'  => null,
            'audit'       => new expMcpDatasetAudit( $this->log ),
            'exporter'    => array( 'source' => $source, 'meta' => new ExpMcpDatasetExportFakeMeta( $source ), 'object_reader' => self::reader( $source ) ),
        );
    }

    private function auditLines(): array
    {
        return array_values( array_filter( $this->log->records, static function ( $r ) { return str_starts_with( $r['message'], 'AUDIT dataset.export' ); } ) );
    }

    private function ini( array $dataset = array() ): eZINI
    {
        return new eZINI( 'expmcp.ini', array(
            'Security' => array( 'AllowedSiteAccesses' => array( 'sa' ), 'AllowWrite' => 'true' ),
            'Dataset'  => $dataset + array( 'AllowExport' => 'true', 'ToolSliceSeconds' => '25', 'KeepPackagesHours' => '24',
                                            'RuleFiles' => array( $this->dir . '/unit.ini.append.php' ) ),
        ) );
    }

    private function guard( bool $policy = true ): expMcpWriteGuard
    {
        return new class ( $policy ) extends expMcpWriteGuard {
            public function __construct( private bool $policy )
            {
            }

            public function login()
            {
                return 'exporter';
            }

            public function assertPolicy( $module, $function )
            {
                if ( !$this->policy )
                {
                    throw new RuntimeException( "The write account 'exporter' has no '{$module}/{$function}' policy." );
                }

                return array( 'accessWord' => 'yes' );
            }
        };
    }

    private function tool( ?eZINI $ini = null, ?expMcpWriteGuard $guard = null, array $env = array() ): expMcpDatasetTool
    {
        $ini = $ini ?? $this->ini();

        return new class ( new expMcpSecurity( $ini, true, 'stdio' ), new Psr\Log\NullLogger(), 'sa', $ini, $guard ?? $this->guard(), $this, $env ) extends expMcpDatasetTool {
            public function __construct( $security, $logger, $sa, $ini, $guard, private ExpMcpDatasetExportToolTest $test, private array $env )
            {
                parent::__construct( $security, $logger, $sa, $ini, $guard );
            }

            protected function packageDir()
            {
                return $this->test->dir() . '/packages';
            }

            protected function exportBaseDir()
            {
                return $this->test->dir() . '/runs';
            }

            protected function rootDir()
            {
                return $this->test->dir();
            }

            protected function exportEnvironment()
            {
                $env = parent::exportEnvironment();

                return array_merge( $env, $this->test->environment( $this->env + array( 'entry' => 'mcp', 'actor' => $env['actor'],
                                                                                         'budget' => $env['budget'], 'rule_files' => $env['rule_files'] ) ) );
            }
        };
    }

    // ── exportExecute ──────────────────────────────────────────────────────

    public function testRunBuildsThePackageInThePackageDirectory(): void
    {
        $info = expMcpDatasetTool::exportExecute( array( 'rules' => $this->ruleFile(), 'dry_run' => false ), $this->environment() );

        $this->assertTrue( $info['done'], json_encode( $info ) );
        $this->assertSame( 'ok', $info['result'] );
        $this->assertTrue( $info['performed'] );
        $this->assertSame( 'unit.ini.append.php', $info['rule_file'] );
        $this->assertSame( 100, $info['progress']['percent'] );
        $this->assertGreaterThan( 0, $info['counts']['objects'] );
        $this->assertTrue( $info['package']['available'] );
        $this->assertStringStartsWith( realpath( $this->dir . '/packages' ) . '/unit-', $info['package']['path'] );
        $this->assertSame( hash_file( 'sha256', $info['package']['path'] ), $info['package']['sha256'] );

        $entry = json_decode( (string)file_get_contents( $this->dir . '/runs/' . $info['run_id'] . '/export-entry.json' ), true );
        $this->assertSame( realpath( $this->dir . '/unit.ini.append.php' ), $entry['rules'] );

        $audit = $this->auditLines();
        $this->assertCount( 1, $audit );
        $this->assertSame( 'cli', $audit[0]['context']['entry'] );
        $this->assertSame( 'tester', $audit[0]['context']['account'] );
        $this->assertSame( $info['package']['sha256'], $audit[0]['context']['package_sha256'] );
        $this->assertStringNotContainsString( 'Secret title', json_encode( $this->log->records ) );
    }

    public function testDryRunWritesNoPackage(): void
    {
        $info = expMcpDatasetTool::exportExecute( array( 'rules' => $this->ruleFile() ), $this->environment() );

        $this->assertSame( 'dry-run', $info['result'] );
        $this->assertFalse( $info['performed'] );
        $this->assertTrue( $info['dry_run'] );
        $this->assertNull( $info['package'] );
        $this->assertSame( array(), glob( $this->dir . '/packages/*' ) );
        $this->assertNull( expMcpDatasetTool::exportPackageFile( $this->dir . '/runs', $this->dir . '/packages', $info['run_id'] ) );
    }

    public function testRunContinuesBySlicesWithTheStoredRuleFile(): void
    {
        $env   = $this->environment( array( 'budget' => 0.0 ) );
        $first = expMcpDatasetTool::exportExecute( array( 'rules' => $this->ruleFile(), 'dry_run' => false ), $env );

        $this->assertFalse( $first['done'] );
        $this->assertNull( $first['result'] );
        $this->assertArrayNotHasKey( 'error', $first );
        $this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $first['run_id'] );

        $info   = $first;
        $slices = 1;
        while ( !$info['done'] && $slices < 50 )
        {
            // No rule file in the request: it comes from the run.
            $info = expMcpDatasetTool::exportExecute( array( 'run_id' => $first['run_id'] ), $env );
            $slices++;
        }

        $this->assertGreaterThan( 2, $slices );
        $this->assertSame( $first['run_id'], $info['run_id'] );
        $this->assertSame( 'ok', $info['result'], json_encode( $info ) );
        $this->assertCount( 1, $this->auditLines(), 'one audit line per run, not per slice' );

        // A finished run answers its state again and does not run again.
        $again = expMcpDatasetTool::exportExecute( array( 'run_id' => $first['run_id'] ), $env );
        $this->assertSame( $info['package']['sha256'], $again['package']['sha256'] );
        $this->assertCount( 1, $this->auditLines() );
    }

    public function testOnlyAllowedRuleFilesAreAccepted(): void
    {
        $allowed = $this->ruleFile();
        $other   = $this->ruleFile( 'other.ini.append.php' );
        $env     = $this->environment( array( 'rule_files' => array( $allowed ) ) );

        $refused = expMcpDatasetTool::exportExecute( array( 'rules' => $other ), $env );
        $this->assertStringContainsString( 'is not listed in [Dataset] RuleFiles[]', $refused['error'] );
        $this->assertFalse( $refused['performed'] );
        $this->assertDirectoryDoesNotExist( $this->dir . '/runs' );

        // A run started from the CLI with any rule file cannot be continued where only listed files are allowed.
        $cli = expMcpDatasetTool::exportExecute( array( 'rules' => $other, 'dry_run' => false ), $this->environment( array( 'budget' => 0.0 ) ) );
        $this->assertFalse( $cli['done'] );
        $continued = expMcpDatasetTool::exportExecute( array( 'run_id' => $cli['run_id'] ), $env );
        $this->assertStringContainsString( 'is not listed', $continued['error'] );
    }

    public function testInvalidRuleFileAndBadRunIdsAreRefused(): void
    {
        $bad = $this->ruleFile( 'bad.ini.append.php', "[Nonsense]\nFoo=bar\n" );
        $answer = expMcpDatasetTool::exportExecute( array( 'rules' => $bad ), $this->environment() );
        $this->assertStringContainsString( 'is not valid', $answer['error'] );
        $this->assertNotEmpty( $answer['errors'] );

        $this->assertStringContainsString( 'not found', expMcpDatasetTool::exportExecute( array( 'rules' => $this->dir . '/missing.ini' ), $this->environment() )['error'] );
        $this->assertStringContainsString( '16 hexadecimal digits', expMcpDatasetTool::exportExecute( array( 'run_id' => '../../etc' ), $this->environment() )['error'] );
        $this->assertStringContainsString( 'Unknown run', expMcpDatasetTool::exportExecute( array( 'run_id' => str_repeat( 'a', 16 ) ), $this->environment() )['error'] );

        $import = expMcpDatasetRun::create( $this->dir . '/runs', 'import', array() );
        $this->assertStringContainsString( 'is not an export run', expMcpDatasetTool::exportExecute( array( 'run_id' => $import->runId() ), $this->environment() )['error'] );
        $this->assertSame( array(), expMcpDatasetTool::exportRuns( $this->dir . '/runs', $this->dir . '/packages' ), 'import runs are not listed' );
    }

    public function testAnAbortedRunNamesTheReasonNotEveryWarning(): void
    {
        $info = expMcpDatasetTool::exportExecute( array( 'rules' => $this->ruleFile( 'unit.ini.append.php', '', "MaxObjects=1\n" ), 'dry_run' => false ),
                                                  $this->environment() );

        $this->assertSame( 'aborted', $info['result'], json_encode( $info ) );
        $this->assertSame( array( 'max-objects' ), array_column( $info['aborted'], 'code' ) );
        $this->assertStringContainsString( 'MaxObjects', $info['error'] );
        $this->assertNull( $info['package'] );
    }

    // ── download ───────────────────────────────────────────────────────────

    public function testPackageIsHandedOutOnlyFromInsideThePackageDirectory(): void
    {
        $info = expMcpDatasetTool::exportExecute( array( 'rules' => $this->ruleFile(), 'dry_run' => false ), $this->environment() );
        $runs = $this->dir . '/runs';
        $pkgs = $this->dir . '/packages';

        $this->assertSame( $info['package']['path'], expMcpDatasetTool::exportPackageFile( $runs, $pkgs, $info['run_id'] ) );
        $this->assertNull( expMcpDatasetTool::exportPackageFile( $runs, $pkgs, '../' . $info['run_id'] ) );
        $this->assertNull( expMcpDatasetTool::exportPackageFile( $runs, $this->dir . '/elsewhere', $info['run_id'] ) );

        // A package.json pointing out of the package directory (directly or through a symlink) is not followed.
        $packageJson = $runs . '/' . $info['run_id'] . '/package.json';
        $package = json_decode( (string)file_get_contents( $packageJson ), true );
        file_put_contents( $this->dir . '/outside.zip', 'x' );
        foreach ( array( $this->dir . '/outside.zip', $pkgs . '/../outside.zip' ) as $path )
        {
            file_put_contents( $packageJson, json_encode( array( 'path' => $path ) + $package ) );
            $this->assertNull( expMcpDatasetTool::exportPackageFile( $runs, $pkgs, $info['run_id'] ), $path );
        }
        symlink( $this->dir . '/outside.zip', $pkgs . '/link.zip' );
        file_put_contents( $packageJson, json_encode( array( 'path' => $pkgs . '/link.zip' ) + $package ) );
        $this->assertNull( expMcpDatasetTool::exportPackageFile( $runs, $pkgs, $info['run_id'] ) );

        $headers = implode( "\n", expMcpDatasetTool::exportDownloadHeaders( $info['package']['path'] ) );
        $this->assertStringContainsString( 'Content-Type: application/zip', $headers );
        $this->assertStringContainsString( 'Content-Disposition: attachment; filename="' . basename( $info['package']['path'] ) . '"', $headers );
        $this->assertStringContainsString( 'X-Content-Type-Options: nosniff', $headers );
        $this->assertStringContainsString( 'Cache-Control: no-store', $headers );
        $this->assertStringContainsString( 'Content-Length: ' . filesize( $info['package']['path'] ), $headers );
        $this->assertStringContainsString( 'filename="a-b-c.zip"', implode( "\n", expMcpDatasetTool::exportDownloadHeaders( '/x/a"b;c.zip' ) ) );
    }

    // ── prune ──────────────────────────────────────────────────────────────

    public function testExpiredRunsAndTheirPackagesArePruned(): void
    {
        $info    = expMcpDatasetTool::exportExecute( array( 'rules' => $this->ruleFile(), 'dry_run' => false ), $this->environment() );
        $foreign = $this->dir . '/packages/placed-for-import.zip';
        file_put_contents( $foreign, 'zip' );
        touch( $foreign, time() - 100 * 3600 );
        $runs = $this->dir . '/runs';
        $pkgs = $this->dir . '/packages';

        $this->assertSame( array(), expMcpDatasetTool::exportPrune( $runs, $pkgs, 24 ), 'fresh runs stay' );
        $this->assertSame( array(), expMcpDatasetTool::exportPrune( $runs, $pkgs, 0, false, time() + 1000 * 3600 ), '0 keeps everything' );

        $later = time() + 25 * 3600;
        $this->assertSame( array( $info['run_id'] ), expMcpDatasetTool::exportPrune( $runs, $pkgs, 24, true, $later ) );
        $this->assertFileExists( $info['package']['path'], 'a dry prune removes nothing' );

        $this->assertSame( array( $info['run_id'] ), expMcpDatasetTool::exportPrune( $runs, $pkgs, 24, false, $later ) );
        $this->assertFileDoesNotExist( $info['package']['path'] );
        $this->assertDirectoryDoesNotExist( $runs . '/' . $info['run_id'] );
        $this->assertFileExists( $foreign, 'packages not built by an export run are not removed' );
    }

    public function testARunInProgressIsNotPruned(): void
    {
        $info = expMcpDatasetTool::exportExecute( array( 'rules' => $this->ruleFile(), 'dry_run' => false ), $this->environment( array( 'budget' => 0.0 ) ) );
        $run  = expMcpDatasetRun::open( $this->dir . '/runs', $info['run_id'] );
        $run->lock();
        try
        {
            $this->assertSame( array(), expMcpDatasetTool::exportPrune( $this->dir . '/runs', $this->dir . '/packages', 1, false, time() + 3 * 3600 ) );
        }
        finally
        {
            $run->unlock();
        }
        $this->assertDirectoryExists( $this->dir . '/runs/' . $info['run_id'] );
    }

    // ── report and settings ────────────────────────────────────────────────

    public function testReportListsNamesAndCountsOnly(): void
    {
        $rules  = $this->ruleFile( 'unit.ini.append.php', "[Anonymize]\nKeep[article/name]=always\n" );
        $info   = expMcpDatasetTool::exportExecute( array( 'rules' => $rules, 'dry_run' => false ), $this->environment() );
        $report = expMcpDatasetTool::exportReport( $this->dir . '/runs', $info['run_id'] );

        $this->assertSame( 'ok', $info['result'], json_encode( $info ) );
        $this->assertGreaterThan( 0, $info['summary']['clear_text_attributes'] );
        $this->assertSame( 'article', $report['clear_text_attributes']['items'][0]['class'] );
        $this->assertSame( 'name', $report['clear_text_attributes']['items'][0]['attribute'] );
        $this->assertGreaterThan( 0, $report['clear_text_attributes']['items'][0]['objects'] );
        $this->assertSame( count( $report['clear_text_attributes']['items'] ), $report['clear_text_attributes']['total'] );
        $this->assertStringNotContainsString( 'Secret title', json_encode( $report ) );
        $this->assertStringNotContainsString( 'Secret title', json_encode( $info ) );

        $runs = expMcpDatasetTool::exportRuns( $this->dir . '/runs', $this->dir . '/packages' );
        $this->assertSame( array( $info['run_id'] ), array_column( $runs, 'run_id' ) );
    }

    public function testSettingsResolveThePackageDirectoryAndRuleFiles(): void
    {
        $ini = new eZINI( 'expmcp.ini', array( 'Dataset' => array(
            'AllowExport' => 'true', 'PackageDir' => 'var/packages', 'KeepPackagesHours' => '12', 'WebSliceSeconds' => '0',
            'RuleFiles' => array( 'settings/rules/a.ini.append.php', '/abs/b.ini.append.php', '' ),
        ) ) );
        $s = expMcpDatasetTool::exportSettings( $ini, '/root/', '/root/var/x/expmcp/dataset' );

        $this->assertTrue( $s['allow_export'] );
        $this->assertSame( '/root/var/packages', $s['package_dir'] );
        $this->assertSame( 12.0, $s['keep_hours'] );
        $this->assertSame( 1, $s['web_slice'], 'at least one second' );
        $this->assertSame( array( 'settings/rules/a.ini.append.php' => '/root/settings/rules/a.ini.append.php',
                                  '/abs/b.ini.append.php' => '/abs/b.ini.append.php' ), $s['rule_paths'] );
        $this->assertSame( '/root/settings/rules/a.ini.append.php', expMcpDatasetTool::exportRuleFileFor( $s['rule_paths'], 'a.ini.append.php' ) );
        $this->assertSame( '/abs/b.ini.append.php', expMcpDatasetTool::exportRuleFileFor( $s['rule_paths'], '/abs/b.ini.append.php' ) );
        $this->assertNull( expMcpDatasetTool::exportRuleFileFor( $s['rule_paths'], '/etc/passwd' ) );

        $default = expMcpDatasetTool::exportSettings( new eZINI( 'expmcp.ini', array() ), '/root', '/root/var/x/expmcp/dataset' );
        $this->assertFalse( $default['allow_export'] );
        $this->assertSame( '/root/var/x/expmcp/dataset/packages', $default['package_dir'] );
    }

    // ── exp_dataset_export ─────────────────────────────────────────────────

    public function testToolRefusesWhileAllowExportIsOff(): void
    {
        $answer = $this->tool( $this->ini( array( 'AllowExport' => 'false' ) ) )->runExport( 'unit.ini.append.php' );

        $this->assertFalse( $answer['performed'] );
        $this->assertStringContainsString( 'AllowExport', $answer['error'] );
        $this->assertDirectoryDoesNotExist( $this->dir . '/runs' );
    }

    public function testToolRefusesWithoutThePolicyOrAListedRuleFile(): void
    {
        $this->ruleFile();
        $this->assertStringContainsString( "no 'mcp/dataset_export' policy", $this->tool( null, $this->guard( false ) )->runExport( 'unit.ini.append.php' )['error'] );
        $this->assertStringContainsString( 'is not listed', $this->tool()->runExport( $this->ruleFile( 'other.ini.append.php' ) )['error'] );
        $this->assertDirectoryDoesNotExist( $this->dir . '/runs' );
    }

    public function testToolDryRunIsTheDefault(): void
    {
        $this->ruleFile();
        $answer = $this->tool()->runExport( 'unit.ini.append.php' );

        $this->assertTrue( $answer['done'] );
        $this->assertSame( 'dry-run', $answer['result'] );
        $this->assertFalse( $answer['performed'] );
        $this->assertNull( $answer['package'] );
        $this->assertArrayNotHasKey( 'error', $answer );
        $this->assertStringContainsString( 'dry_run=false', $answer['hint'] );
        $this->assertSame( 'mcp', $this->auditLines()[0]['context']['entry'] );
        $this->assertSame( 'exporter', $this->auditLines()[0]['context']['account'] );
    }

    public function testToolContinuesByRunIdAndAnswersARelativePackagePath(): void
    {
        $this->ruleFile();
        $tool  = $this->tool( null, null, array( 'budget' => 0.0 ) );
        $first = $tool->runExport( 'unit.ini.append.php', false );

        $this->assertFalse( $first['done'] );
        $this->assertFalse( $first['performed'] );
        $this->assertArrayNotHasKey( 'error', $first, 'a slice in progress is not an error' );
        $this->assertStringContainsString( 'run_id', $first['hint'] );
        $this->assertSame( array( 'run_id', 'phase', 'progress', 'done', 'performed', 'result', 'dry_run', 'rule_file', 'counts',
                                  'bytes_estimate', 'package', 'summary', 'hint' ), array_keys( $first ) );

        $answer = $first;
        for ( $i = 0; $i < 50 && !$answer['done']; $i++ )
        {
            // The other arguments are taken from the run.
            $answer = $tool->runExport( null, null, $first['run_id'] );
        }

        $this->assertSame( 'ok', $answer['result'], json_encode( $answer ) );
        $this->assertTrue( $answer['performed'] );
        $this->assertSame( 'packages/' . $answer['package']['file'], $answer['package']['path'] );
        $this->assertFileExists( $this->dir . '/' . $answer['package']['path'] );
        $this->assertStringNotContainsString( $this->dir, json_encode( $answer ) );
        $this->assertStringNotContainsString( 'Secret title', json_encode( $answer ) );
    }

    public function testTheLeakOverrideIsNotOfferedOutsideTheCli(): void
    {
        $this->assertArrayNotHasKey( 'allow_findings', expMcpDatasetTool::exportInputSchema()['properties'] );
        $this->assertStringNotContainsString( 'allow_findings', expMcpDatasetTool::exportDescription() );
        $parameters = array_map( static function ( ReflectionParameter $p ) { return $p->getName(); },
                                 ( new ReflectionMethod( 'expMcpDatasetTool', 'runExport' ) )->getParameters() );
        $this->assertSame( array( 'rules', 'dry_run', 'run_id' ), $parameters );

        // exportExecute() drops the flag for every entry point but the CLI.
        $rules = $this->ruleFile( 'leak.ini.append.php', "[Table_example_people]\nMode=synthetic\nRow[]={\"mail\":\"jane.roe@company.test\"}\n" );
        foreach ( array( 'admin' => 'aborted', 'mcp' => 'aborted', 'cli' => 'ok' ) as $entry => $expected )
        {
            $info = expMcpDatasetTool::exportExecute( array( 'rules' => $rules, 'dry_run' => false, 'allow_findings' => true ),
                                                      $this->environment( array( 'entry' => $entry, 'rule_files' => null ) ) );
            $this->assertSame( $expected, $info['result'], $entry );
            $this->assertSame( $entry === 'cli', $info['allow_findings'], $entry );
        }
    }

    public function testToolAnswerKeepsRefusalsAsTheyAre(): void
    {
        $refusal = array( 'performed' => false, 'error' => 'no' );
        $this->assertSame( $refusal, expMcpDatasetTool::exportToolAnswer( $refusal, '/root' ) );
    }
}
