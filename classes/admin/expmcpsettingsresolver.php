<?php
/**
 * Resolves expmcp.ini as the server sees it on each allowed siteaccess, with
 * the file every value comes from.
 *
 * The values come from the server's own exp_ini_resolve tool, started over
 * stdio for that siteaccess, so they are the merged settings of that
 * siteaccess (kernel, extensions, siteaccess and override directories), not
 * of the siteaccess this page runs on. A result is kept for
 * [AdminSettings] SettingsCacheTTL seconds, and dropped as soon as any INI
 * file that took part changes.
 */
class expMcpSettingsResolver
{
    /**
     * @return array siteaccess, time, cached, ok, error, blocks (name => rows), files
     */
    public static function resolve( $siteAccess, $force = false, $run = true )
    {
        $state = 'settings-' . $siteAccess;
        if ( !$force )
        {
            $cached = expMcpAdmin::readState( $state );
            if ( is_array( $cached ) && ( !$run || self::fresh( $cached ) ) )
            {
                $cached['cached'] = true;
                $cached['stale']   = !self::fresh( $cached );
                $cached['pending'] = false;
                return $cached;
            }
            // Without $run nothing is started: resolving means one server
            // process per siteaccess, each up to ConsoleTimeout seconds, and
            // starting processes is what the mcp/console policy is for.
            if ( !$run )
            {
                return array(
                    'siteaccess' => $siteAccess, 'time' => 0, 'cached' => false, 'stale' => false,
                    'pending' => true, 'ok' => false, 'error' => '', 'blocks' => array(), 'files' => array(), 'elapsed_ms' => 0,
                );
            }
        }

        $blocks = array_keys( (array)expMcpAdmin::ini()->groups() );
        $calls  = array();
        foreach ( $blocks as $block )
        {
            $calls[] = array( 'name' => 'exp_ini_resolve', 'arguments' => array( 'file' => 'expmcp.ini', 'block' => $block ) );
        }

        $client = new expMcpStdioClient( $siteAccess, (int)expMcpAdmin::setting( 'AdminSettings', 'ConsoleTimeout', 30 ) );
        $report = $client->run( $calls, true );
        if ( is_array( $report['tools'] ) )
        {
            expMcpAdmin::writeState( 'tools-' . $siteAccess, array( 'time' => time(), 'tools' => $report['tools'] ) );
        }

        $result = array(
            'siteaccess' => $siteAccess,
            'time'       => time(),
            'cached'     => false,
            'stale'      => false,
            'pending'    => false,
            'ok'         => $report['ok'],
            'error'      => $report['error'],
            'blocks'     => array(),
            'files'      => array(),
            'elapsed_ms' => $report['elapsed_ms'],
        );

        foreach ( $report['results'] as $index => $call )
        {
            $block   = $blocks[$index];
            $payload = $call['payload'];
            $rows    = array();
            if ( !is_array( $payload ) || isset( $payload['error'] ) )
            {
                $result['blocks'][$block] = array( 'error' => is_array( $payload ) ? (string)$payload['error'] : $call['text'], 'rows' => array() );
                continue;
            }
            foreach ( (array)( $payload['settings'] ?? array() ) as $name => $entry )
            {
                $files = array();
                if ( !empty( $entry['is_array'] ) )
                {
                    $files = (array)( $entry['defined_in_files'] ?? array() );
                }
                elseif ( isset( $entry['defined_in'] ) )
                {
                    $files = array( (string)$entry['defined_in'] );
                }
                foreach ( $files as $file )
                {
                    $result['files'][$file] = true;
                }
                $value = $entry['value'] ?? null;
                $rows[] = array(
                    'name'     => (string)$name,
                    'is_array' => !empty( $entry['is_array'] ),
                    'value'    => is_array( $value ) ? $value : (string)( $value === null ? '' : $value ),
                    'files'    => $files,
                    'origins'  => (array)( $entry['origins'] ?? array() ),
                    'note'     => (string)( $entry['note'] ?? '' ),
                );
            }
            $result['blocks'][$block] = array( 'error' => '', 'rows' => $rows );
        }
        $result['files'] = array_keys( $result['files'] );

        if ( $result['ok'] )
        {
            expMcpAdmin::writeState( $state, $result );
        }

        return $result;
    }

    /**
     * A cached result is used while it is young enough and no INI file it
     * names, nor any expmcp.ini of the override and siteaccess directories,
     * changed since.
     */
    private static function fresh( array $cached )
    {
        $ttl  = (int)expMcpAdmin::setting( 'AdminSettings', 'SettingsCacheTTL', 600 );
        $time = (int)( $cached['time'] ?? 0 );
        if ( $ttl <= 0 || $time + $ttl < time() )
        {
            return false;
        }

        $root  = expMcpAdmin::rootDir();
        $files = (array)( $cached['files'] ?? array() );
        $files[] = 'settings/override/expmcp.ini.append.php';
        $files[] = 'settings/siteaccess/' . ( $cached['siteaccess'] ?? '' ) . '/expmcp.ini.append.php';
        $files[] = 'extension/expmcp/settings/expmcp.ini.append.php';
        foreach ( $files as $file )
        {
            $path = str_starts_with( $file, '/' ) ? $file : $root . '/' . $file;
            if ( is_file( $path ) && filemtime( $path ) >= $time )
            {
                return false;
            }
        }

        return true;
    }
}
