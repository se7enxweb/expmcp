<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/support/DatasetStubsAnonymizer.php';

/**
 * Placeholder files: same type as the original, images in the
 * original size, content-addressed in the staging directory, the same bytes
 * for the same request.
 */
final class ExpMcpDatasetFileFactoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/expmcp-ff-' . bin2hex( random_bytes( 4 ) );
        mkdir( $this->dir );
    }

    protected function tearDown(): void
    {
        foreach ( glob( $this->dir . '/files/*' ) ?: array() as $file )
        {
            unlink( $file );
        }
        @rmdir( $this->dir . '/files' );
        @rmdir( $this->dir );
    }

    public static function rasterFormats(): iterable
    {
        yield 'jpg' => array( 'jpg', 'image/jpeg', IMAGETYPE_JPEG );
        yield 'png' => array( 'png', 'image/png', IMAGETYPE_PNG );
        yield 'gif' => array( 'gif', 'image/gif', IMAGETYPE_GIF );
        yield 'webp' => array( 'webp', 'image/webp', IMAGETYPE_WEBP );
    }

    #[DataProvider('rasterFormats')]
    public function testImagesHaveTheOriginalSizeAndFormat( string $extension, string $mime, int $type ): void
    {
        $file = ( new expMcpDatasetFileFactory( $this->dir ) )->placeholder( $extension, $mime, array( 'width' => 321, 'height' => 123 ) );
        $info = getimagesize( $file['path'] );

        self::assertSame( 321, $info[0] );
        self::assertSame( 123, $info[1] );
        self::assertSame( $type, $info[2] );
        self::assertSame( $mime, $file['mime_type'] );
        self::assertSame( 'files/' . $file['sha1'] . '.' . $extension, $file['package_path'] );
        self::assertSame( sha1_file( $file['path'] ), $file['sha1'] );
        self::assertSame( array(), $file['notes'] );
    }

    public function testImagesAreDeterministic(): void
    {
        $factory = new expMcpDatasetFileFactory( $this->dir );
        $notes = array();
        $a = $factory->bytesFor( 'png', 'image/png', array( 'width' => 200, 'height' => 100 ), $notes );
        $b = $factory->bytesFor( 'png', 'image/png', array( 'width' => 200, 'height' => 100 ), $notes );

        self::assertSame( $a, $b );
    }

    public function testHugeImagesAreScaledDownWithANote(): void
    {
        $factory = new expMcpDatasetFileFactory( $this->dir, 10000 );
        $file = $factory->placeholder( 'png', 'image/png', array( 'width' => 4000, 'height' => 1000 ) );
        $info = getimagesize( $file['path'] );

        self::assertSame( 200, $info[0] );
        self::assertSame( 50, $info[1] );
        self::assertStringContainsString( 'scaled down', $file['notes'][0] );
    }

    public function testMissingDimensionsUseTheDefaultWithANote(): void
    {
        $file = ( new expMcpDatasetFileFactory( $this->dir ) )->placeholder( 'jpg', 'image/jpeg' );
        $info = getimagesize( $file['path'] );

        self::assertSame( array( 640, 480 ), array( $info[0], $info[1] ) );
        self::assertNotEmpty( $file['notes'] );
    }

    public function testPdfGetsThePageCount(): void
    {
        $file = ( new expMcpDatasetFileFactory( $this->dir ) )->placeholder( 'pdf', 'application/pdf', array( 'pages' => 6 ) );

        self::assertSame( 6, expMcpDatasetPdf::countPages( (string)file_get_contents( $file['path'] ) ) );
    }

    public static function officeFormats(): iterable
    {
        yield 'docx' => array( 'docx', 'word/document.xml' );
        yield 'xlsx' => array( 'xlsx', 'xl/worksheets/sheet1.xml' );
        yield 'odt' => array( 'odt', 'content.xml' );
        yield 'ods' => array( 'ods', 'content.xml' );
        yield 'zip' => array( 'zip', 'placeholder.txt' );
    }

    #[DataProvider('officeFormats')]
    public function testOfficeAndZipContainersAreValidArchives( string $extension, string $part ): void
    {
        $file = ( new expMcpDatasetFileFactory( $this->dir ) )->placeholder( $extension, '' );
        $zip = new ZipArchive();

        self::assertTrue( $zip->open( $file['path'], ZipArchive::CHECKCONS ) );
        $content = $zip->getFromName( $part );
        self::assertIsString( $content );
        if ( substr( $part, -4 ) === '.xml' )
        {
            $doc = new DOMDocument();
            self::assertTrue( $doc->loadXML( $content ) );
        }
        $zip->close();
    }

    public function testStoredZipIsDeterministic(): void
    {
        self::assertSame(
            expMcpDatasetFileFactory::storedZip( array( 'a.txt' => 'x' ) ),
            expMcpDatasetFileFactory::storedZip( array( 'a.txt' => 'x' ) )
        );
    }

    public function testAudioFiles(): void
    {
        $factory = new expMcpDatasetFileFactory( $this->dir );
        $notes = array();
        $wav = $factory->bytesFor( 'wav', 'audio/wav', array(), $notes );
        $mp3 = $factory->bytesFor( 'mp3', 'audio/mpeg', array(), $notes );

        self::assertSame( 'RIFF', substr( $wav, 0, 4 ) );
        self::assertSame( 'WAVE', substr( $wav, 8, 4 ) );
        self::assertSame( strlen( $wav ) - 8, unpack( 'V', substr( $wav, 4, 4 ) )[1] );
        self::assertSame( "\xFF\xFB", substr( $mp3, 0, 2 ) );
        self::assertSame( array(), $notes );
    }

    public function testTextFormats(): void
    {
        $factory = new expMcpDatasetFileFactory( $this->dir );
        $notes = array();

        self::assertSame( array( 'placeholder' => true ), json_decode( $factory->bytesFor( 'json', '', array(), $notes ), true ) );
        $doc = new DOMDocument();
        self::assertTrue( $doc->loadXML( $factory->bytesFor( 'svg', 'image/svg+xml', array( 'width' => 10, 'height' => 20 ), $notes ) ) );
        self::assertSame( '10', $doc->documentElement->getAttribute( 'width' ) );
        self::assertStringStartsWith( '{\\rtf1', $factory->bytesFor( 'rtf', '', array(), $notes ) );
    }

    public function testUnknownTypeIsAnEmptyFileWithANote(): void
    {
        $file = ( new expMcpDatasetFileFactory( $this->dir ) )->placeholder( 'xyz', 'application/x-something' );

        self::assertSame( 0, $file['size'] );
        self::assertSame( 'application/x-something', $file['mime_type'] );
        self::assertStringContainsString( 'xyz', $file['notes'][0] );
    }

    public function testExtensionFromMimeAndNormalisation(): void
    {
        self::assertSame( 'pdf', expMcpDatasetFileFactory::normaliseExtension( '', 'application/pdf' ) );
        self::assertSame( 'jpg', expMcpDatasetFileFactory::normaliseExtension( '.JPG', '' ) );
        self::assertSame( 'tarbad', expMcpDatasetFileFactory::normaliseExtension( 'tar/../bad', '' ) );
    }

    public function testEqualRequestsShareOneFile(): void
    {
        $factory = new expMcpDatasetFileFactory( $this->dir );
        $a = $factory->placeholder( 'txt', 'text/plain' );
        $b = $factory->placeholder( 'txt', 'text/plain' );

        self::assertSame( $a['path'], $b['path'] );
        self::assertCount( 1, glob( $this->dir . '/files/*' ) );
    }
}
