<?php
/**
 * exp_content_write — creates, updates and deletes content.
 *
 * Every operation runs as the configured write account and is checked against
 * that account's own eZUser/eZRole policies before anything is touched.
 *
 * Deletion has an extra rail: removing a node removes its whole subtree, and
 * the size of that subtree is not obvious from the node itself. The tool
 * therefore counts first and refuses to delete more than a threshold unless
 * the caller confirms the count it was told.
 *
 * "upsert" is the idempotent import path: an object is found by its remote
 * id and updated (only when a given value differs; equal values publish no
 * new version), or created when no object has that remote id. It takes a
 * batch ("items"), processed in order, each item on its own.
 *
 * "prune" is the other half of a feed import: it moves the objects whose
 * remote id is no longer in the source to the trash, inside a narrow scope
 * (subtree, classes, remote id prefix), after a dry run and a confirmed count.
 */
require_once __DIR__ . '/../expmcpfilesource.php';
require_once __DIR__ . '/../expmcpcontentwritefiles.php';

class expMcpContentWriteTool extends expMcpToolBase
{
    // File sources ({"source": ...} values, images in rich text).
    use expMcpContentWriteFiles;

    /** Subtree size above which deletion needs explicit confirmation. */
    private const DELETE_CONFIRM_THRESHOLD = 1;

    /** create/upsert: how attribute values are read. */
    const FORMATS = array( 'string', 'serialized', 'html', 'markdown' );

    /** Formats converted to the rich text datatype's XML (expMcpRichTextConverter). */
    const RICH_FORMATS = array( 'html', 'markdown' );

    /** upsert: what happens to an object that exists already. */
    const IF_EXISTS = array( 'update', 'skip' );

    /** upsert: the per-item outcomes, in the order of the summary. */
    const OUTCOMES = array( 'create', 'update', 'unchanged', 'skip', 'error' );

    /** The values of eZContentObject::STATUS_PUBLISHED and STATUS_ARCHIVED (in the trash). */
    const OBJECT_PUBLISHED = 1;
    const OBJECT_ARCHIVED  = 2;

    /**
     * upsert: datatypes whose current toString() and new fromString() text
     * are compared in a normalized form (normalizedValue()), because the
     * kernel stores a different text than it was given ("007" as 7, "1.50"
     * as 1.5, a time as seconds of the day). Every other datatype is
     * compared as text (or canonical XML).
     */
    const NORMALIZED_DATATYPES = array(
        'ezboolean', 'ezinteger', 'ezobjectrelation', 'ezdate', 'ezdatetime', 'ezfloat', 'ezprice', 'eztime',
        'ezselection', 'ezobjectrelationlist', 'ezkeyword',
    );

    /** upsert: rich text datatypes, compared as canonical XML. */
    const XML_DATATYPES = array( 'ezxmltext', 'ezrichtext' );

    /** ezcontentobject.remote_id is varchar(100). */
    const REMOTE_ID_MAX = 100;

    /** upsert: [ToolSettings] ContentWriteMaxItems when it is not set. */
    const DEFAULT_MAX_ITEMS = 50;

    /** prune: [ToolSettings] ContentWritePruneMax when it is not set. */
    const DEFAULT_PRUNE_MAX = 50;

    /** prune: [ToolSettings] ContentWritePruneKeepMax when it is not set. */
    const DEFAULT_PRUNE_KEEP_MAX = 5000;

    /** prune: the shortest remote id prefix accepted. */
    const PRUNE_MIN_PREFIX = 3;

    /** The fields of one upsert item. */
    const ITEM_FIELDS = array(
        'remote_id', 'class_identifier', 'parent_node_id', 'parent_remote_id', 'attributes', 'language', 'format',
        'if_exists', 'additional_parent_node_ids', 'additional_parent_remote_ids', 'hidden', 'priority', 'section_id',
    );

    /** @var expMcpWriteGuard */
    private $guardian;

    public function __construct(
        expMcpSecurity $security,
        Psr\Log\LoggerInterface $logger,
        $siteAccess,
        eZINI $ini,
        expMcpWriteGuard $guardian
    ) {
        parent::__construct( $security, $logger, $siteAccess, $ini, $guardian );
        $this->guardian = $guardian;
    }

    public static function description()
    {
        return 'Creates, updates or deletes content. WRITES TO THE CMS. Runs as the configured write '
             . 'account and is refused if that account lacks the permission. Deleting a node deletes '
             . 'its entire subtree: the tool reports the node count and requires "confirm_nodes" to '
             . 'match before removing more than one node. Use exp_content_get first to see current values. '
             . 'create: "object_id" and "node_id" fix the ids of the new object and its main node (only when '
             . 'free; a fixed-id create skips workflows and notifications, like a dataset import); "format": '
             . '"serialized" takes each attribute value as the ezobject:attribute XML of a package export instead '
             . 'of the fromString() text; "html" / "markdown" convert the value to the XML of a rich text attribute '
             . '(other datatypes take the text as "string"). A value the datatype rejects is reported in "errors" and '
             . 'nothing is created. upsert: finds the object by "remote_id" and updates it (if_exists "update", the '
             . 'default; an update whose values equal the current ones publishes no new version and reports '
             . '"unchanged") or leaves it ("skip"), and creates it below "parent_node_id" / "parent_remote_id" when no '
             . 'object has that remote id. Never moves an existing object. "items" runs a batch of upserts in order '
             . '(capped by [ToolSettings] ContentWriteMaxItems), each item on its own; "dry_run" reports the plan per '
             . 'item without writing. Attributes given as null are not touched; an empty string clears. prune: moves to the '
             . 'trash the objects below "parent_node_id" of the given classes whose remote id starts with '
             . '"remote_id_prefix" and is not in "keep_remote_ids"; without confirmation it lists them with "count" '
             . 'and "plan_hash", with "confirm_objects" and "confirm_plan" equal to those it removes exactly that list '
             . '(at most [ToolSettings] ContentWritePruneMax per call).';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array(
                    'type'        => 'string',
                    'enum'        => array( 'create', 'update', 'upsert', 'delete', 'prune' ),
                    'description' => 'Operation to perform.',
                ),
                'parent_node_id' => array(
                    'type'        => 'integer',
                    'description' => 'create/upsert: node to create below. prune: the subtree to prune (required).',
                ),
                'class_identifier' => array(
                    'type'        => 'string',
                    'description' => 'create/upsert: content class identifier. upsert: an existing object of another class is an error. '
                                   . 'prune: the one class to prune (or "class_identifiers").',
                ),
                'node_id'   => array( 'type' => 'integer', 'description' => 'update/delete: target node. create: the id of the new main node, only if free.' ),
                'object_id' => array( 'type' => 'integer', 'description' => 'update: target object. create: the id of the new object, only if free.' ),
                'remote_id' => array( 'type' => 'string',  'description' => 'update: target by remote id. create: remote id to assign. upsert: the object\'s remote id (required). At most 100 characters, no whitespace.' ),
                'attributes' => array(
                    'type'                 => 'object',
                    'description'          => 'create/update/upsert: attribute values keyed by attribute identifier. update/upsert: '
                                            . 'null leaves the attribute untouched, an empty string clears it. ezimage, ezbinaryfile, '
                                            . 'ezmedia: also {"source": "<absolute path or http(s) URL>", "alt": "...", "filename": "..."}, '
                                            . 'read only from [FileImport] AllowedDirectories[] / AllowedHosts[] (off by default); upsert '
                                            . 'compares such a file by sha1.',
                    'additionalProperties' => true,
                ),
                'language' => array(
                    'type'        => 'string',
                    'description' => 'create/update/upsert: language code of this installation, e.g. "ger-DE". create defaults to the '
                                   . 'siteaccess language; update and upsert change the object\'s initial language unless one is '
                                   . 'given (upsert: a language the object lacks is added as a translation; values are only '
                                   . 'compared within the same language).',
                ),
                'move_to_trash' => array(
                    'type'        => 'boolean',
                    'description' => 'delete: move to trash instead of removing permanently. Default true.',
                ),
                'confirm_nodes' => array(
                    'type'        => 'integer',
                    'description' => 'delete: the node count reported by a previous unconfirmed call. '
                                   . 'Required when the subtree holds more than one node.',
                ),
                'format' => array(
                    'type'        => 'string',
                    'enum'        => self::FORMATS,
                    'description' => 'create/upsert (update: not "serialized"): how "attributes" values are read. '
                                   . '"string" (default): the fromString() text of the datatype. "serialized": the '
                                   . 'ezobject:attribute XML element of a package export (serializeContentObjectAttribute()). '
                                   . '"html" / "markdown": converted to the XML of a rich text attribute; other datatypes '
                                   . 'take the text as with "string".',
                ),
                'parent_remote_id' => array(
                    'type'        => 'string',
                    'description' => 'upsert: the parent by its OBJECT remote id (its main node); may name an object created '
                                   . 'by an earlier item of the same batch.',
                ),
                'if_exists' => array(
                    'type'        => 'string',
                    'enum'        => self::IF_EXISTS,
                    'description' => 'upsert: "update" (default) changes an existing object where values differ, "skip" leaves it.',
                ),
                'items' => array(
                    'type'        => 'array',
                    'description' => 'upsert: a batch, processed in order, each item on its own (one failing item does not '
                                   . 'stop the others). At most [ToolSettings] ContentWriteMaxItems items. "language", '
                                   . '"format" and "if_exists" given outside the items are defaults for every item.',
                    'items'       => self::itemSchema(),
                ),
                'dry_run' => array(
                    'type'        => 'boolean',
                    'description' => 'upsert: report the plan per item (create/update/unchanged/skip/error) without writing. Default false.',
                ),
            ) + self::pruneSchema() + self::placementSchema(),
            'required'             => array( 'action' ),
            'additionalProperties' => false,
        );
    }

    /**
     * The placement fields of create and upsert (top level and per item).
     */
    private static function placementSchema()
    {
        return array(
            'additional_parent_node_ids' => array(
                'type'        => 'array',
                'items'       => array( 'type' => 'integer' ),
                'description' => 'create/upsert: further locations below these nodes (added if missing, never removed).',
            ),
            'additional_parent_remote_ids' => array(
                'type'        => 'array',
                'items'       => array( 'type' => 'string' ),
                'description' => 'create/upsert: further locations below the main nodes of these objects (object remote ids).',
            ),
            'hidden' => array(
                'type'        => 'boolean',
                'description' => 'create/upsert: hide (true) or reveal (false) the main node, as exp_location_write hide/unhide.',
            ),
            'priority' => array(
                'type'        => 'integer',
                'minimum'     => -2147483648,
                'maximum'     => 2147483647,
                'description' => 'create/upsert: priority of the main node, as exp_location_write set_priority.',
            ),
            'section_id' => array(
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'create/upsert: section of the object, as exp_content_meta_write set_section.',
            ),
        );
    }

    /**
     * The fields of prune.
     */
    private static function pruneSchema()
    {
        return array(
            'class_identifiers' => array(
                'type'        => 'array',
                'items'       => array( 'type' => 'string' ),
                'description' => 'prune: the classes to prune, instead of one "class_identifier".',
            ),
            'remote_id_prefix' => array(
                'type'        => 'string',
                'minLength'   => self::PRUNE_MIN_PREFIX,
                'description' => 'prune: only objects whose remote id starts with this prefix (required, at least 3 characters, '
                               . 'not only hexadecimal digits: the kernel\'s own remote ids are md5 hashes).',
            ),
            'keep_remote_ids' => array(
                'type'        => 'array',
                'items'       => array( 'type' => 'string' ),
                'description' => 'prune: the remote ids that stay, i.e. those still in the source (required; an empty list '
                               . 'must be given explicitly and marks every object in scope). At most [ToolSettings] '
                               . 'ContentWritePruneKeepMax entries.',
            ),
            'confirm_objects' => array(
                'type'        => 'integer',
                'minimum'     => 0,
                'description' => 'prune: the "count" of the previous call without it; then the listed objects are moved to the trash. '
                               . 'Only together with "confirm_plan".',
            ),
            'confirm_plan' => array(
                'type'        => 'string',
                'description' => 'prune: the "plan_hash" of the previous call without confirmation. A different set of '
                               . 'candidates now (even of the same count) is refused, nothing removed.',
            ),
        );
    }

    /**
     * One item of an upsert batch.
     */
    private static function itemSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'remote_id'        => array( 'type' => 'string', 'description' => 'The object\'s remote id (required).' ),
                'class_identifier' => array( 'type' => 'string', 'description' => 'Content class (required).' ),
                'parent_node_id'   => array( 'type' => 'integer', 'description' => 'Node to create below.' ),
                'parent_remote_id' => array( 'type' => 'string', 'description' => 'Parent by object remote id (its main node).' ),
                'attributes'       => array( 'type' => 'object', 'additionalProperties' => true,
                                             'description' => 'Values by attribute identifier; null: untouched, "": cleared.' ),
                'language'         => array( 'type' => 'string' ),
                'format'           => array( 'type' => 'string', 'enum' => self::FORMATS ),
                'if_exists'        => array( 'type' => 'string', 'enum' => self::IF_EXISTS ),
            ) + self::placementSchema(),
            'required'             => array( 'remote_id', 'class_identifier' ),
            'additionalProperties' => false,
        );
    }

    public function run(
        $action,
        $parent_node_id = null,
        $class_identifier = null,
        $node_id = null,
        $object_id = null,
        $remote_id = null,
        $attributes = null,
        $language = null,
        $move_to_trash = null,
        $confirm_nodes = null,
        $format = null,
        $parent_remote_id = null,
        $if_exists = null,
        $items = null,
        $dry_run = null,
        $additional_parent_node_ids = null,
        $additional_parent_remote_ids = null,
        $hidden = null,
        $priority = null,
        $section_id = null,
        $class_identifiers = null,
        $remote_id_prefix = null,
        $keep_remote_ids = null,
        $confirm_objects = null,
        $confirm_plan = null
    ) {
        $placement = array(
            'additional_parent_node_ids'   => $additional_parent_node_ids,
            'additional_parent_remote_ids' => $additional_parent_remote_ids,
            'hidden'                       => $hidden,
            'priority'                     => $priority,
            'section_id'                   => $section_id,
        );
        $prune = array(
            'class_identifiers' => $class_identifiers,
            'remote_id_prefix'  => $remote_id_prefix,
            'keep_remote_ids'   => $keep_remote_ids,
            'confirm_objects'   => $confirm_objects,
            'confirm_plan'      => $confirm_plan,
        );

        return $this->guard( function () use (
            $action, $parent_node_id, $class_identifier, $node_id, $object_id,
            $remote_id, $attributes, $language, $move_to_trash, $confirm_nodes, $format,
            $parent_remote_id, $if_exists, $items, $dry_run, $placement, $prune
        ) {
            try
            {
                // Arguments that only upsert knows are refused elsewhere:
                // a create that was meant as a dry run must not write.
                if ( $action !== 'upsert' )
                {
                    foreach ( array( 'items' => $items, 'dry_run' => $dry_run, 'parent_remote_id' => $parent_remote_id,
                                     'if_exists' => $if_exists ) as $key => $value )
                    {
                        if ( $value !== null )
                        {
                            return array( 'error' => "\"{$key}\" belongs to action upsert, not {$action}." );
                        }
                    }
                }
                if ( $action !== 'create' && $action !== 'upsert' && array_filter( $placement, 'is_null' ) !== $placement )
                {
                    return array( 'error' => 'additional_parent_node_ids, additional_parent_remote_ids, hidden, priority and '
                                           . "section_id belong to create and upsert, not {$action}." );
                }

                if ( $action !== 'prune' )
                {
                    foreach ( $prune as $key => $value )
                    {
                        if ( $value !== null )
                        {
                            return array( 'error' => "\"{$key}\" belongs to action prune, not {$action}." );
                        }
                    }
                }

                switch ( $action )
                {
                    case 'create':
                        return $this->withFileReports( $this->create( $parent_node_id, $class_identifier, (array)$attributes, $language,
                                                                      $remote_id, $object_id, $node_id, $format, $placement ) );

                    case 'update':
                        return $this->withFileReports( $this->update( $node_id, $object_id, $remote_id, (array)$attributes, $format, $language ) );

                    case 'upsert':
                        return $this->upsert(
                            array(
                                'remote_id'        => $remote_id,
                                'class_identifier' => $class_identifier,
                                'parent_node_id'   => $parent_node_id,
                                'parent_remote_id' => $parent_remote_id,
                                'attributes'       => $attributes,
                            ) + $placement,
                            array( 'language' => $language, 'format' => $format, 'if_exists' => $if_exists ),
                            $items,
                            (bool)$dry_run,
                            array( 'node_id' => $node_id, 'object_id' => $object_id, 'move_to_trash' => $move_to_trash,
                                   'confirm_nodes' => $confirm_nodes )
                        );

                    case 'delete':
                        return $this->delete( $node_id, $move_to_trash, $confirm_nodes );

                    case 'prune':
                        return $this->prune(
                            $parent_node_id,
                            $class_identifier,
                            $prune,
                            array( 'node_id' => $node_id, 'object_id' => $object_id, 'remote_id' => $remote_id,
                                   'attributes' => $attributes, 'language' => $language, 'move_to_trash' => $move_to_trash,
                                   'confirm_nodes' => $confirm_nodes, 'format' => $format )
                        );

                    default:
                        return array( 'error' => "Unknown action '{$action}'. Use create, update, upsert, delete or prune." );
                }
            }
            catch ( RuntimeException $e )
            {
                // Permission and validation failures are ordinary outcomes and
                // are reported as data, so the agent can adjust rather than
                // treat them as a transport error.
                return $this->withFileReports( array( 'error' => $e->getMessage() ) );
            }
            finally
            {
                // Temporary files of file sources never outlive the call.
                $this->releaseFiles();
            }
        } );
    }

    // ── create ───────────────────────────────────────────────────────────────

    /**
     * Creates and publishes an object.
     *
     * Every attribute value is checked before anything is written: an
     * unknown attribute, a value that is no text, a serialized value that is
     * no ezobject:attribute element of the attribute's datatype. Then the
     * values are set; a value that was not empty and leaves the attribute
     * without content (or that the datatype's fromString() refused) is
     * rejected. One rejected value rolls the whole create back: the answer
     * lists them in "errors" with "performed": false, and nothing is
     * published or left behind as a draft.
     *
     * Without "object_id"/"node_id" the object is published through the
     * kernel's content/publish operation, as before (workflows, search,
     * notifications). With either of them it goes through the dataset
     * import's object factory and publisher (expMcpDatasetObjectFactory,
     * expMcpDatasetPublisher): the ids are preset before the first store(),
     * checked free first (a preset key that exists would be UPDATEd, i.e.
     * overwritten), the publish skips workflow triggers and notifications,
     * the sequences of ezcontentobject and ezcontentobject_tree are corrected
     * afterwards (outside the transaction), and the object is handed to the
     * search engine. When only one of the two ids is given, the other is the
     * next free one (highest id + 1).
     */
    private function create( $parentNodeId, $classIdentifier, array $attributes, $language, $remoteId, $objectId, $nodeId, $format,
                             array $placement = array() )
    {
        if ( $parentNodeId === null || $classIdentifier === null )
        {
            return array( 'error' => 'create requires "parent_node_id" and "class_identifier".' );
        }

        if ( $attributes === array() )
        {
            return array( 'error' => 'create requires at least one entry in "attributes".' );
        }

        $format = $format === null ? 'string' : (string)$format;
        if ( !in_array( $format, self::FORMATS, true ) )
        {
            return array( 'error' => "Unknown format '{$format}'.", 'available' => self::FORMATS );
        }

        $parentNode = eZContentObjectTreeNode::fetch( (int)$parentNodeId );
        if ( !$parentNode instanceof eZContentObjectTreeNode )
        {
            return array( 'error' => "Parent node {$parentNodeId} does not exist." );
        }

        $class = $this->contentClass( (string)$classIdentifier );
        if ( !$class instanceof eZContentClass )
        {
            return array( 'error' => "Unknown content class '{$classIdentifier}'." );
        }

        $unknown = $this->unknownAttributes( $class, $attributes );
        if ( $unknown !== array() )
        {
            return array(
                'error'     => 'Unknown attributes for class ' . $classIdentifier . ': ' . implode( ', ', $unknown ),
                'available' => $this->attributeIdentifiers( $class ),
            );
        }

        $placementError = self::placementError( $placement );
        if ( $placementError !== null )
        {
            return array( 'error' => $placementError );
        }

        $types = $this->classAttributeTypes( $class );
        list( $attributes, $fileErrors ) = $this->takeFileValues( $attributes, $types, $format );
        // Plan mode: no download, no image object, no ezurl row before the checks below.
        list( $values, $errors, $warnings ) = $this->planValues( $attributes, $format, $types, false );
        $errors = array_merge( $fileErrors, $errors );
        if ( $errors !== array() )
        {
            return self::rejectedAnswer( $errors, 'checked before anything was written' );
        }
        $writeFormat = self::writeFormat( $format );

        $remoteId = ( $remoteId !== null && $remoteId !== '' ) ? $remoteId : null;
        $refusal  = $remoteId !== null ? self::remoteIdRefusal( $remoteId, 'remote_id' ) : null;
        if ( $refusal === null && $language !== null && $language !== '' )
        {
            $refusal = $this->languageRefusal( $language );
        }
        if ( $refusal !== null )
        {
            return array( 'error' => $refusal );
        }
        if ( $remoteId !== null && $this->objectRemoteIdTaken( $remoteId ) )
        {
            return array( 'error' => "An object with remote_id '{$remoteId}' exists already. Use a different remote_id, or "
                                   . 'update that object.' );
        }
        $fixed = $this->fixedIds( $objectId, $nodeId );

        // The policy is checked for the language the object is created in,
        // as content/edit does; the kernel's default when none is given.
        $language      = ( $language !== null && $language !== '' ) ? (string)$language : null;
        $checkLanguage = $language !== null ? $language : eZContentObject::defaultLanguage();
        $this->guardian->assertCanCreate( $parentNode, $class, $checkLanguage );

        list( $values, $fileErrors ) = $this->materializeFiles( $values, null, null, false, false );
        if ( $fileErrors !== array() )
        {
            return self::rejectedAnswer( $fileErrors, 'nothing was written' );
        }
        list( $values, $richErrors, $warnings ) = $this->realizeRichValues( $values, $warnings );
        if ( $richErrors !== array() )
        {
            return self::rejectedAnswer( $richErrors, 'nothing was written' );
        }

        $result = $fixed === null
            ? $this->createThroughKernel( $parentNode, $class, $values, $writeFormat, $language, $remoteId )
            : $this->createWithFixedIds( $parentNode, $class, $values, $writeFormat, $checkLanguage, $remoteId,
                                         $fixed['object_id'], $fixed['node_id'] );

        if ( !empty( $result['rejected'] ) )
        {
            return self::rejectedAnswer( $result['rejected'], 'the create was rolled back' )
                + array_intersect_key( $result, array( 'cleanup' => true, 'orphan_files' => true ) );
        }

        $newObjectId = (int)$result['object_id'];
        $this->guardian->audit( 'content.create', array(
            'object_id' => $newObjectId,
            'class'     => (string)$classIdentifier,
            'parent'    => (int)$parentNodeId,
            'format'    => $format,
            'fixed_ids' => $fixed !== null,
        ) );
        $this->guardian->invalidate( array( $newObjectId ) );

        $answer = array(
            'action'    => 'create',
            'performed' => true,
            'object_id' => $newObjectId,
            'node_id'   => isset( $result['node_id'] ) ? (int)$result['node_id'] : null,
            'name'      => isset( $result['name'] ) ? (string)$result['name'] : null,
            'remote_id' => isset( $result['remote_id'] ) ? (string)$result['remote_id'] : null,
        );
        if ( $fixed !== null )
        {
            $answer['fixed_ids'] = array(
                'object_id' => $fixed['object_id'],
                'node_id'   => $fixed['node_id'],
                'next_free' => $fixed['next_free'],
            );
            $answer['note'] = 'Published without workflows and notifications (fixed ids); the object was queued for the search index.';
        }
        foreach ( array( 'sequences', 'status' ) as $key )
        {
            if ( isset( $result[$key] ) )
            {
                $answer[$key] = $result[$key];
            }
        }
        if ( $warnings !== array() )
        {
            $answer['warnings'] = $warnings;
        }
        if ( self::hasPlacement( $placement ) )
        {
            $known = array();
            $answer['placement'] = $this->applyPlacement( $placement, $newObjectId, false, $known );
        }

        return $answer;
    }

    /**
     * Checks every value before a write and turns it into the form the
     * create paths take: text for "string", the XML for "serialized".
     * "html" and "markdown" are converted to the XML of a rich text
     * attribute by $converter (a class with the static methods
     * supportsDatatype() and convert(), normally expMcpRichTextConverter);
     * other datatypes take the text as with "string". A conversion error
     * rejects that value, conversion warnings are returned.
     *
     * @param array       $types     attribute identifier => datatype string
     * @param string|null $converter class name of the rich text converter, null when there is none
     * @param callable|null $imageResolver the converter's "images" option, null: images become links
     * @return array( array identifier => string, array errors, array warnings )
     */
    public static function prepareValues( array $attributes, $format, array $types, $converter = null, $dryRun = false,
                                          $imageResolver = null )
    {
        $values   = array();
        $errors   = array();
        $warnings = array();
        $rich     = in_array( $format, self::RICH_FORMATS, true );
        foreach ( $attributes as $identifier => $value )
        {
            $identifier = (string)$identifier;
            if ( $rich )
            {
                if ( $converter === null )
                {
                    $errors[] = array( 'attribute' => $identifier,
                                       'reason'    => "format \"{$format}\" needs the rich text converter (expMcpRichTextConverter), "
                                                    . 'which is not installed' );
                    continue;
                }
                $type = isset( $types[$identifier] ) ? (string)$types[$identifier] : '';
                if ( $type !== '' && $converter::supportsDatatype( $type ) )
                {
                    if ( !is_string( $value ) )
                    {
                        $errors[] = array( 'attribute' => $identifier, 'reason' => "format \"{$format}\" needs the text as a string" );
                        continue;
                    }
                    // A dry run must not register link URLs in ezurl.
                    // $imageResolver: images in the text become image objects
                    // (expMcpContentWriteFiles::imageResolver()).
                    $converted = $converter::convert( $value, $format, $type, array( 'dry_run' => (bool)$dryRun )
                                                      + ( $imageResolver !== null ? array( 'images' => $imageResolver ) : array() ) );
                    foreach ( (array)( $converted['warnings'] ?? array() ) as $warning )
                    {
                        $warnings[] = array( 'attribute' => $identifier, 'code' => 'conversion', 'message' => (string)$warning );
                    }
                    $conversionErrors = (array)( $converted['errors'] ?? array() );
                    if ( $conversionErrors === array() && !is_string( $converted['xml'] ?? null ) )
                    {
                        $conversionErrors[] = 'the converter returned no XML';
                    }
                    if ( $conversionErrors !== array() )
                    {
                        $errors[] = array( 'attribute' => $identifier,
                                           'reason'    => "format \"{$format}\" not converted: " . implode( '; ', array_map( 'strval', $conversionErrors ) ) );
                        continue;
                    }
                    $values[$identifier] = $converted['xml'];
                    continue;
                }
                // Not rich text: the text as with "string", below.
            }

            if ( $format === 'serialized' )
            {
                if ( !is_string( $value ) || trim( $value ) === '' )
                {
                    $errors[] = array( 'attribute' => $identifier, 'reason' => 'format "serialized" needs the ezobject:attribute XML as a string' );
                    continue;
                }
                $node = self::attributeElement( $value );
                if ( $node === null )
                {
                    $errors[] = array( 'attribute' => $identifier, 'reason' => 'the value is no well-formed ezobject:attribute XML element' );
                    continue;
                }
                $type = (string)$node->getAttribute( 'type' );
                if ( $type !== '' && isset( $types[$identifier] ) && $type !== $types[$identifier] )
                {
                    $errors[] = array( 'attribute' => $identifier,
                                       'reason'    => "the serialized value is of datatype {$type}, the attribute is {$types[$identifier]}" );
                    continue;
                }
                $values[$identifier] = $value;
                continue;
            }

            if ( is_bool( $value ) )
            {
                $value = $value ? '1' : '0';
            }
            elseif ( is_int( $value ) || is_float( $value ) )
            {
                $value = (string)$value;
            }
            elseif ( $value === null )
            {
                $value = '';
            }
            if ( !is_string( $value ) )
            {
                $errors[] = array( 'attribute' => $identifier,
                                   'reason'    => 'format "string" needs text (the fromString() form of the datatype), not a list or object' );
                continue;
            }
            if ( isset( $types[$identifier] ) && $types[$identifier] === 'ezboolean' )
            {
                // The kernel stores data_int with sprintf( '%d' ): "true"
                // would become 0. The words are taken for what they say.
                $word = strtolower( trim( $value ) );
                if ( is_numeric( $word ) )
                {
                    $word = (int)$word !== 0 ? '1' : '0';
                }
                if ( in_array( $word, array( '1', 'true', 'yes', 'on' ), true ) )
                {
                    $value = '1';
                }
                elseif ( in_array( $word, array( '0', 'false', 'no', 'off', '' ), true ) )
                {
                    $value = '0';
                }
                else
                {
                    $errors[] = array( 'attribute' => $identifier, 'reason' => 'ezboolean takes a number (0 is false), true/false, yes/no or on/off' );
                    continue;
                }
            }
            $values[$identifier] = $value;
        }

        return array( $values, $errors, $warnings );
    }

    /**
     * The format the values are written in once prepareValues() ran: the
     * rich formats arrive as the datatype's fromString() text (its XML).
     */
    public static function writeFormat( $format )
    {
        return $format === 'serialized' ? 'serialized' : 'string';
    }

    /**
     * The rich text converter class, or null when it is not installed.
     * Overridden in the unit tests.
     *
     * @return string|null
     */
    protected function richTextConverter()
    {
        return class_exists( 'expMcpRichTextConverter' ) ? 'expMcpRichTextConverter' : null;
    }

    /**
     * @return DOMElement|null the ezobject:attribute element of $xml
     */
    public static function attributeElement( $xml )
    {
        $dom      = new DOMDocument( '1.0', 'utf-8' );
        $previous = libxml_use_internal_errors( true );
        $loaded   = $dom->loadXML( (string)$xml, LIBXML_NONET );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        if ( !$loaded || !$dom->documentElement instanceof DOMElement || $dom->documentElement->localName !== 'attribute' )
        {
            return null;
        }

        return $dom->documentElement;
    }

    private static function rejectedAnswer( array $errors, $when )
    {
        $names = array();
        foreach ( $errors as $error )
        {
            $names[] = (string)$error['attribute'];
        }

        return array(
            'action'    => 'create',
            'performed' => false,
            'errors'    => array_values( $errors ),
            'error'     => sprintf(
                '%d attribute value(s) rejected (%s); %s, nothing was created. Correct the values and repeat the call; '
                . 'exp_class_describe shows each attribute\'s datatype.',
                count( $errors ),
                implode( ', ', array_unique( $names ) ),
                $when
            ),
        );
    }

    /**
     * The ids of a fixed-id create, or null when none is asked for.
     *
     * @return array|null 'object_id', 'node_id', 'next_free' (which of the two was not given)
     * @throws RuntimeException when an id is taken or not positive
     */
    private function fixedIds( $objectId, $nodeId )
    {
        if ( $objectId === null && $nodeId === null )
        {
            return null;
        }

        $out = array( 'object_id' => null, 'node_id' => null, 'next_free' => array() );
        foreach ( array( 'object' => $objectId, 'node' => $nodeId ) as $kind => $id )
        {
            if ( $id === null )
            {
                $out[$kind . '_id']  = $this->nextFreeId( $kind );
                $out['next_free'][] = $kind . '_id';
                continue;
            }
            $id = (int)$id;
            if ( $id < 1 )
            {
                throw new RuntimeException( "\"{$kind}_id\" must be a positive integer." );
            }
            if ( $this->idTaken( $kind, $id ) )
            {
                throw new RuntimeException( ucfirst( $kind ) . " id {$id} is taken; refusing to overwrite it. Leave out "
                                            . "\"{$kind}_id\" to get a free one." );
            }
            $out[$kind . '_id'] = $id;
        }

        return $out;
    }

    // ── create: kernel access (overridden in the unit tests) ─────────────────

    /**
     * @return eZContentClass|null
     */
    protected function contentClass( $identifier )
    {
        $class = eZContentClass::fetchByIdentifier( (string)$identifier );

        return $class instanceof eZContentClass ? $class : null;
    }

    /**
     * @return array<string, string> attribute identifier => datatype string
     */
    protected function classAttributeTypes( eZContentClass $class )
    {
        $types = array();
        foreach ( $class->fetchAttributes() as $attribute )
        {
            $types[(string)$attribute->attribute( 'identifier' )] = (string)$attribute->attribute( 'data_type_string' );
        }

        return $types;
    }

    protected function objectRemoteIdTaken( $remoteId )
    {
        return (bool)eZContentObject::fetchByRemoteID( (string)$remoteId, false );
    }

    /**
     * Whether a row with this id exists, read raw: an object in any status,
     * a node in the tree or in the trash.
     */
    protected function idTaken( $kind, $id )
    {
        $db = eZDB::instance();
        $id = (int)$id;
        $queries = $kind === 'object'
            ? array( "SELECT COUNT(*) AS n FROM ezcontentobject WHERE id = {$id}" )
            : array( "SELECT COUNT(*) AS n FROM ezcontentobject_tree WHERE node_id = {$id}",
                     "SELECT COUNT(*) AS n FROM ezcontentobject_trash WHERE node_id = {$id}" );
        foreach ( $queries as $sql )
        {
            $rows = $db->arrayQuery( $sql );
            if ( isset( $rows[0]['n'] ) && (int)$rows[0]['n'] > 0 )
            {
                return true;
            }
        }

        return false;
    }

    /**
     * The next id that is free for good: the highest id in use + 1 (for
     * nodes the trash counts as in use), or the database's own counter
     * (AUTO_INCREMENT, the sequence) when that is higher. An id below the
     * counter belonged to a row deleted at the top of the table; handing it
     * out again would reuse an id that caches, links or logs may still name.
     */
    protected function nextFreeId( $kind )
    {
        $db      = eZDB::instance();
        $queries = $kind === 'object'
            ? array( 'SELECT MAX(id) AS m FROM ezcontentobject' )
            : array( 'SELECT MAX(node_id) AS m FROM ezcontentobject_tree', 'SELECT MAX(node_id) AS m FROM ezcontentobject_trash' );
        $max = 0;
        foreach ( $queries as $sql )
        {
            $rows = $db->arrayQuery( $sql );
            $max  = max( $max, isset( $rows[0]['m'] ) ? (int)$rows[0]['m'] : 0 );
        }
        $allocator = new expMcpDatasetIdAllocator( expMcpDatasetIdAllocator::MODE_PRESERVE, $db );
        $counter   = $allocator->nextKernelId( $kind === 'object' ? 'ezcontentobject' : 'ezcontentobject_tree' );

        return max( $max + 1, (int)$counter );
    }

    /**
     * The kernel path of eZContentFunctions::createAndPublishObject(), with
     * every value checked after it was set and a rollback when one was
     * rejected, before the publish operation runs.
     *
     * @return array 'object_id', 'node_id', 'name', 'remote_id', 'status', or 'rejected' => errors
     */
    protected function createThroughKernel( eZContentObjectTreeNode $parentNode, eZContentClass $class, array $values, $format,
                                            $language, $remoteId )
    {
        $db = eZDB::instance();
        $db->begin();
        try
        {
            $object = $class->instantiate( $this->guardian->userId(), 0, false, $language !== null ? $language : false );
            if ( $remoteId !== null )
            {
                $object->setAttribute( 'remote_id', $remoteId );
            }
            $object->store();

            $assignment = eZNodeAssignment::create( array(
                'contentobject_id'      => $object->attribute( 'id' ),
                'contentobject_version' => $object->attribute( 'current_version' ),
                'parent_node'           => (int)$parentNode->attribute( 'node_id' ),
                'is_main'               => 1,
                'sort_field'            => $class->attribute( 'sort_field' ),
                'sort_order'            => $class->attribute( 'sort_order' ),
            ) );
            $assignment->store();

            $version = $object->version( 1 );
            $version->setAttribute( 'modified', eZDateTime::currentTimeStamp() );
            $version->setAttribute( 'status', eZContentObjectVersion::STATUS_DRAFT );
            $version->store();

            $package  = new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_IMPORT, '' );
            $rejected = array();
            foreach ( $object->attribute( 'contentobject_attributes' ) as $attribute )
            {
                $identifier = (string)$attribute->attribute( 'contentclass_attribute_identifier' );
                if ( !array_key_exists( $identifier, $values ) )
                {
                    continue;
                }
                $reason = self::setValue( $attribute, $values[$identifier], $format, $package );
                if ( $reason !== null )
                {
                    $rejected[] = array( 'attribute' => $identifier, 'reason' => $reason );
                }
            }

            if ( $rejected !== array() )
            {
                // The rows go with the rollback; files a datatype already
                // stored (fromString() of a file value) do not, so the
                // version is removed first, through the datatypes.
                $cleanup = self::removeRejectedVersion( $version );
                $db->rollback();

                return array( 'rejected' => $rejected ) + $cleanup;
            }
            $db->commit();
        }
        catch ( Throwable $e )
        {
            if ( $db->transactionCounter() > 0 )
            {
                $db->rollback();
            }
            throw $e instanceof RuntimeException ? $e : new RuntimeException( 'Creating the object failed: ' . $e->getMessage(), 0, $e );
        }

        $objectId = (int)$object->attribute( 'id' );
        try
        {
            $operation = eZOperationHandler::execute( 'content', 'publish', array( 'object_id' => $objectId, 'version' => 1 ) );
        }
        catch ( Throwable $e )
        {
            // The draft must not stay behind as an object nobody asked for.
            throw new RuntimeException( 'Publishing the new object failed: ' . $e->getMessage() . '; '
                                        . self::discardNewObject( $objectId ), 0, $e );
        }
        $published = eZContentObject::fetch( $objectId );
        $mainNode  = $published instanceof eZContentObject ? $published->attribute( 'main_node' ) : null;

        $result = array(
            'object_id' => $objectId,
            'node_id'   => $mainNode instanceof eZContentObjectTreeNode ? (int)$mainNode->attribute( 'node_id' ) : null,
            'name'      => $published instanceof eZContentObject ? (string)$published->attribute( 'name' ) : null,
            'remote_id' => $published instanceof eZContentObject ? (string)$published->attribute( 'remote_id' ) : null,
        );
        if ( !$mainNode instanceof eZContentObjectTreeNode )
        {
            // A workflow can hold the publish back (pending); the object is
            // then not in the tree yet.
            $result['status'] = is_array( $operation ) && isset( $operation['status'] ) ? $operation['status'] : null;
        }

        return $result;
    }

    /**
     * Sets one value. Returns why it was rejected, or null.
     */
    private static function setValue( eZContentObjectAttribute $attribute, $value, $format, $package )
    {
        if ( $format === 'serialized' )
        {
            $node = self::attributeElement( $value );
            if ( $node === null )
            {
                return 'the value is no well-formed ezobject:attribute XML element';
            }
            // A serialized value is the whole value. Without this, the class
            // default that instantiate() put in (e.g. the default text of an
            // ezstring) would survive an element the datatype did not find,
            // and the attribute would look filled.
            $attribute->setAttribute( 'data_text', null );
            $attribute->setAttribute( 'data_int', null );
            $attribute->setAttribute( 'data_float', null );
            $attribute->unserialize( $package, $node );
            $attribute->store();

            return $attribute->hasContent() ? null : 'the datatype left the attribute empty (serialized value not accepted)';
        }

        if ( $value === '' )
        {
            $attribute->fromString( '' );
            $attribute->store();

            return null;
        }
        $accepted = $attribute->fromString( $value ) !== false;
        $attribute->store();
        if ( !$accepted )
        {
            return 'the datatype refused the value (fromString() returned false)';
        }

        return $attribute->hasContent() ? null : 'the datatype left the attribute empty (value not accepted)';
    }

    /**
     * The fixed-id path: the dataset import's object factory (ids preset and
     * checked free, values set and checked) and publisher (no workflow
     * triggers, no notifications), in one transaction that a rejected value
     * rolls back; then the sequences, outside the transaction, and the
     * search index.
     *
     * @return array 'object_id', 'node_id', 'name', 'remote_id', 'sequences', or 'rejected' => errors
     */
    protected function createWithFixedIds( eZContentObjectTreeNode $parentNode, eZContentClass $class, array $values, $format,
                                           $language, $remoteId, $objectId, $nodeId )
    {
        // Database errors become exceptions (and a rollback) instead of a stopped process.
        return expMcpDatasetImportGuard::withDbExceptions( null, function () use ( $parentNode, $class, $values, $format, $language,
                                                                                   $remoteId, $objectId, $nodeId )
        {
            return $this->fixedIdCreate( $parentNode, $class, $values, $format, $language, $remoteId, $objectId, $nodeId );
        } );
    }

    private function fixedIdCreate( eZContentObjectTreeNode $parentNode, eZContentClass $class, array $values, $format,
                                    $language, $remoteId, $objectId, $nodeId )
    {
        $db        = eZDB::instance();
        $allocator = new expMcpDatasetIdAllocator( expMcpDatasetIdAllocator::MODE_PRESERVE, $db );
        $context   = new expMcpDatasetImportContext( expMcpDatasetImportContext::MODE_PRESERVE, $allocator, array(
            'OwnerId'         => $this->guardian->userId(),
            'RunEditHandlers' => false,
        ) );
        $context->setPackage( new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_IMPORT, '' ) );

        $factoryValues = array();
        foreach ( $values as $identifier => $value )
        {
            $factoryValues[$identifier] = $format === 'serialized' ? array( 'serialized' => $value ) : array( 'string' => $value );
        }
        $parentObject = $parentNode->attribute( 'object' );
        $spec = array(
            'id'               => (int)$objectId,
            'class_identifier' => (string)$class->attribute( 'identifier' ),
            'initial_language' => (string)$language,
            'section_id'       => $parentObject instanceof eZContentObject ? (int)$parentObject->attribute( 'section_id' ) : 1,
            'attributes'       => array( (string)$language => $factoryValues ),
            'nodes'            => array( array(
                'node_id'        => (int)$nodeId,
                'parent_node_id' => (int)$parentNode->attribute( 'node_id' ),
                'is_main'        => true,
                'sort_field'     => (int)$class->attribute( 'sort_field' ),
                'sort_order'     => (int)$class->attribute( 'sort_order' ),
            ) ),
        );
        if ( $remoteId !== null )
        {
            $spec['remote_id'] = $remoteId;
        }

        $db->begin();
        try
        {
            $created = ( new expMcpDatasetObjectFactory( $context ) )->create( $spec );
            if ( $created['rejected'] > 0 )
            {
                $db->rollback();
                $rejected = array();
                foreach ( $context->rejected() as $entry )
                {
                    $rejected[] = array( 'attribute' => $entry['attribute'], 'reason' => $entry['reason'] );
                }

                return array( 'rejected' => $rejected );
            }
            ( new expMcpDatasetPublisher( $context ) )->publish( (int)$objectId, 1 );
            // The publisher skips auto-review-hold (right for a dataset import, which reproduces its source); content
            // written here is new, so the kernel's auto-hold for the classes of content.ini [ReviewHoldSettings] applies
            // (a kernel without the review hold has no such step).
            if ( method_exists( 'eZContentOperationCollection', 'autoReviewHold' ) )
                eZContentOperationCollection::autoReviewHold( (int)$objectId, 1 );
            if ( $db->commit() === false )
            {
                throw new RuntimeException( 'The database refused the transaction; nothing was created.' );
            }
        }
        catch ( Throwable $e )
        {
            if ( $db->transactionCounter() > 0 )
            {
                $db->rollback();
            }
            throw $e instanceof RuntimeException ? $e : new RuntimeException( 'Creating the object failed: ' . $e->getMessage(), 0, $e );
        }

        // Outside the transaction: on MySQL the correction is an ALTER TABLE.
        $sequences = $allocator->correctSequences();
        eZContentOperationCollection::registerSearchObject( (int)$objectId );

        $object   = eZContentObject::fetch( (int)$objectId );
        $mainNode = $object instanceof eZContentObject ? $object->attribute( 'main_node' ) : null;

        return array(
            'object_id' => (int)$objectId,
            'node_id'   => $mainNode instanceof eZContentObjectTreeNode ? (int)$mainNode->attribute( 'node_id' ) : (int)$nodeId,
            'name'      => $object instanceof eZContentObject ? (string)$object->attribute( 'name' ) : null,
            'remote_id' => $object instanceof eZContentObject ? (string)$object->attribute( 'remote_id' ) : null,
            'sequences' => $sequences,
        );
    }

    // ── update ───────────────────────────────────────────────────────────────

    private function update( $nodeId, $objectId, $remoteId, array $attributes, $format = null, $language = null )
    {
        if ( $attributes === array() )
        {
            return array( 'error' => 'update requires at least one entry in "attributes".' );
        }
        $language = ( $language !== null && $language !== '' ) ? $language : null;
        if ( $language !== null )
        {
            $refusal = $this->languageRefusal( $language );
            if ( $refusal !== null )
            {
                return array( 'error' => $refusal );
            }
        }

        $format = $format === null ? 'string' : (string)$format;
        if ( $format === 'serialized' || !in_array( $format, self::FORMATS, true ) )
        {
            return array( 'error' => "update does not take format '{$format}'; use upsert for serialized values.",
                          'available' => array( 'string', 'html', 'markdown' ) );
        }
        // null: the attribute is not touched (an empty string clears it).
        $attributes = array_filter( $attributes, static function ( $value ) { return $value !== null; } );
        if ( $attributes === array() )
        {
            return array( 'error' => 'update: every value in "attributes" is null, so there is nothing to change.' );
        }

        $object = $this->findObject( $nodeId, $objectId, $remoteId );
        if ( !$object instanceof eZContentObject )
        {
            return array( 'error' => 'No content object found for the given identifier.' );
        }

        $class    = eZContentClass::fetch( (int)$object->attribute( 'contentclass_id' ) );
        $types    = array();
        $warnings = array();
        if ( $class instanceof eZContentClass )
        {
            $unknown = $this->unknownAttributes( $class, $attributes );
            if ( $unknown !== array() )
            {
                return array(
                    'error'     => 'Unknown attributes: ' . implode( ', ', $unknown ),
                    'available' => $this->attributeIdentifiers( $class ),
                );
            }
            $types = $this->classAttributeTypes( $class );
        }
        list( $attributes, $fileErrors ) = $this->takeFileValues( $attributes, $types, $format );
        // Plan mode: no download, no image object, no ezurl row before the edit check.
        list( $attributes, $errors, $warnings ) = $this->planValues( $attributes, $format, $types, false );
        $errors = array_merge( $fileErrors, $errors );
        if ( $errors !== array() )
        {
            return array( 'action' => 'update' ) + self::rejectedAnswer( $errors, 'checked before anything was written' );
        }

        // updateAndPublishObject() edits the given language, by default the
        // object's initial language; that is the language the edit right
        // has to cover.
        $initial  = eZContentLanguage::fetch( (int)$object->attribute( 'initial_language_id' ) );
        $editLang = $language !== null
            ? (string)$language
            : ( $initial instanceof eZContentLanguage ? (string)$initial->attribute( 'locale' ) : null );
        $this->guardian->assertCan( $object, 'edit', $editLang );

        // update always writes: file values are not compared, the stored alt text is kept when none is given.
        list( $attributes, $fileErrors ) = $this->materializeFiles( $attributes, $object, $editLang, false, false );
        if ( $fileErrors !== array() )
        {
            return array( 'action' => 'update' ) + self::rejectedAnswer( $fileErrors, 'nothing was written' );
        }
        list( $attributes, $richErrors, $warnings ) = $this->realizeRichValues( $attributes, $warnings );
        if ( $richErrors !== array() )
        {
            return array( 'action' => 'update' ) + self::rejectedAnswer( $richErrors, 'nothing was written' );
        }

        $id      = (int)$object->attribute( 'id' );
        $before  = (int)$object->attribute( 'current_version' );
        $success = eZContentFunctions::updateAndPublishObject( $object, array( 'attributes' => $attributes )
                                                                        + ( $language !== null ? array( 'language' => (string)$language ) : array() ) );

        if ( $success !== true )
        {
            return array(
                'error' => 'Update failed. Check var/log/error.log — an attribute value may have been '
                         . 'rejected by its datatype.',
            );
        }

        $this->guardian->audit( 'content.update', array(
            'object_id'  => $id,
            'attributes' => array_keys( $attributes ),
        ) );
        $this->guardian->invalidate( array( $id ) );

        $reloaded = eZContentObject::fetch( $id );

        return array(
            'action'          => 'update',
            'object_id'       => $id,
            'name'            => $reloaded instanceof eZContentObject ? (string)$reloaded->attribute( 'name' ) : null,
            'version_before'  => $before,
            'version_after'   => $reloaded instanceof eZContentObject
                ? (int)$reloaded->attribute( 'current_version' )
                : null,
            'updated_attributes' => array_keys( $attributes ),
        ) + ( $warnings !== array() ? array( 'warnings' => $warnings ) : array() );
    }

    // ── upsert ───────────────────────────────────────────────────────────────

    /**
     * Creates or updates objects by remote id, one item after the other.
     *
     * Each item stands alone: its own checks, its own transaction (the
     * create and update paths open and close one each), its own answer. An
     * item that fails is reported with outcome "error" and the batch goes
     * on; the items before it stay written. Items run in the given order, so
     * a parent created by an earlier item can be named by a later one's
     * "parent_remote_id" (in a dry run as well: the planned parent counts).
     *
     * @param array $single   the item given at the top level (when there are no items)
     * @param array $defaults language, format and if_exists for every item
     * @param mixed $items    the batch, or null
     * @param array $foreign  top-level arguments upsert does not take
     */
    private function upsert( array $single, array $defaults, $items, $dryRun, array $foreign )
    {
        foreach ( $foreign as $key => $value )
        {
            if ( $value !== null )
            {
                return array( 'error' => "upsert does not take \"{$key}\": it finds the object by \"remote_id\"." );
            }
        }

        if ( $items !== null )
        {
            foreach ( $single as $key => $value )
            {
                if ( $value !== null )
                {
                    return array( 'error' => "With \"items\", give \"{$key}\" inside each item. Only language, format and if_exists "
                                           . 'are defaults for every item.' );
                }
            }
            if ( !is_array( $items ) || $items === array() )
            {
                return array( 'error' => '"items" must be a non-empty list of items.' );
            }
            $max = $this->maxItems();
            if ( count( $items ) > $max )
            {
                return array(
                    'error'     => sprintf( '%d items given, at most %d are allowed per call ([ToolSettings] ContentWriteMaxItems). '
                                            . 'Nothing was written; split the batch.', count( $items ), $max ),
                    'max_items' => $max,
                );
            }
            $list = array_values( $items );
        }
        else
        {
            $list = array( $single );
        }

        $known   = array();
        $results = array();
        $summary = array_fill_keys( self::OUTCOMES, 0 );
        foreach ( $list as $index => $item )
        {
            $remoteId = is_array( $item ) && isset( $item['remote_id'] ) && is_scalar( $item['remote_id'] ) ? (string)$item['remote_id'] : null;
            try
            {
                if ( !is_array( $item ) )
                {
                    throw new RuntimeException( 'An item must be an object.' );
                }
                foreach ( $defaults as $key => $value )
                {
                    if ( !isset( $item[$key] ) && $value !== null )
                    {
                        $item[$key] = $value;
                    }
                }
                $result = $this->upsertItem( $item, $dryRun, $known );
            }
            catch ( Throwable $e )
            {
                $result = array( 'outcome' => 'error', 'error' => $e->getMessage() );
            }
            finally
            {
                // The temporary files of one item go before the next one is read.
                $this->releaseFiles();
            }
            $result = $this->withFileReports( $result );
            $result = array( 'index' => $index, 'remote_id' => $remoteId ) + $result;
            if ( !isset( $result['performed'] ) )
            {
                $result['performed'] = false;
            }
            $summary[$result['outcome']]++;
            $results[] = $result;
        }

        return array(
            'action'     => 'upsert',
            'siteaccess' => $this->siteAccess,
            'dry_run'    => $dryRun,
            'summary'    => $summary,
            'items'      => $results,
        );
    }

    /** [ToolSettings] ContentWriteMaxItems, at least 1. */
    private function maxItems()
    {
        return max( 1, (int)$this->setting( 'ToolSettings', 'ContentWriteMaxItems', self::DEFAULT_MAX_ITEMS ) );
    }

    /**
     * One upsert item.
     *
     * @param array $known remote id => array( 'node_id' => int|null, 'planned' => bool ), of the items so far
     * @return array the item's answer, with "outcome"
     */
    private function upsertItem( array $item, $dryRun, array &$known )
    {
        $unknownFields = array_diff( array_map( 'strval', array_keys( $item ) ), self::ITEM_FIELDS );
        if ( $unknownFields !== array() )
        {
            throw new RuntimeException( 'Unknown item fields: ' . implode( ', ', $unknownFields ) . '. Known: ' . implode( ', ', self::ITEM_FIELDS ) );
        }
        if ( !isset( $item['remote_id'] ) || $item['remote_id'] === '' )
        {
            throw new RuntimeException( 'upsert requires "remote_id": it is how the object is found again.' );
        }
        $refusal = self::remoteIdRefusal( $item['remote_id'], 'remote_id' );
        if ( $refusal === null && isset( $item['parent_remote_id'] ) )
        {
            $refusal = self::remoteIdRefusal( $item['parent_remote_id'], 'parent_remote_id' );
        }
        foreach ( isset( $item['additional_parent_remote_ids'] ) && is_array( $item['additional_parent_remote_ids'] )
                  ? $item['additional_parent_remote_ids'] : array() as $parentRemoteId )
        {
            $refusal = $refusal ?? self::remoteIdRefusal( $parentRemoteId, 'additional_parent_remote_ids' );
        }
        if ( $refusal === null && isset( $item['language'] ) && $item['language'] !== '' )
        {
            $refusal = $this->languageRefusal( $item['language'] );
        }
        if ( $refusal !== null )
        {
            throw new RuntimeException( $refusal );
        }
        $remoteId = (string)$item['remote_id'];
        $classIdentifier = isset( $item['class_identifier'] ) && is_scalar( $item['class_identifier'] ) ? (string)$item['class_identifier'] : '';
        if ( $classIdentifier === '' )
        {
            throw new RuntimeException( 'upsert requires "class_identifier".' );
        }
        if ( isset( $item['attributes'] ) && !is_array( $item['attributes'] ) )
        {
            throw new RuntimeException( '"attributes" must be an object of values by attribute identifier.' );
        }
        $attributes = isset( $item['attributes'] ) ? $item['attributes'] : array();
        $format     = isset( $item['format'] ) ? (string)$item['format'] : 'string';
        if ( !in_array( $format, self::FORMATS, true ) )
        {
            throw new RuntimeException( "Unknown format '{$format}'. Available: " . implode( ', ', self::FORMATS ) );
        }
        $ifExists = isset( $item['if_exists'] ) ? (string)$item['if_exists'] : 'update';
        if ( !in_array( $ifExists, self::IF_EXISTS, true ) )
        {
            throw new RuntimeException( "Unknown if_exists '{$ifExists}'. Available: " . implode( ', ', self::IF_EXISTS ) );
        }
        $placement = array();
        foreach ( array( 'additional_parent_node_ids', 'additional_parent_remote_ids', 'hidden', 'priority', 'section_id' ) as $key )
        {
            $placement[$key] = isset( $item[$key] ) ? $item[$key] : null;
        }
        $placementError = self::placementError( $placement );
        if ( $placementError !== null )
        {
            throw new RuntimeException( $placementError );
        }
        if ( isset( $item['parent_node_id'] ) && isset( $item['parent_remote_id'] ) )
        {
            throw new RuntimeException( 'Give "parent_node_id" or "parent_remote_id", not both.' );
        }

        $class = $this->contentClass( $classIdentifier );
        if ( !$class instanceof eZContentClass )
        {
            throw new RuntimeException( "Unknown content class '{$classIdentifier}'." );
        }
        $unknown = $this->unknownAttributes( $class, $attributes );
        if ( $unknown !== array() )
        {
            return array(
                'outcome'   => 'error',
                'error'     => 'Unknown attributes for class ' . $classIdentifier . ': ' . implode( ', ', $unknown ),
                'available' => $this->attributeIdentifiers( $class ),
            );
        }

        // null: the attribute is not touched; an empty string clears it.
        $given = array_filter( $attributes, static function ( $value ) { return $value !== null; } );
        $types = $this->classAttributeTypes( $class );
        list( $given, $fileErrors ) = $this->takeFileValues( $given, $types, $format );
        // Plan mode: rich text is converted without downloads, image objects
        // or ezurl rows. The real conversion runs only after the item's
        // checks, and only for values that differ (realizeRichValues()).
        list( $values, $errors, $warnings ) = $this->planValues( $given, $format, $types, $dryRun );
        $errors = array_merge( $fileErrors, $errors );
        if ( $errors !== array() )
        {
            return self::itemRejected( $errors, $warnings, 'checked before anything was written' );
        }
        $writeFormat = self::writeFormat( $format );

        $existing = $this->objectByRemoteId( $remoteId );
        if ( $existing instanceof eZContentObject )
        {
            return $this->upsertExisting( $existing, $item, $class, $classIdentifier, $values, $writeFormat, $ifExists, $placement,
                                          $warnings, $dryRun, $known, $remoteId );
        }

        return $this->upsertNew( $item, $class, $classIdentifier, $values, $writeFormat, $format, $placement, $warnings, $dryRun,
                                 $known, $remoteId );
    }

    private function upsertExisting( eZContentObject $object, array $item, eZContentClass $class, $classIdentifier, array $values,
                                     $writeFormat, $ifExists, array $placement, array $warnings, $dryRun, array &$known, $remoteId )
    {
        $objectId = (int)$object->attribute( 'id' );
        $status   = (int)$object->attribute( 'status' );
        if ( $status === self::OBJECT_ARCHIVED )
        {
            throw new RuntimeException( "The object with remote_id '{$remoteId}' (object {$objectId}) is in the trash. Restore it "
                                        . '(exp_trash_write) or purge it before an upsert, or use another remote_id.' );
        }
        if ( $status !== self::OBJECT_PUBLISHED )
        {
            throw new RuntimeException( "The object with remote_id '{$remoteId}' (object {$objectId}) was never published (a draft "
                                        . 'only). Publish or remove its draft first.' );
        }
        $actual = (string)$object->attribute( 'class_identifier' );
        if ( $actual !== (string)$class->attribute( 'identifier' ) )
        {
            throw new RuntimeException( "The object with remote_id '{$remoteId}' (object {$objectId}) is of class '{$actual}', "
                                        . "not '{$classIdentifier}'. upsert does not change the class of an object." );
        }

        $state  = $this->placementState( $object );
        $nodeId = $state['main_node_id'];
        $known[$remoteId] = array( 'node_id' => $nodeId, 'planned' => false );
        $answer = array( 'object_id' => $objectId, 'node_id' => $nodeId );

        // Moving is not part of an upsert: a different parent is reported.
        if ( isset( $item['parent_node_id'] ) || isset( $item['parent_remote_id'] ) )
        {
            try
            {
                $parent = $this->resolveParent( $item, $known );
                if ( $parent['node_id'] !== null && $nodeId !== null && (int)$state['parent_node_id'] !== (int)$parent['node_id'] )
                {
                    $warnings[] = array(
                        'code'                     => 'parent_differs',
                        'message'                  => 'The object exists below another parent; upsert does not move it '
                                                    . '(exp_location_write move does).',
                        'current_parent_node_id'   => (int)$state['parent_node_id'],
                        'requested_parent_node_id' => (int)$parent['node_id'],
                    );
                }
            }
            catch ( RuntimeException $e )
            {
                $warnings[] = array( 'code' => 'parent_not_found', 'message' => $e->getMessage() );
            }
        }

        if ( $ifExists === 'skip' )
        {
            return array( 'outcome' => 'skip' ) + $answer + self::withWarnings( $warnings );
        }

        $language = isset( $item['language'] ) && $item['language'] !== '' ? (string)$item['language'] : $this->initialLanguage( $object );
        // The edit right is what an update needs; asked before the values
        // are compared, so an account without it learns nothing from them.
        $this->guardian->assertCan( $object, 'edit', $language );

        // File values: fetched now, compared by the sha1 of the stored file.
        list( $values, $fileErrors ) = $this->materializeFiles( $values, $object, $language, $dryRun, true );
        if ( $fileErrors !== array() )
        {
            return self::itemRejected( $fileErrors, $warnings, 'nothing was written' ) + $answer;
        }

        // The values of the item's own language. A language the object
        // lacks has none, so every value counts as changed (a new
        // translation); another language is never compared against.
        $types   = $this->classAttributeTypes( $class );
        $current = $this->currentValues( $object, $language, array_keys( $values ), $writeFormat );
        $changed = array();
        foreach ( $values as $identifier => $value )
        {
            if ( !self::sameValue( isset( $current[$identifier] ) ? $current[$identifier] : null, $value,
                                   $writeFormat === 'serialized' ? null : ( $types[$identifier] ?? null ) ) )
            {
                $changed[$identifier] = $value;
            }
        }

        // Attributes that cannot be translated are shared by every
        // translation. Outside the initial language they are compared with
        // the initial language's value: equal ones are left out, a
        // different one is refused (it would change every translation).
        $initialLanguage = $this->initialLanguage( $object );
        $shared          = $language !== $initialLanguage
            ? array_values( array_intersect( array_keys( $changed ), $this->nonTranslatableAttributes( $class ) ) )
            : array();
        if ( $shared !== array() )
        {
            $initialValues = $this->currentValues( $object, $initialLanguage, $shared, $writeFormat );
            $refused       = array();
            foreach ( $shared as $identifier )
            {
                if ( self::sameValue( $initialValues[$identifier] ?? null, $changed[$identifier],
                                      $writeFormat === 'serialized' ? null : ( $types[$identifier] ?? null ) ) )
                {
                    unset( $changed[$identifier] );
                    continue;
                }
                $refused[] = array( 'attribute' => $identifier,
                                    'reason'    => "not translatable: it is shared by every translation; set it in the initial "
                                                 . "language {$initialLanguage}" );
            }
            if ( $refused !== array() )
            {
                return self::itemRejected( $refused, $warnings, 'nothing was written' ) + $answer + array( 'language' => $language );
            }
        }
        if ( $changed !== array() && !$dryRun )
        {
            // Rich text that differs in plan mode is converted for real now
            // (images fetched and created, link URLs registered) and compared
            // again: an image found again by its content can make it equal.
            list( $real, $richErrors, $warnings ) = $this->realizeRichValues( array(), $warnings, array_map( 'strval', array_keys( $changed ) ) );
            if ( $richErrors !== array() )
            {
                return self::itemRejected( $richErrors, $warnings, 'nothing was written' ) + $answer;
            }
            foreach ( $real as $identifier => $value )
            {
                if ( self::sameValue( isset( $current[$identifier] ) ? $current[$identifier] : null, $value,
                                      $writeFormat === 'serialized' ? null : ( $types[$identifier] ?? null ) ) )
                {
                    unset( $changed[$identifier] );
                }
                else
                {
                    $changed[$identifier] = $value;
                }
            }
        }
        $answer['language'] = $language;
        $answer['compared'] = array();
        foreach ( array_unique( array_merge( array_keys( $values ), array_keys( $this->fileSpecs ) ) ) as $identifier )
        {
            $answer['compared'][$identifier] = self::compareKind( $types[$identifier] ?? '', $writeFormat,
                                                                  isset( $this->fileSpecs[$identifier] ) );
        }

        if ( $changed === array() )
        {
            $answer = array( 'outcome' => 'unchanged' ) + $answer;
        }
        elseif ( $dryRun )
        {
            $answer = array( 'outcome' => 'update', 'changed_attributes' => array_keys( $changed ) ) + $answer;
        }
        else
        {
            $result = $this->updateThroughKernel( $object, $changed, $writeFormat, $language );
            if ( !empty( $result['rejected'] ) )
            {
                return self::itemRejected( $result['rejected'], $warnings, 'the update was rolled back' ) + $answer
                    + array_intersect_key( $result, array( 'cleanup' => true, 'orphan_files' => true ) );
            }
            $this->guardian->audit( 'content.upsert', array(
                'object_id'  => $objectId,
                'outcome'    => 'update',
                'attributes' => array_keys( $changed ),
                'language'   => $language,
            ) );
            $this->guardian->invalidate( array( $objectId ) );
            $answer = array( 'outcome' => 'update', 'performed' => true, 'changed_attributes' => array_keys( $changed ) ) + $answer;
            foreach ( array( 'version_before', 'version_after', 'name', 'status' ) as $key )
            {
                if ( array_key_exists( $key, $result ) )
                {
                    $answer[$key] = $result[$key];
                }
            }
        }

        if ( self::hasPlacement( $placement ) )
        {
            // Only what differs is a step; an empty list is left out.
            $steps = $this->applyPlacement( $placement, $objectId, $dryRun, $known, $state );
            if ( $steps !== array() )
            {
                $answer['placement'] = $steps;
            }
        }

        return $answer + self::withWarnings( $warnings );
    }

    private function upsertNew( array $item, eZContentClass $class, $classIdentifier, array $values, $writeFormat, $format,
                                array $placement, array $warnings, $dryRun, array &$known, $remoteId )
    {
        if ( !isset( $item['parent_node_id'] ) && !isset( $item['parent_remote_id'] ) )
        {
            throw new RuntimeException( "No object has remote_id '{$remoteId}', and creating it needs \"parent_node_id\" or "
                                        . '"parent_remote_id".' );
        }
        if ( $values === array() && !$this->hasFileValues() )
        {
            throw new RuntimeException( "No object has remote_id '{$remoteId}', and creating it needs at least one attribute value." );
        }
        $parent   = $this->resolveParent( $item, $known );
        $language = isset( $item['language'] ) && $item['language'] !== '' ? (string)$item['language'] : null;
        $answer   = array( 'parent_node_id' => $parent['node_id'] );
        if ( $dryRun )
        {
            // Only the "files" report: what would be read, nothing is fetched.
            $this->materializeFiles( $values, null, null, true, false );
        }

        if ( $parent['planned'] )
        {
            // Only in a dry run: the parent is an item of this batch that
            // would be created first. Its permission is checked on the real run.
            $known[$remoteId] = array( 'node_id' => null, 'planned' => true );

            return array( 'outcome' => 'create', 'parent_planned' => true ) + $answer
                + ( self::hasPlacement( $placement ) ? array( 'placement' => $this->applyPlacement( $placement, null, true, $known ) ) : array() )
                + self::withWarnings( $warnings );
        }

        $parentNode = eZContentObjectTreeNode::fetch( (int)$parent['node_id'] );
        if ( !$parentNode instanceof eZContentObjectTreeNode )
        {
            throw new RuntimeException( "Parent node {$parent['node_id']} does not exist." );
        }
        $this->guardian->assertCanCreate( $parentNode, $class, $language !== null ? $language : $this->defaultLanguage() );

        if ( $dryRun )
        {
            $known[$remoteId] = array( 'node_id' => null, 'planned' => true );

            return array( 'outcome' => 'create' ) + $answer
                + ( self::hasPlacement( $placement ) ? array( 'placement' => $this->applyPlacement( $placement, null, true, $known ) ) : array() )
                + self::withWarnings( $warnings );
        }

        list( $values, $fileErrors ) = $this->materializeFiles( $values, null, null, false, false );
        if ( $fileErrors !== array() )
        {
            return self::itemRejected( $fileErrors, $warnings, 'nothing was written' ) + $answer;
        }
        list( $values, $richErrors, $warnings ) = $this->realizeRichValues( $values, $warnings );
        if ( $richErrors !== array() )
        {
            return self::itemRejected( $richErrors, $warnings, 'nothing was written' ) + $answer;
        }
        $result = $this->createThroughKernel( $parentNode, $class, $values, $writeFormat, $language, $remoteId );
        if ( !empty( $result['rejected'] ) )
        {
            return self::itemRejected( $result['rejected'], $warnings, 'the create was rolled back' ) + $answer
                + array_intersect_key( $result, array( 'cleanup' => true, 'orphan_files' => true ) );
        }
        $objectId = (int)$result['object_id'];
        $nodeId   = isset( $result['node_id'] ) ? (int)$result['node_id'] : null;
        $known[$remoteId] = array( 'node_id' => $nodeId, 'planned' => false );
        $this->guardian->audit( 'content.upsert', array(
            'object_id' => $objectId,
            'outcome'   => 'create',
            'class'     => $classIdentifier,
            'parent'    => (int)$parent['node_id'],
            'format'    => $format,
        ) );
        $this->guardian->invalidate( array( $objectId ) );

        $answer = array(
            'outcome'   => 'create',
            'performed' => true,
            'object_id' => $objectId,
            'node_id'   => $nodeId,
            'name'      => isset( $result['name'] ) ? (string)$result['name'] : null,
        ) + $answer;
        if ( isset( $result['status'] ) )
        {
            $answer['status'] = $result['status'];
        }
        if ( self::hasPlacement( $placement ) )
        {
            $answer['placement'] = $this->applyPlacement( $placement, $objectId, false, $known );
        }

        return $answer + self::withWarnings( $warnings );
    }

    /**
     * The parent node of an item: "parent_node_id", or the main node of the
     * object whose remote id "parent_remote_id" is (an earlier item of the
     * batch first, then the database).
     *
     * @return array 'node_id' => int|null, 'planned' => bool (dry run: created by an earlier item)
     * @throws RuntimeException when it cannot be found
     */
    private function resolveParent( array $item, array $known )
    {
        if ( isset( $item['parent_node_id'] ) )
        {
            return array( 'node_id' => (int)$item['parent_node_id'], 'planned' => false );
        }

        return $this->nodeOfRemoteId( (string)$item['parent_remote_id'], $known, 'parent_remote_id' );
    }

    /**
     * @return array 'node_id' => int|null, 'planned' => bool
     */
    private function nodeOfRemoteId( $remoteId, array $known, $argument )
    {
        if ( isset( $known[$remoteId] ) )
        {
            if ( $known[$remoteId]['planned'] )
            {
                return array( 'node_id' => null, 'planned' => true );
            }
            if ( $known[$remoteId]['node_id'] === null )
            {
                throw new RuntimeException( "The object with {$argument} '{$remoteId}' has no main node yet (its publish is pending)." );
            }

            return array( 'node_id' => (int)$known[$remoteId]['node_id'], 'planned' => false );
        }

        $object = $this->objectByRemoteId( $remoteId );
        if ( !$object instanceof eZContentObject || (int)$object->attribute( 'status' ) !== self::OBJECT_PUBLISHED )
        {
            throw new RuntimeException( "No published object has {$argument} '{$remoteId}' (object remote id, not node remote id)." );
        }
        $state = $this->placementState( $object );
        if ( $state['main_node_id'] === null )
        {
            throw new RuntimeException( "The object with {$argument} '{$remoteId}' has no main node." );
        }

        return array( 'node_id' => (int)$state['main_node_id'], 'planned' => false );
    }

    /**
     * Equal when the texts are equal, or both are XML with the same
     * canonical form (C14N, whitespace between elements ignored), so an
     * attribute order or an XML declaration does not count as a change.
     * For a datatype of NORMALIZED_DATATYPES both sides are normalized
     * first (normalizedValue()). null (no value in that language) is never
     * equal.
     *
     * @param string|null $datatype the attribute's datatype string, null: compare as text
     */
    public static function sameValue( $current, $new, $datatype = null )
    {
        if ( $current === null )
        {
            return false;
        }
        if ( (string)$current === (string)$new )
        {
            return true;
        }
        if ( $datatype !== null && in_array( $datatype, self::NORMALIZED_DATATYPES, true ) )
        {
            return self::normalizedValue( $datatype, $current ) === self::normalizedValue( $datatype, $new );
        }
        $a = self::canonicalXml( (string)$current );
        $b = self::canonicalXml( (string)$new );

        return $a !== null && $a === $b;
    }

    /**
     * How an attribute is compared: "sha1" (a file value: the stored
     * original's sha1), "xml" (serialized values and rich text: canonical
     * XML), "normalized" (NORMALIZED_DATATYPES) or "text".
     */
    public static function compareKind( $datatype, $format, $isFile = false )
    {
        if ( $isFile )
        {
            return 'sha1';
        }
        if ( $format === 'serialized' || in_array( $datatype, self::XML_DATATYPES, true ) )
        {
            return 'xml';
        }

        return in_array( $datatype, self::NORMALIZED_DATATYPES, true ) ? 'normalized' : 'text';
    }

    /**
     * The canonical form of a toString()/fromString() text of $datatype,
     * as the kernel stores it, so that two texts the kernel stores alike
     * compare equal:
     *
     *  - ezboolean, ezinteger, ezobjectrelation: data_int, which
     *    eZPersistentObject writes with sprintf( '%d' ) ("007" is 7);
     *  - ezdate, ezdatetime: a timestamp; empty() is no date ('');
     *  - ezfloat: data_float, written with sprintf( '%F' );
     *  - ezprice: "price|vat type id|vat included" with the price as a
     *    float, the id as an integer and the flag as 1/0 (truthy);
     *  - eztime: "h:m[:s]" as seconds of the day;
     *  - ezselection: the option names ("|"-separated, in order);
     *  - ezobjectrelationlist: the object ids ("-"-separated, in order);
     *  - ezkeyword: the keywords (","-separated) trimmed, without empty
     *    ones and duplicates, as a set.
     *
     * @return string
     */
    public static function normalizedValue( $datatype, $value )
    {
        $value = trim( (string)$value );
        // A number that is no number is never equal to anything: written,
        // the datatype may refuse it (reported), but it must not be taken
        // for the 0 the database would make of it.
        $invalid = "\0not a number: " . $value;
        switch ( $datatype )
        {
            case 'ezboolean':
            case 'ezinteger':
            case 'ezobjectrelation':
                return $value === '' || is_numeric( $value ) ? sprintf( '%d', $value ) : $invalid;

            case 'ezdate':
            case 'ezdatetime':
                if ( empty( $value ) )
                {
                    return '';
                }

                return is_numeric( $value ) ? sprintf( '%d', $value ) : $invalid;

            case 'ezfloat':
                return $value === '' || is_numeric( $value ) ? sprintf( '%F', (float)$value ) : $invalid;

            case 'ezprice':
                $parts = explode( '|', $value );
                if ( count( $parts ) !== 3 )
                {
                    return $value;
                }

                return sprintf( '%F|%d|%d', (float)$parts[0], (int)$parts[1], ( $parts[2] !== '' && $parts[2] !== '0' ) ? 1 : 0 );

            case 'eztime':
                if ( $value === '' )
                {
                    return '';
                }
                $parts = explode( ':', $value ) + array( '0', '0', '0' );

                return (string)( ( (int)$parts[0] * 3600 + (int)$parts[1] * 60 + (int)$parts[2] ) % 86400 );

            case 'ezselection':
                $names = class_exists( 'eZStringUtils' ) ? eZStringUtils::explodeStr( $value, '|' ) : explode( '|', $value );

                return implode( "\x1F", array_map( 'strval', (array)$names ) );

            case 'ezobjectrelationlist':
                $ids = array();
                foreach ( explode( '-', $value ) as $id )
                {
                    if ( trim( $id ) !== '' && is_numeric( trim( $id ) ) )
                    {
                        $ids[] = (int)$id;
                    }
                }

                return implode( '-', $ids );

            case 'ezkeyword':
                $keywords = array();
                foreach ( explode( ',', $value ) as $keyword )
                {
                    if ( trim( $keyword ) !== '' )
                    {
                        $keywords[trim( $keyword )] = true;
                    }
                }
                $keywords = array_keys( $keywords );
                sort( $keywords, SORT_STRING );

                return implode( ', ', $keywords );
        }

        return $value;
    }

    /**
     * Why $value cannot be a remote id (or a parent remote id), or null:
     * the rule of exp_content_meta_write set_remote_id (no whitespace or
     * control characters, valid UTF-8, at most 100 characters, the size of
     * ezcontentobject.remote_id; a longer one would be cut by the database
     * and never found again).
     */
    public static function remoteIdRefusal( $value, $argument )
    {
        if ( !is_string( $value ) || $value === '' )
        {
            return "\"{$argument}\" must be a non-empty string.";
        }
        if ( preg_match( '/\s/u', $value ) || preg_match( '/[\x00-\x1F\x7F]/', $value ) )
        {
            return "\"{$argument}\" must not contain whitespace or control characters.";
        }
        if ( !mb_check_encoding( $value, 'UTF-8' ) )
        {
            return "\"{$argument}\" is not valid UTF-8.";
        }
        if ( mb_strlen( $value, 'UTF-8' ) > self::REMOTE_ID_MAX )
        {
            return sprintf( '"%s" has %d characters; ezcontentobject.remote_id holds at most %d.', $argument,
                            mb_strlen( $value, 'UTF-8' ), self::REMOTE_ID_MAX );
        }

        return null;
    }

    private static function canonicalXml( $text )
    {
        if ( substr( ltrim( $text ), 0, 1 ) !== '<' )
        {
            return null;
        }
        $dom = new DOMDocument( '1.0', 'utf-8' );
        $dom->preserveWhiteSpace = false;
        $previous = libxml_use_internal_errors( true );
        $loaded   = $dom->loadXML( $text, LIBXML_NONET );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        if ( !$loaded || !$dom->documentElement instanceof DOMElement )
        {
            return null;
        }
        $canonical = $dom->documentElement->C14N();

        return is_string( $canonical ) ? $canonical : null;
    }

    private static function itemRejected( array $errors, array $warnings, $when )
    {
        $names = array();
        foreach ( $errors as $error )
        {
            $names[] = (string)$error['attribute'];
        }

        return array(
            'outcome' => 'error',
            'errors'  => array_values( $errors ),
            'error'   => sprintf( '%d attribute value(s) rejected (%s); %s.', count( $errors ), implode( ', ', array_unique( $names ) ), $when ),
        ) + self::withWarnings( $warnings );
    }

    private static function withWarnings( array $warnings )
    {
        return $warnings === array() ? array() : array( 'warnings' => array_values( $warnings ) );
    }

    // ── placement (create and upsert) ────────────────────────────────────────

    private static function hasPlacement( array $placement )
    {
        foreach ( $placement as $value )
        {
            if ( $value !== null )
            {
                return true;
            }
        }

        return false;
    }

    /**
     * Why the placement fields are malformed, or null.
     */
    private static function placementError( array $placement )
    {
        if ( isset( $placement['hidden'] ) && !is_bool( $placement['hidden'] ) )
        {
            return '"hidden" must be true or false.';
        }
        foreach ( array( 'priority', 'section_id' ) as $key )
        {
            if ( isset( $placement[$key] ) && !is_int( $placement[$key] ) )
            {
                return "\"{$key}\" must be an integer.";
            }
        }
        if ( isset( $placement['section_id'] ) && $placement['section_id'] < 1 )
        {
            return '"section_id" must be positive.';
        }
        foreach ( array( 'additional_parent_node_ids' => 'is_int', 'additional_parent_remote_ids' => 'is_string' ) as $key => $check )
        {
            if ( !isset( $placement[$key] ) )
            {
                continue;
            }
            if ( !is_array( $placement[$key] ) || !array_is_list( $placement[$key] ) )
            {
                return "\"{$key}\" must be a list.";
            }
            foreach ( $placement[$key] as $entry )
            {
                if ( !$check( $entry ) )
                {
                    return "\"{$key}\" must list " . ( $check === 'is_int' ? 'node ids' : 'remote ids as strings' ) . '.';
                }
            }
        }

        return null;
    }

    /**
     * Applies the placement fields that differ from the object's state, one
     * step at a time, each through the tool that owns it (exp_location_write
     * add_location / hide / unhide / set_priority, exp_content_meta_write
     * set_section), so the same policy checks, confirmations and audit
     * entries apply. A step that is refused is reported and the others still
     * run; the content written before stays. Locations are only ever added,
     * never removed or moved. In a dry run (or before the object exists)
     * the steps are listed, not run.
     *
     * @param int|null   $objectId null: the object does not exist yet (dry run)
     * @param array|null $state    placementState(), read when not given
     * @return list<array> step, performed, and target/value/error/result details
     */
    private function applyPlacement( array $placement, $objectId, $dryRun, array $known, ?array $state = null )
    {
        if ( $objectId !== null && $state === null )
        {
            $object = eZContentObject::fetch( (int)$objectId );
            $state  = $object instanceof eZContentObject ? $this->placementState( $object ) : null;
        }
        $mainNodeId = $state !== null ? $state['main_node_id'] : null;
        $steps      = array();

        $targets = array();
        foreach ( (array)$placement['additional_parent_node_ids'] as $id )
        {
            $targets[] = array( 'node_id' => (int)$id, 'planned' => false, 'via' => 'additional_parent_node_ids' );
        }
        foreach ( (array)$placement['additional_parent_remote_ids'] as $remote )
        {
            try
            {
                $targets[] = $this->nodeOfRemoteId( (string)$remote, $known, 'additional_parent_remote_ids' )
                           + array( 'via' => 'additional_parent_remote_ids', 'remote_id' => (string)$remote );
            }
            catch ( RuntimeException $e )
            {
                $steps[] = array( 'step' => 'add_location', 'remote_id' => (string)$remote, 'performed' => false, 'error' => $e->getMessage() );
            }
        }
        foreach ( $targets as $target )
        {
            if ( $state !== null && $target['node_id'] !== null && in_array( (int)$target['node_id'], $state['parent_node_ids'], true ) )
            {
                continue;
            }
            $steps[] = $this->placementStep( $dryRun || $mainNodeId === null, 'location', 'add_location',
                array( 'node_id' => $mainNodeId, 'target_node_id' => $target['node_id'] ),
                array( 'target_node_id' => $target['node_id'] ) + ( isset( $target['remote_id'] ) ? array( 'remote_id' => $target['remote_id'] ) : array() ) );
        }

        if ( $placement['section_id'] !== null && ( $state === null || (int)$state['section_id'] !== (int)$placement['section_id'] ) )
        {
            $steps[] = $this->placementStep( $dryRun || $mainNodeId === null, 'meta', 'set_section',
                array( 'node_id' => $mainNodeId, 'section_id' => (int)$placement['section_id'] ),
                array( 'section_id' => (int)$placement['section_id'] ) );
        }
        if ( $placement['hidden'] !== null && ( $state === null || (bool)$state['hidden'] !== (bool)$placement['hidden'] ) )
        {
            $steps[] = $this->placementStep( $dryRun || $mainNodeId === null, 'location', $placement['hidden'] ? 'hide' : 'unhide',
                array( 'node_id' => $mainNodeId ), array() );
        }
        if ( $placement['priority'] !== null && ( $state === null || (int)$state['priority'] !== (int)$placement['priority'] ) )
        {
            $steps[] = $this->placementStep( $dryRun || $mainNodeId === null, 'location', 'set_priority',
                array( 'node_id' => $mainNodeId, 'priority' => (int)$placement['priority'] ),
                array( 'priority' => (int)$placement['priority'] ) );
        }

        return $steps;
    }

    private function placementStep( $planOnly, $tool, $action, array $arguments, array $details )
    {
        $step = array( 'step' => $action ) + $details;
        if ( $planOnly )
        {
            return $step + array( 'performed' => false, 'planned' => true );
        }
        $result = $this->runPlacementTool( $tool, $action, $arguments );
        if ( !is_array( $result ) || isset( $result['error'] ) || !empty( $result['confirmation_required'] ) )
        {
            return $step + array(
                'performed' => false,
                'error'     => is_array( $result ) && isset( $result['error'] )
                    ? (string)$result['error']
                    : ( is_array( $result ) && isset( $result['message'] ) ? (string)$result['message'] : 'The step was not performed.' ),
            );
        }

        return $step + array( 'performed' => !isset( $result['performed'] ) || (bool)$result['performed'] )
            + ( isset( $result['job_id'] ) ? array( 'job_id' => $result['job_id'] ) : array() );
    }

    // ── upsert: kernel access (overridden in the unit tests) ─────────────────

    /**
     * The object with this remote id, in any status (published, draft,
     * archived = in the trash), or null.
     *
     * @return eZContentObject|null
     */
    protected function objectByRemoteId( $remoteId )
    {
        $object = eZContentObject::fetchByRemoteID( (string)$remoteId );

        return $object instanceof eZContentObject ? $object : null;
    }

    /**
     * Why $locale cannot be used, or null: it must be a language of this
     * installation (eZContentLanguage::fetchByLocale()), checked before
     * anything is written.
     */
    protected function languageRefusal( $locale )
    {
        if ( !is_string( $locale ) || !eZContentLanguage::fetchByLocale( $locale ) instanceof eZContentLanguage )
        {
            $known = array();
            foreach ( (array)eZContentLanguage::fetchList() as $language )
            {
                $known[] = (string)$language->attribute( 'locale' );
            }

            return sprintf( "Language '%s' is not a language of this installation (it has: %s). Add it first "
                            . '(bin/php/ezlanguage or the administration interface).', is_scalar( $locale ) ? (string)$locale : '?',
                            implode( ', ', $known ) );
        }

        return null;
    }

    /**
     * The identifiers of the attributes of $class that cannot be translated
     * (can_translate = 0).
     *
     * @return string[]
     */
    protected function nonTranslatableAttributes( eZContentClass $class )
    {
        $out = array();
        foreach ( $class->fetchAttributes() as $attribute )
        {
            if ( !(int)$attribute->attribute( 'can_translate' ) )
            {
                $out[] = (string)$attribute->attribute( 'identifier' );
            }
        }

        return $out;
    }

    protected function defaultLanguage()
    {
        return eZContentObject::defaultLanguage();
    }

    /**
     * The locale of the object's initial language.
     */
    protected function initialLanguage( eZContentObject $object )
    {
        $language = eZContentLanguage::fetch( (int)$object->attribute( 'initial_language_id' ) );

        return $language instanceof eZContentLanguage ? (string)$language->attribute( 'locale' ) : $this->defaultLanguage();
    }

    /**
     * Where the object stands: main node, its parent, visibility and
     * priority, the section, and the parents of all its locations.
     *
     * @return array 'main_node_id', 'parent_node_id', 'hidden', 'priority', 'section_id', 'parent_node_ids'
     */
    protected function placementState( eZContentObject $object )
    {
        $main    = $object->attribute( 'main_node' );
        $parents = array();
        foreach ( $object->assignedNodes( false ) as $row )
        {
            $parents[] = (int)$row['parent_node_id'];
        }

        return array(
            'main_node_id'    => $main instanceof eZContentObjectTreeNode ? (int)$main->attribute( 'node_id' ) : null,
            'parent_node_id'  => $main instanceof eZContentObjectTreeNode ? (int)$main->attribute( 'parent_node_id' ) : null,
            'hidden'          => $main instanceof eZContentObjectTreeNode ? (bool)$main->attribute( 'is_hidden' ) : false,
            'priority'        => $main instanceof eZContentObjectTreeNode ? (int)$main->attribute( 'priority' ) : 0,
            'section_id'      => (int)$object->attribute( 'section_id' ),
            'parent_node_ids' => $parents,
        );
    }

    /**
     * The current values of the given attributes in $language, in the form
     * they are compared in: toString() for "string", the serialized
     * ezobject:attribute element for "serialized". null for an attribute
     * the object has no value for in that language (a new translation).
     *
     * @return array<string, string|null>
     */
    protected function currentValues( eZContentObject $object, $language, array $identifiers, $format )
    {
        $out = array_fill_keys( $identifiers, null );
        if ( !in_array( (string)$language, (array)$object->availableLanguages(), true ) )
        {
            return $out;
        }
        $package = $format === 'serialized' ? new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_EXPORT, '' ) : null;
        foreach ( $object->fetchDataMap( false, (string)$language ) as $identifier => $attribute )
        {
            if ( !array_key_exists( (string)$identifier, $out ) )
            {
                continue;
            }
            if ( $package === null )
            {
                $out[$identifier] = (string)$attribute->toString();
                continue;
            }
            $node = $attribute->serialize( $package );
            if ( $node instanceof DOMNode && $node->ownerDocument instanceof DOMDocument )
            {
                $out[$identifier] = (string)$node->ownerDocument->saveXML( $node );
            }
        }

        return $out;
    }

    /**
     * A new version in $language with the given values, checked as on
     * create (a rejected value rolls the version back), then published
     * through the kernel's content/publish operation.
     *
     * @return array 'version_before', 'version_after', 'name', 'status', or 'rejected' => errors
     */
    protected function updateThroughKernel( eZContentObject $object, array $values, $format, $language )
    {
        $db       = eZDB::instance();
        $objectId = (int)$object->attribute( 'id' );
        $before   = (int)$object->attribute( 'current_version' );
        $db->begin();
        try
        {
            // A language the object lacks becomes a new translation, copied
            // from the initial language as content/edit does; the given
            // values are then set on that copy.
            $isNew   = !in_array( (string)$language, (array)$object->availableLanguages(), true );
            $initial = $isNew ? (string)$object->attribute( 'initial_language_code' ) : '';
            $version = $object->createNewVersionIn( (string)$language, $isNew && $initial !== '' ? $initial : false );
            if ( !$version instanceof eZContentObjectVersion )
            {
                throw new RuntimeException( "The kernel could not create a new version of object {$objectId}." );
            }
            $version->setAttribute( 'modified', time() );
            $version->store();

            $package  = new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_IMPORT, '' );
            $rejected = array();
            $seen     = array();
            foreach ( $version->contentObjectAttributes( (string)$language ) as $attribute )
            {
                $identifier = (string)$attribute->attribute( 'contentclass_attribute_identifier' );
                if ( !array_key_exists( $identifier, $values ) )
                {
                    continue;
                }
                $seen[$identifier] = true;
                $reason = self::setValue( $attribute, $values[$identifier], $format, $package );
                if ( $reason !== null )
                {
                    $rejected[] = array( 'attribute' => $identifier, 'reason' => $reason );
                }
            }
            foreach ( array_diff_key( $values, $seen ) as $identifier => $unused )
            {
                $rejected[] = array( 'attribute' => (string)$identifier, 'reason' => "the new version has no such attribute in {$language}" );
            }

            if ( $rejected !== array() )
            {
                $cleanup = self::removeRejectedVersion( $version );
                $db->rollback();

                return array( 'rejected' => $rejected ) + $cleanup;
            }
            $db->commit();
        }
        catch ( Throwable $e )
        {
            if ( $db->transactionCounter() > 0 )
            {
                $db->rollback();
            }
            throw $e instanceof RuntimeException ? $e : new RuntimeException( 'Updating the object failed: ' . $e->getMessage(), 0, $e );
        }

        $number = (int)$version->attribute( 'version' );
        try
        {
            $operation = eZOperationHandler::execute( 'content', 'publish', array( 'object_id' => $objectId, 'version' => $number ) );
        }
        catch ( Throwable $e )
        {
            throw new RuntimeException( "Publishing version {$number} of object {$objectId} failed: " . $e->getMessage() . '; '
                                        . self::discardDraftVersion( $objectId, $number ), 0, $e );
        }
        $reloaded  = eZContentObject::fetch( $objectId );
        $result    = array(
            'version_before' => $before,
            'version_after'  => $reloaded instanceof eZContentObject ? (int)$reloaded->attribute( 'current_version' ) : null,
            'name'           => $reloaded instanceof eZContentObject ? (string)$reloaded->attribute( 'name' ) : null,
        );
        if ( !is_array( $operation ) || !isset( $operation['status'] ) || $operation['status'] != eZModuleOperationInfo::STATUS_CONTINUE )
        {
            // A workflow can hold the publish back (pending).
            $result['status'] = is_array( $operation ) && isset( $operation['status'] ) ? $operation['status'] : null;
        }

        return $result;
    }

    /**
     * Removes a version whose values were rejected, inside the transaction
     * that is rolled back afterwards: eZContentObjectVersion::removeThis()
     * lets each datatype delete what it stored for that version (files of
     * ezbinaryfile, ezmedia, ezimage that no other version uses), which a
     * rollback alone would leave in the storage directory.
     *
     * @return array 'cleanup' => what was done
     */
    private static function removeRejectedVersion( $version )
    {
        try
        {
            $version->removeThis();

            return array( 'cleanup' => 'The rejected version was removed; files it had stored were deleted where no other version uses them.' );
        }
        catch ( Throwable $e )
        {
            return array(
                'cleanup'      => 'The rejected version could not be removed: ' . $e->getMessage(),
                'orphan_files' => 'Files the rejected values had stored may remain in the storage directory.',
            );
        }
    }

    /**
     * After a failed publish of a new object: removes it again (nodes and
     * all versions, eZContentObjectOperations::remove()). Says what happened.
     */
    private static function discardNewObject( $objectId )
    {
        try
        {
            eZContentObjectOperations::remove( (int)$objectId, false );
            $left = eZContentObject::fetch( (int)$objectId );
            if ( $left instanceof eZContentObject )
            {
                $left->purge();
            }

            return 'the new object was removed again; nothing was created.';
        }
        catch ( Throwable $e )
        {
            return "object {$objectId} could not be removed again (" . $e->getMessage() . '); remove it with exp_content_write delete '
                 . 'or exp_trash_write.';
        }
    }

    /**
     * After a failed publish of a new version: removes that version, unless
     * the publish got as far as making it the published one.
     */
    private static function discardDraftVersion( $objectId, $number )
    {
        try
        {
            $object  = eZContentObject::fetch( (int)$objectId );
            $version = $object instanceof eZContentObject ? $object->version( (int)$number ) : null;
            if ( !$version instanceof eZContentObjectVersion )
            {
                return "version {$number} is gone already.";
            }
            if ( (int)$version->attribute( 'status' ) === eZContentObjectVersion::STATUS_PUBLISHED )
            {
                return "version {$number} was published nevertheless; check it with exp_content_versions.";
            }
            $version->removeThis();

            return "the draft version {$number} was removed again; the object is unchanged.";
        }
        catch ( Throwable $e )
        {
            return "the draft version {$number} could not be removed (" . $e->getMessage() . '); remove it with exp_content_meta_write '
                 . 'remove_drafts.';
        }
    }

    /**
     * Runs one placement step through the tool that owns it.
     */
    protected function runPlacementTool( $tool, $action, array $arguments )
    {
        $class    = $tool === 'meta' ? 'expMcpContentMetaWriteTool' : 'expMcpLocationWriteTool';
        $instance = new $class( $this->security, $this->logger, $this->siteAccess, $this->ini, $this->guardian );

        return $instance->run( ...( array( 'action' => $action ) + $arguments ) );
    }

    // ── delete ───────────────────────────────────────────────────────────────

    private function delete( $nodeId, $moveToTrash, $confirmNodes )
    {
        if ( $nodeId === null )
        {
            return array( 'error' => 'delete requires "node_id".' );
        }

        $node = eZContentObjectTreeNode::fetch( (int)$nodeId );
        if ( !$node instanceof eZContentObjectTreeNode )
        {
            return array( 'error' => "Node {$nodeId} does not exist." );
        }

        $object = $node->attribute( 'object' );
        if ( !$object instanceof eZContentObject )
        {
            return array( 'error' => "Node {$nodeId} has no content object." );
        }

        $this->guardian->assertCan( $object, 'remove' );
        // Removing the write account, or a group its roles come from, takes
        // the account's rights with it. Updating its own object is allowed:
        // it changes no role or group.
        $this->guardian->assertNotWriteAccount( (int)$object->attribute( 'id' ), 'deletes', true );

        $toTrash = $moveToTrash === null ? true : (bool)$moveToTrash;

        // Counting first is the whole point: a node id gives no hint of how
        // much hangs below it, and removal takes the subtree with it.
        $subtreeCount = 1 + (int)$node->subTreeCount( array( 'IgnoreVisibility' => true ) );

        if ( $subtreeCount > self::DELETE_CONFIRM_THRESHOLD && (int)$confirmNodes !== $subtreeCount )
        {
            return array(
                'action'         => 'delete',
                'node_id'        => (int)$nodeId,
                'name'           => (string)$node->attribute( 'name' ),
                'affected_nodes' => $subtreeCount,
                'performed'      => false,
                'confirmation_required' => true,
                'message'        => sprintf(
                    'Deleting node %d would remove %d nodes including its subtree. Repeat the call with '
                    . '"confirm_nodes": %d to proceed.',
                    (int)$nodeId,
                    $subtreeCount,
                    $subtreeCount
                ),
            );
        }

        // What content/removeobject asks before it offers the button: every
        // node of the subtree removable, no object pending, and no more
        // descendants than [RemoveSettings] MaxNodesRemoveSubtree.
        $info    = eZContentObjectTreeNode::subtreeRemovalInformation( array( (int)$nodeId ) );
        $refusal = self::removalRefusal( is_array( $info ) ? $info : array(), self::maxNodesRemoveSubtree() );
        if ( $refusal !== null )
        {
            return array(
                'action'         => 'delete',
                'node_id'        => (int)$nodeId,
                'affected_nodes' => $subtreeCount,
                'performed'      => false,
                'error'          => $refusal,
            );
        }

        $objectId = (int)$object->attribute( 'id' );
        $name     = (string)$node->attribute( 'name' );

        eZContentObjectTreeNode::removeSubtrees( array( (int)$nodeId ), $toTrash );

        $this->guardian->audit( 'content.delete', array(
            'node_id'        => (int)$nodeId,
            'object_id'      => $objectId,
            'affected_nodes' => $subtreeCount,
            'move_to_trash'  => $toTrash,
        ) );
        $this->guardian->invalidate( array( $objectId ) );

        return array(
            'action'         => 'delete',
            'node_id'        => (int)$nodeId,
            'object_id'      => $objectId,
            'name'           => $name,
            'affected_nodes' => $subtreeCount,
            'move_to_trash'  => $toTrash,
            'performed'      => true,
        );
    }

    // ── prune ────────────────────────────────────────────────────────────────

    /**
     * Moves to the trash the objects a feed no longer carries.
     *
     * The scope is narrow on purpose and every part of it is required: a
     * subtree ("parent_node_id"), one or more classes, and a remote id
     * prefix. A candidate is a published object of those classes whose remote
     * id starts with the prefix, that has a location below the subtree root,
     * and whose remote id is not in "keep_remote_ids".
     *
     * Candidates are skipped, with the reason, when they are the write
     * account or a group above it, when one of their locations lies outside
     * the subtree (removing the object would take that location too), when
     * a node below them is not itself removed in this call (removing the
     * node would take it along), or when the kernel refuses the removal.
     *
     * Without "confirm_objects" nothing is written: the answer lists what
     * would be removed, its "count" and its "plan_hash" (sha1 of the sorted
     * object ids). With "confirm_objects" and "confirm_plan" equal to those,
     * the list is recomputed (a different set is refused, also when only
     * one candidate was swapped for another) and each object is checked once more
     * right before it goes to the trash through the content/delete operation
     * (the path of content/removeobject). Never purged.
     *
     * @param array $args    class_identifiers, remote_id_prefix, keep_remote_ids, confirm_objects, confirm_plan
     * @param array $foreign top-level arguments prune does not take
     */
    private function prune( $parentNodeId, $classIdentifier, array $args, array $foreign )
    {
        foreach ( $foreign as $key => $value )
        {
            if ( $value !== null )
            {
                return array( 'error' => "prune does not take \"{$key}\": it selects by parent_node_id, class and "
                                       . 'remote_id_prefix, and always moves to the trash.' );
            }
        }

        $scope = $this->pruneScope( $parentNodeId, $classIdentifier, $args );
        if ( isset( $scope['error'] ) )
        {
            return $scope;
        }

        $plan    = $this->prunePlan( $scope );
        $count   = count( $plan['candidates'] );
        $hash    = self::prunePlanHash( array_keys( $plan['candidates'] ) );
        $confirm = $args['confirm_objects'];
        $planArg = $args['confirm_plan'];
        $answer  = array(
            'action'     => 'prune',
            'siteaccess' => $this->siteAccess,
            'scope'      => $scope['public'],
        );

        if ( $confirm === null || $planArg === null || (int)$confirm !== $count || (string)$planArg !== $hash || $count === 0 )
        {
            $answer += array(
                'performed'             => false,
                'count'                 => $count,
                'plan_hash'             => $hash,
                'candidates'            => array_values( array_map( array( __CLASS__, 'pruneEntry' ), $plan['candidates'] ) ),
                'skipped'               => $plan['skipped'],
                'kept'                  => $plan['kept'],
                'deferred'              => $plan['deferred'],
                'max_removals'          => $plan['max'],
                'confirmation_required' => $count > 0,
            );
            if ( $confirm !== null && (int)$confirm !== $count )
            {
                $answer['error'] = sprintf( '"confirm_objects" is %d, but the scope holds %d objects to remove now. Nothing was '
                                            . 'removed; check the list and confirm its count and plan_hash.', (int)$confirm, $count );
            }
            elseif ( ( $confirm === null ) !== ( $planArg === null ) )
            {
                $answer['error'] = '"confirm_objects" and "confirm_plan" go together: give both, from the same unconfirmed call. '
                                 . 'Nothing was removed.';
            }
            elseif ( $planArg !== null && (string)$planArg !== $hash )
            {
                $answer['error'] = 'The candidates changed since that list was made ("confirm_plan" does not match the plan_hash '
                                 . 'of this list). Nothing was removed; check this list and confirm its count and plan_hash.';
            }
            else
            {
                $answer['message'] = $count > 0
                    ? sprintf( 'Nothing was removed. Repeat the call with "confirm_objects": %d and "confirm_plan": "%s" to move '
                               . 'these %d objects to the trash.', $count, $hash, $count )
                    : 'Nothing to remove in this scope.';
            }
            if ( $scope['warnings'] !== array() )
            {
                $answer['warnings'] = $scope['warnings'];
            }

            return $answer;
        }

        $result = $this->pruneRun( $scope, $plan['candidates'] );

        $answer += array(
            'performed'     => $result['removed'] !== array(),
            'count_removed' => count( $result['removed'] ),
            'removed'       => $result['removed'],
            'skipped'       => array_merge( $plan['skipped'], $result['skipped'] ),
            'kept'          => $plan['kept'],
            'deferred'      => $plan['deferred'],
            'max_removals'  => $plan['max'],
        );
        if ( $plan['deferred'] > 0 )
        {
            $answer['message'] = sprintf( '%d more objects are beyond [ToolSettings] ContentWritePruneMax (%d); call again '
                                          . 'without "confirm_objects" for the next part.', $plan['deferred'], $plan['max'] );
        }
        if ( $scope['warnings'] !== array() )
        {
            $answer['warnings'] = $scope['warnings'];
        }

        return $answer;
    }

    /**
     * Checks and resolves the scope of prune.
     *
     * @return array the scope, or array( 'error' => ... )
     */
    private function pruneScope( $parentNodeId, $classIdentifier, array $args )
    {
        if ( $parentNodeId === null )
        {
            return array( 'error' => 'prune requires "parent_node_id": the subtree to prune.' );
        }

        $identifiers = $args['class_identifiers'];
        if ( ( $classIdentifier === null ) === ( $identifiers === null ) )
        {
            return array( 'error' => 'prune requires exactly one of "class_identifier" and "class_identifiers".' );
        }
        $identifiers = $identifiers === null ? array( $classIdentifier ) : $identifiers;
        if ( !is_array( $identifiers ) || $identifiers === array() )
        {
            return array( 'error' => '"class_identifiers" must be a non-empty list of class identifiers.' );
        }

        $prefix  = $args['remote_id_prefix'];
        $refusal = self::prunePrefixRefusal( $prefix );
        if ( $refusal !== null )
        {
            return array( 'error' => $refusal );
        }

        $keep = $args['keep_remote_ids'];
        if ( $keep === null )
        {
            return array( 'error' => 'prune requires "keep_remote_ids", the remote ids still in the source. To remove every object '
                                   . 'in scope, give "keep_remote_ids": [] explicitly.' );
        }
        if ( !is_array( $keep ) )
        {
            return array( 'error' => '"keep_remote_ids" must be a list of remote ids.' );
        }
        $keepMax = $this->pruneKeepMax();
        if ( count( $keep ) > $keepMax )
        {
            return array(
                'error'    => sprintf( '%d keep_remote_ids given, at most %d are allowed ([ToolSettings] ContentWritePruneKeepMax). '
                                       . 'Nothing was removed.', count( $keep ), $keepMax ),
                'keep_max' => $keepMax,
            );
        }
        $keepSet  = array();
        $matching = 0;
        foreach ( $keep as $remoteId )
        {
            if ( !is_string( $remoteId ) || $remoteId === '' )
            {
                return array( 'error' => '"keep_remote_ids" must hold non-empty strings only.' );
            }
            $keepSet[$remoteId] = true;
            if ( strncmp( $remoteId, $prefix, strlen( $prefix ) ) === 0 )
            {
                $matching++;
            }
        }
        $warnings = array();
        if ( $keepSet === array() )
        {
            $warnings[] = '"keep_remote_ids" is empty: every object in scope is a candidate.';
        }
        elseif ( $matching === 0 )
        {
            // A list of the wrong ids would keep nothing and empty the scope.
            return array( 'error' => "None of the keep_remote_ids starts with '{$prefix}'. Such a list keeps nothing; give the "
                                   . 'remote ids of the source, or [] to remove every object in scope.' );
        }
        elseif ( $matching < count( $keepSet ) )
        {
            $warnings[] = sprintf( '%d keep_remote_ids do not start with \'%s\' and are ignored.', count( $keepSet ) - $matching, $prefix );
        }

        $root = $this->pruneRoot( (int)$parentNodeId );
        if ( $root === null )
        {
            return array( 'error' => "Node {$parentNodeId} does not exist." );
        }
        if ( $root['node_id'] <= 1 || substr_count( $root['path_string'], '/' ) < 3 )
        {
            return array( 'error' => "Node {$parentNodeId} is the root of the tree; prune needs a subtree." );
        }

        $userClassIds = $this->userClassIds();
        $classes      = array();
        foreach ( $identifiers as $identifier )
        {
            if ( !is_string( $identifier ) || $identifier === '' )
            {
                return array( 'error' => '"class_identifiers" must hold non-empty strings only.' );
            }
            $class = $this->pruneClass( $identifier );
            if ( $class === null )
            {
                return array( 'error' => "Unknown class '{$identifier}'." );
            }
            if ( $class['user_account'] || in_array( $class['id'], $userClassIds, true ) )
            {
                return array( 'error' => "Class '{$identifier}' holds user accounts or user groups; prune never removes those. "
                                       . 'Use exp_user_write or the administration interface.' );
            }
            $classes[$class['id']] = $class['identifier'];
        }

        return array(
            'root'     => $root,
            'classes'  => $classes,
            'prefix'   => $prefix,
            'keep'     => $keepSet,
            'warnings' => $warnings,
            'public'   => array(
                'parent_node_id'    => $root['node_id'],
                'parent_name'       => $root['name'],
                'class_identifiers' => array_values( $classes ),
                'remote_id_prefix'  => $prefix,
                'keep_given'        => count( $keepSet ),
            ),
        );
    }

    /**
     * Why a remote id prefix is refused, or null.
     *
     * The kernel gives every object a remote id of 32 hexadecimal digits
     * (an md5 hash) unless an import sets one. A prefix of hexadecimal
     * digits alone would therefore also match kernel-made remote ids, by
     * chance, anywhere in the subtree; a prefix with at least one other
     * character ("feed-", "news_") cannot.
     */
    public static function prunePrefixRefusal( $prefix )
    {
        if ( !is_string( $prefix ) || $prefix === '' )
        {
            return 'prune requires "remote_id_prefix": only objects whose remote id starts with it are pruned.';
        }
        if ( mb_strlen( $prefix ) < self::PRUNE_MIN_PREFIX )
        {
            return sprintf( '"remote_id_prefix" must have at least %d characters.', self::PRUNE_MIN_PREFIX );
        }
        if ( !preg_match( '/[^0-9a-f]/i', $prefix ) )
        {
            return "\"remote_id_prefix\" '{$prefix}' is hexadecimal digits only, the form of the kernel's own remote ids (md5). "
                 . 'Use a prefix with a character that is no hexadecimal digit, as an import sets it ("feed-", "news_").';
        }

        return null;
    }

    /**
     * What the prune would remove now: candidates in the order of removal
     * (deepest first), skips with reasons, kept and deferred counts.
     */
    private function prunePlan( array $scope )
    {
        $root     = $scope['root'];
        $rows     = $this->objectRows( $this->pruneCandidateIds( $root['path_string'], $root['node_id'], array_keys( $scope['classes'] ),
                                                                 $scope['prefix'] ) );
        $identity = $this->guardian->ownIdentity();
        $skipped  = array();
        $eligible = array();
        $kept     = 0;
        foreach ( $rows as $id => $row )
        {
            if ( !self::pruneMatches( $row, $scope ) )
            {
                continue;
            }
            if ( isset( $scope['keep'][$row['remote_id']] ) )
            {
                $kept++;
                continue;
            }
            $refusal = self::pruneObjectRefusal( $row, $root, $identity );
            if ( $refusal !== null )
            {
                $skipped[] = self::pruneEntry( $row, $scope ) + $refusal;
                continue;
            }
            $eligible[$id] = $row;
        }

        uasort( $eligible, static function ( array $a, array $b ) {
            return array( self::maxDepth( $b ), $a['object_id'] ) <=> array( self::maxDepth( $a ), $b['object_id'] );
        } );

        $below = self::objectsBelow( $eligible, $this->subtreeNodes( $root['path_string'] ) );
        foreach ( self::pruneBlocked( $eligible, $below ) as $id => $blockers )
        {
            $skipped[] = self::pruneEntry( $rows[$id], $scope ) + self::hasChildren( $blockers );
        }

        $max       = $this->pruneMax();
        $plan      = array_slice( $eligible, 0, $max, true );
        $deferred  = count( $eligible ) - count( $plan );
        // A node whose children are beyond the cap waits for a later call.
        $deferred += count( self::pruneBlocked( $plan, $below ) );

        foreach ( $plan as $id => $row )
        {
            $refusal = $this->pruneRemovalRefusal( self::nodeIds( $row ) );
            if ( $refusal !== null )
            {
                unset( $plan[$id] );
                $skipped[] = self::pruneEntry( $row, $scope ) + $refusal;
            }
        }
        foreach ( self::pruneBlocked( $plan, $below ) as $id => $blockers )
        {
            $skipped[] = self::pruneEntry( $rows[$id], $scope ) + self::hasChildren( $blockers );
        }

        foreach ( $plan as $id => $row )
        {
            $plan[$id]['class_identifier'] = $scope['classes'][$row['class_id']];
        }

        return array( 'candidates' => $plan, 'skipped' => $skipped, 'kept' => $kept, 'deferred' => $deferred, 'max' => $max );
    }

    /**
     * Removes the planned objects one by one, each checked again right
     * before it goes to the trash.
     */
    private function pruneRun( array $scope, array $plan )
    {
        $identity  = $this->guardian->ownIdentity();
        $removed   = array();
        $skipped   = array();
        $remaining = $plan;
        foreach ( $plan as $id => $planned )
        {
            unset( $remaining[$id] );
            $rows = $this->objectRows( array( $id ) );
            $row  = $rows[$id] ?? null;
            if ( $row === null || $row['status'] !== self::OBJECT_PUBLISHED )
            {
                $skipped[] = self::pruneEntry( $planned, $scope ) + array(
                    'reason'  => 'gone',
                    'message' => 'No longer published (in the trash or removed, possibly with an ancestor removed in this call).',
                );
                continue;
            }
            if ( !self::pruneMatches( $row, $scope ) || isset( $scope['keep'][$row['remote_id']] ) )
            {
                $skipped[] = self::pruneEntry( $row, $scope ) + array(
                    'reason'  => 'changed',
                    'message' => 'Its remote id or class changed since the list was made.',
                );
                continue;
            }
            $refusal = self::pruneObjectRefusal( $row, $scope['root'], $identity );
            if ( $refusal === null )
            {
                $blockers = array_diff( $this->descendantObjectIds( $row['nodes'] ), array( $id ), array_keys( $remaining ) );
                $refusal  = $blockers === array() ? null : self::hasChildren( $blockers );
            }
            if ( $refusal === null )
            {
                $refusal = $this->pruneRemovalRefusal( self::nodeIds( $row ) );
            }
            if ( $refusal !== null )
            {
                $skipped[] = self::pruneEntry( $row, $scope ) + $refusal;
                continue;
            }

            try
            {
                $this->pruneToTrash( self::nodeIds( $row ) );
            }
            catch ( Throwable $e )
            {
                $skipped[] = self::pruneEntry( $row, $scope ) + array( 'reason' => 'error', 'message' => $e->getMessage() );
                break;
            }

            $after = $this->objectRows( array( $id ) );
            if ( !isset( $after[$id] ) || $after[$id]['status'] !== self::OBJECT_ARCHIVED )
            {
                $skipped[] = self::pruneEntry( $row, $scope ) + array(
                    'reason'  => 'not_removed',
                    'message' => 'The kernel did not move the object to the trash (a workflow may have stopped content/delete).',
                );
                continue;
            }

            $entry     = self::pruneEntry( $row, $scope );
            $removed[] = $entry + array( 'in_trash' => true );
            $this->guardian->audit( 'content.prune', array(
                'object_id'        => $entry['object_id'],
                'remote_id'        => $entry['remote_id'],
                'class_identifier' => $entry['class_identifier'],
                'node_ids'         => $entry['node_ids'],
                'parent_node_id'   => $scope['root']['node_id'],
                'move_to_trash'    => true,
            ) );
            $this->guardian->invalidate( array( $id ) );
        }

        return array( 'removed' => $removed, 'skipped' => $skipped );
    }

    /**
     * The fingerprint of a list of candidates: sha1 of the sorted object ids.
     */
    public static function prunePlanHash( array $objectIds )
    {
        $objectIds = array_map( 'intval', $objectIds );
        sort( $objectIds );

        return sha1( implode( ',', $objectIds ) );
    }

    /** Whether a row lies in the scope's classes and prefix, published. */
    private static function pruneMatches( array $row, array $scope )
    {
        return $row['status'] === self::OBJECT_PUBLISHED
            && isset( $scope['classes'][$row['class_id']] )
            && strncmp( $row['remote_id'], $scope['prefix'], strlen( $scope['prefix'] ) ) === 0;
    }

    /**
     * Why an object of the scope is never removed, as array( reason,
     * message ), or null.
     */
    private static function pruneObjectRefusal( array $row, array $root, array $identity )
    {
        if ( expMcpWriteGuard::inIdentity( $row['object_id'], $identity ) )
        {
            return array( 'reason' => 'write_account', 'message' => 'The write account or a group above it is never removed.' );
        }
        if ( $row['nodes'] === array() )
        {
            return array( 'reason' => 'no_location', 'message' => 'The object has no location.' );
        }
        $outside = array();
        foreach ( $row['nodes'] as $node )
        {
            if ( $node['node_id'] === $root['node_id'] )
            {
                return array( 'reason' => 'scope_root', 'message' => 'The object is the subtree root itself.' );
            }
            if ( strpos( $node['path_string'], $root['path_string'] ) !== 0 )
            {
                $outside[] = $node['node_id'];
            }
        }
        if ( $outside !== array() )
        {
            return array(
                'reason'           => 'outside_scope',
                'message'          => 'The object also has locations outside the subtree; removing it would take them too. '
                                    . 'Remove those locations first (exp_location_write) or leave the object.',
                'outside_node_ids' => $outside,
            );
        }

        return null;
    }

    /**
     * Drops from $set, until nothing changes, every object with an object
     * below it that is not in $set.
     *
     * @return array object id => the blocking object ids
     */
    private static function pruneBlocked( array &$set, array $below )
    {
        $dropped = array();
        do
        {
            $changed = false;
            foreach ( array_keys( $set ) as $id )
            {
                $blockers = array_values( array_diff( $below[$id] ?? array(), array_keys( $set ) ) );
                if ( $blockers !== array() )
                {
                    unset( $set[$id] );
                    $dropped[$id] = $blockers;
                    $changed      = true;
                }
            }
        }
        while ( $changed );

        return $dropped;
    }

    /**
     * For each object of $set, the objects below any of its locations,
     * from one listing of the subtree: every node adds its object to the
     * objects whose nodes lie on its path.
     *
     * @param array $set   object id => row
     * @param array $nodes node_id, object_id, path_string of the subtree
     * @return array object id => object ids below it
     */
    private static function objectsBelow( array $set, array $nodes )
    {
        $owner = array();
        foreach ( $set as $id => $row )
        {
            foreach ( $row['nodes'] as $node )
            {
                $owner[$node['node_id']] = $id;
            }
        }
        $below = array_fill_keys( array_keys( $set ), array() );
        foreach ( $nodes as $node )
        {
            $path = array_map( 'intval', array_filter( explode( '/', (string)$node['path_string'] ), 'strlen' ) );
            foreach ( $path as $ancestor )
            {
                if ( $ancestor !== (int)$node['node_id'] && isset( $owner[$ancestor] ) && $owner[$ancestor] !== (int)$node['object_id'] )
                {
                    $below[$owner[$ancestor]][(int)$node['object_id']] = true;
                }
            }
        }

        return array_map( 'array_keys', $below );
    }

    private static function hasChildren( array $blockers )
    {
        $blockers = array_values( array_map( 'intval', $blockers ) );

        return array(
            'reason'              => 'has_children',
            'message'             => 'Objects below it are not removed in this call; removing it would take them along.',
            'blocking_object_ids' => array_slice( $blockers, 0, 20 ),
        );
    }

    /** One object of an answer. */
    private static function pruneEntry( array $row, array $scope = array() )
    {
        $class = $row['class_identifier'] ?? ( $scope['classes'][$row['class_id']] ?? null );

        return array(
            'object_id'        => $row['object_id'],
            'remote_id'        => $row['remote_id'],
            'name'             => $row['name'],
            'class_identifier' => $class,
            'main_node_id'     => $row['main_node_id'],
            'node_ids'         => self::nodeIds( $row ),
        );
    }

    private static function nodeIds( array $row )
    {
        return array_map( static function ( array $node ) { return $node['node_id']; }, $row['nodes'] );
    }

    private static function maxDepth( array $row )
    {
        $depth = 0;
        foreach ( $row['nodes'] as $node )
        {
            $depth = max( $depth, (int)$node['depth'] );
        }

        return $depth;
    }

    /** [ToolSettings] ContentWritePruneMax, at least 1. */
    private function pruneMax()
    {
        return max( 1, (int)$this->setting( 'ToolSettings', 'ContentWritePruneMax', self::DEFAULT_PRUNE_MAX ) );
    }

    /** [ToolSettings] ContentWritePruneKeepMax, at least 1. */
    private function pruneKeepMax()
    {
        return max( 1, (int)$this->setting( 'ToolSettings', 'ContentWritePruneKeepMax', self::DEFAULT_PRUNE_KEEP_MAX ) );
    }

    // ── prune: kernel access (overridden in the unit tests) ──────────────────

    /**
     * The subtree root: node_id, path_string, name; or null.
     */
    protected function pruneRoot( $nodeId )
    {
        $node = eZContentObjectTreeNode::fetch( (int)$nodeId );
        if ( !$node instanceof eZContentObjectTreeNode )
        {
            return null;
        }

        return array(
            'node_id'     => (int)$node->attribute( 'node_id' ),
            'path_string' => (string)$node->attribute( 'path_string' ),
            'name'        => (string)$node->attribute( 'name' ),
        );
    }

    /**
     * A class: id, identifier and whether it has an ezuser attribute; or null.
     */
    protected function pruneClass( $identifier )
    {
        $class = eZContentClass::fetchByIdentifier( (string)$identifier );
        if ( !$class instanceof eZContentClass )
        {
            return null;
        }
        $userAccount = false;
        foreach ( (array)$class->fetchAttributes() as $attribute )
        {
            if ( $attribute->attribute( 'data_type_string' ) === 'ezuser' )
            {
                $userAccount = true;
            }
        }

        return array(
            'id'           => (int)$class->attribute( 'id' ),
            'identifier'   => (string)$class->attribute( 'identifier' ),
            'user_account' => $userAccount,
        );
    }

    /**
     * site.ini [UserSettings] UserClassID and UserGroupClassID.
     *
     * @return int[]
     */
    protected function userClassIds()
    {
        $ini = eZINI::instance( 'site.ini' );
        $ids = array();
        foreach ( array( 'UserClassID', 'UserGroupClassID' ) as $key )
        {
            if ( $ini->hasVariable( 'UserSettings', $key ) && (int)$ini->variable( 'UserSettings', $key ) > 0 )
            {
                $ids[] = (int)$ini->variable( 'UserSettings', $key );
            }
        }

        return $ids;
    }

    /**
     * The published objects of these classes whose remote id starts with
     * $prefix and that have a location below the root. The prefix is
     * compared once more, case-sensitively, in PHP (pruneMatches()): the
     * column's collation may ignore case.
     *
     * @return int[]
     */
    protected function pruneCandidateIds( $rootPath, $rootNodeId, array $classIds, $prefix )
    {
        $db  = eZDB::instance();
        $sql = 'SELECT DISTINCT o.id FROM ezcontentobject o, ezcontentobject_tree t'
             . ' WHERE t.contentobject_id = o.id'
             . ' AND o.status = ' . self::OBJECT_PUBLISHED
             . ' AND o.contentclass_id IN (' . implode( ',', array_map( 'intval', $classIds ) ) . ')'
             . ' AND SUBSTR( o.remote_id, 1, ' . mb_strlen( (string)$prefix ) . " ) = '" . $db->escapeString( (string)$prefix ) . "'"
             . " AND t.path_string LIKE '" . $db->escapeString( (string)$rootPath ) . "%'"
             . ' AND t.node_id <> ' . (int)$rootNodeId;

        return array_map( 'intval', array_column( (array)$db->arrayQuery( $sql ), 'id' ) );
    }

    /**
     * Objects by id, with every location: object_id, remote_id, name,
     * class_id, status, main_node_id, nodes (node_id, path_string, depth).
     *
     * @return array object id => row
     */
    protected function objectRows( array $ids )
    {
        $db   = eZDB::instance();
        $rows = array();
        foreach ( array_chunk( array_map( 'intval', $ids ), 500 ) as $chunk )
        {
            $in = implode( ',', $chunk );
            foreach ( (array)$db->arrayQuery( "SELECT id, remote_id, name, contentclass_id, status FROM ezcontentobject WHERE id IN ({$in})" ) as $row )
            {
                $rows[(int)$row['id']] = array(
                    'object_id'    => (int)$row['id'],
                    'remote_id'    => (string)$row['remote_id'],
                    'name'         => (string)$row['name'],
                    'class_id'     => (int)$row['contentclass_id'],
                    'status'       => (int)$row['status'],
                    'main_node_id' => null,
                    'nodes'        => array(),
                );
            }
            $nodes = (array)$db->arrayQuery( 'SELECT node_id, contentobject_id, main_node_id, path_string, depth FROM ezcontentobject_tree '
                                             . "WHERE contentobject_id IN ({$in}) ORDER BY node_id" );
            foreach ( $nodes as $node )
            {
                $objectId = (int)$node['contentobject_id'];
                if ( !isset( $rows[$objectId] ) )
                {
                    continue;
                }
                $rows[$objectId]['nodes'][] = array(
                    'node_id'     => (int)$node['node_id'],
                    'path_string' => (string)$node['path_string'],
                    'depth'       => (int)$node['depth'],
                );
                if ( (int)$node['node_id'] === (int)$node['main_node_id'] )
                {
                    $rows[$objectId]['main_node_id'] = (int)$node['node_id'];
                }
            }
        }

        return $rows;
    }

    /**
     * Every node of the subtree below $rootPath, in one query.
     *
     * @return array list of node_id, object_id, path_string
     */
    protected function subtreeNodes( $rootPath )
    {
        $db   = eZDB::instance();
        $rows = (array)$db->arrayQuery( 'SELECT node_id, contentobject_id, path_string FROM ezcontentobject_tree'
                                        . " WHERE path_string LIKE '" . $db->escapeString( (string)$rootPath ) . "%'" );

        return array_map( static function ( array $row ) {
            return array( 'node_id' => (int)$row['node_id'], 'object_id' => (int)$row['contentobject_id'],
                          'path_string' => (string)$row['path_string'] );
        }, $rows );
    }

    /**
     * The objects below these nodes (not the nodes themselves).
     *
     * @param array $nodes node_id, path_string
     * @return int[]
     */
    protected function descendantObjectIds( array $nodes )
    {
        $db  = eZDB::instance();
        $ids = array();
        foreach ( $nodes as $node )
        {
            $sql = 'SELECT DISTINCT contentobject_id FROM ezcontentobject_tree'
                 . " WHERE path_string LIKE '" . $db->escapeString( (string)$node['path_string'] ) . "%'"
                 . ' AND node_id <> ' . (int)$node['node_id'];
            foreach ( (array)$db->arrayQuery( $sql ) as $row )
            {
                $ids[(int)$row['contentobject_id']] = true;
            }
        }

        return array_keys( $ids );
    }

    /**
     * Why the write account may not move these nodes to the trash, as
     * array( reason, message ), or null: canRemove() of every node (the
     * content/remove policy), then what content/removeobject asks before it
     * offers the button (eZContentObjectTreeNode::subtreeRemovalInformation():
     * nothing pending, removable, within [RemoveSettings]
     * MaxNodesRemoveSubtree, and the trash allowed for the object).
     */
    protected function pruneRemovalRefusal( array $nodeIds )
    {
        foreach ( $nodeIds as $nodeId )
        {
            $node = eZContentObjectTreeNode::fetch( (int)$nodeId );
            if ( !$node instanceof eZContentObjectTreeNode )
            {
                return array( 'reason' => 'gone', 'message' => "Node {$nodeId} no longer exists." );
            }
            try
            {
                $this->guardian->assertCanNode( $node, 'remove' );
            }
            catch ( RuntimeException $e )
            {
                return array( 'reason' => 'no_permission', 'message' => $e->getMessage() );
            }
        }

        $info    = eZContentObjectTreeNode::subtreeRemovalInformation( array_map( 'intval', $nodeIds ) );
        $info    = is_array( $info ) ? $info : array();
        $refusal = self::removalRefusal( $info, self::maxNodesRemoveSubtree() );
        if ( $refusal !== null )
        {
            return array( 'reason' => 'not_removable', 'message' => $refusal );
        }
        if ( empty( $info['move_to_trash'] ) )
        {
            return array( 'reason' => 'no_trash', 'message' => 'The kernel would remove this object for good instead of moving it '
                                                             . 'to the trash; prune only moves to the trash.' );
        }

        return null;
    }

    /**
     * Moves the nodes (all locations of one object) to the trash the way
     * content/removeobject does: the content/delete operation, or
     * eZContentOperationCollection::deleteObject() without it.
     */
    protected function pruneToTrash( array $nodeIds )
    {
        $nodeIds = array_map( 'intval', $nodeIds );
        if ( eZOperationHandler::operationIsAvailable( 'content_delete' ) )
        {
            eZOperationHandler::execute( 'content', 'delete', array( 'node_id_list' => $nodeIds, 'move_to_trash' => true ), null, true );
        }
        else
        {
            eZContentOperationCollection::deleteObject( $nodeIds, true );
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * Why the kernel's removal information forbids the removal, or null.
     *
     * @param array $info eZContentObjectTreeNode::subtreeRemovalInformation()
     * @param int   $max  [RemoveSettings] MaxNodesRemoveSubtree
     */
    public static function removalRefusal( array $info, $max )
    {
        if ( !empty( $info['has_pending_object'] ) )
        {
            return 'An object in this subtree is being published right now (pending); try again once it is done.';
        }

        $items = isset( $info['delete_list'] ) && is_array( $info['delete_list'] ) ? $info['delete_list'] : array();
        if ( $items === array() )
        {
            return 'The kernel reports nothing it could remove here.';
        }

        foreach ( $items as $item )
        {
            $name = (string)( $item['node_name'] ?? '' );
            if ( empty( $item['can_remove'] ) )
            {
                return "The write account may not remove '{$name}'.";
            }
            if ( array_key_exists( 'can_remove_subtree', $item ) && !$item['can_remove_subtree'] )
            {
                return "The write account may not remove every node below '{$name}'.";
            }
            if ( (int)( $item['child_count'] ?? 0 ) > (int)$max )
            {
                return sprintf(
                    "'%s' has %d nodes below it, more than content.ini [RemoveSettings] MaxNodesRemoveSubtree (%d) "
                    . 'allows to remove at once. Remove smaller parts of the subtree first.',
                    $name,
                    (int)$item['child_count'],
                    (int)$max
                );
            }
        }

        return null;
    }

    private static function maxNodesRemoveSubtree()
    {
        $ini = eZINI::instance( 'content.ini' );

        return $ini->hasVariable( 'RemoveSettings', 'MaxNodesRemoveSubtree' )
            ? (int)$ini->variable( 'RemoveSettings', 'MaxNodesRemoveSubtree' )
            : 100;
    }

    private function findObject( $nodeId, $objectId, $remoteId )
    {
        if ( $nodeId !== null )
        {
            $node = eZContentObjectTreeNode::fetch( (int)$nodeId );

            return $node instanceof eZContentObjectTreeNode ? $node->attribute( 'object' ) : null;
        }

        if ( $objectId !== null )
        {
            return eZContentObject::fetch( (int)$objectId );
        }

        if ( $remoteId !== null )
        {
            return eZContentObject::fetchByRemoteID( (string)$remoteId );
        }

        return null;
    }

    /**
     * Catching unknown identifiers up front turns a silent no-op — eZ ignores
     * attributes it does not recognise — into an explicit error.
     */
    private function unknownAttributes( eZContentClass $class, array $attributes )
    {
        $known   = $this->attributeIdentifiers( $class );
        $unknown = array();

        foreach ( array_keys( $attributes ) as $identifier )
        {
            if ( !in_array( (string)$identifier, $known, true ) )
            {
                $unknown[] = (string)$identifier;
            }
        }

        return $unknown;
    }

    private function attributeIdentifiers( eZContentClass $class )
    {
        return array_map( 'strval', array_keys( $this->classAttributeTypes( $class ) ) );
    }
}
