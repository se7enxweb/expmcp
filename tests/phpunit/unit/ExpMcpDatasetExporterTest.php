<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/support/DatasetStubsExport.php';
require_once dirname( __DIR__ ) . '/support/DatasetStubsImportCore.php';

/**
 * The export run over an in-memory source: phases, dry run, the
 * hard limits, the leak scan gate, time slices, one audit line per run, a
 * package that the import side opens and preflights - and what must never
 * leave the source: the run secret, remote ids that are not kernel-made,
 * URL alias paths, real dates, the detail of an error.
 */
final class ExpMcpDatasetExporterTest extends TestCase
{
    private string $dir;

    private ExpMcpDatasetExportLogger $log;

    /** @var array<int, callable[]> extra values per object id (identifier => maker), read by reader() */
    private array $values = array();

    protected function setUp(): void
    {
        $this->dir = expMcpDatasetExportTempDir( 'exporter' );
        $this->log = new ExpMcpDatasetExportLogger();
        $this->values = array();
    }

    protected function tearDown(): void
    {
        expMcpDatasetExportRemoveDir( $this->dir );
    }

    private static function source(): ExpMcpDatasetExportFakeSource
    {
        $s = new ExpMcpDatasetExportFakeSource();
        $s->klass( 1, 'folder' )->klass( 2, 'article', false, array( 'ezstring' ) )->klass( 3, 'user_group' );
        $s->object( 1, 1, 2, 1 )->object( 10, 1, 60, 2 )->object( 11, 2, 61, 60 )->object( 12, 2, 62, 60 )->object( 4, 3, 5, 1 );
        $s->relation( 11, 12 );
        $s->assignments = array( array( 'id' => 1, 'contentobject_id' => 4, 'role_id' => 1, 'limit_identifier' => 'Subtree', 'limit_value' => '/1/2/' ) );

        return $s;
    }

    /**
     * The object reader the tests use instead of the kernel: one ezstring
     * value per object plus $this->values[$objectId], through the real
     * anonymizer.
     */
    private function reader( ExpMcpDatasetExportFakeSource $source ): callable
    {
        return function ( $objectId, array $selected, array $nodes, array $nodeRemoteIds, expMcpDatasetSerializer $serializer ) use ( $source )
        {
            $row = $source->objects[$objectId];
            $class = $source->classes[$row['contentclass_id']]['identifier'];
            $identity = array( 'class' => $class, 'object_id' => $objectId, 'language' => 'eng-GB', 'node_ids' => array_column( $nodes, 'node_id' ) );
            $attributes = array( 'name' => $serializer->processValue( new expMcpDatasetValue( 'ezstring',
                '<ezobject:attribute xmlns:ezobject="http://ez.no/object/" xmlns:ezremote="http://ez.no/ezobject" ezremote:identifier="name" type="ezstring"><text>Name of object ' . $objectId . '</text></ezobject:attribute>',
                'Name of object ' . $objectId, $identity + array( 'attribute' => 'name' ) ) ) );
            foreach ( $this->values[$objectId] ?? array() as $identifier => $make )
            {
                $attributes[$identifier] = $serializer->processValue( $make( $identity + array( 'attribute' => $identifier ) ) );
            }

            return $serializer->buildDocument(
                array( 'id' => $objectId, 'remote_id' => $row['remote_id'], 'class_id' => $row['contentclass_id'], 'section_id' => $row['section_id'],
                       'published' => $row['published'], 'modified' => $row['modified'], 'language_mask' => $row['language_mask'],
                       'initial_language' => 'eng-GB', 'languages' => array( 'eng-GB' ), 'states' => array( 1 ), 'origin' => $selected['origin'] ),
                $nodes, array( 'eng-GB' => $attributes ), $nodeRemoteIds
            );
        };
    }

    private function exporter( expMcpDatasetRuleFile $rules, array $options = array(), ?ExpMcpDatasetExportFakeSource $source = null, ?ExpMcpDatasetExportFakeMeta $meta = null ): expMcpDatasetExporter
    {
        $source = $source ?? self::source();

        return new expMcpDatasetExporter( $rules, $options + array(
            'base_dir' => $this->dir . '/runs', 'out_dir' => $this->dir . '/packages', 'entry' => 'cli', 'actor' => 'tester',
            'source' => $source, 'meta' => $meta ?? new ExpMcpDatasetExportFakeMeta( $source ), 'object_reader' => $this->reader( $source ),
            'audit' => new expMcpDatasetAudit( $this->log ),
        ) );
    }

    private function auditLines(): array
    {
        return array_values( array_filter( $this->log->records, function ( $r ) { return $r['message'] === 'AUDIT dataset.export'; } ) );
    }

    private static function rules( string $extra = '', string $dataset = "Seed=7\n" ): expMcpDatasetRuleFile
    {
        return expMcpDatasetExportRules( "[Dataset]\nName=unit\n" . $dataset . "Languages[]=eng-GB\n[Seeds]\nNodeID[]=61\n" . $extra );
    }

    /** Runs to the end in slices of budget 0. */
    private function runSliced( expMcpDatasetRuleFile $rules, array $options = array(), ?ExpMcpDatasetExportFakeSource $source = null ): array
    {
        $result = $this->exporter( $rules, $options, $source )->run( null, 0.0 );
        for ( $i = 0; $i < 200 && !$result['done']; $i++ )
        {
            $result = $this->exporter( $rules, $options, $source )->run( $result['run_id'], 0.0 );
        }

        return $result;
    }

    /** Runs slice by slice until the run stands at $phase. */
    private function runUntil( expMcpDatasetRuleFile $rules, string $phase ): array
    {
        $result = $this->exporter( $rules )->run( null, 0.0 );
        for ( $i = 0; $i < 50 && $result['phase'] !== $phase; $i++ )
        {
            $result = $this->exporter( $rules )->run( $result['run_id'], 0.0 );
        }
        $this->assertSame( $phase, $result['phase'] );

        return $result;
    }

    /** Every entry of a package, concatenated. */
    private static function packageText( string $zip ): string
    {
        $archive = new ZipArchive();
        self::assertTrue( $archive->open( $zip ) );
        $text = '';
        for ( $i = 0; $i < $archive->numFiles; $i++ )
        {
            $text .= $archive->getNameIndex( $i ) . "\n" . $archive->getFromIndex( $i ) . "\n";
        }
        $archive->close();

        return $text;
    }

    private static function email( string $address ): callable
    {
        return static function ( array $identity ) use ( $address ) {
            return new expMcpDatasetValue( 'ezemail', '<ezobject:attribute xmlns:ezobject="http://ez.no/object/" xmlns:ezremote="http://ez.no/ezobject" ezremote:identifier="mail" type="ezemail"><email>' . $address . '</email></ezobject:attribute>',
                $address, $identity );
        };
    }

    private static function date( int $stamp ): callable
    {
        return static function ( array $identity ) use ( $stamp ) {
            return new expMcpDatasetValue( 'ezdate', '<ezobject:attribute xmlns:ezobject="http://ez.no/object/" xmlns:ezremote="http://ez.no/ezobject" ezremote:identifier="day" type="ezdate"><date>' . gmdate( 'D, d M Y H:i:s', $stamp ) . ' GMT</date></ezobject:attribute>',
                (string)$stamp, $identity );
        };
    }

    // ----- the run -----

    public function testIncludeAllClassesLeavesClassesWithDeniedDatatypesOut(): void
    {
        $source = self::source();
        $source->klass( 4, 'user', false, array( 'ezstring', 'ezuser' ) )->klass( 5, 'settings', true, array( 'ezstring', 'ezinisetting' ) );
        $result = $this->exporter( self::rules( "[Samples]\nSamplesPerClass[*]=0\n", "Seed=7\nIncludeAllClasses=true\n" ), array(), $source )->run();

        $this->assertSame( 'ok', $result['result'], (string)$result['error'] );
        $reader = expMcpDatasetPackageReader::open( $result['package']['path'], $this->dir . '/extract' );
        foreach ( array( 1, 2, 3 ) as $classId )
        {
            $this->assertTrue( $reader->has( 'classes/' . $classId . '.json' ), 'class ' . $classId );
        }
        $this->assertFalse( $reader->has( 'classes/4.json' ), 'user class' );
        $this->assertFalse( $reader->has( 'classes/5.json' ), 'class with ezinisetting' );
        $codes = array_column( $reader->readJson( 'report.json' )['warnings'], 'code' );
        $this->assertContains( 'class-excluded-denied-datatype', $codes );
    }

    public function testFullRunWritesAPackageTheImportSideAccepts(): void
    {
        $result = $this->exporter( self::rules() )->run();

        $this->assertTrue( $result['done'] );
        $this->assertSame( 'ok', $result['result'], (string)$result['error'] );
        $this->assertFileExists( $result['package']['path'] );
        $this->assertStringStartsWith( $this->dir . '/packages/unit-', $result['package']['path'] );

        $reader = expMcpDatasetPackageReader::open( $result['package']['path'], $this->dir . '/extract' );
        $this->assertSame( array( 1, 4, 10, 11, 12 ), $reader->objectIds() );
        $manifest = $reader->manifest();
        $this->assertSame( 'test.ini.append.php', $manifest['rule_file']['name'] );
        $this->assertSame( 'preserve', $manifest['mode'] );
        $this->assertSame( array( 61 ), array_column( $manifest['seeds'], 'node_id' ) );
        $this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $manifest['source_host_hash'] );
        $this->assertStringNotContainsString( 'localhost', json_encode( $manifest ) );
        foreach ( array( 'classes/1.json', 'classes/2.json', 'classes/3.json', 'sections.json', 'languages.json', 'states.json', 'roles.json',
                         'nodes.json', 'nodes.jsonl', 'ini_refs.json', 'report.json', 'report.md' ) as $entry )
        {
            $this->assertTrue( $reader->has( $entry ), $entry );
        }
        // URL aliases and wildcards are off unless the rule file enables them.
        $this->assertFalse( $reader->has( 'wildcards.json' ) );
        $this->assertFalse( $reader->has( 'url_aliases.json' ) );
        $roles = $reader->readJson( 'roles.json' );
        $this->assertSame( expMcpDatasetContext::pseudonymRemoteId( '7', 'object', 'obj-4' ), $roles[0]['assignments'][0]['contentobject_remote_id'], 'assignment to a group of the dataset' );
        $object = $reader->object( 11 );
        $this->assertStringNotContainsString( 'Name of object', json_encode( $object ) );

        $probe = new expMcpDatasetImportFakeProbe();
        $probe->languageList = array( 2 => 'eng-GB' );
        $preflight = ( new expMcpDatasetPreflight( $probe ) )->check( $reader->inventory(), array( 'mode' => 'remap' ) );
        $this->assertTrue( $preflight['ok'], json_encode( $preflight['errors'] ) );

        $audit = $this->auditLines();
        $this->assertCount( 1, $audit );
        $this->assertSame( 'ok', $audit[0]['context']['result'] );
        $this->assertSame( $result['package']['sha256'], $audit[0]['context']['package_sha256'] );
        $this->assertSame( 'tester', $audit[0]['context']['account'] );
    }

    public function testDryRunCountsAndWritesNoPackage(): void
    {
        $result = $this->exporter( self::rules(), array( 'dry_run' => true ) )->run();

        $this->assertSame( 'dry-run', $result['result'] );
        $this->assertNull( $result['package'] );
        $this->assertSame( 5, $result['counts']['objects'] );
        $this->assertGreaterThan( 0, $result['bytes_estimate'] );
        $this->assertFileExists( $result['report']['json'] );
        $this->assertDirectoryDoesNotExist( $this->dir . '/packages' );
        $this->assertSame( 'dry-run', $this->auditLines()[0]['context']['result'] );
    }

    public function testMaxObjectsAbortsWithReportAndAudit(): void
    {
        $result = $this->exporter( expMcpDatasetExportRules( "[Dataset]\nMaxObjects=2\n[Seeds]\nNodeID[]=61\n" ) )->run();

        $this->assertSame( 'aborted', $result['result'] );
        $this->assertSame( 'max-objects', $result['aborted']['code'] );
        $this->assertNull( $result['package'] );
        $report = json_decode( (string)file_get_contents( $result['report']['json'] ), true );
        $this->assertContains( 'max-objects', array_column( $report['warnings'], 'code' ) );
        $this->assertSame( 'aborted', $this->auditLines()[0]['context']['result'] );
    }

    public function testLeakFindingStopsThePackageUnlessAllowedOnTheCommandLine(): void
    {
        $rules = self::rules( "[Table_example_people]\nMode=synthetic\nRow[]={\"mail\":\"jane.roe@company.test\"}\n" );
        $blocked = $this->exporter( $rules )->run();

        $this->assertSame( 'aborted', $blocked['result'], (string)$blocked['error'] );
        $this->assertNull( $blocked['package'] );
        $report = json_decode( (string)file_get_contents( $blocked['report']['json'] ), true );
        $this->assertSame( 'email', $report['leak_findings'][0]['kind'] );
        $this->assertStringStartsWith( 'tables/example_people.json', $report['leak_findings'][0]['location'] );
        $this->assertStringNotContainsString( 'jane.roe@company.test', json_encode( $report ) );

        $allowed = $this->exporter( $rules, array( 'allow_findings' => true ) )->run();
        $this->assertSame( 'ok', $allowed['result'] );
        $this->assertNotNull( $allowed['package'] );

        foreach ( array( 'admin', 'mcp' ) as $entry )
        {
            $refused = $this->exporter( $rules, array( 'allow_findings' => true, 'entry' => $entry ) )->run();
            $this->assertSame( 'aborted', $refused['result'], $entry . ' cannot override the leak scan' );
        }
    }

    public function testTheRuleFileDismissesASingleFalsePositive(): void
    {
        $table = "[Table_example_people]\nMode=synthetic\nRow[]={\"mail\":\"desk@company.test\"}\n";
        foreach ( array( "LeakAllow[]=desk@company.test\n", "LeakAllowEmailDomain[]=company.test\n", "LeakAllowLocation[]=tables/example_people.json\n" ) as $allow )
        {
            $result = $this->exporter( self::rules( $table . "[Anonymize]\n" . $allow ) )->run();
            $this->assertSame( 'ok', $result['result'], $allow );
            $report = json_decode( (string)file_get_contents( $result['report']['json'] ), true );
            if ( str_starts_with( $allow, 'LeakAllowEmailDomain' ) )
            {
                $this->assertSame( array(), $report['leak_findings'], 'an allowed domain is no finding' );
                continue;
            }
            $this->assertStringEndsWith( 'allowed?', $report['leak_findings'][0]['location'], 'listed as allowed' );
        }
    }

    public function testTimeSlicesResumeWithTheRunIdAndAuditOnce(): void
    {
        $first = $this->exporter( self::rules(), array( 'batch' => 1 ) )->run( null, 0.0 );
        $this->assertFalse( $first['done'] );
        $this->assertNull( $first['result'] );

        $result = $first;
        for ( $i = 0; $i < 50 && !$result['done']; $i++ )
        {
            $result = $this->exporter( self::rules(), array( 'batch' => 1 ) )->run( $first['run_id'], 0.0 );
        }
        $this->assertTrue( $result['done'] );
        $this->assertSame( 'ok', $result['result'] );
        $this->assertGreaterThan( 3, $i, 'several slices' );
        $this->assertCount( 1, $this->auditLines() );
        $reader = expMcpDatasetPackageReader::open( $result['package']['path'], $this->dir . '/extract' );
        $this->assertSame( array( 1, 4, 10, 11, 12 ), $reader->objectIds() );

        $again = $this->exporter( self::rules() )->run( $first['run_id'] );
        $this->assertSame( 'ok', $again['result'], 'a finished run answers its result' );
        $this->assertSame( 5, $again['progress']['objects_total'], 'from the selection summary' );
        $this->assertCount( 1, $this->auditLines() );
    }

    public function testAChangedRuleFileCannotContinueARun(): void
    {
        $first = $this->exporter( self::rules() )->run( null, 0.0 );

        $this->expectException( RuntimeException::class );
        $this->expectExceptionMessage( 'rule file changed' );
        $this->exporter( self::rules( "[Samples]\nRelationDepth=0\n" ) )->run( $first['run_id'] );
    }

    // ----- seed and pseudonyms -----

    public function testTheRunSecretNeverLeavesTheRunDirectory(): void
    {
        $rules = self::rules( '', '' );
        $first = $this->exporter( $rules )->run( null, 0.0 );
        $secretFile = $this->dir . '/runs/' . $first['run_id'] . '/secret.key';
        $this->assertFileExists( $secretFile );
        $this->assertSame( '0600', substr( sprintf( '%o', fileperms( $secretFile ) ), -4 ) );
        $secret = trim( (string)file_get_contents( $secretFile ) );
        $this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $secret );

        $result = $first;
        for ( $i = 0; $i < 50 && !$result['done']; $i++ )
        {
            $result = $this->exporter( $rules )->run( $first['run_id'], 0.0 );
        }
        $this->assertSame( 'ok', $result['result'], (string)$result['error'] );

        $package = self::packageText( $result['package']['path'] );
        $everything = $package . json_encode( $this->log->records ) . file_get_contents( $result['report']['json'] )
            . file_get_contents( $this->dir . '/runs/' . $first['run_id'] . '/state.json' );
        $this->assertStringNotContainsString( $secret, $everything );
        $this->assertStringNotContainsString( substr( $secret, 0, 16 ), $everything );
        $this->assertFileDoesNotExist( $secretFile, 'removed when the run ends' );

        // The pseudonyms are keyed with the secret, not with the public checksum.
        $this->assertStringContainsString( expMcpDatasetContext::pseudonymRemoteId( $secret, 'object', 'obj-11' ), $package );
        $this->assertStringNotContainsString( expMcpDatasetContext::pseudonymRemoteId( $rules->checksum(), 'object', 'obj-11' ), $package );
        $report = json_decode( (string)file_get_contents( $result['report']['json'] ), true );
        $this->assertStringStartsWith( 'per-run secret', $report['meta']['seed'] );
        $this->assertNotContains( 'reproducible-seed', array_column( $report['warnings'], 'code' ) );
    }

    public function testAnExplicitSeedIsReportedAsReproducible(): void
    {
        $result = $this->runSliced( self::rules() );
        $report = json_decode( (string)file_get_contents( $result['report']['json'] ), true );

        $this->assertStringContainsString( 'reproducible', $report['meta']['seed'] );
        $this->assertCount( 1, array_keys( array_column( $report['warnings'], 'code' ), 'reproducible-seed' ), 'once, however many slices' );
        $this->assertFileDoesNotExist( $this->dir . '/runs/' . $result['run_id'] . '/secret.key', 'no secret with an explicit seed' );
    }

    public function testRemoteIdsThatAreNotKernelMadeArePseudonymizedConsistently(): void
    {
        $hex = str_repeat( 'ab12', 8 );
        $source = self::source();
        $source->objects[12]['remote_id'] = $hex;
        $result = $this->exporter( self::rules(), array(), $source )->run();
        $this->assertSame( 'ok', $result['result'], (string)$result['error'] );

        $text = self::packageText( $result['package']['path'] );
        foreach ( array( 'obj-', 'node-', 'class-' ) as $prefix )
        {
            $this->assertStringNotContainsString( '"' . $prefix, $text, $prefix );
        }
        $this->assertStringContainsString( '"' . $hex . '"', $text, 'a kernel-made remote id is copied' );

        $reader = expMcpDatasetPackageReader::open( $result['package']['path'], $this->dir . '/extract' );
        $object = $reader->object( 11 );
        $objectId = expMcpDatasetContext::pseudonymRemoteId( '7', 'object', 'obj-11' );
        $nodeId = expMcpDatasetContext::pseudonymRemoteId( '7', 'node', 'node-61' );
        $this->assertSame( $objectId, $object['remote_id'] );
        $this->assertSame( $nodeId, $object['nodes'][0]['remote_id'] );
        $this->assertSame( expMcpDatasetContext::pseudonymRemoteId( '7', 'node', 'node-60' ), $object['nodes'][0]['parent_remote_id'] );
        $this->assertSame( expMcpDatasetContext::pseudonymRemoteId( '7', 'class', 'class-article' ), $object['class_remote_id'] );
        $this->assertSame( $object['class_remote_id'], $reader->readJson( 'classes/2.json' )['remote_id'] );
        $nodes = array();
        foreach ( file( $reader->path( 'nodes.jsonl' ), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line )
        {
            $node = json_decode( $line, true );
            $nodes[$node['node_id']] = $node;
        }
        $this->assertSame( $nodeId, $nodes[61]['remote_id'] );
        $this->assertSame( $objectId, $nodes[61]['contentobject_remote_id'] );
        $this->assertSame( $hex, $nodes[62]['contentobject_remote_id'] );
        $this->assertSame( $hex, $reader->object( 12 )['remote_id'] );
    }

    public function testDatesMoveByOneOffsetPerRun(): void
    {
        $day = 1767607200;
        foreach ( array( 1, 10, 11, 12 ) as $id )
        {
            $this->values[$id] = array( 'day' => self::date( $day + $id * 86400 ) );
        }
        $result = $this->exporter( self::rules( '', "Seed=7\nShiftDates=random\n" ) )->run();
        $this->assertSame( 'ok', $result['result'], (string)$result['error'] );
        $reader = expMcpDatasetPackageReader::open( $result['package']['path'], $this->dir . '/extract' );

        $offsets = array();
        foreach ( array( 1, 10, 11, 12 ) as $id )
        {
            $object = $reader->object( $id );
            $value = $object['attributes']['eng-GB']['day'];
            $offsets[] = (int)$value['string'] - ( $day + $id * 86400 );
            $offsets[] = $object['published'] - ( 1000 + $id );
            $doc = new DOMDocument();
            $doc->loadXML( $value['serialized'] );
            $offsets[] = strtotime( $doc->getElementsByTagName( 'date' )->item( 0 )->textContent ) - ( $day + $id * 86400 );
        }
        $this->assertCount( 1, array_unique( $offsets ), 'one offset for every date of the run' );
        $this->assertNotSame( 0, $offsets[0] );
        $this->assertSame( 0, $offsets[0] % 86400 );
        $this->assertLessThanOrEqual( 365 * 86400, abs( $offsets[0] ) );
        $report = json_decode( (string)file_get_contents( $result['report']['json'] ), true );
        $this->assertSame( 'random per run (not recorded)', $report['meta']['date_shift'] );

        $this->values = array( 11 => array( 'day' => self::date( $day ) ) );
        $kept = $this->exporter( self::rules( '', "Seed=7\nShiftDates=0d\n" ) )->run();
        $object = expMcpDatasetPackageReader::open( $kept['package']['path'], $this->dir . '/extract2' )->object( 11 );
        $this->assertSame( (string)$day, $object['attributes']['eng-GB']['day']['string'] );
        $this->assertSame( 1011, $object['published'] );
    }

    public function testNumberingDoesNotDependOnTheSlicing(): void
    {
        $mails = array( 1 => 'a@one.test', 4 => 'b@one.test', 10 => 'a@one.test', 11 => 'c@one.test', 12 => 'b@one.test' );
        foreach ( $mails as $id => $mail )
        {
            $this->values[$id] = array( 'mail' => self::email( $mail ) );
        }
        $whole = $this->exporter( self::rules() )->run();
        $sliced = $this->runSliced( self::rules(), array( 'batch' => 1 ) );
        $this->assertSame( 'ok', $sliced['result'], (string)$sliced['error'] );

        $a = expMcpDatasetPackageReader::open( $whole['package']['path'], $this->dir . '/a' );
        $b = expMcpDatasetPackageReader::open( $sliced['package']['path'], $this->dir . '/b' );
        foreach ( array_keys( $mails ) as $id )
        {
            $this->assertSame( $a->object( $id )['attributes'], $b->object( $id )['attributes'], 'object ' . $id );
        }
        $mail = static function ( $reader, $id ) { return $reader->object( $id )['attributes']['eng-GB']['mail']['string']; };
        $this->assertSame( $mail( $b, 1 ), $mail( $b, 10 ), 'the same address, the same placeholder' );
        $this->assertSame( $mail( $b, 4 ), $mail( $b, 12 ) );
        $this->assertNotSame( $mail( $b, 1 ), $mail( $b, 11 ) );
        $this->assertStringNotContainsString( 'one.test', self::packageText( $sliced['package']['path'] ) );
    }

    // ----- URL aliases and wildcards -----

    public function testUrlAliasesAndWildcardsAreFilteredAndEverySegmentReplaced(): void
    {
        $source = self::source();
        $meta = new ExpMcpDatasetExportFakeMeta( $source );
        $meta->paths = array( 2 => '', 60 => 'company', 61 => 'company/staff-mustermann', 62 => 'company/other', 5 => 'groups' );
        $meta->aliases = array(
            array( 'node_id' => 61, 'path' => 'Company/Staff/Max-Mustermann', 'language' => 'eng-GB', 'always_available' => true, 'alias_redirects' => 1 ),
            array( 'node_id' => 999, 'path' => 'outside/quietplace-area', 'language' => 'eng-GB', 'always_available' => false, 'alias_redirects' => 1 ),
        );
        $meta->wildcards = array(
            array( 'id' => 1, 'source_url' => 'company/*', 'destination_url' => 'company/staff/{1}', 'type' => 1 ),
            array( 'id' => 2, 'source_url' => 'zonealpha-area/*', 'destination_url' => 'internal/{1}', 'type' => 1 ),
            array( 'id' => 3, 'source_url' => 'company/staff-mustermann', 'destination_url' => 'content/view/full/999', 'type' => 2 ),
            array( 'id' => 4, 'source_url' => 'company', 'destination_url' => 'https://www.real-company.test/promo?session=1', 'type' => 2 ),
            array( 'id' => 5, 'source_url' => '*', 'destination_url' => 'anything', 'type' => 1 ),
        );
        $rules = self::rules( "[Anonymize]\nUrlAliases=true\nWildcards=true\n" );
        $result = $this->exporter( $rules, array(), $source, $meta )->run();
        $this->assertSame( 'ok', $result['result'], (string)$result['error'] );

        $reader = expMcpDatasetPackageReader::open( $result['package']['path'], $this->dir . '/extract' );
        $aliases = $reader->readJson( 'url_aliases.json' );
        $wildcards = $reader->readJson( 'wildcards.json' );
        $this->assertCount( 1, $aliases, 'only aliases of dataset nodes' );
        $this->assertSame( 61, $aliases[0]['node_id'] );
        $this->assertSame( array( 1, 4 ), array_column( $wildcards, 'id' ), 'wildcards outside the dataset are dropped' );

        $text = self::packageText( $result['package']['path'] );
        foreach ( array( 'company', 'Company', 'staff', 'Staff', 'Mustermann', 'mustermann', 'zonealpha', 'quietplace', 'real-company', 'session' ) as $word )
        {
            $this->assertStringNotContainsString( $word, $text, $word );
        }
        $this->assertCount( 3, explode( '/', $aliases[0]['path'] ), 'the path keeps its depth' );
        $this->assertStringEndsWith( '/*', $wildcards[0]['source_url'] );
        $this->assertStringEndsWith( '/{1}', $wildcards[0]['destination_url'] );
        $segment = explode( '/', $aliases[0]['path'] )[0];
        $this->assertSame( $segment . '/*', $wildcards[0]['source_url'], 'one segment, one slug, in aliases and wildcards' );
        $this->assertSame( $segment, $wildcards[1]['source_url'] );
        $this->assertMatchesRegularExpression( '#^https://example\.invalid/link-\d+$#', $wildcards[1]['destination_url'] );
        $report = json_decode( (string)file_get_contents( $result['report']['json'] ), true );
        $this->assertSame( 3, $report['counts']['wildcards_dropped'] );
    }

    // ----- what stays on disk, errors -----

    public function testAnAbortedRunKeepsOnlyReportAndState(): void
    {
        $rules = self::rules( "[Table_example_people]\nMode=synthetic\nRow[]={\"mail\":\"jane.roe@company.test\"}\n", '' );
        $result = $this->exporter( $rules )->run();
        $this->assertSame( 'aborted', $result['result'] );

        $runDir = $this->dir . '/runs/' . $result['run_id'];
        foreach ( array( 'staging', 'selection.json', 'meta.json', 'ini_refs.json', 'sequences.json', 'scan-state.json', 'secret.key' ) as $gone )
        {
            $this->assertFileDoesNotExist( $runDir . '/' . $gone, $gone );
        }
        foreach ( array( 'state.json', 'report.json', 'report.md', 'result.json', 'selection-summary.json' ) as $kept )
        {
            $this->assertFileExists( $runDir . '/' . $kept, $kept );
        }
        $this->assertSame( 5, $result['counts']['objects'] );
        $this->assertStringNotContainsString( 'obj-', (string)file_get_contents( $runDir . '/selection-summary.json' ) );
    }

    public function testTheDetailOfAFailureStaysInTheRunsErrorLog(): void
    {
        $source = self::source();
        $exporter = new expMcpDatasetExporter( self::rules(), array(
            'base_dir' => $this->dir . '/runs', 'out_dir' => $this->dir . '/packages', 'source' => $source,
            'meta' => new ExpMcpDatasetExportFakeMeta( $source ), 'audit' => new expMcpDatasetAudit( $this->log ),
            'object_reader' => static function () { throw new RuntimeException( 'Max Mustermann, Hauptstrasse 5' ); },
        ) );
        $result = $exporter->run();

        $this->assertSame( 'failed', $result['result'] );
        $this->assertStringContainsString( 'RuntimeException', (string)$result['error'] );
        $runDir = $this->dir . '/runs/' . $result['run_id'];
        foreach ( array( json_encode( $result ), (string)file_get_contents( $runDir . '/result.json' ), (string)file_get_contents( $runDir . '/report.json' ), json_encode( $this->log->records ) ) as $public )
        {
            $this->assertStringNotContainsString( 'Mustermann', $public );
        }
        $this->assertStringContainsString( 'Mustermann', (string)file_get_contents( $runDir . '/error.log' ) );
        $this->assertSame( '0600', substr( sprintf( '%o', fileperms( $runDir . '/error.log' ) ), -4 ) );
        $info = expMcpDatasetTool::exportRunInfo( $this->dir . '/runs', $result['run_id'], $this->dir . '/packages' );
        $this->assertStringNotContainsString( 'Mustermann', (string)$info['error'] );
    }

    public function testAProcessThatDiesInAPhaseStillEndsAndAuditsItsRun(): void
    {
        $exporter = $this->exporter( self::rules( '', '' ) );
        $first = $exporter->run( null, 0.0 );
        $this->assertFalse( $first['done'] );
        $this->assertCount( 0, $this->auditLines() );

        // As if the process ended while the next phase was running.
        $inPhase = new ReflectionProperty( expMcpDatasetExporter::class, 'inPhase' );
        $inPhase->setValue( $exporter, true );
        $exporter->onShutdown();

        $audit = $this->auditLines();
        $this->assertCount( 1, $audit );
        $this->assertSame( 'aborted', $audit[0]['context']['result'] );
        $runDir = $this->dir . '/runs/' . $first['run_id'];
        $this->assertSame( 'aborted', json_decode( (string)file_get_contents( $runDir . '/result.json' ), true )['result'] );
        $this->assertFileDoesNotExist( $runDir . '/secret.key' );

        // A slice that returned normally is left alone.
        $other = $this->exporter( self::rules() );
        $paused = $other->run( null, 0.0 );
        $other->onShutdown();
        $this->assertFalse( expMcpDatasetRun::open( $this->dir . '/runs', $paused['run_id'] )->isDone() );
    }

    // ----- zip, limits -----

    public function testZipAdoptsAFinishedPackageAndReplacesAHalfOne(): void
    {
        $rules = self::rules();
        $runId = $this->runUntil( $rules, 'zip' )['run_id'];
        $zipPath = $this->dir . '/packages/unit-' . $runId . '.zip';

        // An earlier attempt finished the package but died before the bookkeeping.
        $writer = new expMcpDatasetPackageWriter( $this->dir . '/runs/' . $runId . '/staging' );
        $built = $writer->build( $zipPath, array( 'mode' => 'preserve' ) );
        file_put_contents( $zipPath . '.part', 'stale' );
        $result = $this->exporter( $rules )->run( $runId );
        $this->assertSame( 'ok', $result['result'], (string)$result['error'] );
        $this->assertSame( $built['sha256'], $result['package']['sha256'], 'the finished package was adopted' );

        // Something else under the final name is replaced.
        $runId = $this->runUntil( $rules, 'zip' )['run_id'];
        $zipPath = $this->dir . '/packages/unit-' . $runId . '.zip';
        file_put_contents( $zipPath, 'half a package' );
        file_put_contents( $zipPath . '.part', 'stale' );
        $result = $this->exporter( $rules )->run( $runId );
        $this->assertSame( 'ok', $result['result'], (string)$result['error'] );
        $this->assertNotSame( 'half a package', file_get_contents( $zipPath ) );
        expMcpDatasetPackageReader::open( $zipPath, $this->dir . '/extract' );
        $this->assertFileDoesNotExist( $zipPath . '.part' );
        $this->assertFileExists( $this->dir . '/packages/.htaccess', 'the package directory is protected' );
        $this->assertFileExists( $this->dir . '/runs/.htaccess', 'the run directory is protected' );
    }

    public function testMaxBytesIsCheckedInTheTablesPhase(): void
    {
        $big = str_repeat( 'lorem ipsum ', 12000 );
        $rules = self::rules( "[Table_example_texts]\nMode=synthetic\nRow[]={\"text\":\"" . $big . "\"}\n", "Seed=7\nMaxBytes=100K\n" );
        $result = $this->exporter( $rules )->run();

        $this->assertSame( 'aborted', $result['result'] );
        $report = json_decode( (string)file_get_contents( $result['report']['json'] ), true );
        $maxBytes = array_values( array_filter( $report['warnings'], static function ( $w ) { return $w['code'] === 'max-bytes'; } ) );
        $this->assertSame( 'tables', $maxBytes[0]['context']['phase'] );
    }

    public function testTooLittleDiskSpaceStopsBeforeStaging(): void
    {
        $result = $this->exporter( self::rules(), array( 'free_space' => static function () { return 1024; } ) )->run();

        $this->assertSame( 'aborted', $result['result'] );
        $report = json_decode( (string)file_get_contents( $result['report']['json'] ), true );
        $this->assertContains( 'disk-space', array_column( $report['warnings'], 'code' ) );
        $this->assertDirectoryDoesNotExist( $this->dir . '/runs/' . $result['run_id'] . '/staging/objects' );
    }

    public function testSiteAccessesOfTheSeedsMustUseTheSameDatabase(): void
    {
        $rules = self::rules( "IniKey[]=content.ini/NodeSettings/RootNode\nSiteAccessList[]=same\nSiteAccessList[]=other\n" );
        $databaseOf = static function ( $siteAccess ) { return $siteAccess === 'other' ? 'mysql|db2' : 'mysql|db1'; };
        $result = $this->exporter( $rules, array( 'database_of' => $databaseOf ) )->run();

        $this->assertSame( 'aborted', $result['result'] );
        $report = json_decode( (string)file_get_contents( $result['report']['json'] ), true );
        $warning = array_values( array_filter( $report['warnings'], static function ( $w ) { return $w['code'] === 'siteaccess-database'; } ) );
        $this->assertSame( 'other', $warning[0]['context']['siteaccess'] );
    }

    public function testTheScanIsSlicedAndKeepsItsFindings(): void
    {
        $rules = self::rules( "[Table_example_people]\nMode=synthetic\nRow[]={\"mail\":\"jane.roe@company.test\"}\n" );
        $result = $this->runSliced( $rules );

        $this->assertSame( 'aborted', $result['result'] );
        $report = json_decode( (string)file_get_contents( $result['report']['json'] ), true );
        $this->assertContains( 'leak-findings', array_column( $report['warnings'], 'code' ) );
        $this->assertCount( 1, $report['leak_findings'] );
    }

    // ----- tables -----

    public function testCopiedTableIsWhitelistedKeyedAndReplaced(): void
    {
        $db = new class
        {
            public array $queries = array();

            public function databaseName()
            {
                return 'mysql';
            }

            public function arrayQuery( $sql, $params = array() )
            {
                $this->queries[] = $sql;
                $rows = array( array( 'id' => '1', 'name' => 'Jane Roe', 'secret' => 'x' ), array( 'id' => '2', 'name' => 'John Doe', 'secret' => 'y' ) );
                if ( str_starts_with( $sql, 'SELECT COUNT(*)' ) )
                {
                    return array( array( 'c' => count( $rows ) ) );
                }

                return array_map( function ( $r ) { return array( 'id' => $r['id'], 'name' => $r['name'] ); }, array_slice( $rows, (int)( $params['offset'] ?? 0 ) ) );
            }
        };
        $rules = self::rules( "[Table_example_people]\nMode=copy\nColumn[]=id\nColumn[]=name\nKey[]=id\nReplace[name]=words\nIdColumn[id]=user\n" );
        $result = $this->exporter( $rules, array( 'db' => $db, 'column_lookup' => function ( $t ) { return array( 'id', 'name', 'secret' ); } ) )->run();

        $this->assertSame( 'ok', $result['result'], (string)$result['error'] );
        $reader = expMcpDatasetPackageReader::open( $result['package']['path'], $this->dir . '/extract' );
        $table = $reader->readJson( 'tables/example_people.json' );
        $this->assertSame( array( 'id', 'name' ), $table['columns'] );
        $this->assertSame( array( 'id' ), $table['key'] );
        $this->assertSame( array( 'id' => 'user' ), $table['id_column'] );
        $this->assertCount( 2, $table['rows'] );
        $this->assertStringNotContainsString( 'Roe', json_encode( $table ) );
        $this->assertSame( '1', $table['rows'][0]['id'] );
        $this->assertContains( 'SELECT id, name FROM example_people ORDER BY id', $db->queries );
    }

    public function testATableRuleThatCannotBeAppliedAbortsTheRun(): void
    {
        $rules = self::rules( "[Table_example_people]\nMode=copy\nColumn[]=id\n" );
        $result = $this->exporter( $rules, array( 'db' => new stdClass(), 'column_lookup' => function ( $t ) { return null; } ) )->run();

        $this->assertSame( 'aborted', $result['result'] );
        $report = json_decode( (string)file_get_contents( $result['report']['json'] ), true );
        $this->assertContains( 'table-failed', array_column( $report['warnings'], 'code' ) );
    }
}
