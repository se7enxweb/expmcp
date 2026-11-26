<?php
/**
 * Opens a dataset package (ZIP), verifies it and extracts it into the run
 * directory of an import. Kernel-free.
 *
 * **What a package must look like** (the contract with the package writer):
 *
 *   manifest.json        {"format": 1, "files": {"<path>": {"sha256": "<hex>",
 *                         "bytes": <int>}, ...}, "datatypes": {"<datatype>":
 *                         "<extension or kernel>"}, ...}. "entries" as a list of
 *                         {"path", "sha256", "bytes"} is accepted as well.
 *   objects/<id>.json    one object each; read here: "id", "remote_id"
 *   nodes.jsonl          one node per line, path order; read here: "node_id",
 *                         "parent_node_id", "contentobject_id", "remote_id",
 *                         "path_string"
 *   nodes.json           the same as a JSON array (fallback only, not lazy)
 *   classes/<id>.json    "id", "remote_id", "identifier", "attributes":
 *                         [{"id", "identifier", "data_type_string"}]
 *   sections.json        [{"id", "identifier"}]
 *   languages.json       [{"id", "locale"}]
 *   states.json          [{"id", "identifier", "states": [{"id", "identifier"}]}]
 *   roles.json           [{"id", "name"}]
 *
 * **Verification** happens before anything is extracted: format version,
 * every ZIP entry listed in the manifest with a matching sha256 and size,
 * every manifest entry present, no path that leaves the run directory (no
 * absolute path, no "..", no backslash, no NUL), no entry name twice (also
 * not in another letter case), a cap on the entry count and on the
 * uncompressed total (a ZIP bomb is refused, not extracted).
 *
 * **Shapes** are checked by inventory(): the package is untrusted, so every
 * JSON file the import reads must have the shape the steps expect, and an
 * object or class file must carry the id of its file name.
 *
 * Extract into a directory of its own inside the run (e.g. <run dir>/package),
 * not into the run directory itself: open() refuses a non-empty target, and the
 * run keeps its state.json next to it.
 *
 * After open() the reader works on the extracted directory only;
 * fromDirectory() re-attaches to it when a run resumes.
 */
class expMcpDatasetPackageReader
{
    const FORMAT_VERSION = 1;

    const MANIFEST = 'manifest.json';

    /** Defaults for the size caps; override per call. */
    const DEFAULT_MAX_ENTRIES = 200000;
    const DEFAULT_MAX_BYTES   = 4294967296; // 4 GiB uncompressed

    /** @var string */
    private $dir;

    /** @var array */
    private $manifest;

    private function __construct( $dir, array $manifest )
    {
        $this->dir      = rtrim( $dir, '/' );
        $this->manifest = $manifest;
    }

    /**
     * Verifies $zipPath and extracts it into $runDir (created when missing,
     * must be empty otherwise).
     *
     * @param array $limits 'max_entries', 'max_bytes'
     * @return expMcpDatasetPackageReader
     * @throws RuntimeException with the first problem found
     */
    public static function open( $zipPath, $runDir, array $limits = array() )
    {
        if ( !class_exists( 'ZipArchive' ) )
        {
            throw new RuntimeException( 'The PHP extension zip is required to read dataset packages.' );
        }
        $maxEntries = isset( $limits['max_entries'] ) ? (int)$limits['max_entries'] : self::DEFAULT_MAX_ENTRIES;
        $maxBytes   = isset( $limits['max_bytes'] ) ? (int)$limits['max_bytes'] : self::DEFAULT_MAX_BYTES;

        if ( !is_file( $zipPath ) || !is_readable( $zipPath ) )
        {
            throw new RuntimeException( 'Package file not found or not readable.' );
        }
        $zip = new ZipArchive();
        if ( $zip->open( $zipPath, ZipArchive::RDONLY ) !== true )
        {
            throw new RuntimeException( 'Package is not a readable ZIP file.' );
        }

        try
        {
            if ( $zip->numFiles > $maxEntries )
            {
                throw new RuntimeException( "Package has {$zip->numFiles} entries; the limit is {$maxEntries}." );
            }

            $manifestJson = $zip->getFromName( self::MANIFEST );
            if ( $manifestJson === false )
            {
                throw new RuntimeException( 'Package has no manifest.json.' );
            }
            $manifest = self::parseManifest( $manifestJson );
            $expected = self::manifestFiles( $manifest );

            $seen  = array();
            $names = array();
            $total = 0;
            for ( $i = 0; $i < $zip->numFiles; $i++ )
            {
                $stat = $zip->statIndex( $i );
                if ( !is_array( $stat ) || !isset( $stat['name'] ) )
                {
                    throw new RuntimeException( "Entry {$i} of the package cannot be read." );
                }
                $name = $stat['name'];
                // Two entries of the same name (or names that differ only in
                // case, one file on a case-insensitive disk): one would be
                // checked against the manifest and the other extracted.
                $folded = strtolower( rtrim( $name, '/' ) );
                if ( isset( $names[$folded] ) )
                {
                    throw new RuntimeException( 'The package holds the entry ' . json_encode( $name ) . ' twice.' );
                }
                $names[$folded] = true;
                if ( substr( $name, -1 ) === '/' )
                {
                    self::assertSafePath( rtrim( $name, '/' ) );
                    continue; // directory entry
                }
                self::assertSafePath( $name );
                $total += (int)$stat['size'];
                if ( $total > $maxBytes )
                {
                    throw new RuntimeException( "Package unpacks to more than {$maxBytes} bytes." );
                }
                if ( $name === self::MANIFEST )
                {
                    continue;
                }
                if ( !isset( $expected[$name] ) )
                {
                    throw new RuntimeException( "Entry '{$name}' is not listed in the manifest." );
                }
                if ( $expected[$name]['bytes'] !== null && (int)$stat['size'] !== $expected[$name]['bytes'] )
                {
                    throw new RuntimeException( "Entry '{$name}' has {$stat['size']} bytes; the manifest says {$expected[$name]['bytes']}." );
                }
                $seen[$name] = $i;
            }
            foreach ( $expected as $name => $unused )
            {
                if ( !isset( $seen[$name] ) )
                {
                    throw new RuntimeException( "Manifest entry '{$name}' is missing from the package." );
                }
            }

            // Pass 1: hash every entry without writing anything, so a broken
            // package leaves no partial extraction behind.
            foreach ( $seen as $name => $index )
            {
                $actual = self::copyEntry( $zip, $name, null, $maxBytes );
                if ( !hash_equals( $expected[$name]['sha256'], $actual ) )
                {
                    throw new RuntimeException( "Checksum mismatch for '{$name}'." );
                }
            }

            self::prepareRunDir( $runDir );

            // Pass 2: extract entry by entry through a stream and hash again;
            // ZipArchive::extractTo() would trust the names.
            foreach ( $seen as $name => $index )
            {
                $target = $runDir . '/' . $name;
                $parent = dirname( $target );
                if ( !is_dir( $parent ) && !mkdir( $parent, 0770, true ) && !is_dir( $parent ) )
                {
                    throw new RuntimeException( "Cannot create directory for '{$name}'." );
                }
                $actual = self::copyEntry( $zip, $name, $target, $maxBytes );
                if ( !hash_equals( $expected[$name]['sha256'], $actual ) )
                {
                    @unlink( $target );
                    throw new RuntimeException( "Checksum mismatch for '{$name}' while extracting." );
                }
            }
            file_put_contents( $runDir . '/' . self::MANIFEST, $manifestJson );
        }
        finally
        {
            $zip->close();
        }

        return new self( $runDir, $manifest );
    }

    /**
     * Re-attaches to a run directory that open() filled earlier. With
     * $verify the checksums are checked again (a resumed run should).
     *
     * @return expMcpDatasetPackageReader
     */
    public static function fromDirectory( $runDir, $verify = true )
    {
        $manifestPath = rtrim( $runDir, '/' ) . '/' . self::MANIFEST;
        if ( !is_file( $manifestPath ) )
        {
            throw new RuntimeException( 'The run directory holds no extracted package.' );
        }
        $manifest = self::parseManifest( file_get_contents( $manifestPath ) );
        if ( $verify )
        {
            foreach ( self::manifestFiles( $manifest ) as $name => $entry )
            {
                $path = rtrim( $runDir, '/' ) . '/' . $name;
                if ( !is_file( $path ) || !hash_equals( $entry['sha256'], hash_file( 'sha256', $path ) ) )
                {
                    throw new RuntimeException( "Extracted entry '{$name}' is missing or changed." );
                }
            }
        }
        return new self( $runDir, $manifest );
    }

    public function directory()
    {
        return $this->dir;
    }

    public function manifest()
    {
        return $this->manifest;
    }

    public function has( $relative )
    {
        self::assertSafePath( $relative );
        return is_file( $this->dir . '/' . $relative );
    }

    public function path( $relative )
    {
        self::assertSafePath( $relative );
        return $this->dir . '/' . $relative;
    }

    /**
     * @return mixed decoded JSON, or $default when the file is absent
     */
    public function readJson( $relative, $default = null )
    {
        if ( !$this->has( $relative ) )
        {
            return $default;
        }
        $data = json_decode( file_get_contents( $this->path( $relative ) ), true );
        if ( json_last_error() !== JSON_ERROR_NONE )
        {
            throw new RuntimeException( "'{$relative}' is not valid JSON: " . json_last_error_msg() );
        }
        return $data;
    }

    /**
     * Object ids in the package, ascending (from objects/<id>.json).
     *
     * @return int[]
     */
    public function objectIds()
    {
        $ids = array();
        foreach ( glob( $this->dir . '/objects/*.json' ) ?: array() as $file )
        {
            $base = basename( $file, '.json' );
            if ( ctype_digit( $base ) )
            {
                $ids[] = (int)$base;
            }
        }
        sort( $ids );
        return $ids;
    }

    public function object( $id )
    {
        return $this->readJson( 'objects/' . (int)$id . '.json' );
    }

    /**
     * Iterates the nodes lazily from nodes.jsonl, starting at a byte offset.
     * Each item is array( 'next' => <byte offset after this line>, 'node' =>
     * array ); store 'next' as the cursor to resume. Falls back to nodes.json
     * (decoded at once; 'next' is then the index + 1).
     *
     * @return Generator
     */
    public function nodes( $offset = 0 )
    {
        if ( $this->has( 'nodes.jsonl' ) )
        {
            $fh = fopen( $this->path( 'nodes.jsonl' ), 'rb' );
            if ( $fh === false )
            {
                throw new RuntimeException( 'Cannot open nodes.jsonl.' );
            }
            try
            {
                if ( $offset > 0 )
                {
                    fseek( $fh, (int)$offset );
                }
                while ( ( $line = fgets( $fh ) ) !== false )
                {
                    $next = ftell( $fh );
                    $line = trim( $line );
                    if ( $line === '' )
                    {
                        continue;
                    }
                    $node = json_decode( $line, true );
                    if ( !is_array( $node ) )
                    {
                        throw new RuntimeException( 'nodes.jsonl has a line that is not a JSON object (before byte ' . $next . ').' );
                    }
                    yield array( 'next' => $next, 'node' => $node );
                }
            }
            finally
            {
                fclose( $fh );
            }
            return;
        }

        $nodes = $this->readJson( 'nodes.json', array() );
        $count = count( $nodes );
        for ( $i = (int)$offset; $i < $count; $i++ )
        {
            yield array( 'next' => $i + 1, 'node' => $nodes[$i] );
        }
    }

    /**
     * The id inventory the preflight compares with the target. Holds ids,
     * remote ids, identifiers, locales and attribute identifiers only; no
     * content.
     *
     * The package is untrusted: every file read here is checked for its
     * shape (lists of objects, integer ids, texts where texts belong), and an
     * object or class file whose id differs from its file name is refused,
     * so the steps never meet a record the inventory did not show.
     *
     * Besides the kinds the preflight compares with the target it lists
     * what the package-level checks need: 'class_datatypes' (class
     * identifier => attribute identifier => datatype), 'class_ids' (class id
     * => identifier), 'object_classes' (object id => class identifier, or
     * '#<class id>' when the object names its class by id only),
     * 'object_values' (object id => attribute identifiers that carry a
     * value), 'object_datatypes' (object id => attribute identifier =>
     * datatype, as the values declare it), 'files' (list of object id,
     * package_path, name), 'role_policies' (role id => list of
     * "module/function"), 'role_assignments' (list of role id, object id),
     * 'serialized_refused' (class ids whose serialized_* fields are not
     * serialized lists of texts, see expMcpDatasetImportGuard::safeSerialized()).
     *
     * @return array
     * @throws RuntimeException naming the file whose shape is refused
     */
    public function inventory()
    {
        $inventory = array(
            'objects'          => array(), // id => remote_id
            'nodes'            => array(), // node_id => array( remote_id, parent_node_id, contentobject_id )
            'classes'          => array(), // id => array( remote_id, identifier )
            'sections'         => array(), // id => identifier
            'languages'        => array(), // id => locale
            'state_groups'     => array(), // id => identifier
            'states'           => array(), // id => array( group_id, identifier )
            'roles'            => array(), // id => name
            'datatypes'        => array(), // datatype => extension (from the manifest) or 'unknown'
            'class_datatypes'  => array(),
            'class_ids'        => array(),
            'object_classes'   => array(),
            'object_values'    => array(),
            'object_datatypes' => array(),
            'files'            => array(),
            'role_policies'    => array(),
            'role_assignments' => array(),
            'serialized_refused' => array(),
        );

        foreach ( $this->objectIds() as $id )
        {
            $file   = 'objects/' . $id . '.json';
            $object = $this->object( $id );
            if ( !is_array( $object ) )
            {
                self::shapeError( $file, 'is not a JSON object' );
            }
            if ( !isset( $object['id'] ) || !self::isIntLike( $object['id'] ) || (int)$object['id'] !== $id )
            {
                self::shapeError( $file, 'carries another id than its file name' );
            }
            $remoteId = self::optionalText( $object, 'remote_id', $file );
            $inventory['objects'][$id] = $remoteId;

            $classIdentifier = self::optionalText( $object, 'class_identifier', $file );
            if ( $classIdentifier === '' && isset( $object['class_id'] ) )
            {
                if ( !self::isIntLike( $object['class_id'] ) )
                {
                    self::shapeError( $file, 'class_id is not a number' );
                }
                $classIdentifier = '#' . (int)$object['class_id'];
            }
            $inventory['object_classes'][$id] = $classIdentifier;
            foreach ( array( 'section_id' ) as $key )
            {
                if ( isset( $object[$key] ) && !self::isIntLike( $object[$key] ) )
                {
                    self::shapeError( $file, "{$key} is not a number" );
                }
            }
            if ( isset( $object['states'] ) )
            {
                if ( !is_array( $object['states'] ) )
                {
                    self::shapeError( $file, 'states is not a list' );
                }
                foreach ( $object['states'] as $state )
                {
                    if ( !self::isIntLike( $state ) )
                    {
                        self::shapeError( $file, 'states holds something else than state ids' );
                    }
                }
            }
            $attributes = isset( $object['attributes'] ) ? $object['attributes'] : array();
            if ( !is_array( $attributes ) )
            {
                self::shapeError( $file, 'attributes is not an object' );
            }
            $withValue = array();
            foreach ( $attributes as $locale => $values )
            {
                if ( !is_string( $locale ) || !is_array( $values ) )
                {
                    self::shapeError( $file, 'attributes must map a locale to an object of values' );
                }
                foreach ( $values as $identifier => $value )
                {
                    if ( !is_string( $identifier ) )
                    {
                        self::shapeError( $file, 'an attribute identifier is not a text' );
                    }
                    $this->checkValue( $value, $file );
                    if ( is_array( $value ) && isset( $value['datatype'] ) )
                    {
                        $inventory['object_datatypes'][$id][$identifier] = (string)$value['datatype'];
                    }
                    if ( self::valueCarriesData( $value ) )
                    {
                        $withValue[$identifier] = true;
                    }
                    if ( is_array( $value ) && isset( $value['files'] ) )
                    {
                        foreach ( $value['files'] as $entry )
                        {
                            $inventory['files'][] = array(
                                'object_id'    => $id,
                                'package_path' => is_array( $entry ) ? (string)( $entry['package_path'] ?? '' ) : (string)$entry,
                                'name'         => is_array( $entry ) && isset( $entry['name'] ) ? (string)$entry['name'] : '',
                            );
                        }
                    }
                }
            }
            $inventory['object_values'][$id] = array_keys( $withValue );
        }

        foreach ( $this->nodes() as $item )
        {
            $node = $item['node'];
            if ( !is_array( $node ) )
            {
                self::shapeError( 'nodes.jsonl', 'has a line that is not a JSON object' );
            }
            if ( !isset( $node['node_id'] ) )
            {
                continue;
            }
            foreach ( array( 'node_id', 'parent_node_id', 'contentobject_id', 'main_node_id', 'priority', 'sort_field', 'sort_order' ) as $key )
            {
                if ( isset( $node[$key] ) && !self::isIntLike( $node[$key] ) )
                {
                    self::shapeError( 'nodes.jsonl', "{$key} of a node is not a number" );
                }
            }
            $inventory['nodes'][(int)$node['node_id']] = array(
                'remote_id'        => self::optionalText( $node, 'remote_id', 'nodes.jsonl' ),
                'parent_node_id'   => isset( $node['parent_node_id'] ) ? (int)$node['parent_node_id'] : 0,
                'contentobject_id' => isset( $node['contentobject_id'] ) ? (int)$node['contentobject_id'] : 0,
            );
        }

        foreach ( glob( $this->dir . '/classes/*.json' ) ?: array() as $path )
        {
            $file  = 'classes/' . basename( $path );
            $base  = basename( $path, '.json' );
            $class = json_decode( (string)file_get_contents( $path ), true );
            if ( !is_array( $class ) )
            {
                self::shapeError( $file, 'is not a JSON object' );
            }
            if ( !isset( $class['id'] ) || !self::isIntLike( $class['id'] ) || !ctype_digit( $base ) || (int)$class['id'] !== (int)$base )
            {
                self::shapeError( $file, 'carries another id than its file name' );
            }
            $classId    = (int)$class['id'];
            $identifier = self::optionalText( $class, 'identifier', $file );
            $inventory['classes'][$classId] = array(
                'remote_id'  => self::optionalText( $class, 'remote_id', $file ),
                'identifier' => $identifier,
            );
            $inventory['class_ids'][$classId] = $identifier;
            foreach ( self::SERIALIZED_TEXT_FIELDS as $field )
            {
                self::optionalText( $class, $field, $file );
            }
            if ( !self::serializedFieldsSafe( $class ) )
            {
                $inventory['serialized_refused'][] = $classId;
            }
            $classAttributes = isset( $class['attributes'] ) ? $class['attributes'] : array();
            if ( !is_array( $classAttributes ) )
            {
                self::shapeError( $file, 'attributes is not a list' );
            }
            $datatypes = array();
            foreach ( $classAttributes as $attribute )
            {
                if ( !is_array( $attribute ) )
                {
                    self::shapeError( $file, 'an attribute is not a JSON object' );
                }
                $attributeIdentifier = self::optionalText( $attribute, 'identifier', $file );
                $datatype            = self::optionalText( $attribute, 'data_type_string', $file );
                if ( isset( $attribute['id'] ) && !self::isIntLike( $attribute['id'] ) )
                {
                    self::shapeError( $file, 'an attribute id is not a number' );
                }
                foreach ( self::SERIALIZED_TEXT_FIELDS as $field )
                {
                    self::optionalText( $attribute, $field, $file );
                }
                if ( !self::serializedFieldsSafe( $attribute ) && !in_array( $classId, $inventory['serialized_refused'], true ) )
                {
                    $inventory['serialized_refused'][] = $classId;
                }
                $datatypes[$attributeIdentifier] = $datatype;
                if ( $datatype !== '' && !isset( $inventory['datatypes'][$datatype] ) )
                {
                    $inventory['datatypes'][$datatype] = 'unknown';
                }
            }
            if ( $identifier !== '' )
            {
                $inventory['class_datatypes'][$identifier] = $datatypes;
            }
            if ( isset( $class['groups'] ) && !self::isListOfObjects( $class['groups'] ) )
            {
                self::shapeError( $file, 'groups is not a list of objects' );
            }
        }
        if ( isset( $this->manifest['datatypes'] ) && is_array( $this->manifest['datatypes'] ) )
        {
            foreach ( $this->manifest['datatypes'] as $datatype => $extension )
            {
                $inventory['datatypes'][(string)$datatype] = is_scalar( $extension ) ? (string)$extension : 'unknown';
            }
        }

        foreach ( $this->listFile( 'sections.json' ) as $row )
        {
            $inventory['sections'][self::rowId( $row, 'sections.json' )] = self::optionalText( $row, 'identifier', 'sections.json' );
            self::optionalText( $row, 'name', 'sections.json' );
        }
        foreach ( $this->listFile( 'languages.json' ) as $row )
        {
            $inventory['languages'][self::rowId( $row, 'languages.json' )] = self::optionalText( $row, 'locale', 'languages.json' );
        }
        foreach ( $this->listFile( 'states.json' ) as $group )
        {
            $groupId = self::rowId( $group, 'states.json' );
            $inventory['state_groups'][$groupId] = self::optionalText( $group, 'identifier', 'states.json' );
            $states = isset( $group['states'] ) ? $group['states'] : array();
            if ( !self::isListOfObjects( $states ) )
            {
                self::shapeError( 'states.json', 'states of a group is not a list of objects' );
            }
            foreach ( $states as $state )
            {
                $inventory['states'][self::rowId( $state, 'states.json' )] = array(
                    'group_id'   => $groupId,
                    'identifier' => self::optionalText( $state, 'identifier', 'states.json' ),
                );
            }
        }
        foreach ( $this->listFile( 'roles.json' ) as $row )
        {
            $roleId = self::rowId( $row, 'roles.json' );
            $inventory['roles'][$roleId] = self::optionalText( $row, 'name', 'roles.json' );
            $inventory['role_policies'][$roleId] = array();
            $policies = isset( $row['policies'] ) ? $row['policies'] : array();
            if ( !self::isListOfObjects( $policies ) )
            {
                self::shapeError( 'roles.json', 'policies is not a list of objects' );
            }
            foreach ( $policies as $policy )
            {
                $module   = self::optionalText( $policy, 'module', 'roles.json' );
                $function = self::optionalText( $policy, 'function', 'roles.json' );
                if ( isset( $policy['limitations'] ) )
                {
                    if ( !is_array( $policy['limitations'] ) )
                    {
                        self::shapeError( 'roles.json', 'limitations is not an object' );
                    }
                    foreach ( $policy['limitations'] as $values )
                    {
                        foreach ( is_array( $values ) ? $values : array( $values ) as $value )
                        {
                            if ( !is_scalar( $value ) )
                            {
                                self::shapeError( 'roles.json', 'a limitation value is not a text or number' );
                            }
                        }
                    }
                }
                $inventory['role_policies'][$roleId][] = $module . '/' . $function;
            }
            $assignments = isset( $row['assignments'] ) ? $row['assignments'] : array();
            if ( !self::isListOfObjects( $assignments ) )
            {
                self::shapeError( 'roles.json', 'assignments is not a list of objects' );
            }
            foreach ( $assignments as $assignment )
            {
                if ( !isset( $assignment['contentobject_id'] ) || !self::isIntLike( $assignment['contentobject_id'] ) )
                {
                    self::shapeError( 'roles.json', 'an assignment has no contentobject_id' );
                }
                self::optionalText( $assignment, 'limit_identifier', 'roles.json' );
                if ( isset( $assignment['limit_value'] ) && !is_scalar( $assignment['limit_value'] ) )
                {
                    self::shapeError( 'roles.json', 'limit_value of an assignment is not a text' );
                }
                $inventory['role_assignments'][] = array( 'role_id' => $roleId, 'object_id' => (int)$assignment['contentobject_id'] );
            }
        }
        foreach ( array( 'url_aliases.json', 'wildcards.json' ) as $list )
        {
            foreach ( $this->listFile( $list ) as $row )
            {
                foreach ( $row as $value )
                {
                    if ( !is_scalar( $value ) && $value !== null )
                    {
                        self::shapeError( $list, 'holds an entry with a value that is not a text or number' );
                    }
                }
            }
        }
        foreach ( glob( $this->dir . '/tables/*.json' ) ?: array() as $path )
        {
            $file  = 'tables/' . basename( $path );
            $table = json_decode( (string)file_get_contents( $path ), true );
            if ( !is_array( $table ) )
            {
                self::shapeError( $file, 'is not a JSON object' );
            }
            self::optionalText( $table, 'mode', $file );
            foreach ( array( 'columns', 'key' ) as $key )
            {
                if ( isset( $table[$key] ) && ( !is_array( $table[$key] ) || array_filter( $table[$key], static function ( $c ) { return !is_string( $c ); } ) ) )
                {
                    self::shapeError( $file, "{$key} is not a list of column names" );
                }
            }
            if ( isset( $table['id_column'] ) && !is_array( $table['id_column'] ) )
            {
                self::shapeError( $file, 'id_column is not an object' );
            }
            if ( isset( $table['rows'] ) && !is_array( $table['rows'] ) )
            {
                self::shapeError( $file, 'rows is not a list' );
            }
        }

        return $inventory;
    }

    /** Text fields of class and attribute rows the kernel unserializes or stores as text. */
    const SERIALIZED_TEXT_FIELDS = array( 'serialized_name_list', 'serialized_description_list', 'serialized_data_text' );

    /**
     * Whether the serialized_* fields of a class or attribute row are
     * serialized lists of texts (the kernel unserializes them without a
     * class list).
     */
    private static function serializedFieldsSafe( array $row )
    {
        if ( !class_exists( 'expMcpDatasetImportGuard' ) )
        {
            return true;
        }
        try
        {
            expMcpDatasetImportGuard::sanitizeSerializedFields( $row );
        }
        catch ( InvalidArgumentException $e )
        {
            return false;
        }
        return true;
    }

    /**
     * Whether a package value carries something to write (not dropped, not empty).
     */
    public static function valueCarriesData( $value )
    {
        if ( is_array( $value ) )
        {
            if ( !empty( $value['dropped'] ) )
            {
                return false;
            }
            return ( isset( $value['serialized'] ) && (string)$value['serialized'] !== '' )
                || ( isset( $value['string'] ) && (string)$value['string'] !== '' )
                || !empty( $value['files'] );
        }

        return $value !== null && (string)$value !== '';
    }

    private function checkValue( $value, $file )
    {
        if ( $value === null || is_string( $value ) || is_int( $value ) || is_float( $value ) || is_bool( $value ) )
        {
            return;
        }
        if ( !is_array( $value ) )
        {
            self::shapeError( $file, 'a value is neither a text nor an object' );
        }
        foreach ( array( 'serialized', 'string', 'datatype' ) as $key )
        {
            if ( isset( $value[$key] ) && !is_scalar( $value[$key] ) )
            {
                self::shapeError( $file, "{$key} of a value is not a text" );
            }
        }
        if ( isset( $value['files'] ) )
        {
            if ( !is_array( $value['files'] ) )
            {
                self::shapeError( $file, 'files of a value is not an object' );
            }
            foreach ( $value['files'] as $entry )
            {
                if ( is_string( $entry ) )
                {
                    continue;
                }
                if ( !is_array( $entry ) || ( isset( $entry['package_path'] ) && !is_string( $entry['package_path'] ) )
                     || ( isset( $entry['name'] ) && !is_string( $entry['name'] ) ) )
                {
                    self::shapeError( $file, 'a file entry of a value is not a path or an object of texts' );
                }
            }
        }
    }

    /**
     * A list file of objects (sections.json, ...); absent = empty.
     *
     * @return array[]
     */
    private function listFile( $relative )
    {
        $list = $this->readJson( $relative, array() );
        if ( !self::isListOfObjects( $list ) )
        {
            self::shapeError( $relative, 'is not a list of JSON objects' );
        }

        return $list;
    }

    private static function isListOfObjects( $list )
    {
        if ( !is_array( $list ) )
        {
            return false;
        }
        foreach ( $list as $row )
        {
            if ( !is_array( $row ) )
            {
                return false;
            }
        }

        return true;
    }

    private static function rowId( array $row, $file )
    {
        if ( !isset( $row['id'] ) || !self::isIntLike( $row['id'] ) )
        {
            self::shapeError( $file, 'has an entry without a numeric id' );
        }

        return (int)$row['id'];
    }

    /**
     * A text field of a row: '' when absent; a number is taken as its text;
     * anything else (a list, an object) is refused.
     */
    private static function optionalText( array $row, $key, $file )
    {
        if ( !array_key_exists( $key, $row ) || $row[$key] === null )
        {
            return '';
        }
        if ( is_string( $row[$key] ) || is_int( $row[$key] ) || is_float( $row[$key] ) )
        {
            return (string)$row[$key];
        }
        self::shapeError( $file, "{$key} is not a text" );
    }

    /**
     * An integer, or a string of digits (a JSON id written as text).
     */
    public static function isIntLike( $value )
    {
        return is_int( $value ) || ( is_string( $value ) && preg_match( '/^-?\d{1,18}\z/', $value ) === 1 );
    }

    /**
     * @throws RuntimeException
     */
    private static function shapeError( $file, $what )
    {
        throw new RuntimeException( "Package file {$file} is refused: it {$what}." );
    }

    /**
     * The sha256 of the extracted manifest.json (what a resumed run
     * compares with the value it stored after the full verification).
     */
    public function manifestChecksum()
    {
        return (string)hash_file( 'sha256', $this->dir . '/' . self::MANIFEST );
    }

    /**
     * Rejects anything that could leave the run directory.
     */
    public static function assertSafePath( $name )
    {
        $name = (string)$name;
        if ( $name === ''
             || strpos( $name, "\0" ) !== false
             || strpos( $name, '\\' ) !== false
             || $name[0] === '/'
             || preg_match( '#^[A-Za-z]:#', $name )
             || in_array( '..', explode( '/', $name ), true )
             || in_array( '.', explode( '/', $name ), true ) )
        {
            throw new RuntimeException( 'Unsafe path in package: ' . json_encode( $name ) );
        }
    }

    private static function parseManifest( $json )
    {
        $manifest = json_decode( (string)$json, true );
        if ( !is_array( $manifest ) )
        {
            throw new RuntimeException( 'manifest.json is not a JSON object.' );
        }
        if ( !isset( $manifest['format'] ) || (int)$manifest['format'] !== self::FORMAT_VERSION )
        {
            $format = isset( $manifest['format'] ) ? json_encode( $manifest['format'] ) : 'none';
            throw new RuntimeException( "Unsupported package format {$format}; this reader knows format " . self::FORMAT_VERSION . '.' );
        }
        self::manifestFiles( $manifest ); // validates the file list
        return $manifest;
    }

    /**
     * @return array path => array( 'sha256' => hex, 'bytes' => int|null )
     */
    private static function manifestFiles( array $manifest )
    {
        $raw = array();
        if ( isset( $manifest['files'] ) && is_array( $manifest['files'] ) )
        {
            foreach ( $manifest['files'] as $path => $entry )
            {
                $raw[] = array( 'path' => $path ) + ( is_array( $entry ) ? $entry : array( 'sha256' => $entry ) );
            }
        }
        elseif ( isset( $manifest['entries'] ) && is_array( $manifest['entries'] ) )
        {
            $raw = $manifest['entries'];
        }
        else
        {
            throw new RuntimeException( 'manifest.json lists no files.' );
        }

        $files = array();
        foreach ( $raw as $entry )
        {
            $path = isset( $entry['path'] ) ? (string)$entry['path'] : '';
            self::assertSafePath( $path );
            if ( $path === self::MANIFEST )
            {
                continue;
            }
            $sha = isset( $entry['sha256'] ) ? strtolower( (string)$entry['sha256'] ) : '';
            if ( !preg_match( '/^[0-9a-f]{64}$/', $sha ) )
            {
                throw new RuntimeException( "Manifest entry '{$path}' has no valid sha256." );
            }
            if ( isset( $files[$path] ) )
            {
                throw new RuntimeException( "Manifest lists '{$path}' twice." );
            }
            $files[$path] = array(
                'sha256' => $sha,
                'bytes'  => isset( $entry['bytes'] ) ? (int)$entry['bytes'] : null,
            );
        }
        return $files;
    }

    /**
     * Streams one entry, optionally into $target (created exclusively), and
     * returns its sha256.
     */
    private static function copyEntry( ZipArchive $zip, $name, $target, $maxBytes )
    {
        $in = $zip->getStream( $name );
        if ( $in === false )
        {
            throw new RuntimeException( "Cannot read entry '{$name}'." );
        }
        $out = null;
        if ( $target !== null )
        {
            $out = fopen( $target, 'xb' );
            if ( $out === false )
            {
                fclose( $in );
                throw new RuntimeException( "Cannot write entry '{$name}'." );
            }
        }
        $hash  = hash_init( 'sha256' );
        $bytes = 0;
        try
        {
            while ( !feof( $in ) )
            {
                $chunk = fread( $in, 65536 );
                if ( $chunk === false )
                {
                    throw new RuntimeException( "Cannot read entry '{$name}'." );
                }
                $bytes += strlen( $chunk );
                if ( $bytes > $maxBytes )
                {
                    throw new RuntimeException( "Entry '{$name}' unpacks to more than {$maxBytes} bytes." );
                }
                hash_update( $hash, $chunk );
                if ( $out !== null && fwrite( $out, $chunk ) !== strlen( $chunk ) )
                {
                    throw new RuntimeException( "Cannot write entry '{$name}'." );
                }
            }
        }
        finally
        {
            fclose( $in );
            if ( $out !== null )
            {
                fclose( $out );
            }
        }
        return hash_final( $hash );
    }

    private static function prepareRunDir( $runDir )
    {
        if ( is_dir( $runDir ) )
        {
            $left = array_diff( scandir( $runDir ) ?: array(), array( '.', '..' ) );
            if ( $left )
            {
                throw new RuntimeException( 'The run directory is not empty; refusing to extract over it.' );
            }
            return;
        }
        if ( !mkdir( $runDir, 0770, true ) && !is_dir( $runDir ) )
        {
            throw new RuntimeException( 'Cannot create the run directory.' );
        }
    }
}
