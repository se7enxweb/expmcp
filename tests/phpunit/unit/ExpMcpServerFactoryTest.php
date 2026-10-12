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

    public function testInstructionsNameProfileAndWriteState(): void
    {
        [, , $server] = $this->build([], false, 'core');
        $answers      = ExpMcpTestSupport::exchange($server, [ExpMcpTestSupport::initialize(1, '2025-11-25')]);
        $instructions = (string) ($answers[1]['result']['instructions'] ?? '');
        self::assertStringContainsString('tool profile "core"', $instructions);
        self::assertStringContainsString('read-only', $instructions);
    }
}
