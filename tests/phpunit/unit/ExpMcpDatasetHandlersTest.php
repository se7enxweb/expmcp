<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/support/DatasetStubsAnonymizer.php';

/**
 * The per-datatype handlers other than ezxmltext, on the serialized
 * forms the kernel's serializeContentObjectAttribute() produces.
 */
final class ExpMcpDatasetHandlersTest extends TestCase
{
    private const HEAD = '<ezobject:attribute xmlns:ezobject="http://ez.no/object/" xmlns:ezremote="http://ez.no/ezobject" ezremote:id="7" ezremote:identifier="field" name="Field" type="%s">';
    private const TAIL = '</ezobject:attribute>';

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ( $this->dir !== null )
        {
            foreach ( glob( $this->dir . '/files/*' ) ?: array() as $file )
            {
                unlink( $file );
            }
            @rmdir( $this->dir . '/files' );
            @rmdir( $this->dir );
        }
    }

    private static function wrap( string $datatype, string $inner, string $rootAttributes = '' ): string
    {
        $head = sprintf( self::HEAD, $datatype );
        if ( $rootAttributes !== '' )
        {
            $head = substr( $head, 0, -1 ) . ' ' . $rootAttributes . '>';
        }

        return $head . $inner . self::TAIL;
    }

    private function context( array $settings = array(), string $seed = 'seed' ): expMcpDatasetContext
    {
        return new expMcpDatasetContext( $seed, $settings + array( 'objects' => array( 10 => 'r10', 11 => 'r11' ) ) );
    }

    private function stagingContext( array $settings = array() ): expMcpDatasetContext
    {
        $this->dir = sys_get_temp_dir() . '/expmcp-hd-' . bin2hex( random_bytes( 4 ) );
        mkdir( $this->dir );

        return $this->context( $settings + array( 'staging_dir' => $this->dir ) );
    }

    private static function value( string $datatype, ?string $serialized, ?string $string = null, int $objectId = 5, array $files = array(), array $meta = array() ): expMcpDatasetValue
    {
        return new expMcpDatasetValue( $datatype, $serialized, $string, array(
            'class' => 'article', 'attribute' => 'field', 'object_id' => $objectId, 'language' => 'ger-DE',
        ), $files, $meta );
    }

    private static function inner( ?string $xml, string $element ): string
    {
        $doc = new DOMDocument();
        $doc->loadXML( (string)$xml );

        return $doc->getElementsByTagName( $element )->item( 0 )->textContent;
    }

    public function testTextKeepsShapeAndReplacesAddresses(): void
    {
        $original = "Dr. Anna Schmidt-Berger\nmail: anna@firma.de, web https://firma.de/x, IBAN DE89 3704 0044 0532 0130 00, Tel. 0441 123456";
        $value = self::value( 'eztext', self::wrap( 'eztext', '<text>' . htmlspecialchars( $original ) . '</text>' ), $original );
        $result = ( new expMcpDatasetTextHandler() )->anonymize( $value, $this->context() );
        $text = self::inner( $result->serialized(), 'text' );

        self::assertSame( $text, $result->string() );
        self::assertStringNotContainsString( 'Anna', $text );
        self::assertStringNotContainsString( 'firma', $text );
        self::assertStringContainsString( "\n", $text );
        self::assertMatchesRegularExpression( '/^[A-Z][a-z]\. [A-Z][a-z]{3} [A-Z][a-z]{6}-[A-Z][a-z]{5}\n/', $text );
        self::assertMatchesRegularExpression( '/user\d+@example\.invalid/', $text );
        self::assertMatchesRegularExpression( '#https://example\.invalid/link-\d+#', $text );
        self::assertStringContainsString( 'XX00 0000 0000 0000 0000 00', $text );
        self::assertStringContainsString( '0000 000000', $text );

        $scanner = new expMcpDatasetLeakScanner();
        self::assertSame( array(), $scanner->scanText( $text, 'x' ) );
    }

    public function testEmail(): void
    {
        $context = $this->context();
        $handler = new expMcpDatasetEmailHandler();
        $a = $handler->anonymize( self::value( 'ezemail', self::wrap( 'ezemail', '<email>Max@Firma.de</email>' ), 'Max@Firma.de' ), $context );
        $b = $handler->anonymize( self::value( 'ezemail', self::wrap( 'ezemail', '<email>max@firma.de</email>' ), 'max@firma.de', 6 ), $context );
        $c = $handler->anonymize( self::value( 'ezemail', self::wrap( 'ezemail', '<email>other@firma.de</email>' ), '' ), $context );

        self::assertSame( 'user1@example.invalid', self::inner( $a->serialized(), 'email' ) );
        self::assertSame( 'user1@example.invalid', $b->string() );
        self::assertSame( 'user2@example.invalid', self::inner( $c->serialized(), 'email' ) );
        self::assertSame( '', $c->string() );
    }

    public function testUrl(): void
    {
        $handler = new expMcpDatasetUrlHandler();
        $context = $this->context( array( 'keep_link_domains' => array( 'kept.org' ) ) );
        $serialized = self::wrap( 'ezurl', '<url original-url-md5="' . md5( 'https://www.firma.de/a' ) . '" is-valid="1" last-checked="0" created="1" modified="2">' . urlencode( 'https://www.firma.de/a' ) . '</url><text>Firma Homepage</text>' );
        $result = $handler->anonymize( self::value( 'ezurl', $serialized, 'https://www.firma.de/a|Firma Homepage' ), $context );
        $url = urldecode( self::inner( $result->serialized(), 'url' ) );

        self::assertMatchesRegularExpression( '#^https://example\.invalid/link-\d+$#', $url );
        self::assertStringContainsString( 'original-url-md5="' . md5( $url ) . '"', (string)$result->serialized() );
        self::assertStringNotContainsString( 'Firma', (string)$result->serialized() );
        self::assertStringStartsWith( $url . '|', (string)$result->string() );

        $kept = $handler->anonymize( self::value( 'ezurl', null, 'https://sub.kept.org/x' ), $context );
        self::assertSame( 'https://sub.kept.org/x', $kept->string() );
    }

    public function testAuthor(): void
    {
        $xml = '<ezauthor><authors><author id="0" name="Erika Mustermann" email="erika@firma.de"/><author id="1" name="Hans | Wurst" email="hans@firma.de"/></authors></ezauthor>';
        $string = 'Erika Mustermann|erika@firma.de|0&Hans \\\\| Wurst|hans@firma.de|1';
        $result = ( new expMcpDatasetAuthorHandler() )->anonymize( self::value( 'ezauthor', self::wrap( 'ezauthor', $xml ), $string ), $this->context() );
        $out = (string)$result->serialized() . (string)$result->string();

        foreach ( array( 'Erika', 'Mustermann', 'Hans', 'Wurst', 'firma' ) as $original )
        {
            self::assertStringNotContainsString( $original, $out );
        }
        self::assertSame( 2, substr_count( (string)$result->serialized(), '@example.invalid' ) );
        self::assertStringContainsString( 'id="1"', (string)$result->serialized() );
        self::assertSame( 2, count( explode( '&', (string)$result->string() ) ) );
        self::assertMatchesRegularExpression( '/^[A-Z][a-z]+ [A-Z][a-z]+\|user1@example\.invalid\|0&/', (string)$result->string() );
    }

    public function testMatrixEmptiesCredentialColumns(): void
    {
        $xml = '<ezmatrix><name>Accounts</name><columns number="3"><column num="0" id="service">Service</column><column num="1" id="username">User</column><column num="2" id="secret">Password</column></columns><rows number="2"/>'
            . '<c>Mail server</c><c>admin</c><c>S3cr3t!</c><c>Backup</c><c>root</c><c>hunter2</c></ezmatrix>';
        $string = 'Mail server|admin|S3cr3t!&Backup|root|hunter2';
        $result = ( new expMcpDatasetMatrixHandler() )->anonymize( self::value( 'ezmatrix', self::wrap( 'ezmatrix', $xml ), $string ), $this->context() );
        $doc = new DOMDocument();
        $doc->loadXML( (string)$result->serialized() );
        $cells = array();
        foreach ( $doc->getElementsByTagName( 'c' ) as $c )
        {
            $cells[] = $c->textContent;
        }

        self::assertCount( 6, $cells );
        self::assertSame( array( '', '', '', '' ), array( $cells[1], $cells[2], $cells[4], $cells[5] ) );
        self::assertSame( strlen( 'Mail server' ), strlen( $cells[0] ) );
        self::assertNotSame( 'Mail server', $cells[0] );
        self::assertSame( 'Password', $doc->getElementsByTagName( 'column' )->item( 2 )->textContent );
        self::assertMatchesRegularExpression( '/^[A-Z][a-z]{3} [a-z]{6}\|\|&[A-Z][a-z]{5}\|\|$/', (string)$result->string() );
        self::assertSame( 'credential-column-emptied', $result->notes()[0]['code'] );
    }

    public function testKeywordsAreConsistentAcrossObjects(): void
    {
        $handler = new expMcpDatasetKeywordHandler();
        $context = $this->context();
        $a = $handler->anonymize( self::value( 'ezkeyword', self::wrap( 'ezkeyword', '<keyword-string>Hamburg, Hafen</keyword-string>' ), 'Hamburg, Hafen' ), $context );
        $b = $handler->anonymize( self::value( 'ezkeyword', null, 'Hafen', 6 ), $context );

        $words = explode( ', ', self::inner( $a->serialized(), 'keyword-string' ) );
        self::assertCount( 2, $words );
        self::assertSame( $words[1], $b->string() );
        self::assertSame( self::inner( $a->serialized(), 'keyword-string' ), $a->string() );
        self::assertStringNotContainsString( 'Hafen', (string)$a->serialized() );
    }

    public function testEzTagsKeepIdsReplaceKeywords(): void
    {
        $xml = '<id-string>3|#4</id-string><keyword-string>Alpha|#Beta</keyword-string><parent-string>0|#3</parent-string><locale-string>ger-DE|#ger-DE</locale-string>';
        $result = ( new expMcpDatasetKeywordHandler() )->anonymize( self::value( 'eztags', self::wrap( 'eztags', $xml ), '3|#4|#Alpha|#Beta|#0|#3|#ger-DE|#ger-DE' ), $this->context() );
        $parts = explode( '|#', (string)$result->string() );

        self::assertSame( array( '3', '4' ), array_slice( $parts, 0, 2 ) );
        self::assertSame( array( '0', '3', 'ger-DE', 'ger-DE' ), array_slice( $parts, 4 ) );
        self::assertNotContains( 'Alpha', $parts );
        self::assertSame( '3|#4', self::inner( $result->serialized(), 'id-string' ) );
        self::assertSame( implode( '|#', array_slice( $parts, 2, 2 ) ), self::inner( $result->serialized(), 'keyword-string' ) );
    }

    public function testObjectRelation(): void
    {
        $handler = new expMcpDatasetRelationHandler();
        $context = $this->context();
        $inside = $handler->anonymize( self::value( 'ezobjectrelation', self::wrap( 'ezobjectrelation', '<related-object-remote-id>r10</related-object-remote-id>' ), '10' ), $context );
        $outside = $handler->anonymize( self::value( 'ezobjectrelation', self::wrap( 'ezobjectrelation', '<related-object-remote-id>r99</related-object-remote-id>' ), '99' ), $context );

        // A remote id the kernel did not generate leaves as the run's pseudonym.
        self::assertStringContainsString( '<related-object-remote-id>' . $context->publicRemoteId( 'object', 'r10' ) . '<', (string)$inside->serialized() );
        self::assertStringNotContainsString( '>r10<', (string)$inside->serialized() );
        self::assertSame( '10', $inside->string() );
        self::assertStringNotContainsString( 'r99', (string)$outside->serialized() );
        self::assertSame( '', $outside->string() );
        self::assertCount( 1, $context->cutRelations() );
        self::assertSame( 99, $context->cutRelations()[0]['to'], 'the target id comes from the string form' );
    }

    public function testObjectRelationListFromKernelAndRawForm(): void
    {
        $handler = new expMcpDatasetRelationHandler();
        $context = $this->context();
        $kernel = '<related-objects><relation-list><relation-item priority="1" contentobject-remote-id="r10"/><relation-item priority="2" contentobject-remote-id="r99"/></relation-list></related-objects>';
        $raw = '<related-objects><relation-list><relation-item priority="1" in-trash="false" contentobject-id="11" contentobject-version="3" node-id="40" parent-node-id="2" contentclass-id="16" contentclass-identifier="article" contentobject-remote-id=""/><relation-item priority="2" contentobject-id="404"/></relation-list></related-objects>';

        $a = $handler->anonymize( self::value( 'ezobjectrelationlist', self::wrap( 'ezobjectrelationlist', $kernel ), '10-99' ), $context );
        $b = $handler->anonymize( self::value( 'ezobjectrelationlist', self::wrap( 'ezobjectrelationlist', $raw ), '11-404' ), $context );

        self::assertStringContainsString( '<relation-item priority="1" contentobject-remote-id="' . $context->publicRemoteId( 'object', 'r10' ) . '"/>', (string)$a->serialized() );
        self::assertStringNotContainsString( 'r99', (string)$a->serialized() );
        self::assertSame( '10', $a->string() );
        self::assertStringContainsString( '<relation-item priority="1" contentobject-remote-id="' . $context->publicRemoteId( 'object', 'r11' ) . '"/>', (string)$b->serialized() );
        self::assertStringNotContainsString( '404', (string)$b->serialized() );
        self::assertSame( '11', $b->string() );
        self::assertCount( 2, $context->cutRelations() );
        self::assertSame( 404, $context->cutRelations()[1]['to'] );
    }

    public function testKeepHandlerKeepsAndScrambles(): void
    {
        $handler = new expMcpDatasetKeepHandler();
        $int = self::value( 'ezinteger', self::wrap( 'ezinteger', '<value>4711</value>' ), '4711' );

        // Numbers are replaced by default, kept only through KeepTypes[].
        $scrambled = $handler->anonymize( $int, $this->context() );
        self::assertFalse( $scrambled->isClearText() );
        self::assertMatchesRegularExpression( '/^[1-9]\d{3}$/', (string)$scrambled->string() );
        self::assertSame( $scrambled->string(), self::inner( $scrambled->serialized(), 'value' ) );

        $kept = $handler->anonymize( $int, $this->context( array( 'keep_types' => array( 'ezinteger' ) ) ) );
        self::assertSame( $int->serialized(), $kept->serialized() );
        self::assertTrue( $kept->isClearText() );

        // Booleans, selections and countries are kept by default.
        $bool = $handler->anonymize( self::value( 'ezboolean', self::wrap( 'ezboolean', '<value>1</value>' ), '1' ), $this->context() );
        self::assertTrue( $bool->isClearText() );

        // Dates move by the run's offset, all by the same.
        $date = self::value( 'ezdatetime', self::wrap( 'ezdatetime', '<date_time>Mon, 05 Jan 2026 10:00:00 GMT</date_time>' ), '1767607200' );
        $shifted = $handler->anonymize( $date, $this->context( array( 'shift_days' => -40 ) ) );
        $stamp = strtotime( self::inner( $shifted->serialized(), 'date_time' ) );
        self::assertSame( 1767607200 - 40 * 86400, $stamp );
        self::assertSame( (string)$stamp, $shifted->string() );
        $unshifted = $handler->anonymize( $date, $this->context( array( 'shift_days' => 0 ) ) );
        self::assertTrue( $unshifted->isClearText() );
        $keptDate = $handler->anonymize( $date, $this->context( array( 'shift_days' => 12, 'keep_types' => array( 'ezdatetime' ) ) ) );
        self::assertSame( $date->serialized(), $keptDate->serialized() );

        $country = $handler->anonymize( self::value( 'ezcountry', self::wrap( 'ezcountry', '<country>DE</country>' ), 'DE' ), $this->context( array( 'keep_types' => array( 'ezboolean' ) ) ) );
        self::assertSame( '', $country->string() );

        $other = $handler->anonymize( self::value( 'ezstring', self::wrap( 'ezstring', '<text>Clear</text>' ), 'Clear' ), $this->context() );
        self::assertTrue( $other->isClearText() );
    }

    public function testShapedTypesKeepTheirForm(): void
    {
        $handler = new expMcpDatasetKeepHandler();
        $context = $this->context();

        $price = $handler->anonymize( self::value( 'ezprice', self::wrap( 'ezprice', '<price>1234.50</price>' ), '1234.50|2|1' ), $context );
        self::assertMatchesRegularExpression( '/^[1-9]\d{3}\.\d{2}$/', self::inner( $price->serialized(), 'price' ) );
        self::assertNotSame( '1234.50', self::inner( $price->serialized(), 'price' ) );
        self::assertMatchesRegularExpression( '/^[1-9]\d{3}\.\d{2}\|2\|1$/', (string)$price->string(), 'VAT type and flag stay' );

        $isbn = $handler->anonymize( self::value( 'ezisbn', self::wrap( 'ezisbn', '<isbn>978-3-16-148410-0</isbn>' ), '978-3-16-148410-0' ), $context );
        $out = self::inner( $isbn->serialized(), 'isbn' );
        self::assertMatchesRegularExpression( '/^978-\d-\d{2}-\d{6}-\d$/', $out );
        self::assertSame( $out, expMcpDatasetKeepHandler::fixIsbn( $out ), 'the check digit is valid' );
        self::assertSame( '978-3-16-148410-0', expMcpDatasetKeepHandler::fixIsbn( '978-3-16-148410-9' ) );
        self::assertSame( '0-306-40615-2', expMcpDatasetKeepHandler::fixIsbn( '0-306-40615-7' ) );

        $identifier = $handler->anonymize( self::value( 'ezidentifier', self::wrap( 'ezidentifier', '<identifier>INV-0042</identifier><number>42</number>' ), 'INV-0042' ), $context );
        $id = self::inner( $identifier->serialized(), 'identifier' );
        self::assertMatchesRegularExpression( '/^[A-Z]{3}-\d{4}$/', $id );
        self::assertStringNotContainsString( 'INV', $id );
        self::assertSame( $id, $identifier->string() );
    }

    public function testDefaultsAndKeepTypesAgreeWithTheRuleFile(): void
    {
        $handler = new expMcpDatasetKeepHandler();
        self::assertEqualsCanonicalizing( expMcpDatasetRuleFile::KEEP_TYPES, $handler->datatypes() );
    }

    public function testDropHandler(): void
    {
        $result = ( new expMcpDatasetDropHandler() )->anonymize( self::value( 'ezuser', '<x/>', 'login|mail|hash' ), $this->context() );

        self::assertTrue( $result->isDropped() );
        self::assertNull( $result->serialized() );
        self::assertNull( $result->string() );
    }

    public function testBinaryFileGetsAPlaceholderPdf(): void
    {
        $context = $this->stagingContext( array( 'max_pdf_pages' => 4 ) );
        $serialized = self::wrap( 'ezbinaryfile', '<binary-file filesize="123456" filename="a1b2c3.pdf" original-filename="Gehaltsliste Mueller.pdf" mime-type="application/pdf" filekey="k1"/>' );
        $value = self::value( 'ezbinaryfile', $serialized, 'var/site/storage/original/application/a1b2c3.pdf|Gehaltsliste Mueller.pdf', 5,
            array( 'k1' => array( 'source' => '/nonexistent/a1b2c3.pdf', 'pages' => 9 ) ) );
        $result = ( new expMcpDatasetBinaryHandler() )->anonymize( $value, $context );

        $files = $result->files();
        self::assertCount( 1, $files );
        $key = array_key_first( $files );
        $file = $files[$key];
        self::assertArrayNotHasKey( 'source', $file );
        self::assertSame( 'file-1.pdf', $file['name'] );
        self::assertSame( 4, expMcpDatasetPdf::countPages( (string)file_get_contents( $file['path'] ) ) );
        $out = (string)$result->serialized();
        self::assertStringContainsString( 'original-filename="file-1.pdf"', $out );
        self::assertStringContainsString( 'filekey="' . $key . '"', $out );
        self::assertStringContainsString( 'filesize="' . $file['size'] . '"', $out );
        self::assertStringContainsString( 'mime-type="application/pdf"', $out );
        self::assertStringNotContainsString( 'Mueller', $out . $result->string() );
        self::assertSame( $file['package_path'] . '|file-1.pdf', $result->string() );
        self::assertSame( 'pdf-pages-capped', $result->notes()[0]['code'] );
    }

    public function testBinaryPageCountFromAReadableSource(): void
    {
        $context = $this->stagingContext();
        $source = $this->dir . '/source.pdf';
        file_put_contents( $source, expMcpDatasetPdf::build( 3 ) );
        $value = self::value( 'ezbinaryfile', self::wrap( 'ezbinaryfile', '<binary-file filesize="1" filename="x.pdf" original-filename="x.pdf" mime-type="application/pdf" filekey="k"/>' ), null, 5,
            array( 'k' => array( 'source' => $source ) ) );
        $result = ( new expMcpDatasetBinaryHandler() )->anonymize( $value, $context );
        unlink( $source );

        $file = current( $result->files() );
        self::assertSame( 3, expMcpDatasetPdf::countPages( (string)file_get_contents( $file['path'] ) ) );
    }

    public function testMediaKeepsSizeAndMapsThePluginsPage(): void
    {
        $context = $this->stagingContext();
        $serialized = self::wrap( 'ezmedia', '<media-file filesize="9" filename="v.mp4" original-filename="Urlaub.mp4" mime-type="video/mp4" filekey="m" width="640" height="360" has-controller="1" controls="" is-autoplay="0" plugins-page="https://www.firma.de/plugin" quality="high" is-loop="0"/>' );
        $result = ( new expMcpDatasetBinaryHandler() )->anonymize( self::value( 'ezmedia', $serialized ), $context );
        $out = (string)$result->serialized();

        self::assertStringContainsString( 'width="640"', $out );
        self::assertStringContainsString( 'original-filename="file-1.mp4"', $out );
        self::assertMatchesRegularExpression( '#plugins-page="https://example\.invalid/link-\d+"#', $out );
    }

    public function testImageInOriginalSizeWithReplacedAltText(): void
    {
        $context = $this->stagingContext();
        $serialized = self::wrap( 'ezimage', '', 'image-file-key="old" alternative-text="Portrait of Klaus Meier"' );
        $value = self::value( 'ezimage', $serialized, 'var/site/storage/images/klaus.jpg|Portrait of Klaus Meier', 5,
            array( 'old' => array( 'source' => 'var/site/storage/images/klaus.jpg', 'width' => 300, 'height' => 200, 'mime_type' => 'image/jpeg', 'filename' => 'klaus.jpg' ) ) );
        $result = ( new expMcpDatasetImageHandler() )->anonymize( $value, $context );

        $file = current( $result->files() );
        $info = getimagesize( $file['path'] );
        self::assertSame( array( 300, 200, IMAGETYPE_JPEG ), array( $info[0], $info[1], $info[2] ) );
        self::assertSame( 'file-1.jpg', $file['name'] );
        $out = (string)$result->serialized() . $result->string();
        self::assertStringNotContainsString( 'Klaus', $out );
        self::assertStringNotContainsString( 'klaus', $out );
        self::assertStringContainsString( 'image-file-key="' . $file['sha1'] . '"', (string)$result->serialized() );
    }

    public function testSvgImageBecomesAPngPlaceholderTheImportTakes(): void
    {
        $context = $this->stagingContext();
        $serialized = self::wrap( 'ezimage', '', 'image-file-key="old" alternative-text="Logo"' );
        $value = self::value( 'ezimage', $serialized, 'var/site/storage/images/logo.svg|Logo', 5,
            array( 'old' => array( 'source' => 'var/site/storage/images/logo.svg', 'width' => 120, 'height' => 80, 'mime_type' => 'image/svg+xml', 'filename' => 'logo.svg' ) ) );
        $result = ( new expMcpDatasetImageHandler() )->anonymize( $value, $context );

        $file = current( $result->files() );
        $info = getimagesize( $file['path'] );
        self::assertSame( array( 120, 80, IMAGETYPE_PNG ), array( $info[0], $info[1], $info[2] ), 'same size as the source, drawn as PNG' );
        self::assertSame( 'file-1.png', $file['name'] );
        self::assertSame( 'image/png', $file['mime_type'] );
        self::assertSame( 'png', $file['extension'] );
        self::assertStringEndsWith( '.png', $file['package_path'] );
        self::assertStringContainsString( 'image-file-key="' . $file['sha1'] . '"', (string)$result->serialized() );
        self::assertStringStartsWith( $file['package_path'] . '|', (string)$result->string() );
        self::assertTrue( expMcpDatasetImportGuard::fileNameAllowed( $file['name'] ) );
        self::assertTrue( expMcpDatasetImportGuard::packageFilePathAllowed( $file['package_path'] ) );
        $codes = array_column( $result->notes(), 'code' );
        self::assertContains( 'image-converted', $codes );
        $note = $result->notes()[array_search( 'image-converted', $codes, true )];
        self::assertSame( 'warning', $note['level'], 'reported, not only noted' );
        self::assertStringContainsString( 'svg', $note['message'] );
    }

    public function testConvertedImageWithoutKnownSizeGetsTheDefaultSize(): void
    {
        $context = $this->stagingContext();
        $serialized = self::wrap( 'ezimage', '', 'image-file-key="old" alternative-text=""' );
        $value = self::value( 'ezimage', $serialized, null, 5,
            array( 'old' => array( 'source' => 'x.svg', 'mime_type' => 'image/svg+xml', 'filename' => 'x.svg' ) ) );
        $file = current( ( new expMcpDatasetImageHandler() )->anonymize( $value, $context )->files() );
        $info = getimagesize( $file['path'] );
        self::assertSame( array( expMcpDatasetFileFactory::DEFAULT_WIDTH, expMcpDatasetFileFactory::DEFAULT_HEIGHT, IMAGETYPE_PNG ), array( $info[0], $info[1], $info[2] ) );
        self::assertSame( 'file-1.png', $file['name'] );
    }

    public function testImportableRasterFormatsAreNotConverted(): void
    {
        self::assertEqualsCanonicalizing( array( 'jpg', 'jpeg', 'png', 'gif', 'webp' ), expMcpDatasetImageHandler::importableExtensions() );
        foreach ( array( 'bmp', 'avif', 'svg', 'jpe', 'tiff' ) as $extension )
        {
            self::assertNotContains( $extension, expMcpDatasetImageHandler::importableExtensions() );
        }
    }

    public function testFilesAreEmptiedWithoutAStagingDirectory(): void
    {
        $serialized = self::wrap( 'ezimage', '', 'image-file-key="old" alternative-text="Alt"' );
        $result = ( new expMcpDatasetImageHandler() )->anonymize( self::value( 'ezimage', $serialized, 'x|Alt', 5, array( 'old' => array( 'source' => 'x' ) ) ), $this->context() );

        self::assertSame( array(), $result->files() );
        self::assertStringNotContainsString( 'image-file-key', (string)$result->serialized() );
        self::assertSame( 'no-staging-dir', $result->notes()[0]['code'] );
    }

    public function testEmptyHandlerKeepsElementNamesForTheDefaultUnserialize(): void
    {
        $serialized = self::wrap( 'ezcustom', '<data-int>5</data-int><data-float>1.5</data-float><data-text a="b">secret</data-text>' );
        $result = ( new expMcpDatasetEmptyHandler() )->anonymize( self::value( 'ezcustom', $serialized, 'secret' ), $this->context() );
        $out = (string)$result->serialized();

        self::assertStringContainsString( '<data-int/>', $out );
        self::assertStringContainsString( '<data-text/>', $out );
        self::assertStringContainsString( 'ezremote:identifier="field"', $out );
        self::assertStringNotContainsString( 'secret', $out );
        self::assertSame( '', $result->string() );
    }

    public function testPackageShim(): void
    {
        $export = new expMcpDatasetPackageShim();
        self::assertTrue( $export->appendSimpleFile( 'k', '/does/not/exist.pdf' ) );
        self::assertSame( array( 'k' => '/does/not/exist.pdf' ), $export->recordedFiles() );
        self::assertNull( $export->simpleFilePath( 'k' ) );
        $export->reset();
        self::assertSame( array(), $export->recordedFiles() );

        $import = new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_IMPORT, '/run/pkg/' );
        $import->setFileMap( array( 'a' => 'files/a.pdf', 'b' => '../etc/passwd', 'c' => 'files/../../x' ) );
        self::assertSame( '/run/pkg/files/a.pdf', $import->simpleFilePath( 'a' ) );
        self::assertNull( $import->simpleFilePath( 'b' ) );
        self::assertNull( $import->simpleFilePath( 'c' ) );
        self::assertNull( $import->simpleFilePath( 'missing' ) );
        self::assertFalse( $import->appendSimpleFile( 'x', '/y' ) );
    }
}
