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
class expMcpServerFactory
{
    /** @var eZINI */
    private $ini;

    /** @var Psr\Log\LoggerInterface */
    private $logger;

    /** @var expMcpSecurity */
    private $security;

    /** @var string */
    private $siteAccess;

    /** @var expMcpWriteGuard|null Created lazily; shared by all write tools. */
    private $guard = null;

    /** @var expMcpToolSelection */
    private $selection;

    /** @var array name => reason, for every tool the server registers */
    private $registered = array();

    /** @var array name => reason, for every tool the selection left out */
    private $skipped = array();

    /** @var array Counts of the generated service tools */
    private $serviceCounts = array( 'read' => 0, 'write' => 0, 'skipped' => 0, 'error' => '' );

    public function __construct( eZINI $ini, Psr\Log\LoggerInterface $logger, expMcpSecurity $security, $siteAccess,
                                 ?string $profile = null )
    {
        $this->ini        = $ini;
        $this->logger     = $logger;
        $this->security   = $security;
        $this->siteAccess = $siteAccess;
        $this->selection  = new expMcpToolSelection( $ini, $profile );
    }

    /**
     * What the server registered and why, for exp_system_info.
     */
    public function toolReport()
    {
        $native = 0;
        foreach ( array_keys( $this->registered ) as $name )
        {
            if ( !str_starts_with( $name, 'exp_svc_' ) && !str_starts_with( $name, 'ez_' ) )
            {
                $native++;
            }
        }

        return $this->selection->summary() + array(
            'registered'       => count( $this->registered ),
            'native'           => $native,
            'legacy_aliases'   => count( $this->legacyNames ),
            'generated_read'   => $this->serviceCounts['read'],
            'generated_write'  => $this->serviceCounts['write'],
            'services_error'   => $this->serviceCounts['error'],
            'not_registered'   => $this->skipped,
        );
    }

    public function selection()
    {
        return $this->selection;
    }

    /**
     * @return Server Ready to be handed a transport.
     */
    public function build()
    {
        $this->selection->assertValid();

        $builder = Server::make()
            ->withServerInfo( $this->setting( 'ServerSettings', 'Name', 'exponential-expmcp' ),
                              $this->setting( 'ServerSettings', 'Version', '0.3.1' ) )
            ->withCapabilities( ServerCapabilities::make(
                tools: true,
                resources: false,
                prompts: false
            ) )
            ->withLogger( $this->logger )
            ->withInstructions( $this->instructions() )
            ->withSession( 'array', $this->sessionTtl() )
            ->withPaginationLimit( max( 10, (int)$this->setting( 'ServerSettings', 'ListPageSize', '1000' ) ) );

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

        $this->registerServiceTools( $builder );

        $this->logger->info( 'Tools registered', array(
            'profile'         => $this->selection->profile() . ' (' . $this->selection->source() . ')',
            'registered'      => count( $this->registered ),
            'generated_read'  => $this->serviceCounts['read'],
            'generated_write' => $this->serviceCounts['write'],
            'left_out'        => count( $this->skipped ),
        ) );

        if ( $this->legacyNames !== array() )
        {
            $this->logger->info( 'Legacy tool names registered as deprecated aliases ([Compatibility] LegacyToolNames)', array(
                'aliases' => count( $this->legacyNames ),
            ) );
        }

        return $builder->build();
    }

    /** @var string[] Legacy ez_* names registered as aliases. */
    private $legacyNames = array();

    /**
     * Registers one tool, and with [Compatibility] LegacyToolNames enabled
     * also its name from before the rename (exp_system_info was
     * ez_system_info), so AI clients and scripts that still call the old
     * names keep working.
     *
     * $make builds the handler. It is called once per registered name with
     * the function the tool's result is passed through: unchanged for the
     * current name, with a deprecation note added for the old one. The SDK
     * binds arguments to the handler's parameter names, so the alias has to
     * be the same closure with the same signature, not a wrapper around it.
     *
     * The named arguments name, description and inputSchema are kept side by
     * side as with withTool(): the tool catalog of the admin module reads
     * them from this file.
     */
    private function addTool( $builder, Closure $make, string $name, string $description, array $inputSchema )
    {
        $decision = $this->selection->decide( $name );
        if ( !$decision['active'] )
        {
            $this->skipped[$name] = $decision['reason'];
            return;
        }
        $this->registered[$name] = $decision['reason'];

        $builder->withTool(
            $make( static function ( $result ) { return $result; } ),
            name: $name,
            description: $description,
            inputSchema: $inputSchema
        );

        // Only the tools that had an ez_* name in 0.2.0 get one back; a tool
        // added later never had another name.
        if ( !in_array( $name, expMcpToolSelection::ORIGINAL_TOOLS, true ) || !expMcpSettings::legacyToolNames( $this->ini ) )
        {
            return;
        }

        $legacy = 'ez_' . substr( $name, strlen( 'exp_' ) );
        $builder->withTool(
            $make( self::deprecatedAnswer( $legacy, $name, $this->logger ) ),
            name: $legacy,
            description: "Deprecated: the old name of {$name}. Call {$name} instead; this name is removed "
                       . "once [Compatibility] LegacyToolNames is disabled. " . $description,
            inputSchema: $inputSchema
        );
        $this->legacyNames[] = $legacy;
        $this->registered[$legacy] = 'alias of ' . $name;
    }

    /**
     * The generated tools: one per expservices service
     * (expMcpServiceCatalog). Reads with [Services] Enabled, writes only
     * behind the write gate and [Services] AllowedWriteServices[]; the
     * profile picks among them like among the native tools.
     */
    private function registerServiceTools( $builder )
    {
        if ( !class_exists( 'expMcpServiceCatalog' ) || !expMcpServiceCatalog::available() )
        {
            $this->serviceCounts['error'] = 'expservices is not active';
            return;
        }
        if ( !expMcpServiceCatalog::enabled( $this->ini ) )
        {
            $this->serviceCounts['error'] = '[Services] Enabled is not true';
            return;
        }

        $chosen = array();
        foreach ( expMcpServiceCatalog::forServer( $this->ini, $this->security->writeEnabled() ) as $name => $definition )
        {
            if ( !$definition['allowed'] )
            {
                $this->serviceCounts['skipped']++;
                continue;
            }
            $decision = $this->selection->decide( $name );
            if ( !$decision['active'] )
            {
                $this->serviceCounts['skipped']++;
                continue;
            }
            $chosen[$name] = $definition + array( 'decision' => $decision['reason'] );
        }
        if ( $chosen === array() )
        {
            return;
        }

        try
        {
            $factories = expMcpServiceCatalog::handlerFactories( $chosen );
        }
        catch ( Throwable $e )
        {
            $this->serviceCounts['error'] = $e->getMessage();
            $this->logger->error( 'Generated service tools not registered', array( 'error' => $e->getMessage() ) );
            return;
        }

        $reader = new expMcpServiceTool( $this->security, $this->logger, $this->siteAccess, $this->ini );
        $writer = $this->security->writeEnabled()
            ? new expMcpServiceWriteTool( $this->security, $this->logger, $this->siteAccess, $this->ini, $this->writeGuard() )
            : null;

        foreach ( $chosen as $name => $definition )
        {
            $factory = $factories[expMcpServiceCatalog::signature( $definition )] ?? null;
            if ( !$factory instanceof Closure )
            {
                $this->serviceCounts['skipped']++;
                continue;
            }
            $tool = $definition['write'] ? $writer : $reader;
            if ( $tool === null )
            {
                continue;
            }
            $call = $definition['write']
                ? static function ( array $values ) use ( $tool, $definition ) { return $tool->invokeWrite( $definition, $values ); }
                : static function ( array $values ) use ( $tool, $definition ) { return $tool->invokeRead( $definition, $values ); };

            $builder->withTool(
                $factory( $call ),
                name: $name,
                description: $definition['description'],
                annotations: PhpMcp\Schema\ToolAnnotations::make(
                    readOnlyHint: !$definition['write'],
                    destructiveHint: $definition['write'] ? $definition['destructive'] : null,
                    openWorldHint: false
                ),
                inputSchema: $definition['schema']
            );
            $this->registered[$name] = $definition['decision'];
            $this->serviceCounts[$definition['write'] ? 'write' : 'read']++;
        }
    }

    /**
     * The result of a call through an old tool name: the tool's own result,
     * unchanged and first, followed by one text item that names the new tool.
     * A client reading the first content item sees exactly what it saw
     * before; the note is for the model and the person reading along.
     */
    private static function deprecatedAnswer( string $legacy, string $name, Psr\Log\LoggerInterface $logger ): Closure
    {
        return static function ( $result ) use ( $legacy, $name, $logger ) {
            $logger->warning( 'Deprecated tool name called', array( 'tool' => $legacy, 'renamed_to' => $name ) );

            return array(
                $result,
                PhpMcp\Schema\Content\TextContent::make(
                    "Deprecated tool name: {$legacy} was renamed to {$name}. Call {$name} instead."
                ),
            );
        };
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
     * Gemessen am 2026-09-08, 09:02:29 in `var/log/expmcp.log`: genau diese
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

        $systemInfo = new expMcpSystemInfoTool( ...$args );
        $systemInfo->setReporter( fn() => $this->toolReport() );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function () use ( $systemInfo, $answer ) { return $answer( $systemInfo->run() ); },
            name: 'exp_system_info',
            description: expMcpSystemInfoTool::description(),
            inputSchema: expMcpSystemInfoTool::inputSchema()
        );

        $iniResolve = new expMcpIniResolveTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                string $file,
                ?string $block = null,
                ?string $setting = null,
                ?string $siteaccess = null
            ) use ( $iniResolve, $answer ) {
                return $answer( $iniResolve->run( $file, $block, $setting, $siteaccess ) );
            },
            name: 'exp_ini_resolve',
            description: expMcpIniResolveTool::description(),
            inputSchema: expMcpIniResolveTool::inputSchema()
        );

        $templateResolve = new expMcpTemplateResolveTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function ( string $template, ?array $conditions = null, ?int $limit = null ) use ( $templateResolve, $answer ) {
                return $answer( $templateResolve->run( $template, $conditions, $limit ) );
            },
            name: 'exp_template_resolve',
            description: expMcpTemplateResolveTool::description(),
            inputSchema: expMcpTemplateResolveTool::inputSchema()
        );

        $classTool = new expMcpClassTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function ( ?string $filter = null, ?int $limit = null ) use ( $classTool, $answer ) {
                return $answer( $classTool->runList( $filter, $limit ) );
            },
            name: 'exp_class_list',
            description: expMcpClassTool::listDescription(),
            inputSchema: expMcpClassTool::listInputSchema()
        );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function ( ?string $identifier = null, ?int $id = null ) use ( $classTool, $answer ) {
                return $answer( $classTool->runDescribe( $identifier, $id ) );
            },
            name: 'exp_class_describe',
            description: expMcpClassTool::describeDescription(),
            inputSchema: expMcpClassTool::describeInputSchema()
        );

        $contentTool = new expMcpContentTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?int $parent_node_id = null,
                ?array $class_identifier = null,
                ?int $depth = null,
                ?int $limit = null,
                ?int $offset = null,
                ?string $sort_by = null,
                ?array $attribute_filter = null,
                ?string $name_contains = null,
                ?bool $main_node_only = null,
                ?bool $with_child_count = null
            ) use ( $contentTool, $answer ) {
                return $answer( $contentTool->runQuery(
                    $parent_node_id, $class_identifier, $depth, $limit, $offset,
                    $sort_by, $attribute_filter, $name_contains, $main_node_only, $with_child_count
                ) );
            },
            name: 'exp_content_query',
            description: expMcpContentTool::queryDescription(),
            inputSchema: expMcpContentTool::queryInputSchema()
        );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?int $node_id = null,
                ?int $object_id = null,
                ?string $remote_id = null,
                ?int $max_value_length = null
            ) use ( $contentTool, $answer ) {
                return $answer( $contentTool->runGet( $node_id, $object_id, $remote_id, $max_value_length ) );
            },
            name: 'exp_content_get',
            description: expMcpContentTool::getDescription(),
            inputSchema: expMcpContentTool::getInputSchema()
        );

        $fetchTool = new expMcpFetchTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $module = null,
                ?string $function = null,
                ?bool $execute = null,
                ?array $parameters = null,
                ?int $limit = null
            ) use ( $fetchTool, $answer ) {
                return $answer( $fetchTool->run( $module, $function, $execute, $parameters, $limit ) );
            },
            name: 'exp_fetch',
            description: expMcpFetchTool::description(),
            inputSchema: expMcpFetchTool::inputSchema()
        );

        $solrTool = new expMcpSolrQueryTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                string $q,
                ?array $fq = null,
                ?array $fl = null,
                ?string $sort = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $solrTool, $answer ) {
                return $answer( $solrTool->run( $q, $fq, $fl, $sort, $limit, $offset ) );
            },
            name: 'exp_solr_query',
            description: expMcpSolrQueryTool::description(),
            inputSchema: expMcpSolrQueryTool::inputSchema()
        );

        $logTail = new expMcpLogTailTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function ( ?string $file = null, ?int $lines = null, ?string $contains = null ) use ( $logTail, $answer ) {
                return $answer( $logTail->run( $file, $lines, $contains ) );
            },
            name: 'exp_log_tail',
            description: expMcpLogTailTool::description(),
            inputSchema: expMcpLogTailTool::inputSchema()
        );

        $roleTool = new expMcpRoleTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $role = null,
                ?string $login = null,
                ?string $module = null,
                ?string $function = null,
                ?int $limit = null
            ) use ( $roleTool, $answer ) {
                return $answer( $roleTool->run( $role, $login, $module, $function, $limit ) );
            },
            name: 'exp_role_describe',
            description: expMcpRoleTool::description(),
            inputSchema: expMcpRoleTool::inputSchema()
        );

        // Trash listing is read-only, so the tool is always registered. Its
        // restore and purge actions check for a write guard themselves and
        // report why they are unavailable, which is more useful than the tool
        // silently not existing when someone is looking for deleted content.
        $trashTool = new expMcpTrashTool( $this->security, $this->logger, $this->siteAccess, $this->ini, $this->writeGuard() );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?int $object_id = null,
                ?int $parent_node_id = null,
                ?bool $confirm = null,
                ?int $limit = null,
                ?int $offset = null,
                ?int $confirm_objects = null
            ) use ( $trashTool, $answer ) {
                return $answer( $trashTool->run( $action, $object_id, $parent_node_id, $confirm, $limit, $offset, $confirm_objects ) );
            },
            name: 'exp_trash',
            description: expMcpTrashTool::description(),
            inputSchema: expMcpTrashTool::inputSchema()
        );

        // Content jobs: list and status are read-only, so the tool is always
        // registered; cancel checks for the write guard itself.
        $contentJobTool = new expMcpContentJobTool( $this->security, $this->logger, $this->siteAccess, $this->ini, $this->writeGuard() );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?string $job_id = null,
                ?string $state = null,
                ?bool $mine = null,
                ?int $log_lines = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $contentJobTool, $answer ) {
                return $answer( $contentJobTool->run( $action, $job_id, $state, $mine, $log_lines, $limit, $offset ) );
            },
            name: 'exp_content_job',
            description: expMcpContentJobTool::description(),
            inputSchema: expMcpContentJobTool::inputSchema()
        );

        // Accounts are content objects with a second table and a tree-shaped
        // group membership behind them; reading one back is how a caller
        // checks what exp_user_write did. Read-only, so always registered.
        $userTool = new expMcpUserTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function ( ?string $login = null, ?int $user_id = null ) use ( $userTool, $answer ) {
                return $answer( $userTool->runGet( $login, $user_id ) );
            },
            name: 'exp_user_get',
            description: expMcpUserTool::getDescription(),
            inputSchema: expMcpUserTool::getInputSchema()
        );

        // The expservices bridge, read side. Registered also where expservices
        // or [Services] Enabled is missing, and then says so: a client looking
        // for a service learns why there is none.
        $serviceTool = new expMcpServiceTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?string $domain = null,
                ?string $method = null,
                $args = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $serviceTool, $answer ) {
                return $answer( $serviceTool->run( $action, $domain, $method, $args, $limit, $offset ) );
            },
            name: 'exp_service',
            description: expMcpServiceTool::description(),
            inputSchema: expMcpServiceTool::inputSchema()
        );

        // Tier 1: read-only, high value, low risk.
        $versionsTool = new expMcpContentVersionsTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?int $node_id = null,
                ?int $object_id = null,
                ?string $remote_id = null,
                ?int $version = null,
                ?string $language = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $versionsTool, $answer ) {
                return $answer( $versionsTool->run( $action, $node_id, $object_id, $remote_id, $version, $language, $limit, $offset ) );
            },
            name: 'exp_content_versions',
            description: expMcpContentVersionsTool::description(),
            inputSchema: expMcpContentVersionsTool::inputSchema()
        );

        $relationsTool = new expMcpContentRelationsTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?int $node_id = null,
                ?int $object_id = null,
                ?string $remote_id = null,
                ?string $relation_type = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $relationsTool, $answer ) {
                return $answer( $relationsTool->run( $action, $node_id, $object_id, $remote_id, $relation_type, $limit, $offset ) );
            },
            name: 'exp_content_relations',
            description: expMcpContentRelationsTool::description(),
            inputSchema: expMcpContentRelationsTool::inputSchema()
        );

        $urlTool = new expMcpUrlTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?string $path = null,
                ?int $node_id = null,
                ?bool $include_history = null,
                ?bool $invalid_only = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $urlTool, $answer ) {
                return $answer( $urlTool->run( $action, $path, $node_id, $include_history, $invalid_only, $limit, $offset ) );
            },
            name: 'exp_url',
            description: expMcpUrlTool::description(),
            inputSchema: expMcpUrlTool::inputSchema()
        );

        $metaTool = new expMcpContentMetaTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?int $node_id = null,
                ?int $object_id = null,
                ?string $remote_id = null,
                ?int $parent_tag_id = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $metaTool, $answer ) {
                return $answer( $metaTool->run( $action, $node_id, $object_id, $remote_id, $parent_tag_id, $limit, $offset ) );
            },
            name: 'exp_content_meta',
            description: expMcpContentMetaTool::description(),
            inputSchema: expMcpContentMetaTool::inputSchema()
        );

        $siteAccessTool = new expMcpSiteAccessTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?string $siteaccess = null,
                ?string $url = null
            ) use ( $siteAccessTool, $answer ) {
                return $answer( $siteAccessTool->run( $action, $siteaccess, $url ) );
            },
            name: 'exp_siteaccess',
            description: expMcpSiteAccessTool::description(),
            inputSchema: expMcpSiteAccessTool::inputSchema()
        );

        $accessCheckTool = new expMcpAccessCheckTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $login = null,
                ?int $user_id = null,
                ?int $node_id = null,
                ?int $object_id = null,
                ?string $function = null,
                ?string $language = null
            ) use ( $accessCheckTool, $answer ) {
                return $answer( $accessCheckTool->run( $login, $user_id, $node_id, $object_id, $function, $language ) );
            },
            name: 'exp_access_check',
            description: expMcpAccessCheckTool::description(),
            inputSchema: expMcpAccessCheckTool::inputSchema()
        );

        $moduleTool = new expMcpModuleTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?string $module = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $moduleTool, $answer ) {
                return $answer( $moduleTool->run( $action, $module, $limit, $offset ) );
            },
            name: 'exp_module',
            description: expMcpModuleTool::description(),
            inputSchema: expMcpModuleTool::inputSchema()
        );

        $extensionTool = new expMcpExtensionTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?string $name = null
            ) use ( $extensionTool, $answer ) {
                return $answer( $extensionTool->run( $action, $name ) );
            },
            name: 'exp_extension',
            description: expMcpExtensionTool::description(),
            inputSchema: expMcpExtensionTool::inputSchema()
        );

        $cacheInfoTool = new expMcpCacheInfoTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?string $cache_id = null,
                ?string $tag = null
            ) use ( $cacheInfoTool, $answer ) {
                return $answer( $cacheInfoTool->run( $action, $cache_id, $tag ) );
            },
            name: 'exp_cache_info',
            description: expMcpCacheInfoTool::description(),
            inputSchema: expMcpCacheInfoTool::inputSchema()
        );

        // Runs as [Services] ServiceUserLogin: hits are what that account may read.
        $searchTool = new expMcpSearchTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                string $text,
                ?array $subtree = null,
                ?array $class_identifier = null,
                ?int $section_id = null,
                ?string $sort = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $searchTool, $answer ) {
                return $answer( $searchTool->run( $text, $subtree, $class_identifier, $section_id, $sort, $limit, $offset ) );
            },
            name: 'exp_search',
            description: expMcpSearchTool::description(),
            inputSchema: expMcpSearchTool::inputSchema()
        );

        // Tier 2: read-only, more work or more sensitive.
        $workflowTool = new expMcpWorkflowTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?int $workflow_id = null,
                ?int $status = null,
                ?string $pending = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $workflowTool, $answer ) {
                return $answer( $workflowTool->run( $action, $workflow_id, $status, $pending, $limit, $offset ) );
            },
            name: 'exp_workflow',
            description: expMcpWorkflowTool::description(),
            inputSchema: expMcpWorkflowTool::inputSchema()
        );

        $cronjobTool = new expMcpCronjobTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function ( ?string $action = null, ?string $part = null ) use ( $cronjobTool, $answer ) {
                return $answer( $cronjobTool->run( $action, $part ) );
            },
            name: 'exp_cronjob',
            description: expMcpCronjobTool::description(),
            inputSchema: expMcpCronjobTool::inputSchema()
        );

        $catalogTool = new expMcpCatalogTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function ( ?string $action = null, ?string $module = null, ?string $filter = null ) use ( $catalogTool, $answer ) {
                return $answer( $catalogTool->run( $action, $module, $filter ) );
            },
            name: 'exp_catalog',
            description: expMcpCatalogTool::description(),
            inputSchema: expMcpCatalogTool::inputSchema()
        );

        $templateInspect = new expMcpTemplateInspectTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?string $template = null,
                ?string $file = null,
                ?string $design = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $templateInspect, $answer ) {
                return $answer( $templateInspect->run( $action, $template, $file, $design, $limit, $offset ) );
            },
            name: 'exp_template_inspect',
            description: expMcpTemplateInspectTool::description(),
            inputSchema: expMcpTemplateInspectTool::inputSchema()
        );

        // Off by default ([Tools] Disabled[]=exp_render): rendering runs
        // template code with side effects.
        $renderTool = new expMcpRenderTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?int $node_id = null,
                ?string $view_mode = null,
                ?string $language = null,
                ?string $template = null
            ) use ( $renderTool, $answer ) {
                return $answer( $renderTool->run( $action, $node_id, $view_mode, $language, $template ) );
            },
            name: 'exp_render',
            description: expMcpRenderTool::description(),
            inputSchema: expMcpRenderTool::inputSchema()
        );

        $dbSchema = new expMcpDbSchemaTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?string $table = null,
                ?string $filter = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $dbSchema, $answer ) {
                return $answer( $dbSchema->run( $action, $table, $filter, $limit, $offset ) );
            },
            name: 'exp_db_schema',
            description: expMcpDbSchemaTool::description(),
            inputSchema: expMcpDbSchemaTool::inputSchema()
        );

        $systemCheck = new expMcpSystemCheckTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function ( ?string $action = null, ?int $limit = null ) use ( $systemCheck, $answer ) {
                return $answer( $systemCheck->run( $action, $limit ) );
            },
            name: 'exp_system_check',
            description: expMcpSystemCheckTool::description(),
            inputSchema: expMcpSystemCheckTool::inputSchema()
        );

        $auditTool = new expMcpAuditTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?string $id = null,
                ?string $channel = null,
                ?string $name = null,
                ?int $user_id = null,
                ?string $object = null,
                ?string $result = null,
                ?string $severity = null,
                ?string $from = null,
                ?string $to = null,
                ?string $q = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $auditTool, $answer ) {
                return $answer( $auditTool->run( $action, $id, $channel, $name, $user_id, $object, $result, $severity, $from, $to, $q, $limit, $offset ) );
            },
            name: 'exp_audit',
            description: expMcpAuditTool::description(),
            inputSchema: expMcpAuditTool::inputSchema()
        );

        $mediaTool = new expMcpMediaTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?int $node_id = null,
                ?int $object_id = null,
                ?string $kind = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $mediaTool, $answer ) {
                return $answer( $mediaTool->run( $action, $node_id, $object_id, $kind, $limit, $offset ) );
            },
            name: 'exp_media',
            description: expMcpMediaTool::description(),
            inputSchema: expMcpMediaTool::inputSchema()
        );

        $commerceTool = new expMcpCommerceTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?int $order_id = null,
                ?int $status_id = null,
                ?bool $archived = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $commerceTool, $answer ) {
                return $answer( $commerceTool->run( $action, $order_id, $status_id, $archived, $limit, $offset ) );
            },
            name: 'exp_commerce',
            description: expMcpCommerceTool::description(),
            inputSchema: expMcpCommerceTool::inputSchema()
        );

        $infoCollection = new expMcpInfoCollectionTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?int $object_id = null,
                ?int $collection_id = null,
                ?bool $include_values = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $infoCollection, $answer ) {
                return $answer( $infoCollection->run( $action, $object_id, $collection_id, $include_values, $limit, $offset ) );
            },
            name: 'exp_info_collection',
            description: expMcpInfoCollectionTool::description(),
            inputSchema: expMcpInfoCollectionTool::inputSchema()
        );

        $inventoryTool = new expMcpInventoryTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?string $action = null,
                ?string $name = null,
                ?int $limit = null,
                ?int $offset = null
            ) use ( $inventoryTool, $answer ) {
                return $answer( $inventoryTool->run( $action, $name, $limit, $offset ) );
            },
            name: 'exp_inventory',
            description: expMcpInventoryTool::description(),
            inputSchema: expMcpInventoryTool::inputSchema()
        );

    }

    /**
     * @return expMcpWriteGuard|null Null when the server is read-only.
     */
    private function writeGuard()
    {
        if ( !$this->security->writeEnabled() )
        {
            return null;
        }

        if ( $this->guard === null )
        {
            $this->guard = new expMcpWriteGuard( $this->security, $this->logger );
        }

        return $this->guard;
    }

    /**
     * Write tools. Reached only when every gate in expMcpSecurity agrees:
     * the INI switch, the --allow-write flag, and a transport that can
     * authenticate its callers.
     */
    private function registerWriteTools( $builder )
    {
        $guardian = $this->writeGuard();
        $args     = array( $this->security, $this->logger, $this->siteAccess, $this->ini, $guardian );

        $contentWrite = new expMcpContentWriteTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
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
            ) use ( $contentWrite, $answer ) {
                return $answer( $contentWrite->run(
                    $action, $parent_node_id, $class_identifier, $node_id, $object_id,
                    $remote_id, $attributes, $language, $move_to_trash, $confirm_nodes
                ) );
            },
            name: 'exp_content_write',
            description: expMcpContentWriteTool::description(),
            inputSchema: expMcpContentWriteTool::inputSchema()
        );

        $maintenance = new expMcpMaintenanceTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                ?array $cache_id = null,
                ?bool $all = null,
                ?array $tag = null,
                ?int $node_id = null,
                ?int $image_aliases_for_object = null
            ) use ( $maintenance, $answer ) {
                return $answer( $maintenance->runCacheClear( $cache_id, $all, $tag, $node_id, $image_aliases_for_object ) );
            },
            name: 'exp_cache_clear',
            description: expMcpMaintenanceTool::cacheDescription(),
            inputSchema: expMcpMaintenanceTool::cacheInputSchema()
        );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function () use ( $maintenance, $answer ) {
                return $answer( $maintenance->runAutoloadRegen() );
            },
            name: 'exp_autoload_regen',
            description: expMcpMaintenanceTool::autoloadDescription(),
            inputSchema: expMcpMaintenanceTool::autoloadInputSchema()
        );

        $classWrite = new expMcpClassWriteTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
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
            ) use ( $classWrite, $answer ) {
                return $answer( $classWrite->run(
                    $action, $class_identifier, $field, $value,
                    $attribute_identifier, $datatype, $name, $is_required, $confirm_objects,
                    $attribute_field
                ) );
            },
            name: 'exp_class_write',
            description: expMcpClassWriteTool::description(),
            inputSchema: expMcpClassWriteTool::inputSchema()
        );

        // exp_content_write cannot create an account: the ezuser datatype takes
        // "login|email|hash|hash_type" and no plain password, so hashing and
        // hash-type choice would land on the caller. This tool owns that.
        $userWrite = new expMcpUserTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                string $action,
                ?string $login = null,
                ?int $user_id = null,
                ?string $password = null,
                ?string $email = null,
                ?int $parent_node_id = null,
                ?int $group_node_id = null,
                ?bool $enabled = null,
                ?array $attributes = null,
                ?bool $confirm = null
            ) use ( $userWrite, $answer ) {
                return $answer( $userWrite->runWrite(
                    $action, $login, $user_id, $password, $email,
                    $parent_node_id, $group_node_id, $enabled, $attributes, $confirm
                ) );
            },
            name: 'exp_user_write',
            description: expMcpUserTool::writeDescription(),
            inputSchema: expMcpUserTool::writeInputSchema()
        );

        $serviceWrite = new expMcpServiceWriteTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                string $domain,
                string $method,
                $args = null,
                ?array $post = null
            ) use ( $serviceWrite, $answer ) {
                return $answer( $serviceWrite->runWrite( $domain, $method, $args, $post ) );
            },
            name: 'exp_service_write',
            description: expMcpServiceWriteTool::writeDescription(),
            inputSchema: expMcpServiceWriteTool::writeInputSchema()
        );

        // Tier 3: write tools.
        // Where content sits: move, copy, locations, visibility, order.
        // Subtrees from SynchronousLimit nodes on become content jobs.
        $locationWrite = new expMcpLocationWriteTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                string $action,
                ?int $node_id = null,
                ?int $target_node_id = null,
                ?int $other_node_id = null,
                ?bool $subtree = null,
                ?int $priority = null,
                ?string $sort_field = null,
                ?string $sort_order = null,
                ?int $confirm_nodes = null,
                ?string $mode = null
            ) use ( $locationWrite, $answer ) {
                return $answer( $locationWrite->run(
                    $action, $node_id, $target_node_id, $other_node_id, $subtree,
                    $priority, $sort_field, $sort_order, $confirm_nodes, $mode
                ) );
            },
            name: 'exp_location_write',
            description: expMcpLocationWriteTool::description(),
            inputSchema: expMcpLocationWriteTool::inputSchema()
        );

        $metaWrite = new expMcpContentMetaWriteTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                string $action,
                ?int $node_id = null,
                ?int $object_id = null,
                ?string $remote_id = null,
                ?int $section_id = null,
                ?int $state_id = null,
                ?bool $subtree = null,
                ?string $language = null,
                ?bool $value = null,
                ?int $to_object_id = null,
                ?int $version = null,
                ?bool $confirm = null,
                ?int $confirm_nodes = null,
                ?string $mode = null
            ) use ( $metaWrite, $answer ) {
                return $answer( $metaWrite->run(
                    $action, $node_id, $object_id, $remote_id, $section_id, $state_id, $subtree,
                    $language, $value, $to_object_id, $version, $confirm, $confirm_nodes, $mode
                ) );
            },
            name: 'exp_content_meta_write',
            description: expMcpContentMetaWriteTool::description(),
            inputSchema: expMcpContentMetaWriteTool::inputSchema()
        );

        $urlWrite = new expMcpUrlWriteTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                string $action,
                ?string $path = null,
                ?int $node_id = null,
                ?string $destination = null,
                ?string $language = null,
                ?bool $redirect = null,
                ?string $source = null,
                ?string $type = null,
                ?bool $force = null
            ) use ( $urlWrite, $answer ) {
                return $answer( $urlWrite->run( $action, $path, $node_id, $destination, $language, $redirect, $source, $type, $force ) );
            },
            name: 'exp_url_write',
            description: expMcpUrlWriteTool::description(),
            inputSchema: expMcpUrlWriteTool::inputSchema()
        );

        // Roles: refuses everything unless [Security] AllowRoleWrite=true,
        // and never touches the write account's own roles.
        $roleWrite = new expMcpRoleWriteTool( ...$args );
        $this->addTool(
            $builder,
            static fn( Closure $answer ) => static function (
                string $action,
                ?string $role = null,
                ?int $role_id = null,
                ?int $target_object_id = null,
                ?string $login = null,
                ?string $limit_identifier = null,
                ?string $limit_value = null,
                ?string $module = null,
                ?string $function = null,
                ?array $limitations = null,
                ?int $policy_id = null,
                ?bool $confirm = null,
                ?int $confirm_users = null
            ) use ( $roleWrite, $answer ) {
                return $answer( $roleWrite->run(
                    $action, $role, $role_id, $target_object_id, $login, $limit_identifier, $limit_value,
                    $module, $function, $limitations, $policy_id, $confirm, $confirm_users
                ) );
            },
            name: 'exp_role_write',
            description: expMcpRoleWriteTool::description(),
            inputSchema: expMcpRoleWriteTool::inputSchema()
        );
    }

    private function instructions()
    {
        return 'Tools for inspecting a running Exponential 6 installation (the legacy PHP content management kernel). '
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
