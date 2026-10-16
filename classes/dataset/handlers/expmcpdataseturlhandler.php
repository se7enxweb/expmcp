<?php
/**
 * ezurl: the URL becomes `https://example.invalid/link-<n>` unless its host
 * is covered by `[Anonymize] KeepLinkDomain[]`; `mailto:` targets become
 * placeholder addresses; the link text is replaced by placeholder words.
 *
 * Serialized form (ezurltype.php): `<url original-url-md5=".." is-valid=".."
 * last-checked=".." created=".." modified="..">urlencoded URL</url>` and an
 * optional `<text>`. `original-url-md5` is recomputed for the new URL.
 * toString() is "url|text" (text optional, not escaped).
 */
class expMcpDatasetUrlHandler extends expMcpDatasetHandlerBase
{
    public function datatypes()
    {
        return array( 'ezurl' );
    }

    public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context )
    {
        $words = $context->words( $value->randomKey() );
        $result = $value;
        $doc = $this->load( $value->serialized() );
        if ( $doc !== null )
        {
            foreach ( $this->elements( $doc->documentElement, 'url' ) as $element )
            {
                $url = $context->placeholderUrl( urldecode( $element->textContent ) );
                $this->setText( $element, urlencode( $url ) );
                if ( $element->hasAttribute( 'original-url-md5' ) )
                {
                    $element->setAttribute( 'original-url-md5', md5( $url ) );
                }
            }
            foreach ( $this->elements( $doc->documentElement, 'text' ) as $element )
            {
                $this->setText( $element, $context->replaceText( $element->textContent, $words ) );
            }
            $result = $result->withSerialized( $this->save( $doc, $value->serialized() ) );
        }
        elseif ( $value->serialized() !== null && trim( $value->serialized() ) !== '' )
        {
            return $this->emptied( $value, 'unparsable-value', 'serialized value could not be parsed and was emptied' );
        }

        if ( $value->string() !== null && $value->string() !== '' )
        {
            $parts = explode( '|', $value->string(), 2 );
            $string = $context->placeholderUrl( $parts[0] );
            if ( isset( $parts[1] ) && $parts[1] !== '' )
            {
                $string .= '|' . $context->replaceText( $parts[1], $context->words( $value->randomKey() . '#string' ) );
            }
            $result = $result->withString( $string );
        }

        return $result;
    }
}
