<?php
/**
 * exp_info_collection — what visitors submitted through information
 * collector forms (contact forms, polls, feedback): which objects collect,
 * how many submissions each has, and one submission's fields.
 *
 * Submissions are personal data by nature. The values are never returned
 * unless the caller asks with include_values=true AND [Privacy]
 * RedactPersonalData is false; otherwise a submission shows its field
 * identifiers, datatypes and whether each field has content. The user
 * identifier (a hash of the visitor's session or IP) is never returned.
 */
class expMcpInfoCollectionTool extends expMcpToolBase
{
    const ACTIONS = array( 'objects', 'counts', 'collection' );

    /** Rows read at most to count submissions per object. */
    const COUNT_SCAN = 50000;

    public static function description()
    {
        return 'Information collections (form submissions). "objects" lists the objects that have submissions, '
             . 'with counts; "counts" the submission count of one object and its collecting fields (object_id); '
             . '"collection" lists the submissions of an object (object_id) or shows one (collection_id). Values are hidden: only field identifiers, datatypes and whether they are filled, '
             . 'unless include_values=true and [Privacy] RedactPersonalData=false.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'         => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Default "objects".' ),
                'object_id'      => array( 'type' => 'integer', 'description' => 'counts/collection: the collecting object.' ),
                'collection_id'  => array( 'type' => 'integer', 'description' => 'collection: one submission.' ),
                'include_values' => array( 'type' => 'boolean', 'description' => 'collection: the submitted values; only honoured when [Privacy] RedactPersonalData=false.' ),
                'limit'          => array( 'type' => 'integer', 'description' => 'Rows per page.' ),
                'offset'         => array( 'type' => 'integer', 'description' => 'Rows to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $object_id = null, $collection_id = null, $include_values = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $object_id, $collection_id, $include_values, $limit, $offset ) {
            $limit  = $this->clampLimit( $limit );
            $offset = max( 0, (int)$offset );
            switch ( $action ?? 'objects' )
            {
                case 'objects':
                    return $this->objects( $limit, $offset );
                case 'counts':
                    return $this->counts( $object_id );
                case 'collection':
                    return $collection_id !== null
                        ? $this->collection( (int)$collection_id, (bool)$include_values )
                        : $this->collections( $object_id, $limit, $offset );
                default:
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
            }
        } );
    }

    private function objects( $limit, $offset )
    {
        $rows = (array)eZPersistentObject::fetchObjectList( eZInformationCollection::definition(), array( 'contentobject_id' ), null, null,
                                                            array( 'offset' => 0, 'length' => self::COUNT_SCAN ), false );
        $counts = array();
        foreach ( $rows as $row )
        {
            $id = (int)$row['contentobject_id'];
            $counts[$id] = ( $counts[$id] ?? 0 ) + 1;
        }
        arsort( $counts );
        $out = array();
        foreach ( array_slice( $counts, $offset, $limit, true ) as $id => $count )
        {
            $object = eZContentObject::fetch( $id );
            $out[] = array(
                'object_id'        => $id,
                'name'             => $object instanceof eZContentObject ? (string)$object->attribute( 'name' ) : null,
                'class_identifier' => $object instanceof eZContentObject ? (string)$object->attribute( 'class_identifier' ) : null,
                'collections'      => $count,
            );
        }

        return $this->page( $out, count( $counts ), $offset, $limit ) + array( 'scan_truncated' => count( $rows ) >= self::COUNT_SCAN );
    }

    private function counts( $objectId )
    {
        if ( $objectId === null )
        {
            return array( 'error' => '"counts" needs object_id.', 'hint' => 'action "objects" lists them.' );
        }
        $object = eZContentObject::fetch( (int)$objectId );
        if ( !$object instanceof eZContentObject )
        {
            return array( 'error' => "Object {$objectId} does not exist." );
        }
        $fields = array();
        foreach ( (array)$object->fetchDataMap() as $identifier => $attribute )
        {
            $classAttribute = $attribute->attribute( 'contentclass_attribute' );
            if ( $classAttribute instanceof eZContentClassAttribute && $classAttribute->attribute( 'is_information_collector' ) )
            {
                $fields[] = array( 'identifier' => (string)$identifier, 'datatype' => (string)$attribute->attribute( 'data_type_string' ),
                                   'required' => (bool)$classAttribute->attribute( 'is_required' ) );
            }
        }

        return array(
            'object_id'   => (int)$objectId,
            'name'        => (string)$object->attribute( 'name' ),
            'collections' => (int)eZInformationCollection::fetchCollectionCountForObject( (int)$objectId ),
            'fields'      => $fields,
        );
    }

    private function collections( $objectId, $limit, $offset )
    {
        if ( $objectId === null )
        {
            return array( 'error' => '"collection" needs collection_id, or object_id to list the submissions of an object.' );
        }
        $def   = eZInformationCollection::definition();
        $conds = array( 'contentobject_id' => (int)$objectId );
        $total = (int)eZPersistentObject::count( $def, $conds );
        $rows  = (array)eZPersistentObject::fetchObjectList( $def, null, $conds, array( 'created' => 'desc' ),
                                                             array( 'offset' => $offset, 'length' => $limit ), false );
        $out = array();
        foreach ( $rows as $row )
        {
            $out[] = array( 'collection_id' => (int)$row['id'], 'created' => (int)$row['created'],
                            'modified' => (int)$row['modified'], 'creator_id' => (int)$row['creator_id'] );
        }

        return array( 'object_id' => (int)$objectId ) + $this->page( $out, $total, $offset, $limit );
    }

    private function collection( $collectionId, $includeValues )
    {
        $collection = eZInformationCollection::fetch( $collectionId );
        if ( !$collection instanceof eZInformationCollection )
        {
            return array( 'error' => "There is no information collection {$collectionId}." );
        }
        $showValues = $includeValues && !$this->redacting();
        $fields = array();
        foreach ( (array)$collection->dataMap() as $identifier => $attribute )
        {
            $text  = (string)$attribute->attribute( 'data_text' );
            $field = array(
                'identifier' => (string)$identifier,
                'datatype'   => (string)( $attribute->attribute( 'contentclass_attribute' ) instanceof eZContentClassAttribute
                    ? $attribute->attribute( 'contentclass_attribute' )->attribute( 'data_type_string' ) : '' ),
                'filled'     => $text !== '' || (int)$attribute->attribute( 'data_int' ) !== 0 || (float)$attribute->attribute( 'data_float' ) != 0,
            );
            if ( $showValues )
            {
                $field['data_text']  = $this->truncate( $text, 2000 );
                $field['data_int']   = (int)$attribute->attribute( 'data_int' );
                $field['data_float'] = (float)$attribute->attribute( 'data_float' );
            }
            $fields[] = $field;
        }

        return array(
            'collection_id' => $collectionId,
            'object_id'     => (int)$collection->attribute( 'contentobject_id' ),
            'created'       => (int)$collection->attribute( 'created' ),
            'creator_id'    => (int)$collection->attribute( 'creator_id' ),
            'values_shown'  => $showValues,
            'fields'        => $fields,
            'note'          => $showValues ? 'Values shown: [Privacy] RedactPersonalData is false.'
                                           : 'Values hidden; they need include_values=true and [Privacy] RedactPersonalData=false.',
        );
    }
}
