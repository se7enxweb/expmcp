<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/support/DatasetStubsExport.php';

/**
 * The portable class definition: raw rows normalised, no source
 * user ids, both forms per attribute, validation, and the values the
 * import hands to the kernel.
 */
final class ExpMcpDatasetClassCodecTest extends TestCase
{
    private static function definition(): array
    {
        return expMcpDatasetClassCodec::fromRows(
            array( 'id' => '50', 'identifier' => 'report', 'remote_id' => 'r-50', 'contentobject_name' => '<title>',
                   'is_container' => '1', 'creator_id' => 99, 'modifier_id' => 98, 'serialized_name_list' => 'a:0:{}', 'unknown' => 'x' ),
            array(
                array( 'id' => '402', 'identifier' => 'body', 'data_type_string' => 'ezxmltext', 'placement' => '2', 'data_int1' => '10', 'data_float1' => '1.5', 'data_text1' => null ),
                array( 'id' => '401', 'identifier' => 'title', 'data_type_string' => 'ezstring', 'placement' => '1', 'is_required' => '1', 'data_text1' => 'Default' ),
            ),
            array( array( 'id' => 3, 'name' => 'Media' ), array( 'id' => 1, 'name' => 'Content' ) ),
            array( 401 => '<attribute datatype="ezstring"><identifier>title</identifier><datatype-parameters/></attribute>' ),
            array( 'ger-DE' => 'Bericht', 'eng-GB' => 'Report' )
        );
    }

    public function testFromRowsNormalisesTypesAndOrder(): void
    {
        $def = self::definition();

        $this->assertSame( 1, $def['format'] );
        $this->assertSame( 50, $def['id'] );
        $this->assertSame( 1, $def['is_container'] );
        $this->assertSame( 0, $def['version'] );
        $this->assertSame( 0, $def['creator_id'], 'no source user id' );
        $this->assertSame( 0, $def['modifier_id'] );
        $this->assertArrayNotHasKey( 'unknown', $def );
        $this->assertSame( array( 'eng-GB' => 'Report', 'ger-DE' => 'Bericht' ), $def['names'] );
        $this->assertSame( array( 1, 3 ), array_column( $def['groups'], 'id' ) );
        $this->assertSame( array( 'title', 'body' ), array_column( $def['attributes'], 'identifier' ), 'placement order' );
        $body = $def['attributes'][1];
        $this->assertSame( 10, $body['data_int1'] );
        $this->assertSame( 1.5, $body['data_float1'] );
        $this->assertSame( '', $body['data_text1'] );
        $this->assertNull( $body['serialized'] );
        $this->assertStringContainsString( '<identifier>title</identifier>', $def['attributes'][0]['serialized'] );
        foreach ( expMcpDatasetClassCodec::ATTRIBUTE_FIELDS as $field )
        {
            $this->assertArrayHasKey( $field, $body, "raw field {$field}" );
        }
    }

    public function testValidDefinitionHasNoErrors(): void
    {
        $this->assertSame( array(), expMcpDatasetClassCodec::validate( self::definition() ) );
    }

    public function testValidateNamesEveryProblem(): void
    {
        $def = self::definition();
        $def['identifier'] = 'Bad Name';
        $def['attributes'][] = array( 'identifier' => 'title', 'data_type_string' => 'ezstring' );
        $def['attributes'][] = array( 'identifier' => 'x', 'data_type_string' => '' );
        $def['attributes'][] = array( 'identifier' => 'y', 'data_type_string' => 'ezstring', 'serialized' => '<not-an-attribute/>' );
        $errors = implode( "\n", expMcpDatasetClassCodec::validate( $def ) );

        $this->assertStringContainsString( 'identifier must be', $errors );
        $this->assertStringContainsString( 'title is listed twice', $errors );
        $this->assertStringContainsString( 'x: data_type_string is missing', $errors );
        $this->assertStringContainsString( 'y: serialized is not an <attribute> element', $errors );
        $this->assertStringContainsString( 'attributes must be a list', implode( ' ', expMcpDatasetClassCodec::validate( array( 'identifier' => 'a' ) ) ) );
    }

    public function testClassValuesForTheKernelCreate(): void
    {
        $values = expMcpDatasetClassCodec::classValues( self::definition() );

        $this->assertSame( 0, $values['version'] );
        $this->assertArrayNotHasKey( 'id', $values, 'the caller decides the id' );
        $this->assertSame( 'report', $values['identifier'] );
        $this->assertSame( '<title>', $values['contentobject_name'] );
    }

    public function testAttributeValuesKeepRawFieldsButNotIdAndDatatype(): void
    {
        $values = expMcpDatasetClassCodec::attributeValues( self::definition()['attributes'][0] );

        $this->assertArrayNotHasKey( 'id', $values );
        $this->assertArrayNotHasKey( 'data_type_string', $values );
        $this->assertSame( 'Default', $values['data_text1'] );
        $this->assertSame( 1, $values['is_required'] );
        $this->assertTrue( expMcpDatasetClassCodec::hasRawFields( self::definition()['attributes'][0] ) );
        $this->assertFalse( expMcpDatasetClassCodec::hasRawFields( array( 'identifier' => 'a', 'serialized' => '<attribute/>' ) ) );
    }

    public function testDefinitionRoundTripsThroughJson(): void
    {
        $def = self::definition();
        $again = json_decode( json_encode( $def ), true );

        $this->assertSame( array(), expMcpDatasetClassCodec::validate( $again ) );
        $this->assertSame( expMcpDatasetClassCodec::attributeValues( $def['attributes'][1] ), expMcpDatasetClassCodec::attributeValues( $again['attributes'][1] ) );
    }

    public function testLoadAttributeElement(): void
    {
        $this->assertNotNull( expMcpDatasetClassCodec::loadAttributeElement( '<attribute datatype="ezstring"/>' ) );
        $this->assertNull( expMcpDatasetClassCodec::loadAttributeElement( '' ) );
        $this->assertNull( expMcpDatasetClassCodec::loadAttributeElement( '<attribute' ) );
        $this->assertNull( expMcpDatasetClassCodec::loadAttributeElement( '<other/>' ) );
    }
}
