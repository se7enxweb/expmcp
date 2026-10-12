<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Die Schwärzung selbst (#756): welche Namen als geheim gelten, was in
 * Freitext erkannt wird, und dass von einem geschwärzten Wert nichts übrig
 * bleibt — auch kein Präfix und keine Endung.
 */
final class ExpMcpRedactorTest extends TestCase
{
    /** Attrappen, bewusst mit auffälligen, langen Werten. */
    private const SECRETS = [
        'sk-live-9f8e7d6c5b4a39281706',
        'SolrUser:S0lrPa55w0rdXyz',
        'mg-secret-0a1b2c3d4e5f',
        'Db-P4ssw0rd-Qwertz',
        'tok_ABCDEFGH12345678',
    ];

    #[DataProvider('secretNames')]
    public function testSecretNames(string $name): void
    {
        self::assertTrue((new expMcpRedactor())->isSecretName($name), $name);
    }

    public static function secretNames(): iterable
    {
        foreach ([
            'ApiKey', 'APIKey', 'api_key', 'X-Api-Key', 'PrivateKey', 'MargeriteSecret', 'Secret',
            'Password', 'DBPassword', 'LDAPBindPassword', 'TransportPassword', 'Passwd', 'db_pwd',
            'SearchServerUserPass', 'AdminToken', 'access_token', 'Credentials', 'AwsCredential',
            'Authorization', 'password_hash', 'Cookie', 'PHPSESSID', 'DatabaseDsn',
            'Salt', 'PasswordSalt', 'JWT_PASSPHRASE', 'GpgPassphrase', 'Passphrase',
        ] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('plainNames')]
    public function testNamesThatOnlyLookSecret(string $name): void
    {
        self::assertFalse((new expMcpRedactor())->isSecretName($name), $name);
    }

    public static function plainNames(): iterable
    {
        foreach ([
            'SiteName', 'SearchServerURI', 'CharsPerToken', 'IEDisableWithPassword',
            'PolicyList_change_password', 'ezformtoken', 'PublicKey', 'MargeriteJwtPublicKey',
            'CacheBypass', 'hash_type', 'login', 'email', 'value', 'identifier', 'remote_id',
        ] as $name) {
            yield $name => [$name];
        }
    }

    public function testIniCanExtendButNotShortenTheList(): void
    {
        $ini = new eZINI('expmcp.ini', [
            'RedactionSettings' => ['AdditionalSecretNames' => ['Pepper', '', 'Pepper-Value']],
        ]);
        $redactor = expMcpRedactor::fromIni($ini);

        self::assertTrue($redactor->isSecretName('HashPepper'));
        self::assertTrue($redactor->isSecretName('pepper_value'));
        self::assertTrue($redactor->isSecretName('ApiKey'), 'built-in list stays');
    }

    public function testMissingIniBlockMeansBuiltInList(): void
    {
        $redactor = expMcpRedactor::fromIni(new eZINI('expmcp.ini', []));

        self::assertTrue($redactor->isSecretName('ApiKey'));
    }

    public function testMaskReportsOnlySetAndLength(): void
    {
        $r = new expMcpRedactor();

        self::assertSame('[redacted: set, 28 chars]', $r->mask(self::SECRETS[0]));
        self::assertSame('[redacted: empty]', $r->mask(''));
        self::assertSame('[redacted: empty]', $r->mask(null));
        self::assertSame(['a' => '[redacted: set, 3 chars]', 'b' => '[redacted: empty]'], $r->mask(['a' => 'xyz', 'b' => '']));
    }

    public function testStructureBySecretKey(): void
    {
        $out = (new expMcpRedactor())->redact([
            'ApiKey'   => self::SECRETS[0],
            'nested'   => ['db' => ['Password' => self::SECRETS[3], 'User' => 'lernapp']],
            'Tokens'   => [self::SECRETS[4], ''],
            'SiteName' => 'Margerite',
        ]);

        $this->assertNoSecretLeft($out);
        self::assertSame('lernapp', $out['nested']['db']['User']);
        self::assertSame('Margerite', $out['SiteName']);
        self::assertSame(['[redacted: set, 20 chars]', '[redacted: empty]'], $out['Tokens']);
    }

    public function testValueNamedBySibling(): void
    {
        $out = (new expMcpRedactor())->redact([
            'attributes' => [
                ['identifier' => 'api_key', 'datatype' => 'ezstring', 'value' => self::SECRETS[0]],
                ['identifier' => 'title', 'datatype' => 'ezstring', 'value' => 'Brüche'],
            ],
            'origins' => [
                ['element' => 'Authorization', 'file' => 'settings/x.ini', 'value' => 'Basic ' . base64_encode(self::SECRETS[1])],
            ],
            'setting' => 'MargeriteSecret',
            'value'   => self::SECRETS[2],
        ]);

        $this->assertNoSecretLeft($out);
        self::assertStringNotContainsString(base64_encode(self::SECRETS[1]), json_encode($out));
        self::assertSame('Brüche', $out['attributes'][1]['value']);
        self::assertSame('settings/x.ini', $out['origins'][0]['file']);
    }

    public function testSelfRedactedEntryKeepsProvenance(): void
    {
        $r   = new expMcpRedactor();
        $out = $r->redact([
            'settings' => [
                'ApiKey' => [
                    'value'      => $r->mask(self::SECRETS[0]),
                    'is_array'   => false,
                    'defined_in' => 'settings/override/mittwald.ini.append.php',
                    'redacted'   => true,
                ],
            ],
        ]);

        self::assertSame('settings/override/mittwald.ini.append.php', $out['settings']['ApiKey']['defined_in']);
        self::assertSame('[redacted: set, 28 chars]', $out['settings']['ApiKey']['value']);
    }

    /**
     * Die Marke wird nur als echtes true geglaubt. Aus einer INI kommt eine
     * Zeichenkette — wer `ApiKey[redacted]=true` schreibt, hebelt nichts aus.
     */
    public function testForgedMarkerDoesNotBypass(): void
    {
        $out = (new expMcpRedactor())->redact([
            'ApiKey' => ['redacted' => 'true', 'x' => self::SECRETS[0]],
        ]);

        $this->assertNoSecretLeft($out);
    }

    public function testObjectsAreRedactedAsTheirJson(): void
    {
        $object = new stdClass();
        $object->password = self::SECRETS[3];

        $this->assertNoSecretLeft((new expMcpRedactor())->redact(['item' => $object]));
    }

    #[DataProvider('freeText')]
    public function testFreeText(string $line, string $mustKeep): void
    {
        $out = (new expMcpRedactor())->redactText($line);

        $this->assertNoSecretLeft($out);
        self::assertStringContainsString($mustKeep, $out);
    }

    public static function freeText(): iterable
    {
        [$key, $userPass, $secret, $dbPass, $token] = self::SECRETS;

        yield 'url basic auth' => ["Solr at https://{$userPass}@solr.example.org:8983/solr/lernapp failed", 'solr.example.org:8983/solr/lernapp'];
        yield 'url token user' => ["git fetch https://{$token}@github.com/ekked/x.git", 'github.com/ekked/x.git'];
        yield 'mysql dsn' => ["mysql://lernapp:{$dbPass}@127.0.0.1/lernapp", '127.0.0.1/lernapp'];
        yield 'authorization bearer' => ["[2026-09-27] request Authorization: Bearer {$token}", 'request'];
        yield 'authorization basic' => ['Authorization: Basic ' . base64_encode($userPass), 'Authorization'];
        yield 'bare bearer' => ["sent bearer {$token} to api", 'to api'];
        yield 'x-api-key header' => ["X-Api-Key: {$key}", 'X-Api-Key'];
        yield 'query string' => ["GET /v1/ask?api_key={$key}&q=Br%C3%BCche", 'q=Br%C3%BCche'];
        yield 'password=' => ["login failed user=admin password={$dbPass} ip=10.0.0.1", 'ip=10.0.0.1'];
        yield 'json' => ["{\"MargeriteSecret\": \"{$secret}\", \"SiteName\": \"Margerite\"}", '"SiteName": "Margerite"'];
        yield 'print_r' => ["Array\n(\n    [Password] => {$dbPass}\n    [User] => lernapp\n)", '[User] => lernapp'];
        yield 'php array' => ["'ApiKey' => '{$key}',", "'ApiKey'"];
        yield 'ini line' => ["SearchServerUserPass={$userPass}", 'SearchServerUserPass='];
        yield 'passphrase' => ["JWT_PASSPHRASE={$secret} APP_ENV=prod", 'APP_ENV=prod'];
        yield 'salt' => ["{\"PasswordSalt\": \"{$token}\"}", 'PasswordSalt'];
        yield 'cookie' => ["Cookie: eZSESSID={$token}; lang=de", 'Cookie'];
        yield 'jwt' => ['token eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiJ0b2tfQUJDREVGR0gxMjM0NTY3OCJ9.c2ln end', 'end'];
        yield 'bcrypt' => ['admin|admin@example.org|$2y$10$' . str_repeat('A', 53) . '|bcrypt|1', 'admin@example.org'];
    }

    public function testJwtAndHashFragmentsAreGone(): void
    {
        $r = new expMcpRedactor();

        self::assertStringNotContainsString('eyJzdWIi', $r->redactText('x eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiJ4In0.c2ln'));
        self::assertStringNotContainsString('AAAAAAAA', $r->redactText('$2y$10$' . str_repeat('A', 53)));
    }

    public function testPrivateKeyBlock(): void
    {
        $pem = "-----BEGIN RSA PRIVATE KEY-----\nMIIEow" . self::SECRETS[0] . "\n-----END RSA PRIVATE KEY-----";

        $out = (new expMcpRedactor())->redactText("key: {$pem} done");

        $this->assertNoSecretLeft($out);
        self::assertStringNotContainsString('MIIEow', $out);
    }

    public function testHarmlessTextIsUntouched(): void
    {
        $text = 'Solr http://localhost:8983/solr/lernapp: 12 docs, SiteName=Margerite, CharsPerToken=3.5, admin@example.org';

        self::assertSame($text, (new expMcpRedactor())->redactText($text));
    }

    /**
     * Ein Muster, das nicht kompiliert, schwärzt nichts — und ohne diese
     * Prüfung merkt das niemand: so stand hier zuerst ein Bearer-Muster mit
     * dem Trennzeichen mitten in der Zeichenklasse.
     */
    public function testEveryTextPatternCompiles(): void
    {
        foreach (array_keys(expMcpRedactor::TEXT_PATTERNS) as $pattern) {
            self::assertNotFalse(@preg_match($pattern, ''), $pattern);
        }
    }

    public function testRedactionIsIdempotent(): void
    {
        $r    = new expMcpRedactor();
        $once = $r->redactText('Authorization: Bearer abc https://u:p@h password=x');

        self::assertSame($once, $r->redactText($once));
    }

    /**
     * Die Fälle aus #818, jeweils mit der vollständigen Ausgabe: nicht nur
     * „das Geheimnis ist weg", sondern auch, dass um den Wert herum nichts
     * verloren geht und nichts übrig bleibt.
     */
    #[DataProvider('ticket818')]
    public function testEscapedJsonArraysAndUrlUserinfo(string $in, string $expected): void
    {
        self::assertSame($expected, (new expMcpRedactor())->redactText($in));
    }

    public static function ticket818(): iterable
    {
        // ezfindrag loggt Fehler als json_encode(['msg' => $e->getMessage()]):
        // Anführungszeichen werden zu \" und Schrägstriche zu \/.
        yield 'escaped quotes inside a json string' => [
            '{"msg":"password=\"abc123\""}',
            '{"msg":"password=\"[redacted]\""}',
        ];
        yield 'json_encode of a message with a password' => [
            json_encode(['msg' => 'connect failed: password="Db-P4ssw0rd-Qwertz" host=db']),
            '{"msg":"connect failed: password=\"[redacted]\" host=db"}',
        ];
        yield 'json inside json' => [
            json_encode(['msg' => json_encode(['ApiKey' => 'sk-live-9f8e7d6c5b4a39281706', 'ok' => true])]),
            '{"msg":"{\"ApiKey\":\"[redacted]\",\"ok\":true}"}',
        ];
        yield 'escaped quote inside the value' => [
            '{"password":"ab\"cd-rest","next":1}',
            '{"password":"[redacted]","next":1}',
        ];
        yield 'json array value' => [
            '{"ApiKeys":["k1","k2"]}',
            '{"ApiKeys":[redacted]}',
        ];
        yield 'json array value with bracket inside a string' => [
            '{"Tokens":["a]b","c"],"n":2}',
            '{"Tokens":[redacted],"n":2}',
        ];
        yield 'json object value' => [
            '{"Credentials":{"user":"u","pw":"x"},"n":2}',
            '{"Credentials":[redacted],"n":2}',
        ];
        yield 'print_r array on one line' => [
            '[ApiKey] => Array ( [0] => x )',
            '[ApiKey] => [redacted]',
        ];
        yield 'print_r array over lines' => [
            "Array\n(\n    [ApiKey] => Array\n        (\n            [0] => k1\n            [1] => k2\n        )\n\n    [User] => lernapp\n)",
            "Array\n(\n    [ApiKey] => [redacted]\n\n    [User] => lernapp\n)",
        ];
        yield 'print_r object' => [
            '[Credentials] => stdClass Object ( [user] => u [pw] => x ) [n] => 1',
            '[Credentials] => [redacted] [n] => 1',
        ];
        yield 'slash in the password' => [
            'mysql://user:pa/ss@db.local/x',
            'mysql://[redacted]@db.local/x',
        ];
        yield 'at sign in the password' => [
            'mysql://user:p@ss@db.local/x',
            'mysql://[redacted]@db.local/x',
        ];
        yield 'json-escaped url' => [
            json_encode(['msg' => 'https://solradmin:S0lrPa55w0rdXyz@solr.example.org/solr failed']),
            '{"msg":"https:\/\/[redacted]@solr.example.org\/solr failed"}',
        ];
    }

    /**
     * Nachzug #818 aus dem Review: Formate, in denen PHP selbst Strukturen
     * ausgibt (var_dump über eZDebug::dumpVariable(), var_export), eine
     * dritte Escape-Ebene und ein escaptes Anführungszeichen im Wert.
     */
    #[DataProvider('dumpFormats')]
    public function testDumpFormatsAndDeepEscapes(string $in, string $mustKeep): void
    {
        $out = (new expMcpRedactor())->redactText($in);

        self::assertStringNotContainsString('DUMMY', $out, $out);
        self::assertStringContainsString($mustKeep, $out);
    }

    public static function dumpFormats(): iterable
    {
        $dump = static function (mixed $value): string {
            ob_start();
            var_dump($value);
            return (string) ob_get_clean();
        };
        $object = new stdClass();
        $object->user = 'u';
        $object->pw   = 'DUMMY-obj-pw';

        yield 'var_dump string' => [$dump(['SearchServerUserPass' => 'DUMMY-S0lr-pass', 'SiteName' => 'Margerite']), '"Margerite"'];
        yield 'var_dump string with quote and brace' => [$dump(['Password' => 'DUMMY"}{x', 'SiteName' => 'Margerite']), '"Margerite"'];
        yield 'var_dump array' => [$dump(['ApiKeys' => ['k-DUMMY-1', ['k-DUMMY-2']], 'SiteName' => 'Margerite']), '"Margerite"'];
        yield 'var_dump object' => [$dump(['Credentials' => $object, 'SiteName' => 'Margerite']), '"Margerite"'];
        yield 'third escape level' => [
            json_encode(['msg' => 'upstream said: ' . json_encode(['msg' => json_encode(['x' => 'password="DUMMY-lvl3"'])])]),
            'upstream said',
        ];
        yield 'third escape level, json key' => [
            json_encode(['m' => json_encode(['m' => json_encode(['ApiKey' => 'DUMMY-k3', 'ok' => 1])])]),
            'ok',
        ];
        yield 'escaped quote inside an escaped value' => [
            json_encode(['msg' => 'password="ab\"DUMMY-cd" rest=1']),
            'rest=1',
        ];
        yield 'var_export array' => [var_export(['ApiKeys' => ['DUMMY-a', 'DUMMY-b'], 'SiteName' => 'Margerite'], true), "'SiteName' => 'Margerite'"];
        yield 'var_export object' => [var_export(['Credentials' => $object, 'SiteName' => 'Margerite'], true), "'SiteName' => 'Margerite'"];
    }

    public function testVarDumpKeepsStructureAroundTheSecret(): void
    {
        ob_start();
        var_dump(['SearchServerUserPass' => 'DUMMY', 'SiteName' => 'Margerite']);
        $out = (new expMcpRedactor())->redactText((string) ob_get_clean());

        self::assertStringContainsString('["SearchServerUserPass"]=>', $out);
        self::assertStringContainsString("[\"SiteName\"]=>\n  string(9) \"Margerite\"", $out);
    }

    public function testVarDumpScalarsUnderASecretName(): void
    {
        ob_start();
        var_dump(['Pin' => 1, 'ApiKey' => 987654321, 'Secret' => 3.14159, 'Token' => true]);
        $out = (new expMcpRedactor())->redactText((string) ob_get_clean());

        self::assertStringNotContainsString('987654321', $out);
        self::assertStringNotContainsString('3.14159', $out);
        self::assertStringContainsString("[\"Pin\"]=>\n  int(1)", $out);
    }

    public function testPgpPrivateKeyBlock(): void
    {
        $r   = new expMcpRedactor();
        $pgp = "-----BEGIN PGP PRIVATE KEY BLOCK-----\n\nlQOYBF-DUMMY-body\n-----END PGP PRIVATE KEY BLOCK-----";

        self::assertStringNotContainsString('DUMMY', $r->redactText("key {$pgp} done"));
        self::assertStringNotContainsString('DUMMY', implode("\n", $r->redactLines(explode("\n", "x\n{$pgp}\ny"))));
        self::assertStringNotContainsString('DUMMY', implode("\n", $r->redactLines(['lQOYBF-DUMMY-body', '-----END PGP PRIVATE KEY BLOCK-----', 'y'])));
    }

    /**
     * Zahlen, die ein Werkzeug gerade zeigen soll: Token-Deckel aus
     * ezfindrag.ini/ezai.ini und der Verbrauch aus der Antwort des Modells.
     */
    public function testTokenCountsStayReadable(): void
    {
        $r = new expMcpRedactor();

        foreach (['MaxTokens', 'PlanMaxTokens', 'max_tokens', 'prompt_tokens', 'completion_tokens', 'total_tokens'] as $name) {
            self::assertFalse($r->isSecretName($name), $name);
        }
        foreach ([
            '{"usage":{"prompt_tokens":812,"completion_tokens":144,"total_tokens":956}}',
            'MaxTokens=4096 PlanMaxTokens=800',
        ] as $text) {
            self::assertSame($text, $r->redactText($text));
        }
        self::assertTrue($r->isSecretName('AccessToken'), 'Tokens bleiben geheim');
        self::assertTrue($r->isSecretName('RefreshTokens'));
    }

    /**
     * Die Schwärzung darf das Werkzeug nicht unbrauchbar machen: gewöhnliche
     * JSON-Felder, Lerntexte, Formeln, E-Mail-Adressen und URLs ohne Zugang
     * bleiben Zeichen für Zeichen stehen.
     */
    #[DataProvider('harmless818')]
    public function testHarmlessStructuresStayUntouched(string $text): void
    {
        self::assertSame($text, (new expMcpRedactor())->redactText($text));
    }

    public static function harmless818(): iterable
    {
        yield 'json log line' => ['{"msg":"Lektion 12 geladen","ok":true,"count":3,"tags":["Bruch","Nenner"]}'];
        yield 'escaped json' => [json_encode(['msg' => json_encode(['title' => 'Brüche: Zähler und Nenner', 'keywords' => ['a', 'b']])])];
        yield 'print_r without secrets' => ["Array\n(\n    [Tags] => Array\n        (\n            [0] => a\n        )\n\n    [User] => lernapp\n)"];
        yield 'lerntext' => ['Merke: Der Nenner (unten) gibt an, in wie viele Teile das Ganze geteilt wird. Beispiel: f(x) = (x+1)·[2, 3]'];
        yield 'url with at in the path' => ['https://de.wikipedia.org/wiki/@-Zeichen and https://example.org/users/@me'];
        yield 'url with port and at in the query' => ['GET http://localhost:8983/solr/select?q=mail:a@b.de&wt=json'];
        yield 'mail address' => ['mailto:admin@example.org, kontakt@example.org'];
        yield 'solr query' => ['http://localhost:8983/solr/lernapp/select?q=title:Br%C3%BCche&fq=meta_class_identifier_ms:lesson'];
    }

    /**
     * ez_log_tail schwärzt zeilenweise. Ein PEM-Block erstreckt sich über
     * viele Zeilen, und nur die erste trägt das BEGIN — ohne Zustand über die
     * Zeilen hinweg ginge der Base64-Körper hinaus.
     */
    public function testPemBlockOverSeveralLines(): void
    {
        $out = (new expMcpRedactor())->redactLines([
            '[2026-09-27 10:00:00] app.ERROR: key was -----BEGIN RSA PRIVATE KEY-----',
            'MIIEowIBAAKCAQEAsk-live-9f8e7d6c5b4a39281706',
            'Db-P4ssw0rd-QwertzAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA==',
            '-----END RSA PRIVATE KEY----- (from settings/override)',
            '[2026-09-27 10:00:01] app.INFO: Lektion 12 geladen',
        ]);

        $this->assertNoSecretLeft($out);
        self::assertStringNotContainsString('MIIEow', implode("\n", $out));
        self::assertCount(5, $out);
        self::assertStringStartsWith('[2026-09-27 10:00:00] app.ERROR: key was ', $out[0]);
        self::assertStringContainsString('(from settings/override)', $out[3]);
        self::assertSame('[2026-09-27 10:00:01] app.INFO: Lektion 12 geladen', $out[4]);
    }

    /**
     * Das Ende des Logs schneidet mitten in einen Block: das BEGIN liegt vor
     * dem Fenster. Dann gehört alles vor dem END zum Block.
     */
    public function testPemBlockCutByTheWindow(): void
    {
        $out = (new expMcpRedactor())->redactLines([
            'MIIEowIBAAKCAQEAsk-live-9f8e7d6c5b4a39281706',
            'Db-P4ssw0rd-QwertzAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA==',
            '-----END PRIVATE KEY-----',
            '[2026-09-27 10:00:01] app.INFO: Lektion 12 geladen',
        ]);

        $this->assertNoSecretLeft($out);
        self::assertSame('[2026-09-27 10:00:01] app.INFO: Lektion 12 geladen', $out[3]);
    }

    public function testPemBlockWithoutEndRedactsTheRest(): void
    {
        $out = (new expMcpRedactor())->redactLines([
            'Lektion 12 geladen',
            '-----BEGIN OPENSSH PRIVATE KEY-----',
            'b3BlbnNzaC1rZXktdjEAsk-live-9f8e7d6c5b4a39281706',
        ]);

        $this->assertNoSecretLeft($out);
        self::assertSame('Lektion 12 geladen', $out[0]);
    }

    /**
     * Nicht nur der ganze Wert, auch kein Stück davon: kein Präfix, keine
     * Endung, kein Mittelteil ab sechs Zeichen.
     */
    private function assertNoSecretLeft(mixed $out): void
    {
        $text = is_string($out) ? $out : (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        foreach (self::SECRETS as $secret) {
            foreach (preg_split('/[:]/', $secret) ?: [] as $part) {
                for ($i = 0; $i + 6 <= strlen($part); $i++) {
                    self::assertStringNotContainsString(substr($part, $i, 6), $text, "fragment of {$part} left in: {$text}");
                }
            }
        }
    }
}
