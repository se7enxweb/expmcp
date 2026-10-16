<?php
/**
 * Import step 2: class groups, classes and class attributes.
 *
 * Package files: classes/<id>.json, each the raw class row plus its groups
 * and the raw rows of its attributes (version 0):
 *
 *   {"id": 50, "remote_id": "...", "identifier": "report", "contentobject_name": "<title>",
 *    "url_alias_name": "", "is_container": 1, "always_available": 0, "sort_field": 1, "sort_order": 1,
 *    "serialized_name_list": "a:2:{...}", "serialized_description_list": "...",
 *    "groups": [{"id": 1, "name": "Content"}],
 *    "attributes": [{"id": 400, "identifier": "title", "data_type_string": "ezstring",
 *                    "placement": 1, "is_required": 1, "is_searchable": 1, "can_translate": 1,
 *                    "is_information_collector": 0, "category": "", "serialized_name_list": "...",
 *                    "serialized_description_list": "...", "serialized_data_text": "...",
 *                    "data_int1": 0, ..., "data_float1": 0, ..., "data_text1": "", ...}]}
 *
 * Classes are found again by id and remote_id (preserve) or by remote_id,
 * then identifier (remap):
 *
 *   - same id, same remote_id: matched (a kernel default or an earlier run).
 *     Missing attributes are added (and initialised on existing objects),
 *     the data_* fields and flags of existing ones updated, unless
 *     SkipExisting. Target attributes the package lacks are never removed.
 *   - same id, other remote_id; or remote_id/identifier under another id
 *     (preserve): refused with a warning, nothing written.
 *   - otherwise created with the package id (preserve) or a kernel id
 *     (remap), as eZContentClassPackageHandler::install() builds a class,
 *     but from the raw rows.
 *
 * A class attribute id that is taken in the target is never overwritten: in
 * preserve mode the class (or, for a class the target holds, the attribute)
 * is refused and nothing of it is written; ids are recorded in the mapping
 * only after the transaction that stored them committed.
 *
 * Untrusted input: serialized_name_list, serialized_description_list and
 * serialized_data_text must unserialize to arrays of texts and are
 * serialized again (expMcpDatasetImportGuard::sanitizeSerializedFields());
 * a class with an attribute of a denied datatype is refused, and on a class
 * the target holds such attributes are neither added nor changed. Adding an
 * attribute to a class with more than INITIALIZE_OBJECTS_LIMIT objects is
 * left to the class tools (it would initialise every object in one call).
 *
 * Remap: class attribute parameters that hold node ids (default placement
 * of ezobjectrelation(list)) are copied as they are; the step warns about
 * every such attribute.
 */
class expMcpDatasetStepClasses extends expMcpDatasetStepBase
{
    const STEP = 2;

    const CLASS_FIELDS = array( 'identifier', 'remote_id', 'contentobject_name', 'url_alias_name', 'is_container',
                                'always_available', 'sort_field', 'sort_order', 'serialized_name_list',
                                'serialized_description_list', 'created', 'modified' );

    const ATTRIBUTE_FIELDS = array( 'identifier', 'data_type_string', 'placement', 'is_searchable', 'is_required',
                                    'can_translate', 'is_information_collector', 'category', 'serialized_name_list',
                                    'serialized_description_list', 'serialized_data_text',
                                    'data_int1', 'data_int2', 'data_int3', 'data_int4',
                                    'data_float1', 'data_float2', 'data_float3', 'data_float4',
                                    'data_text1', 'data_text2', 'data_text3', 'data_text4', 'data_text5' );

    /** Fields of an existing attribute a re-import updates. */
    const ATTRIBUTE_UPDATE_FIELDS = array( 'is_searchable', 'is_required', 'can_translate', 'is_information_collector', 'category',
                                           'data_int1', 'data_int2', 'data_int3', 'data_int4',
                                           'data_float1', 'data_float2', 'data_float3', 'data_float4',
                                           'data_text1', 'data_text2', 'data_text3', 'data_text4', 'data_text5' );

    /** Datatypes whose class parameters may hold node ids. */
    const NODE_PARAMETER_DATATYPES = array( 'ezobjectrelation', 'ezobjectrelationlist' );

    /** Objects of a class above which the import adds no attribute to it. */
    const INITIALIZE_OBJECTS_LIMIT = 1000;

    public function run( expMcpDatasetImportContext $context, $budgetSeconds = null )
    {
        $result = new expMcpDatasetStepResult( self::STEP, 'classes', $context );
        $files  = glob( $this->env->package()->directory() . '/classes/*.json' ) ?: array();
        sort( $files );

        foreach ( $files as $file )
        {
            $class = json_decode( (string)file_get_contents( $file ), true );
            if ( !is_array( $class ) || empty( $class['id'] ) || empty( $class['identifier'] ) || !is_string( $class['identifier'] )
                 || (string)(int)$class['id'] !== basename( $file, '.json' )
                 || ( isset( $class['attributes'] ) && !is_array( $class['attributes'] ) ) )
            {
                $result->warn( 'class-invalid', 'A class file of the package has no id or identifier, or not the id of its file name.',
                               array( 'file' => basename( $file ) ) );
                continue;
            }
            $refusal = self::refusal( $class );
            if ( $refusal !== null )
            {
                $result->warn( $refusal['code'], $refusal['message'],
                               array( 'class_id' => (int)$class['id'], 'class' => (string)$class['identifier'] ) + $refusal['context'] );
                $result->count( 'classes_refused' );
                continue;
            }
            $this->importClass( $context, $result, self::sanitize( $class ) );
        }

        eZContentClass::expireCache();
        eZContentClassAttribute::expireCache();
        return $result->toArray();
    }

    /**
     * Why a package class must not be written at all, or null. Kernel-free.
     *
     * @return array|null code, message, context
     */
    public static function refusal( array $class )
    {
        $attributes = isset( $class['attributes'] ) ? (array)$class['attributes'] : array();
        foreach ( $attributes as $attribute )
        {
            if ( !is_array( $attribute ) )
            {
                return array( 'code' => 'class-invalid', 'message' => 'A class attribute of the package is not a JSON object; nothing written.',
                              'context' => array() );
            }
        }
        try
        {
            expMcpDatasetImportGuard::sanitizeSerializedFields( $class );
            foreach ( $attributes as $attribute )
            {
                expMcpDatasetImportGuard::sanitizeSerializedFields( $attribute );
            }
        }
        catch ( InvalidArgumentException $e )
        {
            return array( 'code' => 'class-serialized-refused',
                          'message' => 'A serialized field of the class is not a serialized list of texts; nothing of the class was written.',
                          'context' => array( 'error' => $e->getMessage() ) );
        }

        return null;
    }

    /**
     * The class row with its serialized fields (and those of its
     * attributes) rebuilt from plain arrays. Call refusal() first.
     */
    public static function sanitize( array $class )
    {
        $class = expMcpDatasetImportGuard::sanitizeSerializedFields( $class );
        if ( isset( $class['attributes'] ) )
        {
            foreach ( $class['attributes'] as $i => $attribute )
            {
                $class['attributes'][$i] = expMcpDatasetImportGuard::sanitizeSerializedFields( $attribute );
            }
        }

        return $class;
    }

    /**
     * @return string[] the denied datatypes among the class's attributes
     */
    public static function deniedDatatypesOf( array $class )
    {
        $datatypes = array();
        foreach ( isset( $class['attributes'] ) ? (array)$class['attributes'] : array() as $attribute )
        {
            $datatypes[] = isset( $attribute['data_type_string'] ) ? (string)$attribute['data_type_string'] : '';
        }

        return expMcpDatasetImportGuard::deniedAmong( $datatypes );
    }

    private function importClass( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result, array $row )
    {
        $id         = (int)$row['id'];
        $identifier = (string)$row['identifier'];
        $remoteId   = isset( $row['remote_id'] ) ? (string)$row['remote_id'] : '';
        $def        = eZContentClass::definition();
        $ctx        = array( 'class_id' => $id, 'class' => $identifier );

        $byRemote     = $remoteId !== '' ? self::rawRow( $def, array( 'remote_id' => $remoteId, 'version' => 0 ) ) : null;
        $byIdentifier = self::rawRow( $def, array( 'identifier' => $identifier, 'version' => 0 ) );
        $existing     = null;

        if ( $context->isPreserve() )
        {
            $byId = self::rawRow( $def, array( 'id' => $id ) );
            if ( $byId )
            {
                if ( (int)$byId['version'] !== 0 || $remoteId === '' || $byId['remote_id'] !== $remoteId )
                {
                    $result->warn( 'class-id-taken', 'The class id is used by another class in the target; nothing written.', $ctx );
                    return;
                }
                $existing = $byId;
            }
            elseif ( $byRemote || $byIdentifier )
            {
                $result->warn( 'class-key-taken', 'The class remote_id or identifier exists under another id in the target; nothing written.',
                               $ctx + array( 'target_id' => (int)( $byRemote ? $byRemote['id'] : $byIdentifier['id'] ) ) );
                return;
            }
        }
        elseif ( $byRemote )
        {
            $existing = $byRemote;
        }
        elseif ( $byIdentifier )
        {
            $existing = $byIdentifier;
            $result->warn( 'class-matched-by-identifier', 'The class was matched by its identifier; its remote_id differs.',
                           $ctx + array( 'target_id' => (int)$byIdentifier['id'] ) );
        }

        if ( $existing )
        {
            $targetId = (int)$existing['id'];
            $context->allocator()->record( 'class', $id, $targetId, $remoteId );
            if ( $context->option( 'SkipExisting', false ) )
            {
                $this->recordAttributeIds( $context, $targetId, $row );
                $result->count( 'classes_skipped' );
                return;
            }
            $class = eZContentClass::fetch( $targetId );
            $this->syncAttributes( $context, $result, $class, $row );
            $this->assignGroups( $context, $result, $class, $row );
            $result->count( 'classes_matched' );
            return;
        }

        $denied = self::deniedDatatypesOf( $row );
        if ( $denied )
        {
            $result->warn( 'class-denied-datatype', 'The class has attributes of datatypes an import never creates; nothing of it was written.',
                           $ctx + array( 'datatypes' => $denied ) );
            $result->count( 'classes_refused' );
            return;
        }

        $values = array( 'version' => 0 );
        foreach ( self::CLASS_FIELDS as $field )
        {
            if ( array_key_exists( $field, $row ) && $row[$field] !== null && is_scalar( $row[$field] ) )
            {
                $values[$field] = $row[$field];
            }
        }
        $pending = array();
        $db = eZDB::instance();
        $level = expMcpDatasetImportGuard::transactionLevel( $db );
        $db->begin();
        try
        {
            $class = eZContentClass::create( (int)$context->option( 'OwnerId', 14 ), $values );
            $presetId = $context->allocator()->targetId( 'class', $id );
            if ( $presetId !== null )
            {
                $class->setAttribute( 'id', $presetId );
            }
            $class->store();
            $classId = (int)$class->attribute( 'id' );
            if ( $presetId !== null )
            {
                if ( $classId !== $presetId )
                {
                    throw new RuntimeException( "Class was stored as {$classId} instead of {$presetId}." );
                }
                $context->allocator()->touch( 'ezcontentclass' );
            }
            $pending[] = array( 'class', $id, $classId, $remoteId );

            $created = 0;
            foreach ( isset( $row['attributes'] ) ? (array)$row['attributes'] : array() as $attributeRow )
            {
                $created += $this->createAttribute( $context, $result, $classId, $identifier, $attributeRow, false, $pending, true ) ? 1 : 0;
            }
            $this->assignGroups( $context, $result, $class, $row );
            if ( $db->commit() === false )
            {
                throw new RuntimeException( 'The database refused the transaction.' );
            }
        }
        catch ( Throwable $e )
        {
            expMcpDatasetImportGuard::rollbackTo( $db, $level );
            $result->warn( 'class-failed', 'The class could not be created; nothing of it was written.',
                           $ctx + array( 'error' => substr( $e->getMessage(), 0, 200 ) ) );
            $result->count( 'classes_failed' );
            return;
        }
        foreach ( $pending as $record )
        {
            $context->allocator()->record( $record[0], $record[1], $record[2], isset( $record[3] ) ? $record[3] : '' );
        }
        $result->count( 'classes_created' );
        $result->count( 'class_attributes_created', $created );
    }

    /**
     * Stores one class attribute. In preserve mode a taken attribute id is
     * an exception ($strict, inside the class transaction) or a refusal
     * with a warning; the mapping is appended to $pending, never recorded
     * here.
     *
     * @param bool $initializeObjects true for an attribute added to a class that may have objects
     * @param array $pending array( kind, old id, new id ) entries to record after the commit
     * @param bool $strict throw instead of warning (the caller rolls the whole class back)
     * @return eZContentClassAttribute|null
     */
    private function createAttribute( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result,
                                      $classId, $classIdentifier, array $row, $initializeObjects, array &$pending, $strict )
    {
        $identifier = isset( $row['identifier'] ) && is_string( $row['identifier'] ) ? $row['identifier'] : '';
        $datatype   = isset( $row['data_type_string'] ) && is_string( $row['data_type_string'] ) ? $row['data_type_string'] : '';
        $oldId      = isset( $row['id'] ) ? (int)$row['id'] : 0;
        $ctx        = array( 'class' => $classIdentifier, 'attribute' => $identifier );
        if ( expMcpDatasetImportGuard::isDeniedDatatype( $datatype ) )
        {
            if ( $strict )
            {
                throw new RuntimeException( "Attribute {$identifier} has the denied datatype {$datatype}." );
            }
            $result->warn( 'class-attribute-denied-datatype', 'A class attribute of a datatype an import never creates was left out.',
                           $ctx + array( 'datatype' => $datatype ) );
            return null;
        }
        if ( $identifier === '' || !preg_match( '/^[a-z0-9_]+\z/', $identifier ) || $datatype === ''
             || !eZDataType::create( $datatype ) instanceof eZDataType )
        {
            $result->warn( 'class-attribute-invalid', 'A class attribute has no valid identifier or an unknown datatype; it was not created.',
                           $ctx + array( 'datatype' => $datatype ) );
            return null;
        }

        $values = array( 'version' => 0 );
        foreach ( self::ATTRIBUTE_FIELDS as $field )
        {
            if ( array_key_exists( $field, $row ) && $row[$field] !== null && is_scalar( $row[$field] ) )
            {
                $values[$field] = $row[$field];
            }
        }

        $presetId = ( $oldId > 0 ) ? $context->allocator()->targetId( 'class_attribute', $oldId ) : null;
        if ( $presetId !== null && self::rawRow( eZContentClassAttribute::definition(), array( 'id' => $presetId ) ) )
        {
            if ( $strict )
            {
                throw new RuntimeException( "The class attribute id {$presetId} ({$identifier}) is taken in the target." );
            }
            $result->warn( 'class-attribute-id-taken', 'The class attribute id is taken in the target; the attribute was not created.',
                           $ctx + array( 'id' => $oldId ) );
            $result->count( 'class_attributes_refused' );
            return null;
        }
        $attribute = eZContentClassAttribute::create( $classId, $datatype, $values );
        if ( $presetId !== null )
        {
            $attribute->setAttribute( 'id', $presetId );
        }
        $attribute->store();
        if ( $presetId !== null && (int)$attribute->attribute( 'id' ) !== $presetId )
        {
            throw new RuntimeException( "The class attribute was stored as {$attribute->attribute( 'id' )} instead of {$presetId}." );
        }
        if ( isset( $row['serialized'] ) && is_string( $row['serialized'] ) && $row['serialized'] !== '' && !array_key_exists( 'data_text5', $row ) )
        {
            $this->unserializeParameters( $attribute, $row['serialized'] );
            $attribute->store();
        }
        if ( $presetId !== null )
        {
            $context->allocator()->touch( 'ezcontentclass_attribute' );
        }
        if ( $oldId > 0 )
        {
            $pending[] = array( 'class_attribute', $oldId, (int)$attribute->attribute( 'id' ) );
        }
        if ( !$context->isPreserve() && in_array( $datatype, self::NODE_PARAMETER_DATATYPES, true ) )
        {
            $result->warn( 'class-attribute-parameters-not-remapped',
                           'Class parameters of this relation attribute may name nodes by id; they were copied unchanged.', $ctx );
        }
        if ( $initializeObjects )
        {
            $attribute->initializeObjectAttributes();
        }
        return $attribute;
    }

    private function syncAttributes( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result,
                                     eZContentClass $class, array $row )
    {
        $classId    = (int)$class->attribute( 'id' );
        $identifier = (string)$class->attribute( 'identifier' );
        $byIdentifier = array();
        foreach ( $class->fetchAttributes() as $attribute )
        {
            $byIdentifier[$attribute->attribute( 'identifier' )] = $attribute;
        }
        $objectCount = null;
        foreach ( isset( $row['attributes'] ) ? (array)$row['attributes'] : array() as $attributeRow )
        {
            $attributeIdentifier = isset( $attributeRow['identifier'] ) && is_string( $attributeRow['identifier'] ) ? $attributeRow['identifier'] : '';
            $packageDatatype     = isset( $attributeRow['data_type_string'] ) && is_string( $attributeRow['data_type_string'] ) ? $attributeRow['data_type_string'] : '';
            $ctx = array( 'class' => $identifier, 'attribute' => $attributeIdentifier );
            if ( !isset( $byIdentifier[$attributeIdentifier] ) )
            {
                if ( expMcpDatasetImportGuard::isDeniedDatatype( $packageDatatype ) )
                {
                    $result->warn( 'class-attribute-denied-datatype', 'A class attribute of a datatype an import never creates was left out.',
                                   $ctx + array( 'datatype' => $packageDatatype ) );
                    continue;
                }
                if ( $objectCount === null )
                {
                    $objectCount = (int)eZContentObject::fetchSameClassListCount( $classId );
                }
                if ( $objectCount > self::INITIALIZE_OBJECTS_LIMIT )
                {
                    $result->warn( 'class-attribute-not-added', 'The class has too many objects to add an attribute during an import; '
                                   . 'add it with exp_class_write add_attribute or the class editor.',
                                   $ctx + array( 'objects' => $objectCount, 'limit' => self::INITIALIZE_OBJECTS_LIMIT ) );
                    continue;
                }
                $pending = array();
                try
                {
                    expMcpDatasetImportGuard::transaction( eZDB::instance(), function () use ( $context, $result, $classId, $identifier, $attributeRow, &$pending )
                    {
                        if ( $this->createAttribute( $context, $result, $classId, $identifier, $attributeRow, true, $pending, false ) )
                        {
                            $result->count( 'class_attributes_created' );
                        }
                    } );
                }
                catch ( Throwable $e )
                {
                    $result->warn( 'class-attribute-failed', 'The class attribute could not be added; nothing of it was written.',
                                   $ctx + array( 'error' => substr( $e->getMessage(), 0, 200 ) ) );
                    continue;
                }
                foreach ( $pending as $record )
                {
                    $context->allocator()->record( $record[0], $record[1], $record[2] );
                }
                continue;
            }
            $attribute = $byIdentifier[$attributeIdentifier];
            if ( isset( $attributeRow['id'] ) )
            {
                $context->allocator()->record( 'class_attribute', (int)$attributeRow['id'], (int)$attribute->attribute( 'id' ) );
            }
            if ( $packageDatatype !== '' && $packageDatatype !== $attribute->attribute( 'data_type_string' ) )
            {
                $result->warn( 'class-attribute-datatype-differs', 'The target attribute has another datatype; it was left unchanged.', $ctx );
                continue;
            }
            if ( expMcpDatasetImportGuard::isDeniedDatatype( (string)$attribute->attribute( 'data_type_string' ) ) )
            {
                $result->warn( 'class-attribute-denied-datatype', 'An attribute of a denied datatype is left as the target has it.',
                               $ctx + array( 'datatype' => (string)$attribute->attribute( 'data_type_string' ) ) );
                continue;
            }
            $changed = false;
            foreach ( self::ATTRIBUTE_UPDATE_FIELDS as $field )
            {
                if ( array_key_exists( $field, $attributeRow ) && $attributeRow[$field] !== null && is_scalar( $attributeRow[$field] )
                     && (string)$attribute->attribute( $field ) !== (string)$attributeRow[$field] )
                {
                    $attribute->setAttribute( $field, $attributeRow[$field] );
                    $changed = true;
                }
            }
            if ( $changed )
            {
                $attribute->store();
                $result->count( 'class_attributes_updated' );
            }
        }
    }

    /**
     * SkipExisting still needs the attribute mapping for later steps.
     */
    private function recordAttributeIds( expMcpDatasetImportContext $context, $classId, array $row )
    {
        $class = eZContentClass::fetch( $classId );
        if ( !$class instanceof eZContentClass )
        {
            return;
        }
        $byIdentifier = array();
        foreach ( $class->fetchAttributes() as $attribute )
        {
            $byIdentifier[$attribute->attribute( 'identifier' )] = (int)$attribute->attribute( 'id' );
        }
        foreach ( isset( $row['attributes'] ) ? (array)$row['attributes'] : array() as $attributeRow )
        {
            if ( isset( $attributeRow['id'], $attributeRow['identifier'], $byIdentifier[$attributeRow['identifier']] ) )
            {
                $context->allocator()->record( 'class_attribute', (int)$attributeRow['id'], $byIdentifier[$attributeRow['identifier']] );
            }
        }
    }

    private function assignGroups( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result,
                                   eZContentClass $class, array $row )
    {
        $classId = (int)$class->attribute( 'id' );
        foreach ( isset( $row['groups'] ) ? (array)$row['groups'] : array() as $groupRow )
        {
            $groupId = isset( $groupRow['id'] ) ? (int)$groupRow['id'] : 0;
            $name    = isset( $groupRow['name'] ) ? (string)$groupRow['name'] : '';
            if ( $name === '' )
            {
                continue;
            }
            $group = $this->findOrCreateGroup( $context, $result, $groupId, $name );
            if ( !$group )
            {
                continue;
            }
            $link = self::rawRow( eZContentClassClassGroup::definition(),
                                  array( 'contentclass_id' => $classId, 'contentclass_version' => 0,
                                         'group_id' => (int)$group->attribute( 'id' ) ) );
            if ( !$link )
            {
                $group->appendClass( $class );
                $result->count( 'class_group_links_added' );
            }
        }
    }

    /**
     * @return eZContentClassGroup|null
     */
    private function findOrCreateGroup( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result, $groupId, $name )
    {
        $mapped = $groupId > 0 ? $context->allocator()->newId( 'class_group', $groupId ) : null;
        if ( $mapped !== null )
        {
            return eZContentClassGroup::fetch( $mapped );
        }
        $byName = eZContentClassGroup::fetchByName( $name );
        if ( $context->isPreserve() && $groupId > 0 )
        {
            $byId = self::rawRow( eZContentClassGroup::definition(), array( 'id' => $groupId ) );
            if ( $byId && $byId['name'] === $name )
            {
                $context->allocator()->record( 'class_group', $groupId, $groupId );
                return eZContentClassGroup::fetch( $groupId );
            }
            if ( $byId || $byName )
            {
                $result->warn( 'class-group-id-taken', 'The class group id or name is used differently in the target; the class joins the group of that name.',
                               array( 'group_id' => $groupId ) );
            }
        }
        if ( $byName instanceof eZContentClassGroup )
        {
            if ( $groupId > 0 )
            {
                $context->allocator()->record( 'class_group', $groupId, (int)$byName->attribute( 'id' ) );
            }
            return $byName;
        }
        $group = eZContentClassGroup::create( (int)$context->option( 'OwnerId', 14 ) );
        $group->setAttribute( 'name', $name );
        $presetId = ( $context->isPreserve() && $groupId > 0
                      && !self::rawRow( eZContentClassGroup::definition(), array( 'id' => $groupId ) ) ) ? $groupId : null;
        if ( $presetId !== null )
        {
            $group->setAttribute( 'id', $presetId );
        }
        $group->store();
        if ( $presetId !== null )
        {
            $context->allocator()->touch( 'ezcontentclassgroup' );
        }
        if ( $groupId > 0 )
        {
            $context->allocator()->record( 'class_group', $groupId, (int)$group->attribute( 'id' ) );
        }
        $result->count( 'class_groups_created' );
        return $group;
    }

    /**
     * Applies the datatype parameters from the serialized class attribute
     * (the package handler's form) when the raw data_* fields are absent.
     */
    private function unserializeParameters( eZContentClassAttribute $attribute, $xml )
    {
        $dom = new DOMDocument( '1.0', 'utf-8' );
        $previous = libxml_use_internal_errors( true );
        $loaded = $dom->loadXML( $xml, LIBXML_NONET );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        if ( !$loaded || !$dom->documentElement )
        {
            return;
        }
        $parameters = $dom->documentElement->getElementsByTagName( 'datatype-parameters' )->item( 0 );
        $dataType = $attribute->dataType();
        if ( $dataType )
        {
            $dataType->unserializeContentClassAttribute( $attribute, $dom->documentElement, $parameters );
        }
    }
}
