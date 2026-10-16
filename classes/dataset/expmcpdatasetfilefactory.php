<?php
/**
 * Placeholder files for anonymized file attributes.
 *
 * An original file never enters a dataset package. In its place the package
 * carries a generated file of the same type:
 *
 *   - raster images (jpeg, png, gif, webp, bmp, avif when GD supports it):
 *     drawn with GD in the original width and height, grey with the label
 *     "placeholder W x H"; above the pixel cap (default 4 megapixels,
 *     `[Anonymize] MaxImagePixels`) scaled down proportionally, the original
 *     size stays in the label and in the value's metadata;
 *   - svg: a rectangle of the original size;
 *   - pdf: expMcpDatasetPdf, the caller passes the page count (capped);
 *   - text formats (txt, csv, json, xml, html, md, rtf, ...): a minimal valid
 *     document saying "placeholder";
 *   - OOXML (docx, xlsx) and ODF (odt, ods, odp): a minimal document that
 *     opens in an office suite; pptx and epub: a minimal container (noted);
 *   - zip: an archive with one text file;
 *   - wav, mp3: a short silent clip; mp4/m4a/mov: only the `ftyp` header
 *     (noted);
 *   - anything else: an empty file, with a note for the report.
 *
 * Files are content-addressed: `<staging>/files/<sha1>.<ext>`, written once.
 * Everything is deterministic (fixed colours, fixed ZIP timestamps, no
 * random ids), so the same request gives the same bytes; placeholder() keeps
 * what it generated per type, size and page count, so a thousand images of
 * one size are drawn once.
 *
 * Kernel-free; images need ext/gd (without it they are empty files + note).
 * No imagedestroy(): it has done nothing since PHP 8.0 and is deprecated in
 * 8.5; the image is freed when the GdImage goes out of scope.
 */
class expMcpDatasetFileFactory
{
    const DEFAULT_WIDTH  = 640;
    const DEFAULT_HEIGHT = 480;

    /** Extension => GD kind. */
    const RASTER = array(
        'jpg' => 'jpeg', 'jpeg' => 'jpeg', 'jpe' => 'jpeg', 'jfif' => 'jpeg',
        'png' => 'png', 'gif' => 'gif', 'webp' => 'webp', 'bmp' => 'bmp', 'avif' => 'avif',
    );

    /** MIME type => extension, for values without a usable file name. */
    const MIME_EXTENSIONS = array(
        'image/jpeg' => 'jpg', 'image/pjpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif',
        'image/webp' => 'webp', 'image/bmp' => 'bmp', 'image/avif' => 'avif', 'image/svg+xml' => 'svg',
        'application/pdf' => 'pdf', 'text/plain' => 'txt', 'text/csv' => 'csv', 'application/json' => 'json',
        'application/xml' => 'xml', 'text/xml' => 'xml', 'text/html' => 'html', 'text/markdown' => 'md',
        'application/rtf' => 'rtf', 'text/rtf' => 'rtf', 'application/zip' => 'zip',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/vnd.oasis.opendocument.text' => 'odt',
        'application/vnd.oasis.opendocument.spreadsheet' => 'ods',
        'application/vnd.oasis.opendocument.presentation' => 'odp',
        'audio/mpeg' => 'mp3', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'video/mp4' => 'mp4',
        'audio/mp4' => 'm4a', 'video/quicktime' => 'mov', 'application/epub+zip' => 'epub',
    );

    /** @var string */
    private $stagingDir;

    /** @var int */
    private $maxImagePixels;

    /** @var array<string, array> request key => placeholder() answer */
    private $memo = array();

    /** @var int bytes of the files this instance created */
    private $bytesCreated = 0;

    /**
     * @param string $stagingDir     package staging directory (files go to files/ below it)
     * @param int    $maxImagePixels larger images are scaled down proportionally
     */
    public function __construct( $stagingDir, $maxImagePixels = 4000000 )
    {
        $this->stagingDir     = rtrim( (string)$stagingDir, '/' );
        $this->maxImagePixels = max( 1, (int)$maxImagePixels );
    }

    /**
     * Generate and store a placeholder.
     *
     * @param string $extension e.g. "pdf" (without dot; empty: derived from $mimeType)
     * @param string $mimeType  original MIME type, reported back unchanged
     * @param array  $hints     width, height (images, svg), pages (pdf), label
     * @return array path, package_path, sha1, size, mime_type, extension, notes (string[]),
     *               width and height (images and svg: the size actually drawn)
     * @throws RuntimeException when the file cannot be written
     */
    public function placeholder( $extension, $mimeType, array $hints = array() )
    {
        $extension = self::normaliseExtension( $extension, $mimeType );
        $memoKey = implode( '|', array(
            $extension, (string)$mimeType, (int)( $hints['width'] ?? 0 ), (int)( $hints['height'] ?? 0 ),
            (int)( $hints['pages'] ?? 0 ), (string)( $hints['label'] ?? '' ),
        ) );
        if ( isset( $this->memo[$memoKey] ) && is_file( $this->memo[$memoKey]['path'] ) )
        {
            return $this->memo[$memoKey];
        }
        $notes = array();
        $bytes = $this->bytesFor( $extension, (string)$mimeType, $hints, $notes );
        $sha1 = sha1( $bytes );
        $relative = 'files/' . $sha1 . ( $extension !== '' ? '.' . $extension : '' );
        $path = $this->stagingDir . '/' . $relative;
        if ( !is_file( $path ) )
        {
            $dir = dirname( $path );
            if ( !is_dir( $dir ) && !@mkdir( $dir, 0775, true ) && !is_dir( $dir ) )
            {
                throw new RuntimeException( 'Cannot create the placeholder directory in the staging area' );
            }
            if ( file_put_contents( $path, $bytes ) !== strlen( $bytes ) )
            {
                throw new RuntimeException( 'Cannot write a placeholder file in the staging area' );
            }
            $this->bytesCreated += strlen( $bytes );
        }

        $answer = array(
            'path'         => $path,
            'package_path' => $relative,
            'sha1'         => $sha1,
            'size'         => strlen( $bytes ),
            'mime_type'    => (string)$mimeType !== '' ? (string)$mimeType : self::mimeFor( $extension ),
            'extension'    => $extension,
            'notes'        => $notes,
        );
        if ( isset( self::RASTER[$extension] ) || $extension === 'svg' )
        {
            $ignored = array();
            list( $answer['width'], $answer['height'] ) = $this->dimensions( $hints, $ignored );
        }
        $this->memo[$memoKey] = $answer;

        return $answer;
    }

    /**
     * Bytes of the placeholder files this instance wrote (not the ones it
     * found already there), for the running size of the package.
     *
     * @return int
     */
    public function bytesCreated()
    {
        return $this->bytesCreated;
    }

    /**
     * The placeholder bytes for a type, without writing anything.
     *
     * @param string   $extension normalised extension
     * @param string   $mimeType
     * @param array    $hints     width, height, pages, label
     * @param string[] $notes     receives notes for the report
     * @return string
     */
    public function bytesFor( $extension, $mimeType, array $hints, array &$notes )
    {
        $extension = self::normaliseExtension( $extension, $mimeType );
        $label = isset( $hints['label'] ) ? (string)$hints['label'] : 'Placeholder';

        if ( isset( self::RASTER[$extension] ) )
        {
            return $this->image( self::RASTER[$extension], $hints, $notes );
        }

        switch ( $extension )
        {
            case 'svg':
                list( $w, $h ) = $this->dimensions( $hints, $notes );
                return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                    . '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '">'
                    . '<rect width="100%" height="100%" fill="#c8c8c8"/>'
                    . '<text x="50%" y="50%" text-anchor="middle" font-family="sans-serif" font-size="14" fill="#505050">placeholder ' . $w . 'x' . $h . '</text>'
                    . "</svg>\n";

            case 'pdf':
                $pages = isset( $hints['pages'] ) ? (int)$hints['pages'] : 1;
                return expMcpDatasetPdf::build( max( 1, $pages ), $label );

            case 'txt': case 'text': case 'log': case 'md': case 'ini': case 'conf':
                return $label . "\n";

            case 'csv':
                return "column\n" . strtolower( $label ) . "\n";

            case 'tsv':
                return "column\n" . strtolower( $label ) . "\n";

            case 'json':
                return "{\"placeholder\":true}\n";

            case 'xml':
                return '<?xml version="1.0" encoding="UTF-8"?>' . "\n<placeholder/>\n";

            case 'html': case 'htm':
                return "<!DOCTYPE html>\n<html><head><meta charset=\"utf-8\"><title>" . htmlspecialchars( $label ) . "</title></head><body><p>" . htmlspecialchars( $label ) . "</p></body></html>\n";

            case 'rtf':
                return '{\\rtf1\\ansi ' . preg_replace( '/[^A-Za-z0-9 ]/', '', $label ) . "\\par}\n";

            case 'zip':
                return self::storedZip( array( 'placeholder.txt' => $label . "\n" ) );

            case 'docx':
                return self::docx( $label );

            case 'xlsx':
                return self::xlsx( $label );

            case 'odt': case 'ods': case 'odp':
                return self::odf( $extension, $label );

            case 'pptx':
                $notes[] = 'pptx placeholder is a minimal package container, not a full presentation';
                return self::storedZip( array(
                    '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                        . '<Default Extension="xml" ContentType="application/xml"/></Types>',
                    '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>',
                ) );

            case 'epub':
                $notes[] = 'epub placeholder is a minimal container without a readable book';
                return self::storedZip( array(
                    'mimetype' => 'application/epub+zip',
                    'META-INF/container.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                        . '<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles/></container>',
                ) );

            case 'wav':
                return self::wav();

            case 'mp3':
                return self::mp3();

            case 'mp4': case 'm4a': case 'm4v': case 'mov':
                $notes[] = $extension . ' placeholder carries only the file type header';
                return pack( 'N', 24 ) . 'ftyp' . 'isom' . pack( 'N', 512 ) . 'isom' . 'mp41';
        }

        $notes[] = 'no placeholder generator for ' . ( $extension !== '' ? $extension : 'files without extension' ) . ', an empty file is used';

        return '';
    }

    /**
     * @param string $extension
     * @param string $mimeType
     * @return string lower case, without dot, only [a-z0-9]
     */
    public static function normaliseExtension( $extension, $mimeType = '' )
    {
        $extension = strtolower( ltrim( trim( (string)$extension ), '.' ) );
        $extension = preg_replace( '/[^a-z0-9]/', '', $extension );
        if ( $extension === '' )
        {
            $mime = strtolower( trim( (string)$mimeType ) );
            $extension = self::MIME_EXTENSIONS[$mime] ?? '';
        }

        return substr( $extension, 0, 10 );
    }

    /**
     * @param string $extension
     * @return string a MIME type for the extension, application/octet-stream when unknown
     */
    public static function mimeFor( $extension )
    {
        $found = array_search( (string)$extension, self::MIME_EXTENSIONS, true );

        return $found === false ? 'application/octet-stream' : $found;
    }

    /**
     * A ZIP archive with the entries stored uncompressed, fixed timestamps
     * (1980-01-01 00:00) and entries in the given order. Deterministic and
     * without ext/zip.
     *
     * @param array<string, string> $entries name => content
     * @return string
     */
    public static function storedZip( array $entries )
    {
        $local = '';
        $central = '';
        $time = 0;
        $date = ( 0 << 9 ) | ( 1 << 5 ) | 1;
        foreach ( $entries as $name => $content )
        {
            $name = (string)$name;
            $content = (string)$content;
            $crc = crc32( $content ) & 0xFFFFFFFF;
            $size = strlen( $content );
            $offset = strlen( $local );
            $local .= pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0, 0, $time, $date, $crc, $size, $size, strlen( $name ), 0 )
                . $name . $content;
            $central .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, $time, $date, $crc, $size, $size, strlen( $name ), 0, 0, 0, 0, 0, $offset )
                . $name;
        }
        $count = count( $entries );

        return $local . $central
            . pack( 'VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen( $central ), strlen( $local ), 0 );
    }

    /**
     * @param string   $kind  jpeg, png, gif, webp, bmp, avif
     * @param array    $hints width, height
     * @param string[] $notes
     * @return string
     */
    private function image( $kind, array $hints, array &$notes )
    {
        if ( !function_exists( 'imagecreatetruecolor' ) )
        {
            $notes[] = 'GD is not available, the image placeholder is an empty file';

            return '';
        }
        $writer = 'image' . $kind;
        if ( !function_exists( $writer ) )
        {
            $notes[] = 'GD cannot write ' . $kind . ', the image placeholder is an empty file';

            return '';
        }
        list( $w, $h ) = $this->dimensions( $hints, $notes );

        $image = imagecreatetruecolor( $w, $h );
        $background = imagecolorallocate( $image, 200, 200, 200 );
        $foreground = imagecolorallocate( $image, 80, 80, 80 );
        imagefilledrectangle( $image, 0, 0, $w - 1, $h - 1, $background );
        if ( $w > 2 && $h > 2 )
        {
            imagerectangle( $image, 0, 0, $w - 1, $h - 1, $foreground );
        }
        $text = 'placeholder ' . ( isset( $hints['width'] ) ? (int)$hints['width'] : $w ) . 'x' . ( isset( $hints['height'] ) ? (int)$hints['height'] : $h );
        $font = 3;
        $tw = imagefontwidth( $font ) * strlen( $text );
        $th = imagefontheight( $font );
        if ( $tw + 4 <= $w && $th + 4 <= $h )
        {
            imagestring( $image, $font, (int)( ( $w - $tw ) / 2 ), (int)( ( $h - $th ) / 2 ), $text, $foreground );
        }

        ob_start();
        switch ( $kind )
        {
            case 'jpeg':
                imagejpeg( $image, null, 75 );
                break;
            case 'png':
                imagepng( $image, null, 6 );
                break;
            case 'webp':
                imagewebp( $image, null, 75 );
                break;
            case 'avif':
                imageavif( $image, null, 50 );
                break;
            default:
                $writer( $image );
        }
        $bytes = (string)ob_get_clean();
        unset( $image );

        return $bytes;
    }

    /**
     * Width and height from the hints, defaults when missing, scaled down
     * above the pixel cap.
     *
     * @param array    $hints
     * @param string[] $notes
     * @return int[] array( width, height )
     */
    private function dimensions( array $hints, array &$notes )
    {
        $w = isset( $hints['width'] ) ? (int)$hints['width'] : 0;
        $h = isset( $hints['height'] ) ? (int)$hints['height'] : 0;
        if ( $w <= 0 || $h <= 0 )
        {
            $notes[] = 'original dimensions unknown, ' . self::DEFAULT_WIDTH . 'x' . self::DEFAULT_HEIGHT . ' used';
            $w = self::DEFAULT_WIDTH;
            $h = self::DEFAULT_HEIGHT;
        }
        if ( $w * $h > $this->maxImagePixels )
        {
            $factor = sqrt( $this->maxImagePixels / ( $w * $h ) );
            $notes[] = 'image placeholder scaled down from ' . $w . 'x' . $h;
            $w = max( 1, (int)floor( $w * $factor ) );
            $h = max( 1, (int)floor( $h * $factor ) );
        }

        return array( $w, $h );
    }

    /**
     * @param string $label
     * @return string
     */
    private static function docx( $label )
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

        return self::storedZip( array(
            '[Content_Types].xml' => $x
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                . '</Types>',
            '_rels/.rels' => $x
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
                . '</Relationships>',
            'word/document.xml' => $x
                . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                . '<w:body><w:p><w:r><w:t>' . htmlspecialchars( $label, ENT_XML1 ) . '</w:t></w:r></w:p></w:body></w:document>',
        ) );
    }

    /**
     * @param string $label
     * @return string
     */
    private static function xlsx( $label )
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

        return self::storedZip( array(
            '[Content_Types].xml' => $x
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '</Types>',
            '_rels/.rels' => $x
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => $x
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => $x
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '</Relationships>',
            'xl/worksheets/sheet1.xml' => $x
                . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
                . '<row r="1"><c r="A1" t="inlineStr"><is><t>' . htmlspecialchars( $label, ENT_XML1 ) . '</t></is></c></row>'
                . '</sheetData></worksheet>',
        ) );
    }

    /**
     * @param string $extension odt, ods or odp
     * @param string $label
     * @return string
     */
    private static function odf( $extension, $label )
    {
        $kinds = array(
            'odt' => array( 'text', 'application/vnd.oasis.opendocument.text', '<office:text><text:p>' . htmlspecialchars( $label, ENT_XML1 ) . '</text:p></office:text>' ),
            'ods' => array( 'spreadsheet', 'application/vnd.oasis.opendocument.spreadsheet', '<office:spreadsheet><table:table table:name="Sheet1"><table:table-row><table:table-cell office:value-type="string"><text:p>' . htmlspecialchars( $label, ENT_XML1 ) . '</text:p></table:table-cell></table:table-row></table:table></office:spreadsheet>' ),
            'odp' => array( 'presentation', 'application/vnd.oasis.opendocument.presentation', '<office:presentation><draw:page draw:name="page1"/></office:presentation>' ),
        );
        list( , $mime, $body ) = $kinds[$extension];
        $x = '<?xml version="1.0" encoding="UTF-8"?>';

        return self::storedZip( array(
            'mimetype' => $mime,
            'META-INF/manifest.xml' => $x
                . '<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.2">'
                . '<manifest:file-entry manifest:full-path="/" manifest:media-type="' . $mime . '"/>'
                . '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>'
                . '</manifest:manifest>',
            'content.xml' => $x
                . '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"'
                . ' xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"'
                . ' xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"'
                . ' xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0" office:version="1.2">'
                . '<office:body>' . $body . '</office:body></office:document-content>',
        ) );
    }

    /**
     * One second of silence, 8 kHz mono 8 bit PCM.
     *
     * @return string
     */
    private static function wav()
    {
        $samples = str_repeat( "\x80", 8000 );

        return 'RIFF' . pack( 'V', 36 + strlen( $samples ) ) . 'WAVE'
            . 'fmt ' . pack( 'VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8 )
            . 'data' . pack( 'V', strlen( $samples ) ) . $samples;
    }

    /**
     * About half a second of silent MPEG-1 Layer III frames (128 kbit/s, 44.1 kHz).
     *
     * @return string
     */
    private static function mp3()
    {
        $frame = "\xFF\xFB\x90\x00" . str_repeat( "\x00", 417 - 4 );

        return str_repeat( $frame, 20 );
    }
}
