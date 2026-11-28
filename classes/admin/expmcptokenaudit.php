<?php
/**
 * The audit record of a token management action (token.create,
 * token.rotate, token.revoke, token.reauth_refused) from the admin view or
 * a command line script.
 *
 * Writes an expmcp_audit row with tool token_admin through the audit
 * store, the event system.mcp.token.* where the kernel has expAudit, and an
 * AUDIT line in the expmcp log. Arguments pass an allowlist, and any value
 * that looks like a full token or a 64-hex hash is dropped. A failing audit
 * write is logged as an error and never undoes the change already made.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
final class expMcpTokenAudit
{
    const TOOL = 'token_admin';

    const ARGUMENTS = array( 'action', 'prefix', 'token_id', 'token_user', 'name', 'scopes', 'days', 'os_user', 'new_prefix', 'new_token_id' );

    const SECRET_PATTERNS = array( '/expmcp_[a-z0-9]{8}_[A-Za-z0-9_-]{8,}/', '/\b[0-9a-fA-F]{64}\b/' );

    /** @var object|null record store: started(), finish(), refused() */
    private $store;

    /** @var Psr\Log\LoggerInterface|null */
    private $logger;

    /** @var callable|null receives ( event name, data ) instead of expAudit::event() */
    private $event;

    public function __construct( ?object $store = null, ?Psr\Log\LoggerInterface $logger = null, ?callable $event = null )
    {
        $this->store  = $store;
        $this->logger = $logger;
        $this->event  = $event;
    }

    /**
     * @param string $action token.create, token.rotate, token.revoke, token.reauth_refused
     * @param array  $facts  outcome (done|refused), reason, actor, transport (admin|cli) and the arguments
     */
    public function record( string $action, array $facts ): void
    {
        $args = self::arguments( $action, $facts );
        // The store keeps the write account in user_id for calls without a token, so the manager goes here.
        if ( (int)( $facts['actor'] ?? 0 ) > 0 )
        {
            $args['manager'] = (int)$facts['actor'];
        }
        $refused = ( $facts['outcome'] ?? '' ) !== 'done';
        $reason = self::clean( (string)( $facts['reason'] ?? '' ) ) ?? '[redacted]';
        try
        {
            $logger = $this->logger();
        }
        catch ( Throwable $e )
        {
            $logger = null;
        }

        try
        {
            if ( $logger !== null )
            {
                $logger->warning( 'AUDIT ' . $action, $args + array(
                'outcome' => $refused ? 'refused' : 'done', 'actor' => (int)( $facts['actor'] ?? 0 ),
            ) + ( $refused ? array( 'reason' => $reason ) : array() ) );
            }
        }
        catch ( Throwable $e )
        {
            // The log is only one of the three records; the others still run.
        }

        try
        {
            $store = $this->store();
            if ( $store !== null )
            {
                $principal = new expMcpPrincipal( expMcpPrincipal::KIND_LEGACY, self::transport( $facts ),
                                                  (int)( $facts['actor'] ?? 0 ) );
                if ( $refused )
                {
                    $store->refused( self::TOOL, $args, $reason, $principal );
                }
                else
                {
                    $correlation = $store->started( self::TOOL, $args, $principal );
                    $store->finish( $correlation, 'done', self::TOOL, array( $action ) );
                }
            }
        }
        catch ( Throwable $e )
        {
            self::safeLog( $logger, 'error', 'Token audit record failed', array( 'action' => $action, 'error' => $e->getMessage() ) );
        }

        $event = $this->event;
        if ( $event === null && class_exists( 'expAudit' ) )
        {
            $event = array( 'expAudit', 'event' );
        }
        if ( $event !== null )
        {
            try
            {
                $event( self::auditName( $action ), array(
                    'verb' => 'mcp',
                    'x'    => array( 'action' => $action, 'details' => $args, 'via' => 'expmcp',
                                     'outcome' => $refused ? 'refused' : 'done' ),
                ) );
            }
            catch ( Throwable $e )
            {
                self::safeLog( $logger, 'warning', 'expAudit event failed', array( 'action' => $action, 'error' => $e->getMessage() ) );
            }
        }
    }

    /**
     * The allowlisted arguments without anything that looks like a secret.
     */
    public static function arguments( string $action, array $facts ): array
    {
        $args = array();
        foreach ( self::ARGUMENTS as $key )
        {
            $value = $key === 'action' ? $action : ( $facts[$key] ?? null );
            $value = self::clean( $value );
            if ( $value !== null )
            {
                $args[$key] = $value;
            }
        }

        return $args;
    }

    private static function clean( $value )
    {
        if ( is_array( $value ) )
        {
            $out = array();
            foreach ( $value as $item )
            {
                $item = self::clean( $item );
                if ( $item !== null )
                {
                    $out[] = $item;
                }
            }
            return $out;
        }
        if ( $value === null || !is_scalar( $value ) )
        {
            return null;
        }
        foreach ( self::SECRET_PATTERNS as $pattern )
        {
            if ( preg_match( $pattern, (string)$value ) )
            {
                return null;
            }
        }

        return $value;
    }

    /** Logs without ever throwing: an audit failure must not undo the action. */
    private static function safeLog( $logger, string $level, string $message, array $context ): void
    {
        if ( $logger === null )
        {
            return;
        }
        try
        {
            $logger->log( $level, $message, $context );
        }
        catch ( Throwable $e )
        {
        }
    }

    private static function transport( array $facts ): string
    {
        $transport = (string)( $facts['transport'] ?? '' );
        if ( in_array( $transport, array( 'admin', 'cli' ), true ) )
        {
            return $transport;
        }

        return PHP_SAPI === 'cli' ? 'cli' : 'admin';
    }

    private static function auditName( string $action ): string
    {
        if ( class_exists( 'expMcpWriteGuard' ) )
        {
            return expMcpWriteGuard::auditName( $action );
        }

        return 'system.mcp.' . trim( preg_replace( '/[^a-z0-9_.]+/', '_', strtolower( $action ) ), '_.' );
    }

    /** The audit store of the current siteaccess, built on first use. */
    private function store()
    {
        if ( $this->store === null && class_exists( 'expMcpAuditStore' ) && class_exists( 'eZSiteAccess' ) )
        {
            $current = eZSiteAccess::current();
            $this->store = new expMcpAuditStore( (string)( $current['name'] ?? '' ) );
        }

        return $this->store;
    }

    /** The expmcp log ([LogSettings] LogFile), built on first use. */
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
        if ( class_exists( 'eZINI' ) )
        {
            $ini = eZINI::instance( 'expmcp.ini' );
            if ( $ini->hasVariable( 'LogSettings', 'LogFile' ) )
            {
                $configured = (string)$ini->variable( 'LogSettings', 'LogFile' );
                $file = strncmp( $configured, '/', 1 ) === 0 ? $configured : $root . '/' . $configured;
            }
        }
        $this->logger = new expMcpLogger( $file );

        return $this->logger;
    }
}
