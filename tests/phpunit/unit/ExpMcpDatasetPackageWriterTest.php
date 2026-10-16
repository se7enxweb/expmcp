<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/support/DatasetStubsExport.php';

/**
 * The package writer: staging, the manifest the reader expects,
 * nodes in both forms, and the refusal to pack anything under files/ that
 * is not a referenced, generated placeholder.
 */
final class ExpMcpDatasetPackageWriterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = expMcpDatasetExportTempDir( 'writer' );
    }

    protected function tearDown(): void
    {
        expMcpDatasetExportRemoveDir( $this->dir );
    }

    private function writerWithObject( string $placeholderContent = 'placeholder bytes' ): array
    {
        $writer = new expMcpDatasetPackageWriter( $this->dir . '/staging' );
        $sha1 = sha1( $placeholderContent );
        $writer->writeRaw( 'files/' . $sha1 . '.txt', $placeholderContent );
        $writer->writeJson( 'objects/5.json', array(
            'id' => 5, 'remote_id' => 'obj-5',
            'attributes' => array( 'eng-GB' => array( 'file' => array( 'files' => array( $sha1 => array( 'package_path' => 'files/' . $sha1 . '.txt' ) ) ) ) ),
        ), false );
        $writer->writeNodes( array(
            array( 'node_id' => 2, 'parent_node_id' => 1, 'contentobject_id' => 5, 'remote_id' => 'n2', 'path_string' => '/1/2/' ),
            array( 'node_id' => 60, 'parent_node_id' => 2, 'contentobject_id' => 5, 'remote_id' => 'n60', 'path_string' => '/1/2/60/' ),
        ) );
        $writer->writeJson( 'languages.json', array( array( 'id' => 2, 'locale' => 'eng-GB' ) ) );

        return array( $writer, $sha1 );
    }

    public function testBuildProducesWhatTheReaderAccepts(): void
    {
        list( $writer ) = $this->writerWithObject();
        $package = $writer->build( $this->dir . '/out/p.zip', array( 'mode' => 'preserve', 'datatypes' => array( 'ezstring' => 'kernel' ) ) );

        $this->assertFileExists( $package['path'] );
        $this->assertSame( hash_file( 'sha256', $package['path'] ), $package['sha256'] );
        $this->assertSame( 6, $package['entries'] );
        $manifest = $package['manifest'];
        $this->assertSame( 1, $manifest['format'] );
        $this->assertArrayNotHasKey( 'manifest.json', $manifest['files'] );
        $this->assertArrayHasKey( 'nodes.jsonl', $manifest['files'] );

        $reader = expMcpDatasetPackageReader::open( $package['path'], $this->dir . '/extract' );
        $this->assertSame( array( 5 ), $reader->objectIds() );
        $inventory = $reader->inventory();
        $this->assertSame( array( 2, 60 ), array_keys( $inventory['nodes'] ) );
        $this->assertSame( 'kernel', $inventory['datatypes']['ezstring'] );
        $this->assertSame( array( 2 => 'eng-GB' ), $inventory['languages'] );
    }

    public function testNodesJsonIsTheSameListAsTheLines(): void
    {
        list( $writer ) = $this->writerWithObject();
        $lines = array_map( 'json_decode', file( $writer->path( 'nodes.jsonl' ), FILE_IGNORE_NEW_LINES ) );
        $array = json_decode( (string)file_get_contents( $writer->path( 'nodes.json' ) ) );

        $this->assertEquals( $lines, $array );
        $this->assertCount( 2, $array );
    }

    public function testUnreferencedPlaceholderIsRemovedBeforePacking(): void
    {
        list( $writer ) = $this->writerWithObject();
        $stray = 'another placeholder';
        $writer->writeRaw( 'files/' . sha1( $stray ) . '.txt', $stray );

        $this->assertSame( array( 'files' => 1, 'removed' => 1 ), $writer->verifyFiles() );
        $this->assertFalse( $writer->exists( 'files/' . sha1( $stray ) . '.txt' ) );
    }

    public function testAFileNotNamedByItsOwnHashIsRefused(): void
    {
        list( $writer, $sha1 ) = $this->writerWithObject();
        // An original copied in under a placeholder name: content and name differ.
        file_put_contents( $writer->path( 'files/' . $sha1 . '.txt' ), 'the original document' );

        $this->expectException( RuntimeException::class );
        $this->expectExceptionMessage( 'not a generated placeholder' );
        $writer->build( $this->dir . '/out/p.zip', array() );
    }

    public function testAnyOtherNameUnderFilesIsRefused(): void
    {
        list( $writer ) = $this->writerWithObject();
        $writer->writeRaw( 'files/report.pdf', 'x' );

        $this->expectException( RuntimeException::class );
        $writer->verifyFiles();
    }

    public function testAMissingReferencedPlaceholderIsRefused(): void
    {
        list( $writer, $sha1 ) = $this->writerWithObject();
        unlink( $writer->path( 'files/' . $sha1 . '.txt' ) );

        $this->expectException( RuntimeException::class );
        $this->expectExceptionMessage( 'referenced but missing' );
        $writer->verifyFiles();
    }

    public function testPathsCannotLeaveTheStagingDirectory(): void
    {
        $writer = new expMcpDatasetPackageWriter( $this->dir . '/staging' );
        foreach ( array( '../x.json', '/etc/x', 'a/../../x', 'a\\b', './x' ) as $bad )
        {
            try
            {
                $writer->path( $bad );
                $this->fail( "accepted {$bad}" );
            }
            catch ( InvalidArgumentException $e )
            {
                $this->assertStringContainsString( 'Unsafe', $e->getMessage() );
            }
        }
    }

    public function testExistingTargetIsNotOverwritten(): void
    {
        list( $writer ) = $this->writerWithObject();
        mkdir( $this->dir . '/out' );
        file_put_contents( $this->dir . '/out/p.zip', 'x' );

        $this->expectException( RuntimeException::class );
        $writer->build( $this->dir . '/out/p.zip', array() );
    }

    public function testSourceHostHashNeverRepeatsAndHidesTheHost(): void
    {
        $a = expMcpDatasetPackageWriter::sourceHostHash( 'cms.example.org', 'cms.example.org' );
        $b = expMcpDatasetPackageWriter::sourceHostHash( 'cms.example.org', 'cms.example.org' );

        $this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $a );
        $this->assertNotSame( $a, $b );
        $this->assertNotSame( hash( 'sha256', 'cms.example.org' ), $a );
    }
}
