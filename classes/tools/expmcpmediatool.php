<?php
/**
 * exp_media — images and files of content objects, and stored files that
 * are gone.
 *
 * Read-only. "image" reads the alias list an image attribute stores and
 * creates no alias; "missing" asks the cluster file handler whether each
 * stored file exists, bounded by limit and [ToolSettings] ScanMaxFiles.
 */
class expMcpMediaTool extends expMcpToolBase
{
    const ACTIONS = array( 'image', 'file', 'missing' );

    public static function description()
    {
        return 'Images and files of content. "image" lists the image attributes of an object (node_id or '
             . 'object_id) with the aliases already generated (path, size, mime type, whether the file exists); '
             . '"file" the binary file and media attributes of an object with their stored file; "missing" scans '
             . 'stored files (kind: binary, media, image) and lists the ones whose file is gone, bounded by limit '
             . 'and [ToolSettings] ScanMaxFiles. Creates no image alias.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'    => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Default "image".' ),
                'node_id'   => array( 'type' => 'integer', 'description' => 'image/file: the node.' ),
                'object_id' => array( 'type' => 'integer', 'description' => 'image/file: the object.' ),
                'kind'      => array( 'type' => 'string', 'enum' => array( 'binary', 'media', 'image' ), 'description' => 'missing: which stored files, default binary.' ),
                'limit'     => array( 'type' => 'integer', 'description' => 'missing: missing files to list.' ),
                'offset'    => array( 'type' => 'integer', 'description' => 'missing: stored rows to skip before scanning.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $node_id = null, $object_id = null, $kind = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $node_id, $object_id, $kind, $limit, $offset ) {
            switch ( $action ?? 'image' )
            {
                case 'image':
                case 'file':
                    try
                    {
                        $resolved = $this->resolveObject( $node_id, $object_id );
                    }
                    catch ( RuntimeException $e )
                    {
                        return array( 'error' => $e->getMessage() );
                    }
                    $object = $resolved['object'];

                    return ( $action ?? 'image' ) === 'image' ? $this->images( $object ) : $this->files( $object );
                case 'missing':
                    return $this->missing( $kind ?? 'binary', $this->clampLimit( $limit ), max( 0, (int)$offset ) );
                default:
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
            }
        } );
    }

    private static function fileState( $path )
    {
        if ( $path === null || $path === '' )
        {
            return array( 'exists' => false, 'bytes' => null );
        }
        $handler = eZClusterFileHandler::instance( (string)$path );
        $exists  = (bool)$handler->exists();

        return array( 'exists' => $exists, 'bytes' => $exists ? (int)$handler->size() : null );
    }

    private function images( eZContentObject $object )
    {
        $out = array();
        foreach ( (array)$object->fetchDataMap() as $identifier => $attribute )
        {
            if ( $attribute->attribute( 'data_type_string' ) !== 'ezimage' )
            {
                continue;
            }
            $handler = $attribute->attribute( 'has_content' ) ? $attribute->content() : null;
            $aliases = array();
            if ( $handler instanceof eZImageAliasHandler )
            {
                foreach ( (array)$handler->aliasList() as $name => $alias )
                {
                    $path = (string)( $alias['url'] ?? ( $alias['full_path'] ?? '' ) );
                    $aliases[] = array(
                        'alias'     => (string)$name,
                        'path'      => $path,
                        'width'     => (int)( $alias['width'] ?? 0 ),
                        'height'    => (int)( $alias['height'] ?? 0 ),
                        'mime_type' => (string)( $alias['mime_type'] ?? '' ),
                        'filesize'  => (int)( $alias['filesize'] ?? 0 ),
                        'is_valid'  => (bool)( $alias['is_valid'] ?? false ),
                    ) + self::fileState( $path );
                }
            }
            $out[] = array(
                'attribute'   => (string)$identifier,
                'has_content' => (bool)$attribute->attribute( 'has_content' ),
                'alternative_text' => $handler instanceof eZImageAliasHandler ? $this->truncate( (string)$handler->attribute( 'alternative_text' ), 200 ) : '',
                'aliases'     => $aliases,
            );
        }

        return array( 'object_id' => (int)$object->attribute( 'id' ), 'name' => (string)$object->attribute( 'name' ),
                      'image_attributes' => $out,
                      'note' => 'Only aliases already generated are listed; this tool creates none.' );
    }

    private function files( eZContentObject $object )
    {
        $out = array();
        foreach ( (array)$object->fetchDataMap() as $identifier => $attribute )
        {
            $type = $attribute->attribute( 'data_type_string' );
            if ( !in_array( $type, array( 'ezbinaryfile', 'ezmedia', 'enhancedezbinaryfile' ), true ) )
            {
                continue;
            }
            $content = $attribute->attribute( 'has_content' ) ? $attribute->content() : null;
            $row     = array( 'attribute' => (string)$identifier, 'datatype' => $type, 'has_content' => $content !== null );
            if ( is_object( $content ) && method_exists( $content, 'storedFileInfo' ) )
            {
                $info = $content->storedFileInfo();
                $row += array(
                    'original_filename' => (string)( $info['original_filename'] ?? '' ),
                    'mime_type'         => (string)( $info['mime_type'] ?? '' ),
                    'path'              => (string)( $info['filepath'] ?? '' ),
                ) + self::fileState( $info['filepath'] ?? '' );
            }
            $out[] = $row;
        }

        return array( 'object_id' => (int)$object->attribute( 'id' ), 'name' => (string)$object->attribute( 'name' ), 'file_attributes' => $out );
    }

    private function missing( $kind, $limit, $offset )
    {
        $classes = array( 'binary' => 'eZBinaryFile', 'media' => 'eZMedia', 'image' => 'eZImageFile' );
        if ( !isset( $classes[$kind] ) )
        {
            return array( 'error' => "Unknown kind '{$kind}'.", 'available' => array_keys( $classes ) );
        }
        $class   = $classes[$kind];
        $def     = $class::definition();
        $total   = (int)eZPersistentObject::count( $def );
        $budget  = max( 1, (int)$this->setting( 'ToolSettings', 'ScanMaxFiles', 20000 ) );
        $scanned = 0;
        $missing = array();
        $batch   = 200;
        $started = microtime( true );
        $cursor  = $offset;

        while ( $scanned < $budget && count( $missing ) < $limit && $cursor < $total && microtime( true ) - $started < 20 )
        {
            $rows = (array)eZPersistentObject::fetchObjectList( $def, null, null, null,
                                                                array( 'offset' => $cursor, 'length' => min( $batch, $budget - $scanned ) ), true );
            if ( $rows === array() )
            {
                break;
            }
            foreach ( $rows as $row )
            {
                $cursor++;
                $scanned++;
                $path = $kind === 'image' ? (string)$row->attribute( 'filepath' ) : (string)( $row->storedFileInfo()['filepath'] ?? '' );
                if ( $path === '' || self::fileState( $path )['exists'] )
                {
                    continue;
                }
                $missing[] = array(
                    'contentobject_attribute_id' => (int)$row->attribute( 'contentobject_attribute_id' ),
                    'version'                    => $kind === 'image' ? null : (int)$row->attribute( 'version' ),
                    'path'                       => $path,
                );
                if ( count( $missing ) >= $limit )
                {
                    break;
                }
            }
        }

        return array(
            'kind'        => $kind,
            'stored'      => $total,
            'scanned'     => $scanned,
            'next_offset' => $cursor < $total ? $cursor : null,
            'truncated'   => $cursor < $total,
            'missing'     => $missing,
            'returned'    => count( $missing ),
        );
    }
}
