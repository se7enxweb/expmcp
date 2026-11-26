<?php
/**
 * Reads the server log (var/log/expmcp.log) for the admin module.
 *
 * Lines look like "[2026-10-11 04:42:20] INFO      Message {json context}"
 * (expMcpLogger). Only the end of the file is read ([AdminSettings]
 * LogReadBytes), newest entry first. A line that does not start with a
 * timestamp belongs to the entry before it.
 */
class expMcpLogReader
{
    const LEVELS = array( 'debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency' );

    /**
     * @return array file, exists, readable, size, mtime, truncated, entries (newest first), counts
     */
    public static function read()
    {
        $file   = expMcpAdmin::logFile();
        $report = array(
            'file'      => expMcpAdmin::relativePath( $file ),
            'exists'    => is_file( $file ),
            'readable'  => is_readable( $file ),
            'writable'  => is_file( $file ) ? is_writable( $file ) : is_writable( dirname( $file ) ),
            'size'      => 0,
            'size_text' => '0 B',
            'mtime'     => 0,
            'truncated' => false,
            'entries'   => array(),
            'counts'    => array_fill_keys( self::LEVELS, 0 ),
            'audit'     => 0,
        );

        if ( !$report['exists'] || !$report['readable'] )
        {
            return $report;
        }

        clearstatcache( true, $file );
        $report['size']      = (int)filesize( $file );
        $report['size_text'] = expMcpAdmin::formatBytes( $report['size'] );
        $report['mtime']     = (int)filemtime( $file );

        $max = max( 65536, (int)expMcpAdmin::setting( 'AdminSettings', 'LogReadBytes', 4194304 ) );
        $handle = @fopen( $file, 'rb' );
        if ( !$handle )
        {
            return $report;
        }
        if ( $report['size'] > $max )
        {
            fseek( $handle, -$max, SEEK_END );
            $report['truncated'] = true;
        }
        $text = (string)stream_get_contents( $handle );
        fclose( $handle );

        $lines = explode( "\n", $text );
        if ( $report['truncated'] )
        {
            // The first line is cut in the middle.
            array_shift( $lines );
        }

        $entries = array();
        foreach ( $lines as $line )
        {
            if ( $line === '' )
            {
                continue;
            }
            if ( preg_match( '/^\[(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\]\s+([A-Z]+)\s+(.*)$/s', $line, $m ) )
            {
                $level = strtolower( $m[2] );
                $rest  = $m[3];
                $message = $rest;
                $context = '';
                $brace = strpos( $rest, ' {' );
                if ( $brace !== false && substr( rtrim( $rest ), -1 ) === '}' )
                {
                    $message = substr( $rest, 0, $brace );
                    $context = substr( $rest, $brace + 1 );
                }
                $entries[] = array(
                    'time'    => $m[1],
                    'level'   => in_array( $level, self::LEVELS, true ) ? $level : 'info',
                    'message' => $message,
                    'context' => $context,
                    'audit'   => str_starts_with( $message, 'AUDIT ' ),
                    'extra'   => '',
                );
            }
            elseif ( $entries )
            {
                $entries[count( $entries ) - 1]['extra'] .= $line . "\n";
            }
        }

        foreach ( $entries as $entry )
        {
            $report['counts'][$entry['level']]++;
            if ( $entry['audit'] )
            {
                $report['audit']++;
            }
        }

        $report['entries'] = array_reverse( $entries );

        return $report;
    }

    /**
     * Filters entries by minimum level, AUDIT only and a search text.
     */
    public static function filter( array $entries, $level, $auditOnly, $query )
    {
        $rank  = array_flip( self::LEVELS );
        $min   = isset( $rank[$level] ) ? $rank[$level] : 0;
        $query = trim( (string)$query );

        $out = array();
        foreach ( $entries as $entry )
        {
            if ( $rank[$entry['level']] < $min )
            {
                continue;
            }
            if ( $auditOnly && !$entry['audit'] )
            {
                continue;
            }
            if ( $query !== '' && stripos( $entry['message'] . ' ' . $entry['context'] . ' ' . $entry['extra'], $query ) === false )
            {
                continue;
            }
            $out[] = $entry;
        }

        return $out;
    }
}
