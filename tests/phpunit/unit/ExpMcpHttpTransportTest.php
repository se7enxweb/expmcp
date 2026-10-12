<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * The HTTP gate in place: requests go through expMcpHttpTransport::handle(),
 * i.e. the SDK's StreamableHttpTransport with expMcpHttpGate as its
 * middleware, against a server the factory built. No socket is opened.
 */
final class ExpMcpHttpTransportTest extends TestCase
{
    private const TOKEN = 's3cr3t-token';
    private const APP   = 'http://localhost:3000';

    private ?expMcpHttpTransport $transport = null;

    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
        if (!class_exists('expMcpHttpTransport', false) || !class_exists(\GuzzleHttp\Psr7\HttpFactory::class)) {
            self::markTestSkipped('mcp/sdk or a PSR-17 implementation is not loadable here');
        }

        $ini      = ExpMcpTestSupport::ini(['Security' => ['AllowedSiteAccesses' => ['sa']]]);
        $security = new expMcpSecurity($ini, false, 'http');
        $logger   = new Psr\Log\NullLogger();
        $server   = (new expMcpServerFactory($ini, $logger, $security, 'sa', 'core'))->build();
        $factory  = new \GuzzleHttp\Psr7\HttpFactory();
        $gate     = new expMcpHttpGate(['localhost', '127.0.0.1', '[::1]'], self::TOKEN, [self::APP], '/mcp', $factory, $factory, $logger);

        $this->transport = new expMcpHttpTransport($server, $gate, '127.0.0.1', 8080, '/mcp', $factory, $factory, $factory, $logger);
    }

    private function post(array $body, array $headers = [], string $path = '/mcp', string $method = 'POST'): ResponseInterface
    {
        $headers += ['Host' => '127.0.0.1:8080', 'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'];
        $headers = array_filter($headers, static fn($v) => $v !== null);
        $request = new \GuzzleHttp\Psr7\ServerRequest($method, 'http://127.0.0.1:8080' . $path, $headers,
                                                     $body === [] ? '' : json_encode($body, JSON_THROW_ON_ERROR));

        return $this->transport->handle($request);
    }

    private static function initialize(string $version = '2025-11-25'): array
    {
        return ExpMcpTestSupport::initialize(1, $version);
    }

    private static function bearer(string $token = self::TOKEN): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    public function testNoTokenIs401WithChallenge(): void
    {
        $response = $this->post(self::initialize());
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Bearer', $response->getHeaderLine('WWW-Authenticate'));
        self::assertSame(-32600, json_decode((string) $response->getBody(), true)['error']['code']);
    }

    public function testWrongTokenIs401(): void
    {
        self::assertSame(401, $this->post(self::initialize(), self::bearer('wrong'))->getStatusCode());
        self::assertSame(401, $this->post(self::initialize(), ['Authorization' => 'Basic ' . base64_encode('a:' . self::TOKEN)])->getStatusCode());
    }

    public function testForeignHostIs403EvenWithToken(): void
    {
        self::assertSame(403, $this->post(self::initialize(), self::bearer() + ['Host' => 'evil.example:8080'])->getStatusCode());
    }

    public function testForeignOriginIs403EvenWithToken(): void
    {
        self::assertSame(403, $this->post(self::initialize(), self::bearer() + ['Origin' => 'http://localhost:3001'])->getStatusCode());
        self::assertSame(403, $this->post(self::initialize(), self::bearer() + ['Origin' => 'https://evil.example'])->getStatusCode());
    }

    public function testPreflightIsAnsweredByTheGate(): void
    {
        $ok = $this->post([], ['Origin' => self::APP, 'Access-Control-Request-Method' => 'POST'], '/mcp', 'OPTIONS');
        self::assertSame(204, $ok->getStatusCode());
        self::assertSame(self::APP, $ok->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertStringContainsString('Mcp-Protocol-Version', $ok->getHeaderLine('Access-Control-Allow-Headers'));

        $foreign = $this->post([], ['Origin' => 'http://localhost:3001', 'Access-Control-Request-Method' => 'POST'], '/mcp', 'OPTIONS');
        self::assertSame(403, $foreign->getStatusCode());
    }

    public function testOtherPathsAre404OnlyAfterTheGate(): void
    {
        self::assertSame(401, $this->post(self::initialize(), [], '/other')->getStatusCode());
        self::assertSame(404, $this->post(self::initialize(), self::bearer(), '/other')->getStatusCode());
    }

    public function testAdmittedClientInitializesAndListsTools(): void
    {
        $init = $this->post(self::initialize(), self::bearer());
        self::assertSame(200, $init->getStatusCode());
        self::assertSame('', $init->getHeaderLine('Access-Control-Allow-Origin'), 'no CORS header without an Origin');
        $session = $init->getHeaderLine('Mcp-Session-Id');
        self::assertNotSame('', $session);
        self::assertSame('2025-11-25', json_decode((string) $init->getBody(), true)['result']['protocolVersion']);

        $headers = self::bearer() + ['Mcp-Session-Id' => $session, 'Mcp-Protocol-Version' => '2025-11-25'];
        self::assertSame(202, $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $headers)->getStatusCode());

        $list = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $headers);
        self::assertSame(200, $list->getStatusCode());
        self::assertContains('exp_system_info', array_column(json_decode((string) $list->getBody(), true)['result']['tools'], 'name'));

        $call = $this->post(ExpMcpTestSupport::call(3, 'exp_content_get'), $headers);
        self::assertTrue(json_decode((string) $call->getBody(), true)['result']['isError']);
    }

    public function testAllowedOriginGetsItsOwnCorsHeader(): void
    {
        $response = $this->post(self::initialize('2025-03-26'), self::bearer() + ['Origin' => self::APP]);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::APP, $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('2025-03-26', json_decode((string) $response->getBody(), true)['result']['protocolVersion']);
    }

    public function testModernEraRequestsPassTheSameGate(): void
    {
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => [
            'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
        ]]];
        $headers = ['Mcp-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list'];

        self::assertSame(401, $this->post($body, $headers)->getStatusCode());
        self::assertSame(403, $this->post($body, $headers + self::bearer() + ['Origin' => 'https://evil.example'])->getStatusCode());

        $response = $this->post($body, $headers + self::bearer());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertContains('exp_system_info', array_column(json_decode((string) $response->getBody(), true)['result']['tools'], 'name'));
    }
}
