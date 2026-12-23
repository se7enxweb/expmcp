<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * The server as the factory builds it -- without a kernel and without a
 * transport: which tools it registers, with which annotations, and how an
 * answer leaves it (compact JSON, isError, size limit).
 */
final class ExpMcpServerFactoryTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
        if (!class_exists('expMcpServerFactory', false)) {
            self::markTestSkipped('mcp/sdk is not loadable here');
        }
    }

    private function build(array $override = [], bool $writeFlag = false, ?string $profile = null): array
    {
        $ini      = ExpMcpTestSupport::ini($override + ['Security' => ['AllowedSiteAccesses' => ['sa']]]);
        $security = new expMcpSecurity($ini, $writeFlag, 'stdio');
        $factory  = new expMcpServerFactory($ini, new Psr\Log\NullLogger(), $security, 'sa', $profile);
        $server   = $factory->build();
        $tools    = [];
        foreach ($factory->registry()->getTools()->references as $name => $tool) {
            $tools[$name] = json_decode(json_encode($tool, JSON_THROW_ON_ERROR), true);
        }

        return [$factory, $tools, $server];
    }

    public function testReadOnlyServerRegistersNoWriteToolAndSaysWhy(): void
    {
        [$factory, $tools] = $this->build([], false, 'all');

        foreach (expMcpToolTable::writeNames() as $name) {
            self::assertArrayNotHasKey($name, $tools);
            self::assertStringStartsWith('write gate closed', $factory->toolReport()['not_registered'][$name] ?? '');
        }
        self::assertArrayHasKey('exp_trash', $tools);
        self::assertArrayNotHasKey('ez_trash', $tools, 'LegacyToolNames is off by default');
    }

    public function testOpenWriteGateRegistersTheWriteToolsWithAnnotations(): void
    {
        [$factory, $tools] = $this->build(['Security' => ['AllowedSiteAccesses' => ['sa'], 'AllowWrite' => 'true', 'WriteUserLogin' => 'w']], true, 'all');

        self::assertArrayHasKey('exp_trash_write', $tools);
        self::assertArrayHasKey('exp_content_write', $tools);
        foreach ($tools as $name => $tool) {
            if (!expMcpToolTable::has($name)) {
                continue;
            }
            self::assertSame(expMcpToolTable::annotations($name), $tool['annotations'] ?? null, "{$name}: annotations");
            self::assertSame(
                json_encode(expMcpToolTable::schema($name, 25, 200)),
                json_encode(json_decode(json_encode($factory->registry()->getTool($name)->tool))->inputSchema),
                "{$name}: the schema sent is the table's"
            );
        }
    }

    /**
     * mcp/sdk 0.9 validates a tool's structuredContent against its
     * outputSchema and turns a mismatch into an error result. No expmcp tool
     * declares one; whoever adds one must make every result match it.
     */
    public function testNoToolDeclaresAnOutputSchema(): void
    {
        [, $tools] = $this->build(['Security' => ['AllowedSiteAccesses' => ['sa'], 'AllowWrite' => 'true', 'WriteUserLogin' => 'w']], true, 'all');

        self::assertNotEmpty($tools);
        foreach ($tools as $name => $tool) {
            self::assertArrayNotHasKey('outputSchema', $tool['tool'] ?? $tool, "{$name} declares an outputSchema");
        }
        // generated service tools are built from the service catalog at run time
        foreach (glob(dirname(__DIR__, 3) . '/classes/{,*/}*.php', GLOB_BRACE) ?: [] as $file) {
            self::assertStringNotContainsString('outputSchema', (string)file_get_contents($file), basename($file));
        }
    }

    public function testToolsWhosePartIsMissingAreNotRegistered(): void
    {
        [$factory, $tools] = $this->build([], false, 'all');
        foreach (['exp_access_check', 'exp_audit', 'exp_content_job', 'exp_service'] as $name) {
            $missing = expMcpToolTable::missingFeature($name);
            if ($missing === null) {
                continue;
            }
            self::assertArrayNotHasKey($name, $tools);
            self::assertSame($missing, $factory->toolReport()['not_registered'][$name]);
        }
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testWorkflowInstanceToolsAreNotRegisteredWithoutExpworkflow(): void
    {
        // The extension is not active for this siteaccess (this process only).
        if (!class_exists('eZExtension', false)) {
            require dirname(__DIR__) . '/stubs/EzExtensionNoneActive.php';
        }
        $open = ['Security' => ['AllowedSiteAccesses' => ['sa'], 'AllowWrite' => 'true', 'WriteUserLogin' => 'w']];
        [$factory, $tools] = $this->build($open, true, 'all');
        foreach (['exp_workflow_instance', 'exp_workflow_instance_write'] as $name) {
            self::assertArrayNotHasKey($name, $tools);
            $missing = expMcpToolTable::missingFeature($name);
            self::assertNotNull($missing);
            self::assertStringContainsString('the extension expworkflow', $missing);
            self::assertSame($missing, $factory->toolReport()['not_registered'][$name]);
        }
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testWorkflowInstanceWriteToolNeedsTheGate(): void
    {
        // The part is provided here, in this process only.
        if (!class_exists('expWorkflowEngine')) {
            require dirname(__DIR__) . '/stubs/ExpWorkflowEngineStub.php';
        }
        [$factory, $tools] = $this->build([], false, 'all');

        self::assertArrayHasKey('exp_workflow_instance', $tools);
        self::assertArrayNotHasKey('exp_workflow_instance_write', $tools);
        self::assertStringStartsWith('write gate closed', $factory->toolReport()['not_registered']['exp_workflow_instance_write'] ?? '');
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testWorkflowInstanceWriteToolIsInTheAuditedWriteSet(): void
    {
        if (!class_exists('expWorkflowEngine')) {
            require dirname(__DIR__) . '/stubs/ExpWorkflowEngineStub.php';
        }
        $open = ['Security' => ['AllowedSiteAccesses' => ['sa'], 'AllowWrite' => 'true', 'WriteUserLogin' => 'w']];
        [$factory, $tools] = $this->build($open, true, 'all');

        self::assertArrayHasKey('exp_workflow_instance_write', $tools);
        self::assertContains('exp_workflow_instance_write', $factory->writeToolNames());
        self::assertNotContains('exp_workflow_instance', $factory->writeToolNames());
    }

    public function testLegacyAliasesOfWriteToolsAreInTheWriteSet(): void
    {
        $open = ['Security' => ['AllowedSiteAccesses' => ['sa'], 'AllowWrite' => 'true', 'WriteUserLogin' => 'w'],
                 'Compatibility' => ['LegacyToolNames' => 'enabled']];
        [$factory, $tools] = $this->build($open, true, 'all');

        $aliases = [];
        foreach (expMcpToolTable::writeNames() as $name) {
            $legacy = expMcpToolSelection::legacyName($name);
            if ($legacy !== null && isset($tools[$legacy])) {
                $aliases[] = $legacy;
            }
        }
        self::assertNotSame([], $aliases, 'at least one write tool has a legacy alias');
        foreach ($aliases as $legacy) {
            self::assertContains($legacy, $factory->writeToolNames(), "{$legacy} counts as a write tool");
        }
        self::assertContains('ez_content_write', $factory->writeToolNames(), 'the alias goes through the audited write path');
        self::assertNotContains('ez_system_info', $factory->writeToolNames());
    }

    public function testWriteSetIsRebuiltByEachBuild(): void
    {
        [$factory] = $this->build([], false, 'all');
        $first = $factory->writeToolNames();
        $factory->build();
        self::assertSame($first, $factory->writeToolNames());
    }

    public function testLegacyAliasesWhenEnabled(): void
    {
        [, $tools] = $this->build(['Compatibility' => ['LegacyToolNames' => 'enabled']], false, 'all');
        self::assertArrayHasKey('ez_trash', $tools);
        self::assertArrayNotHasKey('ez_trash_write', $tools);
        self::assertStringStartsWith('Deprecated', $tools['ez_trash']['description']);
        self::assertSame($tools['exp_trash']['inputSchema'], $tools['ez_trash']['inputSchema']);
    }

    public function testToolTitleIsTheAnnotationTitle(): void
    {
        [, $tools] = $this->build([], false, 'all');
        foreach ($tools as $name => $tool) {
            self::assertSame(expMcpToolTable::annotations($name)['title'], $tool['title'] ?? null, "{$name}: title");
        }
    }

    public function testToolCallsRunThroughTheReferenceHandler(): void
    {
        // The SDK's own reference handler would answer a throwing tool with a
        // JSON-RPC error; through expMcpReferenceHandler it is an isError result.
        [, , $server] = $this->build();
        $answers = ExpMcpTestSupport::exchange($server, [
            ExpMcpTestSupport::initialize(1, '2025-11-25'),
            ExpMcpTestSupport::call(2, 'exp_ini_resolve', ['file' => 'site.ini', 'siteaccess' => 'elsewhere']),
        ]);
        self::assertTrue($answers[2]['result']['isError']);
        $payload = json_decode($answers[2]['result']['content'][0]['text'], true);
        self::assertIsArray($payload, 'a failure is JSON like any other answer');
        self::assertSame(['error'], array_keys($payload));
        self::assertFalse(class_exists('expMcpDispatcher'), 'the reflection-installed dispatcher of 0.3.x is gone');
    }

    public function testSessionTtlDependsOnTheTransport(): void
    {
        $ini = ExpMcpTestSupport::ini(['Security' => ['AllowedSiteAccesses' => ['sa']]]);
        $ttl = static fn(string $transport, eZINI $ini): int
            => (new expMcpServerFactory($ini, new Psr\Log\NullLogger(), new expMcpSecurity($ini, false, $transport), 'sa'))->sessionTtl();

        self::assertSame(2592000, $ttl('stdio', $ini));
        self::assertSame(3600, $ttl('http', $ini));
        self::assertSame(600, $ttl('http', ExpMcpTestSupport::ini(['TransportSettings' => ['HttpSessionTtlSeconds' => '600']])));
        self::assertSame(60, $ttl('http', ExpMcpTestSupport::ini(['TransportSettings' => ['HttpSessionTtlSeconds' => '5']])));
    }

    public function testErrorRule(): void
    {
        self::assertTrue(expMcpPresenter::isErrorResult(['error' => 'No such class.', 'hint' => 'list them']));
        self::assertFalse(expMcpPresenter::isErrorResult(['error' => '']));
        self::assertFalse(expMcpPresenter::isErrorResult(['error' => null, 'items' => []]));
        self::assertFalse(expMcpPresenter::isErrorResult(['performed' => true, 'error' => 'one batch failed']));
        self::assertFalse(expMcpPresenter::isErrorResult(['job_id' => 'x', 'state' => 'failed', 'error' => 'disk full']));
        self::assertFalse(expMcpPresenter::isErrorResult(['items' => [['error' => 'row level']]]));
        self::assertTrue(expMcpPresenter::isErrorResult(['performed' => false, 'error' => 'Refused: the write account itself.']));
        // A lookup that found nothing but says why is an error, "found" or not.
        self::assertTrue(expMcpPresenter::isErrorResult(['found' => false, 'error' => 'No such alias.']));
        // A confirmation request is data: no "error" key.
        self::assertFalse(expMcpPresenter::isErrorResult(['performed' => false, 'confirmation_required' => true,
                                                           'message' => 'Repeat the call with "confirm": true.']));
    }

    public function testPresentIsCompactAndMarksErrors(): void
    {
        $ok = expMcpPresenter::present(['path' => 'a/b', 'name' => 'Grüße'], 0);
        self::assertSame('{"path":"a/b","name":"Grüße"}', $ok->content[0]->text);
        self::assertFalse($ok->isError);
        self::assertNull($ok->structuredContent);

        $error = expMcpPresenter::present(['error' => 'Nope.', 'hint' => 'Try x.'], 0);
        self::assertSame('{"error":"Nope.","hint":"Try x."}', $error->content[0]->text);
        self::assertTrue($error->isError);

        $confirm = expMcpPresenter::present(['performed' => false, 'confirmation_required' => true, 'message' => 'Repeat with "confirm": true.'], 0);
        self::assertFalse($confirm->isError, 'a confirmation request is data');
        self::assertTrue(json_decode($confirm->content[0]->text, true)['confirmation_required']);
    }

    public function testNoteKeepsTheAnswerFirstAndTheErrorFlag(): void
    {
        $noted = expMcpPresenter::withNote(expMcpPresenter::present(['error' => 'Nope.'], 0), 'Deprecated tool name.');
        self::assertCount(2, $noted->content);
        self::assertSame('{"error":"Nope."}', $noted->content[0]->text);
        self::assertSame('Deprecated tool name.', $noted->content[1]->text);
        self::assertTrue($noted->isError);
    }

    public function testFailureIsAnErrorWithTheMessage(): void
    {
        $failure = expMcpPresenter::failure(new RuntimeException('Siteaccess x is not permitted.'));
        self::assertTrue($failure->isError);
        self::assertSame('{"error":"Siteaccess x is not permitted."}', $failure->content[0]->text);
    }

    public function testServiceToolHandlerPassesValuesInParameterOrder(): void
    {
        $seen    = null;
        $handler = new expMcpServiceToolHandler(static function (array $values) use (&$seen) {
            $seen = $values;
            return ['error' => 'refused'];
        }, ['node_id', 'language', 'post']);
        $gateway = new Mcp\Server\ClientGateway(new Mcp\Server\Session\Session(new Mcp\Server\Session\InMemorySessionStore()));

        $result = $handler->execute(['post' => ['a' => 1], 'node_id' => 2, 'unknown' => 'x'], $gateway);

        self::assertSame([2, null, ['a' => 1]], $seen);
        self::assertTrue($result->isError);
        self::assertSame('{"error":"refused"}', $result->content[0]->text);
    }

    public function testLargeAnswerKeepsRowsThatFit(): void
    {
        $rows   = array_fill(0, 500, ['name' => str_repeat('x', 100)]);
        $text   = expMcpPresenter::encode(['total' => 500, 'items' => $rows], 5000);
        $answer = json_decode($text, true);

        self::assertLessThanOrEqual(5000, strlen($text));
        self::assertSame(500, $answer['total']);
        self::assertGreaterThan(0, count($answer['items']));
        self::assertSame(count($answer['items']), $answer['response_truncated']['returned']);
        self::assertSame(500, $answer['response_truncated']['of']);
        self::assertSame('items', $answer['response_truncated']['list']);
    }

    public function testCutPageSaysHowToContinue(): void
    {
        $rows   = array_fill(0, 200, ['name' => str_repeat('x', 100)]);
        $text   = expMcpPresenter::encode(['total' => 900, 'offset' => 100, 'returned' => 200, 'has_more' => false, 'items' => $rows], 5000);
        $answer = json_decode($text, true);

        $kept = count($answer['items']);
        self::assertLessThanOrEqual(5000, strlen($text));
        self::assertGreaterThan(0, $kept);
        self::assertLessThan(200, $kept);
        self::assertSame(900, $answer['total']);
        self::assertSame(100, $answer['offset']);
        self::assertSame($kept, $answer['returned']);
        self::assertTrue($answer['has_more']);
        self::assertSame(100 + $kept, $answer['response_truncated']['next_offset']);
        self::assertStringContainsString('offset=' . (100 + $kept), $answer['response_truncated']['hint']);
        self::assertStringContainsString('offset/limit to page', $answer['response_truncated']['hint']);
    }

    public function testCutNestedPageAdjustsItsOwnContainer(): void
    {
        $rows   = array_fill(0, 200, ['name' => str_repeat('x', 100)]);
        $text   = expMcpPresenter::encode(['query' => 'q', 'result' => ['returned' => 200, 'has_more' => false, 'rows' => $rows]], 5000);
        $answer = json_decode($text, true);

        self::assertSame(count($answer['result']['rows']), $answer['result']['returned']);
        self::assertTrue($answer['result']['has_more']);
        self::assertArrayNotHasKey('returned', $answer);
        self::assertArrayNotHasKey('next_offset', $answer['response_truncated']);
    }

    public function testCutListThatIsNoPageKeepsTheRest(): void
    {
        $rows   = array_fill(0, 200, ['name' => str_repeat('x', 100)]);
        $answer = json_decode(expMcpPresenter::encode(['name' => 'n', 'attributes' => $rows], 5000), true);

        self::assertArrayNotHasKey('has_more', $answer);
        self::assertArrayNotHasKey('returned', $answer);
    }

    public function testLargeAnswerWithoutListIsWrapped(): void
    {
        $text   = expMcpPresenter::encode(['body' => str_repeat('ä', 10000)], 4000);
        $answer = json_decode($text, true);

        self::assertIsArray($answer);
        self::assertLessThanOrEqual(4000, strlen($text));
        self::assertArrayHasKey('response_truncated', $answer);
        self::assertNotSame('', $answer['partial']);
    }

    /** Server on the given transport with both write switches on; the tool names it lists and the call answers per principal. */
    private function writeAccess(string $transport, ?expMcpPrincipal $principal): array
    {
        $ini      = ExpMcpTestSupport::ini(['Security' => ['AllowedSiteAccesses' => ['sa'], 'AllowWrite' => 'true', 'AllowHttpWrite' => 'true', 'WriteUserLogin' => 'w']]);
        $security = new expMcpSecurity($ini, $transport === 'stdio', $transport);
        $factory  = new expMcpServerFactory($ini, new Psr\Log\NullLogger(), $security, 'sa', 'all');
        $server   = $factory->build();
        $property = new ReflectionProperty(expMcpPrincipal::class, 'current');
        $property->setValue(null, $principal);
        try {
            $answers = ExpMcpTestSupport::exchange($server, [
                ExpMcpTestSupport::initialize(1, '2025-11-25'),
                ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => new stdClass()],
                ExpMcpTestSupport::call(3, 'exp_trash_write'),
            ]);
        } finally {
            $property->setValue(null, null);
        }
        $listed = array_column($answers[2]['result']['tools'] ?? [], 'name');

        return [in_array('exp_trash_write', $listed, true), $answers[3]];
    }

    public function testWriteToolsOverHttpAreForTokenPrincipalsOnly(): void
    {
        $token  = new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'http', 14, 'admin', 1, 'ab12cd34');
        $shared = new expMcpPrincipal(expMcpPrincipal::KIND_SHARED, 'http');

        [$listed] = $this->writeAccess('http', $token);
        self::assertTrue($listed, 'a token principal lists the write tool');

        foreach (['shared principal' => $shared, 'no principal' => null] as $label => $principal) {
            [$listed, $answer] = $this->writeAccess('http', $principal);
            self::assertFalse($listed, $label . ' does not list the write tool');
            self::assertArrayHasKey('error', $answer, $label . ' cannot call the write tool');
        }
    }

    public function testWriteToolsOverStdioStayOpenToEveryCaller(): void
    {
        foreach ([null, new expMcpPrincipal(expMcpPrincipal::KIND_LEGACY, 'stdio')] as $principal) {
            [$listed] = $this->writeAccess('stdio', $principal);
            self::assertTrue($listed);
        }
    }

    public function testInstructionsNameProfileAndWriteState(): void
    {
        [, , $server] = $this->build([], false, 'core');
        $answers      = ExpMcpTestSupport::exchange($server, [ExpMcpTestSupport::initialize(1, '2025-11-25')]);
        $instructions = (string) ($answers[1]['result']['instructions'] ?? '');
        self::assertStringContainsString('tool profile "core"', $instructions);
        self::assertStringContainsString('read-only', $instructions);
    }

    /** @return array{0: object, 1: expMcpServerFactory} a logger that keeps its lines, and a write-enabled factory */
    private function factoryWithProbe(?array $missing, string $require): array
    {
        $logger = new class extends Psr\Log\AbstractLogger {
            public array $lines = [];
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = [$level, (string)$message];
            }
        };
        $ini = ExpMcpTestSupport::ini([
            'Security' => ['AllowedSiteAccesses' => ['sa'], 'AllowWrite' => 'true', 'WriteUserLogin' => 'w'],
            'Audit'    => ['RequireAuditStore' => $require],
        ]);
        $factory = new expMcpServerFactory($ini, $logger, new expMcpSecurity($ini, true, 'stdio'), 'sa', 'all',
            static fn(): ?array => $missing);

        return [$logger, $factory];
    }

    private static function linesAt(object $logger, string $level, string $needle): array
    {
        return array_filter($logger->lines, static fn(array $l): bool => $l[0] === $level && str_contains($l[1], $needle));
    }

    public function testMissingAuditStoreWithWriteToolsLogsAnErrorAndStillBuilds(): void
    {
        [$logger, $factory] = $this->factoryWithProbe(['expmcp_audit'], 'true');

        self::assertInstanceOf(Mcp\Server\Server::class, $factory->build());
        self::assertNotEmpty(self::linesAt($logger, 'error', 'audit store missing'));
        self::assertArrayHasKey('exp_trash_write', $factory->registry()->getTools()->references);
    }

    public function testMissingAuditStoreNotRequiredLogsAWarning(): void
    {
        [$logger, $factory] = $this->factoryWithProbe(['expmcp_audit'], 'false');

        $factory->build();
        self::assertEmpty(self::linesAt($logger, 'error', 'audit store missing'));
        self::assertNotEmpty(self::linesAt($logger, 'warning', 'unrecorded'));
    }

    public function testPresentAuditStoreLogsNothingAboutIt(): void
    {
        [$logger, $factory] = $this->factoryWithProbe([], 'true');

        $factory->build();
        self::assertEmpty(self::linesAt($logger, 'error', 'audit store'));
    }

    public function testUnknownAuditStoreLogsAWarningAndStillBuilds(): void
    {
        [$logger, $factory] = $this->factoryWithProbe(null, 'true');

        self::assertInstanceOf(Mcp\Server\Server::class, $factory->build());
        self::assertNotEmpty(self::linesAt($logger, 'warning', 'audit store not checked'));
        self::assertEmpty(self::linesAt($logger, 'error', 'audit store'));
    }

    public function testReadOnlyServerDoesNotProbeTheAuditStore(): void
    {
        $ini     = ExpMcpTestSupport::ini(['Security' => ['AllowedSiteAccesses' => ['sa']]]);
        $factory = new expMcpServerFactory($ini, new Psr\Log\NullLogger(), new expMcpSecurity($ini, false, 'stdio'), 'sa', 'all',
            static function (): array { self::fail('the probe must not run on a read-only server'); });

        self::assertInstanceOf(Mcp\Server\Server::class, $factory->build());
    }
}
