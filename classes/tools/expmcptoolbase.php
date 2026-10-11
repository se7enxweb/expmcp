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

    /** @var expMcpWriteGuard|null The write guard; null on a read-only server. */
    protected $writeGuard;

    /**
     * Keys whose values count as personal data. [Privacy] RedactPersonalData
     * replaces them in the answers of the tools that call redact().
     */
    const PERSONAL_KEYS = array(
        'email', 'e_mail', 'mail', 'email_address', 'ip', 'ip_address', 'remote_addr', 'remote_ip', 'client_ip',
        'user_agent', 'useragent', 'phone', 'telephone', 'mobile', 'fax', 'address', 'street', 'street1', 'street2',
        'zip', 'zipcode', 'postal_code', 'postcode', 'city', 'place', 'first_name', 'last_name', 'firstname',
        'lastname', 'full_name', 'customer_name', 'birthday', 'birth_date', 'iban', 'bic', 'account_number',
        'password', 'password_hash', 'token', 'session_key', 'session_id', 'hash', 'secret', 'api_key',
        'login', 'user_login', 'actor', 'actor_login', 'remote_host', 'hostname',
    );

    public function __construct( expMcpSecurity $security, Psr\Log\LoggerInterface $logger, $siteAccess, eZINI $ini,
                                 ?expMcpWriteGuard $writeGuard = null )
    {
        $this->security   = $security;
        $this->logger     = $logger;
        $this->siteAccess = $siteAccess;
        $this->ini        = $ini;
        $this->writeGuard = $writeGuard;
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

    /**
     * The common answer of a list: the rows, and how they relate to the whole.
     */
    protected function page( array $rows, $total, $offset, $limit )
    {
        $rows = array_values( $rows );

        return array(
            'total'    => (int)$total,
            'offset'   => (int)$offset,
            'limit'    => (int)$limit,
            'returned' => count( $rows ),
            'has_more' => (int)$offset + count( $rows ) < (int)$total,
            'items'    => $rows,
        );
    }

    /**
     * The object a caller names by node id, object id or remote id (the
     * first one given counts), and its node when one was named.
     *
     * @return array object (eZContentObject), node (eZContentObjectTreeNode|null)
     * @throws RuntimeException when nothing is named or nothing is found
     */
    protected function resolveObject( $node_id = null, $object_id = null, $remote_id = null )
    {
        $node   = null;
        $object = null;

        if ( $node_id !== null )
        {
            $node = eZContentObjectTreeNode::fetch( (int)$node_id );
            if ( !$node instanceof eZContentObjectTreeNode )
            {
                throw new RuntimeException( "Node {$node_id} does not exist." );
            }
            $object = $node->attribute( 'object' );
        }
        elseif ( $object_id !== null )
        {
            $object = eZContentObject::fetch( (int)$object_id );
            if ( !$object instanceof eZContentObject )
            {
                throw new RuntimeException( "Object {$object_id} does not exist." );
            }
        }
        elseif ( $remote_id !== null && $remote_id !== '' )
        {
            $object = eZContentObject::fetchByRemoteID( (string)$remote_id );
            if ( !$object instanceof eZContentObject )
            {
                throw new RuntimeException( "No object has the remote id '{$remote_id}'." );
            }
        }
        else
        {
            throw new RuntimeException( 'Provide one of "node_id", "object_id" or "remote_id".' );
        }

        if ( !$object instanceof eZContentObject )
        {
            throw new RuntimeException( 'No content object found for the given identifier.' );
        }

        return array( 'object' => $object, 'node' => $node );
    }

    /**
     * @throws RuntimeException when the server is read-only: the action needs
     *                          the write gate, which is closed.
     */
    protected function assertWritable( $action )
    {
        if ( $this->writeGuard instanceof expMcpWriteGuard )
        {
            return;
        }

        throw new RuntimeException( sprintf(
            "'%s' needs write access, which is off: %s.",
            $action,
            implode( '; ', $this->security->writeBlockedReasons() )
        ) );
    }

    /**
     * @return bool [Privacy] RedactPersonalData (default true).
     */
    protected function redacting()
    {
        return expMcpSettings::flag( $this->ini, 'Privacy', 'RedactPersonalData', true );
    }

    /**
     * Replaces personal data in a row (recursively): every value under one
     * of $keys (default PERSONAL_KEYS) becomes "[redacted]" while
     * [Privacy] RedactPersonalData is on. Keys are compared case-insensitively
     * with "-" and " " read as "_".
     */
    protected function redact( $row, ?array $keys = null )
    {
        if ( !$this->redacting() )
        {
            return $row;
        }

        return self::redactValue( $row, array_flip( $keys ?? self::PERSONAL_KEYS ) );
    }

    /**
     * The same redaction for code that has no tool instance (the services
     * bridge).
     */
    public static function redactValue( $value, array $keys )
    {
        if ( !is_array( $value ) )
        {
            return $value;
        }

        foreach ( $value as $key => $item )
        {
            $normal = is_string( $key ) ? strtolower( str_replace( array( '-', ' ' ), '_', $key ) ) : null;
            if ( $normal !== null && isset( $keys[$normal] ) && $item !== null && $item !== '' && !is_bool( $item ) )
            {
                $value[$key] = '[redacted]';
                continue;
            }
            if ( is_array( $item ) )
            {
                $value[$key] = self::redactValue( $item, $keys );
            }
        }

        return $value;
    }

    /**
     * Whether an optional part of the installation is there. expmcp stays
     * usable without each of them; a tool that needs one reports it as data.
     *
     * @param string $feature expservices | contentjobs | audit | eztags | solr | shop
     */
    public static function featureAvailable( $feature )
    {
        $classes = array(
            'expservices' => 'expServicesCatalog',
            'contentjobs' => 'expContentJob',
            'audit'       => 'expAudit',
            'eztags'      => 'eZTagsObject',
            'solr'        => 'eZSolr',
            'shop'        => 'eZOrder',
            'accessreport'=> 'expContentAccessReport',
        );

        return isset( $classes[$feature] ) && class_exists( $classes[$feature] );
    }

    /**
     * An answer for a missing optional part.
     */
    protected function unavailable( $feature, $what )
    {
        return array(
            'error' => "{$what} needs {$feature}, which is not available in this installation.",
            'hint'  => 'This tool keeps working where the part is installed; nothing else is affected.',
        );
    }

    /**
     * Runs $fn as the configured read identity ([Services] ServiceUserLogin;
     * anonymous when empty) and puts the previous user back afterwards.
     */
    protected function asServiceUser( callable $fn )
    {
        return expMcpIdentity::runAs( expMcpIdentity::serviceLogin( $this->ini ), $fn );
    }
}
