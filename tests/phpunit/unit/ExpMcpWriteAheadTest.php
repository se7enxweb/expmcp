<?php

declare(strict_types=1);

use Mcp\Server\Capability\Registry\ElementReference;
use Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Server\Capability\Registry\ToolReference;
use Mcp\Schema\Tool;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * A write tool call is recorded before it runs and refused when it cannot
 * be recorded; its outcome is recorded after it.
 */
final class ExpMcpWriteAheadTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
        if (!class_exists('expMcpPrincipal') || !class_exists(ToolReference::class)) {
            self::markTestSkipped('needs the MCP SDK');
        }
    }

    private static function reference(string $name): ToolReference
    {
        $tool = new Tool(name: $name, title: null, inputSchema: ['type' => 'object', 'properties' => new stdClass()], description: $name, annotations: null);
        return new ToolReference($tool, static fn () => null);
    }

    private static function store(): ExpMcpWriteAheadStore
    {
        $ini = new eZINI('expmcp.ini', ['Security' => ['WriteUserLogin' => 'mcp-writer']]);
        return new ExpMcpWriteAheadStore('site_a', $ini, null, static fn (): int => 1700000000, new expMcpRedactor());
    }

    /**
     * @param callable $tool fn( ExpMcpWriteAheadStore $store ): mixed, the tool's work
     * @return array{0: expMcpReferenceHandler, 1: object}
     */
    private function handler(ExpMcpWriteAheadStore $store, callable $tool, bool $require = true, ?callable $verify = null): array
    {
        $state = new stdClass();
        $state->runs = 0;
        $state->rowsSeenByTool = null;
        $state->log = new ExpMcpWriteAheadLogger();
        $inner = new class($state, $store, $tool) implements ReferenceHandlerInterface {
            public function __construct(private object $state, private ExpMcpWriteAheadStore $store, private $tool) {}
            public function handle(ElementReference $reference, array $arguments): mixed
            {
                $this->state->runs++;
                $this->state->rowsSeenByTool = $this->store->rows;
                return ($this->tool)($this->store);
            }
        };
        $handler = new expMcpReferenceHandler($state->log, $inner, $verify, null, $store, ['exp_content_write', 'ez_content_write'], $require);
        return [$handler, $state];
    }

    public function testStartedEntryPrecedesTheWrite(): void
    {
        $store = self::store();
        [$handler, $state] = $this->handler($store, static function (ExpMcpWriteAheadStore $s) {
            $s->noteAction('content_publish', ['object_id' => 5]);
            return ['ok' => true];
        });

        $result = $handler->handle(self::reference('exp_content_write'), ['action' => 'create']);

        self::assertFalse($result->isError);
        self::assertCount(1, $state->rowsSeenByTool, 'the started row exists before the tool runs');
        self::assertSame(expMcpAuditStore::PHASE_STARTED, $state->rowsSeenByTool[0]['phase']);
        self::assertCount(2, $store->rows);
        self::assertSame(expMcpAuditStore::PHASE_DONE, $store->rows[1]['phase']);
        self::assertSame('content_publish', $store->rows[1]['action']);
        self::assertSame($store->rows[0]['correlation'], $store->rows[1]['correlation']);
    }

    public function testWorkflowInstanceWriteToolIsAudited(): void
    {
        self::assertContains('exp_workflow_instance_write', expMcpToolTable::writeNames());
        self::assertNotContains('exp_workflow_instance', expMcpToolTable::writeNames());

        $store = self::store();
        $state = new stdClass();
        $state->runs = 0;
        $state->rowsSeenByTool = null;
        $inner = new class($state, $store) implements ReferenceHandlerInterface {
            public function __construct(private object $state, private ExpMcpWriteAheadStore $store) {}
            public function handle(ElementReference $reference, array $arguments): mixed
            {
                $this->state->runs++;
                $this->state->rowsSeenByTool = $this->store->rows;
                $this->store->noteAction('workflow.transition', ['instance' => 'u1', 'transition' => 't1', 'stage' => 's1']);
                return ['ok' => true];
            }
        };
        $handler = new expMcpReferenceHandler(new ExpMcpWriteAheadLogger(), $inner, null, null, $store, expMcpToolTable::writeNames(), true);

        $result = $handler->handle(self::reference('exp_workflow_instance_write'), ['action' => 'transition']);

        self::assertFalse($result->isError);
        self::assertCount(1, $state->rowsSeenByTool, 'the started row exists before the tool runs');
        self::assertSame('exp_workflow_instance_write', $state->rowsSeenByTool[0]['tool']);
        self::assertSame(expMcpAuditStore::PHASE_STARTED, $state->rowsSeenByTool[0]['phase']);
        self::assertSame('workflow.transition', $store->rows[1]['action']);
        self::assertSame(expMcpAuditStore::PHASE_DONE, $store->rows[1]['phase']);
    }

    public function testWorkflowInstanceWriteToolDoesNotRunWithoutAnAuditEntry(): void
    {
        $store = self::store();
        $store->failPhases = [expMcpAuditStore::PHASE_STARTED];
        $state = new stdClass();
        $state->runs = 0;
        $inner = new class($state) implements ReferenceHandlerInterface {
            public function __construct(private object $state) {}
            public function handle(ElementReference $reference, array $arguments): mixed
            {
                $this->state->runs++;
                return ['ok' => true];
            }
        };
        $handler = new expMcpReferenceHandler(new ExpMcpWriteAheadLogger(), $inner, null, null, $store, expMcpToolTable::writeNames(), true);

        $result = $handler->handle(self::reference('exp_workflow_instance_write'), ['action' => 'transition']);

        self::assertTrue($result->isError);
        self::assertStringContainsString('audit entry could not be written', $result->content[0]->text);
        self::assertSame(0, $state->runs, 'the engine is never reached');
    }

    public function testLegacyAliasOfAWriteToolIsRecorded(): void
    {
        $store = self::store();
        [$handler, $state] = $this->handler($store, static fn () => ['ok' => true]);

        $handler->handle(self::reference('ez_content_write'), []);

        self::assertSame(expMcpAuditStore::PHASE_STARTED, $state->rowsSeenByTool[0]['phase']);
        self::assertSame('ez_content_write', $state->rowsSeenByTool[0]['tool']);
    }

    public function testAuditTableMissingRefusesTheWrite(): void
    {
        $store = self::store();
        $store->failPhases = [expMcpAuditStore::PHASE_STARTED];
        [$handler, $state] = $this->handler($store, static fn () => ['ok' => true]);

        $result = $handler->handle(self::reference('exp_content_write'), []);

        self::assertTrue($result->isError);
        self::assertStringContainsString('audit entry could not be written', $result->content[0]->text);
        self::assertStringContainsString('ext:expmcp:schema --install', $result->content[0]->text);
        self::assertSame(0, $state->runs, 'the tool did not run');
        self::assertTrue($state->log->has('error', 'audit'));
    }

    public function testReadsAreNotAffected(): void
    {
        $store = self::store();
        $store->failPhases = [expMcpAuditStore::PHASE_STARTED, expMcpAuditStore::PHASE_DONE];
        [$handler, $state] = $this->handler($store, static fn () => ['ok' => true]);

        $result = $handler->handle(self::reference('exp_system_info'), []);

        self::assertFalse($result->isError);
        self::assertSame(1, $state->runs);
        self::assertSame([], $store->rows);
        self::assertSame(0, $store->attempts);
    }

    public function testRefusalSwitchedOffRunsTheWriteUnrecorded(): void
    {
        $store = self::store();
        $store->failPhases = [expMcpAuditStore::PHASE_STARTED];
        [$handler, $state] = $this->handler($store, static fn () => ['ok' => true], false);

        $result = $handler->handle(self::reference('exp_content_write'), []);

        self::assertFalse($result->isError);
        self::assertSame(1, $state->runs);
        self::assertTrue($state->log->has('error', 'audit'));
        self::assertSame([], $store->rows, 'no outcome row without a correlation');
    }

    public function testFailedWriteRecordsFailedPhase(): void
    {
        $store = self::store();
        [$handler] = $this->handler($store, static function () {
            throw new RuntimeException('Refused: no right to edit object 5.');
        });

        $result = $handler->handle(self::reference('exp_content_write'), []);

        self::assertTrue($result->isError);
        self::assertCount(2, $store->rows);
        self::assertSame(expMcpAuditStore::PHASE_FAILED, $store->rows[1]['phase']);
        self::assertStringContainsString('no right to edit object 5', $store->rows[1]['outcome']);
    }

    public function testErrorResultRecordsFailedPhase(): void
    {
        $store = self::store();
        [$handler] = $this->handler($store, static fn () => expMcpPresenter::failure(new RuntimeException('object 9 is locked')));

        $result = $handler->handle(self::reference('exp_content_write'), []);

        self::assertTrue($result->isError);
        self::assertSame(expMcpAuditStore::PHASE_FAILED, $store->rows[1]['phase']);
        self::assertStringContainsString('object 9 is locked', $store->rows[1]['outcome']);
    }

    public function testRevokedTokenRecordsARefusalAndDoesNotRunTheTool(): void
    {
        $store = self::store();
        [$handler, $state] = $this->handler($store, static fn () => ['ok' => true], true, static function (): never {
            throw new expMcpAuthException(expMcpAuthException::REVOKED, 'ab12cd34');
        });
        $token = new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'http', 14, 'admin', 1, 'ab12cd34', ['all'], null);

        $result = expMcpPrincipal::runWith($token, fn () => $handler->handle(self::reference('exp_content_write'), ['action' => 'create']));

        self::assertTrue($result->isError);
        self::assertSame(0, $state->runs, 'the tool did not run');
        self::assertCount(1, $store->rows);
        self::assertSame(expMcpAuditStore::PHASE_REFUSED, $store->rows[0]['phase']);
        self::assertSame('exp_content_write', $store->rows[0]['tool']);
        self::assertStringContainsString('revoked', $store->rows[0]['outcome']);
    }

    public function testRevokedTokenOnAReadToolWritesNoRow(): void
    {
        $store = self::store();
        [$handler] = $this->handler($store, static fn () => ['ok' => true], true, static function (): never {
            throw new expMcpAuthException(expMcpAuthException::REVOKED, 'ab12cd34');
        });
        $token = new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'http', 14, 'admin', 1, 'ab12cd34', ['all'], null);

        $result = expMcpPrincipal::runWith($token, fn () => $handler->handle(self::reference('exp_system_info'), []));

        self::assertTrue($result->isError);
        self::assertSame([], $store->rows);
    }

    public function testCallerThatMayNotWriteIsRefusedAndRecorded(): void
    {
        $store = self::store();
        [$handler, $state] = $this->handler($store, static fn () => ['ok' => true]);
        $handler->setWriteCheck(static fn (?expMcpPrincipal $p): bool => false);

        $result = $handler->handle(self::reference('exp_content_write'), []);

        self::assertTrue($result->isError);
        self::assertSame(0, $state->runs);
        self::assertSame(expMcpAuditStore::PHASE_REFUSED, $store->rows[0]['phase']);
        self::assertStringContainsString('caller may not write', $store->rows[0]['outcome']);
    }

    public function testUnwrittenOutcomeStillReturnsTheResult(): void
    {
        $store = self::store();
        $store->failPhases = [expMcpAuditStore::PHASE_DONE];
        [$handler, $state] = $this->handler($store, static fn () => ['ok' => true]);

        $result = $handler->handle(self::reference('exp_content_write'), []);

        self::assertFalse($result->isError);
        self::assertStringContainsString('"ok":true', $result->content[0]->text);
        self::assertCount(1, $store->rows);
        self::assertTrue($state->log->has('error', 'AUDIT-UNWRITTEN ' . $store->rows[0]['correlation'] . ' exp_content_write'));
    }
}

final class ExpMcpWriteAheadStore extends expMcpAuditStore
{
    public array $rows = [];
    /** @var string[] phases whose insert fails */
    public array $failPhases = [];
    public int $attempts = 0;

    protected function insertRow(array $row): void
    {
        $this->attempts++;
        if (in_array($row['phase'], $this->failPhases, true)) {
            throw new RuntimeException('table missing');
        }
        $this->rows[] = $row;
    }

    protected function writeAccountId(): int
    {
        return 14;
    }
}

final class ExpMcpWriteAheadLogger extends Psr\Log\AbstractLogger
{
    /** @var array<int, array{0: string, 1: string}> */
    public array $lines = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->lines[] = [(string)$level, (string)$message];
    }

    public function has(string $level, string $needle): bool
    {
        foreach ($this->lines as [$l, $m]) {
            if ($l === $level && stripos($m, $needle) !== false) {
                return true;
            }
        }
        return false;
    }
}
