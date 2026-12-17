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

    /** @var int */
    private $verifyCalls = 0;

    /** Rebuilds the transport with a per-agent verifier and the given shared token. */
    private function withVerifier(string $shared, bool $write = false): expMcpHttpGate
    {
        $this->verifyCalls = 0;
        $ini      = ExpMcpTestSupport::ini(['Security' => ['AllowedSiteAccesses' => ['sa']]
            + ($write ? ['AllowWrite' => 'true', 'AllowHttpWrite' => 'true', 'WriteUserLogin' => 'w'] : [])]);
        $logger   = new Psr\Log\NullLogger();
        $server   = (new expMcpServerFactory($ini, $logger, new expMcpSecurity($ini, false, 'http'), 'sa', $write ? 'all' : 'core'))->build();
        $factory  = new \GuzzleHttp\Psr7\HttpFactory();
        $verify   = function (string $bearer): expMcpPrincipal {
            $this->verifyCalls++;
            if ($bearer === 'expmcp_good') {
                return new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'http', 7, 'agent', 3, 'expmcp_good');
            }
            if ($bearer === 'expmcp_other') {
                return new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'http', 8, 'agent', 4, 'expmcp_other');
            }
            throw new expMcpAuthException($bearer === 'expmcp_nopolicy' ? expMcpAuthException::NO_POLICY : expMcpAuthException::UNKNOWN, 'expmcp_xx');
        };
        $gate = new expMcpHttpGate(['localhost', '127.0.0.1', '[::1]'], $shared, [self::APP], '/mcp', $factory, $factory, $logger, $verify);
        $this->transport = new expMcpHttpTransport($server, $gate, '127.0.0.1', 8080, '/mcp', $factory, $factory, $factory, $logger);

        return $gate;
    }

    public function testAgentTokenIsVerifiedOncePerRequestOnTheSocketPath(): void
    {
        $this->withVerifier('');
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $body = json_encode(self::initialize(), JSON_THROW_ON_ERROR);
        fwrite($client, "POST /mcp HTTP/1.1\r\nHost: 127.0.0.1:8080\r\nContent-Type: application/json\r\n"
            . "Accept: application/json, text/event-stream\r\nAuthorization: Bearer expmcp_good\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body);
        $request = (new ReflectionMethod(expMcpHttpTransport::class, 'readRequest'))->invoke($this->transport, $server, '127.0.0.1:50000');
        self::assertInstanceOf(\Psr\Http\Message\ServerRequestInterface::class, $request);
        $response = $this->transport->handle($request);
        fclose($client);
        fclose($server);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->verifyCalls);
    }

    public function testVerifierFailureOtherThanAuthAdmitsNothing(): void
    {
        $this->withVerifier('');
        $factory = new \GuzzleHttp\Psr7\HttpFactory();
        $gate = new expMcpHttpGate(['127.0.0.1'], '', [], '/mcp', $factory, $factory, new Psr\Log\NullLogger(),
            static function (string $b): expMcpPrincipal { throw new RuntimeException('db down'); });
        $request = new \GuzzleHttp\Psr7\ServerRequest('POST', 'http://127.0.0.1/mcp', ['Host' => '127.0.0.1', 'Authorization' => 'Bearer expmcp_x']);
        try {
            $gate->check($request);
            self::fail('the exception must not turn into admission');
        } catch (RuntimeException $e) {
            self::assertNull($gate->principal());
        }
    }

    public function testGatePrincipalIsATokenPrincipalAfterCheck(): void
    {
        $gate = $this->withVerifier('');
        $factory = new \GuzzleHttp\Psr7\HttpFactory();
        $request = new \GuzzleHttp\Psr7\ServerRequest('POST', 'http://127.0.0.1:8080/mcp', ['Host' => '127.0.0.1:8080', 'Authorization' => 'Bearer expmcp_good']);
        self::assertNull($gate->check($request));
        self::assertSame(expMcpPrincipal::KIND_TOKEN, $gate->principal()->kind());
        $bad = $request->withHeader('Authorization', 'Bearer expmcp_bad');
        self::assertSame(401, $gate->check($bad)->getStatusCode());
        self::assertNull($gate->principal());
    }

    public function testWrongAgentTokenIsRefusedEvenWithoutSharedToken(): void
    {
        $this->withVerifier('');
        $response = $this->post(self::initialize(), self::bearer('expmcp_bad'));
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Bearer', $response->getHeaderLine('WWW-Authenticate'));
        self::assertSame(1, $this->verifyCalls);
    }

    public function testUserWithoutPolicyGets403WithoutChallenge(): void
    {
        $this->withVerifier('');
        $response = $this->post(self::initialize(), self::bearer('expmcp_nopolicy'));
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('WWW-Authenticate'));
    }

    public function testTokenInTheAddressIsIgnored(): void
    {
        $this->withVerifier('');
        $response = $this->post(self::initialize(), [], '/mcp?token=expmcp_good');
        self::assertSame(0, $this->verifyCalls);
        // No bearer and no shared token: refused like any anonymous caller; the query changed nothing.
        self::assertSame(401, $response->getStatusCode());

        $this->withVerifier(self::TOKEN);
        self::assertSame(401, $this->post(self::initialize(), [], '/mcp?token=' . self::TOKEN)->getStatusCode());
    }

    public function testSharedTokenStillPassesWithoutCallingTheVerifier(): void
    {
        $this->withVerifier(self::TOKEN);
        self::assertSame(200, $this->post(self::initialize(), self::bearer())->getStatusCode());
        self::assertSame(0, $this->verifyCalls);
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

    public function testWrongSharedTokenIsReportedOnceWithoutTheValue(): void
    {
        $reports = [];
        expMcpTokenService::resetFailureListeners();
        expMcpTokenService::addFailureListener(static function (...$args) use (&$reports): void {
            $reports[] = $args;
        });
        try {
            self::assertSame(401, $this->post(self::initialize(), self::bearer('wrong-value'))->getStatusCode());
            self::assertSame(401, $this->post(self::initialize())->getStatusCode()); // no bearer: nothing to report
        } finally {
            expMcpTokenService::resetFailureListeners();
        }
        self::assertCount(1, $reports);
        self::assertSame('shared_token_mismatch', $reports[0][0]);
        self::assertSame('', $reports[0][1]);
        self::assertSame('http', $reports[0][2]);
        self::assertStringNotContainsString('wrong-value', json_encode($reports));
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

    private function initializeWith(string $token): ResponseInterface
    {
        return $this->post(self::initialize(), self::bearer($token));
    }

    private function unknownSession(): ResponseInterface
    {
        return $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            self::bearer('expmcp_other') + ['Mcp-Session-Id' => '00000000-0000-4000-8000-000000000000', 'Mcp-Protocol-Version' => '2025-11-25']);
    }

    public function testSessionReusedWithAnotherTokenIs404(): void
    {
        $this->withVerifier('');
        $session = $this->initializeWith('expmcp_good')->getHeaderLine('Mcp-Session-Id');
        self::assertNotSame('', $session);

        $headers = ['Mcp-Session-Id' => $session, 'Mcp-Protocol-Version' => '2025-11-25'];
        $refused = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], self::bearer('expmcp_other') + $headers);
        self::assertSame(404, $refused->getStatusCode(), 'another caller\'s session reads as unknown');
        self::assertSame($this->unknownSession()->getBody()->__toString(), (string) $refused->getBody(), 'same answer as an id that never existed');
        self::assertNull(expMcpPrincipal::current());

        $same = $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], self::bearer('expmcp_good') + $headers);
        self::assertSame(202, $same->getStatusCode(), 'the owner of the session still uses it');
    }

    public function testSessionOfATokenIsRefusedToTheSharedToken(): void
    {
        $this->withVerifier(self::TOKEN);
        $session = $this->initializeWith('expmcp_good')->getHeaderLine('Mcp-Session-Id');
        $refused = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            self::bearer() + ['Mcp-Session-Id' => $session, 'Mcp-Protocol-Version' => '2025-11-25']);
        self::assertSame(404, $refused->getStatusCode());
    }

    public function testWriteToolIsListedForATokenAndNotForTheSharedToken(): void
    {
        $this->withVerifier(self::TOKEN, true);
        $listed = function (string $token): array {
            $session = $this->initializeWith($token)->getHeaderLine('Mcp-Session-Id');
            $list = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
                self::bearer($token) + ['Mcp-Session-Id' => $session, 'Mcp-Protocol-Version' => '2025-11-25']);
            self::assertNull(expMcpPrincipal::current(), 'the principal is the default again after each request');

            return array_column(json_decode((string) $list->getBody(), true)['result']['tools'] ?? [], 'name');
        };
        self::assertContains('exp_trash_write', $listed('expmcp_good'));
        self::assertNotContains('exp_trash_write', $listed(self::TOKEN));
    }

    public function testPrincipalIsResetAfterARefusedRequest(): void
    {
        $this->withVerifier('');
        $this->post(self::initialize(), self::bearer('expmcp_wrong'));
        self::assertNull(expMcpPrincipal::current());
    }

    public function testAnotherSpellingOfTheSessionIdDoesNotBypassTheBinding(): void
    {
        $this->withVerifier('');
        $session = $this->initializeWith('expmcp_good')->getHeaderLine('Mcp-Session-Id');
        $upper = strtoupper($session);
        self::assertNotSame($session, $upper);
        $refused = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            self::bearer('expmcp_other') + ['Mcp-Session-Id' => $upper, 'Mcp-Protocol-Version' => '2025-11-25']);
        self::assertSame(404, $refused->getStatusCode());
    }

    public function testUnknownSessionIdIsRefusedAndNeverRebound(): void
    {
        $this->withVerifier('');
        $session = $this->initializeWith('expmcp_good')->getHeaderLine('Mcp-Session-Id');
        $unknown = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            self::bearer('expmcp_other') + ['Mcp-Session-Id' => '00000000-0000-4000-8000-000000000000', 'Mcp-Protocol-Version' => '2025-11-25']);
        self::assertSame(404, $unknown->getStatusCode());
        $same = $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            self::bearer('expmcp_good') + ['Mcp-Session-Id' => $session, 'Mcp-Protocol-Version' => '2025-11-25']);
        self::assertSame(202, $same->getStatusCode());
    }

    /**
     * The SDK keeps its own record of who opened a session: with the
     * transport's table pointed at another caller, that caller is still
     * refused, as an unknown session.
     */
    public function testSdkRefusesAnotherCallerTheTransportTableWouldAdmit(): void
    {
        $this->withVerifier('');
        $session = $this->initializeWith('expmcp_good')->getHeaderLine('Mcp-Session-Id');
        self::assertNotSame('', $session);

        $table = new ReflectionProperty(expMcpHttpTransport::class, 'sessions');
        $sessions = $table->getValue($this->transport);
        $sessions[$session][0] = 'token:4';
        $table->setValue($this->transport, $sessions);

        $refused = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            self::bearer('expmcp_other') + ['Mcp-Session-Id' => $session, 'Mcp-Protocol-Version' => '2025-11-25']);
        self::assertSame(404, $refused->getStatusCode(), (string) $refused->getBody());
        self::assertArrayNotHasKey('result', json_decode((string) $refused->getBody(), true));
    }

    public function testSdkBindingVerifiesTheTokenOncePerRequest(): void
    {
        $this->withVerifier('');
        $session = $this->initializeWith('expmcp_good')->getHeaderLine('Mcp-Session-Id');
        $this->verifyCalls = 0;
        $list = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            self::bearer('expmcp_good') + ['Mcp-Session-Id' => $session, 'Mcp-Protocol-Version' => '2025-11-25']);
        self::assertSame(200, $list->getStatusCode(), (string) $list->getBody());
        self::assertSame(1, $this->verifyCalls);
    }
}
