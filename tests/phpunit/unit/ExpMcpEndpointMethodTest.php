<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Methods MCP does not use are answered 405 by the endpoint itself, with a
 * valid token, before any tool runs.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 */
final class ExpMcpEndpointMethodTest extends TestCase
{
    private const TOKEN = 'expmcp_abcdefgh_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    private int $toolRuns = 0;

    private int $verified = 0;

    private ?\Mcp\Server\Session\SessionStoreInterface $sessions = null;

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
    }

    protected function tearDown(): void
    {
        expMcpTokenService::resetFailureListeners();
    }

    private function endpoint(): expMcpEndpoint
    {
        $f = new HttpFactory();
        $verify = function (string $token): expMcpPrincipal {
            $this->verified++;
            return new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'http', 7, 'agent', 3, 'abcdefgh');
        };
        $build = function (expMcpPrincipal $principal, \Mcp\Server\Session\SessionStoreInterface $store): \Mcp\Server\Server {
            return \Mcp\Server\Server::builder()
                ->setServerInfo('t', '1')
                ->setSession($store)
                ->addTool(function (): string {
                    $this->toolRuns++;
                    return 'ran';
                }, 'probe', null, 'counts its runs')
                ->build();
        };
        $this->sessions ??= new \Mcp\Server\Session\InMemorySessionStore();
        $store = fn(int $tokenId): \Mcp\Server\Session\SessionStoreInterface => $this->sessions;

        return new expMcpEndpoint([
            'enabled'              => true,
            'allowed_siteaccesses' => ['sa'],
            'allowed_hosts'        => ['mcp.example.test'],
            'allowed_origins'      => [],
            'max_body_bytes'       => 4194304,
            'session_ttl'          => 3600,
            'profile'              => '',
            'shared_token'         => '',
        ], 'sa', $verify, $build, $store, $f, $f, new Psr\Log\NullLogger());
    }

    private static function request(string $method, array $body, array $headers = []): ServerRequest
    {
        return new ServerRequest($method, '/index.php/sa/mcp/endpoint', $headers + [
            'Host'          => 'mcp.example.test',
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json, text/event-stream',
            'Authorization' => 'Bearer ' . self::TOKEN,
        ], json_encode($body, JSON_THROW_ON_ERROR));
    }

    /** The probe is reachable: with POST in a session it runs, so a zero count below means something. */
    /** An initialised session: its headers. */
    private function openSession(): array
    {
        $init = $this->endpoint()->handle(self::request('POST', ExpMcpTestSupport::initialize(1, '2025-11-25')));
        self::assertSame(200, $init->getStatusCode(), (string)$init->getBody());
        $session = ['Mcp-Session-Id' => $init->getHeaderLine('Mcp-Session-Id'), 'MCP-Protocol-Version' => '2025-11-25'];
        self::assertNotSame('', $session['Mcp-Session-Id']);
        $ack = $this->endpoint()->handle(self::request('POST', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $session));
        self::assertLessThan(300, $ack->getStatusCode(), (string)$ack->getBody());

        return $session;
    }

    public function testProbeRunsOnPost(): void
    {
        $session = $this->openSession();
        $r = $this->endpoint()->handle(self::request('POST', ExpMcpTestSupport::call(2, 'probe'), $session));

        self::assertSame(200, $r->getStatusCode(), (string)$r->getBody());
        self::assertSame(1, $this->toolRuns);
    }

    /** @return array<string, array{string}> */
    public static function methods(): array
    {
        return ['PUT' => ['PUT'], 'PATCH' => ['PATCH']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('methods')]
    public function testUnexpectedMethodIs405WithoutRunningATool(string $method): void
    {
        // A valid token and an open session: only the method stands in the way.
        $session = $this->openSession();
        $verifiedBefore = $this->verified;
        $r = $this->endpoint()->handle(self::request($method, ExpMcpTestSupport::call(2, 'probe'), $session));

        self::assertSame(405, $r->getStatusCode(), (string)$r->getBody());
        self::assertSame($verifiedBefore + 1, $this->verified, 'the token was valid: the method decides, not the sign-in');
        self::assertSame(0, $this->toolRuns, 'no tool handler ran');
        self::assertStringContainsString('POST', $r->getHeaderLine('Allow'));
    }

    public function testDeleteOfAnUnknownSessionIs404(): void
    {
        $this->openSession();
        $r = $this->endpoint()->handle(self::request('DELETE', [], [
            'Mcp-Session-Id' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(),
            'MCP-Protocol-Version' => '2025-11-25',
        ]));

        self::assertSame(404, $r->getStatusCode(), (string)$r->getBody());
        self::assertSame(0, $this->toolRuns);
    }
}
