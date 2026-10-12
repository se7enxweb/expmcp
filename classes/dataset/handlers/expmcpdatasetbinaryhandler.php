<?php
/**
 * ezbinaryfile and ezmedia: the original file is replaced by a generated
 * placeholder of the same type (expMcpDatasetFileFactory): same extension
 * and MIME type, for a PDF a document with about the same page count (up to
 * `[Anonymize] MaxPdfPages`), named `file-<n>.<ext>`.
 *
 * Serialized form: `<binary-file filesize=".." filename=".."
 * original-filename=".." mime-type=".." filekey=".."/>` (ezbinaryfile) or
 * `<media-file ... width height has-controller controls is-autoplay
 * plugins-page quality is-loop/>` (ezmedia). The handler rewrites
 * filesize, filename, original-filename and filekey (the placeholder's sha1,
 * so equal placeholders share one package file), and maps a
 * `plugins-page` URL like any link.
 *
 * `files[<old key>]` comes in with what the source knows (`source`,
 * `pages`); `files[<new key>]` goes out describing the placeholder and
 * without `source`. The page count is taken from `files[..]['pages']`, the
 * value meta `pages`, or - when the recorded source path is a readable local
 * file - counted from it.
 *
 * toString() ("path|original filename") becomes
 * "files/<sha1>.<ext>|file-<n>.<ext>".
 */
class expMcpDatasetBinaryHandler extends expMcpDatasetHandlerBase
{
    /** A source larger than this is not read for counting pages. */
    const MAX_COUNT_BYTES = 67108864;

    public function datatypes()
    {
        return array( 'ezbinaryfile', 'ezmedia' );
    }

    public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context )
    {
        $factory = $context->fileFactory();
        $doc = $this->load( $value->serialized() );
        if ( $doc === null )
        {
            if ( $value->serialized() !== null && trim( $value->serialized() ) !== '' )
            {
                return $this->emptied( $value, 'unparsable-value', 'serialized value could not be parsed and was emptied' );
            }

            return $value->withString( $value->string() === null ? null : '' )->withFiles( array() );
        }

        $element = $this->first( $doc->documentElement, $value->datatype() === 'ezmedia' ? 'media-file' : 'binary-file' );
        if ( $element === null )
        {
            // Not the form this handler knows: nothing of it may pass unread.
            return $this->emptied( $value, 'unparsable-value', 'file element not found, value emptied' );
        }
        if ( $factory === null )
        {
            return $this->emptied( $value, 'no-staging-dir', 'no staging directory for placeholder files, file emptied' );
        }

        $files = $value->files();
        $oldKey = $element->getAttribute( 'filekey' );
        $info = $files[$oldKey] ?? array();
        $mime = $element->getAttribute( 'mime-type' ) !== '' ? $element->getAttribute( 'mime-type' ) : (string)( $info['mime_type'] ?? '' );
        $name = $element->getAttribute( 'original-filename' ) !== '' ? $element->getAttribute( 'original-filename' ) : $element->getAttribute( 'filename' );
        $extension = expMcpDatasetFileFactory::normaliseExtension( pathinfo( $name, PATHINFO_EXTENSION ), $mime );

        $hints = array();
        if ( $extension === 'pdf' )
        {
            $pages = $this->pageCount( $info, $value );
            if ( $pages > $context->maxPdfPages() )
            {
                $value = $value->withNote( 'info', 'pdf-pages-capped', 'placeholder PDF capped at MaxPdfPages' );
                $pages = $context->maxPdfPages();
            }
            $hints['pages'] = $pages;
        }
        if ( $value->datatype() === 'ezmedia' )
        {
            $hints['width']  = (int)$element->getAttribute( 'width' );
            $hints['height'] = (int)$element->getAttribute( 'height' );
        }

        try
        {
            $file = $factory->placeholder( $extension, $mime, $hints );
        }
        catch ( RuntimeException $e )
        {
            return $this->emptied( $value, 'placeholder-failed', 'placeholder file could not be written, file emptied' );
        }
        foreach ( $file['notes'] as $note )
        {
            $value = $value->withNote( 'info', 'placeholder', $note );
        }

        $placeholderName = 'file-' . $context->sequence( 'file', $value->randomKey() . '#' . $oldKey ) . ( $file['extension'] !== '' ? '.' . $file['extension'] : '' );
        $element->setAttribute( 'filesize', (string)$file['size'] );
        $element->setAttribute( 'filename', $file['sha1'] . ( $file['extension'] !== '' ? '.' . $file['extension'] : '' ) );
        $element->setAttribute( 'original-filename', $placeholderName );
        $element->setAttribute( 'filekey', $file['sha1'] );
        if ( $element->hasAttribute( 'plugins-page' ) && $element->getAttribute( 'plugins-page' ) !== '' )
        {
            $element->setAttribute( 'plugins-page', $context->placeholderUrl( $element->getAttribute( 'plugins-page' ) ) );
        }

        unset( $files[$oldKey] );
        $files[$file['sha1']] = array(
            'path'              => $file['path'],
            'package_path'      => $file['package_path'],
            'sha1'              => $file['sha1'],
            'size'              => $file['size'],
            'mime_type'         => $file['mime_type'],
            'extension'         => $file['extension'],
            'name'              => $placeholderName,
            'original_filename' => $placeholderName,
        );

        return $value
            ->withSerialized( $this->save( $doc, $value->serialized() ) )
            ->withFiles( $files )
            ->withString( $value->string() === null ? null : $file['package_path'] . '|' . $placeholderName );
    }

    /**
     * @param array              $info file info from the source
     * @param expMcpDatasetValue $value
     * @return int
     */
    private function pageCount( array $info, expMcpDatasetValue $value )
    {
        if ( isset( $info['pages'] ) && (int)$info['pages'] > 0 )
        {
            return (int)$info['pages'];
        }
        if ( (int)$value->metaValue( 'pages', 0 ) > 0 )
        {
            return (int)$value->metaValue( 'pages' );
        }
        $source = isset( $info['source'] ) ? (string)$info['source'] : '';
        if ( $source !== '' && is_file( $source ) && is_readable( $source ) && filesize( $source ) <= self::MAX_COUNT_BYTES )
        {
            return expMcpDatasetPdf::countPages( (string)file_get_contents( $source ) );
        }

        return 1;
    }
}
