<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/support/DatasetStubsAnonymizer.php';

/**
 * The leak scan over a staged package: every planted address,
 * IBAN, phone number, IP and deny-list name is found, reported masked with
 * its location; reserved values and lookalikes are not.
 */
final class ExpMcpDatasetLeakScannerTest extends TestCase
{
    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ( $this->dir !== null && is_dir( $this->dir ) )
        {
            $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
            foreach ( $it as $file )
            {
                $file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
            }
            rmdir( $this->dir );
        }
    }

    public static function leaks(): iterable
    {
        yield 'email' => array( 'email', 'Write to max.mustermann@firma.de today', 'ma***@f***.de' );
        yield 'email idn' => array( 'email', 'jürgen@müller.de', 'jü***@m***.de' );
        yield 'iban spaced' => array( 'iban', 'IBAN DE89 3704 0044 0532 0130 00 bitte', 'DE89***00' );
        yield 'iban compact' => array( 'iban', 'GB82WEST12345698765432', 'GB82***32' );
        yield 'phone intl' => array( 'phone', 'Tel. +49 441 1234567', '+49***67' );
        yield 'phone 00' => array( 'phone', 'Tel. 0049 (441) 123-4567', '004***67' );
        yield 'phone national' => array( 'phone', 'Ruf 0441 123456 an', '044***56' );
        yield 'phone national brackets' => array( 'phone', 'Ruf (0441) 12 34 56 an', '(04***56' );
        yield 'ipv4' => array( 'ipv4', 'from 10.1.2.3 at night', '10.***.***.***' );
        yield 'ipv6' => array( 'ipv6', 'client fe80::1ff:fe23:4567:890a', 'fe80:***' );
    }

    #[DataProvider('leaks')]
    public function testEveryKindIsFoundAndMasked( string $kind, string $text, string $masked ): void
    {
        $scanner = new expMcpDatasetLeakScanner();
        $found = $scanner->scanText( $text, 'objects/1.json#attributes.body' );

        self::assertCount( 1, $found, json_encode( $found ) );
        self::assertSame( $kind, $found[0]['kind'] );
        self::assertSame( $masked, $found[0]['masked'] );
        self::assertFalse( $found[0]['allowed'] );
        self::assertTrue( $scanner->hasBlocking() );
    }

    public static function harmless(): iterable
    {
        yield 'placeholder email' => array( 'user12@example.invalid and USER@sub.example.invalid' );
        yield 'retina image name' => array( 'icon@2x.png' );
        yield 'iban wrong check digits' => array( 'DE88 3704 0044 0532 0130 00' );
        yield 'remote id' => array( 'de8937040044053201300012abcdef12' );
        yield 'reserved iban form' => array( 'XX00 0000 0000 0000 0000 00' );
        yield 'documentation ipv4' => array( '192.0.2.4 198.51.100.7 203.0.113.9 127.0.0.1 0.0.0.0' );
        yield 'documentation ipv6' => array( '2001:db8::1 and ::1' );
        yield 'php static call' => array( 'eZINI::instance() and Face::add' );
        yield 'zeroed phone' => array( '+00 000 0000000 and 0000 000000' );
        yield 'date' => array( '01-10-2026 and 2026-10-01 and 12.10.2026' );
        yield 'timestamp and ids' => array( '{"published":1767607200,"id":123456789}' );
        yield 'version' => array( 'Exponential 6.0.13' );
    }

    #[DataProvider('harmless')]
    public function testHarmlessValuesAreNotReported( string $text ): void
    {
        self::assertSame( array(), ( new expMcpDatasetLeakScanner() )->scanText( $text, 'x' ) );
    }

    public function testIbanCheck(): void
    {
        self::assertTrue( expMcpDatasetLeakScanner::isValidIban( 'DE89370400440532013000' ) );
        self::assertFalse( expMcpDatasetLeakScanner::isValidIban( 'DE89370400440532013001' ) );
        self::assertSame( 'DE89370400440532013000', expMcpDatasetLeakScanner::validIbanPrefix( 'DE89 3704 0044 0532 0130 00 UND' ) );
    }

    public function testDenyListIsCaseInsensitiveAndWholeWord(): void
    {
        $scanner = new expMcpDatasetLeakScanner( array( 'deny_list' => array( 'Ingrid Holzapfel', 'Kemal' ) ) );

        self::assertCount( 1, $scanner->scanText( 'Report by INGRID HOLZAPFEL.', 'a' ) );
        self::assertSame( 'I***', $scanner->findings()[0]['masked'] );
        self::assertCount( 1, $scanner->scanText( 'kemal said', 'b' ) );
        self::assertCount( 0, $scanner->scanText( 'Kemalpasha', 'c' ) );
    }

    public function testAllowListAndAllowedLocationsDoNotBlock(): void
    {
        $scanner = new expMcpDatasetLeakScanner( array(
            'allow'                 => array( 'press@public.org' ),
            'allow_locations'       => array( 'tables/' ),
            'allowed_email_domains' => array( 'school.test' ),
        ) );
        $scanner->scanText( 'press@public.org', 'objects/1.json#attributes.contact' );
        $scanner->scanText( 'Fax 0441 123456', 'tables/ext.json' );
        $scanner->scanText( 'teacher@school.test', 'objects/2.json' );

        self::assertCount( 2, $scanner->findings() );
        self::assertFalse( $scanner->hasBlocking() );
    }

    public function testMaskedOutputNeverContainsTheValue(): void
    {
        $scanner = new expMcpDatasetLeakScanner( array( 'deny_list' => array( 'Holzapfel' ) ) );
        $scanner->scanText( 'max.mustermann@firma.de DE89 3704 0044 0532 0130 00 +49 441 1234567 10.20.30.40 Holzapfel', 'x' );
        $json = json_encode( $scanner->findings() );

        self::assertCount( 5, $scanner->findings() );
        foreach ( array( 'mustermann', 'firma', '370400440532', '1234567', '20.30', 'Holzapfel' ) as $clear )
        {
            self::assertStringNotContainsString( $clear, $json );
        }
    }

    public function testJsonLocationsNameTheAttribute(): void
    {
        $scanner = new expMcpDatasetLeakScanner();
        $scanner->scanJson( json_encode( array(
            'id'         => 123,
            'attributes' => array(
                'body'  => array( 'datatype' => 'eztext', 'serialized' => '<text>call max@firma.de</text>', 'string' => 'call max@firma.de' ),
                'list'  => array( array( 'identifier' => 'phone', 'string' => '+49 441 1234567' ) ),
            ),
        ) ), 'objects/123.json' );
        $locations = array_column( $scanner->findings(), 'location' );

        self::assertContains( 'objects/123.json#attributes.body', $locations );
        self::assertContains( 'objects/123.json#attributes.list.phone', $locations );
        self::assertCount( 2, $scanner->findings(), 'serialized and string of one attribute give one finding' );
    }

    /**
     * The mutation test of the plan: plant values in a staged package and
     * the scanner must find every one of them; anonymize the same values
     * and it finds none; switch the text handler off and the report lists
     * the attribute as clear text while the scanner finds the address.
     */
    public function testStagedPackageMutation(): void
    {
        $this->dir = sys_get_temp_dir() . '/expmcp-leak-' . bin2hex( random_bytes( 4 ) );
        mkdir( $this->dir . '/objects', 0777, true );
        $planted = 'Contact max.mustermann@firma.de, IBAN DE89 3704 0044 0532 0130 00, Ingrid Holzapfel, phone +49 441 1234567, host 10.0.0.8';
        $head = '<ezobject:attribute xmlns:ezobject="http://ez.no/object/" xmlns:ezremote="http://ez.no/ezobject" ezremote:id="1" ezremote:identifier="body" name="Body" type="eztext">';
        $value = new expMcpDatasetValue( 'eztext', $head . '<text>' . $planted . '</text></ezobject:attribute>', $planted,
            array( 'class' => 'article', 'attribute' => 'body', 'object_id' => 123, 'language' => 'ger-DE' ) );
        $write = function ( expMcpDatasetValue $v ): void
        {
            file_put_contents( $this->dir . '/objects/123.json', json_encode( array(
                'id' => 123, 'attributes' => array( 'body' => array( 'serialized' => $v->serialized(), 'string' => $v->string() ) ),
            ) ) );
        };
        file_put_contents( $this->dir . '/report.md', "# Report\n\nNo values here.\n" );
        $options = array( 'deny_list' => array( 'Ingrid Holzapfel' ) );

        // 1. Planted in clear text: every kind is found.
        $write( $value );
        $scanner = new expMcpDatasetLeakScanner( $options );
        $kinds = array_column( $scanner->scanDirectory( $this->dir ), 'kind' );
        sort( $kinds );
        self::assertSame( array( 'denylist', 'email', 'iban', 'ipv4', 'phone' ), $kinds );
        self::assertSame( 'objects/123.json#attributes.body', $scanner->findings()[0]['location'] );

        // 2. Through the anonymizer: nothing left.
        $context = new expMcpDatasetContext( 'seed' );
        $write( ( new expMcpDatasetAnonymizer( $context ) )->anonymize( $value ) );
        self::assertSame( array(), ( new expMcpDatasetLeakScanner( $options ) )->scanDirectory( $this->dir ) );

        // 3. Text handler switched off: clear text recorded, scanner blocks.
        $context = new expMcpDatasetContext( 'seed', array( 'datatype_handlers' => array( 'eztext' => 'expMcpDatasetKeepHandler' ) ) );
        $write( ( new expMcpDatasetAnonymizer( $context ) )->anonymize( $value ) );
        self::assertArrayHasKey( 'article/body', $context->clearText() );
        $scanner = new expMcpDatasetLeakScanner( $options );
        $scanner->scanDirectory( $this->dir );
        self::assertTrue( $scanner->hasBlocking() );

        $report = new ExpMcpDatasetAnonRecordingReport();
        $scanner->reportTo( $report );
        self::assertCount( 5, $report->calls );
        self::assertSame( 'leakFinding', $report->calls[0][0] );
    }

    public function testDenyListFile(): void
    {
        $file = tempnam( sys_get_temp_dir(), 'deny' );
        file_put_contents( $file, "# names\nIngrid Holzapfel\n\n  Kemal  # trailing comment\n" );
        $names = expMcpDatasetLeakScanner::loadDenyList( $file );
        unlink( $file );

        self::assertSame( array( 'Ingrid Holzapfel', 'Kemal' ), $names );
    }

    public function testGeneratedPdfIsScanned(): void
    {
        $this->dir = sys_get_temp_dir() . '/expmcp-leakpdf-' . bin2hex( random_bytes( 4 ) );
        mkdir( $this->dir . '/files', 0777, true );
        file_put_contents( $this->dir . '/files/a.pdf', expMcpDatasetPdf::build( 2, 'Owner max@firma.de' ) );
        $scanner = new expMcpDatasetLeakScanner();
        $scanner->scanDirectory( $this->dir );

        self::assertSame( 'files/a.pdf#page1', $scanner->findings()[0]['location'] );
    }
}
