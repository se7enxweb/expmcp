<?php
/**
 * The audit line of a dataset run.
 *
 * Every export and import writes one line "AUDIT dataset.export" (or
 * dataset.import, dataset.import.step<N>) through the expmcp logger, in the
 * format expMcpWriteGuard::audit() uses, so the audit trail stays one thing
 * to grep. When the installation has expAudit, the same fact is sent there
 * as the event system.mcp.dataset.<action>.
 *
 * The engine calls this itself, so no entry point (admin view, CLI, MCP
 * tool) can forget it. It runs without a write guard, which is why the
 * actor is passed in.
 *
 * Content: rule file name and checksum, counts, package sha256, mode, steps,
 * the actor's login, the entry point, the run id and the result. Never a
 * value: only the keys in ALLOWED are accepted, strings are checked against
 * a conservative pattern and the rest is dropped. The actor is the one
 * exception to dropping: an audit line without its actor is worthless, so a
 * login with other characters is kept with those characters percent-encoded.
 */
class expMcpDatasetAudit
{
    const ENTRY_POINTS = array( 'admin', 'cli', 'mcp' );

    const RESULTS = array( 'ok', 'dry-run', 'aborted', 'failed', 'refused' );

    /** Allowed detail keys and the form of their value. */
    const ALLOWED = array(
        'rule_file'      => 'name',
        'rule_checksum'  => 'hex',
        'package'        => 'name',
        'package_sha256' => 'hex',
        'mode'           => 'word',
        'steps'          => 'ints',
        'counts'         => 'counts',
        'entry'          => 'entry',
        'run_id'         => 'hex',
        'result'         => 'result',
        'dry_run'        => 'bool',
        'actor'          => 'actor',
        'siteaccess'     => 'name',
    );

    /** @var Psr\Log\LoggerInterface|null */
    private $logger;

    public function __construct( ?Psr\Log\LoggerInterface $logger = null )
    {
        $this->logger = $logger;
    }

    /**
     * Writes the line and, where there is one, the expAudit event. A failing
     * audit never fails the run that already happened.
     *
     * @param string $action  dataset.export, dataset.import, dataset.import.step3, ...
     * @param array  $details see ALLOWED; unknown keys and malformed values are dropped
     * @return array the details as written
     */
    public function record( $action, array $details )
    {
        $action = $this->action( $action );
        $clean  = $this->clean( $details );
        $actor  = $clean['actor'] ?? '';
        unset( $clean['actor'] );

        $logger = $this->logger();
        if ( $logger !== null )
        {
            $logger->warning( 'AUDIT ' . $action, $clean + array( 'account' => $actor ) );
        }

        if ( class_exists( 'expAudit' ) )
        {
            try
            {
                expAudit::event( self::auditName( $action ), array(
                    'verb' => 'mcp',
                    'x'    => array( 'action' => $action, 'details' => $clean, 'via' => 'expmcp' ),
                ) );
            }
            catch ( Throwable $e )
            {
                if ( $logger !== null )
                {
                    $logger->warning( 'expAudit event failed', array( 'action' => $action, 'error' => get_class( $e ) ) );
                }
            }
        }

        return $clean + ( $actor !== '' ? array( 'actor' => $actor ) : array() );
    }

    /**
     * The event name system.mcp.<action>; as expMcpWriteGuard::auditName()
     * when that class is loaded, with the same rules otherwise.
     */
    public static function auditName( $action )
    {
        if ( class_exists( 'expMcpWriteGuard' ) )
        {
            return expMcpWriteGuard::auditName( $action );
        }
        $ranks = array();
        foreach ( explode( '.', strtolower( (string)$action ) ) as $rank )
        {
            $rank = trim( preg_replace( '/[^a-z0-9_]+/', '_', $rank ), '_' );
            if ( $rank !== '' )
            {
                $ranks[] = preg_match( '/^[a-z]/', $rank ) ? $rank : 'x' . $rank;
            }
        }
        if ( count( $ranks ) > 4 )
        {
            $ranks = array_merge( array_slice( $ranks, 0, 3 ), array( implode( '_', array_slice( $ranks, 3 ) ) ) );
        }

        return 'system.mcp.' . implode( '.', $ranks ?: array( 'write' ) );
    }

    private function logger()
    {
        if ( $this->logger !== null )
        {
            return $this->logger;
        }
        if ( !class_exists( 'expMcpLogger' ) || !class_exists( 'eZSys' ) )
        {
            return null;
        }
        $root = rtrim( eZSys::rootDir(), '/' );
        $file = $root . '/var/log/expmcp.log';
        $level = 'info';
        if ( class_exists( 'eZINI' ) )
        {
            $ini = eZINI::instance( 'expmcp.ini' );
            if ( $ini->hasVariable( 'LogSettings', 'LogFile' ) )
            {
                $configured = (string)$ini->variable( 'LogSettings', 'LogFile' );
                $file = strncmp( $configured, '/', 1 ) === 0 ? $configured : $root . '/' . $configured;
            }
        }
        $this->logger = new expMcpLogger( $file, $level );

        return $this->logger;
    }

    private function action( $action )
    {
        $action = strtolower( trim( (string)$action ) );

        return preg_match( '/^dataset(\.[a-z0-9_]+){1,2}\z/', $action ) ? $action : 'dataset.unknown';
    }

    /**
     * A login for the audit line: [A-Za-z0-9_.@-] as they are, every other
     * byte as %XX.
     *
     * @param string $login
     * @return string
     */
    public static function encodeActor( $login )
    {
        return (string)preg_replace_callback( '/[^A-Za-z0-9_.@-]/', static function ( $m ) {
            return sprintf( '%%%02X', ord( $m[0] ) );
        }, (string)$login );
    }

    private function clean( array $details )
    {
        $out = array();
        foreach ( self::ALLOWED as $key => $form )
        {
            if ( !array_key_exists( $key, $details ) )
            {
                continue;
            }
            $value = $details[$key];
            switch ( $form )
            {
                case 'name':
                    // A file name or login, never a path.
                    $value = is_string( $value ) ? basename( $value ) : null;
                    $ok = $value !== null && preg_match( '/^[A-Za-z0-9_.@-]{1,120}\z/', $value );
                    break;
                case 'actor':
                    // Kept, never dropped: other characters percent-encoded, length capped.
                    $ok = is_string( $value ) && $value !== '';
                    if ( $ok )
                    {
                        $value = substr( self::encodeActor( $value ), 0, 120 );
                    }
                    break;
                case 'hex':
                    $ok = is_string( $value ) && preg_match( '/^[0-9a-f]{16,64}\z/', $value );
                    break;
                case 'word':
                    $ok = is_string( $value ) && preg_match( '/^[a-z-]{1,20}\z/', $value );
                    break;
                case 'bool':
                    $ok = is_bool( $value );
                    break;
                case 'entry':
                    $ok = in_array( $value, self::ENTRY_POINTS, true );
                    break;
                case 'result':
                    $ok = in_array( $value, self::RESULTS, true );
                    break;
                case 'ints':
                    $ok = is_array( $value ) && count( $value ) <= 20;
                    if ( $ok )
                    {
                        $value = array_values( array_map( 'intval', $value ) );
                    }
                    break;
                case 'counts':
                    $ok = is_array( $value );
                    if ( $ok )
                    {
                        $counts = array();
                        foreach ( $value as $name => $n )
                        {
                            if ( is_int( $n ) && preg_match( '/^[a-z0-9_]{1,40}\z/', (string)$name ) && count( $counts ) < 40 )
                            {
                                $counts[$name] = $n;
                            }
                        }
                        $value = $counts;
                    }
                    break;
                default:
                    $ok = false;
            }
            if ( $ok )
            {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
