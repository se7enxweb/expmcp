<?php
/**
 * Stands in for eZPackage where datatype code expects one.
 *
 * eZDataType::serializeContentObjectAttribute() and
 * unserializeContentObjectAttribute() take a package and use two of its
 * methods: appendSimpleFile( $key, $path ) on export (ezbinaryfiletype.php,
 * ezmediatype.php, ezimagetype.php) and simpleFilePath( $key ) on import.
 *
 * **Export mode** only records which file the datatype wanted to append. It
 * never reads, copies or stats the file: an original must not enter a
 * dataset package. The serializer reads the record (recordedFiles()) and
 * passes it to the anonymizer as the value's `files[<key>]['source']`,
 * where the handler replaces it by a placeholder.
 *
 * **Import mode** answers simpleFilePath() from a map key => path relative
 * to the extracted package (`files/<sha1>.<ext>`), the map the handlers
 * wrote into the object JSON. A key that is not in the map, or a path that
 * would leave the package directory, answers null (the datatypes then skip
 * the file and the importer reports the rejected value).
 *
 * **Named copies.** Some datatypes take the stored file name from the path
 * they are given: eZImageAliasHandler::initializeFromFile() records
 * basename( $path ) as `original_filename`. A package file is called
 * `files/<sha1>.<ext>`, the name the value should carry is in
 * `files[<key>]['name']` (`file-<n>.<ext>`). With a name for a key,
 * simpleFilePath() answers a copy under that name in a staging directory
 * (default `<baseDir>/.staged/<key>/<name>`), made on first request.
 * clearStaged() removes the copies once the datatype has copied the file
 * into storage. The package files themselves are never changed.
 *
 * **Untrusted names.** The package path must be files/<plain name> and both
 * it and the name the datatype sees must carry an extension of
 * expMcpDatasetImportGuard::FILE_EXTENSIONS, with no script or markup part
 * anywhere in the name ("file-1.php", "x.php.pdf", "a.svg"): the datatypes
 * keep the extension when they copy the file into var/storage, which the
 * web server serves. Anything else answers null, and the importer reports
 * the value as rejected.
 *
 * Kernel-free.
 */
class expMcpDatasetPackageShim
{
    const MODE_EXPORT = 'export';
    const MODE_IMPORT = 'import';

    /** @var string */
    private $mode;

    /** @var string */
    private $baseDir;

    /** @var array<string, string> key => recorded source path (export) */
    private $recorded = array();

    /** @var array<string, string> key => package-relative path (import) */
    private $map = array();

    /** @var array<string, string> key => file name the datatype should see (import) */
    private $names = array();

    /** @var string directory for named copies (import) */
    private $stagingDir;

    /** @var array<string, bool> staged copies made since the last clearStaged(), path => true */
    private $staged = array();

    /**
     * @param string $mode    MODE_EXPORT or MODE_IMPORT
     * @param string $baseDir import: the directory the package was extracted to
     * @param string|null $stagingDir import: where named copies go, default <baseDir>/.staged
     */
    public function __construct( $mode = self::MODE_EXPORT, $baseDir = '', ?string $stagingDir = null )
    {
        if ( $mode !== self::MODE_EXPORT && $mode !== self::MODE_IMPORT )
        {
            throw new InvalidArgumentException( 'Package shim mode must be export or import' );
        }
        $this->mode    = $mode;
        $this->baseDir = rtrim( (string)$baseDir, '/' );
        $this->stagingDir = $stagingDir !== null && $stagingDir !== '' ? rtrim( $stagingDir, '/' ) : $this->baseDir . '/.staged';
    }

    /** @return string */
    public function mode()
    {
        return $this->mode;
    }

    /**
     * eZPackage API. Export: record only, nothing is read. Import: refused.
     *
     * @param string $key
     * @param string $path
     * @return bool
     */
    public function appendSimpleFile( $key, $path )
    {
        if ( $this->mode !== self::MODE_EXPORT )
        {
            return false;
        }
        $this->recorded[(string)$key] = (string)$path;

        return true;
    }

    /**
     * Files recorded since the last reset(), key => source path.
     *
     * @return array<string, string>
     */
    public function recordedFiles()
    {
        return $this->recorded;
    }

    /**
     * Forget the recorded files (call per attribute, so each value gets only
     * its own files).
     */
    public function reset()
    {
        $this->recorded = array();
    }

    /**
     * Import: the key => package path map.
     *
     * @param array<string, string> $map e.g. array( '<sha1>' => 'files/<sha1>.pdf' )
     * @param array<string, string> $names optional key => file name the datatype should
     *                                     see (e.g. 'file-3.pdf'); a name that is not a plain
     *                                     file name is ignored and the package path answered
     */
    public function setFileMap( array $map, array $names = array() )
    {
        $this->map   = array();
        $this->names = array();
        foreach ( $map as $key => $path )
        {
            $this->map[(string)$key] = (string)$path;
        }
        foreach ( $names as $key => $name )
        {
            $name = (string)$name;
            if ( isset( $this->map[(string)$key] ) && self::isPlainName( $name ) )
            {
                $this->names[(string)$key] = $name;
            }
        }
    }

    /**
     * Import: the map of ONE attribute value, from its `files` entry as the
     * object JSON carries it: key => array( 'package_path' => 'files/<sha1>.<ext>',
     * 'name' => 'file-<n>.<ext>', ... ) or key => 'files/<sha1>.<ext>'.
     * Set per value, not per object: two placeholders with equal bytes share
     * a key, but each value has its own file name.
     *
     * @param array $files
     * @return int the number of keys mapped
     */
    public function setValueFiles( array $files )
    {
        $map   = array();
        $names = array();
        foreach ( $files as $key => $entry )
        {
            if ( is_array( $entry ) )
            {
                if ( isset( $entry['package_path'] ) && is_string( $entry['package_path'] ) )
                {
                    $map[(string)$key] = $entry['package_path'];
                    if ( isset( $entry['name'] ) && is_string( $entry['name'] ) )
                    {
                        $names[(string)$key] = $entry['name'];
                    }
                }
            }
            elseif ( is_string( $entry ) )
            {
                $map[(string)$key] = $entry;
            }
        }
        $this->setFileMap( $map, $names );

        return count( $this->map );
    }

    /**
     * Removes the named copies made since the last call. The datatypes copy
     * the file into storage, so the copy is no longer needed afterwards.
     *
     * @return int the number of copies removed
     */
    public function clearStaged()
    {
        $removed = 0;
        foreach ( array_keys( $this->staged ) as $path )
        {
            if ( is_file( $path ) && @unlink( $path ) )
            {
                $removed++;
            }
            @rmdir( dirname( $path ) );
        }
        $this->staged = array();
        if ( is_dir( $this->stagingDir ) )
        {
            @rmdir( $this->stagingDir );
        }

        return $removed;
    }

    /**
     * @param string $name
     * @return bool whether $name is a file name without any directory part
     */
    private static function isPlainName( $name )
    {
        return $name !== '' && $name !== '.' && $name !== '..' && strlen( $name ) <= 200
            && preg_match( '#^[A-Za-z0-9][A-Za-z0-9._-]*\z#', $name ) === 1
            && expMcpDatasetImportGuard::fileNameAllowed( $name );
    }

    /**
     * eZPackage API. Import: the absolute path of the file for $key.
     *
     * @param string $key
     * @return string|null
     */
    public function simpleFilePath( $key )
    {
        if ( $this->mode !== self::MODE_IMPORT || !isset( $this->map[(string)$key] ) )
        {
            return null;
        }
        $key      = (string)$key;
        $relative = $this->map[$key];
        if ( !expMcpDatasetImportGuard::packageFilePathAllowed( $relative ) )
        {
            return null;
        }
        $path = $this->baseDir . '/' . $relative;
        if ( is_link( $path ) )
        {
            return null;
        }
        if ( !isset( $this->names[$key] ) || $this->names[$key] === basename( $path ) || !is_file( $path ) )
        {
            return $path;
        }

        return $this->stagedCopy( $key, $path, $this->names[$key] );
    }

    /**
     * The copy of $path named $name, made once per key.
     *
     * @return string the copy, or $path when it could not be made
     */
    private function stagedCopy( $key, $path, $name )
    {
        $dir    = $this->stagingDir . '/' . sha1( $key );
        $target = $dir . '/' . $name;
        if ( isset( $this->staged[$target] ) && is_file( $target ) )
        {
            return $target;
        }
        if ( !is_dir( $dir ) && !@mkdir( $dir, 0700, true ) && !is_dir( $dir ) )
        {
            return $path;
        }
        if ( !@copy( $path, $target ) )
        {
            return $path;
        }
        $this->staged[$target] = true;

        return $target;
    }
}
