<?php
/**
 * ezauthor: every author gets an invented name and a placeholder address
 * (`user<n>@example.invalid`, the same address the same number).
 *
 * Serialized form (ezauthor.php xmlString()): `<ezauthor><authors><author
 * id=".." name=".." email=".."/>...</authors></ezauthor>`. toString() is
 * "name|email|id" per author, joined with "&", both escaped like
 * eZStringUtils::implodeStr().
 */
class expMcpDatasetAuthorHandler extends expMcpDatasetHandlerBase
{
    public function datatypes()
    {
        return array( 'ezauthor' );
    }

    public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context )
    {
        $result = $value;
        $doc = $this->load( $value->serialized() );
        if ( $doc !== null )
        {
            foreach ( $this->elements( $doc->documentElement, 'author' ) as $author )
            {
                $author->setAttribute( 'name', $this->nameFor( $author->getAttribute( 'name' ), $context ) );
                $author->setAttribute( 'email', $context->placeholderEmail( $author->getAttribute( 'email' ) ) );
            }
            $result = $result->withSerialized( $this->save( $doc, $value->serialized() ) );
        }
        elseif ( $value->serialized() !== null && trim( $value->serialized() ) !== '' )
        {
            return $this->emptied( $value, 'unparsable-value', 'serialized value could not be parsed and was emptied' );
        }

        if ( $value->string() !== null && $value->string() !== '' )
        {
            $rows = array();
            foreach ( self::explodeStr( $value->string(), '&' ) as $i => $row )
            {
                $fields = self::explodeStr( $row, '|' );
                $fields[0] = $this->nameFor( $fields[0], $context );
                if ( isset( $fields[1] ) )
                {
                    $fields[1] = $context->placeholderEmail( $fields[1] );
                }
                $rows[] = self::implodeStr( $fields, '|' );
            }
            $result = $result->withString( self::implodeStr( $rows, '&' ) );
        }

        return $result;
    }

    /**
     * The same original name gets the same invented name in the whole run
     * (numbered in order of appearance, never derived from the name).
     */
    private function nameFor( $name, expMcpDatasetContext $context )
    {
        return $context->placeholderName( (string)$name );
    }
}
