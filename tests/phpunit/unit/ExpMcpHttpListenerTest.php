<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * The accept loop of expMcpHttpTransport::listen() on a real socket.
 * listen() has no seam for a single iteration, so it runs in a child process
 * (a PHP script written to the temp directory) on a free port of 127.0.0.1;
 * the test talks to it over TCP and ends it with SIGTERM, the way the
 * service manager does.
 *
 * The child's transport has a handler that throws with a recognisable
 * message: the client must get "500 Internal server error." and none of the
 * detail, and the loop must go on serving the next connection.
 */
final class ExpMcpHttpListenerTest extends TestCase
{
    private const TOKEN  = 'listener-token';
    private const DETAIL = 'DETAIL-MUST-STAY-IN-THE-LOG';

    /** @var resource|null */
    private $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $script = '';

    private int $port = 0;

    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
        if (!class_exists('expMcpHttpTransport', false) || !class_exists(\GuzzleHttp\Psr7\HttpFactory::class)) {
            self::markTestSkipped('mcp/sdk or a PSR-17 implementation is not loadable here');
        }
        if (!function_exists('proc_open') || !function_exists('pcntl_async_signals')) {
            self::markTestSkipped('needs proc_open and pcntl');
        }
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, SIGKILL);
            proc_close($this->process);
        }
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if ($this->script !== '' && is_file($this->script)) {
            unlink($this->script);
        }
    }

    private static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($probe, $errstr);
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        return $port;
    }

    /** Starts the child and waits until it accepts connections. */
    private function startListener(): void
    {
        $this->port   = self::freePort();
        $this->script = (string)tempnam(sys_get_temp_dir(), 'expmcp-listener-') . '.php';

        $root    = var_export((string) ExpMcpInstallation::root(), true);
        $support = var_export(__DIR__ . '/ExpMcpTestSupport.php', true);
        $boot    = var_export(dirname(__DIR__) . '/bootstrap.php', true);
        $detail  = var_export(self::DETAIL, true);
        $token   = var_export(self::TOKEN, true);

        file_put_contents($this->script, <<<PHP
<?php
declare(strict_types=1);
require {$root} . '/vendor/autoload.php';
require {$boot};
require_once {$support};
ExpMcpTestSupport::load();

final class ExpMcpThrowingTransport extends expMcpHttpTransport
{
    public function handle(Psr\\Http\\Message\\ServerRequestInterface \$request): Psr\\Http\\Message\\ResponseInterface
    {
        throw new RuntimeException({$detail});
    }
}

\$ini     = ExpMcpTestSupport::ini(['Security' => ['AllowedSiteAccesses' => ['sa']]]);
\$logger  = new Psr\\Log\\NullLogger();
\$server  = (new expMcpServerFactory(\$ini, \$logger, new expMcpSecurity(\$ini, false, 'http'), 'sa', 'core'))->build();
\$factory = new GuzzleHttp\\Psr7\\HttpFactory();
\$gate    = new expMcpHttpGate(['localhost', '127.0.0.1'], {$token}, [], '/mcp', \$factory, \$factory, \$logger);

(new ExpMcpThrowingTransport(\$server, \$gate, '127.0.0.1', {$this->port}, '/mcp', \$factory, \$factory, \$factory, \$logger))->listen();
exit(0);
PHP);

        $this->process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', $this->script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->pipes
        );
        self::assertIsResource($this->process);

        $deadline = microtime(true) + 15;
        do {
            $probe = @stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $errstr, 0.2);
            if ($probe !== false) {
                fclose($probe);
                // The probe was served as a request that never came: give the loop its turn.
                usleep(50000);

                return;
            }
            $status = proc_get_status($this->process);
            if (!$status['running']) {
                self::fail('the listener exited: ' . stream_get_contents($this->pipes[2]));
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        self::fail('the listener did not come up on port ' . $this->port);
    }

    /** One request on a fresh connection; the whole answer, or '' when the server closed silently. */
    private function request(string $authorization): string
    {
        $client = stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $errstr, 5);
        self::assertNotFalse($client, $errstr);
        stream_set_timeout($client, 10);

        $body = '{"jsonrpc":"2.0","id":1,"method":"ping"}';
        fwrite($client, "POST /mcp HTTP/1.1\r\nHost: 127.0.0.1:{$this->port}\r\nAuthorization: {$authorization}\r\n"
            . "Content-Type: application/json\r\nAccept: application/json, text/event-stream\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body);
        $answer = (string)stream_get_contents($client);
        fclose($client);

        return $answer;
    }

    public function testAHandlerThatThrowsGets500WithoutDetails(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $this->startListener();

        $answer = $this->request('Bearer ' . self::TOKEN);

        self::assertStringStartsWith('HTTP/1.1 500 ', $answer);
        self::assertStringContainsString('Internal server error.', $answer);
        self::assertStringNotContainsString(self::DETAIL, $answer);
        self::assertStringNotContainsString('RuntimeException', $answer);
        self::assertStringNotContainsString('.php', $answer, 'no file name in the answer');
    }

    public function testTheLoopServesTheNextConnectionAfterAFailure(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $this->startListener();

        self::assertStringStartsWith('HTTP/1.1 500 ', $this->request('Bearer ' . self::TOKEN));
        // Refused by the gate, so the throwing handler is not reached: the loop answers 401.
        self::assertStringStartsWith('HTTP/1.1 401 ', $this->request('Bearer wrong'));
        self::assertStringStartsWith('HTTP/1.1 500 ', $this->request('Bearer ' . self::TOKEN));
    }

    public function testSigtermEndsTheLoopCleanly(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $this->startListener();
        self::assertStringStartsWith('HTTP/1.1 500 ', $this->request('Bearer ' . self::TOKEN));

        proc_terminate($this->process, SIGTERM);

        // accept() wakes every second; the flag is read between iterations.
        $deadline = microtime(true) + 10;
        do {
            $status = proc_get_status($this->process);
            if (!$status['running']) {
                break;
            }
            usleep(100000);
        } while (microtime(true) < $deadline);

        self::assertFalse($status['running'], 'the listener ignored SIGTERM');
        self::assertSame(0, $status['exitcode'], 'exit code of the listener');
    }

    public function testAnAddressInUseIsReported(): void
    {
        $taken = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($taken, $errstr);
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($taken, false), ':'), 1);

        $ini     = ExpMcpTestSupport::ini(['Security' => ['AllowedSiteAccesses' => ['sa']]]);
        $logger  = new Psr\Log\NullLogger();
        $server  = (new expMcpServerFactory($ini, $logger, new expMcpSecurity($ini, false, 'http'), 'sa', 'core'))->build();
        $factory = new \GuzzleHttp\Psr7\HttpFactory();
        $gate    = new expMcpHttpGate(['127.0.0.1'], self::TOKEN, [], '/mcp', $factory, $factory, $logger);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Cannot listen on tcp://127.0.0.1:' . $port);
            (new expMcpHttpTransport($server, $gate, '127.0.0.1', $port, '/mcp', $factory, $factory, $factory, $logger))->listen();
        } finally {
            fclose($taken);
        }
    }
}
