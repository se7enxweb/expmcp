<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * `exp_ini_resolve` names, for every element of a merged array, the file the
 * element comes from.
 *
 * eZINI's placement records are no help for that: groupPlacements() appends
 * one record per "Var[]" reset line and keeps every record from before the
 * reset, so after a reset the records no longer line up with the elements.
 * Pairing them by index listed each value with the file of an earlier record
 * (with one reset ahead of it: the previous one). The fixtures below are the
 * placement records the kernel produces for these files.
 */
final class ExpMcpIniResolveOriginsTest extends TestCase
{
    private const SA = 'testsa';

    private string $root = '';

    protected function setUp(): void
    {
        eZINI::reset();
        $this->root = sys_get_temp_dir() . '/expmcp-origins-' . bin2hex(random_bytes(4));
        $this->setRootDir($this->root);
    }

    protected function tearDown(): void
    {
        eZINI::reset();
        $this->setRootDir('');
        $this->removeTree($this->root);
    }

    public function testElementsAfterAResetNameTheFileThatAddedThem(): void
    {
        $default  = $this->write('settings/site.ini', "[ExtensionSettings]\nActiveExtensions[]\nActiveExtensions[]=alpha\nActiveExtensions[]=beta\n");
        $ext      = $this->write('extension/one/settings/site.ini.append.php', "<?php /* #?ini charset=\"utf-8\"?\n\n[ExtensionSettings]\nActiveExtensions[]=gamma\n*/ ?>\n");
        $override = $this->write('settings/override/site.ini.append.php', "<?php /* #?ini charset=\"utf-8\"?\n\n[ExtensionSettings]\nActiveExtensions[]\nActiveExtensions[]=first\nActiveExtensions[]=second\n*/ ?>\n");

        eZINI::$fixtures['site.ini'] = [
            'values'     => ['ExtensionSettings' => ['ActiveExtensions' => ['first', 'second']]],
            // as eZINI::parseFile() records them: the reset lines count, nothing is dropped
            'placements' => ['ExtensionSettings' => ['ActiveExtensions' => [$default, $default, $default, $ext, $override, $override, $override]]],
            'files'      => [$default, $ext, $override],
        ];

        $out = $this->tool()->run('site.ini', 'ExtensionSettings', 'ActiveExtensions');

        self::assertSame([
            ['element' => 0, 'file' => 'settings/override/site.ini.append.php', 'value' => 'first'],
            ['element' => 1, 'file' => 'settings/override/site.ini.append.php', 'value' => 'second'],
        ], $out['origins']);
        self::assertSame('settings/override/site.ini.append.php', $out['reset_in']);
        self::assertSame(['settings/site.ini', 'extension/one/settings/site.ini.append.php', 'settings/override/site.ini.append.php'],
                         $out['defined_in_files']);
        self::assertArrayNotHasKey('note', $out);
    }

    public function testResetInAMiddleLayerKeepsLaterAppendsAndHashKeys(): void
    {
        $default  = $this->write('settings/demo.ini', "[Demo]\nList[]=dropped\nMap[a]=1\nMap[b]=2\n");
        $ext      = $this->write('extension/one/settings/demo.ini.append.php', "[Demo]\nList[]\nList[]=kept\nMap[b]=3\n");
        $override = $this->write('settings/override/demo.ini.append.php', "[Demo]\nList[]=last\n");

        eZINI::$fixtures['demo.ini'] = [
            'values'     => ['Demo' => ['List' => ['kept', 'last'], 'Map' => ['a' => '1', 'b' => '3']]],
            'placements' => ['Demo' => [
                'List' => [$default, $ext, $ext, $override],
                'Map'  => ['a' => $default, 'b' => $ext],
            ]],
            'files'      => [$default, $ext, $override],
        ];

        $block = $this->tool()->run('demo.ini', 'Demo')['settings'];

        self::assertSame([
            ['element' => 0, 'file' => 'extension/one/settings/demo.ini.append.php', 'value' => 'kept'],
            ['element' => 1, 'file' => 'settings/override/demo.ini.append.php', 'value' => 'last'],
        ], $block['List']['origins']);
        self::assertSame('extension/one/settings/demo.ini.append.php', $block['List']['reset_in']);

        self::assertSame([
            ['element' => 'a', 'file' => 'settings/demo.ini', 'value' => '1'],
            ['element' => 'b', 'file' => 'extension/one/settings/demo.ini.append.php', 'value' => '3'],
        ], $block['Map']['origins']);
        self::assertArrayNotHasKey('reset_in', $block['Map']);
    }

    public function testReplayFollowsIncludesAndReadsLinesAsTheKernelDoes(): void
    {
        $default = $this->write('settings/demo.ini',
            "[Demo]\n# a comment\nList[]=one ## trailing comment\nList[0]=two\n[Include demo.d/*.ini]\n[Demo]\nList[]=four\n");
        $partB   = $this->write('settings/demo.d/b.ini', "[Demo]\nList[]=three\n");
        $partA   = $this->write('settings/demo.d/a.ini', "[Demo]\nList[]\n");

        $origins = expMcpIniResolveTool::elementOrigins([$default], true);

        // "List[0]=" is an append in eZINI (the key "0" is falsy); a.ini is
        // read before b.ini (name order) and resets what the includer had.
        self::assertSame([0 => $partB, 1 => $default], $origins['Demo']['List']['elements']);
        self::assertSame($partA, $origins['Demo']['List']['reset_in']);

        $flat = expMcpIniResolveTool::elementOrigins([$default], false);
        self::assertSame([0 => $default, 1 => $default, 2 => $default], $flat['Demo']['List']['elements'],
                         'without include support the line is a block header, as in kernels that predate it');
    }

    public function testWithoutAFileListNoElementClaimsAFile(): void
    {
        eZINI::$fixtures['demo.ini'] = [
            'values'     => ['Demo' => ['List' => ['x']]],
            'placements' => ['Demo' => ['List' => ['settings/demo.ini', 'settings/demo.ini']]],
        ];

        $out = $this->tool()->run('demo.ini', 'Demo', 'List');

        self::assertSame([['element' => 0, 'value' => 'x']], $out['origins']);
        self::assertArrayHasKey('note', $out);
    }

    public function testFilesAreReadOnlyForArraysAndOncePerCall(): void
    {
        $default = $this->write('settings/demo.ini', "[Demo]\nSingle=one\nList[]=a\nOther[]=b\n");

        eZINI::$fixtures['demo.ini'] = [
            'values'     => ['Demo' => ['Single' => 'one', 'List' => ['a'], 'Other' => ['b']]],
            'placements' => ['Demo' => ['Single' => $default, 'List' => [$default], 'Other' => [$default]]],
            'files'      => [$default],
        ];
        $tool = $this->tool();

        $tool->run('demo.ini', 'Demo', 'Single');
        $tool->run('demo.ini');
        self::assertSame(0, eZINI::$inputFileCalls, 'a scalar or a block list reads no file');

        $tool->run('demo.ini', 'Demo');
        self::assertSame(1, eZINI::$inputFileCalls, 'a whole block with two arrays reads the files once');
    }

    public function testAStaleCacheIsNamedInTheNote(): void
    {
        // the cache still holds two elements, the file on disk now has three
        $default = $this->write('settings/demo.ini', "[Demo]\nList[]=a\nList[]=b\nList[]=c\n");

        eZINI::$fixtures['demo.ini'] = [
            'values'     => ['Demo' => ['List' => ['a', 'b']]],
            'placements' => ['Demo' => ['List' => [$default, $default]]],
            'files'      => [$default],
        ];

        $out = $this->tool()->run('demo.ini', 'Demo', 'List');

        self::assertSame([
            ['element' => 0, 'file' => 'settings/demo.ini', 'value' => 'a'],
            ['element' => 1, 'file' => 'settings/demo.ini', 'value' => 'b'],
        ], $out['origins']);
        self::assertStringContainsString('The files on disk give 3 elements, the merged value has 2', $out['note']);
        self::assertStringContainsString('INI cache', $out['note']);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function tool(): expMcpIniResolveTool
    {
        $ini = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA]]]);

        return new expMcpIniResolveTool(new expMcpSecurity($ini, false), new NullLogger(), self::SA, $ini);
    }

    private function write(string $relative, string $contents): string
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);

        return realpath($path);
    }

    private function setRootDir(string $dir): void
    {
        if ($dir !== '' && !is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        (new ReflectionProperty('expMcpBootstrap', 'rootDir'))->setValue(null, $dir === '' ? '' : realpath($dir));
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
