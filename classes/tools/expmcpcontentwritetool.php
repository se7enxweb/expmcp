<?php
/**
 * exp_content_write — creates, updates and deletes content.
 *
 * Every operation runs as the configured write account and is checked against
 * that account's own eZUser/eZRole policies before anything is touched.
 *
 * Deletion has an extra rail: removing a node removes its whole subtree, and
 * the size of that subtree is not obvious from the node itself. The tool
 * therefore counts first and refuses to delete more than a threshold unless
 * the caller confirms the count it was told.
 */
class expMcpContentWriteTool extends expMcpToolBase
{
    /** Subtree size above which deletion needs explicit confirmation. */
    private const DELETE_CONFIRM_THRESHOLD = 1;

    /** create: how attribute values are read. */
    const FORMATS = array( 'string', 'serialized' );

    /** @var expMcpWriteGuard */
    private $guardian;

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
        return 'Creates, updates or deletes content. WRITES TO THE CMS. Runs as the configured write '
             . 'account and is refused if that account lacks the permission. Deleting a node deletes '
             . 'its entire subtree: the tool reports the node count and requires "confirm_nodes" to '
             . 'match before removing more than one node. Use exp_content_get first to see current values. '
             . 'create: "object_id" and "node_id" fix the ids of the new object and its main node (only when '
             . 'free; a fixed-id create skips workflows and notifications, like a dataset import); "format": '
             . '"serialized" takes each attribute value as the ezobject:attribute XML of a package export instead '
             . 'of the fromString() text. A value the datatype rejects is reported in "errors" and nothing is '
             . 'created.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array(
                    'type'        => 'string',
                    'enum'        => array( 'create', 'update', 'delete' ),
                    'description' => 'Operation to perform.',
                ),
                'parent_node_id' => array(
                    'type'        => 'integer',
                    'description' => 'create: node to create below.',
                ),
                'class_identifier' => array(
                    'type'        => 'string',
                    'description' => 'create: content class identifier.',
                ),
                'node_id'   => array( 'type' => 'integer', 'description' => 'update/delete: target node. create: the id of the new main node, only if free.' ),
                'object_id' => array( 'type' => 'integer', 'description' => 'update: target object. create: the id of the new object, only if free.' ),
                'remote_id' => array( 'type' => 'string',  'description' => 'update: target by remote id, or create: remote id to assign.' ),
                'attributes' => array(
                    'type'                 => 'object',
                    'description'          => 'create/update: attribute values keyed by attribute identifier.',
                    'additionalProperties' => true,
                ),
                'language' => array(
                    'type'        => 'string',
                    'description' => 'create: language code, e.g. "ger-DE". Defaults to the siteaccess language.',
                ),
                'move_to_trash' => array(
                    'type'        => 'boolean',
                    'description' => 'delete: move to trash instead of removing permanently. Default true.',
                ),
                'confirm_nodes' => array(
                    'type'        => 'integer',
                    'description' => 'delete: the node count reported by a previous unconfirmed call. '
                                   . 'Required when the subtree holds more than one node.',
                ),
                'format' => array(
                    'type'        => 'string',
                    'enum'        => self::FORMATS,
                    'description' => 'create: how "attributes" values are read. "string" (default): the fromString() '
                                   . 'text of the datatype. "serialized": the ezobject:attribute XML element of a '
                                   . 'package export (serializeContentObjectAttribute()).',
                ),
            ),
            'required'             => array( 'action' ),
            'additionalProperties' => false,
        );
    }

    public function run(
        $action,
        $parent_node_id = null,
        $class_identifier = null,
        $node_id = null,
        $object_id = null,
        $remote_id = null,
        $attributes = null,
        $language = null,
        $move_to_trash = null,
        $confirm_nodes = null,
        $format = null
    ) {
        return $this->guard( function () use (
            $action, $parent_node_id, $class_identifier, $node_id, $object_id,
            $remote_id, $attributes, $language, $move_to_trash, $confirm_nodes, $format
        ) {
            try
            {
                switch ( $action )
                {
                    case 'create':
                        return $this->create( $parent_node_id, $class_identifier, (array)$attributes, $language, $remote_id,
                                              $object_id, $node_id, $format );

                    case 'update':
                        return $this->update( $node_id, $object_id, $remote_id, (array)$attributes );

                    case 'delete':
                        return $this->delete( $node_id, $move_to_trash, $confirm_nodes );

                    default:
                        return array( 'error' => "Unknown action '{$action}'. Use create, update or delete." );
                }
            }
            catch ( RuntimeException $e )
            {
                // Permission and validation failures are ordinary outcomes and
                // are reported as data, so the agent can adjust rather than
                // treat them as a transport error.
                return array( 'error' => $e->getMessage() );
            }
        } );
    }

    // ── create ───────────────────────────────────────────────────────────────

    /**
     * Creates and publishes an object.
     *
     * Every attribute value is checked before anything is written: an
     * unknown attribute, a value that is no text, a serialized value that is
     * no ezobject:attribute element of the attribute's datatype. Then the
     * values are set; a value that was not empty and leaves the attribute
     * without content (or that the datatype's fromString() refused) is
     * rejected. One rejected value rolls the whole create back: the answer
     * lists them in "errors" with "performed": false, and nothing is
     * published or left behind as a draft.
     *
     * Without "object_id"/"node_id" the object is published through the
     * kernel's content/publish operation, as before (workflows, search,
     * notifications). With either of them it goes through the dataset
     * import's object factory and publisher (expMcpDatasetObjectFactory,
     * expMcpDatasetPublisher): the ids are preset before the first store(),
     * checked free first (a preset key that exists would be UPDATEd, i.e.
     * overwritten), the publish skips workflow triggers and notifications,
     * the sequences of ezcontentobject and ezcontentobject_tree are corrected
     * afterwards (outside the transaction), and the object is handed to the
     * search engine. When only one of the two ids is given, the other is the
     * next free one (highest id + 1).
     */
    private function create( $parentNodeId, $classIdentifier, array $attributes, $language, $remoteId, $objectId, $nodeId, $format )
    {
        if ( $parentNodeId === null || $classIdentifier === null )
        {
            return array( 'error' => 'create requires "parent_node_id" and "class_identifier".' );
        }

        if ( $attributes === array() )
        {
            return array( 'error' => 'create requires at least one entry in "attributes".' );
        }

        $format = $format === null ? 'string' : (string)$format;
        if ( !in_array( $format, self::FORMATS, true ) )
        {
            return array( 'error' => "Unknown format '{$format}'.", 'available' => self::FORMATS );
        }

        $parentNode = eZContentObjectTreeNode::fetch( (int)$parentNodeId );
        if ( !$parentNode instanceof eZContentObjectTreeNode )
        {
            return array( 'error' => "Parent node {$parentNodeId} does not exist." );
        }

        $class = $this->contentClass( (string)$classIdentifier );
        if ( !$class instanceof eZContentClass )
        {
            return array( 'error' => "Unknown content class '{$classIdentifier}'." );
        }

        $unknown = $this->unknownAttributes( $class, $attributes );
        if ( $unknown !== array() )
        {
            return array(
                'error'     => 'Unknown attributes for class ' . $classIdentifier . ': ' . implode( ', ', $unknown ),
                'available' => $this->attributeIdentifiers( $class ),
            );
        }

        list( $values, $errors ) = self::prepareValues( $attributes, $format, $this->classAttributeTypes( $class ) );
        if ( $errors !== array() )
        {
            return self::rejectedAnswer( $errors, 'checked before anything was written' );
        }

        $remoteId = ( $remoteId !== null && $remoteId !== '' ) ? (string)$remoteId : null;
        if ( $remoteId !== null && $this->objectRemoteIdTaken( $remoteId ) )
        {
            return array( 'error' => "An object with remote_id '{$remoteId}' exists already. Use a different remote_id, or "
                                   . 'update that object.' );
        }
        $fixed = $this->fixedIds( $objectId, $nodeId );

        // The policy is checked for the language the object is created in,
        // as content/edit does; the kernel's default when none is given.
        $language      = ( $language !== null && $language !== '' ) ? (string)$language : null;
        $checkLanguage = $language !== null ? $language : eZContentObject::defaultLanguage();
        $this->guardian->assertCanCreate( $parentNode, $class, $checkLanguage );

        $result = $fixed === null
            ? $this->createThroughKernel( $parentNode, $class, $values, $format, $language, $remoteId )
            : $this->createWithFixedIds( $parentNode, $class, $values, $format, $checkLanguage, $remoteId,
                                         $fixed['object_id'], $fixed['node_id'] );

        if ( !empty( $result['rejected'] ) )
        {
            return self::rejectedAnswer( $result['rejected'], 'the create was rolled back' );
        }

        $newObjectId = (int)$result['object_id'];
        $this->guardian->audit( 'content.create', array(
            'object_id' => $newObjectId,
            'class'     => (string)$classIdentifier,
            'parent'    => (int)$parentNodeId,
            'format'    => $format,
            'fixed_ids' => $fixed !== null,
        ) );
        $this->guardian->invalidate( array( $newObjectId ) );

        $answer = array(
            'action'    => 'create',
            'performed' => true,
            'object_id' => $newObjectId,
            'node_id'   => isset( $result['node_id'] ) ? (int)$result['node_id'] : null,
            'name'      => isset( $result['name'] ) ? (string)$result['name'] : null,
            'remote_id' => isset( $result['remote_id'] ) ? (string)$result['remote_id'] : null,
        );
        if ( $fixed !== null )
        {
            $answer['fixed_ids'] = array(
                'object_id' => $fixed['object_id'],
                'node_id'   => $fixed['node_id'],
                'next_free' => $fixed['next_free'],
            );
            $answer['note'] = 'Published without workflows and notifications (fixed ids); the object was queued for the search index.';
        }
        foreach ( array( 'sequences', 'status' ) as $key )
        {
            if ( isset( $result[$key] ) )
            {
                $answer[$key] = $result[$key];
            }
        }

        return $answer;
    }

    /**
     * Checks every value before a write and turns it into the form the
     * create paths take: text for "string", the XML for "serialized".
     *
     * @param array $types attribute identifier => datatype string
     * @return array( array identifier => string, array errors )
     */
    public static function prepareValues( array $attributes, $format, array $types )
    {
        $values = array();
        $errors = array();
        foreach ( $attributes as $identifier => $value )
        {
            $identifier = (string)$identifier;
            if ( $format === 'serialized' )
            {
                if ( !is_string( $value ) || trim( $value ) === '' )
                {
                    $errors[] = array( 'attribute' => $identifier, 'reason' => 'format "serialized" needs the ezobject:attribute XML as a string' );
                    continue;
                }
                $node = self::attributeElement( $value );
                if ( $node === null )
                {
                    $errors[] = array( 'attribute' => $identifier, 'reason' => 'the value is no well-formed ezobject:attribute XML element' );
                    continue;
                }
                $type = (string)$node->getAttribute( 'type' );
                if ( $type !== '' && isset( $types[$identifier] ) && $type !== $types[$identifier] )
                {
                    $errors[] = array( 'attribute' => $identifier,
                                       'reason'    => "the serialized value is of datatype {$type}, the attribute is {$types[$identifier]}" );
                    continue;
                }
                $values[$identifier] = $value;
                continue;
            }

            if ( is_bool( $value ) )
            {
                $value = $value ? '1' : '0';
            }
            elseif ( is_int( $value ) || is_float( $value ) )
            {
                $value = (string)$value;
            }
            elseif ( $value === null )
            {
                $value = '';
            }
            if ( !is_string( $value ) )
            {
                $errors[] = array( 'attribute' => $identifier,
                                   'reason'    => 'format "string" needs text (the fromString() form of the datatype), not a list or object' );
                continue;
            }
            $values[$identifier] = $value;
        }

        return array( $values, $errors );
    }

    /**
     * @return DOMElement|null the ezobject:attribute element of $xml
     */
    public static function attributeElement( $xml )
    {
        $dom      = new DOMDocument( '1.0', 'utf-8' );
        $previous = libxml_use_internal_errors( true );
        $loaded   = $dom->loadXML( (string)$xml, LIBXML_NONET );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        if ( !$loaded || !$dom->documentElement instanceof DOMElement || $dom->documentElement->localName !== 'attribute' )
        {
            return null;
        }

        return $dom->documentElement;
    }

    private static function rejectedAnswer( array $errors, $when )
    {
        $names = array();
        foreach ( $errors as $error )
        {
            $names[] = (string)$error['attribute'];
        }

        return array(
            'action'    => 'create',
            'performed' => false,
            'errors'    => array_values( $errors ),
            'error'     => sprintf(
                '%d attribute value(s) rejected (%s); %s, nothing was created. Correct the values and repeat the call; '
                . 'exp_class_describe shows each attribute\'s datatype.',
                count( $errors ),
                implode( ', ', array_unique( $names ) ),
                $when
            ),
        );
    }

    /**
     * The ids of a fixed-id create, or null when none is asked for.
     *
     * @return array|null 'object_id', 'node_id', 'next_free' (which of the two was not given)
     * @throws RuntimeException when an id is taken or not positive
     */
    private function fixedIds( $objectId, $nodeId )
    {
        if ( $objectId === null && $nodeId === null )
        {
            return null;
        }

        $out = array( 'object_id' => null, 'node_id' => null, 'next_free' => array() );
        foreach ( array( 'object' => $objectId, 'node' => $nodeId ) as $kind => $id )
        {
            if ( $id === null )
            {
                $out[$kind . '_id']  = $this->nextFreeId( $kind );
                $out['next_free'][] = $kind . '_id';
                continue;
            }
            $id = (int)$id;
            if ( $id < 1 )
            {
                throw new RuntimeException( "\"{$kind}_id\" must be a positive integer." );
            }
            if ( $this->idTaken( $kind, $id ) )
            {
                throw new RuntimeException( ucfirst( $kind ) . " id {$id} is taken; refusing to overwrite it. Leave out "
                                            . "\"{$kind}_id\" to get a free one." );
            }
            $out[$kind . '_id'] = $id;
        }

        return $out;
    }

    // ── create: kernel access (overridden in the unit tests) ─────────────────

    /**
     * @return eZContentClass|null
     */
    protected function contentClass( $identifier )
    {
        $class = eZContentClass::fetchByIdentifier( (string)$identifier );

        return $class instanceof eZContentClass ? $class : null;
    }

    /**
     * @return array<string, string> attribute identifier => datatype string
     */
    protected function classAttributeTypes( eZContentClass $class )
    {
        $types = array();
        foreach ( $class->fetchAttributes() as $attribute )
        {
            $types[(string)$attribute->attribute( 'identifier' )] = (string)$attribute->attribute( 'data_type_string' );
        }

        return $types;
    }

    protected function objectRemoteIdTaken( $remoteId )
    {
        return (bool)eZContentObject::fetchByRemoteID( (string)$remoteId, false );
    }

    /**
     * Whether a row with this id exists, read raw: an object in any status,
     * a node in the tree or in the trash.
     */
    protected function idTaken( $kind, $id )
    {
        $db = eZDB::instance();
        $id = (int)$id;
        $queries = $kind === 'object'
            ? array( "SELECT COUNT(*) AS n FROM ezcontentobject WHERE id = {$id}" )
            : array( "SELECT COUNT(*) AS n FROM ezcontentobject_tree WHERE node_id = {$id}",
                     "SELECT COUNT(*) AS n FROM ezcontentobject_trash WHERE node_id = {$id}" );
        foreach ( $queries as $sql )
        {
            $rows = $db->arrayQuery( $sql );
            if ( isset( $rows[0]['n'] ) && (int)$rows[0]['n'] > 0 )
            {
                return true;
            }
        }

        return false;
    }

    /**
     * The next id that is free for good: the highest id in use + 1 (for
     * nodes the trash counts as in use), or the database's own counter
     * (AUTO_INCREMENT, the sequence) when that is higher. An id below the
     * counter belonged to a row deleted at the top of the table; handing it
     * out again would reuse an id that caches, links or logs may still name.
     */
    protected function nextFreeId( $kind )
    {
        $db      = eZDB::instance();
        $queries = $kind === 'object'
            ? array( 'SELECT MAX(id) AS m FROM ezcontentobject' )
            : array( 'SELECT MAX(node_id) AS m FROM ezcontentobject_tree', 'SELECT MAX(node_id) AS m FROM ezcontentobject_trash' );
        $max = 0;
        foreach ( $queries as $sql )
        {
            $rows = $db->arrayQuery( $sql );
            $max  = max( $max, isset( $rows[0]['m'] ) ? (int)$rows[0]['m'] : 0 );
        }
        $allocator = new expMcpDatasetIdAllocator( expMcpDatasetIdAllocator::MODE_PRESERVE, $db );
        $counter   = $allocator->nextKernelId( $kind === 'object' ? 'ezcontentobject' : 'ezcontentobject_tree' );

        return max( $max + 1, (int)$counter );
    }

    /**
     * The kernel path of eZContentFunctions::createAndPublishObject(), with
     * every value checked after it was set and a rollback when one was
     * rejected, before the publish operation runs.
     *
     * @return array 'object_id', 'node_id', 'name', 'remote_id', 'status', or 'rejected' => errors
     */
    protected function createThroughKernel( eZContentObjectTreeNode $parentNode, eZContentClass $class, array $values, $format,
                                            $language, $remoteId )
    {
        $db = eZDB::instance();
        $db->begin();
        try
        {
            $object = $class->instantiate( $this->guardian->userId(), 0, false, $language !== null ? $language : false );
            if ( $remoteId !== null )
            {
                $object->setAttribute( 'remote_id', $remoteId );
            }
            $object->store();

            $assignment = eZNodeAssignment::create( array(
                'contentobject_id'      => $object->attribute( 'id' ),
                'contentobject_version' => $object->attribute( 'current_version' ),
                'parent_node'           => (int)$parentNode->attribute( 'node_id' ),
                'is_main'               => 1,
                'sort_field'            => $class->attribute( 'sort_field' ),
                'sort_order'            => $class->attribute( 'sort_order' ),
            ) );
            $assignment->store();

            $version = $object->version( 1 );
            $version->setAttribute( 'modified', eZDateTime::currentTimeStamp() );
            $version->setAttribute( 'status', eZContentObjectVersion::STATUS_DRAFT );
            $version->store();

            $package  = new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_IMPORT, '' );
            $rejected = array();
            foreach ( $object->attribute( 'contentobject_attributes' ) as $attribute )
            {
                $identifier = (string)$attribute->attribute( 'contentclass_attribute_identifier' );
                if ( !array_key_exists( $identifier, $values ) )
                {
                    continue;
                }
                $reason = self::setValue( $attribute, $values[$identifier], $format, $package );
                if ( $reason !== null )
                {
                    $rejected[] = array( 'attribute' => $identifier, 'reason' => $reason );
                }
            }

            if ( $rejected !== array() )
            {
                $db->rollback();

                return array( 'rejected' => $rejected );
            }
            $db->commit();
        }
        catch ( Throwable $e )
        {
            if ( $db->transactionCounter() > 0 )
            {
                $db->rollback();
            }
            throw $e instanceof RuntimeException ? $e : new RuntimeException( 'Creating the object failed: ' . $e->getMessage(), 0, $e );
        }

        $objectId  = (int)$object->attribute( 'id' );
        $operation = eZOperationHandler::execute( 'content', 'publish', array( 'object_id' => $objectId, 'version' => 1 ) );
        $published = eZContentObject::fetch( $objectId );
        $mainNode  = $published instanceof eZContentObject ? $published->attribute( 'main_node' ) : null;

        $result = array(
            'object_id' => $objectId,
            'node_id'   => $mainNode instanceof eZContentObjectTreeNode ? (int)$mainNode->attribute( 'node_id' ) : null,
            'name'      => $published instanceof eZContentObject ? (string)$published->attribute( 'name' ) : null,
            'remote_id' => $published instanceof eZContentObject ? (string)$published->attribute( 'remote_id' ) : null,
        );
        if ( !$mainNode instanceof eZContentObjectTreeNode )
        {
            // A workflow can hold the publish back (pending); the object is
            // then not in the tree yet.
            $result['status'] = is_array( $operation ) && isset( $operation['status'] ) ? $operation['status'] : null;
        }

        return $result;
    }

    /**
     * Sets one value. Returns why it was rejected, or null.
     */
    private static function setValue( eZContentObjectAttribute $attribute, $value, $format, $package )
    {
        if ( $format === 'serialized' )
        {
            $node = self::attributeElement( $value );
            if ( $node === null )
            {
                return 'the value is no well-formed ezobject:attribute XML element';
            }
            // A serialized value is the whole value. Without this, the class
            // default that instantiate() put in (e.g. the default text of an
            // ezstring) would survive an element the datatype did not find,
            // and the attribute would look filled.
            $attribute->setAttribute( 'data_text', null );
            $attribute->setAttribute( 'data_int', null );
            $attribute->setAttribute( 'data_float', null );
            $attribute->unserialize( $package, $node );
            $attribute->store();

            return $attribute->hasContent() ? null : 'the datatype left the attribute empty (serialized value not accepted)';
        }

        if ( $value === '' )
        {
            $attribute->fromString( '' );
            $attribute->store();

            return null;
        }
        $accepted = $attribute->fromString( $value ) !== false;
        $attribute->store();
        if ( !$accepted )
        {
            return 'the datatype refused the value (fromString() returned false)';
        }

        return $attribute->hasContent() ? null : 'the datatype left the attribute empty (value not accepted)';
    }

    /**
     * The fixed-id path: the dataset import's object factory (ids preset and
     * checked free, values set and checked) and publisher (no workflow
     * triggers, no notifications), in one transaction that a rejected value
     * rolls back; then the sequences, outside the transaction, and the
     * search index.
     *
     * @return array 'object_id', 'node_id', 'name', 'remote_id', 'sequences', or 'rejected' => errors
     */
    protected function createWithFixedIds( eZContentObjectTreeNode $parentNode, eZContentClass $class, array $values, $format,
                                           $language, $remoteId, $objectId, $nodeId )
    {
        // Database errors become exceptions (and a rollback) instead of a stopped process.
        return expMcpDatasetImportGuard::withDbExceptions( null, function () use ( $parentNode, $class, $values, $format, $language,
                                                                                   $remoteId, $objectId, $nodeId )
        {
            return $this->fixedIdCreate( $parentNode, $class, $values, $format, $language, $remoteId, $objectId, $nodeId );
        } );
    }

    private function fixedIdCreate( eZContentObjectTreeNode $parentNode, eZContentClass $class, array $values, $format,
                                    $language, $remoteId, $objectId, $nodeId )
    {
        $db        = eZDB::instance();
        $allocator = new expMcpDatasetIdAllocator( expMcpDatasetIdAllocator::MODE_PRESERVE, $db );
        $context   = new expMcpDatasetImportContext( expMcpDatasetImportContext::MODE_PRESERVE, $allocator, array(
            'OwnerId'         => $this->guardian->userId(),
            'RunEditHandlers' => false,
        ) );
        $context->setPackage( new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_IMPORT, '' ) );

        $factoryValues = array();
        foreach ( $values as $identifier => $value )
        {
            $factoryValues[$identifier] = $format === 'serialized' ? array( 'serialized' => $value ) : array( 'string' => $value );
        }
        $parentObject = $parentNode->attribute( 'object' );
        $spec = array(
            'id'               => (int)$objectId,
            'class_identifier' => (string)$class->attribute( 'identifier' ),
            'initial_language' => (string)$language,
            'section_id'       => $parentObject instanceof eZContentObject ? (int)$parentObject->attribute( 'section_id' ) : 1,
            'attributes'       => array( (string)$language => $factoryValues ),
            'nodes'            => array( array(
                'node_id'        => (int)$nodeId,
                'parent_node_id' => (int)$parentNode->attribute( 'node_id' ),
                'is_main'        => true,
                'sort_field'     => (int)$class->attribute( 'sort_field' ),
                'sort_order'     => (int)$class->attribute( 'sort_order' ),
            ) ),
        );
        if ( $remoteId !== null )
        {
            $spec['remote_id'] = $remoteId;
        }

        $db->begin();
        try
        {
            $created = ( new expMcpDatasetObjectFactory( $context ) )->create( $spec );
            if ( $created['rejected'] > 0 )
            {
                $db->rollback();
                $rejected = array();
                foreach ( $context->rejected() as $entry )
                {
                    $rejected[] = array( 'attribute' => $entry['attribute'], 'reason' => $entry['reason'] );
                }

                return array( 'rejected' => $rejected );
            }
            ( new expMcpDatasetPublisher( $context ) )->publish( (int)$objectId, 1 );
            if ( $db->commit() === false )
            {
                throw new RuntimeException( 'The database refused the transaction; nothing was created.' );
            }
        }
        catch ( Throwable $e )
        {
            if ( $db->transactionCounter() > 0 )
            {
                $db->rollback();
            }
            throw $e instanceof RuntimeException ? $e : new RuntimeException( 'Creating the object failed: ' . $e->getMessage(), 0, $e );
        }

        // Outside the transaction: on MySQL the correction is an ALTER TABLE.
        $sequences = $allocator->correctSequences();
        eZContentOperationCollection::registerSearchObject( (int)$objectId );

        $object   = eZContentObject::fetch( (int)$objectId );
        $mainNode = $object instanceof eZContentObject ? $object->attribute( 'main_node' ) : null;

        return array(
            'object_id' => (int)$objectId,
            'node_id'   => $mainNode instanceof eZContentObjectTreeNode ? (int)$mainNode->attribute( 'node_id' ) : (int)$nodeId,
            'name'      => $object instanceof eZContentObject ? (string)$object->attribute( 'name' ) : null,
            'remote_id' => $object instanceof eZContentObject ? (string)$object->attribute( 'remote_id' ) : null,
            'sequences' => $sequences,
        );
    }

    // ── update ───────────────────────────────────────────────────────────────

    private function update( $nodeId, $objectId, $remoteId, array $attributes )
    {
        if ( $attributes === array() )
        {
            return array( 'error' => 'update requires at least one entry in "attributes".' );
        }

        $object = $this->findObject( $nodeId, $objectId, $remoteId );
        if ( !$object instanceof eZContentObject )
        {
            return array( 'error' => 'No content object found for the given identifier.' );
        }

        $class = eZContentClass::fetch( (int)$object->attribute( 'contentclass_id' ) );
        if ( $class instanceof eZContentClass )
        {
            $unknown = $this->unknownAttributes( $class, $attributes );
            if ( $unknown !== array() )
            {
                return array(
                    'error'     => 'Unknown attributes: ' . implode( ', ', $unknown ),
                    'available' => $this->attributeIdentifiers( $class ),
                );
            }
        }

        // updateAndPublishObject() edits the object's initial language, so
        // that is the language the edit right has to cover.
        $initial = eZContentLanguage::fetch( (int)$object->attribute( 'initial_language_id' ) );
        $this->guardian->assertCan( $object, 'edit',
            $initial instanceof eZContentLanguage ? (string)$initial->attribute( 'locale' ) : null );

        $id      = (int)$object->attribute( 'id' );
        $before  = (int)$object->attribute( 'current_version' );
        $success = eZContentFunctions::updateAndPublishObject( $object, array( 'attributes' => $attributes ) );

        if ( $success !== true )
        {
            return array(
                'error' => 'Update failed. Check var/log/error.log — an attribute value may have been '
                         . 'rejected by its datatype.',
            );
        }

        $this->guardian->audit( 'content.update', array(
            'object_id'  => $id,
            'attributes' => array_keys( $attributes ),
        ) );
        $this->guardian->invalidate( array( $id ) );

        $reloaded = eZContentObject::fetch( $id );

        return array(
            'action'          => 'update',
            'object_id'       => $id,
            'name'            => $reloaded instanceof eZContentObject ? (string)$reloaded->attribute( 'name' ) : null,
            'version_before'  => $before,
            'version_after'   => $reloaded instanceof eZContentObject
                ? (int)$reloaded->attribute( 'current_version' )
                : null,
            'updated_attributes' => array_keys( $attributes ),
        );
    }

    // ── delete ───────────────────────────────────────────────────────────────

    private function delete( $nodeId, $moveToTrash, $confirmNodes )
    {
        if ( $nodeId === null )
        {
            return array( 'error' => 'delete requires "node_id".' );
        }

        $node = eZContentObjectTreeNode::fetch( (int)$nodeId );
        if ( !$node instanceof eZContentObjectTreeNode )
        {
            return array( 'error' => "Node {$nodeId} does not exist." );
        }

        $object = $node->attribute( 'object' );
        if ( !$object instanceof eZContentObject )
        {
            return array( 'error' => "Node {$nodeId} has no content object." );
        }

        $this->guardian->assertCan( $object, 'remove' );
        // Removing the write account, or a group its roles come from, takes
        // the account's rights with it. Updating its own object is allowed:
        // it changes no role or group.
        $this->guardian->assertNotWriteAccount( (int)$object->attribute( 'id' ), 'deletes', true );

        $toTrash = $moveToTrash === null ? true : (bool)$moveToTrash;

        // Counting first is the whole point: a node id gives no hint of how
        // much hangs below it, and removal takes the subtree with it.
        $subtreeCount = 1 + (int)$node->subTreeCount( array( 'IgnoreVisibility' => true ) );

        if ( $subtreeCount > self::DELETE_CONFIRM_THRESHOLD && (int)$confirmNodes !== $subtreeCount )
        {
            return array(
                'action'         => 'delete',
                'node_id'        => (int)$nodeId,
                'name'           => (string)$node->attribute( 'name' ),
                'affected_nodes' => $subtreeCount,
                'performed'      => false,
                'confirmation_required' => true,
                'message'        => sprintf(
                    'Deleting node %d would remove %d nodes including its subtree. Repeat the call with '
                    . '"confirm_nodes": %d to proceed.',
                    (int)$nodeId,
                    $subtreeCount,
                    $subtreeCount
                ),
            );
        }

        // What content/removeobject asks before it offers the button: every
        // node of the subtree removable, no object pending, and no more
        // descendants than [RemoveSettings] MaxNodesRemoveSubtree.
        $info    = eZContentObjectTreeNode::subtreeRemovalInformation( array( (int)$nodeId ) );
        $refusal = self::removalRefusal( is_array( $info ) ? $info : array(), self::maxNodesRemoveSubtree() );
        if ( $refusal !== null )
        {
            return array(
                'action'         => 'delete',
                'node_id'        => (int)$nodeId,
                'affected_nodes' => $subtreeCount,
                'performed'      => false,
                'error'          => $refusal,
            );
        }

        $objectId = (int)$object->attribute( 'id' );
        $name     = (string)$node->attribute( 'name' );

        eZContentObjectTreeNode::removeSubtrees( array( (int)$nodeId ), $toTrash );

        $this->guardian->audit( 'content.delete', array(
            'node_id'        => (int)$nodeId,
            'object_id'      => $objectId,
            'affected_nodes' => $subtreeCount,
            'move_to_trash'  => $toTrash,
        ) );
        $this->guardian->invalidate( array( $objectId ) );

        return array(
            'action'         => 'delete',
            'node_id'        => (int)$nodeId,
            'object_id'      => $objectId,
            'name'           => $name,
            'affected_nodes' => $subtreeCount,
            'move_to_trash'  => $toTrash,
            'performed'      => true,
        );
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * Why the kernel's removal information forbids the removal, or null.
     *
     * @param array $info eZContentObjectTreeNode::subtreeRemovalInformation()
     * @param int   $max  [RemoveSettings] MaxNodesRemoveSubtree
     */
    public static function removalRefusal( array $info, $max )
    {
        if ( !empty( $info['has_pending_object'] ) )
        {
            return 'An object in this subtree is being published right now (pending); try again once it is done.';
        }

        $items = isset( $info['delete_list'] ) && is_array( $info['delete_list'] ) ? $info['delete_list'] : array();
        if ( $items === array() )
        {
            return 'The kernel reports nothing it could remove here.';
        }

        foreach ( $items as $item )
        {
            $name = (string)( $item['node_name'] ?? '' );
            if ( empty( $item['can_remove'] ) )
            {
                return "The write account may not remove '{$name}'.";
            }
            if ( array_key_exists( 'can_remove_subtree', $item ) && !$item['can_remove_subtree'] )
            {
                return "The write account may not remove every node below '{$name}'.";
            }
            if ( (int)( $item['child_count'] ?? 0 ) > (int)$max )
            {
                return sprintf(
                    "'%s' has %d nodes below it, more than content.ini [RemoveSettings] MaxNodesRemoveSubtree (%d) "
                    . 'allows to remove at once. Remove smaller parts of the subtree first.',
                    $name,
                    (int)$item['child_count'],
                    (int)$max
                );
            }
        }

        return null;
    }

    private static function maxNodesRemoveSubtree()
    {
        $ini = eZINI::instance( 'content.ini' );

        return $ini->hasVariable( 'RemoveSettings', 'MaxNodesRemoveSubtree' )
            ? (int)$ini->variable( 'RemoveSettings', 'MaxNodesRemoveSubtree' )
            : 100;
    }

    private function findObject( $nodeId, $objectId, $remoteId )
    {
        if ( $nodeId !== null )
        {
            $node = eZContentObjectTreeNode::fetch( (int)$nodeId );

            return $node instanceof eZContentObjectTreeNode ? $node->attribute( 'object' ) : null;
        }

        if ( $objectId !== null )
        {
            return eZContentObject::fetch( (int)$objectId );
        }

        if ( $remoteId !== null )
        {
            return eZContentObject::fetchByRemoteID( (string)$remoteId );
        }

        return null;
    }

    /**
     * Catching unknown identifiers up front turns a silent no-op — eZ ignores
     * attributes it does not recognise — into an explicit error.
     */
    private function unknownAttributes( eZContentClass $class, array $attributes )
    {
        $known   = $this->attributeIdentifiers( $class );
        $unknown = array();

        foreach ( array_keys( $attributes ) as $identifier )
        {
            if ( !in_array( (string)$identifier, $known, true ) )
            {
                $unknown[] = (string)$identifier;
            }
        }

        return $unknown;
    }

    private function attributeIdentifiers( eZContentClass $class )
    {
        return array_map( 'strval', array_keys( $this->classAttributeTypes( $class ) ) );
    }
}
