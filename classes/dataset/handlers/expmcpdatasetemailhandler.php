<?php
/**
 * ezemail: every address becomes `user<n>@example.invalid`; the same
 * address gets the same number throughout the dataset.
 *
 * Serialized form: `<email>...</email>`; toString() is the address.
 */
class expMcpDatasetEmailHandler extends expMcpDatasetHandlerBase
{
    public function datatypes()
    {
        return array( 'ezemail' );
    }

    public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context )
    {
        $result = $value;
        $doc = $this->load( $value->serialized() );
        if ( $doc !== null )
        {
            foreach ( $this->elements( $doc->documentElement, 'email' ) as $element )
            {
                $this->setText( $element, $context->placeholderEmail( $element->textContent ) );
            }
            $result = $result->withSerialized( $this->save( $doc, $value->serialized() ) );
        }
        elseif ( $value->serialized() !== null && trim( $value->serialized() ) !== '' )
        {
            return $this->emptied( $value, 'unparsable-value', 'serialized value could not be parsed and was emptied' );
        }
        if ( $value->string() !== null )
        {
            $result = $result->withString( $context->placeholderEmail( $value->string() ) );
        }

        return $result;
    }
}
