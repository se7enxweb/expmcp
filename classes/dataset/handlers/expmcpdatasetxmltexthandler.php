<?php
/**
 * ezxmltext (and ezrichtext where installed): the structure stays, the text
 * goes.
 *
 * Every element and every structural attribute is kept: sections, headers,
 * paragraphs, lists, tables (with their xhtml:/custom: layout attributes),
 * custom tags, literals, anchors, links and embeds. Only text is replaced:
 * text nodes word by word (same length, capitalisation, punctuation), and
 * text-bearing attributes (`title`, `alt`, custom-tag attributes such as
 * captions and summaries).
 *
 * **Links and embeds** (ezxmltexttype.php serializeContentObjectAttribute):
 *
 *   - `<link href="...">` (external; ezurl ids are already resolved to the
 *     URL text): `https://example.invalid/link-<n>` unless the host is in
 *     `KeepLinkDomain[]`; `mailto:` to a placeholder address.
 *   - `<link object_remote_id|node_remote_id="...">`, `<embed ...>`,
 *     `<embed-inline ...>`, `<object ...>`: kept when the target is in the
 *     dataset. Otherwise a link is dissolved into its text and an embed is
 *     removed, each recorded as a cut relation.
 *   - Raw internal XML (the toString() value, or a serializer that hands
 *     over data_text) carries `object_id`, `node_id` and `url_id`; ids are
 *     checked against the dataset the same way, `url_id` is resolved through
 *     the context's `urls` setting or the link is dissolved.
 *   - Anchors (`<anchor name>`, `anchor_name`, `href="#..."`, and the
 *     `xml:id` of ezrichtext, which `xlink:href="#..."` points to) get
 *     `anchor-<n>`, consistently in the whole dataset.
 *   - A kept `object_remote_id`/`node_remote_id` is written in the context's
 *     public form (a remote id the kernel did not generate becomes the
 *     run's pseudonym, the same as in the object documents).
 *   - ezrichtext (DocBook): `xlink:href="ezcontent://<id>"`,
 *     `"ezlocation://<id>"` are checked against the dataset, other hrefs are
 *     mapped like links; `ezembed*` elements are removed when the target is
 *     missing.
 *   - `<literal>` holds raw markup as text: tag and attribute names stay,
 *     quoted attribute values and the text between tags are replaced.
 */
class expMcpDatasetXmlTextHandler extends expMcpDatasetHandlerBase
{
    const NS_CUSTOM = 'http://ez.no/namespaces/ezpublish3/custom/';
    const NS_IMAGE  = 'http://ez.no/namespaces/ezpublish3/image/';
    const NS_XLINK  = 'http://www.w3.org/1999/xlink';
    const NS_XML    = 'http://www.w3.org/XML/1998/namespace';

    /** Elements that point at content and are removed (not dissolved) when the target is missing. */
    const EMBEDS = array( 'embed', 'embed-inline', 'object', 'ezembed', 'ezembedinline' );

    /** Attributes, in any namespace, that carry readable text. */
    const TEXT_ATTRIBUTES = array( 'title', 'alt', 'caption', 'summary', 'alternative-text', 'alternative_text' );

    /** Custom-namespace attributes that carry layout, not text. */
    const STRUCTURAL_CUSTOM = array(
        'offset', 'limit', 'align', 'valign', 'class', 'view', 'size', 'width', 'height',
        'colspan', 'rowspan', 'border', 'target', 'style', 'float', 'position', 'type',
    );

    /**
     * Attributes, in any namespace except the custom one, that carry
     * structure and are kept as they are. Every other attribute holding
     * letters or longer digit runs is treated as text and replaced: the
     * handler keeps what it knows to be structure, not what it does not know
     * to be text. The link and embed references in this list were already
     * rewritten or checked by the link pass.
     */
    const STRUCTURAL_ATTRIBUTES = array(
        // references, handled by the link pass
        'href', 'url', 'url_id', 'object_id', 'node_id', 'object_remote_id', 'node_remote_id',
        // layout
        'class', 'align', 'valign', 'textalign', 'level', 'view', 'size', 'width', 'height', 'colspan',
        'rowspan', 'border', 'target', 'show_path', 'version', 'type', 'offset', 'limit', 'float',
        'position', 'style', 'scope', 'start', 'numeration',
    );

    /** Elements whose name/key attribute is an identifier (a custom tag, a template parameter). */
    const IDENTIFIER_ELEMENTS = array( 'custom', 'eztemplate', 'eztemplateinline', 'ezvalue', 'ezconfig' );

    public function datatypes()
    {
        return array( 'ezxmltext', 'ezrichtext' );
    }

    public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context )
    {
        $result = $value;
        $serialized = $value->serialized();
        if ( $serialized !== null && trim( $serialized ) !== '' )
        {
            $doc = $this->load( $serialized );
            if ( $doc === null )
            {
                return $this->emptied( $value, 'unparsable-value', 'XML text could not be parsed and was emptied' );
            }
            $this->process( $doc, $value, $context, $context->words( $value->randomKey() ), true );
            $result = $result->withSerialized( $this->save( $doc, $serialized ) );
        }

        $string = $value->string();
        if ( $string !== null && trim( $string ) !== '' )
        {
            $doc = ltrim( $string )[0] === '<' ? $this->load( $string ) : null;
            if ( $doc !== null )
            {
                // Same document as the serialized one: cuts are already recorded.
                $this->process( $doc, $value, $context, $context->words( $value->randomKey() . '#string' ), $serialized === null || trim( $serialized ) === '' );
                $result = $result->withString( $this->save( $doc, $string ) );
            }
            else
            {
                $result = $result->withString( $context->replaceText( $string, $context->words( $value->randomKey() . '#string' ) ) );
            }
        }

        return $result;
    }

    /**
     * @param DOMDocument          $doc
     * @param expMcpDatasetValue   $value
     * @param expMcpDatasetContext $context
     * @param expMcpDatasetWords   $words
     * @param bool                 $recordCuts
     */
    private function process( DOMDocument $doc, expMcpDatasetValue $value, expMcpDatasetContext $context, expMcpDatasetWords $words, $recordCuts )
    {
        $elements = iterator_to_array( $doc->getElementsByTagName( '*' ) );

        // 1. Links and embeds: keep, map, dissolve or remove.
        foreach ( $elements as $element )
        {
            if ( !$element->parentNode )
            {
                continue;
            }
            $name = $element->localName;
            $target = $this->target( $element, $context );
            if ( $target !== null )
            {
                if ( !$target['inside'] )
                {
                    if ( $recordCuts )
                    {
                        $context->cutRelation( $value->objectId(), $target['object_id'], $target['reason'] );
                    }
                    if ( in_array( $name, self::EMBEDS, true ) )
                    {
                        $element->parentNode->removeChild( $element );
                    }
                    else
                    {
                        $this->dissolve( $element );
                    }
                    continue;
                }
                if ( $target['href'] !== null )
                {
                    $this->setHref( $element, $target['href'] );
                }
                if ( $element->hasAttribute( 'object_remote_id' ) )
                {
                    $element->setAttribute( 'object_remote_id', $context->publicRemoteId( 'object', $element->getAttribute( 'object_remote_id' ) ) );
                }
                if ( $element->hasAttribute( 'node_remote_id' ) )
                {
                    $element->setAttribute( 'node_remote_id', $context->publicRemoteId( 'node', $element->getAttribute( 'node_remote_id' ) ) );
                }
            }
            $this->mapAttributes( $element, $context, $words );
        }

        // 2. Text nodes, in document order.
        $xpath = new DOMXPath( $doc );
        foreach ( iterator_to_array( $xpath->query( '//text()' ) ) as $text )
        {
            if ( trim( $text->nodeValue ) === '' )
            {
                continue;
            }
            $text->nodeValue = ( $text->parentNode && $text->parentNode->localName === 'literal' )
                ? $this->replaceMarkup( $text->nodeValue, $context, $words )
                : $context->replaceText( $text->nodeValue, $words );
        }
    }

    /**
     * Text of a `<literal>` (raw HTML as text): tag and attribute names stay
     * so the markup still renders, quoted attribute values and the text
     * between tags are replaced.
     */
    private function replaceMarkup( $text, expMcpDatasetContext $context, expMcpDatasetWords $words )
    {
        $out = '';
        foreach ( preg_split( '/(<[^<>]*>)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE ) as $i => $part )
        {
            if ( $i % 2 === 0 )
            {
                $out .= $context->replaceText( $part, $words );
                continue;
            }
            $out .= preg_replace_callback( '/(=\s*)(["\'])(.*?)\2/s', function ( $m ) use ( $context, $words )
            {
                return $m[1] . $m[2] . $this->textAttribute( $m[3], $context, $words ) . $m[2];
            }, $part );
        }

        return $out;
    }

    /**
     * Where an element points, if anywhere.
     *
     * @return array|null array( inside => bool, object_id => int, reason => string, href => string|null new href )
     */
    private function target( DOMElement $element, expMcpDatasetContext $context )
    {
        $name = $element->localName;
        $isObjectElement = $name === 'object';

        if ( $element->hasAttribute( 'object_remote_id' ) )
        {
            $inside = $context->hasObjectRemoteId( $element->getAttribute( 'object_remote_id' ) );

            return array( 'inside' => $inside, 'object_id' => 0, 'reason' => 'link or embed target not in dataset', 'href' => null );
        }
        if ( $element->hasAttribute( 'node_remote_id' ) )
        {
            $inside = $context->hasNodeRemoteId( $element->getAttribute( 'node_remote_id' ) );

            return array( 'inside' => $inside, 'object_id' => 0, 'reason' => 'link or embed target not in dataset', 'href' => null );
        }
        $objectAttribute = $isObjectElement ? 'id' : 'object_id';
        if ( $element->hasAttribute( $objectAttribute ) && in_array( $name, array_merge( array( 'link' ), self::EMBEDS ), true ) )
        {
            $id = (int)$element->getAttribute( $objectAttribute );

            return array( 'inside' => $context->hasObjectId( $id ), 'object_id' => $id, 'reason' => 'link or embed target not in dataset', 'href' => null );
        }
        if ( $element->hasAttribute( 'node_id' ) && in_array( $name, array_merge( array( 'link' ), self::EMBEDS ), true ) )
        {
            return array( 'inside' => $context->hasNodeId( (int)$element->getAttribute( 'node_id' ) ), 'object_id' => 0, 'reason' => 'link or embed target not in dataset', 'href' => null );
        }
        if ( $name === 'link' && $element->hasAttribute( 'url_id' ) )
        {
            $urls = (array)$context->setting( 'urls', array() );
            $id = (int)$element->getAttribute( 'url_id' );
            if ( !isset( $urls[$id] ) )
            {
                return array( 'inside' => false, 'object_id' => 0, 'reason' => 'link URL not resolvable', 'href' => null );
            }
            $element->removeAttribute( 'url_id' );

            return array( 'inside' => true, 'object_id' => 0, 'reason' => '', 'href' => $this->mapHref( (string)$urls[$id], $context ) );
        }

        $href = $this->href( $element );
        if ( $href === null )
        {
            return null;
        }
        if ( preg_match( '#^(ezcontent|ezobject)://(\d+)#i', $href, $m ) )
        {
            return array( 'inside' => $context->hasObjectId( (int)$m[2] ), 'object_id' => (int)$m[2], 'reason' => 'link or embed target not in dataset', 'href' => null );
        }
        if ( preg_match( '#^(ezlocation|eznode)://(\d+)#i', $href, $m ) )
        {
            return array( 'inside' => $context->hasNodeId( (int)$m[2] ), 'object_id' => 0, 'reason' => 'link or embed target not in dataset', 'href' => null );
        }
        if ( preg_match( '#^ezremote://#i', $href ) )
        {
            return array( 'inside' => false, 'object_id' => 0, 'reason' => 'link or embed target not in dataset', 'href' => null );
        }

        return array( 'inside' => true, 'object_id' => 0, 'reason' => '', 'href' => $this->mapHref( $href, $context ) );
    }

    /**
     * @return string|null the href of a link element (plain or xlink:)
     */
    private function href( DOMElement $element )
    {
        if ( $element->hasAttributeNS( self::NS_XLINK, 'href' ) )
        {
            return $element->getAttributeNS( self::NS_XLINK, 'href' );
        }
        if ( $element->localName === 'link' && $element->hasAttribute( 'href' ) )
        {
            return $element->getAttribute( 'href' );
        }
        // The input form of ezxmltext (and older stored values) carries the
        // target in `url` instead of `url_id`, e.g. <link url="mailto:...">.
        if ( $element->localName === 'link' && $element->hasAttribute( 'url' ) )
        {
            return $element->getAttribute( 'url' );
        }

        return null;
    }

    private function setHref( DOMElement $element, $href )
    {
        if ( $element->hasAttributeNS( self::NS_XLINK, 'href' ) )
        {
            $element->setAttributeNS( self::NS_XLINK, 'xlink:href', $href );

            return;
        }
        if ( !$element->hasAttribute( 'href' ) && $element->hasAttribute( 'url' ) )
        {
            $element->setAttribute( 'url', $href );

            return;
        }
        $element->setAttribute( 'href', $href );
    }

    private function mapHref( $href, expMcpDatasetContext $context )
    {
        $href = trim( (string)$href );
        if ( $href !== '' && $href[0] === '#' )
        {
            return strlen( $href ) > 1 ? '#' . $this->anchor( substr( $href, 1 ), $context ) : $href;
        }

        return $context->placeholderUrl( $href );
    }

    private function anchor( $name, expMcpDatasetContext $context )
    {
        return 'anchor-' . $context->sequence( 'anchor', (string)$name );
    }

    /**
     * Text-bearing attributes, custom-tag attributes, anchors and image links.
     */
    private function mapAttributes( DOMElement $element, expMcpDatasetContext $context, expMcpDatasetWords $words )
    {
        foreach ( iterator_to_array( $element->attributes ) as $attribute )
        {
            $local = $attribute->localName;
            $ns = $attribute->namespaceURI;
            $val = $attribute->value;
            if ( $val === '' )
            {
                continue;
            }
            if ( ( $element->localName === 'anchor' && $local === 'name' && $ns === null ) || $local === 'anchor_name'
                || ( $local === 'id' && $ns === self::NS_XML ) )
            {
                $this->setAttribute( $element, $attribute, $this->anchor( $val, $context ) );
                continue;
            }
            if ( $ns === self::NS_IMAGE && $local === 'ezurl_href' )
            {
                $this->setAttribute( $element, $attribute, $context->placeholderUrl( $val ) );
                continue;
            }
            if ( $ns === self::NS_IMAGE && $local === 'ezurl_id' )
            {
                $element->removeAttributeNode( $attribute );
                continue;
            }
            if ( $ns === self::NS_CUSTOM )
            {
                $isText = !in_array( $local, self::STRUCTURAL_CUSTOM, true );
            }
            elseif ( in_array( $local, self::TEXT_ATTRIBUTES, true ) )
            {
                $isText = true;
            }
            elseif ( ( $local === 'name' || $local === 'key' ) && in_array( $element->localName, self::IDENTIFIER_ELEMENTS, true ) )
            {
                $isText = false;
            }
            else
            {
                $isText = !in_array( $local, self::STRUCTURAL_ATTRIBUTES, true );
            }
            if ( !$isText )
            {
                continue;
            }
            $this->setAttribute( $element, $attribute, $this->textAttribute( $val, $context, $words ) );
        }
    }

    private function textAttribute( $val, expMcpDatasetContext $context, expMcpDatasetWords $words )
    {
        $trimmed = trim( $val );
        if ( preg_match( '#^(?:[a-z][a-z0-9+.\-]*://|www\.|' . expMcpDatasetContext::PERSONAL_SCHEMES . ')\S+$#i', $trimmed ) )
        {
            return $context->placeholderUrl( $trimmed );
        }
        if ( !preg_match( '/\p{L}/u', $val ) && !preg_match( '/\d{3,}/', $val ) )
        {
            // Sizes, colours, short numbers: layout.
            return $val;
        }

        return $context->replaceText( $val, $words );
    }

    /**
     * Set an attribute value literally (assigning DOMAttr::$value would parse entities).
     */
    private function setAttribute( DOMElement $element, DOMAttr $attribute, $value )
    {
        if ( $attribute->namespaceURI !== null )
        {
            $element->setAttributeNS( $attribute->namespaceURI, $attribute->nodeName, (string)$value );

            return;
        }
        $element->setAttribute( $attribute->nodeName, (string)$value );
    }

    /**
     * Replace an element by its children.
     */
    private function dissolve( DOMElement $element )
    {
        $parent = $element->parentNode;
        while ( $element->firstChild )
        {
            $parent->insertBefore( $element->firstChild, $element );
        }
        $parent->removeChild( $element );
    }
}
