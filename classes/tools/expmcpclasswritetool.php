<?php
/**
 * exp_class_write — modifies content class definitions.
 *
 * This is the most dangerous tool in expmcp, and the schema says so. Removing a
 * class attribute drops the stored value of that attribute from *every* object
 * of the class, irreversibly and without touching the trash. The tool
 * therefore counts affected objects first and demands that the caller confirm
 * that exact number, the same rail exp_content_write uses for subtree deletion.
 *
 * Adding an attribute is comparatively safe: existing objects get the new
 * attribute initialised to its default.
 *
 * "set_attribute_field" changes a field on a single content class ATTRIBUTE
 * (as opposed to "set_field", which changes a field on the class itself). It
 * is deliberately restricted to attribute-level metadata that never touches
 * per-object stored data — currently only "is_searchable", the flag that
 * gates whether ezfind writes this attribute's Solr fields at all (see
 * ezfind's ezsolr.php, which checks it before calling addFieldBaseToDoc()).
 * eZContentClassAttribute::store() expires the class-identifier cache itself,
 * so no extra cache handling is needed after the write.
 *
 * "create" builds a class from a definition in the format of a dataset
 * package's classes/<id>.json (expMcpDatasetClassCodec), "export" returns
 * that definition for an existing class; the two round-trip. A "class_id"
 * for "create" is used only when it is free: eZPersistentObject::storeObject()
 * UPDATEs a row whose key exists, so a taken id would silently overwrite
 * another class (of any version). The id is looked up raw first and
 * refused; after the fixed-id insert the sequence of ezcontentclass is
 * corrected (expMcpDatasetIdAllocator::correctSequences()), outside any
 * transaction. A taken identifier or remote_id is refused as well; a
 * definition without remote_id gets a new one.
 *
 * "add_attribute" takes the raw class attribute fields ("fields": data_int*,
 * data_float*, data_text*, data_text_i18n, serialized_data_text, category,
 * the is_* flags, can_translate, placement) and/or the serialized
 * <attribute> element of the class package format ("serialized"), applied
 * through the datatype's unserializeContentClassAttribute(). Explicit
 * fields win over the serialized parameters.
 *
 * What touches the kernel is in the protected methods at the end ("kernel
 * access"), so the rules run in the unit tests against a subclass.
 */
class expMcpClassWriteTool extends expMcpToolBase
{
    /** @var expMcpWriteGuard */
    private $guardian;

    /** Class fields that may be set. Anything else is refused by name. */
    private const SETTABLE_FIELDS = array(
        'contentobject_name',
        'url_alias_name',
        'is_container',
        'always_available',
        'sort_field',
        'sort_order',
    );

    /**
     * Attribute-level fields that may be set via "set_attribute_field".
     * Deliberately minimal: only metadata that affects how the attribute is
     * indexed/handled, never anything that would require materialising or
     * migrating per-object data (that is what add_attribute/remove_attribute
     * are for).
     */
    private const ATTRIBUTE_SETTABLE_FIELDS = array(
        'is_searchable',
    );

    /** Raw attribute fields "add_attribute" accepts in "fields", by type. */
    const FIELD_INTS   = array( 'data_int1', 'data_int2', 'data_int3', 'data_int4', 'placement' );
    const FIELD_FLOATS = array( 'data_float1', 'data_float2', 'data_float3', 'data_float4' );
    const FIELD_FLAGS  = array( 'is_searchable', 'is_information_collector', 'can_translate' );
    /** String fields and their column length (0: unlimited). */
    const FIELD_TEXTS  = array( 'data_text1' => 50, 'data_text2' => 50, 'data_text3' => 50, 'data_text4' => 255,
                                'data_text5' => 0, 'serialized_data_text' => 0, 'category' => 25 );

    const ACTIONS = array( 'set_field', 'add_attribute', 'remove_attribute', 'set_attribute_field', 'create', 'export' );

    public function __construct(
        expMcpSecurity $security,
        Psr\Log\LoggerInterface $logger,
        $siteAccess,
        eZINI $ini,
        expMcpWriteGuard $guardian
    ) {
        parent::__construct( $security, $logger, $siteAccess, $ini, $guardian );
        $this->guardian = $guardian;
    }

    public static function description()
    {
        return 'Modifies a content class definition. MODIFIES SCHEMA AND CONTENT. "set_field" changes '
             . 'class fields such as the object naming pattern. "add_attribute" adds an attribute to '
             . 'the class and to every existing object. "remove_attribute" DELETES THAT ATTRIBUTE\'S '
             . 'DATA FROM EVERY OBJECT of the class, irreversibly and without going to trash — it '
             . 'reports the object count and requires "confirm_objects" to match. '
             . '"set_attribute_field" changes a field on a single attribute WITHIN the class (currently '
             . 'only "is_searchable", the eZ Find/Solr indexing flag) — it is pure class-definition '
             . 'metadata and never touches per-object stored data. "add_attribute" also takes raw attribute '
             . '"fields" (data_int1-4, data_float1-4, data_text1-5, data_text_i18n, serialized_data_text, category, '
             . 'is_searchable, is_information_collector, can_translate, placement) and/or "serialized", the '
             . '<attribute> element of the class package format; explicit fields win. "create" builds a new class '
             . 'from "definition" (the JSON "export" returns, the classes/<id>.json format of a dataset package; '
             . '"class_identifier" must equal its identifier; optional "class_id", only when that id is free; '
             . 'leave out remote_id to get a new one). "export" returns that definition (read-only; the read path '
             . 'for class definitions is exp_class_describe). Requires the class/update policy.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array(
                    'type'        => 'string',
                    'enum'        => self::ACTIONS,
                    'description' => 'Operation to perform.',
                ),
                'class_identifier' => array(
                    'type'        => 'string',
                    'description' => 'Content class to modify (create: the identifier of the new class, equal to the definition\'s).',
                ),
                'field' => array(
                    'type'        => 'string',
                    'enum'        => self::SETTABLE_FIELDS,
                    'description' => 'set_field: which class field to set.',
                ),
                'value' => array(
                    'type'        => 'string',
                    'description' => 'set_field: the new value. set_attribute_field: the new value; for '
                                   . '"is_searchable" any of "1"/"0"/"true"/"false"/"yes"/"no" is accepted.',
                ),
                'attribute_identifier' => array(
                    'type'        => 'string',
                    'description' => 'add_attribute/remove_attribute/set_attribute_field: the attribute identifier.',
                ),
                'attribute_field' => array(
                    'type'        => 'string',
                    'enum'        => self::ATTRIBUTE_SETTABLE_FIELDS,
                    'description' => 'set_attribute_field: which attribute field to set.',
                ),
                'datatype' => array(
                    'type'        => 'string',
                    'description' => 'add_attribute: datatype string, e.g. "ezstring", "ezxmltext", "ezinteger".',
                ),
                'name' => array(
                    'type'        => 'string',
                    'description' => 'add_attribute: display name. Defaults to the identifier.',
                ),
                'is_required' => array(
                    'type'        => 'boolean',
                    'description' => 'add_attribute: mark the attribute required. Default false.',
                ),
                'confirm_objects' => array(
                    'type'        => 'integer',
                    'description' => 'remove_attribute: the object count reported by a previous '
                                   . 'unconfirmed call. Required.',
                ),
                'definition' => array(
                    'type'        => 'object',
                    'description' => 'create: the class definition, as "export" returns it (identifier, remote_id, '
                                   . 'serialized_name_list, contentobject_name, ..., groups, attributes with their raw '
                                   . 'fields and/or "serialized").',
                ),
                'class_id' => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'create: the id the new class gets, only if free. Default: a new id.',
                ),
                'fields' => array(
                    'type'        => 'object',
                    'description' => 'add_attribute: raw attribute fields: data_int1-4, data_float1-4, data_text1-5, '
                                   . 'data_text_i18n (text, or locale => text), serialized_data_text, category, '
                                   . 'is_searchable, is_information_collector, can_translate, placement.',
                ),
                'serialized' => array(
                    'type'        => 'string',
                    'description' => 'add_attribute: the <attribute> element of the class package format; its '
                                   . 'datatype-parameters are applied by the datatype.',
                ),
            ),
            'required'             => array( 'action', 'class_identifier' ),
            'additionalProperties' => false,
        );
    }

    public function run(
        $action,
        $class_identifier,
        $field = null,
        $value = null,
        $attribute_identifier = null,
        $datatype = null,
        $name = null,
        $is_required = null,
        $confirm_objects = null,
        $attribute_field = null,
        $definition = null,
        $class_id = null,
        $fields = null,
        $serialized = null
    ) {
        return $this->guard( function () use (
            $action, $class_identifier, $field, $value,
            $attribute_identifier, $datatype, $name, $is_required, $confirm_objects, $attribute_field,
            $definition, $class_id, $fields, $serialized
        ) {
            try
            {
                if ( $action === 'create' )
                {
                    $this->assertMayModifyClasses();

                    return $this->create( $class_identifier, $definition, $class_id );
                }

                $class = $this->fetchClass( (string)$class_identifier );
                if ( !$class )
                {
                    return array( 'error' => "Unknown content class '{$class_identifier}'." );
                }

                // Class changes are governed by the class module, not by an
                // object policy, so the check is made against the module.
                $this->assertMayModifyClasses();

                switch ( $action )
                {
                    case 'set_field':
                        return $this->setField( $class, $field, $value );

                    case 'add_attribute':
                        return $this->addAttribute( $class, $attribute_identifier, $datatype, $name, $is_required, $fields, $serialized );

                    case 'remove_attribute':
                        return $this->removeAttribute( $class, $attribute_identifier, $confirm_objects );

                    case 'set_attribute_field':
                        return $this->setAttributeField( $class, $attribute_identifier, $attribute_field, $value );

                    case 'export':
                        return $this->export( $class );

                    default:
                        return array( 'error' => "Unknown action '{$action}'." );
                }
            }
            catch ( RuntimeException $e )
            {
                return array( 'error' => $e->getMessage() );
            }
        } );
    }

    /**
     * @throws RuntimeException when the write account may not modify classes.
     */
    protected function assertMayModifyClasses()
    {
        $this->guardian->activate();

        $user   = eZUser::currentUser();
        $access = $user instanceof eZUser ? $user->hasAccessTo( 'class', 'update' ) : null;
        $word   = is_array( $access ) ? ( $access['accessWord'] ?? 'no' ) : 'no';

        if ( $word === 'no' )
        {
            throw new RuntimeException( sprintf(
                "The write account '%s' has no 'class/update' permission. Use exp_role_describe with "
                . 'login "%s" to see what it may do.',
                $this->guardian->login(),
                $this->guardian->login()
            ) );
        }
    }

    private function setField( eZContentClass $class, $field, $value )
    {
        if ( $field === null || !in_array( (string)$field, self::SETTABLE_FIELDS, true ) )
        {
            return array(
                'error'            => 'set_field requires "field" from the supported list.',
                'settable_fields'  => self::SETTABLE_FIELDS,
            );
        }

        if ( $value === null )
        {
            return array( 'error' => 'set_field requires "value".' );
        }

        $before = $class->attribute( (string)$field );

        $class->setAttribute( (string)$field, $value );
        $class->store();

        $this->guardian->audit( 'class.set_field', array(
            'class'  => (string)$class->attribute( 'identifier' ),
            'field'  => (string)$field,
            'before' => $before,
            'after'  => $value,
        ) );

        return array(
            'action'     => 'set_field',
            'class'      => (string)$class->attribute( 'identifier' ),
            'field'      => (string)$field,
            'before'     => $before,
            'after'      => $value,
            'performed'  => true,
        );
    }

    private function addAttribute( $class, $identifier, $datatype, $name, $isRequired, $fields = null, $serialized = null )
    {
        if ( $identifier === null || $datatype === null )
        {
            return array( 'error' => 'add_attribute requires "attribute_identifier" and "datatype".' );
        }

        $identifier = (string)$identifier;
        $datatype   = (string)$datatype;

        if ( !preg_match( '/^[a-z0-9_]+$/', $identifier ) )
        {
            return array( 'error' => '"attribute_identifier" must be lower case letters, digits and underscores.' );
        }

        $existingIdentifiers = $this->attributeIdentifiers( $class );
        if ( in_array( $identifier, $existingIdentifiers, true ) )
        {
            return array( 'error' => "Class already has an attribute '{$identifier}'." );
        }

        if ( !$this->datatypeExists( $datatype ) )
        {
            return array(
                'error'     => "Unknown datatype '{$datatype}'.",
                'available' => $this->availableDatatypes(),
            );
        }
        if ( expMcpDatasetImportGuard::isDeniedDatatype( $datatype ) )
        {
            return array( 'error' => "Datatype '{$datatype}' is never added by expmcp: it writes accounts, settings, packages or "
                                   . 'subscriptions when objects are stored. Use the class editor.' );
        }

        if ( $fields !== null && !is_array( $fields ) )
        {
            return array( 'error' => '"fields" is an object of attribute field => value.' );
        }
        $normalised = self::normaliseFields( (array)$fields );

        $element = null;
        if ( $serialized !== null && trim( (string)$serialized ) !== '' )
        {
            $element = expMcpDatasetClassCodec::loadAttributeElement( (string)$serialized );
            if ( $element === null )
            {
                return array( 'error' => '"serialized" is not an <attribute> element.' );
            }
            $declared = (string)$element->getAttribute( 'datatype' );
            if ( $declared !== '' && $declared !== $datatype )
            {
                return array( 'error' => "\"serialized\" is an attribute of datatype '{$declared}', not '{$datatype}'." );
            }
            if ( $element->getAttribute( 'unsupported' ) === 'true' )
            {
                return array( 'error' => '"serialized" was exported from an installation that could not serialize this datatype; give "fields" instead.' );
            }
        }

        $base = array(
            'identifier'  => $identifier,
            'name'        => $name === null || $name === '' ? $identifier : (string)$name,
            'is_required' => $isRequired ? 1 : 0,
            'version'     => 0,
            'placement'   => count( $existingIdentifiers ) + 1,
        );

        list( $attributeId, $objectCount ) = $this->storeNewAttribute( $class, $datatype, $base, $normalised['fields'],
                                                                       $normalised['i18n'], $element );

        $this->guardian->audit( 'class.add_attribute', array(
            'class'      => (string)$class->attribute( 'identifier' ),
            'attribute'  => $identifier,
            'datatype'   => $datatype,
            'fields'     => array_keys( $normalised['fields'] + $normalised['i18n_marker'] ),
            'serialized' => $element !== null,
            'objects'    => $objectCount,
        ) );

        $answer = array(
            'action'               => 'add_attribute',
            'class'                => (string)$class->attribute( 'identifier' ),
            'attribute_identifier' => $identifier,
            'attribute_id'         => $attributeId,
            'datatype'             => $datatype,
            'objects_initialised'  => $objectCount,
            'performed'            => true,
        );
        if ( $normalised['fields'] || $normalised['i18n'] )
        {
            $answer['fields'] = $normalised['fields'] + ( $normalised['i18n'] ? array( 'data_text_i18n' => $normalised['i18n'] ) : array() );
        }
        if ( $element !== null )
        {
            $answer['serialized_applied'] = true;
        }

        return $answer;
    }

    /**
     * Checks the "fields" of add_attribute and brings each to the type of
     * its column.
     *
     * @param array $fields field => value
     * @return array 'fields' (column => value), 'i18n' (locale => text; '' = the default language),
     *               'i18n_marker' (data_text_i18n => true when given, for the audit)
     * @throws RuntimeException naming the first field that is unknown or has a wrong value
     */
    public static function normaliseFields( array $fields )
    {
        $out  = array();
        $i18n = array();
        foreach ( $fields as $field => $value )
        {
            $field = (string)$field;
            if ( $value === null )
            {
                continue;
            }
            if ( in_array( $field, self::FIELD_INTS, true ) )
            {
                if ( is_bool( $value ) || filter_var( $value, FILTER_VALIDATE_INT ) === false )
                {
                    throw new RuntimeException( "Field '{$field}' must be an integer." );
                }
                $value = (int)$value;
                if ( $field === 'placement' && $value < 1 )
                {
                    throw new RuntimeException( "Field 'placement' must be 1 or more." );
                }
                $out[$field] = $value;
            }
            elseif ( in_array( $field, self::FIELD_FLOATS, true ) )
            {
                if ( is_bool( $value ) || !is_numeric( $value ) )
                {
                    throw new RuntimeException( "Field '{$field}' must be a number." );
                }
                $out[$field] = (float)$value;
            }
            elseif ( in_array( $field, self::FIELD_FLAGS, true ) )
            {
                $flag = self::parseFlag( $value );
                if ( $flag === null )
                {
                    throw new RuntimeException( "Field '{$field}' must be a boolean (true/false, 1/0)." );
                }
                $out[$field] = $flag;
            }
            elseif ( array_key_exists( $field, self::FIELD_TEXTS ) )
            {
                if ( !is_scalar( $value ) || is_bool( $value ) )
                {
                    throw new RuntimeException( "Field '{$field}' must be a string." );
                }
                $value = (string)$value;
                $max   = self::FIELD_TEXTS[$field];
                if ( $max > 0 && mb_strlen( $value ) > $max )
                {
                    throw new RuntimeException( "Field '{$field}' holds at most {$max} characters." );
                }
                $out[$field] = $value;
            }
            elseif ( $field === 'data_text_i18n' )
            {
                if ( is_array( $value ) )
                {
                    foreach ( $value as $locale => $text )
                    {
                        if ( !preg_match( '/^[a-z]{3}-[A-Z]{2}(@\w+)?$/', (string)$locale ) || !is_scalar( $text ) || is_bool( $text ) )
                        {
                            throw new RuntimeException( "Field 'data_text_i18n' is a text or an object of locale (e.g. eng-GB) => text." );
                        }
                        $i18n[(string)$locale] = (string)$text;
                    }
                }
                elseif ( is_scalar( $value ) && !is_bool( $value ) )
                {
                    $i18n[''] = (string)$value;
                }
                else
                {
                    throw new RuntimeException( "Field 'data_text_i18n' is a text or an object of locale (e.g. eng-GB) => text." );
                }
            }
            else
            {
                throw new RuntimeException( sprintf( "Unknown attribute field '%s'. Allowed: %s.", $field,
                    implode( ', ', array_merge( self::FIELD_INTS, self::FIELD_FLOATS, self::FIELD_FLAGS,
                                                array_keys( self::FIELD_TEXTS ), array( 'data_text_i18n' ) ) ) ) );
            }
        }
        if ( isset( $out['serialized_data_text'] ) && $i18n )
        {
            throw new RuntimeException( "Give either 'serialized_data_text' or 'data_text_i18n', not both." );
        }
        if ( isset( $out['serialized_data_text'] ) )
        {
            // The kernel unserializes it without a class list: only a
            // serialized array of texts, serialized again, gets through.
            try
            {
                $out['serialized_data_text'] = expMcpDatasetImportGuard::safeSerialized( $out['serialized_data_text'], 'serialized_data_text' );
            }
            catch ( InvalidArgumentException $e )
            {
                throw new RuntimeException( "Field 'serialized_data_text': " . $e->getMessage() );
            }
        }

        return array( 'fields' => $out, 'i18n' => $i18n, 'i18n_marker' => $i18n ? array( 'data_text_i18n' => true ) : array() );
    }

    private function create( $classIdentifier, $definition, $classId )
    {
        if ( !is_array( $definition ) || $definition === array() )
        {
            return array( 'action' => 'create', 'performed' => false,
                          'error' => 'create requires "definition", the class definition as "export" returns it.' );
        }
        $errors = expMcpDatasetClassCodec::validate( $definition );
        if ( $errors !== array() )
        {
            return array( 'action' => 'create', 'performed' => false, 'error' => 'The definition is not usable.', 'problems' => $errors );
        }
        $identifier = (string)$definition['identifier'];
        if ( (string)$classIdentifier !== $identifier )
        {
            return array( 'action' => 'create', 'performed' => false,
                          'error' => "\"class_identifier\" ('{$classIdentifier}') must equal the definition's identifier ('{$identifier}')." );
        }
        if ( $this->fetchClass( $identifier ) )
        {
            return array( 'action' => 'create', 'performed' => false,
                          'error' => "A class '{$identifier}' exists already. Give the definition another identifier." );
        }

        $unknown = array();
        $denied  = array();
        foreach ( $definition['attributes'] as $attribute )
        {
            if ( !$this->datatypeExists( (string)$attribute['data_type_string'] ) )
            {
                $unknown[] = (string)$attribute['identifier'] . ' (' . (string)$attribute['data_type_string'] . ')';
            }
            if ( expMcpDatasetImportGuard::isDeniedDatatype( (string)$attribute['data_type_string'] ) )
            {
                $denied[] = (string)$attribute['identifier'] . ' (' . (string)$attribute['data_type_string'] . ')';
            }
        }
        if ( $denied )
        {
            return array( 'action' => 'create', 'performed' => false,
                          'error' => 'The definition has attributes of datatypes expmcp never creates (they write accounts, settings, '
                                   . 'packages or subscriptions): ' . implode( ', ', $denied ) . '. Use the class editor.' );
        }
        foreach ( array_merge( array( $definition ), array_values( $definition['attributes'] ) ) as $row )
        {
            try
            {
                expMcpDatasetImportGuard::sanitizeSerializedFields( (array)$row );
            }
            catch ( InvalidArgumentException $e )
            {
                return array( 'action' => 'create', 'performed' => false,
                              'error' => 'The definition is not usable: ' . $e->getMessage() );
            }
        }
        if ( $unknown )
        {
            return array( 'action' => 'create', 'performed' => false,
                          'error' => 'The definition uses datatypes this installation does not have: ' . implode( ', ', $unknown ) . '.',
                          'available' => $this->availableDatatypes() );
        }

        $presetId = null;
        if ( $classId !== null )
        {
            $presetId = (int)$classId;
            if ( $presetId < 1 )
            {
                return array( 'action' => 'create', 'performed' => false, 'error' => '"class_id" must be a positive integer.' );
            }
            $taken = $this->classRow( $presetId );
            if ( $taken !== null )
            {
                return array( 'action' => 'create', 'performed' => false, 'error' => sprintf(
                    "Class id %d is taken by class '%s' (version %d); refusing to overwrite it. Leave out \"class_id\" to get a new id.",
                    $presetId, (string)( $taken['identifier'] ?? '' ), (int)( $taken['version'] ?? 0 )
                ) );
            }
        }

        // A definition without remote_id gets one from the kernel; an empty
        // string would be stored as it is.
        if ( isset( $definition['remote_id'] ) && trim( (string)$definition['remote_id'] ) === '' )
        {
            unset( $definition['remote_id'] );
        }

        $result = $this->createFromDefinition( $definition, array(
            'class_id'               => $presetId,
            'preserve_attribute_ids' => false,
            'use_raw'                => true,
            'user_id'                => (int)$this->guardian->userId(),
        ) );
        $newId = (int)$result['class_id'];
        if ( $presetId !== null && $newId !== $presetId )
        {
            throw new RuntimeException( "The class was stored as {$newId} instead of {$presetId}." );
        }
        // Only after the class is committed: on MySQL the correction is an
        // ALTER TABLE, which commits implicitly.
        $sequences = $presetId !== null ? $this->correctSequences( array( 'ezcontentclass' ) ) : null;

        $this->guardian->audit( 'class.create', array(
            'class'      => $identifier,
            'class_id'   => $newId,
            'preset_id'  => $presetId !== null,
            'attributes' => count( (array)$result['attribute_ids'] ),
        ) );

        $answer = array(
            'action'        => 'create',
            'performed'     => true,
            'class'         => $identifier,
            'class_id'      => $newId,
            'attribute_ids' => (array)$result['attribute_ids'],
        );
        if ( !empty( $result['warnings'] ) )
        {
            $answer['warnings'] = array_values( (array)$result['warnings'] );
        }
        if ( $sequences !== null )
        {
            $answer['sequences'] = $sequences;
        }

        return $answer;
    }

    private function export( $class )
    {
        return array(
            'action'     => 'export',
            'performed'  => false,
            'read_only'  => true,
            'class'      => (string)$class->attribute( 'identifier' ),
            'class_id'   => (int)$class->attribute( 'id' ),
            'definition' => $this->exportDefinition( $class ),
            'note'       => 'Pass "definition" to "create" (with another identifier, and without remote_id) to build a copy.',
        );
    }

    private function removeAttribute( eZContentClass $class, $identifier, $confirmObjects )
    {
        if ( $identifier === null )
        {
            return array( 'error' => 'remove_attribute requires "attribute_identifier".' );
        }

        $identifier = (string)$identifier;
        $target     = null;

        foreach ( $class->fetchAttributes() as $attribute )
        {
            if ( (string)$attribute->attribute( 'identifier' ) === $identifier )
            {
                $target = $attribute;
                break;
            }
        }

        if ( $target === null )
        {
            return array(
                'error'     => "Class '{$class->attribute( 'identifier' )}' has no attribute '{$identifier}'.",
                'available' => array_map(
                    static function ( $a ) { return (string)$a->attribute( 'identifier' ); },
                    $class->fetchAttributes()
                ),
            );
        }

        $classId     = (int)$class->attribute( 'id' );
        $objectCount = (int)eZContentObject::fetchSameClassListCount( $classId );

        // The count is the confirmation token: it forces the caller to have
        // seen how much data this destroys before it happens.
        //
        // The null check is not redundant. Without it, a class with no objects
        // would coerce a missing confirm_objects to 0, match the count, and
        // remove the attribute on the *first* call — silently skipping the
        // confirmation this tool promises. Schema changes stay confirmed even
        // when no content is at stake.
        if ( $confirmObjects === null || (int)$confirmObjects !== $objectCount )
        {
            return array(
                'action'               => 'remove_attribute',
                'class'                => (string)$class->attribute( 'identifier' ),
                'attribute_identifier' => $identifier,
                'datatype'             => (string)$target->attribute( 'data_type_string' ),
                'affected_objects'     => $objectCount,
                'performed'            => false,
                'confirmation_required' => true,
                'message'              => sprintf(
                    'Removing "%s" deletes its stored value from %d object(s) of class "%s". This is '
                    . 'irreversible and does not go to trash. Repeat with "confirm_objects": %d to proceed.',
                    $identifier,
                    $objectCount,
                    (string)$class->attribute( 'identifier' ),
                    $objectCount
                ),
            );
        }

        $attributeId = (int)$target->attribute( 'id' );
        $class->removeAttributes( array( $target ) );

        $this->guardian->audit( 'class.remove_attribute', array(
            'class'            => (string)$class->attribute( 'identifier' ),
            'attribute'        => $identifier,
            'attribute_id'     => $attributeId,
            'affected_objects' => $objectCount,
        ) );

        return array(
            'action'               => 'remove_attribute',
            'class'                => (string)$class->attribute( 'identifier' ),
            'attribute_identifier' => $identifier,
            'attribute_id'         => $attributeId,
            'affected_objects'     => $objectCount,
            'performed'            => true,
        );
    }

    /**
     * Sets a field on a single content class attribute — pure class-definition
     * metadata, not per-object content. "is_searchable" is the only field
     * currently allowed: it decides whether ezfind indexes this attribute
     * into Solr at all, and flipping it neither reads nor writes any stored
     * object attribute value.
     */
    private function setAttributeField( eZContentClass $class, $identifier, $attributeField, $value )
    {
        if ( $identifier === null )
        {
            return array( 'error' => 'set_attribute_field requires "attribute_identifier".' );
        }

        if ( $attributeField === null || !in_array( (string)$attributeField, self::ATTRIBUTE_SETTABLE_FIELDS, true ) )
        {
            return array(
                'error'                     => 'set_attribute_field requires "attribute_field" from the supported list.',
                'attribute_settable_fields' => self::ATTRIBUTE_SETTABLE_FIELDS,
            );
        }

        if ( $value === null )
        {
            return array( 'error' => 'set_attribute_field requires "value".' );
        }

        $identifier = (string)$identifier;
        $target     = null;

        foreach ( $class->fetchAttributes() as $attribute )
        {
            if ( (string)$attribute->attribute( 'identifier' ) === $identifier )
            {
                $target = $attribute;
                break;
            }
        }

        if ( $target === null )
        {
            return array(
                'error'     => "Class '{$class->attribute( 'identifier' )}' has no attribute '{$identifier}'.",
                'available' => array_map(
                    static function ( $a ) { return (string)$a->attribute( 'identifier' ); },
                    $class->fetchAttributes()
                ),
            );
        }

        $attributeField = (string)$attributeField;
        $intValue       = $this->parseBoolField( $value );

        if ( $intValue === null )
        {
            return array( 'error' => "set_attribute_field: value \"{$value}\" is not a recognised boolean for \"{$attributeField}\"." );
        }

        $before = (int)$target->attribute( $attributeField );

        $target->setAttribute( $attributeField, $intValue );
        $target->store();

        $this->guardian->audit( 'class.set_attribute_field', array(
            'class'     => (string)$class->attribute( 'identifier' ),
            'attribute' => $identifier,
            'field'     => $attributeField,
            'before'    => $before,
            'after'     => $intValue,
        ) );

        return array(
            'action'               => 'set_attribute_field',
            'class'                => (string)$class->attribute( 'identifier' ),
            'attribute_identifier' => $identifier,
            'field'                => $attributeField,
            'before'               => $before,
            'after'                => $intValue,
            'performed'            => true,
        );
    }

    /**
     * Parses a boolean-ish string/scalar into 0 or 1, or null when it is not
     * recognised. Kept deliberately strict — silently coercing an unexpected
     * value to a boolean would be worse than refusing it.
     */
    private function parseBoolField( $value )
    {
        return self::parseFlag( $value );
    }

    /**
     * parseBoolField() for the static field check.
     *
     * @return int|null
     */
    private static function parseFlag( $value )
    {
        if ( is_bool( $value ) )
        {
            return $value ? 1 : 0;
        }

        if ( is_int( $value ) && ( $value === 0 || $value === 1 ) )
        {
            return $value;
        }

        $normalised = strtolower( trim( (string)$value ) );

        if ( in_array( $normalised, array( '1', 'true', 'yes', 'on' ), true ) )
        {
            return 1;
        }

        if ( in_array( $normalised, array( '0', 'false', 'no', 'off' ), true ) )
        {
            return 0;
        }

        return null;
    }

    // ── kernel access ────────────────────────────────────────────────────────

    /** @return eZContentClass|null the defined (version 0) class */
    protected function fetchClass( $identifier )
    {
        $class = eZContentClass::fetchByIdentifier( (string)$identifier );

        return $class instanceof eZContentClass ? $class : null;
    }

    /**
     * The raw ezcontentclass row with this id, any version, or null. Raw on
     * purpose: a preset key UPDATEs a row of any version.
     */
    protected function classRow( $id )
    {
        $row = eZPersistentObject::fetchObject( eZContentClass::definition(), null, array( 'id' => (int)$id ), false );

        return is_array( $row ) ? $row : null;
    }

    /** @return string[] identifiers of the class's attributes */
    protected function attributeIdentifiers( $class )
    {
        return array_map( static function ( $a ) { return (string)$a->attribute( 'identifier' ); }, $class->fetchAttributes() );
    }

    protected function datatypeExists( $datatype )
    {
        return eZDataType::create( (string)$datatype ) instanceof eZDataType;
    }

    /** @return string[] */
    protected function availableDatatypes()
    {
        return array_keys( eZDataType::registeredDataTypes() );
    }

    /** @return array the class definition (expMcpDatasetClassCodec format) */
    protected function exportDefinition( $class )
    {
        return expMcpDatasetClassCodec::exportClass( $class );
    }

    /**
     * @return array 'class_id', 'attribute_ids', 'warnings' (expMcpDatasetClassCodec::createClass())
     */
    protected function createFromDefinition( array $definition, array $options )
    {
        // Database errors become exceptions (and a rollback) instead of a stopped process.
        return expMcpDatasetImportGuard::withDbExceptions( null, static function () use ( $definition, $options )
        {
            return expMcpDatasetClassCodec::createClass( $definition, $options );
        } );
    }

    /**
     * Creates the class attribute: the datatype's defaults, then the
     * serialized parameters, then the explicit fields on top; materialised
     * on every existing object of the class.
     *
     * @param array            $base    identifier, name, is_required, version, placement
     * @param array            $fields  raw column => value (normaliseFields())
     * @param array            $i18n    locale => text for data_text_i18n ('' = default language)
     * @param DOMElement|null  $element the <attribute> element of "serialized"
     * @return array( attribute id, number of objects of the class )
     */
    protected function storeNewAttribute( $class, $datatype, array $base, array $fields, array $i18n, $element )
    {
        $classId   = (int)$class->attribute( 'id' );
        $attribute = eZContentClassAttribute::create( $classId, $datatype, $fields + $base );

        $dataTypeInstance = $attribute->dataType();
        if ( $dataTypeInstance instanceof eZDataType )
        {
            $dataTypeInstance->initializeClassAttribute( $attribute );
            $parameters = $element !== null ? $element->getElementsByTagName( 'datatype-parameters' )->item( 0 ) : null;
            if ( $parameters !== null )
            {
                $dataTypeInstance->unserializeContentClassAttribute( $attribute, $element, $parameters );
            }
        }
        // Explicit fields win over the datatype's defaults and the serialized
        // parameters. serialized_data_text was read by the constructor
        // (store() writes it from the i18n list) and can_translate there
        // passed the datatype's isTranslatable() check; neither is set again.
        foreach ( $fields as $field => $value )
        {
            if ( $field !== 'serialized_data_text' && $field !== 'can_translate' )
            {
                $attribute->setAttribute( $field, $value );
            }
        }
        foreach ( $i18n as $locale => $text )
        {
            $attribute->setDataTextI18n( $text, $locale === '' ? false : $locale );
        }

        $attribute->store();

        // Existing objects need the new attribute materialised, otherwise they
        // carry a class definition they do not match.
        $attribute->initializeObjectAttributes();

        return array( (int)$attribute->attribute( 'id' ), (int)eZContentObject::fetchSameClassListCount( $classId ) );
    }

    /**
     * Moves the sequences of $tables past their highest id. Runs outside
     * any transaction (ALTER TABLE commits implicitly on MySQL).
     *
     * @return array per table what was done
     */
    protected function correctSequences( array $tables )
    {
        $allocator = new expMcpDatasetIdAllocator( expMcpDatasetIdAllocator::MODE_PRESERVE, eZDB::instance() );

        return $allocator->correctSequences( $tables );
    }
}
