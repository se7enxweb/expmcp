<?php
/**
 * Target checks before a dataset import writes anything.
 *
 * The preflight compares the package inventory
 * (expMcpDatasetPackageReader::inventory()) with what the target already
 * holds and answers with errors (the import refuses), warnings (it may run)
 * and the records that match the target exactly.
 *
 * **Why collisions are refusals, on every database.** With a preset key,
 * eZPersistentObject::storeObject() looks the key up and UPDATEs the row
 * when it exists (kernel/classes/ezpersistentobject.php, storeObject(): the
 * fetch by key decides insert or update). A colliding id therefore
 * overwrites a foreign record without any error. On SQLite it is worse:
 * every insert is "INSERT OR REPLACE", so a clash on ANY unique index (for
 * example ezcontentobject.remote_id) silently deletes the other row. Hence:
 *
 *   - same id, different remote_id/identifier          -> error 'id-collision'
 *   - remote_id already used by a different id          -> error 'remote-id-collision'
 *   - same id and same remote_id                        -> 'matched' (kernel default
 *                                                           records), except on SQLite,
 *                                                           where it is an error too
 *   - preserve on mongo                                 -> error (not supported in 4.0.0)
 *   - node matched by id that holds another object than the package
 *     names (needs an expMcpDatasetNodeObjectProbe)     -> error 'node-object-mismatch' in
 *                                                           preserve (warning for a kernel default node)
 *   - language with the same id and another locale, or
 *     the same locale under another id (preserve)       -> error 'language-mismatch'
 *     (language_mask and initial_language_id are bit fields)
 *   - datatype of the package not available             -> error 'datatype-missing'
 *   - target holds objects beyond the kernel defaults   -> error in preserve, warning in remap
 *   - write account without * / * (when the caller knows) -> error
 *   - active workflow triggers                          -> warning (the dataset
 *                                                           publisher never runs them)
 *   - free disk space below twice the package size      -> warning
 *
 * Package checks, which also run alone ('package_only') before a run that
 * selects none of the steps 1-3 (expMcpDatasetImportGuard has the lists):
 *
 *   - a class the target does not hold that has an attribute of a denied
 *     datatype (ezuser, ezinisetting, ezpackage, ezsubtreesubscription)
 *                                                       -> error 'datatype-denied'
 *     (a class the target holds: warning; step 2 leaves those attributes alone)
 *   - an object of a user class (ezuser), a value (not dropped, not empty)
 *     for an attribute of a denied datatype, or a new object of a class
 *     with a denied datatype (publishing it would run that datatype)
 *                                                       -> error 'object-denied'
 *     (an object of such a class the target holds already, without such
 *     values, e.g. the kernel's template look: warning; step 3 leaves it alone)
 *   - a file of a value outside files/ or with a name part a web server
 *     executes (php, phtml, cgi, .htaccess, ...)        -> error 'file-refused'
 *     (svg, html, js and any other extension off the list: warning, the
 *     value is rejected)
 *   - a class whose serialized_name_list, serialized_description_list or
 *     serialized_data_text is not a serialized list of texts (a PHP object
 *     payload)                                          -> error 'serialized-refused'
 *   - with 'roles': a role assignment to an object the package does not
 *     carry                                             -> error 'role-assignment-outside-dataset'
 *     a * / * policy                                    -> warning, step 5 leaves it out
 *     (both allowed with 'allow_full_access_roles')
 *
 * Every entry lists the ids concerned (package and target), never values.
 *
 * The target is read through an expMcpDatasetTargetProbe; the eZDB-backed
 * one (expMcpDatasetDbTargetProbe) uses only eZPersistentObject fetches,
 * no SQL strings, so it is portable to every kernel database.
 */
class expMcpDatasetPreflight
{
    /**
     * Object ids of a kernel cleandata installation
     * (kernel/sql/common/cleandata.sql). An object outside this list makes
     * the target "not empty".
     */
    const KERNEL_DEFAULT_OBJECT_IDS = array( 1, 4, 10, 11, 12, 13, 14, 41, 42, 45, 49, 50, 51, 52, 54, 56 );

    /**
     * Node ids of a kernel cleandata installation. A package node that
     * matches one of these but holds another object is a warning (the node is
     * kept), anywhere else in preserve mode it is a refusal.
     */
    const KERNEL_DEFAULT_NODE_IDS = array( 1, 2, 5, 12, 13, 14, 15, 43, 44, 45, 48, 51, 52, 53, 54, 56, 58 );

    /** How many ids of one kind an entry lists at most. */
    const MAX_LISTED_IDS = 50;

    /**
     * Inventory kind => probe kind and whether the key is a remote id.
     * 'key' is what has to match for a record to count as the same.
     */
    const KINDS = array(
        'objects'      => array( 'probe' => 'object',      'remote' => true ),
        'nodes'        => array( 'probe' => 'node',        'remote' => true ),
        'classes'      => array( 'probe' => 'class',       'remote' => true ),
        'sections'     => array( 'probe' => 'section',     'remote' => false ),
        'state_groups' => array( 'probe' => 'state_group', 'remote' => false ),
        'states'       => array( 'probe' => 'state',       'remote' => false ),
        'roles'        => array( 'probe' => 'role',        'remote' => false ),
    );

    /** @var expMcpDatasetTargetProbe */
    private $probe;

    public function __construct( expMcpDatasetTargetProbe $probe )
    {
        $this->probe = $probe;
    }

    /**
     * @param array $inventory expMcpDatasetPackageReader::inventory()
     * @param array $options 'mode' (preserve|remap, default preserve),
     *                       'package_bytes' (int), 'write_account_all' (bool|null),
     *                       'default_object_ids' (int[], replaces the cleandata list),
     *                       'default_node_ids' (int[], replaces the cleandata node list),
     *                       'package_only' (bool: only the package checks, nothing about the target's ids),
     *                       'roles' (bool: step 5 runs, check its policies and assignments),
     *                       'allow_full_access_roles' (bool)
     * @return array ok, mode, database, errors[], warnings[], matched{kind: ids}, existing{kind: ids}
     */
    public function check( array $inventory, array $options = array() )
    {
        $mode = isset( $options['mode'] ) ? $options['mode'] : 'preserve';
        if ( $mode !== 'preserve' && $mode !== 'remap' )
        {
            throw new InvalidArgumentException( "Unknown import mode '{$mode}'." );
        }
        $preserve    = ( $mode === 'preserve' );
        $dbType      = (string)$this->probe->databaseType();
        $packageOnly = !empty( $options['package_only'] );

        $result = array(
            'ok'       => true,
            'mode'     => $mode,
            'database' => $dbType,
            'errors'   => array(),
            'warnings' => array(),
            'matched'  => array(),
            'existing' => array(),
        );

        if ( $packageOnly )
        {
            $this->packageChecks( $result, $inventory, $options, true );

            return $result;
        }

        if ( $dbType === 'mongo' && $preserve )
        {
            $this->error( $result, 'database-unsupported',
                          'Preserve mode is not supported on a mongo target; use remap.' );
        }

        $this->checkEmptiness( $result, $preserve,
                               isset( $options['default_object_ids'] ) ? $options['default_object_ids'] : self::KERNEL_DEFAULT_OBJECT_IDS );

        foreach ( self::KINDS as $kind => $def )
        {
            $records = isset( $inventory[$kind] ) ? $inventory[$kind] : array();
            if ( $records )
            {
                $this->checkKind( $result, $kind, $def, $records, $preserve, $dbType === 'sqlite' );
            }
        }

        if ( $preserve && isset( $inventory['nodes'], $result['matched']['nodes'] ) && $this->probe instanceof expMcpDatasetNodeObjectProbe )
        {
            $this->checkNodeObjects( $result, $inventory['nodes'], $result['matched']['nodes'],
                                     isset( $options['default_node_ids'] ) ? $options['default_node_ids'] : self::KERNEL_DEFAULT_NODE_IDS );
        }

        $this->checkLanguages( $result, isset( $inventory['languages'] ) ? $inventory['languages'] : array(), $preserve );
        $this->checkDatatypes( $result, isset( $inventory['datatypes'] ) ? $inventory['datatypes'] : array() );
        $this->packageChecks( $result, $inventory, $options, false );

        $triggers = $this->probe->activeTriggers();
        if ( $triggers )
        {
            $this->warning( $result, 'workflow-triggers',
                            'The target has active workflow triggers; the dataset publisher does not run them.',
                            array( 'triggers' => array_slice( array_values( $triggers ), 0, self::MAX_LISTED_IDS ) ) );
        }

        if ( isset( $options['package_bytes'] ) )
        {
            $free = $this->probe->freeBytes();
            if ( $free !== null && $free < 2 * (int)$options['package_bytes'] )
            {
                $this->warning( $result, 'disk-space',
                                'Free space in the storage directory is below twice the package size.',
                                array( 'free_bytes' => (int)$free, 'package_bytes' => (int)$options['package_bytes'] ) );
            }
        }

        if ( array_key_exists( 'write_account_all', $options ) && $options['write_account_all'] === false )
        {
            $this->error( $result, 'write-account-rights',
                          'The import account needs the policy */* (the import creates classes, roles and policies).' );
        }

        return $result;
    }

    private function checkEmptiness( array &$result, $preserve, array $defaultIds )
    {
        $foreign = $this->probe->objectCountExcluding( array_map( 'intval', $defaultIds ) );
        if ( $foreign > 0 )
        {
            $message = 'The target holds content objects beyond the kernel defaults.';
            $context = array( 'foreign_objects' => (int)$foreign );
            if ( $preserve )
            {
                $this->error( $result, 'target-not-empty', $message . ' Preserve mode needs an otherwise empty target.', $context );
            }
            else
            {
                $this->warning( $result, 'target-not-empty', $message, $context );
            }
        }
    }

    private function checkKind( array &$result, $kind, array $def, array $records, $preserve, $isSqlite )
    {
        // Package side: id => key (remote id or identifier).
        $packageKeys = array();
        foreach ( $records as $id => $record )
        {
            $packageKeys[(int)$id] = $this->keyOf( $kind, $record );
        }

        $byId  = $this->probe->keysById( $def['probe'], array_keys( $packageKeys ) );
        $byKey = $this->probe->idsByKey( $def['probe'], array_values( array_filter( $packageKeys, 'strlen' ) ) );

        $collisions = array();
        $remoteHits = array();
        $matched    = array();
        foreach ( $packageKeys as $id => $key )
        {
            if ( array_key_exists( $id, $byId ) )
            {
                // An empty key matches only for sections: the kernel allows a
                // section without identifier, and the import finds it by id.
                if ( (string)$byId[$id] === $key && ( $key !== '' || $kind === 'sections' ) )
                {
                    $matched[] = $id;
                }
                else
                {
                    $collisions[] = array( 'id' => $id, 'package_key' => $key, 'target_key' => (string)$byId[$id] );
                }
            }
            if ( $key !== '' && isset( $byKey[$key] ) && (int)$byKey[$key] !== $id )
            {
                $remoteHits[] = array( 'package_id' => $id, 'target_id' => (int)$byKey[$key], 'key' => $key );
            }
        }

        $keyName = $def['remote'] ? 'remote_id' : 'identifier';
        if ( $collisions )
        {
            $entry = array( 'kind' => $kind, 'count' => count( $collisions ),
                            'ids' => array_slice( $collisions, 0, self::MAX_LISTED_IDS ) );
            if ( $preserve )
            {
                $this->error( $result, 'id-collision',
                              "Package {$kind} use ids the target holds with a different {$keyName}; "
                              . 'storing them would overwrite the target records.', $entry );
            }
            else
            {
                $this->warning( $result, 'id-in-use',
                                "Package {$kind} ids are in use in the target; remap allocates new ids.", $entry );
            }
        }
        if ( $remoteHits )
        {
            $entry = array( 'kind' => $kind, 'count' => count( $remoteHits ),
                            'ids' => array_slice( $remoteHits, 0, self::MAX_LISTED_IDS ) );
            if ( $preserve || $isSqlite )
            {
                $this->error( $result, 'remote-id-collision',
                              "Package {$kind} carry a {$keyName} the target uses under a different id.", $entry );
            }
            else
            {
                $this->warning( $result, 'remote-id-exists',
                                "Package {$kind} already exist in the target (by {$keyName}); they are skipped or updated.", $entry );
            }
        }
        $existing = $matched;
        foreach ( $remoteHits as $hit )
        {
            $existing[] = $hit['package_id'];
        }
        if ( $existing )
        {
            $result['existing'][$kind] = array_values( array_unique( $existing ) );
        }
        if ( $matched )
        {
            if ( $isSqlite && $preserve )
            {
                // INSERT OR REPLACE: even a matching record must not be written over.
                $this->error( $result, 'sqlite-collision',
                              "On SQLite every insert is INSERT OR REPLACE; package {$kind} that already exist "
                              . 'in the target would be replaced. Import into an empty SQLite target or use another database.',
                              array( 'kind' => $kind, 'count' => count( $matched ),
                                     'ids' => array_slice( $matched, 0, self::MAX_LISTED_IDS ) ) );
            }
            $result['matched'][$kind] = $matched;
        }
    }

    private function checkNodeObjects( array &$result, array $packageNodes, array $matchedNodeIds, array $defaultNodeIds )
    {
        $targetObjects = $this->probe->nodeObjects( $matchedNodeIds );
        $defaults      = array_map( 'intval', $defaultNodeIds );
        $foreign       = array();
        $kernel        = array();
        foreach ( $matchedNodeIds as $nodeId )
        {
            $packageObject = isset( $packageNodes[$nodeId]['contentobject_id'] ) ? (int)$packageNodes[$nodeId]['contentobject_id'] : 0;
            if ( $packageObject <= 0 || !isset( $targetObjects[$nodeId] ) || (int)$targetObjects[$nodeId] === $packageObject )
            {
                continue;
            }
            $entry = array( 'node_id' => (int)$nodeId, 'package_object_id' => $packageObject,
                            'target_object_id' => (int)$targetObjects[$nodeId] );
            if ( in_array( (int)$nodeId, $defaults, true ) )
            {
                $kernel[] = $entry;
            }
            else
            {
                $foreign[] = $entry;
            }
        }
        if ( $foreign )
        {
            $this->error( $result, 'node-object-mismatch',
                          'Package nodes match target nodes by id and remote_id, but the target nodes hold other objects; preserve would attach the package tree to the wrong content.',
                          array( 'count' => count( $foreign ), 'nodes' => array_slice( $foreign, 0, self::MAX_LISTED_IDS ) ) );
        }
        if ( $kernel )
        {
            $this->warning( $result, 'node-object-mismatch',
                            'Package nodes match kernel default nodes that hold another object than the package; the nodes are kept as they are.',
                            array( 'count' => count( $kernel ), 'nodes' => array_slice( $kernel, 0, self::MAX_LISTED_IDS ) ) );
        }
    }

    private function checkLanguages( array &$result, array $packageLanguages, $preserve )
    {
        if ( !$packageLanguages )
        {
            return;
        }
        $target         = $this->probe->languages(); // id => locale
        $targetByLocale = array_flip( $target );
        $mismatches     = array();
        foreach ( $packageLanguages as $id => $locale )
        {
            $id = (int)$id;
            if ( isset( $target[$id] ) && $target[$id] !== $locale )
            {
                $mismatches[] = array( 'id' => $id, 'package_locale' => $locale, 'target_locale' => $target[$id] );
            }
            elseif ( isset( $targetByLocale[$locale] ) && (int)$targetByLocale[$locale] !== $id )
            {
                $mismatches[] = array( 'locale' => $locale, 'package_id' => $id, 'target_id' => (int)$targetByLocale[$locale] );
            }
        }
        if ( !$mismatches )
        {
            return;
        }
        $context = array( 'languages' => $mismatches );
        if ( $preserve )
        {
            $this->error( $result, 'language-mismatch',
                          'Language ids are bit flags in language_mask; preserve needs the same id for the same locale. '
                          . 'Prepare an empty target with the package languages first.', $context );
        }
        else
        {
            $this->warning( $result, 'language-remap', 'Languages are matched by locale in remap mode.', $context );
        }
    }

    private function checkDatatypes( array &$result, array $datatypes )
    {
        if ( !$datatypes )
        {
            return;
        }
        $missing = $this->probe->missingDatatypes( array_keys( $datatypes ) );
        if ( !$missing )
        {
            return;
        }
        $list = array();
        foreach ( $missing as $datatype )
        {
            $list[] = array( 'datatype' => $datatype,
                             'extension' => isset( $datatypes[$datatype] ) ? $datatypes[$datatype] : 'unknown' );
        }
        $this->error( $result, 'datatype-missing',
                      'The package uses datatypes the target does not have; activate the listed extensions first.',
                      array( 'datatypes' => $list ) );
    }

    /**
     * The checks that need the package only (and, for the classes of
     * objects the package does not define, the target's class list).
     *
     * @param bool $packageOnly whether the target's ids were not compared (no 'existing' known)
     */
    private function packageChecks( array &$result, array $inventory, array $options, $packageOnly )
    {
        $inventory += array( 'class_datatypes' => array(), 'class_ids' => array(), 'classes' => array(),
                             'object_classes' => array(), 'object_values' => array(), 'object_datatypes' => array(),
                             'files' => array(), 'role_policies' => array(), 'role_assignments' => array(),
                             'objects' => array(), 'serialized_refused' => array() );

        if ( $inventory['serialized_refused'] )
        {
            $this->error( $result, 'serialized-refused',
                          'Package classes carry serialized fields that are not serialized lists of texts (PHP objects are refused).',
                          array( 'class_ids' => array_slice( array_values( $inventory['serialized_refused'] ), 0, self::MAX_LISTED_IDS ) ) );
        }

        // Classes with an attribute of a denied datatype.
        if ( !$packageOnly )
        {
            $existing = array_flip( isset( $result['existing']['classes'] ) ? $result['existing']['classes'] : array() );
            $refused  = array();
            $kept     = array();
            foreach ( $inventory['class_ids'] as $classId => $identifier )
            {
                $denied = expMcpDatasetImportGuard::deniedAmong( array_values( (array)( $inventory['class_datatypes'][$identifier] ?? array() ) ) );
                if ( !$denied )
                {
                    continue;
                }
                $entry = array( 'class_id' => (int)$classId, 'class' => (string)$identifier, 'datatypes' => $denied );
                if ( isset( $existing[(int)$classId] ) )
                {
                    $kept[] = $entry;
                }
                else
                {
                    $refused[] = $entry;
                }
            }
            if ( $refused )
            {
                $this->error( $result, 'datatype-denied',
                              'Package classes the target does not hold have attributes of datatypes an import never creates '
                              . '(they write settings or accounts, install packages or subscribe users).',
                              array( 'count' => count( $refused ), 'classes' => array_slice( $refused, 0, self::MAX_LISTED_IDS ),
                                     'denied_datatypes' => expMcpDatasetImportGuard::deniedDatatypes() ) );
            }
            if ( $kept )
            {
                $this->warning( $result, 'datatype-denied-kept',
                                'Package classes the target holds already have attributes of denied datatypes; step 2 leaves those attributes as the target has them.',
                                array( 'count' => count( $kept ), 'classes' => array_slice( $kept, 0, self::MAX_LISTED_IDS ) ) );
            }
        }

        // Objects of user classes and values of denied datatypes. The
        // datatypes are taken from the package's class, the class of the
        // same identifier (or id) in the target and what the values
        // declare: a denied datatype in any of them counts.
        $targetClasses = array();
        $keys          = array();
        foreach ( $inventory['object_classes'] as $classKey )
        {
            if ( $classKey !== '' )
            {
                $keys[(string)$classKey] = true;
                $keys[self::classIdentifierOf( $classKey, $inventory )] = true;
            }
        }
        if ( $keys && $this->probe instanceof expMcpDatasetClassDatatypeProbe )
        {
            $targetClasses = $this->probe->classDatatypes( array_keys( $keys ) );
        }
        $objects         = array();
        $keptObjects     = array();
        $existingObjects = array_flip( isset( $result['existing']['objects'] ) ? $result['existing']['objects'] : array() );
        foreach ( $inventory['object_classes'] as $objectId => $classKey )
        {
            $identifier = self::classIdentifierOf( $classKey, $inventory );
            $sources    = array(
                (array)( $inventory['object_datatypes'][$objectId] ?? array() ),
                (array)( $inventory['class_datatypes'][$identifier] ?? array() ),
                (array)( $targetClasses[$identifier] ?? array() ),
                (array)( $targetClasses[(string)$classKey] ?? array() ),
            );
            $datatypes = array();
            $all       = array();
            foreach ( $sources as $source )
            {
                foreach ( $source as $attribute => $datatype )
                {
                    $all[] = strtolower( (string)$datatype );
                    if ( !isset( $datatypes[$attribute] ) || expMcpDatasetImportGuard::isDeniedDatatype( $datatype ) )
                    {
                        $datatypes[$attribute] = (string)$datatype;
                    }
                }
            }
            $reasons = array();
            if ( in_array( expMcpDatasetImportGuard::ACCOUNT_DATATYPE, $all, true ) )
            {
                $reasons[] = 'user class';
            }
            foreach ( (array)( $inventory['object_values'][$objectId] ?? array() ) as $attribute )
            {
                if ( isset( $datatypes[$attribute] ) && expMcpDatasetImportGuard::isDeniedDatatype( $datatypes[$attribute] ) )
                {
                    $reasons[] = 'value of ' . strtolower( (string)$datatypes[$attribute] ) . ' (' . $attribute . ')';
                }
            }
            $classDenied = array();
            foreach ( expMcpDatasetImportGuard::deniedAmong( $all ) as $denied )
            {
                if ( $denied !== expMcpDatasetImportGuard::ACCOUNT_DATATYPE )
                {
                    $classDenied[] = 'class with ' . $denied;
                }
            }
            $entry = array( 'object_id' => (int)$objectId, 'class' => (string)$identifier );
            if ( $reasons )
            {
                $objects[] = $entry + array( 'reasons' => array_values( array_unique( array_merge( $reasons, $classDenied ) ) ) );
            }
            elseif ( $classDenied )
            {
                // No value of the denied attributes (the export drops them):
                // an object the target holds is left alone by step 3; a new
                // one would be created and published.
                if ( isset( $existingObjects[(int)$objectId] ) || $packageOnly )
                {
                    $keptObjects[] = $entry + array( 'reasons' => $classDenied );
                }
                else
                {
                    $objects[] = $entry + array( 'reasons' => $classDenied );
                }
            }
        }
        if ( $objects )
        {
            $this->error( $result, 'object-denied',
                          'Package objects are user accounts, carry values of denied datatypes, or are new objects of a class with a '
                          . 'denied datatype; user accounts are never imported (test users come from the rule file, step 6), and '
                          . 'denied datatypes are never written or published.',
                          array( 'count' => count( $objects ), 'objects' => array_slice( $objects, 0, self::MAX_LISTED_IDS ) ) );
        }
        if ( $keptObjects )
        {
            $this->warning( $result, 'object-denied-kept',
                            'Package objects of a class with a denied datatype exist in the target already; the import leaves them as they are.',
                            array( 'count' => count( $keptObjects ), 'objects' => array_slice( $keptObjects, 0, self::MAX_LISTED_IDS ) ) );
        }

        // Files of values.
        $refusedFiles = array();
        $skippedFiles = array();
        foreach ( $inventory['files'] as $file )
        {
            $path = (string)( $file['package_path'] ?? '' );
            $name = (string)( $file['name'] ?? '' );
            $entry = array( 'object_id' => (int)( $file['object_id'] ?? 0 ), 'package_path' => $path, 'name' => $name );
            $pathOk = preg_match( expMcpDatasetImportGuard::FILE_PATH_PATTERN, $path ) === 1;
            if ( !$pathOk || expMcpDatasetImportGuard::fileNameDangerous( $path )
                 || ( $name !== '' && expMcpDatasetImportGuard::fileNameDangerous( $name ) ) )
            {
                $refusedFiles[] = $entry;
            }
            elseif ( !expMcpDatasetImportGuard::packageFilePathAllowed( $path )
                     || ( $name !== '' && !expMcpDatasetImportGuard::fileNameAllowed( $name ) ) )
            {
                $skippedFiles[] = $entry;
            }
        }
        if ( $refusedFiles )
        {
            $this->error( $result, 'file-refused',
                          'Files of package values lie outside files/ or carry a script or markup extension.',
                          array( 'count' => count( $refusedFiles ), 'files' => array_slice( $refusedFiles, 0, self::MAX_LISTED_IDS ) ) );
        }
        if ( $skippedFiles )
        {
            $this->warning( $result, 'file-type-not-imported',
                            'Files of package values carry an extension that is not on the import list; those values are rejected.',
                            array( 'count' => count( $skippedFiles ), 'files' => array_slice( $skippedFiles, 0, self::MAX_LISTED_IDS ),
                                   'allowed' => expMcpDatasetImportGuard::FILE_EXTENSIONS ) );
        }

        // Roles (step 5).
        if ( !empty( $options['roles'] ) )
        {
            $allow   = !empty( $options['allow_full_access_roles'] );
            $full    = array();
            foreach ( $inventory['role_policies'] as $roleId => $policies )
            {
                if ( in_array( '*/*', (array)$policies, true ) )
                {
                    $full[] = (int)$roleId;
                }
            }
            $outside = array();
            foreach ( $inventory['role_assignments'] as $assignment )
            {
                if ( !isset( $inventory['objects'][(int)$assignment['object_id']] ) )
                {
                    $outside[] = array( 'role_id' => (int)$assignment['role_id'], 'object_id' => (int)$assignment['object_id'] );
                }
            }
            if ( $full && !$allow )
            {
                $this->warning( $result, 'role-full-access-refused',
                                'Package roles grant */*; step 5 leaves those policies out (a role the target holds keeps its own */*).',
                                array( 'roles' => array_slice( $full, 0, self::MAX_LISTED_IDS ) ) );
            }
            if ( $outside && !$allow )
            {
                $this->error( $result, 'role-assignment-outside-dataset',
                              'Package roles are assigned to users or groups the package does not carry (accounts of the target); '
                              . 'an import never assigns roles outside its own data.',
                              array( 'count' => count( $outside ), 'assignments' => array_slice( $outside, 0, self::MAX_LISTED_IDS ) ) );
            }
        }
    }

    /**
     * The class identifier of an object's class key ('#<id>' = by id).
     */
    private static function classIdentifierOf( $classKey, array $inventory )
    {
        $classKey = (string)$classKey;
        if ( $classKey !== '' && $classKey[0] === '#' )
        {
            $id = (int)substr( $classKey, 1 );
            return isset( $inventory['class_ids'][$id] ) ? (string)$inventory['class_ids'][$id] : $classKey;
        }

        return $classKey;
    }

    private function keyOf( $kind, $record )
    {
        if ( $kind === 'states' )
        {
            return (int)$record['group_id'] . '/' . (string)$record['identifier'];
        }
        if ( is_array( $record ) )
        {
            if ( isset( $record['remote_id'] ) )
            {
                return (string)$record['remote_id'];
            }
            return isset( $record['identifier'] ) ? (string)$record['identifier'] : '';
        }
        return (string)$record;
    }

    private function error( array &$result, $code, $message, array $context = array() )
    {
        $result['ok']       = false;
        $result['errors'][] = array( 'code' => $code, 'message' => $message ) + $context;
    }

    private function warning( array &$result, $code, $message, array $context = array() )
    {
        $result['warnings'][] = array( 'code' => $code, 'message' => $message ) + $context;
    }
}

/**
 * What the preflight needs to know about the target. Kinds: object, node,
 * class, section, state_group, state, role. The key of a kind is its
 * remote_id (object, node, class), its identifier (section, state_group),
 * "<group_id>/<identifier>" (state) or its name (role).
 */
interface expMcpDatasetTargetProbe
{
    /** @return string eZDB databaseName(): mysql, postgresql, sqlite, oracle, mongo */
    public function databaseType();

    /** @return array id => key, only for ids that exist */
    public function keysById( $kind, array $ids );

    /** @return array key => id, only for keys that exist */
    public function idsByKey( $kind, array $keys );

    /** @return int number of content objects whose id is not in $ids */
    public function objectCountExcluding( array $ids );

    /** @return array id => locale */
    public function languages();

    /** @return string[] the datatypes of $datatypes the target cannot create */
    public function missingDatatypes( array $datatypes );

    /** @return string[] "module/function/connect_type" of triggers with a workflow */
    public function activeTriggers();

    /** @return int|null free bytes in the storage directory, null when unknown */
    public function freeBytes();
}

/**
 * Optional second interface of a probe: which object each node holds.
 * The preflight checks node/object agreement only when the probe has it.
 */
interface expMcpDatasetNodeObjectProbe
{
    /**
     * @param int[] $nodeIds
     * @return array node id => contentobject_id (nodes the target lacks are absent)
     */
    public function nodeObjects( array $nodeIds );
}

/**
 * Optional third interface of a probe: the attribute datatypes of target
 * classes, for package objects whose class the package does not define.
 */
interface expMcpDatasetClassDatatypeProbe
{
    /**
     * @param string[] $keys class identifiers, or '#<class id>'
     * @return array key => array( attribute identifier => datatype ), only for classes that exist
     */
    public function classDatatypes( array $keys );
}

/**
 * The target probe on the running installation (eZDB::instance()). Reads
 * only through eZPersistentObject fetches.
 */
class expMcpDatasetDbTargetProbe implements expMcpDatasetTargetProbe, expMcpDatasetNodeObjectProbe, expMcpDatasetClassDatatypeProbe
{
    public function classDatatypes( array $keys )
    {
        $out = array();
        foreach ( $keys as $key )
        {
            $key   = (string)$key;
            $class = ( $key !== '' && $key[0] === '#' )
                   ? eZContentClass::fetch( (int)substr( $key, 1 ) )
                   : eZContentClass::fetchByIdentifier( $key );
            if ( !$class instanceof eZContentClass )
            {
                continue;
            }
            $out[$key] = array();
            foreach ( $class->fetchAttributes() as $attribute )
            {
                $out[$key][(string)$attribute->attribute( 'identifier' )] = (string)$attribute->attribute( 'data_type_string' );
            }
        }

        return $out;
    }

    const CHUNK = 500;

    public function databaseType()
    {
        return eZDB::instance()->databaseName();
    }

    public function keysById( $kind, array $ids )
    {
        list( $def, $idField, $keyFields, $conds ) = $this->describe( $kind );
        $out = array();
        foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $ids ) ) ), self::CHUNK ) as $chunk )
        {
            $rows = eZPersistentObject::fetchObjectList( $def, array_merge( array( $idField ), $keyFields ),
                                                         $conds + array( $idField => array( $chunk ) ),
                                                         null, null, false );
            foreach ( $rows ?: array() as $row )
            {
                $out[(int)$row[$idField]] = $this->rowKey( $kind, $row );
            }
        }
        return $out;
    }

    public function idsByKey( $kind, array $keys )
    {
        list( $def, $idField, $keyFields, $conds ) = $this->describe( $kind );
        $out = array();
        if ( $kind === 'state' )
        {
            // Key "<group_id>/<identifier>": look up by identifier, filter by group.
            $wanted = array();
            foreach ( $keys as $key )
            {
                $wanted[substr( $key, strpos( $key, '/' ) + 1 )][] = $key;
            }
            $lookup = array_keys( $wanted );
            $field  = 'identifier';
        }
        else
        {
            $lookup = array_values( array_unique( array_map( 'strval', $keys ) ) );
            $field  = $keyFields[0];
        }
        foreach ( array_chunk( $lookup, self::CHUNK ) as $chunk )
        {
            $rows = eZPersistentObject::fetchObjectList( $def, array_merge( array( $idField ), $keyFields ),
                                                         $conds + array( $field => array( $chunk ) ),
                                                         null, null, false );
            foreach ( $rows ?: array() as $row )
            {
                $out[$this->rowKey( $kind, $row )] = (int)$row[$idField];
            }
        }
        return $out;
    }

    public function nodeObjects( array $nodeIds )
    {
        $out = array();
        foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $nodeIds ) ) ), self::CHUNK ) as $chunk )
        {
            $rows = eZPersistentObject::fetchObjectList( eZContentObjectTreeNode::definition(), array( 'node_id', 'contentobject_id' ),
                                                         array( 'node_id' => array( $chunk ) ), null, null, false );
            foreach ( $rows ?: array() as $row )
            {
                $out[(int)$row['node_id']] = (int)$row['contentobject_id'];
            }
        }
        return $out;
    }

    public function objectCountExcluding( array $ids )
    {
        $def   = eZContentObject::definition();
        $total = (int)eZPersistentObject::count( $def );
        $known = $ids ? (int)eZPersistentObject::count( $def, array( 'id' => array( array_map( 'intval', $ids ) ) ) ) : 0;
        return max( 0, $total - $known );
    }

    public function languages()
    {
        $out = array();
        foreach ( eZContentLanguage::fetchList( true ) as $language )
        {
            $out[(int)$language->attribute( 'id' )] = (string)$language->attribute( 'locale' );
        }
        return $out;
    }

    public function missingDatatypes( array $datatypes )
    {
        $missing = array();
        foreach ( $datatypes as $datatype )
        {
            if ( !eZDataType::create( $datatype ) instanceof eZDataType )
            {
                $missing[] = $datatype;
            }
        }
        return $missing;
    }

    public function activeTriggers()
    {
        $out = array();
        foreach ( eZTrigger::fetchList( array(), false ) ?: array() as $row )
        {
            if ( (int)$row['workflow_id'] > 0 )
            {
                $out[] = $row['module_name'] . '/' . $row['function_name'] . '/' . $row['connect_type'];
            }
        }
        return $out;
    }

    public function freeBytes()
    {
        $dir  = eZSys::storageDirectory();
        $free = is_dir( $dir ) ? @disk_free_space( $dir ) : false;
        return $free === false ? null : (int)$free;
    }

    /**
     * @return array( definition, id field, key fields, extra conditions )
     */
    private function describe( $kind )
    {
        switch ( $kind )
        {
            case 'object':
                return array( eZContentObject::definition(), 'id', array( 'remote_id' ), array() );
            case 'node':
                return array( eZContentObjectTreeNode::definition(), 'node_id', array( 'remote_id' ), array() );
            case 'class':
                return array( eZContentClass::definition(), 'id', array( 'remote_id' ), array( 'version' => 0 ) );
            case 'section':
                return array( eZSection::definition(), 'id', array( 'identifier' ), array() );
            case 'state_group':
                return array( eZContentObjectStateGroup::definition(), 'id', array( 'identifier' ), array() );
            case 'state':
                return array( eZContentObjectState::definition(), 'id', array( 'identifier', 'group_id' ), array() );
            case 'role':
                return array( eZRole::definition(), 'id', array( 'name' ), array( 'version' => 0 ) );
        }
        throw new InvalidArgumentException( "Unknown probe kind '{$kind}'." );
    }

    private function rowKey( $kind, array $row )
    {
        switch ( $kind )
        {
            case 'state':
                return (int)$row['group_id'] . '/' . (string)$row['identifier'];
            case 'section':
            case 'state_group':
                return (string)$row['identifier'];
            case 'role':
                return (string)$row['name'];
            default:
                return (string)$row['remote_id'];
        }
    }
}
