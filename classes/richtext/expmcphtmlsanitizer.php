<?php
/**
 * Sanitizes and normalizes untrusted HTML into a small, well-formed XHTML
 * fragment. Kernel-free.
 *
 * The HTML is parsed by libxml (DOMDocument::loadHTML() with LIBXML_NONET,
 * an explicit UTF-8 hint, no DTD loading, no entity substitution), so
 * unclosed and misnested tags are repaired the way a browser-like parser
 * repairs them. Then, element by element:
 *  - removed with their content, reported: script, style, iframe, frame,
 *    object, embed, applet, form controls, media (audio, video, canvas),
 *    svg, math, template, noscript, meta/link/base and the document head;
 *  - renamed: b -> strong, i -> em, strike/del -> s, tt/kbd/samp -> code;
 *  - kept: p, h1-h6, strong, em, u, s, sub, sup, code, pre, br, hr, a, img,
 *    ul, ol, li, table, thead, tbody, tfoot, tr, th, td, caption, blockquote;
 *  - block containers (div, section, article, ...) are dissolved, the inline
 *    runs in them become paragraphs; dt becomes a paragraph with strong text,
 *    dd a paragraph;
 *  - inline wrappers (span, font, small, mark, abbr, ...) are dissolved,
 *    their text stays; an unknown element is dissolved and reported;
 *  - attributes: only a[href, title, target, name], img[src, alt, title],
 *    td/th[colspan, rowspan] and ol[start] stay; event handlers (on*) are
 *    reported separately, every other removed attribute name once;
 *  - URLs in a[href] and img[src]: only http, https, mailto, ftp, ftps, tel,
 *    ezobject, eznode and scheme-less (relative, #anchor) URLs stay;
 *    javascript:, vbscript:, data: and every other scheme are removed and
 *    reported (a link keeps its text, an image goes);
 *  - C0 control characters other than tab and newline are removed; invalid
 *    character references and noncharacters are removed (reported), named
 *    references libxml does not know (HTML5: &check;, &colon;) are decoded;
 *  - errors instead of a result: libxml stopped (it does at 256 levels),
 *    nesting deeper than MAX_DEPTH, or text of the source missing from what
 *    was read (an unclosed <script> or <textarea> swallows the rest); the
 *    removals above are subtracted from the source text first.
 *
 * What an ezxmltext attribute can make of the result is decided afterwards
 * by expMcpEzoeHtmlAdapter.
 */
class expMcpHtmlSanitizer
{
    /** Removed together with everything inside. */
    const DROP = array( 'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'param',
                        'noscript', 'noframes', 'template', 'svg', 'math', 'canvas', 'audio', 'video', 'source', 'track',
                        'map', 'area', 'input', 'button', 'select', 'option', 'optgroup', 'textarea', 'datalist',
                        'output', 'progress', 'meter', 'meta', 'link', 'base', 'head', 'title', 'dialog', 'portal' );

    /** Renamed to the element on the right. */
    const RENAME = array( 'b' => 'strong', 'i' => 'em', 'strike' => 's', 'del' => 's', 'tt' => 'code',
                          'kbd' => 'code', 'samp' => 'code' );

    /** Kept as they are. */
    const KEEP = array( 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'strong', 'em', 'u', 's', 'sub', 'sup', 'code', 'pre',
                        'br', 'hr', 'a', 'img', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
                        'caption', 'blockquote' );

    /** Dissolved; inline runs inside become paragraphs. */
    const BLOCK_CONTAINERS = array( 'div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'nav', 'figure',
                                    'figcaption', 'address', 'details', 'summary', 'fieldset', 'legend', 'center',
                                    'hgroup', 'form', 'dl', 'menu', 'dir', 'search', 'html', 'body', 'listing',
                                    'xmp', 'plaintext', 'colgroup' );

    /** Dissolved silently, the text stays. */
    const INLINE_WRAPPERS = array( 'span', 'font', 'small', 'big', 'mark', 'abbr', 'acronym', 'cite', 'q', 'dfn',
                                   'time', 'label', 'ins', 'bdi', 'bdo', 'data', 'var', 'nobr', 'ruby', 'rb', 'rtc',
                                   'picture', 'blink', 'marquee', 'rt', 'rp' );

    /**
     * Void in HTML: they cannot have content. libxml does not know all of
     * them (embed, source, track) and nests what follows inside, so before
     * one is removed its children move up.
     */
    const VOID = array( 'embed', 'param', 'source', 'track', 'input', 'area', 'base', 'link', 'meta', 'col', 'wbr', 'img', 'br', 'hr' );

    /** Removed without content and without a report (they carry nothing). */
    const VOID_SILENT = array( 'wbr', 'col' );

    /** Elements that end an inline run (for paragraphing dissolved containers). */
    const BLOCK_LEVEL = array( 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre', 'hr', 'ul', 'ol', 'li', 'table',
                               'blockquote', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th' );

    /** Attributes kept per element. */
    const ATTRIBUTES = array( 'a'   => array( 'href', 'title', 'target', 'name' ),
                              'img' => array( 'src', 'alt', 'title' ),
                              'td'  => array( 'colspan', 'rowspan' ),
                              'th'  => array( 'colspan', 'rowspan' ),
                              'ol'  => array( 'start' ) );

    /** URL schemes allowed in href/src; a URL without a scheme is always allowed. */
    const URL_SCHEMES = array( 'http', 'https', 'mailto', 'ftp', 'ftps', 'tel', 'ezobject', 'eznode' );

    /** @var array<string, int> warning key => count */
    private $counts = array();

    /** @var array<string, true> names of removed (non-event) attributes */
    private $removedAttributes = array();

    /** @var list<string> */
    private $messages = array();

    /** @var list<string> */
    private $errors = array();

    /**
     * Deepest element nesting accepted. libxml stops parsing at 256 levels
     * and drops the rest of the document; this limit stays well below that,
     * and below what the XML text parser and its schema checks handle.
     */
    const MAX_DEPTH = 100;

    /** Elements whose content goes with them, as a pattern for the text baseline (void ones left out). */
    const DROP_WITH_CONTENT_PATTERN = 'script|style|iframe|frameset|object|applet|noscript|noframes|template|svg|math|canvas|audio|video|map|button|select|option|optgroup|textarea|datalist|output|progress|meter|head|title|dialog|portal';

    /**
     * @param string $html
     * @return array{html: string, warnings: list<string>, errors: list<string>}
     */
    public static function sanitize( string $html ): array
    {
        $sanitizer = new self();
        return $sanitizer->run( $html );
    }

    /**
     * @param string $html
     * @return array{html: string, warnings: list<string>, errors: list<string>}
     *   errors: the HTML could not be read completely (libxml stopped, too
     *   deep, text lost); html is then '' and must not be used
     */
    public function run( string $html ): array
    {
        if ( !mb_check_encoding( $html, 'UTF-8' ) )
        {
            $html = mb_scrub( $html, 'UTF-8' );
            $this->messages[] = 'The input was not valid UTF-8; invalid byte sequences were replaced.';
        }
        $html = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $html, -1, $controls );
        if ( $controls )
        {
            $this->messages[] = "Removed $controls control character(s).";
        }
        $html = str_replace( "\r\n", "\n", $html );
        $html = $this->normalizeReferences( $html );
        $html = $this->withoutDeclarations( $html );

        if ( trim( $html ) === '' )
        {
            return array( 'html' => '', 'warnings' => $this->messages, 'errors' => array() );
        }

        $doc = new DOMDocument( '1.0', 'UTF-8' );
        $previous = libxml_use_internal_errors( true );
        libxml_clear_errors();
        $doc->loadHTML( '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'
                        . $html . '</body></html>', LIBXML_NONET | LIBXML_COMPACT );
        foreach ( libxml_get_errors() as $error )
        {
            if ( $error->level === LIBXML_ERR_FATAL )
            {
                $this->errors[] = 'The HTML parser stopped: ' . trim( $error->message ) . ' (line ' . $error->line . ').';
            }
        }
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        if ( $this->errors )
        {
            return $this->failed();
        }

        $head = $doc->getElementsByTagName( 'head' )->item( 0 );
        if ( $head )
        {
            foreach ( iterator_to_array( $head->childNodes ) as $child )
            {
                if ( $child instanceof DOMElement && !( $child->nodeName === 'meta' && $child->hasAttribute( 'http-equiv' ) ) )
                {
                    $this->count( 'drop:' . $child->nodeName );
                }
            }
        }

        $body = $doc->getElementsByTagName( 'body' )->item( 0 );
        if ( !$body )
        {
            $this->errors[] = 'The HTML parser returned no document body.';
            return $this->failed();
        }

        $depth = self::depth( $body, 0 );
        if ( $depth > self::MAX_DEPTH )
        {
            $this->errors[] = 'The HTML nests elements ' . $depth . ' levels deep; at most ' . self::MAX_DEPTH . ' are accepted.';
            return $this->failed();
        }

        $this->cleanChildren( $body );

        $out = '';
        $text = '';
        foreach ( $body->childNodes as $child )
        {
            $out  .= $doc->saveXML( $child );
            $text .= $child->textContent;
        }

        $lost = self::lostText( self::sourceText( $html ), $text );
        if ( $lost !== null )
        {
            $this->errors[] = 'Text of the HTML was lost while reading it (' . $lost . '). Check for unclosed '
                            . '<script>, <style>, <textarea> or similar elements, which swallow what follows them.';
            return $this->failed();
        }

        return array( 'html' => $out, 'warnings' => $this->warnings(), 'errors' => array() );
    }

    /**
     * @return array{html: string, warnings: list<string>, errors: list<string>}
     */
    private function failed(): array
    {
        return array( 'html' => '', 'warnings' => $this->warnings(), 'errors' => $this->errors );
    }

    /**
     * Character references, made the same for libxml and for the text
     * baseline: numeric references are checked (NUL, surrogates, C0/C1
     * controls, noncharacters and values above U+10FFFF are removed and
     * reported; a missing ";" is added), named references libxml does not
     * know (the ones HTML5 added, &check; &colon; &NewLine; ...) become
     * numeric references, and a "&" that starts no complete reference is
     * escaped. Noncharacters written literally are removed and reported as
     * well.
     */
    private function normalizeReferences( string $html ): string
    {
        $invalid = 0;
        $html = preg_replace_callback( '/&#(?:[xX]([0-9a-fA-F]{1,8})|([0-9]{1,10}));?/', function ( $m ) use ( &$invalid )
        {
            $code = isset( $m[2] ) && $m[2] !== '' ? (int)$m[2] : (int)hexdec( $m[1] );
            if ( !self::validCodePoint( $code ) )
            {
                $invalid++;
                return '';
            }
            return '&#' . $code . ';';
        }, $html );

        $html = preg_replace_callback( '/&([A-Za-z][A-Za-z0-9]{1,31});/', function ( $m )
        {
            if ( in_array( $m[1], array( 'amp', 'lt', 'gt', 'quot', 'apos' ), true ) )
            {
                return $m[0];
            }
            $decoded = html_entity_decode( $m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
            if ( $decoded === $m[0] )
            {
                return $m[0];
            }
            $out = '';
            foreach ( mb_str_split( $decoded, 1, 'UTF-8' ) as $char )
            {
                $out .= '&#' . mb_ord( $char, 'UTF-8' ) . ';';
            }
            return $out;
        }, $html );

        // A "&" that starts no complete reference (no ";", as in "&copy 2020" or
        // "AT&T") is written as "&amp;". libxml 2.12 and older keep such text as
        // it is; 2.13 and later follow HTML5 and decode the legacy names among
        // them ("&copy" becomes the copyright sign), which the text baseline
        // would count as lost text. Escaping keeps the text the same everywhere.
        $html = (string)preg_replace( '/&(?!(?:[A-Za-z][A-Za-z0-9]{0,31}|#[0-9]{1,10}|#[xX][0-9a-fA-F]{1,8});)/', '&amp;', $html );

        $html = preg_replace( '/[\x{FDD0}-\x{FDEF}\x{FFFE}\x{FFFF}\x{1FFFE}\x{1FFFF}\x{2FFFE}\x{2FFFF}\x{3FFFE}\x{3FFFF}'
                            . '\x{4FFFE}\x{4FFFF}\x{5FFFE}\x{5FFFF}\x{6FFFE}\x{6FFFF}\x{7FFFE}\x{7FFFF}\x{8FFFE}\x{8FFFF}'
                            . '\x{9FFFE}\x{9FFFF}\x{AFFFE}\x{AFFFF}\x{BFFFE}\x{BFFFF}\x{CFFFE}\x{CFFFF}\x{DFFFE}\x{DFFFF}'
                            . '\x{EFFFE}\x{EFFFF}\x{FFFFE}\x{FFFFF}\x{10FFFE}\x{10FFFF}\x{80}-\x{9F}]/u', '', $html, -1, $literal );
        if ( $invalid + $literal > 0 )
        {
            $this->messages[] = 'Removed ' . ( $invalid + $literal ) . ' invalid character reference(s) or character(s) '
                              . '(NUL, surrogates, control characters, noncharacters, values above U+10FFFF).';
        }
        return $html;
    }

    private static function validCodePoint( int $code ): bool
    {
        if ( $code === 0x9 || $code === 0xA || $code === 0xD )
        {
            return true;
        }
        if ( $code < 0x20 || ( $code >= 0x7F && $code <= 0x9F ) || ( $code >= 0xD800 && $code <= 0xDFFF ) || $code > 0x10FFFF )
        {
            return false;
        }
        if ( ( $code >= 0xFDD0 && $code <= 0xFDEF ) || ( $code & 0xFFFE ) === 0xFFFE )
        {
            return false;
        }
        return true;
    }

    /**
     * The text of the HTML source as the reader should find it: comments,
     * the elements removed with their content and all tags taken out,
     * references decoded, whitespace removed.
     */
    private static function sourceText( string $html ): string
    {
        $attributes = '(?:[^\'">]|"[^"]*"|\'[^\']*\')*';
        $text = preg_replace( '/<!--.*?(?:-->|$)/s', '', $html );
        $text = self::withoutDroppedElements( (string)$text, $attributes );
        $text = preg_replace( '#</?[a-zA-Z][^\s/>]*' . $attributes . '>|<![^>]*>|<\?[^>]*>#', '', $text );
        $text = html_entity_decode( (string)$text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        return (string)preg_replace( '/[\s\x{00A0}]+/u', '', $text );
    }

    /**
     * Markup declarations other than comments (`<![CDATA[...]]>`,
     * `<!DOCTYPE ...>`, `<![if ...]>`) removed up to their first `>`, as an
     * HTML5 parser reads them (a bogus comment) and as sourceText() counts
     * them. libxml does not agree with itself here: 2.9.13 drops a CDATA
     * section, 2.9.14 keeps it as visible text. Without a `>` the rest of
     * the input stays as it is.
     */
    private function withoutDeclarations( string $html ): string
    {
        $out     = '';
        $offset  = 0;
        $removed = 0;
        while ( ( $start = strpos( $html, '<!', $offset ) ) !== false )
        {
            if ( substr( $html, $start, 4 ) === '<!--' )
            {
                $out   .= substr( $html, $offset, $start + 4 - $offset );
                $offset = $start + 4;
                continue;
            }
            $end = strpos( $html, '>', $start );
            if ( $end === false )
            {
                break;
            }
            $out   .= substr( $html, $offset, $start - $offset );
            $offset = $end + 1;
            $removed++;
        }
        if ( $removed > 0 )
        {
            $this->messages[] = "Removed $removed markup declaration(s) such as <![CDATA[...]]> or <!DOCTYPE>.";
        }
        return $out . substr( $html, $offset );
    }

    /**
     * The text without the elements that are dropped with their content.
     * Closers are searched with stripos(), and a closer name that was not
     * found after some position is not searched again from a later one:
     * a lazy `.*?` regex rescans to the end for every unclosed opener, which
     * is quadratic on many of them. An opener without a closer is removed as
     * a tag only; the text after it then counts, as for any other tag.
     */
    private static function withoutDroppedElements( string $text, string $attributes ): string
    {
        $opener  = '#<(' . self::DROP_WITH_CONTENT_PATTERN . ')\b' . $attributes . '>#i';
        $missing = array();
        $out     = '';
        $offset  = 0;
        while ( preg_match( $opener, $text, $match, PREG_OFFSET_CAPTURE, $offset ) )
        {
            $start = $match[0][1];
            $after = $start + strlen( $match[0][0] );
            $name  = strtolower( $match[1][0] );
            $out  .= substr( $text, $offset, $start - $offset );
            $close = false;
            if ( !isset( $missing[$name] ) || $missing[$name] > $after )
            {
                $close = stripos( $text, '</' . $name, $after );
                while ( $close !== false && !preg_match( '#\G</' . $name . '\s*>#i', $text, $closer, 0, $close ) )
                {
                    $close = stripos( $text, '</' . $name, $close + 2 );
                }
                if ( $close === false )
                {
                    $missing[$name] = $after;
                }
            }
            if ( $close === false )
            {
                $offset = $after;
                continue;
            }
            $offset = $close + strlen( $closer[0] );
        }
        return $out . substr( $text, $offset );
    }

    /**
     * Whether every character of the source text is still there, counted
     * byte by byte (the parser may move text, e.g. out of a misnested
     * element, but must not lose it).
     *
     * @return string|null null when nothing is missing
     */
    private static function lostText( string $source, string $result ): ?string
    {
        $result = (string)preg_replace( '/[\s\x{00A0}]+/u', '', $result );
        $have = count_chars( $result, 1 );
        $missing = 0;
        foreach ( count_chars( $source, 1 ) as $byte => $count )
        {
            if ( !isset( $have[$byte] ) || $have[$byte] < $count )
            {
                $missing += $count - ( isset( $have[$byte] ) ? $have[$byte] : 0 );
            }
        }
        if ( $missing === 0 )
        {
            return null;
        }
        return 'about ' . $missing . ' byte(s) of text missing, ' . strlen( $result ) . ' of ' . strlen( $source ) . ' kept';
    }

    private static function depth( DOMNode $node, int $level ): int
    {
        $max = $level;
        foreach ( $node->childNodes as $child )
        {
            if ( $child instanceof DOMElement )
            {
                $max = max( $max, self::depth( $child, $level + 1 ) );
            }
        }
        return $max;
    }

    private function cleanChildren( DOMNode $parent ): void
    {
        foreach ( iterator_to_array( $parent->childNodes ) as $child )
        {
            $this->cleanNode( $child );
        }
    }

    private function cleanNode( DOMNode $node ): void
    {
        if ( $node instanceof DOMText && !( $node instanceof DOMCdataSection ) )
        {
            return;
        }
        if ( $node instanceof DOMCdataSection )
        {
            $node->parentNode->replaceChild( $node->ownerDocument->createTextNode( $node->data ), $node );
            return;
        }
        if ( !$node instanceof DOMElement )
        {
            // comments, processing instructions
            $node->parentNode->removeChild( $node );
            return;
        }

        $name = strtolower( $node->nodeName );

        if ( in_array( $name, self::VOID, true ) && $node->firstChild )
        {
            $following = $node->nextSibling;
            $hoisted = array();
            while ( $node->firstChild )
            {
                $hoisted[] = $node->parentNode->insertBefore( $node->firstChild, $following );
            }
            // the caller's list of children was taken before these moved up
            foreach ( $hoisted as $child )
            {
                $this->cleanNode( $child );
            }
        }
        if ( in_array( $name, self::DROP, true ) )
        {
            $this->count( 'drop:' . $name );
            $node->parentNode->removeChild( $node );
            return;
        }
        if ( in_array( $name, self::VOID_SILENT, true ) )
        {
            $node->parentNode->removeChild( $node );
            return;
        }

        if ( isset( self::RENAME[$name] ) )
        {
            $node = $this->rename( $node, self::RENAME[$name] );
            $name = self::RENAME[$name];
        }

        if ( $name === 'dt' || $name === 'dd' )
        {
            $paragraph = $node->ownerDocument->createElement( 'p' );
            $target = $paragraph;
            if ( $name === 'dt' )
            {
                $target = $node->ownerDocument->createElement( 'strong' );
                $paragraph->appendChild( $target );
            }
            while ( $node->firstChild )
            {
                $target->appendChild( $node->firstChild );
            }
            $node->parentNode->replaceChild( $paragraph, $node );
            $this->cleanChildren( $target );
            return;
        }

        if ( in_array( $name, self::BLOCK_CONTAINERS, true ) )
        {
            $this->cleanChildren( $node );
            $this->dissolveBlock( $node );
            return;
        }

        if ( in_array( $name, self::INLINE_WRAPPERS, true ) || !in_array( $name, self::KEEP, true ) )
        {
            if ( !in_array( $name, self::INLINE_WRAPPERS, true ) )
            {
                $this->count( 'unknown:' . $name );
            }
            $this->cleanChildren( $node );
            $this->unwrap( $node );
            return;
        }

        $this->cleanAttributes( $node, $name );

        if ( $name === 'a' )
        {
            if ( $node->hasAttribute( 'href' ) && !$this->safeUrl( $node->getAttribute( 'href' ) ) )
            {
                $this->count( 'unsafe-href:' . self::scheme( $node->getAttribute( 'href' ) ) );
                $node->removeAttribute( 'href' );
            }
            if ( !$node->hasAttribute( 'href' ) && !$node->hasAttribute( 'name' ) )
            {
                $this->cleanChildren( $node );
                $this->unwrap( $node );
                return;
            }
        }
        elseif ( $name === 'img' )
        {
            $src = $node->getAttribute( 'src' );
            if ( trim( $src ) === '' )
            {
                $this->count( 'img-nosrc' );
                $node->parentNode->removeChild( $node );
                return;
            }
            if ( !$this->safeUrl( $src ) )
            {
                $this->count( 'unsafe-src:' . self::scheme( $src ) );
                $node->parentNode->removeChild( $node );
                return;
            }
        }

        $this->cleanChildren( $node );
    }

    private function cleanAttributes( DOMElement $node, string $name ): void
    {
        $allowed = isset( self::ATTRIBUTES[$name] ) ? self::ATTRIBUTES[$name] : array();
        foreach ( iterator_to_array( $node->attributes ) as $attribute )
        {
            $attrName = strtolower( $attribute->nodeName );
            if ( in_array( $attrName, $allowed, true ) )
            {
                continue;
            }
            if ( strpos( $attrName, 'on' ) === 0 )
            {
                $this->count( 'event' );
            }
            else
            {
                $this->removedAttributes[$attrName] = true;
            }
            $node->removeAttributeNode( $attribute );
        }
    }

    /**
     * Whether a URL may stay. The scheme is read after removing what browsers
     * ignore inside it (whitespace, control characters), so "java\nscript:"
     * does not pass.
     */
    private function safeUrl( string $url ): bool
    {
        $scheme = self::scheme( $url );
        return $scheme === '' || in_array( $scheme, self::URL_SCHEMES, true );
    }

    /**
     * @return string the lower-case scheme, '' for a URL without one
     */
    private static function scheme( string $url ): string
    {
        $compact = preg_replace( '/[\x00-\x20\x7F]+/', '', $url );
        if ( preg_match( '/^([a-zA-Z][a-zA-Z0-9+.\-]*):/', $compact, $m ) )
        {
            return strtolower( $m[1] );
        }
        return '';
    }

    private function rename( DOMElement $node, string $newName ): DOMElement
    {
        $new = $node->ownerDocument->createElement( $newName );
        foreach ( iterator_to_array( $node->attributes ) as $attribute )
        {
            $new->setAttribute( $attribute->nodeName, $attribute->value );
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

    /**
     * Dissolves a block container: block children move up as they are, each
     * run of inline content between them becomes a paragraph -- unless the
     * container sits where a paragraph cannot (inside an inline element or a
     * paragraph), then everything just moves up.
     */
    private function dissolveBlock( DOMElement $node ): void
    {
        $parent = $node->parentNode;
        $parentName = strtolower( $parent->nodeName );
        $inlineParent = !in_array( $parentName, array( 'body', 'li', 'td', 'th', 'blockquote', 'caption' ), true )
                        && !in_array( $parentName, self::BLOCK_CONTAINERS, true );
        if ( $inlineParent )
        {
            $this->unwrap( $node );
            return;
        }

        $doc = $node->ownerDocument;
        $run = array();
        $flush = function () use ( &$run, $doc, $parent, $node )
        {
            $hasText = false;
            foreach ( $run as $item )
            {
                if ( !( $item instanceof DOMText ) || trim( $item->data ) !== '' )
                {
                    $hasText = true;
                    break;
                }
            }
            if ( $hasText )
            {
                $paragraph = $doc->createElement( 'p' );
                foreach ( $run as $item )
                {
                    $paragraph->appendChild( $item );
                }
                $parent->insertBefore( $paragraph, $node );
            }
            else
            {
                foreach ( $run as $item )
                {
                    $parent->insertBefore( $item, $node );
                }
            }
            $run = array();
        };

        foreach ( iterator_to_array( $node->childNodes ) as $child )
        {
            if ( $child instanceof DOMElement && in_array( strtolower( $child->nodeName ), self::BLOCK_LEVEL, true ) )
            {
                $flush();
                $parent->insertBefore( $child, $node );
            }
            else
            {
                $run[] = $child;
            }
        }
        $flush();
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
        $warnings = $this->messages;
        $dropped = array();
        $unknown = array();
        foreach ( $this->counts as $key => $count )
        {
            list( $kind, $detail ) = array_pad( explode( ':', $key, 2 ), 2, '' );
            switch ( $kind )
            {
                case 'drop':
                    $dropped[] = "<$detail> ($count)";
                    break;
                case 'unknown':
                    $unknown[] = "<$detail> ($count)";
                    break;
                case 'event':
                    $warnings[] = "Removed $count event handler attribute(s) (on...).";
                    break;
                case 'unsafe-href':
                    $warnings[] = "Removed $count link URL(s) with the scheme \"$detail:\"; the link text was kept.";
                    break;
                case 'unsafe-src':
                    $warnings[] = "Removed $count image(s) with the scheme \"$detail:\" in src.";
                    break;
                case 'img-nosrc':
                    $warnings[] = "Removed $count image(s) without src.";
                    break;
            }
        }
        if ( $dropped )
        {
            array_unshift( $warnings, 'Removed element(s) with their content: ' . implode( ', ', $dropped ) . '.' );
        }
        if ( $unknown )
        {
            $warnings[] = 'Unknown element(s) dissolved, their content kept: ' . implode( ', ', $unknown ) . '.';
        }
        if ( $this->removedAttributes )
        {
            $names = array_keys( $this->removedAttributes );
            sort( $names );
            $warnings[] = 'Removed attribute(s) an ezxmltext attribute cannot hold: ' . implode( ', ', $names ) . '.';
        }
        return $warnings;
    }
}
