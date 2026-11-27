<?php
/**
 * Access gate for expmcp.
 *
 * Two rules, both fail-closed:
 *
 *  1. A siteaccess must be on the allowlist before any tool — including a
 *     read-only one — may run against it. An empty allowlist denies everything.
 *
 *  2. Write-capable tools require the INI switch *and* the --allow-write
 *     command line flag. Two independent switches mean an accidentally
 *     committed INI cannot by itself hand an agent publish rights.
 *
 *  3. Over stdio the flag opens writes. Over HTTP the flag is not used:
 *     writes need [Security] AllowHttpWrite, and even then only callers with
 *     a per-agent token may write (principalMayWrite()); a shared token or
 *     a bare local process never does. See README.md.
 */
class expMcpSecurity
{
    /**
     * The transport of a tool called in process by another extension
     * (expMcpBridge). It never writes.
     */
    const TRANSPORT_BRIDGE = 'bridge';

    /** @var bool Value of the --allow-write command line flag. */
    private $writeFlag;

    /** @var eZINI */
    private $ini;

    /** @var string Transport this server instance is running. */
    private $transport;

    public function __construct( eZINI $ini, $writeFlag, $transport = 'stdio' )
    {
        $this->ini       = $ini;
        $this->writeFlag = (bool)$writeFlag;
        $this->transport = (string)$transport;
    }

    /**
     * Write tools are registered only when every gate agrees.
     */
    public function writeEnabled()
    {
        if ( $this->transport === 'stdio' )
        {
            return $this->iniAllowsWrite() && $this->writeFlag;
        }

        if ( $this->transport === 'http' )
        {
            return $this->iniAllowsWrite() && $this->iniAllowsHttpWrite();
        }

        return false;
    }

    /**
     * Whether this caller may use write tools on this transport. Over stdio
     * every caller may (the process owner started the server); over HTTP
     * only a per-agent token identifies who writes.
     */
    public function principalMayWrite( expMcpPrincipal $principal ): bool
    {
        if ( $this->transport === 'stdio' )
        {
            return true;
        }

        return $this->transport === 'http' && $principal->kind() === expMcpPrincipal::KIND_TOKEN;
    }

    /**
     * Whether the caller of the current request may use the server's write
     * gate. writeEnabled() is server-wide; a tool that switches to the write
     * account on its own (not through the hidden-tool decorator) asks this
     * instead. Without a principal only stdio qualifies: over HTTP an
     * unidentified caller never writes.
     */
    public function callerMayWrite(): bool
    {
        if ( !$this->writeEnabled() )
        {
            return false;
        }
        $principal = expMcpPrincipal::current();

        return $principal === null ? $this->transport === 'stdio' : $this->principalMayWrite( $principal );
    }

    /**
     * @return string the transport this server instance runs: stdio, http or bridge
     */
    public function transport()
    {
        return $this->transport;
    }

    private function iniAllowsHttpWrite()
    {
        return $this->ini->hasVariable( 'Security', 'AllowHttpWrite' )
            && $this->ini->variable( 'Security', 'AllowHttpWrite' ) === 'true';
    }

    private function iniAllowsWrite()
    {
        return $this->ini->hasVariable( 'Security', 'AllowWrite' )
            && $this->ini->variable( 'Security', 'AllowWrite' ) === 'true';
    }

    /**
     * Explains which gate is closed, for the startup banner and the log. An
     * operator who passed --allow-write and got a read-only server needs to
     * know which of three switches was responsible.
     *
     * @return string[] Human-readable reasons; empty when writes are enabled.
     */
    public function writeBlockedReasons()
    {
        $reasons = array();

        if ( !$this->iniAllowsWrite() )
        {
            $reasons[] = '[Security] AllowWrite is not "true" in expmcp.ini';
        }

        if ( $this->transport !== 'http' && !$this->writeFlag )
        {
            $reasons[] = 'the --allow-write command line flag was not given';
        }

        if ( $this->transport === self::TRANSPORT_BRIDGE )
        {
            $reasons[] = 'tools called in process through the bridge are read-only';
        }
        elseif ( $this->transport === 'http' )
        {
            if ( !$this->iniAllowsHttpWrite() )
            {
                $reasons[] = '[Security] AllowHttpWrite is not "true" in expmcp.ini (over http writes are open to per-agent token callers only)';
            }
        }
        elseif ( $this->transport !== 'stdio' )
        {
            $reasons[] = sprintf( 'the %s transport does not support writes', $this->transport );
        }

        return $reasons;
    }

    /**
     * @return string[] Siteaccesses this server instance may touch.
     */
    public function allowedSiteAccesses()
    {
        if ( !$this->ini->hasVariable( 'Security', 'AllowedSiteAccesses' ) )
        {
            return array();
        }

        $list = $this->ini->variable( 'Security', 'AllowedSiteAccesses' );
        if ( !is_array( $list ) )
        {
            $list = array( $list );
        }

        return array_values( array_filter( $list, static function ( $v ) {
            return is_string( $v ) && $v !== '';
        } ) );
    }

    /**
     * The keys of site.ini [DatabaseSettings] that say which database a
     * siteaccess reads. User and password are left out: two logins to the
     * same database are the same data.
     */
    const DATABASE_KEYS = array( 'DatabaseImplementation', 'Server', 'Port', 'Socket', 'Database' );

    /**
     * Whether two siteaccesses read the same database, given the values of
     * their site.ini [DatabaseSettings] (missing keys count as empty). A
     * siteaccess without a database name is never the same as another one:
     * the answer must not be "yes" because two settings are equally unknown.
     *
     * @param array $a [DatabaseSettings] of one siteaccess
     * @param array $b [DatabaseSettings] of the other
     */
    public static function sameDatabase( array $a, array $b )
    {
        if ( trim( (string)( $a['Database'] ?? '' ) ) === '' || trim( (string)( $b['Database'] ?? '' ) ) === '' )
        {
            return false;
        }
        foreach ( self::DATABASE_KEYS as $key )
        {
            $left  = trim( (string)( $a[$key] ?? '' ) );
            $right = trim( (string)( $b[$key] ?? '' ) );
            if ( $key === 'Socket' )
            {
                // "disabled" is the kernel's way of saying "no socket"
                $left  = $left === 'disabled' ? '' : $left;
                $right = $right === 'disabled' ? '' : $right;
            }
            if ( $left !== $right )
            {
                return false;
            }
        }

        return true;
    }

    /**
     * The siteaccesses of $siteAccesses that read the same database as the
     * current one. The administration's console, self-test and settings view
     * run tools as the signed-in administrator of ONE installation; a
     * development host that serves several installations from one tree would
     * otherwise let it read the others (admin review 16.10.2026).
     *
     * @param string[] $siteAccesses
     * @param array    $current      [DatabaseSettings] of the current siteaccess
     * @param callable $settingsOf   siteaccess name => its [DatabaseSettings] (array)
     * @return string[]
     */
    public static function sameDatabaseSiteAccesses( array $siteAccesses, array $current, callable $settingsOf )
    {
        $same = array();
        foreach ( $siteAccesses as $siteAccess )
        {
            $settings = $settingsOf( $siteAccess );
            if ( is_array( $settings ) && self::sameDatabase( $current, $settings ) )
            {
                $same[] = $siteAccess;
            }
        }

        return $same;
    }

    public function siteAccessAllowed( $siteAccess )
    {
        return in_array( $siteAccess, $this->allowedSiteAccesses(), true );
    }

    /**
     * @throws RuntimeException when the siteaccess is not permitted.
     */
    public function assertSiteAccessAllowed( $siteAccess )
    {
        if ( $this->siteAccessAllowed( $siteAccess ) )
        {
            return;
        }

        $allowed = $this->allowedSiteAccesses();
        $hint    = $allowed
            ? 'Allowed: ' . implode( ', ', $allowed )
            : 'The allowlist is empty, which denies every siteaccess.';

        throw new RuntimeException(
            "Siteaccess '{$siteAccess}' is not permitted by [Security] AllowedSiteAccesses in expmcp.ini. {$hint}"
        );
    }

    /**
     * The user account write tools act as. Write operations run through the
     * normal eZUser/eZRole policy check under this login rather than through
     * a permission model of expmcp's own.
     */
    public function writeUserLogin()
    {
        if ( !$this->ini->hasVariable( 'Security', 'WriteUserLogin' ) )
        {
            return '';
        }

        return trim( (string)$this->ini->variable( 'Security', 'WriteUserLogin' ) );
    }
}
