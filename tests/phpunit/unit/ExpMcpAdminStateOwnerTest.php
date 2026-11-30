<?php
/**
 * The ownership seam of the admin state: the root check, the change of
 * owner and the owner lookup are replaceable, so ownership handling is
 * verified without running as root.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';
require_once dirname(__DIR__, 3) . '/classes/admin/expmcpadmin.php';

final class ExpMcpAdminStateOwnerTest extends TestCase
{
    /** @var string[] Temporary directories removed in tearDown(). */
    private array $tempDirs = [];

    /** @var array<int, array{0: string, 1: int, 2: int}> Recorded owner changes. */
    private array $calls = [];

    protected function tearDown(): void
    {
        expMcpAdmin::setOwnershipHooks();
        expMcpAdmin::setStateRoot(null);
        eZINI::reset();
        foreach ($this->tempDirs as $dir) {
            self::removeTree($dir);
        }
        $this->tempDirs = [];
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        rmdir($path);
    }

    private function tempRoot(): string
    {
        $root = sys_get_temp_dir() . '/expmcp-owner-' . bin2hex(random_bytes(4));
        mkdir($root . '/var', 0770, true);
        $this->tempDirs[] = $root;
        expMcpAdmin::setStateRoot($root);

        return $root;
    }

    /**
     * Root check, recorder and a fake owner lookup: var belongs to
     * 1001:1002 unless given otherwise, everything else to root unless
     * named in $owners (null: cannot be read).
     *
     * @param array<string, array{0: int, 1: int}|null> $owners
     */
    private function hooks(bool $isRoot, string $root, array $owners = []): void
    {
        $this->calls = [];
        $owners += [$root . '/var' => [1001, 1002]];
        expMcpAdmin::setOwnershipHooks(
            static fn (): bool => $isRoot,
            function (string $path, int $uid, int $gid): bool {
                $this->calls[] = [$path, $uid, $gid];
                return true;
            },
            static fn (string $path): ?array => array_key_exists($path, $owners) ? $owners[$path] : [0, 0]
        );
    }

    public function testRegularFileAtTheStateDirIsNotTouched(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $root = $this->tempRoot();
        file_put_contents($root . '/var/mcp', 'not a directory');
        $this->hooks(true, $root);

        expMcpAdmin::stateDir();

        self::assertFileExists($root . '/var/mcp');
        self::assertSame([], $this->calls);
    }

    public function testUnreadableParentChangesNothing(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $root = $this->tempRoot();
        $this->hooks(true, $root, [$root . '/var' => null]);

        self::assertSame($root . '/var/mcp', expMcpAdmin::stateDir());
        self::assertDirectoryExists($root . '/var/mcp');
        self::assertSame([], $this->calls);
    }

    public function testRootRunCreatingTheStateDirHandsItOver(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $root = $this->tempRoot();
        $this->hooks(true, $root);

        self::assertSame($root . '/var/mcp', expMcpAdmin::stateDir());
        self::assertDirectoryExists($root . '/var/mcp');
        self::assertSame([[$root . '/var/mcp', 1001, 1002]], $this->calls);
    }

    public function testRootOwnedStateDirIsHandedBack(): void
    {
        $root = $this->tempRoot();
        mkdir($root . '/var/mcp', 0770);
        $this->hooks(true, $root);

        expMcpAdmin::stateDir();

        self::assertSame([[$root . '/var/mcp', 1001, 1002]], $this->calls);
    }

    public function testNormalUserChangesNothing(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $root = $this->tempRoot();
        $this->hooks(false, $root);

        expMcpAdmin::stateDir();

        self::assertDirectoryExists($root . '/var/mcp');
        self::assertSame([], $this->calls);
    }

    public function testLinkedStateDirIsNotTouched(): void
    {
        $root   = $this->tempRoot();
        $target = sys_get_temp_dir() . '/expmcp-owner-target-' . bin2hex(random_bytes(4));
        mkdir($target, 0770);
        $this->tempDirs[] = $target;
        symlink($target, $root . '/var/mcp');
        $this->hooks(true, $root);

        expMcpAdmin::stateDir();

        foreach ($this->calls as $call) {
            self::assertNotSame($root . '/var/mcp', $call[0]);
            self::assertNotSame($target, $call[0]);
        }
        self::assertSame([], $this->calls);
    }

    public function testParentOwnedByRootChangesNothing(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $root = $this->tempRoot();
        $this->hooks(true, $root, [$root . '/var' => [0, 0]]);

        expMcpAdmin::stateDir();

        self::assertDirectoryExists($root . '/var/mcp');
        self::assertSame([], $this->calls);
    }

    public function testMatchingOwnerChangesNothing(): void
    {
        $root = $this->tempRoot();
        mkdir($root . '/var/mcp', 0770);
        $this->hooks(true, $root, [$root . '/var/mcp' => [1001, 1002]]);

        expMcpAdmin::stateDir();

        self::assertSame([], $this->calls);
    }

    private static function call(string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod(expMcpAdmin::class, $method))->invoke(null, ...$args);
    }

    public function testDefaultHooksLoadWithoutPosix(): void
    {
        expMcpAdmin::setOwnershipHooks(null, null, null);

        // Whatever the extensions of this PHP are, the defaults answer.
        self::assertIsBool(self::call('isRoot'));
        self::assertSame(
            function_exists('posix_geteuid') && posix_geteuid() === 0,
            self::call('isRoot')
        );
        self::assertIsArray(self::call('ownerOf', __FILE__));
        self::assertNull(self::call('ownerOf', __DIR__ . '/does-not-exist'));
    }

    public function testRecorderReplacesTheDefaults(): void
    {
        $calls = [];
        expMcpAdmin::setOwnershipHooks(
            static fn (): bool => true,
            static function (string $path, int $uid, int $gid) use (&$calls): bool {
                $calls[] = [$path, $uid, $gid];
                return true;
            },
            static fn (): ?array => [1001, 1002]
        );

        self::assertTrue(self::call('isRoot'));
        self::assertTrue(self::call('changeOwner', '/some/path', 1001, 1002));
        self::assertSame([['/some/path', 1001, 1002]], $calls);
        self::assertSame([1001, 1002], self::call('ownerOf', '/some/path'));
    }

    public function testNullRestoresTheDefaults(): void
    {
        expMcpAdmin::setOwnershipHooks(static fn (): bool => true);
        expMcpAdmin::setOwnershipHooks();

        self::assertSame(
            function_exists('posix_geteuid') && posix_geteuid() === 0,
            self::call('isRoot')
        );
    }

    public function testDefaultChangeOwnerReportsFailure(): void
    {
        expMcpAdmin::setOwnershipHooks();

        self::assertFalse(self::call('changeOwner', __DIR__ . '/does-not-exist', 0, 0));
    }

    public function testStateRootMovesTheStateDirectory(): void
    {
        $root = sys_get_temp_dir() . '/expmcp-state-' . bin2hex(random_bytes(4));
        mkdir($root . '/var/mcp', 0770, true);
        try {
            expMcpAdmin::setStateRoot($root);
            self::assertSame($root . '/var/mcp', expMcpAdmin::stateDir());
        } finally {
            rmdir($root . '/var/mcp');
            rmdir($root . '/var');
            rmdir($root);
        }
    }

    public function testWriteStateHandsTheTempFileOverBeforeRename(): void
    {
        ExpMcpInstallation::requireKernel($this);
        eZINI::reset();
        $root = $this->tempRoot();
        $present = [];
        $this->hooks(true, $root);
        expMcpAdmin::setOwnershipHooks(
            static fn (): bool => true,
            function (string $path, int $uid, int $gid) use (&$present, $root): bool {
                $this->calls[] = [$path, $uid, $gid];
                $present[$path] = [file_exists($path), file_exists($root . '/var/mcp/probe.json')];
                return true;
            },
            static fn (string $path): ?array => $path === $root . '/var' ? [1001, 1002] : [0, 0]
        );

        self::assertTrue(expMcpAdmin::writeState('probe', ['a' => 1]));

        $files = array_values(array_filter(
            array_column($this->calls, 0),
            static fn (string $p): bool => str_contains($p, '/var/mcp/state-')
        ));
        self::assertCount(1, $files);
        $handed = array_values(array_filter($this->calls, static fn (array $c): bool => $c[0] === $files[0]));
        self::assertSame([1001, 1002], [$handed[0][1], $handed[0][2]]);
        self::assertSame([true, false], $present[$files[0]], 'handed over while it exists, before the final file appears');
        self::assertFileDoesNotExist($files[0], 'the temporary file was renamed away');
        self::assertSame(['a' => 1], expMcpAdmin::readState('probe'));
    }

    public function testFailedOwnerChangeStillWritesAndWarnsOnce(): void
    {
        ExpMcpInstallation::requireKernel($this);
        eZINI::reset();
        $root = $this->tempRoot();
        $attempts = 0;
        expMcpAdmin::setOwnershipHooks(
            static fn (): bool => true,
            static function (string $path, int $uid, int $gid) use (&$attempts): bool {
                $attempts++;
                return false;
            },
            static fn (string $path): ?array => $path === $root . '/var' ? [1001, 1002] : [0, 0]
        );

        self::assertTrue(expMcpAdmin::writeState('probe', ['a' => 1]));
        self::assertTrue(expMcpAdmin::writeState('probe', ['a' => 2]));
        self::assertGreaterThanOrEqual(2, $attempts);

        self::assertSame(['a' => 2], expMcpAdmin::readState('probe'));
        $warnings = expMcpAdmin::ownershipWarnings();
        self::assertCount(1, $warnings);
        self::assertSame("Could not hand {$root}/var/mcp to 1001:1002", $warnings[0]);
    }

    public function testWriteStateKeepsStorageFilePermissions(): void
    {
        ExpMcpInstallation::requireKernel($this);
        eZINI::reset();
        eZINI::$fixtures['site.ini'] = ['values' => ['FileSettings' => ['StorageFilePermissions' => '0660']]];
        $root = $this->tempRoot();
        $this->hooks(true, $root);

        self::assertTrue(expMcpAdmin::writeState('probe', ['a' => 1]));

        clearstatcache();
        self::assertSame(0660, fileperms($root . '/var/mcp/probe.json') & 0777);
        eZINI::reset();
    }

    public function testOtherFilesKeepTheirOwner(): void
    {
        eZINI::reset();
        $root = $this->tempRoot();
        mkdir($root . '/var/mcp', 0770, true);
        file_put_contents($root . '/var/mcp/other.json', '{}');
        $this->hooks(true, $root);

        expMcpAdmin::writeState('probe', ['a' => 1]);

        self::assertNotEmpty(array_filter($this->calls, static fn (array $c): bool => str_contains($c[0], '/var/mcp/state-')));
        foreach ($this->calls as [$path]) {
            self::assertNotSame($root . '/var/mcp/other.json', $path);
            self::assertNotSame($root . '/var/mcp/probe.json', $path, 'only the temporary file is handed over');
        }
        self::assertSame('{}', file_get_contents($root . '/var/mcp/other.json'));
    }

    public function testNormalUserWriteStateChangesNothing(): void
    {
        ExpMcpInstallation::requireKernel($this);
        eZINI::reset();
        $root = $this->tempRoot();
        $this->hooks(false, $root);

        self::assertTrue(expMcpAdmin::writeState('probe', ['a' => 1]));
        self::assertSame([], $this->calls);
    }
}
