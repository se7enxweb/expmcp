<?php
/**
 * Writes the objects of a dataset export: one objects/<id>.json per object,
 * anonymized before anything reaches the staging directory.
 *
 * Per attribute value (current version, configured languages only):
 *
 *   - `serialized`: the `<ezobject:attribute>` element of
 *     eZDataType::serializeContentObjectAttribute(), written with an
 *     expMcpDatasetPackageShim in export mode, so file datatypes only record
 *     which file they would append (shim reset per attribute). For
 *     ezobjectrelationlist the raw data_text is wrapped instead: the kernel
 *     serializer fails fatally on an item whose target is gone.
 *   - `string`: the toString() form, the fallback of the import.
 *   - `files`: for every recorded file `source`, `mime_type`, `filename`,
 *     for images `width`/`height` from the image's `original` (no file is
 *     read here).
 *
 * The value then goes through the anonymizer. Afterwards a files[] entry
 * carries `package_path`: a generated placeholder already written to
 * <staging>/files/<sha1>.<ext>. **No original file ever leaves the
 * server**: an entry that still points at its source (a file attribute kept
 * by Keep[]) is re-run through the datatype's handler and reported as "kept
 * as placeholder"; if that is impossible the value is emptied and reported.
 * The absolute staging path and the source path are never written.
 *
 * An emptied value (no handler, a failing handler, a datatype that cannot be
 * loaded on the source) is written without a serialized form and reported;
 * so is an attribute without content on the source.
 * A kernel serializer that throws is reported and falls back to the string.
 *
 * buildDocument() and processValue() are kernel-free; readObject() needs the
 * kernel.
 */
class expMcpDatasetSerializer
{
    const FORMAT = 1;

    /** Datatypes whose import needs the second pass (relations, links, embeds). */
    const NEEDS_POST = array( 'ezobjectrelation', 'ezobjectrelationlist', 'ezxmltext', 'ezrichtext' );

    /** Note codes of the anonymization handlers that emptied a value. */
    const EMPTIED_CODES = array(
        'unknown-datatype', 'handler-unusable', 'handler-failed', 'unparsable-value', 'no-staging-dir',
        'placeholder-failed', 'original-file-refused', 'emptied',
    );

    /** Datatypes whose value is a file. */
    const FILE_TYPES = array( 'ezbinaryfile', 'ezmedia', 'ezimage' );

    /** @var expMcpDatasetAnonymizer */
    private $anonymizer;

    /** @var expMcpDatasetReport */
    private $report;

    /** @var array */
    private $options;

    /** @var expMcpDatasetPackageShim */
    private $shim;

    /** @var int */
    private $serialized = 0;

    /**
     * @param expMcpDatasetAnonymizer $anonymizer
     * @param expMcpDatasetReport     $report
     * @param array $options languages (locales), shift_days (int), owner_placeholder (string),
     *                       sections (id => identifier), states (state id => "group/state"),
     *                       classes (id => array( identifier, remote_id )),
     *                       placeholder_class (array( id, identifier, remote_id, attribute, datatype )),
     *                       datatype_resolver (callable( string $datatype, object $attribute ): object|null),
     *                       remote_ids (callable( string $kind, string $remoteId ): string, the public form of an
     *                       object or node remote id; default: unchanged)
     */
    public function __construct( expMcpDatasetAnonymizer $anonymizer, expMcpDatasetReport $report, array $options = array() )
    {
        $this->anonymizer = $anonymizer;
        $this->report     = $report;
        $this->options    = $options + array(
            'languages' => array(), 'shift_days' => 0, 'owner_placeholder' => 'target-admin', 'sections' => array(),
            'states' => array(), 'classes' => array(), 'placeholder_class' => null, 'datatype_resolver' => null,
            'remote_ids' => null,
        );
        $this->shim = new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_EXPORT );
    }

    // ----- kernel-free -----

    /**
     * Anonymizes one value and turns it into the attribute entry of the
     * object document.
     *
     * @param expMcpDatasetValue $value
     * @return array datatype, serialized, string, files, clear_text, dropped, needs_post
     */
    public function processValue( expMcpDatasetValue $value )
    {
        $result = $this->anonymizer->anonymize( $value );
        $result = $this->enforceNoOriginals( $value, $result );

        $entry = array(
            'datatype'   => $value->datatype(),
            'serialized' => $result->isDropped() ? null : $result->serialized(),
            'string'     => $result->isDropped() ? null : $result->string(),
            'files'      => array(),
            'clear_text' => $result->isClearText() ? $result->clearTextReason() : null,
            'dropped'    => $result->isDropped(),
            'needs_post' => in_array( $value->datatype(), self::NEEDS_POST, true ),
        );
        // An emptied value carries only the hollow element of its datatype; some
        // kernel unserializers fail on that, so it is written as empty.
        foreach ( array_slice( $result->notes(), count( $value->notes() ) ) as $note )
        {
            if ( in_array( $note['code'], self::EMPTIED_CODES, true ) && !$result->isDropped() && $result->files() === array() )
            {
                $entry['serialized'] = null;
                $entry['string'] = null;
                $entry['emptied'] = $note['code'];
                $this->report->count( 'values_emptied' );
                break;
            }
        }
        foreach ( $result->files() as $key => $file )
        {
            $out = array();
            foreach ( array( 'package_path', 'sha1', 'size', 'mime_type', 'extension', 'name', 'original_filename', 'width', 'height',
                             'placeholder_width', 'placeholder_height', 'pages' ) as $field )
            {
                if ( isset( $file[$field] ) )
                {
                    $out[$field] = $file[$field];
                }
            }
            $entry['files'][(string)$key] = $out;
        }
        if ( $result->isDropped() )
        {
            $this->report->count( 'values_dropped' );
        }

        return $entry;
    }

    /**
     * The policy for files: a files[] entry without a generated placeholder
     * (it still has `source`, or no `package_path`) must not reach the
     * package.
     *
     * @param expMcpDatasetValue $original the value before anonymizing
     * @param expMcpDatasetValue $result   the anonymizer's result
     * @return expMcpDatasetValue
     */
    public function enforceNoOriginals( expMcpDatasetValue $original, expMcpDatasetValue $result )
    {
        if ( $result->isDropped() || !self::hasOriginals( $result ) )
        {
            return $result;
        }
        $handler = $this->anonymizer->handlerFor( $original->datatype() );
        if ( $handler !== null && in_array( $original->datatype(), self::FILE_TYPES, true ) )
        {
            try
            {
                $replaced = $handler->anonymize( $original, $this->anonymizer->context() );
                if ( $replaced instanceof expMcpDatasetValue && !$replaced->isDropped() && $replaced->files() !== array() && !self::hasOriginals( $replaced ) )
                {
                    $this->report->warn( 'kept-as-placeholder', 'Keep[] kept a file attribute; the file was replaced by a placeholder, no original leaves the server',
                        array( 'location' => $original->location() ) );

                    return $replaced->withClearText( (string)$result->clearTextReason() . '; file kept as placeholder' );
                }
            }
            catch ( Throwable $e )
            {
                // falls through to emptying
            }
        }
        $this->report->warn( 'original-file-refused', 'a value would carry an original file; the value was emptied',
            array( 'location' => $original->location() ) );

        return ( new expMcpDatasetEmptyHandler( 'original-file-refused', 'original file refused, value emptied' ) )
            ->anonymize( $original, $this->anonymizer->context() );
    }

    /**
     * @param expMcpDatasetValue $value
     * @return bool whether a files[] entry is not a generated placeholder
     */
    public static function hasOriginals( expMcpDatasetValue $value )
    {
        foreach ( $value->files() as $file )
        {
            if ( isset( $file['source'] ) || !isset( $file['package_path'] ) || !preg_match( '#^files/[0-9a-f]{40}(\.[a-z0-9]+)?$#', (string)$file['package_path'] ) )
            {
                return true;
            }
        }

        return false;
    }

    /**
     * The object document (objects/<id>.json).
     *
     * @param array $object     id, remote_id, class_id, section_id, published, modified, language_mask,
     *                          initial_language, languages (locales), states (state ids), origin, placeholder
     * @param array $nodes      node rows of the selection for this object
     * @param array $attributes locale => identifier => entry (processValue())
     * @param array $nodeRemoteIds node id => remote id of every dataset node
     * @return array
     */
    public function buildDocument( array $object, array $nodes, array $attributes, array $nodeRemoteIds )
    {
        $classId = (int)$object['class_id'];
        $class = $this->options['classes'][$classId] ?? array( 'identifier' => '', 'remote_id' => '' );
        $shift = (int)$this->options['shift_days'] * 86400;
        $states = array_values( array_map( 'intval', (array)( $object['states'] ?? array() ) ) );
        sort( $states );
        $stateIdentifiers = array();
        foreach ( $states as $stateId )
        {
            if ( isset( $this->options['states'][$stateId] ) )
            {
                $stateIdentifiers[] = (string)$this->options['states'][$stateId];
            }
        }
        $nodeList = array();
        foreach ( $nodes as $node )
        {
            $parent = (int)$node['parent_node_id'];
            $nodeList[] = array(
                'node_id'          => (int)$node['node_id'],
                'parent_node_id'   => $parent,
                'parent_remote_id' => isset( $nodeRemoteIds[$parent] ) ? $this->remoteId( 'node', (string)$nodeRemoteIds[$parent] ) : null,
                'contentobject_id' => (int)$object['id'],
                'remote_id'        => $this->remoteId( 'node', (string)$node['remote_id'] ),
                'path_string'      => (string)$node['path_string'],
                'depth'            => (int)$node['depth'],
                'priority'         => (int)$node['priority'],
                'sort_field'       => (int)$node['sort_field'],
                'sort_order'       => (int)$node['sort_order'],
                'is_hidden'        => (bool)$node['is_hidden'],
                'is_invisible'     => (bool)$node['is_invisible'],
                'is_main'          => (bool)$node['is_main'],
                'placeholder'      => (bool)( $node['placeholder'] ?? false ),
            );
        }
        usort( $nodeList, function ( $a, $b ) { return array( !$a['is_main'], $a['node_id'] ) <=> array( !$b['is_main'], $b['node_id'] ); } );
        ksort( $attributes );
        foreach ( $attributes as $locale => $values )
        {
            ksort( $values );
            $attributes[$locale] = $values;
        }

        return array(
            'format'            => self::FORMAT,
            'id'                => (int)$object['id'],
            'object_id'         => (int)$object['id'],
            'remote_id'         => $this->remoteId( 'object', (string)$object['remote_id'] ),
            'class_id'          => $classId,
            'class_identifier'  => (string)$class['identifier'],
            'class_remote_id'   => (string)$class['remote_id'],
            'section_id'        => (int)$object['section_id'],
            'section_identifier'=> (string)( $this->options['sections'][(int)$object['section_id']] ?? '' ),
            'owner'             => array( 'placeholder' => (string)$this->options['owner_placeholder'] ),
            'states'            => $states,
            'state_identifiers' => $stateIdentifiers,
            'languages'         => array_values( (array)$object['languages'] ),
            'initial_language'  => (string)$object['initial_language'],
            'always_available'  => ( (int)( $object['language_mask'] ?? 0 ) & 1 ) === 1,
            'published'         => (int)( $object['published'] ?? 0 ) > 0 ? (int)$object['published'] + $shift : 0,
            'modified'          => (int)( $object['modified'] ?? 0 ) > 0 ? (int)$object['modified'] + $shift : 0,
            'placeholder'       => (bool)( $object['placeholder'] ?? false ),
            'origin'            => (string)( $object['origin'] ?? '' ),
            'nodes'             => $nodeList,
            'attributes'        => $attributes,
        );
    }

    /**
     * The document of a placeholder object (a role limitation points to a
     * node outside the dataset): the placeholder class with one name value.
     *
     * @param int    $objectId
     * @param array  $selected selection entry (remote_id, section_id)
     * @param array  $nodes
     * @param array  $nodeRemoteIds
     * @param string $language
     * @param int    $number running number for the name
     * @return array
     * @throws RuntimeException without a placeholder class
     */
    public function placeholderDocument( $objectId, array $selected, array $nodes, array $nodeRemoteIds, $language, $number )
    {
        $class = $this->options['placeholder_class'];
        if ( !is_array( $class ) )
        {
            throw new RuntimeException( 'No container class with a text attribute is available for placeholder nodes.' );
        }
        $name = 'Placeholder ' . (int)$number;
        $serialized = '<ezobject:attribute xmlns:ezobject="http://ez.no/object/" xmlns:ezremote="http://ez.no/ezobject"'
            . ' ezremote:identifier="' . htmlspecialchars( (string)$class['attribute'], ENT_XML1 | ENT_QUOTES ) . '" type="' . htmlspecialchars( (string)$class['datatype'], ENT_XML1 | ENT_QUOTES ) . '">'
            . '<text>' . $name . '</text></ezobject:attribute>';
        $this->options['classes'][(int)$class['id']] = array( 'identifier' => $class['identifier'], 'remote_id' => $class['remote_id'] );
        $doc = $this->buildDocument(
            array(
                'id' => (int)$objectId, 'remote_id' => $selected['remote_id'], 'class_id' => (int)$class['id'],
                'section_id' => (int)$selected['section_id'], 'published' => 0, 'modified' => 0, 'language_mask' => 0,
                'initial_language' => (string)$language, 'languages' => array( (string)$language ), 'states' => array(),
                'origin' => 'placeholder', 'placeholder' => true,
            ),
            $nodes,
            array( (string)$language => array( (string)$class['attribute'] => array(
                'datatype' => (string)$class['datatype'], 'serialized' => $serialized, 'string' => $name, 'files' => array(),
                'clear_text' => null, 'dropped' => false, 'needs_post' => false,
            ) ) ),
            $nodeRemoteIds
        );

        return $doc;
    }

    /**
     * The public form of a remote id (option remote_ids).
     */
    private function remoteId( $kind, $remoteId )
    {
        return $this->options['remote_ids'] === null ? (string)$remoteId : (string)call_user_func( $this->options['remote_ids'], $kind, (string)$remoteId );
    }

    // ----- kernel -----

    /**
     * Reads, anonymizes and returns the document of one dataset object.
     *
     * @param int   $objectId
     * @param array $selected      selection entry
     * @param array $nodes         selection node rows of this object
     * @param array $nodeRemoteIds node id => remote id
     * @return array|null null when the object vanished meanwhile
     */
    public function readObject( $objectId, array $selected, array $nodes, array $nodeRemoteIds )
    {
        $object = eZContentObject::fetch( (int)$objectId );
        if ( !$object instanceof eZContentObject )
        {
            $this->report->warn( 'object-vanished', 'an object of the selection no longer exists', array( 'object_id' => (int)$objectId ) );

            return null;
        }
        $version = (int)$object->attribute( 'current_version' );
        $class = $object->contentClass();
        $classIdentifier = $class ? (string)$class->attribute( 'identifier' ) : '';
        $wanted = (array)$this->options['languages'];
        $languages = array();
        foreach ( (array)$object->availableLanguages() as $locale )
        {
            if ( $wanted === array() || in_array( $locale, $wanted, true ) )
            {
                $languages[] = (string)$locale;
            }
        }
        sort( $languages );
        $initial = (string)$object->initialLanguageCode();
        if ( !in_array( $initial, $languages, true ) )
        {
            $initial = $languages[0] ?? $initial;
        }
        $nodeIds = array_map( function ( $n ) { return (int)$n['node_id']; }, $nodes );

        $attributes = array();
        foreach ( $languages as $locale )
        {
            foreach ( (array)$object->fetchDataMap( $version, $locale ) as $identifier => $attribute )
            {
                $value = $this->readValue( $attribute, $classIdentifier, (int)$objectId, $locale, $nodeIds, $version );
                $attributes[$locale][(string)$identifier] = $value instanceof expMcpDatasetValue ? $this->processValue( $value ) : $value;
                $this->report->count( 'values' );
            }
        }

        $doc = $this->buildDocument(
            array(
                'id' => (int)$objectId, 'remote_id' => (string)$object->attribute( 'remote_id' ),
                'class_id' => (int)$object->attribute( 'contentclass_id' ), 'section_id' => (int)$object->attribute( 'section_id' ),
                'published' => (int)$object->attribute( 'published' ), 'modified' => (int)$object->attribute( 'modified' ),
                'language_mask' => (int)$object->attribute( 'language_mask' ), 'initial_language' => $initial,
                'languages' => $languages, 'states' => array_values( (array)$object->stateIDArray() ),
                'origin' => (string)( $selected['origin'] ?? '' ), 'placeholder' => false,
            ),
            $nodes, $attributes, $nodeRemoteIds
        );

        if ( ++$this->serialized % 100 === 0 )
        {
            eZContentObject::clearCache();
            unset( $GLOBALS['eZContentObjectDataMapCache'] );
        }

        return $doc;
    }

    /**
     * One attribute as a value, or an already emptied entry when its
     * datatype cannot be loaded.
     *
     * @param eZContentObjectAttribute $attribute
     * @return expMcpDatasetValue|array
     */
    private function readValue( $attribute, $classIdentifier, $objectId, $locale, array $nodeIds, $version )
    {
        $datatypeString = (string)$attribute->attribute( 'data_type_string' );
        $identifier = (string)$attribute->contentClassAttributeIdentifier();
        $identity = array(
            'class' => $classIdentifier, 'attribute' => $identifier, 'object_id' => $objectId,
            'language' => $locale, 'node_ids' => $nodeIds, 'version' => $version,
        );
        $resolver = $this->options['datatype_resolver'];
        $dataType = $resolver !== null ? call_user_func( $resolver, $datatypeString, $attribute ) : $attribute->dataType();
        if ( !is_object( $dataType ) )
        {
            $this->report->warn( 'datatype-unloadable', 'the datatype cannot be loaded on the source; the value was emptied',
                array( 'location' => 'objects/' . $objectId . '.json#attributes.' . $identifier, 'datatype' => $datatypeString ) );
            $this->report->count( 'values_emptied' );

            return array(
                'datatype' => $datatypeString, 'serialized' => null, 'string' => '', 'files' => array(),
                'clear_text' => null, 'dropped' => false, 'needs_post' => false, 'emptied' => 'datatype-unloadable',
            );
        }

        // An empty source value is written as empty (no serialized form), so
        // the import does not mistake the empty element for a value it lost.
        $hasContent = true;
        try
        {
            $hasContent = (bool)$attribute->hasContent();
        }
        catch ( Throwable $e )
        {
            $hasContent = true;
        }
        if ( !$hasContent )
        {
            $this->report->count( 'values_empty' );

            return array(
                'datatype' => $datatypeString, 'serialized' => null, 'string' => null, 'files' => array(),
                'clear_text' => null, 'dropped' => false, 'needs_post' => false, 'empty' => true,
            );
        }

        $serialized = null;
        $files = array();
        $meta = array();
        if ( $datatypeString === 'ezobjectrelationlist' )
        {
            $serialized = self::wrapRaw( $identifier, $datatypeString, (string)$attribute->attribute( 'data_text' ) );
        }
        elseif ( !in_array( $datatypeString, expMcpDatasetDropHandler::TYPES, true ) )
        {
            $this->shim->reset();
            try
            {
                $node = $dataType->serializeContentObjectAttribute( $this->shim, $attribute );
                if ( $node instanceof DOMNode && $node->ownerDocument !== null )
                {
                    $serialized = $node->ownerDocument->saveXML( $node );
                }
            }
            catch ( Throwable $e )
            {
                $this->report->warn( 'serialize-failed', 'the datatype could not serialize a value; the string form is used',
                    array( 'location' => 'objects/' . $objectId . '.json#attributes.' . $identifier ) );
            }
            foreach ( $this->shim->recordedFiles() as $key => $source )
            {
                $files[$key] = $this->fileInfo( $attribute, $datatypeString, (string)$source );
                foreach ( array( 'width', 'height', 'mime_type', 'filename' ) as $field )
                {
                    if ( isset( $files[$key][$field] ) )
                    {
                        $meta[$field] = $files[$key][$field];
                    }
                }
            }
            $this->shim->reset();
        }
        $string = null;
        try
        {
            $string = in_array( $datatypeString, expMcpDatasetDropHandler::TYPES, true ) ? null : (string)$dataType->toString( $attribute );
        }
        catch ( Throwable $e )
        {
            $string = null;
        }

        return new expMcpDatasetValue( $datatypeString, $serialized, $string, $identity, $files, $meta );
    }

    /**
     * What the source knows about a recorded file. Nothing is read from disk.
     */
    private function fileInfo( $attribute, $datatypeString, $source )
    {
        $info = array( 'source' => $source );
        try
        {
            $content = $attribute->content();
            if ( $datatypeString === 'ezimage' && is_object( $content ) )
            {
                $original = $content->attribute( 'original' );
                foreach ( array( 'width', 'height' ) as $field )
                {
                    if ( isset( $original[$field] ) )
                    {
                        $info[$field] = (int)$original[$field];
                    }
                }
                $info['mime_type'] = (string)( $original['mime_type'] ?? '' );
                $info['filename']  = (string)( $original['filename'] ?? basename( $source ) );
            }
            elseif ( is_object( $content ) )
            {
                $info['mime_type'] = (string)$content->attribute( 'mime_type' );
                $info['filename']  = (string)$content->attribute( 'original_filename' );
            }
        }
        catch ( Throwable $e )
        {
            // dimensions stay unknown; the handler uses defaults
        }

        return $info;
    }

    /**
     * Raw data_text in an <ezobject:attribute> element (relation lists).
     */
    public static function wrapRaw( $identifier, $datatype, $dataText )
    {
        $inner = preg_replace( '/^\s*<\?xml[^>]*\?>\s*/', '', (string)$dataText );

        return '<ezobject:attribute xmlns:ezobject="http://ez.no/object/" xmlns:ezremote="http://ez.no/ezobject"'
            . ' ezremote:identifier="' . htmlspecialchars( (string)$identifier, ENT_XML1 | ENT_QUOTES ) . '" type="' . htmlspecialchars( (string)$datatype, ENT_XML1 | ENT_QUOTES ) . '">'
            . $inner . '</ezobject:attribute>';
    }
}
