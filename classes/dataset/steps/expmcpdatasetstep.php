<?php
/**
 * One step of a dataset import, the result it answers with, and the
 * environment the importer hands to the steps that read the package.
 *
 * The importer runs the steps in a fixed order:
 *
 *   1 meta       languages, sections, object states
 *   2 classes    class groups, classes, class attributes
 *   3 tree       objects and nodes, top-down, published
 *   4 relations  relation attributes, XML links and embeds, URL links
 *   5 roles      roles, policies, limitations, assignments
 *   6 users      test users (expMcpDatasetStepUsers)
 *   7 tables     extra tables
 *   8 finish     sequences, URL aliases, caches, search queue, PostImportTruncate[]
 *
 * **Contract of a step.** run() takes the import context and a time budget
 * in seconds (null = no limit) and answers an array of the StepResult
 * shape:
 *
 *   array(
 *     'step'     => int,               // 1..8
 *     'name'     => string,            // optional, e.g. 'tree'
 *     'done'     => bool,              // false: the budget ran out, call again
 *     'counts'   => array( string => int ),   // created, updated, skipped, ...
 *     'warnings' => array( array( 'code' => string, 'message' => string, 'context' => array ) ),
 *     'cursor'   => mixed,             // optional; where to continue (done = false)
 *     'failed'   => bool,              // set by the importer: the step stopped with an error
 *     'error'    => string|null,       // set by the importer: what stopped it
 *   )
 *
 * expMcpDatasetStepResult builds that array; a step may also return it
 * literally. Every step must be idempotent: running it again on the same
 * target creates nothing twice (records are found again by id and remote_id
 * or identifier, then updated, or left alone with the context option
 * SkipExisting). Warnings and counts carry ids and identifiers only, never
 * values. Warnings are also passed to $context->warn().
 *
 * Steps that need the package take an expMcpDatasetStepEnvironment in their
 * constructor; a step that does not (the users step) needs nothing but the
 * context.
 */
interface expMcpDatasetStep
{
    /**
     * @param expMcpDatasetImportContext $context
     * @param int|float|null $budgetSeconds null = run to the end
     * @return array the StepResult shape (see the interface comment)
     */
    public function run( expMcpDatasetImportContext $context, $budgetSeconds = null );
}

/**
 * Builder of the StepResult array.
 */
class expMcpDatasetStepResult
{
    /** @var int */
    private $step;

    /** @var string */
    private $name;

    /** @var bool */
    private $done = true;

    /** @var array */
    private $counts = array();

    /** @var array */
    private $warnings = array();

    /** @var mixed */
    private $cursor = null;

    /** @var expMcpDatasetImportContext|null */
    private $context;

    public function __construct( $step, $name, ?expMcpDatasetImportContext $context = null )
    {
        $this->step    = (int)$step;
        $this->name    = (string)$name;
        $this->context = $context;
    }

    public function count( $key, $amount = 1 )
    {
        $this->counts[$key] = ( isset( $this->counts[$key] ) ? $this->counts[$key] : 0 ) + (int)$amount;
        return $this;
    }

    /**
     * Records a warning here and in the import context (and with it the report).
     */
    public function warn( $code, $message, array $context = array() )
    {
        $this->warnings[] = array( 'code' => (string)$code, 'message' => (string)$message, 'context' => $context );
        if ( $this->context !== null )
        {
            $this->context->warn( $code, $message, $context );
        }
        return $this;
    }

    public function interrupt( $cursor )
    {
        $this->done   = false;
        $this->cursor = $cursor;
        return $this;
    }

    public function counts()
    {
        return $this->counts;
    }

    public function warnings()
    {
        return $this->warnings;
    }

    public function isDone()
    {
        return $this->done;
    }

    public function toArray()
    {
        return array(
            'step'     => $this->step,
            'name'     => $this->name,
            'done'     => $this->done,
            'counts'   => $this->counts,
            'warnings' => $this->warnings,
            'cursor'   => $this->cursor,
            'failed'   => false,
            'error'    => null,
        );
    }

    /**
     * Brings any step answer into the full shape; a step that answered
     * something else is reported as not done with a warning.
     *
     * @param mixed $result
     * @return array
     */
    public static function normalize( $result, $step, $name )
    {
        if ( $result instanceof self )
        {
            $result = $result->toArray();
        }
        if ( !is_array( $result ) )
        {
            return array(
                'step' => (int)$step, 'name' => (string)$name, 'done' => false, 'counts' => array(),
                'warnings' => array( array( 'code' => 'step-invalid-result',
                                            'message' => 'The step did not answer with a step result.', 'context' => array() ) ),
                'cursor' => null, 'failed' => true, 'error' => 'The step did not answer with a step result.',
            );
        }
        $counts = array();
        foreach ( isset( $result['counts'] ) && is_array( $result['counts'] ) ? $result['counts'] : array() as $key => $value )
        {
            $counts[(string)$key] = (int)$value;
        }
        $warnings = array();
        foreach ( isset( $result['warnings'] ) && is_array( $result['warnings'] ) ? $result['warnings'] : array() as $warning )
        {
            if ( !is_array( $warning ) )
            {
                continue;
            }
            $warnings[] = array(
                'code'    => isset( $warning['code'] ) ? (string)$warning['code'] : 'warning',
                'message' => isset( $warning['message'] ) ? (string)$warning['message'] : '',
                'context' => isset( $warning['context'] ) && is_array( $warning['context'] ) ? $warning['context'] : array(),
            );
        }
        return array(
            'step'     => (int)$step,
            'name'     => isset( $result['name'] ) && $result['name'] !== '' ? (string)$result['name'] : (string)$name,
            'done'     => !array_key_exists( 'done', $result ) || (bool)$result['done'],
            'counts'   => $counts,
            'warnings' => $warnings,
            'cursor'   => isset( $result['cursor'] ) ? $result['cursor'] : null,
            'failed'   => !empty( $result['failed'] ),
            'error'    => isset( $result['error'] ) && is_scalar( $result['error'] ) ? (string)$result['error'] : null,
        );
    }
}

/**
 * What the importer hands to the package-reading steps: the extracted
 * package, the rule values, the resumable per-step state and a clock.
 *
 * The state is a plain array the importer persists between calls (in the
 * run's state.json); steps keep their cursors there under their own key.
 */
class expMcpDatasetStepEnvironment
{
    /** @var expMcpDatasetPackageReader */
    private $package;

    /** @var array */
    private $rules;

    /** @var array */
    private $state;

    /** @var object|null eZDB-like handle */
    private $db;

    /** @var callable */
    private $clock;

    /**
     * @param expMcpDatasetPackageReader $package
     * @param array $rules expMcpDatasetRuleFile::values() or an empty array
     * @param array $state persisted state of earlier calls
     * @param object|null $db eZDB-like handle (step 7 and 8 use it; null = eZDB::instance())
     */
    public function __construct( $package, array $rules = array(), array $state = array(), $db = null )
    {
        $this->package = $package;
        $this->rules   = $rules;
        $this->state   = $state;
        $this->db      = $db;
        $this->clock   = 'microtime';
    }

    /**
     * @return expMcpDatasetPackageReader
     */
    public function package()
    {
        return $this->package;
    }

    /**
     * A rule value by section and key, e.g. rule( 'import', 'post_import_truncate', array() ).
     */
    public function rule( $section, $key, $default = null )
    {
        return isset( $this->rules[$section] ) && is_array( $this->rules[$section] ) && array_key_exists( $key, $this->rules[$section] )
            ? $this->rules[$section][$key] : $default;
    }

    public function rules()
    {
        return $this->rules;
    }

    public function get( $key, $default = null )
    {
        return array_key_exists( $key, $this->state ) ? $this->state[$key] : $default;
    }

    public function set( $key, $value )
    {
        if ( $value === null )
        {
            unset( $this->state[$key] );
        }
        else
        {
            $this->state[$key] = $value;
        }
    }

    public function state()
    {
        return $this->state;
    }

    /**
     * @return object eZDB-like handle
     */
    public function db()
    {
        return $this->db !== null ? $this->db : eZDB::instance();
    }

    public function setClock( callable $clock )
    {
        $this->clock = $clock;
    }

    public function now()
    {
        return (float)call_user_func( $this->clock, true );
    }

    /**
     * @return float|null the deadline for a budget, null for none
     */
    public function deadline( $budgetSeconds )
    {
        return $budgetSeconds === null ? null : $this->now() + (float)$budgetSeconds;
    }

    public function expired( $deadline )
    {
        return $deadline !== null && $this->now() >= $deadline;
    }
}

/**
 * Helpers shared by the package-reading steps. Kernel classes are only
 * touched inside the methods, so the class loads without the kernel.
 */
abstract class expMcpDatasetStepBase implements expMcpDatasetStep
{
    /** @var expMcpDatasetStepEnvironment */
    protected $env;

    public function __construct( expMcpDatasetStepEnvironment $env )
    {
        $this->env = $env;
    }

    /**
     * The raw row of a persistent object by its conditions, without any
     * join or cache (a free-id check must see every row).
     *
     * @return array|null
     */
    protected static function rawRow( array $definition, array $conditions )
    {
        $row = eZPersistentObject::fetchObject( $definition, null, $conditions, false );
        return is_array( $row ) ? $row : null;
    }

    /**
     * The target id of a package id: the allocator's mapping, in preserve
     * mode the id itself, in remap mode the id itself only when the package
     * does not carry that record (a kernel default of the target).
     *
     * @param bool $inPackage whether the package carries the record
     * @return int|null
     */
    protected static function targetIdOf( expMcpDatasetImportContext $context, $kind, $oldId, $inPackage )
    {
        $oldId  = (int)$oldId;
        $mapped = $context->allocator()->newId( $kind, $oldId );
        if ( $mapped !== null )
        {
            return $mapped;
        }
        if ( $context->isPreserve() || !$inPackage )
        {
            return $oldId;
        }
        return null;
    }

    /**
     * The denied datatypes among the attributes of a target class. Objects
     * of such a class (a user class: ezuser) are never created or written
     * by an import: publishing runs every attribute's onPublish().
     *
     * @param eZContentClass|null $class
     * @return string[]
     */
    protected static function deniedDatatypesOfClass( $class )
    {
        if ( !is_object( $class ) )
        {
            return array();
        }
        $datatypes = array();
        foreach ( $class->fetchAttributes() as $attribute )
        {
            $datatypes[] = (string)$attribute->attribute( 'data_type_string' );
        }
        return expMcpDatasetImportGuard::deniedAmong( $datatypes );
    }

    /**
     * Whether objects of a target class must not be written (see deniedDatatypesOfClass()).
     *
     * @param eZContentClass|null $class
     */
    protected static function isAccountClass( $class )
    {
        return self::deniedDatatypesOfClass( $class ) !== array();
    }

    /**
     * Decodes a list file of the package (sections.json, ...); a missing
     * file is an empty list.
     */
    protected function packageList( $relative )
    {
        $list = $this->env->package()->readJson( $relative, array() );
        if ( !is_array( $list ) )
        {
            throw new RuntimeException( "{$relative} is not a JSON list." );
        }
        foreach ( $list as $row )
        {
            if ( !is_array( $row ) )
            {
                throw new RuntimeException( "{$relative} holds an entry that is not a JSON object." );
            }
        }
        return $list;
    }
}
