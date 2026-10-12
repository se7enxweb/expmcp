<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Die Werkzeuge selbst, mit Attrappen statt Installation (#756): eine Test-INI
 * voller Geheimnisse geht durch `ez_ini_resolve`, ein Log voller Zugänge durch
 * `ez_log_tail`, und in der Antwort steht keiner der Testwerte mehr.
 *
 * Aufgerufen wird die öffentliche `run()` des Werkzeugs, also derselbe Weg,
 * den der registrierte Handler nimmt — samt `guard()` und zentraler
 * Schwärzung. Die Antwort wird so geprüft, wie der Client sie bekäme: als JSON.
 */
final class ExpMcpToolRedactionTest extends TestCase
{
    private const SA = 'testsa';

    /** Attrappen. Keiner davon ist oder war je ein echter Wert. */
    private const API_KEY   = 'Q7mW2xK9pL4vN8rT3zA1';
    private const SOLR_PASS = 'H6jW1eY5uI0oZq8';
    private const SECRET    = 'Z3cV7bN1mA5sXk2P';
    private const DB_PASS   = 'E8rT2yU6iO4pLm';
    private const CRED      = 'F4gH8jK2lQ6wVb';
    private const BEARER    = 'P9oI3uY7tR1eNc5';

    private string $logRoot = '';

    protected function setUp(): void
    {
        eZINI::reset();
        $this->setRootDir('');
    }

    protected function tearDown(): void
    {
        eZINI::reset();
        $this->setRootDir('');
        if ($this->logRoot !== '') {
            foreach (glob($this->logRoot . '/var/log/*') ?: [] as $f) {
                unlink($f);
            }
            @rmdir($this->logRoot . '/var/log');
            @rmdir($this->logRoot . '/var');
            @rmdir($this->logRoot);
        }
    }

    // ── ez_ini_resolve ───────────────────────────────────────────────────────

    private function secretIni(): void
    {
        $override = 'settings/override/secrets.ini.append.php';
        $default  = 'extension/expmcp/settings/secrets.ini';

        eZINI::$fixtures['secrets.ini'] = [
            'values' => [
                'Mittwald' => [
                    'ApiKey'   => self::API_KEY,
                    'Endpoint' => 'https://api.mittwald.de/v2',
                ],
                'SolrBase' => [
                    'SearchServerURI'      => 'https://solradmin:' . self::SOLR_PASS . '@solr.example.org/solr',
                    'SearchServerUserPass' => 'solradmin:' . self::SOLR_PASS,
                ],
                'Margerite' => [
                    'MargeriteSecret' => self::SECRET,
                    'EmptyToken'      => '',
                ],
                'DatabaseSettings' => [
                    'Password' => self::DB_PASS,
                    'Server'   => 'localhost',
                ],
                'Remote' => [
                    'Credentials' => ['primary' => self::CRED, 'fallback' => self::CRED . '-2'],
                    'Headers'     => ['Authorization' => 'Bearer ' . self::BEARER, 'Accept' => 'application/json'],
                    'Notes'       => ['api_key=' . self::API_KEY],
                ],
                'Chunking' => [
                    'CharsPerToken' => '3.5',
                ],
            ],
            'placements' => [
                'Mittwald' => ['ApiKey' => $override, 'Endpoint' => $default],
                'SolrBase' => ['SearchServerURI' => $override, 'SearchServerUserPass' => $override],
                'Margerite' => ['MargeriteSecret' => $override, 'EmptyToken' => $default],
                'DatabaseSettings' => ['Password' => $override, 'Server' => $default],
                'Remote' => [
                    'Credentials' => ['primary' => $override, 'fallback' => $override],
                    'Headers'     => ['Authorization' => $override, 'Accept' => $default],
                    'Notes'       => [0 => $override],
                ],
                'Chunking' => ['CharsPerToken' => $default],
            ],
        ];
    }

    private function iniTool(array $expMcpIni = []): expMcpIniResolveTool
    {
        $ini = new eZINI('expmcp.ini', $expMcpIni + ['Security' => ['AllowedSiteAccesses' => [self::SA]]]);

        return new expMcpIniResolveTool(new expMcpSecurity($ini, false), new NullLogger(), self::SA, $ini);
    }

    public function testWholeBlocksCarryNoTestValue(): void
    {
        $this->secretIni();
        $tool = $this->iniTool();

        foreach (['Mittwald', 'SolrBase', 'Margerite', 'DatabaseSettings', 'Remote'] as $block) {
            $out = $tool->run('secrets.ini', $block);
            self::assertArrayHasKey('settings', $out, $block);
            $this->assertNoTestValue($out);
        }
    }

    public function testEverySingleSettingCarriesNoTestValue(): void
    {
        $this->secretIni();
        $tool = $this->iniTool();

        foreach (eZINI::$fixtures['secrets.ini']['values'] as $block => $settings) {
            foreach (array_keys($settings) as $setting) {
                $this->assertNoTestValue($tool->run('secrets.ini', $block, $setting));
            }
        }
    }

    public function testSecretSettingReportsLengthAndProvenance(): void
    {
        $this->secretIni();
        $tool = $this->iniTool();

        $out = $tool->run('secrets.ini', 'Mittwald', 'ApiKey');
        self::assertSame(sprintf('[redacted: set, %d chars]', strlen(self::API_KEY)), $out['value']);
        self::assertSame('settings/override/secrets.ini.append.php', $out['defined_in']);
        self::assertTrue($out['redacted']);

        $empty = $tool->run('secrets.ini', 'Margerite', 'EmptyToken');
        self::assertSame('[redacted: empty]', $empty['value']);

        $block = $tool->run('secrets.ini', 'Margerite');
        self::assertSame('settings/override/secrets.ini.append.php', $block['settings']['MargeriteSecret']['defined_in']);
    }

    public function testSecretArrayKeepsItsShape(): void
    {
        $this->secretIni();

        $out = $this->iniTool()->run('secrets.ini', 'Remote', 'Credentials');

        self::assertSame(['primary', 'fallback'], array_keys($out['value']));
        self::assertSame(['primary', 'fallback'], array_column($out['origins'], 'element'));
        self::assertSame(['settings/override/secrets.ini.append.php'], $out['defined_in_files']);
    }

    public function testPlainSettingsStayReadable(): void
    {
        $this->secretIni();
        $tool = $this->iniTool();

        self::assertSame('https://api.mittwald.de/v2', $tool->run('secrets.ini', 'Mittwald', 'Endpoint')['value']);
        self::assertSame('localhost', $tool->run('secrets.ini', 'DatabaseSettings', 'Server')['value']);
        self::assertSame('3.5', $tool->run('secrets.ini', 'Chunking', 'CharsPerToken')['value']);
        self::assertSame('application/json', $tool->run('secrets.ini', 'Remote', 'Headers')['value']['Accept']);
        self::assertSame(
            'https://[redacted]@solr.example.org/solr',
            $tool->run('secrets.ini', 'SolrBase', 'SearchServerURI')['value']
        );
    }

    /**
     * Die INI kann die Liste verlängern — ein Name, der auf nichts Eingebautes
     * endet, wird dann ebenfalls geschwärzt.
     */
    public function testIniExtendsTheList(): void
    {
        eZINI::$fixtures['extra.ini'] = [
            'values'     => ['Hashing' => ['Pepper' => 'pepper-value-Kj7Hg3']],
            'placements' => ['Hashing' => ['Pepper' => 'settings/override/extra.ini.append.php']],
        ];

        $plain = $this->iniTool()->run('extra.ini', 'Hashing', 'Pepper');
        self::assertSame('pepper-value-Kj7Hg3', $plain['value']);

        $tool = $this->iniTool(['RedactionSettings' => ['AdditionalSecretNames' => ['Pepper']]]);
        self::assertStringNotContainsString('Kj7Hg3', (string) json_encode($tool->run('extra.ini', 'Hashing', 'Pepper')));
    }

    /**
     * Kein Weg über Parameter: das Schema kennt keinen, und der Handler
     * nimmt nur, was im Schema steht (`additionalProperties: false`).
     */
    public function testNoParameterTurnsRedactionOff(): void
    {
        foreach ($this->allInputSchemas() as $tool => $schema) {
            foreach (array_keys((array) ($schema['properties'] ?? [])) as $property) {
                self::assertDoesNotMatchRegularExpression(
                    '/redact|unmask|reveal|raw|plain|secret|sensitive/i',
                    (string) $property,
                    "{$tool} has a parameter that sounds like a redaction switch"
                );
            }
        }
    }

    // ── ez_log_tail ──────────────────────────────────────────────────────────

    private function logTool(array $lines): expMcpLogTailTool
    {
        $this->logRoot = sys_get_temp_dir() . '/ezmcp-756-' . bin2hex(random_bytes(4));
        mkdir($this->logRoot . '/var/log', 0700, true);
        file_put_contents($this->logRoot . '/var/log/test.log', implode("\n", $lines) . "\n");
        $this->setRootDir($this->logRoot);

        $ini = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA]]]);

        return new expMcpLogTailTool(new expMcpSecurity($ini, false), new NullLogger(), self::SA, $ini);
    }

    private function secretLog(): array
    {
        return [
            '[2026-09-27 10:00:00] request.INFO: POST /api Authorization: Bearer ' . self::BEARER,
            '[2026-09-27 10:00:01] solr.ERROR: https://solradmin:' . self::SOLR_PASS . '@solr.example.org/solr/select failed',
            '[2026-09-27 10:00:02] mittwald.DEBUG: GET /v2/projects?api_key=' . self::API_KEY . '&page=1',
            '[2026-09-27 10:00:03] db.ERROR: connect failed password=' . self::DB_PASS . ' host=localhost',
            '[2026-09-27 10:00:04] app.DEBUG: {"MargeriteSecret":"' . self::SECRET . '","ok":true}',
            '[2026-09-27 10:00:05] app.DEBUG: Array ( [Credentials] => ' . self::CRED . ' )',
            '[2026-09-27 10:00:06] app.INFO: Lektion 12 geladen',
        ];
    }

    public function testLogLinesCarryNoTestValue(): void
    {
        $out = $this->logTool($this->secretLog())->run('test.log', 50);

        self::assertSame(7, $out['returned']);
        $this->assertNoTestValue($out);
        self::assertStringContainsString('Lektion 12 geladen', $out['lines'][6]);
        self::assertStringContainsString('&page=1', $out['lines'][2]);
    }

    public function testFilteredLogLinesCarryNoTestValue(): void
    {
        $out = $this->logTool($this->secretLog())->run('test.log', 50, 'ERROR');

        self::assertSame(2, $out['returned']);
        $this->assertNoTestValue($out);
    }

    /**
     * Der Filter läuft auf der geschwärzten Zeile. Sonst ließe sich ein
     * Geheimnis Zeichen für Zeichen erfragen: `contains: "api_key=mw-a"`,
     * `"api_key=mw-ap"`, … und die Trefferzahl verrät, ob es weitergeht.
     */
    public function testFilterIsNoOracle(): void
    {
        $tool = $this->logTool($this->secretLog());

        foreach ([substr(self::API_KEY, 0, 4), 'api_key=' . substr(self::API_KEY, 0, 3), substr(self::BEARER, 0, 6), 'solradmin:H6jW'] as $probe) {
            self::assertSame(0, $tool->run('test.log', 50, $probe)['returned'], $probe);
        }
    }

    /**
     * #818: ein privater Schlüssel über mehrere Logzeilen. Die BEGIN-Zeile
     * erkannte schon #756; der Base64-Körper darunter ging hinaus.
     */
    private function pemLog(): array
    {
        return [
            '[2026-09-27 10:00:00] app.ERROR: could not load -----BEGIN PRIVATE KEY-----',
            'MIIEvQIBADANBgkqhkiG9w0BAQEFAASC' . self::API_KEY,
            self::SECRET . 'AoIBAQC7' . self::CRED,
            '-----END PRIVATE KEY-----',
            '[2026-09-27 10:00:01] app.INFO: Lektion 12 geladen',
        ];
    }

    public function testPemBodyInTheLogIsRedacted(): void
    {
        $out = $this->logTool($this->pemLog())->run('test.log', 50);

        self::assertSame(5, $out['returned']);
        $this->assertNoTestValue($out);
        self::assertStringNotContainsString('MIIEvQ', json_encode($out));
        self::assertSame('[2026-09-27 10:00:01] app.INFO: Lektion 12 geladen', $out['lines'][4]);
    }

    public function testPemBodyCutByTheWindowIsRedacted(): void
    {
        $out = $this->logTool($this->pemLog())->run('test.log', 3);

        self::assertSame(3, $out['returned']);
        $this->assertNoTestValue($out);
    }

    public function testFilteredPemBodyIsRedacted(): void
    {
        $tool = $this->logTool($this->pemLog());

        self::assertSame(0, $tool->run('test.log', 50, 'MIIEvQ')['returned']);
        self::assertSame(0, $tool->run('test.log', 50, substr(self::CRED, 0, 5))['returned']);
        $this->assertNoTestValue($tool->run('test.log', 50, 'redacted'));
    }

    public function testLongLineIsRedactedBeforeItIsCut(): void
    {
        // Der Schnitt bei 1000 Zeichen fiele mitten in den Zugang; ohne
        // Schwärzung vor dem Schnitt bliebe "https://solradmin:solrpa…" übrig,
        // und am Rest erkennt kein Muster mehr eine URL mit Zugang.
        $line = str_repeat('x', 970) . ' https://solradmin:' . self::SOLR_PASS . '@solr.example.org/';

        $out = $this->logTool([$line])->run('test.log', 5);

        $this->assertNoTestValue($out);
    }

    // ── ez_content_get ───────────────────────────────────────────────────────

    /**
     * eZUserType::toString() liefert "login|email|hash|hash_type|enabled".
     * Ein md5-Hash der alten Hash-Typen sieht aus wie jede remote_id; kein
     * Textmuster fände ihn, also muss ez_content_get ihn an der Quelle nehmen.
     */
    public function testUserAccountAttributeLosesItsHash(): void
    {
        $ini  = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA]]]);
        $tool = new expMcpContentTool(new expMcpSecurity($ini, false), new NullLogger(), self::SA, $ini);
        $hash = 'a3f5c9e1b7d24068f1e3c5a7b9d0e2f4';
        $attr = new class ('admin|admin@example.org|' . $hash . '|md5_user|1') {
            public function __construct(private string $value) {}
            public function toString(): string { return $this->value; }
        };

        $value = (new ReflectionMethod($tool, 'attributeValue'))->invoke($tool, $attr, 'ezuser');

        self::assertStringNotContainsString(substr($hash, 0, 6), $value);
        self::assertStringNotContainsString(substr($hash, -6), $value);
        // [Privacy] RedactPersonalData is on by default: login and e-mail go too.
        self::assertSame('[redacted]|[redacted email]|[redacted: set, 32 chars]|md5_user|1', $value);

        $plain = (new ReflectionMethod($tool, 'attributeValue'))->invoke($tool, $attr, 'ezstring');
        self::assertStringContainsString($hash, $plain, 'other datatypes are not touched here');
    }

    // ── Fehlermeldungen ──────────────────────────────────────────────────────

    public function testErrorMessagesAreRedactedToo(): void
    {
        $ini  = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA]]]);
        $tool = new class (new expMcpSecurity($ini, false), new NullLogger(), self::SA, $ini) extends expMcpToolBase {
            public function run(string $message): mixed
            {
                return $this->guard(static function () use ($message) {
                    throw new RuntimeException($message);
                });
            }
        };

        try {
            $tool->run('Solr unreachable at https://solradmin:' . self::SOLR_PASS . '@solr.example.org');
            self::fail('expected the exception to pass through');
        } catch (RuntimeException $e) {
            self::assertStringNotContainsString(self::SOLR_PASS, $e->getMessage());
            self::assertStringContainsString('solr.example.org', $e->getMessage());
        }
    }

    public function testEmailKeysSayWhatWasRedacted(): void
    {
        $row = expMcpToolBase::redactValue(['login' => 'jdoe', 'email' => 'j@example.org', 'nested' => ['E-Mail' => 'x@example.org']],
                                           array_flip(expMcpToolBase::PERSONAL_KEYS));
        self::assertSame('[redacted]', $row['login']);
        self::assertSame('[redacted email]', $row['email']);
        self::assertSame('[redacted email]', $row['nested']['E-Mail']);
    }

    public function testOwnLimitCeilingIsReportedAsAppliedLimit(): void
    {
        $ini  = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA]]]);
        $tool = new class (new expMcpSecurity($ini, false), new NullLogger(), self::SA, $ini) extends expMcpToolBase {
            public function run(?int $limit): mixed
            {
                return $this->guard(function () use ($limit) {
                    return ['limit' => $this->clampLimitTo($limit, 100)];
                });
            }
        };

        self::assertSame(['limit' => 100, 'applied_limit' => 100, 'requested_limit' => 150], $tool->run(150));
        self::assertSame(['limit' => 50], $tool->run(50));
        self::assertSame(['limit' => 25], $tool->run(null));
    }

    public function testRefusalOfTheGateStaysUnchanged(): void
    {
        $ini  = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA]]]);
        $tool = new expMcpIniResolveTool(new expMcpSecurity($ini, false), new NullLogger(), self::SA, $ini);

        $this->expectExceptionMessage("Siteaccess 'other' is not permitted");
        $tool->run('site.ini', null, null, 'other');
    }

    // ── Hilfen ───────────────────────────────────────────────────────────────

    /**
     * Kein Testwert, und kein Stück davon ab sechs Zeichen — so fällt auch
     * ein Präfix oder eine Endung auf.
     */
    private function assertNoTestValue(mixed $out): void
    {
        $json = (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        foreach ([self::API_KEY, self::SOLR_PASS, self::SECRET, self::DB_PASS, self::CRED, self::BEARER] as $value) {
            for ($i = 0; $i + 6 <= strlen($value); $i++) {
                self::assertStringNotContainsString(substr($value, $i, 6), $json, "fragment of {$value} in {$json}");
            }
        }
    }

    /** @return array<string, array> */
    private function allInputSchemas(): array
    {
        $schemas = [];
        foreach (get_declared_classes() as $class) {
            if (!is_subclass_of($class, 'expMcpToolBase') || (new ReflectionClass($class))->isAnonymous()) {
                continue;
            }
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_STATIC | ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isStatic() && str_ends_with(strtolower($method->getName()), 'inputschema')) {
                    $schemas[$class . '::' . $method->getName()] = $method->invoke(null);
                }
            }
        }
        self::assertNotEmpty($schemas);

        return $schemas;
    }

    private function setRootDir(string $dir): void
    {
        (new ReflectionProperty('expMcpBootstrap', 'rootDir'))->setValue(null, $dir);
    }
}
