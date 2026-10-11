<?php
/**
 * Shared behaviour for expmcp tools.
 *
 * Every tool runs its kernel work inside guard(), so that code which prints
 * cannot corrupt the JSON-RPC stream, and clamps any caller-supplied limit so
 * a broad query cannot flood the agent's context window.
 */
abstract class expMcpToolBase
{
    /** @var expMcpSecurity */
    protected $security;

    /** @var Psr\Log\LoggerInterface */
    protected $logger;

    /** @var string */
    protected $siteAccess;

    /** @var eZINI */
    protected $ini;

    public function __construct( expMcpSecurity $security, Psr\Log\LoggerInterface $logger, $siteAccess, eZINI $ini )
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
        $this->security->assertSiteAccessAllowed( $siteAccess === null ? $this->siteAccess : $siteAccess );

        return expMcpBootstrap::guardOutput( $fn, $this->logger );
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
     */
    protected function truncate( $value, $max = 2000 )
    {
        $value = (string)$value;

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
        $root = expMcpBootstrap::rootDir();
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
