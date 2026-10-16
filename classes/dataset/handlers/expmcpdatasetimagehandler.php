<?php
/**
 * ezimage: the original is replaced by a GD-drawn placeholder in the
 * original width and height and the original format (above
 * `[Anonymize] MaxImagePixels` scaled down proportionally); the alternative
 * text is replaced by placeholder words. `files[<sha1>]` keeps the original
 * `width` and `height` and adds `placeholder_width`/`placeholder_height`, the
 * size actually drawn; the import builds the alias set from the file
 * itself.
 *
 * Serialized form (ezimagetype.php): attributes on the attribute element
 * itself, `image-file-key=".."` (only when there is an image) and
 * `alternative-text=".."`. The serialized form has no dimensions: they come
 * from `files[<key>]` (`width`, `height`, `mime_type`, `filename`) or the
 * value meta of the same names, which the serializer fills from
 * `$content->attribute( 'original' )`. The key is rewritten to the
 * placeholder's sha1; `files[<sha1>]['name']` is `file-<n>.<ext>`, the
 * name the importer's package shim should give the file so the image alias
 * names do not carry the hash.
 *
 * toString() ("url|alternative text") becomes "files/<sha1>.<ext>|<alt>".
 *
 * An image whose format the import does not take (svg, bmp, avif, any
 * other extension outside expMcpDatasetImportGuard::FILE_EXTENSIONS) gets a
 * PNG placeholder instead: same width and height when the source knows them
 * (an svg usually does not: then the factory's default size), extension
 * `.png`, MIME type `image/png`, name `file-<n>.png`. The serialized form
 * only names the file key, so it matches the PNG as it is; the conversion
 * is reported as `image-converted`.
 */
class expMcpDatasetImageHandler extends expMcpDatasetHandlerBase
{
    public function datatypes()
    {
        return array( 'ezimage' );
    }

    public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context )
    {
        $doc = $this->load( $value->serialized() );
        if ( $doc === null )
        {
            if ( $value->serialized() !== null && trim( $value->serialized() ) !== '' )
            {
                return $this->emptied( $value, 'unparsable-value', 'serialized value could not be parsed and was emptied' );
            }

            return $value->withString( $value->string() === null ? null : '' )->withFiles( array() );
        }
        $root = $doc->documentElement;
        $words = $context->words( $value->randomKey() );

        $alt = '';
        if ( $root->hasAttribute( 'alternative-text' ) )
        {
            $alt = $context->replaceText( $root->getAttribute( 'alternative-text' ), $words );
            $root->setAttribute( 'alternative-text', $alt );
        }
        // Old name of the same attribute, see ezimagetype.php unserialize.
        if ( $root->hasAttribute( 'alternativ-text' ) )
        {
            $root->setAttribute( 'alternativ-text', $context->replaceText( $root->getAttribute( 'alternativ-text' ), $words ) );
        }

        $oldKey = $root->getAttribute( 'image-file-key' );
        $files = $value->files();
        if ( $oldKey === '' )
        {
            return $value
                ->withSerialized( $this->save( $doc, $value->serialized() ) )
                ->withFiles( array() )
                ->withString( $value->string() === null ? null : ( $value->string() === '' ? '' : '|' . $alt ) );
        }

        $factory = $context->fileFactory();
        if ( $factory === null )
        {
            return $this->emptied( $value, 'no-staging-dir', 'no staging directory for placeholder files, image emptied' );
        }

        $info = $files[$oldKey] ?? array();
        $width  = (int)( $info['width'] ?? $value->metaValue( 'width', 0 ) );
        $height = (int)( $info['height'] ?? $value->metaValue( 'height', 0 ) );
        $mime   = (string)( $info['mime_type'] ?? $value->metaValue( 'mime_type', '' ) );
        $name   = (string)( $info['filename'] ?? $value->metaValue( 'filename', $info['source'] ?? '' ) );
        $extension = expMcpDatasetFileFactory::normaliseExtension( pathinfo( $name, PATHINFO_EXTENSION ), $mime );
        if ( $extension === '' )
        {
            $extension = 'png';
        }
        $converted = null;
        if ( !in_array( $extension, self::importableExtensions(), true ) )
        {
            $converted = $extension;
            $extension = 'png';
            $mime      = 'image/png';
        }

        try
        {
            $file = $factory->placeholder( $extension, $mime, array( 'width' => $width, 'height' => $height ) );
        }
        catch ( RuntimeException $e )
        {
            return $this->emptied( $value, 'placeholder-failed', 'placeholder image could not be written, image emptied' );
        }
        foreach ( $file['notes'] as $note )
        {
            $value = $value->withNote( 'info', 'placeholder', $note );
        }
        if ( $converted !== null )
        {
            $value = $value->withNote( 'warning', 'image-converted',
                'an image of a format the import does not take (' . $converted . ') was exported as a PNG placeholder' );
        }

        $placeholderName = 'file-' . $context->sequence( 'file', $value->randomKey() . '#' . $oldKey ) . '.' . $file['extension'];
        $root->setAttribute( 'image-file-key', $file['sha1'] );
        unset( $files[$oldKey] );
        $files[$file['sha1']] = array(
            'path'         => $file['path'],
            'package_path' => $file['package_path'],
            'sha1'         => $file['sha1'],
            'size'         => $file['size'],
            'mime_type'    => $file['mime_type'],
            'extension'    => $file['extension'],
            'name'         => $placeholderName,
            'width'        => $width,
            'height'       => $height,
        );
        if ( isset( $file['width'], $file['height'] ) )
        {
            $files[$file['sha1']]['placeholder_width']  = (int)$file['width'];
            $files[$file['sha1']]['placeholder_height'] = (int)$file['height'];
        }

        return $value
            ->withSerialized( $this->save( $doc, $value->serialized() ) )
            ->withFiles( $files )
            ->withString( $value->string() === null ? null : $file['package_path'] . '|' . $alt );
    }

    /**
     * Raster formats the factory draws and the import accepts.
     *
     * @return string[]
     */
    public static function importableExtensions()
    {
        return array_values( array_intersect( array_keys( expMcpDatasetFileFactory::RASTER ), expMcpDatasetImportGuard::FILE_EXTENSIONS ) );
    }
}
