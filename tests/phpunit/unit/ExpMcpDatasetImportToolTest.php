<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * exp_dataset_import: the entry point around the import engine.
 *
 * Runs the real tool method, the real package reader on a ZIP built here and
 * the real importer; the target is the fake probe and fake database of the
 * import stubs, and the eight steps are recording fakes, so nothing needs a
 * kernel:
 *
 *  - the gates (AllowImport, AllowRoleWrite for step 5, a write account
 *    with * / *, the write gate) refuse before anything is extracted,
 *  - the dry run counts per step and runs no step,
 *  - a real run needs confirm_objects equal to the package's object count,
 *  - a run continues by run_id in time slices and refuses other arguments,
 *  - a finished run answers its stored result again,
 *  - remap answers the mapping and the INI proposal, never writing it.
 */
final class ExpMcpDatasetImportToolTest extends TestCase
{
    private const SA = 'sa';

    private string $dir = '';

    /** @var expMcpDatasetStepsFakeStep[] */
    private array $steps = [];

    private expMcpDatasetImportFakeProbe $probe;

    private expMcpDatasetStepsFakeDb $db;

    private expMcpDatasetStepsFakeAudit $audit;

    public static function setUpBeforeClass(): void
    {
        ExpMcpTestSupport::load();
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/expmcp-importtool-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/packages', 0770, true);
        mkdir($this->dir . '/runs', 0770, true);
        $this->probe = new expMcpDatasetImportFakeProbe();
        $this->db    = new expMcpDatasetStepsFakeDb();
        $this->audit = new expMcpDatasetStepsFakeAudit();
        foreach (range(1, 8) as $n) {
            $this->steps[$n] = new expMcpDatasetStepsFakeStep($n);
        }
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->dir);
        }
    }

    // ── fixtures ───────────────────────────────────────────────────────────

    /**
     * A small valid package: two objects, two nodes, one class, eng-GB as
     * language 2 (as in a cleandata target), one role, one extra table and
     * an ini_refs.json naming node 600.
     */
    private function package(string $name = 'demo.zip', array $manifestExtra = []): string
    {
        $files = [
            'objects/500.json' => ['id' => 500, 'remote_id' => 'imp-obj-500'],
            'objects/501.json' => ['id' => 501, 'remote_id' => 'imp-obj-501'],
            'classes/100.json' => ['id' => 100, 'remote_id' => 'imp-class-100', 'identifier' => 'imp_folder',
                                   'attributes' => [['id' => 1000, 'identifier' => 'name', 'data_type_string' => 'ezstring'],
                                                    ['id' => 1001, 'identifier' => 'body', 'data_type_string' => 'eztext']]],
            'languages.json'   => [['id' => 2, 'locale' => 'eng-GB']],
            'sections.json'    => [['id' => 6, 'identifier' => 'imp_section']],
            'states.json'      => [],
            'roles.json'       => [['id' => 10, 'name' => 'Import editor', 'policies' => [['id' => 500], ['id' => 501]],
                                    'assignments' => [['contentobject_id' => 500]]]],
            'tables/imp_extra.json' => ['mode' => 'synthetic', 'columns' => ['id'], 'key' => ['id'],
                                        'rows' => [['id' => 1], ['id' => 2], ['id' => 3]]],
            'ini_refs.json'    => ['refs' => [['node_id' => 600, 'origin' => 'content.ini/NodeSettings/RootNode@site']],
                                   'unresolved' => []],
        ];
        $raw = [];
        foreach ($files as $path => $data) {
            $raw[$path] = json_encode($data, JSON_UNESCAPED_SLASHES);
        }
        $raw['nodes.jsonl'] = json_encode(['node_id' => 600, 'parent_node_id' => 2, 'contentobject_id' => 500,
                                           'remote_id' => 'imp-node-600']) . "\n"
                            . json_encode(['node_id' => 601, 'parent_node_id' => 600, 'contentobject_id' => 501,
                                           'remote_id' => 'imp-node-601']) . "\n";

        $manifest = $manifestExtra + ['format' => 1, 'files' => [], 'datatypes' => ['ezstring' => 'kernel', 'eztext' => 'kernel']];
        $path = $this->dir . '/packages/' . $name;
        $zip  = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($raw as $entry => $content) {
            $manifest['files'][$entry] = ['sha256' => hash('sha256', $content), 'bytes' => strlen($content)];
            $zip->addFromString($entry, $content);
        }
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_UNESCAPED_SLASHES));
        $zip->close();

        return $path;
    }

    private function ruleFile(string $text): string
    {
        $path = $this->dir . '/import.ini.append.php';
        file_put_contents($path, "<?php /* #?ini charset=\"utf-8\"?\n" . $text . "\n*/ ?>\n");

        return $path;
    }

    private function ini(array $dataset = [], array $security = []): eZINI
    {
        return new eZINI('expmcp.ini', [
            'Security' => $security + ['AllowedSiteAccesses' => [self::SA], 'AllowWrite' => 'true', 'AllowRoleWrite' => 'true'],
            'Dataset'  => $dataset + ['AllowImport' => 'true', 'ToolSliceSeconds' => '25', 'ToolMaxObjects' => '500',
                                      'RuleFiles' => []],
        ]);
    }

    private function guard(bool $fullAccess = true): expMcpWriteGuard
    {
        $user = new class (['contentobject_id' => 14, 'login' => 'importer']) extends eZUser {
            public bool $full = true;

            public function accessArray()
            {
                return $this->full ? ['*' => ['*' => ['*']]] : ['content' => ['read' => ['*']]];
            }
        };
        $user->full = $fullAccess;

        return new class ($user) extends expMcpWriteGuard {
            public function __construct(private eZUser $account)
            {
            }

            public function activate()
            {
            }

            public function userId()
            {
                return 14;
            }

            public function login()
            {
                return 'importer';
            }

            public function user()
            {
                return $this->account;
            }
        };
    }

    private function tool(?eZINI $ini = null, ?expMcpWriteGuard $guard = null, bool $writeGate = true): expMcpDatasetTool
    {
        $ini      = $ini ?? $this->ini();
        $security = new expMcpSecurity($ini, $writeGate, 'stdio');

        return new class ($security, new NullLogger(), self::SA, $ini, $writeGate ? ($guard ?? $this->guard()) : null, $this) extends expMcpDatasetTool {
            public function __construct($security, $logger, $sa, $ini, $guard, private ExpMcpDatasetImportToolTest $test)
            {
                parent::__construct($security, $logger, $sa, $ini, $guard);
            }

            protected function packageDir()
            {
                return $this->test->dir() . '/packages';
            }

            protected function importBaseDir()
            {
                return $this->test->dir() . '/runs';
            }

            protected function importEnvironment()
            {
                return array_merge(parent::importEnvironment(), $this->test->environment());
            }
        };
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** What the tool gets instead of the kernel: probe, database, audit, steps. */
    public function environment(): array
    {
        return [
            'probe'      => $this->probe,
            'db'         => $this->db,
            'audit'      => $this->audit,
            'target_key' => 'test-target',
            'configure'  => function (expMcpDatasetImporter $importer): void {
                foreach ($this->steps as $n => $step) {
                    $importer->setStep($n, $step);
                }
            },
        ];
    }

    private function sha(string $name = 'demo.zip'): string
    {
        return hash_file('sha256', $this->dir . '/packages/' . $name);
    }

    private function stepCalls(): int
    {
        $calls = 0;
        foreach ($this->steps as $step) {
            $calls += count($step->calls);
        }

        return $calls;
    }

    private function runDirs(): array
    {
        return array_values(array_filter(glob($this->dir . '/runs/*') ?: [], 'is_dir'));
    }

    // ── gates ──────────────────────────────────────────────────────────────

    public function testRefusedWhileTheWriteGateIsClosed(): void
    {
        $this->package();
        $answer = $this->tool(null, null, false)->runImport('demo.zip');
        self::assertFalse($answer['performed']);
        self::assertStringContainsString('needs write access', $answer['error']);
        self::assertSame([], $this->runDirs());
    }

    public function testRefusedWhileAllowImportIsOff(): void
    {
        $this->package();
        $answer = $this->tool($this->ini(['AllowImport' => 'false']))->runImport('demo.zip');
        self::assertFalse($answer['performed']);
        self::assertStringContainsString('AllowImport', $answer['error']);
        self::assertSame([], $this->runDirs());
    }

    public function testRefusedWithoutFullAccess(): void
    {
        $this->package();
        $answer = $this->tool(null, $this->guard(false))->runImport('demo.zip');
        self::assertFalse($answer['performed']);
        self::assertStringContainsString('*/*', $answer['error']);
    }

    public function testRoleStepNeedsAllowRoleWrite(): void
    {
        $this->package();
        $tool = $this->tool($this->ini([], ['AllowRoleWrite' => 'false']));

        $all = $tool->runImport('demo.zip');
        self::assertFalse($all['performed']);
        self::assertStringContainsString('AllowRoleWrite', $all['error']);

        $withoutRoles = $tool->runImport('demo.zip', null, true, [1, 2, 3, 4]);
        self::assertTrue($withoutRoles['dry_run']);
        self::assertSame([1, 2, 3, 4], $withoutRoles['steps']);
    }

    public function testPackageOutsideThePackageDirectoryIsRefused(): void
    {
        $this->package();
        foreach (['../demo.zip', '/etc/passwd', 'missing.zip'] as $file) {
            $answer = $this->tool()->runImport($file);
            self::assertFalse($answer['performed'], $file);
            self::assertStringContainsString('not a package file inside the package directory', $answer['error'], $file);
        }
        self::assertSame([], $this->runDirs());
    }

    public function testRuleFileMustBeListed(): void
    {
        $this->package();
        $answer = $this->tool()->runImport('demo.zip', null, true, null, null, null, null, 'elsewhere.ini.append.php');
        self::assertFalse($answer['performed']);
        self::assertStringContainsString('RuleFiles', $answer['error']);
    }

    // ── dry run ────────────────────────────────────────────────────────────

    public function testDryRunCountsPerStepAndWritesNothing(): void
    {
        $this->package();
        $answer = $this->tool()->runImport('demo.zip');

        self::assertTrue($answer['dry_run']);
        self::assertFalse($answer['performed']);
        self::assertTrue($answer['ready']);
        self::assertSame(2, $answer['objects']);
        self::assertSame(['languages' => 1, 'sections' => 1, 'state_groups' => 0, 'states' => 0], $answer['planned'][1]['counts']);
        self::assertSame(['classes' => 1, 'class_attributes' => 2], $answer['planned'][2]['counts']);
        self::assertSame(['objects' => 2, 'nodes' => 2], $answer['planned'][3]['counts']);
        self::assertSame(['roles' => 1, 'policies' => 2, 'assignments' => 1], $answer['planned'][5]['counts']);
        self::assertSame(['tables' => 0, 'tables_skipped' => 1, 'rows' => 0], $answer['planned'][7]['counts'],
                         'without a rule file no extra table is written');
        self::assertSame(2, $answer['planned'][8]['counts']['index_queue']);
        self::assertTrue($answer['preflight']['ok']);
        self::assertStringContainsString('confirm_objects=2', $answer['next']);
        self::assertStringContainsString('confirm_package=' . $this->sha(), $answer['next']);
        self::assertSame($this->sha(), $answer['package_sha256']);
        self::assertSame('none', $answer['rules']['source']);
        self::assertSame('no-rule-file', $answer['warnings'][0]['code']);

        self::assertSame(0, $this->stepCalls(), 'a dry run runs no step');
        self::assertSame([], $this->db->writes());
        self::assertSame([], $this->runDirs(), 'the dry run removes its run directory');
        self::assertSame('dry-run', end($this->audit->records)['details']['result']);
    }

    public function testDryRunShowsThePreflightRefusal(): void
    {
        $this->package();
        $this->probe->languageList = [2 => 'ger-DE'];
        $answer = $this->tool()->runImport('demo.zip');
        self::assertFalse($answer['ready']);
        self::assertFalse($answer['preflight']['ok']);
        self::assertSame('language-mismatch', $answer['preflight']['errors'][0]['code']);
    }

    public function testDryRunRecommendsTheCliAboveToolMaxObjects(): void
    {
        $this->package();
        $answer = $this->tool($this->ini(['ToolMaxObjects' => '1']))->runImport('demo.zip');
        self::assertStringContainsString('dataset_import.php -s sa', $answer['recommendation']);
    }

    // ── confirmation ───────────────────────────────────────────────────────

    public function testRealRunNeedsTheObjectCountOfTheDryRun(): void
    {
        $this->package();
        $tool = $this->tool();

        $missing = $tool->runImport('demo.zip', null, false);
        self::assertFalse($missing['performed']);
        self::assertSame(2, $missing['objects']);
        self::assertStringContainsString('holds 2 objects', $missing['error']);

        $wrong = $tool->runImport('demo.zip', null, false, null, null, 3);
        self::assertFalse($wrong['performed']);
        self::assertStringContainsString('confirm_objects is 3, but the package holds 2 objects', $wrong['error']);

        self::assertSame(0, $this->stepCalls());
        self::assertSame([], $this->runDirs());
    }

    public function testRealRunNeedsThePackageChecksumOfTheDryRun(): void
    {
        $this->package();
        $tool = $this->tool();

        $missing = $tool->runImport('demo.zip', null, false, null, null, 2);
        self::assertFalse($missing['performed']);
        self::assertStringContainsString('confirm_package', $missing['error']);
        self::assertSame($this->sha(), $missing['package_sha256']);

        $other = $tool->runImport('demo.zip', null, false, null, null, 2, null, null, str_repeat('ab', 32));
        self::assertFalse($other['performed']);
        self::assertStringContainsString('not the checksum of this package', $other['error']);

        self::assertSame(0, $this->stepCalls());
        self::assertSame([], $this->runDirs());
    }

    public function testRemapLeavesExistingRecordsAloneByDefaultAndTheDryRunSaysWhatItUpdates(): void
    {
        $this->package();
        $this->probe->records['object'] = [500 => 'imp-obj-500', 501 => 'imp-obj-501'];
        $this->probe->objectIds = array_merge($this->probe->objectIds, [500, 501]);

        $remap = $this->tool()->runImport('demo.zip', 'remap');
        self::assertTrue($remap['skip_existing']);
        self::assertSame('left alone', $remap['existing']['action']);
        self::assertSame(2, $remap['existing']['kinds']['objects']['count']);

        $preserve = $this->tool()->runImport('demo.zip', 'preserve');
        self::assertFalse($preserve['skip_existing']);
        self::assertSame('updated', $preserve['existing']['action']);
        self::assertSame([500, 501], $preserve['existing']['kinds']['objects']['ids']);
        self::assertStringContainsString('UPDATES', $preserve['existing']['message']);
    }

    public function testAFailingStepEndsTheCallWithAnErrorAndClosesTheRunAfterThreeTries(): void
    {
        $this->package();
        $this->steps[2] = new expMcpDatasetStepsFakeStep(2, [], new RuntimeException('class table locked'));
        $tool  = $this->tool();
        $first = $tool->runImport('demo.zip', null, false, null, null, 2, null, null, $this->sha());
        self::assertFalse($first['done']);
        self::assertSame(2, $first['failed_step']);
        self::assertStringContainsString('class table locked', $first['error']);

        $second = $tool->runImport(null, null, null, null, null, null, $first['run_id']);
        self::assertFalse($second['done']);
        self::assertStringContainsString('class table locked', $second['error'], 'a continued call reports it again, no loop');

        $third = $tool->runImport(null, null, null, null, null, null, $first['run_id']);
        self::assertTrue($third['done'], 'the third failure closes the run');
        self::assertStringContainsString('failed 3 times', $third['error']);
        self::assertCount(3, $this->steps[2]->calls);
        self::assertCount(0, $this->steps[3]->calls);

        $again = $tool->runImport(null, null, null, null, null, null, $first['run_id']);
        self::assertTrue($again['repeated']);
        self::assertCount(3, $this->steps[2]->calls);
    }

    public function testAHostilePackageIsRefusedByTheDryRunAndTheRealRun(): void
    {
        $this->package();
        // Rebuild demo.zip with an ezinisetting class and a script file on one object.
        $path = $this->dir . '/packages/demo.zip';
        $zip  = new ZipArchive();
        self::assertTrue($zip->open($path));
        $manifest = json_decode((string)$zip->getFromName('manifest.json'), true);
        $add = [
            'classes/101.json' => json_encode(['id' => 101, 'remote_id' => 'evil', 'identifier' => 'site_switch',
                                               'attributes' => [['id' => 1010, 'identifier' => 'setting', 'data_type_string' => 'ezinisetting']]]),
            'objects/501.json' => json_encode(['id' => 501, 'remote_id' => 'imp-obj-501', 'attributes' => ['eng-GB' => ['file' => [
                'serialized' => '<x/>', 'files' => ['k' => ['package_path' => 'files/a.pdf', 'name' => 'datei-1.php']]]]]]),
            'files/a.pdf' => '%PDF',
        ];
        foreach ($add as $name => $content) {
            $zip->addFromString($name, $content);
            $manifest['files'][$name] = ['sha256' => hash('sha256', $content), 'bytes' => strlen($content)];
        }
        $zip->addFromString('manifest.json', json_encode($manifest));
        $zip->close();

        $dry = $this->tool()->runImport('demo.zip');
        self::assertFalse($dry['ready']);
        $codes = array_column($dry['preflight']['errors'], 'code');
        self::assertContains('datatype-denied', $codes);
        self::assertContains('file-refused', $codes);

        $real = $this->tool()->runImport('demo.zip', null, false, null, null, 2, null, null, $this->sha());
        self::assertFalse($real['performed']);
        self::assertSame('The preflight refused the import.', $real['error']);
        self::assertSame(0, $this->stepCalls());
        self::assertSame([], $this->db->writes());
    }

    // ── real run, slices, continuation ─────────────────────────────────────

    public function testRealRunSlicesAndContinuesByRunId(): void
    {
        $this->package();
        $this->steps[3] = new expMcpDatasetStepsFakeStep(3, [
            ['step' => 3, 'done' => false, 'counts' => ['objects_created' => 1], 'warnings' => [], 'cursor' => 17],
            ['step' => 3, 'done' => true, 'counts' => ['objects_created' => 1], 'warnings' => []],
        ], null, function (expMcpDatasetImportContext $context): void {
            $context->count('objects_created');
        });
        $tool = $this->tool();

        $first = $tool->runImport('demo.zip', null, false, null, null, 2, null, null, $this->sha());
        self::assertTrue($first['performed']);
        self::assertFalse($first['done']);
        self::assertSame(3, $first['next_step']);
        self::assertSame([1, 2], $first['steps_completed']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $first['run_id']);
        self::assertCount(0, $this->steps[4]->calls);

        $second = $tool->runImport(null, null, null, null, null, null, $first['run_id']);
        self::assertTrue($second['done']);
        self::assertTrue($second['performed']);
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8], $second['steps_completed']);
        self::assertSame(2, $second['steps'][3]['counts']['objects_created'], 'counts of both slices add up');
        self::assertSame(2, $second['counts']['objects_created']);
        self::assertSame(2, $second['slices']);
        self::assertCount(2, $this->steps[3]->calls);
        self::assertCount(1, $this->steps[1]->calls, 'a completed step does not run again');
        self::assertNull($second['mapping']);
        self::assertSame(['php runcronjobs.php -s sa indexcontent'], array_slice($second['index_hints'], 0, 1));
        self::assertStringEndsWith('/result.json', $second['result_file']);

        $again = $tool->runImport(null, null, null, null, null, null, $first['run_id']);
        self::assertTrue($again['repeated']);
        self::assertTrue($again['done']);
        self::assertCount(2, $this->steps[3]->calls, 'a finished run runs nothing again');
    }

    public function testContinuationRefusesOtherArguments(): void
    {
        $this->package();
        $this->steps[2] = new expMcpDatasetStepsFakeStep(2, [['step' => 2, 'done' => false, 'counts' => [], 'warnings' => [], 'cursor' => 1]]);
        $tool  = $this->tool();
        $first = $tool->runImport('demo.zip', null, false, null, null, 2, null, null, $this->sha());
        self::assertFalse($first['done']);

        $answer = $tool->runImport(null, 'remap', null, null, true, 5, $first['run_id']);
        self::assertFalse($answer['performed']);
        self::assertSame(['mode', 'skip_existing', 'confirm_objects'], array_keys($answer['mismatch']));

        $dry = $tool->runImport(null, null, true, null, null, null, $first['run_id']);
        self::assertArrayHasKey('dry_run', $dry['mismatch']);

        $same = $tool->runImport('demo.zip', 'preserve', false, [1, 2, 3, 4, 5, 6, 7, 8], false, 2, $first['run_id']);
        self::assertTrue($same['performed'], 'the same arguments again are no mismatch');
    }

    public function testUnknownRunIdIsRefused(): void
    {
        $answer = $this->tool()->runImport(null, null, null, null, null, null, 'abcdefabcdefabcd');
        self::assertFalse($answer['performed']);
        self::assertStringContainsString('Unknown run', $answer['error']);
    }

    public function testPreflightRefusalEndsTheRunWithoutWriting(): void
    {
        $this->package();
        $this->probe->objectIds[] = 900; // a foreign object: the target is not empty
        $answer = $this->tool()->runImport('demo.zip', null, false, null, null, 2, null, null, $this->sha());
        self::assertFalse($answer['performed']);
        self::assertTrue($answer['done']);
        self::assertSame('The preflight refused the import.', $answer['error']);
        self::assertSame('target-not-empty', $answer['preflight']['errors'][0]['code']);
        self::assertSame(0, $this->stepCalls());
    }

    // ── remap, rules ───────────────────────────────────────────────────────

    public function testRemapAnswersMappingAndIniProposal(): void
    {
        $this->package();
        $this->steps[3] = new expMcpDatasetStepsFakeStep(3, [], null, function (expMcpDatasetImportContext $context): void {
            $context->allocator()->record('node', 600, 61, 'imp-node-600');
        });
        $answer = $this->tool()->runImport('demo.zip', 'remap', false, null, null, 2, null, null, $this->sha());

        self::assertTrue($answer['done']);
        self::assertSame([600 => 61], $answer['mapping']['node']);
        self::assertStringContainsString('RootNode=61', $answer['ini_override_proposal']);
        self::assertStringContainsString('nothing was written', $answer['ini_override_note']);
        $run = dirname($answer['result_file']);
        self::assertFileExists($run . '/mapping.json');
    }

    public function testModeDefaultsToTheRecommendationOfThePackage(): void
    {
        $this->package('demo.zip', ['mode' => 'remap']);
        $answer = $this->tool()->runImport('demo.zip');
        self::assertSame('remap', $answer['mode']);
        self::assertStringStartsWith('manifest', $answer['mode_source']);
    }

    public function testModeOfTheCallBeatsTheRecommendation(): void
    {
        $this->package('demo.zip', ['mode' => 'remap']);
        $answer = $this->tool()->runImport('demo.zip', 'preserve');
        self::assertSame('preserve', $answer['mode']);
        self::assertStringStartsWith('request', $answer['mode_source']);
    }

    public function testModeIsPreserveWhenThePackageRecommendsNone(): void
    {
        $this->package();
        $answer = $this->tool()->runImport('demo.zip');
        self::assertSame('preserve', $answer['mode']);
        self::assertStringStartsWith('default', $answer['mode_source']);
    }

    public function testRealRunKeepsTheRecommendedModeAndItsSource(): void
    {
        $this->package('demo.zip', ['mode' => 'remap']);
        $answer = $this->tool()->runImport('demo.zip', null, false, null, null, 2, null, null, $this->sha());
        self::assertSame('remap', $answer['mode']);
        self::assertStringStartsWith('manifest', $answer['mode_source']);
    }

    public function testInspectScansWithTheDenyListOfTheListedRuleFile(): void
    {
        ExpMcpInstallation::requireKernel($this);
        file_put_contents($this->dir . '/names.txt', "Mustermann\n# comment\nMaier\n");
        $rules = $this->ruleFile("[Seeds]\nNodeID[]=2\n[Anonymize]\nDenyList=names.txt");
        $this->package('demo.zip', ['rule_file' => ['name' => 'import.ini.append.php', 'checksum' => hash_file('sha256', $rules)]]);

        $answer = $this->tool($this->ini(['RuleFiles' => [$rules]]))->runInspect('demo.zip', false);
        self::assertTrue($answer['leak_scan']['scanned']);
        self::assertStringContainsString('applied the deny list (2 names)', $answer['leak_scan']['deny_list']);
    }

    public function testInspectSaysWhenTheRescanRanWithoutADenyList(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $this->package();
        $answer = $this->tool()->runInspect('demo.zip', false);
        self::assertStringContainsString('without a deny list', $answer['leak_scan']['deny_list']);
    }

    public function testRuleFileOfThePackageIsUsedWhenListed(): void
    {
        $rules = $this->ruleFile("[Seeds]\nNodeID[]=2\n[Import]\nTestUser[]=impuser;12;Secret-Pass-1\nPostImportTruncate[]=imp_log");
        $this->package('demo.zip', ['rule_file' => ['name' => 'import.ini.append.php', 'checksum' => hash_file('sha256', $rules)]]);

        $answer = $this->tool($this->ini(['RuleFiles' => [$rules]]))->runImport('demo.zip');
        self::assertSame('package', $answer['rules']['source']);
        self::assertSame('import.ini.append.php', $answer['rules']['name']);
        self::assertSame(1, $answer['planned'][6]['counts']['test_users']);
        self::assertSame(1, $answer['planned'][8]['counts']['tables_to_empty']);
        self::assertSame(0, $answer['planned'][7]['counts']['tables'], 'a table the rule file does not name is not written');
        self::assertStringNotContainsString('Secret-Pass-1', json_encode($answer));
    }

    // ── target languages (dataset_target_prepare.php) ──────────────────────

    public function testLanguagePlanMovesTheTargetLanguageToThePackageId(): void
    {
        $plan = expMcpDatasetTool::importLanguagePlan([2 => 'eng-GB'], [2 => 'ger-DE', 4 => 'eng-GB'], 'ger-DE', 2);
        self::assertSame([], $plan['errors']);
        self::assertSame([2 => 4], $plan['map']);
        self::assertNull($plan['rename']);
        self::assertSame([2 => 'ger-DE'], $plan['insert']);
        self::assertSame([2 => 'ger-DE', 4 => 'eng-GB'], $plan['result']);
    }

    public function testLanguagePlanRenamesThePrimaryLanguageTheTargetCannotKeep(): void
    {
        $same = expMcpDatasetTool::importLanguagePlan([2 => 'eng-GB'], [2 => 'ger-DE']);
        self::assertSame(['from' => 'eng-GB', 'to' => 'ger-DE'], $same['rename']);
        self::assertSame([], $same['map']);
        self::assertSame([], $same['insert']);
        self::assertSame([2 => 'ger-DE'], $same['result']);

        $moved = expMcpDatasetTool::importLanguagePlan([2 => 'eng-GB'], [4 => 'ger-DE']);
        self::assertSame([2 => 4], $moved['map']);
        self::assertSame([4 => 'ger-DE'], $moved['result']);
    }

    public function testLanguagePlanRelocatesOtherTargetLanguagesToFreeBits(): void
    {
        $plan = expMcpDatasetTool::importLanguagePlan([2 => 'eng-GB', 8 => 'fre-FR'], [2 => 'ger-DE', 8 => 'eng-GB'], 'ger-DE', 2);
        self::assertSame([2 => 8, 8 => 4], $plan['map'], 'a swap of ids is one map');
        self::assertNull($plan['rename'], 'eng-GB is in the package, so nothing is renamed');
        self::assertSame([2 => 'ger-DE'], $plan['insert']);
        self::assertSame([2 => 'ger-DE', 4 => 'fre-FR', 8 => 'eng-GB'], $plan['result']);

        $nothing = expMcpDatasetTool::importLanguagePlan([2 => 'eng-GB'], [2 => 'eng-GB']);
        self::assertSame([], $nothing['map']);
        self::assertSame([], $nothing['insert']);
        self::assertNull($nothing['rename']);
    }

    public function testLanguagePlanRefusesIdsThatAreNoBits(): void
    {
        self::assertNotSame([], expMcpDatasetTool::importLanguagePlan([2 => 'eng-GB'], [3 => 'ger-DE'])['errors']);
        self::assertNotSame([], expMcpDatasetTool::importLanguagePlan([2 => 'eng-GB'], [])['errors']);
        self::assertNotSame([], expMcpDatasetTool::importLanguagePlan([2 => 'eng-GB'], [2 => 'ger-DE', 4 => 'ger-DE'])['errors']);
    }

    public function testLanguageMaskKeepsTheAlwaysAvailableBit(): void
    {
        self::assertSame(5, expMcpDatasetTool::importLanguageMask(3, [2 => 4]));
        self::assertSame(10, expMcpDatasetTool::importLanguageMask(6, [2 => 8, 4 => 2]));
        self::assertSame(1, expMcpDatasetTool::importLanguageMask(1, [2 => 4]));
        self::assertSame(16, expMcpDatasetTool::importLanguageMask(16, [2 => 4]));
        self::assertSame(0, expMcpDatasetTool::importLanguageMask(0, [2 => 4]));
    }
}
