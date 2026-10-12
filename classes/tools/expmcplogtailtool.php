<?php
/**
 * exp_log_tail — reads the tail of a log file under var/log.
 *
 * Access is confined to var/log by resolving the requested name against that
 * directory and verifying the real path still lies inside it. Without that
 * check a name like "../../settings/override/site.ini.append.php" would turn a
 * log reader into an arbitrary file reader.
 */
class expMcpLogTailTool extends expMcpToolBase
{
    /** @var bool|null [Privacy] RedactPersonalData, read once per tool object. */
    private $personal = null;

    public static function description()
    {
        return 'Reads the last lines of a log file under var/log, optionally filtered by a substring. '
             . 'Without "file", lists the available log files with their sizes. Use this to see what '
             . 'the running system actually logged rather than reasoning about what it should have. '
             . 'Secrets in the lines (Authorization headers, Bearer tokens, password=/api_key=/token= '
             . 'values, credentials in URLs, private keys over several lines) are replaced by "[redacted]", '
             . 'and while [Privacy] RedactPersonalData is on e-mail and IP addresses as well; the filter '
             . 'matches the redacted text.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'file' => array(
                    'type'        => 'string',
                    'description' => 'Log file name relative to var/log, e.g. "error.log". Omit to list files.',
                ),
                'lines' => array(
                    'type'        => 'integer',
                    'description' => 'Number of trailing lines to return. Default 50.',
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
            $logDir = expMcpBootstrap::rootDir() . '/var/log';

            if ( $file === null )
            {
                return array( 'log_dir' => 'var/log', 'files' => $this->listLogs( $logDir ) );
            }

            $path = $this->resolveInside( $logDir, (string)$file );
            if ( $path === null )
            {
                return array(
                    'error'     => "'{$file}' is not a readable file inside var/log.",
                    'available' => array_column( $this->listLogs( $logDir ), 'name' ),
                );
            }

            $wanted    = ( $lines === null || (int)$lines <= 0 ) ? 50 : min( (int)$lines, 1000 );
            $collected = $this->tail( $path, $wanted, $contains );

            return array(
                'file'      => 'var/log/' . substr( $path, strlen( (string)realpath( $logDir ) ) + 1 ),
                'size'      => filesize( $path ),
                'modified'  => date( 'c', (int)filemtime( $path ) ),
                'filter'    => $contains,
                'returned'  => count( $collected ),
                'lines'     => $collected,
            );
        } );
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
            // Schwärzen über das Fenster als Ganzes, nicht Zeile für Zeile:
            // ein privater Schlüssel reicht über viele Zeilen, und nur die
            // erste trägt das BEGIN (#818).
            $result = array_map( array( $this, 'redactPersonal' ),
                                 $this->redactor()->redactLines( array_slice( $all, -$wanted ) ) );
        }
        else
        {
            // The filter runs on the redacted line, not the raw one.
            // Otherwise "contains" is an oracle: ApiKey=a, ApiKey=ab, … and
            // the count of matching lines spells out the secret (#756).
            // Der PEM-Zustand läuft über die ganze Datei mit (#818).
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
