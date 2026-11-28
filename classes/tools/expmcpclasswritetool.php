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
 * "delete" removes the class with every object of it through
 * eZContentClassOperations::remove(), as the class/removeclass view does,
 * behind the same object-count confirmation as remove_attribute. It refuses
 * what the kernel depends on: the classes site.ini [UserSettings]
 * UserClassID / UserGroupClassID name, classes with an ezuser attribute
 * (their objects are accounts), the classes of the write account and of
 * the anonymous user, and whatever eZContentClass::removableInformation()
 * reports (a top-level node, an undeletable attribute). Settings that name
 * the class without the kernel depending on it (upload.ini, content.ini
 * relation groups) are reported as warnings.
 *
 * The group actions mirror class/edit (eZClassFunctions: a class keeps at
 * least one group), class/groupedit (a rename also renames the group name
 * copied into ezcontentclass_classgroup) and class/removegroup, which this
 * tool only runs on an empty group: the kernel view deletes the classes
 * that are only in the deleted group.
 *
 * Names and descriptions per language are written as class/edit writes
 * them (setName()/setDescription() with a locale, then store());
 * remove_translation and set_main_language are class/translation's
 * RemoveTranslation and UpdateInitialLanguage. Saving an edit in the class
 * editor stores the editor's copy (version 1) over the defined class,
 * groups and names included, so these actions are refused while such a
 * copy -- or a version 2 waiting for its object update -- exists.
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

    const ACTIONS = array( 'set_field', 'add_attribute', 'remove_attribute', 'set_attribute_field', 'create', 'export',
                           'delete', 'add_to_group', 'remove_from_group', 'group_create', 'group_rename', 'group_delete',
                           'set_name', 'set_attribute_name', 'set_description', 'remove_translation', 'set_main_language' );

    /** Actions on class groups; they take no class. */
    const GROUP_ACTIONS = array( 'group_create', 'group_rename', 'group_delete' );

    /**
     * Actions the class editor would undo: saving an edit in progress
     * stores the editor's copy (version 1) over the defined class, with
     * its groups and names. They are refused while such a copy exists.
     */
    const EDITOR_SENSITIVE_ACTIONS = array( 'add_to_group', 'remove_from_group', 'set_name', 'set_attribute_name',
                                            'set_description', 'remove_translation', 'set_main_language' );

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
             . 'for class definitions is exp_class_describe). "delete" DELETES THE CLASS AND EVERY OBJECT OF IT, '
             . 'irreversibly and without going to trash; it refuses classes the kernel depends on (user and user '
             . 'group classes, classes with an ezuser attribute, the class of the write account and of the anonymous '
             . 'user, classes used by a top-level node), reports the object count and requires "confirm_objects" to '
             . 'match. "add_to_group" / "remove_from_group" take "group" (id or name) and never remove the last group. '
             . '"group_create" / "group_rename" take "name"; "group_delete" deletes an empty group only. "set_name", '
             . '"set_attribute_name" and "set_description" set a text for one "language" (a locale such as eng-GB); '
             . '"remove_translation" removes the class and attribute texts of a language (never the main or initial '
             . 'one); "set_main_language" makes a language the class\'s main (always available and initial) language. '
             . 'Group, name and language changes are refused while the class is open in the class editor. Requires '
             . 'the class/update policy (the class module has no policy functions of its own).';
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
                    'description' => 'Content class to modify (create: the identifier of the new class, equal to the '
                                   . 'definition\'s). Required for every action except group_create, group_rename and group_delete.',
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
                    'description' => 'add_attribute: display name, defaults to the identifier. set_name / set_attribute_name: '
                                   . 'the name in "language". group_create: the group name. group_rename: the new group name.',
                ),
                'is_required' => array(
                    'type'        => 'boolean',
                    'description' => 'add_attribute: mark the attribute required. Default false.',
                ),
                'confirm_objects' => array(
                    'type'        => 'integer',
                    'description' => 'remove_attribute / delete: the object count reported by a previous '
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
                'group' => array(
                    'type'        => 'string',
                    'description' => 'add_to_group / remove_from_group / group_rename / group_delete: the class group, '
                                   . 'by numeric id or by name.',
                ),
                'language' => array(
                    'type'        => 'string',
                    'description' => 'set_name / set_attribute_name / set_description / remove_translation / '
                                   . 'set_main_language: the language locale, e.g. "eng-GB". It must exist in the installation.',
                ),
                'description' => array(
                    'type'        => 'string',
                    'description' => 'set_description: the description in "language" (empty clears it); with '
                                   . '"attribute_identifier" the attribute\'s description, otherwise the class\'s.',
                ),
            ),
            'required'             => array( 'action' ),
            'additionalProperties' => false,
        );
    }

    public function run(
        $action,
        $class_identifier = null,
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
        $serialized = null,
        $group = null,
        $language = null,
        $description = null
    ) {
        return $this->guard( function () use (
            $action, $class_identifier, $field, $value,
            $attribute_identifier, $datatype, $name, $is_required, $confirm_objects, $attribute_field,
            $definition, $class_id, $fields, $serialized, $group, $language, $description
        ) {
            try
            {
                if ( in_array( $action, self::GROUP_ACTIONS, true ) )
                {
                    $this->assertMayModifyClasses();

                    return $this->siteAccessNoted( $this->groupAction( $action, $group, $name ) );
                }

                if ( $class_identifier === null || (string)$class_identifier === '' )
                {
                    return array( 'error' => "\"{$action}\" requires \"class_identifier\"." );
                }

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

                if ( in_array( $action, self::EDITOR_SENSITIVE_ACTIONS, true ) )
                {
                    $refusal = $this->refuseWhileEdited( $class );
                    if ( $refusal !== null )
                    {
                        return $this->siteAccessNoted( $refusal );
                    }
                }

                switch ( $action )
                {
                    case 'delete':
                        return $this->siteAccessNoted( $this->deleteClass( $class, $confirm_objects ) );

                    case 'add_to_group':
                        return $this->siteAccessNoted( $this->addToGroup( $class, $group ) );

                    case 'remove_from_group':
                        return $this->siteAccessNoted( $this->removeFromGroup( $class, $group ) );

                    case 'set_name':
                        return $this->siteAccessNoted( $this->setText( $class, 'name', null, $language, $name ) );

                    case 'set_attribute_name':
                        if ( $attribute_identifier === null || (string)$attribute_identifier === '' )
                        {
                            return array( 'error' => 'set_attribute_name requires "attribute_identifier".' );
                        }
                        return $this->siteAccessNoted( $this->setText( $class, 'name', (string)$attribute_identifier, $language, $name ) );

                    case 'set_description':
                        return $this->siteAccessNoted( $this->setText( $class, 'description',
                            $attribute_identifier === null || (string)$attribute_identifier === '' ? null : (string)$attribute_identifier,
                            $language, $description ) );

                    case 'remove_translation':
                        return $this->siteAccessNoted( $this->removeTranslation( $class, $language ) );

                    case 'set_main_language':
                        return $this->siteAccessNoted( $this->setMainLanguage( $class, $language ) );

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

    // ── delete, groups, names per language ──────────────────────────────────

    /** Adds the siteaccess the answer was produced on. */
    private function siteAccessNoted( array $answer )
    {
        $answer['siteaccess'] = (string)$this->siteAccess;

        return $answer;
    }

    /**
     * The refusal of an action the class editor would undo, or null when no
     * editor copy (version 1) and no pending update (version 2) exists.
     */
    private function refuseWhileEdited( $class )
    {
        $pending = $this->pendingVersions( (int)$class->attribute( 'id' ) );
        if ( $pending === array() )
        {
            return null;
        }

        return array(
            'performed'        => false,
            'error'            => sprintf(
                "Class '%s' is %s. Saving that stores the other version over the defined class, with its groups and names, "
                . 'and would undo this change. Finish or discard the edit in the class editor first.',
                (string)$class->attribute( 'identifier' ),
                self::describePending( $pending )
            ),
            'pending_versions' => $pending,
        );
    }

    /** @param array $pending pendingVersions() */
    private static function describePending( array $pending )
    {
        $parts = array();
        foreach ( $pending as $row )
        {
            $parts[] = $row['status'] === 'modified'
                ? sprintf( 'waiting for its stored objects to be updated (version 2, since %s)', $row['modified'] )
                : sprintf( 'open in the class editor (version 1, last changed %s by user %d)', $row['modified'], $row['modifier_id'] );
        }

        return implode( ' and ', $parts );
    }

    /**
     * Whether an INI value names this class: a number is a class id, anything
     * else an identifier.
     */
    private static function iniValueNames( $value, $id, $identifier )
    {
        $value = trim( (string)$value );
        if ( $value === '' )
        {
            return false;
        }

        return ctype_digit( $value ) ? (int)$value === (int)$id : $value === (string)$identifier;
    }

    /**
     * Deletes the class and every object of it, the way the class/removeclass
     * view does it (eZContentClassOperations::remove()).
     */
    private function deleteClass( $class, $confirmObjects )
    {
        $classId    = (int)$class->attribute( 'id' );
        $identifier = (string)$class->attribute( 'identifier' );

        $refusals = array();
        $warnings = array();
        foreach ( $this->pendingVersions( $classId ) as $row )
        {
            if ( $row['status'] === 'modified' )
            {
                $refusals[] = "The class is waiting for its stored objects to be updated (version 2, since {$row['modified']}); "
                            . 'let that update finish first.';
            }
        }
        foreach ( $this->iniClassReferences() as $reference )
        {
            if ( !self::iniValueNames( $reference['value'], $classId, $identifier ) )
            {
                continue;
            }
            $text = "{$reference['setting']}={$reference['value']} names this class";
            if ( $reference['refuse'] )
            {
                $refusals[] = $text . ': the kernel depends on it.';
            }
            else
            {
                $warnings[] = $text . '; change that setting after the delete.';
            }
        }
        foreach ( $this->accountClassIds() as $who => $accountClassId )
        {
            if ( (int)$accountClassId === $classId )
            {
                $refusals[] = "It is the class of the {$who}.";
            }
        }
        if ( in_array( 'ezuser', $this->classDatatypes( $class ), true ) )
        {
            $refusals[] = 'It has an ezuser attribute: deleting its objects deletes user accounts. Use the class editor.';
        }
        foreach ( $this->removableReasons( $class ) as $reason )
        {
            $refusals[] = $reason;
        }

        if ( $refusals !== array() )
        {
            $answer = array(
                'action'    => 'delete',
                'class'     => $identifier,
                'class_id'  => $classId,
                'performed' => false,
                'error'     => "Class '{$identifier}' is not deleted: " . implode( ' ', $refusals ),
                'reasons'   => $refusals,
            );
            if ( $warnings !== array() )
            {
                $answer['warnings'] = $warnings;
            }

            return $answer;
        }

        $objectCount = (int)$this->objectCount( $classId );
        $groups      = $this->classGroups( $class );
        $edited      = $this->pendingVersions( $classId ) !== array();

        // As with remove_attribute: the count is the confirmation, and a
        // missing count never confirms zero objects.
        if ( $confirmObjects === null || (int)$confirmObjects !== $objectCount )
        {
            $answer = array(
                'action'                => 'delete',
                'class'                 => $identifier,
                'class_id'              => $classId,
                'groups'                => $groups,
                'affected_objects'      => $objectCount,
                'performed'             => false,
                'confirmation_required' => true,
                'message'               => sprintf(
                    'Deleting class "%s" deletes it and its %d object(s) with all their versions, translations and locations. '
                    . 'This is irreversible and does not go to trash. Repeat with "confirm_objects": %d to proceed.',
                    $identifier, $objectCount, $objectCount
                ),
            );
            if ( $edited )
            {
                $answer['note'] = 'The class is open in the class editor; that edit is discarded with the class.';
            }
            if ( $warnings !== array() )
            {
                $answer['warnings'] = $warnings;
            }

            return $answer;
        }

        $removal = $this->removeClass( $classId );
        if ( empty( $removal['removed'] ) )
        {
            $answer = array(
                'action'    => 'delete',
                'class'     => $identifier,
                'class_id'  => $classId,
                'performed' => false,
            );
            if ( empty( $removal['failure'] ) )
            {
                return $answer + array(
                    'error' => "The kernel refused to delete class '{$identifier}' (eZContentClassOperations::remove() returned false).",
                );
            }

            // The kernel removes the objects one by one. The transaction around
            // it undoes the database part; what the removal of an object does
            // outside the database (stored files, search index entries, caches)
            // is not undone for the objects handled before the failure.
            $remaining   = (int)$this->objectCount( $classId );
            $rolledBack  = !empty( $removal['rolled_back'] );
            $partially   = !$rolledBack || $remaining !== $objectCount || $objectCount > 0;
            $answer += array(
                'error'             => "Deleting class '{$identifier}' failed: {$removal['failure']}"
                                     . ( $rolledBack ? ' The database changes were rolled back.' : ' The database changes could not be rolled back (transactions are disabled).' ),
                'rolled_back'       => $rolledBack,
                'partially_deleted' => $partially,
                'affected_objects'  => $objectCount,
                'remaining_objects' => $remaining,
            );
            if ( $partially )
            {
                $answer['note'] = $remaining !== $objectCount
                    ? sprintf( '%d of %d object(s) are gone. Check the class with exp_class_describe and its objects with exp_content_query before repeating.',
                               $objectCount - $remaining, $objectCount )
                    : 'The objects are all still in the database, but stored files and search index entries of objects handled '
                    . 'before the failure may be gone; reindex the class and check its files before repeating.';
            }
            $this->guardian->audit( 'class.delete_failed', array(
                'class'             => $identifier,
                'class_id'          => $classId,
                'affected_objects'  => $objectCount,
                'remaining_objects' => $remaining,
                'rolled_back'       => $rolledBack,
            ) );

            return $answer;
        }

        $this->guardian->audit( 'class.delete', array(
            'class'            => $identifier,
            'class_id'         => $classId,
            'affected_objects' => $objectCount,
        ) );

        $answer = array(
            'action'           => 'delete',
            'class'            => $identifier,
            'class_id'         => $classId,
            'groups'           => $groups,
            'affected_objects' => $objectCount,
            'performed'        => true,
        );
        if ( $warnings !== array() )
        {
            $answer['warnings'] = $warnings;
        }

        return $answer;
    }

    /**
     * The class group "group" names: a number is an id, anything else a name.
     *
     * @return array id, name
     * @throws RuntimeException when there is no such group, or the name is ambiguous
     */
    private function resolveGroup( $group )
    {
        $group = trim( (string)$group );
        if ( $group === '' )
        {
            throw new RuntimeException( '"group" (a class group id or name) is required.' );
        }

        if ( ctype_digit( $group ) )
        {
            $row = $this->groupById( (int)$group );
            if ( $row === null )
            {
                throw new RuntimeException( "No class group with id {$group}. Groups: " . self::groupNames( $this->allGroups() ) . '.' );
            }

            return $row;
        }

        $rows = $this->groupsByName( $group );
        if ( count( $rows ) === 0 )
        {
            throw new RuntimeException( "No class group named '{$group}'. Groups: " . self::groupNames( $this->allGroups() ) . '.' );
        }
        if ( count( $rows ) > 1 )
        {
            throw new RuntimeException( "Several class groups are named '{$group}' (ids "
                                        . implode( ', ', array_column( $rows, 'id' ) ) . '); give the id.' );
        }

        return $rows[0];
    }

    /** "1 Content, 2 Users" */
    private static function groupNames( array $groups )
    {
        return $groups === array() ? '(none)' : implode( ', ', array_map(
            static function ( $g ) { return $g['id'] . ' ' . $g['name']; }, $groups ) );
    }

    private function addToGroup( $class, $group )
    {
        $row     = $this->resolveGroup( $group );
        $current = $this->classGroups( $class );
        $answer  = array(
            'action' => 'add_to_group',
            'class'  => (string)$class->attribute( 'identifier' ),
            'group'  => $row,
        );
        if ( in_array( $row['id'], array_column( $current, 'id' ), true ) )
        {
            return $answer + array( 'performed' => false, 'groups' => $current,
                                    'message' => 'The class is in that group already.' );
        }

        $this->linkClassToGroup( (int)$class->attribute( 'id' ), $row );

        $this->guardian->audit( 'class.add_to_group', array(
            'class' => $answer['class'],
            'group' => $row['id'],
        ) );

        $current[] = $row;

        return $answer + array( 'performed' => true, 'groups' => $current );
    }

    private function removeFromGroup( $class, $group )
    {
        $row     = $this->resolveGroup( $group );
        $current = $this->classGroups( $class );
        $answer  = array(
            'action' => 'remove_from_group',
            'class'  => (string)$class->attribute( 'identifier' ),
            'group'  => $row,
        );
        if ( !in_array( $row['id'], array_column( $current, 'id' ), true ) )
        {
            return $answer + array( 'performed' => false, 'groups' => $current,
                                    'error' => "Class '{$answer['class']}' is not in group '{$row['name']}'." );
        }
        if ( count( $current ) === 1 )
        {
            return $answer + array( 'performed' => false, 'groups' => $current,
                                    'error' => "Group '{$row['name']}' is the only group of class '{$answer['class']}'; "
                                             . 'a class keeps at least one group. Add it to another group first.' );
        }

        $this->unlinkClassFromGroup( (int)$class->attribute( 'id' ), (int)$row['id'] );

        $this->guardian->audit( 'class.remove_from_group', array(
            'class' => $answer['class'],
            'group' => $row['id'],
        ) );

        $remaining = array_values( array_filter( $current, static function ( $g ) use ( $row ) { return $g['id'] !== $row['id']; } ) );

        return $answer + array( 'performed' => true, 'groups' => $remaining );
    }

    private function groupAction( $action, $group, $name )
    {
        if ( $action === 'group_create' || $action === 'group_rename' )
        {
            $name = trim( (string)$name );
            if ( $name === '' )
            {
                return array( 'action' => $action, 'performed' => false, 'error' => "{$action} requires \"name\"." );
            }
            if ( mb_strlen( $name ) > 255 )
            {
                return array( 'action' => $action, 'performed' => false, 'error' => 'A class group name holds at most 255 characters.' );
            }
        }

        if ( $action === 'group_create' )
        {
            $taken = $this->groupsByName( $name );
            if ( $taken !== array() )
            {
                return array( 'action' => $action, 'performed' => false,
                              'error'  => "A class group named '{$name}' exists already (id {$taken[0]['id']})." );
            }
            $id = (int)$this->createGroup( $name );
            $this->guardian->audit( 'class.group_create', array( 'group' => $id, 'name' => $name ) );

            return array( 'action' => $action, 'performed' => true, 'group' => array( 'id' => $id, 'name' => $name ) );
        }

        $row = $this->resolveGroup( $group );

        if ( $action === 'group_rename' )
        {
            if ( $row['name'] === $name )
            {
                return array( 'action' => $action, 'performed' => false, 'group' => $row, 'message' => 'The group has that name already.' );
            }
            foreach ( $this->groupsByName( $name ) as $other )
            {
                if ( $other['id'] !== $row['id'] )
                {
                    return array( 'action' => $action, 'performed' => false, 'group' => $row,
                                  'error'  => "A class group named '{$name}' exists already (id {$other['id']})." );
                }
            }
            $this->renameGroup( (int)$row['id'], $name );
            $this->guardian->audit( 'class.group_rename', array( 'group' => $row['id'], 'before' => $row['name'], 'after' => $name ) );

            // Settings name groups by id, so a rename leaves them intact.
            return array( 'action' => $action, 'performed' => true, 'group' => array( 'id' => $row['id'], 'name' => $name ),
                          'before' => $row['name'], 'after' => $name );
        }

        // group_delete
        $refusals = array();
        $warnings = $this->groupReferenceWarnings( $row, $refusals );
        $classes  = $this->groupClasses( (int)$row['id'] );
        if ( $classes !== array() )
        {
            $refusals[] = 'The group holds ' . count( $classes ) . ' class(es); move them to another group or delete them first.';
        }
        if ( $refusals !== array() )
        {
            $answer = array( 'action' => $action, 'performed' => false, 'group' => $row,
                             'error'  => "Class group '{$row['name']}' is not deleted: " . implode( ' ', $refusals ) );
            if ( $classes !== array() )
            {
                $answer['classes'] = $classes;
            }
            if ( $warnings !== array() )
            {
                $answer['warnings'] = $warnings;
            }

            return $answer;
        }

        $this->deleteGroup( (int)$row['id'] );
        $this->guardian->audit( 'class.group_delete', array( 'group' => $row['id'], 'name' => $row['name'] ) );

        $answer = array( 'action' => $action, 'performed' => true, 'group' => $row );
        if ( $warnings !== array() )
        {
            $answer['warnings'] = $warnings;
        }

        return $answer;
    }

    /**
     * The settings that name this group. Those the kernel depends on go to
     * $refusals, the others come back as warnings.
     */
    private function groupReferenceWarnings( array $row, array &$refusals )
    {
        $warnings = array();
        foreach ( $this->iniGroupReferences() as $reference )
        {
            $value = trim( (string)$reference['value'] );
            $hit   = ctype_digit( $value ) ? (int)$value === (int)$row['id'] : $value === $row['name'];
            if ( !$hit )
            {
                continue;
            }
            $text = "{$reference['setting']}={$reference['value']} names this group";
            if ( $reference['refuse'] )
            {
                $refusals[] = $text . ': the kernel depends on it.';
            }
            else
            {
                $warnings[] = $text . '.';
            }
        }

        return $warnings;
    }

    /**
     * The locale "language" names, checked against the installation.
     *
     * @return array( locale, language id )
     * @throws RuntimeException when it is missing or not installed
     */
    private function requireLanguage( $language, $action )
    {
        $locale = trim( (string)$language );
        if ( $locale === '' )
        {
            throw new RuntimeException( "{$action} requires \"language\", a locale such as eng-GB." );
        }
        $id = $this->languageId( $locale );
        if ( $id === null )
        {
            throw new RuntimeException( "Language '{$locale}' does not exist in this installation. Languages: "
                                        . implode( ', ', $this->installedLanguages() ) . '.' );
        }

        return array( $locale, (int)$id );
    }

    /**
     * set_name, set_attribute_name, set_description: one text of the class
     * or of one attribute, in one language, as the class editor stores it.
     */
    private function setText( $class, $kind, $attributeIdentifier, $language, $text )
    {
        $action = $kind === 'description' ? 'set_description' : ( $attributeIdentifier === null ? 'set_name' : 'set_attribute_name' );
        list( $locale ) = $this->requireLanguage( $language, $action );

        $field = $kind === 'description' ? 'description' : 'name';
        if ( $text === null )
        {
            return array( 'error' => "{$action} requires \"{$field}\"." );
        }
        $text = (string)$text;
        if ( $kind === 'name' && trim( $text ) === '' )
        {
            return array( 'error' => 'A name must not be empty.' );
        }

        $identifier = (string)$class->attribute( 'identifier' );
        $classNames = $this->texts( $class, 'name' );
        $newLanguage = !array_key_exists( $locale, $classNames );
        if ( $newLanguage && $action !== 'set_name' )
        {
            return array(
                'error'     => "Class '{$identifier}' has no name in {$locale}. Give it one with set_name first.",
                'languages' => array_keys( $classNames ),
            );
        }

        $target = $class;
        if ( $attributeIdentifier !== null )
        {
            $target = $this->findAttribute( $class, $attributeIdentifier );
            if ( $target === null )
            {
                return array(
                    'error'     => "Class '{$identifier}' has no attribute '{$attributeIdentifier}'.",
                    'available' => $this->attributeIdentifiers( $class ),
                );
            }
        }

        $texts  = $this->texts( $target, $kind );
        $before = array_key_exists( $locale, $texts ) ? $texts[$locale] : null;

        $this->storeText( $target, $kind, $text, $locale );

        $this->guardian->audit( 'class.' . $action, array(
            'class'     => $identifier,
            'attribute' => $attributeIdentifier,
            'language'  => $locale,
            'before'    => $before,
            'after'     => $text,
        ) );

        $answer = array( 'action' => $action, 'class' => $identifier );
        if ( $attributeIdentifier !== null )
        {
            $answer['attribute_identifier'] = $attributeIdentifier;
        }
        $answer += array( 'language' => $locale, 'before' => $before, 'after' => $text, 'performed' => true );
        if ( $newLanguage )
        {
            $answer['new_language'] = true;
            $answer['note'] = "The class has a name in {$locale} now; give its attributes names in it with set_attribute_name.";
        }

        return $answer;
    }

    private function removeTranslation( $class, $language )
    {
        list( $locale, $languageId ) = $this->requireLanguage( $language, 'remove_translation' );
        $identifier = (string)$class->attribute( 'identifier' );
        $names      = $this->texts( $class, 'name' );
        $main       = $this->mainLanguage( $class );
        $answer     = array( 'action' => 'remove_translation', 'class' => $identifier, 'language' => $locale );

        if ( !array_key_exists( $locale, $names ) )
        {
            return $answer + array( 'performed' => false, 'languages' => array_keys( $names ),
                                    'error' => "Class '{$identifier}' has no name in {$locale}." );
        }
        if ( $locale === $main['main_language'] || $locale === $main['initial_language'] )
        {
            return $answer + array( 'performed' => false, 'languages' => array_keys( $names ),
                                    'error' => "{$locale} is the main or initial language of class '{$identifier}' and is never removed. "
                                             . 'Make another language main with set_main_language first.' );
        }
        if ( count( $names ) < 2 )
        {
            return $answer + array( 'performed' => false, 'languages' => array_keys( $names ),
                                    'error' => "{$locale} is the only language of class '{$identifier}'." );
        }

        if ( !$this->kernelRemoveTranslation( $class, $languageId ) )
        {
            return $answer + array( 'performed' => false,
                                    'error' => "The kernel refused to remove {$locale} from class '{$identifier}' (eZContentClass::removeTranslation() returned false)." );
        }

        $this->guardian->audit( 'class.remove_translation', array( 'class' => $identifier, 'language' => $locale ) );

        return $answer + array( 'performed' => true, 'languages' => array_keys( $this->texts( $class, 'name' ) ) );
    }

    private function setMainLanguage( $class, $language )
    {
        list( $locale, $languageId ) = $this->requireLanguage( $language, 'set_main_language' );
        $identifier = (string)$class->attribute( 'identifier' );
        $names      = $this->texts( $class, 'name' );
        $before     = $this->mainLanguage( $class );
        $answer     = array( 'action' => 'set_main_language', 'class' => $identifier, 'language' => $locale );

        if ( !array_key_exists( $locale, $names ) )
        {
            return $answer + array( 'performed' => false, 'languages' => array_keys( $names ),
                                    'error' => "Class '{$identifier}' has no name in {$locale}. Give it one with set_name first." );
        }
        if ( $before['main_language'] === $locale && $before['initial_language'] === $locale )
        {
            return $answer + array( 'performed' => false, 'before' => $before, 'message' => "{$locale} is the main language already." );
        }

        $this->kernelSetMainLanguage( $class, $languageId );

        $this->guardian->audit( 'class.set_main_language', array( 'class' => $identifier, 'before' => $before, 'after' => $locale ) );

        return $answer + array( 'performed' => true, 'before' => $before, 'after' => $this->mainLanguage( $class ) );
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

    /**
     * The versions of the class besides the defined one: 1 (temporary, the
     * class editor's copy) and 2 (modified, waiting for the object update
     * script).
     *
     * @return array[] each version, status (temporary|modified), modifier_id, modified (ISO 8601)
     */
    protected function pendingVersions( $classId )
    {
        $rows = eZPersistentObject::fetchObjectList(
            eZContentClass::definition(),
            array( 'version', 'modifier_id', 'modified' ),
            array( 'id'      => (int)$classId,
                   'version' => array( array( eZContentClass::VERSION_STATUS_TEMPORARY, eZContentClass::VERSION_STATUS_MODIFIED ) ) ),
            null,
            null,
            false
        );
        $out = array();
        foreach ( (array)$rows as $row )
        {
            $out[] = array(
                'version'     => (int)$row['version'],
                'status'      => (int)$row['version'] === eZContentClass::VERSION_STATUS_MODIFIED ? 'modified' : 'temporary',
                'modifier_id' => (int)$row['modifier_id'],
                'modified'    => date( 'c', (int)$row['modified'] ),
            );
        }

        return $out;
    }

    /**
     * Settings that name content classes. "refuse": the kernel depends on
     * the class (accounts are created in it); otherwise a delete only warns.
     *
     * @return array[] setting, value, refuse
     */
    protected function iniClassReferences()
    {
        $references = array();

        $site = eZINI::instance( 'site.ini' );
        foreach ( array( 'UserClassID', 'UserGroupClassID' ) as $key )
        {
            if ( $site->hasVariable( 'UserSettings', $key ) )
            {
                $references[] = array( 'setting' => "site.ini [UserSettings] {$key}",
                                       'value'   => (string)$site->variable( 'UserSettings', $key ), 'refuse' => true );
            }
        }

        $upload = eZINI::instance( 'upload.ini' );
        if ( $upload->hasVariable( 'CreateSettings', 'DefaultClass' ) )
        {
            $references[] = array( 'setting' => 'upload.ini [CreateSettings] DefaultClass',
                                   'value'   => (string)$upload->variable( 'CreateSettings', 'DefaultClass' ), 'refuse' => false );
        }
        if ( $upload->hasVariable( 'CreateSettings', 'MimeClassMap' ) )
        {
            foreach ( (array)$upload->variable( 'CreateSettings', 'MimeClassMap' ) as $mime => $value )
            {
                $references[] = array( 'setting' => "upload.ini [CreateSettings] MimeClassMap[{$mime}]", 'value' => (string)$value, 'refuse' => false );
            }
        }
        if ( $upload->hasVariable( 'LocationSettings', 'ClassList' ) )
        {
            foreach ( (array)$upload->variable( 'LocationSettings', 'ClassList' ) as $value )
            {
                $references[] = array( 'setting' => 'upload.ini [LocationSettings] ClassList[]', 'value' => (string)$value, 'refuse' => false );
            }
        }

        $content = eZINI::instance( 'content.ini' );
        if ( $content->hasVariable( 'RelationGroupSettings', 'Groups' ) )
        {
            foreach ( (array)$content->variable( 'RelationGroupSettings', 'Groups' ) as $relationGroup )
            {
                $key = ucfirst( (string)$relationGroup ) . 'ClassList';
                if ( $content->hasVariable( 'RelationGroupSettings', $key ) )
                {
                    foreach ( (array)$content->variable( 'RelationGroupSettings', $key ) as $value )
                    {
                        $references[] = array( 'setting' => "content.ini [RelationGroupSettings] {$key}[]", 'value' => (string)$value, 'refuse' => false );
                    }
                }
            }
        }

        return $references;
    }

    /**
     * Settings that name class groups (by id).
     *
     * @return array[] setting, value, refuse
     */
    protected function iniGroupReferences()
    {
        $references = array();
        $site = eZINI::instance( 'site.ini' );
        if ( $site->hasVariable( 'UserSettings', 'UserClassGroupID' ) )
        {
            $references[] = array( 'setting' => 'site.ini [UserSettings] UserClassGroupID',
                                   'value'   => (string)$site->variable( 'UserSettings', 'UserClassGroupID' ), 'refuse' => true );
        }
        $content = eZINI::instance( 'content.ini' );
        if ( $content->hasGroup( 'ClassGroupIDs' ) )
        {
            foreach ( (array)$content->group( 'ClassGroupIDs' ) as $key => $value )
            {
                $references[] = array( 'setting' => "content.ini [ClassGroupIDs] {$key}", 'value' => (string)$value, 'refuse' => false );
            }
        }

        return $references;
    }

    /**
     * The classes of the accounts the kernel runs as: the write account and
     * the anonymous user.
     *
     * @return array who => class id
     */
    protected function accountClassIds()
    {
        $ids  = array();
        $user = eZUser::currentUser();
        if ( $user instanceof eZUser )
        {
            $object = eZContentObject::fetch( (int)$user->attribute( 'contentobject_id' ) );
            if ( $object instanceof eZContentObject )
            {
                $ids['write account'] = (int)$object->attribute( 'contentclass_id' );
            }
        }
        $anonymousId = (int)eZINI::instance( 'site.ini' )->variable( 'UserSettings', 'AnonymousUserID' );
        $anonymous   = $anonymousId > 0 ? eZContentObject::fetch( $anonymousId ) : null;
        if ( $anonymous instanceof eZContentObject )
        {
            $ids['anonymous user'] = (int)$anonymous->attribute( 'contentclass_id' );
        }

        return $ids;
    }

    /** @return string[] the datatype strings of the class's attributes */
    protected function classDatatypes( $class )
    {
        return array_map( static function ( $a ) { return (string)$a->attribute( 'data_type_string' ); }, $class->fetchAttributes() );
    }

    /** @return string[] why the kernel would not remove the class (eZContentClass::removableInformation()) */
    protected function removableReasons( $class )
    {
        $reasons = array();
        $info    = $class->removableInformation( true );
        foreach ( (array)( $info['list'] ?? array() ) as $entry )
        {
            $reasons[] = trim( preg_replace( '/\s+/', ' ', (string)( $entry['text'] ?? '' ) ) );
            foreach ( (array)( $entry['list'] ?? array() ) as $sub )
            {
                $reasons[] = trim( preg_replace( '/\s+/', ' ', (string)( $sub['text'] ?? '' ) ) );
            }
        }

        return array_values( array_filter( $reasons, 'strlen' ) );
    }

    protected function objectCount( $classId )
    {
        return (int)eZContentObject::fetchSameClassListCount( (int)$classId );
    }

    /**
     * Deletes the class with its objects, versions 0 and 1 and group
     * memberships, as class/removeclass does -- inside one transaction, so
     * that a failure at the n-th object does not leave n-1 objects deleted in
     * the database and the class standing. eZDB nests transactions by a
     * counter: the kernel's own begin()/commit() pairs inside only count, and
     * rollback() undoes the whole, whatever level it is called at.
     *
     * @return array removed (bool), failure (message or null), rolled_back (bool)
     */
    protected function removeClass( $classId )
    {
        $db = eZDB::instance();
        $db->begin();
        try
        {
            $ok = expMcpDatasetImportGuard::withDbExceptions( null, static function () use ( $classId )
            {
                return eZContentClassOperations::remove( (int)$classId );
            } );
        }
        catch ( Throwable $e )
        {
            $db->rollback();
            eZContentClass::expireCache();

            return array(
                'removed'     => false,
                'failure'     => $e->getMessage(),
                'rolled_back' => eZINI::instance()->variable( 'DatabaseSettings', 'Transactions' ) === 'enabled',
            );
        }
        if ( !$ok )
        {
            // remove() refuses before it touches anything (isRemovable()).
            $db->commit();

            return array( 'removed' => false, 'failure' => null, 'rolled_back' => false );
        }
        $db->commit();

        ezpEvent::getInstance()->notify( 'content/class/cache', array( (int)$classId ) );
        self::expireClassCaches();

        return array( 'removed' => true, 'failure' => null, 'rolled_back' => false );
    }

    /** The class caches a class or group change makes stale. */
    protected static function expireClassCaches()
    {
        eZContentClass::expireCache();
        $handler = eZExpiryHandler::instance();
        $time    = time();
        $handler->setTimestamp( 'user-class-cache', $time );
        $handler->setTimestamp( 'class-identifier-cache', $time );
        $handler->store();
    }

    /** @return array[] the groups of the defined class: id, name */
    protected function classGroups( $class )
    {
        $out = array();
        foreach ( (array)eZContentClassClassGroup::fetchGroupList( (int)$class->attribute( 'id' ), eZContentClass::VERSION_STATUS_DEFINED, false ) as $row )
        {
            $out[] = array( 'id' => (int)$row['group_id'], 'name' => (string)$row['group_name'] );
        }

        return $out;
    }

    /** @return array|null id, name */
    protected function groupById( $id )
    {
        $row = eZContentClassGroup::fetch( (int)$id, false, false );

        return is_array( $row ) ? array( 'id' => (int)$row['id'], 'name' => (string)$row['name'] ) : null;
    }

    /** @return array[] id, name of every group with exactly this name */
    protected function groupsByName( $name )
    {
        $out = array();
        foreach ( $this->allGroups() as $group )
        {
            if ( $group['name'] === (string)$name )
            {
                $out[] = $group;
            }
        }

        return $out;
    }

    /** @return array[] id, name */
    protected function allGroups()
    {
        $out = array();
        foreach ( (array)eZContentClassGroup::fetchList( false, false ) as $row )
        {
            $out[] = array( 'id' => (int)$row['id'], 'name' => (string)$row['name'] );
        }

        return $out;
    }

    /**
     * The classes in a group, any version (a class being edited counts).
     *
     * @return array[] id, identifier, version
     */
    protected function groupClasses( $groupId )
    {
        $out  = array();
        $rows = eZPersistentObject::fetchObjectList( eZContentClassClassGroup::definition(), null,
                                                     array( 'group_id' => (int)$groupId ), null, null, false );
        foreach ( (array)$rows as $row )
        {
            $class = eZPersistentObject::fetchObject( eZContentClass::definition(), array( 'identifier' ),
                                                      array( 'id' => (int)$row['contentclass_id'], 'version' => (int)$row['contentclass_version'] ), false );
            $out[] = array( 'id' => (int)$row['contentclass_id'], 'identifier' => is_array( $class ) ? (string)$class['identifier'] : '',
                            'version' => (int)$row['contentclass_version'] );
        }

        return $out;
    }

    protected function linkClassToGroup( $classId, array $group )
    {
        eZContentClassClassGroup::create( (int)$classId, eZContentClass::VERSION_STATUS_DEFINED, (int)$group['id'], (string)$group['name'] )->store();
        ezpEvent::getInstance()->notify( 'content/class/cache', array( (int)$classId ) );
        self::expireClassCaches();
    }

    protected function unlinkClassFromGroup( $classId, $groupId )
    {
        // Version 0 is passed as such: removeGroup() treats 0 like null and
        // removes the link of every version, which is the intent (no editor
        // copy exists, the action is refused otherwise).
        eZContentClassClassGroup::removeGroup( (int)$classId, eZContentClass::VERSION_STATUS_DEFINED, (int)$groupId );
        ezpEvent::getInstance()->notify( 'content/class/cache', array( (int)$classId ) );
        self::expireClassCaches();
    }

    /** @return int the new group id */
    protected function createGroup( $name )
    {
        $group = eZContentClassGroup::create( (int)$this->guardian->userId() );
        $group->setAttribute( 'name', (string)$name );
        $group->store();
        ezpEvent::getInstance()->notify( 'content/class/group/cache', array( (int)$group->attribute( 'id' ) ) );

        return (int)$group->attribute( 'id' );
    }

    /** As class/groupedit stores a new name: the group and the names copied into its class links. */
    protected function renameGroup( $groupId, $name )
    {
        $userId = (int)$this->guardian->userId();
        expMcpDatasetImportGuard::transactionWithExceptions( eZDB::instance(), static function () use ( $groupId, $name, $userId )
        {
            $group = eZContentClassGroup::fetch( (int)$groupId );
            $group->setAttribute( 'name', (string)$name );
            $group->setAttribute( 'modified', time() );
            $group->setAttribute( 'modifier_id', $userId );
            $group->store();
            eZContentClassClassGroup::update( null, (int)$groupId, (string)$name );
        } );
        ezpEvent::getInstance()->notify( 'content/class/group/cache', array( (int)$groupId ) );
        self::expireClassCaches();
    }

    protected function deleteGroup( $groupId )
    {
        expMcpDatasetImportGuard::transactionWithExceptions( eZDB::instance(), static function () use ( $groupId )
        {
            eZContentClassGroup::removeSelected( (int)$groupId );
            eZContentClassClassGroup::removeGroupMembers( (int)$groupId );
        } );
        ezpEvent::getInstance()->notify( 'content/class/group/cache', array( (int)$groupId ) );
        self::expireClassCaches();
    }

    /** @return int|null the id of an installed language */
    protected function languageId( $locale )
    {
        $language = eZContentLanguage::fetchByLocale( (string)$locale );

        return $language instanceof eZContentLanguage ? (int)$language->attribute( 'id' ) : null;
    }

    /** @return string[] the locales of the installed languages */
    protected function installedLanguages()
    {
        return array_values( array_map( static function ( $l ) { return (string)$l->attribute( 'locale' ); }, eZContentLanguage::fetchList() ) );
    }

    /**
     * @param eZContentClass|eZContentClassAttribute $target
     * @param string $kind name|description
     * @return array locale => text, without the always-available marker
     */
    protected function texts( $target, $kind )
    {
        $list = $kind === 'description' ? $target->descriptionList() : $target->nameList();
        unset( $list[eZSerializedObjectNameList::ALWAYS_AVAILABLE_STR] );

        return (array)$list;
    }

    protected function storeText( $target, $kind, $text, $locale )
    {
        if ( $kind === 'description' )
        {
            $target->setDescription( (string)$text, (string)$locale );
        }
        else
        {
            $target->setName( (string)$text, (string)$locale );
        }
        $target->store();
        self::expireClassCaches();
    }

    /** @return eZContentClassAttribute|null */
    protected function findAttribute( $class, $identifier )
    {
        foreach ( $class->fetchAttributes() as $attribute )
        {
            if ( (string)$attribute->attribute( 'identifier' ) === (string)$identifier )
            {
                return $attribute;
            }
        }

        return null;
    }

    /** @return array main_language (the always-available one), initial_language; locales or null */
    protected function mainLanguage( $class )
    {
        $main    = $class->alwaysAvailableLanguageLocale();
        $initial = eZContentLanguage::fetch( (int)$class->attribute( 'initial_language_id' ) );

        return array(
            'main_language'    => $main ? (string)$main : null,
            'initial_language' => $initial instanceof eZContentLanguage ? (string)$initial->attribute( 'locale' ) : null,
        );
    }

    protected function kernelRemoveTranslation( $class, $languageId )
    {
        $ok = (bool)$class->removeTranslation( (int)$languageId );
        self::expireClassCaches();

        return $ok;
    }

    /** As class/translation does for UpdateInitialLanguage. */
    protected function kernelSetMainLanguage( $class, $languageId )
    {
        $class->setAttribute( 'initial_language_id', (int)$languageId );
        $class->setAlwaysAvailableLanguageID( (int)$languageId );
        self::expireClassCaches();
    }
}
