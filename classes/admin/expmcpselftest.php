<?php
/**
 * Runs the protocol probe (tests/probe_stdio.php) for one allowed siteaccess
 * and keeps the last result for the dashboard.
 *
 * The probe starts the server itself, read-only, and checks it against the
 * tool contract tests/acceptance-cases.json: the handshake, that tools/list
 * names exactly the contracted read-only tools with their required inputs,
 * every case of the contract, the siteaccess alternation and the closed write
 * gate. Tools the contract excludes from positive cases are reported as
 * "skip" lines with their reason; they are not failures.
 *
 * Used by the admin view mcp/selftest, the CLI command ext:expmcp:selftest and
 * the cronjob part "mcp".
 */
class expMcpSelfTest
{
    const STATE = 'selftest-last';

    /**
     * @param string $siteAccess An allowed siteaccess.
     * @param string $source     Who ran it: admin, cli or cron (shown on the dashboard).
     * @return array siteaccess, time, source, passed, exit_code, timed_out, ok, failed, skipped, lines, elapsed_ms, error
     */
    public static function run( $siteAccess, $source = 'admin' )
    {
        $siteAccess = (string)$siteAccess;
        $started    = microtime( true );
        $result     = array(
            'siteaccess' => $siteAccess,
            'time'       => time(),
            'source'     => (string)$source,
            'passed'     => false,
            'exit_code'  => null,
            'timed_out'  => false,
            'ok'         => 0,
            'failed'     => 0,
            'skipped'    => 0,
            'lines'      => array(),
            'elapsed_ms' => 0,
            'error'      => '',
        );

        if ( !in_array( $siteAccess, expMcpAdmin::allowedSiteAccesses(), true ) )
        {
            $result['error'] = ezpI18n::tr( 'extension/mcp', 'The siteaccess %siteaccess is not on the allowlist of expmcp.ini.', null,
                                            array( '%siteaccess' => $siteAccess ) );
            return $result;
        }

        $php = expMcpAdmin::phpBinary();
        if ( $php === false || !is_file( expMcpAdmin::probeScript() ) )
        {
            $result['error'] = ezpI18n::tr( 'extension/mcp/selftest', 'The probe or the PHP command line binary is missing.' );
            return $result;
        }

        // The probe writes into files, not pipes. Read through pipes, its output
        // got lost in a long-running server process (Velocity): the reads saw
        // neither data nor end of file. Files have no such failure mode.
        $base    = expMcpAdmin::stateDir() . '/selftest-' . getmypid() . '-' . mt_rand( 1000, 9999 );
        $outFile = $base . '.out';
        $errFile = $base . '.err';
        // Removed below after reading; this covers a request that dies on
        // the way (max_execution_time, an error), which would leave them.
        register_shutdown_function( static function () use ( $outFile, $errFile ) {
            @unlink( $outFile );
            @unlink( $errFile );
        } );

        // The shell does the redirection: in a long-running server process
        // (Velocity) PHP's own 'file' descriptors made posix_spawn() fail with
        // "Bad file descriptor", while plain pipes work everywhere.
        $command = array_merge( expMcpAdmin::nicePrefix(), array( $php, expMcpAdmin::probeScript(), '--siteaccess=' . $siteAccess ) );
        $shell   = 'exec ' . implode( ' ', array_map( 'escapeshellarg', $command ) )
                 . ' </dev/null >' . escapeshellarg( $outFile ) . ' 2>' . escapeshellarg( $errFile );
        $process = proc_open(
            array( '/bin/sh', '-c', $shell ),
            array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
            $pipes,
            expMcpAdmin::rootDir(),
            expMcpAdmin::processEnvironment()
        );
        if ( !is_resource( $process ) )
        {
            $result['error'] = ezpI18n::tr( 'extension/mcp', 'The server process could not be started.' );
            return $result;
        }
        foreach ( $pipes as $pipe )
        {
            fclose( $pipe );
        }

        $timeout  = max( 10, (int)expMcpAdmin::setting( 'AdminSettings', 'SelfTestTimeout', 120 ) );
        $deadline = microtime( true ) + $timeout;
        $exitCode = null;

        while ( true )
        {
            // A server that reaps children itself (a SIGCHLD handler) makes
            // proc_get_status() report exit code -1; the probe's own closing
            // line decides then (below).
            $status = proc_get_status( $process );
            if ( !$status['running'] )
            {
                $exitCode = (int)$status['exitcode'];
                break;
            }
            if ( microtime( true ) > $deadline )
            {
                $result['timed_out'] = true;
                @proc_terminate( $process, 15 );
                usleep( 300000 );
                if ( proc_get_status( $process )['running'] )
                {
                    @proc_terminate( $process, 9 );
                }
                break;
            }
            usleep( 100000 );
        }

        $closed = proc_close( $process );
        if ( $exitCode === null || $exitCode < 0 )
        {
            $exitCode = $closed;
        }

        $output = is_file( $outFile ) ? (string)file_get_contents( $outFile ) : '';
        $errors = is_file( $errFile ) ? (string)file_get_contents( $errFile ) : '';
        @unlink( $outFile );
        @unlink( $errFile );

        foreach ( explode( "\n", $output ) as $line )
        {
            $line = rtrim( $line );
            if ( $line === '' )
            {
                continue;
            }
            $kind = 'text';
            if ( preg_match( '/^\s+ok\s+/', $line ) )
            {
                $kind = 'ok';
                $result['ok']++;
            }
            elseif ( preg_match( '/^\s+FAIL\s+/', $line ) )
            {
                $kind = 'fail';
                $result['failed']++;
            }
            elseif ( preg_match( '/^\s+skip\s+/', $line ) )
            {
                // A tool the contract excludes from positive cases, or a
                // check the environment cannot run (one allowed siteaccess
                // only). The probe states the reason; it is no failure.
                $kind = 'skip';
                $result['skipped']++;
            }
            elseif ( preg_match( '/^\s+note\s+/', $line ) )
            {
                // A known deviation of the MCP library, recorded by the
                // probe so a change is noticed: shown, not counted.
                $kind = 'skip';
            }
            elseif ( preg_match( '/^--/', $line ) )
            {
                $kind = 'section';
            }
            // The probe names the contract file by its absolute path; the page
            // and the stored result show it relative to the installation.
            $line = str_replace( expMcpAdmin::rootDir() . '/', '', $line );
            $result['lines'][] = array( 'kind' => $kind, 'text' => trim( $line ) );
        }
        if ( trim( $errors ) !== '' )
        {
            foreach ( array_slice( explode( "\n", trim( $errors ) ), -20 ) as $line )
            {
                $result['lines'][] = array( 'kind' => 'stderr', 'text' => $line );
            }
        }

        $completed = (bool)preg_match( '/^probe passed\s*$/m', $output );
        $result['exit_code']  = $exitCode;
        $result['passed']     = !$result['timed_out'] && $result['failed'] === 0 && $result['ok'] > 0
                             && ( $exitCode === 0 || ( $exitCode < 0 && $completed ) );
        $result['elapsed_ms'] = (int)round( ( microtime( true ) - $started ) * 1000 );

        expMcpAdmin::writeState( self::STATE, $result );

        return $result;
    }

    public static function last()
    {
        return expMcpAdmin::readState( self::STATE );
    }
}
