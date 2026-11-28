<?php
/**
 * The rules that keep an untrusted dataset package from doing more than
 * creating content: shared by the importer, its steps, the class codec and
 * the write tools that offer the same fixed-id paths.
 *
 *   - **Denied datatypes.** Datatypes whose storing or publishing has side
 *     effects beyond the content: ezinisetting writes INI files on publish
 *     (kernel/classes/datatypes/ezinisetting/ezinisettingtype.php, onPublish()
 *     from data_text1-3 of the class attribute and the value), ezuser
 *     creates or overwrites accounts (login, e-mail, password hash),
 *     ezpackage installs and records packages and writes design settings,
 *     ezsubtreesubscription creates notification rules for the current user.
 *     The list is the union of DENIED_DATATYPES and the datatypes the export
 *     never writes (expMcpDatasetDropHandler::TYPES). Datatypes with only
 *     content side effects (ezurl registers URLs, ezidentifier counts,
 *     ezobjectrelationlist and ezxmltext link objects, the file datatypes
 *     copy files into storage) stay allowed.
 *   - **Serialized PHP.** serialized_name_list, serialized_description_list
 *     and serialized_data_text are passed to unserialize() without an
 *     allowed_classes list by the kernel (eZSerializedObjectNameList). A
 *     package value is accepted only when it unserializes, with classes
 *     forbidden, to an array of scalars; it is then serialized again, so
 *     the kernel never sees the package bytes.
 *   - **Package files.** A file of a value must live below files/ and carry
 *     an extension of FILE_EXTENSIONS. A name part a web server executes
 *     (php, phtml, phar, cgi, shtml, .htaccess, ...; in any position:
 *     "x.php.pdf") refuses the whole package; active content a browser runs
 *     when var/storage serves it (svg, html, js, xml, ...) and any other
 *     extension off the list only refuses that value.
 *   - **Database errors.** eZDB's default error handling stops the process
 *     (exit) when a query fails inside a transaction
 *     (eZDBInterface::reportError()). withDbExceptions() switches the handle
 *     to exceptions for the duration of a call and restores the mode it
 *     found afterwards; rollbackTo() closes what a failed call left open.
 *
 * Kernel-free except where a method says otherwise.
 */
class expMcpDatasetImportGuard
{
    /** Datatypes an import never creates, changes or fills. */
    const DENIED_DATATYPES = array( 'ezuser', 'ezinisetting', 'ezpackage', 'ezsubtreesubscription' );

    /** The datatype that makes a class a user class. */
    const ACCOUNT_DATATYPE = 'ezuser';

    /** Class and attribute fields the kernel unserializes. */
    const SERIALIZED_FIELDS = array( 'serialized_name_list', 'serialized_description_list', 'serialized_data_text' );

    /** File extensions a package value may carry (lower case). */
    const FILE_EXTENSIONS = array(
        'pdf', 'txt', 'csv', 'rtf', 'epub',
        'png', 'jpg', 'jpeg', 'gif', 'webp',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp',
        'zip', 'mp3', 'mp4',
    );

    /** Name parts a web server may execute: refused anywhere in a file name, and they refuse the package. */
    const DANGEROUS_PARTS = '/^(php\d*|phtml|phar|pht|phps|inc|htaccess|htpasswd|user|cgi|fcgi|pl|py|rb|sh|bash|asp|aspx|jsp|jspx|shtml|shtm|stm|exe|bat|cmd|com|dll|so)\z/';

    /** Name parts a browser runs as active content when the file is served: the value is refused. */
    const ACTIVE_PARTS = '/^(html|htm|xhtml|svg|svgz|js|mjs|xml|xsl|xslt|swf|hta|vbs)\z/';

    /** A package file path: below files/, one plain name. */
    const FILE_PATH_PATTERN = '#^files/[A-Za-z0-9][A-Za-z0-9._-]{0,199}\z#';

    /** Nesting depth of a serialized name list that is still accepted. */
    const MAX_SERIALIZED_DEPTH = 4;

    /**
     * @return string[] every denied datatype
     */
    public static function deniedDatatypes()
    {
        $list = self::DENIED_DATATYPES;
        if ( class_exists( 'expMcpDatasetDropHandler' ) && defined( 'expMcpDatasetDropHandler::TYPES' ) )
        {
            $list = array_merge( $list, (array)expMcpDatasetDropHandler::TYPES );
        }
        $list = array_values( array_unique( array_map( 'strval', $list ) ) );
        sort( $list );

        return $list;
    }

    public static function isDeniedDatatype( $datatype )
    {
        return is_string( $datatype ) && in_array( strtolower( $datatype ), self::deniedDatatypes(), true );
    }

    /**
     * @param string[] $datatypes
     * @return string[] the denied ones among them
     */
    public static function deniedAmong( array $datatypes )
    {
        $out = array();
        foreach ( $datatypes as $datatype )
        {
            if ( self::isDeniedDatatype( $datatype ) )
            {
                $out[] = (string)$datatype;
            }
        }

        return array_values( array_unique( $out ) );
    }

    /**
     * A package value accepted for one of SERIALIZED_FIELDS: the same data,
     * serialized again from a plain array.
     *
     * @param mixed $value
     * @return string
     * @throws InvalidArgumentException when it is not a serialized array of scalars
     */
    public static function safeSerialized( $value, $field = 'serialized value' )
    {
        if ( $value === null || $value === '' )
        {
            return '';
        }
        if ( !is_string( $value ) )
        {
            throw new InvalidArgumentException( "{$field} is not a string." );
        }
        $data = @unserialize( $value, array( 'allowed_classes' => false ) );
        if ( $data === false && $value !== serialize( false ) )
        {
            throw new InvalidArgumentException( "{$field} is not serialized data." );
        }
        if ( !is_array( $data ) || !self::plainArray( $data, 0 ) )
        {
            throw new InvalidArgumentException( "{$field} must be a serialized array of texts; objects are refused." );
        }

        return serialize( $data );
    }

    /**
     * $row with every field of SERIALIZED_FIELDS replaced by safeSerialized().
     *
     * @throws InvalidArgumentException naming the first refused field
     */
    public static function sanitizeSerializedFields( array $row )
    {
        foreach ( self::SERIALIZED_FIELDS as $field )
        {
            if ( array_key_exists( $field, $row ) && $row[$field] !== null )
            {
                $row[$field] = self::safeSerialized( $row[$field], $field );
            }
        }

        return $row;
    }

    private static function plainArray( array $data, $depth )
    {
        if ( $depth > self::MAX_SERIALIZED_DEPTH )
        {
            return false;
        }
        foreach ( $data as $key => $item )
        {
            if ( is_array( $item ) )
            {
                if ( !self::plainArray( $item, $depth + 1 ) )
                {
                    return false;
                }
            }
            elseif ( !is_scalar( $item ) && $item !== null )
            {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a file name may come out of a package: an allowed extension,
     * no dangerous part anywhere in the name.
     */
    public static function fileNameAllowed( $name )
    {
        if ( !is_string( $name ) || $name === '' || strpos( $name, "\0" ) !== false
             || strpos( $name, '/' ) !== false || strpos( $name, '\\' ) !== false )
        {
            return false;
        }
        $parts = explode( '.', strtolower( $name ) );
        if ( count( $parts ) < 2 )
        {
            return false;
        }
        $extension = array_pop( $parts );
        if ( !in_array( $extension, self::FILE_EXTENSIONS, true ) )
        {
            return false;
        }
        foreach ( $parts as $part )
        {
            if ( preg_match( self::DANGEROUS_PARTS, $part ) || preg_match( self::ACTIVE_PARTS, $part ) )
            {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a file name carries a script or markup extension (refused
     * outright, not just "not on the list").
     */
    public static function fileNameDangerous( $name )
    {
        if ( !is_string( $name ) )
        {
            return true;
        }
        foreach ( array_slice( explode( '.', strtolower( basename( $name ) ) ), 1 ) as $part )
        {
            if ( preg_match( self::DANGEROUS_PARTS, $part ) )
            {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a package path may be handed to a datatype: files/<plain name>
     * with an allowed name.
     */
    public static function packageFilePathAllowed( $path )
    {
        return is_string( $path ) && preg_match( self::FILE_PATH_PATTERN, $path ) === 1
            && self::fileNameAllowed( substr( $path, 6 ) );
    }

    /**
     * Whether a URL leaves the installation: a scheme, a protocol-relative
     * host, a backslash or a control character.
     */
    public static function isExternalUrl( $url )
    {
        $url = (string)$url;
        return preg_match( '#^\s*[A-Za-z][A-Za-z0-9+.-]*:#', $url ) === 1
            || preg_match( '#^\s*[/\\\\]{2}#', $url ) === 1
            || strpos( $url, '\\' ) !== false
            || preg_match( '/[\x00-\x1f\x7f]/', $url ) === 1;
    }

    // ----- database handling -----

    /**
     * Runs $fn with the eZDB handle(s) in exception mode, restoring each
     * handle's previous mode afterwards (also when $fn throws).
     *
     * @param object|object[]|null $dbs eZDB-like handles; null = eZDB::instance()
     * @return mixed what $fn returns
     */
    public static function withDbExceptions( $dbs, callable $fn )
    {
        if ( $dbs === null )
        {
            // The handle of this process, when one is connected (never opens one).
            $dbs = class_exists( 'eZDB' ) && eZDB::hasInstance() ? array( eZDB::instance() ) : array();
        }
        $handles = array();
        foreach ( is_array( $dbs ) ? $dbs : array( $dbs ) as $db )
        {
            if ( is_object( $db ) && method_exists( $db, 'setErrorHandling' ) && !in_array( $db, $handles, true ) )
            {
                $handles[] = $db;
            }
        }
        $exceptions = self::exceptionsMode();
        $previous   = array();
        foreach ( $handles as $i => $db )
        {
            $previous[$i] = self::errorHandlingOf( $db );
            if ( $exceptions !== null )
            {
                $db->setErrorHandling( $exceptions );
            }
        }
        try
        {
            return $fn();
        }
        finally
        {
            foreach ( $handles as $i => $db )
            {
                if ( $exceptions !== null && $previous[$i] !== null )
                {
                    $db->setErrorHandling( $previous[$i] );
                }
            }
        }
    }

    /**
     * The error handling mode of a handle, or null when it cannot be read.
     *
     * @return int|null
     */
    public static function errorHandlingOf( $db )
    {
        if ( !is_object( $db ) )
        {
            return null;
        }
        if ( method_exists( $db, 'errorHandling' ) )
        {
            return (int)$db->errorHandling();
        }
        if ( !property_exists( $db, 'errorHandling' ) )
        {
            return defined( 'eZDB::ERROR_HANDLING_STANDARD' ) ? eZDB::ERROR_HANDLING_STANDARD : null;
        }
        $read = Closure::bind( function () { return $this->errorHandling; }, $db, get_class( $db ) );

        return (int)$read();
    }

    /**
     * Rolls back when more transactions are open than at $level (the count
     * taken before a call). eZDB::rollback() closes every level at once.
     *
     * @return bool whether a rollback was made
     */
    public static function rollbackTo( $db, $level )
    {
        if ( !is_object( $db ) || !method_exists( $db, 'transactionCounter' ) )
        {
            return false;
        }
        if ( (int)$db->transactionCounter() > (int)$level )
        {
            $db->rollback();

            return true;
        }

        return false;
    }

    /**
     * The open transactions of a handle (0 when it cannot tell).
     */
    public static function transactionLevel( $db )
    {
        return is_object( $db ) && method_exists( $db, 'transactionCounter' ) ? (int)$db->transactionCounter() : 0;
    }

    /**
     * Runs $fn inside begin()/commit() on $db; any Throwable rolls back to
     * the level found before and is thrown again. A commit that fails
     * (eZDB answers false) is an exception as well.
     *
     * @return mixed what $fn returns
     */
    public static function transaction( $db, callable $fn )
    {
        $counted = method_exists( $db, 'transactionCounter' );
        $level   = self::transactionLevel( $db );
        $db->begin();
        try
        {
            $out = $fn();
        }
        catch ( Throwable $e )
        {
            if ( $counted )
            {
                self::rollbackTo( $db, $level );
            }
            elseif ( method_exists( $db, 'rollback' ) )
            {
                $db->rollback();
            }
            throw $e;
        }
        if ( $db->commit() === false )
        {
            if ( $counted )
            {
                self::rollbackTo( $db, $level );
            }
            throw new RuntimeException( 'The database refused the transaction; it was rolled back.' );
        }

        return $out;
    }

    /**
     * transaction() with $db in exception mode: a failing statement throws
     * eZDBException (rolled back, reported to the caller) instead of ending
     * the process in eZDBInterface::reportError().
     *
     * @return mixed what $fn returns
     */
    public static function transactionWithExceptions( $db, callable $fn )
    {
        return self::withDbExceptions( $db, static function () use ( $db, $fn )
        {
            return self::transaction( $db, $fn );
        } );
    }

    private static function exceptionsMode()
    {
        return defined( 'eZDB::ERROR_HANDLING_EXCEPTIONS' ) ? eZDB::ERROR_HANDLING_EXCEPTIONS : null;
    }
}
