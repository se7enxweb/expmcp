<?php

declare(strict_types=1);

use Mcp\Server\Session\SessionStoreInterface;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Uid\Uuid;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Session rows in a shared array, standing in for a table several web nodes
 * read and write. Implements the SDK's store interface and nothing else.
 * Expiry is left out on purpose: rows never expire and gc() removes nothing;
 * a real store must honour the TTL as InMemorySessionStore does.
 */
final class ExpMcpArraySessionStore implements SessionStoreInterface
{
    public function __construct(private readonly ArrayObject $rows)
    {
    }

    public function exists(Uuid $id): bool
    {
        return isset($this->rows[$id->toRfc4122()]);
    }

    public function read(Uuid $id): string|false
    {
        return $this->rows[$id->toRfc4122()] ?? false;
    }

    public function write(Uuid $id, string $data): bool
    {
        $this->rows[$id->toRfc4122()] = $data;

        return true;
    }

    public function destroy(Uuid $id): bool
    {
        unset($this->rows[$id->toRfc4122()]);

        return true;
    }

    public function gc(): array
    {
        return [];
    }
}

/**
 * Whether a server built per request, with nothing but a shared session store
 * between requests, carries an MCP session across "nodes": every request gets
 * a freshly built server and a fresh StreamableHttpTransport.
 */
final class ExpMcpEndpointStatelessTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
        if (!class_exists(\Mcp\Server\Transport\StreamableHttpTransport::class) || !class_exists(\GuzzleHttp\Psr7\HttpFactory::class)) {
            self::markTestSkipped('mcp/sdk or a PSR-17 implementation is not loadable here');
        }
    }

    private static function factory(?ArrayObject $rows = null): expMcpServerFactory
    {
        $ini     = ExpMcpTestSupport::ini(['Security' => ['AllowedSiteAccesses' => ['sa']]]);
        $factory = new expMcpServerFactory($ini, new Psr\Log\NullLogger(), new expMcpSecurity($ini, false, 'http'), 'sa', 'core');
        if ($rows !== null) {
            $factory->setSessionStore(new ExpMcpArraySessionStore($rows));
        }

        return $factory;
    }

    /** One request on its own "node": a new factory, server and transport. */
    private static function send(ArrayObject $rows, array $body, array $headers = []): ResponseInterface
    {
        $headers += ['Host' => '127.0.0.1', 'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'];
        $request  = new \GuzzleHttp\Psr7\ServerRequest('POST', 'http://127.0.0.1/mcp', $headers, json_encode($body, JSON_THROW_ON_ERROR));
        $http     = new \GuzzleHttp\Psr7\HttpFactory();
        $server   = self::factory($rows)->build();

        return $server->run(new \Mcp\Server\Transport\StreamableHttpTransport($request, $http, $http, new Psr\Log\NullLogger(), [], 4194304));
    }

    /** The JSON-RPC message of a response, plain JSON or a single SSE event. */
    private static function message(ResponseInterface $response): array
    {
        $raw = (string) $response->getBody();
        if (preg_match('/^data: (.+)$/m', $raw, $m)) {
            $raw = $m[1];
        }

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testInitializeOnOneServerListOnAnother(): void
    {
        $rows = new ArrayObject();

        $init = self::send($rows, ExpMcpTestSupport::initialize(1, '2025-11-25'));
        self::assertSame(200, $init->getStatusCode(), (string) $init->getBody());
        $id = $init->getHeaderLine('Mcp-Session-Id');
        self::assertNotSame('', $id);
        self::assertCount(1, $rows);

        $session = ['Mcp-Session-Id' => $id, 'MCP-Protocol-Version' => '2025-11-25'];
        $ack = self::send($rows, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $session);
        self::assertLessThan(300, $ack->getStatusCode(), (string) $ack->getBody());

        $list = self::send($rows, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $session);
        self::assertSame(200, $list->getStatusCode(), (string) $list->getBody());
        self::assertContains('exp_system_info', array_column(self::message($list)['result']['tools'], 'name'));

        $call = self::send($rows, ExpMcpTestSupport::call(3, 'exp_system_info'), $session);
        self::assertSame(200, $call->getStatusCode(), (string) $call->getBody());
        $result = self::message($call)['result'] ?? null;
        self::assertIsArray($result, (string) $call->getBody());
        self::assertFalse($result['isError'] ?? false, (string) $call->getBody());
    }

    public function testModernEraWritesNoSession(): void
    {
        $rows = new ArrayObject();
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => [
            'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
        ]]];
        $response = self::send($rows, $body, ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertContains('exp_system_info', array_column(self::message($response)['result']['tools'], 'name'));
        self::assertSame('', $response->getHeaderLine('Mcp-Session-Id'));
        self::assertCount(0, $rows);
    }

    public function testOnlyTheStoreInterfaceIsNeeded(): void
    {
        self::assertSame([SessionStoreInterface::class => SessionStoreInterface::class], class_implements(ExpMcpArraySessionStore::class));
        self::assertFalse(get_parent_class(ExpMcpArraySessionStore::class));
    }

    /** Cost of building a server per request; printed, not asserted. */
    public function testBuildTimeIsMeasured(): void
    {
        $times = [];
        for ($i = 0; $i < 20; $i++) {
            $factory = self::factory(new ArrayObject());
            $start   = hrtime(true);
            $factory->build();
            $times[] = (hrtime(true) - $start) / 1e6;
        }
        sort($times);
        $median = ($times[9] + $times[10]) / 2;
        fwrite(STDERR, sprintf("\nexpMcpServerFactory::build() profile core, median of 20: %.2f ms (min %.2f, max %.2f)\n", $median, $times[0], $times[19]));
        self::assertGreaterThan(0, $median);
    }
}
