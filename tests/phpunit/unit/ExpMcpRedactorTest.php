<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The redaction itself: which names count as secret, what is recognised in
 * free text, and that nothing is left of a redacted value — not even a
 * prefix or a suffix.
 */
final class ExpMcpRedactorTest extends TestCase
{
    /** Fake secrets, deliberately with conspicuous, long values. */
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
            'ApiKey', 'APIKey', 'api_key', 'X-Api-Key', 'PrivateKey', 'AppSecret', 'Secret',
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
            'PolicyList_change_password', 'ezformtoken', 'PublicKey', 'AppJwtPublicKey',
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
            'nested'   => ['db' => ['Password' => self::SECRETS[3], 'User' => 'appuser']],
            'Tokens'   => [self::SECRETS[4], ''],
            'SiteName' => 'Example',
        ]);

        $this->assertNoSecretLeft($out);
        self::assertSame('appuser', $out['nested']['db']['User']);
        self::assertSame('Example', $out['SiteName']);
        self::assertSame(['[redacted: set, 20 chars]', '[redacted: empty]'], $out['Tokens']);
    }

    public function testValueNamedBySibling(): void
    {
        $out = (new expMcpRedactor())->redact([
            'attributes' => [
                ['identifier' => 'api_key', 'datatype' => 'ezstring', 'value' => self::SECRETS[0]],
                ['identifier' => 'title', 'datatype' => 'ezstring', 'value' => 'Café crème'],
            ],
            'origins' => [
                ['element' => 'Authorization', 'file' => 'settings/x.ini', 'value' => 'Basic ' . base64_encode(self::SECRETS[1])],
            ],
            'setting' => 'AppSecret',
            'value'   => self::SECRETS[2],
        ]);

        $this->assertNoSecretLeft($out);
        self::assertStringNotContainsString(base64_encode(self::SECRETS[1]), json_encode($out));
        self::assertSame('Café crème', $out['attributes'][1]['value']);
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
                    'defined_in' => 'settings/override/hosting.ini.append.php',
                    'redacted'   => true,
                ],
            ],
        ]);

        self::assertSame('settings/override/hosting.ini.append.php', $out['settings']['ApiKey']['defined_in']);
        self::assertSame('[redacted: set, 28 chars]', $out['settings']['ApiKey']['value']);
    }

    /**
     * The marker is only believed as a real true. An INI yields a string —
     * writing `ApiKey[redacted]=true` bypasses nothing.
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

        yield 'url basic auth' => ["Solr at https://{$userPass}@solr.example.org:8983/solr/main failed", 'solr.example.org:8983/solr/main'];
        yield 'url token user' => ["git fetch https://{$token}@git.example.org/acme/x.git", 'git.example.org/acme/x.git'];
        yield 'mysql dsn' => ["mysql://appuser:{$dbPass}@127.0.0.1/appdb", '127.0.0.1/appdb'];
        yield 'authorization bearer' => ["[2026-09-27] request Authorization: Bearer {$token}", 'request'];
        yield 'authorization basic' => ['Authorization: Basic ' . base64_encode($userPass), 'Authorization'];
        yield 'bare bearer' => ["sent bearer {$token} to api", 'to api'];
        yield 'x-api-key header' => ["X-Api-Key: {$key}", 'X-Api-Key'];
        yield 'query string' => ["GET /v1/ask?api_key={$key}&q=Caf%C3%A9", 'q=Caf%C3%A9'];
        yield 'password=' => ["login failed user=admin password={$dbPass} ip=10.0.0.1", 'ip=10.0.0.1'];
        yield 'json' => ["{\"AppSecret\": \"{$secret}\", \"SiteName\": \"Example\"}", '"SiteName": "Example"'];
        yield 'print_r' => ["Array\n(\n    [Password] => {$dbPass}\n    [User] => appuser\n)", '[User] => appuser'];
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
        $text = 'Solr http://localhost:8983/solr/main: 12 docs, SiteName=Example, CharsPerToken=3.5, admin@example.org';

        self::assertSame($text, (new expMcpRedactor())->redactText($text));
    }

    /**
     * A pattern that does not compile redacts nothing — and without this
     * check nobody notices: that is how a bearer pattern with the delimiter
     * in the middle of its character class first got in here.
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
     * Escaped JSON, arrays and URL credentials, each with the complete
     * output: not only "the secret is gone", but also that nothing around
     * the value gets lost and nothing of it is left.
     */
    #[DataProvider('escapedAndUserinfoCases')]
    public function testEscapedJsonArraysAndUrlUserinfo(string $in, string $expected): void
    {
        self::assertSame($expected, (new expMcpRedactor())->redactText($in));
    }

    public static function escapedAndUserinfoCases(): iterable
    {
        // ezfindrag logs errors as json_encode(['msg' => $e->getMessage()]):
        // quotes become \" and slashes become \/.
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
            "Array\n(\n    [ApiKey] => Array\n        (\n            [0] => k1\n            [1] => k2\n        )\n\n    [User] => appuser\n)",
            "Array\n(\n    [ApiKey] => [redacted]\n\n    [User] => appuser\n)",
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
     * Follow-up from review: formats in which PHP itself prints structures
     * (var_dump via eZDebug::dumpVariable(), var_export), a third escape
     * level and an escaped quote inside the value.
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

        yield 'var_dump string' => [$dump(['SearchServerUserPass' => 'DUMMY-S0lr-pass', 'SiteName' => 'Example']), '"Example"'];
        yield 'var_dump string with quote and brace' => [$dump(['Password' => 'DUMMY"}{x', 'SiteName' => 'Example']), '"Example"'];
        yield 'var_dump array' => [$dump(['ApiKeys' => ['k-DUMMY-1', ['k-DUMMY-2']], 'SiteName' => 'Example']), '"Example"'];
        yield 'var_dump object' => [$dump(['Credentials' => $object, 'SiteName' => 'Example']), '"Example"'];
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
        yield 'var_export array' => [var_export(['ApiKeys' => ['DUMMY-a', 'DUMMY-b'], 'SiteName' => 'Example'], true), "'SiteName' => 'Example'"];
        yield 'var_export object' => [var_export(['Credentials' => $object, 'SiteName' => 'Example'], true), "'SiteName' => 'Example'"];
    }

    public function testVarDumpKeepsStructureAroundTheSecret(): void
    {
        ob_start();
        var_dump(['SearchServerUserPass' => 'DUMMY', 'SiteName' => 'Example']);
        $out = (new expMcpRedactor())->redactText((string) ob_get_clean());

        self::assertStringContainsString('["SearchServerUserPass"]=>', $out);
        self::assertStringContainsString("[\"SiteName\"]=>\n  string(7) \"Example\"", $out);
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
     * Numbers a tool is meant to show: token limits from
     * ezfindrag.ini/ezai.ini and the usage figures from a model's answer.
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
        self::assertTrue($r->isSecretName('AccessToken'), 'tokens stay secret');
        self::assertTrue($r->isSecretName('RefreshTokens'));
    }

    /**
     * Redaction must not make the tool useless: ordinary JSON fields,
     * learning texts, formulas, e-mail addresses and URLs without
     * credentials stay character for character.
     */
    #[DataProvider('harmlessStructures')]
    public function testHarmlessStructuresStayUntouched(string $text): void
    {
        self::assertSame($text, (new expMcpRedactor())->redactText($text));
    }

    public static function harmlessStructures(): iterable
    {
        yield 'json log line' => ['{"msg":"lesson 12 loaded","ok":true,"count":3,"tags":["fraction","denominator"]}'];
        yield 'escaped json' => [json_encode(['msg' => json_encode(['title' => 'Fractions: ½ and ¾ — café', 'keywords' => ['a', 'b']])])];
        yield 'print_r without secrets' => ["Array\n(\n    [Tags] => Array\n        (\n            [0] => a\n        )\n\n    [User] => appuser\n)"];
        yield 'learning text' => ['Remember: the denominator (below) says into how many parts the whole is divided. Example: f(x) = (x+1)·[2, 3]'];
        yield 'url with at in the path' => ['https://en.wikipedia.org/wiki/At_sign/@-sign and https://example.org/users/@me'];
        yield 'url with port and at in the query' => ['GET http://localhost:8983/solr/select?q=mail:a@b.de&wt=json'];
        yield 'mail address' => ['mailto:admin@example.org, contact@example.org'];
        yield 'solr query' => ['http://localhost:8983/solr/main/select?q=title:Caf%C3%A9&fq=meta_class_identifier_ms:lesson'];
    }

    /**
     * exp_log_tail redacts line by line. A PEM block spans many lines, and
     * only the first carries the BEGIN — without state across the lines the
     * base64 body would go out.
     */
    public function testPemBlockOverSeveralLines(): void
    {
        $out = (new expMcpRedactor())->redactLines([
            '[2026-09-27 10:00:00] app.ERROR: key was -----BEGIN RSA PRIVATE KEY-----',
            'MIIEowIBAAKCAQEAsk-live-9f8e7d6c5b4a39281706',
            'Db-P4ssw0rd-QwertzAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA==',
            '-----END RSA PRIVATE KEY----- (from settings/override)',
            '[2026-09-27 10:00:01] app.INFO: lesson 12 loaded',
        ]);

        $this->assertNoSecretLeft($out);
        self::assertStringNotContainsString('MIIEow', implode("\n", $out));
        self::assertCount(5, $out);
        self::assertStringStartsWith('[2026-09-27 10:00:00] app.ERROR: key was ', $out[0]);
        self::assertStringContainsString('(from settings/override)', $out[3]);
        self::assertSame('[2026-09-27 10:00:01] app.INFO: lesson 12 loaded', $out[4]);
    }

    /**
     * The end of the log cuts into a block: the BEGIN lies before the
     * window. Then everything before the END belongs to the block.
     */
    public function testPemBlockCutByTheWindow(): void
    {
        $out = (new expMcpRedactor())->redactLines([
            'MIIEowIBAAKCAQEAsk-live-9f8e7d6c5b4a39281706',
            'Db-P4ssw0rd-QwertzAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA==',
            '-----END PRIVATE KEY-----',
            '[2026-09-27 10:00:01] app.INFO: lesson 12 loaded',
        ]);

        $this->assertNoSecretLeft($out);
        self::assertSame('[2026-09-27 10:00:01] app.INFO: lesson 12 loaded', $out[3]);
    }

    public function testPemBlockWithoutEndRedactsTheRest(): void
    {
        $out = (new expMcpRedactor())->redactLines([
            'lesson 12 loaded',
            '-----BEGIN OPENSSH PRIVATE KEY-----',
            'b3BlbnNzaC1rZXktdjEAsk-live-9f8e7d6c5b4a39281706',
        ]);

        $this->assertNoSecretLeft($out);
        self::assertSame('lesson 12 loaded', $out[0]);
    }

    /**
     * Not only the whole value, no piece of it either: no prefix, no suffix,
     * no middle part of six characters or more.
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

    private const AGENT_SECRET = 'Zk3-Qw9_Lm2Xv7Bn5Tr8Yc1Hd4Pf6Sg0Ja2Ue3Io5A';

    public function testAnAgentTokenKeepsOnlyItsPrefixInText(): void
    {
        $r    = new expMcpRedactor();
        $text = 'call with expmcp_ab12cd34_' . self::AGENT_SECRET . ' failed';

        $out = $r->redactText($text);

        self::assertSame('call with expmcp_ab12cd34_[redacted] failed', $out);
        self::assertSame($out, $r->redactText($out), 'masking is idempotent');
    }

    public function testAnAgentTokenIsMaskedInEveryStringRedactWalks(): void
    {
        $token = 'expmcp_ab12cd34_' . self::AGENT_SECRET;

        $out = (new expMcpRedactor())->redact([
            'message' => "bad token {$token}",
            'nested'  => ['lines' => ["x={$token}", 'plain']],
        ]);

        self::assertSame('bad token expmcp_ab12cd34_[redacted]', $out['message']);
        self::assertSame('x=expmcp_ab12cd34_[redacted]', $out['nested']['lines'][0]);
        self::assertSame('plain', $out['nested']['lines'][1]);
        self::assertStringNotContainsString(self::AGENT_SECRET, json_encode($out));
    }

    public function testAnAgentTokenInABearerHeaderLeavesNoSecret(): void
    {
        $out = (new expMcpRedactor())->redactText('Authorization: Bearer expmcp_ab12cd34_' . self::AGENT_SECRET);

        self::assertStringNotContainsString(self::AGENT_SECRET, $out);
    }

    public function testAnAgentTokenGluedToEscapesIsStillMasked(): void
    {
        $r = new expMcpRedactor();
        $t = 'expmcp_ab12cd34_' . self::AGENT_SECRET;

        foreach (['{"m":"line\\n' . $t . '"}', 'redirect=x%3D' . $t, 'Bearer%20' . $t, 'Bearer ' . $t] as $text) {
            self::assertStringNotContainsString(self::AGENT_SECRET, $r->redactText($text), $text);
        }
    }

    public function testTextThatOnlyLooksLikeATokenStaysReadable(): void
    {
        $r = new expMcpRedactor();

        foreach (['expmcp_ab12cd34', 'expmcp_ab12cd34_short', 'the expmcp_token table', 'expmcp_AB12CD34_' . self::AGENT_SECRET] as $text) {
            self::assertSame($text, $r->redactText($text), $text);
        }
    }
}
