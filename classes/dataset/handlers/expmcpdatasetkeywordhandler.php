<?php
/**
 * ezkeyword and eztags: every keyword is replaced by neutral placeholder
 * words of about the same length. The same keyword gets the same
 * replacement throughout the dataset, so tag clouds and keyword relations
 * keep their shape.
 *
 * ezkeyword: `<keyword-string>a, b, c</keyword-string>`; toString() the same
 * string.
 * eztags (extension/eztags): `<id-string>`, `<keyword-string>`,
 * `<parent-string>`, `<locale-string>`, each "|#"-separated; toString() is
 * the four joined with "|#". Only the keywords are replaced; ids, parents
 * and locales stay so the tag structure survives.
 */
class expMcpDatasetKeywordHandler extends expMcpDatasetHandlerBase
{
    public function datatypes()
    {
        return array( 'ezkeyword', 'eztags' );
    }

    public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context )
    {
        $isTags = $value->datatype() === 'eztags';
        $result = $value;
        $doc = $this->load( $value->serialized() );
        if ( $doc !== null )
        {
            foreach ( $this->elements( $doc->documentElement, 'keyword-string' ) as $element )
            {
                $this->setText( $element, $isTags
                    ? $this->replaceList( $element->textContent, '|#', $context )
                    : $this->replaceList( $element->textContent, ',', $context ) );
            }
            $result = $result->withSerialized( $this->save( $doc, $value->serialized() ) );
        }
        elseif ( $value->serialized() !== null && trim( $value->serialized() ) !== '' )
        {
            return $this->emptied( $value, 'unparsable-value', 'serialized value could not be parsed and was emptied' );
        }

        if ( $value->string() !== null && $value->string() !== '' )
        {
            if ( $isTags )
            {
                // id_string|#keyword_string|#parent_string|#locale_string, where
                // each part is itself "|#"-separated: the parts are only
                // distinguishable by the number of tags.
                $all = explode( '|#', $value->string() );
                $n = (int)( count( $all ) / 4 );
                if ( $n > 0 && count( $all ) === 4 * $n )
                {
                    for ( $i = $n; $i < 2 * $n; $i++ )
                    {
                        $all[$i] = $this->keyword( $all[$i], $context );
                    }
                    $result = $result->withString( implode( '|#', $all ) );
                }
                else
                {
                    $result = $result->withString( '' )
                        ->withNote( 'warning', 'unparsable-value', 'eztags string value has an unexpected form and was emptied' );
                }
            }
            else
            {
                $result = $result->withString( $this->replaceList( $value->string(), ',', $context ) );
            }
        }

        return $result;
    }

    private function replaceList( $text, $separator, expMcpDatasetContext $context )
    {
        if ( trim( (string)$text ) === '' )
        {
            return (string)$text;
        }
        $out = array();
        foreach ( explode( $separator, (string)$text ) as $keyword )
        {
            $leading = $separator === ',' && strlen( $keyword ) && $keyword[0] === ' ' ? ' ' : '';
            $out[] = $leading . $this->keyword( $keyword, $context );
        }

        return implode( $separator, $out );
    }

    private function keyword( $keyword, expMcpDatasetContext $context )
    {
        return $context->placeholderKeyword( (string)$keyword );
    }
}
