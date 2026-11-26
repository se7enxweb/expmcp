<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The step machine of a dataset import: order, re-runnable
 * subsets, preflight, time slices, failures, mapping and INI proposal.
 */
final class ExpMcpDatasetImporterTest extends TestCase
{
    /** @var expMcpDatasetStepsFakeStep[] */
    private array $steps = [];

    private function importer(string $mode = 'preserve', array $options = [], ?expMcpDatasetStepsFakePackage $package = null,
                              ?expMcpDatasetImportContext $context = null): expMcpDatasetImporter
    {
        $context = $context ?? new expMcpDatasetImportContext($mode, new expMcpDatasetIdAllocator($mode), ['TestUsers' => []]);
        $importer = new expMcpDatasetImporter($package ?? new expMcpDatasetStepsFakePackage(), $context,
                                              $options + ['probe' => new expMcpDatasetImportFakeProbe(), 'db' => new expMcpDatasetStepsFakeDb()]);
        foreach (range(1, 8) as $n) {
            if (!isset($this->steps[$n])) {
                $this->steps[$n] = new expMcpDatasetStepsFakeStep($n);
            }
            $importer->setStep($n, $this->steps[$n]);
        }
        return $importer;
    }

    public function testNormalizeSteps(): void
    {
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8], expMcpDatasetImporter::normalizeSteps(null));
        self::assertSame([1, 3, 4, 5], expMcpDatasetImporter::normalizeSteps('5,1,3-4'));
        self::assertSame([2, 4], expMcpDatasetImporter::normalizeSteps([4, '2', 4]));
        foreach (['9', 'a', [0], ['1.5']] as $bad) {
            try {
                expMcpDatasetImporter::normalizeSteps($bad);
                self::fail('accepted ' . json_encode($bad));
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testRunsAllStepsInFixedOrder(): void
    {
        $order = [];
        foreach (range(1, 8) as $n) {
            $this->steps[$n] = new expMcpDatasetStepsFakeStep($n, [], null, function () use (&$order, $n) { $order[] = $n; });
        }
        $result = $this->importer()->run();
        self::assertTrue($result['done']);
        self::assertNull($result['refused']);
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8], $order);
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8], $result['steps_completed']);
        self::assertSame(['ran' => 1], $result['steps'][3]['counts']);
        self::assertTrue($result['preflight']['ok']);
        self::assertNull($result['mapping'], 'no mapping in preserve mode');
        self::assertSame('', $result['ini_override_proposal']);
        self::assertSame(expMcpDatasetStepFinish::indexHints(), $result['index_hints']);
    }

    public function testASubsetRunsAloneWithThePackageChecksOnly(): void
    {
        $probe = new expMcpDatasetImportFakeProbe();
        $probe->objectIds[] = 900; // a foreign object: the full check would refuse, the package checks do not look
        $result = $this->importer('preserve', ['steps' => [5, 4], 'probe' => $probe])->run();
        self::assertSame([4, 5], $result['steps_completed']);
        self::assertCount(0, $this->steps[1]->calls);
        self::assertCount(1, $this->steps[4]->calls);
        self::assertTrue($result['preflight']['ok']);
        self::assertSame([], $result['preflight']['matched']);
        self::assertArrayNotHasKey('index_hints', $result);
    }

    public function testFailedPreflightRefusesBeforeAnyStep(): void
    {
        $probe = new expMcpDatasetImportFakeProbe();
        $probe->objectIds[] = 900; // a foreign object: target not empty
        $result = $this->importer('preserve', ['probe' => $probe])->run();
        self::assertFalse($result['done']);
        self::assertSame('The preflight refused the import.', $result['refused']);
        self::assertSame('target-not-empty', $result['preflight']['errors'][0]['code']);
        self::assertCount(0, $this->steps[1]->calls);
    }

    public function testAReimportOfTheSamePackagePassesThePreflight(): void
    {
        $probe = new expMcpDatasetImportFakeProbe();
        $probe->objectIds = array_merge($probe->objectIds, [500, 501, 506]); // 506: a test user of step 6
        $probe->records['object'] = [500 => 'r500', 501 => 'r501'];
        $package = new expMcpDatasetStepsFakePackage([], ['objects' => [500 => 'r500', 501 => 'r501']]);
        $result = $this->importer('preserve', ['probe' => $probe], $package)->run();
        self::assertTrue($result['done'], json_encode($result['preflight']));
        self::assertSame('target-not-empty-reimport', $result['preflight']['warnings'][0]['code']);
    }

    public function testAllowReimportKeepsEveryOtherError(): void
    {
        $preflight = ['ok' => false, 'errors' => [['code' => 'target-not-empty'], ['code' => 'id-collision']], 'warnings' => []];
        $out = expMcpDatasetImporter::allowReimport($preflight, true);
        self::assertFalse($out['ok']);
        self::assertSame(['id-collision'], array_column($out['errors'], 'code'));
        self::assertSame($preflight, expMcpDatasetImporter::allowReimport($preflight, false));
    }

    public function testBudgetInterruptsAndTheStateResumes(): void
    {
        $this->steps[3] = new expMcpDatasetStepsFakeStep(3, [
            ['step' => 3, 'done' => false, 'counts' => ['objects_created' => 2], 'warnings' => [], 'cursor' => 77],
            ['step' => 3, 'done' => true, 'counts' => ['objects_created' => 1], 'warnings' => []],
        ]);
        $importer = $this->importer('preserve', ['budget' => 5]);
        $first = $importer->run();
        self::assertFalse($first['done']);
        self::assertSame(3, $first['next_step']);
        self::assertSame([1, 2], $first['steps_completed']);
        self::assertSame(77, $first['steps'][3]['cursor']);
        self::assertNotNull($this->steps[3]->calls[0]['budget']);

        $state = json_decode(json_encode($importer->state()), true);
        $second = $this->importer('preserve', ['budget' => 5, 'state' => $state])->run();
        self::assertTrue($second['done']);
        self::assertSame(3, $second['steps'][3]['counts']['objects_created'], 'counts of a continued step add up');
        self::assertCount(1, $this->steps[1]->calls, 'completed steps are not run again');
    }

    protected function tearDown(): void
    {
        $this->steps = [];
    }

    public function testStateRoundTrip(): void
    {
        $this->steps[2] = new expMcpDatasetStepsFakeStep(2, [['step' => 2, 'done' => false, 'counts' => [], 'warnings' => []]],
                                                       null, function (expMcpDatasetImportContext $c) {
            $c->allocator()->record('class', 100, 100, 'rc');
        });
        $importer = $this->importer();
        $importer->run();
        $state = $importer->state();
        self::assertSame([1], $state['completed']);
        self::assertSame(['class' => [100 => 100]], $state['allocator']['map']);
        self::assertSame(0, $state['step_state']['notification_watermark']);

        $this->steps[2] = new expMcpDatasetStepsFakeStep(2);
        $context = new expMcpDatasetImportContext('preserve', new expMcpDatasetIdAllocator('preserve'));
        $resumed = $this->importer('preserve', ['state' => json_decode(json_encode($state), true)], null, $context);
        self::assertSame(100, $context->allocator()->newId('class', 100));
        self::assertSame(100, $context->allocator()->idForRemoteId('class', 'rc'));
        self::assertTrue($resumed->run()['done']);

        $this->expectException(InvalidArgumentException::class);
        $this->importer('remap', ['state' => $state]);
    }

    public function testAStoredRunWithOtherStepsIsRefused(): void
    {
        $importer = $this->importer('preserve', ['steps' => [1]]);
        $state = $importer->state();
        $this->expectException(InvalidArgumentException::class);
        $this->importer('preserve', ['steps' => [1, 2], 'state' => $state]);
    }

    public function testAFailingStepStopsTheRunAndIsReported(): void
    {
        $this->steps[2] = new expMcpDatasetStepsFakeStep(2, [], new RuntimeException('class table locked'));
        $result = $this->importer()->run();
        self::assertFalse($result['done']);
        self::assertSame(2, $result['next_step']);
        self::assertSame('step-failed', $result['steps'][2]['warnings'][0]['code']);
        self::assertSame('class table locked', $result['steps'][2]['warnings'][0]['context']['error']);
        self::assertCount(0, $this->steps[3]->calls);
    }

    public function testMissingTestUsersOptionIsWarned(): void
    {
        $context = new expMcpDatasetImportContext('preserve', new expMcpDatasetIdAllocator('preserve'));
        $result = $this->importer('preserve', ['steps' => [6]], null, $context)->run();
        self::assertSame('testusers-not-passed', $result['warnings'][0]['code']);
    }

    public function testRemapAnswersMappingAndIniProposal(): void
    {
        $package = new expMcpDatasetStepsFakePackage(['ini_refs.json' => [
            'refs' => [['node_id' => 600, 'origin' => 'content.ini/NodeSettings/RootNode@site']], 'unresolved' => [],
        ]]);
        $this->steps[3] = new expMcpDatasetStepsFakeStep(3, [], null, function (expMcpDatasetImportContext $c) {
            $c->allocator()->record('node', 600, 60);
            $c->allocator()->record('object', 500, 58);
        });
        $result = $this->importer('remap', [], $package)->run();
        self::assertSame(['node' => [600 => 60], 'object' => [500 => 58]], $result['mapping']);
        self::assertStringContainsString("RootNode=60", $result['ini_override_proposal']);
        self::assertSame(1, $result['ini_override']['changed']);
    }

    public function testAuditLinePerStepAndPerCall(): void
    {
        $audit = new expMcpDatasetStepsFakeAudit();
        $this->importer('preserve', ['steps' => [1, 2], 'audit' => $audit, 'audit_details' => ['entry' => 'cli']])->run();
        self::assertSame(['dataset.import.start', 'dataset.import.step1', 'dataset.import.step2', 'dataset.import'],
                         array_column($audit->records, 'action'));
        self::assertSame('started', $audit->records[0]['details']['result']);
        self::assertSame('ok', $audit->records[3]['details']['result']);
        self::assertSame('cli', $audit->records[3]['details']['entry']);
        self::assertSame([1, 2], $audit->records[3]['details']['steps']);
    }

    public function testSetStepRefusesUnknownNumbersAndNonSteps(): void
    {
        $importer = $this->importer();
        try {
            $importer->setStep(9, new expMcpDatasetStepsFakeStep(9));
            self::fail('step 9 accepted');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('9', $e->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $importer->setStep(6, new stdClass());
    }
}
