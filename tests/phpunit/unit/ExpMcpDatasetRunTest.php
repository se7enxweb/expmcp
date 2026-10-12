<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/classes/dataset/expmcpdatasetrun.php';

final class ExpMcpDatasetRunTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/expmcp-run-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (expMcpDatasetRun::listRuns($this->base) as $r) {
            expMcpDatasetRun::open($this->base, $r['run_id'])->delete();
        }
        foreach (glob($this->base . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->base);
    }

    public function testRunIdIsRandomHexAndDirectoryExists(): void
    {
        $a = expMcpDatasetRun::create($this->base, 'export', ['rule' => 'demo']);
        $b = expMcpDatasetRun::create($this->base, 'export');
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $a->runId());
        self::assertNotSame($a->runId(), $b->runId());
        self::assertDirectoryExists($a->dir());
        self::assertFileExists($a->path('state.json'));
    }

    public function testStateRoundTrips(): void
    {
        $run = expMcpDatasetRun::create($this->base, 'import', ['mode' => 'preserve', 'steps' => [1, 2]]);
        $run->setPhase('tree');
        $run->setCursor('tree', ['offset' => 120, 'file' => 'nodes.jsonl']);
        $run->increment('objects', 50);
        $run->increment('objects', 25);
        $run->save();

        $again = expMcpDatasetRun::open($this->base, $run->runId());
        self::assertSame('import', $again->kind());
        self::assertSame('tree', $again->phase());
        self::assertSame(['offset' => 120, 'file' => 'nodes.jsonl'], $again->cursor('tree'));
        self::assertNull($again->cursor('meta'));
        self::assertSame(75, $again->counter('objects'));
        self::assertSame('preserve', $again->param('mode'));
        self::assertSame([1, 2], $again->param('steps'));
        self::assertFalse($again->isDone());
        $again->markDone();
        self::assertTrue(expMcpDatasetRun::open($this->base, $run->runId())->isDone());
    }

    public function testOpenRefusesIdsThatAreNotRunIds(): void
    {
        foreach (['../x', '', 'ZZZZZZZZZZZZZZZZ', str_repeat('a', 15)] as $bad) {
            try {
                expMcpDatasetRun::open($this->base, $bad);
                self::fail("accepted '{$bad}'");
            } catch (RuntimeException $e) {
                self::assertStringContainsString('16 hexadecimal', $e->getMessage());
            }
        }
        $this->expectException(RuntimeException::class);
        expMcpDatasetRun::open($this->base, '0123456789abcdef');
    }

    public function testPathStaysInsideTheRun(): void
    {
        $run = expMcpDatasetRun::create($this->base, 'export');
        self::assertSame($run->dir() . '/objects/1.json', $run->path('objects/1.json'));
        $this->expectException(InvalidArgumentException::class);
        $run->path('../other');
    }

    public function testLockExcludesASecondHolderAndIsReleased(): void
    {
        $run = expMcpDatasetRun::create($this->base, 'export');
        $run->lock('db:site');
        self::assertTrue($run->isLocked());

        $same = expMcpDatasetRun::open($this->base, $run->runId());
        try {
            $same->lock();
            self::fail('the run lock was taken twice');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('already being processed', $e->getMessage());
        }

        $other = expMcpDatasetRun::create($this->base, 'import');
        try {
            $other->lock('db:site');
            self::fail('the target lock was taken twice');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('same target', $e->getMessage());
            self::assertFalse($other->isLocked());
        }
        $other->lock('db:other');
        $other->unlock();

        $run->unlock();
        $other->lock('db:site');
        self::assertTrue($other->isLocked());
    }

    public function testTimeBudget(): void
    {
        $run  = expMcpDatasetRun::create($this->base, 'export');
        $time = 100.0;
        $run->setClock(static function () use (&$time) { return $time; });
        self::assertSame(INF, $run->budgetLeft());
        self::assertFalse($run->budgetExceeded());
        $run->startBudget(20);
        $time = 115.0;
        self::assertEqualsWithDelta(5.0, $run->budgetLeft(), 0.001);
        self::assertFalse($run->budgetExceeded());
        $time = 120.0;
        self::assertTrue($run->budgetExceeded());
        $time = 500.0;
        self::assertSame(0.0, $run->budgetLeft());
    }

    public function testListRunsNewestFirstAndDelete(): void
    {
        $a = expMcpDatasetRun::create($this->base, 'export');
        $b = expMcpDatasetRun::create($this->base, 'import');
        $b->markDone();
        $runs = expMcpDatasetRun::listRuns($this->base);
        self::assertCount(2, $runs);
        self::assertEqualsCanonicalizing([$a->runId(), $b->runId()], array_column($runs, 'run_id'));
        $done = array_values(array_filter($runs, static fn($r) => $r['run_id'] === $b->runId()))[0];
        self::assertTrue($done['done']);
        $a->delete();
        self::assertDirectoryDoesNotExist($a->dir());
        self::assertCount(1, expMcpDatasetRun::listRuns($this->base));
    }

    public function testInvalidKindIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        expMcpDatasetRun::create($this->base, 'sideways');
    }
}
