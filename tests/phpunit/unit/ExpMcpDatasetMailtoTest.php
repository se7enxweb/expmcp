<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/support/DatasetStubsAnonymizer.php';

/**
 * URL schemes that name a person rather than a host: mailto:, tel:,
 * sms:, callto:. They are replaced in ezxmltext links (also the `url`
 * attribute of the input form), ezrichtext xlink:href, ezurl values and
 * text attributes, with the context's deterministic placeholders; their
 * query is dropped; KeepLinkDomain[] never keeps them. The result passes
 * the leak scanner.
 */
final class ExpMcpDatasetMailtoTest extends TestCase
{
    private function context( string $seed = 'seed-1' ): expMcpDatasetContext
    {
        return new expMcpDatasetContext( $seed, array(
            'objects'           => array( 42 => 'self-object' ),
            'keep_link_domains' => array( 'firma.de', 'trusted.org' ),
        ) );
    }

    private function xmlValue( string $section, string $datatype = 'ezxmltext' ): expMcpDatasetValue
    {
        $serialized = '<ezobject:attribute xmlns:ezobject="http://ez.no/object/" xmlns:ezremote="http://ez.no/ezobject" ezremote:id="501" ezremote:identifier="body" name="Body" type="' . $datatype . '">'
            . $section . '</ezobject:attribute>';

        return new expMcpDatasetValue( $datatype, $serialized, null, array(
            'class' => 'article', 'attribute' => 'body', 'object_id' => 42, 'language' => 'ger-DE',
        ) );
    }

    private static function assertNoLeak( string $text ): void
    {
        $scanner = new expMcpDatasetLeakScanner();
        $scanner->scanText( $text, 'test' );
        self::assertSame( array(), $scanner->findings(), 'leak scanner findings' );
    }

    public function testPlaceholderUrlMapsPersonalSchemes(): void
    {
        $context = $this->context();
        $first = $context->placeholderUrl( 'mailto:Martina.Kowalski@firma.de' );
        self::assertMatchesRegularExpression( '#^mailto:user\d+@example\.invalid$#', $first );
        self::assertSame( $first, $context->placeholderUrl( 'Mailto:martina.kowalski@FIRMA.de' ), 'same address, same placeholder, scheme lower case' );
        self::assertSame( $first, $context->placeholderUrl( 'mailto:martina.kowalski%40firma.de?cc=chef@firma.de&bcc=x@y.de&subject=Gehalt%20Kowalski' ) );
        self::assertSame( 'mailto:' . $context->placeholderEmail( 'a@firma.de' ) . ',' . $context->placeholderEmail( 'b@firma.de' ),
                          $context->placeholderUrl( 'mailto:a@firma.de,b@firma.de' ) );

        self::assertSame( 'tel:+00000000000', $context->placeholderUrl( 'tel:+49 441 123456' ) );
        self::assertSame( 'tel:0-000-000-0000', $context->placeholderUrl( 'tel:1-800-555-1212' ) );
        self::assertSame( 'sms:+0000000000', $context->placeholderUrl( 'sms:+4944112345?body=Hallo%20Peter' ) );
        self::assertSame( 'callto:+00000000000', $context->placeholderUrl( 'callto://+49441123456' ) );
        $skype = $context->placeholderUrl( 'callto:peter.brandt' );
        self::assertMatchesRegularExpression( '#^callto:contact-\d+$#', $skype );
        self::assertSame( $skype, $context->placeholderUrl( 'callto:Peter.Brandt' ) );

        // KeepLinkDomain[] is for http(s) only.
        self::assertSame( 'https://www.firma.de/team', $context->placeholderUrl( 'https://www.firma.de/team' ) );
        self::assertStringNotContainsString( 'firma', $context->placeholderUrl( 'mailto:info@firma.de' ) );
    }

    public function testXmlTextLinkUrlAttributeOfTheInputForm(): void
    {
        $section = '<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/">'
            . '<paragraph>Write to <link url="Mailto:martina.kowalski@firma.de?subject=Hallo" title="mailto:martina.kowalski@firma.de">E-Mail: martina.kowalski@firma.de</link>'
            . ' or call <link url="tel:+49 441 1234567" title="Phone +49 441 1234567">+49 441 1234567</link>'
            . ' or text <link url="sms:+49441123456">sms</link> or <link url="callto:peter.brandt">skype</link>'
            . ' or visit <link url="https://www.trusted.org/x">us</link>.</paragraph></section>';
        $context = $this->context();
        $out = (string)( new expMcpDatasetXmlTextHandler() )->anonymize( $this->xmlValue( $section ), $context )->serialized();

        $placeholder = $context->placeholderEmail( 'martina.kowalski@firma.de' );
        self::assertStringContainsString( 'url="mailto:' . $placeholder . '"', $out );
        self::assertStringContainsString( 'title="mailto:' . $placeholder . '"', $out );
        self::assertStringContainsString( $placeholder . '</link>', $out, 'link text address mapped to the same placeholder' );
        self::assertStringContainsString( 'url="tel:+000000000000"', $out );
        self::assertStringContainsString( 'url="sms:+00000000000"', $out );
        self::assertMatchesRegularExpression( '#url="callto:contact-\d+"#', $out );
        self::assertStringContainsString( 'url="https://www.trusted.org/x"', $out );
        foreach ( array( 'kowalski', 'firma', '1234567', 'brandt', 'subject' ) as $leak )
        {
            self::assertStringNotContainsStringIgnoringCase( $leak, $out );
        }
        self::assertStringNotContainsString( ' href=', $out, 'the url attribute is rewritten in place, no href is added' );
        self::assertNoLeak( $out );
    }

    public function testXmlTextHrefAndRichTextXlink(): void
    {
        $section = '<section><paragraph><link href="mailto:a.b@firma.de?cc=c.d@firma.de">mail</link> <link href="tel:0441/1234567">tel</link></paragraph></section>';
        $out = (string)( new expMcpDatasetXmlTextHandler() )->anonymize( $this->xmlValue( $section ), $this->context() )->serialized();
        self::assertMatchesRegularExpression( '#href="mailto:user\d+@example\.invalid"#', $out );
        self::assertStringContainsString( 'href="tel:0000/0000000"', $out );
        self::assertStringNotContainsString( 'firma', $out );
        self::assertNoLeak( $out );

        $doc = '<section xmlns="http://docbook.org/ns/docbook" xmlns:xlink="http://www.w3.org/1999/xlink" version="5.0-variant ezpublish-1.0">'
            . '<para><link xlink:href="mailto:a.b@firma.de" xlink:title="mail a.b@firma.de">x</link> <link xlink:href="tel:+49441123456">y</link></para></section>';
        $value = new expMcpDatasetValue( 'ezrichtext', $doc, null, array( 'class' => 'article', 'attribute' => 'body', 'object_id' => 42 ) );
        $out = (string)( new expMcpDatasetXmlTextHandler() )->anonymize( $value, $this->context() )->serialized();
        self::assertMatchesRegularExpression( '#xlink:href="mailto:user\d+@example\.invalid"#', $out );
        self::assertStringContainsString( 'xlink:href="tel:+00000000000"', $out );
        self::assertStringNotContainsString( 'firma', $out );
        self::assertNoLeak( $out );
    }

    public function testUrlDatatype(): void
    {
        $serialized = '<ezobject:attribute xmlns:ezobject="http://ez.no/object/" type="ezurl"><url original-url-md5="x">'
            . urlencode( 'mailto:a.b@firma.de?bcc=c@firma.de' ) . '</url><text>Mail a.b@firma.de</text></ezobject:attribute>';
        $value = new expMcpDatasetValue( 'ezurl', $serialized, 'tel:+49 441 1234567|Call Peter', array(
            'class' => 'contact', 'attribute' => 'link', 'object_id' => 42, 'language' => 'ger-DE',
        ) );
        $result = ( new expMcpDatasetUrlHandler() )->anonymize( $value, $this->context() );
        $out = (string)$result->serialized();
        self::assertStringContainsString( urlencode( 'mailto:' ), $out );
        self::assertStringNotContainsString( 'firma', urldecode( $out ) );
        self::assertStringStartsWith( 'tel:+000000000000|', (string)$result->string() );
        self::assertNoLeak( urldecode( $out ) . ' ' . $result->string() );
    }
}
