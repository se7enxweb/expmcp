<?php
/**
 * Decides which objects and nodes a dataset export contains.
 *
 * The selection is built in this order, and every step reports what it
 * added, left out or cut:
 *
 *   1. **Seeds**: `[Seeds] NodeID[]`, `ObjectID[]` (main node) and the node
 *      ids the INI resolver found (`IniKey[]`, override.ini Match[node] and
 *      Match[parent_node]), each with its origin.
 *   2. **Samples**: `SamplesPerClass[<class>]` objects per class
 *      (`SamplesPerClass[*]` for every class; with `IncludeAllClasses=true`
 *      and no number 2 per class), picked newest first, oldest first or at
 *      random with a seed (`Strategy=random(4711)`; without a number the
 *      seed of the run, by default the per-run secret, so every run samples
 *      anew), optionally only below `SampleSubtree[<class>]`.
 *   3. **Children**: `ChildrenPerContainer` children (priority order) of
 *      every seed or sample whose class is a container. One level.
 *   4. **User groups** that hold a role assignment (users never).
 *   5. **Relations** (ezcontentobject_link of the current version, plus
 *      object_id/node_id references in ezxmltext) up to `RelationDepth`
 *      (default 1). Targets that do not exist are cut as "orphan relation",
 *      excluded targets as "excluded", targets further away as "beyond
 *      RelationDepth"; every cut is reported.
 *   6. **Path closure**: every ancestor of every main node, so the tree can
 *      be rebuilt with the same path_string. Ancestors are kept even when an
 *      exclusion matches them (reported): without them nothing below would
 *      import. Secondary locations stay only when their parent is in the
 *      dataset; the others are reported as dropped.
 *   7. **Placeholders**: a node named by a role (Subtree/Node limitation or
 *      a Subtree-limited assignment) that is not in the dataset becomes a
 *      placeholder chain along its original path, so the limitation stays
 *      valid on the target.
 *
 * Applied throughout: exclusions (`ExcludeClass[]`, `ExcludeSubtree[]`,
 * `ExcludeSection[]`), users always excluded (classes with an ezuser
 * attribute), objects of classes with another datatype the import refuses
 * (expMcpDatasetImportGuard::deniedDatatypes(): settings, packages,
 * subscriptions) excluded like an `ExcludeClass[]` entry and reported as
 * `class-excluded-denied-datatype` (an ancestor of such a class is kept,
 * its denied values are dropped by the anonymizer), published objects only (no drafts, no trash), objects in at
 * least one configured language (`[Dataset] Languages[]`; empty: all).
 * `MaxObjects` and `MaxBytes` (estimated) abort the selection with a report
 * entry; nothing is cut silently.
 *
 * The selector holds ids, remote ids and node rows only; it reads through an
 * expMcpDatasetSource (expMcpDatasetKernelSource on an installation, a fake
 * in the unit tests), in batches.
 */
class expMcpDatasetSelector
{
    const BATCH = 200;

    /** Bytes added per object and per node to the attribute bytes (JSON frame, node rows). */
    const OBJECT_OVERHEAD = 1500;
    const NODE_OVERHEAD = 400;

    /** JSON escaping and the serialized/string double form roughly double the raw text. */
    const TEXT_FACTOR = 2.2;

    /** @var expMcpDatasetSource */
    private $source;

    /** @var array normalised rule values (expMcpDatasetRuleFile::values()) */
    private $rules;

    /** @var expMcpDatasetReport */
    private $report;

    /** @var array ini resolver result (refs, node_ids, unresolved, warnings) */
    private $iniRefs;

    /** @var array<int, array> class id => row */
    private $classes = array();

    /** @var array<int, bool> */
    private $userClasses = array();

    /** @var array<int, string[]> class id => denied datatypes (user classes not included) */
    private $deniedClasses = array();

    /** @var array<int, int[]> class id => object ids left out for a denied datatype (empty: samples skipped) */
    private $deniedRefused = array();

    /** @var array<int, array|false> object id => row or false (missing) */
    private $objectCache = array();

    /** @var array<int, array[]> object id => node rows */
    private $nodesOfObject = array();

    /** @var array<int, array|false> node id => row or false */
    private $nodeCache = array();

    /** @var array<int, array> selected objects: id => array( remote_id, class_id, version, section_id, origin, placeholder ) */
    private $objects = array();

    /** @var array<int, array> selected nodes: node id => row + is_main, placeholder */
    private $nodes = array();

    /** @var array[] */
    private $seeds = array();

    /** @var int[] */
    private $seedNodes = array();

    /** @var array<string, int> */
    private $counts = array();

    /** @var int */
    private $languageMask = 0;

    /** @var string[] */
    private $languages = array();

    /** @var array<int, bool> excluded class ids */
    private $excludedClasses = array();

    /** @var string[] path prefixes */
    private $excludedPaths = array();

    /** @var array<int, bool> */
    private $excludedSections = array();

    /** @var int|null */
    private $maxObjects;

    /** @var array|null */
    private $aborted = null;

    /**
     * @param expMcpDatasetSource $source
     * @param array               $rules   expMcpDatasetRuleFile::values()
     * @param expMcpDatasetReport $report
     * @param array               $iniRefs expMcpDatasetIniResolver::resolve(); empty when no IniKey[]
     */
    public function __construct( expMcpDatasetSource $source, array $rules, expMcpDatasetReport $report, array $iniRefs = array() )
    {
        $this->source  = $source;
        $this->rules   = $rules;
        $this->report  = $report;
        $this->iniRefs = $iniRefs + array( 'refs' => array(), 'node_ids' => array(), 'unresolved' => array(), 'warnings' => array() );
        $this->maxObjects = isset( $rules['dataset']['max_objects'] ) ? $rules['dataset']['max_objects'] : null;
    }

    /**
     * Runs the selection.
     *
     * @return array 'objects' (id => array( remote_id, class_id, version, section_id, origin, placeholder )),
     *               'nodes' (node id => row with is_main and placeholder), 'seeds', 'seed_nodes',
     *               'classes' (class ids), 'languages' (locales), 'bytes' (estimate),
     *               'counts', 'aborted' (null or array( code, message ))
     */
    public function select()
    {
        $this->prepare();
        $steps = array( 'selectSeeds', 'selectSamples', 'selectChildren', 'selectUserGroups', 'selectRelations', 'closePaths', 'addPlaceholders' );
        foreach ( $steps as $step )
        {
            $this->$step();
            if ( $this->checkMaxObjects() )
            {
                return $this->result( 0 );
            }
        }
        $this->counts['objects'] = count( $this->objects );
        $this->counts['nodes'] = count( $this->nodes );
        $bytes = $this->estimateBytes();
        $maxBytes = $this->rules['dataset']['max_bytes'] ?? null;
        if ( $maxBytes !== null && $bytes > $maxBytes )
        {
            $this->abort( 'max-bytes', 'the estimated package size exceeds MaxBytes; nothing was written',
                array( 'estimate' => (int)$bytes, 'max_bytes' => (int)$maxBytes ) );
        }

        return $this->result( $bytes );
    }

    // ----- preparation -----

    private function prepare()
    {
        $this->classes = $this->source->classRows();
        foreach ( $this->classes as $id => $class )
        {
            if ( in_array( 'ezuser', (array)$class['datatypes'], true ) )
            {
                $this->userClasses[(int)$id] = true;
                continue;
            }
            $denied = array_values( array_intersect( expMcpDatasetImportGuard::deniedDatatypes(), (array)$class['datatypes'] ) );
            if ( $denied )
            {
                $this->deniedClasses[(int)$id] = $denied;
            }
        }

        $wanted = (array)( $this->rules['dataset']['languages'] ?? array() );
        $all = $this->source->languages();
        if ( $wanted === array() )
        {
            $wanted = array_values( $all );
        }
        foreach ( $wanted as $locale )
        {
            $id = array_search( $locale, $all, true );
            if ( $id === false )
            {
                $this->report->warn( 'language-unknown', 'a configured language does not exist on the source', array( 'locale' => (string)$locale ) );
                continue;
            }
            $this->languageMask |= (int)$id;
            $this->languages[] = (string)$locale;
        }

        $samples = $this->rules['samples'];
        foreach ( (array)$samples['exclude_class'] as $identifier )
        {
            $classId = $this->classIdByIdentifier( $identifier );
            if ( $classId === null )
            {
                $this->report->warn( 'exclude-class-unknown', 'ExcludeClass[] names a class that does not exist', array( 'class' => (string)$identifier ) );
                continue;
            }
            $this->excludedClasses[$classId] = true;
        }
        $excludedNodes = $this->fetchNodes( (array)$samples['exclude_subtree'] );
        foreach ( (array)$samples['exclude_subtree'] as $nodeId )
        {
            if ( empty( $excludedNodes[(int)$nodeId] ) )
            {
                $this->report->warn( 'exclude-subtree-unknown', 'ExcludeSubtree[] names a node that does not exist', array( 'node_id' => (int)$nodeId ) );
                continue;
            }
            $this->excludedPaths[] = (string)$excludedNodes[(int)$nodeId]['path_string'];
        }
        $sections = $this->source->sectionRows();
        foreach ( (array)$samples['exclude_section'] as $section )
        {
            $found = null;
            foreach ( $sections as $id => $row )
            {
                if ( ( ctype_digit( (string)$section ) && (int)$section === (int)$id ) || (string)$row['identifier'] === (string)$section )
                {
                    $found = (int)$id;
                }
            }
            if ( $found === null )
            {
                $this->report->warn( 'exclude-section-unknown', 'ExcludeSection[] names a section that does not exist', array( 'section' => (string)$section ) );
                continue;
            }
            $this->excludedSections[$found] = true;
        }
    }

    // ----- 1. seeds -----

    private function selectSeeds()
    {
        $seedNodes = array();
        foreach ( (array)$this->rules['seeds']['node_id'] as $nodeId )
        {
            $seedNodes[] = array( 'node_id' => (int)$nodeId, 'origin' => 'rules:Seeds/NodeID' );
        }
        foreach ( $this->iniRefs['refs'] as $ref )
        {
            $seedNodes[] = array( 'node_id' => (int)$ref['node_id'], 'origin' => (string)$ref['origin'] );
        }
        foreach ( $this->iniRefs['unresolved'] as $entry )
        {
            $this->report->warn( 'ini-ref-unresolved', 'an INI value names a place by URL alias; it cannot be turned into a seed', array( 'origin' => (string)$entry['origin'] ) );
        }
        foreach ( $this->iniRefs['warnings'] as $warning )
        {
            $this->report->warn( 'ini-ref', (string)$warning );
        }

        $objectIds = array_map( 'intval', (array)$this->rules['seeds']['object_id'] );
        if ( $objectIds !== array() )
        {
            $this->loadObjects( $objectIds );
            foreach ( $objectIds as $objectId )
            {
                $main = $this->mainNodeOf( $objectId );
                if ( $main === null )
                {
                    $this->report->warn( 'seed-missing', 'a seed object does not exist or has no node', array( 'object_id' => $objectId ) );
                    continue;
                }
                $seedNodes[] = array( 'node_id' => (int)$main['node_id'], 'origin' => 'rules:Seeds/ObjectID', 'object_id' => $objectId );
            }
        }

        $rows = $this->fetchNodes( array_map( function ( $s ) { return $s['node_id']; }, $seedNodes ) );
        $objectIdsOfSeeds = array();
        foreach ( $rows as $row )
        {
            if ( $row )
            {
                $objectIdsOfSeeds[] = (int)$row['contentobject_id'];
            }
        }
        $this->loadObjects( $objectIdsOfSeeds );

        foreach ( $seedNodes as $seed )
        {
            $row = $rows[$seed['node_id']] ?? false;
            if ( !$row || (int)$row['contentobject_id'] === 0 )
            {
                $this->report->warn( 'seed-missing', 'a seed node does not exist', array( 'node_id' => $seed['node_id'], 'origin' => $this->originToken( $seed['origin'] ) ) );
                continue;
            }
            $objectId = (int)$row['contentobject_id'];
            if ( $this->addObject( $objectId, 'seed', false ) )
            {
                $this->seeds[] = array( 'node_id' => $seed['node_id'], 'object_id' => $objectId, 'origin' => $seed['origin'] );
                $this->seedNodes[$seed['node_id']] = true;
                $this->includeNode( $row );
            }
        }
        $this->counts['seeds'] = count( $this->seeds );
    }

    // ----- 2. samples -----

    private function selectSamples()
    {
        $samples = $this->rules['samples'];
        $perClass = (array)$samples['samples_per_class'];
        $includeAll = !empty( $this->rules['dataset']['include_all_classes'] );
        $star = $perClass['*'] ?? null;
        $strategy = $samples['strategy'] + array( 'type' => 'newest', 'seed' => null );
        $seed = $strategy['seed'] !== null ? (string)$strategy['seed'] : (string)( $this->rules['dataset']['seed'] ?? '' );

        foreach ( $perClass as $identifier => $n )
        {
            if ( $identifier !== '*' && $this->classIdByIdentifier( $identifier ) === null )
            {
                $this->report->warn( 'sample-class-unknown', 'SamplesPerClass[] names a class that does not exist', array( 'class' => (string)$identifier ) );
            }
        }

        $added = 0;
        foreach ( $this->classes as $classId => $class )
        {
            $identifier = (string)$class['identifier'];
            $n = $perClass[$identifier] ?? $star ?? ( $includeAll ? 2 : 0 );
            if ( (int)$n <= 0 )
            {
                continue;
            }
            if ( isset( $this->userClasses[$classId] ) || isset( $this->excludedClasses[$classId] ) )
            {
                if ( isset( $perClass[$identifier] ) )
                {
                    $this->report->warn( 'sample-class-excluded', 'samples requested for a class that is excluded (users are always excluded)', array( 'class' => $identifier ) );
                }
                continue;
            }
            if ( isset( $this->deniedClasses[$classId] ) )
            {
                // Not sampled; reported as class-excluded-denied-datatype.
                $this->deniedRefused += array( $classId => array() );
                continue;
            }
            $subtreePath = null;
            if ( isset( $samples['sample_subtree'][$identifier] ) )
            {
                $nodeId = (int)$samples['sample_subtree'][$identifier];
                $rows = $this->fetchNodes( array( $nodeId ) );
                if ( empty( $rows[$nodeId] ) )
                {
                    $this->report->warn( 'sample-subtree-unknown', 'SampleSubtree[] names a node that does not exist', array( 'class' => $identifier, 'node_id' => $nodeId ) );
                    continue;
                }
                $subtreePath = (string)$rows[$nodeId]['path_string'];
            }

            if ( $strategy['type'] === 'random' )
            {
                $candidates = $this->randomCandidates( (int)$classId, $subtreePath, (int)$n * 3 + 10, $seed );
            }
            else
            {
                $candidates = $this->source->objectIdsOfClass( (int)$classId, $strategy['type'], (int)$n * 3 + 10, $subtreePath );
            }

            $taken = 0;
            foreach ( array_chunk( array_map( 'intval', $candidates ), self::BATCH ) as $chunk )
            {
                $this->loadObjects( $chunk );
                foreach ( $chunk as $objectId )
                {
                    if ( $taken >= (int)$n )
                    {
                        break 2;
                    }
                    if ( isset( $this->objects[$objectId] ) )
                    {
                        $taken++;
                        continue;
                    }
                    if ( $this->addObject( $objectId, 'sample', false, true ) )
                    {
                        $taken++;
                        $added++;
                    }
                }
            }
            if ( $taken < (int)$n )
            {
                $this->report->warn( 'samples-short', 'fewer objects than requested could be sampled for a class', array( 'class' => $identifier, 'requested' => (int)$n, 'taken' => $taken ) );
            }
            if ( $this->overMax() )
            {
                return;
            }
        }
        $this->counts['samples'] = $added;
    }

    /**
     * The $keep candidates of a class with the lowest seeded rank, in rank
     * order. Only $keep ranks are held at any time (a bounded heap), not one
     * per object of the class.
     *
     * @return int[]
     */
    private function randomCandidates( $classId, $subtreePath, $keep, $seed )
    {
        $heap = new SplPriorityQueue();
        $heap->setExtractFlags( SplPriorityQueue::EXTR_PRIORITY );
        foreach ( $this->source->objectIdsOfClass( $classId, 'id', null, $subtreePath ) as $id )
        {
            $rank = array( hexdec( substr( hash_hmac( 'sha256', $classId . '/' . (int)$id, (string)$seed ), 0, 15 ) ), (int)$id );
            if ( $heap->count() < $keep )
            {
                $heap->insert( (int)$id, $rank );
                continue;
            }
            if ( $rank < $heap->top() )
            {
                $heap->extract();
                $heap->insert( (int)$id, $rank );
            }
        }
        $ranks = array();
        while ( !$heap->isEmpty() )
        {
            $ranks[] = $heap->extract();
        }
        sort( $ranks );

        return array_map( function ( $rank ) { return (int)$rank[1]; }, $ranks );
    }

    // ----- 3. children -----

    private function selectChildren()
    {
        $limit = $this->rules['samples']['children_per_container'] ?? null;
        $this->counts['children'] = 0;
        if ( $limit === null || (int)$limit <= 0 )
        {
            return;
        }
        $parents = array();
        foreach ( $this->objects as $objectId => $object )
        {
            if ( in_array( $object['origin'], array( 'seed', 'sample' ), true ) && !empty( $this->classes[$object['class_id']]['is_container'] ) )
            {
                $main = $this->mainNodeOf( $objectId );
                if ( $main !== null )
                {
                    $parents[] = (int)$main['node_id'];
                }
            }
        }
        foreach ( $this->seedNodes as $nodeId => $unused )
        {
            $parents[] = (int)$nodeId;
        }
        foreach ( array_unique( $parents ) as $parentNodeId )
        {
            $rows = $this->source->childNodeRows( $parentNodeId, (int)$limit * 3 + 5 );
            $this->loadObjects( array_map( function ( $r ) { return (int)$r['contentobject_id']; }, $rows ) );
            $taken = 0;
            foreach ( $rows as $row )
            {
                if ( $taken >= (int)$limit )
                {
                    break;
                }
                $objectId = (int)$row['contentobject_id'];
                if ( isset( $this->objects[$objectId] ) || $this->addObject( $objectId, 'child', false, true ) )
                {
                    $taken++;
                    if ( $this->objects[$objectId]['origin'] === 'child' )
                    {
                        $this->counts['children']++;
                    }
                }
            }
            if ( $this->overMax() )
            {
                return;
            }
        }
    }

    // ----- 4. user groups -----

    private function selectUserGroups()
    {
        $ids = array();
        foreach ( $this->source->roleAssignmentRows() as $row )
        {
            $ids[(int)$row['contentobject_id']] = true;
        }
        $this->loadObjects( array_keys( $ids ) );
        $added = 0;
        foreach ( array_keys( $ids ) as $objectId )
        {
            $row = $this->objectCache[$objectId] ?? false;
            if ( !$row || isset( $this->userClasses[(int)$row['contentclass_id']] ) || isset( $this->objects[$objectId] ) )
            {
                continue;
            }
            if ( $this->addObject( $objectId, 'user_group', true, true ) )
            {
                $added++;
            }
        }
        $this->counts['user_groups'] = $added;
    }

    // ----- 5. relations -----

    private function selectRelations()
    {
        $depth = (int)( $this->rules['samples']['relation_depth'] ?? 1 );
        $frontier = array();
        foreach ( $this->objects as $objectId => $object )
        {
            $frontier[] = $objectId;
        }
        $added = 0;
        $cut = 0;
        for ( $level = 1; $level <= $depth && $frontier !== array(); $level++ )
        {
            $next = array();
            foreach ( $this->relationTargets( $frontier ) as $pair )
            {
                list( $from, $to ) = $pair;
                if ( isset( $this->objects[$to] ) )
                {
                    continue;
                }
                $row = $this->objectCache[$to] ?? false;
                if ( !$row || (int)$row['status'] !== 1 )
                {
                    $this->report->cutRelation( $from, $to, 'orphan relation: target does not exist or is not published' );
                    $cut++;
                    continue;
                }
                if ( $this->addObject( $to, 'relation', false, true ) )
                {
                    $next[] = $to;
                    $added++;
                }
                else
                {
                    $this->report->cutRelation( $from, $to, 'excluded: target matches an exclusion, is a user, has no node or no configured language' );
                    $cut++;
                }
                if ( $this->overMax() )
                {
                    return;
                }
            }
            $frontier = $next;
        }
        foreach ( $this->relationTargets( $frontier ) as $pair )
        {
            list( $from, $to ) = $pair;
            if ( !isset( $this->objects[$to] ) )
            {
                $row = $this->objectCache[$to] ?? false;
                $this->report->cutRelation( $from, $to, $row && (int)$row['status'] === 1 ? 'beyond RelationDepth' : 'orphan relation: target does not exist or is not published' );
                $cut++;
            }
        }
        $this->counts['relations'] = $added;
        $this->counts['cut_relations'] = $cut;
    }

    /**
     * Relation targets of the current versions of $objectIds: link table
     * plus object_id/node_id references in ezxmltext.
     *
     * @param int[] $objectIds
     * @return array[] list of array( from, to ), deduplicated
     */
    private function relationTargets( array $objectIds )
    {
        $pairs = array();
        foreach ( array_chunk( $objectIds, self::BATCH ) as $chunk )
        {
            foreach ( $this->source->relationRows( $chunk ) as $row )
            {
                $from = (int)$row['from_contentobject_id'];
                if ( isset( $this->objects[$from] ) && (int)$row['from_contentobject_version'] === (int)$this->objects[$from]['version'] )
                {
                    $pairs[$from . '-' . (int)$row['to_contentobject_id']] = array( $from, (int)$row['to_contentobject_id'] );
                }
            }
            $nodeRefs = array();
            foreach ( $this->source->xmlTextRows( $chunk ) as $row )
            {
                $from = (int)$row['contentobject_id'];
                if ( !isset( $this->objects[$from] ) || (int)$row['version'] !== (int)$this->objects[$from]['version'] )
                {
                    continue;
                }
                if ( preg_match_all( '/\b(object_id|node_id)="(\d+)"/', (string)$row['data_text'], $m, PREG_SET_ORDER ) )
                {
                    foreach ( $m as $match )
                    {
                        if ( $match[1] === 'object_id' )
                        {
                            $pairs[$from . '-' . (int)$match[2]] = array( $from, (int)$match[2] );
                        }
                        else
                        {
                            $nodeRefs[] = array( $from, (int)$match[2] );
                        }
                    }
                }
            }
            if ( $nodeRefs !== array() )
            {
                $rows = $this->fetchNodes( array_map( function ( $p ) { return $p[1]; }, $nodeRefs ) );
                foreach ( $nodeRefs as $ref )
                {
                    $row = $rows[$ref[1]] ?? false;
                    // A missing node is reported as an orphan with target 0.
                    $to = $row ? (int)$row['contentobject_id'] : 0;
                    $pairs[$ref[0] . '-' . $to] = array( $ref[0], $to );
                }
            }
        }
        $pairs = array_values( $pairs );
        $this->loadObjects( array_map( function ( $p ) { return $p[1]; }, $pairs ) );

        return $pairs;
    }

    // ----- 6. path closure -----

    private function closePaths()
    {
        $queue = array_keys( $this->objects );
        $ancestors = 0;
        while ( $queue !== array() )
        {
            $batch = array_splice( $queue, 0, self::BATCH );
            $this->loadNodesOfObjects( $batch );
            foreach ( $batch as $objectId )
            {
                if ( !empty( $this->objects[$objectId]['placeholder'] ) )
                {
                    continue;
                }
                $main = $this->mainNodeOf( $objectId );
                if ( $main === null )
                {
                    $this->report->warn( 'object-without-node', 'an object has no main node and is left out', array( 'object_id' => $objectId ) );
                    unset( $this->objects[$objectId] );
                    continue;
                }
                $this->includeNode( $main );
                $pathIds = $this->pathIds( (string)$main['path_string'] );
                $rows = $this->fetchNodes( $pathIds );
                $this->loadObjects( array_map( function ( $r ) { return $r ? (int)$r['contentobject_id'] : 0; }, $rows ) );
                foreach ( $pathIds as $nodeId )
                {
                    if ( isset( $this->nodes[$nodeId] ) )
                    {
                        continue;
                    }
                    $row = $rows[$nodeId] ?? false;
                    if ( !$row )
                    {
                        $this->report->warn( 'ancestor-missing', 'an ancestor node of a dataset object does not exist', array( 'node_id' => $nodeId, 'object_id' => $objectId ) );
                        continue;
                    }
                    $ancestorObject = (int)$row['contentobject_id'];
                    if ( !isset( $this->objects[$ancestorObject] ) )
                    {
                        if ( !$this->addObject( $ancestorObject, 'ancestor', true ) )
                        {
                            $this->report->warn( 'ancestor-unusable', 'an ancestor object is not published or not available and the path is broken', array( 'node_id' => $nodeId, 'object_id' => $ancestorObject ) );
                            continue;
                        }
                        $ancestors++;
                        $queue[] = $ancestorObject;
                    }
                    $this->includeNode( $row );
                }
            }
            if ( $this->overMax() )
            {
                return;
            }
        }

        // Secondary locations: only below a node of the dataset.
        $this->loadNodesOfObjects( array_keys( $this->objects ) );
        do
        {
            $changed = false;
            foreach ( $this->objects as $objectId => $object )
            {
                if ( !empty( $object['placeholder'] ) )
                {
                    continue;
                }
                foreach ( $this->nodesOfObject[$objectId] ?? array() as $row )
                {
                    $nodeId = (int)$row['node_id'];
                    if ( !isset( $this->nodes[$nodeId] ) && isset( $this->nodes[(int)$row['parent_node_id']] ) )
                    {
                        $this->includeNode( $row );
                        $changed = true;
                    }
                }
            }
        }
        while ( $changed );
        foreach ( $this->objects as $objectId => $object )
        {
            foreach ( $this->nodesOfObject[$objectId] ?? array() as $row )
            {
                if ( !isset( $this->nodes[(int)$row['node_id']] ) )
                {
                    $this->report->warn( 'secondary-location-dropped', 'a secondary location whose parent is not in the dataset was left out', array( 'node_id' => (int)$row['node_id'], 'object_id' => $objectId ) );
                }
            }
        }
        $this->counts['ancestors'] = $ancestors;
    }

    // ----- 7. placeholders for role limitations -----

    private function addPlaceholders()
    {
        $paths = array();
        foreach ( $this->source->nodeLimitationValues() as $row )
        {
            if ( $row['identifier'] === 'Subtree' )
            {
                $paths[] = (string)$row['value'];
            }
            elseif ( $row['identifier'] === 'Node' && ctype_digit( (string)$row['value'] ) )
            {
                $rows = $this->fetchNodes( array( (int)$row['value'] ) );
                if ( !empty( $rows[(int)$row['value']] ) )
                {
                    $paths[] = (string)$rows[(int)$row['value']]['path_string'];
                }
                else
                {
                    $this->report->warn( 'limitation-target-missing', 'a Node limitation names a node that does not exist', array( 'node_id' => (int)$row['value'] ) );
                }
            }
        }
        foreach ( $this->source->roleAssignmentRows() as $row )
        {
            if ( (string)$row['limit_identifier'] === 'Subtree' )
            {
                $paths[] = (string)$row['limit_value'];
            }
        }

        $placeholders = 0;
        foreach ( array_unique( $paths ) as $path )
        {
            $pathIds = $this->pathIds( $path, true );
            $rows = $this->fetchNodes( $pathIds );
            $this->loadObjects( array_map( function ( $r ) { return $r ? (int)$r['contentobject_id'] : 0; }, $rows ) );
            foreach ( $pathIds as $nodeId )
            {
                if ( isset( $this->nodes[$nodeId] ) )
                {
                    continue;
                }
                $row = $rows[$nodeId] ?? false;
                if ( !$row )
                {
                    $this->report->warn( 'limitation-target-missing', 'a role limitation names a path whose node does not exist', array( 'node_id' => $nodeId ) );
                    break;
                }
                $objectId = (int)$row['contentobject_id'];
                if ( isset( $this->objects[$objectId] ) && empty( $this->objects[$objectId]['placeholder'] ) )
                {
                    // A real dataset object: this node is one of its secondary locations.
                    $this->includeNode( $row );
                    continue;
                }
                if ( !isset( $this->objects[$objectId] ) )
                {
                    $source = $this->objectCache[$objectId] ?? false;
                    $this->objects[$objectId] = array(
                        'remote_id'   => 'expmcp-ds-ph-' . sha1( 'object/' . $objectId . '/' . ( $source ? $source['remote_id'] : '' ) ),
                        'class_id'    => 0,
                        'version'     => 0,
                        'section_id'  => $source ? (int)$source['section_id'] : 1,
                        'origin'      => 'placeholder',
                        'placeholder' => true,
                    );
                    $placeholders++;
                }
                $row['remote_id'] = 'expmcp-ds-ph-' . sha1( 'node/' . $nodeId . '/' . $row['remote_id'] );
                $this->includeNode( $row, true );
            }
        }
        $this->counts['placeholders'] = $placeholders;
        if ( $placeholders > 0 )
        {
            $this->report->warn( 'placeholders', 'role limitations point to nodes outside the dataset; placeholder nodes keep their paths', array( 'objects' => $placeholders ) );
        }
    }

    // ----- limits, estimate, result -----

    private function overMax()
    {
        return $this->maxObjects !== null && count( $this->objects ) > $this->maxObjects;
    }

    private function checkMaxObjects()
    {
        if ( $this->aborted !== null )
        {
            return true;
        }
        if ( $this->overMax() )
        {
            $this->abort( 'max-objects', 'the selection exceeds MaxObjects; nothing was written',
                array( 'at_least' => count( $this->objects ), 'max_objects' => (int)$this->maxObjects ) );

            return true;
        }

        return false;
    }

    private function abort( $code, $message, array $context )
    {
        $this->aborted = array( 'code' => $code, 'message' => $message ) + $context;
        $this->report->warn( $code, $message, $context );
    }

    private function estimateBytes()
    {
        $versions = array();
        foreach ( $this->objects as $objectId => $object )
        {
            if ( empty( $object['placeholder'] ) )
            {
                $versions[$objectId] = (int)$object['version'];
            }
        }
        $text = 0;
        foreach ( array_chunk( $versions, self::BATCH, true ) as $chunk )
        {
            foreach ( $this->source->attributeBytes( $chunk ) as $bytes )
            {
                $text += (int)$bytes;
            }
        }

        return (int)round( $text * self::TEXT_FACTOR ) + count( $this->objects ) * self::OBJECT_OVERHEAD + count( $this->nodes ) * self::NODE_OVERHEAD;
    }

    private function result( $bytes )
    {
        $classIds = array();
        foreach ( $this->objects as $object )
        {
            if ( (int)$object['class_id'] > 0 )
            {
                $classIds[(int)$object['class_id']] = true;
            }
        }
        $classIds = array_keys( $classIds );
        sort( $classIds );
        $leftOut = $this->reportDeniedClasses( $classIds );
        ksort( $this->objects );
        $nodes = $this->nodes;
        uasort( $nodes, function ( $a, $b )
        {
            return array( (int)$a['depth'], (string)$a['path_string'] ) <=> array( (int)$b['depth'], (string)$b['path_string'] );
        } );
        $seedNodes = array_map( 'intval', array_keys( $this->seedNodes ) );
        sort( $seedNodes );
        ksort( $this->counts );

        return array(
            'objects'    => $this->objects,
            'nodes'      => $nodes,
            'seeds'      => $this->seeds,
            'seed_nodes' => $seedNodes,
            'classes'    => $classIds,
            'denied_classes' => $leftOut,
            'languages'  => $this->languages,
            'bytes'      => (int)$bytes,
            'counts'     => $this->counts + array( 'objects' => count( $this->objects ), 'nodes' => count( $this->nodes ) ),
            'aborted'    => $this->aborted,
        );
    }

    /**
     * Reports every class with a denied datatype whose objects were left
     * out, or whose definition IncludeAllClasses would otherwise export.
     *
     * @param int[] $selectedClassIds classes of selected objects (exported anyway)
     * @return int[] ids of classes (user classes included) whose definition stays out of the package
     */
    private function reportDeniedClasses( array $selectedClassIds )
    {
        $selected = array_flip( $selectedClassIds );
        $allClasses = !empty( $this->rules['dataset']['include_all_classes'] );
        $leftOut = array();
        foreach ( array_keys( $this->userClasses + $this->deniedClasses ) as $classId )
        {
            if ( !isset( $selected[$classId] ) )
            {
                $leftOut[] = (int)$classId;
            }
        }
        sort( $leftOut );
        foreach ( $this->deniedClasses as $classId => $datatypes )
        {
            $touched = isset( $this->deniedRefused[$classId] );
            $refused = $touched ? array_values( $this->deniedRefused[$classId] ) : array();
            if ( !$touched && !( $allClasses && !isset( $selected[$classId] ) ) )
            {
                continue;
            }
            sort( $refused );
            $this->report->warn( 'class-excluded-denied-datatype',
                'objects of a class with a datatype the import refuses are not exported (settings, packages, subscriptions)',
                array( 'class' => (string)( $this->classes[$classId]['identifier'] ?? $classId ),
                       'datatypes' => implode( '/', $datatypes ), 'objects' => count( $refused ),
                       'first_object_id' => $refused ? (int)$refused[0] : 0,
                       'definition_exported' => isset( $selected[$classId] ) ) );
        }

        return $leftOut;
    }

    // ----- helpers -----

    /**
     * Adds an object to the selection when the rules allow it.
     *
     * @param int  $objectId
     * @param string $origin
     * @param bool $structural ancestors and user groups: exclusions are overridden (and reported)
     * @param bool $quiet      do not report a refusal (samples, children, relations report on their own)
     * @return bool
     */
    private function addObject( $objectId, $origin, $structural, $quiet = false )
    {
        $objectId = (int)$objectId;
        if ( isset( $this->objects[$objectId] ) )
        {
            return true;
        }
        if ( $objectId <= 0 )
        {
            return false;
        }
        $this->loadObjects( array( $objectId ) );
        $row = $this->objectCache[$objectId] ?? false;
        if ( !$row || (int)$row['status'] !== 1 )
        {
            if ( !$quiet )
            {
                $this->report->warn( 'object-unpublished', 'an object is missing, a draft or in the trash and is left out', array( 'object_id' => $objectId, 'origin' => $origin ) );
            }

            return false;
        }
        if ( $this->mainNodeOf( $objectId ) === null )
        {
            $this->report->warn( 'object-without-node', 'a published object has no main node and cannot be exported', array( 'object_id' => $objectId, 'origin' => $origin ) );

            return false;
        }
        $classId = (int)$row['contentclass_id'];
        if ( isset( $this->userClasses[$classId] ) )
        {
            if ( !$quiet )
            {
                $this->report->warn( 'user-excluded', 'users are never exported', array( 'object_id' => $objectId, 'origin' => $origin ) );
            }

            return false;
        }
        if ( $this->languageMask !== 0 && ( (int)$row['language_mask'] & $this->languageMask & ~1 ) === 0 )
        {
            if ( !$quiet || $structural )
            {
                $this->report->warn( 'language-excluded', 'an object exists in none of the configured languages', array( 'object_id' => $objectId, 'origin' => $origin ) );
            }

            return false;
        }
        $reason = $this->exclusionReason( $objectId, $row );
        if ( $reason !== null )
        {
            if ( !$structural )
            {
                if ( $reason === 'DeniedDatatype' )
                {
                    // Reported once per class when the selection ends.
                    $this->deniedRefused[$classId][$objectId] = $objectId;
                }
                elseif ( !$quiet )
                {
                    $this->report->warn( 'object-excluded', 'an object matches an exclusion and is left out', array( 'object_id' => $objectId, 'origin' => $origin, 'rule' => $reason ) );
                }

                return false;
            }
            $this->report->warn( 'excluded-ancestor-kept', 'an object matches an exclusion but is needed for the tree and is kept', array( 'object_id' => $objectId, 'rule' => $reason ) );
        }
        $this->objects[$objectId] = array(
            'remote_id'   => (string)$row['remote_id'],
            'class_id'    => $classId,
            'version'     => (int)$row['current_version'],
            'section_id'  => (int)$row['section_id'],
            'origin'      => $origin,
            'placeholder' => false,
        );

        return true;
    }

    private function exclusionReason( $objectId, array $row )
    {
        if ( isset( $this->excludedClasses[(int)$row['contentclass_id']] ) )
        {
            return 'ExcludeClass';
        }
        if ( isset( $this->excludedSections[(int)$row['section_id']] ) )
        {
            return 'ExcludeSection';
        }
        if ( isset( $this->deniedClasses[(int)$row['contentclass_id']] ) )
        {
            return 'DeniedDatatype';
        }
        if ( $this->excludedPaths !== array() )
        {
            $main = $this->mainNodeOf( $objectId );
            if ( $main !== null )
            {
                foreach ( $this->excludedPaths as $path )
                {
                    if ( strpos( (string)$main['path_string'], $path ) === 0 )
                    {
                        return 'ExcludeSubtree';
                    }
                }
            }
        }

        return null;
    }

    private function includeNode( array $row, $placeholder = false )
    {
        $nodeId = (int)$row['node_id'];
        if ( isset( $this->nodes[$nodeId] ) )
        {
            return;
        }
        $objectId = (int)$row['contentobject_id'];
        if ( $placeholder )
        {
            $isMain = true;
            foreach ( $this->nodes as $existing )
            {
                if ( (int)$existing['contentobject_id'] === $objectId )
                {
                    $isMain = false;
                }
            }
        }
        else
        {
            $isMain = (int)$row['node_id'] === (int)$row['main_node_id'];
        }
        $this->nodes[$nodeId] = array(
            'node_id'          => $nodeId,
            'parent_node_id'   => (int)$row['parent_node_id'],
            'main_node_id'     => (int)$row['main_node_id'],
            'contentobject_id' => $objectId,
            'depth'            => (int)$row['depth'],
            'path_string'      => (string)$row['path_string'],
            'priority'         => (int)$row['priority'],
            'sort_field'       => (int)$row['sort_field'],
            'sort_order'       => (int)$row['sort_order'],
            'is_hidden'        => (int)$row['is_hidden'],
            'is_invisible'     => (int)$row['is_invisible'],
            'remote_id'        => (string)$row['remote_id'],
            'is_main'          => $isMain,
            'placeholder'      => (bool)$placeholder,
        );
    }

    /**
     * Node ids of a path string without the root node 1 and, unless
     * $withSelf, without the last node.
     */
    private function pathIds( $path, $withSelf = false )
    {
        $ids = array_values( array_filter( array_map( 'intval', explode( '/', trim( (string)$path, '/' ) ) ), function ( $id ) { return $id > 1; } ) );
        if ( !$withSelf )
        {
            array_pop( $ids );
        }

        return $ids;
    }

    private function mainNodeOf( $objectId )
    {
        $this->loadNodesOfObjects( array( (int)$objectId ) );
        foreach ( $this->nodesOfObject[(int)$objectId] ?? array() as $row )
        {
            if ( (int)$row['node_id'] === (int)$row['main_node_id'] )
            {
                return $row;
            }
        }

        return null;
    }

    private function classIdByIdentifier( $identifier )
    {
        foreach ( $this->classes as $id => $class )
        {
            if ( (string)$class['identifier'] === (string)$identifier )
            {
                return (int)$id;
            }
        }

        return null;
    }

    private function loadObjects( array $ids )
    {
        $missing = array();
        foreach ( $ids as $id )
        {
            $id = (int)$id;
            if ( $id > 0 && !array_key_exists( $id, $this->objectCache ) )
            {
                $missing[$id] = $id;
            }
        }
        foreach ( array_chunk( array_values( $missing ), self::BATCH ) as $chunk )
        {
            $rows = $this->source->objectRows( $chunk );
            foreach ( $chunk as $id )
            {
                $this->objectCache[$id] = $rows[$id] ?? false;
            }
            $this->loadNodesOfObjects( array_keys( $rows ) );
        }
    }

    private function loadNodesOfObjects( array $ids )
    {
        $missing = array();
        foreach ( $ids as $id )
        {
            if ( !isset( $this->nodesOfObject[(int)$id] ) )
            {
                $missing[(int)$id] = (int)$id;
            }
        }
        foreach ( array_chunk( array_values( $missing ), self::BATCH ) as $chunk )
        {
            foreach ( $chunk as $id )
            {
                $this->nodesOfObject[$id] = array();
            }
            foreach ( $this->source->nodeRowsOfObjects( $chunk ) as $row )
            {
                $this->nodesOfObject[(int)$row['contentobject_id']][] = $row;
                $this->nodeCache[(int)$row['node_id']] = $row;
            }
        }
    }

    /** @return array<int, array|false> */
    private function fetchNodes( array $ids )
    {
        $missing = array();
        foreach ( $ids as $id )
        {
            $id = (int)$id;
            if ( $id > 0 && !array_key_exists( $id, $this->nodeCache ) )
            {
                $missing[$id] = $id;
            }
        }
        foreach ( array_chunk( array_values( $missing ), self::BATCH ) as $chunk )
        {
            $rows = $this->source->nodeRows( $chunk );
            foreach ( $chunk as $id )
            {
                $this->nodeCache[$id] = $rows[$id] ?? false;
            }
        }
        $out = array();
        foreach ( $ids as $id )
        {
            $out[(int)$id] = $this->nodeCache[(int)$id] ?? false;
        }

        return $out;
    }

    private function originToken( $origin )
    {
        return substr( preg_replace( '/[^A-Za-z0-9_.\/:#@*-]/', '_', (string)$origin ), 0, 80 );
    }
}

/**
 * What the selector and the serializer read from the source installation.
 * Every method returns plain rows (arrays); ids may come back as strings.
 */
interface expMcpDatasetSource
{
    /**
     * @param int[] $objectIds
     * @return array<int, array> id => row (id, contentclass_id, section_id, owner_id, remote_id,
     *         current_version, status, published, modified, language_mask, initial_language_id);
     *         missing ids are absent
     */
    public function objectRows( array $objectIds );

    /**
     * @param int[] $nodeIds
     * @return array<int, array> node id => ezcontentobject_tree row
     */
    public function nodeRows( array $nodeIds );

    /**
     * @param int[] $objectIds
     * @return array[] every tree row of these objects
     */
    public function nodeRowsOfObjects( array $objectIds );

    /**
     * @param int $parentNodeId
     * @param int $limit
     * @return array[] child tree rows, priority then node id ascending
     */
    public function childNodeRows( $parentNodeId, $limit );

    /**
     * Published objects of a class, by their main node.
     *
     * @param int         $classId
     * @param string      $order       newest, oldest or id
     * @param int|null    $limit       null: all
     * @param string|null $subtreePath only below this path_string
     * @return int[]
     */
    public function objectIdsOfClass( $classId, $order, $limit, $subtreePath );

    /**
     * @param int[] $objectIds
     * @return array[] ezcontentobject_link rows from these objects (all versions)
     */
    public function relationRows( array $objectIds );

    /**
     * @param int[] $objectIds
     * @return array[] ezxmltext attribute rows: contentobject_id, version, language_code, data_text
     */
    public function xmlTextRows( array $objectIds );

    /** @return array<int, array> class id => array( id, identifier, remote_id, is_container, datatypes ) */
    public function classRows();

    /** @return array<int, array> section id => array( id, identifier, name ) */
    public function sectionRows();

    /** @return array<int, string> language id => locale */
    public function languages();

    /** @return array[] ezuser_role rows: contentobject_id, role_id, limit_identifier, limit_value */
    public function roleAssignmentRows();

    /** @return array[] policy limitation values of Subtree and Node limitations: identifier, value */
    public function nodeLimitationValues();

    /**
     * @param array<int, int> $objectVersions object id => version
     * @return array<int, int> object id => bytes of attribute text in that version
     */
    public function attributeBytes( array $objectVersions );
}

/**
 * expMcpDatasetSource over the running installation: eZPersistentObject
 * fetches where the kernel has a definition, plain portable SELECTs through
 * eZDB (no LIMIT literal, limits through arrayQuery parameters) for the
 * three link tables without one. Reads only.
 */
class expMcpDatasetKernelSource implements expMcpDatasetSource
{
    public function objectRows( array $objectIds )
    {
        $out = array();
        foreach ( $this->fetchIn( eZContentObject::definition(), 'id', $objectIds ) as $row )
        {
            $out[(int)$row['id']] = $row;
        }

        return $out;
    }

    public function nodeRows( array $nodeIds )
    {
        $out = array();
        foreach ( $this->fetchIn( eZContentObjectTreeNode::definition(), 'node_id', $nodeIds ) as $row )
        {
            $out[(int)$row['node_id']] = $row;
        }

        return $out;
    }

    public function nodeRowsOfObjects( array $objectIds )
    {
        return $this->fetchIn( eZContentObjectTreeNode::definition(), 'contentobject_id', $objectIds );
    }

    public function childNodeRows( $parentNodeId, $limit )
    {
        return (array)eZPersistentObject::fetchObjectList(
            eZContentObjectTreeNode::definition(), null, array( 'parent_node_id' => (int)$parentNodeId ),
            array( 'priority' => 'asc', 'node_id' => 'asc' ), array( 'offset' => 0, 'length' => max( 1, (int)$limit ) ), false
        );
    }

    public function objectIdsOfClass( $classId, $order, $limit, $subtreePath )
    {
        $db = eZDB::instance();
        $sql = 'SELECT o.id AS id FROM ezcontentobject o, ezcontentobject_tree t'
            . ' WHERE o.contentclass_id = ' . (int)$classId . ' AND o.status = 1'
            . ' AND t.contentobject_id = o.id AND t.node_id = t.main_node_id';
        if ( $subtreePath !== null && $subtreePath !== '' )
        {
            $sql .= " AND t.path_string LIKE '" . $db->escapeString( (string)$subtreePath ) . "%'";
        }
        $sql .= $order === 'newest' ? ' ORDER BY o.published DESC, o.id DESC'
            : ( $order === 'oldest' ? ' ORDER BY o.published ASC, o.id ASC' : ' ORDER BY o.id ASC' );
        $params = $limit === null ? array() : array( 'offset' => 0, 'limit' => max( 1, (int)$limit ) );

        return array_map( function ( $row ) { return (int)$row['id']; }, (array)$db->arrayQuery( $sql, $params ) );
    }

    public function relationRows( array $objectIds )
    {
        $rows = array();
        foreach ( array_chunk( $this->ints( $objectIds ), expMcpDatasetSelector::BATCH ) as $chunk )
        {
            $rows = array_merge( $rows, (array)eZDB::instance()->arrayQuery(
                'SELECT from_contentobject_id, from_contentobject_version, to_contentobject_id,'
                . ' contentclassattribute_id, relation_type FROM ezcontentobject_link'
                . ' WHERE from_contentobject_id IN (' . implode( ',', $chunk ) . ')'
            ) );
        }

        return $rows;
    }

    public function xmlTextRows( array $objectIds )
    {
        $rows = array();
        foreach ( array_chunk( $this->ints( $objectIds ), expMcpDatasetSelector::BATCH ) as $chunk )
        {
            $rows = array_merge( $rows, (array)eZPersistentObject::fetchObjectList(
                eZContentObjectAttribute::definition(), array( 'contentobject_id', 'version', 'language_code', 'data_text' ),
                array( 'contentobject_id' => array( $chunk ), 'data_type_string' => 'ezxmltext' ), null, null, false
            ) );
        }

        return $rows;
    }

    public function classRows()
    {
        $out = array();
        $rows = eZPersistentObject::fetchObjectList(
            eZContentClass::definition(), array( 'id', 'identifier', 'remote_id', 'is_container' ),
            array( 'version' => eZContentClass::VERSION_STATUS_DEFINED ), array( 'id' => 'asc' ), null, false
        );
        foreach ( (array)$rows as $row )
        {
            $out[(int)$row['id']] = array(
                'id' => (int)$row['id'], 'identifier' => (string)$row['identifier'], 'remote_id' => (string)$row['remote_id'],
                'is_container' => (int)$row['is_container'], 'datatypes' => array(),
            );
        }
        $attributes = eZPersistentObject::fetchObjectList(
            eZContentClassAttribute::definition(), array( 'contentclass_id', 'data_type_string' ),
            array( 'version' => eZContentClass::VERSION_STATUS_DEFINED ), null, null, false
        );
        foreach ( (array)$attributes as $row )
        {
            if ( isset( $out[(int)$row['contentclass_id']] ) )
            {
                $out[(int)$row['contentclass_id']]['datatypes'][] = (string)$row['data_type_string'];
            }
        }

        return $out;
    }

    public function sectionRows()
    {
        $out = array();
        foreach ( (array)eZPersistentObject::fetchObjectList( eZSection::definition(), null, null, array( 'id' => 'asc' ), null, false ) as $row )
        {
            $out[(int)$row['id']] = $row;
        }

        return $out;
    }

    public function languages()
    {
        $out = array();
        foreach ( (array)eZPersistentObject::fetchObjectList( eZContentLanguage::definition(), null, null, array( 'id' => 'asc' ), null, false ) as $row )
        {
            $out[(int)$row['id']] = (string)$row['locale'];
        }

        return $out;
    }

    public function roleAssignmentRows()
    {
        return (array)eZDB::instance()->arrayQuery(
            'SELECT id, contentobject_id, role_id, limit_identifier, limit_value FROM ezuser_role ORDER BY id'
        );
    }

    public function nodeLimitationValues()
    {
        $limitations = eZPersistentObject::fetchObjectList(
            eZPolicyLimitation::definition(), null, array( 'identifier' => array( array( 'Subtree', 'Node' ) ) ), null, null, false
        );
        $identifiers = array();
        foreach ( (array)$limitations as $row )
        {
            $identifiers[(int)$row['id']] = (string)$row['identifier'];
        }
        $out = array();
        foreach ( $this->fetchIn( eZPolicyLimitationValue::definition(), 'limitation_id', array_keys( $identifiers ) ) as $row )
        {
            $out[] = array( 'identifier' => $identifiers[(int)$row['limitation_id']], 'value' => (string)$row['value'] );
        }

        return $out;
    }

    public function attributeBytes( array $objectVersions )
    {
        $out = array();
        foreach ( array_chunk( array_keys( $objectVersions ), expMcpDatasetSelector::BATCH ) as $chunk )
        {
            $rows = eZPersistentObject::fetchObjectList(
                eZContentObjectAttribute::definition(), array( 'contentobject_id', 'version', 'data_text' ),
                array( 'contentobject_id' => array( $this->ints( $chunk ) ) ), null, null, false
            );
            foreach ( (array)$rows as $row )
            {
                $id = (int)$row['contentobject_id'];
                if ( isset( $objectVersions[$id] ) && (int)$row['version'] === (int)$objectVersions[$id] )
                {
                    $out[$id] = ( $out[$id] ?? 0 ) + strlen( (string)$row['data_text'] );
                }
            }
        }

        return $out;
    }

    private function fetchIn( array $definition, $field, array $ids )
    {
        $rows = array();
        foreach ( array_chunk( $this->ints( $ids ), expMcpDatasetSelector::BATCH ) as $chunk )
        {
            $rows = array_merge( $rows, (array)eZPersistentObject::fetchObjectList(
                $definition, null, array( $field => array( $chunk ) ), null, null, false
            ) );
        }

        return $rows;
    }

    private function ints( array $ids )
    {
        $out = array();
        foreach ( $ids as $id )
        {
            if ( (int)$id > 0 )
            {
                $out[(int)$id] = (int)$id;
            }
        }

        return array_values( $out );
    }
}
