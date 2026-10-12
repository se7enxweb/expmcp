<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * exp_log_tail reads files below var/log and nothing else: a name
 * that leaves the directory by "..", by an absolute path or by a symlink is
 * answered like a file that does not exist, and the content of the target is
 * never returned. Tested through the public run() so the check holds whatever
 * the private path resolution looks like.
 */
final class ExpMcpLogTailPathTest extends TestCase
{
    private const SA = 'sa';

    private const OUTSIDE = 'OUTSIDE-CONTENT-MUST-NOT-LEAK';

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/expmcp-logpath-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/var/log/sub', 0700, true);
        mkdir($this->root . '/var/log-evil', 0700, true);

        file_put_contents($this->root . '/var/log/ok.log', "first\nsecond\n");
        file_put_contents($this->root . '/var/log/sub/deep.log', "deep line\n");
        file_put_contents($this->root . '/outside.txt', self::OUTSIDE . "\n");
        file_put_contents($this->root . '/var/log-evil/sibling.log', self::OUTSIDE . " sibling\n");

        symlink($this->root . '/outside.txt', $this->root . '/var/log/link-out.log');
        symlink($this->root . '/var/log/ok.log', $this->root . '/var/log/link-in.log');
        symlink($this->root, $this->root . '/var/log/dirlink');

        $this->setRootDir($this->root);
    }

    protected function tearDown(): void
    {
        $this->setRootDir('');
        foreach ([
            '/var/log/link-out.log', '/var/log/link-in.log', '/var/log/dirlink', '/var/log/ok.log', '/var/log/sub/deep.log',
            '/var/log-evil/sibling.log', '/outside.txt',
        ] as $file) {
            @unlink($this->root . $file);
        }
        foreach (['/var/log/sub', '/var/log', '/var/log-evil', '/var', ''] as $dir) {
            @rmdir($this->root . $dir);
        }
    }

    private function setRootDir(string $dir): void
    {
        (new ReflectionProperty('expMcpBootstrap', 'rootDir'))->setValue(null, $dir);
    }

    private function tool(): expMcpLogTailTool
    {
        $ini = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA]]]);

        return new expMcpLogTailTool(new expMcpSecurity($ini, false), new NullLogger(), self::SA, $ini);
    }

    /** @return iterable<string, array{string}> */
    public static function escapes(): iterable
    {
        yield 'parent directory'            => ['../../outside.txt'];
        yield 'parent directory, nested'    => ['sub/../../../outside.txt'];
        yield 'sibling with the same prefix' => ['../log-evil/sibling.log'];
        yield 'the directory itself'        => ['.'];
        yield 'its parent'                  => ['..'];
        yield 'symlink to a file outside'   => ['link-out.log'];
        yield 'file below a symlinked dir'  => ['dirlink/outside.txt'];
        yield 'missing file'                => ['nothing.log'];
        yield 'directory'                   => ['sub'];
        yield 'empty name'                  => [''];
    }

    #[DataProvider('escapes')]
    public function testNamesOutsideTheLogDirectoryAreRefused(string $name): void
    {
        $result = $this->tool()->run(file: $name);

        self::assertArrayHasKey('error', $result, json_encode($result));
        self::assertStringNotContainsString(self::OUTSIDE, (string)json_encode($result));
        self::assertArrayNotHasKey('lines', $result);
    }

    public function testAnAbsolutePathIsRefused(): void
    {
        foreach ([$this->root . '/outside.txt', $this->root . '/var/log/ok.log'] as $absolute) {
            $result = $this->tool()->run(file: $absolute);

            self::assertArrayHasKey('error', $result, $absolute);
            self::assertStringNotContainsString(self::OUTSIDE, (string)json_encode($result));
        }
    }

    public function testANameWithANullByteIsRefused(): void
    {
        try {
            $result = $this->tool()->run(file: "ok.log\0../../outside.txt");
        } catch (Throwable) {
            $this->addToAssertionCount(1);

            return;
        }
        self::assertArrayHasKey('error', $result);
        self::assertStringNotContainsString(self::OUTSIDE, (string)json_encode($result));
    }

    public function testAFileInsideIsRead(): void
    {
        $result = $this->tool()->run(file: 'ok.log');

        self::assertSame('var/log/ok.log', $result['file']);
        self::assertSame(['first', 'second'], $result['lines']);
    }

    public function testAFileBelowASubdirectoryIsRead(): void
    {
        $result = $this->tool()->run(file: 'sub/deep.log');

        self::assertSame('var/log/sub/deep.log', $result['file']);
        self::assertSame(['deep line'], $result['lines']);
    }

    public function testAnUnnormalisedNameThatStaysInsideIsRead(): void
    {
        $result = $this->tool()->run(file: 'sub/../ok.log');

        self::assertSame(['first', 'second'], $result['lines']);
    }

    public function testASymlinkThatStaysInsideIsRead(): void
    {
        $result = $this->tool()->run(file: 'link-in.log');

        self::assertSame(['first', 'second'], $result['lines']);
        self::assertSame('var/log/ok.log', $result['file'], 'the answer names the real file');
    }
}
