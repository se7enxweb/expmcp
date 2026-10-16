<?php
/**
 * Turns sanitized XHTML (expMcpHtmlSanitizer) into the HTML dialect the
 * Online Editor's input parser (eZOEInputParser) reads, and reports what
 * an ezxmltext attribute cannot hold. Kernel-free: the custom tags enabled
 * in content.ini are passed in.
 *
 *  - <blockquote> becomes the block custom tag "quote" when it is enabled,
 *    otherwise its content stays without the quote (reported);
 *  - <s> becomes the inline custom tag "strike" when enabled; <u>, <sub>,
 *    <sup> stay (the parser maps them to the custom tags "underline", "sub",
 *    "sup") when those are enabled; otherwise the text stays without the
 *    formatting (reported);
 *  - inline <code> has no counterpart: the text stays (reported);
 *  - <pre> becomes a literal block: inner markup is flattened to text,
 *    line breaks are kept as <br /> (which the parser turns back into
 *    newlines);
 *  - <hr> has no counterpart and is removed (reported);
 *  - <img src="ezobject://ID"> / <img src="eznode://ID"> embeds that object
 *    (block embed, view "embed"); any other image becomes a link to its URL
 *    with the alt text (or the URL) as link text (reported), because an
 *    ezxmltext attribute can only show images that are content objects;
 *  - links: "/content/view/full/ID" becomes "eznode://ID" (stays valid when
 *    the URL alias changes); ezobject://ID, eznode://ID, eznode://url/alias
 *    (scheme in any case, normalized), #anchor, mailto: and external URLs
 *    are passed on; any other ezobject:// / eznode:// link or image source
 *    is an error (the parser would store it as an external URL); target is
 *    kept only as _blank, _self, _parent or _top;
 *  - <ol start> other than 1 cannot be kept (reported);
 *  - <caption> becomes a paragraph before its table (reported);
 *  - a heading inside a list item, a table cell or a quote becomes a bold
 *    paragraph (reported): ezxml headings open sections and the parser
 *    would drop them there, text included;
 *  - newlines in text become spaces (the parser would delete them and glue
 *    words together).
 *
 * The characters outside the Basic Multilingual Plane (emoji and others)
 * are valid XML, but the kernel parser replaces them with a space. The
 * converter therefore swaps them for private-use characters before parsing
 * and back afterwards: protectAstral() / restoreAstral().
 */
class expMcpEzoeHtmlAdapter
{
    const TARGETS = array( '_blank', '_self', '_parent', '_top' );

    /** @var list<string> */
    private $customTags;

    /** @var array<string, int> */
    private $counts = array();

    /** @var list<string> */
    private $errors = array();

    /**
     * @param list<string> $customTags the names in content.ini [CustomTagSettings] AvailableCustomTags[]
     */
    public function __construct( array $customTags )
    {
        $this->customTags = $customTags;
    }

    /**
     * @param string $xhtml well-formed fragment from expMcpHtmlSanitizer
     * @param list<string> $customTags
     * @return array{html: string, warnings: list<string>}
     */
    public static function adapt( string $xhtml, array $customTags ): array
    {
        $adapter = new self( $customTags );
        return $adapter->run( $xhtml );
    }

    /**
     * @return array{html: string, warnings: list<string>}
     */
    public function run( string $xhtml ): array
    {
        if ( trim( $xhtml ) === '' )
        {
            return array( 'html' => '', 'warnings' => array(), 'errors' => array() );
        }

        $doc = new DOMDocument( '1.0', 'UTF-8' );
        $previous = libxml_use_internal_errors( true );
        $loaded = $doc->loadXML( '<?xml version="1.0" encoding="UTF-8"?><root>' . $xhtml . '</root>', LIBXML_NONET );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        if ( !$loaded )
        {
            return array( 'html' => '', 'warnings' => array(), 'errors' => array( 'The sanitized HTML could not be read as XML.' ) );
        }

        $root = $doc->documentElement;
        $this->walk( $root );

        $out = '';
        foreach ( $root->childNodes as $child )
        {
            $out .= $doc->saveXML( $child );
        }

        return array( 'html' => $this->errors ? '' : $out, 'warnings' => $this->warnings(), 'errors' => $this->errors );
    }

    private function walk( DOMNode $parent ): void
    {
        foreach ( iterator_to_array( $parent->childNodes ) as $child )
        {
            if ( $child instanceof DOMText )
            {
                $child->data = str_replace( array( "\r", "\n", "\t" ), ' ', $child->data );
                continue;
            }
            if ( $child instanceof DOMElement )
            {
                $this->element( $child );
            }
        }
    }

    private function element( DOMElement $node ): void
    {
        $doc = $node->ownerDocument;
        switch ( $node->nodeName )
        {
            case 'pre':
                $this->literal( $node );
                return;

            case 'code':
                $this->count( 'code' );
                $this->walk( $node );
                $this->unwrap( $node );
                return;

            case 'blockquote':
                $this->walk( $node );
                if ( $this->enabled( 'quote' ) )
                {
                    $this->replaceWith( $node, 'div', array( 'type' => 'custom', 'class' => 'quote' ) );
                }
                else
                {
                    $this->count( 'no-custom:quote' );
                    $this->unwrap( $node );
                }
                return;

            case 's':
                $this->walk( $node );
                if ( $this->enabled( 'strike' ) )
                {
                    $this->replaceWith( $node, 'span', array( 'type' => 'custom', 'class' => 'strike' ) );
                }
                else
                {
                    $this->count( 'no-custom:strike' );
                    $this->unwrap( $node );
                }
                return;

            case 'u':
            case 'sub':
            case 'sup':
                $this->walk( $node );
                $custom = $node->nodeName === 'u' ? 'underline' : $node->nodeName;
                if ( !$this->enabled( $custom ) )
                {
                    $this->count( 'no-custom:' . $custom );
                    $this->unwrap( $node );
                }
                return;

            case 'hr':
                $this->count( 'hr' );
                $node->parentNode->removeChild( $node );
                return;

            case 'img':
                $this->image( $node );
                return;

            case 'a':
                $this->link( $node );
                $this->walk( $node );
                return;

            case 'ol':
                if ( $node->hasAttribute( 'start' ) )
                {
                    if ( trim( $node->getAttribute( 'start' ) ) !== '1' )
                    {
                        $this->count( 'ol-start' );
                    }
                    $node->removeAttribute( 'start' );
                }
                $this->walk( $node );
                return;

            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                $this->walk( $node );
                for ( $ancestor = $node->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode )
                {
                    if ( in_array( $ancestor->nodeName, array( 'li', 'td', 'th', 'blockquote', 'div', 'caption' ), true ) )
                    {
                        // a header can only open a section; inside a list, a table or a quote it would be lost
                        $this->count( 'nested-heading' );
                        $paragraph = $this->replaceWith( $node, 'p', array() );
                        $strong = $doc->createElement( 'strong' );
                        while ( $paragraph->firstChild )
                        {
                            $strong->appendChild( $paragraph->firstChild );
                        }
                        $paragraph->appendChild( $strong );
                        break;
                    }
                }
                return;

            case 'caption':
                $this->walk( $node );
                $table = $node->parentNode;
                if ( $table instanceof DOMElement && $table->nodeName === 'table' && $table->parentNode )
                {
                    $this->count( 'caption' );
                    $paragraph = $this->replaceWith( $node, 'p', array() );
                    $table->parentNode->insertBefore( $paragraph, $table );
                }
                else
                {
                    $this->unwrap( $node );
                }
                return;
        }

        $this->walk( $node );
    }

    /**
     * <pre> content as text, line breaks as <br />.
     */
    private function literal( DOMElement $node ): void
    {
        foreach ( $node->getElementsByTagName( '*' ) as $inner )
        {
            if ( !in_array( $inner->nodeName, array( 'code', 'br' ), true ) )
            {
                $this->count( 'pre-markup' );
                break;
            }
        }
        // <br> inside <pre> is a line break
        foreach ( iterator_to_array( $node->getElementsByTagName( 'br' ) ) as $br )
        {
            $br->parentNode->replaceChild( $node->ownerDocument->createTextNode( "\n" ), $br );
        }
        $text = $node->textContent;
        // a newline right after <pre> belongs to the markup, as do trailing ones
        if ( strpos( $text, "\n" ) === 0 )
        {
            $text = substr( $text, 1 );
        }
        $text = rtrim( $text, "\n" );

        while ( $node->firstChild )
        {
            $node->removeChild( $node->firstChild );
        }
        foreach ( explode( "\n", $text ) as $index => $line )
        {
            if ( $index > 0 )
            {
                $node->appendChild( $node->ownerDocument->createElement( 'br' ) );
            }
            if ( $line !== '' )
            {
                $node->appendChild( $node->ownerDocument->createTextNode( $line ) );
            }
        }
        foreach ( iterator_to_array( $node->attributes ) as $attribute )
        {
            $node->removeAttributeNode( $attribute );
        }
    }

    private function image( DOMElement $node ): void
    {
        $src = trim( $node->getAttribute( 'src' ) );
        $doc = $node->ownerDocument;
        if ( preg_match( '#^ez(object|node)://([0-9]+)/?$#i', $src, $m ) )
        {
            $embed = $doc->createElement( 'img' );
            $embed->setAttribute( 'id', ( strtolower( $m[1] ) === 'object' ? 'eZObject_' : 'eZNode_' ) . $m[2] );
            $embed->setAttribute( 'view', 'embed' );
            $node->parentNode->replaceChild( $embed, $node );
            return;
        }
        if ( preg_match( '#^ez(object|node)://#i', $src ) )
        {
            $this->errors[] = "Invalid image source \"$src\": an embed needs ezobject://<object id> or eznode://<node id>.";
            $node->parentNode->removeChild( $node );
            return;
        }

        $label = trim( $node->getAttribute( 'alt' ) );
        if ( $label === '' )
        {
            $label = $src;
        }
        $inLink = false;
        for ( $ancestor = $node->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode )
        {
            if ( $ancestor->nodeName === 'a' )
            {
                $inLink = true;
                break;
            }
        }
        if ( $inLink )
        {
            $this->count( 'img-text' );
            $node->parentNode->replaceChild( $doc->createTextNode( $label ), $node );
            return;
        }
        $this->count( 'img-link' );
        $link = $doc->createElement( 'a' );
        $link->setAttribute( 'href', $src );
        if ( $node->hasAttribute( 'title' ) )
        {
            $link->setAttribute( 'title', $node->getAttribute( 'title' ) );
        }
        $link->appendChild( $doc->createTextNode( $label ) );
        $node->parentNode->replaceChild( $link, $node );
    }

    private function link( DOMElement $node ): void
    {
        if ( $node->hasAttribute( 'href' ) )
        {
            $href = trim( $node->getAttribute( 'href' ) );
            if ( preg_match( '#^/content/view/full/([0-9]+)/?(\#.*)?$#', $href, $m ) )
            {
                $href = 'eznode://' . $m[1] . ( isset( $m[2] ) ? $m[2] : '' );
            }
            if ( preg_match( '#^ez(object|node)://#i', $href ) )
            {
                $href = self::internalLink( $href );
                if ( $href === null )
                {
                    $this->errors[] = 'Invalid internal link "' . trim( $node->getAttribute( 'href' ) ) . '": use ezobject://<object id>, '
                                    . 'eznode://<node id> or eznode://<url alias path>, optionally with #anchor.';
                    $node->removeAttribute( 'href' );
                    return;
                }
            }
            $node->setAttribute( 'href', $href );
        }
        if ( $node->hasAttribute( 'target' ) && !in_array( $node->getAttribute( 'target' ), self::TARGETS, true ) )
        {
            $this->count( 'target' );
            $node->removeAttribute( 'target' );
        }
    }

    /**
     * The canonical form of an ezobject:// / eznode:// link the parser
     * resolves itself: lower-case scheme, a numeric object id, a numeric
     * node id or a URL alias path; null for anything else (the parser would
     * otherwise store it as an external URL).
     */
    public static function internalLink( string $href ): ?string
    {
        if ( preg_match( '~^ezobject://([0-9]+)/?(#[^\s#]+)?$~i', $href, $m ) )
        {
            $id = ltrim( $m[1], '0' );
            return $id === '' ? null : 'ezobject://' . $id . ( isset( $m[2] ) ? $m[2] : '' );
        }
        if ( preg_match( '~^eznode://([^\s#]+)(#[^\s#]+)?$~i', $href, $m ) )
        {
            $path = trim( $m[1], '/' );
            if ( $path === '' || ( !ctype_digit( $path ) && !preg_match( '~^[^/\s?&"<>]+(/[^/\s?&"<>]+)*$~u', $path ) ) )
            {
                return null;
            }
            if ( ctype_digit( $path ) )
            {
                $path = ltrim( $path, '0' );
            }
            return $path === '' ? null : 'eznode://' . $path . ( isset( $m[2] ) ? $m[2] : '' );
        }
        return null;
    }

    private function enabled( string $customTag ): bool
    {
        return in_array( $customTag, $this->customTags, true );
    }

    /**
     * @return DOMElement the new element, holding the children of $node
     */
    private function replaceWith( DOMElement $node, string $name, array $attributes ): DOMElement
    {
        $new = $node->ownerDocument->createElement( $name );
        foreach ( $attributes as $key => $value )
        {
            $new->setAttribute( $key, $value );
        }
        while ( $node->firstChild )
        {
            $new->appendChild( $node->firstChild );
        }
        $node->parentNode->replaceChild( $new, $node );
        return $new;
    }

    private function unwrap( DOMElement $node ): void
    {
        $parent = $node->parentNode;
        while ( $node->firstChild )
        {
            $parent->insertBefore( $node->firstChild, $node );
        }
        $parent->removeChild( $node );
    }

    private function count( string $key ): void
    {
        $this->counts[$key] = isset( $this->counts[$key] ) ? $this->counts[$key] + 1 : 1;
    }

    /**
     * @return list<string>
     */
    private function warnings(): array
    {
        $texts = array(
            'code'             => 'inline code span(s): ezxmltext has no inline code, the text was kept without code formatting',
            'no-custom:quote'  => 'block quote(s): the custom tag "quote" is not enabled (content.ini [CustomTagSettings]), the content was kept without the quote',
            'no-custom:strike' => 'strike-through(s): the custom tag "strike" is not enabled, the text was kept without it',
            'no-custom:underline' => 'underline(s): the custom tag "underline" is not enabled, the text was kept without it',
            'no-custom:sub'    => 'subscript(s): the custom tag "sub" is not enabled, the text was kept without it',
            'no-custom:sup'    => 'superscript(s): the custom tag "sup" is not enabled, the text was kept without it',
            'hr'               => 'horizontal rule(s) removed: ezxmltext has no counterpart',
            'img-link'         => 'image(s) turned into a link to the image URL: ezxmltext shows only images that are content objects (use ezobject://ID or eznode://ID as the image source to embed one)',
            'img-text'         => 'image(s) inside a link replaced by their alt text',
            'pre-markup'       => 'preformatted block(s) contained markup; it was flattened to text',
            'ol-start'         => 'ordered list(s) with a start number: ezxmltext lists always start at 1',
            'caption'          => 'table caption(s) moved before the table as a paragraph',
            'nested-heading'   => 'heading(s) inside a list, table or quote turned into a bold paragraph: ezxmltext headings open sections and can only stand at the top level',
            'target'           => 'link target(s) removed: only _blank, _self, _parent and _top are kept',
        );
        $warnings = array();
        foreach ( $this->counts as $key => $count )
        {
            $warnings[] = $count . ' ' . ( isset( $texts[$key] ) ? $texts[$key] : $key ) . '.';
        }
        return $warnings;
    }

    /**
     * Replaces every character outside the Basic Multilingual Plane by a
     * private-use character that does not occur in the text.
     *
     * @param string $text
     * @return array{0: string, 1: array<string, string>} the text and the map private-use => original
     */
    public static function protectAstral( string $text ): array
    {
        if ( !preg_match_all( '/[\x{10000}-\x{10FFFF}]/u', $text, $m ) )
        {
            return array( $text, array() );
        }
        $map  = array();
        $back = array();
        $code = 0xE000;
        foreach ( array_unique( $m[0] ) as $char )
        {
            $placeholder = null;
            while ( $code <= 0xF8FF )
            {
                $candidate = mb_chr( $code++, 'UTF-8' );
                if ( strpos( $text, $candidate ) === false )
                {
                    $placeholder = $candidate;
                    break;
                }
            }
            if ( $placeholder === null )
            {
                // more distinct characters than free private-use ones: the rest stays, the caller checks
                break;
            }
            $map[$char] = $placeholder;
            $back[$placeholder] = $char;
        }
        return array( strtr( $text, $map ), $back );
    }

    /**
     * @param string $text
     * @param array<string, string> $map from protectAstral()
     * @return string
     */
    public static function restoreAstral( string $text, array $map ): string
    {
        return $map ? strtr( $text, $map ) : $text;
    }
}
