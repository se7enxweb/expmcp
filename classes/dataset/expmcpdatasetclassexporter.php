<?php
/**
 * A content class as portable JSON, in both directions.
 *
 * **The definition** (classes/<id>.json of a dataset package, and the
 * `definition` parameter of exp_class_write create/export) carries two
 * forms of every class attribute:
 *
 *   - the raw row: every column of ezcontentclass_attribute (all data_int*,
 *     data_float*, data_text*, serialized_* fields, category, placement,
 *     the is_* flags, can_translate). Within one kernel these round-trip
 *     exactly, including datatypes the target does not know how to
 *     serialize;
 *   - `serialized`: the `<attribute>` element the class package handler
 *     writes (kernel/classes/packagehandlers/ezcontentclass/
 *     ezcontentclasspackagehandler.php, classDOMTree()), including the
 *     datatype's own serializeContentClassAttribute() parameters. This is the
 *     portable form: it names related classes by identifier where the raw
 *     row carries ids, so it is the one to use when ids are remapped.
 *
 * Class fields are the raw ezcontentclass row (version 0), plus the class
 * groups (id and name) and the names per language. What the package handler
 * adds and a dataset must not carry is left out: the "remote" block with the
 * site URL, and the creator's and modifier's login. creator_id and
 * modifier_id are exported as 0: a source user id means nothing (or
 * something else) on the target.
 *
 * **Import** (createClass()) follows the package handler, with the
 * differences the dataset import needs: the class id and the attribute ids
 * can be preserved (set before the first store(), see
 * eZPersistentObject::storeObject()), raw rows are stored as they are when
 * present, and a taken id, identifier or remote id is refused instead of
 * overwritten.
 *
 * fromRows(), validate(), classValues() and attributeValues() are
 * kernel-free; exportClass() and createClass() need the kernel.
 */
class expMcpDatasetClassCodec
{
    const FORMAT = 1;

    /** Class row fields that are exported as they are. */
    const CLASS_FIELDS = array(
        'id', 'identifier', 'remote_id', 'serialized_name_list', 'serialized_description_list',
        'contentobject_name', 'url_alias_name', 'is_container', 'always_available', 'language_mask',
        'initial_language_id', 'sort_field', 'sort_order', 'created', 'modified',
    );

    /** Integer class fields. */
    const CLASS_INTS = array(
        'id', 'is_container', 'always_available', 'language_mask', 'initial_language_id', 'sort_field',
        'sort_order', 'created', 'modified',
    );

    /** Class attribute row fields (everything of ezcontentclass_attribute but version and contentclass_id). */
    const ATTRIBUTE_FIELDS = array(
        'id', 'identifier', 'data_type_string', 'placement', 'is_searchable', 'is_required', 'can_translate',
        'is_information_collector', 'category', 'serialized_name_list', 'serialized_description_list',
        'serialized_data_text', 'data_int1', 'data_int2', 'data_int3', 'data_int4', 'data_float1',
        'data_float2', 'data_float3', 'data_float4', 'data_text1', 'data_text2', 'data_text3', 'data_text4',
        'data_text5',
    );

    /** Integer attribute fields. */
    const ATTRIBUTE_INTS = array(
        'id', 'placement', 'is_searchable', 'is_required', 'can_translate', 'is_information_collector',
        'data_int1', 'data_int2', 'data_int3', 'data_int4',
    );

    /** Float attribute fields. */
    const ATTRIBUTE_FLOATS = array( 'data_float1', 'data_float2', 'data_float3', 'data_float4' );

    // ----- kernel-free -----

    /**
     * Builds a definition from raw rows.
     *
     * @param array    $class      ezcontentclass row (any extra columns are ignored)
     * @param array[]  $attributes ezcontentclass_attribute rows
     * @param array[]  $groups     array( array( 'id' => int, 'name' => string ), ... )
     * @param string[] $serialized attribute id => <attribute> element as XML text
     * @param string[] $names      locale => name (ezcontentclass_name); empty: none listed
     * @return array
     */
    public static function fromRows( array $class, array $attributes, array $groups = array(), array $serialized = array(), array $names = array() )
    {
        $def = array( 'format' => self::FORMAT );
        foreach ( self::CLASS_FIELDS as $field )
        {
            $value = $class[$field] ?? ( in_array( $field, self::CLASS_INTS, true ) ? 0 : '' );
            $def[$field] = in_array( $field, self::CLASS_INTS, true ) ? (int)$value : (string)$value;
        }
        $def['version'] = 0;
        $def['creator_id'] = 0;
        $def['modifier_id'] = 0;
        ksort( $names );
        $def['names'] = array_map( 'strval', $names );

        $groupList = array();
        foreach ( $groups as $group )
        {
            $groupList[] = array( 'id' => (int)( $group['id'] ?? 0 ), 'name' => (string)( $group['name'] ?? '' ) );
        }
        usort( $groupList, function ( $a, $b ) { return $a['id'] <=> $b['id']; } );
        $def['groups'] = $groupList;

        $list = array();
        foreach ( $attributes as $row )
        {
            $attribute = array();
            foreach ( self::ATTRIBUTE_FIELDS as $field )
            {
                $value = $row[$field] ?? null;
                if ( in_array( $field, self::ATTRIBUTE_INTS, true ) )
                {
                    $value = (int)$value;
                }
                elseif ( in_array( $field, self::ATTRIBUTE_FLOATS, true ) )
                {
                    $value = (float)$value;
                }
                else
                {
                    $value = $value === null ? '' : (string)$value;
                }
                $attribute[$field] = $value;
            }
            $id = (int)( $row['id'] ?? 0 );
            $attribute['serialized'] = isset( $serialized[$id] ) ? (string)$serialized[$id] : null;
            $list[] = $attribute;
        }
        usort( $list, function ( $a, $b )
        {
            return array( $a['placement'], $a['id'] ) <=> array( $b['placement'], $b['id'] );
        } );
        $def['attributes'] = $list;

        return $def;
    }

    /**
     * Checks a definition before it is used.
     *
     * @param array $def
     * @return string[] problems; empty when the definition is usable
     */
    public static function validate( array $def )
    {
        $errors = array();
        if ( (int)( $def['format'] ?? self::FORMAT ) !== self::FORMAT )
        {
            $errors[] = 'unsupported class definition format';
        }
        if ( !isset( $def['identifier'] ) || !preg_match( '/^[a-z0-9_]+$/', (string)$def['identifier'] ) )
        {
            $errors[] = 'identifier must be lower case letters, digits and underscores';
        }
        if ( isset( $def['id'] ) && (int)$def['id'] < 0 )
        {
            $errors[] = 'id must not be negative';
        }
        if ( !isset( $def['attributes'] ) || !is_array( $def['attributes'] ) )
        {
            $errors[] = 'attributes must be a list';

            return $errors;
        }
        $seen = array();
        foreach ( $def['attributes'] as $i => $attribute )
        {
            $identifier = is_array( $attribute ) ? (string)( $attribute['identifier'] ?? '' ) : '';
            if ( !preg_match( '/^[a-z0-9_]+$/', $identifier ) )
            {
                $errors[] = "attribute {$i}: identifier must be lower case letters, digits and underscores";
                continue;
            }
            if ( isset( $seen[$identifier] ) )
            {
                $errors[] = "attribute {$identifier} is listed twice";
            }
            $seen[$identifier] = true;
            if ( !preg_match( '/^[A-Za-z0-9_]+$/', (string)( $attribute['data_type_string'] ?? '' ) ) )
            {
                $errors[] = "attribute {$identifier}: data_type_string is missing";
            }
            if ( isset( $attribute['serialized'] ) && $attribute['serialized'] !== null && $attribute['serialized'] !== '' )
            {
                if ( self::loadAttributeElement( (string)$attribute['serialized'] ) === null )
                {
                    $errors[] = "attribute {$identifier}: serialized is not an <attribute> element";
                }
            }
        }

        return $errors;
    }

    /**
     * The values eZContentClass::create() takes for a definition.
     *
     * @param array $def
     * @return array
     */
    public static function classValues( array $def )
    {
        $values = array( 'version' => 0 );
        foreach ( self::CLASS_FIELDS as $field )
        {
            if ( $field === 'id' || !array_key_exists( $field, $def ) )
            {
                continue;
            }
            $values[$field] = in_array( $field, self::CLASS_INTS, true ) ? (int)$def[$field] : (string)$def[$field];
        }

        return $values;
    }

    /**
     * The row eZContentClassAttribute::create() takes for one attribute of a
     * definition. The id is left out (the caller decides whether to keep it).
     *
     * @param array $attribute
     * @return array
     */
    public static function attributeValues( array $attribute )
    {
        $values = array( 'version' => 0 );
        foreach ( self::ATTRIBUTE_FIELDS as $field )
        {
            if ( $field === 'id' || $field === 'data_type_string' || !array_key_exists( $field, $attribute ) )
            {
                continue;
            }
            $value = $attribute[$field];
            if ( in_array( $field, self::ATTRIBUTE_INTS, true ) )
            {
                $value = (int)$value;
            }
            elseif ( in_array( $field, self::ATTRIBUTE_FLOATS, true ) )
            {
                $value = (float)$value;
            }
            else
            {
                $value = (string)$value;
            }
            $values[$field] = $value;
        }

        return $values;
    }

    /**
     * Whether an attribute carries its raw data_* row (as opposed to only
     * the serialized element).
     *
     * @param array $attribute
     * @return bool
     */
    public static function hasRawFields( array $attribute )
    {
        foreach ( array( 'data_int1', 'data_text1', 'data_float1', 'serialized_data_text' ) as $field )
        {
            if ( array_key_exists( $field, $attribute ) )
            {
                return true;
            }
        }

        return false;
    }

    /**
     * The <attribute> element of a serialized form, or null.
     *
     * @param string $xml
     * @return DOMElement|null
     */
    public static function loadAttributeElement( $xml )
    {
        $xml = trim( (string)$xml );
        if ( $xml === '' )
        {
            return null;
        }
        $doc = new DOMDocument( '1.0', 'utf-8' );
        $previous = libxml_use_internal_errors( true );
        $ok = $doc->loadXML( $xml, LIBXML_NONET );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        if ( !$ok || !$doc->documentElement || $doc->documentElement->nodeName !== 'attribute' )
        {
            return null;
        }

        return $doc->documentElement;
    }

    // ----- kernel: export -----

    /**
     * The definition of an installed class (version 0).
     *
     * @param eZContentClass|int $class
     * @return array
     * @throws RuntimeException when the class does not exist
     */
    public static function exportClass( $class )
    {
        if ( !is_object( $class ) )
        {
            $class = eZContentClass::fetch( (int)$class, true, eZContentClass::VERSION_STATUS_DEFINED );
        }
        if ( !$class instanceof eZContentClass )
        {
            throw new RuntimeException( 'The class does not exist.' );
        }
        $row = array();
        foreach ( self::CLASS_FIELDS as $field )
        {
            $row[$field] = $class->attribute( $field );
        }

        $groups = array();
        foreach ( eZContentClassClassGroup::fetchGroupList( $class->attribute( 'id' ), $class->attribute( 'version' ), false ) as $link )
        {
            $groups[] = array( 'id' => (int)$link['group_id'], 'name' => (string)$link['group_name'] );
        }

        $names = array();
        $nameRows = eZPersistentObject::fetchObjectList(
            eZContentClassName::definition(), null,
            array( 'contentclass_id' => (int)$class->attribute( 'id' ), 'contentclass_version' => (int)$class->attribute( 'version' ) ),
            null, null, false
        );
        foreach ( (array)$nameRows as $nameRow )
        {
            $names[(string)$nameRow['language_locale']] = (string)$nameRow['name'];
        }

        $attributes = array();
        $serialized = array();
        foreach ( $class->fetchAttributes() as $attribute )
        {
            $attributeRow = array();
            foreach ( self::ATTRIBUTE_FIELDS as $field )
            {
                $attributeRow[$field] = $attribute->attribute( $field );
            }
            $attributes[] = $attributeRow;
            $serialized[(int)$attribute->attribute( 'id' )] = self::serializeAttribute( $attribute );
        }

        return self::fromRows( $row, $attributes, $groups, $serialized, $names );
    }

    /**
     * The <attribute> element as the class package handler writes it,
     * without the remote block's site data.
     *
     * @param eZContentClassAttribute $attribute
     * @return string|null
     */
    public static function serializeAttribute( $attribute )
    {
        $dom = new DOMDocument( '1.0', 'utf-8' );
        $node = $dom->createElement( 'attribute' );
        $dom->appendChild( $node );
        $node->setAttribute( 'datatype', (string)$attribute->attribute( 'data_type_string' ) );
        $node->setAttribute( 'required', $attribute->attribute( 'is_required' ) ? 'true' : 'false' );
        $node->setAttribute( 'searchable', $attribute->attribute( 'is_searchable' ) ? 'true' : 'false' );
        $node->setAttribute( 'information-collector', $attribute->attribute( 'is_information_collector' ) ? 'true' : 'false' );
        $node->setAttribute( 'translatable', $attribute->attribute( 'can_translate' ) ? 'true' : 'false' );
        foreach ( array(
            'serialized-name-list'        => 'serialized_name_list',
            'identifier'                  => 'identifier',
            'serialized-description-list' => 'serialized_description_list',
            'category'                    => 'category',
            'serialized-data-text'        => 'serialized_data_text',
            'placement'                   => 'placement',
        ) as $element => $field )
        {
            $child = $dom->createElement( $element );
            $child->appendChild( $dom->createTextNode( (string)$attribute->attribute( $field ) ) );
            $node->appendChild( $child );
        }
        $parameters = $dom->createElement( 'datatype-parameters' );
        $node->appendChild( $parameters );
        $dataType = $attribute->dataType();
        if ( !is_object( $dataType ) )
        {
            $node->setAttribute( 'unsupported', 'true' );

            return $dom->saveXML( $node );
        }
        try
        {
            $dataType->serializeContentClassAttribute( $attribute, $node, $parameters );
        }
        catch ( Throwable $e )
        {
            return null;
        }

        return $dom->saveXML( $node );
    }

    // ----- kernel: import -----

    /**
     * Creates a class from a definition.
     *
     * @param array $def
     * @param array $options class_id (int|null: null allocates a new id, otherwise
     *                       the id is preserved and must be free),
     *                       preserve_attribute_ids (bool, default false),
     *                       use_raw (bool, default true: store raw rows when present),
     *                       user_id (int, default the current user),
     *                       group_fallback (int, class group id when no group of the definition exists; default 1)
     * A definition is untrusted input: an attribute of a denied datatype
     * (expMcpDatasetImportGuard: ezuser, ezinisetting, ezpackage,
     * ezsubtreesubscription) is refused, and the serialized_* fields must
     * unserialize to arrays of texts (they are serialized again before the
     * kernel sees them). Database errors are exceptions and roll the class
     * back.
     *
     * @return array 'class_id', 'attribute_ids' (identifier => id), 'warnings' (string[])
     * @throws RuntimeException on an invalid definition or a taken id, identifier or remote id
     */
    public static function createClass( array $def, array $options = array() )
    {
        $errors = self::validate( $def );
        if ( $errors !== array() )
        {
            throw new RuntimeException( 'Invalid class definition: ' . implode( '; ', $errors ) );
        }
        $def = self::sanitizeForCreate( $def );
        $classId   = isset( $options['class_id'] ) ? (int)$options['class_id'] : null;
        $keepAttr  = !empty( $options['preserve_attribute_ids'] );
        $useRaw    = !isset( $options['use_raw'] ) || (bool)$options['use_raw'];
        $userId    = isset( $options['user_id'] ) ? (int)$options['user_id'] : (int)eZUser::currentUserID();
        $warnings  = array();

        if ( eZContentClass::fetchByIdentifier( (string)$def['identifier'], false ) )
        {
            throw new RuntimeException( "A class with the identifier {$def['identifier']} exists already." );
        }
        if ( !empty( $def['remote_id'] ) && eZContentClass::fetchByRemoteID( (string)$def['remote_id'] ) )
        {
            throw new RuntimeException( 'A class with this remote_id exists already.' );
        }
        if ( $classId !== null && $classId > 0 && eZContentClass::fetch( $classId, false, eZContentClass::VERSION_STATUS_DEFINED ) )
        {
            throw new RuntimeException( "The class id {$classId} is taken." );
        }

        $db    = eZDB::instance();
        $level = expMcpDatasetImportGuard::transactionLevel( $db );
        $db->begin();
        try
        {
            $class = eZContentClass::create( $userId, self::classValues( $def ) );
            if ( $classId !== null && $classId > 0 )
            {
                $class->setAttribute( 'id', $classId );
            }
            $class->store();
            $newClassId = (int)$class->attribute( 'id' );

            $attributeIds = array();
            foreach ( $def['attributes'] as $attribute )
            {
                $identifier = (string)$attribute['identifier'];
                $datatype   = (string)$attribute['data_type_string'];
                $element    = isset( $attribute['serialized'] ) ? self::loadAttributeElement( (string)$attribute['serialized'] ) : null;
                if ( $element !== null && $element->getAttribute( 'unsupported' ) === 'true' && !( $useRaw && self::hasRawFields( $attribute ) ) )
                {
                    $warnings[] = "attribute {$identifier}: unsupported datatype on the source, skipped";
                    continue;
                }
                $values = self::attributeValues( $attribute );
                if ( !$useRaw || !self::hasRawFields( $attribute ) )
                {
                    foreach ( array_keys( $values ) as $field )
                    {
                        if ( strncmp( $field, 'data_', 5 ) === 0 )
                        {
                            unset( $values[$field] );
                        }
                    }
                }
                $classAttribute = eZContentClassAttribute::create( $newClassId, $datatype, $values );
                if ( $keepAttr && (int)( $attribute['id'] ?? 0 ) > 0 )
                {
                    if ( eZContentClassAttribute::fetch( (int)$attribute['id'], false ) )
                    {
                        throw new RuntimeException( "The class attribute id {$attribute['id']} is taken." );
                    }
                    $classAttribute->setAttribute( 'id', (int)$attribute['id'] );
                }
                $dataType = $classAttribute->dataType();
                if ( !is_object( $dataType ) )
                {
                    $warnings[] = "attribute {$identifier}: datatype {$datatype} is not available on this installation";
                }
                $classAttribute->store();
                if ( is_object( $dataType ) && $element !== null && !( $useRaw && self::hasRawFields( $attribute ) ) )
                {
                    $parameters = $element->getElementsByTagName( 'datatype-parameters' )->item( 0 );
                    $dataType->unserializeContentClassAttribute( $classAttribute, $element, $parameters );
                    $classAttribute->sync();
                }
                $attributeIds[$identifier] = (int)$classAttribute->attribute( 'id' );
            }

            $linked = 0;
            foreach ( (array)( $def['groups'] ?? array() ) as $group )
            {
                $classGroup = null;
                if ( !empty( $group['id'] ) )
                {
                    $classGroup = eZContentClassGroup::fetch( (int)$group['id'] );
                }
                if ( !$classGroup && !empty( $group['name'] ) )
                {
                    $classGroup = eZContentClassGroup::fetchByName( (string)$group['name'] );
                }
                if ( $classGroup )
                {
                    $classGroup->appendClass( $class );
                    $linked++;
                }
                else
                {
                    $warnings[] = 'class group ' . (int)( $group['id'] ?? 0 ) . ' does not exist on this installation';
                }
            }
            if ( $linked === 0 )
            {
                $fallback = eZContentClassGroup::fetch( isset( $options['group_fallback'] ) ? (int)$options['group_fallback'] : 1 );
                if ( $fallback )
                {
                    $fallback->appendClass( $class );
                    $warnings[] = 'class linked to the fallback class group ' . (int)$fallback->attribute( 'id' );
                }
            }
            if ( $db->commit() === false )
            {
                throw new RuntimeException( 'The database refused the transaction; the class was not created.' );
            }
        }
        catch ( Throwable $e )
        {
            expMcpDatasetImportGuard::rollbackTo( $db, $level );
            throw $e instanceof RuntimeException ? $e : new RuntimeException( 'Creating the class failed: ' . get_class( $e ) . ': ' . $e->getMessage() );
        }
        eZContentClass::expireCache();

        return array( 'class_id' => $newClassId, 'attribute_ids' => $attributeIds, 'warnings' => $warnings );
    }

    /**
     * The definition with its serialized fields rebuilt from plain arrays.
     *
     * @throws RuntimeException on a denied datatype or a serialized field that is not a list of texts
     */
    private static function sanitizeForCreate( array $def )
    {
        $denied = array();
        foreach ( (array)$def['attributes'] as $attribute )
        {
            if ( expMcpDatasetImportGuard::isDeniedDatatype( (string)( $attribute['data_type_string'] ?? '' ) ) )
            {
                $denied[] = (string)$attribute['identifier'] . ' (' . (string)$attribute['data_type_string'] . ')';
            }
        }
        if ( $denied )
        {
            throw new RuntimeException( 'The definition has attributes of datatypes that are never created this way (they write accounts, '
                                        . 'settings, packages or subscriptions): ' . implode( ', ', $denied ) . '.' );
        }
        try
        {
            $def = expMcpDatasetImportGuard::sanitizeSerializedFields( $def );
            foreach ( $def['attributes'] as $i => $attribute )
            {
                $def['attributes'][$i] = expMcpDatasetImportGuard::sanitizeSerializedFields( $attribute );
            }
        }
        catch ( InvalidArgumentException $e )
        {
            throw new RuntimeException( 'Invalid class definition: ' . $e->getMessage() );
        }

        return $def;
    }
}
