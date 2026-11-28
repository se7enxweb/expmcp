<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * User-dependent reads run as the token's user, and as the service account otherwise.
 */
final class ExpMcpIdentityPrincipalTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
        require_once dirname(__DIR__, 3) . '/classes/expmcpidentity.php';
        if (!class_exists('expMcpPrincipal')) {
            self::markTestSkipped('needs the MCP SDK');
        }
    }

    private static function token(string $login): expMcpPrincipal
    {
        return new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'stdio', 14, $login, 1, 'ab12cd34', ['all'], null);
    }

    public function testLegacyOutsideAnyPrincipalUsesServiceUserLogin(): void
    {
        $ini = ExpMcpTestSupport::ini(['Services' => ['ServiceUserLogin' => 'reader']]);
        self::assertSame('reader', expMcpIdentity::readLogin($ini));
    }

    public function testTokenPrincipalReadsAsItsOwnUser(): void
    {
        $ini = ExpMcpTestSupport::ini(['Services' => ['ServiceUserLogin' => 'reader']]);
        $seen = expMcpPrincipal::runWith(self::token('editor'), static fn () => expMcpIdentity::readLogin($ini));
        self::assertSame('editor', $seen);
        self::assertSame('reader', expMcpIdentity::readLogin($ini), 'the switch lasts for the call only');
    }

    public function testLegacyPrincipalKeepsServiceUserLogin(): void
    {
        $ini = ExpMcpTestSupport::ini(['Services' => ['ServiceUserLogin' => 'reader']]);
        $legacy = new expMcpPrincipal(expMcpPrincipal::KIND_LEGACY, 'stdio', 0, '', 0, '', [], null);
        $seen = expMcpPrincipal::runWith($legacy, static fn () => expMcpIdentity::readLogin($ini));
        self::assertSame('reader', $seen);
    }

    public function testSharedPrincipalKeepsServiceUserLogin(): void
    {
        $ini = ExpMcpTestSupport::ini(['Services' => ['ServiceUserLogin' => 'reader']]);
        $shared = new expMcpPrincipal(expMcpPrincipal::KIND_SHARED, 'http', 0, '', 0, '', [], null);
        self::assertSame('reader', expMcpPrincipal::runWith($shared, static fn () => expMcpIdentity::readLogin($ini)));
    }

    public function testSearchAndDatasetToolsUseReadLogin(): void
    {
        $dir = dirname(__DIR__, 3) . '/classes/tools/';
        foreach (['expmcpsearchtool.php', 'expmcpdatasettool.php', 'expmcptoolbase.php'] as $file) {
            self::assertStringNotContainsString('expMcpIdentity::serviceLogin', (string)file_get_contents($dir . $file), $file);
            self::assertStringContainsString('expMcpIdentity::readLogin', (string)file_get_contents($dir . $file), $file);
        }
    }
}
