<?php
/**
 * Converts HTML or Markdown into the value of an XML text attribute, so a
 * caller can write rich text without knowing the internal XML format.
 *
 * Pipeline:
 *   Markdown --expMcpMarkdownToHtml--> HTML
 *   HTML --expMcpHtmlSanitizer--> safe, well-formed XHTML (removals reported)
 *        --expMcpEzoeHtmlAdapter--> the Online Editor's HTML dialect
 *        --eZOEInputParser (via expMcpRichTextInputParser)--> ezxml document
 *
 * The last step is the kernel's own: the parser the Online Editor uses when
 * an editor stores an XML block, with the same schema (eZXMLSchema, from
 * content.ini and ezxml.ini of the running siteaccess). It needs the ezoe
 * extension to be active; without it convert() answers with an error
 * instead of falling back to the simplified XML parser, which knows no
 * <u>, <sub>, <sup>, <pre>, <thead> or <tbody> and would drop them.
 *
 * Nothing is dropped silently: every removal is a warning. The text is
 * checked twice: the sanitizer compares the text of the HTML source
 * (without the elements it removes on purpose) with what it read -- the
 * HTML parser can stop early (nesting too deep) or let an unclosed
 * <script> swallow the rest --, and after the XML text parser ran the
 * text of its result is compared with the text that went into it. Any
 * loss is an error and no XML is returned. Input above [RichText]
 * MaxInputBytes and nesting above the limits of the Markdown converter
 * and the sanitizer are refused or reported before any parsing.
 *
 * Side effects of a normal (non dry-run) conversion are those of the Online
 * Editor's own validation: each external link URL is registered in ezurl
 * (eZURL::registerURL(), one row per distinct URL, reused when it exists),
 * because the stored XML refers to links by url_id. The relation rows
 * (ezurl_object_link, object relations) are written by the datatype when
 * the object is published, not here. Link targets ezobject://ID and
 * eznode://ID, and embedded objects, are looked up (read only).
 *
 * The helper classes live in classes/richtext/. The kernel-free ones are
 * required here, so the converter works wherever this file is loaded (the
 * server process requires its classes before the kernel autoloader
 * exists); the parser subclass extends eZOEInputParser and is required only
 * once that class is known to exist.
 */
require_once __DIR__ . '/richtext/expmcpmarkdowntohtml.php';
require_once __DIR__ . '/richtext/expmcphtmlsanitizer.php';
require_once __DIR__ . '/richtext/expmcpezoehtmladapter.php';

class expMcpRichTextConverter
{
    const FORMATS = array( 'html', 'markdown' );

    /**
     * Datatypes this converter produces input for. ezrichtext does not exist
     * in this kernel; ezxmltext is the only XML text datatype.
     */
    public static function supportsDatatype( string $datatypeString ): bool
    {
        return $datatypeString === 'ezxmltext';
    }

    /**
     * @param string $text the HTML or Markdown source
     * @param string $format 'html' or 'markdown'
     * @param string $datatypeString the datatype of the target attribute
     * @param array $options 'dry_run' => true: external link URLs are checked
     *        but not registered in ezurl; the XML is then for inspection only
     *        (links carry no url_id) and must not be stored.
     *        'images' => callable: called once with the images of the text
     *        whose src is no ezobject:// or eznode:// (and that are not inside
     *        a link), as a list of array( 'src', 'alt', 'title' ) after
     *        sanitizing; it returns array( 'map' => array( src => new src ),
     *        'warnings' => list<string> ). An image whose src is mapped to
     *        "ezobject://ID" is embedded; one that is not mapped becomes a
     *        link as without the option
     * @return array{ xml: ?string, errors: list<string>, warnings: list<string> }
     *   xml: the string eZXMLTextType::fromString() accepts (the ezxml
     *   document); null when errors is non-empty
     */
    public static function convert( string $text, string $format, string $datatypeString, array $options = array() ): array
    {
        $errors   = array();
        $warnings = array();

        if ( !self::supportsDatatype( $datatypeString ) )
        {
            return self::result( null, array( "Rich text input (html, markdown) is only available for ezxmltext attributes, not for \"$datatypeString\"." ), array() );
        }
        $format = strtolower( trim( $format ) );
        if ( !in_array( $format, self::FORMATS, true ) )
        {
            return self::result( null, array( "Unknown rich text format \"$format\"; use \"html\" or \"markdown\"." ), array() );
        }
        if ( !mb_check_encoding( $text, 'UTF-8' ) )
        {
            return self::result( null, array( 'The text is not valid UTF-8.' ), array() );
        }
        $maxBytes = self::maxInputBytes();
        if ( strlen( $text ) > $maxBytes )
        {
            return self::result( null, array( 'The text has ' . strlen( $text ) . ' bytes; at most ' . $maxBytes
                                            . ' are accepted ([RichText] MaxInputBytes in expmcp.ini).' ), array() );
        }
        if ( !class_exists( 'eZOEInputParser' ) )
        {
            return self::result( null, array( 'The ezoe extension (Online Editor) is not active for this siteaccess; its input parser '
                                            . 'is what turns HTML into ezxml. Activate ezoe or write the ezxml form with format "string".' ), array() );
        }

        require_once __DIR__ . '/richtext/expmcprichtextinputparser.php';

        $html = $text;
        if ( $format === 'markdown' )
        {
            $markdown = new expMcpMarkdownToHtml();
            $html     = $markdown->render( $text );
            $warnings = array_merge( $warnings, $markdown->warnings() );
        }

        $sanitized = expMcpHtmlSanitizer::sanitize( $html );
        $warnings  = array_merge( $warnings, $sanitized['warnings'] );
        if ( $sanitized['errors'] )
        {
            return self::result( null, $sanitized['errors'], $warnings );
        }

        if ( isset( $options['images'] ) && is_callable( $options['images'] ) )
        {
            $resolved = self::resolveImages( $sanitized['html'], $options['images'] );
            $sanitized['html'] = $resolved['html'];
            $warnings  = array_merge( $warnings, $resolved['warnings'] );
        }

        $adapted  = expMcpEzoeHtmlAdapter::adapt( $sanitized['html'], self::customTags() );
        $warnings = array_merge( $warnings, $adapted['warnings'] );
        if ( $adapted['errors'] )
        {
            return self::result( null, $adapted['errors'], $warnings );
        }

        if ( trim( $adapted['html'] ) === '' )
        {
            $warnings[] = 'The input has no content: the attribute will be empty.';
        }

        list( $protected, $astral ) = expMcpEzoeHtmlAdapter::protectAstral( $adapted['html'] );
        if ( preg_match( '/[\x{10000}-\x{10FFFF}]/u', $protected ) )
        {
            return self::result( null, array( 'The text uses more distinct characters outside the Basic Multilingual Plane '
                                            . '(emoji and others) than can be carried through the XML text parser.' ), $warnings );
        }

        $parser = new expMcpRichTextInputParser( eZXMLInputParser::ERROR_NONE, eZXMLInputParser::ERROR_ALL );
        $parser->dryRun = !empty( $options['dry_run'] );
        // The Online Editor parser reads properties of detached nodes for
        // inline custom tags (structHandlerParagraph); the PHP warnings that
        // causes are its own and do not change the result, which is checked
        // below anyway. They are kept off the output (stdout is the MCP
        // channel); warnings from anywhere else go to the previous handler.
        $parserDir = dirname( ( new ReflectionClass( 'eZOEInputParser' ) )->getFileName() );
        $kernelDir = dirname( ( new ReflectionClass( 'eZXMLInputParser' ) )->getFileName() );
        $previousHandler = null;
        $previousHandler = set_error_handler( static function ( $severity, $message, $file = '', $line = 0 ) use ( $parserDir, $kernelDir, &$previousHandler )
        {
            if ( strpos( (string)$file, $parserDir ) === 0 || strpos( (string)$file, $kernelDir ) === 0 )
            {
                return true;
            }
            return is_callable( $previousHandler ) ? (bool)call_user_func( $previousHandler, $severity, $message, $file, $line ) : false;
        }, E_WARNING | E_NOTICE | E_DEPRECATED | E_USER_DEPRECATED );
        try
        {
            $document = $parser->process( $protected );
        }
        finally
        {
            restore_error_handler();
        }
        if ( !$document instanceof DOMDocument )
        {
            $errors[] = 'The XML text parser refused the input: ' . implode( ' ', self::plain( $parser->getMessages() ) );
            return self::result( null, $errors, $warnings );
        }

        list( $parserErrors, $parserWarnings ) = self::classifyMessages( $parser );
        $errors   = array_merge( $errors, $parserErrors );
        $warnings = array_merge( $warnings, $parserWarnings );

        $labels = array( 'objects' => 'object(s) that do not exist', 'nodes' => 'node(s) that do not exist',
                         'trash' => 'object(s) in the trash' );
        foreach ( $parser->getDeletedEmbedIDArray( true ) as $kind => $ids )
        {
            $errors[] = 'Embeds refer to ' . ( isset( $labels[$kind] ) ? $labels[$kind] : $kind ) . ': '
                      . implode( ', ', array_unique( $ids ) ) . '.';
        }

        $xml = expMcpEzoeHtmlAdapter::restoreAstral( eZXMLTextType::domString( $document ), $astral );

        $lost = self::compareText( $adapted['html'], $xml );
        if ( $lost !== null )
        {
            $errors[] = 'The XML text parser did not keep all of the text (' . $lost . '). The parser warnings say what it could not '
                      . 'place; check the structure of the input.';
        }

        return self::result( $errors ? null : $xml, $errors, $warnings );
    }

    /**
     * Hands the images of $xhtml to $callback and replaces the sources it maps.
     *
     * @return array{ html: string, warnings: list<string> }
     */
    private static function resolveImages( string $xhtml, callable $callback ): array
    {
        $images = self::collectImages( $xhtml );
        if ( $images === array() )
        {
            return array( 'html' => $xhtml, 'warnings' => array() );
        }
        $answer   = call_user_func( $callback, $images );
        $map      = is_array( $answer ) && isset( $answer['map'] ) && is_array( $answer['map'] ) ? $answer['map'] : array();
        $warnings = is_array( $answer ) && isset( $answer['warnings'] ) ? array_map( 'strval', (array)$answer['warnings'] ) : array();

        return array( 'html' => $map === array() ? $xhtml : self::replaceImageSources( $xhtml, $map ), 'warnings' => $warnings );
    }

    /**
     * The images of sanitized XHTML that an ezxmltext attribute cannot show
     * as they are: src not ezobject:// or eznode://, not inside a link. Each
     * src once, in document order.
     *
     * @return list<array{src: string, alt: string, title: string}>
     */
    public static function collectImages( string $xhtml ): array
    {
        $doc = self::fragment( $xhtml );
        if ( $doc === null )
        {
            return array();
        }
        $images = array();
        foreach ( $doc->getElementsByTagName( 'img' ) as $img )
        {
            $src = trim( $img->getAttribute( 'src' ) );
            if ( $src === '' || preg_match( '#^ez(object|node)://#i', $src ) || isset( $images[$src] ) )
            {
                continue;
            }
            for ( $ancestor = $img->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode )
            {
                if ( $ancestor->nodeName === 'a' )
                {
                    continue 2;
                }
            }
            $images[$src] = array( 'src' => $src, 'alt' => trim( $img->getAttribute( 'alt' ) ), 'title' => trim( $img->getAttribute( 'title' ) ) );
        }

        return array_values( $images );
    }

    /**
     * $xhtml with the src of every image replaced whose src is a key of $map.
     */
    public static function replaceImageSources( string $xhtml, array $map ): string
    {
        $doc = self::fragment( $xhtml );
        if ( $doc === null )
        {
            return $xhtml;
        }
        foreach ( $doc->getElementsByTagName( 'img' ) as $img )
        {
            $src = trim( $img->getAttribute( 'src' ) );
            if ( isset( $map[$src] ) && is_string( $map[$src] ) )
            {
                $img->setAttribute( 'src', $map[$src] );
            }
        }
        $out = '';
        foreach ( $doc->documentElement->childNodes as $child )
        {
            $out .= $doc->saveXML( $child );
        }

        return $out;
    }

    private static function fragment( string $xhtml ): ?DOMDocument
    {
        if ( trim( $xhtml ) === '' )
        {
            return null;
        }
        $doc = new DOMDocument( '1.0', 'UTF-8' );
        $previous = libxml_use_internal_errors( true );
        $loaded = $doc->loadXML( '<?xml version="1.0" encoding="UTF-8"?><root>' . $xhtml . '</root>', LIBXML_NONET );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );

        return $loaded ? $doc : null;
    }

    /** [RichText] MaxInputBytes when it is not set. */
    const DEFAULT_MAX_INPUT_BYTES = 1048576;

    /**
     * The largest text convert() takes, from expmcp.ini [RichText] MaxInputBytes.
     */
    public static function maxInputBytes(): int
    {
        try
        {
            if ( class_exists( 'eZINI' ) )
            {
                $ini = eZINI::instance( 'expmcp.ini' );
                if ( $ini->hasVariable( 'RichText', 'MaxInputBytes' ) && (int)$ini->variable( 'RichText', 'MaxInputBytes' ) > 0 )
                {
                    return (int)$ini->variable( 'RichText', 'MaxInputBytes' );
                }
            }
        }
        catch ( Throwable $e )
        {
        }
        return self::DEFAULT_MAX_INPUT_BYTES;
    }

    /**
     * @return array{ xml: ?string, errors: list<string>, warnings: list<string> }
     */
    private static function result( ?string $xml, array $errors, array $warnings ): array
    {
        return array( 'xml' => $xml, 'errors' => array_values( $errors ), 'warnings' => array_values( array_unique( $warnings ) ) );
    }

    /**
     * @return list<string>
     */
    private static function customTags(): array
    {
        $ini = eZINI::instance( 'content.ini' );
        $tags = $ini->hasVariable( 'CustomTagSettings', 'AvailableCustomTags' )
              ? $ini->variable( 'CustomTagSettings', 'AvailableCustomTags' ) : array();
        $tags = is_array( $tags ) ? array_values( array_filter( $tags, 'strlen' ) ) : array();
        // "quote" is used as a block tag; an installation that made it inline cannot take a block quote
        $inline = $ini->hasVariable( 'CustomTagSettings', 'IsInline' ) ? $ini->variable( 'CustomTagSettings', 'IsInline' ) : array();
        if ( is_array( $inline ) && isset( $inline['quote'] ) && $inline['quote'] === 'true' )
        {
            $tags = array_values( array_diff( $tags, array( 'quote' ) ) );
        }
        return $tags;
    }

    /**
     * Splits the parser's messages into errors and warnings.
     *
     * Errors: the plain messages of the publish handlers (a link to an
     * object or node that does not exist, an invalid e-mail address, a
     * script URL) and data errors (a class not allowed by content.ini).
     * Warnings: syntax and schema messages -- the parser moved or removed
     * markup; whether text was lost is checked separately. Two schema
     * messages are the parser's own bookkeeping and are left out: the
     * internal "children_required" attribute of custom tags and the "href"
     * a link carries until it is replaced by url_id/object_id/node_id.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function classifyMessages( expMcpRichTextInputParser $parser ): array
    {
        $noise = array(
            ezpI18n::tr( 'kernel/classes/datatypes/ezxmltext', "Attribute '%1' is not allowed in &lt;%2&gt; element.", false, array( 'children_required', 'custom' ) ),
            ezpI18n::tr( 'kernel/classes/datatypes/ezxmltext', "Attribute '%1' is not allowed in &lt;%2&gt; element.", false, array( 'href', 'link' ) ),
        );

        $errors   = array();
        $warnings = array();
        $typed    = array();
        foreach ( $parser->typedErrors as $entry )
        {
            $typed[] = $entry['message'];
            if ( in_array( $entry['message'], $noise, true ) )
            {
                continue;
            }
            $message = self::plainMessage( $entry['message'] );
            if ( $entry['type'] & eZXMLInputParser::ERROR_DATA )
            {
                $errors[] = 'XML text parser: ' . $message;
            }
            else
            {
                $warnings[] = 'XML text parser: ' . $message;
            }
        }

        foreach ( $parser->getMessages() as $message )
        {
            $index = array_search( $message, $typed, true );
            if ( $index !== false )
            {
                unset( $typed[$index] );
                continue;
            }
            $errors[] = 'XML text parser: ' . self::plainMessage( $message );
        }

        return array( array_values( array_unique( $errors ) ), array_values( array_unique( $warnings ) ) );
    }

    /**
     * @param list<string> $messages
     * @return list<string>
     */
    private static function plain( array $messages ): array
    {
        return array_map( array( __CLASS__, 'plainMessage' ), $messages );
    }

    /**
     * The parser's messages are HTML-escaped for the admin interface.
     */
    private static function plainMessage( string $message ): string
    {
        return html_entity_decode( $message, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    }

    /**
     * Compares the text that went into the parser with the text of its
     * result, ignoring whitespace (the parser trims and collapses it).
     *
     * @return string|null null when equal, otherwise a short description of the first difference
     */
    public static function compareText( string $inputHtml, string $outputXml ): ?string
    {
        $in  = self::textOf( '<?xml version="1.0" encoding="UTF-8"?><root>' . $inputHtml . '</root>' );
        $out = self::textOf( $outputXml );
        if ( $in === null || $out === null )
        {
            return 'the text could not be compared';
        }
        if ( $in === $out )
        {
            return null;
        }
        $length = min( strlen( $in ), strlen( $out ) );
        $at = 0;
        while ( $at < $length && $in[$at] === $out[$at] )
        {
            $at++;
        }
        // back to the start of a UTF-8 character
        while ( $at > 0 && ( ord( $in[$at] ?? "\0" ) & 0xC0 ) === 0x80 )
        {
            $at--;
        }
        $expected = mb_substr( substr( $in, $at ), 0, 40, 'UTF-8' );
        return $expected === '' ? 'the result has text the input did not have'
                                : 'missing or changed from "' . $expected . '" on, whitespace ignored';
    }

    private static function textOf( string $xml ): ?string
    {
        $doc = new DOMDocument( '1.0', 'UTF-8' );
        $previous = libxml_use_internal_errors( true );
        $loaded = $doc->loadXML( $xml, LIBXML_NONET );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        if ( !$loaded )
        {
            return null;
        }
        return preg_replace( '/[\s\x{00A0}\x{200B}]+/u', '', $doc->documentElement->textContent );
    }
}
