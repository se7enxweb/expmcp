<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/classes/dataset/expmcpdatasetidallocator.php';
require_once dirname(__DIR__, 3) . '/classes/dataset/expmcpdatasetimportcontext.php';

/**
 * Id decisions and sequence correction of a dataset import.
 */
final class ExpMcpDatasetIdAllocatorTest extends TestCase
{
    public function testPreserveKeepsIdsRemapLetsTheKernelAllocate(): void
    {
        self::assertSame(500, (new expMcpDatasetIdAllocator('preserve'))->targetId('object', '500'));
        self::assertNull((new expMcpDatasetIdAllocator('remap'))->targetId('object', 500));
    }

    public function testPreserveRejectsInvalidIds(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new expMcpDatasetIdAllocator('preserve'))->targetId('node', 0);
    }

    public function testUnknownModeAndKind(): void
    {
        try {
            new expMcpDatasetIdAllocator('merge');
            self::fail('mode accepted');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('merge', $e->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        (new expMcpDatasetIdAllocator('remap'))->targetId('widget', 1);
    }

    public function testRecordAndLookup(): void
    {
        $allocator = new expMcpDatasetIdAllocator('remap');
        $allocator->record('object', 500, 61, 'remote-500');
        $allocator->record('node', 600, 70);

        self::assertSame(61, $allocator->newId('object', 500));
        self::assertSame(61, $allocator->idForRemoteId('object', 'remote-500'));
        self::assertNull($allocator->newId('object', 501));
        self::assertNull($allocator->idForRemoteId('node', 'nope'));
        self::assertSame(['object' => [500 => 61], 'node' => [600 => 70]], $allocator->mapping());
    }

    public function testPreserveRefusesAShiftedId(): void
    {
        $this->expectException(RuntimeException::class);
        (new expMcpDatasetIdAllocator('preserve'))->record('object', 500, 501);
    }

    public function testConflictingRecordIsRefused(): void
    {
        $allocator = new expMcpDatasetIdAllocator('remap');
        $allocator->record('class', 40, 70);
        $allocator->record('class', 40, 70); // idempotent
        $this->expectException(RuntimeException::class);
        $allocator->record('class', 40, 71);
    }

    public function testTouchOnlyKnownTables(): void
    {
        $allocator = new expMcpDatasetIdAllocator('preserve');
        $allocator->touch('ezcontentobject');
        $allocator->touch('ezcontentobject');
        self::assertSame(['ezcontentobject'], $allocator->touchedTables());

        $this->expectException(InvalidArgumentException::class);
        $allocator->touch('ezcontentobject; DROP TABLE x');
    }

    public function testMysqlSetsAutoIncrementPastTheMaximum(): void
    {
        $db = new expMcpDatasetImportFakeDb('mysql', ['ezcontentobject' => 501, 'ezcontentobject_tree' => 602]);
        $allocator = new expMcpDatasetIdAllocator('preserve', $db);
        $allocator->touch('ezcontentobject');
        $allocator->touch('ezcontentobject_tree');

        $result = $allocator->correctSequences();

        self::assertSame([
            'ezcontentobject'      => ['max' => 501, 'next' => 502, 'action' => 'auto_increment'],
            'ezcontentobject_tree' => ['max' => 602, 'next' => 603, 'action' => 'auto_increment'],
        ], $result);
        self::assertContains('ALTER TABLE ezcontentobject AUTO_INCREMENT = 502', $db->queries);
        self::assertContains('SELECT MAX(node_id) AS max_id FROM ezcontentobject_tree', $db->queries);
        self::assertContains('ALTER TABLE ezcontentobject_tree AUTO_INCREMENT = 603', $db->queries);
        self::assertSame([], $allocator->touchedTables(), 'touched tables are cleared after correction');
    }

    public function testMysqlNeverLowersAHigherCounter(): void
    {
        // Rows deleted at the top of the table leave the counter above
        // max+1; setting it back would hand out those ids again.
        $db = new expMcpDatasetImportFakeDb('mysql', ['ezsection' => 50]);
        $db->autoIncrement = ['ezsection' => 80];

        $result = (new expMcpDatasetIdAllocator('preserve', $db))->correctSequences(['ezsection']);

        self::assertSame(['ezsection' => ['max' => 50, 'next' => 80, 'action' => 'kept']], $result);
        self::assertSame([], preg_grep('/^ALTER TABLE/', $db->queries));
    }

    public function testMysqlEmptyTableStartsAtOne(): void
    {
        $db = new expMcpDatasetImportFakeDb('mysql');
        $result = (new expMcpDatasetIdAllocator('preserve', $db))->correctSequences(['ezrole']);
        self::assertSame(1, $result['ezrole']['next']);
    }

    public function testMysqlRefusesInsideATransaction(): void
    {
        $db = new expMcpDatasetImportFakeDb('mysql', ['ezcontentobject' => 3]);
        $db->transactions = 1;
        $allocator = new expMcpDatasetIdAllocator('preserve', $db);
        $allocator->touch('ezcontentobject');

        try {
            $allocator->correctSequences();
            self::fail('ALTER TABLE ran inside a transaction');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('implicitly', $e->getMessage());
        }
        self::assertSame([], $db->queries);
        self::assertSame(['ezcontentobject'], $allocator->touchedTables(), 'still pending after the refusal');
    }

    public function testPostgresSetsEachSequenceAndNeverLowersIt(): void
    {
        $db = new expMcpDatasetImportFakePostgresDb();
        $db->lastValue['ezsection_id_seq'] = 90; // ids above the maximum were handed out already
        $allocator = new expMcpDatasetIdAllocator('preserve', $db);
        $allocator->touch('ezcontentobject');
        $allocator->touch('ezsection');
        $result = $allocator->correctSequences();

        self::assertSame(0, $db->correctCalls, 'not the driver: it sets every sequence to max(id), which can lower one');
        self::assertSame('setval', $result['ezcontentobject']['action']);
        self::assertSame(8, $result['ezcontentobject']['next']);
        self::assertSame(91, $result['ezsection']['next'], 'a sequence above the maximum is kept');
        self::assertNotEmpty(preg_grep("/setval\\( 'ezcontentobject_id_seq', GREATEST/", $db->queries));
        foreach ($db->queries as $sql) {
            self::assertStringNotContainsString('ALTER', $sql);
        }
    }

    public function testNextKernelIdReadsTheCounter(): void
    {
        $db = new expMcpDatasetImportFakeDb('mysql', ['ezcontentobject' => 50]);
        $db->autoIncrement = ['ezcontentobject' => 120];
        $allocator = new expMcpDatasetIdAllocator('preserve', $db);
        self::assertSame(120, $allocator->nextKernelId('ezcontentobject'));
        self::assertContains('SET SESSION information_schema_stats_expiry = 0', $db->queries, 'MySQL 8 caches the counter otherwise');

        $maria = new expMcpDatasetImportFakeDb('mysql');
        $maria->version = '11.4.2-MariaDB';
        (new expMcpDatasetIdAllocator('preserve', $maria))->nextKernelId('ezcontentobject');
        self::assertNotContains('SET SESSION information_schema_stats_expiry = 0', $maria->queries);

        $pg = new expMcpDatasetImportFakePostgresDb();
        self::assertSame(1, (new expMcpDatasetIdAllocator('preserve', $pg))->nextKernelId('ezcontentobject'), 'a fresh sequence starts at its last_value');
        $pg->lastValue['ezcontentobject_id_seq'] = 40;
        self::assertSame(41, (new expMcpDatasetIdAllocator('preserve', $pg))->nextKernelId('ezcontentobject'));

        self::assertNull((new expMcpDatasetIdAllocator('preserve', new expMcpDatasetImportFakeDb('sqlite')))->nextKernelId('ezcontentobject'));
        $this->expectException(InvalidArgumentException::class);
        $allocator->nextKernelId('ezuser; DROP TABLE x');
    }

    public function testRestorePutsTheMapBack(): void
    {
        $allocator = new expMcpDatasetIdAllocator('remap');
        $allocator->record('state_group', 3, 30);
        $snapshot = $allocator->toArray();
        $allocator->record('state_group', 4, 40);
        $allocator->record('state', 9, 90, 'r9');
        $allocator->restore($snapshot);
        self::assertSame(['state_group' => [3 => 30]], $allocator->mapping());
        self::assertNull($allocator->idForRemoteId('state', 'r9'));
        $allocator->record('state_group', 4, 41); // no conflict with the rolled back mapping
        self::assertSame(41, $allocator->newId('state_group', 4));
    }

    public function testSqliteAndMongoNeedNothing(): void
    {
        foreach (['sqlite', 'mongo'] as $type) {
            $db = new expMcpDatasetImportFakeDb($type, ['ezcontentobject' => 9]);
            $allocator = new expMcpDatasetIdAllocator('preserve', $db);
            $allocator->touch('ezcontentobject');
            self::assertSame('none', $allocator->correctSequences()['ezcontentobject']['action']);
            self::assertSame([], $db->queries, $type);
        }
    }

    public function testUnknownDatabaseAndMissingHandle(): void
    {
        try {
            (new expMcpDatasetIdAllocator('preserve'))->correctSequences(['ezsection']);
            self::fail('ran without a database');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('No database', $e->getMessage());
        }
        $this->expectException(RuntimeException::class);
        (new expMcpDatasetIdAllocator('preserve', new expMcpDatasetImportFakeDb('db2')))->correctSequences(['ezsection']);
    }

    public function testExplicitTableListIsWhitelisted(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new expMcpDatasetIdAllocator('preserve', new expMcpDatasetImportFakeDb()))->correctSequences(['ezuser_setting']);
    }

    public function testStateRoundTrip(): void
    {
        $allocator = new expMcpDatasetIdAllocator('remap');
        $allocator->record('object', 500, 61, 'r500');
        $allocator->record('role', 4, 9);
        $allocator->touch('ezrole');

        $copy = expMcpDatasetIdAllocator::fromArray(json_decode(json_encode($allocator->toArray()), true));

        self::assertSame($allocator->toArray(), $copy->toArray());
        self::assertSame(61, $copy->idForRemoteId('object', 'r500'));
        self::assertSame('remap', $copy->mode());
    }

    public function testContextRequiresTheSameMode(): void
    {
        $context = new expMcpDatasetImportContext('preserve', new expMcpDatasetIdAllocator('preserve'), ['OwnerId' => 7]);
        self::assertTrue($context->isPreserve());
        self::assertSame(7, $context->option('OwnerId'));
        self::assertFalse($context->option('RunEditHandlers'));

        $context->warn('x', 'fixed wording', ['object_id' => 1]);
        $context->rejectValue(5, 'folder', 'name', 'empty after import');
        $context->count('objects_created', 2);
        self::assertCount(1, $context->warnings());
        self::assertSame([['object_id' => 5, 'class' => 'folder', 'attribute' => 'name', 'reason' => 'empty after import']],
                         $context->rejected());
        self::assertSame(['objects_created' => 2], $context->counts());

        $this->expectException(InvalidArgumentException::class);
        new expMcpDatasetImportContext('remap', new expMcpDatasetIdAllocator('preserve'));
    }
}
