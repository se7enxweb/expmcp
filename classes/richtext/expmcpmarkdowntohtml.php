<?php
/**
 * Markdown to HTML, kernel-free and without a library.
 *
 * The HTML it returns is not trusted and not final: it goes through
 * expMcpHtmlSanitizer like any HTML given directly, so raw HTML inside the
 * Markdown is treated exactly as HTML input is.
 *
 * Supported subset (CommonMark rules where they matter, simplified where
 * the result for an ezxmltext attribute would be the same):
 *  - ATX headings (# to ######, optional closing #) and setext headings
 *    (=== for level 1, --- for level 2);
 *  - paragraphs; hard line breaks (two trailing spaces or a backslash at the
 *    end of the line); soft breaks stay a line break in the source;
 *  - emphasis and strong emphasis with * and _ (delimiter runs, left/right
 *    flanking, the rule of three), nested;
 *  - inline code (backtick runs of any length);
 *  - fenced code blocks (``` and ~~~, info string ignored) and indented
 *    code blocks (four spaces);
 *  - links: inline [text](url "title"), reference links [text][ref], [text][]
 *    and [ref] with definitions "[ref]: url "title"" anywhere outside code,
 *    autolinks <https://...> and <name@example.org>, and bare http(s)://
 *    and www. URLs (the GFM extension);
 *  - images ![alt](src "title") -- rendered as <img>; what an ezxmltext
 *    attribute can make of it is decided later (expMcpEzoeHtmlAdapter);
 *  - block quotes (nested, lazy continuation);
 *  - bullet (-, *, +) and ordered (1. or 1)) lists, nested by indentation,
 *    tight and loose; an ordered list keeps its start number as "start";
 *  - GFM tables (header row, delimiter row, alignment colons accepted and
 *    ignored, \| for a literal pipe);
 *  - thematic breaks (---, ***, ___);
 *  - backslash escapes of ASCII punctuation;
 *  - HTML entities (&amp;, &copy;, &#169;, &#xA9;) are kept as entities,
 *    a lone & is escaped;
 *  - raw HTML: block-level HTML (a line starting with a block tag or a
 *    comment, up to the next blank line) and inline tags pass through.
 *
 * Not supported: footnotes, task list markers (rendered as text), strike-
 * through with ~~ (text is kept with the tildes), definition lists, math.
 */
class expMcpMarkdownToHtml
{
    /** Tag names that start an HTML block (CommonMark kind 6 plus kind 1). */
    const HTML_BLOCK_TAGS = 'address|article|aside|blockquote|body|caption|center|col|colgroup|dd|details|dialog|dir|div|dl|dt|'
                          . 'fieldset|figcaption|figure|footer|form|frame|frameset|h1|h2|h3|h4|h5|h6|head|header|hr|html|iframe|'
                          . 'legend|li|link|main|menu|nav|noframes|object|ol|optgroup|option|p|param|pre|script|section|source|'
                          . 'style|summary|table|tbody|td|textarea|tfoot|th|thead|title|tr|track|ul';

    /**
     * Deepest nesting of block quotes and lists (together), and of link and
     * image labels. Deeper markers stay text (reported). Keeps the recursion
     * of this parser, of the HTML parser and of the XML text parser bounded.
     */
    const MAX_NESTING = 32;

    /** @var array<string, array{0: string, 1: ?string}> link reference definitions, normalized label => (url, title) */
    private $references = array();

    /** @var int current block nesting */
    private $depth = 0;

    /** @var array<string, string> */
    private $warnings = array();

    /**
     * @param string $markdown
     * @return string HTML fragment
     */
    public static function convert( string $markdown ): string
    {
        $converter = new self();
        return $converter->render( $markdown );
    }

    /**
     * What render() could not take as Markdown (nesting too deep).
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        return array_values( $this->warnings );
    }

    /**
     * @param string $markdown
     * @return string
     */
    public function render( string $markdown ): string
    {
        $markdown = str_replace( array( "\r\n", "\r" ), "\n", $markdown );
        // a BOM or NUL bytes have no place in the text
        $markdown = str_replace( array( "\xEF\xBB\xBF", "\0" ), array( '', "\xEF\xBF\xBD" ), $markdown );
        $lines = explode( "\n", $markdown );
        foreach ( $lines as $i => $line )
        {
            $lines[$i] = self::expandTabs( $line );
        }
        $lines = $this->extractReferences( $lines );

        return $this->renderBlocks( $this->parseBlocks( $lines ), false );
    }

    // ---------------------------------------------------------------------
    // block level
    // ---------------------------------------------------------------------

    /**
     * Parses lines into a list of blocks.
     *
     * @param list<string> $lines
     * @return list<array> each array( 'type' => ..., ... )
     */
    private function parseBlocks( array $lines ): array
    {
        $blocks = array();
        $count  = count( $lines );
        $i      = 0;
        while ( $i < $count )
        {
            $line = $lines[$i];

            if ( self::isBlank( $line ) )
            {
                $i++;
                continue;
            }

            // fenced code
            if ( preg_match( '/^( {0,3})(`{3,}|~{3,})(.*)$/', $line, $m )
                 && !( $m[2][0] === '`' && strpos( $m[3], '`' ) !== false ) )
            {
                $indent = strlen( $m[1] );
                $fence  = $m[2];
                $code   = array();
                $i++;
                while ( $i < $count )
                {
                    if ( preg_match( '/^ {0,3}(' . preg_quote( $fence[0], '/' ) . '{' . strlen( $fence ) . ',})\s*$/', $lines[$i] ) )
                    {
                        $i++;
                        break;
                    }
                    $code[] = self::stripIndent( $lines[$i], $indent );
                    $i++;
                }
                $blocks[] = array( 'type' => 'code', 'text' => implode( "\n", $code ) );
                continue;
            }

            // indented code
            if ( preg_match( '/^ {4}/', $line ) )
            {
                $code = array();
                while ( $i < $count && ( self::isBlank( $lines[$i] ) || preg_match( '/^ {4}/', $lines[$i] ) ) )
                {
                    $code[] = self::stripIndent( $lines[$i], 4 );
                    $i++;
                }
                while ( $code && self::isBlank( end( $code ) ) )
                {
                    array_pop( $code );
                }
                $blocks[] = array( 'type' => 'code', 'text' => implode( "\n", $code ) );
                continue;
            }

            // ATX heading
            if ( preg_match( '/^ {0,3}(#{1,6})(?:[ ]+(.*?))?(?:[ ]+#+)?[ ]*$/', $line, $m ) )
            {
                $text = isset( $m[2] ) ? $m[2] : '';
                if ( preg_match( '/^#+$/', $text ) )
                {
                    $text = '';
                }
                $blocks[] = array( 'type' => 'heading', 'level' => strlen( $m[1] ), 'text' => $text );
                $i++;
                continue;
            }

            // thematic break
            if ( self::isThematicBreak( $line ) )
            {
                $blocks[] = array( 'type' => 'hr' );
                $i++;
                continue;
            }

            // block quote
            if ( preg_match( '/^ {0,3}>/', $line ) && $this->nestingAllowed() )
            {
                $inner = array();
                $lazyAllowed = false;
                while ( $i < $count )
                {
                    if ( preg_match( '/^ {0,3}> ?(.*)$/', $lines[$i], $m ) )
                    {
                        $inner[] = $m[1];
                        $lazyAllowed = !self::isBlank( $m[1] ) && !preg_match( '/^ {0,3}(`{3,}|~{3,})/', $m[1] );
                        $i++;
                        continue;
                    }
                    if ( $lazyAllowed && !self::isBlank( $lines[$i] ) && !$this->startsBlock( $lines[$i] ) )
                    {
                        $inner[] = $lines[$i];
                        $i++;
                        continue;
                    }
                    break;
                }
                $this->depth++;
                $blocks[] = array( 'type' => 'quote', 'blocks' => $this->parseBlocks( $inner ) );
                $this->depth--;
                continue;
            }

            // list
            if ( self::listMarker( $line ) !== null && $this->nestingAllowed() )
            {
                list( $block, $i ) = $this->parseList( $lines, $i );
                $blocks[] = $block;
                continue;
            }

            // HTML block
            if ( self::startsHtmlBlock( $line ) )
            {
                $html = array();
                $rawText = preg_match( '/^ {0,3}<(script|pre|style|textarea)(\s|>|$)/i', $line, $m ) ? strtolower( $m[1] ) : null;
                $comment = $rawText === null && preg_match( '/^ {0,3}<!--/', $line );
                while ( $i < $count )
                {
                    $current = $lines[$i];
                    if ( $rawText === null && !$comment && self::isBlank( $current ) )
                    {
                        break;
                    }
                    $html[] = $current;
                    $i++;
                    if ( $rawText !== null && stripos( $current, '</' . $rawText . '>' ) !== false )
                    {
                        break;
                    }
                    if ( $comment && strpos( $current, '-->' ) !== false )
                    {
                        break;
                    }
                }
                $blocks[] = array( 'type' => 'html', 'html' => implode( "\n", $html ) );
                continue;
            }

            // GFM table
            if ( $i + 1 < $count && strpos( $line, '|' ) !== false )
            {
                $header = self::splitTableRow( $line );
                $align  = self::tableDelimiter( $lines[$i + 1] );
                if ( $align !== null && count( $align ) === count( $header ) )
                {
                    $rows = array();
                    $i += 2;
                    while ( $i < $count && !self::isBlank( $lines[$i] ) && !$this->startsBlock( $lines[$i] ) )
                    {
                        $cells = self::splitTableRow( $lines[$i] );
                        $cells = array_slice( array_pad( $cells, count( $header ), '' ), 0, count( $header ) );
                        $rows[] = $cells;
                        $i++;
                    }
                    $blocks[] = array( 'type' => 'table', 'header' => $header, 'rows' => $rows );
                    continue;
                }
            }

            // paragraph, possibly a setext heading
            $text = array( $line );
            $i++;
            $setext = 0;
            while ( $i < $count )
            {
                $current = $lines[$i];
                if ( self::isBlank( $current ) )
                {
                    break;
                }
                if ( preg_match( '/^ {0,3}(=+|-+)[ ]*$/', $current, $m ) )
                {
                    $setext = $m[1][0] === '=' ? 1 : 2;
                    $i++;
                    break;
                }
                if ( $this->startsBlock( $current, true ) )
                {
                    break;
                }
                $text[] = $current;
                $i++;
            }
            if ( $setext )
            {
                $blocks[] = array( 'type' => 'heading', 'level' => $setext, 'text' => trim( implode( "\n", $text ) ) );
            }
            else
            {
                $blocks[] = array( 'type' => 'paragraph', 'text' => implode( "\n", $text ) );
            }
        }

        return $blocks;
    }

    /**
     * Parses a list starting at line $start.
     *
     * @param list<string> $lines
     * @param int $start
     * @return array{0: array, 1: int} the block and the index of the first line after it
     */
    private function parseList( array $lines, int $start ): array
    {
        $count  = count( $lines );
        $first  = self::listMarker( $lines[$start] );
        $items  = array();
        $loose  = false;
        $i      = $start;

        while ( $i < $count )
        {
            $marker = self::listMarker( $lines[$i] );
            if ( $marker === null || $marker['ordered'] !== $first['ordered'] || $marker['char'] !== $first['char'] )
            {
                break;
            }

            $contentIndent = $marker['contentIndent'];
            $itemLines = array( $marker['content'] );
            $i++;
            $pendingBlank = 0;
            $lastWasText  = !self::isBlank( $marker['content'] );
            while ( $i < $count )
            {
                $current = $lines[$i];
                if ( self::isBlank( $current ) )
                {
                    $pendingBlank++;
                    $lastWasText = false;
                    $i++;
                    continue;
                }
                $indent = strlen( $current ) - strlen( ltrim( $current, ' ' ) );
                if ( $indent >= $contentIndent )
                {
                    for ( $b = 0; $b < $pendingBlank; $b++ )
                    {
                        $itemLines[] = '';
                    }
                    if ( $pendingBlank )
                    {
                        $loose = true;
                    }
                    $pendingBlank = 0;
                    $itemLines[] = substr( $current, $contentIndent );
                    $lastWasText = true;
                    $i++;
                    continue;
                }
                if ( $pendingBlank === 0 && $lastWasText && !$this->startsBlock( $current ) )
                {
                    // lazy continuation of the item's paragraph
                    $itemLines[] = ltrim( $current, ' ' );
                    $i++;
                    continue;
                }
                break;
            }

            $this->depth++;
            $items[] = $this->parseBlocks( $itemLines );
            $this->depth--;

            if ( $pendingBlank > 0 )
            {
                // blank lines after the item: the list goes on only with a sibling
                $next = $i < $count ? self::listMarker( $lines[$i] ) : null;
                if ( $next !== null && $next['ordered'] === $first['ordered'] && $next['char'] === $first['char'] )
                {
                    $loose = true;
                    continue;
                }
                // give the blank line back to the caller
                $i -= $pendingBlank;
                break;
            }
        }

        // an item with several blocks separated by blank lines makes the list loose
        return array( array( 'type'    => 'list',
                             'ordered' => $first['ordered'],
                             'start'   => $first['start'],
                             'loose'   => $loose,
                             'items'   => $items ), $i );
    }

    /**
     * @param string $line
     * @return array{ordered: bool, char: string, start: int, content: string, contentIndent: int}|null
     */
    /**
     * Whether another level of quote or list may open; reports once when not.
     */
    private function nestingAllowed(): bool
    {
        if ( $this->depth < self::MAX_NESTING )
        {
            return true;
        }
        $this->warnings['nesting'] = 'Block quotes and lists nest deeper than ' . self::MAX_NESTING
                                   . ' levels; the deeper markers were kept as text.';
        return false;
    }

    private static function listMarker( string $line ): ?array
    {
        if ( self::isThematicBreak( $line ) )
        {
            return null;
        }
        if ( !preg_match( '/^( {0,3})([-*+]|(\d{1,9})([.)]))( +|$)(.*)$/', $line, $m ) )
        {
            return null;
        }
        $indent  = strlen( $m[1] );
        $ordered = $m[3] !== '';
        $marker  = $m[2];
        $spaces  = strlen( $m[5] );
        $content = $m[6];
        if ( $content === '' )
        {
            $spaces = 1;
        }
        elseif ( $spaces > 4 )
        {
            // the content starts with indented code: one space belongs to the marker
            $content = str_repeat( ' ', $spaces - 1 ) . $content;
            $spaces  = 1;
        }

        return array( 'ordered'       => $ordered,
                      'char'          => $ordered ? $m[4] : $marker,
                      'start'         => $ordered ? (int)$m[3] : 1,
                      'content'       => $content,
                      'contentIndent' => $indent + strlen( $marker ) + $spaces );
    }

    /**
     * Whether a line starts a block that ends (interrupts) a paragraph.
     *
     * @param string $line
     * @param bool $inParagraph true when the line would otherwise continue a paragraph:
     *        only a bullet item or an ordered item starting at 1, with content, interrupts it
     * @return bool
     */
    private function startsBlock( string $line, bool $inParagraph = false ): bool
    {
        if ( preg_match( '/^ {0,3}(#{1,6})( |$)/', $line )
             || preg_match( '/^ {0,3}(`{3,}|~{3,})/', $line )
             || preg_match( '/^ {0,3}>/', $line )
             || self::isThematicBreak( $line )
             || self::startsHtmlBlock( $line ) )
        {
            return true;
        }
        $marker = self::listMarker( $line );
        if ( $marker !== null )
        {
            if ( !$inParagraph )
            {
                return true;
            }
            return $marker['content'] !== '' && ( !$marker['ordered'] || $marker['start'] === 1 );
        }

        return false;
    }

    private static function startsHtmlBlock( string $line ): bool
    {
        return (bool)preg_match( '/^ {0,3}(<!--|<\/?(' . self::HTML_BLOCK_TAGS . ')(\s|\/?>|$))/i', $line );
    }

    private static function isThematicBreak( string $line ): bool
    {
        return (bool)preg_match( '/^ {0,3}([-*_])([ ]*\1){2,}[ ]*$/', $line );
    }

    private static function isBlank( string $line ): bool
    {
        return trim( $line, " \t" ) === '';
    }

    private static function expandTabs( string $line ): string
    {
        if ( strpos( $line, "\t" ) === false )
        {
            return $line;
        }
        $out = '';
        $length = strlen( $line );
        for ( $i = 0; $i < $length; $i++ )
        {
            $char = $line[$i];
            if ( $char === "\t" )
            {
                $out .= str_repeat( ' ', 4 - ( strlen( $out ) % 4 ) );
            }
            else
            {
                $out .= $char;
            }
        }
        return $out;
    }

    private static function stripIndent( string $line, int $indent ): string
    {
        $i = 0;
        while ( $i < $indent && isset( $line[$i] ) && $line[$i] === ' ' )
        {
            $i++;
        }
        return (string)substr( $line, $i );
    }

    /**
     * @param string $line
     * @return list<string>
     */
    private static function splitTableRow( string $line ): array
    {
        $line = trim( $line );
        if ( $line !== '' && $line[0] === '|' )
        {
            $line = substr( $line, 1 );
        }
        if ( substr( $line, -1 ) === '|' && substr( $line, -2 ) !== '\\|' )
        {
            $line = substr( $line, 0, -1 );
        }
        $cells = preg_split( '/(?<!\\\\)\|/', $line );
        $out = array();
        foreach ( $cells as $cell )
        {
            $out[] = trim( str_replace( '\\|', '|', $cell ) );
        }
        return $out;
    }

    /**
     * @param string $line
     * @return list<string>|null alignment per column ('', 'left', 'center', 'right'), null when no delimiter row
     */
    private static function tableDelimiter( string $line ): ?array
    {
        if ( strpos( $line, '-' ) === false || !preg_match( '/^[\s|:\-]+$/', $line ) )
        {
            return null;
        }
        $align = array();
        foreach ( self::splitTableRow( $line ) as $cell )
        {
            if ( !preg_match( '/^(:?)-+(:?)$/', $cell, $m ) )
            {
                return null;
            }
            $align[] = $m[1] && $m[2] ? 'center' : ( $m[2] ? 'right' : ( $m[1] ? 'left' : '' ) );
        }
        return $align;
    }

    /**
     * Removes link reference definitions (outside code blocks) and remembers them.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private function extractReferences( array $lines ): array
    {
        $out = array();
        $fence = null;
        $previousBlank = true;
        foreach ( $lines as $line )
        {
            if ( $fence !== null )
            {
                if ( preg_match( '/^ {0,3}(' . preg_quote( $fence[0], '/' ) . '{' . strlen( $fence ) . ',})\s*$/', $line ) )
                {
                    $fence = null;
                }
                $out[] = $line;
                continue;
            }
            if ( preg_match( '/^ {0,3}(`{3,}|~{3,})/', $line, $m ) )
            {
                $fence = $m[1];
                $out[] = $line;
                $previousBlank = false;
                continue;
            }
            if ( $previousBlank
                 && preg_match( '/^ {0,3}\[((?:[^\]\\\\]|\\\\.){1,999})\]:[ ]*(<[^<>\n]*>|\S+)(?:[ ]+("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|\((?:[^()\\\\]|\\\\.)*\)))?[ ]*$/', $line, $m ) )
            {
                $label = self::normalizeLabel( $m[1] );
                if ( $label !== '' && !isset( $this->references[$label] ) )
                {
                    $url = $m[2];
                    if ( $url[0] === '<' )
                    {
                        $url = substr( $url, 1, -1 );
                    }
                    $title = isset( $m[3] ) && $m[3] !== '' ? self::unescape( substr( $m[3], 1, -1 ) ) : null;
                    $this->references[$label] = array( self::unescape( $url ), $title );
                }
                // a definition keeps the "after a blank line" state for the next definition
                continue;
            }
            $previousBlank = self::isBlank( $line ) || preg_match( '/^ {0,3}(#{1,6})( |$)/', $line );
            $out[] = $line;
        }
        return $out;
    }

    private static function normalizeLabel( string $label ): string
    {
        return mb_strtolower( trim( preg_replace( '/\s+/u', ' ', $label ) ), 'UTF-8' );
    }

    /**
     * @param list<array> $blocks
     * @param bool $tight render paragraphs without <p> (items of a tight list)
     * @return string
     */
    private function renderBlocks( array $blocks, bool $tight ): string
    {
        $html = array();
        foreach ( $blocks as $block )
        {
            switch ( $block['type'] )
            {
                case 'paragraph':
                    $inline = $this->inline( trim( $block['text'] ) );
                    $html[] = $tight ? $inline : '<p>' . $inline . '</p>';
                    break;

                case 'heading':
                    $html[] = '<h' . $block['level'] . '>' . $this->inline( trim( $block['text'] ) ) . '</h' . $block['level'] . '>';
                    break;

                case 'code':
                    $html[] = '<pre><code>' . self::escape( $block['text'] ) . '</code></pre>';
                    break;

                case 'hr':
                    $html[] = '<hr />';
                    break;

                case 'quote':
                    $html[] = '<blockquote>' . $this->renderBlocks( $block['blocks'], false ) . '</blockquote>';
                    break;

                case 'html':
                    $html[] = $block['html'];
                    break;

                case 'table':
                    $rows = array( '<thead><tr>' );
                    foreach ( $block['header'] as $cell )
                    {
                        $rows[] = '<th>' . $this->inline( $cell ) . '</th>';
                    }
                    $rows[] = '</tr></thead>';
                    if ( $block['rows'] )
                    {
                        $rows[] = '<tbody>';
                        foreach ( $block['rows'] as $row )
                        {
                            $rows[] = '<tr>';
                            foreach ( $row as $cell )
                            {
                                $rows[] = '<td>' . $this->inline( $cell ) . '</td>';
                            }
                            $rows[] = '</tr>';
                        }
                        $rows[] = '</tbody>';
                    }
                    $html[] = '<table>' . implode( '', $rows ) . '</table>';
                    break;

                case 'list':
                    $tag   = $block['ordered'] ? 'ol' : 'ul';
                    $start = $block['ordered'] && $block['start'] !== 1 ? ' start="' . $block['start'] . '"' : '';
                    $items = array();
                    foreach ( $block['items'] as $itemBlocks )
                    {
                        $items[] = '<li>' . $this->renderBlocks( $itemBlocks, !$block['loose'] ) . '</li>';
                    }
                    $html[] = '<' . $tag . $start . '>' . implode( '', $items ) . '</' . $tag . '>';
                    break;
            }
        }
        return implode( "\n", $html );
    }

    // ---------------------------------------------------------------------
    // inline level
    // ---------------------------------------------------------------------

    /**
     * Renders inline Markdown to HTML.
     *
     * @param string $text
     * @param bool $inLink true inside a link text: no nested links, no bare URLs
     * @param int $depth nesting of link/image labels
     * @return string
     */
    private function inline( string $text, bool $inLink = false, int $depth = 0 ): string
    {
        $nodes    = array();
        $buffer   = '';
        $length   = strlen( $text );
        $i        = 0;
        $runs     = self::backtickRuns( $text );
        $brackets = null;

        $flush = function () use ( &$buffer, &$nodes, $inLink )
        {
            if ( $buffer !== '' )
            {
                $nodes[] = array( 't' => 'html', 'v' => $inLink ? self::escape( $buffer ) : self::bareLinks( $buffer ) );
                $buffer = '';
            }
        };

        while ( $i < $length )
        {
            $char = $text[$i];

            // backslash escape / hard break
            if ( $char === '\\' && $i + 1 < $length )
            {
                $next = $text[$i + 1];
                if ( $next === "\n" )
                {
                    $flush();
                    $nodes[] = array( 't' => 'html', 'v' => "<br />\n" );
                    $i += 2;
                    continue;
                }
                if ( strpos( '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~', $next ) !== false )
                {
                    $flush();
                    $nodes[] = array( 't' => 'html', 'v' => self::escape( $next ) );
                    $i += 2;
                    continue;
                }
            }

            // hard break by two trailing spaces
            if ( $char === "\n" )
            {
                // Trailing spaces are counted from the end, and the buffer is
                // changed in place: a regex or rtrim() over the whole buffer
                // on every line would make long paragraphs quadratic.
                $bufferLength = strlen( $buffer );
                $trailing     = 0;
                while ( $trailing < $bufferLength && $buffer[$bufferLength - 1 - $trailing] === ' ' )
                {
                    $trailing++;
                }
                if ( $trailing >= 2 )
                {
                    $buffer = rtrim( $buffer, ' ' );
                    $flush();
                    $nodes[] = array( 't' => 'html', 'v' => "<br />\n" );
                }
                elseif ( $trailing === 1 )
                {
                    $buffer[$bufferLength - 1] = "\n";
                }
                else
                {
                    $buffer .= "\n";
                }
                $i++;
                // leading spaces of the next line are not content
                while ( $i < $length && $text[$i] === ' ' )
                {
                    $i++;
                }
                continue;
            }

            // code span
            if ( $char === '`' )
            {
                $run = strspn( $text, '`', $i );
                $close = self::nextRun( $runs, $run, $i + $run );
                if ( $close !== null )
                {
                    $code = str_replace( "\n", ' ', substr( $text, $i + $run, $close - $i - $run ) );
                    if ( strlen( $code ) > 1 && $code[0] === ' ' && substr( $code, -1 ) === ' ' && trim( $code ) !== '' )
                    {
                        $code = substr( $code, 1, -1 );
                    }
                    $flush();
                    $nodes[] = array( 't' => 'html', 'v' => '<code>' . self::escape( $code ) . '</code>' );
                    $i = $close + $run;
                    continue;
                }
                $buffer .= str_repeat( '`', $run );
                $i += $run;
                continue;
            }

            // autolink, raw inline HTML
            if ( $char === '<' )
            {
                if ( preg_match( '/\G<([A-Za-z][A-Za-z0-9+.\-]{1,31}:[^<>\x00-\x20]*)>/', $text, $m, 0, $i ) )
                {
                    $flush();
                    $nodes[] = array( 't' => 'html', 'v' => $inLink ? self::escape( $m[1] )
                                                                    : '<a href="' . self::escapeUrl( $m[1] ) . '">' . self::escape( $m[1] ) . '</a>' );
                    $i += strlen( $m[0] );
                    continue;
                }
                if ( preg_match( '/\G<([A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~\-]+@[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?)*)>/', $text, $m, 0, $i ) )
                {
                    $flush();
                    $nodes[] = array( 't' => 'html', 'v' => $inLink ? self::escape( $m[1] )
                                                                    : '<a href="mailto:' . self::escapeUrl( $m[1] ) . '">' . self::escape( $m[1] ) . '</a>' );
                    $i += strlen( $m[0] );
                    continue;
                }
                if ( preg_match( '/\G(?:<[A-Za-z][A-Za-z0-9\-]*(?:\s+[A-Za-z_:][A-Za-z0-9_.:\-]*(?:\s*=\s*(?:[^\s"\'=<>`]+|\'[^\']*\'|"[^"]*"))?)*\s*\/?>|<\/[A-Za-z][A-Za-z0-9\-]*\s*>|<!--.*?-->)/s', $text, $m, 0, $i ) )
                {
                    $flush();
                    $nodes[] = array( 't' => 'html', 'v' => $m[0] );
                    $i += strlen( $m[0] );
                    continue;
                }
                $buffer .= '<';
                $i++;
                continue;
            }

            // entity
            if ( $char === '&' && preg_match( '/^&(?:[A-Za-z][A-Za-z0-9]{1,31}|#[0-9]{1,7}|#[xX][0-9A-Fa-f]{1,6});/', substr( $text, $i, 40 ), $m ) )
            {
                $flush();
                $nodes[] = array( 't' => 'html', 'v' => $m[0] );
                $i += strlen( $m[0] );
                continue;
            }

            // link or image
            if ( $char === '[' || ( $char === '!' && $i + 1 < $length && $text[$i + 1] === '[' ) )
            {
                $isImage = $char === '!';
                $open    = $isImage ? $i + 1 : $i;
                $link    = null;
                if ( $depth < self::MAX_NESTING && ( $isImage || !$inLink ) )
                {
                    if ( $brackets === null )
                    {
                        $brackets = self::matchBrackets( $text, $runs );
                    }
                    $link = $this->parseLink( $text, $open, $brackets );
                }
                elseif ( $depth >= self::MAX_NESTING )
                {
                    $this->warnings['labels'] = 'Link or image labels nest deeper than ' . self::MAX_NESTING
                                              . ' levels; the deeper ones were kept as text.';
                }
                if ( $link !== null )
                {
                    $flush();
                    if ( $isImage )
                    {
                        // the plain text of the label; a nested image counts with its alt text
                        $labelHtml = preg_replace( '/<img\b[^>]*\balt="([^"]*)"[^>]*>/', '$1', $this->inline( $link['label'], true, $depth + 1 ) );
                        $alt = trim( html_entity_decode( strip_tags( (string)$labelHtml ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
                        $nodes[] = array( 't' => 'html', 'v' => '<img src="' . self::escapeUrl( $link['url'] ) . '" alt="' . self::escape( $alt ) . '"'
                                                              . ( $link['title'] !== null ? ' title="' . self::escape( $link['title'] ) . '"' : '' ) . ' />' );
                    }
                    else
                    {
                        $nodes[] = array( 't' => 'html', 'v' => '<a href="' . self::escapeUrl( $link['url'] ) . '"'
                                                              . ( $link['title'] !== null ? ' title="' . self::escape( $link['title'] ) . '"' : '' ) . '>'
                                                              . $this->inline( $link['label'], true, $depth + 1 ) . '</a>' );
                    }
                    $i = $link['end'];
                    continue;
                }
                $buffer .= $char;
                $i++;
                continue;
            }

            // emphasis delimiter run
            if ( $char === '*' || $char === '_' )
            {
                $run    = strspn( $text, $char, $i );
                $before = $i > 0 ? self::charBefore( $text, $i ) : ' ';
                $after  = $i + $run < $length ? self::charAt( $text, $i + $run ) : ' ';
                $wsBefore    = self::isWhitespace( $before );
                $wsAfter     = self::isWhitespace( $after );
                $punctBefore = self::isPunctuation( $before );
                $punctAfter  = self::isPunctuation( $after );
                $left  = !$wsAfter && ( !$punctAfter || $wsBefore || $punctBefore );
                $right = !$wsBefore && ( !$punctBefore || $wsAfter || $punctAfter );
                if ( $char === '*' )
                {
                    $canOpen  = $left;
                    $canClose = $right;
                }
                else
                {
                    $canOpen  = $left && ( !$right || $punctBefore );
                    $canClose = $right && ( !$left || $punctAfter );
                }
                $flush();
                $nodes[] = array( 't' => 'delim', 'c' => $char, 'n' => $run, 'orig' => $run,
                                  'open' => $canOpen, 'close' => $canClose, 'pre' => array(), 'post' => array() );
                $i += $run;
                continue;
            }

            $buffer .= $char;
            $i++;
        }
        $flush();

        return self::renderInlineNodes( self::processEmphasis( $nodes ) );
    }

    /**
     * Start positions of the backtick runs of $text, by run length.
     *
     * @return array<int, list<int>>
     */
    private static function backtickRuns( string $text ): array
    {
        $runs = array();
        if ( strpos( $text, '`' ) !== false && preg_match_all( '/`+/', $text, $m, PREG_OFFSET_CAPTURE ) )
        {
            foreach ( $m[0] as $match )
            {
                $runs[strlen( $match[0] )][] = $match[1];
            }
        }
        return $runs;
    }

    /**
     * @return int|null start of the first run of exactly $length backticks at or after $from
     */
    private static function nextRun( array $runs, int $length, int $from ): ?int
    {
        if ( !isset( $runs[$length] ) )
        {
            return null;
        }
        $list = $runs[$length];
        $low  = 0;
        $high = count( $list );
        while ( $low < $high )
        {
            $mid = ( $low + $high ) >> 1;
            if ( $list[$mid] < $from )
            {
                $low = $mid + 1;
            }
            else
            {
                $high = $mid;
            }
        }
        return $low < count( $list ) ? $list[$low] : null;
    }

    /**
     * The matching "]" of every "[" in one pass (escapes and code spans
     * skipped), so an unmatched "[" does not cost a scan to the end each.
     *
     * @return array<int, int> position of "[" => position of its "]"
     */
    private static function matchBrackets( string $text, array $runs ): array
    {
        $map    = array();
        $stack  = array();
        $length = strlen( $text );
        for ( $i = 0; $i < $length; $i++ )
        {
            $char = $text[$i];
            if ( $char === '\\' )
            {
                $i++;
                continue;
            }
            if ( $char === '`' )
            {
                $run = strspn( $text, '`', $i );
                $end = self::nextRun( $runs, $run, $i + $run );
                $i = $end !== null ? $end + $run - 1 : $i + $run - 1;
                continue;
            }
            if ( $char === '[' )
            {
                $stack[] = $i;
            }
            elseif ( $char === ']' && $stack )
            {
                $map[array_pop( $stack )] = $i;
            }
        }
        return $map;
    }

    /**
     * Parses [label](url "title"), [label][ref], [label][] and [label] at $open (the "[").
     *
     * @param array<int, int> $brackets from matchBrackets()
     * @return array{label: string, url: string, title: ?string, end: int}|null
     */
    private function parseLink( string $text, int $open, array $brackets ): ?array
    {
        if ( !isset( $brackets[$open] ) )
        {
            return null;
        }
        $length = strlen( $text );
        $close  = $brackets[$open];
        $label = substr( $text, $open + 1, $close - $open - 1 );
        $after = $close + 1;

        // inline: (url "title")
        if ( $after < $length && $text[$after] === '(' )
        {
            if ( preg_match( '/\G\(\s*(?:<((?:[^<>\n\\\\]|\\\\.)*)>|((?:[^\s()\\\\]|\\\\.|\((?:[^\s()\\\\]|\\\\.)*\))*))(?:\s+("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|\((?:[^()\\\\]|\\\\.)*\)))?\s*\)/s', $text, $m, 0, $after ) )
            {
                $url   = isset( $m[1] ) && $m[1] !== '' ? $m[1] : ( isset( $m[2] ) ? $m[2] : '' );
                $title = isset( $m[3] ) && $m[3] !== '' ? self::unescape( substr( $m[3], 1, -1 ) ) : null;
                return array( 'label' => $label, 'url' => self::unescape( $url ), 'title' => $title, 'end' => $after + strlen( $m[0] ) );
            }
        }

        // full reference [label][ref] or collapsed [label][]
        if ( $after < $length && $text[$after] === '[' && preg_match( '/\G\[((?:[^\]\\\\]|\\\\.)*)\]/', $text, $m, 0, $after ) )
        {
            $ref = self::normalizeLabel( $m[1] === '' ? $label : $m[1] );
            if ( isset( $this->references[$ref] ) )
            {
                return array( 'label' => $label, 'url' => $this->references[$ref][0], 'title' => $this->references[$ref][1],
                              'end' => $after + strlen( $m[0] ) );
            }
            return null;
        }

        // shortcut reference [label]
        $ref = self::normalizeLabel( $label );
        if ( isset( $this->references[$ref] ) )
        {
            return array( 'label' => $label, 'url' => $this->references[$ref][0], 'title' => $this->references[$ref][1], 'end' => $after );
        }

        return null;
    }

    /**
     * Matches emphasis delimiters: CommonMark "process emphasis" with a
     * linked delimiter stack and openers_bottom, so the work stays linear
     * (links are already atomic nodes, there is no bracket stack).
     *
     * @param list<array> $nodes
     * @return list<array>
     */
    private static function processEmphasis( array $nodes ): array
    {
        $stack = array();
        foreach ( $nodes as $index => $node )
        {
            if ( $node['t'] === 'delim' )
            {
                $stack[] = $index;
            }
        }
        $count = count( $stack );
        if ( $count < 2 )
        {
            return $nodes;
        }
        $prev = array();
        $next = array();
        for ( $k = 0; $k < $count; $k++ )
        {
            $prev[$k] = $k - 1;
            $next[$k] = $k + 1;
        }
        $unlink = function ( int $k ) use ( &$prev, &$next )
        {
            if ( $prev[$k] >= 0 )
            {
                $next[$prev[$k]] = $next[$k];
            }
            if ( $next[$k] < count( $next ) )
            {
                $prev[$next[$k]] = $prev[$k];
            }
        };
        $bottoms = array();

        $c = 0;
        while ( $c < $count )
        {
            $closer = &$nodes[$stack[$c]];
            if ( !$closer['close'] || $closer['n'] === 0 )
            {
                unset( $closer );
                $c = $next[$c];
                continue;
            }
            $key    = $closer['c'] . ( $closer['open'] ? '1' : '0' ) . ( $closer['orig'] % 3 );
            $bottom = isset( $bottoms[$key] ) ? $bottoms[$key] : -1;
            $found  = null;
            for ( $o = $prev[$c]; $o > $bottom && $o >= 0; $o = $prev[$o] )
            {
                $opener = $nodes[$stack[$o]];
                if ( !$opener['open'] || $opener['n'] === 0 || $opener['c'] !== $closer['c'] )
                {
                    continue;
                }
                // rule of three
                if ( ( $opener['close'] || $closer['open'] )
                     && ( $opener['orig'] + $closer['orig'] ) % 3 === 0
                     && !( $opener['orig'] % 3 === 0 && $closer['orig'] % 3 === 0 ) )
                {
                    continue;
                }
                $found = $o;
                break;
            }

            if ( $found === null )
            {
                $bottoms[$key] = $prev[$c];
                $following = $next[$c];
                if ( !$closer['open'] )
                {
                    $unlink( $c );
                }
                unset( $closer );
                $c = $following;
                continue;
            }

            $opener = &$nodes[$stack[$found]];
            $use = $opener['n'] >= 2 && $closer['n'] >= 2 ? 2 : 1;
            $tag = $use === 2 ? 'strong' : 'em';
            $opener['n'] -= $use;
            $closer['n'] -= $use;
            // later matches enclose earlier ones: rendered in reverse
            $opener['post'][] = '<' . $tag . '>';
            $closer['pre'][]  = '</' . $tag . '>';
            // delimiters between opener and closer can no longer match
            for ( $k = $next[$found]; $k < $c; $k = $next[$k] )
            {
                $nodes[$stack[$k]]['open']  = false;
                $nodes[$stack[$k]]['close'] = false;
            }
            $next[$found] = $c;
            $prev[$c]     = $found;
            if ( $opener['n'] === 0 )
            {
                $unlink( $found );
            }
            unset( $opener );
            if ( $closer['n'] === 0 )
            {
                $following = $next[$c];
                $unlink( $c );
                unset( $closer );
                $c = $following;
            }
            else
            {
                unset( $closer );
            }
        }
        return $nodes;
    }

    private static function renderInlineNodes( array $nodes ): string
    {
        $html = '';
        foreach ( $nodes as $node )
        {
            if ( $node['t'] === 'html' )
            {
                $html .= $node['v'];
                continue;
            }
            $html .= implode( '', $node['pre'] ) . str_repeat( $node['c'], $node['n'] ) . implode( '', array_reverse( $node['post'] ) );
        }
        return $html;
    }

    /**
     * Escapes text and turns bare http(s):// and www. URLs into links (GFM).
     */
    private static function bareLinks( string $text ): string
    {
        $parts = preg_split( '/((?:https?:\/\/|www\.)[^\s<>"]+)/i', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
        $html = '';
        foreach ( $parts as $index => $part )
        {
            if ( $index % 2 === 0 )
            {
                $html .= self::escape( $part );
                continue;
            }
            // trailing punctuation is not part of the URL; nor is an unbalanced ")"
            $trail = '';
            while ( preg_match( '/[?!.,:*_~;\'"]$/', $part ) || ( substr( $part, -1 ) === ')' && substr_count( $part, '(' ) < substr_count( $part, ')' ) ) )
            {
                $trail = substr( $part, -1 ) . $trail;
                $part = substr( $part, 0, -1 );
            }
            $url = stripos( $part, 'www.' ) === 0 ? 'http://' . $part : $part;
            $html .= '<a href="' . self::escapeUrl( $url ) . '">' . self::escape( $part ) . '</a>' . self::escape( $trail );
        }
        return $html;
    }

    private static function charAt( string $text, int $i ): string
    {
        return preg_match( '/^./su', substr( $text, $i, 4 ), $m ) ? $m[0] : $text[$i];
    }

    private static function charBefore( string $text, int $i ): string
    {
        return preg_match( '/.$/su', substr( $text, max( 0, $i - 4 ), min( 4, $i ) ), $m ) ? $m[0] : $text[$i - 1];
    }

    private static function isWhitespace( string $char ): bool
    {
        return (bool)preg_match( '/^[\s\x{00A0}\x{2000}-\x{200A}\x{3000}]$/u', $char );
    }

    private static function isPunctuation( string $char ): bool
    {
        return (bool)preg_match( '/^[\p{P}\p{S}]$/u', $char );
    }

    private static function unescape( string $text ): string
    {
        return preg_replace( '/\\\\([!"#$%&\'()*+,\-.\/:;<=>?@\[\\\\\]^_`{|}~])/', '$1', $text );
    }

    private static function escape( string $text ): string
    {
        return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
    }

    /**
     * An URL as attribute value: entities are decoded first, so "&amp;" in
     * the source does not become "&amp;amp;".
     */
    private static function escapeUrl( string $url ): string
    {
        $url = html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $url = preg_replace_callback( '/[\x00-\x20\x7F]/', function ( $m ) { return rawurlencode( $m[0] ); }, $url );
        return htmlspecialchars( $url, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
    }
}
