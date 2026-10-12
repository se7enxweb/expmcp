<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/support/DatasetStubsAnonymizer.php';

/**
 * ezxmltext anonymization: the element tree stays, every text goes,
 * external links go to example.invalid unless their domain is kept, links
 * and embeds to objects outside the dataset are dissolved or removed.
 *
 * The fixture is the form eZXMLTextType::serializeContentObjectAttribute()
 * produces: the attribute element with the internal XML inside, links with
 * `href` (resolved from ezurl) or `object_remote_id`/`node_remote_id`.
 */
final class ExpMcpDatasetXmlTextHandlerTest extends TestCase
{
    private const SOURCE = <<<'XML'
<ezobject:attribute xmlns:ezobject="http://ez.no/object/" xmlns:ezremote="http://ez.no/ezobject" ezremote:id="501" ezremote:identifier="body" name="Body" type="ezxmltext"><section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"><section><header>Annual Report Kowalski</header><paragraph>Contact Martina Kowalski at <link href="mailto:martina.kowalski@firma.de">mail</link> or visit <link href="https://www.firma.de/team/kowalski" target="_blank" title="Team page">our team page</link>. See also <link href="https://docs.trusted.org/guide">the guide</link> and <link object_remote_id="inside-object">the inside article</link> and <link object_remote_id="outside-object">the secret memo</link> and <link node_remote_id="outside-node">another page</link>.</paragraph><paragraph><anchor name="contact"/><link href="#contact">jump</link></paragraph><paragraph><ul><li><paragraph>First item Berlin</paragraph></li><li><paragraph>Second item</paragraph></li></ul></paragraph><paragraph><table class="list" border="1" width="100%" custom:summary="Salary table for staff" custom:caption="Salaries 2025"><tr><th xhtml:width="120"><paragraph>Name</paragraph></th><td xhtml:colspan="2"><paragraph>Phone +49 441 1234567</paragraph></td></tr></table></paragraph><paragraph><embed view="embed" size="medium" object_remote_id="inside-object" custom:offset="0"/><embed-inline view="embed-inline" object_remote_id="outside-object"/></paragraph><paragraph><custom name="quote" custom:author="Peter Brandt"><paragraph>A quote</paragraph></custom><literal class="html">&lt;b&gt;bold&lt;/b&gt; 192.168.10.20</literal></paragraph></section></section></ezobject:attribute>
XML;

    private function context( array $settings = array(), string $seed = 'seed-1' ): expMcpDatasetContext
    {
        return new expMcpDatasetContext( $seed, $settings + array(
            'objects'           => array( 10 => 'inside-object', 42 => 'self-object' ),
            'nodes'             => array( 20 => 'inside-node' ),
            'keep_link_domains' => array( 'trusted.org' ),
        ) );
    }

    private function value( string $serialized, ?string $string = null ): expMcpDatasetValue
    {
        return new expMcpDatasetValue( 'ezxmltext', $serialized, $string, array(
            'class' => 'article', 'attribute' => 'body', 'object_id' => 42, 'language' => 'ger-DE',
        ) );
    }

    private function anonymizeFixture( ?expMcpDatasetContext $context = null, ?string $source = null ): array
    {
        $context = $context ?? $this->context();
        $result = ( new expMcpDatasetXmlTextHandler() )->anonymize( $this->value( $source ?? self::SOURCE ), $context );

        return array( $result, $context );
    }

    /**
     * Element names in document order, without the elements that are
     * expected to go (dissolved links, removed embeds).
     */
    private static function shape( string $xml, array $drop = array() ): array
    {
        $doc = new DOMDocument();
        $doc->loadXML( $xml );
        $out = array();
        foreach ( $doc->getElementsByTagName( '*' ) as $element )
        {
            $key = $element->nodeName;
            if ( in_array( $key . '@' . ( $element->getAttribute( 'object_remote_id' ) ?: $element->getAttribute( 'node_remote_id' ) ), $drop, true ) )
            {
                continue;
            }
            $out[] = $key;
        }

        return $out;
    }

    private static function wordCount( string $xml, string $element, int $index ): int
    {
        $doc = new DOMDocument();
        $doc->loadXML( $xml );

        return preg_match_all( '/\p{L}+|\d+/u', $doc->getElementsByTagName( $element )->item( $index )->textContent );
    }

    public function testUnknownAttributesAreReplacedStructureIsKept(): void
    {
        // Default deny for attributes too: only known structure stays.
        $source = '<?xml version="1.0" encoding="utf-8"?>'
            . '<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" '
            . 'xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" '
            . 'xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/">'
            . '<paragraph class="highlight" xhtml:id="max-mustermann-hauptstrasse" data-owner="Erika Musterfrau 12345">'
            . 'Text</paragraph>'
            . '<custom name="factbox" custom:author="Hans Beispiel" custom:align="left"><paragraph>Box</paragraph></custom>'
            . '</section>';
        [ $result ] = $this->anonymizeFixture( null, $source );
        $xml = (string)$result->serialized();

        foreach ( array( 'mustermann', 'hauptstrasse', 'Erika', 'Musterfrau', '12345', 'Hans', 'Beispiel' ) as $leak )
        {
            self::assertStringNotContainsStringIgnoringCase( $leak, $xml, $leak );
        }
        self::assertStringContainsString( 'class="highlight"', $xml );
        self::assertStringContainsString( 'name="factbox"', $xml );
        self::assertStringContainsString( 'custom:align="left"', $xml );
    }

    public function testLiteralMarkupKeepsItsTags(): void
    {
        [ $result ] = $this->anonymizeFixture();
        $doc = new DOMDocument();
        $doc->loadXML( $result->serialized() );
        $literal = $doc->getElementsByTagName( 'literal' )->item( 0 )->textContent;

        self::assertMatchesRegularExpression( '#^<b>[a-z]{4}</b> \d+\.\d+\.\d+\.\d+$#', $literal );
    }

    public function testStructureIsKeptExceptDissolvedTargets(): void
    {
        [ $result ] = $this->anonymizeFixture();
        $drop = array( 'link@outside-object', 'link@outside-node', 'embed-inline@outside-object' );

        self::assertSame( self::shape( self::SOURCE, $drop ), self::shape( $result->serialized() ) );
    }

    public function testNoOriginalWordSurvives(): void
    {
        [ $result ] = $this->anonymizeFixture();
        $out = $result->serialized();
        foreach ( array( 'Kowalski', 'Martina', 'firma', 'Berlin', 'Salary', 'Salaries', 'Peter', 'Brandt', 'secret', 'memo', 'A quote', '1234567', '192.168', 'Team page' ) as $original )
        {
            self::assertStringNotContainsString( $original, $out, $original );
        }
    }

    public function testExternalLinksGoToExampleInvalidUnlessTheDomainIsKept(): void
    {
        [ $result ] = $this->anonymizeFixture();
        $doc = new DOMDocument();
        $doc->loadXML( $result->serialized() );
        $hrefs = array();
        foreach ( $doc->getElementsByTagName( 'link' ) as $link )
        {
            if ( $link->hasAttribute( 'href' ) )
            {
                $hrefs[] = $link->getAttribute( 'href' );
            }
        }

        self::assertContains( 'https://docs.trusted.org/guide', $hrefs );
        self::assertMatchesRegularExpression( '#^mailto:user\d+@example\.invalid$#', $hrefs[0] );
        self::assertMatchesRegularExpression( '#^https://example\.invalid/link-\d+$#', $hrefs[1] );
        self::assertSame( '_blank', $doc->getElementsByTagName( 'link' )->item( 1 )->getAttribute( 'target' ) );
    }

    public function testLinksIntoTheDatasetStayAndOthersAreDissolvedToText(): void
    {
        [ $result, $context ] = $this->anonymizeFixture();
        $out = $result->serialized();

        self::assertStringContainsString( 'object_remote_id="' . $context->publicRemoteId( 'object', 'inside-object' ) . '"', $out );
        self::assertStringNotContainsString( 'inside-object', $out );
        self::assertStringNotContainsString( 'outside-object', $out );
        self::assertStringNotContainsString( 'outside-node', $out );
        // The dissolved links' text is still there (replaced): same word count.
        self::assertSame( self::wordCount( self::SOURCE, 'paragraph', 0 ), self::wordCount( $out, 'paragraph', 0 ) );
        self::assertSame( 5, substr_count( $out, '<link ' ) );

        $cuts = $context->cutRelations();
        self::assertCount( 3, $cuts );
        self::assertSame( 42, $cuts[0]['from'] );
    }

    public function testEmbedsIntoTheDatasetStayOthersAreRemoved(): void
    {
        [ $result ] = $this->anonymizeFixture();
        $doc = new DOMDocument();
        $doc->loadXML( $result->serialized() );

        self::assertSame( 1, $doc->getElementsByTagName( 'embed' )->length );
        self::assertSame( 0, $doc->getElementsByTagName( 'embed-inline' )->length );
        self::assertSame( '0', $doc->getElementsByTagName( 'embed' )->item( 0 )->getAttributeNS( 'http://ez.no/namespaces/ezpublish3/custom/', 'offset' ) );
    }

    public function testTextAttributesAreReplacedLayoutAttributesStay(): void
    {
        [ $result ] = $this->anonymizeFixture();
        $doc = new DOMDocument();
        $doc->loadXML( $result->serialized() );
        $table = $doc->getElementsByTagName( 'table' )->item( 0 );
        $custom = 'http://ez.no/namespaces/ezpublish3/custom/';

        self::assertSame( 'list', $table->getAttribute( 'class' ) );
        self::assertSame( '100%', $table->getAttribute( 'width' ) );
        self::assertSame( '120', $doc->getElementsByTagName( 'th' )->item( 0 )->getAttributeNS( 'http://ez.no/namespaces/ezpublish3/xhtml/', 'width' ) );
        self::assertNotSame( 'Salary table for staff', $table->getAttributeNS( $custom, 'summary' ) );
        self::assertSame( strlen( 'Salary table for staff' ), strlen( $table->getAttributeNS( $custom, 'summary' ) ) );
        self::assertSame( 'quote', $doc->getElementsByTagName( 'custom' )->item( 0 )->getAttribute( 'name' ) );
    }

    public function testAnchorsAndInPageLinksStayConsistent(): void
    {
        [ $result ] = $this->anonymizeFixture();
        $doc = new DOMDocument();
        $doc->loadXML( $result->serialized() );
        $anchor = $doc->getElementsByTagName( 'anchor' )->item( 0 )->getAttribute( 'name' );

        self::assertMatchesRegularExpression( '/^anchor-\d+$/', $anchor );
        $found = false;
        foreach ( $doc->getElementsByTagName( 'link' ) as $link )
        {
            $found = $found || $link->getAttribute( 'href' ) === '#' . $anchor;
        }
        self::assertTrue( $found );
    }

    public function testTextLengthAndCapitalisationAreRoughlyKept(): void
    {
        [ $result ] = $this->anonymizeFixture();
        $doc = new DOMDocument();
        $doc->loadXML( $result->serialized() );
        $header = $doc->getElementsByTagName( 'header' )->item( 0 )->textContent;

        self::assertSame( strlen( 'Annual Report Kowalski' ), strlen( $header ) );
        self::assertMatchesRegularExpression( '/^[A-Z][a-z]{5} [A-Z][a-z]{5} [A-Z][a-z]{7}$/', $header );
    }

    public function testSameSeedSameBytesOtherSeedOtherBytes(): void
    {
        [ $a ] = $this->anonymizeFixture( $this->context() );
        [ $b ] = $this->anonymizeFixture( $this->context() );
        [ $c ] = $this->anonymizeFixture( $this->context( array(), 'seed-2' ) );

        self::assertSame( $a->serialized(), $b->serialized() );
        self::assertNotSame( $a->serialized(), $c->serialized() );
    }

    public function testRawInternalXmlWithIdsIsCheckedAgainstTheDataset(): void
    {
        $raw = '<?xml version="1.0" encoding="utf-8"?>' . "\n"
            . '<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/">'
            . '<paragraph><link url_id="7">known url</link> <link url_id="8">unknown url</link> <link object_id="10">inside</link> <link node_id="99">outside</link><embed object_id="77" size="small"/></paragraph></section>';
        $context = $this->context( array( 'urls' => array( 7 => 'https://www.firma.de/x' ) ) );
        $result = ( new expMcpDatasetXmlTextHandler() )->anonymize( $this->value( '', $raw ), $context );
        $out = (string)$result->string();

        self::assertStringStartsWith( '<?xml', $out );
        self::assertMatchesRegularExpression( '#<link href="https://example\.invalid/link-\d+">#', $out );
        self::assertStringNotContainsString( 'url_id', $out );
        self::assertStringContainsString( 'object_id="10"', $out );
        self::assertStringNotContainsString( 'node_id="99"', $out );
        self::assertStringNotContainsString( '<embed', $out );
        self::assertStringNotContainsString( 'firma', $out );
    }

    public function testRichTextDocbookLinksAndEmbeds(): void
    {
        $doc = '<section xmlns="http://docbook.org/ns/docbook" xmlns:xlink="http://www.w3.org/1999/xlink" xmlns:ezxhtml="http://ez.no/xmlns/ezpublish/docbook/xhtml" version="5.0-variant ezpublish-1.0">'
            . '<title ezxhtml:level="2">Secret Heading</title><para>See <link xlink:href="ezlocation://20">inside</link>, <link xlink:href="ezcontent://555">outside</link>, <link xlink:href="https://www.firma.de/">web</link>.</para>'
            . '<ezembed xlink:href="ezcontent://555" view="embed"/><ezembed xlink:href="ezcontent://10" view="embed"/></section>';
        $value = new expMcpDatasetValue( 'ezrichtext', $doc, null, array( 'class' => 'article', 'attribute' => 'body', 'object_id' => 42 ) );
        $out = (string)( new expMcpDatasetXmlTextHandler() )->anonymize( $value, $this->context() )->serialized();

        self::assertStringContainsString( 'xlink:href="ezlocation://20"', $out );
        self::assertStringNotContainsString( 'ezcontent://555', $out );
        self::assertStringContainsString( 'xlink:href="ezcontent://10"', $out );
        self::assertMatchesRegularExpression( '#xlink:href="https://example\.invalid/link-\d+"#', $out );
        self::assertStringNotContainsString( 'Secret', $out );
        self::assertStringContainsString( 'ezxhtml:level="2"', $out );
    }

    public function testUnparsableXmlIsEmptiedAndReported(): void
    {
        $result = ( new expMcpDatasetXmlTextHandler() )->anonymize( $this->value( '<section><paragraph>broken' ), $this->context() );

        self::assertNull( $result->serialized() );
        self::assertSame( 'unparsable-value', $result->notes()[0]['code'] );
    }
}
