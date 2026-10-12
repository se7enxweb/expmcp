<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Das Server-Log ist kein Weg an der Schwärzung vorbei (#756).
 *
 * `var/log/ezmcp.log` bekommt, was jeder Aufrufer loggt: die Ausnahme eines
 * gescheiterten Werkzeugs (expMcpReferenceHandler), die abgefangene stdout-Ausgabe des
 * Kernels (`expMcpBootstrap::guardOutput()`), Bootstrap-Fehler. Der Logger
 * schwärzt Nachricht und Kontext selbst, bevor er schreibt — und die Datei
 * behält dabei die Rechte aus #574.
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
        // Composer kennt eZDir; der Logger nimmt dann den regulären Weg über
        // [FileSettings] (#574). Die Attrappe liefert, was die Installation
        // dort vorgibt.
        eZINI::$fixtures['site.ini'] = ['values' => ['FileSettings' => [
            'StorageDirPermissions' => '0750',
            'LogFilePermissions'    => '0640',
        ]]];
        $this->dir = sys_get_temp_dir() . '/ezmcp-756-log-' . bin2hex(random_bytes(4));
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
        $file   = $this->dir . '/ezmcp.log';
        $logger = new expMcpLogger($file);

        $logger->error('Solr at https://solradmin:' . self::SOLR_PASS . '@solr.example.org failed', [
            'ApiKey' => self::API_KEY,
        ]);
        // Wie guardOutput(): Kernel-Ausgabe als Kontext.
        $logger->warning('Stray output during tool call', [
            'output' => "JWT_PASSPHRASE=" . self::PHRASE . "\nAuthorization: Bearer " . self::BEARER,
        ]);
        // Like expMcpReferenceHandler: the exception as context.
        $logger->error('Tool execution failed.', [
            'tool'      => 'ez_solr_query',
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

    public function testIniListReachesTheLogger(): void
    {
        $file   = $this->dir . '/ezmcp.log';
        $ini    = new eZINI('expmcp.ini', ['RedactionSettings' => ['AdditionalSecretNames' => ['Pepper']]]);
        $logger = new expMcpLogger($file, 'info', expMcpRedactor::fromIni($ini));

        $logger->info('boot', ['Pepper' => self::API_KEY]);

        self::assertStringNotContainsString(self::API_KEY, (string) file_get_contents($file));
    }

    /** #574: Verzeichnis ohne Other-Rechte, Datei 0640 — unverändert. */
    public function testPermissionsStayAsIn574(): void
    {
        $file = $this->dir . '/ezmcp.log';
        (new expMcpLogger($file))->info('x');

        clearstatcache();
        self::assertSame(0, fileperms($this->dir) & 0007, 'log directory has other bits');
        self::assertSame(0640, fileperms($file) & 0777);
    }
}
