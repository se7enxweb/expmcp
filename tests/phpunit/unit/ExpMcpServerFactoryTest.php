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
            self::markTestSkipped('php-mcp/server is not loadable here');
        }
    }

    private function build(array $override = [], bool $writeFlag = false, ?string $profile = null): array
    {
        $ini      = ExpMcpTestSupport::ini($override + ['Security' => ['AllowedSiteAccesses' => ['sa']]]);
        $security = new expMcpSecurity($ini, $writeFlag, 'stdio');
        $factory  = new expMcpServerFactory($ini, new Psr\Log\NullLogger(), $security, 'sa', $profile);
        $server   = $factory->build();
        $tools    = [];
        foreach ($server->getRegistry()->getTools() as $name => $tool) {
            $tools[$name] = $tool->toArray();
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
        [, $tools] = $this->build(['Security' => ['AllowedSiteAccesses' => ['sa'], 'AllowWrite' => 'true', 'WriteUserLogin' => 'w']], true, 'all');

        self::assertArrayHasKey('exp_trash_write', $tools);
        self::assertArrayHasKey('exp_content_write', $tools);
        foreach ($tools as $name => $tool) {
            if (!expMcpToolTable::has($name)) {
                continue;
            }
            self::assertSame(expMcpToolTable::annotations($name), $tool['annotations'] ?? null, "{$name}: annotations");
            self::assertSame(
                json_encode(expMcpToolTable::schema($name, 25, 200)),
                json_encode($tool['inputSchema']),
                "{$name}: the registered schema is the table's"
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

    public function testDispatcherIsInstalled(): void
    {
        [, , $server] = $this->build();
        $property = new ReflectionProperty(PhpMcp\Server\Protocol::class, 'dispatcher');
        // A declared property of Protocol, not one install() made up.
        self::assertSame(PhpMcp\Server\Protocol::class, $property->getDeclaringClass()->getName());
        self::assertInstanceOf(expMcpDispatcher::class, $property->getValue($server->getProtocol()));
    }

    public function testInstallFailsClosedWhenTheSdkLacksTheProperty(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ExpMcpFakeProtocol::$dispatcher');
        expMcpDispatcher::sdkProperty(ExpMcpFakeProtocol::class, 'dispatcher');
    }

    public function testInstallDoesNotAcceptADynamicProperty(): void
    {
        $fake = new ExpMcpFakeProtocol();
        $fake->{'dispatcher'} = 'set at run time';
        $this->expectException(RuntimeException::class);
        expMcpDispatcher::sdkProperty(ExpMcpFakeProtocol::class, 'dispatcher');
    }

    public function testInstallFindsTheSdkProperties(): void
    {
        self::assertSame('dispatcher', expMcpDispatcher::sdkProperty(PhpMcp\Server\Protocol::class, 'dispatcher')->getName());
        self::assertSame('subscriptionManager', expMcpDispatcher::sdkProperty(PhpMcp\Server\Protocol::class, 'subscriptionManager')->getName());
    }

    public function testErrorRule(): void
    {
        self::assertTrue(expMcpDispatcher::isErrorResult(['error' => 'No such class.', 'hint' => 'list them']));
        self::assertFalse(expMcpDispatcher::isErrorResult(['error' => '']));
        self::assertFalse(expMcpDispatcher::isErrorResult(['error' => null, 'items' => []]));
        self::assertFalse(expMcpDispatcher::isErrorResult(['performed' => true, 'error' => 'one batch failed']));
        self::assertFalse(expMcpDispatcher::isErrorResult(['job_id' => 'x', 'state' => 'failed', 'error' => 'disk full']));
        self::assertFalse(expMcpDispatcher::isErrorResult(['items' => [['error' => 'row level']]]));
        self::assertTrue(expMcpDispatcher::isErrorResult(['performed' => false, 'error' => 'Refused: the write account itself.']));
        // A lookup that found nothing but says why is an error, "found" or not.
        self::assertTrue(expMcpDispatcher::isErrorResult(['found' => false, 'error' => 'No such alias.']));
        // A confirmation request is data: no "error" key.
        self::assertFalse(expMcpDispatcher::isErrorResult(['performed' => false, 'confirmation_required' => true,
                                                           'message' => 'Repeat the call with "confirm": true.']));
    }

    public function testPresentIsCompactAndMarksErrors(): void
    {
        $ok = expMcpDispatcher::present(['path' => 'a/b', 'name' => 'Grüße'], 0);
        self::assertSame('{"path":"a/b","name":"Grüße"}', $ok[0]->text);
        self::assertFalse(expMcpDispatcher::marksError($ok[0]));

        $error = expMcpDispatcher::present(['error' => 'Nope.', 'hint' => 'Try x.'], 0);
        self::assertSame('{"error":"Nope.","hint":"Try x."}', $error[0]->text);
        self::assertTrue(expMcpDispatcher::marksError($error[0]));
    }

    public function testLargeAnswerKeepsRowsThatFit(): void
    {
        $rows   = array_fill(0, 500, ['name' => str_repeat('x', 100)]);
        $text   = expMcpDispatcher::encode(['total' => 500, 'items' => $rows], 5000);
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
        $text   = expMcpDispatcher::encode(['total' => 900, 'offset' => 100, 'returned' => 200, 'has_more' => false, 'items' => $rows], 5000);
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
        $text   = expMcpDispatcher::encode(['query' => 'q', 'result' => ['returned' => 200, 'has_more' => false, 'rows' => $rows]], 5000);
        $answer = json_decode($text, true);

        self::assertSame(count($answer['result']['rows']), $answer['result']['returned']);
        self::assertTrue($answer['result']['has_more']);
        self::assertArrayNotHasKey('returned', $answer);
        self::assertArrayNotHasKey('next_offset', $answer['response_truncated']);
    }

    public function testCutListThatIsNoPageKeepsTheRest(): void
    {
        $rows   = array_fill(0, 200, ['name' => str_repeat('x', 100)]);
        $answer = json_decode(expMcpDispatcher::encode(['name' => 'n', 'attributes' => $rows], 5000), true);

        self::assertArrayNotHasKey('has_more', $answer);
        self::assertArrayNotHasKey('returned', $answer);
    }

    public function testLargeAnswerWithoutListIsWrapped(): void
    {
        $text   = expMcpDispatcher::encode(['body' => str_repeat('ä', 10000)], 4000);
        $answer = json_decode($text, true);

        self::assertIsArray($answer);
        self::assertLessThanOrEqual(4000, strlen($text));
        self::assertArrayHasKey('response_truncated', $answer);
        self::assertNotSame('', $answer['partial']);
    }

    public function testInstructionsNameProfileAndWriteState(): void
    {
        [, , $server] = $this->build([], false, 'core');
        $instructions = (string) $server->getConfiguration()->instructions;
        self::assertStringContainsString('tool profile "core"', $instructions);
        self::assertStringContainsString('read-only', $instructions);
    }
}

/** A protocol class of an SDK that no longer declares $dispatcher. */
#[AllowDynamicProperties]
final class ExpMcpFakeProtocol
{
    public $transport = null;
}
