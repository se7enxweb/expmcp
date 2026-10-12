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
             . 'metadata and never touches per-object stored data. Requires the class/update policy.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array(
                    'type'        => 'string',
                    'enum'        => array( 'set_field', 'add_attribute', 'remove_attribute', 'set_attribute_field' ),
                    'description' => 'Operation to perform.',
                ),
                'class_identifier' => array(
                    'type'        => 'string',
                    'description' => 'Content class to modify.',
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
        $attribute_field = null
    ) {
        return $this->guard( function () use (
            $action, $class_identifier, $field, $value,
            $attribute_identifier, $datatype, $name, $is_required, $confirm_objects, $attribute_field
        ) {
            try
            {
                $class = eZContentClass::fetchByIdentifier( (string)$class_identifier );
                if ( !$class instanceof eZContentClass )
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
                        return $this->addAttribute( $class, $attribute_identifier, $datatype, $name, $is_required );

                    case 'remove_attribute':
                        return $this->removeAttribute( $class, $attribute_identifier, $confirm_objects );

                    case 'set_attribute_field':
                        return $this->setAttributeField( $class, $attribute_identifier, $attribute_field, $value );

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
    private function assertMayModifyClasses()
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

    private function addAttribute( eZContentClass $class, $identifier, $datatype, $name, $isRequired )
    {
        if ( $identifier === null || $datatype === null )
        {
            return array( 'error' => 'add_attribute requires "attribute_identifier" and "datatype".' );
        }

        $identifier = (string)$identifier;
        $datatype   = (string)$datatype;

        foreach ( $class->fetchAttributes() as $existing )
        {
            if ( (string)$existing->attribute( 'identifier' ) === $identifier )
            {
                return array( 'error' => "Class already has an attribute '{$identifier}'." );
            }
        }

        if ( !eZDataType::create( $datatype ) instanceof eZDataType )
        {
            return array(
                'error'     => "Unknown datatype '{$datatype}'.",
                'available' => array_keys( eZDataType::registeredDataTypes() ),
            );
        }

        $classId   = (int)$class->attribute( 'id' );
        $attribute = eZContentClassAttribute::create( $classId, $datatype, array(
            'identifier'  => $identifier,
            'name'        => $name === null || $name === '' ? $identifier : (string)$name,
            'is_required' => $isRequired ? 1 : 0,
            'version'     => eZContentClass::VERSION_STATUS_DEFINED,
            'placement'   => count( $class->fetchAttributes() ) + 1,
        ) );

        $dataTypeInstance = $attribute->dataType();
        if ( $dataTypeInstance instanceof eZDataType )
        {
            $dataTypeInstance->initializeClassAttribute( $attribute );
        }

        $attribute->store();

        // Existing objects need the new attribute materialised, otherwise they
        // carry a class definition they do not match.
        $attribute->initializeObjectAttributes();

        $objectCount = (int)eZContentObject::fetchSameClassListCount( $classId );

        $this->guardian->audit( 'class.add_attribute', array(
            'class'      => (string)$class->attribute( 'identifier' ),
            'attribute'  => $identifier,
            'datatype'   => $datatype,
            'objects'    => $objectCount,
        ) );

        return array(
            'action'               => 'add_attribute',
            'class'                => (string)$class->attribute( 'identifier' ),
            'attribute_identifier' => $identifier,
            'attribute_id'         => (int)$attribute->attribute( 'id' ),
            'datatype'             => $datatype,
            'objects_initialised'  => $objectCount,
            'performed'            => true,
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
}
