<?php
/**
 * Creates one content object of a dataset import as an unpublished version
 * 1, with the ids the import decided on, and its tree nodes ready for the
 * publisher.
 *
 * **Fixed ids.** eZPersistentObject::storeObject() inserts a preset key as
 * it is; it only leaves out keys that are null. So the object id and every
 * node id are set before the first store(). Because the same function
 * UPDATEs a row whose key already exists, create() checks first and refuses
 * a taken id or remote_id: a collision must never turn into an overwrite.
 * (The preflight refuses such packages up front; this is the second net.)
 *
 * **Object.** Own variant of eZContentClass::instantiate()
 * (kernel/classes/ezcontentclass.php): eZContentObject::create(), id and
 * remote_id preset, always-available bit, store(); states (see below); the
 * initial version as DRAFT with the placeholder owner as creator; every
 * class attribute instantiated in the initial language, then translated
 * into the further languages (the way eZContentObjectVersion::unserialize()
 * does it, with translateTo()).
 *
 * **States.** eZContentObject::assignState() only UPDATEs an existing
 * ezcobj_state_link row, so every object first gets the default state of
 * every group (assignDefaultStates(), as instantiate() does), and the
 * states of the package then replace them group by group.
 *
 * **Nodes (preserve).** Every node row is written before publishing, the
 * way eZContentObjectTreeNode::addChildTo() builds one but with node_id,
 * path_string (parent path + node id + '/'), depth, priority, sort,
 * visibility and remote_id from the package, and contentobject_is_published
 * = 0. The node assignment (op_code CREATE) makes publishNode() find that
 * node through findNode( parent, object ) and keep it: for an existing node
 * with OP_CODE_CREATE it copies no assignment fields
 * (kernel/content/ezcontentoperationcollection.php, publishNode()), so
 * everything must be on the node row already. publishNode() then sets
 * main_node_id and contentobject_is_published.
 * (The parent_remote_id lookup a few lines above findNode() is dead code:
 * `if ( !$existingNode );` ends in a stray semicolon, so findNode() always
 * runs. Nothing here relies on the remote id lookup.)
 *
 * **Nodes (remap).** No node rows are written; the assignments carry
 * priority, sort, hidden and the node remote id (parent_remote_id), and
 * publishNode() creates the node through addChild() and copies those
 * fields. The caller records the new node ids from the result.
 *
 * **Attribute values.** Per language and attribute identifier a value is
 * either an expMcpDatasetValue (serialized() and string() are used,
 * a dropped value is skipped) or an array with 'serialized' (the
 * ezobject:attribute element of serializeContentObjectAttribute(), as XML
 * text) and/or 'string' (toString() form). Serialized wins; fromString() is
 * the fallback. When the package value was not empty and the attribute has
 * no content afterwards, the value is reported as rejected
 * (expMcpDatasetImportContext::rejectValue()); nothing is silently empty.
 * Attribute ids (ezcontentobject_attribute.id) are never preserved.
 *
 * Object spec accepted by create():
 *
 *   array(
 *     'id'               => 123,             // required in preserve, ignored in remap
 *     'remote_id'        => 'abc...',
 *     'class_identifier' => 'folder',        // or 'class_id'
 *     'section_id'       => 1,
 *     'initial_language' => 'eng-GB',
 *     'always_available' => true,
 *     'published'        => 1700000000,      // optional; restored by the publisher
 *     'modified'         => 1700000000,      // optional; restored by the publisher
 *     'states'           => array( 1, 3 ),   // state ids (target ids)
 *     'attributes'       => array( 'eng-GB' => array( 'title' => array( 'string' => 'x' ) ) ),
 *     'nodes'            => array( array( 'node_id' => 60, 'parent_node_id' => 2,
 *                                         'remote_id' => '...', 'is_main' => true,
 *                                         'priority' => 0, 'sort_field' => 1, 'sort_order' => 1,
 *                                         'is_hidden' => false ) ),
 *   )
 *
 * In remap mode parent_node_id must already be a target node id (the
 * caller maps it through the allocator).
 *
 * The owner and version creator is the context option OwnerId, never a
 * source user id.
 *
 * **Refused.** An object of a class that has an attribute of a denied
 * datatype (expMcpDatasetImportGuard: ezuser, ezinisetting, ezpackage,
 * ezsubtreesubscription) is never created: publishing runs every
 * attribute's onPublish(), and those write accounts, settings or
 * subscriptions. The id mapping is recorded only after the commit.
 */
class expMcpDatasetObjectFactory
{
    /** @var expMcpDatasetImportContext */
    private $context;

    public function __construct( expMcpDatasetImportContext $context )
    {
        $this->context = $context;
    }

    /**
     * Creates the object, its draft version 1, its attributes, its node
     * rows (preserve) and node assignments. Does not publish.
     *
     * @return array 'object_id', 'version' (1), 'node_ids' (preserve: the
     *               pre-created ids; remap: empty), 'rejected' (count)
     * @throws RuntimeException on a taken id, a missing class or parent node
     */
    public function create( array $spec )
    {
        $preserve = $this->context->isPreserve();
        $class    = $this->fetchClass( $spec );
        $language = isset( $spec['initial_language'] ) ? (string)$spec['initial_language'] : eZContentObject::defaultLanguage();
        $remoteId = isset( $spec['remote_id'] ) ? (string)$spec['remote_id'] : '';
        $ownerId  = (int)$this->context->option( 'OwnerId', 14 );
        $section  = isset( $spec['section_id'] ) ? (int)$spec['section_id'] : 1;
        $nodes    = isset( $spec['nodes'] ) ? array_values( $spec['nodes'] ) : array();

        if ( !eZContentLanguage::fetchByLocale( $language ) instanceof eZContentLanguage )
        {
            throw new RuntimeException( "Language {$language} does not exist in the target." );
        }
        if ( !$nodes )
        {
            throw new RuntimeException( 'An object needs at least one node.' );
        }
        $denied = array();
        foreach ( $class->fetchAttributes() as $classAttribute )
        {
            $denied[] = (string)$classAttribute->attribute( 'data_type_string' );
        }
        $denied = expMcpDatasetImportGuard::deniedAmong( $denied );
        if ( $denied )
        {
            throw new RuntimeException( 'The class ' . $class->attribute( 'identifier' ) . ' has attributes of datatypes an import never writes ('
                                        . implode( ', ', $denied ) . '); its objects are not created.' );
        }
        $mainCount = 0;
        foreach ( $nodes as $node )
        {
            $mainCount += !empty( $node['is_main'] ) ? 1 : 0;
        }
        if ( $mainCount !== 1 )
        {
            throw new RuntimeException( "An object needs exactly one main node; the spec has {$mainCount}." );
        }

        $objectId = null;
        if ( $preserve )
        {
            $objectId = $this->context->allocator()->targetId( 'object', isset( $spec['id'] ) ? $spec['id'] : 0 );
            $this->assertObjectFree( $objectId, $remoteId );
            foreach ( $nodes as $node )
            {
                $this->assertNodeFree( (int)$node['node_id'], isset( $node['remote_id'] ) ? (string)$node['remote_id'] : '' );
            }
        }
        elseif ( $remoteId !== '' && eZContentObject::fetchByRemoteID( $remoteId, false ) )
        {
            throw new RuntimeException( 'An object with this remote_id exists already (remap mode).' );
        }

        $db    = eZDB::instance();
        $level = expMcpDatasetImportGuard::transactionLevel( $db );
        $records = array();
        $db->begin();
        try
        {
            $object = eZContentObject::create( 'dataset import', $class->attribute( 'id' ), $ownerId, $section, 1, $language );
            if ( $objectId !== null )
            {
                $object->setAttribute( 'id', $objectId );
            }
            if ( $remoteId !== '' )
            {
                $object->setAttribute( 'remote_id', $remoteId );
            }
            $alwaysAvailable = array_key_exists( 'always_available', $spec )
                ? (bool)$spec['always_available'] : (bool)$class->attribute( 'always_available' );
            if ( $alwaysAvailable )
            {
                $object->setAttribute( 'language_mask', (int)$object->attribute( 'language_mask' ) | 1 );
            }
            if ( !empty( $spec['published'] ) )
            {
                // setObjectStatusPublished() keeps a non-zero 'published'
                $object->setAttribute( 'published', (int)$spec['published'] );
            }
            $object->store();

            $newId = (int)$object->attribute( 'id' );
            if ( $objectId !== null && $newId !== $objectId )
            {
                throw new RuntimeException( "Object was stored as {$newId} instead of {$objectId}." );
            }
            if ( $preserve )
            {
                $this->context->allocator()->touch( 'ezcontentobject' );
            }

            $this->assignStates( $object, isset( $spec['states'] ) ? $spec['states'] : array() );
            $object->setName( 'dataset import', false, $language );

            $version = $object->createInitialVersion( $ownerId, $language );
            $version->setAttribute( 'status', eZContentObjectVersion::STATUS_DRAFT );
            $version->store();

            foreach ( $class->fetchAttributes() as $classAttribute )
            {
                $classAttribute->instantiate( $newId, $language );
            }

            $languages = isset( $spec['attributes'] ) ? array_keys( $spec['attributes'] ) : array();
            foreach ( $languages as $extra )
            {
                if ( $extra !== $language )
                {
                    $this->addTranslation( $version, $language, $extra );
                }
            }

            $rejected = 0;
            foreach ( isset( $spec['attributes'] ) ? $spec['attributes'] : array() as $lang => $values )
            {
                $rejected += $this->fillAttributes( $object, $version, $class, $lang, $values );
            }

            $nodeIds = array();
            $parentPaths = array();
            foreach ( $nodes as $node )
            {
                if ( $preserve )
                {
                    $nodeIds[] = $this->preCreateNode( $newId, $node, $parentPaths );
                }
                $this->createAssignment( $newId, $node, $preserve );
            }
            if ( $preserve )
            {
                $this->context->allocator()->touch( 'ezcontentobject_tree' );
                $records[] = array( 'object', $newId, $newId, $remoteId );
                foreach ( $nodes as $node )
                {
                    $records[] = array( 'node', (int)$node['node_id'], (int)$node['node_id'],
                                        isset( $node['remote_id'] ) ? (string)$node['remote_id'] : '' );
                }
            }
            elseif ( isset( $spec['id'] ) )
            {
                $records[] = array( 'object', (int)$spec['id'], $newId, $remoteId );
            }

            if ( $db->commit() === false )
            {
                throw new RuntimeException( 'The database refused the transaction.' );
            }
        }
        catch ( Throwable $e )
        {
            expMcpDatasetImportGuard::rollbackTo( $db, $level );
            throw $e instanceof RuntimeException ? $e : new RuntimeException( $e->getMessage(), 0, $e );
        }
        foreach ( $records as $record )
        {
            $this->context->allocator()->record( $record[0], $record[1], $record[2], $record[3] );
        }

        eZContentObject::clearCache( array( $newId ) );
        $this->context->count( 'objects_created' );

        return array(
            'object_id' => $newId,
            'version'   => 1,
            'node_ids'  => $nodeIds,
            'rejected'  => $rejected,
        );
    }

    /**
     * @return eZContentClass
     */
    private function fetchClass( array $spec )
    {
        $class = null;
        if ( isset( $spec['class_identifier'] ) )
        {
            $class = eZContentClass::fetchByIdentifier( (string)$spec['class_identifier'] );
        }
        elseif ( isset( $spec['class_id'] ) )
        {
            $class = eZContentClass::fetch( (int)$spec['class_id'] );
        }
        if ( !$class instanceof eZContentClass )
        {
            throw new RuntimeException( 'The class of the object does not exist in the target.' );
        }
        return $class;
    }

    private function assertObjectFree( $objectId, $remoteId )
    {
        $row = eZContentObject::fetch( $objectId, false );
        if ( $row )
        {
            throw new RuntimeException( "Object id {$objectId} is taken in the target; refusing to overwrite it." );
        }
        if ( $remoteId !== '' )
        {
            $other = eZContentObject::fetchByRemoteID( $remoteId, false );
            if ( $other )
            {
                throw new RuntimeException( "The remote_id of object {$objectId} belongs to object {$other['id']} in the target." );
            }
        }
    }

    private function assertNodeFree( $nodeId, $remoteId )
    {
        if ( $nodeId <= 0 )
        {
            throw new RuntimeException( 'Preserve mode needs a node_id for every node.' );
        }
        if ( self::nodeRow( $nodeId ) )
        {
            throw new RuntimeException( "Node id {$nodeId} is taken in the target; refusing to overwrite it." );
        }
        if ( $remoteId !== '' && eZContentObjectTreeNode::fetchByRemoteID( $remoteId, false ) )
        {
            throw new RuntimeException( "The remote_id of node {$nodeId} is used by another node in the target." );
        }
    }

    /**
     * Default state of every group first (assignState() only updates an
     * existing link), then the package states.
     */
    private function assignStates( eZContentObject $object, array $stateIds )
    {
        $object->assignDefaultStates();
        foreach ( $stateIds as $stateId )
        {
            $state = eZContentObjectState::fetchById( (int)$stateId );
            if ( !$state instanceof eZContentObjectState )
            {
                $this->context->warn( 'state-missing', 'A state of the object does not exist in the target; the default state was kept.',
                                      array( 'object_id' => (int)$object->attribute( 'id' ), 'state_id' => (int)$stateId ) );
                continue;
            }
            $object->assignState( $state );
        }
    }

    private function addTranslation( eZContentObjectVersion $version, $fromLanguage, $toLanguage )
    {
        if ( !eZContentLanguage::fetchByLocale( $toLanguage ) instanceof eZContentLanguage )
        {
            throw new RuntimeException( "Language {$toLanguage} does not exist in the target." );
        }
        foreach ( $version->contentObjectAttributes( $fromLanguage ) as $attribute )
        {
            $translated = $attribute->translateTo( $toLanguage );
            $translated->sync();
        }
    }

    /**
     * @return int number of rejected values
     */
    private function fillAttributes( eZContentObject $object, eZContentObjectVersion $version, eZContentClass $class, $language, array $values )
    {
        $rejected = 0;
        $objectId = (int)$object->attribute( 'id' );
        $byIdentifier = array();
        foreach ( $version->contentObjectAttributes( $language ) as $attribute )
        {
            $byIdentifier[$attribute->attribute( 'contentclass_attribute_identifier' )] = $attribute;
        }

        foreach ( $values as $identifier => $value )
        {
            if ( !isset( $byIdentifier[$identifier] ) )
            {
                $this->context->warn( 'attribute-missing', 'The package has a value for an attribute the target class lacks.',
                                      array( 'object_id' => $objectId, 'class' => $class->attribute( 'identifier' ),
                                             'attribute' => (string)$identifier ) );
                continue;
            }
            list( $serialized, $string, $dropped ) = $this->unpackValue( $value );
            if ( $dropped )
            {
                continue;
            }
            $attribute = $byIdentifier[$identifier];
            $hadValue  = ( $serialized !== null && $serialized !== '' ) || ( $string !== null && $string !== '' );
            if ( !$hadValue )
            {
                continue;
            }
            if ( expMcpDatasetImportGuard::isDeniedDatatype( (string)$attribute->attribute( 'data_type_string' ) ) )
            {
                throw new RuntimeException( "The value of {$identifier} is of a datatype an import never writes." );
            }

            $ok = true;
            if ( $serialized !== null && $serialized !== '' )
            {
                $node = $this->attributeNode( $serialized );
                if ( $node === null )
                {
                    $ok = false;
                }
                else
                {
                    // A datatype that does not find its element in the DOM
                    // leaves the stored value alone, i.e. the class default
                    // ("Folder" for a folder name), and hasContent() would
                    // then report a value that was never imported. Start
                    // from nothing so a missed value shows up as rejected.
                    $attribute->setAttribute( 'data_text', null );
                    $attribute->setAttribute( 'data_int', null );
                    $attribute->setAttribute( 'data_float', null );
                    $package = $this->context->package();
                    $staged  = self::useValueFiles( $package, $value );
                    $attribute->unserialize( $package, $node );
                    if ( $staged )
                    {
                        $package->clearStaged();
                    }
                }
            }
            else
            {
                $ok = ( $attribute->fromString( $string ) !== false );
            }
            $attribute->store();

            if ( !$ok || !$attribute->hasContent() )
            {
                $rejected++;
                $this->context->rejectValue( $objectId, $class->attribute( 'identifier' ), $identifier,
                                             $ok ? 'empty after import' : 'value could not be read' );
            }
        }
        return $rejected;
    }

    /**
     * Points the package shim at the files of one value (file key => package
     * path, plus the name the datatype should see, see
     * expMcpDatasetPackageShim::setValueFiles()). A value without files
     * leaves the map of the object in place.
     *
     * @param object|null $package the import package shim
     * @param mixed $value the package value
     * @return bool whether the map was set for this value (call clearStaged() afterwards)
     */
    public static function useValueFiles( $package, $value )
    {
        if ( !is_object( $package ) || !method_exists( $package, 'setValueFiles' ) )
        {
            return false;
        }
        $files = is_array( $value ) && isset( $value['files'] ) && is_array( $value['files'] ) ? $value['files'] : array();
        if ( !$files )
        {
            return false;
        }
        $package->setValueFiles( $files );

        return true;
    }

    /**
     * @return array( serialized|null, string|null, dropped bool )
     */
    private function unpackValue( $value )
    {
        if ( is_object( $value ) )
        {
            $dropped = method_exists( $value, 'isDropped' ) && $value->isDropped();
            return array(
                method_exists( $value, 'serialized' ) ? $value->serialized() : null,
                method_exists( $value, 'string' ) ? $value->string() : null,
                $dropped,
            );
        }
        if ( is_array( $value ) )
        {
            return array(
                isset( $value['serialized'] ) ? (string)$value['serialized'] : null,
                isset( $value['string'] ) ? (string)$value['string'] : null,
                !empty( $value['dropped'] ),
            );
        }
        return array( null, $value === null ? null : (string)$value, false );
    }

    /**
     * @return DOMElement|null the ezobject:attribute element
     */
    private function attributeNode( $xml )
    {
        $dom      = new DOMDocument( '1.0', 'utf-8' );
        $previous = libxml_use_internal_errors( true );
        $loaded   = $dom->loadXML( $xml, LIBXML_NONET );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        return ( $loaded && $dom->documentElement ) ? $dom->documentElement : null;
    }

    /**
     * Writes the node row with its final id and path before publishing.
     *
     * @param array $parentPaths cache node id => array( path_string, depth, is_invisible )
     * @return int node id
     */
    private function preCreateNode( $objectId, array $node, array &$parentPaths )
    {
        $nodeId   = (int)$node['node_id'];
        $parentId = (int)$node['parent_node_id'];
        if ( !isset( $parentPaths[$parentId] ) )
        {
            $parent = self::nodeRow( $parentId );
            if ( !$parent )
            {
                throw new RuntimeException( "Parent node {$parentId} of node {$nodeId} does not exist in the target." );
            }
            $parentPaths[$parentId] = array( $parent['path_string'], (int)$parent['depth'], (int)$parent['is_invisible'] );
        }
        list( $parentPath, $parentDepth, $parentInvisible ) = $parentPaths[$parentId];

        $hidden = !empty( $node['is_hidden'] );
        $row = eZContentObjectTreeNode::create( $parentId, $objectId, 1,
                                                isset( $node['sort_field'] ) ? (int)$node['sort_field'] : 1,
                                                isset( $node['sort_order'] ) ? (int)$node['sort_order'] : 1 );
        $row->setAttribute( 'node_id', $nodeId );
        $row->setAttribute( 'main_node_id', $nodeId ); // publishNode() sets the final value
        $row->setAttribute( 'depth', $parentDepth + 1 );
        $row->setAttribute( 'path_string', $parentPath . $nodeId . '/' );
        $row->setAttribute( 'priority', isset( $node['priority'] ) ? (int)$node['priority'] : 0 );
        $row->setAttribute( 'is_hidden', $hidden ? 1 : 0 );
        $row->setAttribute( 'is_invisible', ( $hidden || $parentInvisible ) ? 1 : 0 );
        $row->setAttribute( 'contentobject_is_published', 0 );
        if ( isset( $node['remote_id'] ) && $node['remote_id'] !== '' )
        {
            $row->setAttribute( 'remote_id', (string)$node['remote_id'] );
        }
        $row->store();

        if ( (int)$row->attribute( 'node_id' ) !== $nodeId )
        {
            throw new RuntimeException( "Node was stored as {$row->attribute( 'node_id' )} instead of {$nodeId}." );
        }
        return $nodeId;
    }

    /**
     * The raw tree row, without the object join eZContentObjectTreeNode::fetch()
     * makes (a row whose object is missing still counts as taken).
     *
     * @return array|null
     */
    private static function nodeRow( $nodeId )
    {
        $row = eZPersistentObject::fetchObject( eZContentObjectTreeNode::definition(), null,
                                                array( 'node_id' => (int)$nodeId ), false );
        return is_array( $row ) ? $row : null;
    }

    private function createAssignment( $objectId, array $node, $preserve )
    {
        $assignment = eZNodeAssignment::create( array(
            'contentobject_id'      => $objectId,
            'contentobject_version' => 1,
            'parent_node'           => (int)$node['parent_node_id'],
            'is_main'               => !empty( $node['is_main'] ) ? 1 : 0,
            'sort_field'            => isset( $node['sort_field'] ) ? (int)$node['sort_field'] : 1,
            'sort_order'            => isset( $node['sort_order'] ) ? (int)$node['sort_order'] : 1,
            'priority'              => isset( $node['priority'] ) ? (int)$node['priority'] : 0,
            'is_hidden'             => !empty( $node['is_hidden'] ) ? 1 : 0,
            'parent_remote_id'      => isset( $node['remote_id'] ) ? (string)$node['remote_id'] : '',
            'op_code'               => eZNodeAssignment::OP_CODE_CREATE,
        ) );
        if ( !$assignment instanceof eZNodeAssignment )
        {
            throw new RuntimeException( 'Could not create the node assignment.' );
        }
        $assignment->store();
    }
}
