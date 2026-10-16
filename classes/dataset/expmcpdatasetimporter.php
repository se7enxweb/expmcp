<?php
/**
 * Imports a dataset package into a target installation: the step
 * machine of the dataset feature.
 *
 * Steps, always in this order (a subset may be requested with 'steps'; each
 * step is re-runnable on its own):
 *
 *   1 meta       languages, sections, object states          expMcpDatasetStepMeta
 *   2 classes    class groups, classes, attributes           expMcpDatasetStepClasses
 *   3 tree       objects and nodes, top-down, published      expMcpDatasetStepTree
 *   4 relations  relations, XML links/embeds, URL links      expMcpDatasetStepRelations
 *   5 roles      roles, policies, limitations, assignments   expMcpDatasetStepRoles
 *   6 users      test users of [Import] TestUser[]           expMcpDatasetStepUsers
 *   7 tables     extra tables                                expMcpDatasetStepTables
 *   8 finish     truncation, aliases, search queue, sequences, caches   expMcpDatasetStepFinish
 *
 * What the importer adds around the steps:
 *
 *   - **Preflight** (expMcpDatasetPreflight) before the first step of
 *     every run, refusing the whole import when it fails: the full check
 *     when the run writes content (steps 1-3), the package checks alone
 *     (shapes, denied datatypes, files, role assignments) otherwise. Objects
 *     of the package that exist in the target with the same id and
 *     remote_id count as kernel defaults there, so a second run of the same
 *     package (idempotency) passes.
 *   - **Database errors** become exceptions for the whole call
 *     (expMcpDatasetImportGuard::withDbExceptions(); eZDB would otherwise
 *     stop the process inside a transaction), and a step that fails is
 *     rolled back to the transaction level it started with: no step leaves
 *     a transaction open. A failed step stays failed in the answer
 *     ('failed', 'error') until it succeeds; after MAX_STEP_FAILURES
 *     failures the run is not retried any more.
 *   - **Sequences** are corrected after every step that inserted fixed ids
 *     (expMcpDatasetIdAllocator::correctSequences()), outside any
 *     transaction.
 *   - **Time slices.** With a budget, the importer stops when it runs out,
 *     answers done = false and keeps everything needed to continue in
 *     state() (step, cursors, id mapping, notification watermark); the
 *     caller stores it (expMcpDatasetRun) and passes it back as 'state'.
 *   - **Workflows and notifications** stay off: the publisher never runs
 *     triggers, and the notification watermark taken here lets step 8
 *     remove events created during the import (DisableWorkflows, default
 *     true).
 *   - **Result**: counts per step, warnings, rejected values, the id
 *     mapping (remap mode), and the INI override proposal (remap mode, built
 *     from ini_refs.json; returned as text, never written).
 *   - **Audit**: a start line, one line per step and one per call through
 *     expMcpDatasetAudit when one is given; a process that ends inside a
 *     step (fatal error, kill) leaves an "interrupted" line for that step.
 *
 * The importer does not decide who may import; the entry points check the
 * gates before they build it.
 */
class expMcpDatasetImporter
{
    const STEPS = array(
        1 => 'meta',
        2 => 'classes',
        3 => 'tree',
        4 => 'relations',
        5 => 'roles',
        6 => 'users',
        7 => 'tables',
        8 => 'finish',
    );

    const STEP_CLASSES = array(
        1 => 'expMcpDatasetStepMeta',
        2 => 'expMcpDatasetStepClasses',
        3 => 'expMcpDatasetStepTree',
        4 => 'expMcpDatasetStepRelations',
        5 => 'expMcpDatasetStepRoles',
        6 => 'expMcpDatasetStepUsers',
        7 => 'expMcpDatasetStepTables',
        8 => 'expMcpDatasetStepFinish',
    );

    /** Steps whose runs get the full preflight (the others get the package checks). */
    const PREFLIGHT_STEPS = array( 1, 2, 3 );

    /** Failures of one step after which a run is not continued. */
    const MAX_STEP_FAILURES = 3;

    /** @var expMcpDatasetPackageReader */
    private $package;

    /** @var expMcpDatasetImportContext */
    private $context;

    /** @var array */
    private $options;

    /** @var array */
    private $state;

    /** @var array number => object */
    private $steps = array();

    /** @var expMcpDatasetStepEnvironment */
    private $env;

    /** @var int|null the step running now (for the shutdown audit) */
    private $inStep = null;

    /** @var bool */
    private $shutdownRegistered = false;

    /**
     * @param expMcpDatasetPackageReader $package the extracted package
     * @param expMcpDatasetImportContext $context mode, allocator, options, shim, report
     * @param array $options
     *   'steps'      int[] steps to run (default 1-8), order is always fixed
     *   'rules'      expMcpDatasetRuleFile::values() or an expMcpDatasetRuleFile (optional)
     *   'budget'     seconds per call, null = no limit
     *   'state'      state() of an earlier call of the same run
     *   'preflight'  bool, default true (false only for tests that check the steps alone)
     *   'probe'      expMcpDatasetTargetProbe for the preflight (default: expMcpDatasetDbTargetProbe)
     *   'db'         eZDB-like handle (default eZDB::instance())
     *   'audit'      expMcpDatasetAudit or null
     *   'audit_details' array of expMcpDatasetAudit details (entry, actor, run_id, ...)
     *   'clock'      callable for the time budget (tests)
     */
    public function __construct( $package, expMcpDatasetImportContext $context, array $options = array() )
    {
        $this->package = $package;
        $this->context = $context;
        $rules = isset( $options['rules'] ) ? $options['rules'] : array();
        if ( is_object( $rules ) && method_exists( $rules, 'values' ) )
        {
            $rules = $rules->values();
        }
        $options['rules'] = is_array( $rules ) ? $rules : array();
        $options['steps'] = self::normalizeSteps( isset( $options['steps'] ) ? $options['steps'] : null );
        $this->options = $options + array(
            'budget' => null, 'preflight' => true, 'probe' => null, 'db' => null, 'audit' => null,
            'audit_details' => array(), 'clock' => null,
        );

        $this->state = isset( $options['state'] ) && is_array( $options['state'] ) ? $options['state'] : array();
        $this->state += array( 'version' => 1, 'mode' => $context->mode(), 'steps' => $options['steps'],
                               'completed' => array(), 'results' => array(), 'step_state' => array(),
                               'preflight' => null, 'allocator' => null, 'failures' => array() );
        if ( $this->state['mode'] !== $context->mode() )
        {
            throw new InvalidArgumentException( "The stored run is a {$this->state['mode']} import; this call asks for {$context->mode()}." );
        }
        if ( $this->state['steps'] !== $options['steps'] )
        {
            throw new InvalidArgumentException( 'The stored run was started with other steps; start a new run instead.' );
        }
        if ( is_array( $this->state['allocator'] ) )
        {
            $this->restoreAllocator( $this->state['allocator'] );
        }
        if ( $this->options['db'] !== null )
        {
            $context->allocator()->setDb( $this->options['db'] );
        }

        $this->env = new expMcpDatasetStepEnvironment( $package, $this->options['rules'], $this->state['step_state'], $this->options['db'] );
        if ( $this->options['clock'] !== null )
        {
            $this->env->setClock( $this->options['clock'] );
        }
    }

    /**
     * "1,3-5", array( 1, 3 ), null (= all) to a sorted list of step numbers.
     *
     * @return int[]
     * @throws InvalidArgumentException on an unknown step
     */
    public static function normalizeSteps( $steps )
    {
        if ( $steps === null || $steps === '' || $steps === array() )
        {
            return array_keys( self::STEPS );
        }
        if ( is_string( $steps ) )
        {
            $list = array();
            foreach ( preg_split( '/\s*,\s*/', trim( $steps ) ) as $part )
            {
                if ( preg_match( '/^(\d)-(\d)$/', $part, $m ) && (int)$m[1] <= (int)$m[2] )
                {
                    $list = array_merge( $list, range( (int)$m[1], (int)$m[2] ) );
                }
                elseif ( ctype_digit( $part ) )
                {
                    $list[] = (int)$part;
                }
                else
                {
                    throw new InvalidArgumentException( "'{$part}' is not a step number or range (1-8)." );
                }
            }
            $steps = $list;
        }
        $out = array();
        foreach ( (array)$steps as $step )
        {
            if ( !is_int( $step ) && !( is_string( $step ) && ctype_digit( $step ) ) )
            {
                throw new InvalidArgumentException( 'Steps are numbers from 1 to 8.' );
            }
            $step = (int)$step;
            if ( !isset( self::STEPS[$step] ) )
            {
                throw new InvalidArgumentException( "Unknown import step {$step}; steps are 1 to 8." );
            }
            $out[$step] = true;
        }
        $out = array_keys( $out );
        sort( $out );
        return $out;
    }

    /**
     * Replaces the step object for a number (tests, or a project step).
     *
     * @param object $step anything with run( expMcpDatasetImportContext, $budgetSeconds )
     */
    public function setStep( $number, $step )
    {
        if ( !isset( self::STEPS[(int)$number] ) )
        {
            throw new InvalidArgumentException( "Unknown import step {$number}." );
        }
        if ( !is_object( $step ) || !method_exists( $step, 'run' ) )
        {
            throw new InvalidArgumentException( 'A step needs a run( $context, $budgetSeconds ) method.' );
        }
        $this->steps[(int)$number] = $step;
    }

    /**
     * Runs the requested steps that are not done yet, until the end or the
     * budget. Database errors are exceptions for the duration of the call.
     *
     * @return array see the class comment; 'done', 'next_step', 'steps' (number => step result),
     *               'counts', 'warnings', 'rejected', 'preflight', 'mapping', 'unmapped',
     *               'ini_override_proposal', 'ini_override', 'sequences', 'index_hints',
     *               'failed' (bool), 'error' (string|null), 'exhausted' (bool: the failing step
     *               reached MAX_STEP_FAILURES and the run must not be continued)
     */
    public function run()
    {
        $dbs = array();
        if ( $this->options['db'] !== null )
        {
            $dbs[] = $this->options['db'];
        }
        if ( class_exists( 'eZDB' ) && method_exists( 'eZDB', 'hasInstance' ) && eZDB::hasInstance() )
        {
            $dbs[] = eZDB::instance();
        }

        return expMcpDatasetImportGuard::withDbExceptions( $dbs, function ()
        {
            return $this->runSteps();
        } );
    }

    private function runSteps()
    {
        $deadline  = $this->deadline();
        $refused   = null;
        $sequences = array();
        $failed    = null;
        $exhausted = false;

        $this->registerShutdownAudit();
        $this->audit( 'dataset.import.start', 'started', $this->options['steps'], array() );

        if ( $this->needsPreflight() )
        {
            try
            {
                $this->state['preflight'] = $this->preflight();
            }
            catch ( RuntimeException | InvalidArgumentException $e )
            {
                $this->state['preflight'] = array(
                    'ok' => false, 'mode' => $this->context->mode(), 'database' => '',
                    'errors' => array( array( 'code' => 'package-refused', 'message' => $e->getMessage() ) ),
                    'warnings' => array(), 'matched' => array(),
                );
            }
            if ( !$this->state['preflight']['ok'] )
            {
                $refused = 'The preflight refused the import.';
            }
            elseif ( !isset( $this->state['step_state']['notification_watermark'] ) )
            {
                $this->setStepState( 'notification_watermark', $this->notificationWatermark() );
            }
        }
        elseif ( is_array( $this->state['preflight'] ) && empty( $this->state['preflight']['ok'] ) )
        {
            $refused = 'The preflight refused the import.';
        }

        if ( $refused === null )
        {
            foreach ( $this->options['steps'] as $number )
            {
                if ( in_array( $number, $this->state['completed'], true ) )
                {
                    continue;
                }
                $failures = isset( $this->state['failures'][$number] ) ? (int)$this->state['failures'][$number] : 0;
                if ( $failures >= self::MAX_STEP_FAILURES )
                {
                    $exhausted = true;
                    $failed    = $number;
                    break;
                }
                $budget = $deadline === null ? null : max( 0.0, $deadline - $this->env->now() );
                $result = $this->runStep( $number, $budget );
                $this->state['results'][$number] = $this->mergeResult(
                    isset( $this->state['results'][$number] ) ? $this->state['results'][$number] : null, $result );

                if ( $result['failed'] )
                {
                    $this->state['failures'][$number] = $failures + 1;
                    $exhausted = $this->state['failures'][$number] >= self::MAX_STEP_FAILURES;
                    $failed    = $number;
                }
                $sequences[$number] = $this->correctSequences( $number );
                $this->audit( 'dataset.import.step' . $number,
                              $result['failed'] ? 'failed' : ( $result['done'] ? 'ok' : 'aborted' ),
                              array( $number ), $result['counts'] );

                if ( !$result['done'] )
                {
                    break;
                }
                $this->state['completed'][] = $number;
                if ( $deadline !== null && $this->env->now() >= $deadline && $number !== end( $this->options['steps'] ) )
                {
                    break;
                }
            }
        }

        $this->state['allocator']  = $this->context->allocator()->toArray();
        $this->state['step_state'] = $this->env->state();

        $done = $refused === null && count( array_diff( $this->options['steps'], $this->state['completed'] ) ) === 0;
        $next = null;
        if ( $refused === null && !$done )
        {
            $left = array_values( array_diff( $this->options['steps'], $this->state['completed'] ) );
            $next = $left[0];
        }
        $error = null;
        if ( $failed !== null )
        {
            $error = isset( $this->state['results'][$failed]['error'] ) && $this->state['results'][$failed]['error'] !== null
                ? (string)$this->state['results'][$failed]['error'] : 'The step stopped with an error.';
        }

        $answer = array(
            'done'      => $done,
            'refused'   => $refused,
            'failed'    => $failed !== null,
            'failed_step' => $failed,
            'error'     => $error,
            'exhausted' => $exhausted,
            'failures'  => $this->state['failures'],
            'mode'      => $this->context->mode(),
            'steps_requested' => $this->options['steps'],
            'steps_completed' => $this->state['completed'],
            'next_step' => $next,
            'steps'     => $this->state['results'],
            'counts'    => $this->context->counts(),
            'warnings'  => $this->context->warnings(),
            'rejected'  => $this->context->rejected(),
            'preflight' => $this->state['preflight'],
            'sequences' => $sequences,
        );
        $answer += $this->mappingAnswer();
        if ( in_array( 8, $this->state['completed'], true ) )
        {
            $answer['index_hints'] = expMcpDatasetStepFinish::indexHints();
        }

        $this->audit( 'dataset.import', $refused !== null ? 'refused' : ( $done ? 'ok' : ( $failed !== null ? 'failed' : 'aborted' ) ),
                      $this->options['steps'], $this->context->counts() );
        return $answer;
    }

    /**
     * Everything needed to continue this run in a later call.
     */
    public function state()
    {
        $state = $this->state;
        $state['allocator']  = $this->context->allocator()->toArray();
        $state['step_state'] = $this->env->state();
        return $state;
    }

    /**
     * @return expMcpDatasetStepEnvironment
     */
    public function environment()
    {
        return $this->env;
    }

    // ----- internals -----

    private function deadline()
    {
        return $this->options['budget'] === null ? null : $this->env->now() + (float)$this->options['budget'];
    }

    private function needsPreflight()
    {
        return $this->options['preflight'] && $this->state['preflight'] === null;
    }

    /**
     * Whether the run writes content (classes, objects): then the target's
     * ids are compared as well, otherwise only the package is checked.
     */
    private function writesContent()
    {
        return (bool)array_intersect( self::PREFLIGHT_STEPS, $this->options['steps'] );
    }

    private function preflight()
    {
        $probe = $this->options['probe'] !== null ? $this->options['probe'] : new expMcpDatasetDbTargetProbe();
        $inventory = $this->package->inventory();
        $roleOptions = array(
            'roles'                   => in_array( 5, $this->options['steps'], true ),
            'allow_full_access_roles' => !empty( $this->options['rules']['import']['allow_full_access_roles'] ),
        );
        if ( !$this->writesContent() )
        {
            return ( new expMcpDatasetPreflight( $probe ) )->check( $inventory, array(
                'mode' => $this->context->mode(), 'package_only' => true,
            ) + $roleOptions );
        }

        // Objects of this package that are in the target already with the same
        // id and remote_id (an earlier run) count as defaults: a re-import must pass.
        $defaults = expMcpDatasetPreflight::KERNEL_DEFAULT_OBJECT_IDS;
        $matched  = 0;
        if ( !empty( $inventory['objects'] ) )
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
        $preflight = new expMcpDatasetPreflight( $probe );
        $result = $preflight->check( $inventory, array(
            'mode'               => $this->context->mode(),
            'default_object_ids' => array_values( array_unique( $defaults ) ),
        ) + $roleOptions );
        return self::allowReimport( $result, $matched > 0 && $matched === count( $inventory['objects'] ) );
    }

    /**
     * A target that holds every object of the package already (same id and
     * remote_id) is a re-import of this package: objects created in between
     * (test users of step 6, an editor's content) make the target "not
     * empty", but every id is still checked for collisions one by one, so
     * that error becomes a warning. Any other error stays. Kernel-free.
     *
     * @param array $preflight expMcpDatasetPreflight::check() result
     * @param bool $reimport whether every package object is in the target already
     * @return array
     */
    public static function allowReimport( array $preflight, $reimport )
    {
        if ( !$reimport || empty( $preflight['errors'] ) )
        {
            return $preflight;
        }
        $errors = array();
        foreach ( $preflight['errors'] as $error )
        {
            if ( isset( $error['code'] ) && $error['code'] === 'target-not-empty' )
            {
                $error['code']    = 'target-not-empty-reimport';
                $error['message'] = 'The target holds this package already and further objects; continuing as a re-import (ids are checked one by one).';
                $preflight['warnings'][] = $error;
                continue;
            }
            $errors[] = $error;
        }
        $preflight['errors'] = $errors;
        $preflight['ok']     = $errors === array();
        return $preflight;
    }

    private function notificationWatermark()
    {
        $db = $this->options['db'] !== null ? $this->options['db'] : ( class_exists( 'eZDB' ) ? eZDB::instance() : null );
        if ( $db === null )
        {
            return null;
        }
        $rows = $db->arrayQuery( 'SELECT MAX(id) AS max_id FROM eznotificationevent' );
        return isset( $rows[0]['max_id'] ) ? (int)$rows[0]['max_id'] : 0;
    }

    private function setStepState( $key, $value )
    {
        $this->env->set( $key, $value );
    }

    private function runStep( $number, $budget )
    {
        $step = $this->stepObject( $number );
        if ( $step === null )
        {
            $warning = array( 'code' => 'step-unavailable', 'message' => 'This import step is not available in this installation.',
                              'context' => array( 'step' => $number ) );
            $this->context->warn( $warning['code'], $warning['message'], $warning['context'] );
            return expMcpDatasetStepResult::normalize( array( 'done' => true, 'warnings' => array( $warning ) ), $number, self::STEPS[$number] );
        }
        if ( $number === 6 && $this->context->option( 'TestUsers', null ) === null )
        {
            $this->context->warn( 'testusers-not-passed', 'The import context carries no TestUsers option; step 6 creates no users.',
                                  array( 'step' => 6 ) );
        }
        $db    = $this->stepDb();
        $level = expMcpDatasetImportGuard::transactionLevel( $db );
        $this->inStep = $number;
        try
        {
            $raw = $step->run( $this->context, $budget );
        }
        catch ( Throwable $e )
        {
            $this->inStep = null;
            $rolledBack = expMcpDatasetImportGuard::rollbackTo( $db, $level );
            return $this->failure( $number, substr( $e->getMessage(), 0, 300 ), $rolledBack );
        }
        $this->inStep = null;
        // A step that returns with a transaction it opened is a failure too:
        // the next step must never run inside it.
        if ( expMcpDatasetImportGuard::rollbackTo( $db, $level ) )
        {
            return $this->failure( $number, 'The step left a database transaction open; it was rolled back.', true );
        }
        return expMcpDatasetStepResult::normalize( $raw, $number, self::STEPS[$number] );
    }

    private function failure( $number, $error, $rolledBack )
    {
        $warning = array( 'code' => 'step-failed', 'message' => 'The import step stopped with an error.',
                          'context' => array( 'step' => $number, 'error' => $error, 'rolled_back' => (bool)$rolledBack ) );
        $this->context->warn( $warning['code'], $warning['message'], $warning['context'] );
        return expMcpDatasetStepResult::normalize( array( 'done' => false, 'warnings' => array( $warning ),
                                                          'failed' => true, 'error' => $error ), $number, self::STEPS[$number] );
    }

    /**
     * The handle the steps write through (eZDB::instance(); a test's fake).
     */
    private function stepDb()
    {
        if ( class_exists( 'eZDB' ) && method_exists( 'eZDB', 'hasInstance' ) && eZDB::hasInstance() )
        {
            return eZDB::instance();
        }
        return $this->options['db'];
    }

    /**
     * Once per importer: when the process ends inside a step (a fatal
     * error, a kill the shutdown functions still see), the audit gets a
     * line for that step.
     */
    private function registerShutdownAudit()
    {
        if ( $this->shutdownRegistered || $this->options['audit'] === null )
        {
            return;
        }
        $this->shutdownRegistered = true;
        register_shutdown_function( function ()
        {
            if ( $this->inStep !== null )
            {
                $step = $this->inStep;
                $this->inStep = null;
                $this->audit( 'dataset.import.step' . $step, 'interrupted', array( $step ), $this->context->counts() );
            }
        } );
    }

    /**
     * @return object|null
     */
    private function stepObject( $number )
    {
        if ( isset( $this->steps[$number] ) )
        {
            return $this->steps[$number];
        }
        $class = self::STEP_CLASSES[$number];
        if ( !class_exists( $class ) )
        {
            return null;
        }
        $step = is_subclass_of( $class, 'expMcpDatasetStepBase' ) ? new $class( $this->env ) : new $class();
        $this->steps[$number] = $step;
        return $step;
    }

    /**
     * Counts of a step continued over several calls add up; 'failed' and
     * 'error' are those of the latest call (a later success clears them).
     * Both arrays have the expMcpDatasetStepResult::normalize() shape.
     */
    private function mergeResult( $previous, array $result )
    {
        if ( !is_array( $previous ) )
        {
            return $result;
        }
        $previous = expMcpDatasetStepResult::normalize( $previous, $result['step'], $result['name'] );
        foreach ( $result['counts'] as $key => $value )
        {
            $previous['counts'][$key] = ( isset( $previous['counts'][$key] ) ? $previous['counts'][$key] : 0 ) + $value;
        }
        $previous['warnings'] = array_merge( $previous['warnings'], $result['warnings'] );
        $previous['done']     = $result['done'];
        $previous['cursor']   = $result['cursor'];
        $previous['failed']   = $result['failed'];
        $previous['error']    = $result['error'];
        return $previous;
    }

    private function correctSequences( $number )
    {
        $allocator = $this->context->allocator();
        if ( !$allocator->touchedTables() )
        {
            return array();
        }
        if ( $this->options['db'] === null && class_exists( 'eZDB' ) )
        {
            $allocator->setDb( eZDB::instance() );
        }
        try
        {
            return $allocator->correctSequences();
        }
        catch ( RuntimeException $e )
        {
            $this->context->warn( 'sequences-not-corrected', 'The sequences could not be corrected after this step.',
                                  array( 'step' => $number, 'error' => substr( $e->getMessage(), 0, 200 ) ) );
            return array();
        }
    }

    private function mappingAnswer()
    {
        $allocator = $this->context->allocator();
        if ( $this->context->isPreserve() )
        {
            return array( 'mapping' => null, 'unmapped' => array(), 'ini_override_proposal' => '', 'ini_override' => null );
        }
        $remap = expMcpDatasetRemap::fromAllocator( $allocator );
        $iniRefs = $this->package->readJson( 'ini_refs.json', array() );
        $override = ( new expMcpDatasetIniOverride( is_array( $iniRefs ) ? $iniRefs : array(), $remap ) )->build();
        return array(
            'mapping'               => $remap->mapping(),
            'unmapped'              => $remap->unmapped(),
            'ini_override_proposal' => $override['text'],
            'ini_override'          => array_diff_key( $override, array( 'text' => true ) ),
        );
    }

    private function restoreAllocator( array $data )
    {
        $restored = expMcpDatasetIdAllocator::fromArray( $data );
        $current  = $this->context->allocator();
        if ( $restored->mode() !== $current->mode() )
        {
            throw new InvalidArgumentException( 'The stored id mapping belongs to another mode.' );
        }
        foreach ( $restored->mapping() as $kind => $pairs )
        {
            foreach ( $pairs as $old => $new )
            {
                if ( $current->newId( $kind, $old ) === null )
                {
                    $current->record( $kind, $old, $new );
                }
            }
        }
        foreach ( $restored->touchedTables() as $table )
        {
            $current->touch( $table );
        }
        if ( isset( $data['remote'] ) && is_array( $data['remote'] ) )
        {
            foreach ( $data['remote'] as $kind => $pairs )
            {
                foreach ( $pairs as $remoteId => $new )
                {
                    if ( $current->idForRemoteId( $kind, $remoteId ) === null )
                    {
                        $old = array_search( (int)$new, $restored->mapping()[$kind] ?? array(), true );
                        if ( $old !== false )
                        {
                            $current->record( $kind, $old, $new, (string)$remoteId );
                        }
                    }
                }
            }
        }
    }

    private function audit( $action, $result, array $steps, array $counts )
    {
        $audit = $this->options['audit'];
        if ( $audit === null || !method_exists( $audit, 'record' ) )
        {
            return;
        }
        $details = (array)$this->options['audit_details'];
        $details['mode']   = $this->context->mode();
        $details['steps']  = $steps;
        $details['counts'] = $counts;
        $details['result'] = $result;
        try
        {
            $audit->record( $action, $details );
        }
        catch ( Throwable $e )
        {
            // an audit failure never fails the import that already happened
        }
    }
}
