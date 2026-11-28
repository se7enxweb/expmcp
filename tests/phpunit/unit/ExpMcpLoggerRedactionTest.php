<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The server log is no way around the redaction.
 *
 * `var/log/expmcp.log` gets whatever any caller logs: the exception of a
 * failed tool (expMcpReferenceHandler), the kernel's captured stdout output
 * (`expMcpBootstrap::guardOutput()`), bootstrap errors. The logger redacts
 * message and context itself before writing — and the file keeps its
 * restricted permissions while doing so.
 */
final class ExpMcpLoggerRedactionTest extends TestCase
{
    private const API_KEY   = 'Q7mW2xK9pL4vN8rT3zA1';
    private const SOLR_PASS = 'H6jW1eY5uI0oZq8';
    private const PHRASE    = 'Z3cV7bN1mA5sXk2P';
    private const BEARER    = 'P9oI3uY7tR1eNc5';

    private string $dir = '';

    protected function setUp(): void
    {
        eZINI::reset();
        // Composer knows eZDir; the logger then takes the regular path via
        // [FileSettings]. The stub provides what the installation sets
        // there.
        eZINI::$fixtures['site.ini'] = ['values' => ['FileSettings' => [
            'StorageDirPermissions' => '0750',
            'LogFilePermissions'    => '0640',
        ]]];
        $this->dir = sys_get_temp_dir() . '/expmcp-log-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dir);
    }

    public function testTheLogRotatesItselfOnWrite(): void
    {
        $file   = $this->dir . '/expmcp.log';
        $logger = new expMcpLogger($file, 'info', null, 200, 2);

        for ($i = 0; $i < 12; $i++) {
            $logger->info(str_repeat('x', 60) . " line {$i}");
        }

        self::assertFileExists($file . '.1');
        self::assertFileExists($file . '.2');
        self::assertFileDoesNotExist($file . '.3');
        self::assertLessThan(200 + 120, filesize($file));
        self::assertStringContainsString('line 11', (string) file_get_contents($file));
    }

    public function testRotateSizeZeroNeverRotates(): void
    {
        $file   = $this->dir . '/expmcp.log';
        $logger = new expMcpLogger($file, 'info', null, 0, 2);
        for ($i = 0; $i < 12; $i++) {
            $logger->info(str_repeat('x', 60));
        }

        self::assertFileDoesNotExist($file . '.1');
    }

    public function testMessageAndContextAreRedactedInTheFile(): void
    {
        $file   = $this->dir . '/expmcp.log';
        $logger = new expMcpLogger($file);

        $logger->error('Solr at https://solradmin:' . self::SOLR_PASS . '@solr.example.org failed', [
            'ApiKey' => self::API_KEY,
        ]);
        // Like guardOutput(): kernel output as context.
        $logger->warning('Stray output during tool call', [
            'output' => "JWT_PASSPHRASE=" . self::PHRASE . "\nAuthorization: Bearer " . self::BEARER,
        ]);
        // Like expMcpReferenceHandler: the exception as context.
        $logger->error('Tool execution failed.', [
            'tool'      => 'exp_solr_query',
            'exception' => new RuntimeException('connect https://u:' . self::SOLR_PASS . '@solr.example.org/'),
        ]);

        $written = (string) file_get_contents($file);

        foreach ([self::API_KEY, self::SOLR_PASS, self::PHRASE, self::BEARER] as $value) {
            for ($i = 0; $i + 6 <= strlen($value); $i++) {
                self::assertStringNotContainsString(substr($value, $i, 6), $written, "fragment of {$value} in the log:\n{$written}");
            }
        }
        self::assertStringContainsString('solr.example.org', $written);
        self::assertStringContainsString('Stray output during tool call', $written);
        self::assertStringContainsString('RuntimeException', $written);
        self::assertSame(3, substr_count($written, "\n"));
    }

    public function testAnAgentTokenInAMessageIsMaskedInTheFile(): void
    {
        $secret = 'Zk3-Qw9_Lm2Xv7Bn5Tr8Yc1Hd4Pf6Sg0Ja2Ue3Io5A';
        $file   = $this->dir . '/expmcp.log';

        (new expMcpLogger($file))->error('Rejected token expmcp_ab12cd34_' . $secret);

        $written = (string) file_get_contents($file);
        self::assertStringContainsString('expmcp_ab12cd34_[redacted]', $written);
        self::assertStringNotContainsString($secret, $written);
    }

    public function testIniListReachesTheLogger(): void
    {
        $file   = $this->dir . '/expmcp.log';
        $ini    = new eZINI('expmcp.ini', ['RedactionSettings' => ['AdditionalSecretNames' => ['Pepper']]]);
        $logger = new expMcpLogger($file, 'info', expMcpRedactor::fromIni($ini));

        $logger->info('boot', ['Pepper' => self::API_KEY]);

        self::assertStringNotContainsString(self::API_KEY, (string) file_get_contents($file));
    }

    /** Directory without "other" permissions, file 0640 — unchanged by the redaction. */
    public function testLogPermissionsStayRestricted(): void
    {
        $file = $this->dir . '/expmcp.log';
        (new expMcpLogger($file))->info('x');

        clearstatcache();
        self::assertSame(0, fileperms($this->dir) & 0007, 'log directory has other bits');
        self::assertSame(0640, fileperms($file) & 0777);
    }
}
