<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * The server as a client sees it, over a recording transport: the
 * protocol version it negotiates, and how a tool answer arrives (isError
 * for a refusal, for an exception and never for a success; the deprecation
 * note of an old tool name). Kernel-free: the calls used here answer before
 * they would touch the database.
 */
final class ExpMcpProtocolTest extends TestCase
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

    private function server(array $override = []): Mcp\Server\Server
    {
        $ini      = ExpMcpTestSupport::ini($override + ['Security' => ['AllowedSiteAccesses' => ['sa']]]);
        $security = new expMcpSecurity($ini, false, 'stdio');

        return (new expMcpServerFactory($ini, new Psr\Log\NullLogger(), $security, 'sa', 'core'))->build();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function versions(): iterable
    {
        yield 'client of expmcp 0.3.x' => ['2025-03-26', '2025-03-26'];
        yield '2025-06-18' => ['2025-06-18', '2025-06-18'];
        yield 'newest handshake version' => ['2025-11-25', '2025-11-25'];
        yield 'oldest' => ['2024-11-05', '2024-11-05'];
        // A version the server does not know: it counter-offers its newest.
        yield 'unknown' => ['2099-01-01', '2025-11-25'];
        // The modern era has no initialize; over initialize it is not offered.
        yield 'modern era over initialize' => ['2026-07-28', '2025-11-25'];
    }

    #[DataProvider('versions')]
    public function testNegotiatesTheProtocolVersion(string $asked, string $expected): void
    {
        $answers = ExpMcpTestSupport::exchange($this->server(), [ExpMcpTestSupport::initialize(1, $asked)]);

        self::assertSame($expected, $answers[1]['result']['protocolVersion'] ?? null);
        self::assertSame('exponential-expmcp', $answers[1]['result']['serverInfo']['name']);
        self::assertSame('8.2.1', $answers[1]['result']['serverInfo']['version']);
        self::assertArrayHasKey('tools', $answers[1]['result']['capabilities']);
        self::assertArrayNotHasKey('resources', $answers[1]['result']['capabilities']);
        self::assertArrayNotHasKey('prompts', $answers[1]['result']['capabilities']);
    }

    public function testAnOldClientListsAndCallsTools(): void
    {
        $answers = ExpMcpTestSupport::exchange($this->server(), [
            ExpMcpTestSupport::initialize(1, '2025-03-26'),
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            ExpMcpTestSupport::call(3, 'exp_content_get'),
        ]);

        $names = array_column($answers[2]['result']['tools'], 'name');
        self::assertContains('exp_content_get', $names);
        self::assertTrue($answers[3]['result']['isError']);
    }

    public function testARefusalAsDataIsSentWithIsError(): void
    {
        $answers = ExpMcpTestSupport::exchange($this->server(), [
            ExpMcpTestSupport::initialize(1, '2025-11-25'),
            ExpMcpTestSupport::call(2, 'exp_content_get'),
        ]);

        $result = $answers[2]['result'];
        self::assertTrue($result['isError']);
        self::assertCount(1, $result['content']);
        self::assertSame(['error' => 'Provide one of "node_id", "object_id" or "remote_id".'], json_decode($result['content'][0]['text'], true));
        self::assertArrayNotHasKey('structuredContent', $result, 'the answer is sent once, as compact JSON text');
    }

    public function testAThrowingToolIsAnErrorResultNotAProtocolError(): void
    {
        $answers = ExpMcpTestSupport::exchange($this->server(), [
            ExpMcpTestSupport::initialize(1, '2025-11-25'),
            ExpMcpTestSupport::call(2, 'exp_ini_resolve', ['file' => 'site.ini', 'siteaccess' => 'not_allowed']),
        ]);

        self::assertArrayNotHasKey('error', $answers[2]);
        self::assertTrue($answers[2]['result']['isError']);
        $payload = json_decode($answers[2]['result']['content'][0]['text'], true);
        self::assertIsArray($payload, 'a failure has the JSON shape of a refusal');
        self::assertStringContainsString('not_allowed', $payload['error']);
    }

    public function testInvalidArgumentsAndUnknownToolsAreProtocolErrors(): void
    {
        $answers = ExpMcpTestSupport::exchange($this->server(), [
            ExpMcpTestSupport::initialize(1, '2025-11-25'),
            ExpMcpTestSupport::call(2, 'exp_class_list', ['limit' => 'many']),
            ExpMcpTestSupport::call(3, 'exp_no_such_tool'),
        ]);

        self::assertSame(-32602, $answers[2]['error']['code']);
        self::assertSame(-32602, $answers[3]['error']['code']);
    }

    public function testAnOldToolNameAnswersWithTheToolsResultAndANote(): void
    {
        $answers = ExpMcpTestSupport::exchange($this->server(['Compatibility' => ['LegacyToolNames' => 'enabled']]), [
            ExpMcpTestSupport::initialize(1, '2025-11-25'),
            ExpMcpTestSupport::call(2, 'ez_content_get'),
        ]);

        $result = $answers[2]['result'];
        self::assertTrue($result['isError']);
        self::assertCount(2, $result['content']);
        self::assertArrayHasKey('error', json_decode($result['content'][0]['text'], true));
        self::assertStringStartsWith('Deprecated tool name: ez_content_get was renamed to exp_content_get.', $result['content'][1]['text']);
    }

    public function testARequestWithoutSessionIsRefused(): void
    {
        $answers = ExpMcpTestSupport::exchange($this->server(), [
            ExpMcpTestSupport::call(1, 'exp_content_get'),
        ]);

        // Since mcp/sdk 0.9 the refusal carries the id of the request; nothing
        // else is sent, the tool never runs.
        self::assertSame(['_other' => [], 1 => [
            'jsonrpc' => '2.0',
            'id'      => 1,
            'error'   => ['code' => -32600, 'message' => 'A valid session id is REQUIRED for non-initialize requests.'],
        ]], $answers);
    }
}
