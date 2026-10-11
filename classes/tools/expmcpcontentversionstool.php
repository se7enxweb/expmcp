<?php
/**
 * exp_content_versions — the versions of an object, one version's content,
 * and the drafts and pending versions of the installation.
 *
 * Read-only. "Why does the page still show the old text" usually has its
 * answer here: a draft never published, a version stuck in pending, an
 * archived version that was meant to be current. Creators are reported by
 * id only.
 */
class expMcpContentVersionsTool extends expMcpToolBase
{
    const STATUS_NAMES = array(
        0 => 'draft',
        1 => 'published',
        2 => 'pending',
        3 => 'archived',
        4 => 'rejected',
        5 => 'internal_draft',
        6 => 'repeat',
        7 => 'queued',
    );

    public static function description()
    {
        return 'Lists and reads content versions. "list" (default) gives every version of one object '
             . '(node_id, object_id or remote_id) with status, languages, creator id and dates; "get" '
             . 'returns one version\'s attribute values (truncated); "drafts" lists draft versions across '
             . 'the installation, or of one object; "pending" lists versions waiting for approval. Use it to '
             . 'find out why published content differs from what an editor expects.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'    => array( 'type' => 'string', 'enum' => array( 'list', 'get', 'drafts', 'pending' ),
                                      'description' => 'list (default), get, drafts or pending.' ),
                'node_id'   => array( 'type' => 'integer', 'description' => 'The object by one of its nodes.' ),
                'object_id' => array( 'type' => 'integer', 'description' => 'The object by id.' ),
                'remote_id' => array( 'type' => 'string', 'description' => 'The object by remote id.' ),
                'version'   => array( 'type' => 'integer', 'description' => 'get: the version number (default the current one).' ),
                'language'  => array( 'type' => 'string', 'description' => 'get: the language code of the values (default the version\'s initial language).' ),
                'limit'     => array( 'type' => 'integer', 'description' => 'Rows to return.' ),
                'offset'    => array( 'type' => 'integer', 'description' => 'Rows to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $node_id = null, $object_id = null, $remote_id = null, $version = null,
                         $language = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $node_id, $object_id, $remote_id, $version, $language, $limit, $offset ) {
            $action = $action ?? 'list';
            $limit  = $this->clampLimit( $limit );
            $offset = max( 0, (int)$offset );

            try
            {
                switch ( $action )
                {
                    case 'list':
                        $object = $this->resolveObject( $node_id, $object_id, $remote_id )['object'];
                        return $this->listVersions( $object, $limit, $offset );

                    case 'get':
                        $object = $this->resolveObject( $node_id, $object_id, $remote_id )['object'];
                        return $this->getVersion( $object, $version, $language );

                    case 'drafts':
                    case 'pending':
                        $object = null;
                        if ( $node_id !== null || $object_id !== null || ( $remote_id !== null && $remote_id !== '' ) )
                        {
                            $object = $this->resolveObject( $node_id, $object_id, $remote_id )['object'];
                        }
                        return $this->byStatus( $action === 'drafts' ? 0 : 2, $object, $limit, $offset );

                    default:
                        return array( 'error' => "Unknown action '{$action}'.", 'available' => array( 'list', 'get', 'drafts', 'pending' ) );
                }
            }
            catch ( RuntimeException $e )
            {
                return array( 'error' => $e->getMessage() );
            }
        } );
    }

    private function listVersions( eZContentObject $object, $limit, $offset )
    {
        $all = $object->versions( true, array( 'sort' => array( 'version' => 'desc' ) ) );
        $all = is_array( $all ) ? $all : array();

        $rows = array();
        foreach ( array_slice( $all, $offset, $limit ) as $version )
        {
            $rows[] = $this->versionRow( $version );
        }

        return array(
            'object_id'       => (int)$object->attribute( 'id' ),
            'name'            => (string)$object->attribute( 'name' ),
            'current_version' => (int)$object->attribute( 'current_version' ),
            'total'           => count( $all ),
            'returned'        => count( $rows ),
            'offset'          => $offset,
            'has_more'        => $offset + count( $rows ) < count( $all ),
            'versions'        => $rows,
        );
    }

    private function getVersion( eZContentObject $object, $versionNumber, $language )
    {
        $number  = $versionNumber === null ? (int)$object->attribute( 'current_version' ) : (int)$versionNumber;
        $version = eZContentObjectVersion::fetchVersion( $number, (int)$object->attribute( 'id' ) );
        if ( !$version instanceof eZContentObjectVersion )
        {
            return array(
                'error' => "Object {$object->attribute( 'id' )} has no version {$number}.",
                'hint'  => 'action "list" gives the version numbers.',
            );
        }

        $languages = $this->languages( $version );
        $code      = $language !== null && $language !== '' ? (string)$language : (string)$version->initialLanguageCode();
        if ( $languages !== array() && !in_array( $code, $languages, true ) )
        {
            return array(
                'error'     => "Version {$number} has no translation '{$code}'.",
                'available' => $languages,
            );
        }

        $attributes = array();
        $list       = $version->contentObjectAttributes( $code );
        foreach ( is_array( $list ) ? $list : array() as $attribute )
        {
            $attributes[(string)$attribute->attribute( 'contentclass_attribute_identifier' )] = array(
                'datatype' => (string)$attribute->attribute( 'data_type_string' ),
                'value'    => $this->truncate( (string)$attribute->toString() ),
            );
        }

        return array( 'object_id' => (int)$object->attribute( 'id' ), 'language' => $code )
             + $this->versionRow( $version )
             + array( 'attributes' => $attributes );
    }

    private function byStatus( $status, ?eZContentObject $object, $limit, $offset )
    {
        $filters = array( 'status' => $status );
        if ( $object !== null )
        {
            $filters['contentobject_id'] = (int)$object->attribute( 'id' );
        }

        $total = (int)eZPersistentObject::count( eZContentObjectVersion::definition(), $filters );
        $list  = eZPersistentObject::fetchObjectList(
            eZContentObjectVersion::definition(), null, $filters,
            array( 'modified' => 'desc' ), array( 'offset' => $offset, 'length' => $limit ), true
        );

        $rows = array();
        foreach ( is_array( $list ) ? $list : array() as $version )
        {
            $owner = $version->contentObject();
            $rows[] = array(
                'object_id'        => (int)$version->attribute( 'contentobject_id' ),
                'object_name'      => $owner instanceof eZContentObject ? (string)$owner->attribute( 'name' ) : null,
                'class_identifier' => $owner instanceof eZContentObject ? (string)$owner->attribute( 'class_identifier' ) : null,
            ) + $this->versionRow( $version );
        }

        return array( 'status' => self::STATUS_NAMES[$status] )
             + $this->page( $rows, $total, $offset, $limit );
    }

    private function versionRow( eZContentObjectVersion $version )
    {
        $status = (int)$version->attribute( 'status' );

        return array(
            'version'          => (int)$version->attribute( 'version' ),
            'status'           => $status,
            'status_name'      => self::STATUS_NAMES[$status] ?? 'unknown',
            'initial_language' => (string)$version->initialLanguageCode(),
            'language_codes'   => $this->languages( $version ),
            'creator_id'       => (int)$version->attribute( 'creator_id' ),
            'created'          => $this->iso( $version->attribute( 'created' ) ),
            'modified'         => $this->iso( $version->attribute( 'modified' ) ),
        );
    }

    private function languages( eZContentObjectVersion $version )
    {
        $decoded = eZContentLanguage::decodeLanguageMask( (int)$version->attribute( 'language_mask' ), true );

        return array_values( (array)( $decoded['language_list'] ?? array() ) );
    }

    private function iso( $timestamp )
    {
        return $timestamp ? gmdate( 'c', (int)$timestamp ) : null;
    }
}
