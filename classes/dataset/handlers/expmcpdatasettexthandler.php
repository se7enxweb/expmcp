<?php
/**
 * ezstring and eztext: the text is replaced by placeholder words of the same
 * length; word count, capitalisation, punctuation and line breaks stay.
 * Addresses and URLs inside the text become `user<n>@example.invalid` and
 * `https://example.invalid/...`.
 *
 * Serialized form: `<ezobject:attribute ...><text>...</text></ezobject:attribute>`;
 * toString() is the same text. Both get the same replacement.
 */
class expMcpDatasetTextHandler extends expMcpDatasetHandlerBase
{
    public function datatypes()
    {
        return array( 'ezstring', 'eztext' );
    }

    public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context )
    {
        $words = $context->words( $value->randomKey() );
        $doc = $this->load( $value->serialized() );
        $element = $doc ? $this->first( $doc->documentElement, 'text' ) : null;
        if ( $doc !== null && $element === null )
        {
            // Not the form this handler knows: nothing of it may pass unread.
            return $this->emptied( $value, 'unparsable-value', 'text element not found, value emptied' );
        }

        $original = $element !== null ? $element->textContent : (string)$value->string();
        $replacement = $context->replaceText( $original, $words );

        $result = $value;
        if ( $doc !== null )
        {
            if ( $element !== null )
            {
                $this->setText( $element, $replacement );
            }
            $result = $result->withSerialized( $this->save( $doc, $value->serialized() ) );
        }
        elseif ( $value->serialized() !== null && trim( $value->serialized() ) !== '' )
        {
            return $this->emptied( $value, 'unparsable-value', 'serialized value could not be parsed and was emptied' );
        }
        if ( $value->string() !== null )
        {
            $result = $result->withString( $value->string() === $original ? $replacement : $context->replaceText( $value->string(), $context->words( $value->randomKey() . '#string' ) ) );
        }

        return $result;
    }
}
