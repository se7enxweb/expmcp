<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

require_once __DIR__ . '/ExpMcpTestSupport.php';
require_once __DIR__ . '/ExpMcpEndpointStatelessTest.php';

/**
 * The request checks of the web endpoint: switched off, siteaccess, Host,
 * Origin, preflight and the per-agent token, then the answer of a real
 * server built per request over a shared array store. The verifier is a fake.
 */
final class ExpMcpEndpointTest extends TestCase
{
    private const TOKEN  = 'expmcp_abcdefgh_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
    private const SHARED = 'shared-secret-value';
    private const TOKEN_B = 'expmcp_bbbbbbbb_BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';

    /** @var string[] session ids the store was asked about */
    private array $storeQueries = [];

    /** @var int how often the endpoint registered its failure listeners */
    private int $registrations = 0;

    /** @var string[] tokens the fake verifier was asked about */
    private array $verified = [];

    /** @var array<int, array{0:string,1:string,2:string}> failures reported by the token service */
    private array $failures = [];

    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
        if (!class_exists(\GuzzleHttp\Psr7\HttpFactory::class) || !interface_exists(\Psr\Http\Server\MiddlewareInterface::class)) {
            self::markTestSkipped('a PSR-7/PSR-15 implementation is not loadable here');
        }
        require_once dirname(__DIR__, 3) . '/classes/expmcpendpoint.php';
        expMcpTokenService::resetFailureListeners();
        expMcpTokenService::addFailureListener(function (string $reason, string $prefix, string $transport): void {
            $this->failures[] = [$reason, $prefix, $transport];
        });
    }

    protected function tearDown(): void
    {
        expMcpTokenService::resetFailureListeners();
    }

    private function settings(array $over = []): array
    {
        return $over + [
            'enabled'              => true,
            'allowed_siteaccesses' => ['sa'],
            'allowed_hosts'        => ['mcp.example.test'],
            'allowed_origins'      => ['https://app.example.test'],
            'max_body_bytes'       => 4194304,
            'session_ttl'          => 3600,
            'profile'              => '',
            'shared_token'         => self::SHARED,
        ];
    }

    private function endpoint(array $settings = [], string $siteAccess = 'sa', ?callable $verify = null): expMcpEndpoint
    {
        $f = new HttpFactory();
        $verify ??= function (string $token): expMcpPrincipal {
            $this->verified[] = $token;
            return new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'http', 7, 'agent', 3, 'abcdefgh');
        };
        $build = static function (): never {
            throw new LogicException('no server is built by the checks');
        };
        $store = static function (): never {
            throw new LogicException('no store is needed by the checks');
        };

        return new expMcpEndpoint($this->settings($settings), $siteAccess, $verify, $build, $store, $f, $f, new Psr\Log\NullLogger());
    }

    /**
     * An endpoint with a real server per handle() call, sharing only $rows.
     * Tokens A (id 3) and B (id 4) belong to the same user 7; the store is bound to the token id.
     */
    private function realEndpoint(ArrayObject $rows, array $settings = [], ?callable $storeFor = null): expMcpEndpoint
    {
        $f = new HttpFactory();
        $verify = function (string $token): expMcpPrincipal {
            $this->verified[] = $token;
            $b = $token === self::TOKEN_B;
            return new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'http', 7, 'agent', $b ? 4 : 3, $b ? 'bbbbbbbb' : 'abcdefgh');
        };
        $build = static function (expMcpPrincipal $principal, \Mcp\Server\Session\SessionStoreInterface $store): \Mcp\Server\Server {
            $ini = ExpMcpTestSupport::ini(['Security' => ['AllowedSiteAccesses' => ['sa']]]);
            $factory = new expMcpServerFactory($ini, new Psr\Log\NullLogger(), new expMcpSecurity($ini, false, 'http'), 'sa', 'core');

            return $factory->setSessionStore($store)->build();
        };
        $storeFor ??= function (int $tokenId) use ($rows): \Mcp\Server\Session\SessionStoreInterface {
            return new ExpMcpTokenBoundArrayStore($rows, $tokenId, $this->storeQueries);
        };
        $settings += ['register_listeners' => function (): void {
            $this->registrations++;
        }];

        return new expMcpEndpoint($this->settings($settings), 'sa', $verify, $build, $storeFor, $f, $f, new Psr\Log\NullLogger());
    }

    private static function mcp(array|string $body, string $token, array $headers = []): ServerRequestInterface
    {
        $headers += [
            'Host'          => 'mcp.example.test',
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json, text/event-stream',
            'Authorization' => 'Bearer ' . $token,
        ];

        return new ServerRequest('POST', '/index.php/sa/mcp/endpoint', $headers, is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * One store for every token, so only the session's own record of who
     * opened it can tell tokens apart.
     */
    private function sharedStore(ArrayObject $rows): callable
    {
        return fn (int $tokenId): \Mcp\Server\Session\SessionStoreInterface => new ExpMcpTokenBoundArrayStore($rows, 0, $this->storeQueries);
    }

    /** Opens a session with $token on its own handler; returns the session headers. */
    private function openSession(ArrayObject $rows, string $token, ?callable $storeFor = null): array
    {
        $init = $this->realEndpoint($rows, [], $storeFor)->handle(self::mcp(ExpMcpTestSupport::initialize(1, '2025-11-25'), $token));
        self::assertSame(200, $init->getStatusCode(), (string)$init->getBody());
        $session = ['Mcp-Session-Id' => $init->getHeaderLine('Mcp-Session-Id'), 'MCP-Protocol-Version' => '2025-11-25'];
        self::assertNotSame('', $session['Mcp-Session-Id']);
        $ack = $this->realEndpoint($rows, [], $storeFor)->handle(self::mcp(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $token, $session));
        self::assertLessThan(300, $ack->getStatusCode(), (string)$ack->getBody());

        return $session;
    }

    private static function request(string $method = 'POST', array $headers = []): ServerRequestInterface
    {
        $headers += ['Host' => 'mcp.example.test', 'Content-Type' => 'application/json'];

        return new ServerRequest($method, '/index.php/sa/mcp/endpoint', $headers, '{"jsonrpc":"2.0","id":1,"method":"ping"}');
    }

    private static function assertNoStore(ResponseInterface $r): void
    {
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        self::assertFalse($r->hasHeader('Set-Cookie'));
    }

    public function testDisabledIs404(): void
    {
        $r = $this->endpoint(['enabled' => false])->handle(self::request('POST', ['Authorization' => 'Bearer ' . self::TOKEN]));
        self::assertSame(404, $r->getStatusCode());
        self::assertSame([], $this->verified);
        self::assertNoStore($r);
    }

    public function testSiteAccessNotAllowlistedIs404(): void
    {
        $r = $this->endpoint([], 'other')->handle(self::request('POST', ['Authorization' => 'Bearer ' . self::TOKEN]));
        self::assertSame(404, $r->getStatusCode());
        self::assertSame([], $this->verified);
    }

    public function testEmptyHostListRefusesEveryHost(): void
    {
        $r = $this->endpoint(['allowed_hosts' => []])->handle(self::request('POST', ['Host' => 'localhost', 'Authorization' => 'Bearer ' . self::TOKEN]));
        self::assertSame(403, $r->getStatusCode());
    }

    public function testForeignHostIs403WithValidToken(): void
    {
        $r = $this->endpoint()->handle(self::request('POST', ['Host' => 'evil.test', 'Authorization' => 'Bearer ' . self::TOKEN]));
        self::assertSame(403, $r->getStatusCode());
        self::assertSame([], $this->verified);
        self::assertNoStore($r);
    }

    public function testOriginNotListedIs403(): void
    {
        $r = $this->endpoint()->handle(self::request('POST', ['Origin' => 'https://evil.test', 'Authorization' => 'Bearer ' . self::TOKEN]));
        self::assertSame(403, $r->getStatusCode());
        self::assertSame([], $this->verified);
    }

    public function testListedPreflightIs204WithThatOrigin(): void
    {
        $r = $this->endpoint()->handle(self::request('OPTIONS', ['Origin' => 'https://app.example.test']));
        self::assertSame(204, $r->getStatusCode());
        self::assertSame('https://app.example.test', $r->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame([], $this->verified);
        self::assertNoStore($r);
    }

    public function testNoAuthorizationIs401WithChallenge(): void
    {
        $r = $this->endpoint()->handle(self::request());
        self::assertSame(401, $r->getStatusCode());
        self::assertSame('Bearer', $r->getHeaderLine('WWW-Authenticate'));
        self::assertContains(['malformed', '', 'http'], $this->failures);
        self::assertNoStore($r);
    }

    public function testSharedTokenIs401(): void
    {
        $r = $this->endpoint()->handle(self::request('POST', ['Authorization' => 'Bearer ' . self::SHARED]));
        self::assertSame(401, $r->getStatusCode());
        self::assertSame('Bearer', $r->getHeaderLine('WWW-Authenticate'));
        self::assertSame([], $this->verified);
        self::assertContains(['malformed', '', 'http'], $this->failures);
        self::assertNotContains(['shared_token_mismatch', '', 'http'], $this->failures);
    }

    public function testDuplicateAuthorizationIsRefused(): void
    {
        $r = $this->endpoint()->handle(self::request('POST', ['Authorization' => ['Bearer ' . self::TOKEN, 'Bearer ' . self::TOKEN]]));
        self::assertSame(401, $r->getStatusCode());
        self::assertSame([], $this->verified);
    }

    public function testRevokedTokenIs401(): void
    {
        $verify = function (string $token): never {
            $this->verified[] = $token;
            throw new expMcpAuthException(expMcpAuthException::REVOKED, 'abcdefgh');
        };
        $r = $this->endpoint([], 'sa', $verify)->handle(self::request('POST', ['Authorization' => 'Bearer ' . self::TOKEN]));
        self::assertSame(401, $r->getStatusCode());
        self::assertSame('Bearer', $r->getHeaderLine('WWW-Authenticate'));
        self::assertSame([self::TOKEN], $this->verified);
    }

    public function testUserWithoutPolicyIs403(): void
    {
        $verify = function (string $token): never {
            $this->verified[] = $token;
            throw new expMcpAuthException(expMcpAuthException::NO_POLICY, 'abcdefgh');
        };
        $r = $this->endpoint([], 'sa', $verify)->handle(self::request('POST', ['Authorization' => 'Bearer ' . self::TOKEN]));
        self::assertSame(403, $r->getStatusCode());
        self::assertSame([self::TOKEN], $this->verified);
    }

    public function testValidTokenIsVerifiedOnce(): void
    {
        $this->realEndpoint(new ArrayObject())->handle(self::mcp(ExpMcpTestSupport::initialize(1, '2025-11-25'), self::TOKEN));
        self::assertSame([self::TOKEN], $this->verified);
    }

    public function testValidTokenInitializeThenListOnANewHandler(): void
    {
        $rows    = new ArrayObject();
        $session = $this->openSession($rows, self::TOKEN);
        self::assertCount(1, $rows);

        $list = $this->realEndpoint($rows)->handle(self::mcp(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], self::TOKEN, $session));
        self::assertSame(200, $list->getStatusCode(), (string)$list->getBody());
        self::assertStringContainsString('application/json', $list->getHeaderLine('Content-Type'));
        self::assertNoStore($list);
        $message = json_decode((string)$list->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('2.0', $message['jsonrpc']);
        self::assertSame(2, $message['id']);
        self::assertContains('exp_system_info', array_column($message['result']['tools'], 'name'));
    }

    /** mcp/sdk 0.9 accepts a POST of only responses with 202 and no body. */
    public function testResponsesOnlyPostIsAcceptedWithoutBody(): void
    {
        $rows    = new ArrayObject();
        $session = $this->openSession($rows, self::TOKEN);

        $r = $this->realEndpoint($rows)->handle(self::mcp(['jsonrpc' => '2.0', 'id' => 'c1', 'result' => new stdClass()], self::TOKEN, $session));
        self::assertSame(202, $r->getStatusCode(), (string)$r->getBody());
        self::assertSame('', (string)$r->getBody());
        self::assertCount(1, $rows, 'the session stays');
    }

    public function testSessionOfAnotherTokenIsUnknown(): void
    {
        $rows    = new ArrayObject();
        $session = $this->openSession($rows, self::TOKEN);

        $call = $this->realEndpoint($rows)->handle(self::mcp(ExpMcpTestSupport::call(3, 'exp_system_info'), self::TOKEN_B, $session));
        self::assertSame(404, $call->getStatusCode(), (string)$call->getBody());
        $message = json_decode((string)$call->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('error', $message);
        self::assertArrayNotHasKey('result', $message);
        self::assertNoStore($call);
        self::assertCount(1, $rows, 'the session of token A stays');
    }

    public function testSessionOfAnotherTokenIsUnknownEvenInOneSharedStore(): void
    {
        $rows    = new ArrayObject();
        $shared  = $this->sharedStore($rows);
        $session = $this->openSession($rows, self::TOKEN, $shared);

        $call = $this->realEndpoint($rows, [], $shared)->handle(self::mcp(ExpMcpTestSupport::call(3, 'exp_system_info'), self::TOKEN_B, $session));
        self::assertSame(404, $call->getStatusCode(), (string)$call->getBody());
        $message = json_decode((string)$call->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('error', $message);
        self::assertArrayNotHasKey('result', $message);
        self::assertNoStore($call);
        self::assertCount(1, $rows, 'the session of token A stays');
    }

    public function testSameTokenIsServedInOneSharedStore(): void
    {
        $rows    = new ArrayObject();
        $shared  = $this->sharedStore($rows);
        $session = $this->openSession($rows, self::TOKEN, $shared);

        $list = $this->realEndpoint($rows, [], $shared)->handle(self::mcp(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], self::TOKEN, $session));
        self::assertSame(200, $list->getStatusCode(), (string)$list->getBody());
        self::assertContains('exp_system_info', array_column(json_decode((string)$list->getBody(), true, 512, JSON_THROW_ON_ERROR)['result']['tools'], 'name'));
    }

    public function testDeleteOfAnotherTokensSessionIsUnknownAndKeepsIt(): void
    {
        $rows    = new ArrayObject();
        $shared  = $this->sharedStore($rows);
        $session = $this->openSession($rows, self::TOKEN, $shared);

        $request = self::mcp('', self::TOKEN_B, $session)->withMethod('DELETE');
        $r = $this->realEndpoint($rows, [], $shared)->handle($request);
        self::assertSame(404, $r->getStatusCode(), (string)$r->getBody());
        self::assertCount(1, $rows, 'the session of token A stays');
    }

    /** A session written before sessions recorded who opened them is unknown, also to its own token. */
    public function testSessionWithoutARecordedPrincipalIsUnknown(): void
    {
        $rows    = new ArrayObject();
        $session = $this->openSession($rows, self::TOKEN);
        $id      = $session['Mcp-Session-Id'];
        $data    = json_decode($rows[$id][1], true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('principal', $data['_mcp'] ?? []);
        unset($data['_mcp']['principal']);
        $rows[$id] = [$rows[$id][0], json_encode($data, JSON_THROW_ON_ERROR)];

        $list = $this->realEndpoint($rows)->handle(self::mcp(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], self::TOKEN, $session));
        self::assertSame(404, $list->getStatusCode(), (string)$list->getBody());
        self::assertArrayNotHasKey('result', json_decode((string)$list->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    /** A session table that cannot be read is 503 (retry), not 404 (new session). */
    public function testUnreadableSessionTableIs503(): void
    {
        require_once dirname(__DIR__, 3) . '/classes/expmcpsessionstore.php';
        $db = new class {
            public function arrayQuery(string $sql, array $params = []): array|false { return false; }
            public function escapeString(string $s): string { return addslashes($s); }
        };
        $storeFor = static fn (int $tokenId): \Mcp\Server\Session\SessionStoreInterface => new expMcpDatabaseSessionStore($tokenId, 3600, $db, static fn (): int => 1000);

        $r = $this->realEndpoint(new ArrayObject(), [], $storeFor)->handle(self::mcp(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], self::TOKEN,
            ['Mcp-Session-Id' => '00000000-0000-4000-8000-000000000000', 'MCP-Protocol-Version' => '2025-11-25']));
        self::assertSame(503, $r->getStatusCode(), (string)$r->getBody());
        self::assertArrayNotHasKey('result', json_decode((string)$r->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertNoStore($r);
    }

    public function testMalformedSessionIdIsUnknown(): void
    {
        $rows = new ArrayObject();
        $r = $this->realEndpoint($rows)->handle(self::mcp(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], self::TOKEN,
            ['Mcp-Session-Id' => '../x', 'MCP-Protocol-Version' => '2025-11-25']));
        self::assertSame(404, $r->getStatusCode(), (string)$r->getBody());
        self::assertArrayHasKey('error', json_decode((string)$r->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertNotContains('../x', $this->storeQueries);
        self::assertSame([], $this->storeQueries);
        self::assertNoStore($r);
    }

    public function testBodyLimitBoundary(): void
    {
        $body  = json_encode(ExpMcpTestSupport::initialize(1, '2025-11-25'), JSON_THROW_ON_ERROR);
        $limit = 1024;
        $exact = $body . str_repeat(' ', $limit - strlen($body));
        self::assertSame($limit, strlen($exact));

        $ok = $this->realEndpoint(new ArrayObject(), ['max_body_bytes' => $limit])->handle(self::mcp($exact, self::TOKEN));
        self::assertSame(200, $ok->getStatusCode(), (string)$ok->getBody());

        $rows = new ArrayObject();
        $big  = $this->realEndpoint($rows, ['max_body_bytes' => $limit])->handle(self::mcp($exact . ' ', self::TOKEN));
        self::assertSame(413, $big->getStatusCode(), (string)$big->getBody());
        self::assertCount(0, $rows);
        self::assertNoStore($big);
    }

    public function testPrincipalIsResetAfterHandle(): void
    {
        $before = expMcpPrincipal::current();
        $this->realEndpoint(new ArrayObject())->handle(self::mcp(ExpMcpTestSupport::initialize(1, '2025-11-25'), self::TOKEN));
        self::assertSame($before, expMcpPrincipal::current());
    }

    public function testListenersAreRegisteredOncePerRequest(): void
    {
        $rows = new ArrayObject();
        $this->openSession($rows, self::TOKEN);
        self::assertSame(2, $this->registrations);

        $this->realEndpoint($rows)->handle(self::mcp(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], 'not-a-token'));
        self::assertSame(3, $this->registrations, 'registered before verification, also for a refused request');
    }

    public function testSetCookieIsStrippedFromTheAnswer(): void
    {
        $r = $this->realEndpoint(new ArrayObject())->handle(self::mcp(ExpMcpTestSupport::initialize(1, '2025-11-25'), self::TOKEN));
        self::assertNoStore($r);
    }

    /** An endpoint like realEndpoint() whose server reads $security; records the principals it was built for. */
    private function securityEndpoint(ArrayObject $rows, array $security, array &$principals = []): expMcpEndpoint
    {
        $f = new HttpFactory();
        $verify = static fn (string $token): expMcpPrincipal => new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'http', 7, 'agent', 3, 'abcdefgh');
        $build = static function (expMcpPrincipal $principal, \Mcp\Server\Session\SessionStoreInterface $store) use ($security, &$principals): \Mcp\Server\Server {
            $principals[] = $principal;
            $ini = ExpMcpTestSupport::ini(['Security' => $security + ['AllowedSiteAccesses' => ['sa']]]);
            $factory = new expMcpServerFactory($ini, new Psr\Log\NullLogger(), new expMcpSecurity($ini, false, 'http'), 'sa', 'core');

            return $factory->setSessionStore($store)->build();
        };
        $storeFor = function (int $tokenId) use ($rows): \Mcp\Server\Session\SessionStoreInterface {
            return new ExpMcpTokenBoundArrayStore($rows, $tokenId, $this->storeQueries);
        };

        return new expMcpEndpoint($this->settings(), 'sa', $verify, $build, $storeFor, $f, $f, new Psr\Log\NullLogger());
    }

    /** Initialize, acknowledge, then one request; returns the decoded answer of that request. */
    private function inSession(array $security, array $body, ?ResponseInterface &$raw = null, array &$principals = []): array
    {
        $rows = new ArrayObject();
        $init = $this->securityEndpoint($rows, $security, $principals)->handle(self::mcp(ExpMcpTestSupport::initialize(1, '2025-11-25'), self::TOKEN));
        self::assertSame(200, $init->getStatusCode(), (string)$init->getBody());
        self::assertNoStore($init);
        $session = ['Mcp-Session-Id' => $init->getHeaderLine('Mcp-Session-Id'), 'MCP-Protocol-Version' => '2025-11-25'];
        $this->securityEndpoint($rows, $security, $principals)->handle(self::mcp(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], self::TOKEN, $session));
        $raw = $this->securityEndpoint($rows, $security, $principals)->handle(self::mcp($body, self::TOKEN, $session));
        self::assertNoStore($raw);

        return json_decode((string)$raw->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testWriteToolsFollowTheHttpWriteRule(): void
    {
        $list = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'];
        $off  = ['AllowWrite' => 'true', 'AllowHttpWrite' => 'false', 'WriteUserLogin' => 'writer'];
        $on   = ['AllowWrite' => 'true', 'AllowHttpWrite' => 'true', 'WriteUserLogin' => 'writer'];

        $names = array_column($this->inSession($off, $list)['result']['tools'], 'name');
        self::assertContains('exp_system_info', $names);
        self::assertSame([], array_values(array_filter($names, static fn (string $n): bool => str_ends_with($n, '_write'))));

        $call = $this->inSession($off, ExpMcpTestSupport::call(3, 'exp_content_write', ['action' => 'delete', 'object_id' => 1]));
        self::assertArrayNotHasKey('result', $call);
        self::assertMatchesRegularExpression('/unknown tool|not found/i', (string)($call['error']['message'] ?? ''));

        self::assertContains('exp_content_write', array_column($this->inSession($on, $list)['result']['tools'], 'name'));
    }

    public function testCookieUserIsIgnored(): void
    {
        $hadGlobal = array_key_exists('eZUserGlobalInstance_', $GLOBALS);
        $before    = $GLOBALS['eZUserGlobalInstance_'] ?? null;
        $admin     = new stdClass();
        $GLOBALS['eZUserGlobalInstance_'] = $admin;
        $principals = [];
        try {
            $this->inSession([], ExpMcpTestSupport::call(3, 'exp_system_info'), $raw, $principals);
            self::assertNotSame([], $principals);
            foreach ($principals as $principal) {
                self::assertSame(7, $principal->userId(), 'the token user, not the signed-in one');
            }
            self::assertFalse($raw->hasHeader('Set-Cookie'));
            self::assertSame($admin, $GLOBALS['eZUserGlobalInstance_'], 'the cookie user is left as it was');
            self::assertFalse(expMcpWriteGuard::sessionFreeActive(), 'reset after handle()');
        } finally {
            if ($hadGlobal) {
                $GLOBALS['eZUserGlobalInstance_'] = $before;
            } else {
                unset($GLOBALS['eZUserGlobalInstance_']);
            }
        }
    }

    public function testRequestFromGlobalsReadsRedirectAuthorization(): void
    {
        $f = new HttpFactory();
        $r = expMcpEndpoint::requestFromGlobals([
            'REQUEST_METHOD'              => 'POST',
            'REQUEST_URI'                 => '/index.php/sa/mcp/endpoint?x=1',
            'HTTP_HOST'                   => 'mcp.example.test',
            'CONTENT_TYPE'                => 'application/json',
            'CONTENT_LENGTH'              => '2',
            'HTTP_MCP_SESSION_ID'         => 'abc',
            'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer ' . self::TOKEN,
        ], '{}', $f, $f);

        self::assertSame('POST', $r->getMethod());
        self::assertSame('/index.php/sa/mcp/endpoint', $r->getUri()->getPath());
        self::assertSame('mcp.example.test', $r->getHeaderLine('Host'));
        self::assertSame('application/json', $r->getHeaderLine('Content-Type'));
        self::assertSame('2', $r->getHeaderLine('Content-Length'));
        self::assertSame('abc', $r->getHeaderLine('Mcp-Session-Id'));
        self::assertSame('Bearer ' . self::TOKEN, $r->getHeaderLine('Authorization'));
        self::assertSame('{}', (string)$r->getBody());
    }

    public function testRequestFromGlobalsPrefersDirectAuthorization(): void
    {
        $f = new HttpFactory();
        $r = expMcpEndpoint::requestFromGlobals([
            'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/mcp', 'HTTP_HOST' => 'mcp.example.test',
            'HTTP_AUTHORIZATION' => 'Bearer one', 'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer two',
        ], '', $f, $f);
        self::assertSame('Bearer one', $r->getHeaderLine('Authorization'));
    }

    public function testRequestFromGlobalsNeverTakesAQueryToken(): void
    {
        $f = new HttpFactory();
        $r = expMcpEndpoint::requestFromGlobals([
            'REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'mcp.example.test',
            'REQUEST_URI' => '/mcp?access_token=' . self::TOKEN . '&token=' . self::TOKEN,
            'QUERY_STRING' => 'access_token=' . self::TOKEN . '&token=' . self::TOKEN,
        ], '', $f, $f);
        self::assertFalse($r->hasHeader('Authorization'));

        $response = $this->endpoint()->handle($r);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame([], $this->verified);
    }
}

/**
 * The array store bound to a token id, as the database store binds a row to
 * the token that opened it: rows of another token do not exist for it.
 * Records every session id it is asked about.
 */
final class ExpMcpTokenBoundArrayStore implements \Mcp\Server\Session\SessionStoreInterface
{
    public function __construct(private readonly ArrayObject $rows, private readonly int $tokenId, private array &$queries)
    {
    }

    private function own(\Symfony\Component\Uid\Uuid $id): ?string
    {
        $key = $id->toRfc4122();
        $this->queries[] = $key;
        $row = $this->rows[$key] ?? null;

        return is_array($row) && $row[0] === $this->tokenId ? $row[1] : null;
    }

    public function exists(\Symfony\Component\Uid\Uuid $id): bool
    {
        return $this->own($id) !== null;
    }

    public function read(\Symfony\Component\Uid\Uuid $id): string|false
    {
        return $this->own($id) ?? false;
    }

    public function write(\Symfony\Component\Uid\Uuid $id, string $data): bool
    {
        $key = $id->toRfc4122();
        $this->queries[] = $key;
        if (isset($this->rows[$key]) && $this->rows[$key][0] !== $this->tokenId) {
            return false;
        }
        $this->rows[$key] = [$this->tokenId, $data];

        return true;
    }

    public function destroy(\Symfony\Component\Uid\Uuid $id): bool
    {
        if ($this->own($id) !== null) {
            unset($this->rows[$id->toRfc4122()]);
        }

        return true;
    }

    public function gc(): array
    {
        return [];
    }
}
