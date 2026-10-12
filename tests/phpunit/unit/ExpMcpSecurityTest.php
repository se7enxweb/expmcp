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
        self::assertFalse($security->siteAccessAllowed('lernapp'));
        $this->expectException(RuntimeException::class);
        $security->assertSiteAccessAllowed('lernapp');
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
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('writeGates')]
    public function testWriteNeedsIniFlagAndStdio(string $allowWrite, bool $flag, string $transport, bool $open): void
    {
        $security = new expMcpSecurity(ExpMcpTestSupport::ini(['Security' => ['AllowWrite' => $allowWrite]]), $flag, $transport);
        self::assertSame($open, $security->writeEnabled());
        self::assertSame($open, $security->writeBlockedReasons() === []);
    }

    public function testHttpIsOffAndRestrictedToLoopbackByDefault(): void
    {
        $ini = ExpMcpTestSupport::ini();
        self::assertFalse(expMcpSettings::flag($ini, 'TransportSettings', 'AllowHttp', true), 'AllowHttp must ship as false');
        self::assertSame(['localhost', '127.0.0.1', '[::1]'], expMcpSettings::listSetting($ini, 'TransportSettings', 'AllowedHosts'));
        self::assertSame('', (string) expMcpSettings::value($ini, 'TransportSettings', 'HttpToken', ''));
    }

    public function testServerScriptRefusesHttpWithoutTheSwitch(): void
    {
        $server = (string) file_get_contents(dirname(__DIR__, 3) . '/bin/php/server.php');
        self::assertMatchesRegularExpression(
            "/\\\$transportName === 'http' && !expMcpSettings::flag\\( \\\$ini, 'TransportSettings', 'AllowHttp', false \\)/",
            $server
        );
        self::assertStringContainsString('new expMcpHttpTransport(', $server);
        self::assertStringNotContainsString('new PhpMcp\\Server\\Transports\\StreamableHttpServerTransport(', $server);
    }

    public function testHostOf(): void
    {
        $this->requireSdk();
        self::assertSame('localhost', expMcpHttpTransport::hostOf('LocalHost:8080'));
        self::assertSame('[::1]', expMcpHttpTransport::hostOf('[::1]:8080'));
        self::assertSame('127.0.0.1', expMcpHttpTransport::hostOf('127.0.0.1'));
        self::assertSame('', expMcpHttpTransport::hostOf(''));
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
        $refusal = expMcpHttpTransport::refusal($host, $origin, $authorization, ['localhost', '127.0.0.1', '[::1]'], $token, $allowedOrigins, $method);
        self::assertSame($status, $refusal['status'] ?? null);
    }

    public function testNormalizeOrigin(): void
    {
        $this->requireSdk();
        self::assertSame('http://localhost:3000', expMcpHttpTransport::normalizeOrigin(' HTTP://LocalHost:3000/ '));
        self::assertSame('https://example.org', expMcpHttpTransport::normalizeOrigin('https://example.org:443'));
        self::assertSame('http://[::1]:3000', expMcpHttpTransport::normalizeOrigin('http://[::1]:3000'));
        self::assertSame('', expMcpHttpTransport::normalizeOrigin('null'));
        self::assertSame('', expMcpHttpTransport::normalizeOrigin('localhost:3000'));
        self::assertSame('', expMcpHttpTransport::normalizeOrigin('http://localhost:3000/path'));
        self::assertSame('', expMcpHttpTransport::normalizeOrigin('http://user@localhost:3000'));
    }

    public function testInstalledSdkHasWhatTheTransportUses(): void
    {
        $this->requireSdk();
        expMcpHttpTransport::assertSdkShape();
        self::addToAssertionCount(1);
    }

    public function testTransportRefusesAnSdkWithoutItsMembers(): void
    {
        $this->requireSdk();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ExpMcpFakeTransport::$listening');
        expMcpHttpTransport::assertSdkShape(ExpMcpFakeTransport::class);
    }

    public function testTransportRefusesASecondWayToStart(): void
    {
        $this->requireSdk();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ExpMcpFakeTransportInterface::start() is new');
        expMcpHttpTransport::assertSdkShape(PhpMcp\Server\Transports\StreamableHttpServerTransport::class, ExpMcpFakeTransportInterface::class);
    }

    private function requireSdk(): void
    {
        if (!class_exists('expMcpHttpTransport', false)) {
            self::markTestSkipped('php-mcp/server is not loadable here');
        }
    }
}

/** A transport class of an SDK that renamed what listen() uses. */
final class ExpMcpFakeTransport
{
    private bool $isListening = false;
}

/** A transport interface with a second way to start. */
interface ExpMcpFakeTransportInterface
{
    public function listen(): void;

    public function start(): void;

    public function close(): void;
}
