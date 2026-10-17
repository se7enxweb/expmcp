<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * The administration runs the server only for allowlisted siteaccesses on its
 * own database. A development host that serves several installations from one
 * tree lists all of them on the allowlist (for AI clients started by hand);
 * the console, the self-test and the settings view of one installation's
 * administration must not read the others.
 */
final class ExpMcpConsoleDatabaseTest extends TestCase
{
    private const DB_A = ['DatabaseImplementation' => 'ezmysqli', 'Server' => 'localhost', 'Port' => '', 'Socket' => 'disabled', 'Database' => 'a'];

    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
    }

    public function testSameDatabaseComparesWhatNamesTheDatabase(): void
    {
        self::assertTrue(expMcpSecurity::sameDatabase(self::DB_A, self::DB_A));
        // another login to the same database is the same data
        self::assertTrue(expMcpSecurity::sameDatabase(self::DB_A, self::DB_A + ['User' => 'other']));
        // "disabled" and empty both mean "no socket"
        self::assertTrue(expMcpSecurity::sameDatabase(self::DB_A, ['Socket' => ''] + self::DB_A));
        self::assertFalse(expMcpSecurity::sameDatabase(self::DB_A, ['Database' => 'b'] + self::DB_A));
        self::assertFalse(expMcpSecurity::sameDatabase(self::DB_A, ['Server' => 'db2'] + self::DB_A));
        self::assertFalse(expMcpSecurity::sameDatabase(self::DB_A, ['DatabaseImplementation' => 'ezpostgresql'] + self::DB_A));
    }

    public function testUnknownDatabasesAreNeverTheSame(): void
    {
        self::assertFalse(expMcpSecurity::sameDatabase([], []));
        self::assertFalse(expMcpSecurity::sameDatabase(['Database' => ''] + self::DB_A, ['Database' => ''] + self::DB_A));
    }

    public function testOnlySiteaccessesOnTheCurrentDatabaseRemain(): void
    {
        $settings = [
            'a_site'  => self::DB_A,
            'a_admin' => self::DB_A,
            'b_site'  => ['Database' => 'b'] + self::DB_A,
            'gone'    => null,
        ];
        $same = expMcpSecurity::sameDatabaseSiteAccesses(
            ['a_site', 'b_site', 'a_admin', 'gone'],
            self::DB_A,
            static fn (string $sa) => $settings[$sa]
        );
        self::assertSame(['a_site', 'a_admin'], $same);
    }

    /**
     * expMcpAdmin needs the kernel; the views are read as source. Each view
     * that starts the server (or shows its per-siteaccess state) takes its
     * list from consoleSiteAccesses(), not from the bare allowlist.
     */
    public function testTheAdminViewsUseTheFilteredList(): void
    {
        $modules = dirname(__DIR__, 3) . '/modules/mcp';
        foreach (['console.php', 'selftest.php', 'settings.php', 'tools.php'] as $view) {
            $source = (string)file_get_contents($modules . '/' . $view);
            self::assertStringContainsString('expMcpAdmin::consoleSiteAccesses()', $source, $view);
            self::assertDoesNotMatchRegularExpression('/(\$allowed\s*=|foreach\s*\()\s*expMcpAdmin::allowedSiteAccesses\(\)/', $source, $view);
        }
        $admin = (string)file_get_contents(dirname(__DIR__, 3) . '/classes/admin/expmcpadmin.php');
        self::assertMatchesRegularExpression('/function consoleSiteAccesses\(\).*?sameDatabaseSiteAccesses\(/s', $admin);
    }
}
