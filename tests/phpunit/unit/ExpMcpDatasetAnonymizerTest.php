<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/support/DatasetStubsAnonymizer.php';

/**
 * The anonymizer's decisions: default-deny, the Keep[] positive
 * list, values never exported, project handlers, unknown datatypes,
 * failures, and determinism over a whole set of values.
 */
final class ExpMcpDatasetAnonymizerTest extends TestCase
{
    private const HEAD = '<ezobject:attribute xmlns:ezobject="http://ez.no/object/" xmlns:ezremote="http://ez.no/ezobject" ezremote:id="1" ezremote:identifier="%s" name="X" type="%s">';

    private static function value( string $datatype, string $attribute, string $inner, ?string $string, int $objectId = 5, array $nodeIds = array( 50 ), string $class = 'article' ): expMcpDatasetValue
    {
        return new expMcpDatasetValue(
            $datatype,
            sprintf( self::HEAD, $attribute, $datatype ) . $inner . '</ezobject:attribute>',
            $string,
            array( 'class' => $class, 'attribute' => $attribute, 'object_id' => $objectId, 'language' => 'ger-DE', 'node_ids' => $nodeIds )
        );
    }

    private static function title( string $text, int $objectId = 5, array $nodeIds = array( 50 ) ): expMcpDatasetValue
    {
        return self::value( 'ezstring', 'title', '<text>' . $text . '</text>', $text, $objectId, $nodeIds );
    }

    /** @return expMcpDatasetValue[] */
    private static function sample(): array
    {
        return array(
            self::title( 'Quarterly results for Mueller GmbH' ),
            self::value( 'ezemail', 'contact', '<email>info@mueller.de</email>', 'info@mueller.de' ),
            self::value( 'ezxmltext', 'body', '<section><paragraph>Call <link href="https://mueller.de">us</link> now.</paragraph></section>', null ),
            self::value( 'ezinteger', 'count', '<value>12</value>', '12' ),
            self::value( 'ezauthor', 'authors', '<ezauthor><authors><author id="0" name="Jo Mueller" email="jo@mueller.de"/></authors></ezauthor>', 'Jo Mueller|jo@mueller.de|0' ),
            self::value( 'ezkeyword', 'tags', '<keyword-string>alpha, beta</keyword-string>', 'alpha, beta' ),
        );
    }

    /** @return array<int, array<int, mixed>> */
    private static function bytes( expMcpDatasetAnonymizer $anonymizer ): array
    {
        $out = array();
        foreach ( self::sample() as $value )
        {
            $result = $anonymizer->anonymize( $value );
            $out[] = array( $result->serialized(), $result->string() );
        }

        return $out;
    }

    public function testSameSeedSameBytesDifferentSeedDifferentBytes(): void
    {
        $a = self::bytes( new expMcpDatasetAnonymizer( new expMcpDatasetContext( 'one' ) ) );
        $b = self::bytes( new expMcpDatasetAnonymizer( new expMcpDatasetContext( 'one' ) ) );
        $c = self::bytes( new expMcpDatasetAnonymizer( new expMcpDatasetContext( 'two' ) ) );

        self::assertSame( serialize( $a ), serialize( $b ) );
        self::assertNotSame( serialize( $a ), serialize( $c ) );
        self::assertStringNotContainsString( 'ueller', serialize( $a ) );
    }

    public function testEverythingIsReplacedByDefault(): void
    {
        $context = new expMcpDatasetContext( 's' );
        $result = ( new expMcpDatasetAnonymizer( $context ) )->anonymize( self::title( 'Secret Title' ) );

        self::assertFalse( $result->isClearText() );
        self::assertStringNotContainsString( 'Secret', (string)$result->serialized() );
        self::assertSame( array(), $context->clearText() );
    }

    public function testKeepAlways(): void
    {
        $context = new expMcpDatasetContext( 's', array( 'keep' => array( 'article/title' => 'always' ) ) );
        $value = self::title( 'Public Title' );
        $result = ( new expMcpDatasetAnonymizer( $context ) )->anonymize( $value );

        self::assertSame( $value->serialized(), $result->serialized() );
        self::assertSame( 'Keep[article/title]=always', $result->clearTextReason() );
        self::assertSame( 1, $context->clearText()['article/title']['values'] );
    }

    public function testKeepSeedsOnlyAndNodes(): void
    {
        $context = new expMcpDatasetContext( 's', array(
            'seed_nodes' => array( 2 ),
            'keep'       => array(
                'article/title' => 'seeds-only',
                'folder/title'  => array( 'mode' => 'nodes', 'nodes' => array( 77 ) ),
            ),
        ) );
        $anonymizer = new expMcpDatasetAnonymizer( $context );

        self::assertTrue( $anonymizer->anonymize( self::title( 'Root', 1, array( 2 ) ) )->isClearText() );
        self::assertFalse( $anonymizer->anonymize( self::title( 'Child', 3, array( 60 ) ) )->isClearText() );

        $folder = self::value( 'ezstring', 'title', '<text>Folder</text>', 'Folder', 9, array( 77 ), 'folder' );
        self::assertTrue( $anonymizer->anonymize( $folder )->isClearText() );
        $other = self::value( 'ezstring', 'title', '<text>Folder</text>', 'Folder', 9, array( 78 ), 'folder' );
        self::assertFalse( $anonymizer->anonymize( $other )->isClearText() );
    }

    public function testAMistypedKeepRuleKeepsNothing(): void
    {
        $context = new expMcpDatasetContext( 's', array( 'keep' => array( 'article/title' => 'allways' ) ) );

        self::assertFalse( ( new expMcpDatasetAnonymizer( $context ) )->anonymize( self::title( 'X' ) )->isClearText() );
    }

    public function testUsersAreNeverExportedEvenWhenKept(): void
    {
        $context = new expMcpDatasetContext( 's', array( 'keep' => array( 'user/user_account' => 'always' ) ) );
        $value = self::value( 'ezuser', 'user_account', '', 'admin|a@b.de|hash|2|1', 14, array( 15 ), 'user' );
        $result = ( new expMcpDatasetAnonymizer( $context ) )->anonymize( $value );

        self::assertTrue( $result->isDropped() );
        self::assertNull( $result->string() );
        self::assertSame( 'not-exported', $context->notes()[0]['code'] );
        self::assertSame( 'objects/14.json#attributes.user_account', $context->notes()[0]['location'] );
    }

    public function testUnknownDatatypeIsEmptiedAndReported(): void
    {
        $context = new expMcpDatasetContext( 's' );
        $value = self::value( 'ezfancy', 'fancy', '<data-text>private</data-text>', 'private' );
        $result = ( new expMcpDatasetAnonymizer( $context ) )->anonymize( $value );

        self::assertStringNotContainsString( 'private', (string)$result->serialized() );
        self::assertSame( '', $result->string() );
        self::assertSame( 'unknown-datatype', $context->notes()[0]['code'] );
        self::assertStringContainsString( 'ezfancy', $context->notes()[0]['message'] );
    }

    public function testProjectHandlerOverridesAndUnusableHandlersEmpty(): void
    {
        $context = new expMcpDatasetContext( 's', array( 'datatype_handlers' => array(
            'myproject' => 'ExpMcpDatasetAnonConstantHandler',
            'ezstring'  => 'NoSuchHandlerClass',
            'eztext'    => 'ExpMcpDatasetAnonNotAHandler',
        ) ) );
        $anonymizer = new expMcpDatasetAnonymizer( $context );

        self::assertSame( 'PROJECT', $anonymizer->anonymize( self::value( 'myproject', 'p', '', 'x' ) )->string() );
        self::assertSame( '', $anonymizer->anonymize( self::title( 'Secret' ) )->string() );
        self::assertSame( '', $anonymizer->anonymize( self::value( 'eztext', 'body', '<text>Secret</text>', 'Secret' ) )->string() );

        $codes = array_column( $context->notes(), 'code' );
        self::assertSame( array( 'handler-unusable', 'handler-unusable', 'handler-unusable', 'handler-unusable' ), $codes );
    }

    public function testKeepHandlerRegisteredForStringsReportsClearText(): void
    {
        $context = new expMcpDatasetContext( 's', array( 'datatype_handlers' => array( 'ezstring' => 'expMcpDatasetKeepHandler' ) ) );
        $value = self::title( 'Readable' );
        $result = ( new expMcpDatasetAnonymizer( $context ) )->anonymize( $value );

        self::assertSame( $value->serialized(), $result->serialized() );
        self::assertArrayHasKey( 'article/title', $context->clearText() );
    }

    public function testAFailingHandlerEmptiesInsteadOfAborting(): void
    {
        $context = new expMcpDatasetContext( 's' );
        $anonymizer = new expMcpDatasetAnonymizer( $context );
        $anonymizer->register( new ExpMcpDatasetAnonThrowingHandler(), array( 'ezstring' ) );
        $result = $anonymizer->anonymize( self::title( 'Secret' ) );

        self::assertSame( '', $result->string() );
        self::assertSame( 'handler-failed', $context->notes()[0]['code'] );
        self::assertStringNotContainsString( 'Secret', $context->notes()[0]['message'] );
    }

    public function testKeepByDefaultTypesAreClearTextAndSwitchable(): void
    {
        // Kept by default: booleans (selections, countries).
        $kept = new expMcpDatasetContext( 's' );
        ( new expMcpDatasetAnonymizer( $kept ) )->anonymize( self::value( 'ezboolean', 'flag', '<value>1</value>', '1' ) );
        self::assertArrayHasKey( 'article/flag', $kept->clearText() );

        // Numbers are replaced unless KeepTypes[] names them.
        $off = new expMcpDatasetContext( 's' );
        $result = ( new expMcpDatasetAnonymizer( $off ) )->anonymize( self::value( 'ezinteger', 'count', '<value>4711</value>', '4711' ) );
        self::assertSame( array(), $off->clearText() );
        self::assertNotSame( '4711', $result->string() );

        $on = new expMcpDatasetContext( 's', array( 'keep_types' => array( 'ezinteger' ) ) );
        ( new expMcpDatasetAnonymizer( $on ) )->anonymize( self::value( 'ezinteger', 'count', '<value>12</value>', '12' ) );
        self::assertArrayHasKey( 'article/count', $on->clearText() );
    }

    public function testRelationsAreFilteredEvenWhenKept(): void
    {
        $context = new expMcpDatasetContext( 's', array(
            'objects' => array( 10 => 'r10' ),
            'keep'    => array( 'article/related' => 'always' ),
        ) );
        $value = self::value( 'ezobjectrelation', 'related', '<related-object-remote-id>r99</related-object-remote-id>', '99' );
        $result = ( new expMcpDatasetAnonymizer( $context ) )->anonymize( $value );

        self::assertTrue( $result->isClearText() );
        self::assertSame( '', $result->string() );
        self::assertCount( 1, $context->cutRelations() );
    }

    public function testTheContextForwardsToAnAttachedReport(): void
    {
        $context = new expMcpDatasetContext( 's', array( 'keep' => array( 'article/title' => 'always' ) ) );
        $report = new ExpMcpDatasetAnonRecordingReport();
        $context->setReport( $report );
        $anonymizer = new expMcpDatasetAnonymizer( $context );
        $anonymizer->anonymize( self::title( 'Kept' ) );
        $anonymizer->anonymize( self::value( 'ezfancy', 'fancy', '', 'x' ) );

        self::assertSame( array( 'clearTextAttribute', 'article', 'title', 'Keep[article/title]=always' ), $report->calls[0] );
        self::assertSame( 'warn', $report->calls[1][0] );
        self::assertSame( 'unknown-datatype', $report->calls[1][1] );
    }

    public function testDefaultHandlersCoverTheDeclaredDatatypes(): void
    {
        $anonymizer = new expMcpDatasetAnonymizer( new expMcpDatasetContext( 's' ) );
        foreach ( array(
            'ezstring', 'eztext', 'ezxmltext', 'ezrichtext', 'ezemail', 'ezurl', 'ezauthor', 'ezmatrix',
            'ezkeyword', 'eztags', 'ezbinaryfile', 'ezmedia', 'ezimage', 'ezdate', 'ezdatetime', 'ezinteger',
            'ezfloat', 'ezboolean', 'ezselection', 'ezcountry', 'ezisbn', 'ezprice', 'ezobjectrelation',
            'ezobjectrelationlist', 'ezuser', 'ezinisetting', 'ezpackage',
        ) as $datatype )
        {
            self::assertInstanceOf( expMcpDatasetHandler::class, $anonymizer->handlerFor( $datatype ), $datatype );
        }
    }
}
