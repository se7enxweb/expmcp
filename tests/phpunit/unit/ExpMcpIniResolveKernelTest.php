<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The replay behind `exp_ini_resolve` origins, checked against the real
 * eZINI class: for every array setting the replay must give exactly the keys
 * of the value eZINI merges from the same files, and each element the file
 * that set it.
 *
 * This suite stubs eZINI, so the kernel class is loaded in a process of its
 * own (tests/phpunit/kernel/ini_merge_probe.php), which prints the merged
 * values as JSON. The kernel is the installation this extension sits in.
 */
final class ExpMcpIniResolveKernelTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = (string) realpath(sys_get_temp_dir()) . '/expmcp-kernel-ini-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/settings', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testResetsAppendsHashKeysAndScalarsMergeAsTheKernelDoes(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $base = $this->write('settings/demo.ini', <<<'INI'
            #?ini charset="utf-8"?
            # a comment
            [Lists]
            Plain[]=one ## trailing comment
            Plain[]=two
            Reset[]=dropped
            Reset[0]=dropped-too
            Map[a]=1
            Map[b]=2
            Turned[]=array-first
            [Other]
            Single=value
            INI);
        $ext = $this->write('extension/one/settings/demo.ini.append.php', <<<'INI'
            <?php /* #?ini charset="utf-8"?

            [Lists]
            Reset[]
            Reset[]=kept
            Map[b]=3
            Map[c]=4
            Plain[]=three
            */ ?>
            INI);
        $override = $this->write('settings/override/demo.ini.append.php', <<<'INI'
            <?php /* #?ini charset="utf-8"?

            [Lists]
            Reset[]=last
            Turned=now-a-scalar
            */ ?>
            INI);

        $files  = [$base, $ext, $override];
        $merged = $this->kernelMerge($files);
        $replay = expMcpIniResolveTool::elementOrigins($files, $this->kernelReadsIncludes());

        $this->assertSameKeysForEveryArray($merged, $replay);
        self::assertSame([0 => $ext, 1 => $override], $replay['Lists']['Reset']['elements']);
        self::assertSame($ext, $replay['Lists']['Reset']['reset_in']);
        self::assertSame(['a' => $base, 'b' => $ext, 'c' => $ext], $replay['Lists']['Map']['elements']);
        self::assertSame([0 => $base, 1 => $base, 2 => $ext], $replay['Lists']['Plain']['elements']);
        self::assertSame('now-a-scalar', $merged['Lists']['Turned']);
        self::assertArrayNotHasKey('Turned', $replay['Lists'], 'a scalar after an array has no elements');
        self::assertArrayNotHasKey('Other', $replay, 'scalars are not replayed as arrays');
    }

    public function testIncludesTheirOrderAndALoopMergeAsTheKernelDoes(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $base = $this->write('settings/demo.ini', "[Lists]\nList[]=before\n[Include demo.d/*.ini]\n[Lists]\nList[]=after\n");
        $b    = $this->write('settings/demo.d/b.ini', "[Lists]\nList[]=from-b\n[Include ../loop.ini]\n");
        $a    = $this->write('settings/demo.d/a.ini', "[Lists]\nList[]\nList[]=from-a\n");
        // includes b.ini again, which is being read: the kernel skips it
        $loop = $this->write('settings/loop.ini', "[Lists]\nList[]=from-loop\n[Include demo.d/b.ini]\n");

        $files  = [$base];
        $merged = $this->kernelMerge($files);
        $replay = expMcpIniResolveTool::elementOrigins($files, $this->kernelReadsIncludes());

        $this->assertSameKeysForEveryArray($merged, $replay);
        if (!$this->kernelReadsIncludes()) {
            return; // a kernel without [Include]: the line is a block header for both
        }
        self::assertSame(['from-a', 'from-b', 'from-loop', 'after'], $merged['Lists']['List']);
        // an included path keeps its "../" as the kernel builds it; the tool
        // reports it through relativePath(), which resolves it
        self::assertSame([0 => $a, 1 => $b, 2 => $loop, 3 => $base], array_map('realpath', $replay['Lists']['List']['elements']));
        self::assertSame($a, $replay['Lists']['List']['reset_in']);
    }

    public function testTheIncludeDepthLimitIsTheKernels(): void
    {
        ExpMcpInstallation::requireKernel($this);
        // a chain longer than the limit: chain0.ini includes chain1.ini, which
        // includes chain2.ini, ... and each of them appends one element
        $depth = expMcpIniResolveTool::INCLUDE_MAX_DEPTH + 3;
        $first = $this->write('settings/chain0.ini', "[Lists]\nList[]=level0\n[Include chain1.ini]\n");
        for ($i = 1; $i <= $depth; $i++) {
            $next = $i < $depth ? '[Include chain' . ($i + 1) . ".ini]\n" : '';
            $this->write("settings/chain{$i}.ini", "[Lists]\nList[]=level{$i}\n" . $next);
        }

        $merged = $this->kernelMerge([$first]);
        $replay = expMcpIniResolveTool::elementOrigins([$first], $this->kernelReadsIncludes());

        $this->assertSameKeysForEveryArray($merged, $replay);
        if (!$this->kernelReadsIncludes()) {
            return;
        }
        self::assertLessThan($depth + 1, count($merged['Lists']['List']), 'the kernel stops before the end of the chain');
    }

    public function testAnUnreadableFileIsLeftOutByBoth(): void
    {
        ExpMcpInstallation::requireKernel($this);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root reads every file.');
        }

        $base       = $this->write('settings/demo.ini', "[Lists]\nList[]=base\n");
        $unreadable = $this->write('settings/override/demo.ini.append.php', "[Lists]\nList[]\nList[]=hidden\n");
        chmod($unreadable, 0000);

        try {
            $files  = [$base, $unreadable];
            $merged = $this->kernelMerge($files);
            $replay = expMcpIniResolveTool::elementOrigins($files, true);
        } finally {
            chmod($unreadable, 0644);
        }

        $this->assertSameKeysForEveryArray($merged, $replay);
        self::assertSame(['base'], $merged['Lists']['List']);
        self::assertSame([0 => $base], $replay['Lists']['List']['elements']);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * @param array<string, array<string, mixed>> $merged
     * @param array<string, array<string, array>> $replay
     */
    private function assertSameKeysForEveryArray(array $merged, array $replay): void
    {
        foreach ($merged as $block => $settings) {
            foreach ($settings as $name => $value) {
                if (!is_array($value)) {
                    continue;
                }
                self::assertArrayHasKey($name, $replay[$block] ?? [], "{$block}/{$name} is not replayed");
                self::assertSame(array_keys($value), array_keys($replay[$block][$name]['elements']), "{$block}/{$name}");
            }
        }
        foreach ($replay as $block => $settings) {
            foreach (array_keys($settings) as $name) {
                self::assertIsArray($merged[$block][$name] ?? null, "{$block}/{$name} is replayed but not an array in the kernel");
            }
        }
    }

    /**
     * @param string[] $files
     * @return array<string, array<string, mixed>>
     */
    private function kernelMerge(array $files): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__) . '/kernel/ini_merge_probe.php', $this->kernelRoot()], $files);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        self::assertSame(0, $exit, "probe failed: {$stderr}");
        $merged = json_decode($stdout, true);
        self::assertIsArray($merged, "probe printed no JSON: {$stdout} {$stderr}");

        return $merged;
    }

    private function kernelReadsIncludes(): bool
    {
        $source = (string) file_get_contents($this->kernelRoot() . '/lib/ezutils/classes/ezini.php');

        return str_contains($source, 'function parseIncludes');
    }

    private function kernelRoot(): string
    {
        foreach ([(string) getenv('EXPMCP_KERNEL_ROOT'), (string) getcwd(), dirname(__DIR__, 5)] as $candidate) {
            if (is_file($candidate . '/lib/ezutils/classes/ezini.php')) {
                return $candidate;
            }
        }
        self::fail('No kernel found: run the suite from the installation root this extension sits in.');
    }

    private function write(string $relative, string $contents): string
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents . (str_ends_with($contents, "\n") ? '' : "\n"));

        return (string) realpath($path);
    }

    private function removeTree(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                                               RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
