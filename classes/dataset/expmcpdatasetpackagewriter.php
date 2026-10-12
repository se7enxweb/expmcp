<?php
/**
 * The staging directory of a dataset export and the ZIP made from it.
 *
 * Everything of the package is written below the staging directory first
 * (JSON documents, nodes.jsonl and the streamed nodes.json, the placeholder
 * files the file factory generated under files/). build() then checks the
 * files, writes manifest.json and packs the ZIP.
 *
 * **Format** (the contract with expMcpDatasetPackageReader):
 *
 *   manifest.json   format (1), generator, version, created, source_host_hash,
 *                   rule_file (name, checksum), mode, counts, seeds, languages,
 *                   datatypes (datatype => extension or "kernel"),
 *                   files (path => sha256, bytes) for every other entry
 *   objects/<id>.json, nodes.jsonl, nodes.json, classes/<id>.json,
 *   sections.json, languages.json, states.json, roles.json, ini_refs.json,
 *   tables/<name>.json, wildcards.json, url_aliases.json,
 *   files/<sha1>.<ext>, report.json, report.md
 *
 * **No original file.** The writer never copies anything from outside the
 * staging directory. Before packing, every entry under files/ must be named
 * by the sha1 of its own content (what the file factory writes) and must be
 * referenced by an object document as a generated placeholder; unreferenced
 * placeholders are removed, anything else stops the build.
 *
 * **Resumable.** The ZIP is written under a temporary name (<zip>.part) and
 * renamed when it is complete, so a run killed while packing leaves no
 * half package under the final name; a stale .part is removed on the next
 * attempt. adoptPackage() recognises a complete package of an earlier
 * attempt by its manifest and entry checksums.
 *
 * bytesWritten() counts what this writer wrote, so the exporter can keep a
 * running package size without walking the staging directory.
 *
 * Kernel-free. Needs ext-zip.
 */
class expMcpDatasetPackageWriter
{
    const FORMAT = 1;

    const GENERATOR = 'expmcp';

    const VERSION = '4.0.0';

    const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /** @var string */
    private $dir;

    /** @var int */
    private $written = 0;

    /**
     * @param string $stagingDir created when missing
     */
    public function __construct( $stagingDir )
    {
        $this->dir = rtrim( (string)$stagingDir, '/' );
        if ( $this->dir === '' )
        {
            throw new InvalidArgumentException( 'The staging directory must not be empty.' );
        }
        if ( !is_dir( $this->dir ) && !@mkdir( $this->dir, 0750, true ) && !is_dir( $this->dir ) )
        {
            throw new RuntimeException( 'Cannot create the staging directory.' );
        }
    }

    public function stagingDir()
    {
        return $this->dir;
    }

    /**
     * Absolute path of a package entry; refuses anything leaving the staging directory.
     */
    public function path( $relative )
    {
        $relative = (string)$relative;
        if ( $relative === '' || $relative[0] === '/' || strpos( $relative, '\\' ) !== false || strpos( $relative, "\0" ) !== false
            || in_array( '..', explode( '/', $relative ), true ) || in_array( '.', explode( '/', $relative ), true ) )
        {
            throw new InvalidArgumentException( 'Unsafe package path.' );
        }

        return $this->dir . '/' . $relative;
    }

    /**
     * @return int bytes written
     */
    public function writeJson( $relative, $data, $pretty = true )
    {
        $json = json_encode( $data, self::JSON_FLAGS | ( $pretty ? JSON_PRETTY_PRINT : 0 ) | JSON_THROW_ON_ERROR ) . "\n";

        return $this->writeRaw( $relative, $json );
    }

    /**
     * @return int bytes written
     */
    public function writeRaw( $relative, $content )
    {
        $path = $this->path( $relative );
        $dir = dirname( $path );
        if ( !is_dir( $dir ) && !@mkdir( $dir, 0750, true ) && !is_dir( $dir ) )
        {
            throw new RuntimeException( "Cannot create the directory for '{$relative}'." );
        }
        $tmp = $path . '.tmp';
        if ( file_put_contents( $tmp, (string)$content ) !== strlen( (string)$content ) || !rename( $tmp, $path ) )
        {
            @unlink( $tmp );
            throw new RuntimeException( "Cannot write '{$relative}'." );
        }
        $this->written += strlen( (string)$content );

        return strlen( (string)$content );
    }

    /**
     * Bytes this writer instance has written (JSON documents, node files,
     * streamed tables).
     *
     * @return int
     */
    public function bytesWritten()
    {
        return $this->written;
    }

    /**
     * Counts bytes written past the writer (a streamed file the caller
     * appends to itself).
     *
     * @param int $bytes
     */
    public function addWritten( $bytes )
    {
        $this->written += max( 0, (int)$bytes );
    }

    public function exists( $relative )
    {
        return is_file( $this->path( $relative ) );
    }

    /**
     * A staged JSON document, or $default when it is missing or unreadable.
     *
     * @return mixed
     */
    public function readJson( $relative, $default = array() )
    {
        $path = $this->path( $relative );
        if ( !is_file( $path ) )
        {
            return $default;
        }
        $data = json_decode( (string)file_get_contents( $path ), true );

        return is_array( $data ) ? $data : $default;
    }

    /**
     * Writes nodes.jsonl (one node per line) and nodes.json (the same as a
     * streamed array), in the order given (path order).
     *
     * @param iterable $nodes
     * @return int number of nodes
     */
    public function writeNodes( $nodes )
    {
        $lines = fopen( $this->path( 'nodes.jsonl' ), 'wb' );
        $array = fopen( $this->path( 'nodes.json' ), 'wb' );
        if ( $lines === false || $array === false )
        {
            throw new RuntimeException( 'Cannot write the node files.' );
        }
        $n = 0;
        fwrite( $array, "[\n" );
        $this->written += 2;
        foreach ( $nodes as $node )
        {
            $json = json_encode( $node, self::JSON_FLAGS | JSON_THROW_ON_ERROR );
            fwrite( $lines, $json . "\n" );
            fwrite( $array, ( $n > 0 ? ",\n" : '' ) . $json );
            $this->written += 2 * strlen( $json ) + 3;
            $n++;
        }
        fwrite( $array, "\n]\n" );
        $this->written += 3;
        fclose( $lines );
        fclose( $array );

        return $n;
    }

    /** Total bytes below the staging directory. */
    public function stagedBytes()
    {
        $bytes = 0;
        foreach ( $this->entries() as $relative )
        {
            $bytes += (int)filesize( $this->dir . '/' . $relative );
        }

        return $bytes;
    }

    /**
     * Package-relative paths of every staged file, sorted (manifest.json excluded).
     *
     * @return string[]
     */
    public function entries()
    {
        $out = array();
        if ( !is_dir( $this->dir ) )
        {
            return $out;
        }
        $iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->dir, FilesystemIterator::SKIP_DOTS ) );
        foreach ( $iterator as $file )
        {
            if ( $file->isFile() )
            {
                $relative = ltrim( substr( $file->getPathname(), strlen( $this->dir ) ), '/' );
                if ( $relative !== 'manifest.json' && substr( $relative, -4 ) !== '.tmp' )
                {
                    $out[] = $relative;
                }
            }
        }
        sort( $out );

        return $out;
    }

    /**
     * files/ entries referenced by the object documents.
     *
     * @return array<string, bool>
     */
    public function referencedFiles()
    {
        $out = array();
        foreach ( glob( $this->dir . '/objects/*.json' ) ?: array() as $file )
        {
            $doc = json_decode( (string)file_get_contents( $file ), true );
            foreach ( (array)( $doc['attributes'] ?? array() ) as $values )
            {
                foreach ( (array)$values as $entry )
                {
                    foreach ( (array)( $entry['files'] ?? array() ) as $info )
                    {
                        if ( isset( $info['package_path'] ) )
                        {
                            $out[(string)$info['package_path']] = true;
                        }
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Checks the files/ directory (see class comment).
     *
     * @return array 'files' => int kept, 'removed' => int unreferenced placeholders removed
     * @throws RuntimeException on a file that is not a generated placeholder or a missing one
     */
    public function verifyFiles()
    {
        $referenced = $this->referencedFiles();
        $kept = 0;
        $removed = 0;
        foreach ( $this->entries() as $relative )
        {
            if ( strncmp( $relative, 'files/', 6 ) !== 0 )
            {
                continue;
            }
            if ( !preg_match( '#^files/([0-9a-f]{40})(\.[a-z0-9]+)?$#', $relative, $m ) || sha1_file( $this->dir . '/' . $relative ) !== $m[1] )
            {
                throw new RuntimeException( "'{$relative}' is not a generated placeholder; refusing to pack it." );
            }
            if ( !isset( $referenced[$relative] ) )
            {
                @unlink( $this->dir . '/' . $relative );
                $removed++;
                continue;
            }
            $kept++;
        }
        foreach ( array_keys( $referenced ) as $relative )
        {
            if ( !is_file( $this->dir . '/' . $relative ) )
            {
                throw new RuntimeException( "The placeholder '{$relative}' is referenced but missing." );
            }
        }

        return array( 'files' => $kept, 'removed' => $removed );
    }

    /**
     * The manifest for the staged entries.
     *
     * @param array $meta generator facts (rule_file, mode, counts, seeds, languages, datatypes, source_host_hash, ...)
     * @return array
     */
    public function manifest( array $meta )
    {
        $files = array();
        foreach ( $this->entries() as $relative )
        {
            $path = $this->dir . '/' . $relative;
            $files[$relative] = array( 'sha256' => hash_file( 'sha256', $path ), 'bytes' => (int)filesize( $path ) );
        }

        return array(
            'format'    => self::FORMAT,
            'generator' => self::GENERATOR,
            'version'   => self::VERSION,
            'created'   => gmdate( 'c' ),
        ) + $meta + array( 'files' => $files );
    }

    /**
     * Verifies the files, writes manifest.json and packs the ZIP.
     *
     * @param string $zipPath target file (must not exist)
     * @param array  $meta    see manifest()
     * @return array 'path', 'sha256', 'bytes', 'entries', 'manifest'
     * @throws RuntimeException
     */
    public function build( $zipPath, array $meta )
    {
        if ( !class_exists( 'ZipArchive' ) )
        {
            throw new RuntimeException( 'The PHP extension zip is required to write dataset packages.' );
        }
        if ( file_exists( $zipPath ) )
        {
            throw new RuntimeException( 'The package file exists already.' );
        }
        $this->verifyFiles();
        $manifest = $this->manifest( $meta );
        $this->writeJson( 'manifest.json', $manifest );

        $dir = dirname( $zipPath );
        if ( !is_dir( $dir ) && !@mkdir( $dir, 0750, true ) && !is_dir( $dir ) )
        {
            throw new RuntimeException( 'Cannot create the package directory.' );
        }
        $part = $zipPath . '.part';
        if ( file_exists( $part ) )
        {
            @unlink( $part );
        }
        $zip = new ZipArchive();
        if ( $zip->open( $part, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true )
        {
            throw new RuntimeException( 'Cannot create the package file.' );
        }
        $zip->addFile( $this->dir . '/manifest.json', 'manifest.json' );
        $count = 1;
        foreach ( array_keys( $manifest['files'] ) as $relative )
        {
            if ( !$zip->addFile( $this->dir . '/' . $relative, $relative ) )
            {
                $zip->close();
                @unlink( $part );
                throw new RuntimeException( "Cannot add '{$relative}' to the package." );
            }
            $count++;
        }
        if ( !$zip->close() )
        {
            @unlink( $part );
            throw new RuntimeException( 'Cannot finish the package file.' );
        }
        @chmod( $part, 0640 );
        if ( file_exists( $zipPath ) || !@rename( $part, $zipPath ) )
        {
            @unlink( $part );
            throw new RuntimeException( 'Cannot move the finished package into place.' );
        }

        return array(
            'path'     => $zipPath,
            'sha256'   => hash_file( 'sha256', $zipPath ),
            'bytes'    => (int)filesize( $zipPath ),
            'entries'  => $count,
            'manifest' => $manifest,
        );
    }

    /**
     * A package an earlier attempt finished under $zipPath (the process ended
     * between the rename and the bookkeeping): adopted when its manifest is
     * the staged manifest.json byte for byte and every entry has the size
     * and sha256 the manifest names. Null when it is not complete or not
     * this run's; the caller then removes it and builds again.
     *
     * @param string $zipPath
     * @return array|null as build()
     */
    public function adoptPackage( $zipPath )
    {
        $staged = $this->dir . '/manifest.json';
        if ( !class_exists( 'ZipArchive' ) || !is_file( $zipPath ) || !is_file( $staged ) )
        {
            return null;
        }
        $zip = new ZipArchive();
        if ( $zip->open( $zipPath, ZipArchive::RDONLY ) !== true )
        {
            return null;
        }
        $ok = $zip->getFromName( 'manifest.json' ) === (string)file_get_contents( $staged );
        $manifest = $ok ? json_decode( (string)file_get_contents( $staged ), true ) : null;
        $ok = $ok && is_array( $manifest ) && isset( $manifest['files'] ) && is_array( $manifest['files'] )
            && $zip->numFiles === count( $manifest['files'] ) + 1;
        if ( $ok )
        {
            foreach ( $manifest['files'] as $relative => $info )
            {
                $stream = $zip->getStream( (string)$relative );
                if ( $stream === false )
                {
                    $ok = false;
                    break;
                }
                $hash = hash_init( 'sha256' );
                $bytes = 0;
                while ( !feof( $stream ) )
                {
                    $chunk = (string)fread( $stream, 1048576 );
                    $bytes += strlen( $chunk );
                    hash_update( $hash, $chunk );
                }
                fclose( $stream );
                if ( hash_final( $hash ) !== (string)( $info['sha256'] ?? '' ) || $bytes !== (int)( $info['bytes'] ?? -1 ) )
                {
                    $ok = false;
                    break;
                }
            }
        }
        $count = $zip->numFiles;
        $zip->close();
        if ( !$ok )
        {
            return null;
        }

        return array(
            'path'     => $zipPath,
            'sha256'   => hash_file( 'sha256', $zipPath ),
            'bytes'    => (int)filesize( $zipPath ),
            'entries'  => $count,
            'manifest' => $manifest,
        );
    }

    /**
     * sha256 of the source host and site URL with a random per-package salt
     * that is not stored: packages of one source cannot be linked by it, and
     * no host name can be recovered from it.
     *
     * @param string $host
     * @param string $siteUrl
     * @return string
     */
    public static function sourceHostHash( $host, $siteUrl )
    {
        return hash( 'sha256', bin2hex( random_bytes( 16 ) ) . '|' . strtolower( (string)$host ) . '|' . strtolower( (string)$siteUrl ) );
    }
}
