<?php
/**
 * Shared state of one dataset import, handed to every import component.
 *
 * The importer builds one context per run and passes it to the object
 * factory, the publisher, the steps and the preflight. Nothing in here talks
 * to the kernel: it is a plain holder, so the kernel-free unit tests can
 * build it without a database.
 *
 * What it carries:
 *
 *   - mode            'preserve' (keep the package's ids) or 'remap' (let the
 *                     kernel allocate ids and record the mapping);
 *   - allocator       the expMcpDatasetIdAllocator of this run (id decisions,
 *                     remote_id map, tables touched with fixed ids);
 *   - options         import switches from the rule file's [Import] block and
 *                     the entry point: RunEditHandlers (bool, default false),
 *                     DisableWorkflows (bool, default true), OwnerId (int, the
 *                     placeholder owner/creator of every imported object,
 *                     never a source user id), SkipExisting (bool),
 *                     TestUsers (step 6), ProtectedIdentity (int[]: the
 *                     importing account and its groups; step 5 never
 *                     changes a role they hold);
 *   - package         the package shim datatypes expect from an eZPackage
 *                     (appendSimpleFile()/simpleFilePath();
 *                     expMcpDatasetPackageShim), or null when the package
 *                     carries no files;
 *   - report          optional expMcpDatasetReport. Entries are always
 *                     collected here as well, so a caller without a report
 *                     still sees them; when a report is set they are also
 *                     forwarded to it (warn(), rejectedValue(), count()).
 *
 * Entries never carry values, only ids, identifiers and fixed wording, the
 * same rule expMcpDatasetReport enforces.
 */
class expMcpDatasetImportContext
{
    const MODE_PRESERVE = 'preserve';
    const MODE_REMAP    = 'remap';

    /** @var string */
    private $mode;

    /** @var expMcpDatasetIdAllocator */
    private $allocator;

    /** @var array */
    private $options;

    /** @var object|null */
    private $package = null;

    /** @var object|null */
    private $report = null;

    /** @var array */
    private $warnings = array();

    /** @var array */
    private $rejected = array();

    /** @var array */
    private $counts = array();

    /**
     * @param string $mode 'preserve' or 'remap'
     * @param expMcpDatasetIdAllocator $allocator
     * @param array $options see the class comment
     */
    public function __construct( $mode, expMcpDatasetIdAllocator $allocator, array $options = array() )
    {
        if ( $mode !== self::MODE_PRESERVE && $mode !== self::MODE_REMAP )
        {
            throw new InvalidArgumentException( "Unknown import mode '{$mode}'; expected 'preserve' or 'remap'." );
        }
        if ( $allocator->mode() !== $mode )
        {
            throw new InvalidArgumentException( "The id allocator runs in mode '{$allocator->mode()}', the import in '{$mode}'." );
        }
        $this->mode      = $mode;
        $this->allocator = $allocator;
        $this->options   = $options + array(
            'RunEditHandlers'  => false,
            'DisableWorkflows' => true,
            'OwnerId'          => 14,
            'SkipExisting'     => false,
        );
    }

    public function mode()
    {
        return $this->mode;
    }

    public function isPreserve()
    {
        return $this->mode === self::MODE_PRESERVE;
    }

    /**
     * @return expMcpDatasetIdAllocator
     */
    public function allocator()
    {
        return $this->allocator;
    }

    public function option( $name, $default = null )
    {
        return array_key_exists( $name, $this->options ) ? $this->options[$name] : $default;
    }

    public function options()
    {
        return $this->options;
    }

    /**
     * @param object|null $package anything with appendSimpleFile()/simpleFilePath()
     */
    public function setPackage( $package )
    {
        $this->package = $package;
    }

    public function package()
    {
        return $this->package;
    }

    /**
     * @param object|null $report expMcpDatasetReport or a compatible object
     */
    public function setReport( $report )
    {
        $this->report = $report;
    }

    public function report()
    {
        return $this->report;
    }

    /**
     * @param string $code short machine code, e.g. 'node-parent-missing'
     * @param string $message fixed wording, no values
     * @param array $context ids and identifiers only
     */
    public function warn( $code, $message, array $context = array() )
    {
        $this->warnings[] = array( 'code' => $code, 'message' => $message, 'context' => $context );
        if ( $this->report !== null && method_exists( $this->report, 'warn' ) )
        {
            $this->report->warn( $code, $message, $context );
        }
    }

    /**
     * A value the target refused: the source value was not empty, the
     * attribute is empty after setting it. Never silently dropped.
     */
    public function rejectValue( $objectId, $classIdentifier, $attributeIdentifier, $reason )
    {
        $this->rejected[] = array(
            'object_id' => (int)$objectId,
            'class'     => (string)$classIdentifier,
            'attribute' => (string)$attributeIdentifier,
            'reason'    => (string)$reason,
        );
        if ( $this->report !== null && method_exists( $this->report, 'rejectedValue' ) )
        {
            $this->report->rejectedValue( $objectId, $classIdentifier, $attributeIdentifier, $reason );
        }
    }

    public function count( $key, $amount = 1 )
    {
        $this->counts[$key] = ( isset( $this->counts[$key] ) ? $this->counts[$key] : 0 ) + $amount;
        if ( $this->report !== null && method_exists( $this->report, 'count' ) )
        {
            $this->report->count( $key, $amount );
        }
    }

    public function warnings()
    {
        return $this->warnings;
    }

    public function rejected()
    {
        return $this->rejected;
    }

    public function counts()
    {
        return $this->counts;
    }
}
