<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * [Privacy] RedactPersonalData in the content and log tools: e-mail and IP
 * addresses, the login and e-mail of a user account, legacy password hashes.
 * Unlike secrets these may be shown when the setting is off.
 */
final class ExpMcpPersonalDataRedactionTest extends TestCase
{
    private const SA = 'testsa';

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

    // ── redactor ─────────────────────────────────────────────────────────────

    public function testEmailAddressesAreMasked(): void
    {
        $r = new expMcpRedactor();

        self::assertSame('to [redacted email], cc [redacted email].', $r->redactEmails('to a.b-c+d@mail.example.org, cc X_Y@Example.DE.'));
        self::assertSame('icon@2x.png and logo@3x.webp', $r->redactEmails('icon@2x.png and logo@3x.webp'));
        self::assertSame('user@localhost stays', $r->redactEmails('user@localhost stays'));
        self::assertSame('no address', $r->redactEmails('no address'));
    }

    public function testIpAddressesAreMasked(): void
    {
        $r = new expMcpRedactor();

        self::assertSame('from [redacted ip] port 80', $r->redactIpAddresses('from 192.168.10.254 port 80'));
        self::assertSame('[redacted ip] and [redacted ip]', $r->redactIpAddresses('2001:db8:85a3:0:0:8a2e:370:7334 and 2001:db8::1'));
        self::assertSame('[redacted ip]', $r->redactIpAddresses('::1'));
        self::assertSame('::ffff:[redacted ip]', $r->redactIpAddresses('::ffff:10.0.0.1'));
    }

    public function testIpPatternLeavesTimesVersionsAndCallsAlone(): void
    {
        $r = new expMcpRedactor();

        foreach ([
            '[ Oct 12 2026 10:55:12 ]',
            '2026-10-12T10:55:12+00:00',
            'Solr 10.0.0',
            'version v1.2.3.4',
            '1.2.3.4.5',
            '999.1.1.1',
            'eZDebug::writeError',
            'Face::add',
            'aa:bb:cc:dd:ee:ff',
        ] as $text) {
            self::assertSame($text, $r->redactIpAddresses($text), $text);
        }
    }

    public function testUserAccountValue(): void
    {
        $r    = new expMcpRedactor();
        $md5  = 'a3f5c9e1b7d24068f1e3c5a7b9d0e2f4';
        $sha1 = 'a94a8fe5ccb19ba61c4c0873d391e987982fbbd3';

        self::assertSame(
            '[redacted]|[redacted email]|[redacted: set, 32 chars]|2|1',
            $r->redactUserAccount("admin|admin@example.org|{$md5}|2|1", true)
        );
        self::assertSame(
            'admin|admin@example.org|[redacted: set, 40 chars]|3|1',
            $r->redactUserAccount("admin|admin@example.org|{$sha1}|3|1", false)
        );
        // A hash outside its position is masked as well.
        self::assertStringNotContainsString(substr($sha1, 0, 8), $r->redactUserAccount("{$sha1}", false));
        self::assertStringNotContainsString(substr($md5, 0, 8), $r->redactUserAccount("x|y|z|{$md5}|1", false));
        self::assertTrue(expMcpRedactor::isLegacyHash($md5));
        self::assertTrue(expMcpRedactor::isLegacyHash($sha1));
        self::assertFalse(expMcpRedactor::isLegacyHash('not-a-hash'));
    }

    // ── content attributes ───────────────────────────────────────────────────

    private static function attribute(string $value): object
    {
        return new class ($value) {
            public function __construct(private string $value) {}
            public function toString(): string { return $this->value; }
        };
    }

    public function testAttributeTextMasksAccountAndEmail(): void
    {
        $r    = new expMcpRedactor();
        $hash = 'a3f5c9e1b7d24068f1e3c5a7b9d0e2f4';

        $account = expMcpContentTool::attributeText(self::attribute("jdoe|jdoe@example.org|{$hash}|2|1"), 'ezuser', $r, true);
        self::assertSame('[redacted]|[redacted email]|[redacted: set, 32 chars]|2|1', $account);

        self::assertSame('[redacted email]', expMcpContentTool::attributeText(self::attribute('jdoe@example.org'), 'ezemail', $r, true));
        self::assertSame('jdoe@example.org', expMcpContentTool::attributeText(self::attribute('jdoe@example.org'), 'ezemail', $r, false));
        self::assertSame('', expMcpContentTool::attributeText(self::attribute(''), 'ezemail', $r, true));
        self::assertSame('Text', expMcpContentTool::attributeText(self::attribute('Text'), 'ezstring', $r, true));

        $off = expMcpContentTool::attributeText(self::attribute("jdoe|jdoe@example.org|{$hash}|2|1"), 'ezuser', $r, false);
        self::assertSame('jdoe|jdoe@example.org|[redacted: set, 32 chars]|2|1', $off, 'the hash goes whatever the setting');
    }

    public function testContentToolFollowsTheSetting(): void
    {
        $hash = 'a3f5c9e1b7d24068f1e3c5a7b9d0e2f4';
        $attr = self::attribute("jdoe|jdoe@example.org|{$hash}|2|1");

        $on = $this->contentTool([]);
        self::assertSame('[redacted]|[redacted email]|[redacted: set, 32 chars]|2|1',
                         (new ReflectionMethod($on, 'attributeValue'))->invoke($on, $attr, 'ezuser'));

        $off = $this->contentTool(['Privacy' => ['RedactPersonalData' => 'false']]);
        self::assertSame('jdoe|jdoe@example.org|[redacted: set, 32 chars]|2|1',
                         (new ReflectionMethod($off, 'attributeValue'))->invoke($off, $attr, 'ezuser'));
    }

    public function testVersionsToolUsesTheSameText(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 3) . '/classes/tools/expmcpcontentversionstool.php');

        self::assertStringContainsString('expMcpContentTool::attributeText(', $source);
        self::assertStringNotContainsString("(string)\$attribute->toString()", $source);
    }

    // ── log ──────────────────────────────────────────────────────────────────

    private function contentTool(array $expMcpIni): expMcpContentTool
    {
        $ini = new eZINI('expmcp.ini', $expMcpIni + ['Security' => ['AllowedSiteAccesses' => [self::SA]]]);

        return new expMcpContentTool(new expMcpSecurity($ini, false), new NullLogger(), self::SA, $ini);
    }

    private function logTool(array $lines, array $expMcpIni = []): expMcpLogTailTool
    {
        $this->logRoot = sys_get_temp_dir() . '/expmcp-pii-' . bin2hex(random_bytes(4));
        mkdir($this->logRoot . '/var/log', 0700, true);
        file_put_contents($this->logRoot . '/var/log/test.log', implode("\n", $lines) . "\n");
        $this->setRootDir($this->logRoot);

        $ini = new eZINI('expmcp.ini', $expMcpIni + ['Security' => ['AllowedSiteAccesses' => [self::SA]]]);

        return new expMcpLogTailTool(new expMcpSecurity($ini, false), new NullLogger(), self::SA, $ini);
    }

    private function personalLog(): array
    {
        return [
            '[ Oct 12 2026 10:55:12 ] [192.168.1.20] login failed for jdoe@example.org',
            '[ Oct 12 2026 10:55:13 ] [2001:db8::42] ERROR eZDebug::writeError reached',
        ];
    }

    public function testLogLinesLoseAddresses(): void
    {
        $out  = $this->logTool($this->personalLog())->run('test.log', 50);
        $json = (string)json_encode($out, JSON_UNESCAPED_SLASHES);

        self::assertSame(2, $out['returned']);
        self::assertStringNotContainsString('jdoe@', $json);
        self::assertStringNotContainsString('192.168', $json);
        self::assertStringNotContainsString('2001:db8', $json);
        self::assertStringContainsString('10:55:12', $json);
        self::assertStringContainsString('eZDebug::writeError', $json);
        self::assertSame('var/log/test.log', $out['file']);
    }

    public function testLogFilterIsNoOracleForAddresses(): void
    {
        $tool = $this->logTool($this->personalLog());

        self::assertSame(0, $tool->run('test.log', 50, 'jdoe@')['returned']);
        self::assertSame(0, $tool->run('test.log', 50, '192.168')['returned']);
        self::assertSame(1, $tool->run('test.log', 50, 'redacted email')['returned']);
        self::assertSame(2, $tool->run('test.log', 50, 'redacted ip')['returned']);
    }

    public function testLogShowsAddressesWhenTheSettingIsOff(): void
    {
        $out  = $this->logTool($this->personalLog(), ['Privacy' => ['RedactPersonalData' => 'false']])->run('test.log', 50);
        $json = (string)json_encode($out, JSON_UNESCAPED_SLASHES);

        self::assertStringContainsString('jdoe@example.org', $json);
        self::assertStringContainsString('192.168.1.20', $json);
    }

    private function setRootDir(string $dir): void
    {
        (new ReflectionProperty('expMcpBootstrap', 'rootDir'))->setValue(null, $dir);
    }
}
