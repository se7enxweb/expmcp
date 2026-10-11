<?php

use PhpMcp\Schema\ServerCapabilities;
use PhpMcp\Server\Server;

/**
 * Assembles the MCP server: reads configuration, wires the logger and the
 * security gate, and registers the tool set.
 *
 * Tools are registered manually rather than through attribute discovery. The
 * schemas are written by hand because they are part of the contract with the
 * agent — a generated schema drifts silently, and the description text is what
 * decides whether the right tool gets picked at all.
 *
 * Handlers are closures on purpose: php-mcp/server treats a closure as a
 * ReflectionFunction and, given an explicit name, description and inputSchema,
 * infers nothing. That keeps the eZ-style classes free of SDK coupling.
 */
class ezmcpServerFactory
{
    /** @var eZINI */
    private $ini;

    /** @var Psr\Log\LoggerInterface */
    private $logger;

    /** @var ezmcpSecurity */
    private $security;

    /** @var string */
    private $siteAccess;

    /** @var ezmcpWriteGuard|null Created lazily; shared by all write tools. */
    private $guard = null;

    public function __construct( eZINI $ini, Psr\Log\LoggerInterface $logger, ezmcpSecurity $security, $siteAccess )
    {
        $this->ini        = $ini;
        $this->logger     = $logger;
        $this->security   = $security;
        $this->siteAccess = $siteAccess;
    }

    /**
     * @return Server Ready to be handed a transport.
     */
    public function build()
    {
        $builder = Server::make()
            ->withServerInfo( $this->setting( 'ServerSettings', 'Name', 'exponential-ezmcp' ),
                              $this->setting( 'ServerSettings', 'Version', '0.2.0' ) )
            ->withCapabilities( ServerCapabilities::make(
                tools: true,
                resources: false,
                prompts: false
            ) )
            ->withLogger( $this->logger )
            ->withInstructions( $this->instructions() )
            ->withSession( 'array', $this->sessionTtl() );

        $this->registerReadOnlyTools( $builder );

        if ( $this->security->writeEnabled() )
        {
            $this->logger->warning( 'Write tools enabled', array(
                'siteaccess' => $this->siteAccess,
                'account'    => $this->security->writeUserLogin(),
            ) );
            $this->registerWriteTools( $builder );
        }
        else
        {
            $this->logger->info( 'Read-only: ' . implode( '; ', $this->security->writeBlockedReasons() ) );
        }

        return $builder->build();
    }

    /**
     * Wie lange eine Sitzung gilt, in Sekunden.
     *
     * **Warum das ueberhaupt gesetzt wird.** `php-mcp/server` 3.3.0 laesst eine
     * Sitzung nach **einer Stunde** verfallen (`ServerBuilder::$sessionTtl`).
     * Fuer den stdio-Transport ist das sinnlos: es gibt genau einen Client fuer
     * die Lebensdauer des Prozesses, und niemand meldet sich neu an. Es ist
     * ausserdem toedlich -- wortwoertlich:
     *
     *   1. Nach dem Verfall findet `Protocol::processMessage()` keine Sitzung
     *      mehr (`$session === null`, Protocol.php:122).
     *   2. Es will darauf mit `Error::forInvalidRequest( …, $message->id )`
     *      antworten.
     *   3. Kam die Nachricht als **Notification**, ist `$message->id` `null`.
     *   4. `Error::forInvalidRequest( string $message, string|int $id = '' )`
     *      ist nicht nullable -- `TypeError`, die Event-Loop stirbt, der Server
     *      ist weg.
     *
     * Gemessen am 2026-09-08, 09:02:29 in `var/log/ezmcp.log`: genau diese
     * Kette hat den Server mitten in einer Sitzung beendet. Fuer den Client
     * sieht das aus, als gaebe es die Werkzeuge nicht mehr.
     *
     * Der Fehler liegt in der Bibliothek und gehoert dorthin gemeldet (JSON-RPC
     * verlangt fuer eine ungueltige Anfrage ohne Kennung ausdruecklich
     * `"id": null`). Bis dahin nehmen wir ihm den Ausloeser: eine Sitzung, die
     * nicht verfaellt, wird nie `null`.
     *
     * **Fuer den HTTP-Transport gilt das nicht** -- dort melden sich mehrere
     * Clients an, und eine Sitzung, die nie verfaellt, ist ein Leck. Deshalb
     * eine Einstellung und keine Konstante.
     */
    private function sessionTtl()
    {
        return (int) $this->setting( 'ServerSettings', 'SessionTtlSeconds', '2592000' );
    }

    /**
     * Closure parameter *names* are the binding contract: the SDK maps incoming
     * arguments onto them by name, so each closure mirrors its inputSchema.
     */
    private function registerReadOnlyTools( $builder )
    {
        $args = array( $this->security, $this->logger, $this->siteAccess, $this->ini );

        $systemInfo = new ezmcpSystemInfoTool( ...$args );
        $builder->withTool(
            static function () use ( $systemInfo ) { return $systemInfo->run(); },
            name: 'ez_system_info',
            description: ezmcpSystemInfoTool::description(),
            inputSchema: ezmcpSystemInfoTool::inputSchema()
        );

        $iniResolve = new ezmcpIniResolveTool( ...$args );
        $builder->withTool(
            static function (
                string $file,
                ?string $block = null,
                ?string $setting = null,
                ?string $siteaccess = null
            ) use ( $iniResolve ) {
                return $iniResolve->run( $file, $block, $setting, $siteaccess );
            },
            name: 'ez_ini_resolve',
            description: ezmcpIniResolveTool::description(),
            inputSchema: ezmcpIniResolveTool::inputSchema()
        );

        $templateResolve = new ezmcpTemplateResolveTool( ...$args );
        $builder->withTool(
            static function ( string $template, ?array $conditions = null, ?int $limit = null ) use ( $templateResolve ) {
                return $templateResolve->run( $template, $conditions, $limit );
            },
            name: 'ez_template_resolve',
            description: ezmcpTemplateResolveTool::description(),
            inputSchema: ezmcpTemplateResolveTool::inputSchema()
        );

        $classTool = new ezmcpClassTool( ...$args );
        $builder->withTool(
            static function ( ?string $filter = null, ?int $limit = null ) use ( $classTool ) {
                return $classTool->runList( $filter, $limit );
            },
            name: 'ez_class_list',
            description: ezmcpClassTool::listDescription(),
            inputSchema: ezmcpClassTool::listInputSchema()
        );
        $builder->withTool(
            static function ( ?string $identifier = null, ?int $id = null ) use ( $classTool ) {
                return $classTool->runDescribe( $identifier, $id );
            },
            name: 'ez_class_describe',
            description: ezmcpClassTool::describeDescription(),
            inputSchema: ezmcpClassTool::describeInputSchema()
        );

        $contentTool = new ezmcpContentTool( ...$args );
        $builder->withTool(
            static function (
                ?int $parent_node_id = null,
                ?array $class_identifier = null,
                ?int $depth = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $contentTool ) {
                return $contentTool->runQuery( $parent_node_id, $class_identifier, $depth, $limit, $offset );
            },
            name: 'ez_content_query',
            description: ezmcpContentTool::queryDescription(),
            inputSchema: ezmcpContentTool::queryInputSchema()
        );
        $builder->withTool(
            static function (
                ?int $node_id = null,
                ?int $object_id = null,
                ?string $remote_id = null,
                ?int $max_value_length = null
            ) use ( $contentTool ) {
                return $contentTool->runGet( $node_id, $object_id, $remote_id, $max_value_length );
            },
            name: 'ez_content_get',
            description: ezmcpContentTool::getDescription(),
            inputSchema: ezmcpContentTool::getInputSchema()
        );

        $fetchTool = new ezmcpFetchTool( ...$args );
        $builder->withTool(
            static function (
                ?string $module = null,
                ?string $function = null,
                ?bool $execute = null,
                ?array $parameters = null,
                ?int $limit = null
            ) use ( $fetchTool ) {
                return $fetchTool->run( $module, $function, $execute, $parameters, $limit );
            },
            name: 'ez_fetch',
            description: ezmcpFetchTool::description(),
            inputSchema: ezmcpFetchTool::inputSchema()
        );

        $solrTool = new ezmcpSolrQueryTool( ...$args );
        $builder->withTool(
            static function (
                string $q,
                ?array $fq = null,
                ?array $fl = null,
                ?string $sort = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $solrTool ) {
                return $solrTool->run( $q, $fq, $fl, $sort, $limit, $offset );
            },
            name: 'ez_solr_query',
            description: ezmcpSolrQueryTool::description(),
            inputSchema: ezmcpSolrQueryTool::inputSchema()
        );

        $logTail = new ezmcpLogTailTool( ...$args );
        $builder->withTool(
            static function ( ?string $file = null, ?int $lines = null, ?string $contains = null ) use ( $logTail ) {
                return $logTail->run( $file, $lines, $contains );
            },
            name: 'ez_log_tail',
            description: ezmcpLogTailTool::description(),
            inputSchema: ezmcpLogTailTool::inputSchema()
        );

        $roleTool = new ezmcpRoleTool( ...$args );
        $builder->withTool(
            static function (
                ?string $role = null,
                ?string $login = null,
                ?string $module = null,
                ?string $function = null,
                ?int $limit = null
            ) use ( $roleTool ) {
                return $roleTool->run( $role, $login, $module, $function, $limit );
            },
            name: 'ez_role_describe',
            description: ezmcpRoleTool::description(),
            inputSchema: ezmcpRoleTool::inputSchema()
        );

        // Trash listing is read-only, so the tool is always registered. Its
        // restore and purge actions check for a write guard themselves and
        // report why they are unavailable, which is more useful than the tool
        // silently not existing when someone is looking for deleted content.
        $trashTool = new ezmcpTrashTool( $this->security, $this->logger, $this->siteAccess, $this->ini, $this->writeGuard() );
        $builder->withTool(
            static function (
                ?string $action = null,
                ?int $object_id = null,
                ?int $parent_node_id = null,
                ?bool $confirm = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $trashTool ) {
                return $trashTool->run( $action, $object_id, $parent_node_id, $confirm, $limit, $offset );
            },
            name: 'ez_trash',
            description: ezmcpTrashTool::description(),
            inputSchema: ezmcpTrashTool::inputSchema()
        );

        // Accounts are content objects with a second table and a tree-shaped
        // group membership behind them; reading one back is how a caller
        // checks what ez_user_write did. Read-only, so always registered.
        $userTool = new ezmcpUserTool( ...$args );
        $builder->withTool(
            static function ( ?string $login = null, ?int $user_id = null ) use ( $userTool ) {
                return $userTool->runGet( $login, $user_id );
            },
            name: 'ez_user_get',
            description: ezmcpUserTool::getDescription(),
            inputSchema: ezmcpUserTool::getInputSchema()
        );
    }

    /**
     * @return ezmcpWriteGuard|null Null when the server is read-only.
     */
    private function writeGuard()
    {
        if ( !$this->security->writeEnabled() )
        {
            return null;
        }

        if ( $this->guard === null )
        {
            $this->guard = new ezmcpWriteGuard( $this->security, $this->logger );
        }

        return $this->guard;
    }

    /**
     * Write tools. Reached only when every gate in ezmcpSecurity agrees:
     * the INI switch, the --allow-write flag, and a transport that can
     * authenticate its callers.
     */
    private function registerWriteTools( $builder )
    {
        $guardian = $this->writeGuard();
        $args     = array( $this->security, $this->logger, $this->siteAccess, $this->ini, $guardian );

        $contentWrite = new ezmcpContentWriteTool( ...$args );
        $builder->withTool(
            static function (
                string $action,
                ?int $parent_node_id = null,
                ?string $class_identifier = null,
                ?int $node_id = null,
                ?int $object_id = null,
                ?string $remote_id = null,
                ?array $attributes = null,
                ?string $language = null,
                ?bool $move_to_trash = null,
                ?int $confirm_nodes = null
            ) use ( $contentWrite ) {
                return $contentWrite->run(
                    $action, $parent_node_id, $class_identifier, $node_id, $object_id,
                    $remote_id, $attributes, $language, $move_to_trash, $confirm_nodes
                );
            },
            name: 'ez_content_write',
            description: ezmcpContentWriteTool::description(),
            inputSchema: ezmcpContentWriteTool::inputSchema()
        );

        $maintenance = new ezmcpMaintenanceTool( ...$args );
        $builder->withTool(
            static function ( ?array $cache_id = null, ?bool $all = null ) use ( $maintenance ) {
                return $maintenance->runCacheClear( $cache_id, $all );
            },
            name: 'ez_cache_clear',
            description: ezmcpMaintenanceTool::cacheDescription(),
            inputSchema: ezmcpMaintenanceTool::cacheInputSchema()
        );
        $builder->withTool(
            static function () use ( $maintenance ) {
                return $maintenance->runAutoloadRegen();
            },
            name: 'ez_autoload_regen',
            description: ezmcpMaintenanceTool::autoloadDescription(),
            inputSchema: ezmcpMaintenanceTool::autoloadInputSchema()
        );

        $classWrite = new ezmcpClassWriteTool( ...$args );
        $builder->withTool(
            static function (
                string $action,
                string $class_identifier,
                ?string $field = null,
                ?string $value = null,
                ?string $attribute_identifier = null,
                ?string $datatype = null,
                ?string $name = null,
                ?bool $is_required = null,
                ?int $confirm_objects = null,
                ?string $attribute_field = null
            ) use ( $classWrite ) {
                return $classWrite->run(
                    $action, $class_identifier, $field, $value,
                    $attribute_identifier, $datatype, $name, $is_required, $confirm_objects,
                    $attribute_field
                );
            },
            name: 'ez_class_write',
            description: ezmcpClassWriteTool::description(),
            inputSchema: ezmcpClassWriteTool::inputSchema()
        );

        // ez_content_write cannot create an account: the ezuser datatype takes
        // "login|email|hash|hash_type" and no plain password, so hashing and
        // hash-type choice would land on the caller. This tool owns that.
        $userWrite = new ezmcpUserTool( ...$args );
        $builder->withTool(
            static function (
                string $action,
                ?string $login = null,
                ?int $user_id = null,
                ?string $password = null,
                ?string $email = null,
                ?int $parent_node_id = null,
                ?int $group_node_id = null,
                ?bool $enabled = null,
                ?array $attributes = null
            ) use ( $userWrite ) {
                return $userWrite->runWrite(
                    $action, $login, $user_id, $password, $email,
                    $parent_node_id, $group_node_id, $enabled, $attributes
                );
            },
            name: 'ez_user_write',
            description: ezmcpUserTool::writeDescription(),
            inputSchema: ezmcpUserTool::writeInputSchema()
        );
    }

    private function instructions()
    {
        return 'Tools for inspecting a running Exponential 6 (eZ Publish Legacy fork) installation. '
             . 'They report runtime state — resolved configuration, actual content, index contents — '
             . 'which is not derivable from the source tree. Prefer these over guessing from files.';
    }

    private function setting( $block, $key, $default )
    {
        if ( !$this->ini->hasVariable( $block, $key ) )
        {
            return $default;
        }

        $value = $this->ini->variable( $block, $key );

        return ( $value === '' || $value === null ) ? $default : $value;
    }
}
