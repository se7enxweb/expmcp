<?php
/**
 * Shared behaviour for ezmcp tools.
 *
 * Every tool runs its kernel work inside guard(), so that code which prints
 * cannot corrupt the JSON-RPC stream, and clamps any caller-supplied limit so
 * a broad query cannot flood the agent's context window.
 *
 * guard() is also where every answer and every error message is redacted
 * (#756, ezmcpRedactor). It is the one path all tool output takes; a public
 * run* method that returns without it fails EzmcpRedactionCoverageTest.
 */
abstract class ezmcpToolBase
{
    /** @var ezmcpSecurity */
    protected $security;

    /** @var Psr\Log\LoggerInterface */
    protected $logger;

    /** @var string */
    protected $siteAccess;

    /** @var eZINI */
    protected $ini;

    /** @var ezmcpRedactor|null Built lazily from ezmcp.ini. */
    private $redactor = null;

    public function __construct( ezmcpSecurity $security, Psr\Log\LoggerInterface $logger, $siteAccess, eZINI $ini )
    {
        $this->security   = $security;
        $this->logger     = $logger;
        $this->siteAccess = $siteAccess;
        $this->ini        = $ini;
    }

    /**
     * Runs $fn with the siteaccess gate applied and stdout captured.
     *
     * @return mixed
     */
    protected function guard( callable $fn, $siteAccess = null )
    {
        // Tools that let the caller name a siteaccess must have *that* one
        // checked, not the one the process happens to have booted under —
        // otherwise the allowlist would gate the wrong thing entirely.
        //
        // Redaction wraps the gate as well: its refusal is an error message
        // like any other, and every message leaves through the same door.
        try
        {
            $this->security->assertSiteAccessAllowed( $siteAccess === null ? $this->siteAccess : $siteAccess );

            $result = ezmcpBootstrap::guardOutput( $fn, $this->logger );
        }
        catch ( Throwable $e )
        {
            // php-mcp/server hands getMessage() to the client verbatim
            // ("Tool execution failed: …"). A message that carried a secret
            // is replaced. The server log is protected independently of this:
            // ezmcpLogger redacts message and context itself before writing,
            // whoever logs (the SDK, guardOutput's stray-output warning, boot).
            $message = $this->redactor()->redactText( $e->getMessage() );
            if ( $message === $e->getMessage() )
            {
                throw $e;
            }

            throw new RuntimeException( $message, (int)$e->getCode(), $e );
        }

        return $this->redactor()->redact( $result );
    }

    /**
     * The redactor every answer goes through. Also for tools that redact
     * part of their answer themselves, so both use the same list.
     */
    protected function redactor()
    {
        if ( $this->redactor === null )
        {
            $this->redactor = ezmcpRedactor::fromIni( $this->ini );
        }

        return $this->redactor;
    }

    /**
     * @param int|null $requested Caller's limit, if any.
     * @return int Clamped to [1, MaxLimit].
     */
    protected function clampLimit( $requested )
    {
        $default = (int)$this->setting( 'ToolSettings', 'DefaultLimit', 25 );
        $max     = (int)$this->setting( 'ToolSettings', 'MaxLimit', 200 );

        if ( $requested === null || (int)$requested <= 0 )
        {
            return $default;
        }

        return min( (int)$requested, $max );
    }

    protected function setting( $block, $key, $default )
    {
        if ( !$this->ini->hasVariable( $block, $key ) )
        {
            return $default;
        }

        $value = $this->ini->variable( $block, $key );

        return ( $value === '' || $value === null ) ? $default : $value;
    }

    /**
     * Truncates long strings so a single field cannot dominate a response.
     * The marker keeps the truncation visible rather than silent.
     *
     * Redacts before it cuts: a cut can land inside "https://user:pass@host"
     * or "password=…" and leave a fragment no pattern recognises any more —
     * the central pass in guard() would then see only the harmless-looking
     * remainder (#756).
     */
    protected function truncate( $value, $max = 2000 )
    {
        $value = $this->redactor()->redactText( (string)$value );

        if ( mb_strlen( $value ) <= $max )
        {
            return $value;
        }

        return mb_substr( $value, 0, $max ) . sprintf( '… [truncated, %d chars total]', mb_strlen( $value ) );
    }

    /**
     * Paths are reported relative to the installation root; absolute paths are
     * noise and leak the host layout into the agent's context.
     */
    protected function relativePath( $path )
    {
        $root = ezmcpBootstrap::rootDir();
        $path = (string)$path;

        // INI placement records paths built from __DIR__ traversal; normalise
        // those before stripping the root.
        $real = realpath( $path );
        if ( $real !== false )
        {
            $path = $real;
        }

        if ( $root !== '' && str_starts_with( $path, $root . '/' ) )
        {
            return substr( $path, strlen( $root ) + 1 );
        }

        return $path;
    }
}
