<?php
/**
 * Test support for the dataset export side: selector,
 * serializer, class codec, package writer, exporter. Loads the classes
 * (autoloads are generated later) and provides an in-memory source
 * installation, a meta source and a logger. Nothing here carries the name
 * of a kernel class.
 */

declare(strict_types=1);

if ( !function_exists( 'expMcpDatasetExportLoad' ) )
{
    function expMcpDatasetExportLoad(): void
    {
        $dir = dirname( __DIR__, 3 ) . '/classes/dataset';
        $files = array(
            'expMcpDatasetValue'         => 'expmcpdatasetvalue.php',
            'expMcpDatasetHandler'       => 'expmcpdatasethandler.php',
            'expMcpDatasetWords'         => 'expmcpdatasetwords.php',
            'expMcpDatasetPdf'           => 'expmcpdatasetpdf.php',
            'expMcpDatasetFileFactory'   => 'expmcpdatasetfilefactory.php',
            'expMcpDatasetContext'       => 'expmcpdatasetcontext.php',
            'expMcpDatasetPackageShim'   => 'expmcpdatasetpackageshim.php',
            'expMcpDatasetLeakScanner'   => 'expmcpdatasetleakscanner.php',
            'expMcpDatasetHandlerBase'   => 'handlers/expmcpdatasethandlerbase.php',
        );
        foreach ( $files as $class => $file )
        {
            if ( !class_exists( $class, false ) && !interface_exists( $class, false ) )
            {
                require_once $dir . '/' . $file;
            }
        }
        foreach ( glob( $dir . '/handlers/*.php' ) ?: array() as $file )
        {
            require_once $file;
        }
        foreach ( array(
            'expMcpDatasetAnonymizer'    => 'expmcpdatasetanonymizer.php',
            'expMcpDatasetRuleFile'      => 'expmcpdatasetrulefile.php',
            'expMcpDatasetIniResolver'   => 'expmcpdatasetiniresolver.php',
            'expMcpDatasetReport'        => 'expmcpdatasetreport.php',
            'expMcpDatasetRun'           => 'expmcpdatasetrun.php',
            'expMcpDatasetAudit'         => 'expmcpdatasetaudit.php',
            'expMcpDatasetClassCodec'    => 'expmcpdatasetclassexporter.php',
            'expMcpDatasetSelector'      => 'expmcpdatasetselector.php',
            'expMcpDatasetTable'         => 'expmcpdatasettable.php',
            'expMcpDatasetSerializer'    => 'expmcpdatasetserializer.php',
            'expMcpDatasetPackageWriter' => 'expmcpdatasetpackagewriter.php',
            'expMcpDatasetExporter'      => 'expmcpdatasetexporter.php',
            'expMcpDatasetPackageReader' => 'expmcpdatasetpackagereader.php',
            'expMcpDatasetPreflight'     => 'expmcpdatasetpreflight.php',
        ) as $class => $file )
        {
            if ( !class_exists( $class, false ) )
            {
                require_once $dir . '/' . $file;
            }
        }
    }
}

expMcpDatasetExportLoad();

if ( !class_exists( 'ExpMcpDatasetExportLogger', false ) )
{
    final class ExpMcpDatasetExportLogger extends \Psr\Log\AbstractLogger
    {
        /** @var array[] */
        public array $records = array();

        public function log( $level, $message, array $context = array() ): void
        {
            $this->records[] = array( 'level' => (string)$level, 'message' => (string)$message, 'context' => $context );
        }
    }
}

if ( !class_exists( 'ExpMcpDatasetExportFakeSource', false ) )
{
    /**
     * A source installation in arrays. Build it with object(), node(),
     * relation(), xml(); classes are declared with klass().
     */
    final class ExpMcpDatasetExportFakeSource implements expMcpDatasetSource
    {
        public array $objects = array();
        public array $nodes = array();
        public array $classes = array();
        public array $relations = array();
        public array $xml = array();
        public array $sections = array( 1 => array( 'id' => 1, 'identifier' => 'standard', 'name' => 'Standard' ), 2 => array( 'id' => 2, 'identifier' => 'users', 'name' => 'Users' ) );
        public array $languageList = array( 2 => 'eng-GB', 4 => 'ger-DE' );
        public array $assignments = array();
        public array $limitations = array();
        public array $bytes = array();
        public int $calls = 0;

        public function klass( int $id, string $identifier, bool $container = true, array $datatypes = array( 'ezstring' ) ): self
        {
            $this->classes[$id] = array( 'id' => $id, 'identifier' => $identifier, 'remote_id' => 'class-' . $identifier, 'is_container' => (int)$container, 'datatypes' => $datatypes );

            return $this;
        }

        /**
         * An object with its main node below $parentNode.
         */
        public function object( int $id, int $classId, int $nodeId, int $parentNode, array $extra = array() ): self
        {
            $this->objects[$id] = $extra + array(
                'id' => $id, 'contentclass_id' => $classId, 'section_id' => 1, 'owner_id' => 14, 'remote_id' => 'obj-' . $id,
                'current_version' => 1, 'status' => 1, 'published' => 1000 + $id, 'modified' => 2000 + $id,
                'language_mask' => 3, 'initial_language_id' => 2,
            );
            if ( $nodeId > 0 )
            {
                $this->node( $nodeId, $id, $parentNode, true );
            }

            return $this;
        }

        public function node( int $nodeId, int $objectId, int $parentNode, bool $main, int $priority = 0 ): self
        {
            $parentPath = $parentNode === 1 ? '/1/' : ( $this->nodes[$parentNode]['path_string'] ?? '/1/' . $parentNode . '/' );
            $mainNodeId = $nodeId;
            if ( !$main )
            {
                foreach ( $this->nodes as $row )
                {
                    if ( $row['contentobject_id'] === $objectId && $row['node_id'] === $row['main_node_id'] )
                    {
                        $mainNodeId = $row['node_id'];
                    }
                }
            }
            $this->nodes[$nodeId] = array(
                'node_id' => $nodeId, 'parent_node_id' => $parentNode, 'main_node_id' => $mainNodeId, 'contentobject_id' => $objectId,
                'depth' => substr_count( $parentPath, '/' ) - 1, 'path_string' => $parentPath . $nodeId . '/', 'priority' => $priority,
                'sort_field' => 1, 'sort_order' => 1, 'is_hidden' => 0, 'is_invisible' => 0, 'remote_id' => 'node-' . $nodeId,
            );

            return $this;
        }

        public function relation( int $from, int $to, int $version = 1 ): self
        {
            $this->relations[] = array( 'from_contentobject_id' => $from, 'from_contentobject_version' => $version, 'to_contentobject_id' => $to, 'contentclassattribute_id' => 0, 'relation_type' => 1 );

            return $this;
        }

        public function xml( int $objectId, string $text, int $version = 1 ): self
        {
            $this->xml[] = array( 'contentobject_id' => $objectId, 'version' => $version, 'language_code' => 'eng-GB', 'data_text' => $text );

            return $this;
        }

        public function objectRows( array $objectIds )
        {
            $this->calls++;
            $out = array();
            foreach ( $objectIds as $id )
            {
                if ( isset( $this->objects[(int)$id] ) )
                {
                    $out[(int)$id] = $this->objects[(int)$id];
                }
            }

            return $out;
        }

        public function nodeRows( array $nodeIds )
        {
            $out = array();
            foreach ( $nodeIds as $id )
            {
                if ( isset( $this->nodes[(int)$id] ) )
                {
                    $out[(int)$id] = $this->nodes[(int)$id];
                }
            }

            return $out;
        }

        public function nodeRowsOfObjects( array $objectIds )
        {
            $ids = array_flip( array_map( 'intval', $objectIds ) );

            return array_values( array_filter( $this->nodes, function ( $n ) use ( $ids ) { return isset( $ids[$n['contentobject_id']] ); } ) );
        }

        public function childNodeRows( $parentNodeId, $limit )
        {
            $rows = array_values( array_filter( $this->nodes, function ( $n ) use ( $parentNodeId ) { return $n['parent_node_id'] === (int)$parentNodeId; } ) );
            usort( $rows, function ( $a, $b ) { return array( $a['priority'], $a['node_id'] ) <=> array( $b['priority'], $b['node_id'] ); } );

            return array_slice( $rows, 0, (int)$limit );
        }

        public function objectIdsOfClass( $classId, $order, $limit, $subtreePath )
        {
            $rows = array();
            foreach ( $this->objects as $object )
            {
                if ( $object['contentclass_id'] !== (int)$classId || $object['status'] !== 1 )
                {
                    continue;
                }
                $main = null;
                foreach ( $this->nodes as $node )
                {
                    if ( $node['contentobject_id'] === $object['id'] && $node['node_id'] === $node['main_node_id'] )
                    {
                        $main = $node;
                    }
                }
                if ( $main === null || ( $subtreePath !== null && strpos( $main['path_string'], $subtreePath ) !== 0 ) )
                {
                    continue;
                }
                $rows[] = $object;
            }
            usort( $rows, function ( $a, $b ) use ( $order )
            {
                if ( $order === 'newest' )
                {
                    return array( $b['published'], $b['id'] ) <=> array( $a['published'], $a['id'] );
                }
                if ( $order === 'oldest' )
                {
                    return array( $a['published'], $a['id'] ) <=> array( $b['published'], $b['id'] );
                }

                return $a['id'] <=> $b['id'];
            } );
            $ids = array_map( function ( $o ) { return $o['id']; }, $rows );

            return $limit === null ? $ids : array_slice( $ids, 0, (int)$limit );
        }

        public function relationRows( array $objectIds )
        {
            $ids = array_flip( array_map( 'intval', $objectIds ) );

            return array_values( array_filter( $this->relations, function ( $r ) use ( $ids ) { return isset( $ids[$r['from_contentobject_id']] ); } ) );
        }

        public function xmlTextRows( array $objectIds )
        {
            $ids = array_flip( array_map( 'intval', $objectIds ) );

            return array_values( array_filter( $this->xml, function ( $r ) use ( $ids ) { return isset( $ids[$r['contentobject_id']] ); } ) );
        }

        public function classRows()
        {
            return $this->classes;
        }

        public function sectionRows()
        {
            return $this->sections;
        }

        public function languages()
        {
            return $this->languageList;
        }

        public function roleAssignmentRows()
        {
            return $this->assignments;
        }

        public function nodeLimitationValues()
        {
            return $this->limitations;
        }

        public function attributeBytes( array $objectVersions )
        {
            $out = array();
            foreach ( array_keys( $objectVersions ) as $id )
            {
                $out[(int)$id] = $this->bytes[(int)$id] ?? 100;
            }

            return $out;
        }
    }
}

if ( !class_exists( 'ExpMcpDatasetExportFakeMeta', false ) )
{
    final class ExpMcpDatasetExportFakeMeta implements expMcpDatasetMetaSource
    {
        /** @var array[] rows of urlWildcards(): id, source_url, destination_url, type */
        public array $wildcards = array();

        /** @var array[] rows of urlAliases(): node_id, path, language, always_available, alias_redirects */
        public array $aliases = array();

        /** @var array<int, string> node id => path_identification_string */
        public array $paths = array();

        /** @var array<int, array> class id => attribute rows that replace the generated ones */
        public array $attributeRows = array();

        public function __construct( private ExpMcpDatasetExportFakeSource $source )
        {
        }

        public function classIds()
        {
            return array_keys( $this->source->classes );
        }

        public function classDefinition( $classId )
        {
            $class = $this->source->classes[(int)$classId];
            if ( isset( $this->attributeRows[(int)$classId] ) )
            {
                return expMcpDatasetClassCodec::fromRows(
                    array( 'id' => $class['id'], 'identifier' => $class['identifier'], 'remote_id' => $class['remote_id'], 'is_container' => $class['is_container'] ),
                    $this->attributeRows[(int)$classId], array( array( 'id' => 1, 'name' => 'Content' ) ),
                    array_column( $this->attributeRows[(int)$classId], 'serialized', 'id' )
                );
            }
            $attributes = array();
            foreach ( $class['datatypes'] as $i => $datatype )
            {
                $attributes[] = array(
                    'id' => (int)$classId * 100 + $i, 'identifier' => $i === 0 ? 'name' : 'field' . $i, 'data_type_string' => $datatype,
                    'placement' => $i + 1, 'serialized_name_list' => 'a:0:{}',
                );
            }

            return expMcpDatasetClassCodec::fromRows(
                array( 'id' => $class['id'], 'identifier' => $class['identifier'], 'remote_id' => $class['remote_id'], 'is_container' => $class['is_container'] ),
                $attributes, array( array( 'id' => 1, 'name' => 'Content' ) )
            );
        }

        public function classKeys()
        {
            $out = array();
            foreach ( $this->source->classes as $id => $class )
            {
                $out[$id] = array( 'identifier' => $class['identifier'], 'remote_id' => $class['remote_id'] );
            }

            return $out;
        }

        public function placeholderClass()
        {
            foreach ( $this->source->classes as $class )
            {
                if ( $class['is_container'] && in_array( 'ezstring', $class['datatypes'], true ) )
                {
                    return array( 'id' => $class['id'], 'identifier' => $class['identifier'], 'remote_id' => $class['remote_id'], 'attribute' => 'name', 'datatype' => 'ezstring' );
                }
            }

            return null;
        }

        public function sections()
        {
            return array_values( $this->source->sections );
        }

        public function sectionIdentifiers()
        {
            return array_map( function ( $s ) { return $s['identifier']; }, $this->source->sections );
        }

        public function languages( array $locales )
        {
            $out = array();
            foreach ( $this->source->languageList as $id => $locale )
            {
                if ( $locales === array() || in_array( $locale, $locales, true ) )
                {
                    $out[] = array( 'id' => $id, 'locale' => $locale, 'name' => $locale, 'disabled' => 0 );
                }
            }

            return $out;
        }

        public function states()
        {
            return array( array( 'id' => 2, 'identifier' => 'ez_lock', 'states' => array( array( 'id' => 1, 'identifier' => 'not_locked' ) ) ) );
        }

        public function stateIdentifiers()
        {
            return array( 1 => 'ez_lock/not_locked' );
        }

        public function roles()
        {
            $assignments = array();
            foreach ( $this->source->assignments as $row )
            {
                $assignments[] = array( 'id' => (int)$row['id'], 'contentobject_id' => (int)$row['contentobject_id'], 'limit_identifier' => (string)$row['limit_identifier'], 'limit_value' => (string)$row['limit_value'] );
            }

            return array( array( 'id' => 1, 'name' => 'Reader', 'policies' => array(), 'assignments' => $assignments ) );
        }

        public function urlWildcards()
        {
            return $this->wildcards;
        }

        public function urlAliases( array $nodeIds )
        {
            $wanted = array_flip( array_map( 'intval', $nodeIds ) );

            return array_values( array_filter( $this->aliases, function ( $a ) use ( $wanted ) { return isset( $wanted[(int)$a['node_id']] ); } ) );
        }

        public function nodePaths( array $nodeIds )
        {
            $out = array();
            foreach ( $nodeIds as $id )
            {
                if ( isset( $this->paths[(int)$id] ) )
                {
                    $out[(int)$id] = $this->paths[(int)$id];
                }
            }

            return $out;
        }

        public function datatypeOrigins( array $datatypes )
        {
            return array_fill_keys( $datatypes, 'kernel' );
        }

        public function siteInfo()
        {
            return array( 'host' => 'localhost', 'site_url' => 'localhost' );
        }
    }
}

if ( !function_exists( 'expMcpDatasetExportRules' ) )
{
    /**
     * A rule file from INI lines (sections and keys as in the real file).
     */
    function expMcpDatasetExportRules( string $body, string $name = 'test.ini.append.php' ): expMcpDatasetRuleFile
    {
        $rules = expMcpDatasetRuleFile::fromString( "<?php /* #?ini charset=\"utf-8\"?\n" . $body . "\n*/ ?>\n", '/nonexistent/' . $name );
        $rules->assertValid();

        return $rules;
    }

    /** A fresh temporary directory. */
    function expMcpDatasetExportTempDir( string $prefix ): string
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex( random_bytes( 6 ) );
        mkdir( $dir, 0750, true );

        return $dir;
    }

    function expMcpDatasetExportRemoveDir( string $dir ): void
    {
        if ( !is_dir( $dir ) )
        {
            return;
        }
        $items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $items as $item )
        {
            $item->isDir() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
        }
        @rmdir( $dir );
    }
}
