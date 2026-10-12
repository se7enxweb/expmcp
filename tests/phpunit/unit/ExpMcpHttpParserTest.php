<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * The raw HTTP side of expMcpHttpTransport over a socket pair: what it
 * refuses before a request reaches the gate or the SDK, the gate check
 * before the body, the read deadline, and what it writes back.
 */
final class ExpMcpHttpParserTest extends TestCase
{
    private const TOKEN = 'parser-token';

    /** @var resource|null client end */
    private $client = null;

    /** @var resource|null server end */
    private $server = null;

    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
        if (!class_exists('expMcpHttpTransport', false) || !class_exists(\GuzzleHttp\Psr7\HttpFactory::class)) {
            self::markTestSkipped('mcp/sdk or a PSR-17 implementation is not loadable here');
        }
        [$this->client, $this->server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    }

    protected function tearDown(): void
    {
        foreach ([$this->client, $this->server] as $end) {
            if (is_resource($end)) {
                fclose($end);
            }
        }
    }

    private function transport(float $deadline = 2.0): expMcpHttpTransport
    {
        $ini      = ExpMcpTestSupport::ini(['Security' => ['AllowedSiteAccesses' => ['sa']]]);
        $logger   = new Psr\Log\NullLogger();
        $server   = (new expMcpServerFactory($ini, $logger, new expMcpSecurity($ini, false, 'http'), 'sa', 'core'))->build();
        $factory  = new \GuzzleHttp\Psr7\HttpFactory();
        $gate     = new expMcpHttpGate(['localhost', '127.0.0.1'], self::TOKEN, [], '/mcp', $factory, $factory, $logger);

        return new expMcpHttpTransport($server, $gate, '127.0.0.1', 8080, '/mcp', $factory, $factory, $factory, $logger, $deadline);
    }

    /**
     * Sends $raw from the client end and lets the transport read it.
     *
     * @return ServerRequestInterface|ResponseInterface
     */
    private function read(string $raw, float $deadline = 2.0)
    {
        $connection = $this->server;
        if (strlen($raw) > 4096) {
            // More than a socket buffer holds while nobody reads: a file
            // stands in for the connection (always readable, then EOF).
            $file       = tempnam(sys_get_temp_dir(), 'expmcp-http-');
            file_put_contents($file, $raw);
            $connection = fopen($file, 'rb');
            unlink($file);
        } elseif ($raw !== '') {
            fwrite($this->client, $raw);
        }
        $method = new ReflectionMethod(expMcpHttpTransport::class, 'readRequest');

        return $method->invoke($this->transport($deadline), $connection, '127.0.0.1:50000');
    }

    /** What the transport has written to the client so far. */
    private function written(): string
    {
        stream_set_blocking($this->client, false);
        $out = (string) stream_get_contents($this->client);
        stream_set_blocking($this->client, true);

        return $out;
    }

    private static function head(array $headers, string $body = '', string $method = 'POST'): string
    {
        $lines = ["{$method} /mcp HTTP/1.1"];
        foreach ($headers as $header) {
            $lines[] = $header;
        }

        return implode("\r\n", $lines) . "\r\n\r\n" . $body;
    }

    private static function statusOf($result): ?int
    {
        return $result instanceof ResponseInterface ? $result->getStatusCode() : null;
    }

    public function testAWellFormedRequestIsRead(): void
    {
        $body   = '{"jsonrpc":"2.0","id":1,"method":"ping"}';
        $result = $this->read(self::head(['Host: 127.0.0.1:8080', 'Authorization: Bearer ' . self::TOKEN,
                                          'Content-Length: ' . strlen($body)], $body));

        self::assertInstanceOf(ServerRequestInterface::class, $result);
        self::assertSame($body, (string) $result->getBody());
        self::assertSame(['127.0.0.1:8080'], $result->getHeader('Host'));
    }

    public function testDuplicateHostIs400(): void
    {
        self::assertSame(400, self::statusOf($this->read(self::head(['Host: 127.0.0.1', 'Host: evil.example',
                                                                   'Authorization: Bearer ' . self::TOKEN]))));
    }

    public function testDuplicateContentLengthIs400(): void
    {
        self::assertSame(400, self::statusOf($this->read(self::head(['Host: 127.0.0.1', 'Authorization: Bearer ' . self::TOKEN,
                                                                   'Content-Length: 2', 'Content-Length: 4'], '{}{}'))));
    }

    public function testChunkWithoutCrlfIs400(): void
    {
        $result = $this->read(self::head(['Host: 127.0.0.1', 'Authorization: Bearer ' . self::TOKEN, 'Transfer-Encoding: chunked'],
                                         "2\r\n{}XX0\r\n\r\n"));
        self::assertSame(400, self::statusOf($result));
    }

    public function testChunkedBodyIsJoined(): void
    {
        $result = $this->read(self::head(['Host: 127.0.0.1', 'Authorization: Bearer ' . self::TOKEN, 'Transfer-Encoding: chunked'],
                                         "1\r\n{\r\n1;ext=1\r\n}\r\n0\r\n\r\n"));
        self::assertInstanceOf(ServerRequestInterface::class, $result);
        self::assertSame('{}', (string) $result->getBody());
    }

    public function testOversizedBodyIs413WithoutReadingIt(): void
    {
        $result = $this->read(self::head(['Host: 127.0.0.1', 'Authorization: Bearer ' . self::TOKEN,
                                          'Content-Length: ' . (expMcpHttpTransport::MAX_BODY_BYTES + 1)]));
        self::assertSame(413, self::statusOf($result));
    }

    public function testHeadOverTheLimitIs431(): void
    {
        $long   = 'X-Filler: ' . str_repeat('a', expMcpHttpTransport::MAX_HEADER_BYTES);
        $result = $this->read(self::head(['Host: 127.0.0.1', $long]));
        self::assertSame(431, self::statusOf($result));
    }

    public function testHeadJustOverTheLimitInOneReadIs431(): void
    {
        // The whole head arrives in one read; its length decides, not the
        // size of the buffer before the read.
        $filler = 'X-Filler: ' . str_repeat('a', expMcpHttpTransport::MAX_HEADER_BYTES - 40);
        $result = $this->read(self::head(['Host: 127.0.0.1', $filler, 'X-More: ' . str_repeat('b', 64)]));
        self::assertSame(431, self::statusOf($result));
    }

    public function testDrippingClientHits408AtTheDeadline(): void
    {
        // Half a head, then nothing: the per-request deadline answers, not a
        // per-read timeout that a byte every few seconds would renew.
        $started = microtime(true);
        $result  = $this->read("POST /mcp HTTP/1.1\r\nHost: 127.0.0.1\r\n", 0.3);
        $elapsed = microtime(true) - $started;

        self::assertSame(408, self::statusOf($result));
        // The deadline of 0.3 s decided, not the default one of READ_DEADLINE
        // seconds. No tight upper bound: a loaded runner may take longer.
        self::assertGreaterThanOrEqual(0.2, $elapsed);
        self::assertLessThan(expMcpHttpTransport::READ_DEADLINE, $elapsed);
    }

    public function testBodyThatNeverArrivesHits408(): void
    {
        $result = $this->read(self::head(['Host: 127.0.0.1', 'Authorization: Bearer ' . self::TOKEN, 'Content-Length: 100'], '{'), 0.3);
        self::assertSame(408, self::statusOf($result));
    }

    public function testExpectWithoutTokenGetsNo100Continue(): void
    {
        $result = $this->read(self::head(['Host: 127.0.0.1', 'Expect: 100-continue', 'Content-Length: 1000']));

        self::assertSame(401, self::statusOf($result));
        self::assertStringNotContainsString('100 Continue', $this->written());
    }

    public function testExpectFromAForeignHostGetsNo100Continue(): void
    {
        $result = $this->read(self::head(['Host: evil.example', 'Authorization: Bearer ' . self::TOKEN,
                                          'Expect: 100-continue', 'Content-Length: 1000']));

        self::assertSame(403, self::statusOf($result));
        self::assertStringNotContainsString('100 Continue', $this->written());
    }

    public function testExpectWithTokenGets100Continue(): void
    {
        $result = $this->read(self::head(['Host: 127.0.0.1', 'Authorization: Bearer ' . self::TOKEN,
                                          'Expect: 100-continue', 'Content-Length: 2'], '{}'));

        self::assertInstanceOf(ServerRequestInterface::class, $result);
        self::assertStringContainsString("HTTP/1.1 100 Continue\r\n\r\n", $this->written());
    }

    private function write(ResponseInterface $response): string
    {
        (new ReflectionMethod(expMcpHttpTransport::class, 'writeResponse'))->invoke($this->transport(), $this->server, $response);

        return $this->written();
    }

    public function testNoContentLengthOn204(): void
    {
        $raw = $this->write(new \GuzzleHttp\Psr7\Response(204, ['Access-Control-Allow-Origin' => 'http://localhost:3000']));

        self::assertStringStartsWith("HTTP/1.1 204 No Content\r\n", $raw);
        self::assertStringNotContainsStringIgnoringCase('Content-Length', $raw);
        self::assertStringEndsWith("Connection: close\r\n\r\n", $raw);
    }

    public function testAnswerCarriesLengthAndBody(): void
    {
        $raw = $this->write(new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json', 'Connection' => 'keep-alive'], '{"a":1}'));

        self::assertStringContainsString("Content-Length: 7\r\n", $raw);
        self::assertStringContainsString("Connection: close\r\n", $raw);
        self::assertStringNotContainsString('keep-alive', $raw);
        self::assertStringEndsWith("\r\n\r\n{\"a\":1}", $raw);
    }

    public function testHeaderValuesCannotInjectLines(): void
    {
        $raw  = $this->write(new ExpMcpRawHeaderResponse(['X-Note' => ["fine\r\nSet-Cookie: injected=1"]]));
        $head = explode("\r\n\r\n", $raw, 2)[0];

        self::assertStringContainsString("X-Note: fineSet-Cookie: injected=1\r\n", $head);
        foreach (explode("\r\n", $head) as $line) {
            self::assertStringStartsNotWith('Set-Cookie', $line);
        }
    }
}

/**
 * A response whose header values a PSR-7 implementation would have refused:
 * what writeResponse() must not pass on as separate lines.
 */
final class ExpMcpRawHeaderResponse implements ResponseInterface
{
    private \GuzzleHttp\Psr7\Response $inner;

    /** @param array<string, string[]> $headers */
    public function __construct(private array $headers)
    {
        $this->inner = new \GuzzleHttp\Psr7\Response(200, [], 'ok');
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function withoutHeader($name): static
    {
        $copy = clone $this;
        foreach (array_keys($copy->headers) as $key) {
            if (strcasecmp($key, $name) === 0) {
                unset($copy->headers[$key]);
            }
        }

        return $copy;
    }

    public function getStatusCode(): int { return 200; }
    public function getReasonPhrase(): string { return 'OK'; }
    public function getBody(): Psr\Http\Message\StreamInterface { return $this->inner->getBody(); }
    public function getProtocolVersion(): string { return '1.1'; }
    public function hasHeader($name): bool { return isset($this->headers[$name]); }
    public function getHeader($name): array { return $this->headers[$name] ?? []; }
    public function getHeaderLine($name): string { return implode(', ', $this->getHeader($name)); }
    public function withStatus($code, $reasonPhrase = ''): static { return $this; }
    public function withProtocolVersion($version): static { return $this; }
    public function withHeader($name, $value): static { return $this; }
    public function withAddedHeader($name, $value): static { return $this; }
    public function withBody(Psr\Http\Message\StreamInterface $body): static { return $this; }
}
