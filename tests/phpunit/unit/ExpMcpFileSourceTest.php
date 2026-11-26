<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/classes/expmcpfilesource.php';

/**
 * A transport that answers from a script instead of the network and records
 * every request (URL, host, port, pinned address).
 */
final class ExpMcpScriptedFileTransport implements expMcpFileTransport
{
    /** @var array<string, array> url => answer ('status', 'location', 'body', 'too_large', 'error') */
    public array $answers = [];

    /** @var list<array> */
    public array $requests = [];

    public function get($url, $host, $port, $ip, $sink, $maxBytes, $timeout)
    {
        $this->requests[] = ['url' => $url, 'host' => $host, 'port' => $port, 'ip' => $ip];
        $answer = $this->answers[$url] ?? ['status' => 404];
        $body   = (string)($answer['body'] ?? '');
        if (strlen($body) > $maxBytes || !empty($answer['too_large'])) {
            return ['status' => 200, 'location' => null, 'bytes' => 0, 'too_large' => true, 'error' => null];
        }
        fwrite($sink, $body);

        return ['status' => $answer['status'] ?? 200, 'location' => $answer['location'] ?? null, 'bytes' => strlen($body),
                'too_large' => false, 'error' => $answer['error'] ?? null];
    }
}

/**
 * expMcpFileSource: the address ranges (IPv4, IPv6, IPv4 inside IPv6), the
 * host allowlist, the URL rules, redirects checked hop by hop, the size cap,
 * the sniffed type, the local path rules (.., symlinks), the file names and
 * the removal of temporary files.
 */
final class ExpMcpFileSourceTest extends TestCase
{
    /** A 1x1 PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/expmcp-filesource-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/allowed/sub', 0700, true);
        mkdir($this->dir . '/outside', 0700, true);
        mkdir($this->dir . '/tmp', 0700, true);
        file_put_contents($this->dir . '/allowed/sub/pixel.png', base64_decode(self::PNG));
        file_put_contents($this->dir . '/outside/secret.png', base64_decode(self::PNG));
        file_put_contents($this->dir . '/allowed/page.png', '<html><body>not an image</body></html>');
    }

    protected function tearDown(): void
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
                                            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    private function source(array $config = [], ?ExpMcpScriptedFileTransport $transport = null, ?array $dns = null): expMcpFileSource
    {
        $dns ??= ['img.example.org' => ['93.184.216.34'], 'cdn.example.org' => ['93.184.216.35', '2606:2800:220:1::1']];

        return new expMcpFileSource(
            $config + ['allowed_directories' => [$this->dir . '/allowed'], 'allowed_hosts' => ['img.example.org', '*.example.org']],
            $this->dir . '/tmp',
            $transport ?? new ExpMcpScriptedFileTransport(),
            static fn(string $host): array => $dns[$host] ?? []
        );
    }

    private function refusal(callable $call): expMcpFileSourceException
    {
        try {
            $call();
        } catch (expMcpFileSourceException $e) {
            return $e;
        }
        self::fail('expected a refusal');
    }

    // ── addresses ──────────────────────────────────────────────────────────

    public static function addresses(): array
    {
        return [
            ['8.8.8.8', true], ['93.184.216.34', true], ['172.32.0.1', true], ['100.128.0.1', true],
            ['127.0.0.1', false], ['127.255.255.254', false], ['10.1.2.3', false], ['172.16.0.1', false], ['172.31.255.255', false],
            ['192.168.1.1', false], ['169.254.169.254', false], ['100.64.0.1', false], ['0.0.0.0', false], ['0.1.2.3', false],
            ['224.0.0.1', false], ['239.255.255.250', false], ['255.255.255.255', false], ['240.0.0.1', false], ['198.18.0.1', false],
            ['192.0.2.1', false], ['203.0.113.9', false], ['192.0.0.170', false],
            ['2606:2800:220:1::1', true], ['2a00:1450:4001:80b::200e', true], ['2001:4860:4860::8888', true],
            ['::1', false], ['::', false], ['fe80::1', false], ['febf::1', false], ['fc00::1', false], ['fd12:3456::1', false],
            ['ff02::1', false], ['2001:db8::1', false], ['2001::1', false], ['100::1', false], ['fec0::1', false],
            ['::ffff:127.0.0.1', false], ['::ffff:7f00:1', false], ['::ffff:169.254.169.254', false], ['::ffff:10.0.0.1', false],
            ['::ffff:8.8.8.8', true], ['::127.0.0.1', false], ['::8.8.8.8', true], ['64:ff9b::a00:1', false], ['64:ff9b::808:808', true],
            ['2002:7f00:1::', false], ['2002:a9fe:a9fe::1', false], ['2002:808:808::1', true],
            ['not-an-ip', false], ['', false], ['1.2.3', false], ['::ffff:999.0.0.1', false],
        ];
    }

    #[DataProvider('addresses')]
    public function testOnlyPublicAddressesPass(string $ip, bool $public): void
    {
        self::assertSame($public, expMcpFileSource::isPublicIp($ip), $ip);
    }

    // ── hosts and URLs ─────────────────────────────────────────────────────

    public function testHostPatterns(): void
    {
        $list = ['img.example.org', '*.media.example.net', '93.184.216.34'];
        self::assertTrue(expMcpFileSource::hostAllowed('img.example.org', $list));
        self::assertTrue(expMcpFileSource::hostAllowed('IMG.Example.ORG.', $list));
        self::assertTrue(expMcpFileSource::hostAllowed('a.media.example.net', $list));
        self::assertTrue(expMcpFileSource::hostAllowed('a.b.media.example.net', $list));
        self::assertTrue(expMcpFileSource::hostAllowed('93.184.216.34', $list));
        self::assertFalse(expMcpFileSource::hostAllowed('media.example.net', $list), 'the wildcard does not cover the domain itself');
        self::assertFalse(expMcpFileSource::hostAllowed('evilmedia.example.net', $list));
        self::assertFalse(expMcpFileSource::hostAllowed('img.example.org.evil.com', $list));
        self::assertFalse(expMcpFileSource::hostAllowed('other.example.org', $list));
        self::assertFalse(expMcpFileSource::hostAllowed('*.media.example.net', $list));
        self::assertFalse(expMcpFileSource::hostAllowed('img.exämple.org', $list));
        self::assertFalse(expMcpFileSource::hostAllowed('img.example.org', []));
    }

    public function testEverythingIsOffWithoutTheLists(): void
    {
        $off = new expMcpFileSource([], $this->dir . '/tmp', new ExpMcpScriptedFileTransport(), static fn() => ['93.184.216.34']);
        self::assertSame('not_allowed', $this->refusal(fn() => $off->check('https://img.example.org/a.png', 'image'))->reason);
        self::assertSame('not_allowed', $this->refusal(fn() => $off->check($this->dir . '/allowed/sub/pixel.png', 'image'))->reason);
        self::assertStringContainsString('AllowedHosts[] is empty', $this->refusal(fn() => $off->fetch('https://img.example.org/a.png', 'image'))->getMessage());
    }

    public function testUrlRules(): void
    {
        $source = $this->source();
        $cases  = [
            'ftp://img.example.org/a.png'           => 'not_allowed',
            'https://user:pw@img.example.org/a.png' => 'credentials',
            'https://img.example.org:8443/a.png'    => 'port_not_allowed',
            'https://evil.test/a.png'               => 'host_not_allowed',
            'https://unknown.example.org/a.png'     => 'unresolved',
            'https://img.example.org/a b.png'       => 'bad_url',
            'relative/a.png'                        => 'not_allowed',
        ];
        foreach ($cases as $url => $reason) {
            self::assertSame($reason, $this->refusal(fn() => $source->check($url, 'image'))->reason, $url);
        }
        self::assertStringNotContainsString('pw', $this->refusal(fn() => $source->check('https://user:pw@img.example.org/a.png', 'image'))->getMessage());
        $checked = $source->check('https://cdn.example.org/x.png', 'image');
        self::assertSame(['kind' => 'url', 'host' => 'cdn.example.org', 'addresses' => ['93.184.216.35', '2606:2800:220:1::1']], $checked);
    }

    public function testEveryResolvedAddressIsChecked(): void
    {
        $source = $this->source([], null, ['img.example.org' => ['93.184.216.34', '10.0.0.7']]);
        $e      = $this->refusal(fn() => $source->check('https://img.example.org/a.png', 'image'));

        self::assertSame('private_address', $e->reason);
        self::assertStringContainsString('resolves to a private or reserved address (img.example.org → 10.0.0.7)', $e->getMessage());

        $mapped = $this->source([], null, ['img.example.org' => ['::ffff:169.254.169.254']]);
        self::assertSame('private_address', $this->refusal(fn() => $mapped->check('https://img.example.org/a.png', 'image'))->reason);
    }

    // ── downloads ──────────────────────────────────────────────────────────

    public function testDownloadIsPinnedToTheCheckedAddressAndSniffed(): void
    {
        $transport = new ExpMcpScriptedFileTransport();
        $transport->answers['https://img.example.org/photos/Sun%20set.png?x=1'] = ['body' => base64_decode(self::PNG)];
        $source = $this->source([], $transport);

        $file = $source->fetch('https://img.example.org/photos/Sun%20set.png?x=1', 'image');

        self::assertSame([['url' => 'https://img.example.org/photos/Sun%20set.png?x=1', 'host' => 'img.example.org', 'port' => 443,
                           'ip' => '93.184.216.34']], $transport->requests);
        self::assertSame('image/png', $file['mime']);
        self::assertSame('Sun set.png', $file['filename']);
        self::assertSame(sha1(base64_decode(self::PNG)), $file['sha1']);
        self::assertSame('url', $file['kind']);
        self::assertFileExists($file['path']);
        self::assertStringStartsWith($this->dir . '/tmp/', $file['path']);

        $source->release();
        self::assertFileDoesNotExist($file['path']);
        self::assertSame([], glob($this->dir . '/tmp/*'));
    }

    public function testRedirectsAreCheckedHopByHop(): void
    {
        $transport = new ExpMcpScriptedFileTransport();
        $transport->answers += [
            'https://img.example.org/ok'      => ['status' => 302, 'location' => '/real/pixel'],
            'https://img.example.org/real/pixel' => ['status' => 301, 'location' => 'https://cdn.example.org/p.png'],
            'https://cdn.example.org/p.png'   => ['body' => base64_decode(self::PNG)],
            'https://img.example.org/away'    => ['status' => 302, 'location' => 'https://evil.test/p.png'],
            'https://img.example.org/inside'  => ['status' => 307, 'location' => 'http://internal.example.org/p.png'],
            'http://img.example.org/inside'   => ['status' => 307, 'location' => 'http://internal.example.org/p.png'],
            'https://img.example.org/down'    => ['status' => 302, 'location' => 'http://img.example.org/p.png'],
            'https://img.example.org/nowhere' => ['status' => 302],
            'https://img.example.org/r1'      => ['status' => 302, 'location' => '/r2'],
            'https://img.example.org/r2'      => ['status' => 302, 'location' => '/r3'],
            'https://img.example.org/r3'      => ['status' => 302, 'location' => '/r4'],
            'https://img.example.org/r4'      => ['status' => 302, 'location' => '/r5'],
            'https://img.example.org/gone'    => ['status' => 404],
        ];
        $dns    = ['img.example.org' => ['93.184.216.34'], 'cdn.example.org' => ['93.184.216.35'], 'internal.example.org' => ['127.0.0.1']];
        $source = $this->source([], $transport, $dns);

        $file = $source->fetch('https://img.example.org/ok', 'image', 'custom name.png');
        self::assertSame('custom name.png', $file['filename']);
        self::assertSame(['93.184.216.34', '93.184.216.34', '93.184.216.35'], array_column($transport->requests, 'ip'));

        $away = $this->refusal(fn() => $source->fetch('https://img.example.org/away', 'image'));
        self::assertSame('host_not_allowed', $away->reason);
        self::assertStringContainsString('(redirect to https://evil.test/p.png)', $away->getMessage());
        self::assertSame('private_address', $this->refusal(fn() => $source->fetch('http://img.example.org/inside', 'image'))->reason);
        self::assertStringContainsString('from https to http', $this->refusal(fn() => $source->fetch('https://img.example.org/down', 'image'))->getMessage());
        self::assertStringContainsString('without a Location', $this->refusal(fn() => $source->fetch('https://img.example.org/nowhere', 'image'))->getMessage());
        self::assertStringContainsString('more than 3 redirects', $this->refusal(fn() => $source->fetch('https://img.example.org/r1', 'image'))->getMessage());
        self::assertStringContainsString('HTTP 404', $this->refusal(fn() => $source->fetch('https://img.example.org/gone', 'image'))->getMessage());
        self::assertNotContains('https://evil.test/p.png', array_column($transport->requests, 'url'), 'a refused hop is never requested');
    }

    public function testRedirectLocations(): void
    {
        $base = 'https://img.example.org/a/b/c.png?x=1';
        self::assertSame('https://other.example.org/x', expMcpFileSource::resolveRedirect($base, 'https://other.example.org/x'));
        self::assertSame('https://cdn.example.org/y', expMcpFileSource::resolveRedirect($base, '//cdn.example.org/y'));
        self::assertSame('https://img.example.org/root', expMcpFileSource::resolveRedirect($base, '/root'));
        self::assertSame('https://img.example.org/a/b/d.png', expMcpFileSource::resolveRedirect($base, 'd.png'));
        self::assertSame('https://img.example.org/a/e.png', expMcpFileSource::resolveRedirect($base, '../e.png'));
        self::assertSame('https://img.example.org/a/b/c.png?y=2', expMcpFileSource::resolveRedirect($base, '?y=2'));
        self::assertNull(expMcpFileSource::resolveRedirect($base, ''));
    }

    public function testTheSizeCapHoldsWhileStreamingAndForLocalFiles(): void
    {
        $transport = new ExpMcpScriptedFileTransport();
        $transport->answers['https://img.example.org/big.png'] = ['body' => str_repeat('x', 200)];
        $source = $this->source(['max_bytes' => 50], $transport);

        $e = $this->refusal(fn() => $source->fetch('https://img.example.org/big.png', 'image'));
        self::assertSame('too_large', $e->reason);
        self::assertStringContainsString('too large', $e->getMessage());
        self::assertSame('too_large', $this->refusal(fn() => $source->fetch($this->dir . '/allowed/sub/pixel.png', 'image'))->reason);
        self::assertSame('too_large', $this->refusal(fn() => $source->check($this->dir . '/allowed/sub/pixel.png', 'image'))->reason);
        $source->release();
        self::assertSame([], glob($this->dir . '/tmp/*'));
    }

    public function testTheTypeIsSniffedNotTakenFromTheName(): void
    {
        $transport = new ExpMcpScriptedFileTransport();
        $transport->answers['https://img.example.org/fake.png'] = ['body' => '<html><script>alert(1)</script></html>'];
        $transport->answers['https://img.example.org/pixel']    = ['body' => base64_decode(self::PNG)];
        $source = $this->source([], $transport);

        $e = $this->refusal(fn() => $source->fetch('https://img.example.org/fake.png', 'image'));
        self::assertSame('mime_not_allowed', $e->reason);
        self::assertStringContainsString('mime not allowed: text/html', $e->getMessage());
        self::assertSame('mime_not_allowed', $this->refusal(fn() => $source->check($this->dir . '/allowed/page.png', 'image'))->reason);

        $pixel = $source->fetch('https://img.example.org/pixel', 'image');
        self::assertSame('pixel.png', $pixel['filename'], 'the extension follows the sniffed type');
        self::assertSame('mime_not_allowed', $this->refusal(fn() => $source->fetch('https://img.example.org/pixel', 'media'))->reason);

        $narrow = $this->source(['mime_types' => ['image' => ['image/gif']]], $transport);
        self::assertSame('mime_not_allowed', $this->refusal(fn() => $narrow->fetch('https://img.example.org/pixel', 'image'))->reason);
    }

    // ── local files ────────────────────────────────────────────────────────

    public function testLocalFilesOnlyBelowTheAllowedDirectories(): void
    {
        $source = $this->source();

        $checked = $source->check($this->dir . '/allowed/sub/pixel.png', 'image');
        self::assertSame(['kind' => 'path', 'bytes' => strlen(base64_decode(self::PNG)), 'mime' => 'image/png',
                          'sha1' => sha1(base64_decode(self::PNG)), 'filename' => 'pixel.png'], $checked);

        $file = $source->fetch($this->dir . '/allowed/sub/pixel.png', 'image', 'Logo.png');
        self::assertSame('Logo.png', $file['filename']);
        self::assertSame('path', $file['kind']);
        self::assertSame(base64_decode(self::PNG), file_get_contents($file['path']));

        self::assertSame('path_not_allowed', $this->refusal(fn() => $source->check($this->dir . '/allowed/../outside/secret.png', 'image'))->reason);
        self::assertSame('path_not_allowed', $this->refusal(fn() => $source->check($this->dir . '/outside/secret.png', 'image'))->reason);
        self::assertSame('not_found', $this->refusal(fn() => $source->check($this->dir . '/allowed/nope.png', 'image'))->reason);
        self::assertSame('not_a_file', $this->refusal(fn() => $source->check($this->dir . '/allowed/sub', 'image'))->reason);
        self::assertSame('path_not_allowed', $this->refusal(fn() => $source->check($this->dir . '/allowed', 'image'))->reason,
                         'the allowed directory itself is no file below it');
        self::assertSame('not_allowed', $this->refusal(fn() => $source->check("{$this->dir}/allowed/sub/pixel.png\0.gif", 'image'))->reason);
    }

    public function testSymlinksCannotEscape(): void
    {
        symlink($this->dir . '/outside/secret.png', $this->dir . '/allowed/link.png');
        symlink($this->dir . '/outside', $this->dir . '/allowed/linkdir');
        symlink($this->dir . '/allowed/sub/pixel.png', $this->dir . '/allowed/inner.png');
        $source = $this->source();

        self::assertSame('path_not_allowed', $this->refusal(fn() => $source->check($this->dir . '/allowed/link.png', 'image'))->reason);
        self::assertSame('path_not_allowed', $this->refusal(fn() => $source->fetch($this->dir . '/allowed/link.png', 'image'))->reason);
        self::assertSame('path_not_allowed', $this->refusal(fn() => $source->check($this->dir . '/allowed/linkdir/secret.png', 'image'))->reason);
        self::assertSame('pixel.png', $source->check($this->dir . '/allowed/inner.png', 'image')['filename'],
                         'a link that stays inside resolves to its target');
    }

    public function testAnAllowedDirectoryGivenThroughASymlinkIsResolved(): void
    {
        symlink($this->dir . '/allowed', $this->dir . '/alias');
        $source = $this->source(['allowed_directories' => [$this->dir . '/alias']]);

        self::assertSame('image/png', $source->check($this->dir . '/allowed/sub/pixel.png', 'image')['mime']);
        self::assertSame('path_not_allowed', $this->refusal(fn() => $source->check($this->dir . '/outside/secret.png', 'image'))->reason);
    }

    public function testPathInside(): void
    {
        self::assertTrue(expMcpFileSource::pathInside('/data/in/a.png', ['/data/in/']));
        self::assertTrue(expMcpFileSource::pathInside('/data/in/a.png', ['/data/in']));
        self::assertFalse(expMcpFileSource::pathInside('/data/inside/a.png', ['/data/in']));
        self::assertFalse(expMcpFileSource::pathInside('/data/in', ['/data/in']));
    }

    // ── names ──────────────────────────────────────────────────────────────

    public function testTheTransportGetsTheNormalizedUrl(): void
    {
        $transport = new ExpMcpScriptedFileTransport();
        $transport->answers['https://img.example.org/A.png?x=1'] = ['status' => 302, 'location' => 'https://CDN.Example.org./p.png#top'];
        $transport->answers['https://cdn.example.org/p.png']     = ['body' => base64_decode(self::PNG)];
        $source = $this->source([], $transport);

        $source->fetch('HTTPS://IMG.Example.ORG./A.png?x=1#frag', 'image');

        self::assertSame(['https://img.example.org/A.png?x=1', 'https://cdn.example.org/p.png'], array_column($transport->requests, 'url'));
        self::assertSame(['img.example.org', 'cdn.example.org'], array_column($transport->requests, 'host'));
        self::assertSame(['93.184.216.34', '93.184.216.35'], array_column($transport->requests, 'ip'));
    }

    public function testSameIp(): void
    {
        self::assertTrue(expMcpCurlFileTransport::sameIp('2606:2800:220:1::1', '2606:2800:0220:0001:0:0:0:1'));
        self::assertTrue(expMcpCurlFileTransport::sameIp('[::1]', '::1'));
        self::assertTrue(expMcpCurlFileTransport::sameIp('93.184.216.34', '93.184.216.34'));
        self::assertFalse(expMcpCurlFileTransport::sameIp('93.184.216.34', '93.184.216.35'));
        self::assertFalse(expMcpCurlFileTransport::sameIp('', ''));
    }

    public function testSafeFilenames(): void
    {
        self::assertSame('x.php.bin', expMcpFileSource::safeFilename('x.php', 'application/x-admin-added'));
        self::assertSame('x.bin', expMcpFileSource::safeFilename('x', 'application/x-admin-added'));
        self::assertSame('x.bin', expMcpFileSource::safeFilename('x.bin', 'application/x-admin-added'));
        self::assertSame('a_b.png', expMcpFileSource::safeFilename('a|b.png', 'image/png'));
        self::assertSame('passwd.txt', expMcpFileSource::safeFilename('../../etc/passwd', 'text/plain'));
        self::assertSame('photo.jpg', expMcpFileSource::safeFilename('photo', 'image/jpeg'));
        self::assertSame('photo.jpeg', expMcpFileSource::safeFilename('photo.jpeg', 'image/jpeg'));
        self::assertSame('x.jpg', expMcpFileSource::safeFilename('x.JPG', 'image/jpeg'));
        self::assertSame('evil.php.png', expMcpFileSource::safeFilename('evil.php', 'image/png'));
        self::assertSame('htaccess.txt', expMcpFileSource::safeFilename('.htaccess', 'text/plain'));
        self::assertSame('file.pdf', expMcpFileSource::safeFilename('', 'application/pdf'));
        self::assertSame('a_b.pdf', expMcpFileSource::safeFilename("a\nb.pdf", 'application/pdf'));
        self::assertSame('c.pdf', expMcpFileSource::safeFilename('a\\b\\c.pdf', 'application/pdf'));
    }

    public function testKind(): void
    {
        self::assertSame('url', expMcpFileSource::kind('https://a.example/x'));
        self::assertSame('url', expMcpFileSource::kind('HTTP://a.example/x'));
        self::assertSame('path', expMcpFileSource::kind('/var/files/x.png'));
        self::assertNull(expMcpFileSource::kind('//host/x.png'));
        self::assertNull(expMcpFileSource::kind('x.png'));
        self::assertNull(expMcpFileSource::kind('file:///etc/passwd'));
        self::assertNull(expMcpFileSource::kind('data:image/png;base64,AAAA'));
    }

    public function testIniBlock(): void
    {
        $ini = new eZINI('expmcp.ini', ['FileImport' => [
            'AllowedDirectories' => ['allowed', ''], 'AllowedHosts' => ['img.example.org'], 'MaxBytes' => '1000',
            'AllowedImageMimeTypes' => ['image/png'],
        ]]);
        $source = expMcpFileSource::fromIni($ini, $this->dir . '/tmp', $this->dir, new ExpMcpScriptedFileTransport(),
                                            static fn() => ['93.184.216.34']);

        self::assertSame(1000, $source->maxBytes());
        self::assertSame(['image/png'], $source->mimeTypes('image'));
        self::assertSame(expMcpFileSource::DEFAULT_MIME_TYPES['file'], $source->mimeTypes('file'));
        self::assertSame('path', $source->check($this->dir . '/allowed/sub/pixel.png', 'image')['kind'], 'relative to the root');
        self::assertSame('url', $source->check('https://img.example.org/a.png', 'image')['kind']);
    }
}
