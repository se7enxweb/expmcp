<?php
/**
 * Free text in a class definition of a dataset export.
 *
 * A class definition is structure, not content, and is exported as it is
 * (expMcpDatasetClassCodec) - with one exception: the datatype parameters
 * of a class attribute (data_text1 .. data_text5 and the translated
 * data_text_i18n, `serialized_data_text`) can hold a default value an
 * editor typed, e.g. the default text of an ezstring attribute or the
 * pre- and post-text of an ezidentifier. Those run through the text
 * anonymizer here; the parameters that are structure stay:
 *
 *   - STRUCTURAL: datatypes whose parameters are options, constraints or
 *     settings the class needs to work (selection options, relation class
 *     constraints, matrix columns, date adjustments, country lists, XML
 *     tag presets, tag subtrees, INI setting targets, media types, the
 *     default currency) - kept, field by field or all of them (`*`);
 *   - FREE_TEXT: parameters known to hold an editor's default text -
 *     replaced;
 *   - any other non-empty parameter: replaced, unless it is XML or looks
 *     like an identifier (lower case letters, digits and `_.,;:|/-`, no
 *     white space) or a number; such a value is kept and reported as clear
 *     text, so a datatype unknown here keeps working on the target.
 *
 * The `serialized` form of the attribute (the `<attribute>` element of the
 * class package handler) repeats the parameters in `<datatype-parameters>`;
 * every replaced value is replaced there too, and `serialized-data-text`
 * gets the new serialized_data_text. Comments and processing instructions
 * are removed. A form that cannot be parsed is dropped (null) when anything
 * was replaced: the import then uses the raw row.
 *
 * Kernel-free.
 */
class expMcpDatasetClassAnonymizer
{
    /** Parameter fields that are structure, per datatype (`*`: every field). */
    const STRUCTURAL = array(
        'ezselection'          => array( '*' ),
        'ezobjectrelation'     => array( '*' ),
        'ezobjectrelationlist' => array( '*' ),
        'ezmatrix'             => array( 'data_text5' ),
        'ezdate'               => array( '*' ),
        'ezdatetime'           => array( '*' ),
        'eztime'               => array( '*' ),
        'ezcountry'            => array( '*' ),
        'ezxmltext'            => array( '*' ),
        'ezrichtext'           => array( '*' ),
        'eztags'               => array( '*' ),
        'ezinisetting'         => array( '*' ),
        'ezmedia'              => array( 'data_text1' ),
        'ezmultiprice'         => array( 'data_text1' ),
        'ezpackage'            => array( 'data_text1' ),
        'ezboolean'            => array( '*' ),
        'ezinteger'            => array( '*' ),
        'ezfloat'              => array( '*' ),
        'ezprice'              => array( '*' ),
        'ezimage'              => array( '*' ),
        'ezbinaryfile'         => array( '*' ),
        'ezuser'               => array( '*' ),
        'ezkeyword'            => array( '*' ),
        'ezenum'               => array( '*' ),
    );

    /** Parameter fields known to hold free text, per datatype. */
    const FREE_TEXT = array(
        'ezstring'       => array( 'data_text1' ),
        'ezidentifier'   => array( 'data_text1', 'data_text2' ),
        'ezurl'          => array( 'data_text1' ),
        'ezoption'       => array( 'data_text1' ),
        'ezmultioption'  => array( 'data_text1' ),
        'ezmultioption2' => array( 'data_text1' ),
        'ezmatrix'       => array( 'data_text1' ),
    );

    const FIELDS = array( 'data_text1', 'data_text2', 'data_text3', 'data_text4', 'data_text5' );

    /** @var expMcpDatasetContext */
    private $context;

    /** @var object|null expMcpDatasetReport or compatible */
    private $report;

    /**
     * @param expMcpDatasetContext $context
     * @param object|null          $report expMcpDatasetReport (count(), clearTextAttribute())
     */
    public function __construct( expMcpDatasetContext $context, $report = null )
    {
        $this->context = $context;
        $this->report = is_object( $report ) ? $report : null;
    }

    /**
     * @param array $definition expMcpDatasetClassCodec definition
     * @return array the definition with free-text parameters replaced
     */
    public function anonymize( array $definition )
    {
        $classIdentifier = (string)( $definition['identifier'] ?? '' );
        foreach ( (array)( $definition['attributes'] ?? array() ) as $i => $attribute )
        {
            if ( is_array( $attribute ) )
            {
                $definition['attributes'][$i] = $this->attribute( $classIdentifier, $attribute );
            }
        }

        return $definition;
    }

    /**
     * One class attribute.
     *
     * @param string $classIdentifier
     * @param array  $attribute
     * @return array
     */
    public function attribute( $classIdentifier, array $attribute )
    {
        $datatype = (string)( $attribute['data_type_string'] ?? '' );
        $identifier = (string)( $attribute['identifier'] ?? '' );
        $structural = self::STRUCTURAL[$datatype] ?? array();
        $freeText = self::FREE_TEXT[$datatype] ?? array();
        $replaced = array();

        foreach ( self::FIELDS as $field )
        {
            $value = isset( $attribute[$field] ) ? (string)$attribute[$field] : '';
            if ( trim( $value ) === '' || in_array( '*', $structural, true ) || in_array( $field, $structural, true ) )
            {
                continue;
            }
            if ( !in_array( $field, $freeText, true ) && self::looksStructural( $value ) )
            {
                $this->clearText( $classIdentifier, $identifier, $field );
                continue;
            }
            $new = $this->replace( $value, $classIdentifier . '/' . $identifier . '/' . $field );
            $replaced[$value] = $new;
            $attribute[$field] = $new;
            $this->count();
        }

        $serializedText = isset( $attribute['serialized_data_text'] ) ? (string)$attribute['serialized_data_text'] : '';
        $newSerializedText = $serializedText;
        if ( trim( $serializedText ) !== '' && !in_array( '*', $structural, true ) )
        {
            $newSerializedText = $this->i18n( $serializedText, $classIdentifier . '/' . $identifier . '/i18n', $replaced );
            $attribute['serialized_data_text'] = $newSerializedText;
        }

        if ( isset( $attribute['serialized'] ) && is_string( $attribute['serialized'] ) && $attribute['serialized'] !== '' )
        {
            $attribute['serialized'] = $this->patchSerialized( $attribute['serialized'], $replaced, $serializedText, $newSerializedText );
        }

        return $attribute;
    }

    /**
     * Whether a parameter of a datatype unknown here is structure: XML, a
     * number, or an identifier-like token list.
     */
    public static function looksStructural( $value )
    {
        $value = trim( (string)$value );

        return $value === '' || $value[0] === '<' || is_numeric( $value ) || (bool)preg_match( '#^[a-z0-9_.,;:|/-]+$#', $value );
    }

    private function replace( $value, $key )
    {
        return $this->context->replaceText( (string)$value, $this->context->words( 'class/' . $key ) );
    }

    /**
     * The translated data text (a serialized array locale => text plus
     * "always-available" => locale). Every text replaced; anything that is
     * not such an array is emptied.
     *
     * @param array $replaced receives original => replacement
     */
    private function i18n( $serialized, $key, array &$replaced )
    {
        $list = @unserialize( $serialized, array( 'allowed_classes' => false ) );
        if ( !is_array( $list ) )
        {
            $this->count();

            return '';
        }
        foreach ( $list as $locale => $text )
        {
            if ( (string)$locale === 'always-available' || !is_string( $text ) || trim( $text ) === '' )
            {
                continue;
            }
            $new = $this->replace( $text, $key . '/' . $locale );
            $replaced[$text] = $new;
            $list[$locale] = $new;
            $this->count();
        }

        return serialize( $list );
    }

    /**
     * The `<attribute>` element with the same replacements: text nodes and
     * attribute values equal to a replaced value, or (for values of four
     * characters and more) containing it.
     */
    private function patchSerialized( $xml, array $replaced, $oldSerializedText, $newSerializedText )
    {
        $doc = new DOMDocument( '1.0', 'utf-8' );
        $previous = libxml_use_internal_errors( true );
        $ok = $doc->loadXML( (string)$xml, LIBXML_NONET );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        if ( !$ok || !$doc->documentElement )
        {
            return $replaced === array() && $oldSerializedText === $newSerializedText ? $xml : null;
        }
        expMcpDatasetHandlerBase::stripCommentsAndPis( $doc );
        uksort( $replaced, static function ( $a, $b ) { return strlen( (string)$b ) <=> strlen( (string)$a ); } );
        $xpath = new DOMXPath( $doc );
        foreach ( iterator_to_array( $xpath->query( '//serialized-data-text/text()' ) ) as $node )
        {
            $node->nodeValue = $newSerializedText;
        }
        // The datatype's own parameters only: names and descriptions are
        // serialized PHP strings and stay as they are.
        foreach ( iterator_to_array( $xpath->query( '//datatype-parameters//text() | //datatype-parameters//@*' ) ) as $node )
        {
            $value = (string)$node->nodeValue;
            $new = $this->patchValue( $value, $replaced );
            if ( $new === $value )
            {
                continue;
            }
            if ( $node instanceof DOMAttr )
            {
                $node->ownerElement->setAttribute( $node->nodeName, $new );
            }
            else
            {
                $node->nodeValue = $new;
            }
        }

        return (string)$doc->saveXML( $doc->documentElement );
    }

    private function patchValue( $value, array $replaced )
    {
        foreach ( $replaced as $old => $new )
        {
            $old = (string)$old;
            if ( trim( $value ) === trim( $old ) )
            {
                return (string)$new;
            }
        }
        foreach ( $replaced as $old => $new )
        {
            $old = (string)$old;
            if ( mb_strlen( $old, 'UTF-8' ) >= 4 && strpos( $value, $old ) !== false )
            {
                $value = str_replace( $old, (string)$new, $value );
            }
        }

        return $value;
    }

    private function count()
    {
        if ( $this->report !== null && method_exists( $this->report, 'count' ) )
        {
            $this->report->count( 'class_parameters_replaced' );
        }
    }

    private function clearText( $classIdentifier, $identifier, $field )
    {
        if ( $this->report !== null && method_exists( $this->report, 'clearTextAttribute' ) )
        {
            $this->report->clearTextAttribute( 'class_' . $classIdentifier, $identifier . '.' . $field, 'datatype parameter kept (looks like structure)' );
        }
    }
}
