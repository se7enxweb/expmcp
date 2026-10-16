<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';
require_once __DIR__ . '/ExpMcpFileSourceTest.php';
require_once dirname(__DIR__, 3) . '/classes/expmcprichtextconverter.php';

/**
 * Rich text converter stand-in that does what the real one does with the
 * "images" option (collect, call back, replace the mapped sources) and
 * returns the sanitized HTML inside <section> instead of ezxml.
 */
final class ExpMcpFilesConverterStub
{
    /** @var list<array> the options of every call */
    public static array $calls = [];

    public static function supportsDatatype(string $type): bool
    {
        return $type === 'ezxmltext';
    }

    public static function convert(string $text, string $format, string $type, array $options = []): array
    {
        self::$calls[] = $options;
        $html     = expMcpHtmlSanitizer::sanitize($format === 'markdown' ? expMcpMarkdownToHtml::convert($text) : $text)['html'];
        $warnings = [];
        if (isset($options['images'])) {
            $images = expMcpRichTextConverter::collectImages($html);
            if ($images !== []) {
                $answer   = ($options['images'])($images);
                $html     = expMcpRichTextConverter::replaceImageSources($html, $answer['map']);
                $warnings = $answer['warnings'];
            }
        }

        return ['xml' => '<section>' . $html . '</section>', 'errors' => [], 'warnings' => $warnings];
    }
}

/**
 * exp_content_write with file sources: {"source": ...} values of ezimage,
 * ezbinaryfile and ezmedia attributes (parsed, checked before anything is
 * written, fetched after the permission check, compared by sha1, temporary
 * files removed) and images in rich text (image objects deduplicated by
 * remote id, refused images stay links with a warning, the dry-run plan).
 */
final class ExpMcpContentWriteFilesTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    private const GIF = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    private string $dir;

    private ExpMcpScriptedFileTransport $transport;

    public static function setUpBeforeClass(): void
    {
        ExpMcpTestSupport::load();
    }

    protected function setUp(): void
    {
        expMcpStructureWriteFixture::reset();
        ExpMcpFilesConverterStub::$calls = [];
        ExpMcpFakeKernel::node(2, 1, 1, ['depth' => 1, 'path_string' => '/1/2/']);
        ExpMcpFakeKernel::node(51, 2, 50, ['depth' => 2, 'path_string' => '/1/2/51/']);

        $this->dir = sys_get_temp_dir() . '/expmcp-contentfiles-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/import', 0700, true);
        mkdir($this->dir . '/outside', 0700, true);
        mkdir($this->dir . '/tmp', 0700, true);
        file_put_contents($this->dir . '/import/pixel.png', base64_decode(self::PNG));
        file_put_contents($this->dir . '/import/other.gif', base64_decode(self::GIF));
        file_put_contents($this->dir . '/import/report.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        file_put_contents($this->dir . '/outside/secret.png', base64_decode(self::PNG));

        $this->transport = new ExpMcpScriptedFileTransport();
        $this->transport->answers['https://img.example.org/remote.png'] = ['body' => base64_decode(self::PNG)];
    }

    protected function tearDown(): void
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
                                            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    /**
     * Class "gallery" (title ezstring, photo ezimage, doc ezbinaryfile, clip
     * ezmedia, body ezxmltext), class "image" (name, image). The store keeps
     * per object the values and, for a file value, what the kernel would
     * have stored (sha1 of the file it was given, alt text, base name).
     */
    private function tool(array $richText = []): expMcpContentWriteTool
    {
        $args    = expMcpStructureWriteFixture::toolArgs(true);
        $args[3] = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [expMcpStructureWriteFixture::SA]], 'RichText' => $richText]);
        $source  = new expMcpFileSource(
            ['allowed_directories' => [$this->dir . '/import'], 'allowed_hosts' => ['img.example.org', 'internal.example.org']],
            $this->dir . '/tmp',
            $this->transport,
            static fn(string $host): array => ['img.example.org' => ['93.184.216.34'], 'internal.example.org' => ['169.254.169.254']][$host] ?? []
        );

        $tool = new class(...$args) extends expMcpContentWriteTool {
            public array $store = [];

            public int $nextId = 100;

            public expMcpFileSource $source;

            protected function createFileSource()
            {
                return $this->source;
            }

            protected function contentClass($identifier)
            {
                if (!in_array($identifier, ['gallery', 'image'], true)) {
                    return null;
                }
                $class = new eZContentClass();
                $class->setAttribute('identifier', $identifier);

                return $class;
            }

            protected function classAttributeTypes(eZContentClass $class)
            {
                return $class->attribute('identifier') === 'image'
                    ? ['name' => 'ezstring', 'image' => 'ezimage']
                    : ['title' => 'ezstring', 'photo' => 'ezimage', 'doc' => 'ezbinaryfile', 'clip' => 'ezmedia', 'body' => 'ezxmltext'];
            }

            protected function richTextConverter()
            {
                return ExpMcpFilesConverterStub::class;
            }

            protected function objectByRemoteId($remoteId)
            {
                return isset($this->store[$remoteId]) ? new eZContentObject($this->store[$remoteId]) : null;
            }

            private function remoteOf(int $id): string
            {
                foreach ($this->store as $remote => $row) {
                    if ($row['id'] === $id) {
                        return $remote;
                    }
                }
                throw new LogicException("no object {$id}");
            }

            protected function defaultLanguage()
            {
                return 'eng-GB';
            }

            protected function initialLanguage(eZContentObject $object)
            {
                return 'eng-GB';
            }

            protected function placementState(eZContentObject $object)
            {
                $row = $this->store[$this->remoteOf((int)$object->attribute('id'))];

                return ['main_node_id' => $row['node'], 'parent_node_id' => $row['parent'], 'hidden' => false, 'priority' => 0,
                        'section_id' => 1, 'parent_node_ids' => [$row['parent']]];
            }

            protected function currentValues(eZContentObject $object, $language, array $identifiers, $format)
            {
                $values = $this->store[$this->remoteOf((int)$object->attribute('id'))]['values'];
                $out    = [];
                foreach ($identifiers as $identifier) {
                    $out[$identifier] = $values[$identifier] ?? '';
                }

                return $out;
            }

            protected function storedFile(eZContentObject $object, $language, $identifier)
            {
                return $this->store[$this->remoteOf((int)$object->attribute('id'))]['files'][$identifier] ?? null;
            }

            /** What fromString() would store: the file behind the path, the alt after "|". */
            private function files(array $values): array
            {
                $files = [];
                foreach ($values as $identifier => $value) {
                    $parts = explode('|', (string)$value, 2);
                    if (is_file($parts[0])) {
                        ExpMcpFakeKernel::$log[] = 'kernel:file(' . $identifier . ':' . basename($parts[0]) . ')';
                        $files[$identifier] = ['sha1' => sha1_file($parts[0]), 'alt' => $parts[1] ?? null, 'filename' => basename($parts[0])];
                    }
                }

                return $files;
            }

            protected function updateThroughKernel(eZContentObject $object, array $values, $format, $language)
            {
                $remote = $this->remoteOf((int)$object->attribute('id'));
                ExpMcpFakeKernel::$log[] = 'kernel:update(' . $remote . ':' . implode(',', array_keys($values)) . ')';
                $this->store[$remote]['files']   = $this->files($values) + $this->store[$remote]['files'];
                $this->store[$remote]['values']  = $values + $this->store[$remote]['values'];
                $this->store[$remote]['version']++;

                return ['version_before' => 1, 'version_after' => 2, 'name' => 'n'];
            }

            protected function createThroughKernel(eZContentObjectTreeNode $parentNode, eZContentClass $class, array $values, $format,
                                                   $language, $remoteId)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:create(' . $remoteId . ')';
                $id   = $this->nextId++;
                $node = $id + 1000;
                $this->store[(string)$remoteId] = [
                    'id' => $id, 'remote_id' => (string)$remoteId, 'status' => 1, 'class_identifier' => $class->attribute('identifier'),
                    'values' => $values, 'files' => $this->files($values), 'version' => 1,
                    'parent' => (int)$parentNode->attribute('node_id'), 'node' => $node,
                ];
                ExpMcpFakeKernel::node($node, (int)$parentNode->attribute('node_id'), $id);

                return ['object_id' => $id, 'node_id' => $node, 'name' => 'n', 'remote_id' => $remoteId];
            }
        };
        $tool->source = $source;

        return $tool;
    }

    private function upsert(expMcpContentWriteTool $tool, array $args): array
    {
        return $tool->run(...['action' => 'upsert'] + $args);
    }

    private static function gallery(string $remote, array $values, array $extra = []): array
    {
        return $extra + ['remote_id' => $remote, 'class_identifier' => 'gallery', 'parent_node_id' => 2, 'attributes' => $values];
    }

    private function tmpIsEmpty(): void
    {
        self::assertSame([], glob($this->dir . '/tmp/*'), 'temporary files are removed after the call');
    }

    // ── parsing ────────────────────────────────────────────────────────────

    public function testFileValuesAreParsedPerDatatype(): void
    {
        $types = ['title' => 'ezstring', 'photo' => 'ezimage', 'doc' => 'ezbinaryfile', 'clip' => 'ezmedia'];
        [$rest, $specs, $errors] = expMcpContentWriteTool::splitFileValues([
            'title' => 'T',
            'photo' => ['source' => ' /data/a.png ', 'alt' => 'A cat', 'filename' => 'cat.png'],
            'doc'   => ['source' => 'https://img.example.org/x.pdf'],
            'clip'  => ['source' => '/data/c.mp4', 'filename' => ''],
        ], $types, 'string');

        self::assertSame(['title' => 'T'], $rest);
        self::assertSame([], $errors);
        self::assertSame(['source' => '/data/a.png', 'alt' => 'A cat', 'filename' => 'cat.png', 'datatype' => 'ezimage', 'target' => 'image'], $specs['photo']);
        self::assertSame('file', $specs['doc']['target']);
        self::assertNull($specs['doc']['alt']);
        self::assertSame('media', $specs['clip']['target']);
        self::assertNull($specs['clip']['filename']);

        [, , $errors] = expMcpContentWriteTool::splitFileValues([
            'title' => ['source' => '/data/a.png'],
            'doc'   => ['source' => '/data/a.pdf', 'alt' => 'x'],
            'clip'  => ['source' => '', 'filename' => 'x'],
            'photo' => ['source' => '/data/a.png', 'width' => 3],
        ], $types, 'string');
        $reasons = array_column($errors, 'reason', 'attribute');
        self::assertStringContainsString('only accepted for ezimage, ezbinaryfile and ezmedia attributes, this one is ezstring', $reasons['title']);
        self::assertSame('"alt" is only for ezimage attributes', $reasons['doc']);
        self::assertSame('"source" must be a local path or an http(s) URL', $reasons['clip']);
        self::assertStringContainsString('unknown fields in the file value: width', $reasons['photo']);

        [, , $errors] = expMcpContentWriteTool::splitFileValues(['photo' => ['source' => '/data/a.png']], $types, 'serialized');
        self::assertStringContainsString('cannot be combined with format "serialized"', $errors[0]['reason']);
    }

    public function testValueStringsAndComparison(): void
    {
        self::assertSame('/tmp/x/a.png|Alt', expMcpContentWriteTool::fileValueString('ezimage', '/tmp/x/a.png', 'Alt'));
        self::assertSame('/tmp/x/a.png|', expMcpContentWriteTool::fileValueString('ezimage', '/tmp/x/a.png', null));
        self::assertSame('/tmp/x/a.pdf', expMcpContentWriteTool::fileValueString('ezbinaryfile', '/tmp/x/a.pdf', null));

        $spec   = ['alt' => null, 'filename' => null];
        $stored = ['sha1' => 'abc', 'alt' => 'Old', 'filename' => 'a.png'];
        self::assertTrue(expMcpContentWriteTool::sameFile($stored, $spec, 'abc', 'b.png'));
        self::assertFalse(expMcpContentWriteTool::sameFile($stored, $spec, 'abd', 'a.png'));
        self::assertFalse(expMcpContentWriteTool::sameFile(null, $spec, 'abc', 'a.png'));
        self::assertFalse(expMcpContentWriteTool::sameFile($stored, ['alt' => 'New', 'filename' => null], 'abc', 'a.png'));
        self::assertTrue(expMcpContentWriteTool::sameFile($stored, ['alt' => 'Old', 'filename' => 'a.png'], 'abc', 'a.png'));
        self::assertFalse(expMcpContentWriteTool::sameFile($stored, ['alt' => null, 'filename' => 'b.png'], 'abc', 'b.png'));
    }

    public function testImageRemoteId(): void
    {
        self::assertSame('expmcp-img-' . sha1('x'), expMcpContentWriteTool::imageRemoteId(strtoupper(sha1('x'))));
    }

    // ── file attributes ────────────────────────────────────────────────────

    public function testAnImageFromAnAllowedDirectoryIsStoredThenUnchanged(): void
    {
        $tool  = $this->tool();
        $value = ['title' => 'G', 'photo' => ['source' => $this->dir . '/import/pixel.png', 'alt' => 'A pixel', 'filename' => 'Logo.png']];

        $first = $this->upsert($tool, self::gallery('g1', $value))['items'][0];
        self::assertSame('create', $first['outcome']);
        self::assertSame(['attribute' => 'photo', 'source' => $this->dir . '/import/pixel.png', 'sha1' => sha1(base64_decode(self::PNG)),
                          'bytes' => strlen(base64_decode(self::PNG)), 'mime' => 'image/png', 'filename' => 'Logo.png', 'outcome' => 'changed'],
                         $first['files'][0]);
        self::assertSame(['sha1' => sha1(base64_decode(self::PNG)), 'alt' => 'A pixel', 'filename' => 'Logo.png'], $tool->store['g1']['files']['photo']);
        self::assertContains('kernel:file(photo:Logo.png)', ExpMcpFakeKernel::$log);
        $this->tmpIsEmpty();

        ExpMcpFakeKernel::$log = [];
        $again = $this->upsert($tool, self::gallery('g1', $value))['items'][0];
        self::assertSame('unchanged', $again['outcome']);
        self::assertSame('unchanged', $again['files'][0]['outcome']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
        $this->tmpIsEmpty();
    }

    public function testAnotherFileOrAltIsAnUpdateAndTheStoredAltIsKept(): void
    {
        $tool = $this->tool();
        $this->upsert($tool, self::gallery('g1', ['photo' => ['source' => $this->dir . '/import/pixel.png', 'alt' => 'Kept']]));

        $alt = $this->upsert($tool, self::gallery('g1', ['photo' => ['source' => $this->dir . '/import/pixel.png', 'alt' => 'New']]))['items'][0];
        self::assertSame('update', $alt['outcome']);
        self::assertSame(['photo'], $alt['changed_attributes']);

        $file = $this->upsert($tool, self::gallery('g1', ['photo' => ['source' => $this->dir . '/import/other.gif']]))['items'][0];
        self::assertSame('update', $file['outcome']);
        self::assertSame(['sha1' => sha1(base64_decode(self::GIF)), 'alt' => 'New', 'filename' => 'other.gif'], $tool->store['g1']['files']['photo'],
                         'without "alt" the stored alt text is kept');
        $this->tmpIsEmpty();
    }

    public function testABinaryFileAndARemoteImage(): void
    {
        $tool   = $this->tool();
        $result = $this->upsert($tool, self::gallery('g1', [
            'doc'   => ['source' => $this->dir . '/import/report.pdf', 'filename' => 'Annual report.pdf'],
            'photo' => ['source' => 'https://img.example.org/remote.png'],
        ]))['items'][0];

        self::assertSame('create', $result['outcome']);
        self::assertSame('application/pdf', $result['files'][0]['mime']);
        self::assertSame('Annual report.pdf', $tool->store['g1']['files']['doc']['filename']);
        self::assertStringEndsWith('/Annual report.pdf', $tool->store['g1']['values']['doc'], 'no "|" for ezbinaryfile');
        self::assertSame('remote.png', $tool->store['g1']['files']['photo']['filename']);
        self::assertSame('93.184.216.34', $this->transport->requests[0]['ip']);
        $this->tmpIsEmpty();

        $again = $this->upsert($tool, self::gallery('g1', ['photo' => ['source' => 'https://img.example.org/remote.png']]))['items'][0];
        self::assertSame('unchanged', $again['outcome'], 'a URL is compared after the download');
    }

    public function testRefusedSourcesRejectTheItemBeforeAnythingIsWritten(): void
    {
        $tool   = $this->tool();
        $result = $this->upsert($tool, ['items' => [
            self::gallery('g1', ['title' => 'x', 'photo' => ['source' => $this->dir . '/outside/secret.png']]),
            self::gallery('g2', ['photo' => ['source' => 'https://evil.test/a.png']]),
            self::gallery('g3', ['photo' => ['source' => 'https://internal.example.org/a.png']]),
            self::gallery('g4', ['photo' => ['source' => $this->dir . '/import/report.pdf']]),
            self::gallery('g5', ['title' => ['source' => $this->dir . '/import/pixel.png']]),
        ]]);

        self::assertSame(5, $result['summary']['error']);
        $reasons = array_map(static fn(array $item): string => $item['errors'][0]['reason'], $result['items']);
        self::assertStringContainsString('not below a directory of [FileImport] AllowedDirectories[]', $reasons[0]);
        self::assertStringContainsString('host not allowed', $reasons[1]);
        self::assertStringContainsString('resolves to a private or reserved address', $reasons[2]);
        self::assertStringContainsString('mime not allowed: application/pdf is not accepted for image attributes', $reasons[3]);
        self::assertStringContainsString('only accepted for ezimage', $reasons[4]);
        self::assertSame([], $tool->store);
        self::assertSame([], ExpMcpFakeKernel::mutated());
        self::assertSame([], $this->transport->requests);
    }

    public function testTheDownloadWaitsForThePermissionCheck(): void
    {
        $tool = $this->tool();
        $this->upsert($tool, self::gallery('g1', ['title' => 'x']));
        $guard = new class extends expMcpWriteGuard {
            public function __construct()
            {
            }

            public function assertCan(eZContentObject $object, $function, $language = null)
            {
                throw new RuntimeException("The write account 'agent' may not {$function} this object.");
            }
        };
        (new ReflectionProperty(expMcpContentWriteTool::class, 'guardian'))->setValue($tool, $guard);

        $result = $this->upsert($tool, self::gallery('g1', ['photo' => ['source' => 'https://img.example.org/remote.png']]))['items'][0];

        self::assertSame('error', $result['outcome']);
        self::assertStringContainsString('may not edit', $result['error']);
        self::assertSame([], $this->transport->requests);
    }

    public function testADryRunDownloadsNothing(): void
    {
        $tool = $this->tool();
        $this->upsert($tool, self::gallery('g1', ['photo' => ['source' => $this->dir . '/import/pixel.png']]));
        ExpMcpFakeKernel::$log = [];

        $result = $this->upsert($tool, ['dry_run' => true, 'items' => [
            self::gallery('g1', ['photo' => ['source' => $this->dir . '/import/pixel.png']]),
            self::gallery('g1', ['photo' => ['source' => $this->dir . '/import/other.gif']]),
            self::gallery('g1', ['photo' => ['source' => 'https://img.example.org/remote.png']]),
            self::gallery('g9', ['photo' => ['source' => 'https://img.example.org/remote.png']]),
        ]]);

        self::assertSame(['unchanged', 'update', 'update', 'create'], array_column($result['items'], 'outcome'));
        self::assertSame(['unchanged', 'planned', 'planned', 'planned'],
                         array_map(static fn(array $item): string => $item['files'][0]['outcome'], $result['items']));
        self::assertStringContainsString('not downloaded in a dry run', $result['items'][2]['files'][0]['note']);
        self::assertSame([], $this->transport->requests);
        self::assertSame([], ExpMcpFakeKernel::mutated());
        $this->tmpIsEmpty();
    }

    // ── images in rich text ────────────────────────────────────────────────

    public function testWithoutImageNodeImagesStayAsTheyAre(): void
    {
        $tool   = $this->tool();
        $result = $this->upsert($tool, self::gallery('g1', ['body' => '![A pixel](' . $this->dir . '/import/pixel.png)'], ['format' => 'markdown']));

        self::assertSame('create', $result['items'][0]['outcome']);
        self::assertArrayNotHasKey('images', ExpMcpFilesConverterStub::$calls[0]);
        self::assertArrayNotHasKey('images', $result['items'][0]);
    }

    public function testImagesBecomeImageObjectsAndAreReused(): void
    {
        $tool = $this->tool(['ImageParentNodeID' => '51']);
        $md   = "Look:\n\n![A pixel](" . $this->dir . "/import/pixel.png)\n\nand again ![same](" . $this->dir . '/import/pixel.png)';

        $item = $this->upsert($tool, self::gallery('g1', ['body' => $md], ['format' => 'markdown']))['items'][0];

        $remote = expMcpContentWriteTool::imageRemoteId(sha1(base64_decode(self::PNG)));
        self::assertSame('create', $item['outcome']);
        self::assertArrayHasKey($remote, $tool->store);
        $image = $tool->store[$remote];
        self::assertSame('image', $image['class_identifier']);
        self::assertSame(51, $image['parent']);
        self::assertSame('A pixel', $image['values']['name']);
        self::assertSame(['sha1' => sha1(base64_decode(self::PNG)), 'alt' => 'A pixel', 'filename' => 'pixel.png'], $image['files']['image']);
        self::assertSame([['src' => $this->dir . '/import/pixel.png', 'action' => 'create', 'object_id' => $image['id']]], $item['images']);
        self::assertStringContainsString('src="ezobject://' . $image['id'] . '"', $tool->store['g1']['values']['body']);
        self::assertStringNotContainsString($this->dir, $tool->store['g1']['values']['body']);
        self::assertContains('guard:assertCanCreate(51,eng-GB)', ExpMcpFakeKernel::$log);
        $audits = array_column(expMcpStructureWriteFixture::$audits, 'details');
        self::assertSame('rich_text_image', $audits[0]['via']);
        $this->tmpIsEmpty();

        // Another object with the same picture reuses the image object.
        $other = $this->upsert($tool, self::gallery('g2', ['body' => '![x](' . $this->dir . '/import/pixel.png)'], ['format' => 'markdown']))['items'][0];
        self::assertSame([['src' => $this->dir . '/import/pixel.png', 'action' => 'reuse', 'object_id' => $image['id']]], $other['images']);
        self::assertCount(3, $tool->store);

        // The same text again: nothing new, the item is unchanged.
        $again = $this->upsert($tool, self::gallery('g1', ['body' => $md], ['format' => 'markdown']))['items'][0];
        self::assertSame('unchanged', $again['outcome']);
        self::assertCount(3, $tool->store);
    }

    public function testRefusedImagesStayLinksWithAWarning(): void
    {
        $tool = $this->tool(['ImageParentNodeID' => '51']);
        $html = '<p><img src="' . $this->dir . '/outside/secret.png" alt="s" /><img src="images/rel.png" alt="r" />'
              . '<img src="https://internal.example.org/x.png" alt="i" /></p>';

        $item = $this->upsert($tool, self::gallery('g1', ['body' => $html], ['format' => 'html']))['items'][0];

        self::assertSame('create', $item['outcome']);
        self::assertSame(['refused', 'refused', 'refused'], array_column($item['images'], 'action'));
        self::assertStringContainsString('AllowedDirectories', $item['images'][0]['reason']);
        self::assertStringContainsString('not an absolute path or an http(s) URL', $item['images'][1]['reason']);
        self::assertStringContainsString('private or reserved address', $item['images'][2]['reason']);
        $warnings = array_column($item['warnings'], 'message');
        self::assertCount(3, array_filter($warnings, static fn(string $w): bool => str_contains($w, 'not embedded') && str_contains($w, 'it became a link')));
        self::assertStringContainsString('src="images/rel.png"', $tool->store['g1']['values']['body'], 'a refused image is left to the converter');
        self::assertCount(1, $tool->store);
    }

    public function testAnImageNodeOrClassThatDoesNotFitRefusesEveryImage(): void
    {
        $tool = $this->tool(['ImageParentNodeID' => '999']);
        $item = $this->upsert($tool, self::gallery('g1', ['body' => '![a](' . $this->dir . '/import/pixel.png)'], ['format' => 'markdown']))['items'][0];
        self::assertStringContainsString('ImageParentNodeID 999 is no node', $item['images'][0]['reason']);

        $tool = $this->tool(['ImageParentNodeID' => '51', 'ImageClass' => 'gallery_missing']);
        $item = $this->upsert($tool, self::gallery('g1', ['body' => '![a](' . $this->dir . '/import/pixel.png)'], ['format' => 'markdown']))['items'][0];
        self::assertStringContainsString("ImageClass 'gallery_missing' is no content class", $item['images'][0]['reason']);
    }

    public function testADryRunPlansImagesWithoutCreatingOrDownloading(): void
    {
        $tool = $this->tool(['ImageParentNodeID' => '51']);
        $this->upsert($tool, self::gallery('g0', ['body' => '![a](' . $this->dir . '/import/other.gif)'], ['format' => 'markdown']));
        ExpMcpFakeKernel::$log = [];
        $md = '![a](' . $this->dir . '/import/pixel.png) ![b](' . $this->dir . '/import/other.gif) '
            . '![c](https://img.example.org/remote.png) ![d](https://evil.test/d.png)';

        $item = $this->upsert($tool, ['dry_run' => true] + self::gallery('g1', ['body' => $md], ['format' => 'markdown']))['items'][0];

        self::assertSame('create', $item['outcome']);
        self::assertSame(['create', 'reuse', 'create (or reuse after download)', 'refused'], array_column($item['images'], 'action'));
        self::assertStringContainsString('host not allowed', $item['images'][3]['reason']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
        self::assertSame([], $this->transport->requests);
        self::assertCount(2, $tool->store);
        $this->tmpIsEmpty();
    }

    public function testASkippedItemCreatesNoImages(): void
    {
        $tool = $this->tool(['ImageParentNodeID' => '51']);
        $this->upsert($tool, self::gallery('g1', ['title' => 'x']));

        $item = $this->upsert($tool, self::gallery('g1', ['body' => '![a](' . $this->dir . '/import/pixel.png)'],
                                                   ['format' => 'markdown', 'if_exists' => 'skip']))['items'][0];

        self::assertSame('skip', $item['outcome']);
        self::assertSame('create', $item['images'][0]['action'], 'planned only');
        self::assertCount(1, $tool->store);
    }

    // ── order: nothing is fetched, created or registered before the checks ─

    /** A guard that refuses content/create below node 2 and, optionally, edit and read. */
    private function refusingGuard(expMcpContentWriteTool $tool, bool $edit = false, bool $read = false): void
    {
        $guard = new class($edit, $read) extends expMcpWriteGuard {
            public function __construct(private bool $edit, private bool $read)
            {
            }

            public function userId()
            {
                return 42;
            }

            public function assertCanCreate(eZContentObjectTreeNode $parentNode, eZContentClass $class, $language = null)
            {
                if ((int)$parentNode->attribute('node_id') === 2) {
                    throw new RuntimeException("The write account 'agent' may not create below node 2.");
                }
            }

            public function assertCan(eZContentObject $object, $function, $language = null)
            {
                if (($function === 'edit' && !$this->edit) || ($function === 'read' && !$this->read)) {
                    throw new RuntimeException("The write account 'agent' has no '{$function}' permission.");
                }
            }

            public function audit($action, array $details)
            {
            }

            public function invalidate(array $objectIds)
            {
            }
        };
        (new ReflectionProperty(expMcpContentWriteTool::class, 'guardian'))->setValue($tool, $guard);
    }

    private static function realCalls(): array
    {
        return array_values(array_filter(ExpMcpFilesConverterStub::$calls, static fn(array $o): bool => empty($o['dry_run'])));
    }

    public function testARefusedCreateLeavesNoImageAndRegistersNothing(): void
    {
        $tool = $this->tool(['ImageParentNodeID' => '51']);
        $this->refusingGuard($tool);
        $md = '![a](' . $this->dir . '/import/pixel.png) ![u](https://img.example.org/remote.png) [x](https://example.org/new)';

        $item = $this->upsert($tool, self::gallery('g1', ['body' => $md], ['format' => 'markdown']))['items'][0];

        self::assertSame('error', $item['outcome']);
        self::assertStringContainsString('may not create below node 2', $item['error']);
        self::assertSame([], $tool->store, 'no image object');
        self::assertSame([], $this->transport->requests, 'nothing downloaded');
        self::assertSame([], self::realCalls(), 'only plan-mode conversions (no ezurl rows)');
        $this->tmpIsEmpty();
    }

    public function testARefusedUpdateLeavesNoImage(): void
    {
        $tool = $this->tool(['ImageParentNodeID' => '51']);
        $this->upsert($tool, self::gallery('g1', ['title' => 'x']));
        $this->refusingGuard($tool, edit: false);
        ExpMcpFilesConverterStub::$calls = [];

        $item = $this->upsert($tool, self::gallery('g1', ['body' => '![u](https://img.example.org/remote.png)'], ['format' => 'markdown']))['items'][0];

        self::assertSame('error', $item['outcome']);
        self::assertCount(1, $tool->store);
        self::assertSame([], $this->transport->requests);
        self::assertSame([], self::realCalls());
    }

    public function testSkipAndUnchangedDownloadNothing(): void
    {
        $tool = $this->tool(['ImageParentNodeID' => '51']);
        $md   = '![u](https://img.example.org/remote.png)';
        $this->upsert($tool, self::gallery('g1', ['body' => $md], ['format' => 'markdown']));
        self::assertCount(1, $this->transport->requests);
        ExpMcpFilesConverterStub::$calls = [];

        $skip = $this->upsert($tool, self::gallery('g1', ['body' => $md], ['format' => 'markdown', 'if_exists' => 'skip']))['items'][0];
        self::assertSame('skip', $skip['outcome']);
        self::assertSame('create (or reuse after download)', $skip['images'][0]['action']);

        // The same text again: a URL image is a link in plan mode, so the
        // text differs there and is converted for real (after the edit
        // check), downloaded, found again by its content: unchanged.
        $other = $this->upsert($tool, self::gallery('g1', ['body' => $md], ['format' => 'markdown']))['items'][0];
        self::assertSame('unchanged', $other['outcome']);
        self::assertSame('reuse', $other['images'][0]['action']);
        self::assertCount(2, $this->transport->requests, 'downloaded once more, after the edit check, to compare');
        self::assertCount(2, $tool->store, 'no second image object');

        // A text without images that is equal in plan mode is not converted for real.
        $this->upsert($tool, self::gallery('g2', ['body' => 'plain *text*'], ['format' => 'markdown']));
        ExpMcpFilesConverterStub::$calls = [];
        $plain = $this->upsert($tool, self::gallery('g2', ['body' => 'plain *text*'], ['format' => 'markdown']))['items'][0];
        self::assertSame('unchanged', $plain['outcome']);
        self::assertSame([], self::realCalls());
    }

    public function testAReusedImageMustBeOfTheImageClassAndReadable(): void
    {
        $tool   = $this->tool(['ImageParentNodeID' => '51']);
        $remote = expMcpContentWriteTool::imageRemoteId(sha1(base64_decode(self::PNG)));
        $tool->store[$remote] = ['id' => 7, 'remote_id' => $remote, 'status' => 1, 'class_identifier' => 'gallery', 'values' => [],
                                 'files' => [], 'version' => 1, 'parent' => 2, 'node' => 1007];
        $md = '![a](' . $this->dir . '/import/pixel.png)';

        $item = $this->upsert($tool, self::gallery('g1', ['body' => $md], ['format' => 'markdown']))['items'][0];
        self::assertSame('refused', $item['images'][0]['action']);
        self::assertStringContainsString("is of class 'gallery', not the image class 'image'", $item['images'][0]['reason']);
        self::assertStringNotContainsString('ezobject://7', $tool->store['g1']['values']['body']);

        $tool->store[$remote]['class_identifier'] = 'image';
        $this->refusingGuard($tool, edit: true, read: false);
        $item = $this->upsert($tool, ['dry_run' => true] + self::gallery('g9', ['body' => $md], ['format' => 'markdown', 'parent_node_id' => 51]))['items'][0];
        self::assertSame('refused', $item['images'][0]['action']);
        self::assertStringContainsString("no 'read' permission", $item['images'][0]['reason']);
    }
}
