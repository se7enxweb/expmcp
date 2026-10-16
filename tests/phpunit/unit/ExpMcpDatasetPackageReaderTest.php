<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/classes/dataset/expmcpdatasetpackagereader.php';

/**
 * Opening and verifying a dataset package: nothing is extracted
 * before the manifest, the checksums and every path have been checked.
 */
#[RequiresPhpExtension('zip')]
final class ExpMcpDatasetPackageReaderTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/expmcp-ds-reader-' . bin2hex(random_bytes(6));
        mkdir($this->tmp, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->tmp);
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
                $this->remove($path . '/' . $entry);
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }

    /**
     * @return array<string, string>
     */
    private static function files(): array
    {
        $nodes = implode("\n", [
            json_encode(['node_id' => 2, 'parent_node_id' => 1, 'contentobject_id' => 1, 'remote_id' => 'n2', 'path_string' => '/1/2/']),
            json_encode(['node_id' => 600, 'parent_node_id' => 2, 'contentobject_id' => 500, 'remote_id' => 'n600', 'path_string' => '/1/2/600/']),
            json_encode(['node_id' => 602, 'parent_node_id' => 600, 'contentobject_id' => 501, 'remote_id' => 'n602', 'path_string' => '/1/2/600/602/']),
        ]) . "\n";

        return [
            'objects/500.json' => json_encode(['id' => 500, 'remote_id' => 'o500']),
            'objects/501.json' => json_encode(['id' => 501, 'remote_id' => 'o501']),
            'nodes.jsonl'      => $nodes,
            'classes/1.json'   => json_encode(['id' => 1, 'remote_id' => 'c1', 'identifier' => 'folder',
                                               'attributes' => [['id' => 4, 'identifier' => 'name', 'data_type_string' => 'ezstring'],
                                                                ['id' => 119, 'identifier' => 'description', 'data_type_string' => 'ezxmltext']]]),
            'sections.json'    => json_encode([['id' => 1, 'identifier' => 'standard']]),
            'languages.json'   => json_encode([['id' => 2, 'locale' => 'eng-GB'], ['id' => 4, 'locale' => 'ger-DE']]),
            'states.json'      => json_encode([['id' => 2, 'identifier' => 'ez_lock', 'states' => [['id' => 1, 'identifier' => 'not_locked']]]]),
            'roles.json'       => json_encode([['id' => 1, 'name' => 'Anonymous']]),
            'files/abc.txt'    => 'placeholder',
        ];
    }

    /**
     * @param array<string, string> $files
     * @param array<string, mixed> $manifestExtra
     * @param array<string, string> $unlisted entries written to the ZIP but not to the manifest
     */
    private function zip(array $files, array $manifestExtra = [], array $unlisted = [], ?callable $tamper = null): string
    {
        $manifest = ['format' => 1, 'files' => [], 'datatypes' => ['ezxmltext' => 'kernel']] + $manifestExtra;
        foreach ($files as $name => $content) {
            $manifest['files'][$name] = ['sha256' => hash('sha256', $content), 'bytes' => strlen($content)];
        }
        if ($tamper !== null) {
            $manifest = $tamper($manifest);
        }
        $path = $this->tmp . '/package-' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL));
        $zip->addFromString('manifest.json', json_encode($manifest));
        foreach ($files + $unlisted as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        return $path;
    }

    private function runDir(): string
    {
        return $this->tmp . '/run-' . bin2hex(random_bytes(4)) . '/package';
    }

    public function testOpenVerifiesAndExtracts(): void
    {
        $dir = $this->runDir();
        $reader = expMcpDatasetPackageReader::open($this->zip(self::files()), $dir);

        self::assertSame(1, $reader->manifest()['format']);
        self::assertSame('placeholder', file_get_contents($dir . '/files/abc.txt'));
        self::assertSame([500, 501], $reader->objectIds());
        self::assertSame('o501', $reader->object(501)['remote_id']);
        self::assertNull($reader->readJson('missing.json'));
        self::assertFileExists($dir . '/manifest.json');
    }

    public function testInventory(): void
    {
        $inventory = expMcpDatasetPackageReader::open($this->zip(self::files()), $this->runDir())->inventory();

        self::assertSame([500 => 'o500', 501 => 'o501'], $inventory['objects']);
        self::assertSame(['remote_id' => 'n600', 'parent_node_id' => 2, 'contentobject_id' => 500], $inventory['nodes'][600]);
        self::assertSame(['remote_id' => 'c1', 'identifier' => 'folder'], $inventory['classes'][1]);
        self::assertSame([1 => 'standard'], $inventory['sections']);
        self::assertSame([2 => 'eng-GB', 4 => 'ger-DE'], $inventory['languages']);
        self::assertSame([2 => 'ez_lock'], $inventory['state_groups']);
        self::assertSame([1 => ['group_id' => 2, 'identifier' => 'not_locked']], $inventory['states']);
        self::assertSame([1 => 'Anonymous'], $inventory['roles']);
        self::assertSame(['ezstring' => 'unknown', 'ezxmltext' => 'kernel'], $inventory['datatypes']);
    }

    public function testNodesStreamAndResumeFromTheCursor(): void
    {
        $reader = expMcpDatasetPackageReader::open($this->zip(self::files()), $this->runDir());

        $first = null;
        $ids = [];
        foreach ($reader->nodes() as $item) {
            $ids[] = $item['node']['node_id'];
            $first ??= $item['next'];
        }
        self::assertSame([2, 600, 602], $ids);

        $rest = [];
        foreach ($reader->nodes($first) as $item) {
            $rest[] = $item['node']['node_id'];
        }
        self::assertSame([600, 602], $rest);
    }

    public function testNodesJsonFallback(): void
    {
        $files = self::files();
        unset($files['nodes.jsonl']);
        $files['nodes.json'] = json_encode([['node_id' => 2], ['node_id' => 600]]);
        $reader = expMcpDatasetPackageReader::open($this->zip($files), $this->runDir());

        $ids = [];
        foreach ($reader->nodes(1) as $item) {
            $ids[] = $item['node']['node_id'];
            self::assertSame(2, $item['next']);
        }
        self::assertSame([600], $ids);
    }

    public function testFromDirectoryReattachesAndDetectsChanges(): void
    {
        $dir = $this->runDir();
        expMcpDatasetPackageReader::open($this->zip(self::files()), $dir);

        self::assertSame([500, 501], expMcpDatasetPackageReader::fromDirectory($dir)->objectIds());

        file_put_contents($dir . '/objects/500.json', json_encode(['id' => 500, 'remote_id' => 'changed']));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('missing or changed');
        expMcpDatasetPackageReader::fromDirectory($dir);
    }

    /**
     * @return iterable<string, array{0: callable, 1: string}>
     */
    public static function brokenPackages(): iterable
    {
        yield 'checksum mismatch' => [
            static fn (array $m): array => array_replace_recursive($m, ['files' => ['objects/500.json' => ['sha256' => str_repeat('a', 64)]]]),
            'Checksum mismatch',
        ];
        yield 'size mismatch' => [
            static fn (array $m): array => array_replace_recursive($m, ['files' => ['objects/500.json' => ['bytes' => 1]]]),
            'manifest says 1',
        ];
        yield 'missing entry' => [
            static fn (array $m): array => array_replace_recursive($m, ['files' => ['objects/999.json' => ['sha256' => str_repeat('b', 64)]]]),
            'missing from the package',
        ];
        yield 'wrong format' => [
            static fn (array $m): array => ['format' => 2] + $m,
            'Unsupported package format 2',
        ];
        yield 'no file list' => [
            static fn (array $m): array => ['format' => 1],
            'lists no files',
        ];
        yield 'bad sha' => [
            static fn (array $m): array => array_replace_recursive($m, ['files' => ['objects/500.json' => ['sha256' => 'xyz']]]),
            'no valid sha256',
        ];
        yield 'traversal in manifest' => [
            static function (array $m): array {
                $m['files']['../evil.txt'] = ['sha256' => str_repeat('c', 64)];
                return $m;
            },
            'Unsafe path',
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('brokenPackages')]
    public function testBrokenPackagesAreRefusedBeforeAnythingIsExtracted(callable $tamper, string $message): void
    {
        $dir = $this->runDir();
        try {
            expMcpDatasetPackageReader::open($this->zip(self::files(), [], [], $tamper), $dir);
            self::fail('accepted a broken package');
        } catch (RuntimeException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertDirectoryDoesNotExist($dir, 'nothing extracted before verification');
    }

    public function testUnlistedEntryIsRefused(): void
    {
        $this->expectExceptionMessage("Entry 'extra.php' is not listed");
        expMcpDatasetPackageReader::open($this->zip(self::files(), [], ['extra.php' => '<?php echo 1;']), $this->runDir());
    }

    public function testTraversalEntryInZipIsRefused(): void
    {
        $dir = $this->runDir();
        try {
            expMcpDatasetPackageReader::open($this->zip(self::files(), [], ['../../escape.txt' => 'x']), $dir);
            self::fail('accepted a traversal entry');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Unsafe path', $e->getMessage());
        }
        self::assertFileDoesNotExist(dirname($dir, 2) . '/escape.txt');
    }

    public function testSizeCapIsEnforced(): void
    {
        $this->expectExceptionMessage('more than 100 bytes');
        expMcpDatasetPackageReader::open($this->zip(self::files()), $this->runDir(), ['max_bytes' => 100]);
    }

    public function testEntryCountCapIsEnforced(): void
    {
        $this->expectExceptionMessage('the limit is 3');
        expMcpDatasetPackageReader::open($this->zip(self::files()), $this->runDir(), ['max_entries' => 3]);
    }

    public function testNonEmptyRunDirectoryIsRefused(): void
    {
        $dir = $this->runDir();
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/state.json', '{}');
        $this->expectExceptionMessage('not empty');
        expMcpDatasetPackageReader::open($this->zip(self::files()), $dir);
    }

    public function testMissingManifestAndNonZip(): void
    {
        $path = $this->tmp . '/plain.zip';
        file_put_contents($path, 'not a zip');
        try {
            expMcpDatasetPackageReader::open($path, $this->runDir());
            self::fail('accepted a non-zip');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('not a readable ZIP', $e->getMessage());
        }

        $zipPath = $this->tmp . '/nomanifest.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('objects/1.json', '{}');
        $zip->close();
        $this->expectExceptionMessage('no manifest.json');
        expMcpDatasetPackageReader::open($zipPath, $this->runDir());
    }

    public function testPathAccessorsRejectTraversal(): void
    {
        $reader = expMcpDatasetPackageReader::open($this->zip(self::files()), $this->runDir());
        $this->expectException(RuntimeException::class);
        $reader->readJson('../manifest.json');
    }
}
