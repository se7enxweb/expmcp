<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * Where the stdio server takes its agent token from: --token-file, else EXPMCP_TOKEN.
 */
final class ExpMcpStdioTokenTest extends TestCase
{
    private const TOKEN = 'expmcp_ab12cd34_abcdefghijklmnopqrstuvwx';

    /** @var string[] */
    private array $files = [];

    protected function setUp(): void
    {
        ExpMcpTestSupport::load();
        require_once dirname(__DIR__, 3) . '/classes/expmcpprincipal.php';
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    private function tokenFile(string $content, int $mode): string
    {
        $file = tempnam(sys_get_temp_dir(), 'expmcp-tok');
        $this->files[] = $file;
        file_put_contents($file, $content);
        chmod($file, $mode);
        return $file;
    }

    public function testTokenFileIsReadAndTrimmed(): void
    {
        $file = $this->tokenFile(self::TOKEN . "\n", 0600);
        self::assertSame(self::TOKEN, expMcpPrincipal::tokenFromSources($file, null));
    }

    public function testFileReadableByOthersIsRefused(): void
    {
        $file = $this->tokenFile(self::TOKEN, 0644);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('chmod 600');
        expMcpPrincipal::tokenFromSources($file, null);
    }

    public function testMissingFileIsRefusedWithoutFallingBackToEnv(): void
    {
        $this->expectException(RuntimeException::class);
        expMcpPrincipal::tokenFromSources('/nonexistent/expmcp-token', self::TOKEN);
    }

    public function testDirectoryIsNotATokenFile(): void
    {
        $this->expectException(RuntimeException::class);
        expMcpPrincipal::tokenFromSources(sys_get_temp_dir(), null);
    }

    public function testFileWinsOverEnv(): void
    {
        $file = $this->tokenFile(self::TOKEN, 0600);
        self::assertSame(self::TOKEN, expMcpPrincipal::tokenFromSources($file, 'expmcp_zzzzzzzz_otherotherother'));
    }

    public function testEnvIsTrimmed(): void
    {
        self::assertSame(self::TOKEN, expMcpPrincipal::tokenFromSources(null, "  " . self::TOKEN . "\n"));
    }

    public function testNoSourceMeansLegacyMode(): void
    {
        self::assertNull(expMcpPrincipal::tokenFromSources(null, null));
        self::assertNull(expMcpPrincipal::tokenFromSources(null, ''));
    }

    public function testEmptyPathIsRefusedNotFallenBack(): void
    {
        $this->expectException(RuntimeException::class);
        expMcpPrincipal::tokenFromSources('', self::TOKEN);
    }

    public function testGroupReadableFileIsRefused(): void
    {
        $file = $this->tokenFile(self::TOKEN, 0640);
        $this->expectExceptionMessage('chmod 600');
        expMcpPrincipal::tokenFromSources($file, null);
    }

    public function testSymlinkIsRefused(): void
    {
        $file = $this->tokenFile(self::TOKEN, 0600);
        $link = $file . '-link';
        symlink($file, $link);
        $this->files[] = $link;
        $this->expectException(RuntimeException::class);
        expMcpPrincipal::tokenFromSources($link, null);
    }

    public function testEmptyTokenFileIsRefused(): void
    {
        $file = $this->tokenFile("\n", 0600);
        $this->expectException(RuntimeException::class);
        expMcpPrincipal::tokenFromSources($file, null);
    }

    public function testRefusalNeverNamesTheToken(): void
    {
        $file = $this->tokenFile(self::TOKEN, 0644);
        try {
            expMcpPrincipal::tokenFromSources($file, null);
            self::fail('expected exception');
        } catch (RuntimeException $e) {
            self::assertStringNotContainsString(self::TOKEN, $e->getMessage());
        }
    }

    public function testServerScriptWiresTheSources(): void
    {
        $server = (string) file_get_contents(dirname(__DIR__, 3) . '/bin/php/server.php');
        self::assertStringContainsString("'token-file:'", $server);
        self::assertStringContainsString('EXPMCP_TOKEN', $server);
        self::assertStringContainsString('legacy mode', $server);
        self::assertStringContainsString('expMcpPrincipal::tokenFromSources(', $server);
        self::assertStringContainsString('expMcpPrincipal::runWith(', $server);
        self::assertStringContainsString('catch ( expMcpAuthException', $server);
        self::assertStringContainsString("'--token-file'", $server);
        self::assertStringContainsString("putenv( 'EXPMCP_TOKEN' )", $server);
        $verify = strpos($server, '->verify(');
        $factory = strpos($server, 'new expMcpServerFactory(');
        self::assertNotFalse($verify);
        self::assertNotFalse($factory);
        self::assertLessThan($factory, $verify, 'the token is verified before the server is built');
    }
}
