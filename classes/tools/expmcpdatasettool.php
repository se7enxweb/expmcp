<?php
/**
 * exp_dataset_export, exp_dataset_inspect and exp_dataset_import: the MCP
 * entry points of the dataset engine (classes/dataset/).
 *
 * The engine itself needs neither the SDK nor this class; the admin view
 * mcp/dataset and the CLI scripts bin/php/dataset_*.php use it directly.
 * These methods only check the gates, map the arguments and hand the
 * engine's answer back through guard().
 *
 * Gates:
 *  - exp_dataset_export: off by default ([Tools] Disabled[]), then
 *    [Dataset] AllowExport=true, the policy mcp/dataset_export of the
 *    account the call runs as (the write account when the write gate is
 *    open, otherwise [Services] ServiceUserLogin, else the anonymous user),
 *    and a rule file named in [Dataset] RuleFiles[]. The export writes a
 *    package file below the var directory, never to the database.
 *  - exp_dataset_inspect: read-only. Reads packages inside
 *    [Dataset] PackageDir only; ".." and paths outside it are refused.
 *  - exp_dataset_import: the write gate, [Dataset] AllowImport=true,
 *    [Security] AllowRoleWrite=true when step 5 (roles) runs, and a write
 *    account that holds the policy * / * (the import creates roles and
 *    policies, so a limited account could widen its own rights).
 */
class expMcpDatasetTool extends expMcpToolBase
{
    /** Import steps, in the order the importer runs them. */
    const STEPS = array(
        1 => 'meta (languages, sections, states)',
        2 => 'classes',
        3 => 'tree (objects and nodes)',
        4 => 'relations',
        5 => 'roles and policies',
        6 => 'test users',
        7 => 'extra tables',
        8 => 'finish (sequences, search index queue)',
    );

    /** The step that creates roles and policies. */
    const ROLE_STEP = 5;

    const MODES = array( 'preserve', 'remap' );

    // ── exp_dataset_export ───────────────────────────────────────────────────

    public static function exportDescription()
    {
        return 'Exports an anonymized dataset of this installation as a package (ZIP) below the var directory: '
             . 'the content selected by a rule file (seed nodes, samples per class, relation closure), with '
             . 'every attribute value replaced by neutral text, placeholder images and files unless the rule '
             . 'file keeps it, plus classes, sections, states, languages and roles. Writes no CMS data. Off by '
             . 'default: the tool must be removed from [Tools] Disabled[], [Dataset] AllowExport must be true '
             . 'and the account needs the policy mcp/dataset_export. "rules" names a rule file from '
             . '[Dataset] RuleFiles[]. Runs in time slices: the answer carries a "run_id"; call again with it '
             . 'until "done" is true. "dry_run" (default true) only selects and reports counts and an estimated '
             . 'size. A package with leak findings (e-mail, IBAN, phone, IP, deny-listed names) is not written; '
             . 'the rule file can dismiss single false positives ([Anonymize] LeakAllow[], LeakAllowLocation[], '
             . 'LeakAllowEmailDomain[]), and only an operator on the command line can override the scan.';
    }

    public static function exportInputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'rules'          => array( 'type' => 'string',
                                           'description' => 'The rule file, as listed in [Dataset] RuleFiles[] (path relative to the installation root, or its file name).' ),
                'dry_run'        => array( 'type' => 'boolean', 'default' => true,
                                           'description' => 'Select and count only; write no package. Default true.' ),
                'run_id'         => array( 'type' => 'string', 'pattern' => '^[0-9a-f]{16}$',
                                           'description' => 'Continue the run with this id (from an earlier answer); the other arguments are then taken from the run.' ),
            ),
            'additionalProperties' => false,
        );
    }

    /**
     * There is no allow_findings here on purpose: a leak finding blocks the
     * package, and only an operator on the shell (dataset_export.php
     * --allow-findings) can override that.
     */
    public function runExport( $rules = null, $dry_run = null, $run_id = null )
    {
        return $this->guard( function () use ( $rules, $dry_run, $run_id ) {
            $refusal = $this->exportRefusal( $rules, $run_id );
            if ( $refusal !== null )
            {
                return $refusal;
            }

            $continuing = $run_id !== null && $run_id !== '';
            $answer = self::exportExecute( array(
                'rules'          => $continuing ? null : $this->ruleFile( (string)$rules ),
                'dry_run'        => $dry_run === null ? true : (bool)$dry_run,
                'run_id'         => $continuing ? (string)$run_id : null,
            ), $this->exportEnvironment() );

            return self::exportToolAnswer( $answer, $this->rootDir() );
        } );
    }

    // ── export run ───────────────────────────────────────────────────────────
    //
    // The admin view mcp/dataset, bin/php/dataset_export.php and
    // exp_dataset_export share exportExecute() and the read helpers below.
    // They are static and need neither the SDK nor a tool object: the admin
    // view and the CLI call them directly. The engine
    // (expMcpDatasetExporter) does the work and writes the audit line; this
    // only books the run, checks the rule file against the allowed list and
    // shapes one answer for all three entry points.

    /** Beside state.json in an export run: the rule file path and who started the run. */
    const EXPORT_ENTRY_FILE = 'export-entry.json';

    /** List entries of a report shown by exportReport() at most. */
    const EXPORT_REPORT_LIMIT = 100;

    /** Report warning codes that end an export as "aborted" (selector and exporter). */
    const EXPORT_ABORT_CODES = array(
        'max-objects', 'max-bytes', 'leak-findings', 'table-failed', 'disk-space', 'siteaccess-database', 'export-interrupted',
    );

    /**
     * The parent directory of the export runs (<VarDir>/expmcp/dataset).
     */
    protected function exportBaseDir()
    {
        return expMcpDatasetRun::defaultBaseDir();
    }

    /**
     * What exportExecute() needs from this server.
     *
     * @return array
     */
    protected function exportEnvironment()
    {
        return array(
            'base_dir'    => $this->exportBaseDir(),
            'package_dir' => $this->packageDir(),
            'entry'       => 'mcp',
            'actor'       => $this->exportActor(),
            'siteaccess'  => (string)$this->siteAccess,
            'budget'      => max( 1, (int)expMcpSettings::value( $this->ini, 'Dataset', 'ToolSliceSeconds', 25 ) ),
            'keep_hours'  => (float)expMcpSettings::value( $this->ini, 'Dataset', 'KeepPackagesHours', 24 ),
            'rule_files'  => self::exportRuleFilePaths( $this->ruleFiles(), $this->rootDir() ),
            'audit'       => new expMcpDatasetAudit( $this->logger ),
        );
    }

    /**
     * The login the export runs as, for the audit line: the write account
     * when the write gate is open, otherwise the read identity.
     */
    protected function exportActor()
    {
        if ( $this->writeGuard instanceof expMcpWriteGuard )
        {
            return (string)$this->writeGuard->login();
        }
        $login = (string)expMcpIdentity::serviceLogin( $this->ini );

        return $login === '' ? 'anonymous' : $login;
    }

    /**
     * The [Dataset] settings the export entry points need, without a tool
     * object (admin view, CLI).
     *
     * @param eZINI       $ini     expmcp.ini
     * @param string      $root    the installation root
     * @param string|null $baseDir parent of the run directories; null: expMcpDatasetRun::defaultBaseDir()
     * @return array allow_export, rule_files (as configured), rule_paths (configured => absolute), base_dir,
     *               package_dir, keep_hours, web_slice, tool_slice
     */
    public static function exportSettings( eZINI $ini, $root, $baseDir = null )
    {
        $root    = rtrim( (string)$root, '/' );
        $baseDir = $baseDir === null ? expMcpDatasetRun::defaultBaseDir() : rtrim( (string)$baseDir, '/' );

        $configured = trim( (string)expMcpSettings::value( $ini, 'Dataset', 'PackageDir', '' ) );
        if ( $configured === '' )
        {
            $packageDir = $baseDir . '/packages';
        }
        elseif ( str_starts_with( $configured, '/' ) )
        {
            $packageDir = rtrim( $configured, '/' );
        }
        else
        {
            $packageDir = $root . '/' . trim( $configured, '/' );
        }

        $ruleFiles = expMcpSettings::listSetting( $ini, 'Dataset', 'RuleFiles' );

        return array(
            'allow_export' => (bool)expMcpSettings::flag( $ini, 'Dataset', 'AllowExport', false ),
            'rule_files'   => $ruleFiles,
            'rule_paths'   => self::exportRuleFilePaths( $ruleFiles, $root ),
            'base_dir'     => $baseDir,
            'package_dir'  => $packageDir,
            'keep_hours'   => (float)expMcpSettings::value( $ini, 'Dataset', 'KeepPackagesHours', 24 ),
            'web_slice'    => max( 1, (int)expMcpSettings::value( $ini, 'Dataset', 'WebSliceSeconds', 20 ) ),
            'tool_slice'   => max( 1, (int)expMcpSettings::value( $ini, 'Dataset', 'ToolSliceSeconds', 25 ) ),
        );
    }

    /**
     * [Dataset] RuleFiles[] as absolute paths, keyed by the configured entry.
     *
     * @param string[] $configured
     * @return array<string, string>
     */
    public static function exportRuleFilePaths( array $configured, $root )
    {
        $paths = array();
        foreach ( $configured as $entry )
        {
            $entry = trim( (string)$entry );
            if ( $entry === '' )
            {
                continue;
            }
            $paths[$entry] = str_starts_with( $entry, '/' ) ? $entry : rtrim( (string)$root, '/' ) . '/' . ltrim( $entry, '/' );
        }

        return $paths;
    }

    /**
     * The absolute path of the configured rule file $name names (the
     * configured entry or its file name), or null when it is not listed.
     *
     * @param array<string, string> $rulePaths as exportRuleFilePaths() returns them
     */
    public static function exportRuleFileFor( array $rulePaths, $name )
    {
        $name = (string)$name;
        if ( $name === '' )
        {
            return null;
        }
        foreach ( $rulePaths as $entry => $path )
        {
            if ( $entry === $name || basename( (string)$entry ) === $name )
            {
                return $path;
            }
        }

        return null;
    }

    /**
     * Starts or continues an export run. Shared by the admin view, the CLI
     * and exp_dataset_export; the caller has checked its gates
     * ([Dataset] AllowExport, the policy mcp/dataset_export).
     *
     * A new run needs the absolute path of a rule file; with
     * $env['rule_files'] set, only one of those paths is accepted (the admin
     * view and the tool), with null any readable file (the CLI). A continued
     * run takes the rule file and every parameter from the stored run; a
     * finished run answers its stored result again without touching the
     * engine. Expired runs and packages ([Dataset] KeepPackagesHours) are
     * removed first.
     *
     * allow_findings is honoured for the entry point "cli" only: the admin
     * view and the tool cannot override the leak scan.
     *
     * @param array $request rules (absolute path; new runs only), dry_run, allow_findings (cli only), run_id
     * @param array $env base_dir, package_dir, entry (admin|cli|mcp), actor (login), siteaccess, budget (seconds,
     *                   null: until done), keep_hours (0: keep), rule_files (absolute paths allowed, null: any),
     *                   audit (expMcpDatasetAudit), exporter (further options of expMcpDatasetExporter, for tests)
     * @return array exportRunInfo() of the run, or an answer with "error"; never an exception
     */
    public static function exportExecute( array $request, array $env )
    {
        $request += array( 'rules' => null, 'dry_run' => true, 'allow_findings' => false, 'run_id' => null );
        $env += array( 'base_dir' => null, 'package_dir' => null, 'entry' => 'cli', 'actor' => '', 'siteaccess' => '',
                       'budget' => null, 'keep_hours' => 0, 'rule_files' => null, 'audit' => null, 'exporter' => array() );
        try
        {
            $baseDir    = $env['base_dir'] === null ? expMcpDatasetRun::defaultBaseDir() : rtrim( (string)$env['base_dir'], '/' );
            $packageDir = $env['package_dir'] === null ? $baseDir . '/packages' : rtrim( (string)$env['package_dir'], '/' );
            self::exportPrune( $baseDir, $packageDir, (float)$env['keep_hours'] );

            $runId = $request['run_id'] === null || $request['run_id'] === '' ? null : (string)$request['run_id'];
            if ( $runId !== null )
            {
                $run = expMcpDatasetRun::open( $baseDir, $runId );
                if ( $run->kind() !== 'export' )
                {
                    return array( 'performed' => false, 'error' => "Run '{$runId}' is not an export run." );
                }
                if ( $run->isDone() )
                {
                    return self::exportRunInfo( $baseDir, $runId, $packageDir );
                }
                $rulesPath = self::exportStoredRules( $run, $env['rule_files'] );
                if ( $rulesPath === null )
                {
                    return array( 'performed' => false, 'error' => "Run '{$runId}' names no rule file this entry point may use; start a new run." );
                }
            }
            else
            {
                $rulesPath = trim( (string)$request['rules'] );
                if ( $rulesPath === '' )
                {
                    return array( 'performed' => false, 'error' => 'Name a rule file, or continue a run with its run id.' );
                }
            }

            if ( $env['rule_files'] !== null && !self::exportRuleAllowed( $rulesPath, (array)$env['rule_files'] ) )
            {
                return array( 'performed' => false,
                              'error' => sprintf( "The rule file '%s' is not listed in [Dataset] RuleFiles[].", basename( $rulesPath ) ) );
            }
            if ( !is_file( $rulesPath ) || !is_readable( $rulesPath ) )
            {
                return array( 'performed' => false,
                              'error' => sprintf( "The rule file '%s' was not found or is not readable.", basename( $rulesPath ) ) );
            }
            $rules = expMcpDatasetRuleFile::fromFile( $rulesPath );
            if ( !$rules->isValid() )
            {
                return array( 'performed' => false,
                              'error'     => sprintf( "The rule file '%s' is not valid.", basename( $rulesPath ) ),
                              'errors'    => array_slice( array_values( $rules->errors() ), 0, 20 ) );
            }

            $exporter = new expMcpDatasetExporter( $rules, (array)$env['exporter'] + array(
                'base_dir'       => $baseDir,
                'out_dir'        => $packageDir,
                'dry_run'        => (bool)$request['dry_run'],
                'allow_findings' => (bool)$request['allow_findings'] && (string)$env['entry'] === 'cli',
                'entry'          => (string)$env['entry'],
                'actor'          => (string)$env['actor'],
                'siteaccess'     => (string)$env['siteaccess'],
                'audit'          => $env['audit'],
            ) );
            $answer = $exporter->run( $runId, $env['budget'] === null ? null : (float)$env['budget'] );
            if ( $runId === null )
            {
                self::exportWriteEntry( expMcpDatasetRun::open( $baseDir, (string)$answer['run_id'] ), array(
                    'rules' => realpath( $rulesPath ) ?: $rulesPath, 'entry' => (string)$env['entry'], 'actor' => (string)$env['actor'],
                ) );
            }

            return self::exportRunInfo( $baseDir, (string)$answer['run_id'], $packageDir );
        }
        catch ( RuntimeException | InvalidArgumentException $e )
        {
            return array( 'performed' => false, 'error' => $e->getMessage() );
        }
    }

    /**
     * The state of an export run, read from its directory: phase, progress,
     * counts, the size of the report and the package. Never a content value.
     *
     * @throws RuntimeException for a malformed or unknown run id
     */
    public static function exportRunInfo( $baseDir, $runId, $packageDir = null )
    {
        $run    = expMcpDatasetRun::open( $baseDir, $runId );
        $state  = $run->state();
        $report = self::exportReadReport( $run );
        $result = self::exportReadJson( $run->path( 'result.json' ) );
        $done   = $run->isDone();

        $counts   = array();
        $selected = array();
        foreach ( (array)( $report['counts'] ?? array() ) as $key => $n )
        {
            $counts[(string)$key] = (int)$n;
            if ( str_starts_with( (string)$key, 'selected_' ) )
            {
                $selected[substr( (string)$key, 9 )] = (int)$n;
            }
        }

        $phases = expMcpDatasetExporter::PHASES;
        $phase  = (string)$run->phase();
        $index  = array_search( $phase, $phases, true );
        $total  = (int)( $selected['objects'] ?? 0 );
        $doneN  = min( $total, (int)$run->cursor( 'objects' ) );
        if ( $done )
        {
            $percent = 100;
        }
        elseif ( $index === false )
        {
            $percent = 0;
        }
        else
        {
            $fraction = $phase === 'objects' && $total > 0 ? $doneN / $total : 0.0;
            $percent  = (int)floor( ( $index + $fraction ) / count( $phases ) * 100 );
        }

        $info = array(
            'run_id'         => $run->runId(),
            'kind'           => 'export',
            'phase'          => $phase,
            'done'           => $done,
            'result'         => $done ? (string)( $result['result'] ?? '' ) : null,
            'performed'      => $done && ( $result['result'] ?? null ) === 'ok',
            'dry_run'        => (bool)$run->param( 'dry_run', false ),
            'allow_findings' => (bool)$run->param( 'allow_findings', false ),
            'rule_file'      => (string)$run->param( 'rule_file', '' ),
            'rule_checksum'  => (string)$run->param( 'rule_checksum', '' ),
            'entry'          => (string)$run->param( 'entry', '' ),
            'siteaccess'     => (string)$run->param( 'siteaccess', '' ),
            'created'        => (string)( $state['created'] ?? '' ),
            'updated'        => (string)( $state['updated'] ?? '' ),
            'progress'       => array(
                'phase_index'   => $index === false ? ( $done ? count( $phases ) : 0 ) : $index + 1,
                'phases'        => count( $phases ),
                'objects_done'  => $done && ( $result['result'] ?? null ) === 'ok' ? $total : $doneN,
                'objects_total' => $total,
                'percent'       => $percent,
            ),
            'counts'         => $selected,
            'bytes_estimate' => (int)( $report['meta']['bytes_estimate'] ?? 0 ),
            'package'        => self::exportPackageInfo( $run, $packageDir ),
            'summary'        => self::exportSummary( $report, $counts ),
        );

        if ( $done && ( $result['result'] ?? null ) === 'aborted' )
        {
            $reasons = array();
            foreach ( (array)( $report['warnings'] ?? array() ) as $warning )
            {
                $code = (string)( $warning['code'] ?? '' );
                if ( in_array( $code, self::EXPORT_ABORT_CODES, true ) )
                {
                    $reasons[$code] = array( 'code' => $code, 'message' => (string)( $warning['message'] ?? '' ) );
                }
            }
            $reasons = array_values( $reasons );
            $info['aborted'] = $reasons;
            $info['error']   = 'The export was aborted' . ( $reasons ? ': ' . $reasons[count( $reasons ) - 1]['message'] : '.' );
        }
        elseif ( $done && ( $result['result'] ?? null ) === 'failed' )
        {
            // result.json carries the exception class and a fixed text; the
            // detail stays in the run's error.log.
            $info['error'] = 'The export failed: ' . (string)( $result['error'] ?? 'see the report' );
        }

        return $info;
    }

    /**
     * The lists of a run's report for display (admin view, CLI), each cut at
     * $limit with its full length beside it. Attribute names, object ids,
     * locations and masked fragments only: the report holds no values.
     *
     * @return array|null null when the run has no report yet
     */
    public static function exportReport( $baseDir, $runId, $limit = self::EXPORT_REPORT_LIMIT )
    {
        $run    = expMcpDatasetRun::open( $baseDir, $runId );
        $report = self::exportReadReport( $run );
        if ( $report === null )
        {
            return null;
        }

        $lists = array();
        foreach ( array( 'warnings', 'clear_text_attributes', 'cut_relations', 'rejected_values', 'leak_findings' ) as $name )
        {
            $items = array_values( (array)( $report[$name] ?? array() ) );
            if ( $name === 'clear_text_attributes' )
            {
                foreach ( $items as $i => $item )
                {
                    list( $class, $attribute ) = array_pad( explode( '/', (string)( $item['attribute'] ?? '' ), 2 ), 2, '' );
                    $items[$i] = array( 'class' => $class, 'attribute' => $attribute,
                                        'objects' => (int)( $item['objects'] ?? 0 ), 'reason' => (string)( $item['reason'] ?? '' ) );
                }
                usort( $items, static function ( $a, $b ) {
                    return strcmp( $a['class'] . '/' . $a['attribute'], $b['class'] . '/' . $b['attribute'] );
                } );
            }
            if ( $name === 'cut_relations' )
            {
                foreach ( $items as $i => $item )
                {
                    $items[$i] = array( 'from' => (int)( $item['from'] ?? 0 ), 'to' => (int)( $item['to'] ?? 0 ), 'reason' => (string)( $item['reason'] ?? '' ) );
                }
            }
            elseif ( $name === 'rejected_values' )
            {
                foreach ( $items as $i => $item )
                {
                    $items[$i] = array( 'object' => (int)( $item['object'] ?? 0 ), 'attribute' => (string)( $item['attribute'] ?? '' ), 'reason' => (string)( $item['reason'] ?? '' ) );
                }
            }
            elseif ( $name === 'leak_findings' )
            {
                foreach ( $items as $i => $item )
                {
                    $items[$i] = array( 'location' => (string)( $item['location'] ?? '' ), 'kind' => (string)( $item['kind'] ?? '' ), 'masked' => (string)( $item['masked'] ?? '' ) );
                }
            }
            $total = count( $items ) + (int)( $report['truncated'][$name] ?? 0 );
            if ( $name === 'warnings' )
            {
                // The same warning per class or object reads once, with how often it occurred.
                $grouped = array();
                foreach ( $items as $item )
                {
                    $key = (string)( $item['code'] ?? '' ) . "\n" . (string)( $item['message'] ?? '' );
                    if ( !isset( $grouped[$key] ) )
                    {
                        $grouped[$key] = array( 'code' => (string)( $item['code'] ?? '' ), 'message' => (string)( $item['message'] ?? '' ), 'count' => 0 );
                    }
                    $grouped[$key]['count']++;
                }
                $items = array_values( $grouped );
            }
            $lists[$name] = array(
                'total'     => $name === 'warnings' ? count( $items ) : $total,
                'entries'   => $total,
                'items'     => array_slice( $items, 0, max( 0, (int)$limit ) ),
            );
        }

        $counts = array();
        foreach ( (array)( $report['counts'] ?? array() ) as $key => $n )
        {
            $counts[] = array( 'name' => (string)$key, 'value' => (int)$n );
        }

        return array( 'counts' => $counts ) + $lists;
    }

    /**
     * The export runs below $baseDir, newest first, as exportRunInfo().
     *
     * @return array[]
     */
    public static function exportRuns( $baseDir, $packageDir = null, $limit = 10 )
    {
        $runs = array();
        foreach ( expMcpDatasetRun::listRuns( $baseDir ) as $row )
        {
            if ( $row['kind'] !== 'export' )
            {
                continue;
            }
            try
            {
                $runs[] = self::exportRunInfo( $baseDir, $row['run_id'], $packageDir );
            }
            catch ( RuntimeException $e )
            {
                continue;
            }
            if ( count( $runs ) >= (int)$limit )
            {
                break;
            }
        }

        return $runs;
    }

    /**
     * The package of a finished export run, as an absolute path, when it may
     * be handed out: the run ended with "ok" and the file is a regular file
     * inside $packageDir (real paths compared, so neither ".." nor a symlink
     * leads out). Null otherwise.
     */
    public static function exportPackageFile( $baseDir, $packageDir, $runId )
    {
        try
        {
            $info = self::exportRunInfo( $baseDir, $runId, $packageDir );
        }
        catch ( RuntimeException $e )
        {
            return null;
        }
        if ( !$info['done'] || $info['result'] !== 'ok' || !is_array( $info['package'] ) || !$info['package']['available'] )
        {
            return null;
        }

        return $info['package']['path'];
    }

    /**
     * The headers a package download is sent with: an attachment that is
     * never sniffed, framed or cached.
     *
     * @return string[]
     */
    public static function exportDownloadHeaders( $path )
    {
        $name = preg_replace( '/[^A-Za-z0-9_.-]+/', '-', basename( (string)$path ) );

        return array(
            'Content-Type: application/zip',
            'Content-Disposition: attachment; filename="' . $name . '"',
            'Content-Length: ' . (int)@filesize( $path ),
            'X-Content-Type-Options: nosniff',
            'Cache-Control: no-store, no-cache, must-revalidate, private, max-age=0',
            'Pragma: no-cache',
            'Expires: 0',
            "Content-Security-Policy: default-src 'none'; frame-ancestors 'none'",
        );
    }

    /**
     * Removes export runs whose last change is older than $keepHours: the
     * package (only when it lies inside $packageDir) and the run directory
     * with its staging copy. Runs in progress (locked) are left alone, and
     * so is everything else in the package directory: packages placed there
     * for an import are not the export's to remove. $keepHours <= 0 keeps
     * everything.
     *
     * Covers one base directory; expMcpMaintenance::pruneDatasetExports()
     * walks the base directories of every siteaccess of the installation.
     *
     * @return string[] the run ids removed (or, with $dryRun, to remove)
     */
    public static function exportPrune( $baseDir, $packageDir, $keepHours, $dryRun = false, ?int $now = null )
    {
        $keepHours = (float)$keepHours;
        if ( $keepHours <= 0 || !is_dir( (string)$baseDir ) )
        {
            return array();
        }
        $limit   = ( $now ?? time() ) - (int)round( $keepHours * 3600 );
        $removed = array();
        foreach ( expMcpDatasetRun::listRuns( $baseDir ) as $row )
        {
            $updated = strtotime( (string)$row['updated'] );
            if ( $row['kind'] !== 'export' || $updated === false || $updated >= $limit )
            {
                continue;
            }
            try
            {
                $run = expMcpDatasetRun::open( $baseDir, $row['run_id'] );
                $run->lock();
            }
            catch ( RuntimeException $e )
            {
                continue;
            }
            $removed[] = $row['run_id'];
            if ( $dryRun )
            {
                $run->unlock();
                continue;
            }
            $package = self::exportPackageInfo( $run, $packageDir );
            if ( is_array( $package ) && $package['available'] )
            {
                @unlink( $package['path'] );
            }
            $run->delete();
        }

        return $removed;
    }

    /**
     * The answer of exp_dataset_export: the run state with the package path
     * relative to the installation root and a hint what to do next.
     */
    public static function exportToolAnswer( array $info, $root )
    {
        if ( !isset( $info['run_id'] ) )
        {
            return $info;
        }

        $package = null;
        if ( is_array( $info['package'] ) )
        {
            $path     = (string)$info['package']['path'];
            $relative = $info['package']['file'];
            foreach ( array( rtrim( (string)$root, '/' ), rtrim( (string)realpath( (string)$root ), '/' ) ) as $prefix )
            {
                if ( $prefix !== '' && str_starts_with( $path, $prefix . '/' ) )
                {
                    $relative = substr( $path, strlen( $prefix ) + 1 );
                    break;
                }
            }
            $package = array(
                'file'      => $info['package']['file'],
                'path'      => $relative,
                'bytes'     => $info['package']['bytes'],
                'sha256'    => $info['package']['sha256'],
                'available' => $info['package']['available'],
            );
        }

        $answer = array(
            'run_id'         => $info['run_id'],
            'phase'          => $info['phase'],
            'progress'       => $info['progress'],
            'done'           => $info['done'],
            'performed'      => $info['performed'],
            'result'         => $info['result'],
            'dry_run'        => $info['dry_run'],
            'rule_file'      => $info['rule_file'],
            'counts'         => $info['counts'],
            'bytes_estimate' => $info['bytes_estimate'],
            'package'        => $package,
            'summary'        => $info['summary'],
        );
        foreach ( array( 'aborted', 'error' ) as $key )
        {
            if ( isset( $info[$key] ) )
            {
                $answer[$key] = $info[$key];
            }
        }

        if ( !$info['done'] )
        {
            $answer['hint'] = 'Not done yet: call exp_dataset_export again with this run_id to continue.';
        }
        elseif ( $info['result'] === 'dry-run' )
        {
            $answer['hint'] = 'Dry run: nothing was written. Call again with "rules" and dry_run=false to build the package.';
        }
        elseif ( $info['result'] === 'ok' )
        {
            $answer['hint'] = 'The package lies in [Dataset] PackageDir; exp_dataset_inspect with "file" verifies it. '
                            . 'It is deleted after [Dataset] KeepPackagesHours.';
        }

        return $answer;
    }

    /**
     * Whether $path is one of the allowed rule file paths (real paths
     * compared where the files exist).
     *
     * @param string[] $allowed
     */
    private static function exportRuleAllowed( $path, array $allowed )
    {
        $real = realpath( (string)$path );
        foreach ( $allowed as $candidate )
        {
            if ( (string)$candidate === (string)$path )
            {
                return true;
            }
            $candidateReal = realpath( (string)$candidate );
            if ( $real !== false && $candidateReal !== false && $real === $candidateReal )
            {
                return true;
            }
        }

        return false;
    }

    /**
     * The rule file of a stored run: the path recorded when it started,
     * else (a run cut off before that) the allowed rule file with the name
     * the engine stored. With $allowed null (CLI) only the recorded path.
     */
    private static function exportStoredRules( expMcpDatasetRun $run, $allowed )
    {
        $entry = self::exportReadJson( $run->path( self::EXPORT_ENTRY_FILE ) );
        if ( is_array( $entry ) && isset( $entry['rules'] ) && is_string( $entry['rules'] ) && $entry['rules'] !== '' )
        {
            return $entry['rules'];
        }
        if ( is_array( $allowed ) )
        {
            $name = (string)$run->param( 'rule_file', '' );
            foreach ( $allowed as $path )
            {
                if ( $name !== '' && basename( (string)$path ) === $name )
                {
                    return (string)$path;
                }
            }
        }

        return null;
    }

    private static function exportWriteEntry( expMcpDatasetRun $run, array $entry )
    {
        $file = $run->path( self::EXPORT_ENTRY_FILE );
        $json = json_encode( $entry + array( 'created' => gmdate( 'c' ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        if ( $json !== false && @file_put_contents( $file, $json . "\n" ) !== false )
        {
            @chmod( $file, 0640 );
        }
    }

    /**
     * The report of a run: report.json once it ended, else the state the
     * engine keeps between slices; null before the first slice saved one.
     */
    private static function exportReadReport( expMcpDatasetRun $run )
    {
        $report = self::exportReadJson( $run->path( 'report.json' ) );
        if ( !is_array( $report ) )
        {
            $report = self::exportReadJson( $run->path( 'report-state.json' ) );
        }

        return is_array( $report ) ? $report : null;
    }

    /**
     * Sizes of the report lists, as expMcpDatasetReport::summary() gives them.
     */
    private static function exportSummary( ?array $report, array $counts )
    {
        $summary = array( 'counts' => $counts );
        foreach ( array( 'warnings', 'clear_text_attributes', 'cut_relations', 'rejected_values', 'leak_findings' ) as $list )
        {
            $summary[$list] = count( (array)( $report[$list] ?? array() ) ) + (int)( $report['truncated'][$list] ?? 0 );
        }

        return $summary;
    }

    /**
     * The package of a run from its package.json, with "available" telling
     * whether the file still exists inside $packageDir.
     */
    private static function exportPackageInfo( expMcpDatasetRun $run, $packageDir )
    {
        $package = self::exportReadJson( $run->path( 'package.json' ) );
        if ( !is_array( $package ) || !isset( $package['path'] ) )
        {
            return null;
        }
        $path      = (string)$package['path'];
        $available = false;
        $real      = realpath( $path );
        $base      = $packageDir === null ? false : realpath( (string)$packageDir );
        if ( $real !== false && $base !== false && str_starts_with( $real, $base . '/' ) && is_file( $real ) )
        {
            $available = true;
            $path      = $real;
        }

        return array(
            'file'      => basename( $path ),
            'path'      => $path,
            'bytes'     => (int)( $package['bytes'] ?? 0 ),
            'sha256'    => (string)( $package['sha256'] ?? '' ),
            'entries'   => (int)( $package['entries'] ?? 0 ),
            'available' => $available,
        );
    }

    private static function exportReadJson( $path )
    {
        if ( !is_file( $path ) )
        {
            return null;
        }
        $data = json_decode( (string)file_get_contents( $path ), true );

        return is_array( $data ) ? $data : null;
    }

    // ── exp_dataset_inspect ──────────────────────────────────────────────────

    public static function inspectDescription()
    {
        return 'Inspects a dataset package (ZIP) without importing it. Without "file", lists the packages in '
             . '[Dataset] PackageDir (default <VarDir>/expmcp/dataset/packages). With "file" (a name inside that '
             . 'directory; ".." and paths outside it are refused) the package is verified (manifest, sha256 of '
             . 'every entry, size caps) and the answer carries the manifest, counts per kind (objects, nodes, '
             . 'classes, sections, languages, states, roles), the datatypes it needs, the summary of the export '
             . 'report and a fresh leak scan (masked findings only). With "preflight" (default true) it also '
             . 'checks this installation as an import target for "mode" (preserve keeps the ids, remap lets the '
             . 'target allocate them): id and remote id collisions, language id/locale mismatches, missing '
             . 'datatypes, whether the target holds content beyond the kernel defaults, active workflow '
             . 'triggers and free disk space. Reads only; the extracted copy is removed afterwards.';
    }

    public static function inspectInputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'file'      => array( 'type' => 'string',
                                      'description' => 'Package file name inside [Dataset] PackageDir, e.g. "demo-20261012.zip". Omit to list the packages.' ),
                'preflight' => array( 'type' => 'boolean', 'default' => true,
                                      'description' => 'Also check this installation as import target. Default true.' ),
                'mode'      => array( 'type' => 'string', 'enum' => self::MODES, 'default' => 'preserve',
                                      'description' => 'Import mode the preflight checks for. Default preserve.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function runInspect( $file = null, $preflight = null, $mode = null )
    {
        return $this->guard( function () use ( $file, $preflight, $mode ) {
            $packageDir = $this->packageDir();
            if ( $file === null || trim( (string)$file ) === '' )
            {
                return $this->listPackages( $packageDir );
            }

            $mode = ( $mode === null || $mode === '' ) ? 'preserve' : (string)$mode;
            if ( !in_array( $mode, self::MODES, true ) )
            {
                return array( 'error' => "Unknown mode '{$mode}'.", 'available' => self::MODES );
            }

            $path = $this->packagePath( $packageDir, (string)$file );
            if ( $path === null )
            {
                return array(
                    'error' => sprintf( "'%s' is not a package file inside the package directory %s.",
                                        (string)$file, $this->relativePath( $packageDir ) ),
                    'hint'  => 'Name a file inside [Dataset] PackageDir; call without "file" to list them.',
                );
            }

            return $this->inspectPackage( $path, $packageDir, $preflight === null ? true : (bool)$preflight, $mode );
        } );
    }

    // ── exp_dataset_import ───────────────────────────────────────────────────

    public static function importDescription()
    {
        $steps = array();
        foreach ( self::STEPS as $number => $label )
        {
            $steps[] = "{$number} {$label}";
        }

        return 'Imports a dataset package into this installation. WRITES TO THE CMS: creates languages, sections, '
             . 'states, classes, content, roles, policies and test users. Refused unless the write gate is open, '
             . '[Dataset] AllowImport=true and the write account holds the policy */*; step 5 (roles and '
             . 'policies) additionally needs [Security] AllowRoleWrite=true. Refused as well when the preflight '
             . '(see exp_dataset_inspect) reports an error. "file" is a package inside [Dataset] PackageDir. '
             . '"mode": preserve keeps the ids of the package (the target must be an otherwise empty '
             . 'installation), remap lets the target allocate ids and returns the mapping plus a proposal for '
             . 'INI overrides whose node ids changed (returned as text, never written). "dry_run" (default true) '
             . 'checks and counts per step only, and lists the records of the target the import would update; a real '
             . 'run needs "confirm_objects" equal to the object count and "confirm_package" equal to the package_sha256 '
             . 'of the dry run. "steps" limits the run to some of: ' . implode( ', ', $steps ) . '. "skip_existing" '
             . 'leaves records that already exist (same remote id) alone (default: true in remap, false in preserve). '
             . 'The package is treated as untrusted: user accounts, datatypes that write settings or accounts, '
             . 'script files, */* policies and role assignments outside the package are refused. "rules" names a rule file of '
             . '[Dataset] RuleFiles[] for the [Import] options (test users, tables to empty); without it the rule '
             . 'file the package was made with is used when it is listed there. Runs in time slices: the answer '
             . 'carries a "run_id"; call again with only "run_id" until "done" is true. For large sets use '
             . 'bin/php/dataset_import.php instead.';
    }

    public static function importInputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'file'            => array( 'type' => 'string',
                                            'description' => 'Package file name inside [Dataset] PackageDir.' ),
                'mode'            => array( 'type' => 'string', 'enum' => self::MODES,
                                            'description' => 'preserve: keep the package ids; remap: allocate new ids. Default: the mode the package recommends (rule file [Dataset] Mode, in the manifest), else preserve. The answer names the mode used and where it came from.' ),
                'dry_run'         => array( 'type' => 'boolean', 'default' => true,
                                            'description' => 'Check and count only; write nothing. Default true.' ),
                'steps'           => array( 'type' => 'array', 'items' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 8 ),
                                            'description' => 'Run only these steps (1-8). Default: all.' ),
                'skip_existing'   => array( 'type' => 'boolean',
                                            'description' => 'Leave records whose remote id already exists unchanged. Default: true in remap mode, false in preserve mode (the dry run lists what would be updated).' ),
                'confirm_objects' => array( 'type' => 'integer',
                                            'description' => 'A real run: the number of objects the dry run reported.' ),
                'confirm_package' => array( 'type' => 'string', 'pattern' => '^[0-9a-fA-F]{64}$',
                                            'description' => 'A real run: the package_sha256 the dry run reported (binds the confirmation to that package).' ),
                'run_id'          => array( 'type' => 'string', 'pattern' => '^[0-9a-f]{16}$',
                                            'description' => 'Continue the run with this id; the other arguments are then taken from the run.' ),
                'rules'           => array( 'type' => 'string',
                                            'description' => 'Rule file for the [Import] options, as listed in [Dataset] RuleFiles[] (path or file name). Default: the rule file the package names, when it is listed.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function runImport( $file = null, $mode = null, $dry_run = null, $steps = null, $skip_existing = null,
                               $confirm_objects = null, $run_id = null, $rules = null, $confirm_package = null )
    {
        return $this->guard( function () use ( $file, $mode, $dry_run, $steps, $skip_existing, $confirm_objects, $run_id, $rules, $confirm_package ) {
            $continuing = $run_id !== null && $run_id !== '';
            try
            {
                $this->assertWritable( 'import' );

                // A continued run is gated with the steps it was started with.
                $gateSteps = $steps;
                if ( $continuing )
                {
                    $stored = expMcpDatasetRun::open( $this->importBaseDir(), (string)$run_id );
                    if ( $stored->kind() !== 'import' )
                    {
                        return array( 'action' => 'import', 'performed' => false,
                                      'error' => "Run '{$run_id}' is not an import run." );
                    }
                    $gateSteps = $stored->param( 'steps', $steps );
                }
                $refusal = $this->importRefusal( $gateSteps );
            }
            catch ( RuntimeException $e )
            {
                return array( 'action' => 'import', 'performed' => false, 'error' => $e->getMessage() );
            }
            if ( $refusal !== null )
            {
                return $refusal;
            }

            $request = array(
                'file'            => $file === null || $file === '' ? null : (string)$file,
                'package'         => null,
                'mode'            => $mode === null || $mode === '' ? null : (string)$mode,
                'dry_run'         => $dry_run === null ? null : (bool)$dry_run,
                'steps'           => $steps === null || $steps === array() ? null : $steps,
                'skip_existing'   => $skip_existing === null ? null : (bool)$skip_existing,
                'confirm_objects' => $confirm_objects === null ? null : (int)$confirm_objects,
                'confirm_package' => $confirm_package === null || $confirm_package === '' ? null : (string)$confirm_package,
                'run_id'          => $continuing ? (string)$run_id : null,
                'rules'           => null,
            );

            if ( $rules !== null && trim( (string)$rules ) !== '' )
            {
                $request['rules'] = $this->ruleFile( (string)$rules );
                if ( $request['rules'] === null )
                {
                    return array( 'action' => 'import', 'performed' => false,
                                  'error' => sprintf( "The rule file '%s' is not listed in [Dataset] RuleFiles[].", (string)$rules ),
                                  'available' => $this->ruleFiles() );
                }
            }

            if ( !$continuing )
            {
                if ( $request['file'] === null )
                {
                    return array( 'action' => 'import', 'performed' => false,
                                  'error' => 'Name a package in "file", or continue a run with "run_id".',
                                  'hint'  => 'exp_dataset_inspect without arguments lists the packages.' );
                }
                $packageDir = $this->packageDir();
                $request['package'] = $this->packagePath( $packageDir, $request['file'] );
                if ( $request['package'] === null )
                {
                    return array(
                        'action'    => 'import',
                        'performed' => false,
                        'error'     => sprintf( "'%s' is not a package file inside the package directory %s.",
                                                $request['file'], $this->relativePath( $packageDir ) ),
                        'hint'      => 'exp_dataset_inspect without arguments lists the packages.',
                    );
                }
                $request['file'] = basename( $request['package'] );
            }
            elseif ( $request['file'] !== null )
            {
                $request['file'] = basename( $request['file'] );
            }

            $answer = self::importExecute( $request, $this->importEnvironment() );
            if ( isset( $answer['result_file'] ) )
            {
                $answer['result_file'] = $this->relativePath( $answer['result_file'] );
            }

            return $answer;
        } );
    }

    // ── gates ────────────────────────────────────────────────────────────────

    /**
     * Why an export may not run, or null when every gate is open.
     *
     * @return array|null
     */
    protected function exportRefusal( $rules, $runId )
    {
        if ( $this->runAsCurrentUser )
        {
            return array( 'performed' => false, 'error' => 'The dataset export is not available through the in-process bridge.' );
        }
        if ( !expMcpSettings::flag( $this->ini, 'Dataset', 'AllowExport', false ) )
        {
            return array(
                'performed' => false,
                'error'     => 'Dataset export is off: [Dataset] AllowExport is not true in expmcp.ini.',
                'hint'      => 'The export reads the whole selection of content; it is switched on per installation, see doc/dataset.md.',
            );
        }

        $denied = $this->exportPolicyRefusal();
        if ( $denied !== null )
        {
            return $denied;
        }

        if ( $runId === null || $runId === '' )
        {
            if ( $rules === null || trim( (string)$rules ) === '' )
            {
                return array( 'performed' => false, 'error' => 'Name a rule file in "rules", or continue a run with "run_id".',
                              'available' => $this->ruleFiles() );
            }
            if ( $this->ruleFile( (string)$rules ) === null )
            {
                return array( 'performed' => false, 'error' => sprintf( "The rule file '%s' is not listed in [Dataset] RuleFiles[].", (string)$rules ),
                              'available' => $this->ruleFiles() );
            }
        }

        return null;
    }

    /**
     * The policy mcp/dataset_export of the account the export runs as: the
     * write account when the write gate is open, otherwise the read
     * identity ([Services] ServiceUserLogin, else the anonymous user).
     *
     * @return array|null the refusal, or null when the policy is held
     */
    protected function exportPolicyRefusal()
    {
        if ( $this->writeGuard instanceof expMcpWriteGuard )
        {
            try
            {
                $this->writeGuard->assertPolicy( 'mcp', 'dataset_export' );
            }
            catch ( RuntimeException $e )
            {
                return array( 'performed' => false, 'error' => $e->getMessage() );
            }

            return null;
        }

        $login  = expMcpIdentity::serviceLogin( $this->ini );
        $access = expMcpIdentity::runAs( $login, static function ( eZUser $user ) {
            return $user->hasAccessTo( 'mcp', 'dataset_export' );
        } );
        if ( !isset( $access['accessWord'] ) || $access['accessWord'] === 'no' )
        {
            return array(
                'performed' => false,
                'error'     => sprintf( "The account '%s' has no 'mcp/dataset_export' policy.", $login === '' ? '(anonymous)' : $login ),
                'hint'      => 'Grant mcp/dataset_export to the account in [Services] ServiceUserLogin, or open the write gate.',
            );
        }

        return null;
    }

    /**
     * Why an import may not run (beyond the write gate), or null.
     *
     * @param int[]|null $steps
     * @return array|null
     */
    protected function importRefusal( $steps )
    {
        if ( !expMcpSettings::flag( $this->ini, 'Dataset', 'AllowImport', false ) )
        {
            return array(
                'action'    => 'import',
                'performed' => false,
                'error'     => 'Dataset import is off: [Dataset] AllowImport is not true in expmcp.ini.',
                'hint'      => 'An import creates content, classes, roles and accounts; it is switched on per installation, see doc/dataset.md.',
            );
        }

        $selected = self::selectedSteps( $steps );
        if ( is_string( $selected ) )
        {
            return array( 'action' => 'import', 'performed' => false, 'error' => $selected, 'available' => self::STEPS );
        }
        if ( in_array( self::ROLE_STEP, $selected, true ) && !expMcpSettings::flag( $this->ini, 'Security', 'AllowRoleWrite', false ) )
        {
            return array(
                'action'    => 'import',
                'performed' => false,
                'error'     => 'Step 5 creates roles and policies, and role changes are off: [Security] AllowRoleWrite is not true in expmcp.ini.',
                'hint'      => 'Leave step 5 out ("steps") or switch AllowRoleWrite on, see doc/security.md.',
            );
        }

        $user   = $this->writeGuard->user();
        $access = $user instanceof eZUser ? $user->accessArray() : array();
        if ( !isset( $access['*']['*'] ) )
        {
            return array(
                'action'    => 'import',
                'performed' => false,
                'error'     => sprintf( "The write account '%s' does not hold the policy */*; the import creates roles and policies, "
                                      . 'so only a write account with full access may run it.', $this->writeGuard->login() ),
            );
        }

        return null;
    }

    /**
     * @param mixed $steps null for all
     * @return int[]|string the steps in ascending order, or why they are invalid
     */
    protected static function selectedSteps( $steps )
    {
        if ( $steps === null || $steps === array() )
        {
            return array_keys( self::STEPS );
        }
        if ( !is_array( $steps ) )
        {
            return '"steps" is a list of step numbers (1-8).';
        }

        $selected = array();
        foreach ( $steps as $step )
        {
            if ( !is_int( $step ) && !( is_string( $step ) && ctype_digit( $step ) ) )
            {
                return '"steps" is a list of step numbers (1-8).';
            }
            $step = (int)$step;
            if ( !isset( self::STEPS[$step] ) )
            {
                return "There is no step {$step}; the steps are 1 to 8.";
            }
            $selected[$step] = $step;
        }
        ksort( $selected );

        return array_values( $selected );
    }

    // ── import run ───────────────────────────────────────────────────────────
    //
    // exp_dataset_import and bin/php/dataset_import.php share importExecute():
    // a run directory per import (expMcpDatasetRun) holds the extracted
    // package, the rule file it uses, the importer's state between time
    // slices and the final answer. The engine (expMcpDatasetImporter) does the
    // writing; this only books the run, checks the confirmation and shapes the
    // answer.

    /** Lists in an answer are cut at this length; the run directory keeps them whole. */
    const IMPORT_LIST_LIMIT = 200;

    /** Warnings and rejected values kept in the run state at most. */
    const IMPORT_STATE_LIMIT = 5000;

    /**
     * The parent directory of the import runs (<VarDir>/expmcp/dataset).
     */
    protected function importBaseDir()
    {
        return expMcpDatasetRun::defaultBaseDir();
    }

    /**
     * What importExecute() needs from this server: run directory, account,
     * time slice, audit, the rule files a package may name.
     *
     * @return array
     */
    protected function importEnvironment()
    {
        return array(
            'base_dir'          => $this->importBaseDir(),
            'entry'             => 'mcp',
            'actor'             => $this->writeGuard->login(),
            'user_id'           => $this->writeGuard->userId(),
            'siteaccess'        => (string)$this->siteAccess,
            'budget'            => max( 1, (int)expMcpSettings::value( $this->ini, 'Dataset', 'ToolSliceSeconds', 25 ) ),
            'max_objects'       => max( 0, (int)expMcpSettings::value( $this->ini, 'Dataset', 'ToolMaxObjects', 500 ) ),
            'write_account_all' => true, // importRefusal() has checked */* already
            'rule_files'        => $this->importRuleFilePaths(),
            'audit'             => new expMcpDatasetAudit( $this->logger ),
            'target_key'        => null, // importExecute(): the database of this process
            'protected_identity' => $this->importIdentity(),
        );
    }

    /**
     * The write account and the groups it takes its roles from (step 5
     * never changes a role they hold); the account alone when its groups
     * cannot be read.
     *
     * @return int[]
     */
    protected function importIdentity()
    {
        try
        {
            return $this->writeGuard->ownIdentity();
        }
        catch ( Throwable $e )
        {
            return array( (int)$this->writeGuard->userId() );
        }
    }

    /**
     * [Dataset] RuleFiles[] as absolute paths.
     *
     * @return string[]
     */
    protected function importRuleFilePaths()
    {
        $paths = array();
        foreach ( $this->ruleFiles() as $configured )
        {
            $paths[] = str_starts_with( $configured, '/' ) ? $configured : $this->rootDir() . '/' . ltrim( $configured, '/' );
        }

        return $paths;
    }

    /**
     * The database the import writes to, as the key of the target lock: two
     * runs on the same database never write at the same time.
     */
    public static function importTargetKey()
    {
        if ( !class_exists( 'eZDB' ) )
        {
            return '';
        }
        $db = eZDB::instance();

        return 'db:' . (string)$db->databaseName() . ':' . (string)( $db->DB ?? '' ) . '@' . (string)( $db->Server ?? '' );
    }

    /**
     * Starts or continues an import run. Shared by exp_dataset_import and
     * bin/php/dataset_import.php; the caller has checked its gates.
     *
     * A new run (no run_id) extracts the package into its run directory.
     * A dry run (the default) answers the preflight and the counts per step
     * and removes the run again; it writes nothing to the CMS. A real run
     * needs confirm_objects equal to the package's object count and runs the
     * importer within $env['budget'] seconds; until it is done the answer
     * carries the run_id to continue with. A continued run takes every
     * parameter from the stored run and refuses a call that passes a
     * different one. A finished run answers its stored result again.
     *
     * @param array $request file (name shown in answers), package (absolute path of the ZIP; new runs only),
     *                       mode, dry_run, steps, skip_existing (null: true in remap, false in preserve),
     *                       confirm_objects, confirm_package (the package sha256 of the dry run), run_id,
     *                       rules (absolute path of a rule file, or null)
     * @param array $env base_dir, entry (mcp|cli), actor (login), user_id, siteaccess, budget (seconds, null:
     *                   no limit), max_objects (above it a dry run recommends the CLI; 0: never),
     *                   write_account_all (bool|null), rule_files (absolute paths the package's rule file is
     *                   looked up in), audit, target_key (null: the database of this process), probe, db,
     *                   clock, configure (callable receiving the importer and its context before it runs),
     *                   protected_identity (int[]: the importing account and its groups; step 5 leaves their roles alone)
     * @return array the answer; a refused or failed run is an answer with "error", never an exception
     */
    public static function importExecute( array $request, array $env )
    {
        $request += array( 'file' => null, 'package' => null, 'mode' => null, 'dry_run' => null, 'steps' => null,
                           'skip_existing' => null, 'confirm_objects' => null, 'confirm_package' => null, 'run_id' => null,
                           'rules' => null );
        $env += array( 'base_dir' => null, 'entry' => 'cli', 'actor' => '', 'user_id' => 14, 'siteaccess' => '',
                       'budget' => null, 'max_objects' => 0, 'write_account_all' => null, 'rule_files' => array(),
                       'audit' => null, 'target_key' => null, 'probe' => null, 'db' => null, 'clock' => null,
                       'configure' => null, 'protected_identity' => array() );
        try
        {
            if ( $env['base_dir'] === null )
            {
                $env['base_dir'] = expMcpDatasetRun::defaultBaseDir();
            }
            if ( $env['target_key'] === null )
            {
                $env['target_key'] = self::importTargetKey();
            }

            return $request['run_id'] !== null ? self::importContinue( $request, $env ) : self::importStart( $request, $env );
        }
        catch ( RuntimeException | InvalidArgumentException $e )
        {
            return array( 'action' => 'import', 'performed' => false, 'error' => $e->getMessage() );
        }
        catch ( Throwable $e )
        {
            // Anything else (a TypeError on a hostile package, a database
            // exception): roll back what is open and answer, never crash.
            $rolledBack = false;
            if ( class_exists( 'eZDB' ) && eZDB::hasInstance() )
            {
                $rolledBack = expMcpDatasetImportGuard::rollbackTo( eZDB::instance(), 0 );
            }
            return array( 'action' => 'import', 'performed' => false,
                          'error' => 'The import stopped with an internal error: ' . substr( $e->getMessage(), 0, 300 ),
                          'rolled_back' => $rolledBack );
        }
    }

    private static function importStart( array $request, array $env )
    {
        // Without a mode in the call the package's recommendation (the rule file's [Dataset] Mode,
        // written to the manifest) is used once the package is open; preserve if it has none.
        $mode = $request['mode'] === null ? 'preserve' : (string)$request['mode'];
        if ( !in_array( $mode, self::MODES, true ) )
        {
            return array( 'action' => 'import', 'performed' => false, 'error' => "Unknown mode '{$mode}'.", 'available' => self::MODES );
        }
        $steps   = expMcpDatasetImporter::normalizeSteps( $request['steps'] );
        $dryRun  = $request['dry_run'] === null ? true : (bool)$request['dry_run'];
        $package = (string)$request['package'];
        if ( $package === '' || !is_file( $package ) || !is_readable( $package ) )
        {
            return array( 'action' => 'import', 'performed' => false, 'error' => 'The package file was not found or is not readable.' );
        }
        $sha256 = (string)hash_file( 'sha256', $package );
        $file   = $request['file'] !== null ? basename( (string)$request['file'] ) : basename( $package );

        $run = expMcpDatasetRun::create( $env['base_dir'], 'import', array(
            'file' => $file, 'package_sha256' => $sha256, 'mode' => $mode, 'steps' => $steps,
            'skip_existing' => $request['skip_existing'] === null ? null : (bool)$request['skip_existing'], 'dry_run' => $dryRun,
            'entry' => (string)$env['entry'], 'siteaccess' => (string)$env['siteaccess'],
        ) );
        $keep = false;
        try
        {
            $run->lock( $env['target_key'] );
            $reader = expMcpDatasetPackageReader::open( $package, $run->path( 'package' ) );
            $modeSource = 'request';
            if ( $request['mode'] === null )
            {
                $recommended = $reader->manifest()['mode'] ?? null;
                if ( is_string( $recommended ) && in_array( $recommended, self::MODES, true ) )
                {
                    $mode       = $recommended;
                    $modeSource = 'manifest';
                }
                else
                {
                    $modeSource = 'default';
                }
                $run->setParam( 'mode', $mode );
            }
            // Remap matches records by remote id or identifier: by default
            // what matched is left alone. Preserve updates what it matched
            // (the dry run lists it) unless skip_existing is set.
            $skipExisting = $request['skip_existing'] === null ? ( $mode === 'remap' ) : (bool)$request['skip_existing'];
            $run->setParam( 'skip_existing', $skipExisting );
            $run->setParam( 'mode_source', $modeSource );
            // The package was verified in full by open(); later slices compare the manifest only.
            $run->setCursor( 'verified_manifest', $reader->manifestChecksum() );
            $run->save();
            list( $rules, $rulesInfo, $notes ) = self::importRules( $request['rules'], $reader->manifest(), (array)$env['rule_files'] );
            $inventory = $reader->inventory();
            $objects   = count( $inventory['objects'] );
            $values    = $rules !== null ? $rules->values() : array();

            $auditDetails = array(
                'package' => $file, 'package_sha256' => $sha256, 'mode' => $mode, 'steps' => $steps,
                'rule_file' => $rulesInfo['name'], 'rule_checksum' => $rulesInfo['checksum'], 'entry' => (string)$env['entry'],
                'actor' => (string)$env['actor'], 'siteaccess' => (string)$env['siteaccess'], 'run_id' => $run->runId(),
            );

            if ( $dryRun )
            {
                // The same preflight the real run makes first: the full check when the
                // run writes content, the package checks alone otherwise.
                $preflight = self::importPreflight( $inventory, $mode, $env, (int)filesize( $package ), $steps, $values );
                $planned   = self::importPlannedCounts( $reader, $inventory, $values, $steps );
                $ready     = $preflight['ok'];
                $answer    = array(
                    'action'         => 'import',
                    'dry_run'        => true,
                    'performed'      => false,
                    'file'           => $file,
                    'package_sha256' => $sha256,
                    'mode'           => $mode,
                    'mode_source'    => self::importModeSource( $modeSource ),
                    'skip_existing'  => $skipExisting,
                    'steps'          => $steps,
                    'objects'        => $objects,
                    'planned'        => $planned,
                    'existing'       => self::importExistingSummary( $preflight, $skipExisting, $mode ),
                    'preflight'      => self::importPreflightSummary( $preflight ),
                    'rules'          => self::importRulesAnswer( $rulesInfo ),
                    'warnings'       => $notes,
                    'ready'          => $ready,
                    'next'           => $ready
                        ? sprintf( 'Import with dry_run=false, confirm_objects=%d and confirm_package=%s (the object count and checksum of this package).',
                                   $objects, $sha256 )
                        : 'The preflight refuses this import; see preflight.errors.',
                );
                if ( (int)$env['max_objects'] > 0 && $objects > (int)$env['max_objects'] )
                {
                    $answer['recommendation'] = sprintf(
                        'The package holds %d objects, more than [Dataset] ToolMaxObjects (%d). Import it with '
                        . 'php extension/expmcp/bin/php/dataset_import.php -s %s --file=<path of the package> instead; '
                        . 'it runs in one process.', $objects, (int)$env['max_objects'],
                        $env['siteaccess'] !== '' ? $env['siteaccess'] : '<siteaccess>' );
                }
                self::importAudit( $env, $auditDetails + array( 'result' => 'dry-run', 'dry_run' => true,
                                                               'counts' => array( 'objects' => $objects ) ) );

                return $answer;
            }

            $confirmPackage = $request['confirm_package'] === null ? '' : strtolower( trim( (string)$request['confirm_package'] ) );
            if ( $request['confirm_objects'] === null || (int)$request['confirm_objects'] !== $objects
                 || $confirmPackage === '' || !hash_equals( $sha256, $confirmPackage ) )
            {
                self::importAudit( $env, $auditDetails + array( 'result' => 'refused', 'dry_run' => false,
                                                               'counts' => array( 'objects' => $objects ) ) );

                if ( $request['confirm_objects'] === null )
                {
                    $error = sprintf( 'A real import needs confirm_objects: the package holds %d objects.', $objects );
                }
                elseif ( (int)$request['confirm_objects'] !== $objects )
                {
                    $error = sprintf( 'confirm_objects is %d, but the package holds %d objects; nothing was imported.',
                                      (int)$request['confirm_objects'], $objects );
                }
                elseif ( $confirmPackage === '' )
                {
                    $error = 'A real import needs confirm_package: the package_sha256 of the dry run.';
                }
                else
                {
                    $error = 'confirm_package is not the checksum of this package (another file than the dry run checked); nothing was imported.';
                }

                return array(
                    'action'          => 'import',
                    'performed'       => false,
                    'error'           => $error,
                    'objects'         => $objects,
                    'package_sha256'  => $sha256,
                    'confirm_objects' => $request['confirm_objects'],
                    'hint'            => 'Run the dry run first and pass its object count as confirm_objects and its package_sha256 as confirm_package.',
                );
            }

            $run->setCursor( 'rules', $rulesInfo );
            $run->setCursor( 'objects', $objects );
            $run->setCursor( 'report', array( 'counts' => array(), 'warnings' => $notes, 'rejected' => array() ) );
            $run->setPhase( 'import' );
            $keep = true;

            return self::importSlice( $run, $reader, $rules, $rulesInfo, $env );
        }
        finally
        {
            if ( $keep )
            {
                $run->unlock();
            }
            else
            {
                $run->delete();
            }
        }
    }

    /**
     * What the run would change in records the target holds already: the
     * matched (same id and key, preserve) and found (same key, remap)
     * records per kind, and whether they are updated or left alone.
     *
     * @return array|null
     */
    private static function importExistingSummary( $preflight, $skipExisting, $mode )
    {
        if ( !is_array( $preflight ) )
        {
            return null;
        }
        $kinds = array();
        foreach ( isset( $preflight['existing'] ) ? (array)$preflight['existing'] : array() as $kind => $ids )
        {
            $ids = array_values( array_map( 'intval', (array)$ids ) );
            if ( $ids )
            {
                $kinds[$kind] = array( 'count' => count( $ids ), 'ids' => array_slice( $ids, 0, 50 ) );
            }
        }
        if ( !$kinds )
        {
            return array( 'count' => 0, 'action' => 'none', 'kinds' => array() );
        }
        $total = array_sum( array_column( $kinds, 'count' ) );

        return array(
            'count'   => $total,
            'action'  => $skipExisting ? 'left alone' : 'updated',
            'kinds'   => $kinds,
            'message' => $skipExisting
                ? sprintf( '%d records of the package exist in the target already; they are left alone (skip_existing).', $total )
                : sprintf( '%d records of the package exist in the target already (%s); the import UPDATES them: their fields, '
                           . 'attribute values, policies of matched roles. Pass skip_existing=true to leave them alone.',
                           $total, $mode === 'preserve' ? 'same id and remote id or identifier' : 'same remote id or identifier' ),
        );
    }

    /** Where the mode of an import came from, in words. */
    private static function importModeSource( $source )
    {
        switch ( $source )
        {
            case 'manifest':
                return 'manifest: the package recommends this mode (rule file [Dataset] Mode); pass mode to override';
            case 'default':
                return 'default: the package recommends no mode';
            default:
                return 'request: given in the call';
        }
    }

    private static function importContinue( array $request, array $env )
    {
        // Lock first, then read the run: a state read before the lock could
        // be the one another process is just replacing.
        $holder = expMcpDatasetRun::open( $env['base_dir'], (string)$request['run_id'] );
        if ( $holder->kind() !== 'import' )
        {
            return array( 'action' => 'import', 'performed' => false, 'error' => "Run '{$holder->runId()}' is not an import run." );
        }
        $holder->lock( $env['target_key'] );
        try
        {
            $run = expMcpDatasetRun::open( $env['base_dir'], (string)$request['run_id'] );

            $mismatch = self::importMismatch( $run, $request );
            if ( $mismatch !== array() )
            {
                return array(
                    'action'    => 'import',
                    'performed' => false,
                    'run_id'    => $run->runId(),
                    'error'     => 'This call passes arguments that differ from the stored run: ' . implode( ', ', array_keys( $mismatch ) ) . '.',
                    'mismatch'  => $mismatch,
                    'hint'      => 'Continue with only "run_id", or start a new run without it.',
                );
            }

            if ( $run->isDone() )
            {
                $stored = is_file( $run->path( 'result.json' ) )
                    ? json_decode( (string)file_get_contents( $run->path( 'result.json' ) ), true ) : null;
                if ( !is_array( $stored ) )
                {
                    return array( 'action' => 'import', 'performed' => false, 'run_id' => $run->runId(),
                                  'error' => 'The run is finished, but its result is not readable.' );
                }
                $stored['repeated'] = true;

                return $stored;
            }

            // The full verification ran when the run started; a slice checks
            // that the manifest it verified is still the one on disk.
            $verified = (string)$run->cursor( 'verified_manifest' );
            $reader   = expMcpDatasetPackageReader::fromDirectory( $run->path( 'package' ), $verified === '' );
            if ( $verified !== '' && !hash_equals( $verified, $reader->manifestChecksum() ) )
            {
                throw new RuntimeException( 'The extracted package of this run changed since it was verified; start a new run.' );
            }
            $rulesInfo = (array)$run->cursor( 'rules' );
            $rules     = null;
            if ( !empty( $rulesInfo['path'] ) )
            {
                $rules = expMcpDatasetRuleFile::fromFile( (string)$rulesInfo['path'] );
                $rules->assertValid();
                if ( $rules->checksum() !== (string)$rulesInfo['checksum'] )
                {
                    throw new RuntimeException( 'The rule file changed since the run started; start a new run.' );
                }
            }

            return self::importSlice( $run, $reader, $rules, $rulesInfo, $env );
        }
        finally
        {
            $holder->unlock();
        }
    }

    /**
     * Arguments of a continuing call that differ from the stored run.
     *
     * @return array name => array( 'run' => stored, 'call' => passed )
     */
    private static function importMismatch( expMcpDatasetRun $run, array $request )
    {
        $mismatch = array();
        if ( $request['file'] !== null && basename( (string)$request['file'] ) !== (string)$run->param( 'file' ) )
        {
            $mismatch['file'] = array( 'run' => $run->param( 'file' ), 'call' => basename( (string)$request['file'] ) );
        }
        if ( $request['mode'] !== null && (string)$request['mode'] !== (string)$run->param( 'mode' ) )
        {
            $mismatch['mode'] = array( 'run' => $run->param( 'mode' ), 'call' => (string)$request['mode'] );
        }
        if ( $request['steps'] !== null )
        {
            $steps = expMcpDatasetImporter::normalizeSteps( $request['steps'] );
            if ( $steps !== array_map( 'intval', (array)$run->param( 'steps' ) ) )
            {
                $mismatch['steps'] = array( 'run' => $run->param( 'steps' ), 'call' => $steps );
            }
        }
        if ( $request['skip_existing'] !== null && (bool)$request['skip_existing'] !== (bool)$run->param( 'skip_existing' ) )
        {
            $mismatch['skip_existing'] = array( 'run' => (bool)$run->param( 'skip_existing' ), 'call' => (bool)$request['skip_existing'] );
        }
        if ( $request['dry_run'] !== null && (bool)$request['dry_run'] !== (bool)$run->param( 'dry_run' ) )
        {
            $mismatch['dry_run'] = array( 'run' => (bool)$run->param( 'dry_run' ), 'call' => (bool)$request['dry_run'] );
        }
        if ( $request['confirm_objects'] !== null && (int)$request['confirm_objects'] !== (int)$run->cursor( 'objects' ) )
        {
            $mismatch['confirm_objects'] = array( 'run' => (int)$run->cursor( 'objects' ), 'call' => (int)$request['confirm_objects'] );
        }
        if ( isset( $request['confirm_package'] ) && $request['confirm_package'] !== null
             && strtolower( (string)$request['confirm_package'] ) !== (string)$run->param( 'package_sha256' ) )
        {
            $mismatch['confirm_package'] = array( 'run' => (string)$run->param( 'package_sha256' ), 'call' => (string)$request['confirm_package'] );
        }
        if ( $request['rules'] !== null )
        {
            $stored = (array)$run->cursor( 'rules' );
            if ( (string)( $stored['path'] ?? '' ) !== (string)$request['rules'] )
            {
                $mismatch['rules'] = array( 'run' => (string)( $stored['name'] ?? '' ), 'call' => basename( (string)$request['rules'] ) );
            }
        }

        return $mismatch;
    }

    /**
     * One slice of a real run: builds context and importer from the stored
     * run, runs it within the budget, keeps its state and answers.
     */
    private static function importSlice( expMcpDatasetRun $run, $reader, $rules, array $rulesInfo, array $env )
    {
        $mode   = (string)$run->param( 'mode' );
        $steps  = array_map( 'intval', (array)$run->param( 'steps' ) );
        $values = $rules !== null ? $rules->values() : array();
        $import = isset( $values['import'] ) && is_array( $values['import'] ) ? $values['import'] : array();

        $notes   = array();
        $ownerId = self::importOwnerId( $reader->manifest(), (int)$env['user_id'], $notes );

        $allocator = new expMcpDatasetIdAllocator( $mode, $env['db'] );
        $context   = new expMcpDatasetImportContext( $mode, $allocator, array(
            'OwnerId'          => $ownerId,
            'DisableWorkflows' => isset( $import['disable_workflows'] ) ? (bool)$import['disable_workflows'] : true,
            'RunEditHandlers'  => isset( $import['run_edit_handlers'] ) ? (bool)$import['run_edit_handlers'] : false,
            'SkipExisting'     => (bool)$run->param( 'skip_existing', false ),
            'TestUsers'        => isset( $import['test_user'] ) ? (array)$import['test_user'] : array(),
            'ProtectedIdentity' => array_values( array_map( 'intval', (array)$env['protected_identity'] ) ),
        ) );
        $context->setPackage( new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_IMPORT, $reader->directory() ) );

        $options = array(
            'steps'         => $steps,
            'budget'        => $env['budget'],
            'state'         => $run->cursor( 'importer' ),
            'rules'         => $values,
            'preflight'     => true,
            'audit'         => $env['audit'],
            'audit_details' => array(
                'package' => (string)$run->param( 'file' ), 'package_sha256' => (string)$run->param( 'package_sha256' ),
                'rule_file' => $rulesInfo['name'] ?? null, 'rule_checksum' => $rulesInfo['checksum'] ?? null,
                'entry' => (string)$env['entry'], 'actor' => (string)$env['actor'], 'run_id' => $run->runId(),
                'siteaccess' => (string)$env['siteaccess'], 'dry_run' => false,
            ),
        );
        foreach ( array( 'probe', 'db', 'clock' ) as $key )
        {
            if ( $env[$key] !== null )
            {
                $options[$key] = $env[$key];
            }
        }

        $importer = new expMcpDatasetImporter( $reader, $context, $options );
        if ( is_callable( $env['configure'] ) )
        {
            call_user_func( $env['configure'], $importer, $context );
        }
        $result = $importer->run();

        $run->increment( 'slices' );
        $run->setCursor( 'importer', $importer->state() );
        $report = self::importMergeReport( (array)$run->cursor( 'report' ), $result, $notes );
        $run->setCursor( 'report', $report );

        $base = array(
            'action'    => 'import',
            'run_id'    => $run->runId(),
            'file'      => (string)$run->param( 'file' ),
            'mode'      => $mode,
            'mode_source' => self::importModeSource( (string)$run->param( 'mode_source', 'request' ) ),
            'slices'    => $run->counter( 'slices' ),
        );

        if ( $result['refused'] !== null )
        {
            $answer = $base + array(
                'performed' => false,
                'done'      => true,
                'error'     => (string)$result['refused'],
                'preflight' => self::importPreflightSummary( $result['preflight'] ),
                'hint'      => 'Nothing was written. Fix what the preflight lists (see exp_dataset_inspect and '
                             . 'bin/php/dataset_target_prepare.php for languages) and start a new run.',
            );

            return self::importFinish( $run, $answer, null );
        }

        if ( !empty( $result['exhausted'] ) )
        {
            $answer = $base + array(
                'performed'       => true,
                'done'            => true,
                'failed_step'     => $result['failed_step'],
                'steps_completed' => $result['steps_completed'],
                'steps'           => self::importStepSummary( $result['steps'] ),
                'counts'          => $report['counts'],
                'warnings'        => array_slice( $report['warnings'], 0, self::IMPORT_LIST_LIMIT ),
                'error'           => sprintf( 'Step %d failed %d times (%s). The run is closed; what earlier steps wrote stays. '
                                              . 'Fix the cause and start a new run.', (int)$result['failed_step'],
                                              expMcpDatasetImporter::MAX_STEP_FAILURES, (string)$result['error'] ),
            );

            return self::importFinish( $run, $answer, null );
        }

        if ( !$result['done'] )
        {
            $next   = $result['next_step'];
            $answer = $base + array(
                'performed'       => true,
                'done'            => false,
                'next_step'       => $next,
                'steps_completed' => $result['steps_completed'],
                'steps'           => self::importStepSummary( $result['steps'] ),
                'counts'          => $report['counts'],
                'warnings'        => array_slice( $result['warnings'], 0, self::IMPORT_LIST_LIMIT ),
                'hint'            => 'Call exp_dataset_import again with only "run_id" to continue.',
            );
            if ( !empty( $result['failed'] ) )
            {
                $answer['failed_step'] = $result['failed_step'];
                $answer['error'] = sprintf( 'Step %d stopped with an error: %s. Its transaction was rolled back; the run keeps '
                                          . 'its state: fix the cause and continue with "run_id" (at most %d tries per step).',
                                          (int)$result['failed_step'], (string)$result['error'], expMcpDatasetImporter::MAX_STEP_FAILURES );
            }

            return $answer;
        }

        $answer = $base + array(
            'performed'       => true,
            'done'            => true,
            'steps_requested' => $steps,
            'steps_completed' => $result['steps_completed'],
            'steps'           => self::importStepSummary( $result['steps'] ),
            'counts'          => $report['counts'],
            'warnings'        => array_slice( $report['warnings'], 0, self::IMPORT_LIST_LIMIT ),
            'warnings_total'  => count( $report['warnings'] ),
            'rejected'        => array_slice( $report['rejected'], 0, self::IMPORT_LIST_LIMIT ),
            'rejected_total'  => count( $report['rejected'] ),
            'rules'           => self::importRulesAnswer( $rulesInfo ),
            'preflight'       => self::importPreflightSummary( $result['preflight'] ),
            'mapping'         => null,
        );
        $mapping = null;
        if ( $mode === 'remap' )
        {
            $mapping = $result['mapping'];
            $answer['mapping']               = self::importCapMapping( (array)$mapping );
            $answer['unmapped']              = $result['unmapped'];
            $answer['ini_override_proposal'] = (string)$result['ini_override_proposal'];
            $answer['ini_override']          = $result['ini_override'];
            $answer['ini_override_note']     = 'A proposal only; nothing was written to any INI file.';
        }
        if ( in_array( 8, $result['steps_completed'], true ) && class_exists( 'expMcpDatasetStepFinish' ) )
        {
            $answer['index_hints'] = expMcpDatasetStepFinish::indexHints( $env['siteaccess'] !== '' ? (string)$env['siteaccess'] : '<siteaccess>' );
            $answer['index_note']  = 'Step 8 queues the imported objects in ezpending_actions (steps.8.counts.search_queued); the search index '
                                   . 'is updated when one of these runs.';
        }

        return self::importFinish( $run, $answer, $mapping );
    }

    /**
     * Marks the run done and keeps its answer (result.json, and the whole
     * id mapping in mapping.json) for a repeated call.
     */
    private static function importFinish( expMcpDatasetRun $run, array $answer, $mapping )
    {
        $answer['result_file'] = $run->path( 'result.json' );
        if ( $mapping !== null )
        {
            file_put_contents( $run->path( 'mapping.json' ),
                               json_encode( $mapping, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
            @chmod( $run->path( 'mapping.json' ), 0640 );
        }
        $json = json_encode( $answer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
        file_put_contents( $run->path( 'result.json' ), $json . "\n" );
        @chmod( $run->path( 'result.json' ), 0640 );
        $run->markDone();

        return $answer;
    }

    /**
     * Counts, warnings and rejected values of all slices of a run.
     */
    private static function importMergeReport( array $report, array $result, array $notes )
    {
        $report += array( 'counts' => array(), 'warnings' => array(), 'rejected' => array() );
        foreach ( (array)$result['counts'] as $key => $value )
        {
            $report['counts'][$key] = ( isset( $report['counts'][$key] ) ? (int)$report['counts'][$key] : 0 ) + (int)$value;
        }
        $report['warnings'] = array_slice( array_merge( $report['warnings'], $notes, (array)$result['warnings'] ), 0, self::IMPORT_STATE_LIMIT );
        $report['rejected'] = array_slice( array_merge( $report['rejected'], (array)$result['rejected'] ), 0, self::IMPORT_STATE_LIMIT );

        return $report;
    }

    /**
     * The rule file of a run: the one passed explicitly, else the one the
     * package names (manifest rule_file) when it is among $candidates with
     * the same checksum, else none (the [Import] defaults apply).
     *
     * @param string|null $explicit absolute path
     * @param string[] $candidates absolute paths
     * @return array array( expMcpDatasetRuleFile|null, info, warnings )
     */
    private static function importRules( $explicit, array $manifest, array $candidates )
    {
        $packageRule = isset( $manifest['rule_file'] ) && is_array( $manifest['rule_file'] ) ? $manifest['rule_file'] : array();
        $packageName = isset( $packageRule['name'] ) ? (string)$packageRule['name'] : '';
        $packageSum  = isset( $packageRule['checksum'] ) ? (string)$packageRule['checksum'] : '';
        $warnings    = array();

        if ( $explicit !== null && $explicit !== '' )
        {
            $rules = expMcpDatasetRuleFile::fromFile( (string)$explicit );
            $rules->assertValid();
            if ( $packageSum !== '' && $packageSum !== $rules->checksum() )
            {
                $warnings[] = array( 'code' => 'rules-differ-from-package',
                                     'message' => 'The rule file given is not the one the package was made with; its [Import] options apply.',
                                     'context' => array( 'package_rule_file' => $packageName ) );
            }

            return array( $rules, array( 'source' => 'explicit', 'name' => basename( (string)$explicit ),
                                         'checksum' => $rules->checksum(), 'path' => (string)$explicit ), $warnings );
        }

        if ( $packageSum !== '' )
        {
            foreach ( $candidates as $candidate )
            {
                if ( !is_file( $candidate ) || !is_readable( $candidate ) || !hash_equals( $packageSum, (string)hash_file( 'sha256', $candidate ) ) )
                {
                    continue;
                }
                $rules = expMcpDatasetRuleFile::fromFile( $candidate );
                if ( !$rules->isValid() )
                {
                    continue;
                }

                return array( $rules, array( 'source' => 'package', 'name' => basename( $candidate ),
                                             'checksum' => $rules->checksum(), 'path' => $candidate ), $warnings );
            }
        }

        $warnings[] = array(
            'code'    => 'no-rule-file',
            'message' => 'No rule file applies: the [Import] defaults are used (workflows off, no test users, no '
                       . 'table emptied, no extra table written). Pass one of [Dataset] RuleFiles[].',
            'context' => array( 'package_rule_file' => $packageName ),
        );

        return array( null, array( 'source' => 'none', 'name' => null, 'checksum' => null, 'path' => null ), $warnings );
    }

    /**
     * The rule file as an answer shows it: no path.
     */
    private static function importRulesAnswer( array $info )
    {
        return array(
            'source'   => $info['source'] ?? 'none',
            'name'     => $info['name'] ?? null,
            'checksum' => $info['checksum'] ?? null,
        );
    }

    /**
     * The owner of every imported object: the account named by the
     * package's owner_placeholder when it exists here, else the importing
     * account ("target-admin"). Never a user id of the source.
     */
    private static function importOwnerId( array $manifest, $userId, array &$notes )
    {
        $placeholder = isset( $manifest['owner_placeholder'] ) ? trim( (string)$manifest['owner_placeholder'] ) : '';
        if ( $placeholder === '' || $placeholder === 'target-admin' || !class_exists( 'eZUser' ) )
        {
            return (int)$userId;
        }
        $user = eZUser::fetchByName( $placeholder );
        if ( $user instanceof eZUser )
        {
            return (int)$user->attribute( 'contentobject_id' );
        }
        $notes[] = array( 'code' => 'owner-placeholder-missing',
                          'message' => 'The owner account the package names does not exist here; the importing account owns the objects.',
                          'context' => array() );

        return (int)$userId;
    }

    /**
     * The importer's preflight for a dry run, as the real run makes it:
     * the full check when the run writes content (steps 1-3), the package
     * checks alone otherwise. Objects of the package that are in the target
     * already (same id and remote id) count as defaults, so a re-import
     * checks out as one.
     *
     * @param int[] $steps the steps of the run
     * @param array $values rule file values (allow_full_access_roles)
     */
    private static function importPreflight( array $inventory, $mode, array $env, $packageBytes, array $steps = array( 1, 2, 3 ),
                                             array $values = array() )
    {
        $probe = $env['probe'] !== null ? $env['probe'] : new expMcpDatasetDbTargetProbe();
        $roles = array(
            'roles'                   => in_array( 5, $steps, true ),
            'allow_full_access_roles' => !empty( $values['import']['allow_full_access_roles'] ),
        );
        if ( !array_intersect( expMcpDatasetImporter::PREFLIGHT_STEPS, $steps ) )
        {
            return ( new expMcpDatasetPreflight( $probe ) )->check( $inventory, array( 'mode' => $mode, 'package_only' => true ) + $roles );
        }
        $defaults = expMcpDatasetPreflight::KERNEL_DEFAULT_OBJECT_IDS;
        $matched  = 0;
        if ( $inventory['objects'] )
        {
            $keys = $probe->keysById( 'object', array_keys( $inventory['objects'] ) );
            foreach ( $inventory['objects'] as $id => $remoteId )
            {
                if ( $remoteId !== '' && isset( $keys[$id] ) && (string)$keys[$id] === (string)$remoteId )
                {
                    $defaults[] = (int)$id;
                    $matched++;
                }
            }
        }
        $options = array(
            'mode'               => $mode,
            'default_object_ids' => array_values( array_unique( $defaults ) ),
            'package_bytes'      => (int)$packageBytes,
        ) + $roles;
        if ( $env['write_account_all'] !== null )
        {
            $options['write_account_all'] = (bool)$env['write_account_all'];
        }
        $result = ( new expMcpDatasetPreflight( $probe ) )->check( $inventory, $options );

        return expMcpDatasetImporter::allowReimport( $result, $matched > 0 && $matched === count( $inventory['objects'] ) );
    }

    /**
     * A preflight result without the id lists of the matched records (their
     * counts stay); errors and warnings list their ids themselves, capped.
     */
    private static function importPreflightSummary( $preflight )
    {
        if ( !is_array( $preflight ) )
        {
            return null;
        }
        $matched = array();
        foreach ( isset( $preflight['matched'] ) ? (array)$preflight['matched'] : array() as $kind => $ids )
        {
            $matched[$kind] = count( (array)$ids );
        }
        $preflight['matched'] = $matched;
        $existing = array();
        foreach ( isset( $preflight['existing'] ) ? (array)$preflight['existing'] : array() as $kind => $ids )
        {
            $existing[$kind] = count( (array)$ids );
        }
        $preflight['existing'] = $existing;

        return $preflight;
    }

    /**
     * What each requested step would touch, read from the package.
     *
     * @return array step => array( name, counts )
     */
    private static function importPlannedCounts( $reader, array $inventory, array $values, array $steps )
    {
        $dir     = $reader->directory();
        $objects = count( $inventory['objects'] );
        $planned = array();
        foreach ( $steps as $step )
        {
            switch ( $step )
            {
                case 1:
                    $counts = array( 'languages' => count( $inventory['languages'] ), 'sections' => count( $inventory['sections'] ),
                                     'state_groups' => count( $inventory['state_groups'] ), 'states' => count( $inventory['states'] ) );
                    break;
                case 2:
                    $attributes = 0;
                    foreach ( glob( $dir . '/classes/*.json' ) ?: array() as $classFile )
                    {
                        $class = json_decode( (string)file_get_contents( $classFile ), true );
                        $attributes += is_array( $class ) && isset( $class['attributes'] ) ? count( (array)$class['attributes'] ) : 0;
                    }
                    $counts = array( 'classes' => count( $inventory['classes'] ), 'class_attributes' => $attributes );
                    break;
                case 3:
                    $counts = array( 'objects' => $objects, 'nodes' => count( $inventory['nodes'] ) );
                    break;
                case 4:
                    $counts = array( 'objects' => $objects );
                    break;
                case 5:
                    $policies = $assignments = 0;
                    foreach ( (array)$reader->readJson( 'roles.json', array() ) as $role )
                    {
                        $policies    += isset( $role['policies'] ) ? count( (array)$role['policies'] ) : 0;
                        $assignments += isset( $role['assignments'] ) ? count( (array)$role['assignments'] ) : 0;
                    }
                    $counts = array( 'roles' => count( $inventory['roles'] ), 'policies' => $policies, 'assignments' => $assignments );
                    break;
                case 6:
                    $counts = array( 'test_users' => isset( $values['import']['test_user'] ) ? count( (array)$values['import']['test_user'] ) : 0 );
                    break;
                case 7:
                    $tables = array();
                    foreach ( glob( $dir . '/tables/*.json' ) ?: array() as $tableFile )
                    {
                        $tables[basename( $tableFile, '.json' )] = (array)json_decode( (string)file_get_contents( $tableFile ), true );
                    }
                    $written = $skipped = $rows = 0;
                    foreach ( expMcpDatasetStepTables::plan( $tables, $values ) as $entry )
                    {
                        if ( $entry['spec'] === null )
                        {
                            $skipped++;
                            continue;
                        }
                        $written++;
                        $rows += count( (array)$entry['spec']['rows'] );
                    }
                    $counts = array( 'tables' => $written, 'tables_skipped' => $skipped, 'rows' => $rows );
                    break;
                default:
                    $counts = array(
                        'tables_to_empty' => isset( $values['import']['post_import_truncate'] ) ? count( (array)$values['import']['post_import_truncate'] ) : 0,
                        'url_aliases'     => count( (array)$reader->readJson( 'url_aliases.json', array() ) ),
                        'wildcards'       => count( (array)$reader->readJson( 'wildcards.json', array() ) ),
                        'index_queue'     => $objects,
                    );
            }
            $planned[$step] = array( 'name' => expMcpDatasetImporter::STEPS[$step], 'counts' => $counts );
        }

        return $planned;
    }

    /**
     * Per step: name, done, counts and the number of warnings (the warnings
     * themselves are listed once, in "warnings").
     */
    private static function importStepSummary( array $results )
    {
        $summary = array();
        foreach ( $results as $number => $result )
        {
            $summary[$number] = array(
                'name'     => isset( $result['name'] ) ? $result['name'] : ( expMcpDatasetImporter::STEPS[(int)$number] ?? '' ),
                'done'     => !empty( $result['done'] ),
                'counts'   => isset( $result['counts'] ) ? (array)$result['counts'] : array(),
                'warnings' => isset( $result['warnings'] ) ? count( (array)$result['warnings'] ) : 0,
            );
        }
        ksort( $summary );

        return $summary;
    }

    /**
     * The id mapping, cut per kind; the run keeps it whole in mapping.json.
     */
    private static function importCapMapping( array $mapping )
    {
        $capped = array();
        foreach ( $mapping as $kind => $pairs )
        {
            $pairs = (array)$pairs;
            $capped[$kind] = count( $pairs ) > self::IMPORT_LIST_LIMIT
                ? array( 'total' => count( $pairs ), 'first' => array_slice( $pairs, 0, self::IMPORT_LIST_LIMIT, true ),
                         'note' => 'Cut here; the whole mapping is in mapping.json beside result.json.' )
                : $pairs;
        }

        return $capped;
    }

    private static function importAudit( array $env, array $details )
    {
        $audit = $env['audit'];
        if ( $audit === null || !method_exists( $audit, 'record' ) )
        {
            return;
        }
        try
        {
            $audit->record( 'dataset.import', $details );
        }
        catch ( Throwable $e )
        {
            // an audit failure never turns an answer into an error
        }
    }

    // ── import target languages (bin/php/dataset_target_prepare.php) ─────────

    /**
     * How an empty target's languages become the package's: language ids
     * are bits in language_mask and initial_language_id, so preserve needs
     * the same id for the same locale.
     *
     *  - A target language whose locale the package has takes the package's id.
     *  - The target's primary language (the one its kernel objects are
     *    written in), when the package lacks its locale and the target lacks
     *    the package's primary locale, becomes the package's primary language:
     *    id and locale. That is what installing the target with the package's
     *    primary language would have given.
     *  - Any other target language keeps its locale and its id, or moves to
     *    the lowest free bit when the package uses that id.
     *  - Package languages still missing are added.
     *
     * Kernel-free.
     *
     * @param array $target id => locale of the target
     * @param array $package id => locale of the package (languages.json)
     * @param string $packagePrimary locale; '' for the package language with the lowest id
     * @param int $targetPrimary id; 0 for the target language with the lowest id
     * @return array map (old id => new id, changed ones only), rename (null or array( from, to )),
     *               insert (id => locale), result (id => locale), errors (strings)
     */
    public static function importLanguagePlan( array $target, array $package, $packagePrimary = '', $targetPrimary = 0 )
    {
        $plan = array( 'map' => array(), 'rename' => null, 'insert' => array(), 'result' => array(), 'errors' => array() );
        ksort( $target );
        ksort( $package );
        foreach ( $package as $id => $locale )
        {
            if ( !self::importIsLanguageBit( (int)$id ) )
            {
                $plan['errors'][] = "Package language {$locale} has the id {$id}, which is not a single bit above 1.";
            }
        }
        foreach ( $target as $id => $locale )
        {
            if ( !self::importIsLanguageBit( (int)$id ) )
            {
                $plan['errors'][] = "Target language {$locale} has the id {$id}, which is not a single bit above 1.";
            }
        }
        if ( count( array_unique( $package ) ) !== count( $package ) )
        {
            $plan['errors'][] = 'The package lists a locale twice.';
        }
        if ( $plan['errors'] || !$package )
        {
            if ( !$package )
            {
                $plan['errors'][] = 'The package lists no languages.';
            }
            return $plan;
        }

        $packageByLocale = array_flip( $package );
        $packagePrimary  = (string)$packagePrimary !== '' && isset( $packageByLocale[$packagePrimary] )
                         ? (string)$packagePrimary : reset( $package );
        $targetPrimary   = (int)$targetPrimary > 0 && isset( $target[(int)$targetPrimary] ) ? (int)$targetPrimary : (int)key( $target );

        $new = array(); // old id => array( id, locale )
        foreach ( $target as $id => $locale )
        {
            if ( isset( $packageByLocale[$locale] ) )
            {
                $new[(int)$id] = array( (int)$packageByLocale[$locale], $locale );
            }
        }
        if ( $target && !isset( $new[$targetPrimary] ) && !in_array( $packagePrimary, $target, true ) )
        {
            $new[$targetPrimary] = array( (int)$packageByLocale[$packagePrimary], $packagePrimary );
            $plan['rename'] = array( 'from' => $target[$targetPrimary], 'to' => $packagePrimary );
        }

        $used = array();
        foreach ( $new as $entry )
        {
            $used[$entry[0]] = true;
        }
        foreach ( $target as $id => $locale )
        {
            $id = (int)$id;
            if ( isset( $new[$id] ) )
            {
                continue;
            }
            $newId = $id;
            if ( isset( $package[$newId] ) || isset( $used[$newId] ) )
            {
                for ( $newId = 2; isset( $package[$newId] ) || isset( $used[$newId] ); $newId *= 2 )
                {
                }
            }
            if ( $newId > ( 1 << 30 ) )
            {
                $plan['errors'][] = 'No free language id is left.';
                return $plan;
            }
            $new[$id]       = array( $newId, $locale );
            $used[$newId] = true;
        }

        foreach ( $new as $old => $entry )
        {
            if ( $old !== $entry[0] )
            {
                $plan['map'][$old] = $entry[0];
            }
            $plan['result'][$entry[0]] = $entry[1];
        }
        foreach ( $package as $id => $locale )
        {
            if ( !in_array( $locale, $plan['result'], true ) )
            {
                $plan['insert'][(int)$id] = $locale;
                $plan['result'][(int)$id] = $locale;
            }
        }
        ksort( $plan['map'] );
        ksort( $plan['insert'] );
        ksort( $plan['result'] );

        return $plan;
    }

    /**
     * A language mask or id under an id map: bit 1 (always available) stays,
     * every other bit is mapped. Kernel-free.
     *
     * @param int $mask
     * @param array $map old bit => new bit
     * @return int
     */
    public static function importLanguageMask( $mask, array $map )
    {
        $mask = (int)$mask;
        $out  = $mask & 1;
        for ( $bit = 2; $bit > 0 && $bit <= $mask; $bit <<= 1 )
        {
            if ( $mask & $bit )
            {
                $out |= isset( $map[$bit] ) ? (int)$map[$bit] : $bit;
            }
        }

        return $out;
    }

    private static function importIsLanguageBit( $id )
    {
        return $id >= 2 && ( $id & ( $id - 1 ) ) === 0;
    }

    // ── settings ─────────────────────────────────────────────────────────────

    /**
     * [Dataset] PackageDir as an absolute path: an absolute value as it is,
     * a relative one below the installation root, empty
     * <VarDir>/expmcp/dataset/packages.
     */
    protected function packageDir()
    {
        $configured = trim( (string)expMcpSettings::value( $this->ini, 'Dataset', 'PackageDir', '' ) );
        if ( $configured === '' )
        {
            return expMcpDatasetRun::defaultBaseDir() . '/packages';
        }
        if ( str_starts_with( $configured, '/' ) )
        {
            return rtrim( $configured, '/' );
        }

        return $this->rootDir() . '/' . trim( $configured, '/' );
    }

    /**
     * @return string[] [Dataset] RuleFiles[] as configured
     */
    protected function ruleFiles()
    {
        return expMcpSettings::listSetting( $this->ini, 'Dataset', 'RuleFiles' );
    }

    /**
     * The configured rule file $name names (its path or its file name), as
     * an absolute path; null when it is not listed.
     */
    protected function ruleFile( $name )
    {
        foreach ( $this->ruleFiles() as $configured )
        {
            if ( $configured === $name || basename( $configured ) === $name )
            {
                return str_starts_with( $configured, '/' )
                    ? $configured
                    : $this->rootDir() . '/' . ltrim( $configured, '/' );
            }
        }

        return null;
    }

    /**
     * The installation root: from the server bootstrap, else from the kernel.
     */
    protected function rootDir()
    {
        $root = (string)expMcpBootstrap::rootDir();
        if ( $root === '' && class_exists( 'eZSys' ) )
        {
            $root = (string)eZSys::rootDir();
        }

        return rtrim( $root, '/' );
    }

    // ── inspect ──────────────────────────────────────────────────────────────

    /**
     * The real path of $file inside $packageDir, or null when it names
     * anything else: "..", NUL or backslash, an absolute path outside the
     * directory, a symlink leading out of it, or no regular file.
     */
    protected function packagePath( $packageDir, $file )
    {
        if ( $file === '' || str_contains( $file, "\0" ) || str_contains( $file, '\\' ) )
        {
            return null;
        }
        if ( in_array( '..', explode( '/', $file ), true ) )
        {
            return null;
        }

        $base = realpath( $packageDir );
        if ( $base === false )
        {
            return null;
        }

        $candidate = str_starts_with( $file, '/' ) ? $file : $base . '/' . $file;
        $real      = realpath( $candidate );
        if ( $real === false || !str_starts_with( $real, $base . '/' ) || !is_file( $real ) )
        {
            return null;
        }

        return $real;
    }

    protected function listPackages( $packageDir )
    {
        $packages = array();
        foreach ( glob( $packageDir . '/*.zip' ) ?: array() as $path )
        {
            if ( !is_file( $path ) )
            {
                continue;
            }
            $packages[] = array(
                'file'     => basename( $path ),
                'bytes'    => (int)filesize( $path ),
                'modified' => gmdate( 'c', (int)filemtime( $path ) ),
            );
        }
        usort( $packages, static function ( $a, $b ) { return strcmp( $b['modified'], $a['modified'] ); } );

        return array(
            'package_dir' => $this->relativePath( $packageDir ),
            'exists'      => is_dir( $packageDir ),
            'total'       => count( $packages ),
            'packages'    => $packages,
            'hint'        => 'Call again with "file" to inspect one package.',
        );
    }

    /**
     * Verifies and extracts the package into a scratch directory beside the
     * runs, reads what the answer needs and removes the scratch copy again.
     */
    protected function inspectPackage( $path, $packageDir, $preflight, $mode )
    {
        $scratch = expMcpDatasetRun::defaultBaseDir() . '/inspect-' . bin2hex( random_bytes( 8 ) );
        try
        {
            try
            {
                $reader = expMcpDatasetPackageReader::open( $path, $scratch );
            }
            catch ( RuntimeException $e )
            {
                return array(
                    'file'  => basename( $path ),
                    'valid' => false,
                    'error' => 'The package failed verification: ' . $e->getMessage(),
                );
            }

            $manifest = $reader->manifest();
            $entries  = isset( $manifest['files'] ) && is_array( $manifest['files'] ) ? count( $manifest['files'] )
                      : ( isset( $manifest['entries'] ) && is_array( $manifest['entries'] ) ? count( $manifest['entries'] ) : 0 );
            unset( $manifest['files'], $manifest['entries'] );

            try
            {
                $inventory = $reader->inventory();
            }
            catch ( RuntimeException $e )
            {
                return array(
                    'file'  => basename( $path ),
                    'valid' => false,
                    'error' => 'The package failed verification: ' . $e->getMessage(),
                );
            }
            $counts    = array();
            foreach ( $inventory as $kind => $records )
            {
                if ( $kind !== 'datatypes' )
                {
                    $counts[$kind] = count( $records );
                }
            }

            $answer = array(
                'file'      => basename( $path ),
                'bytes'     => (int)filesize( $path ),
                'sha256'    => hash_file( 'sha256', $path ),
                'valid'     => true,
                'manifest'  => $manifest,
                'entries'   => $entries,
                'counts'    => $counts,
                'datatypes' => $inventory['datatypes'],
                'report'    => self::reportSummary( $reader->readJson( 'report.json', null ) ),
                'leak_scan' => $this->leakScan( $reader->directory(), $manifest ),
            );

            if ( $preflight )
            {
                $check = new expMcpDatasetPreflight( new expMcpDatasetDbTargetProbe() );
                $answer['preflight'] = $check->check( $inventory, array( 'mode' => $mode, 'package_bytes' => (int)filesize( $path ),
                                                                          'roles' => true ) );
            }

            return $answer;
        }
        finally
        {
            self::removeTree( $scratch );
        }
    }

    /**
     * Sizes of the export report (the lists stay in the package).
     *
     * @return array|null null when the package carries no report.json
     */
    protected static function reportSummary( $report )
    {
        if ( !is_array( $report ) )
        {
            return null;
        }

        $summary = array( 'counts' => isset( $report['counts'] ) && is_array( $report['counts'] ) ? $report['counts'] : array() );
        foreach ( array( 'warnings', 'clear_text_attributes', 'cut_relations', 'rejected_values', 'leak_findings' ) as $list )
        {
            $summary[$list] = isset( $report[$list] ) && is_array( $report[$list] ) ? count( $report[$list] ) : 0;
        }

        return $summary;
    }

    /**
     * A fresh leak scan of the extracted package: masked findings only. The
     * rule file the package was made with (found by its checksum in
     * [Dataset] RuleFiles[], as the import does) supplies the deny list; when
     * it cannot be found the scan runs without one and the answer says so.
     */
    protected function leakScan( $dir, array $manifest = array() )
    {
        if ( !class_exists( 'expMcpDatasetLeakScanner' ) )
        {
            return array( 'scanned' => false, 'reason' => 'The leak scanner is not available.' );
        }

        list( $denyList, $denyInfo ) = $this->inspectDenyList( $manifest );
        $scanner = new expMcpDatasetLeakScanner( array( 'deny_list' => $denyList ) );
        $scanner->scanDirectory( $dir );
        $findings = $scanner->findings();

        return array(
            'scanned'   => true,
            'deny_list' => $denyInfo,
            'findings'  => count( $findings ),
            'blocking'  => count( $scanner->blocking() ),
            'items'     => array_slice( $findings, 0, 50 ),
        );
    }

    /**
     * The deny list of the package's rule file, if that file can be found.
     *
     * @return array array( string[] names, string answer sentence )
     */
    protected function inspectDenyList( array $manifest )
    {
        try
        {
            list( $rules ) = self::importRules( null, $manifest, $this->importRuleFilePaths() );
            if ( $rules === null )
            {
                return array( array(), 'The re-scan ran without a deny list: the rule file the package was made with is not '
                                     . 'listed in [Dataset] RuleFiles[] (found by checksum).' );
            }
            $path = (string)$rules->section( 'anonymize' )['deny_list'];
            if ( $path === '' )
            {
                return array( array(), 'The rule file of the package (' . basename( (string)$rules->source() ) . ') has no DenyList; '
                                     . 'the re-scan ran without one.' );
            }
            if ( $path[0] !== '/' && is_file( dirname( (string)$rules->source() ) . '/' . $path ) )
            {
                $path = dirname( (string)$rules->source() ) . '/' . $path;
            }
            $names = expMcpDatasetLeakScanner::loadDenyList( $path );

            return array( $names, sprintf( 'The re-scan applied the deny list (%d names) of the rule file %s.',
                                           count( $names ), basename( (string)$rules->source() ) ) );
        }
        catch ( RuntimeException | InvalidArgumentException $e )
        {
            return array( array(), 'The re-scan ran without a deny list: ' . $e->getMessage() );
        }
    }

    protected static function removeTree( $dir )
    {
        if ( !is_dir( $dir ) )
        {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ( $items as $item )
        {
            $item->isDir() && !$item->isLink() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
        }
        @rmdir( $dir );
    }
}
