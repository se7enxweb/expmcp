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
 *  3. Writes are confined to the stdio transport. Over HTTP the server knows
 *     no caller identity -- at most a shared token (expMcpHttpGate) -- and
 *     every local process can reach the port; granting that surface write
 *     access to the CMS is not defensible. See README.md.
 */
class expMcpSecurity
{
    /**
     * The transport of a tool called in process by another extension
     * (expMcpBridge). It never writes: transportAllowsWrite() is stdio only.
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
        return $this->iniAllowsWrite() && $this->writeFlag && $this->transportAllowsWrite();
    }

    /**
     * @return string the transport this server instance runs: stdio, http or bridge
     */
    public function transport()
    {
        return $this->transport;
    }

    public function transportAllowsWrite()
    {
        return $this->transport === 'stdio';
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

        if ( !$this->writeFlag )
        {
            $reasons[] = 'the --allow-write command line flag was not given';
        }

        if ( $this->transport === self::TRANSPORT_BRIDGE )
        {
            $reasons[] = 'tools called in process through the bridge are read-only';
        }
        elseif ( !$this->transportAllowsWrite() )
        {
            $reasons[] = sprintf(
                'the %s transport cannot authenticate callers, so writes are confined to stdio',
                $this->transport
            );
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
