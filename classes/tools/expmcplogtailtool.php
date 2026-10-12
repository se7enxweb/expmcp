<?php
/**
 * exp_log_tail — reads the tail of a log file of the installation or of the
 * siteaccess.
 *
 * Two directories hold logs: var/log of the installation (expmcp.log, cron
 * output) and the log directory of the siteaccess's own VarDir
 * ([FileSettings] VarDir, e.g. var/example/log), where the kernel writes
 * error.log and debug.log of that siteaccess. A plain file name is read from
 * var/log; a name with the siteaccess log directory in front
 * ("var/example/log/error.log") from there. Every answer says which
 * directory was read and for which siteaccess -- the log directories of the
 * other siteaccesses are not looked at.
 *
 * Access is confined to these two directories by resolving the requested
 * name against one of them and verifying the real path still lies inside it.
 * Without that check a name like "../../settings/override/site.ini.append.php"
 * would turn a log reader into an arbitrary file reader.
 */
class expMcpLogTailTool extends expMcpToolBase
{
    /** @var bool|null [Privacy] RedactPersonalData, read once per tool object. */
    private $personal = null;

    public static function description()
    {
        return 'Reads the last lines of a log file, optionally filtered by a substring. A plain name '
             . '("error.log") is read from var/log of the installation; a name starting with the log directory '
             . 'of this siteaccess\'s VarDir ("var/example/log/error.log") from there -- the kernel writes the '
             . 'error.log of a siteaccess with its own VarDir to that directory. Without "file", lists the log '
             . 'files of both directories with their sizes. The answer names the directory read and the '
             . 'siteaccess. Use this to see what '
             . 'the running system actually logged rather than reasoning about what it should have. '
             . 'Secrets in the lines (Authorization headers, Bearer tokens, password=/api_key=/token= '
             . 'values, credentials in URLs, private keys over several lines) are replaced by "[redacted]", '
             . 'and while [Privacy] RedactPersonalData is on e-mail and IP addresses as well; the filter '
             . 'matches the redacted text.';
    }

    /** Lines returned when the caller names no count. */
    const DEFAULT_LINES = 50;

    /** Most lines one call returns. */
    const MAX_LINES = 1000;

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'file' => array(
                    'type'        => 'string',
                    'description' => 'Log file name relative to var/log, e.g. "error.log", or a path below the '
                                   . 'siteaccess log directory, e.g. "var/example/log/error.log". Omit to list files.',
                ),
                'lines' => array(
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'maximum'     => self::MAX_LINES,
                    'default'     => self::DEFAULT_LINES,
                    'description' => 'Number of trailing lines to return, 1 to ' . self::MAX_LINES . '. Default '
                                   . self::DEFAULT_LINES . '.',
                ),
                'contains' => array(
                    'type'        => 'string',
                    'description' => 'Return only lines containing this substring (case-insensitive).',
                ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $file = null, $lines = null, $contains = null )
    {
        return $this->guard( function () use ( $file, $lines, $contains ) {
            $root    = expMcpBootstrap::rootDir();
            $saDir   = self::siteAccessLogDir( $this->siteAccessVarDir() );
            $dirs    = array( 'installation' => 'var/log' ) + ( $saDir !== null ? array( 'siteaccess' => $saDir ) : array() );

            if ( $file === null )
            {
                $result = array(
                    'siteaccess' => $this->siteAccess,
                    'log_dir'    => 'var/log',
                    'files'      => $this->listLogs( self::absolute( $root, 'var/log' ) ),
                );
                if ( $saDir !== null )
                {
                    $result['siteaccess_log_dir'] = $saDir;
                    $result['siteaccess_files']   = $this->listLogs( self::absolute( $root, $saDir ) );
                    $result['hint'] = "Read a file of the siteaccess log directory as \"{$saDir}/<name>\".";
                }

                return $result;
            }

            list( $scope, $name ) = self::pickLogDir( (string)$file, $dirs );
            $logDir = self::absolute( $root, $dirs[$scope] );
            $path   = $this->resolveInside( $logDir, $name );
            if ( $path === null )
            {
                return array(
                    'error'      => "'{$file}' is not a readable file inside " . implode( ' or ', $dirs )
                                  . " (siteaccess {$this->siteAccess}).",
                    'siteaccess' => $this->siteAccess,
                    'available'  => array_column( $this->listLogs( $logDir ), 'name' ),
                );
            }

            // The schema refuses a value outside the bounds before the tool
            // runs; a caller that bypasses it (in-process, CLI) is clamped,
            // and the answer says so in applied_limit.
            $wanted    = $this->clampCount( $lines, self::DEFAULT_LINES, self::MAX_LINES );
            $collected = $this->tail( $path, $wanted, $contains );

            return array(
                'file'       => $dirs[$scope] . '/' . substr( $path, strlen( (string)realpath( $logDir ) ) + 1 ),
                'log_dir'    => $dirs[$scope],
                'scope'      => $scope,
                'siteaccess' => $this->siteAccess,
                'size'       => filesize( $path ),
                'modified'   => date( 'c', (int)filemtime( $path ) ),
                'filter'     => $contains,
                'returned'   => count( $collected ),
                'lines'      => $collected,
            );
        } );
    }

    /**
     * [FileSettings] VarDir of the siteaccess the server runs for, or null
     * when it cannot be read.
     */
    protected function siteAccessVarDir()
    {
        try
        {
            $ini = eZINI::instance( 'site.ini' );
            $dir = $ini->hasVariable( 'FileSettings', 'VarDir' ) ? $ini->variable( 'FileSettings', 'VarDir' ) : null;
        }
        catch ( Throwable $e )
        {
            return null;
        }

        return is_string( $dir ) && trim( $dir ) !== '' ? trim( $dir ) : null;
    }

    /**
     * The log directory of a VarDir, relative to the installation root
     * ("var/example" -> "var/example/log"), or null when there is none
     * besides var/log, or when the VarDir is absolute or climbs out with
     * "..": only a directory inside the installation is read.
     */
    public static function siteAccessLogDir( $varDir )
    {
        $varDir = str_replace( '\\', '/', trim( (string)$varDir ) );
        if ( str_starts_with( $varDir, '/' ) || preg_match( '#^[A-Za-z]:#', $varDir ) )
        {
            return null;
        }
        $varDir = trim( $varDir, '/' );
        if ( $varDir === '' || $varDir === 'var' || preg_match( '#(^|/)\.\.(/|$)#', $varDir ) )
        {
            return null;
        }

        return $varDir . '/log';
    }

    /**
     * Which directory a requested name refers to: a name that begins with
     * the siteaccess log directory (or with "var/log/") is read below that
     * directory, every other name below var/log.
     *
     * @param array $dirs scope => directory relative to the root
     * @return array array( scope, name relative to that directory )
     */
    public static function pickLogDir( $file, array $dirs )
    {
        foreach ( array( 'siteaccess', 'installation' ) as $scope )
        {
            if ( isset( $dirs[$scope] ) && str_starts_with( $file, $dirs[$scope] . '/' ) )
            {
                return array( $scope, substr( $file, strlen( $dirs[$scope] ) + 1 ) );
            }
        }

        return array( 'installation', $file );
    }

    private static function absolute( $root, $relative )
    {
        return rtrim( (string)$root, '/' ) . '/' . $relative;
    }

    /**
     * @return string|null Absolute path, or null when it escapes $dir.
     */
    private function resolveInside( $dir, $name )
    {
        $real    = realpath( $dir . '/' . $name );
        $realDir = realpath( $dir );

        if ( $real === false || $realDir === false )
        {
            return null;
        }

        if ( !str_starts_with( $real, $realDir . DIRECTORY_SEPARATOR ) )
        {
            return null;
        }

        return is_file( $real ) && is_readable( $real ) ? $real : null;
    }

    /**
     * Reads backwards in blocks so a large log is not loaded into memory. When
     * a filter is set, the whole file has to be scanned — matches may be
     * anywhere — but only the last $wanted matches are retained.
     */
    private function tail( $path, $wanted, $contains )
    {
        $handle = fopen( $path, 'rb' );
        if ( $handle === false )
        {
            return array();
        }

        $needle = ( $contains === null || $contains === '' ) ? null : mb_strtolower( (string)$contains );
        $result = array();

        if ( $needle === null )
        {
            $buffer   = '';
            $position = filesize( $path );
            $chunk    = 8192;

            while ( $position > 0 && substr_count( $buffer, "\n" ) <= $wanted )
            {
                $read     = (int)min( $chunk, $position );
                $position -= $read;
                fseek( $handle, $position );
                $buffer = fread( $handle, $read ) . $buffer;
            }

            fclose( $handle );

            $all    = preg_split( "/\r?\n/", rtrim( $buffer, "\r\n" ) ) ?: array();
            // Redact the window as a whole, not line by line: a private key
            // spans many lines, and only the first carries the BEGIN.
            $result = array_map( array( $this, 'redactPersonal' ),
                                 $this->redactor()->redactLines( array_slice( $all, -$wanted ) ) );
        }
        else
        {
            // The filter runs on the redacted line, not the raw one.
            // Otherwise "contains" is an oracle: ApiKey=a, ApiKey=ab, … and
            // the count of matching lines spells out the secret.
            // The private key state is carried across the whole file.
            $inPem = false;
            while ( ( $line = fgets( $handle ) ) !== false )
            {
                $line = $this->redactPersonal( $this->redactor()->redactLine( rtrim( $line, "\r\n" ), $inPem ) );
                if ( str_contains( mb_strtolower( $line ), $needle ) )
                {
                    $result[] = $line;
                    if ( count( $result ) > $wanted )
                    {
                        array_shift( $result );
                    }
                }
            }

            fclose( $handle );
        }

        return array_map( function ( $line ) {
            return $this->truncate( $line, 1000 );
        }, $result );
    }

    /**
     * E-mail and IP addresses in a line while [Privacy] RedactPersonalData
     * is on. Applied before the filter, like the secret redaction, so that
     * "contains" cannot probe for an address either.
     */
    private function redactPersonal( $line )
    {
        $this->personal ??= $this->redacting();

        return $this->personal ? $this->redactor()->redactPersonalText( $line ) : $line;
    }

    private function listLogs( $logDir )
    {
        $files = array();

        foreach ( glob( $logDir . '/*' ) ?: array() as $path )
        {
            if ( !is_file( $path ) )
            {
                continue;
            }

            $files[] = array(
                'name'     => basename( $path ),
                'size'     => filesize( $path ),
                'modified' => date( 'c', (int)filemtime( $path ) ),
            );
        }

        usort( $files, static function ( $a, $b ) {
            return strcmp( $b['modified'], $a['modified'] );
        } );

        return $files;
    }
}
