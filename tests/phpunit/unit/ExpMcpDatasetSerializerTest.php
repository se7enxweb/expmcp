<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/support/DatasetStubsExport.php';

/**
 * The serializer's kernel-free part: every value through the
 * anonymizer, no original file ever in a document, emptied values written
 * as empty, relation lists from raw data, and the object document the
 * import's object factory reads.
 */
final class ExpMcpDatasetSerializerTest extends TestCase
{
    private const HEAD = '<ezobject:attribute xmlns:ezobject="http://ez.no/object/" xmlns:ezremote="http://ez.no/ezobject" ezremote:id="1" ezremote:identifier="%s" name="X" type="%s">';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = expMcpDatasetExportTempDir( 'serializer' );
    }

    protected function tearDown(): void
    {
        expMcpDatasetExportRemoveDir( $this->dir );
    }

    private function serializer( array $settings = array(), ?expMcpDatasetReport $report = null, array $options = array() ): expMcpDatasetSerializer
    {
        $report = $report ?? new expMcpDatasetReport();
        $context = new expMcpDatasetContext( '4711', $settings + array(
            'objects' => array( 5 => 'obj-5', 6 => 'obj-6' ), 'nodes' => array( 50 => 'node-50' ), 'staging_dir' => $this->dir,
        ) );
        $context->setReport( $report );

        return new expMcpDatasetSerializer( new expMcpDatasetAnonymizer( $context ), $report, $options + array(
            'classes' => array( 2 => array( 'identifier' => 'article', 'remote_id' => 'class-article' ) ),
            'sections' => array( 1 => 'standard' ), 'states' => array( 1 => 'ez_lock/not_locked' ),
            'placeholder_class' => array( 'id' => 1, 'identifier' => 'folder', 'remote_id' => 'class-folder', 'attribute' => 'name', 'datatype' => 'ezstring' ),
        ) );
    }

    private static function value( string $datatype, string $attribute, string $inner, ?string $string, array $files = array() ): expMcpDatasetValue
    {
        return new expMcpDatasetValue(
            $datatype,
            sprintf( self::HEAD, $attribute, $datatype ) . $inner . '</ezobject:attribute>',
            $string,
            array( 'class' => 'article', 'attribute' => $attribute, 'object_id' => 5, 'language' => 'eng-GB', 'node_ids' => array( 50 ) ),
            $files
        );
    }

    private static function binary(): expMcpDatasetValue
    {
        return self::value( 'ezbinaryfile', 'file',
            '<binary-file filesize="9" filename="abc.pdf" original-filename="Contract Mueller.pdf" mime-type="application/pdf" filekey="k1"/>',
            'var/storage/original/application/abc.pdf|Contract Mueller.pdf',
            array( 'k1' => array( 'source' => '/nonexistent/var/storage/original/application/abc.pdf', 'mime_type' => 'application/pdf', 'filename' => 'Contract Mueller.pdf' ) ) );
    }

    public function testTextIsReplacedAndNothingIsClearText(): void
    {
        $entry = $this->serializer()->processValue( self::value( 'ezstring', 'title', '<text>Quarterly report of Mueller</text>', 'Quarterly report of Mueller' ) );

        $this->assertSame( 'ezstring', $entry['datatype'] );
        $this->assertStringNotContainsString( 'Mueller', (string)$entry['serialized'] );
        $this->assertStringNotContainsString( 'Mueller', (string)$entry['string'] );
        $this->assertNull( $entry['clear_text'] );
        $this->assertFalse( $entry['dropped'] );
        $this->assertFalse( $entry['needs_post'] );
    }

    public function testKeptValueIsMarkedClearText(): void
    {
        $entry = $this->serializer( array( 'keep' => array( 'article/title' => 'always' ) ) )
            ->processValue( self::value( 'ezstring', 'title', '<text>Welcome</text>', 'Welcome' ) );

        $this->assertSame( 'Welcome', $entry['string'] );
        $this->assertSame( 'Keep[article/title]=always', $entry['clear_text'] );
    }

    public function testFileBecomesAPlaceholderWithoutSourcePath(): void
    {
        $entry = $this->serializer()->processValue( self::binary() );

        $this->assertCount( 1, $entry['files'] );
        $file = array_values( $entry['files'] )[0];
        $this->assertMatchesRegularExpression( '#^files/[0-9a-f]{40}\.pdf$#', $file['package_path'] );
        $this->assertArrayNotHasKey( 'source', $file );
        $this->assertArrayNotHasKey( 'path', $file, 'no absolute staging path in the document' );
        $this->assertFileExists( $this->dir . '/' . $file['package_path'] );
        $this->assertStringNotContainsString( 'Mueller', json_encode( $entry ) );
        $this->assertStringNotContainsString( 'var/storage', json_encode( $entry ) );
    }

    public function testAFileKeptByKeepIsStillAPlaceholderAndReported(): void
    {
        $report = new expMcpDatasetReport();
        $entry = $this->serializer( array( 'keep' => array( 'article/file' => 'always' ) ), $report )->processValue( self::binary() );

        $file = array_values( $entry['files'] )[0];
        $this->assertArrayNotHasKey( 'source', $file );
        $this->assertMatchesRegularExpression( '#^files/[0-9a-f]{40}\.pdf$#', $file['package_path'] );
        $this->assertStringContainsString( 'kept as placeholder', (string)$entry['clear_text'] );
        $codes = array_column( $report->toArray()['warnings'], 'code' );
        $this->assertContains( 'kept-as-placeholder', $codes );
        $this->assertStringNotContainsString( 'var/storage', json_encode( $entry ) );
    }

    public function testFileWithoutStagingDirectoryIsEmptiedNotCopied(): void
    {
        $report = new expMcpDatasetReport();
        $context = new expMcpDatasetContext( '1', array( 'keep' => array( 'article/file' => 'always' ) ) );
        $serializer = new expMcpDatasetSerializer( new expMcpDatasetAnonymizer( $context ), $report );
        $entry = $serializer->processValue( self::binary() );

        $this->assertSame( array(), $entry['files'] );
        $this->assertNull( $entry['serialized'] );
        $this->assertContains( 'original-file-refused', array_column( $report->toArray()['warnings'], 'code' ) );
    }

    public function testHasOriginals(): void
    {
        $this->assertTrue( expMcpDatasetSerializer::hasOriginals( self::binary() ) );
        $clean = self::binary()->withFiles( array( 'x' => array( 'package_path' => 'files/' . str_repeat( 'a', 40 ) . '.pdf' ) ) );
        $this->assertFalse( expMcpDatasetSerializer::hasOriginals( $clean ) );
        $outside = self::binary()->withFiles( array( 'x' => array( 'package_path' => '../var/storage/a.pdf' ) ) );
        $this->assertTrue( expMcpDatasetSerializer::hasOriginals( $outside ) );
    }

    public function testUnknownDatatypeIsWrittenEmptyAndReported(): void
    {
        $report = new expMcpDatasetReport();
        $entry = $this->serializer( array(), $report )->processValue( self::value( 'mysterytype', 'secret', '<data>Mueller GmbH</data>', 'Mueller GmbH' ) );

        $this->assertNull( $entry['serialized'] );
        $this->assertNull( $entry['string'] );
        $this->assertSame( 'unknown-datatype', $entry['emptied'] );
        $this->assertSame( 1, $report->counts()['values_emptied'] );
    }

    public function testUserValuesAreDropped(): void
    {
        $entry = $this->serializer()->processValue( self::value( 'ezuser', 'account', '<x/>', 'login|mail@example.org' ) );

        $this->assertTrue( $entry['dropped'] );
        $this->assertNull( $entry['serialized'] );
        $this->assertNull( $entry['string'] );
    }

    public function testRelationListFromRawDataCutsOrphansWithoutTheKernel(): void
    {
        $raw = '<?xml version="1.0" encoding="utf-8"?><related-objects><relation-list>'
            . '<relation-item priority="1" contentobject-id="6" contentobject-version="1" node-id="60" parent-node-id="2" contentclass-id="2" contentclass-identifier="article" contentobject-remote-id="obj-6"/>'
            . '<relation-item priority="2" contentobject-id="777" contentobject-version="1"/>'
            . '</relation-list></related-objects>';
        $report = new expMcpDatasetReport();
        $value = new expMcpDatasetValue( 'ezobjectrelationlist', expMcpDatasetSerializer::wrapRaw( 'related', 'ezobjectrelationlist', $raw ), '6-777',
            array( 'class' => 'article', 'attribute' => 'related', 'object_id' => 5, 'language' => 'eng-GB' ) );
        $entry = $this->serializer( array(), $report )->processValue( $value );

        // obj-6 is no kernel-generated remote id: the run's pseudonym leaves instead.
        $this->assertStringContainsString( 'contentobject-remote-id="' . expMcpDatasetContext::pseudonymRemoteId( '4711', 'object', 'obj-6' ) . '"', (string)$entry['serialized'] );
        $this->assertStringNotContainsString( 'obj-6', (string)$entry['serialized'] );
        $this->assertStringNotContainsString( '777', (string)$entry['serialized'] );
        $this->assertStringNotContainsString( 'node-id', (string)$entry['serialized'] );
        $this->assertSame( '6', $entry['string'] );
        $this->assertTrue( $entry['needs_post'] );
        $this->assertSame( 777, $report->toArray()['cut_relations'][0]['to'] );
    }

    public function testWrapRawStripsTheXmlDeclaration(): void
    {
        $xml = expMcpDatasetSerializer::wrapRaw( 'a"b', 'ezobjectrelationlist', "<?xml version=\"1.0\"?>\n<related-objects/>" );

        $this->assertStringNotContainsString( '<?xml', $xml );
        $this->assertStringContainsString( 'ezremote:identifier="a&quot;b"', $xml );
        $this->assertNotFalse( @simplexml_load_string( $xml ) );
    }

    public function testDocumentCarriesTheObjectFactorySpec(): void
    {
        $serializer = $this->serializer( array(), null, array( 'shift_days' => 1, 'owner_placeholder' => 'editor' ) );
        $doc = $serializer->buildDocument(
            array( 'id' => 5, 'remote_id' => 'obj-5', 'class_id' => 2, 'section_id' => 1, 'published' => 1000, 'modified' => 2000,
                   'language_mask' => 3, 'initial_language' => 'eng-GB', 'languages' => array( 'eng-GB' ), 'states' => array( 1 ), 'origin' => 'seed' ),
            array(
                array( 'node_id' => 51, 'parent_node_id' => 2, 'remote_id' => 'node-51', 'path_string' => '/1/2/51/', 'depth' => 2, 'priority' => 0, 'sort_field' => 1, 'sort_order' => 1, 'is_hidden' => 0, 'is_invisible' => 0, 'is_main' => false ),
                array( 'node_id' => 50, 'parent_node_id' => 2, 'remote_id' => 'node-50', 'path_string' => '/1/2/50/', 'depth' => 2, 'priority' => 3, 'sort_field' => 2, 'sort_order' => 0, 'is_hidden' => 1, 'is_invisible' => 1, 'is_main' => true ),
            ),
            array( 'eng-GB' => array( 'title' => array( 'string' => 'x' ), 'body' => array( 'string' => 'y' ) ) ),
            array( 2 => 'node-2' )
        );

        foreach ( array( 'id', 'object_id', 'remote_id', 'class_identifier', 'section_id', 'initial_language', 'always_available', 'published', 'modified', 'states', 'attributes', 'nodes' ) as $key )
        {
            $this->assertArrayHasKey( $key, $doc );
        }
        $this->assertSame( 'article', $doc['class_identifier'] );
        $this->assertSame( 'standard', $doc['section_identifier'] );
        $this->assertTrue( $doc['always_available'] );
        $this->assertSame( 1000 + 86400, $doc['published'] );
        $this->assertSame( array( 'ez_lock/not_locked' ), $doc['state_identifiers'] );
        $this->assertSame( array( 'placeholder' => 'editor' ), $doc['owner'] );
        $this->assertSame( 50, $doc['nodes'][0]['node_id'], 'main node first' );
        $this->assertTrue( $doc['nodes'][0]['is_hidden'] );
        $this->assertSame( 'node-2', $doc['nodes'][0]['parent_remote_id'] );
        $this->assertSame( array( 'body', 'title' ), array_keys( $doc['attributes']['eng-GB'] ) );
    }

    public function testPlaceholderDocument(): void
    {
        $doc = $this->serializer()->placeholderDocument( 70, array( 'remote_id' => 'expmcp-ds-ph-x', 'section_id' => 1 ),
            array( array( 'node_id' => 70, 'parent_node_id' => 2, 'remote_id' => 'expmcp-ds-ph-n', 'path_string' => '/1/2/70/', 'depth' => 2, 'priority' => 0, 'sort_field' => 1, 'sort_order' => 1, 'is_hidden' => 0, 'is_invisible' => 0, 'is_main' => true, 'placeholder' => true ) ),
            array(), 'eng-GB', 3 );

        $this->assertTrue( $doc['placeholder'] );
        $this->assertSame( 'folder', $doc['class_identifier'] );
        $this->assertSame( 'Placeholder 3', $doc['attributes']['eng-GB']['name']['string'] );
        $this->assertStringContainsString( '<text>Placeholder 3</text>', $doc['attributes']['eng-GB']['name']['serialized'] );
        $this->assertTrue( $doc['nodes'][0]['placeholder'] );
    }
}
