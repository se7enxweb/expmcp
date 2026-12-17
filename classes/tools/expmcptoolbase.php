<?php
/**
 * Shared behaviour for expmcp tools.
 *
 * Every tool runs its kernel work inside guard(), so that code which prints
 * cannot corrupt the JSON-RPC stream, and clamps any caller-supplied limit so
 * a broad query cannot flood the agent's context window.
 *
 * guard() is also where every answer and every error message is redacted
 * (expMcpRedactor). It is the one path all tool output takes; a public
 * run* method that returns without it fails ExpMcpRedactionCoverageTest.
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

    /** @var expMcpRedactor|null Built lazily from expmcp.ini. */
    private $redactor = null;

    /** @var expMcpWriteGuard|null The write guard; null on a read-only server. */
    protected $writeGuard;

    /** The keys of PERSONAL_KEYS that hold an e-mail address. */
    const EMAIL_KEYS = array( 'email', 'e_mail', 'mail', 'email_address' );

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

    /**
     * Bridge mode: the tool runs inside the caller's own process (an
     * in-process client such as a web module) as eZUser::currentUser(),
     * answers only what that user may read, and never writes. Off for the
     * stdio and HTTP servers, which keep their behavior unchanged.
     *
     * @var bool
     */
    protected $runAsCurrentUser = false;

    /**
     * Every argument may be left out (bridge construction): the settings
     * default to expmcp.ini, the logger to a logger that drops everything,
     * the siteaccess to the current one and the security gate to a read-only
     * one for the "bridge" transport. The servers keep passing all of them.
     */
    public function __construct( ?expMcpSecurity $security = null, ?Psr\Log\LoggerInterface $logger = null, $siteAccess = null,
                                 ?eZINI $ini = null, ?expMcpWriteGuard $writeGuard = null )
    {
        $this->ini        = $ini ?? eZINI::instance( 'expmcp.ini' );
        $this->security   = $security ?? new expMcpSecurity( $this->ini, false, expMcpSecurity::TRANSPORT_BRIDGE );
        $this->logger     = $logger ?? new Psr\Log\NullLogger();
        $this->siteAccess = $siteAccess ?? self::currentSiteAccessName();
        $this->writeGuard = $writeGuard;
    }

    /**
     * The tools of this class that are safe in bridge mode, as
     * name => array( method, description method, input schema method ).
     * A tool is listed only when, in bridge mode, every answer it gives is
     * limited to what the current user may read and it writes nothing.
     * Default: none.
     *
     * @return array
     */
    public static function bridgeSafe()
    {
        return array();
    }

    /**
     * A tool object in bridge mode: no security object or logger needed,
     * runs as the current user, read-only.
     *
     * @throws RuntimeException when the class declares no bridge-safe tool
     */
    public static function forBridge( $siteAccess = null, ?eZINI $ini = null )
    {
        if ( static::bridgeSafe() === array() )
        {
            throw new RuntimeException( static::class . ' declares no tool that is safe for the in-process bridge.' );
        }

        $tool = new static( null, null, $siteAccess, $ini, null );
        $tool->setRunAsCurrentUser( true );

        return $tool;
    }

    /**
     * Switches bridge mode on or off. On also drops the write guard: a tool
     * in bridge mode never writes.
     *
     * @return static
     */
    public function setRunAsCurrentUser( $on )
    {
        $this->runAsCurrentUser = (bool)$on;
        if ( $this->runAsCurrentUser )
        {
            $this->writeGuard = null;
        }

        return $this;
    }

    /**
     * @return bool whether the tool runs in bridge mode
     */
    public function runsAsCurrentUser()
    {
        return $this->runAsCurrentUser;
    }

    /**
     * @return string the name of the siteaccess this request runs under, '' when none
     */
    public static function currentSiteAccessName()
    {
        $current = class_exists( 'eZSiteAccess' ) ? eZSiteAccess::current() : null;

        return is_array( $current ) && isset( $current['name'] ) ? (string)$current['name'] : '';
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
        $outerClamp    = $this->clamped;
        $this->clamped = null;
        try
        {
            $this->security->assertSiteAccessAllowed( $siteAccess === null ? $this->siteAccess : $siteAccess );

            $result = $this->withClampNote( expMcpBootstrap::guardOutput( $fn, $this->logger ), $this->clamped );
        }
        catch ( Throwable $e )
        {
            // expMcpReferenceHandler hands getMessage() to the client verbatim
            // ({"error": "…"}, expMcpPresenter::failure()). A message that carried a secret
            // is replaced. The server log is protected independently of this:
            // expMcpLogger redacts message and context itself before writing,
            // whoever logs (the SDK, guardOutput's stray-output warning, boot).
            $message = $this->redactor()->redactText( $e->getMessage() );
            if ( $message === $e->getMessage() )
            {
                throw $e;
            }

            throw new RuntimeException( $message, (int)$e->getCode(), $e );
        }
        finally
        {
            $this->clamped = $outerClamp;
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
            $this->redactor = expMcpRedactor::fromIni( $this->ini );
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

        if ( $requested === null )
        {
            return $default;
        }

        $applied = (int)$requested <= 0 ? $default : min( (int)$requested, $max );
        if ( $applied !== (int)$requested )
        {
            // Reported by guard() as applied_limit: a caller asking for 500
            // rows and getting 200 has to be able to tell.
            $this->clamped = array( 'requested' => (int)$requested, 'applied' => $applied );
        }

        return $applied;
    }

    /**
     * clampLimit() with a ceiling of the tool's own below MaxLimit; a cut
     * by the ceiling is reported as applied_limit like any other.
     */
    protected function clampLimitTo( $requested, $ceiling )
    {
        $applied = min( (int)$ceiling, $this->clampLimit( $requested ) );
        if ( $requested !== null && $applied !== (int)$requested )
        {
            $this->clamped = array( 'requested' => (int)$requested, 'applied' => $applied );
        }

        return $applied;
    }

    /**
     * Clamps a count argument other than limit (lines, a length) to
     * [1, $max], $default when omitted or not positive. A changed value is
     * reported by guard() as applied_limit/requested_limit, like a limit.
     *
     * @param int|null $requested
     * @param int      $default
     * @param int      $max
     * @return int
     */
    protected function clampCount( $requested, $default, $max )
    {
        if ( $requested === null )
        {
            return (int)$default;
        }

        $applied = (int)$requested <= 0 ? (int)$default : min( (int)$requested, (int)$max );
        if ( $applied !== (int)$requested )
        {
            $this->clamped = array( 'requested' => (int)$requested, 'applied' => $applied );
        }

        return $applied;
    }

    /** @var array|null requested/applied of the last limit clampLimit() changed, during one guard() call. */
    private $clamped = null;

    /**
     * Adds what clampLimit() changed to an answer: applied_limit and
     * requested_limit, unless the answer is a list or names them itself.
     */
    private function withClampNote( $result, $clamped )
    {
        if ( $clamped === null || !is_array( $result ) || $result === array() || array_is_list( $result )
             || array_key_exists( 'applied_limit', $result ) )
        {
            return $result;
        }

        return $result + array( 'applied_limit' => $clamped['applied'], 'requested_limit' => $clamped['requested'] );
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
     * remainder.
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

        // Bridge mode: what the user may not read is answered exactly like
        // what does not exist, so a refusal does not tell that it is there.
        if ( $this->runAsCurrentUser
             && ( $node instanceof eZContentObjectTreeNode ? !$this->userMayReadNode( $node ) : !$this->userMayReadObject( $object ) ) )
        {
            throw new RuntimeException( self::NOT_READABLE );
        }

        return array( 'object' => $object, 'node' => $node );
    }

    /** The answer of bridge mode for content that is missing or that the user may not read. */
    const NOT_READABLE = 'No content found for the given identifier, or the current user may not read it.';

    /**
     * @return eZUser the user the tool acts for in bridge mode
     */
    protected function currentUser()
    {
        return eZUser::currentUser();
    }

    /**
     * Whether hidden and invisible nodes count: always outside bridge mode
     * (the servers inspect the whole installation); in bridge mode as the
     * siteaccess shows them to its users (site.ini [SiteAccessSettings]
     * ShowHiddenNodes).
     */
    protected function showsHiddenNodes()
    {
        if ( !$this->runAsCurrentUser )
        {
            return true;
        }

        return eZINI::instance( 'site.ini' )->variable( 'SiteAccessSettings', 'ShowHiddenNodes' ) === 'true';
    }

    /**
     * Whether the current user may read the node: content/read on it, and
     * the node visible unless the siteaccess shows hidden nodes. Asked of
     * the kernel each time (not the per-object permission memo), so a
     * second user in the same process gets his own answer.
     */
    protected function userMayReadNode( eZContentObjectTreeNode $node )
    {
        if ( !$this->showsHiddenNodes() && (int)$node->attribute( 'is_invisible' ) )
        {
            return false;
        }

        $userId = (int)$this->currentUser()->attribute( 'contentobject_id' );

        return (int)$node->checkAccess( 'read', false, false, false, false, $userId ) === 1;
    }

    /**
     * Whether the current user may read the object: content/read on it, and
     * at least one visible location unless the siteaccess shows hidden
     * nodes (an object without locations counts by its access alone).
     */
    protected function userMayReadObject( eZContentObject $object )
    {
        $userId = (int)$this->currentUser()->attribute( 'contentobject_id' );
        if ( (int)$object->checkAccess( 'read', false, false, false, false, $userId ) !== 1 )
        {
            return false;
        }

        if ( $this->showsHiddenNodes() )
        {
            return true;
        }

        $nodes = (array)$object->assignedNodes( false );
        if ( $nodes === array() )
        {
            return true;
        }
        foreach ( $nodes as $row )
        {
            if ( !(int)( $row['is_invisible'] ?? 0 ) )
            {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the current user may read this version: content/read on the
     * object, and content/versionread for every version but the published one.
     */
    protected function userMayReadVersion( eZContentObjectVersion $version, ?eZContentObject $object = null )
    {
        $object = $object ?? $version->contentObject();
        if ( !$object instanceof eZContentObject || !$this->userMayReadObject( $object ) )
        {
            return false;
        }
        if ( (int)$version->attribute( 'status' ) === eZContentObjectVersion::STATUS_PUBLISHED )
        {
            return true;
        }

        $userId = (int)$this->currentUser()->attribute( 'contentobject_id' );

        return (int)$version->checkAccess( 'versionread', false, false, false, false, $userId ) === 1;
    }

    /**
     * Whether the current user holds a policy for module/function (a
     * limited policy counts as granted). For the parts of a bridge-safe
     * tool that are site administration rather than content.
     */
    protected function userHasAccessTo( $module, $function )
    {
        $access = $this->currentUser()->hasAccessTo( (string)$module, (string)$function );

        return isset( $access['accessWord'] ) && $access['accessWord'] !== 'no';
    }

    /**
     * The read limitation of the current user for tree fetches in bridge
     * mode, asked fresh: array() for unlimited, the policies for limited,
     * null when the user may read nothing.
     *
     * @return array|null
     */
    protected function readLimitation()
    {
        $access = $this->currentUser()->hasAccessTo( 'content', 'read' );
        $word   = $access['accessWord'] ?? 'no';
        if ( $word === 'yes' )
        {
            return array();
        }
        if ( $word === 'limited' )
        {
            return (array)( $access['policies'] ?? array() );
        }

        return null;
    }

    /**
     * The write guard, but only for a caller the write gate lets through:
     * over HTTP a shared-token or unidentified caller gets null even when
     * the server has writes registered, so it never acts as the write
     * account.
     *
     * @return expMcpWriteGuard|null
     */
    protected function callerGuard()
    {
        return $this->writeGuard instanceof expMcpWriteGuard && $this->security->callerMayWrite()
            ? $this->writeGuard
            : null;
    }

    /**
     * @throws RuntimeException when the server is read-only: the action needs
     *                          the write gate, which is closed.
     */
    protected function assertWritable( $action )
    {
        if ( $this->runAsCurrentUser )
        {
            throw new RuntimeException( sprintf( "'%s' needs write access, which the in-process bridge never has.", $action ) );
        }

        if ( $this->callerGuard() !== null )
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
     * of $keys (default PERSONAL_KEYS) becomes "[redacted]" (an e-mail
     * address "[redacted email]") while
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
                // An address says what it was, as in free text and account blobs.
                $value[$key] = in_array( $normal, self::EMAIL_KEYS, true ) ? expMcpRedactor::EMAIL_REDACTED : '[redacted]';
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
     * The class each optional part brings, and where it ships in an
     * extension, that extension: the autoload map knows the classes of every
     * extension in the tree, active or not, so the class alone proves nothing
     * there (an inactive eztags answered exp_content_meta "tags" with a raw
     * SQL error about a missing table).
     */
    const FEATURES = array(
        'expservices'       => array( 'class' => 'expServicesCatalog', 'extension' => 'expservices', 'label' => 'the extension expservices' ),
        'contentjobs'       => array( 'class' => 'expContentJob', 'extension' => null, 'label' => 'content jobs (expContentJob)' ),
        'audit'             => array( 'class' => 'expAudit', 'extension' => null, 'label' => 'the audit trail (expAudit)' ),
        'eztags'            => array( 'class' => 'eZTagsObject', 'extension' => 'eztags', 'label' => 'the extension eztags' ),
        'solr'              => array( 'class' => 'eZSolr', 'extension' => 'ezfind', 'label' => 'the extension ezfind (eZSolr)' ),
        'shop'              => array( 'class' => 'eZOrder', 'extension' => null, 'label' => 'the shop (eZOrder)' ),
        'accessreport'      => array( 'class' => 'expContentAccessReport', 'extension' => null, 'label' => 'the kernel class expContentAccessReport' ),
        'fileconsistency'   => array( 'class' => 'expFileConsistencyReport', 'extension' => null, 'label' => 'the kernel class expFileConsistencyReport' ),
        'schemaconsistency' => array( 'class' => 'expSchemaConsistencyReport', 'extension' => null, 'label' => 'the kernel class expSchemaConsistencyReport' ),
        'expworkflow'       => array( 'class' => 'expWorkflowEngine', 'extension' => 'expworkflow', 'label' => 'the extension expworkflow' ),
    );

    /**
     * Whether an optional part of the installation is there. expmcp stays
     * usable without each of them; a tool that needs one reports it as data,
     * and the server does not register a tool whose part is missing
     * (expMcpToolTable "feature").
     *
     * A part that ships in an extension counts only while that extension is
     * active for the running siteaccess. Without a booted kernel (no
     * eZExtension loaded) the class decides alone.
     *
     * @param string $feature a key of FEATURES
     */
    public static function featureAvailable( $feature )
    {
        $definition = self::FEATURES[(string)$feature] ?? null;
        if ( $definition === null || !class_exists( $definition['class'] ) )
        {
            return false;
        }

        if ( $definition['extension'] !== null && class_exists( 'eZExtension', false ) )
        {
            return in_array( $definition['extension'], (array)eZExtension::activeExtensions(), true );
        }

        return true;
    }

    /**
     * $actions without those whose part ($features: action => key of
     * FEATURES) this installation lacks.
     *
     * @param string[] $actions
     * @param string[] $features
     * @return string[]
     */
    protected static function actionsWithFeatures( array $actions, array $features )
    {
        return array_values( array_filter( $actions, static function ( $action ) use ( $features ) {
            return !isset( $features[$action] ) || self::featureAvailable( $features[$action] );
        } ) );
    }

    /**
     * @return string What a feature is, for "needs …" messages.
     */
    public static function featureLabel( $feature )
    {
        return self::FEATURES[(string)$feature]['label'] ?? (string)$feature;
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
     * anonymous when empty) and puts the previous user back afterwards. In
     * bridge mode it runs $fn as the current user instead.
     */
    protected function asServiceUser( callable $fn )
    {
        // Bridge mode: no switch, the current user's own policies decide.
        if ( $this->runAsCurrentUser )
        {
            return $fn( $this->currentUser() );
        }

        return expMcpIdentity::runAs( expMcpIdentity::readLogin( $this->ini ), $fn );
    }
}
