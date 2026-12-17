<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * The gates: siteaccess allowlist, write gate (INI, flag, transport), the
 * HTTP switch and the Host/Origin/token check in front of the HTTP transport.
 */
final class ExpMcpSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
    }

    public function testEmptyAllowlistDeniesEverySiteaccess(): void
    {
        $security = new expMcpSecurity(ExpMcpTestSupport::ini(), false);
        self::assertSame([], $security->allowedSiteAccesses());
        self::assertFalse($security->siteAccessAllowed('example'));
        $this->expectException(RuntimeException::class);
        $security->assertSiteAccessAllowed('example');
    }

    public function testAllowlistAdmitsOnlyItsNames(): void
    {
        $security = new expMcpSecurity(ExpMcpTestSupport::ini(['Security' => ['AllowedSiteAccesses' => ['a', '']]]), false);
        self::assertSame(['a'], $security->allowedSiteAccesses());
        self::assertTrue($security->siteAccessAllowed('a'));
        self::assertFalse($security->siteAccessAllowed('b'));
    }

    /**
     * @return iterable<string, array{string, bool, string, bool}>
     */
    public static function writeGates(): iterable
    {
        yield 'shipped default' => ['false', true, 'stdio', false];
        yield 'ini only' => ['true', false, 'stdio', false];
        yield 'flag only' => ['false', true, 'stdio', false];
        yield 'ini and flag on stdio' => ['true', true, 'stdio', true];
        yield 'ini and flag on http' => ['true', true, 'http', false];
        yield 'bridge' => ['true', true, expMcpSecurity::TRANSPORT_BRIDGE, false];
        yield 'not exactly true' => ['yes', true, 'stdio', false];
        yield 'http with both ini switches, no flag' => ['true', false, 'http', true, 'true'];
        yield 'http with both ini switches and the flag' => ['true', true, 'http', true, 'true'];
        yield 'http without AllowHttpWrite' => ['true', false, 'http', false, 'false'];
        yield 'http AllowHttpWrite without AllowWrite' => ['false', false, 'http', false, 'true'];
        yield 'http AllowHttpWrite not exactly true' => ['true', false, 'http', false, 'yes'];
        yield 'bridge never, even with AllowHttpWrite' => ['true', true, expMcpSecurity::TRANSPORT_BRIDGE, false, 'true'];
        yield 'stdio ignores AllowHttpWrite' => ['true', true, 'stdio', true, 'false'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('writeGates')]
    public function testWriteNeedsIniFlagAndStdio(string $allowWrite, bool $flag, string $transport, bool $open, string $allowHttpWrite = 'false'): void
    {
        $security = new expMcpSecurity(ExpMcpTestSupport::ini(['Security' => ['AllowWrite' => $allowWrite, 'AllowHttpWrite' => $allowHttpWrite]]), $flag, $transport);
        self::assertSame($open, $security->writeEnabled());
        self::assertSame($open, $security->writeBlockedReasons() === []);
    }

    public function testHttpBlockedReasonNamesAllowHttpWrite(): void
    {
        $security = new expMcpSecurity(ExpMcpTestSupport::ini(['Security' => ['AllowWrite' => 'true']]), false, 'http');
        $reasons = implode(' | ', $security->writeBlockedReasons());
        self::assertStringContainsString('[Security] AllowHttpWrite', $reasons);
        self::assertStringNotContainsString('--allow-write', $reasons);
    }

    public function testHttpWriteStaysClosedWhenAllowHttpWriteKeyIsAbsent(): void
    {
        // Built without the shipped file: it now carries AllowHttpWrite=false.
        $ini = new eZINI('expmcp.ini', ['Security' => ['AllowWrite' => 'true']]);
        self::assertFalse($ini->hasVariable('Security', 'AllowHttpWrite'));
        $security = new expMcpSecurity($ini, true, 'http');
        self::assertFalse($security->writeEnabled());
        self::assertNotSame([], $security->writeBlockedReasons());
    }

    public function testBridgeNeverWrites(): void
    {
        $security = new expMcpSecurity(ExpMcpTestSupport::ini(['Security' => ['AllowWrite' => 'true', 'AllowHttpWrite' => 'true']]), true, expMcpSecurity::TRANSPORT_BRIDGE);
        foreach ([expMcpPrincipal::KIND_TOKEN, expMcpPrincipal::KIND_SHARED, expMcpPrincipal::KIND_LEGACY] as $kind) {
            self::assertFalse($security->principalMayWrite(new expMcpPrincipal($kind, expMcpSecurity::TRANSPORT_BRIDGE)), $kind);
        }
    }

    public function testServerScriptRefusesAllowWriteOverHttpAndNamesTheHttpSwitch(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/bin/php/server.php');
        self::assertStringContainsString("--allow-write cannot be combined with the '{\$transportName}' transport", $source);
        self::assertStringContainsString('[Security] AllowHttpWrite=true', $source);
    }

    public function testPrincipalMayWrite(): void
    {
        $security = static fn(string $t) => new expMcpSecurity(ExpMcpTestSupport::ini(), false, $t);
        $make = static fn(string $kind, string $t) => new expMcpPrincipal($kind, $t);
        foreach ([expMcpPrincipal::KIND_LEGACY, expMcpPrincipal::KIND_SHARED] as $kind) {
            self::assertFalse($security('http')->principalMayWrite($make($kind, 'http')), $kind . ' over http');
            self::assertTrue($security('stdio')->principalMayWrite($make($kind, 'stdio')), $kind . ' over stdio');
        }
        self::assertTrue($security('http')->principalMayWrite($make(expMcpPrincipal::KIND_TOKEN, 'http')));
        self::assertTrue($security('stdio')->principalMayWrite($make(expMcpPrincipal::KIND_TOKEN, 'stdio')));
    }

    public function testHttpIsOffAndRestrictedToLoopbackByDefault(): void
    {
        $ini = ExpMcpTestSupport::ini();
        self::assertFalse(expMcpSettings::flag($ini, 'TransportSettings', 'AllowHttp', true), 'AllowHttp must ship as false');
        self::assertSame(['localhost', '127.0.0.1', '[::1]'], expMcpSettings::listSetting($ini, 'TransportSettings', 'AllowedHosts'));
        self::assertSame('', (string) expMcpSettings::value($ini, 'TransportSettings', 'HttpToken', ''));
    }

    public function testShippedTokenDefaults(): void
    {
        $ini = ExpMcpTestSupport::ini();
        self::assertSame('90', (string) expMcpSettings::value($ini, 'TokenSettings', 'DefaultLifetimeDays', ''));
        self::assertSame('365', (string) expMcpSettings::value($ini, 'TokenSettings', 'MaxLifetimeDays', ''));
        self::assertSame('60', (string) expMcpSettings::value($ini, 'TokenSettings', 'LastUsedInterval', ''));
        self::assertTrue($ini->hasVariable('Security', 'AllowHttpWrite'), 'AllowHttpWrite must be an active line');
        self::assertFalse(expMcpSettings::flag($ini, 'Security', 'AllowHttpWrite', true), 'AllowHttpWrite must ship as false');
        self::assertSame('', (string) expMcpSettings::value($ini, 'TransportSettings', 'HttpToken', ''));
    }

    public function testShippedAuditDefaults(): void
    {
        $ini = ExpMcpTestSupport::ini();
        self::assertTrue($ini->hasVariable('Audit', 'RequireAuditStore'), 'RequireAuditStore must be an active line');
        self::assertTrue(expMcpSettings::flag($ini, 'Audit', 'RequireAuditStore', false), 'RequireAuditStore must ship as true');
        self::assertSame('8192', (string) expMcpSettings::value($ini, 'Audit', 'MaxArgumentBytes', ''));
        self::assertSame('60', (string) expMcpSettings::value($ini, 'Audit', 'MaxAuthFailedPerMinute', ''));
        self::assertSame('365', (string) expMcpSettings::value($ini, 'Audit', 'RetentionDays', ''));
    }

    public function testServerScriptRefusesHttpWithoutTheSwitch(): void
    {
        $server = (string) file_get_contents(dirname(__DIR__, 3) . '/bin/php/server.php');
        self::assertMatchesRegularExpression(
            "/\\\$transportName === 'http' && !expMcpSettings::flag\\( \\\$ini, 'TransportSettings', 'AllowHttp', false \\)/",
            $server
        );
        // The listener requires the gate by its constructor's type; that
        // every request passes it is shown by ExpMcpHttpTransportTest and
        // ExpMcpHttpParserTest.
        self::assertStringContainsString('new expMcpHttpTransport(', $server);
    }

    public function testHostOf(): void
    {
        $this->requireSdk();
        self::assertSame('localhost', expMcpHttpGate::hostOf('LocalHost:8080'));
        self::assertSame('[::1]', expMcpHttpGate::hostOf('[::1]:8080'));
        self::assertSame('127.0.0.1', expMcpHttpGate::hostOf('127.0.0.1'));
        self::assertSame('', expMcpHttpGate::hostOf(''));
    }

    /**
     * @return iterable<string, array{?string, ?string, ?string, string, ?int, string[], string}>
     */
    public static function httpRequests(): iterable
    {
        $app = ['http://localhost:3000'];
        yield 'loopback, no origin' => ['127.0.0.1:8080', null, null, '', null, [], 'POST'];
        yield 'local origin, empty AllowedOrigins' => ['localhost:8080', 'http://localhost:3000', null, '', 403, [], 'POST'];
        yield 'own origin, empty AllowedOrigins' => ['localhost:8080', 'http://localhost:8080', null, '', 403, [], 'POST'];
        yield 'allowed origin' => ['localhost:8080', 'http://localhost:3000', null, '', null, $app, 'POST'];
        yield 'allowed origin, other case' => ['localhost:8080', 'HTTP://LocalHost:3000', null, '', null, $app, 'POST'];
        yield 'same host, other port' => ['localhost:8080', 'http://localhost:3001', null, '', 403, $app, 'POST'];
        yield 'same host, other scheme' => ['localhost:8080', 'https://localhost:3000', null, '', 403, $app, 'POST'];
        yield 'default port spelled out' => ['localhost:8080', 'http://localhost:80', null, '', null, ['http://localhost'], 'POST'];
        yield 'ipv6 loopback origin' => ['[::1]:8080', 'http://[::1]:3000', null, '', null, ['http://[::1]:3000'], 'POST'];
        yield 'rebound host name' => ['evil.example:8080', null, null, '', 403, [], 'POST'];
        yield 'missing host' => [null, null, null, '', 403, [], 'POST'];
        yield 'foreign origin' => ['localhost:8080', 'https://evil.example', null, '', 403, $app, 'POST'];
        yield 'opaque origin' => ['localhost:8080', 'null', null, '', 403, ['null'], 'POST'];
        yield 'token missing' => ['localhost:8080', null, null, 's3cr3t', 401, [], 'POST'];
        yield 'token wrong' => ['localhost:8080', null, 'Bearer nope', 's3cr3t', 401, [], 'POST'];
        yield 'token right' => ['localhost:8080', null, 'Bearer s3cr3t', 's3cr3t', null, [], 'POST'];
        yield 'allowed origin still needs the token' => ['localhost:8080', 'http://localhost:3000', null, 's3cr3t', 401, $app, 'POST'];
        yield 'preflight, allowed origin, no token' => ['localhost:8080', 'http://localhost:3000', null, 's3cr3t', null, $app, 'OPTIONS'];
        yield 'preflight, foreign origin' => ['localhost:8080', 'http://localhost:3001', null, '', 403, $app, 'OPTIONS'];
        yield 'preflight, empty AllowedOrigins' => ['localhost:8080', 'http://localhost:3000', null, '', 403, [], 'OPTIONS'];
        yield 'preflight without origin' => ['localhost:8080', null, null, '', 403, $app, 'OPTIONS'];
        yield 'preflight, rebound host' => ['evil.example:8080', 'http://localhost:3000', null, '', 403, $app, 'OPTIONS'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('httpRequests')]
    public function testHttpGate(?string $host, ?string $origin, ?string $authorization, string $token, ?int $status,
                                 array $allowedOrigins, string $method): void
    {
        $this->requireSdk();
        // Host and Origin are the subject here, so a caller without a token is admitted (AllowAnonymousHttp=true).
        $refusal = expMcpHttpGate::refusal($host, $origin, $authorization, ['localhost', '127.0.0.1', '[::1]'], $token, $allowedOrigins, $method, null, true);
        self::assertSame($status, $refusal['status'] ?? null);
    }

    /**
     * @return iterable<string, array{?string, string, ?int, bool}>
     */
    public static function agentTokenRequests(): iterable
    {
        yield 'valid agent token' => ['Bearer expmcp_good', '', null, false];
        yield 'valid agent token, shared set' => ['Bearer expmcp_good', 's3cr3t', null, false];
        yield 'wrong agent token' => ['Bearer expmcp_bad', '', 401, true];
        yield 'agent token plus junk' => ['Bearer expmcp_bad junk', '', 401, true];
        yield 'two bearers joined' => ['Bearer a, Bearer b', '', 401, true];
        yield 'bare Bearer' => ['Bearer', '', 401, true];
        yield 'Basic scheme' => ['Basic x', '', 401, true];
        yield 'wrong agent token, shared set' => ['Bearer expmcp_bad', 's3cr3t', 401, true];
        yield 'no policy' => ['Bearer expmcp_nopolicy', '', 403, false];
        yield 'shared token still passes' => ['Bearer s3cr3t', 's3cr3t', null, false];
        yield 'other bearer, no shared token' => ['Bearer whatever', '', 401, true];
        yield 'no bearer, no shared token: refused by default' => [null, '', 401, true];
        yield 'no bearer, shared token set' => [null, 's3cr3t', 401, true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('agentTokenRequests')]
    public function testHttpGateAgentTokens(?string $authorization, string $token, ?int $status, bool $challenge): void
    {
        $this->requireSdk();
        $verify = static function (string $bearer): expMcpPrincipal {
            if ($bearer === 'expmcp_good') {
                return new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'http', 7, 'agent', 3, 'expmcp_good');
            }
            throw new expMcpAuthException($bearer === 'expmcp_nopolicy' ? expMcpAuthException::NO_POLICY : expMcpAuthException::UNKNOWN, 'expmcp_xx');
        };
        $refusal = expMcpHttpGate::refusal('localhost:8080', null, $authorization, ['localhost'], $token, [], 'POST', $verify);
        self::assertSame($status, $refusal['status'] ?? null);
        self::assertSame($challenge, $refusal['challenge'] ?? false);
    }

    public function testPrincipalKinds(): void
    {
        $this->requireSdk();
        $f = new \GuzzleHttp\Psr7\HttpFactory();
        $gate = new expMcpHttpGate(['localhost'], 's3cr3t', [], '/mcp', $f, $f, new Psr\Log\NullLogger());
        $req = new \GuzzleHttp\Psr7\ServerRequest('POST', 'http://localhost/mcp', ['Host' => 'localhost', 'Authorization' => 'Bearer s3cr3t']);
        self::assertNull($gate->check($req));
        self::assertSame(expMcpPrincipal::KIND_SHARED, $gate->principal()->kind());
        $open = new expMcpHttpGate(['localhost'], '', [], '/mcp', $f, $f, new Psr\Log\NullLogger(), null, [], true);
        self::assertNull($open->check(new \GuzzleHttp\Psr7\ServerRequest('POST', 'http://localhost/mcp', ['Host' => 'localhost'])));
        self::assertSame(expMcpPrincipal::KIND_LEGACY, $open->principal()->kind());
    }

    public function testAnonymousCallerIsAdmittedOnlyWhenAllowed(): void
    {
        $this->requireSdk();
        $f = new \GuzzleHttp\Psr7\HttpFactory();
        $req = new \GuzzleHttp\Psr7\ServerRequest('POST', 'http://localhost/mcp', ['Host' => 'localhost']);

        $closed = new expMcpHttpGate(['localhost'], '', [], '/mcp', $f, $f, new Psr\Log\NullLogger());
        $response = $closed->check($req);
        self::assertNotNull($response);
        self::assertSame(401, $response->getStatusCode());
        self::assertNull($closed->principal());

        self::assertNull(expMcpHttpGate::refusal('localhost:8080', null, null, ['localhost'], '', [], 'POST', null, true));
    }

    public function testAgentTokenWithoutVerifierIsRefused(): void
    {
        $this->requireSdk();
        $refusal = expMcpHttpGate::refusal('localhost:8080', null, 'Bearer expmcp_good', ['localhost'], '');
        self::assertSame(401, $refusal['status'] ?? null);
    }

    public function testNormalizeOrigin(): void
    {
        $this->requireSdk();
        self::assertSame('http://localhost:3000', expMcpHttpGate::normalizeOrigin(' HTTP://LocalHost:3000/ '));
        self::assertSame('https://example.org', expMcpHttpGate::normalizeOrigin('https://example.org:443'));
        self::assertSame('http://[::1]:3000', expMcpHttpGate::normalizeOrigin('http://[::1]:3000'));
        self::assertSame('', expMcpHttpGate::normalizeOrigin('null'));
        self::assertSame('', expMcpHttpGate::normalizeOrigin('localhost:3000'));
        self::assertSame('', expMcpHttpGate::normalizeOrigin('http://localhost:3000/path'));
        self::assertSame('', expMcpHttpGate::normalizeOrigin('http://user@localhost:3000'));
    }

    private function requireSdk(): void
    {
        if (!class_exists('expMcpHttpGate', false)) {
            self::markTestSkipped('mcp/sdk is not loadable here');
        }
    }
}
