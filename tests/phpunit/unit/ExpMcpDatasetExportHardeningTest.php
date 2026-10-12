<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/support/DatasetStubsAnonymizer.php';
require_once dirname( __DIR__ ) . '/support/DatasetStubsExport.php';

/**
 * What must not leave the source in a dataset package, piece by piece:
 * comments and processing instructions in XML values, links with query
 * strings, anchors, class parameter defaults, content-keyed pseudonyms,
 * sensitive tables, unbounded tables and images, and the bookkeeping that
 * lets a sliced run continue without clear values on disk.
 */
final class ExpMcpDatasetExportHardeningTest extends TestCase
{
    private const HEAD = '<ezobject:attribute xmlns:ezobject="http://ez.no/object/" xmlns:ezremote="http://ez.no/ezobject" ezremote:id="7" ezremote:identifier="field" name="Field" type="%s">';
    private const TAIL = '</ezobject:attribute>';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = expMcpDatasetExportTempDir( 'expmcp-hardening' );
    }

    protected function tearDown(): void
    {
        expMcpDatasetExportRemoveDir( $this->dir );
    }

    private function context( array $settings = array(), string $seed = 'seed' ): expMcpDatasetContext
    {
        return new expMcpDatasetContext( $seed, $settings + array(
            'objects' => array( 10 => 'r10' ), 'nodes' => array( 100 => 'n100' ), 'staging_dir' => $this->dir . '/staging',
        ) );
    }

    private static function value( string $datatype, ?string $inner, ?string $string = null, array $files = array(), array $meta = array() ): expMcpDatasetValue
    {
        return new expMcpDatasetValue( $datatype, $inner === null ? null : sprintf( self::HEAD, $datatype ) . $inner . self::TAIL, $string,
            array( 'class' => 'article', 'attribute' => 'field', 'object_id' => 5, 'language' => 'eng-GB', 'node_ids' => array( 50 ) ), $files, $meta );
    }

    // ----- comments and processing instructions -----

    public static function commentCarriers(): array
    {
        $note = '<!-- Max Mustermann, Hauptstr 5 --><?pi Secret Name?>';

        return array(
            'ezstring'     => array( 'ezstring', '<text>Hello' . $note . ' world</text>', 'Hello world' ),
            'ezxmltext'    => array( 'ezxmltext', '<section>' . $note . '<paragraph>Text' . $note . '</paragraph></section>', null ),
            'ezemail'      => array( 'ezemail', '<email>a@b.test</email>' . $note, 'a@b.test' ),
            'ezurl'        => array( 'ezurl', '<url>https%3A%2F%2Fa.test%2F</url>' . $note, 'https://a.test/' ),
            'ezauthor'     => array( 'ezauthor', '<ezauthor><authors>' . $note . '<author id="0" name="A B" email="a@b.test"/></authors></ezauthor>', null ),
            'ezmatrix'     => array( 'ezmatrix', '<ezmatrix><name>N</name>' . $note . '<columns number="1"><column num="0" id="c">C</column></columns><rows number="1"/><c>v</c></ezmatrix>', null ),
            'ezkeyword'    => array( 'ezkeyword', '<keyword-string>a, b</keyword-string>' . $note, 'a, b' ),
            'ezinteger'    => array( 'ezinteger', '<value>12</value>' . $note, '12' ),
            'ezobjectrelation' => array( 'ezobjectrelation', '<related-object-remote-id>r10</related-object-remote-id>' . $note, '10' ),
            'unknown'      => array( 'ezunknowntype', '<data-text>x</data-text>' . $note, null ),
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider( 'commentCarriers' )]
    public function testCommentsAndProcessingInstructionsNeverPass( string $datatype, string $inner, ?string $string ): void
    {
        $result = ( new expMcpDatasetAnonymizer( $this->context() ) )->anonymize( self::value( $datatype, $inner, $string ) );
        $out = (string)$result->serialized() . (string)$result->string();

        $this->assertStringNotContainsString( 'Mustermann', $out );
        $this->assertStringNotContainsString( 'Hauptstr', $out );
        $this->assertStringNotContainsString( 'Secret Name', $out );
        $this->assertStringNotContainsString( '<!--', $out );
        $this->assertStringNotContainsString( '<?pi', $out );
    }

    public function testEmptiedValuesCarryNoCommentEither(): void
    {
        $value = self::value( 'ezstring', '<other>x</other><!-- Max Mustermann -->', 'x' );
        $result = ( new expMcpDatasetEmptyHandler() )->anonymize( $value, $this->context() );

        $this->assertStringNotContainsString( 'Mustermann', (string)$result->serialized() );
    }

    // ----- handlers that do not recognise the form -----

    public function testATextValueWithoutItsTextElementIsEmptied(): void
    {
        $result = ( new expMcpDatasetTextHandler() )->anonymize( self::value( 'ezstring', '<data-text>Klaus Meier</data-text>', 'Klaus Meier' ), $this->context() );

        $this->assertStringNotContainsString( 'Klaus', (string)$result->serialized() . $result->string() );
        $this->assertSame( 'unparsable-value', $result->notes()[0]['code'] );
    }

    public function testAFileValueWithoutItsFileElementIsEmptied(): void
    {
        $value = self::value( 'ezbinaryfile', '<other original-filename="Gehaltsliste Meier.pdf"/>', 'x|Gehaltsliste Meier.pdf' );
        $result = ( new expMcpDatasetBinaryHandler() )->anonymize( $value, $this->context() );

        $this->assertStringNotContainsString( 'Meier', (string)$result->serialized() . $result->string() );
        $this->assertSame( 'unparsable-value', $result->notes()[0]['code'] );
    }

    // ----- links and anchors -----

    public function testAKeptLinkDomainKeepsSchemeHostAndPathOnly(): void
    {
        $context = $this->context( array( 'keep_link_domains' => array( 'docs.example.org' ) ) );

        $this->assertSame( 'https://docs.example.org/guide/a', $context->placeholderUrl( 'https://max:pw@docs.example.org:8443/guide/a?session=42&mail=a@b.test#private' ) );
        $this->assertSame( 'http://sub.docs.example.org', $context->placeholderUrl( 'HTTP://Sub.Docs.Example.org?x=1' ) );
        $this->assertSame( 'www.docs.example.org/x', $context->placeholderUrl( 'www.docs.example.org/x?token=1' ) );
        $this->assertSame( 'https://example.invalid/link-3', $context->placeholderUrl( 'https://example.invalid/link-3' ) );
        $this->assertMatchesRegularExpression( '#^https://example\.invalid/link-\d+$#', $context->placeholderUrl( 'https://other.test/?a=1' ) );
    }

    public function testRichTextAnchorsAreRenamedConsistentlyWithTheirLinks(): void
    {
        $xml = '<section xmlns="http://docbook.org/ns/docbook" xmlns:xlink="http://www.w3.org/1999/xlink">'
             . '<para><anchor xml:id="kontakt-mueller"/>Text <link xlink:href="#kontakt-mueller">here</link></para>'
             . '<title xml:id="kontakt-mueller-2">Title</title></section>';
        $result = ( new expMcpDatasetXmlTextHandler() )->anonymize( self::value( 'ezrichtext', $xml ), $this->context() );
        $out = (string)$result->serialized();

        $this->assertStringNotContainsString( 'mueller', $out );
        $doc = new DOMDocument();
        $doc->loadXML( $out );
        $xpath = new DOMXPath( $doc );
        $xpath->registerNamespace( 'd', 'http://docbook.org/ns/docbook' );
        $anchor = $xpath->query( '//d:anchor' )->item( 0 )->getAttributeNS( 'http://www.w3.org/XML/1998/namespace', 'id' );
        $link = $xpath->query( '//d:link' )->item( 0 )->getAttributeNS( 'http://www.w3.org/1999/xlink', 'href' );
        $this->assertMatchesRegularExpression( '/^anchor-\d+$/', $anchor );
        $this->assertSame( '#' . $anchor, $link );
        $this->assertNotSame( $anchor, $xpath->query( '//d:title' )->item( 0 )->getAttributeNS( 'http://www.w3.org/XML/1998/namespace', 'id' ) );
    }

    public function testInternalLinksCarryThePublicRemoteId(): void
    {
        $xml = '<section><paragraph><link object_remote_id="r10">a</link><embed node_remote_id="n100"/>'
             . '<link object_remote_id="0123456789abcdef0123456789abcdef">gone</link></paragraph></section>';
        $context = new expMcpDatasetContext( 'seed', array( 'objects' => array( 10 => 'r10', 11 => '0123456789abcdef0123456789abcdef' ), 'nodes' => array( 100 => 'n100' ) ) );
        $out = (string)( new expMcpDatasetXmlTextHandler() )->anonymize( self::value( 'ezxmltext', $xml ), $context )->serialized();

        $this->assertStringContainsString( 'object_remote_id="' . expMcpDatasetContext::pseudonymRemoteId( 'seed', 'object', 'r10' ) . '"', $out );
        $this->assertStringContainsString( 'node_remote_id="' . expMcpDatasetContext::pseudonymRemoteId( 'seed', 'node', 'n100' ) . '"', $out );
        $this->assertStringContainsString( 'object_remote_id="0123456789abcdef0123456789abcdef"', $out, 'kernel-made ids are copied' );
    }

    // ----- pseudonyms -----

    public function testRemoteIdPseudonyms(): void
    {
        $hex = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
        $this->assertSame( $hex, expMcpDatasetContext::pseudonymRemoteId( 's', 'object', $hex ) );
        $this->assertSame( '', expMcpDatasetContext::pseudonymRemoteId( 's', 'object', '' ) );
        $pseudonym = expMcpDatasetContext::pseudonymRemoteId( 's', 'object', 'customer-4711' );
        $this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $pseudonym );
        $this->assertSame( $pseudonym, $this->context( array(), 's' )->publicRemoteId( 'object', 'customer-4711' ) );
        $this->assertNotSame( $pseudonym, expMcpDatasetContext::pseudonymRemoteId( 'other', 'object', 'customer-4711' ), 'keyed with the seed' );
        $this->assertNotSame( $pseudonym, expMcpDatasetContext::pseudonymRemoteId( 's', 'node', 'customer-4711' ), 'per kind' );
    }

    public function testNamesAndKeywordsAreNumberedNotDerivedFromTheValue(): void
    {
        $a = $this->context( array(), 'known-seed' );
        $b = $this->context( array(), 'known-seed' );
        $a->placeholderName( 'Somebody Else' );
        $nameA = $a->placeholderName( 'Erika Musterfrau' );
        $nameB = $b->placeholderName( 'Erika Musterfrau' );

        // With a known seed the replacement of a name still depends on when it
        // appeared, not on the name: nobody can compute it from a guess.
        $this->assertNotSame( $nameA, $nameB );
        $this->assertSame( $nameA, $a->placeholderName( 'erika musterfrau' ), 'equal within the run' );
        $this->assertSame( strtolower( $a->placeholderKeyword( 'Projekt' ) ), $a->placeholderKeyword( 'projekt' ) );

        $author = ( new expMcpDatasetAuthorHandler() )->anonymize(
            self::value( 'ezauthor', '<ezauthor><authors><author id="0" name="Erika Musterfrau" email="e@m.test"/></authors></ezauthor>' ), $b );
        $this->assertStringContainsString( 'name="' . $nameB . '"', (string)$author->serialized() );
    }

    public function testTheNumberingStateHoldsNoClearValueAndContinues(): void
    {
        $first = $this->context( array(), 'k' );
        $one = $first->placeholderEmail( 'anna@firma.test' );
        $first->placeholderEmail( 'bob@firma.test' );
        $state = $first->sequenceState();
        $this->assertStringNotContainsString( 'anna', json_encode( $state ) );
        $this->assertStringNotContainsString( 'firma', json_encode( $state ) );

        $next = $this->context( array( 'sequence_state' => json_decode( json_encode( $state ), true ) ), 'k' );
        $this->assertSame( $one, $next->placeholderEmail( 'anna@firma.test' ), 'a later slice numbers on' );
        $this->assertSame( 'user3@example.invalid', $next->placeholderEmail( 'carl@firma.test' ) );
    }

    public function testPathsKeepTheirTokensAndDepth(): void
    {
        $context = $this->context();
        $path = $context->placeholderPath( 'Kunden/Max-Mustermann_2024/*/{1}' );

        $this->assertMatchesRegularExpression( '#^[a-z]{6}/[a-z]{3}-[a-z]{10}_\d{4}/\*/\{1\}$#', $path );
        $this->assertSame( explode( '/', $path )[0], $context->placeholderPath( 'kunden' ), 'case-insensitive and stable' );
    }

    // ----- class definitions -----

    public function testFreeTextClassParametersAreReplacedAndStructureStays(): void
    {
        $report = new expMcpDatasetReport();
        $anonymizer = new expMcpDatasetClassAnonymizer( $this->context(), $report );
        $i18n = serialize( array( 'ger-DE' => 'Ansprechpartner Max Mustermann', 'always-available' => 'ger-DE' ) );
        $definition = array( 'identifier' => 'contact', 'attributes' => array(
            array( 'identifier' => 'name', 'data_type_string' => 'ezstring', 'data_text1' => 'Max Mustermann', 'serialized_data_text' => $i18n,
                   'serialized' => '<attribute datatype="ezstring"><serialized-name-list>a:1:{s:6:"ger-DE";s:4:"Name";}</serialized-name-list>'
                                 . '<serialized-data-text>' . htmlspecialchars( $i18n ) . '</serialized-data-text>'
                                 . '<datatype-parameters><default-string>Max Mustermann</default-string><!-- Max --></datatype-parameters></attribute>' ),
            array( 'identifier' => 'choice', 'data_type_string' => 'ezselection', 'data_text5' => '<ezselection><options><option id="0" name="Option Mustermann"/></options></ezselection>' ),
            array( 'identifier' => 'code', 'data_type_string' => 'ezidentifier', 'data_text1' => 'KD-Mustermann-', 'data_text2' => '' ),
            array( 'identifier' => 'custom', 'data_type_string' => 'exunknown', 'data_text1' => 'content/view,full', 'data_text2' => 'Free Text Mustermann' ),
        ) );
        $out = $anonymizer->anonymize( $definition );
        $attributes = $out['attributes'];

        $this->assertStringNotContainsString( 'Mustermann', $attributes[0]['data_text1'] );
        $this->assertSame( strlen( 'Max Mustermann' ), strlen( $attributes[0]['data_text1'] ), 'shape kept' );
        $this->assertStringNotContainsString( 'Mustermann', $attributes[0]['serialized_data_text'] );
        $this->assertSame( 'ger-DE', unserialize( $attributes[0]['serialized_data_text'] )['always-available'] );
        $this->assertStringNotContainsString( 'Mustermann', (string)$attributes[0]['serialized'] );
        $this->assertStringContainsString( '<default-string>' . $attributes[0]['data_text1'] . '</default-string>', (string)$attributes[0]['serialized'] );
        $this->assertStringContainsString( 's:4:"Name"', (string)$attributes[0]['serialized'], 'names stay' );
        $this->assertStringNotContainsString( '<!--', (string)$attributes[0]['serialized'] );
        $this->assertSame( $definition['attributes'][1]['data_text5'], $attributes[1]['data_text5'], 'selection options are structure' );
        $this->assertStringNotContainsString( 'Mustermann', $attributes[2]['data_text1'] );
        $this->assertSame( 'content/view,full', $attributes[3]['data_text1'], 'an identifier-like parameter of an unknown datatype stays' );
        $this->assertStringNotContainsString( 'Mustermann', $attributes[3]['data_text2'] );
        $this->assertGreaterThanOrEqual( 4, $report->counts()['class_parameters_replaced'] );
        $this->assertSame( 'class_contact/custom_data_text1', $report->toArray()['clear_text_attributes'][0]['attribute'] );
    }

    // ----- report between slices -----

    public function testTheReportContinuesWithEverythingItCounted(): void
    {
        $report = new expMcpDatasetReport();
        for ( $i = 0; $i < expMcpDatasetReport::MAX_ENTRIES + 3; $i++ )
        {
            $report->warn( 'w', 'message', array( 'free' => 'not an identifier!' ) );
        }
        $report->clearTextAttribute( 'article', 'title', 'Keep' );
        $report->clearTextAttribute( 'article', 'title', 'Keep' );
        $report->count( 'objects', 4 );
        $copy = expMcpDatasetReport::fromArray( json_decode( json_encode( $report->state() ), true ) );

        $this->assertSame( $report->toArray(), $copy->toArray() );
        $this->assertSame( 3, $copy->toArray()['truncated']['warnings'] );
        $this->assertSame( expMcpDatasetReport::MAX_ENTRIES + 3, $copy->toArray()['dropped_context'] );
        $copy->clearTextAttribute( 'article', 'title', 'Keep' );
        $this->assertSame( 3, $copy->toArray()['clear_text_attributes'][0]['objects'] );
    }

    public function testACutRelationCountsOnce(): void
    {
        $report = new expMcpDatasetReport();
        $report->cutRelation( 11, 12, 'excluded: target matches an exclusion' );   // selector
        $report->cutRelation( 11, 12, 'relation target not in dataset' );          // handler, same relation
        $report->cutRelation( 11, 0, 'link or embed target not in dataset' );       // handler, target unknown
        $report->cutRelation( 13, 0, 'link or embed target not in dataset' );
        $report->cutRelation( 13, 0, 'link or embed target not in dataset' );
        $copy = expMcpDatasetReport::fromArray( $report->state() );
        $copy->cutRelation( 11, 12, 'beyond RelationDepth' );

        $this->assertSame( array( array( 11, 12 ), array( 13, 0 ) ), array_map( static function ( $c ) { return array( $c['from'], $c['to'] ); }, $copy->toArray()['cut_relations'] ) );
        $this->assertSame( 2, $copy->summary()['cut_relations'] );
    }

    // ----- placeholder files -----

    public function testPlaceholderImagesAreCappedMemoizedAndCounted(): void
    {
        $factory = new expMcpDatasetFileFactory( $this->dir . '/staging' );
        $big = $factory->placeholder( 'png', 'image/png', array( 'width' => 6000, 'height' => 4000 ) );
        [ $w, $h ] = getimagesize( $big['path'] );
        $this->assertLessThanOrEqual( 4000000, $w * $h, 'the default cap is 4 megapixels' );
        $this->assertSame( array( $w, $h ), array( $big['width'], $big['height'] ) );
        $this->assertEqualsWithDelta( 1.5, $w / $h, 0.01 );
        $this->assertStringContainsString( 'scaled down from 6000x4000', implode( ' ', $big['notes'] ) );
        $created = $factory->bytesCreated();
        $this->assertSame( $big['size'], $created );

        $again = $factory->placeholder( 'png', 'image/png', array( 'width' => 6000, 'height' => 4000 ) );
        $this->assertSame( $big, $again, 'memoized' );
        $this->assertSame( $created, $factory->bytesCreated(), 'nothing written twice' );

        $small = new expMcpDatasetFileFactory( $this->dir . '/staging2', 100 );
        $tiny = $small->placeholder( 'jpg', 'image/jpeg', array( 'width' => 300, 'height' => 200 ) );
        $this->assertLessThanOrEqual( 100, $tiny['width'] * $tiny['height'] );
    }

    public function testTheImageValueKeepsTheOriginalSizeAndNamesThePlaceholderSize(): void
    {
        $context = $this->context( array( 'max_image_pixels' => 10000 ) );
        $value = self::value( 'ezimage', '', null, array( 'k' => array( 'source' => 'x.jpg', 'width' => 400, 'height' => 300, 'mime_type' => 'image/jpeg', 'filename' => 'x.jpg' ) ) );
        $value = $value->withSerialized( str_replace( '<ezobject:attribute ', '<ezobject:attribute image-file-key="k" ', (string)$value->serialized() ) );
        $result = ( new expMcpDatasetImageHandler() )->anonymize( $value, $context );
        $file = current( $result->files() );

        $this->assertSame( array( 400, 300 ), array( $file['width'], $file['height'] ) );
        $this->assertLessThanOrEqual( 10000, $file['placeholder_width'] * $file['placeholder_height'] );
        $this->assertMatchesRegularExpression( '/^file-\d+\.jpg$/', $file['name'] );
    }

    // ----- leak scanner between slices -----

    public function testTheLeakScannerContinuesWithEarlierFindings(): void
    {
        $first = new expMcpDatasetLeakScanner();
        $first->scanText( 'mail max@firma.test', 'objects/1.json#a' );
        $state = json_decode( json_encode( $first->findings() ), true );
        $this->assertStringNotContainsString( 'max@firma.test', json_encode( $state ) );

        $next = new expMcpDatasetLeakScanner();
        $next->restoreFindings( $state );
        $next->scanText( 'IP 8.8.8.8', 'objects/2.json#b' );
        $this->assertCount( 2, $next->findings() );
        $this->assertTrue( $next->hasBlocking() );
    }

    // ----- tables -----

    private function table( object $db, ?callable $keys = null, string $seed = 's', ?expMcpDatasetContext $context = null ): expMcpDatasetTable
    {
        return new expMcpDatasetTable( $db, $context ?? $this->context( array(), $seed ), new expMcpDatasetReport(),
            static function ( $t ) { return array( 'id', 'name', 'mail' ); }, $keys );
    }

    private static function db( int $rows ): object
    {
        return new class( $rows )
        {
            public int $selects = 0;

            public function __construct( private int $rows )
            {
            }

            public function databaseName()
            {
                return 'mysql';
            }

            public function arrayQuery( $sql, $params = array() )
            {
                if ( str_starts_with( $sql, 'SELECT COUNT(*)' ) )
                {
                    return array( array( 'c' => $this->rows ) );
                }
                $this->selects++;
                $out = array();
                $end = min( $this->rows, (int)$params['offset'] + (int)$params['limit'] );
                for ( $i = (int)$params['offset']; $i < $end; $i++ )
                {
                    $out[] = array( 'id' => (string)( $i + 1 ), 'name' => 'Person ' . $i, 'mail' => 'p' . $i . '@firma.test' );
                }

                return $out;
            }
        };
    }

    private static function copyRule( array $extra = array() ): array
    {
        return $extra + array( 'mode' => 'copy', 'columns' => array( 'id', 'name', 'mail' ), 'replace' => array(
            'name' => array( 'rule' => 'words', 'arg' => null ), 'mail' => array( 'rule' => 'email', 'arg' => null ),
        ), 'id_column' => array(), 'rows' => array(), 'key' => array( 'id' ), 'max_rows' => 10000 );
    }

    public function testSensitiveTablesAreNeverCopied(): void
    {
        foreach ( array( 'ezuser', 'ezsession', 'ezorder', 'ezorder_item', 'ezbasket', 'ezinfocollection_attribute', 'ezcollab_item',
                         'eznotificationevent', 'ezpending_actions', 'ezcontentobject_attribute', 'ezcontentobject_name', 'ezurlalias_ml',
                         'ezuservisit', 'ezuser_setting', 'example_audit', 'shop_log', 'app_sessions' ) as $name )
        {
            $this->assertTrue( expMcpDatasetTable::isSensitive( $name ), $name );
            try
            {
                $this->table( self::db( 1 ) )->export( $name, self::copyRule() );
                $this->fail( $name . ' was copied' );
            }
            catch ( RuntimeException $e )
            {
                $this->assertStringContainsString( 'never copied', $e->getMessage() );
            }
        }
        $this->assertFalse( expMcpDatasetTable::isSensitive( 'ezsection' ) );
        $this->assertFalse( expMcpDatasetTable::isSensitive( 'example_catalogue' ) );
        $this->assertSame( 'empty', $this->table( self::db( 1 ) )->export( 'ezuser', array( 'mode' => 'empty', 'columns' => array() ) )['mode'], 'schema only stays possible' );
    }

    public function testACopyNeedsAUniqueOrder(): void
    {
        try
        {
            $this->table( self::db( 3 ), static function () { return array(); } )->export( 'example_people', self::copyRule( array( 'key' => array() ) ) );
            $this->fail( 'copied without a key' );
        }
        catch ( RuntimeException $e )
        {
            $this->assertStringContainsString( 'needs a unique order', $e->getMessage() );
        }
        $out = $this->table( self::db( 3 ), static function () { return array( 'id' ); } )->export( 'example_people', self::copyRule( array( 'key' => array() ) ) );
        $this->assertSame( array( 'id' ), $out['key'], 'the primary key from the schema' );

        $this->expectExceptionMessage( 'must be in Column[]' );
        $this->table( self::db( 3 ) )->export( 'example_people', self::copyRule( array( 'key' => array( 'uid' ) ) ) );
    }

    public function testACopyStopsAtMaxRows(): void
    {
        $this->expectExceptionMessage( 'more than MaxRows=10' );
        $this->table( self::db( 11 ) )->export( 'example_people', self::copyRule( array( 'max_rows' => 10 ) ) );
    }

    public function testACopyStreamsInPagesAndContinuesAfterAPause(): void
    {
        $whole = new expMcpDatasetPackageWriter( $this->dir . '/whole' );
        $result = $this->table( self::db( 1200 ) )->exportTo( 'example_people', self::copyRule(), $whole );
        $this->assertTrue( $result['done'] );
        $this->assertSame( 1200, $result['rows'] );

        $paged = new expMcpDatasetPackageWriter( $this->dir . '/paged' );
        $cursor = null;
        $calls = 0;
        $state = array();
        do
        {
            // Every call pauses after its first page; a new slice: new objects,
            // the numbering of the earlier slices restored.
            $context = $this->context( array( 'sequence_state' => $state ), 's' );
            $result = $this->table( self::db( 1200 ), null, 's', $context )->exportTo( 'example_people', self::copyRule(), $paged, $cursor, static function () { return true; } );
            $state = $context->sequenceState();
            $cursor = $result['cursor'];
            $calls++;
        }
        while ( !$result['done'] && $calls < 10 );
        $this->assertSame( 3, $calls );

        $a = file_get_contents( $this->dir . '/whole/tables/example_people.json' );
        $this->assertSame( $a, file_get_contents( $this->dir . '/paged/tables/example_people.json' ) );
        $table = json_decode( $a, true );
        $this->assertCount( 1200, $table['rows'] );
        $this->assertSame( array( 'id' ), $table['key'] );
        $this->assertStringNotContainsString( 'firma.test', $a );
        $this->assertStringNotContainsString( 'Person', $a );
        $this->assertSame( array(), glob( $this->dir . '/paged/tables/*.tmp' ) );
        $this->assertGreaterThan( strlen( $a ) - 10, $paged->bytesWritten() );
    }

    public function testTheHashRuleIsKeyedWithTheRunSeed(): void
    {
        $rule = array( 'rule' => 'hash', 'arg' => null );
        $a = $this->table( self::db( 1 ), null, 'secret-a' )->replaceValue( 't', 'mail', 'max@firma.test', $rule, 1 );
        $b = $this->table( self::db( 1 ), null, 'secret-b' )->replaceValue( 't', 'mail', 'max@firma.test', $rule, 2 );

        $this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $a );
        $this->assertNotSame( $a, $b, 'another run, another key' );
        $this->assertSame( $a, $this->table( self::db( 1 ), null, 'secret-a' )->replaceValue( 't', 'mail', 'max@firma.test', $rule, 9 ), 'equal values stay equal' );
        $this->assertNotSame( substr( hash( 'sha256', 'max@firma.test' ), 0, 32 ), $a );
    }

    // ----- run directory, package writer -----

    public function testRunAndPackageDirectoriesAreProtected(): void
    {
        $run = expMcpDatasetRun::create( $this->dir . '/base', 'export' );
        $this->assertStringContainsString( 'Require all denied', (string)file_get_contents( $this->dir . '/base/.htaccess' ) );
        $this->assertFileExists( $this->dir . '/base/index.html' );
        $this->assertFileExists( $run->dir() . '/.htaccess' );

        expMcpDatasetRun::ensureProtectedDir( $this->dir . '/packages' );
        $this->assertFileExists( $this->dir . '/packages/.htaccess' );

        $secret = $run->secret( true );
        $this->assertSame( $secret, $run->secret() );
        $this->assertStringNotContainsString( $secret, (string)file_get_contents( $run->path( 'state.json' ) ) );
        $run->removePaths( array( expMcpDatasetRun::SECRET_FILE ) );
        $this->assertNull( $run->secret() );
    }

    public function testAdoptPackageAcceptsOnlyTheCompletePackageOfThisStaging(): void
    {
        $writer = new expMcpDatasetPackageWriter( $this->dir . '/staging' );
        $writer->writeJson( 'objects/1.json', array( 'id' => 1, 'attributes' => array() ) );
        $writer->writeNodes( array() );
        $built = $writer->build( $this->dir . '/p.zip', array( 'mode' => 'preserve' ) );

        $adopted = $writer->adoptPackage( $this->dir . '/p.zip' );
        $this->assertSame( $built['sha256'], $adopted['sha256'] );
        $this->assertFileDoesNotExist( $this->dir . '/p.zip.part' );

        $writer->writeJson( 'objects/1.json', array( 'id' => 1, 'attributes' => array( 'changed' => true ) ) );
        $writer->writeJson( 'manifest.json', $writer->manifest( array( 'mode' => 'preserve' ) ) );
        $this->assertNull( $writer->adoptPackage( $this->dir . '/p.zip' ), 'another staging, another manifest' );
        file_put_contents( $this->dir . '/q.zip', 'not a zip' );
        $this->assertNull( $writer->adoptPackage( $this->dir . '/q.zip' ) );
    }

    // ----- sampling -----

    public function testRandomSamplingHoldsOnlyWhatItKeeps(): void
    {
        $source = new ExpMcpDatasetExportFakeSource();
        $source->klass( 1, 'folder' )->klass( 2, 'article', false );
        $source->object( 1, 1, 2, 1 );
        for ( $id = 100; $id < 400; $id++ )
        {
            $source->object( $id, 2, $id + 1000, 2 );
        }
        $select = static function ( string $seed ) use ( $source ) {
            $rules = expMcpDatasetExportRules( "[Dataset]\nSeed=" . $seed . "\n[Samples]\nSamplesPerClass[article]=3\nStrategy=random\n" )->values();
            $selection = ( new expMcpDatasetSelector( $source, $rules, new expMcpDatasetReport() ) )->select();

            return array_values( array_filter( array_keys( $selection['objects'] ), static function ( $id ) { return $id >= 100; } ) );
        };
        $a = $select( 'one' );
        $this->assertCount( 3, $a );
        $this->assertSame( $a, $select( 'one' ), 'the same seed, the same sample' );
        $this->assertNotSame( $a, $select( 'two' ) );
    }
}
