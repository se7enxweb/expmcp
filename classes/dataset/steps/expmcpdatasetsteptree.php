<?php
/**
 * Import step 3: the node tree, top-down. Every object is created with its
 * ids (preserve) or kernel ids (remap), its attributes filled (unserialize,
 * else fromString), its files attached through the package shim, and then
 * published by expMcpDatasetPublisher (no triggers, no notifications, no
 * search, no view cache).
 *
 * Package files:
 *
 *   nodes.jsonl        one node per line in path order: {"node_id", "parent_node_id",
 *                      "contentobject_id", "remote_id", "is_main" (or "main_node_id"),
 *                      "priority", "sort_field", "sort_order", "is_hidden"}
 *   objects/<id>.json  {"id", "remote_id", "class_identifier" (or "class_id"), "section_id",
 *                      "initial_language", "always_available", "published", "modified",
 *                      "states": [state ids],
 *                      "attributes": {"<locale>": {"<identifier>": {"serialized": "<ezobject:attribute ...>",
 *                                                  "string": "...", "files": {"<key>": "files/<sha1>.<ext>"},
 *                                                  "dropped": false}}}}
 *
 * Order and locations. Nodes come in path order, so a parent is always
 * handled before its children. An object is created when its MAIN node is
 * reached, together with every further location whose parent already
 * exists; a location whose parent comes later in the file is added when it
 * is reached (as eZContentObject::addLocation() does it, with the package
 * node id in preserve mode). A node whose parent is neither in the target
 * nor in the package is dropped with a warning, never re-parented.
 *
 * Relation attributes (ezobjectrelation, ezobjectrelationlist) are NOT set
 * here: their targets may not exist yet. Step 4 sets and resolves them.
 * XML text is set here; its links and embeds are resolved in step 4.
 *
 * Idempotent: a node or object that exists in the target (same id and
 * remote_id in preserve, same remote_id in remap) is not created again; the
 * object's attributes are written again (update), or left alone with
 * SkipExisting. An object that exists as an unpublished draft (an earlier
 * call stopped between create and publish) is published.
 *
 * Resumable: the byte offset in nodes.jsonl after the last node handled is
 * kept in the step state ('tree_cursor'); the step stops when the budget
 * runs out and continues there on the next call.
 *
 * Never written: objects of a user class (an ezuser attribute; neither
 * created nor updated, also not a kernel default such as the
 * administrator), values of denied datatypes
 * (expMcpDatasetImportGuard::deniedDatatypes()), and an object file whose
 * id is not the one the node names.
 */
class expMcpDatasetStepTree extends expMcpDatasetStepBase
{
    const STEP = 3;

    /** Datatypes set in step 4, because they name other objects. */
    const DEFERRED_DATATYPES = array( 'ezobjectrelation', 'ezobjectrelationlist' );

    /** @var array object id => list of node rows (without path) */
    private $index = array();

    /** @var array package node id => true */
    private $packageNodes = array();

    /** @var array class identifier => array( attribute identifier => datatype ) */
    private $classDatatypes = array();

    /** @var array object ids handled in this call */
    private $handled = array();

    /** @var expMcpDatasetObjectFactory|null */
    private $factory = null;

    /** @var expMcpDatasetPublisher|null */
    private $publisher = null;

    public function run( expMcpDatasetImportContext $context, $budgetSeconds = null )
    {
        $result   = new expMcpDatasetStepResult( self::STEP, 'tree', $context );
        $deadline = $this->env->deadline( $budgetSeconds );
        $this->factory   = new expMcpDatasetObjectFactory( $context );
        $this->publisher = new expMcpDatasetPublisher( $context );
        $this->buildIndex();

        $offset = (int)$this->env->get( 'tree_cursor', 0 );
        $count  = 0;
        foreach ( $this->env->package()->nodes( $offset ) as $item )
        {
            $this->handleNode( $context, $result, $item['node'] );
            $this->env->set( 'tree_cursor', $item['next'] );
            if ( ++$count % 100 === 0 )
            {
                eZContentObject::clearCache();
            }
            if ( $this->env->expired( $deadline ) )
            {
                $result->interrupt( $item['next'] );
                return $result->toArray();
            }
        }
        $this->env->set( 'tree_cursor', null );
        eZContentObject::clearCache();
        return $result->toArray();
    }

    // ----- pure helpers (no kernel) -----

    /**
     * @return bool whether a node line is the object's main location
     */
    public static function isMain( array $node )
    {
        if ( array_key_exists( 'is_main', $node ) )
        {
            return (bool)$node['is_main'];
        }
        return isset( $node['main_node_id'] ) && (int)$node['main_node_id'] === (int)$node['node_id'];
    }

    /**
     * Splits the attribute values of an object into those set now and those
     * set in step 4.
     *
     * @param array $attributes locale => identifier => value
     * @param array $datatypes identifier => datatype of the target class
     * @return array( immediate, deferred ), both locale => identifier => value
     */
    public static function splitAttributes( array $attributes, array $datatypes )
    {
        $immediate = array();
        $deferred  = array();
        foreach ( $attributes as $locale => $values )
        {
            $immediate[$locale] = array();
            foreach ( (array)$values as $identifier => $value )
            {
                $datatype = isset( $datatypes[$identifier] ) ? $datatypes[$identifier]
                          : ( is_array( $value ) && isset( $value['datatype'] ) ? (string)$value['datatype'] : '' );
                if ( in_array( $datatype, self::DEFERRED_DATATYPES, true ) )
                {
                    $deferred[$locale][$identifier] = $value;
                }
                else
                {
                    $immediate[$locale][$identifier] = $value;
                }
            }
        }
        return array( $immediate, $deferred );
    }

    /**
     * The file key => package path map of every value of an object.
     *
     * @return array
     */
    public static function fileMap( array $attributes )
    {
        $map = array();
        foreach ( $attributes as $values )
        {
            foreach ( (array)$values as $value )
            {
                if ( is_array( $value ) && isset( $value['files'] ) && is_array( $value['files'] ) )
                {
                    foreach ( $value['files'] as $key => $path )
                    {
                        $map[(string)$key] = is_array( $path ) ? (string)( isset( $path['package_path'] ) ? $path['package_path'] : '' ) : (string)$path;
                    }
                }
            }
        }
        return $map;
    }

    /**
     * The expMcpDatasetObjectFactory spec of an object.
     *
     * @param array $object objects/<id>.json
     * @param array $nodes node specs with TARGET parent ids
     * @param int $sectionId target section id
     * @param int[] $stateIds target state ids
     * @param array $attributes the values to set now (locale => identifier => value)
     */
    public static function buildSpec( array $object, array $nodes, $sectionId, array $stateIds, array $attributes )
    {
        $spec = array(
            'id'               => isset( $object['id'] ) ? (int)$object['id'] : 0,
            'remote_id'        => isset( $object['remote_id'] ) ? (string)$object['remote_id'] : '',
            'section_id'       => (int)$sectionId,
            'initial_language' => isset( $object['initial_language'] ) ? (string)$object['initial_language'] : '',
            'states'           => array_values( array_map( 'intval', $stateIds ) ),
            'attributes'       => $attributes,
            'nodes'            => array_values( $nodes ),
        );
        if ( isset( $object['class_identifier'] ) && $object['class_identifier'] !== '' )
        {
            $spec['class_identifier'] = (string)$object['class_identifier'];
        }
        elseif ( isset( $object['class_id'] ) )
        {
            $spec['class_id'] = (int)$object['class_id'];
        }
        if ( array_key_exists( 'always_available', $object ) )
        {
            $spec['always_available'] = (bool)$object['always_available'];
        }
        foreach ( array( 'published', 'modified' ) as $field )
        {
            if ( !empty( $object[$field] ) )
            {
                $spec[$field] = (int)$object[$field];
            }
        }
        if ( $spec['initial_language'] === '' && isset( $object['attributes'] ) && is_array( $object['attributes'] ) && $object['attributes'] )
        {
            $locales = array_keys( $object['attributes'] );
            $spec['initial_language'] = (string)$locales[0];
        }
        return $spec;
    }

    /**
     * A node spec for the factory from a package node line.
     */
    public static function nodeSpec( array $node, $parentId )
    {
        return array(
            'node_id'        => (int)$node['node_id'],
            'parent_node_id' => (int)$parentId,
            'remote_id'      => isset( $node['remote_id'] ) ? (string)$node['remote_id'] : '',
            'is_main'        => self::isMain( $node ),
            'priority'       => isset( $node['priority'] ) ? (int)$node['priority'] : 0,
            'sort_field'     => isset( $node['sort_field'] ) ? (int)$node['sort_field'] : 1,
            'sort_order'     => isset( $node['sort_order'] ) ? (int)$node['sort_order'] : 1,
            'is_hidden'      => !empty( $node['is_hidden'] ),
        );
    }

    /**
     * Whether a target node that matched a package node (by id or remote_id)
     * holds a different object than the package names for it.
     *
     * @param array $node package node line
     * @param array $object objects/<id>.json
     * @param int $targetNodeObjectId contentobject_id of the target node
     * @param int|null $expectedObjectId the target object the package object corresponds to, null when it has none
     * @return array|null the ids concerned (never values), null when they agree
     */
    public static function nodeObjectMismatch( array $node, array $object, $targetNodeObjectId, ?int $expectedObjectId )
    {
        if ( $expectedObjectId !== null && (int)$targetNodeObjectId === $expectedObjectId )
        {
            return null;
        }
        return array(
            'node_id'           => isset( $node['node_id'] ) ? (int)$node['node_id'] : 0,
            'package_object_id' => isset( $object['id'] ) ? (int)$object['id'] : 0,
            'remote_id'         => isset( $object['remote_id'] ) ? (string)$object['remote_id'] : '',
            'target_object_id'  => (int)$targetNodeObjectId,
        );
    }

    // ----- attribute writing (shared with step 4) -----

    /**
     * Writes one package value into an object attribute: the serialized
     * element through unserialize(), else the string through fromString().
     * A value that was not empty and leaves the attribute without content is
     * reported as rejected. Nothing is ever silently empty.
     *
     * A file value whose files the attribute already stores (same bytes,
     * same name) is left alone: writing it again would make the datatype
     * store a second copy (a new image serial number, a new binary file
     * name) and leave the first one behind, so a repeated import would grow
     * the storage.
     *
     * A value for an attribute of a denied datatype is never written; it is
     * reported as rejected.
     *
     * @return string 'set', 'empty' (nothing to set), 'dropped', 'unchanged' or 'rejected'
     */
    public static function applyValue( expMcpDatasetImportContext $context, eZContentObjectAttribute $attribute, $value,
                                       $objectId, $classIdentifier )
    {
        list( $serialized, $string, $dropped ) = self::unpackValue( $value );
        $identifier = (string)$attribute->attribute( 'contentclass_attribute_identifier' );
        if ( $dropped )
        {
            return 'dropped';
        }
        if ( expMcpDatasetImportGuard::isDeniedDatatype( (string)$attribute->attribute( 'data_type_string' ) ) )
        {
            $context->rejectValue( $objectId, $classIdentifier, $identifier, 'datatype is never imported' );
            return 'rejected';
        }
        if ( is_array( $value ) && !empty( $value['files'] ) && is_array( $value['files'] )
             && self::filesAlreadyStored( $value['files'], self::storedFiles( $attribute ) ) )
        {
            return 'unchanged';
        }
        if ( ( $serialized === null || $serialized === '' ) && ( $string === null || $string === '' ) )
        {
            return 'empty';
        }
        $ok = true;
        if ( $serialized !== null && $serialized !== '' )
        {
            $node = self::attributeNode( $serialized );
            if ( $node === null )
            {
                $ok = false;
            }
            else
            {
                $package = $context->package();
                $staged  = expMcpDatasetObjectFactory::useValueFiles( $package, $value );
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
            $context->rejectValue( $objectId, $classIdentifier, $identifier, $ok ? 'empty after import' : 'value could not be read' );
            return 'rejected';
        }
        return 'set';
    }

    /**
     * Whether every file of a package value is among the stored files.
     *
     * @param array $files  the value's `files`: key => array( 'sha1', 'name', ... )
     * @param array $stored list of array( 'sha1' => ..., 'name' => ... ) (storedFiles())
     * @return bool false when a file lacks sha1 or name, or nothing is stored
     */
    public static function filesAlreadyStored( array $files, array $stored )
    {
        if ( !$files || !$stored )
        {
            return false;
        }
        foreach ( $files as $file )
        {
            if ( !is_array( $file ) || empty( $file['sha1'] ) || !isset( $file['name'] ) )
            {
                return false;
            }
            $found = false;
            foreach ( $stored as $have )
            {
                if ( $have['sha1'] === (string)$file['sha1'] && $have['name'] === (string)$file['name'] )
                {
                    $found = true;
                    break;
                }
            }
            if ( !$found )
            {
                return false;
            }
        }
        return true;
    }

    /**
     * The files an image, binary file or media attribute stores now.
     *
     * @return array list of array( 'sha1', 'name' ); empty for other datatypes or no file
     */
    private static function storedFiles( eZContentObjectAttribute $attribute )
    {
        $datatype = (string)$attribute->attribute( 'data_type_string' );
        $path = null;
        $name = null;
        if ( $datatype === 'ezimage' )
        {
            $content  = $attribute->attribute( 'has_content' ) ? $attribute->content() : null;
            $original = is_object( $content ) ? $content->attribute( 'original' ) : null;
            if ( is_array( $original ) && !empty( $original['url'] ) )
            {
                $path = (string)$original['url'];
                $name = isset( $original['original_filename'] ) ? (string)$original['original_filename'] : '';
            }
        }
        elseif ( $datatype === 'ezbinaryfile' || $datatype === 'ezmedia' )
        {
            $content = $attribute->attribute( 'has_content' ) ? $attribute->content() : null;
            if ( is_object( $content ) )
            {
                $path = (string)$content->attribute( 'filepath' );
                $name = (string)$content->attribute( 'original_filename' );
            }
        }
        if ( $path === null || $path === '' )
        {
            return array();
        }
        $file = eZClusterFileHandler::instance( $path );
        if ( !$file->exists() )
        {
            return array();
        }
        $contents = $file->fetchContents();
        return is_string( $contents ) ? array( array( 'sha1' => sha1( $contents ), 'name' => $name ) ) : array();
    }

    /**
     * @return array( serialized|null, string|null, dropped )
     */
    public static function unpackValue( $value )
    {
        if ( is_object( $value ) )
        {
            return array(
                method_exists( $value, 'serialized' ) ? $value->serialized() : null,
                method_exists( $value, 'string' ) ? $value->string() : null,
                method_exists( $value, 'isDropped' ) && $value->isDropped(),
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
    public static function attributeNode( $xml )
    {
        $dom      = new DOMDocument( '1.0', 'utf-8' );
        $previous = libxml_use_internal_errors( true );
        $loaded   = $dom->loadXML( (string)$xml, LIBXML_NONET );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        return ( $loaded && $dom->documentElement ) ? $dom->documentElement : null;
    }

    /**
     * Recomputes the object name per language from the class pattern.
     *
     * @return bool whether a name changed
     */
    public static function refreshNames( eZContentObject $object )
    {
        $class   = $object->contentClass();
        $version = (int)$object->attribute( 'current_version' );
        $changed = false;
        foreach ( $object->availableLanguages() as $locale )
        {
            $name = $class->contentObjectName( $object, $version, $locale );
            if ( $name !== false && $name !== null && $name !== $object->name( $version, $locale ) )
            {
                $object->setName( $name, $version, $locale );
                $changed = true;
            }
        }
        if ( $changed )
        {
            $object->store();
        }
        return $changed;
    }

    // ----- the walk -----

    private function buildIndex()
    {
        $this->index = array();
        $this->packageNodes = array();
        foreach ( $this->env->package()->nodes() as $item )
        {
            $node = $item['node'];
            if ( !isset( $node['node_id'] ) )
            {
                continue;
            }
            $this->packageNodes[(int)$node['node_id']] = true;
            $objectId = isset( $node['contentobject_id'] ) ? (int)$node['contentobject_id'] : 0;
            if ( $objectId > 0 )
            {
                unset( $node['path_string'], $node['path_identification_string'] );
                $this->index[$objectId][] = $node;
            }
        }
    }

    private function handleNode( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result, array $node )
    {
        $nodeId   = isset( $node['node_id'] ) ? (int)$node['node_id'] : 0;
        $objectId = isset( $node['contentobject_id'] ) ? (int)$node['contentobject_id'] : 0;
        if ( $nodeId <= 0 || $objectId <= 0 )
        {
            $result->count( 'nodes_without_object' );
            return;
        }
        $object = $this->env->package()->object( $objectId );
        if ( !is_array( $object ) )
        {
            $result->warn( 'object-missing', 'A node names an object the package does not carry; the node was skipped.',
                           array( 'node_id' => $nodeId, 'object_id' => $objectId ) );
            return;
        }
        if ( !isset( $object['id'] ) || (int)$object['id'] !== $objectId || ( isset( $object['attributes'] ) && !is_array( $object['attributes'] ) ) )
        {
            $result->warn( 'object-invalid', 'The object file does not carry the id of its name, or its attributes are not an object; the node was skipped.',
                           array( 'node_id' => $nodeId, 'object_id' => $objectId ) );
            $result->count( 'objects_refused' );
            return;
        }

        $targetNode = $this->findTargetNode( $context, $result, $node );
        if ( $targetNode === false )
        {
            return; // refused, warned
        }
        $targetObject = $this->findTargetObject( $context, $result, $object );
        if ( $targetObject === false )
        {
            return;
        }

        if ( $targetNode !== null )
        {
            $mismatch = self::nodeObjectMismatch( $node, $object,
                                                  isset( $targetNode['contentobject_id'] ) ? (int)$targetNode['contentobject_id'] : 0,
                                                  $targetObject !== null ? (int)$targetObject['id'] : ( $context->isPreserve() ? $objectId : null ) );
            if ( $mismatch !== null )
            {
                // The node is kept as it is and never re-pointed: the target node holds another object.
                $result->warn( 'node-object-mismatch', 'The node matches a target node that holds a different object than the package says; the node was kept as it is.',
                               $mismatch );
                $result->count( 'nodes_object_mismatch' );
            }
            $context->allocator()->record( 'node', $nodeId, (int)$targetNode['node_id'], (string)$targetNode['remote_id'] );
            $result->count( 'nodes_existing' );
            if ( $targetObject !== null && self::isMain( $node ) && !isset( $this->handled[$objectId] ) )
            {
                $this->handled[$objectId] = true;
                $this->updateExisting( $context, $result, $object, (int)$targetObject['id'] );
            }
            return;
        }

        if ( $targetObject !== null )
        {
            $this->addLocation( $context, $result, $node, (int)$targetObject['id'] );
            return;
        }
        if ( !self::isMain( $node ) )
        {
            return; // created with its main node
        }
        $this->createObject( $context, $result, $object, $node );
    }

    /**
     * @return array|null|false the target node row, null when absent, false when refused
     */
    private function findTargetNode( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result, array $node )
    {
        $def      = eZContentObjectTreeNode::definition();
        $nodeId   = (int)$node['node_id'];
        $remoteId = isset( $node['remote_id'] ) ? (string)$node['remote_id'] : '';
        if ( $context->isPreserve() )
        {
            $row = self::rawRow( $def, array( 'node_id' => $nodeId ) );
            if ( $row && $remoteId !== '' && (string)$row['remote_id'] !== $remoteId )
            {
                $result->warn( 'node-id-taken', 'The node id is used by another node in the target; nothing written.',
                               array( 'node_id' => $nodeId ) );
                return false;
            }
            return $row;
        }
        $mapped = $context->allocator()->newId( 'node', $nodeId );
        if ( $mapped !== null )
        {
            return self::rawRow( $def, array( 'node_id' => $mapped ) );
        }
        return $remoteId !== '' ? self::rawRow( $def, array( 'remote_id' => $remoteId ) ) : null;
    }

    /**
     * @return array|null|false the target object row, null when absent, false when refused
     */
    private function findTargetObject( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result, array $object )
    {
        $def      = eZContentObject::definition();
        $id       = (int)$object['id'];
        $remoteId = isset( $object['remote_id'] ) ? (string)$object['remote_id'] : '';
        if ( $context->isPreserve() )
        {
            $row = self::rawRow( $def, array( 'id' => $id ) );
            if ( $row && $remoteId !== '' && (string)$row['remote_id'] !== $remoteId )
            {
                $result->warn( 'object-id-taken', 'The object id is used by another object in the target; nothing written.',
                               array( 'object_id' => $id ) );
                return false;
            }
            if ( !$row && $remoteId !== '' && self::rawRow( $def, array( 'remote_id' => $remoteId ) ) )
            {
                $result->warn( 'object-remote-id-taken', 'The object remote_id is used under another id in the target; nothing written.',
                               array( 'object_id' => $id ) );
                return false;
            }
            return $row;
        }
        $mapped = $context->allocator()->newId( 'object', $id );
        if ( $mapped !== null )
        {
            return self::rawRow( $def, array( 'id' => $mapped ) );
        }
        return $remoteId !== '' ? self::rawRow( $def, array( 'remote_id' => $remoteId ) ) : null;
    }

    /**
     * The target id of a parent node, or null when it exists nowhere.
     */
    private function resolveParent( expMcpDatasetImportContext $context, $parentId )
    {
        $parentId = (int)$parentId;
        if ( $parentId <= 0 )
        {
            return null;
        }
        $target = self::targetIdOf( $context, 'node', $parentId, isset( $this->packageNodes[$parentId] ) );
        if ( $target === null )
        {
            return null;
        }
        return self::rawRow( eZContentObjectTreeNode::definition(), array( 'node_id' => $target ) ) ? $target : null;
    }

    private function createObject( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result, array $object, array $mainNode )
    {
        $objectId = (int)$object['id'];
        $this->handled[$objectId] = true;

        $mainParent = $this->resolveParent( $context, isset( $mainNode['parent_node_id'] ) ? $mainNode['parent_node_id'] : 0 );
        if ( $mainParent === null )
        {
            $result->warn( 'node-parent-missing', 'The parent of the main node exists neither in the target nor in the package; the object was skipped.',
                           array( 'object_id' => $objectId, 'node_id' => (int)$mainNode['node_id'] ) );
            $result->count( 'objects_skipped' );
            return;
        }

        $nodes = array( self::nodeSpec( $mainNode, $mainParent ) );
        foreach ( isset( $this->index[$objectId] ) ? $this->index[$objectId] : array() as $other )
        {
            if ( (int)$other['node_id'] === (int)$mainNode['node_id'] || self::isMain( $other ) )
            {
                continue;
            }
            $parent = $this->resolveParent( $context, isset( $other['parent_node_id'] ) ? $other['parent_node_id'] : 0 );
            if ( $parent !== null )
            {
                $nodes[] = self::nodeSpec( $other, $parent );
            }
        }

        $classIdentifier = $this->classIdentifier( $context, $object );
        if ( $classIdentifier === '' )
        {
            $result->warn( 'class-missing', 'The class of the object does not exist in the target; the object was skipped.',
                           array( 'object_id' => $objectId ) );
            $result->count( 'objects_skipped' );
            return;
        }
        if ( $this->isAccountClassIdentifier( $classIdentifier ) )
        {
            $result->warn( 'object-account-class', 'The object is of a class with a denied datatype (a user class: accounts are never imported, test users come from step 6).',
                           array( 'object_id' => $objectId, 'class' => $classIdentifier ) );
            $result->count( 'objects_refused' );
            return;
        }
        $object['class_identifier'] = $classIdentifier;
        $datatypes = $this->datatypesOf( $classIdentifier );
        list( $immediate, $deferred ) = self::splitAttributes( isset( $object['attributes'] ) ? (array)$object['attributes'] : array(), $datatypes );

        $sectionId = self::targetIdOf( $context, 'section', isset( $object['section_id'] ) ? $object['section_id'] : 1, false );
        $states = array();
        foreach ( isset( $object['states'] ) ? (array)$object['states'] : array() as $stateId )
        {
            $states[] = self::targetIdOf( $context, 'state', $stateId, false );
        }
        $spec = self::buildSpec( $object, $nodes, $sectionId, $states, $immediate );

        $this->prepareFiles( $context, $object );
        try
        {
            $created = $this->factory->create( $spec );
        }
        catch ( Throwable $e )
        {
            $result->warn( 'object-failed', 'The object could not be created; nothing of it was written.',
                           array( 'object_id' => $objectId, 'error' => substr( $e->getMessage(), 0, 200 ) ) );
            $result->count( 'objects_failed' );
            return;
        }
        $result->count( 'objects_created' );
        $result->count( 'values_rejected', (int)$created['rejected'] );
        if ( $deferred )
        {
            $result->count( 'values_deferred', array_sum( array_map( 'count', $deferred ) ) );
        }

        $this->publish( $context, $result, (int)$created['object_id'], $object, $nodes );
    }

    private function publish( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result, $targetId, array $object, array $nodes )
    {
        try
        {
            $published = $this->publisher->publish( $targetId, 1, array(
                'published' => isset( $object['published'] ) ? (int)$object['published'] : 0,
                'modified'  => isset( $object['modified'] ) ? (int)$object['modified'] : 0,
            ) );
        }
        catch ( Throwable $e )
        {
            $result->warn( 'publish-failed', 'The object was created but could not be published; the next run publishes it again.',
                           array( 'object_id' => (int)$object['id'], 'error' => substr( $e->getMessage(), 0, 200 ) ) );
            $result->count( 'objects_unpublished' );
            return;
        }
        $result->count( 'objects_published' );
        $result->count( 'nodes_created', count( $nodes ) );

        if ( !$context->isPreserve() )
        {
            $this->recordRemappedNodes( $context, $result, $targetId, $nodes, (int)$published['main_node_id'] );
        }
    }

    /**
     * Remap: the kernel allocated the node ids; find each package node again
     * (main node, then by remote_id, then by parent) and record it.
     */
    private function recordRemappedNodes( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result, $objectId, array $nodes, $mainNodeId )
    {
        $rows = eZPersistentObject::fetchObjectList( eZContentObjectTreeNode::definition(), null,
                                                     array( 'contentobject_id' => (int)$objectId ), null, null, false ) ?: array();
        foreach ( $nodes as $spec )
        {
            $found = null;
            if ( $spec['is_main'] )
            {
                $found = $mainNodeId;
            }
            else
            {
                foreach ( $rows as $row )
                {
                    if ( ( $spec['remote_id'] !== '' && $row['remote_id'] === $spec['remote_id'] )
                         || (int)$row['parent_node_id'] === (int)$spec['parent_node_id'] )
                    {
                        $found = (int)$row['node_id'];
                        break;
                    }
                }
            }
            if ( $found === null )
            {
                $result->warn( 'node-not-found-after-publish', 'A location of the object was not found after publishing.',
                               array( 'object_id' => (int)$objectId, 'node_id' => $spec['node_id'] ) );
                continue;
            }
            $context->allocator()->record( 'node', $spec['node_id'], $found, $spec['remote_id'] );
        }
    }

    private function updateExisting( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result, array $packageObject, $targetId )
    {
        $object = eZContentObject::fetch( $targetId );
        if ( !$object instanceof eZContentObject )
        {
            return;
        }
        $classIdentifier = (string)$object->attribute( 'class_identifier' );
        if ( self::isAccountClass( $object->contentClass() ) )
        {
            // Never unserialize into an account, not even a kernel default
            // with the same id and remote_id (the administrator).
            $result->warn( 'object-account-class', 'The object matches an object of a class with a denied datatype (a user account) in the target; it is never written by an import.',
                           array( 'object_id' => $targetId, 'class' => $classIdentifier ) );
            $result->count( 'objects_refused' );
            return;
        }
        $context->allocator()->record( 'object', (int)$packageObject['id'], $targetId,
                                       isset( $packageObject['remote_id'] ) ? (string)$packageObject['remote_id'] : '' );
        if ( (int)$object->attribute( 'status' ) === eZContentObject::STATUS_DRAFT )
        {
            $nodes = array();
            foreach ( isset( $this->index[(int)$packageObject['id']] ) ? $this->index[(int)$packageObject['id']] : array() as $node )
            {
                $nodes[] = self::nodeSpec( $node, (int)$node['parent_node_id'] );
            }
            $this->publish( $context, $result, $targetId, $packageObject, $nodes );
            return;
        }
        if ( $context->option( 'SkipExisting', false ) )
        {
            $result->count( 'objects_skipped' );
            return;
        }

        list( $immediate, ) = self::splitAttributes( isset( $packageObject['attributes'] ) ? (array)$packageObject['attributes'] : array(),
                                                    $this->datatypesOf( $classIdentifier ) );
        $this->prepareFiles( $context, $packageObject );
        $version  = (int)$object->attribute( 'current_version' );
        $rejected = 0;
        try
        {
            expMcpDatasetImportGuard::transaction( eZDB::instance(), function () use ( $context, $result, $object, $immediate, $version, $targetId, $classIdentifier, &$rejected )
            {
                foreach ( $immediate as $locale => $values )
                {
                    $byIdentifier = array();
                    foreach ( $object->fetchDataMap( $version, $locale ) ?: array() as $identifier => $attribute )
                    {
                        $byIdentifier[$identifier] = $attribute;
                    }
                    if ( !$byIdentifier && $values )
                    {
                        $result->warn( 'translation-missing', 'The target object lacks a translation of the package; it was not added on update.',
                                       array( 'object_id' => $targetId, 'language' => (string)$locale ) );
                        continue;
                    }
                    foreach ( $values as $identifier => $value )
                    {
                        if ( !isset( $byIdentifier[$identifier] ) )
                        {
                            $result->warn( 'attribute-missing', 'The package has a value for an attribute the target class lacks.',
                                           array( 'object_id' => $targetId, 'class' => $classIdentifier, 'attribute' => (string)$identifier ) );
                            continue;
                        }
                        $applied = self::applyValue( $context, $byIdentifier[$identifier], $value, $targetId, $classIdentifier );
                        if ( $applied === 'rejected' )
                        {
                            $rejected++;
                        }
                        elseif ( $applied === 'unchanged' )
                        {
                            $result->count( 'files_unchanged' );
                        }
                    }
                }
            } );
        }
        catch ( Throwable $e )
        {
            $result->warn( 'object-update-failed', 'The existing object could not be updated; nothing of the update was written.',
                           array( 'object_id' => $targetId, 'error' => substr( $e->getMessage(), 0, 200 ) ) );
            $result->count( 'objects_failed' );
            return;
        }
        eZContentObject::clearCache( array( $targetId ) );
        $object = eZContentObject::fetch( $targetId );
        if ( $object instanceof eZContentObject && self::refreshNames( $object ) )
        {
            $renamed = (array)$this->env->get( 'renamed_objects', array() );
            $renamed[] = $targetId;
            $this->env->set( 'renamed_objects', array_values( array_unique( $renamed ) ) );
        }
        $result->count( 'objects_updated' );
        $result->count( 'values_rejected', $rejected );
    }

    /**
     * A further location of an existing object, whose parent was created
     * after the object.
     */
    private function addLocation( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result, array $node, $objectId )
    {
        $nodeId = (int)$node['node_id'];
        $parent = $this->resolveParent( $context, isset( $node['parent_node_id'] ) ? $node['parent_node_id'] : 0 );
        if ( $parent === null )
        {
            $result->warn( 'location-parent-missing', 'The parent of a further location is not in the target; the location was dropped.',
                           array( 'object_id' => $objectId, 'node_id' => $nodeId ) );
            $result->count( 'locations_dropped' );
            return;
        }
        $object = eZContentObject::fetch( $objectId );
        if ( $object instanceof eZContentObject && self::isAccountClass( $object->contentClass() ) )
        {
            $result->warn( 'object-account-class', 'A further location of a user account was not added; accounts are never written by an import.',
                           array( 'object_id' => $objectId, 'node_id' => $nodeId ) );
            return;
        }
        $main   = $object instanceof eZContentObject ? $object->mainNode() : null;
        if ( !$main instanceof eZContentObjectTreeNode )
        {
            $result->warn( 'location-object-unpublished', 'A further location was not added: the object has no main node yet.',
                           array( 'object_id' => $objectId, 'node_id' => $nodeId ) );
            return;
        }
        $spec = self::nodeSpec( $node, $parent );
        $parentRow = self::rawRow( eZContentObjectTreeNode::definition(), array( 'node_id' => $parent ) );
        $version   = (int)$object->attribute( 'current_version' );

        try
        {
            $row = expMcpDatasetImportGuard::transaction( eZDB::instance(), function () use ( $context, $spec, $parent, $objectId, $version, $nodeId, $parentRow, $main )
            {
                if ( $context->isPreserve() )
                {
                    $row = eZContentObjectTreeNode::create( $parent, $objectId, $version, $spec['sort_field'], $spec['sort_order'] );
                    $row->setAttribute( 'node_id', $nodeId );
                    $row->setAttribute( 'depth', (int)$parentRow['depth'] + 1 );
                    $row->setAttribute( 'path_string', $parentRow['path_string'] . $nodeId . '/' );
                    $context->allocator()->touch( 'ezcontentobject_tree' );
                }
                else
                {
                    $row = eZContentObjectTreeNode::addChildTo( $objectId, $parent, true, $version );
                    $row->setAttribute( 'sort_field', $spec['sort_field'] );
                    $row->setAttribute( 'sort_order', $spec['sort_order'] );
                }
                $row->setAttribute( 'main_node_id', (int)$main->attribute( 'node_id' ) );
                $row->setAttribute( 'priority', $spec['priority'] );
                $row->setAttribute( 'is_hidden', $spec['is_hidden'] ? 1 : 0 );
                $row->setAttribute( 'is_invisible', ( $spec['is_hidden'] || (int)$parentRow['is_invisible'] ) ? 1 : 0 );
                $row->setAttribute( 'contentobject_is_published', 1 );
                if ( $spec['remote_id'] !== '' )
                {
                    $row->setAttribute( 'remote_id', $spec['remote_id'] );
                }
                $row->store();
                $assignment = eZNodeAssignment::create( array(
                    'contentobject_id'      => $objectId,
                    'contentobject_version' => $version,
                    'parent_node'           => $parent,
                    'parent_remote_id'      => $spec['remote_id'],
                    'is_main'               => 0,
                ) );
                $assignment->setAttribute( 'op_code', eZNodeAssignment::OP_CODE_CREATE_NOP );
                $assignment->store();
                return $row;
            } );
        }
        catch ( Throwable $e )
        {
            $result->warn( 'location-failed', 'A further location could not be added; nothing of it was written.',
                           array( 'object_id' => $objectId, 'node_id' => $nodeId, 'error' => substr( $e->getMessage(), 0, 200 ) ) );
            $result->count( 'locations_failed' );
            return;
        }

        $row = eZContentObjectTreeNode::fetch( (int)$row->attribute( 'node_id' ) );
        if ( $row instanceof eZContentObjectTreeNode )
        {
            $row->updateSubTreePath();
        }
        $context->allocator()->record( 'node', $nodeId, (int)$row->attribute( 'node_id' ), $spec['remote_id'] );
        $result->count( 'locations_added' );
    }

    private function prepareFiles( expMcpDatasetImportContext $context, array $object )
    {
        $package = $context->package();
        if ( $package !== null && method_exists( $package, 'setFileMap' ) )
        {
            $package->setFileMap( self::fileMap( isset( $object['attributes'] ) ? (array)$object['attributes'] : array() ) );
        }
    }

    private function classIdentifier( expMcpDatasetImportContext $context, array $object )
    {
        if ( isset( $object['class_identifier'] ) && $object['class_identifier'] !== '' )
        {
            return (string)$object['class_identifier'];
        }
        if ( isset( $object['class_id'] ) )
        {
            $class = eZContentClass::fetch( self::targetIdOf( $context, 'class', (int)$object['class_id'], false ) );
            if ( $class instanceof eZContentClass )
            {
                return (string)$class->attribute( 'identifier' );
            }
        }
        return '';
    }

    /**
     * Whether the target class holds a denied datatype (a user class, an
     * INI setting, ...): its objects are never created or written.
     */
    private function isAccountClassIdentifier( $classIdentifier )
    {
        return expMcpDatasetImportGuard::deniedAmong( array_values( $this->datatypesOf( $classIdentifier ) ) ) !== array();
    }

    /**
     * @return array identifier => datatype of the target class
     */
    private function datatypesOf( $classIdentifier )
    {
        if ( !isset( $this->classDatatypes[$classIdentifier] ) )
        {
            $map   = array();
            $class = $classIdentifier !== '' ? eZContentClass::fetchByIdentifier( $classIdentifier ) : null;
            if ( $class instanceof eZContentClass )
            {
                foreach ( $class->fetchAttributes() as $attribute )
                {
                    $map[$attribute->attribute( 'identifier' )] = (string)$attribute->attribute( 'data_type_string' );
                }
            }
            $this->classDatatypes[$classIdentifier] = $map;
        }
        return $this->classDatatypes[$classIdentifier];
    }
}
