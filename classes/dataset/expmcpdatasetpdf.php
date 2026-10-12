<?php
/**
 * A minimal PDF 1.4 writer for placeholder documents, and a page counter.
 *
 * No dependency: lib/ezpdf is heavy and font-dependent, and a placeholder
 * needs only pages with one line of text. The document has a catalog, a
 * page tree, one standard Helvetica font (no embedding needed) and per page
 * a content stream "Placeholder page X of N". The cross-reference table is
 * computed from the real byte offsets, so `qpdf --check` and `pdfinfo`
 * accept the file.
 *
 * Deterministic: no creation date, no random file id.
 *
 * Kernel-free.
 */
class expMcpDatasetPdf
{
    /** Pages a placeholder never exceeds, whatever the caller asks for. */
    const HARD_MAX_PAGES = 500;

    /**
     * Build a placeholder PDF.
     *
     * @param int    $pages at least 1 (capped at HARD_MAX_PAGES)
     * @param string $label text before "page X of N"; ASCII only, other characters are dropped
     * @return string the PDF bytes
     */
    public static function build( $pages, $label = 'Placeholder' )
    {
        $pages = max( 1, min( self::HARD_MAX_PAGES, (int)$pages ) );
        $label = self::pdfString( $label === '' ? 'Placeholder' : $label );

        // Object numbers: 1 catalog, 2 page tree, 3 font, 4 info,
        // then per page i (0-based): page 5+2i, content 6+2i.
        $objects = array();
        $kids = array();
        for ( $i = 0; $i < $pages; $i++ )
        {
            $kids[] = ( 5 + 2 * $i ) . ' 0 R';
        }
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . $pages . ' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Producer (expmcp dataset placeholder) /Title (' . $label . ') >>';
        for ( $i = 0; $i < $pages; $i++ )
        {
            $page    = 5 + 2 * $i;
            $content = 6 + 2 * $i;
            $text    = $label . ' page ' . ( $i + 1 ) . ' of ' . $pages;
            $stream  = "BT\n/F1 18 Tf\n72 720 Td\n(" . $text . ") Tj\nET\n";
            $objects[$page] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842]'
                . ' /Resources << /Font << /F1 3 0 R >> >> /Contents ' . $content . ' 0 R >>';
            $objects[$content] = '<< /Length ' . strlen( $stream ) . " >>\nstream\n" . $stream . "endstream";
        }
        ksort( $objects );

        // Header with a binary comment line so transfer tools treat it as binary.
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = array();
        foreach ( $objects as $number => $body )
        {
            $offsets[$number] = strlen( $out );
            $out .= $number . " 0 obj\n" . $body . "\nendobj\n";
        }

        $xrefOffset = strlen( $out );
        $count = count( $objects ) + 1;
        $out .= "xref\n0 " . $count . "\n";
        // Each entry is exactly 20 bytes: 10 digits, space, 5 digits, space, type, CR LF.
        $out .= "0000000000 65535 f\r\n";
        for ( $n = 1; $n < $count; $n++ )
        {
            $out .= sprintf( "%010d 00000 n\r\n", $offsets[$n] );
        }
        $out .= "trailer\n<< /Size " . $count . " /Root 1 0 R /Info 4 0 R >>\n";
        $out .= "startxref\n" . $xrefOffset . "\n%%EOF\n";

        return $out;
    }

    /**
     * Estimate the page count of a PDF from its bytes: the number of
     * `/Type /Page` dictionaries (not `/Pages`). Object streams of PDF 1.5+
     * may hide page objects; then the largest `/Count` of a page tree is
     * used. Returns 1 when nothing is found.
     *
     * @param string $pdf
     * @return int
     */
    public static function countPages( $pdf )
    {
        $pdf = (string)$pdf;
        $pages = preg_match_all( '#/Type\s*/Page(?![a-zA-Z])#', $pdf );
        if ( !$pages )
        {
            if ( preg_match_all( '#/Type\s*/Pages\b[^>]*?/Count\s+(\d+)|/Count\s+(\d+)[^>]*?/Type\s*/Pages\b#s', $pdf, $m ) )
            {
                $counts = array_map( 'intval', array_filter( array_merge( $m[1], $m[2] ), 'strlen' ) );
                $pages = $counts ? max( $counts ) : 0;
            }
        }

        return max( 1, (int)$pages );
    }

    /**
     * The visible text lines of a PDF this class wrote (for the leak scan).
     *
     * @param string $pdf
     * @return string[]
     */
    public static function textLines( $pdf )
    {
        preg_match_all( '#\(((?:[^()\\\\]|\\\\.)*)\)\s*Tj#', (string)$pdf, $m );

        return $m[1];
    }

    /**
     * @param string $text
     * @return string ASCII printable, PDF string escapes applied
     */
    private static function pdfString( $text )
    {
        $text = preg_replace( '/[^\x20-\x7E]/', '', (string)$text );

        return strtr( $text, array( '\\' => '\\\\', '(' => '\\(', ')' => '\\)' ) );
    }
}
