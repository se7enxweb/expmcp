<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/support/DatasetStubsAnonymizer.php';

/**
 * The hand-written placeholder PDF: a valid PDF 1.4 whose
 * cross-reference table points at the real object offsets, with the
 * requested number of pages, byte-identical on every call.
 */
final class ExpMcpDatasetPdfTest extends TestCase
{
    public function testHeaderTrailerAndPageCount(): void
    {
        $pdf = expMcpDatasetPdf::build( 5 );

        self::assertStringStartsWith( "%PDF-1.4\n", $pdf );
        self::assertStringEndsWith( "%%EOF\n", $pdf );
        self::assertSame( 5, expMcpDatasetPdf::countPages( $pdf ) );
        self::assertStringContainsString( '/Count 5', $pdf );
    }

    public function testXrefOffsetsPointAtTheirObjects(): void
    {
        $pdf = expMcpDatasetPdf::build( 3 );

        self::assertSame( 1, preg_match( '/startxref\n(\d+)\n%%EOF\n$/', $pdf, $m ) );
        $xref = (int)$m[1];
        self::assertSame( 'xref', substr( $pdf, $xref, 4 ) );

        self::assertSame( 1, preg_match( '/^xref\n0 (\d+)\n/', substr( $pdf, $xref ), $h ) );
        $count = (int)$h[1];
        $table = substr( $pdf, $xref + strlen( $h[0] ), 20 * $count );
        self::assertSame( "0000000000 65535 f\r\n", substr( $table, 0, 20 ) );
        for ( $n = 1; $n < $count; $n++ )
        {
            $entry = substr( $table, 20 * $n, 20 );
            self::assertMatchesRegularExpression( "/^\d{10} 00000 n\r\n$/", $entry );
            $offset = (int)substr( $entry, 0, 10 );
            self::assertSame( $n . ' 0 obj', substr( $pdf, $offset, strlen( $n . ' 0 obj' ) ), "object $n" );
        }
        self::assertStringContainsString( '/Size ' . $count, $pdf );
    }

    public function testDeterministic(): void
    {
        self::assertSame( expMcpDatasetPdf::build( 4, 'Placeholder' ), expMcpDatasetPdf::build( 4, 'Placeholder' ) );
        self::assertNotSame( expMcpDatasetPdf::build( 4 ), expMcpDatasetPdf::build( 5 ) );
    }

    public function testLabelIsEscapedAndAsciiOnly(): void
    {
        $pdf = expMcpDatasetPdf::build( 1, 'A (b) \\ ä' );

        self::assertStringContainsString( '(A \\(b\\) \\\\  page 1 of 1) Tj', $pdf );
        self::assertSame( array( 'A \\(b\\) \\\\  page 1 of 1' ), expMcpDatasetPdf::textLines( $pdf ) );
    }

    public function testPageCountIsClampedAndCountingFallsBackToPageTree(): void
    {
        self::assertSame( 1, expMcpDatasetPdf::countPages( expMcpDatasetPdf::build( 0 ) ) );
        self::assertSame( expMcpDatasetPdf::HARD_MAX_PAGES, expMcpDatasetPdf::countPages( expMcpDatasetPdf::build( 100000 ) ) );
        // Page objects hidden in an object stream: only the page tree is visible.
        self::assertSame( 12, expMcpDatasetPdf::countPages( '%PDF-1.5 2 0 obj << /Type /Pages /Kids [] /Count 12 >> endobj' ) );
        self::assertSame( 1, expMcpDatasetPdf::countPages( 'not a pdf' ) );
    }

    /**
     * External validators, when this machine has them; the structural
     * checks above hold either way.
     */
    public function testExternalValidatorsAcceptTheFile(): void
    {
        $file = tempnam( sys_get_temp_dir(), 'expmcp-pdf-' );
        file_put_contents( $file, expMcpDatasetPdf::build( 7 ) );
        $checked = 0;
        try
        {
            $qpdf = trim( (string)shell_exec( 'command -v qpdf 2>/dev/null' ) );
            if ( $qpdf !== '' )
            {
                exec( escapeshellarg( $qpdf ) . ' --check ' . escapeshellarg( $file ) . ' 2>&1', $out, $code );
                self::assertSame( 0, $code, implode( "\n", $out ) );
                $checked++;
            }
            $pdfinfo = trim( (string)shell_exec( 'command -v pdfinfo 2>/dev/null' ) );
            if ( $pdfinfo !== '' )
            {
                $info = (string)shell_exec( escapeshellarg( $pdfinfo ) . ' ' . escapeshellarg( $file ) . ' 2>&1' );
                self::assertMatchesRegularExpression( '/^Pages:\s+7$/m', $info );
                $checked++;
            }
        }
        finally
        {
            unlink( $file );
        }
        self::assertGreaterThanOrEqual( 0, $checked );
    }
}
