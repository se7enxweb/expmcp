<?php
/**
 * Shared helpers for the built-in anonymization handlers: loading and
 * saving the serialized `<ezobject:attribute>` element, emptying a value
 * generically, and the escaped `|`/`&` lists of toString().
 *
 * Kernel-free.
 */
abstract class expMcpDatasetHandlerBase implements expMcpDatasetHandler
{
    /** Namespace of the ezremote:* attributes on the attribute element. */
    const NS_EZREMOTE = 'http://ez.no/ezobject';

    /**
     * Parse a serialized value. Network access and DTD loading are off.
     *
     * @param string|null $xml
     * @return DOMDocument|null null for empty or unparsable input
     */
    protected function load( $xml )
    {
        if ( $xml === null || trim( (string)$xml ) === '' )
        {
            return null;
        }
        $previous = libxml_use_internal_errors( true );
        $doc = new DOMDocument( '1.0', 'utf-8' );
        $ok = $doc->loadXML( (string)$xml, LIBXML_NONET );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );

        return ( $ok && $doc->documentElement ) ? $doc : null;
    }

    /**
     * Serialize back in the form the input had: with an XML declaration
     * only when the input started with one.
     *
     * Comments and processing instructions are removed first, in the whole
     * document: no handler looks into them, so whatever an editor or an
     * import left there (a name, an address, a note) would otherwise pass
     * every handler unchanged.
     *
     * @param DOMDocument $doc
     * @param string      $original
     * @return string
     */
    protected function save( DOMDocument $doc, $original )
    {
        self::stripCommentsAndPis( $doc );
        if ( strncmp( ltrim( (string)$original ), '<?xml', 5 ) === 0 )
        {
            return (string)$doc->saveXML();
        }

        return (string)$doc->saveXML( $doc->documentElement );
    }

    /**
     * Removes every comment and processing instruction of a document.
     *
     * @param DOMDocument $doc
     * @return int how many were removed
     */
    public static function stripCommentsAndPis( DOMDocument $doc )
    {
        $xpath = new DOMXPath( $doc );
        $removed = 0;
        foreach ( iterator_to_array( $xpath->query( '//comment() | //processing-instruction()' ) ) as $node )
        {
            if ( $node->parentNode )
            {
                $node->parentNode->removeChild( $node );
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Direct and indirect child elements with this local name.
     *
     * @param DOMElement $root
     * @param string     $localName
     * @return DOMElement[]
     */
    protected function elements( DOMElement $root, $localName )
    {
        $out = array();
        foreach ( $root->getElementsByTagName( '*' ) as $element )
        {
            if ( $element->localName === $localName )
            {
                $out[] = $element;
            }
        }

        return $out;
    }

    /**
     * The first element with this local name, or null.
     *
     * @param DOMElement $root
     * @param string     $localName
     * @return DOMElement|null
     */
    protected function first( DOMElement $root, $localName )
    {
        $all = $this->elements( $root, $localName );

        return $all ? $all[0] : null;
    }

    /**
     * Replace the text content of an element.
     *
     * @param DOMElement $element
     * @param string     $text
     */
    protected function setText( DOMElement $element, $text )
    {
        while ( $element->firstChild )
        {
            $element->removeChild( $element->firstChild );
        }
        if ( (string)$text !== '' )
        {
            $element->appendChild( $element->ownerDocument->createTextNode( (string)$text ) );
        }
    }

    /**
     * Empty a value without knowing its datatype: every text node cleared,
     * every attribute of the inner elements removed, the attribute element
     * keeps only its identity (ezremote:*, name, type). Element names stay,
     * because the kernel's default unserialize reads data-int/data-float/
     * data-text by name and fails on a missing one.
     *
     * @param expMcpDatasetValue $value
     * @param string             $code
     * @param string             $message fixed wording
     * @return expMcpDatasetValue
     */
    protected function emptied( expMcpDatasetValue $value, $code, $message )
    {
        $serialized = $value->serialized();
        $doc = $this->load( $serialized );
        if ( $doc !== null )
        {
            $root = $doc->documentElement;
            foreach ( iterator_to_array( $root->attributes ) as $attribute )
            {
                if ( $attribute->namespaceURI === self::NS_EZREMOTE || in_array( $attribute->nodeName, array( 'name', 'type' ), true ) )
                {
                    continue;
                }
                $root->removeAttributeNode( $attribute );
            }
            $xpath = new DOMXPath( $doc );
            foreach ( iterator_to_array( $xpath->query( '//text()' ) ) as $text )
            {
                $text->parentNode->removeChild( $text );
            }
            foreach ( iterator_to_array( $root->getElementsByTagName( '*' ) ) as $element )
            {
                foreach ( iterator_to_array( $element->attributes ) as $attribute )
                {
                    $element->removeAttributeNode( $attribute );
                }
            }
            $serialized = $this->save( $doc, $serialized );
        }
        elseif ( $serialized !== null && trim( $serialized ) !== '' )
        {
            $serialized = null;
        }

        return $value
            ->withSerialized( $serialized )
            ->withString( $value->string() === null ? null : '' )
            ->withFiles( array() )
            ->withNote( 'warning', $code, $message );
    }

    /**
     * eZStringUtils::explodeStr() without the kernel, with the same
     * semantics: split at a delimiter not preceded by an odd number of
     * backslashes, then unescape "\<delimiter>" and "\\" only. Nested lists
     * (ezauthor, ezmatrix) therefore split outer first, inner second.
     *
     * @param string $text
     * @param string $delimiter one character
     * @return string[]
     */
    protected static function explodeStr( $text, $delimiter )
    {
        $str = (string)$text;
        $offset = 0;
        $out = array();
        while ( ( $pos = strpos( $str, $delimiter, $offset ) ) !== false )
        {
            $part = substr( $str, 0, $pos );
            if ( preg_match( '/(\\\\+)$/', $part, $m ) && strlen( $m[0] ) % 2 !== 0 )
            {
                $offset = $pos + 1;
                continue;
            }
            $out[] = str_replace( '\\\\', '\\', str_replace( '\\' . $delimiter, $delimiter, $part ) );
            $str = substr( $str, $pos + 1 );
            $offset = 0;
        }
        $out[] = str_replace( '\\\\', '\\', str_replace( '\\' . $delimiter, $delimiter, $str ) );

        return $out;
    }

    /**
     * eZStringUtils::implodeStr() without the kernel.
     *
     * @param string[] $values
     * @param string   $delimiter
     * @return string
     */
    protected static function implodeStr( array $values, $delimiter )
    {
        foreach ( $values as $key => $value )
        {
            $values[$key] = str_replace( $delimiter, '\\' . $delimiter, str_replace( '\\', '\\\\', (string)$value ) );
        }

        return implode( $delimiter, $values );
    }
}
