<?php
require_once __DIR__ . '/expMcpDatabaseTestCase.php';
#[\PHPUnit\Framework\Attributes\Group('database')]
/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * expMcpAuditStore against a real table: rows, correlation, unfinished writes, filters, pruning, a missing table.
 *
 * @group database
 */
class ExpMcpAuditStoreDatabaseTest extends expMcpDatabaseTestCase
{
    private int $now = 1800000000;

    protected function setUp(): void
    {
        parent::setUp();
        eZDB::instance()->query( 'DELETE FROM expmcp_audit' );
    }

    private function store(): expMcpAuditStore
    {
        return new expMcpAuditStore( 'test_sa', null, eZDB::instance(), function (): int {
            return $this->now;
        } );
    }

    public function testSuccessfulWriteStoresTwoRowsWithOneCorrelationInOrder(): void
    {
        $store = $this->store();
        $correlation = $store->started( 'exp_content_write', array( 'action' => 'create' ), null );
        $store->noteAction( 'create', array( 'node_id' => 2 ) );
        $this->now += 2;
        self::assertTrue( $store->finish( $correlation, expMcpAuditStore::PHASE_DONE, 'exp_content_write', $store->takeActions() ) );

        $rows = $store->query( array(), 10, 0 );
        self::assertCount( 2, $rows );
        // newest first
        self::assertSame( array( 'done', 'started' ), array_column( $rows, 'phase' ) );
        self::assertSame( array( $correlation, $correlation ), array_column( $rows, 'correlation' ) );
        self::assertLessThan( (int)$rows[0]['id'], (int)$rows[1]['id'] );
        self::assertSame( 'create', $rows[1]['action'] );
        self::assertSame( 2, $store->count( array() ) );
        self::assertSame( array(), $store->unfinished( 10 ) );
    }

    public function testStartedWithoutOutcomeIsUnfinishedAfterSixtySeconds(): void
    {
        $store = $this->store();
        $correlation = $store->started( 'exp_content_write', array(), null );
        self::assertSame( array(), $store->unfinished( 10 ) );

        $this->now += 61;
        $rows = $store->unfinished( 10 );
        self::assertCount( 1, $rows );
        self::assertSame( $correlation, $rows[0]['correlation'] );
    }

    public function testFilterByPhase(): void
    {
        $store = $this->store();
        $store->refused( 'exp_content_write', array(), 'not allowed', null );
        $correlation = $store->started( 'exp_content_write', array(), null );
        $store->finish( $correlation, expMcpAuditStore::PHASE_FAILED, 'exp_content_write', array(), 'boom' );

        $rows = $store->query( array( 'phase' => 'refused' ), 10, 0 );
        self::assertCount( 1, $rows );
        self::assertSame( 'refused', $rows[0]['phase'] );
        self::assertSame( 1, $store->count( array( 'phase' => 'failed' ) ) );
        self::assertSame( 3, $store->count( array( 'tool' => 'exp_content_write' ) ) );
        self::assertSame( 0, $store->count( array( 'since' => $this->now + 1 ) ) );
    }

    public function testPruneDryRunReportsCountAndKeepsRows(): void
    {
        $store = $this->store();
        $store->refused( 'exp_content_write', array(), 'old', null );
        $store->refused( 'exp_content_write', array(), 'old', null );
        $this->now += 40 * 86400;
        $store->refused( 'exp_content_write', array(), 'new', null );

        self::assertSame( 2, $store->prune( 30, true ) );
        self::assertSame( 3, $store->count( array() ) );
        self::assertSame( 2, $store->prune( 30, false ) );
        self::assertSame( 1, $store->count( array() ) );
    }

    public function testMissingTableMakesStartedThrow(): void
    {
        eZDB::instance()->query( 'DROP TABLE IF EXISTS expmcp_audit' );
        $this->expectException( expMcpAuditUnavailableException::class );
        $this->store()->started( 'exp_content_write', array(), null );
    }
}
