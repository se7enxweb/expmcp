<?php
/**
 * Runs a dataset export: resolve -> select -> meta -> objects -> tables ->
 * scan -> zip.
 *
 * The admin view, the CLI script and the MCP tool all call run(); none of
 * them needs mcp/sdk. A run lives in a run directory (expMcpDatasetRun):
 * selection.json, the report state and the staging directory of the
 * package. run() works until the phase list is through or the time budget
 * of the slice is used up, then returns; calling it again with the run id
 * continues where it stopped. Every phase but select keeps a cursor and
 * checks the budget as it goes: meta per class, objects per batch, tables
 * per page of rows, scan per file, and zip is idempotent (a package an
 * earlier attempt finished is adopted, a half-written one is replaced).
 *
 *   - **resolve**: INI references (`[Seeds] IniKey[]`, override.ini). Every
 *     siteaccess of `[Seeds] SiteAccessList[]` must use the database of the
 *     exporting siteaccess, otherwise its settings would name nodes of
 *     another installation and the run is aborted.
 *   - **select**: expMcpDatasetSelector. A dry run stops here and answers
 *     the counts and a byte estimate. MaxObjects and MaxBytes abort here,
 *     with the report.
 *   - **meta**: classes/<id>.json (expMcpDatasetClassCodec, free-text
 *     parameters through expMcpDatasetClassAnonymizer), sections.json,
 *     languages.json, states.json, roles.json (role assignments only to user
 *     groups of the dataset), nodes.jsonl/nodes.json, ini_refs.json and,
 *     when the rule file enables them, URL wildcards and manual URL aliases
 *     (every path segment replaced; wildcards only where their source lies on
 *     the path of a dataset node).
 *   - **objects**: objects/<id>.json in id order, anonymized
 *     (expMcpDatasetSerializer).
 *   - **tables**: tables/<name>.json per `[Table_<name>]` rule
 *     (expMcpDatasetTable), streamed.
 *   - **scan**: expMcpDatasetLeakScanner over the staged package; a blocking
 *     finding aborts. Only the CLI can override that (allow_findings with
 *     entry "cli"); the rule file can dismiss single false positives
 *     (`LeakAllow[]`, `LeakAllowLocation[]`, `LeakAllowEmailDomain[]`).
 *   - **zip**: report.json/report.md into the package, manifest, ZIP
 *     (expMcpDatasetPackageWriter).
 *
 * **Seed.** The pseudonyms (random streams, numbering, remote ids, the
 * `hash` replace rule, the date offset) are keyed with a per-run secret
 * that lives only in the run directory (secret.key) and is removed when the
 * run ends; it never reaches the package, the report, the manifest or the
 * audit line. `[Dataset] Seed` replaces it for byte-identical repeat runs;
 * the report then warns that everybody who knows the seed can recompute the
 * streams.
 *
 * **Remote ids.** A remote id the kernel generated (32 hex digits) is
 * copied; any other object, node or class remote id is replaced by a
 * pseudonym keyed with the seed, the same everywhere it is referenced.
 *
 * **Limits.** MaxBytes (default 500M) is checked against a running count of
 * the bytes written in every phase; the free space of the run and package
 * directories is checked before staging and before packing.
 *
 * **What stays on disk.** When the run ends - ok, dry run, aborted or
 * failed - the files that hold source values or keys are removed (staging/,
 * selection.json, meta.json, ini_refs.json, the numbering state, the scan
 * state, the secret). The run directory keeps state.json, the report,
 * result.json, package.json and a summary of the selection (counts only).
 * An error's detail goes to the run's private error.log; the answer and
 * result.json carry the exception class and a fixed message only.
 *
 * The audit line (expMcpDatasetAudit::record( 'dataset.export', ... )) is
 * written exactly once per run, when it ends: ok, dry-run, aborted or
 * failed - also when the process dies in the middle of a phase (shutdown
 * function).
 *
 * Reads the source only. Writes only below the run directory and the
 * package directory.
 */
class expMcpDatasetExporter
{
    const PHASES = array( 'resolve', 'select', 'meta', 'objects', 'tables', 'scan', 'zip' );

    /** Room kept free on the disk of the run and package directories, besides the estimate. */
    const FREE_SPACE_MARGIN = 67108864;

    /** Run files that hold source values or keys; removed when the run ends. */
    const PRIVATE_FILES = array(
        'staging', 'selection.json', 'meta.json', 'ini_refs.json', 'sequences.json', 'scan-state.json', expMcpDatasetRun::SECRET_FILE,
    );

    /** @var expMcpDatasetRuleFile */
    private $rules;

    /** @var array */
    private $options;

    /** @var expMcpDatasetRun|null */
    private $run = null;

    /** @var expMcpDatasetReport */
    private $report;

    /** @var array|null */
    private $selection = null;

    /** @var string|null the key of every pseudonym of the run */
    private $seed = null;

    /** @var expMcpDatasetPackageWriter|null */
    private $writer = null;

    /** @var expMcpDatasetContext|null */
    private $context = null;

    /** @var int bytes the writer and the file factory had written when last counted */
    private $countedBytes = 0;

    /** @var bool a phase method is running */
    private $inPhase = false;

    /** @var expMcpDatasetExporter|null the exporter whose phase is running, for the shutdown function */
    private static $active = null;

    /** @var bool */
    private static $shutdownRegistered = false;

    /**
     * @param expMcpDatasetRuleFile $rules a valid rule file
     * @param array $options base_dir (parent of run directories), out_dir (where the ZIP goes; default the run directory),
     *                       dry_run, allow_findings (honoured for entry "cli" only), entry (cli|admin|mcp), actor (login),
     *                       siteaccess, source (expMcpDatasetSource), meta (expMcpDatasetMetaSource),
     *                       audit (expMcpDatasetAudit), ini_provider (callable), datatype_resolver (callable),
     *                       object_reader (callable), db (object for extra tables), column_lookup (callable),
     *                       key_lookup (callable), batch (int), free_space (callable: dir => bytes|false),
     *                       database_of (callable: siteaccess => database identity string|null)
     */
    public function __construct( expMcpDatasetRuleFile $rules, array $options = array() )
    {
        $rules->assertValid();
        $this->rules = $rules;
        $this->options = $options + array(
            'base_dir' => null, 'out_dir' => null, 'dry_run' => false, 'allow_findings' => false, 'entry' => 'cli',
            'actor' => '', 'siteaccess' => '', 'source' => null, 'meta' => null, 'audit' => null, 'ini_provider' => null,
            'datatype_resolver' => null, 'object_reader' => null, 'db' => null, 'column_lookup' => null, 'key_lookup' => null,
            'batch' => 100, 'free_space' => null, 'database_of' => null,
        );
        $this->report = new expMcpDatasetReport();
    }

    /**
     * Runs or continues a run.
     *
     * @param string|null $runId  null starts a new run
     * @param float|null  $budget seconds for this slice; null: until done
     * @return array run_id, phase, done, result, progress, counts, bytes_estimate, package, report, summary, aborted, error
     */
    public function run( $runId = null, $budget = null )
    {
        $baseDir = $this->options['base_dir'] !== null ? (string)$this->options['base_dir'] : expMcpDatasetRun::defaultBaseDir();
        if ( $runId === null )
        {
            $this->run = expMcpDatasetRun::create( $baseDir, 'export', array(
                'rule_file' => basename( (string)$this->rules->source() ), 'rule_checksum' => $this->rules->checksum(),
                'dry_run' => (bool)$this->options['dry_run'], 'allow_findings' => $this->allowFindings(),
                'entry' => (string)$this->options['entry'], 'siteaccess' => (string)$this->options['siteaccess'],
            ) );
            if ( $this->explicitSeed() === '' )
            {
                $this->run->secret( true );
            }
            $this->run->setPhase( 'resolve' );
        }
        else
        {
            $this->run = expMcpDatasetRun::open( $baseDir, $runId );
            if ( $this->run->param( 'rule_checksum' ) !== $this->rules->checksum() )
            {
                throw new RuntimeException( 'The rule file changed since the run started; start a new run.' );
            }
            $this->options['dry_run'] = (bool)$this->run->param( 'dry_run', false );
            $this->options['allow_findings'] = (bool)$this->run->param( 'allow_findings', false );
            $this->options['entry'] = (string)$this->run->param( 'entry', $this->options['entry'] );
            $this->restoreReport();
            if ( $this->run->isDone() )
            {
                return $this->answer( (string)( $this->readRunJson( 'result.json' )['result'] ?? 'ok' ) );
            }
        }
        $this->run->lock();
        if ( !self::$shutdownRegistered )
        {
            // One function for the process; it holds no exporter of its own,
            // so the slices of a long CLI run do not pile up in memory.
            register_shutdown_function( array( self::class, 'shutdown' ) );
            self::$shutdownRegistered = true;
        }
        if ( $budget !== null )
        {
            $this->run->startBudget( (float)$budget );
        }
        $this->report->setMeta( 'rule_file', basename( (string)$this->rules->source() ) );
        $this->report->setMeta( 'rule_checksum', $this->rules->checksum() );
        $this->report->setMeta( 'run_id', $this->run->runId() );
        $this->report->setMeta( 'mode', (string)$this->rules->section( 'dataset' )['mode'] );
        $this->report->setMeta( 'entry', (string)$this->options['entry'] );
        $this->report->setMeta( 'dry_run', (bool)$this->options['dry_run'] );

        try
        {
            $this->seed = $this->seedOfRun();
            $this->describeAnonymization();
            while ( !$this->run->isDone() )
            {
                $phase = $this->run->phase();
                $method = 'phase' . ucfirst( $phase );
                if ( !method_exists( $this, $method ) )
                {
                    throw new RuntimeException( "Unknown export phase '{$phase}'." );
                }
                $this->inPhase = true;
                self::$active = $this;
                $outcome = $this->$method();
                $this->inPhase = false;
                self::$active = null;
                if ( $outcome === 'pause' )
                {
                    $this->saveReport();
                    $this->run->unlock();

                    return $this->answer( null );
                }
                if ( is_string( $outcome ) )
                {
                    return $this->finish( $outcome );
                }
                $next = array_search( $phase, self::PHASES, true ) + 1;
                $this->run->setPhase( self::PHASES[$next] ?? 'done' );
                if ( $this->run->phase() === 'done' )
                {
                    return $this->finish( 'ok' );
                }
                if ( $this->run->budgetExceeded() )
                {
                    $this->saveReport();
                    $this->run->unlock();

                    return $this->answer( null );
                }
            }
        }
        catch ( Throwable $e )
        {
            $this->inPhase = false;
            self::$active = null;
            $this->report->warn( 'export-failed', 'the export stopped with an error (' . get_class( $e ) . '); the detail is in the run\'s error.log' );

            return $this->finish( 'failed', $e );
        }

        return $this->answer( (string)( $this->readRunJson( 'result.json' )['result'] ?? 'ok' ) );
    }

    /** @return expMcpDatasetReport */
    public function report()
    {
        return $this->report;
    }

    /**
     * The shutdown function of the process: ends the run of the exporter
     * whose phase was running when the process ended (onShutdown()).
     */
    public static function shutdown()
    {
        if ( self::$active !== null )
        {
            $exporter = self::$active;
            self::$active = null;
            $exporter->onShutdown();
        }
    }

    /**
     * A process that dies in the middle of a phase (a fatal error, an exit)
     * still ends its run, with the result "aborted", the private files
     * removed and the audit line written. A slice that returned normally is
     * not touched.
     */
    public function onShutdown()
    {
        if ( !$this->inPhase || $this->run === null || $this->run->isDone() )
        {
            return;
        }
        $this->inPhase = false;
        try
        {
            $error = error_get_last();
            $this->report->warn( 'export-interrupted', 'the process ended in the middle of the ' . $this->run->phase() . ' phase; the run was aborted' );
            $this->finish( 'aborted', is_array( $error ) ? new ErrorException( (string)$error['message'], 0, (int)$error['type'], (string)$error['file'], (int)$error['line'] ) : null );
        }
        catch ( Throwable $e )
        {
            // Nothing more can be done in a dying process.
        }
    }

    // ----- phases -----

    private function phaseResolve()
    {
        $siteAccesses = $this->rules->section( 'seeds' )['site_access_list'];
        $foreign = $this->foreignSiteAccess( $siteAccesses );
        if ( $foreign !== null )
        {
            $this->report->warn( 'siteaccess-database', 'a siteaccess of [Seeds] SiteAccessList[] uses another database than the exporting siteaccess; '
                . 'its settings would name nodes of another installation, so nothing was exported', array( 'siteaccess' => $foreign ) );
            $this->writeRunJson( 'ini_refs.json', array( 'refs' => array(), 'node_ids' => array(), 'unresolved' => array(), 'warnings' => array() ) );

            return 'aborted';
        }
        $resolver = expMcpDatasetIniResolver::fromRuleFile( $this->rules, $this->options['ini_provider'] );
        $refs = $siteAccesses === array()
            ? array( 'refs' => array(), 'node_ids' => array(), 'unresolved' => array(), 'warnings' => array() )
            : $resolver->resolve();
        $this->writeRunJson( 'ini_refs.json', $refs );

        return null;
    }

    private function phaseSelect()
    {
        $values = $this->rules->values();
        // Strategy=random without a number samples with the run's seed.
        $values['dataset']['seed'] = (string)$this->seed;
        $selector = new expMcpDatasetSelector( $this->source(), $values, $this->report, $this->readRunJson( 'ini_refs.json' ) );
        $selection = $selector->select();
        $this->writeRunJson( 'selection.json', $selection );
        $this->selection = null;
        foreach ( $selection['counts'] as $key => $n )
        {
            $this->report->count( 'selected_' . $key, (int)$n );
        }
        $this->report->setMeta( 'bytes_estimate', (int)$selection['bytes'] );
        if ( $selection['aborted'] !== null )
        {
            return 'aborted';
        }
        if ( $this->options['dry_run'] )
        {
            return 'dry-run';
        }

        return null;
    }

    private function phaseMeta()
    {
        $selection = $this->selection();
        $writer = $this->writer();
        $meta = $this->meta();
        $values = $this->rules->values();
        $context = $this->context();

        if ( $this->run->cursor( 'meta' ) === null )
        {
            $needed = (int)round( (int)$selection['bytes'] * 1.2 ) + self::FREE_SPACE_MARGIN;
            if ( !$this->enoughSpace( $this->run->dir(), $needed ) )
            {
                return 'aborted';
            }
        }

        $classIds = $selection['classes'];
        $placeholderClass = null;
        if ( !empty( $selection['counts']['placeholders'] ) )
        {
            $placeholderClass = $meta->placeholderClass();
            if ( $placeholderClass === null )
            {
                throw new RuntimeException( 'Placeholder nodes are needed but the source has no container class with a text attribute.' );
            }
            $placeholderClass['remote_id'] = $this->publicRemoteId( 'class', (string)$placeholderClass['remote_id'] );
            $classIds[] = (int)$placeholderClass['id'];
        }
        if ( !empty( $values['dataset']['include_all_classes'] ) )
        {
            // Classes with a datatype the import refuses stay out unless an
            // exported object needs them (the selector reported them).
            $classIds = array_merge( $classIds, array_diff( $meta->classIds(), (array)( $selection['denied_classes'] ?? array() ) ) );
        }
        $classIds = array_values( array_unique( array_map( 'intval', $classIds ) ) );
        sort( $classIds );

        // Classes, resumable per class.
        $classAnonymizer = new expMcpDatasetClassAnonymizer( $context, $this->report );
        $done = (int)$this->run->cursor( 'meta' );
        for ( $i = $done, $n = count( $classIds ); $i < $n; $i++ )
        {
            $def = $classAnonymizer->anonymize( $meta->classDefinition( $classIds[$i] ) );
            $def['remote_id'] = $this->publicRemoteId( 'class', (string)( $def['remote_id'] ?? '' ) );
            $writer->writeJson( 'classes/' . $classIds[$i] . '.json', $def );
            if ( $i < $n - 1 && $this->run->budgetExceeded() )
            {
                $this->saveSequences();
                $this->countBytes();
                $this->run->setCursor( 'meta', $i + 1 );

                return 'pause';
            }
        }
        $datatypes = array();
        foreach ( $classIds as $classId )
        {
            $def = $writer->readJson( 'classes/' . $classId . '.json' );
            foreach ( (array)( $def['attributes'] ?? array() ) as $attribute )
            {
                $datatypes[(string)$attribute['data_type_string']] = true;
            }
        }
        $datatypes = array_keys( $datatypes );
        sort( $datatypes );
        $classKeys = array();
        foreach ( $meta->classKeys() as $id => $class )
        {
            $classKeys[(int)$id] = array( 'identifier' => (string)$class['identifier'], 'remote_id' => $this->publicRemoteId( 'class', (string)$class['remote_id'] ) );
        }
        $this->writeRunJson( 'meta.json', array(
            'datatypes' => $meta->datatypeOrigins( $datatypes ), 'placeholder_class' => $placeholderClass,
            'sections' => $meta->sectionIdentifiers(), 'states' => $meta->stateIdentifiers(), 'classes' => $classKeys,
            'site' => $meta->siteInfo(),
        ) );
        $this->report->count( 'classes', count( $classIds ) );

        $writer->writeJson( 'sections.json', $meta->sections() );
        $writer->writeJson( 'languages.json', $meta->languages( $selection['languages'] ) );
        $writer->writeJson( 'states.json', $meta->states() );

        $roles = $meta->roles();
        $skipped = 0;
        foreach ( $roles as $i => $role )
        {
            $kept = array();
            foreach ( $role['assignments'] as $assignment )
            {
                $objectId = (int)$assignment['contentobject_id'];
                if ( isset( $selection['objects'][$objectId] ) && empty( $selection['objects'][$objectId]['placeholder'] ) )
                {
                    $assignment['contentobject_remote_id'] = $this->publicRemoteId( 'object', (string)$selection['objects'][$objectId]['remote_id'] );
                    $kept[] = $assignment;
                }
                else
                {
                    $skipped++;
                }
            }
            $roles[$i]['assignments'] = $kept;
        }
        if ( $skipped > 0 )
        {
            $this->report->warn( 'role-assignments-skipped', 'role assignments to users or to groups outside the dataset were not exported', array( 'count' => $skipped ) );
        }
        $writer->writeJson( 'roles.json', $roles );
        $this->report->count( 'roles', count( $roles ) );

        $nodes = array();
        foreach ( $selection['nodes'] as $node )
        {
            $node['remote_id'] = $this->publicRemoteId( 'node', (string)$node['remote_id'] );
            $node['contentobject_remote_id'] = $this->publicRemoteId( 'object', (string)( $selection['objects'][(int)$node['contentobject_id']]['remote_id'] ?? '' ) );
            $node['is_hidden'] = (bool)$node['is_hidden'];
            $node['is_invisible'] = (bool)$node['is_invisible'];
            unset( $node['main_node_id'] );
            $nodes[] = $node;
        }
        $writer->writeNodes( $nodes );

        $iniRefs = $this->readRunJson( 'ini_refs.json' );
        $refs = array();
        foreach ( (array)$iniRefs['refs'] as $ref )
        {
            $refs[] = $ref + array( 'in_dataset' => isset( $selection['nodes'][(int)$ref['node_id']] ) );
        }
        $iniRefs['refs'] = $refs;
        $writer->writeJson( 'ini_refs.json', $iniRefs );

        if ( !empty( $values['anonymize']['url_aliases'] ) )
        {
            $writer->writeJson( 'url_aliases.json', $this->urlAliases( array_keys( $selection['nodes'] ) ) );
        }
        if ( !empty( $values['anonymize']['wildcards'] ) )
        {
            $writer->writeJson( 'wildcards.json', $this->urlWildcards( array_keys( $selection['nodes'] ) ) );
        }
        $this->saveSequences();
        $this->countBytes();

        return $this->overMaxBytes( 'meta' ) ? 'aborted' : null;
    }

    private function phaseObjects()
    {
        $selection = $this->selection();
        $writer = $this->writer();
        $runMeta = $this->readRunJson( 'meta.json' );
        $ids = array_map( 'intval', array_keys( $selection['objects'] ) );
        sort( $ids );
        $cursor = (int)$this->run->cursor( 'objects' );

        $nodesOf = array();
        $nodeRemoteIds = array();
        foreach ( $selection['nodes'] as $nodeId => $node )
        {
            $nodesOf[(int)$node['contentobject_id']][] = $node;
            $nodeRemoteIds[(int)$nodeId] = (string)$node['remote_id'];
        }
        $serializer = $this->serializer( $selection, $runMeta );
        $reader = $this->options['object_reader'];
        $placeholderNumber = (int)$this->run->counter( 'placeholders' );
        $language = $selection['languages'][0] ?? '';

        $written = 0;
        for ( $i = $cursor, $n = count( $ids ); $i < $n; $i++ )
        {
            $objectId = $ids[$i];
            $selected = $selection['objects'][$objectId];
            $nodes = $nodesOf[$objectId] ?? array();
            if ( !empty( $selected['placeholder'] ) )
            {
                $doc = $serializer->placeholderDocument( $objectId, $selected, $nodes, $nodeRemoteIds, $language, ++$placeholderNumber );
                $this->run->increment( 'placeholders' );
            }
            else
            {
                $doc = $reader !== null
                    ? call_user_func( $reader, $objectId, $selected, $nodes, $nodeRemoteIds, $serializer )
                    : $serializer->readObject( $objectId, $selected, $nodes, $nodeRemoteIds );
            }
            if ( is_array( $doc ) )
            {
                $writer->writeJson( 'objects/' . $objectId . '.json', $doc, false );
                $this->run->increment( 'objects_written' );
            }
            $written++;
            if ( $written % max( 1, (int)$this->options['batch'] ) === 0 || $i === $n - 1 )
            {
                $this->saveSequences();
                $this->countBytes();
                $this->run->setCursor( 'objects', $i + 1 );
                if ( $this->overMaxBytes( 'objects', array( 'written_objects' => $i + 1 ) ) )
                {
                    return 'aborted';
                }
                if ( $i < $n - 1 && $this->run->budgetExceeded() )
                {
                    return 'pause';
                }
            }
        }
        $this->run->setCursor( 'objects', count( $ids ) );
        $this->report->count( 'objects', (int)$this->run->counter( 'objects_written' ) );

        return null;
    }

    private function phaseTables()
    {
        $tables = $this->rules->tables();
        if ( $tables === array() )
        {
            return null;
        }
        $needsDb = false;
        foreach ( $tables as $rule )
        {
            $needsDb = $needsDb || $rule['mode'] !== 'synthetic';
        }
        $table = new expMcpDatasetTable( $needsDb ? $this->db() : new stdClass(), $this->context(), $this->report,
                                         $this->options['column_lookup'], $this->options['key_lookup'] );
        $names = array_keys( $tables );
        $cursor = (array)$this->run->cursor( 'tables' ) + array( 'index' => 0, 'table' => null );
        $run = $this->run;
        for ( $i = (int)$cursor['index'], $n = count( $names ); $i < $n; $i++ )
        {
            $name = $names[$i];
            try
            {
                $result = $table->exportTo( $name, $tables[$name], $this->writer(), $i === (int)$cursor['index'] ? $cursor['table'] : null,
                    static function () use ( $run ) { return $run->budgetExceeded(); } );
            }
            catch ( RuntimeException $e )
            {
                $this->report->warn( 'table-failed', 'a table rule could not be applied: ' . substr( $e->getMessage(), 0, 200 ), array( 'table' => (string)$name ) );

                return 'aborted';
            }
            $this->saveSequences();
            $this->countBytes();
            if ( !$result['done'] )
            {
                $this->run->setCursor( 'tables', array( 'index' => $i, 'table' => $result['cursor'] ) );

                return $this->overMaxBytes( 'tables', array( 'table' => (string)$name ) ) ? 'aborted' : 'pause';
            }
            $this->report->count( 'tables' );
            $this->run->setCursor( 'tables', array( 'index' => $i + 1, 'table' => null ) );
            if ( $this->overMaxBytes( 'tables', array( 'table' => (string)$name ) ) )
            {
                return 'aborted';
            }
            if ( $i < $n - 1 && $this->run->budgetExceeded() )
            {
                return 'pause';
            }
        }

        return null;
    }

    private function phaseScan()
    {
        $anonymize = $this->rules->section( 'anonymize' );
        $denyList = array();
        $path = (string)$anonymize['deny_list'];
        if ( $path !== '' )
        {
            $denyList = expMcpDatasetLeakScanner::loadDenyList( $this->resolvePath( $path ) );
        }
        $scanner = new expMcpDatasetLeakScanner( array(
            'deny_list'             => $denyList,
            'allow'                 => (array)$anonymize['leak_allow'],
            'allow_locations'       => (array)$anonymize['leak_allow_location'],
            'allowed_email_domains' => (array)$anonymize['leak_allow_email_domain'],
        ) );
        $state = $this->readRunJson( 'scan-state.json', array() );
        $scanner->restoreFindings( (array)( $state['findings'] ?? array() ) );
        $writer = $this->writer();
        $entries = $writer->entries();
        for ( $i = (int)$this->run->cursor( 'scan' ), $n = count( $entries ); $i < $n; $i++ )
        {
            $scanner->scanFile( $writer->stagingDir() . '/' . $entries[$i], $entries[$i] );
            if ( $i < $n - 1 && $this->run->budgetExceeded() )
            {
                $this->writeRunJson( 'scan-state.json', array( 'findings' => $scanner->findings() ) );
                $this->run->setCursor( 'scan', $i + 1 );

                return 'pause';
            }
        }
        $this->run->setCursor( 'scan', count( $entries ) );
        $scanner->reportTo( $this->report );
        $this->report->count( 'leak_findings', count( $scanner->findings() ) );
        if ( $scanner->hasBlocking() )
        {
            $this->report->setMeta( 'leak_blocking', count( $scanner->blocking() ) );
            if ( !$this->allowFindings() )
            {
                $this->report->warn( 'leak-findings', 'the leak scan found personal data in the package; it was not built '
                    . '(dismiss single false positives with [Anonymize] LeakAllow[], LeakAllowLocation[] or LeakAllowEmailDomain[])' );

                return 'aborted';
            }
            $this->report->warn( 'leak-findings-allowed', 'the leak scan found personal data; the package was built because --allow-findings was given on the command line' );
        }

        return null;
    }

    private function phaseZip()
    {
        $selection = $this->selection();
        $runMeta = $this->readRunJson( 'meta.json' );
        $writer = $this->writer();
        $outDir = $this->options['out_dir'] !== null ? rtrim( (string)$this->options['out_dir'], '/' ) : $this->run->dir();
        expMcpDatasetRun::ensureProtectedDir( $outDir );
        $name = preg_replace( '/[^A-Za-z0-9_.-]+/', '-', $this->rules->name() !== '' ? $this->rules->name() : 'dataset' );
        $zipPath = $outDir . '/' . $name . '-' . $this->run->runId() . '.zip';

        // A package an earlier attempt of this run finished is adopted; anything
        // else under the final name is not this run's complete package.
        $package = is_file( $zipPath ) ? $writer->adoptPackage( $zipPath ) : null;
        if ( $package === null )
        {
            if ( is_file( $zipPath ) )
            {
                @unlink( $zipPath );
            }
            if ( !$this->enoughSpace( $outDir, (int)$this->run->counter( 'staged_bytes' ) + self::FREE_SPACE_MARGIN ) )
            {
                return 'aborted';
            }
            $this->report->setMeta( 'objects', count( $selection['objects'] ) );
            $this->report->write( $writer->stagingDir() );

            $seeds = array();
            foreach ( $selection['seeds'] as $seed )
            {
                $seeds[] = array( 'node_id' => (int)$seed['node_id'], 'object_id' => (int)$seed['object_id'], 'origin' => (string)$seed['origin'] );
            }
            $dataset = $this->rules->section( 'dataset' );
            $package = $writer->build( $zipPath, array(
                'source_host_hash' => expMcpDatasetPackageWriter::sourceHostHash( (string)( $runMeta['site']['host'] ?? '' ), (string)( $runMeta['site']['site_url'] ?? '' ) ),
                'rule_file'        => array( 'name' => basename( (string)$this->rules->source() ), 'checksum' => $this->rules->checksum() ),
                'mode'             => (string)$dataset['mode'],
                'languages'        => $selection['languages'],
                'counts'           => $selection['counts'] + array( 'objects_written' => (int)$this->run->counter( 'objects_written' ) ),
                'seeds'            => $seeds,
                'datatypes'        => (array)$runMeta['datatypes'],
                'owner_placeholder'=> (string)$dataset['owner_placeholder'],
            ) );
        }
        $this->report->setMeta( 'package', basename( $package['path'] ) );
        $this->report->setMeta( 'package_sha256', $package['sha256'] );
        $this->writeRunJson( 'package.json', array(
            'path' => $package['path'], 'sha256' => $package['sha256'], 'bytes' => $package['bytes'], 'entries' => $package['entries'],
        ) );

        return null;
    }

    // ----- finishing -----

    /**
     * Ends the run: report, cleanup of the private files, result, audit.
     *
     * @param string         $result ok, dry-run, aborted, failed
     * @param Throwable|null $error  its detail goes to the run's error.log only
     */
    private function finish( $result, ?Throwable $error = null )
    {
        $this->report->setMeta( 'result', $result );
        $publicError = null;
        if ( $error !== null )
        {
            $publicError = 'the export stopped with ' . get_class( $error ) . '; see error.log in the run directory';
            $this->writeErrorLog( $error );
        }
        $this->report->write( $this->run->dir() );
        $this->saveReport();
        $this->writeSelectionSummary();
        $this->run->removePaths( self::PRIVATE_FILES );
        $this->run->markDone();
        $this->writeRunJson( 'result.json', array( 'result' => $result, 'error' => $publicError ) );
        $package = $this->readRunJson( 'package.json', null );
        $audit = $this->options['audit'] instanceof expMcpDatasetAudit ? $this->options['audit'] : new expMcpDatasetAudit();
        $counts = array();
        foreach ( $this->report->counts() as $key => $n )
        {
            $counts[$key] = (int)$n;
        }
        $audit->record( 'dataset.export', array(
            'rule_file' => basename( (string)$this->rules->source() ), 'rule_checksum' => $this->rules->checksum(),
            'package' => is_array( $package ) ? basename( (string)$package['path'] ) : null,
            'package_sha256' => is_array( $package ) ? (string)$package['sha256'] : null,
            'mode' => (string)$this->rules->section( 'dataset' )['mode'], 'counts' => $counts,
            'entry' => (string)$this->options['entry'], 'run_id' => $this->run->runId(), 'result' => $result,
            'dry_run' => (bool)$this->options['dry_run'], 'actor' => (string)$this->options['actor'],
            'siteaccess' => (string)$this->options['siteaccess'],
        ) );
        $this->run->unlock();

        return $this->answer( $result );
    }

    private function answer( $result )
    {
        $selection = $this->readRunJson( 'selection.json', null );
        if ( !is_array( $selection ) )
        {
            $selection = $this->readRunJson( 'selection-summary.json', null );
        }
        $package = $this->readRunJson( 'package.json', null );
        $total = is_array( $selection ) ? ( isset( $selection['objects'] ) ? count( $selection['objects'] ) : (int)( $selection['objects_total'] ?? 0 ) ) : 0;
        $aborted = is_array( $selection ) && ( $selection['aborted'] ?? null ) !== null ? $selection['aborted'] : null;
        if ( $aborted === null && $result === 'aborted' )
        {
            $aborted = array( 'code' => 'aborted', 'message' => 'see the report' );
        }

        return array(
            'run_id'         => $this->run->runId(),
            'phase'          => $this->run->phase(),
            'done'           => $this->run->isDone(),
            'result'         => $result,
            'progress'       => array( 'objects_done' => (int)$this->run->cursor( 'objects' ), 'objects_total' => $total ),
            'counts'         => is_array( $selection ) ? (array)$selection['counts'] : array(),
            'bytes_estimate' => is_array( $selection ) ? (int)$selection['bytes'] : 0,
            'package'        => $package,
            'report'         => is_file( $this->run->path( 'report.json' ) )
                ? array( 'json' => $this->run->path( 'report.json' ), 'md' => $this->run->path( 'report.md' ) ) : null,
            'summary'        => $this->report->summary(),
            'aborted'        => $aborted,
            'error'          => $this->readRunJson( 'result.json' )['error'] ?? null,
        );
    }

    /**
     * What remains of the selection once selection.json is gone: counts,
     * the estimate, the abort reason, the number of objects. No remote id,
     * no node row.
     */
    private function writeSelectionSummary()
    {
        $selection = $this->readRunJson( 'selection.json', null );
        if ( !is_array( $selection ) )
        {
            return;
        }
        $this->writeRunJson( 'selection-summary.json', array(
            'counts' => (array)$selection['counts'], 'bytes' => (int)$selection['bytes'], 'aborted' => $selection['aborted'],
            'objects_total' => count( (array)$selection['objects'] ),
        ) );
    }

    private function writeErrorLog( Throwable $error )
    {
        $path = $this->run->path( 'error.log' );
        $text = gmdate( 'c' ) . ' ' . get_class( $error ) . ': ' . $error->getMessage() . "\n"
              . $error->getFile() . ':' . $error->getLine() . "\n" . $error->getTraceAsString() . "\n";
        $old = umask( 0077 );
        @file_put_contents( $path, $text, FILE_APPEND );
        umask( $old );
        @chmod( $path, 0600 );
    }

    // ----- seed, anonymization settings -----

    private function explicitSeed()
    {
        return (string)$this->rules->section( 'dataset' )['seed'];
    }

    /**
     * The key of the run: the rule file's Seed, else the per-run secret.
     *
     * @throws RuntimeException when the secret of a continued run is gone
     */
    private function seedOfRun()
    {
        if ( $this->explicitSeed() !== '' )
        {
            return $this->explicitSeed();
        }
        $secret = $this->run->secret( false );
        if ( $secret === null )
        {
            throw new RuntimeException( 'The secret of this run is gone; start a new run.' );
        }

        return $secret;
    }

    /** The date offset of the run in days. A random offset is never written anywhere. */
    private function shiftDays()
    {
        $shift = $this->rules->section( 'dataset' )['shift_dates'];
        if ( $shift !== 'random' )
        {
            return (int)$shift;
        }
        $words = new expMcpDatasetWords( (string)$this->seed, 'shift-dates' );
        $days = $words->int( 1, expMcpDatasetRuleFile::RANDOM_SHIFT_DAYS );

        return $words->int( 0, 1 ) === 1 ? $days : -$days;
    }

    /**
     * Report header facts about the anonymization, never the secret or the
     * random date offset.
     */
    private function describeAnonymization()
    {
        $explicit = $this->explicitSeed() !== '';
        $this->report->setMeta( 'seed', $explicit ? 'rule file Seed (reproducible)' : 'per-run secret (not stored with the package)' );
        $shift = $this->rules->section( 'dataset' )['shift_dates'];
        $this->report->setMeta( 'date_shift', $shift === 'random' ? 'random per run (not recorded)' : (int)$shift . ' days' );
        $types = (array)$this->rules->section( 'anonymize' )['keep_types'];
        $this->report->setMeta( 'kept_types', implode( ',', $types === array() ? expMcpDatasetKeepHandler::DEFAULT_TYPES : $types ) );
        if ( $explicit && !$this->hasWarning( 'reproducible-seed' ) )
        {
            $this->report->warn( 'reproducible-seed', 'the rule file sets [Dataset] Seed: anybody who knows the seed can recompute the pseudonyms of this '
                . 'package (placeholder streams, remote ids, hash rules, the date offset); remove Seed for a per-run secret' );
        }
    }

    private function hasWarning( $code )
    {
        foreach ( $this->report->toArray()['warnings'] as $warning )
        {
            if ( $warning['code'] === $code )
            {
                return true;
            }
        }

        return false;
    }

    private function allowFindings()
    {
        return (bool)$this->options['allow_findings'] && (string)$this->options['entry'] === 'cli';
    }

    private function publicRemoteId( $kind, $remoteId )
    {
        return expMcpDatasetContext::pseudonymRemoteId( (string)$this->seed, (string)$kind, (string)$remoteId );
    }

    // ----- URL aliases and wildcards -----

    /**
     * Manual URL aliases of the dataset nodes, every path segment replaced
     * (expMcpDatasetContext::placeholderPath()).
     */
    private function urlAliases( array $nodeIds )
    {
        $context = $this->context();
        $out = array();
        foreach ( $this->meta()->urlAliases( $nodeIds ) as $alias )
        {
            $alias['path'] = $context->placeholderPath( trim( (string)$alias['path'], '/' ) );
            $out[] = $alias;
        }
        $this->report->count( 'url_aliases', count( $out ) );

        return $out;
    }

    /**
     * URL wildcards whose source lies on the path of a dataset node (the
     * fixed part before the first `*` equals a node's path or one of its
     * ancestors' paths), with every segment replaced. A destination that is
     * an internal view of a node outside the dataset drops the wildcard; an
     * external one becomes a placeholder URL.
     */
    private function urlWildcards( array $nodeIds )
    {
        $context = $this->context();
        $paths = array();
        foreach ( $this->meta()->nodePaths( $nodeIds ) as $path )
        {
            $path = strtolower( trim( (string)$path, '/' ) );
            if ( $path !== '' )
            {
                $paths[] = $path;
            }
        }
        $inDataset = array_flip( array_map( 'intval', $nodeIds ) );
        $out = array();
        $dropped = 0;
        foreach ( $this->meta()->urlWildcards() as $wildcard )
        {
            $source = trim( (string)$wildcard['source_url'], '/' );
            $star = strpos( $source, '*' );
            $fixed = strtolower( trim( $star === false ? $source : substr( $source, 0, $star ), '/' ) );
            $matches = false;
            foreach ( $fixed === '' ? array() : $paths as $path )
            {
                if ( $path === $fixed || strncmp( $path, $fixed . '/', strlen( $fixed ) + 1 ) === 0 )
                {
                    $matches = true;
                    break;
                }
            }
            $destination = trim( (string)$wildcard['destination_url'] );
            if ( $matches && preg_match( '#(?:^|/)content/view/[a-z]+/(\d+)#i', $destination, $m ) && !isset( $inDataset[(int)$m[1]] ) )
            {
                $matches = false;
            }
            if ( !$matches )
            {
                $dropped++;
                continue;
            }
            if ( preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $destination ) )
            {
                $destination = $context->placeholderUrl( $destination );
            }
            elseif ( !preg_match( '#(?:^|/)content/view/[a-z]+/\d+#i', $destination ) )
            {
                $destination = $context->placeholderPath( trim( $destination, '/' ) );
            }
            $out[] = array(
                'id' => (int)$wildcard['id'], 'source_url' => $context->placeholderPath( $source ),
                'destination_url' => $destination, 'type' => (int)$wildcard['type'],
            );
        }
        $this->report->count( 'wildcards', count( $out ) );
        if ( $dropped > 0 )
        {
            $this->report->count( 'wildcards_dropped', $dropped );
        }

        return $out;
    }

    // ----- limits -----

    /**
     * Adds what the writer and the file factory wrote since the last count
     * to the run's running package size.
     */
    private function countBytes()
    {
        $now = $this->writer()->bytesWritten();
        $factory = $this->context === null ? null : $this->context->fileFactory();
        if ( $factory !== null )
        {
            $now += $factory->bytesCreated();
        }
        if ( $now > $this->countedBytes )
        {
            $this->run->increment( 'staged_bytes', $now - $this->countedBytes );
            $this->run->save();
            $this->countedBytes = $now;
        }
    }

    private function overMaxBytes( $phase, array $context = array() )
    {
        $maxBytes = $this->rules->section( 'dataset' )['max_bytes'];
        $staged = (int)$this->run->counter( 'staged_bytes' );
        if ( $maxBytes === null || $staged <= (int)$maxBytes )
        {
            return false;
        }
        $this->report->warn( 'max-bytes', 'the package grew beyond MaxBytes while writing; the export was aborted',
            $context + array( 'phase' => (string)$phase, 'max_bytes' => (int)$maxBytes ) );

        return true;
    }

    /**
     * Whether $dir's disk has $needed bytes free; reports and says no when
     * it has not. Unknown free space (the function fails) does not block.
     */
    private function enoughSpace( $dir, $needed )
    {
        $probe = $this->options['free_space'] ?? null;
        $free = $probe !== null ? call_user_func( $probe, $dir ) : @disk_free_space( $dir );
        if ( $free === false || $free === null || (float)$free >= (float)$needed )
        {
            return true;
        }
        $this->report->warn( 'disk-space', 'not enough free disk space for the package; nothing more was written',
            array( 'needed_mb' => (int)ceil( $needed / 1048576 ), 'free_mb' => (int)floor( (float)$free / 1048576 ) ) );

        return false;
    }

    /**
     * The first siteaccess of $siteAccesses whose database differs from the
     * exporting one, or null. Without a way to tell (no kernel, no
     * database_of option) nothing is refused.
     */
    private function foreignSiteAccess( array $siteAccesses )
    {
        if ( $siteAccesses === array() )
        {
            return null;
        }
        $databaseOf = $this->options['database_of'];
        if ( $databaseOf === null )
        {
            if ( !class_exists( 'eZSiteAccess' ) || !class_exists( 'eZINI' ) )
            {
                return null;
            }
            $databaseOf = static function ( $siteAccess ) {
                $ini = $siteAccess === null ? eZINI::instance( 'site.ini' ) : eZSiteAccess::getIni( (string)$siteAccess, 'site.ini' );
                $parts = array();
                foreach ( array( 'DatabaseImplementation', 'Server', 'Port', 'Socket', 'Database' ) as $key )
                {
                    $parts[] = $ini->hasVariable( 'DatabaseSettings', $key ) ? (string)$ini->variable( 'DatabaseSettings', $key ) : '';
                }

                return implode( '|', $parts );
            };
        }
        $own = call_user_func( $databaseOf, null );
        foreach ( $siteAccesses as $siteAccess )
        {
            if ( call_user_func( $databaseOf, (string)$siteAccess ) !== $own )
            {
                return (string)$siteAccess;
            }
        }

        return null;
    }

    // ----- collaborators -----

    private function source()
    {
        if ( !$this->options['source'] instanceof expMcpDatasetSource )
        {
            $this->options['source'] = new expMcpDatasetKernelSource();
        }

        return $this->options['source'];
    }

    private function meta()
    {
        if ( !$this->options['meta'] instanceof expMcpDatasetMetaSource )
        {
            $this->options['meta'] = new expMcpDatasetKernelMeta();
        }

        return $this->options['meta'];
    }

    private function db()
    {
        if ( $this->options['db'] === null )
        {
            $this->options['db'] = eZDB::instance();
        }

        return $this->options['db'];
    }

    private function writer()
    {
        if ( $this->writer === null )
        {
            $this->writer = new expMcpDatasetPackageWriter( $this->run->path( 'staging' ) );
        }

        return $this->writer;
    }

    private function selection()
    {
        if ( $this->selection === null )
        {
            $this->selection = $this->readRunJson( 'selection.json' );
            // JSON turned the int keys into strings; normalise.
            $objects = array();
            foreach ( $this->selection['objects'] as $id => $object )
            {
                $objects[(int)$id] = $object;
            }
            $nodes = array();
            foreach ( $this->selection['nodes'] as $id => $node )
            {
                $nodes[(int)$id] = $node;
            }
            $this->selection['objects'] = $objects;
            $this->selection['nodes'] = $nodes;
        }

        return $this->selection;
    }

    /**
     * The anonymizer context of this slice (rule file -> context mapping),
     * with the numbering of the earlier slices.
     */
    private function context()
    {
        if ( $this->context !== null )
        {
            return $this->context;
        }
        $selection = $this->selection();
        $anonymize = $this->rules->section( 'anonymize' );
        $denyList = array();
        if ( (string)$anonymize['deny_list'] !== '' )
        {
            $denyList = expMcpDatasetLeakScanner::loadDenyList( $this->resolvePath( (string)$anonymize['deny_list'] ) );
        }
        $objects = array();
        foreach ( $selection['objects'] as $id => $object )
        {
            $objects[(int)$id] = (string)$object['remote_id'];
        }
        $nodes = array();
        foreach ( $selection['nodes'] as $id => $node )
        {
            $nodes[(int)$id] = (string)$node['remote_id'];
        }
        $this->context = new expMcpDatasetContext( (string)$this->seed, array(
            'objects'           => $objects,
            'nodes'             => $nodes,
            'seed_nodes'        => $selection['seed_nodes'],
            'keep'              => $anonymize['keep'],
            'keep_link_domains' => $anonymize['keep_link_domain'],
            'keep_types'        => $anonymize['keep_types'] === array() ? null : $anonymize['keep_types'],
            'datatype_handlers' => $anonymize['datatype_handler'],
            'max_pdf_pages'     => $anonymize['max_pdf_pages'],
            'max_image_pixels'  => $anonymize['max_image_pixels'],
            'staging_dir'       => $this->writer()->stagingDir(),
            'deny_list'         => $denyList,
            'shift_days'        => $this->shiftDays(),
            'sequence_state'    => $this->readRunJson( 'sequences.json', array() ),
        ) );
        $this->context->setReport( $this->report );

        return $this->context;
    }

    private function serializer( array $selection, array $runMeta )
    {
        $context = $this->context();
        $classes = array();
        foreach ( (array)$runMeta['classes'] as $id => $class )
        {
            $classes[(int)$id] = $class;
        }

        return new expMcpDatasetSerializer( new expMcpDatasetAnonymizer( $context ), $this->report, array(
            'languages'         => $selection['languages'],
            'shift_days'        => $this->shiftDays(),
            'owner_placeholder' => (string)$this->rules->section( 'dataset' )['owner_placeholder'],
            'sections'          => $this->intKeys( (array)$runMeta['sections'] ),
            'states'            => $this->intKeys( (array)$runMeta['states'] ),
            'classes'           => $classes,
            'placeholder_class' => $runMeta['placeholder_class'],
            'datatype_resolver' => $this->options['datatype_resolver'],
            'remote_ids'        => array( $context, 'publicRemoteId' ),
        ) );
    }

    // ----- run files and report state -----

    private function saveSequences()
    {
        if ( $this->context !== null )
        {
            $this->writeRunJson( 'sequences.json', $this->context->sequenceState() );
        }
    }

    private function writeRunJson( $name, $data )
    {
        $path = $this->run->path( $name );
        $tmp = $path . '.tmp';
        if ( file_put_contents( $tmp, json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) ) === false
            || !rename( $tmp, $path ) )
        {
            @unlink( $tmp );
            throw new RuntimeException( "Cannot write the run file {$name}." );
        }
        @chmod( $path, 0640 );
    }

    private function readRunJson( $name, $default = array() )
    {
        $path = $this->run->path( $name );
        if ( !is_file( $path ) )
        {
            return $default;
        }
        $data = json_decode( (string)file_get_contents( $path ), true );

        return is_array( $data ) ? $data : $default;
    }

    private function saveReport()
    {
        $this->writeRunJson( 'report-state.json', $this->report->state() );
    }

    /** Continues the report of earlier slices (report-state.json). */
    private function restoreReport()
    {
        $state = $this->readRunJson( 'report-state.json', null );
        if ( is_array( $state ) )
        {
            $this->report = expMcpDatasetReport::fromArray( $state );
        }
    }

    private function resolvePath( $path )
    {
        $path = (string)$path;
        if ( $path !== '' && $path[0] !== '/' )
        {
            $base = dirname( (string)$this->rules->source() );
            if ( is_file( $base . '/' . $path ) )
            {
                return $base . '/' . $path;
            }
        }

        return $path;
    }

    private function intKeys( array $map )
    {
        $out = array();
        foreach ( $map as $key => $value )
        {
            $out[(int)$key] = $value;
        }

        return $out;
    }
}

/**
 * The installation-level facts a dataset export writes besides the
 * objects: class definitions, sections, languages, states, roles, URL
 * wildcards and aliases (with the node paths that decide which wildcards
 * belong to the dataset), datatype origins.
 */
interface expMcpDatasetMetaSource
{
    /** @return int[] every class id (version 0) */
    public function classIds();

    /** @return array expMcpDatasetClassCodec definition */
    public function classDefinition( $classId );

    /** @return array<int, array> class id => array( identifier, remote_id ) */
    public function classKeys();

    /** @return array|null array( id, identifier, remote_id, attribute, datatype ): a container class with a text attribute */
    public function placeholderClass();

    /** @return array[] sections.json */
    public function sections();

    /** @return array<int, string> section id => identifier */
    public function sectionIdentifiers();

    /** @return array[] languages.json for these locales */
    public function languages( array $locales );

    /** @return array[] states.json */
    public function states();

    /** @return array<int, string> state id => "group/state" */
    public function stateIdentifiers();

    /** @return array[] roles.json with all assignments (the exporter filters them) */
    public function roles();

    /** @return array[] wildcards.json */
    public function urlWildcards();

    /** @return array[] manual URL aliases of these nodes */
    public function urlAliases( array $nodeIds );

    /** @return array<int, string> node id => path_identification_string (the URL path built from the names) */
    public function nodePaths( array $nodeIds );

    /** @return array<string, string> datatype => extension name, "kernel" or "unknown" */
    public function datatypeOrigins( array $datatypes );

    /** @return array host, site_url */
    public function siteInfo();
}

/**
 * expMcpDatasetMetaSource over the running installation; eZPersistentObject
 * reads only.
 */
class expMcpDatasetKernelMeta implements expMcpDatasetMetaSource
{
    public function classIds()
    {
        $rows = eZPersistentObject::fetchObjectList( eZContentClass::definition(), array( 'id' ),
            array( 'version' => eZContentClass::VERSION_STATUS_DEFINED ), array( 'id' => 'asc' ), null, false );

        return array_map( function ( $r ) { return (int)$r['id']; }, (array)$rows );
    }

    public function classDefinition( $classId )
    {
        return expMcpDatasetClassCodec::exportClass( (int)$classId );
    }

    public function classKeys()
    {
        $out = array();
        $rows = eZPersistentObject::fetchObjectList( eZContentClass::definition(), array( 'id', 'identifier', 'remote_id' ),
            array( 'version' => eZContentClass::VERSION_STATUS_DEFINED ), array( 'id' => 'asc' ), null, false );
        foreach ( (array)$rows as $row )
        {
            $out[(int)$row['id']] = array( 'identifier' => (string)$row['identifier'], 'remote_id' => (string)$row['remote_id'] );
        }

        return $out;
    }

    public function placeholderClass()
    {
        $candidates = array();
        $folder = eZContentClass::fetchByIdentifier( 'folder' );
        if ( $folder )
        {
            $candidates[] = $folder;
        }
        foreach ( (array)eZContentClass::fetchList( eZContentClass::VERSION_STATUS_DEFINED, true, false, array( 'id' => 'asc' ) ) as $class )
        {
            if ( $class->attribute( 'is_container' ) )
            {
                $candidates[] = $class;
            }
        }
        foreach ( $candidates as $class )
        {
            foreach ( $class->fetchAttributes() as $attribute )
            {
                if ( $attribute->attribute( 'data_type_string' ) === 'ezstring' )
                {
                    return array(
                        'id' => (int)$class->attribute( 'id' ), 'identifier' => (string)$class->attribute( 'identifier' ),
                        'remote_id' => (string)$class->attribute( 'remote_id' ),
                        'attribute' => (string)$attribute->attribute( 'identifier' ), 'datatype' => 'ezstring',
                    );
                }
            }
        }

        return null;
    }

    public function sections()
    {
        $out = array();
        foreach ( (array)eZPersistentObject::fetchObjectList( eZSection::definition(), null, null, array( 'id' => 'asc' ), null, false ) as $row )
        {
            $out[] = array(
                'id' => (int)$row['id'], 'identifier' => (string)$row['identifier'], 'name' => (string)$row['name'],
                'navigation_part_identifier' => (string)$row['navigation_part_identifier'], 'locale' => (string)$row['locale'],
            );
        }

        return $out;
    }

    public function sectionIdentifiers()
    {
        $out = array();
        foreach ( $this->sections() as $row )
        {
            $out[$row['id']] = $row['identifier'];
        }

        return $out;
    }

    public function languages( array $locales )
    {
        $out = array();
        foreach ( (array)eZPersistentObject::fetchObjectList( eZContentLanguage::definition(), null, null, array( 'id' => 'asc' ), null, false ) as $row )
        {
            if ( $locales === array() || in_array( (string)$row['locale'], $locales, true ) )
            {
                $out[] = array( 'id' => (int)$row['id'], 'locale' => (string)$row['locale'], 'name' => (string)$row['name'], 'disabled' => (int)$row['disabled'] );
            }
        }

        return $out;
    }

    public function states()
    {
        $groups = (array)eZPersistentObject::fetchObjectList( eZContentObjectStateGroup::definition(), null, null, array( 'id' => 'asc' ), null, false );
        $states = (array)eZPersistentObject::fetchObjectList( eZContentObjectState::definition(), null, null, array( 'group_id' => 'asc', 'priority' => 'asc', 'id' => 'asc' ), null, false );
        $groupLanguages = (array)eZPersistentObject::fetchObjectList( eZContentObjectStateGroupLanguage::definition(), null, null, null, null, false );
        $stateLanguages = (array)eZPersistentObject::fetchObjectList( eZContentObjectStateLanguage::definition(), null, null, null, null, false );
        $locales = array();
        foreach ( (array)eZPersistentObject::fetchObjectList( eZContentLanguage::definition(), null, null, null, null, false ) as $row )
        {
            $locales[(int)$row['id']] = (string)$row['locale'];
        }

        $out = array();
        foreach ( $groups as $group )
        {
            $translations = array();
            foreach ( $groupLanguages as $row )
            {
                if ( (int)$row['contentobject_state_group_id'] === (int)$group['id'] )
                {
                    $languageId = (int)$row['real_language_id'];
                    $translations[$locales[$languageId] ?? (string)$languageId] = array( 'name' => (string)$row['name'], 'description' => (string)$row['description'] );
                }
            }
            $entry = array(
                'id' => (int)$group['id'], 'identifier' => (string)$group['identifier'],
                'default_language_id' => (int)$group['default_language_id'],
                'default_language' => $locales[(int)$group['default_language_id']] ?? '', 'language_mask' => (int)$group['language_mask'],
                'translations' => $translations, 'states' => array(),
            );
            foreach ( $states as $state )
            {
                if ( (int)$state['group_id'] !== (int)$group['id'] )
                {
                    continue;
                }
                $stateTranslations = array();
                foreach ( $stateLanguages as $row )
                {
                    if ( (int)$row['contentobject_state_id'] === (int)$state['id'] )
                    {
                        $languageId = (int)$row['language_id'] & ~1;
                        $stateTranslations[$locales[$languageId] ?? (string)$languageId] = array( 'name' => (string)$row['name'], 'description' => (string)$row['description'] );
                    }
                }
                $entry['states'][] = array(
                    'id' => (int)$state['id'], 'identifier' => (string)$state['identifier'], 'priority' => (int)$state['priority'],
                    'default_language_id' => (int)$state['default_language_id'],
                    'default_language' => $locales[(int)$state['default_language_id']] ?? '', 'language_mask' => (int)$state['language_mask'],
                    'translations' => $stateTranslations,
                );
            }
            $out[] = $entry;
        }

        return $out;
    }

    public function stateIdentifiers()
    {
        $out = array();
        foreach ( $this->states() as $group )
        {
            foreach ( $group['states'] as $state )
            {
                $out[$state['id']] = $group['identifier'] . '/' . $state['identifier'];
            }
        }

        return $out;
    }

    public function roles()
    {
        $roles = (array)eZPersistentObject::fetchObjectList( eZRole::definition(), null, array( 'version' => 0 ), array( 'id' => 'asc' ), null, false );
        $policies = (array)eZPersistentObject::fetchObjectList( eZPolicy::definition(), null, null, array( 'id' => 'asc' ), null, false );
        $limitations = (array)eZPersistentObject::fetchObjectList( eZPolicyLimitation::definition(), null, null, array( 'id' => 'asc' ), null, false );
        $values = (array)eZPersistentObject::fetchObjectList( eZPolicyLimitationValue::definition(), null, null, array( 'id' => 'asc' ), null, false );
        $assignments = (array)eZDB::instance()->arrayQuery(
            'SELECT id, contentobject_id, role_id, limit_identifier, limit_value FROM ezuser_role ORDER BY id'
        );

        $valuesOf = array();
        foreach ( $values as $row )
        {
            $valuesOf[(int)$row['limitation_id']][] = (string)$row['value'];
        }
        $limitationsOf = array();
        foreach ( $limitations as $row )
        {
            $limitationsOf[(int)$row['policy_id']][(string)$row['identifier']] = $valuesOf[(int)$row['id']] ?? array();
        }
        $policiesOf = array();
        foreach ( $policies as $row )
        {
            $policiesOf[(int)$row['role_id']][] = array(
                'id' => (int)$row['id'], 'module' => (string)$row['module_name'], 'function' => (string)$row['function_name'],
                'limitations' => (object)( $limitationsOf[(int)$row['id']] ?? array() ),
            );
        }
        $assignmentsOf = array();
        foreach ( $assignments as $row )
        {
            $assignmentsOf[(int)$row['role_id']][] = array(
                'id' => (int)$row['id'], 'contentobject_id' => (int)$row['contentobject_id'],
                'limit_identifier' => (string)$row['limit_identifier'], 'limit_value' => (string)$row['limit_value'],
            );
        }
        $out = array();
        foreach ( $roles as $role )
        {
            $out[] = array(
                'id' => (int)$role['id'], 'name' => (string)$role['name'],
                'policies' => $policiesOf[(int)$role['id']] ?? array(), 'assignments' => $assignmentsOf[(int)$role['id']] ?? array(),
            );
        }

        return $out;
    }

    public function urlWildcards()
    {
        $out = array();
        foreach ( (array)eZPersistentObject::fetchObjectList( eZURLWildcard::definition(), null, null, array( 'id' => 'asc' ), null, false ) as $row )
        {
            $out[] = array( 'id' => (int)$row['id'], 'source_url' => (string)$row['source_url'], 'destination_url' => (string)$row['destination_url'], 'type' => (int)$row['type'] );
        }

        return $out;
    }

    public function urlAliases( array $nodeIds )
    {
        $wanted = array_flip( array_map( 'intval', $nodeIds ) );
        $locales = array();
        foreach ( (array)eZPersistentObject::fetchObjectList( eZContentLanguage::definition(), null, null, array( 'id' => 'asc' ), null, false ) as $row )
        {
            $locales[(int)$row['id']] = (string)$row['locale'];
        }
        $out = array();
        $rows = eZPersistentObject::fetchObjectList( eZURLAliasML::definition(), null, array( 'is_alias' => 1, 'action_type' => 'eznode' ), array( 'id' => 'asc' ), null, true );
        foreach ( (array)$rows as $alias )
        {
            if ( !preg_match( '/^eznode:(\d+)$/', (string)$alias->attribute( 'action' ), $m ) || !isset( $wanted[(int)$m[1]] ) )
            {
                continue;
            }
            $mask = (int)$alias->attribute( 'lang_mask' );
            $language = '';
            foreach ( $locales as $id => $locale )
            {
                if ( ( $mask & $id ) !== 0 )
                {
                    $language = $locale;
                    break;
                }
            }
            $out[] = array(
                'node_id' => (int)$m[1], 'path' => (string)$alias->getPath( $language !== '' ? $language : null ), 'language' => $language,
                'always_available' => ( $mask & 1 ) === 1, 'alias_redirects' => (int)$alias->attribute( 'alias_redirects' ),
            );
        }

        return $out;
    }

    public function nodePaths( array $nodeIds )
    {
        $out = array();
        foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $nodeIds ) ) ), expMcpDatasetSelector::BATCH ) as $chunk )
        {
            $rows = eZPersistentObject::fetchObjectList( eZContentObjectTreeNode::definition(), array( 'node_id', 'path_identification_string' ),
                array( 'node_id' => array( $chunk ) ), null, null, false );
            foreach ( (array)$rows as $row )
            {
                $out[(int)$row['node_id']] = (string)$row['path_identification_string'];
            }
        }

        return $out;
    }

    public function datatypeOrigins( array $datatypes )
    {
        $out = array();
        $root = rtrim( str_replace( '\\', '/', (string)eZSys::rootDir() ), '/' ) . '/';
        foreach ( $datatypes as $datatype )
        {
            $origin = 'unknown';
            try
            {
                $object = eZDataType::create( (string)$datatype );
                if ( is_object( $object ) )
                {
                    $file = str_replace( '\\', '/', (string)( new ReflectionClass( $object ) )->getFileName() );
                    $relative = strpos( $file, $root ) === 0 ? substr( $file, strlen( $root ) ) : $file;
                    $origin = preg_match( '#^extension/([^/]+)/#', $relative, $m ) ? $m[1] : 'kernel';
                }
            }
            catch ( Throwable $e )
            {
                $origin = 'unknown';
            }
            $out[(string)$datatype] = $origin;
        }

        return $out;
    }

    public function siteInfo()
    {
        return array(
            'host'     => class_exists( 'eZSys' ) ? (string)eZSys::hostname() : '',
            'site_url' => (string)eZINI::instance()->variable( 'SiteSettings', 'SiteURL' ),
        );
    }
}
