<?php
require_once __DIR__ . '/expMcpDatabaseTestCase.php';

use Symfony\Component\Uid\Uuid;

#[\PHPUnit\Framework\Attributes\Group('database')]
/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * expMcpDatabaseSessionStore against a real table: round trip, sharing per token, isolation between tokens, expiry.
 *
 * @group database
 */
class ExpMcpSessionStoreDatabaseTest extends expMcpDatabaseTestCase
{
    private const TTL = 3600;

    private int $now = 1800000000;

    protected function setUp(): void
    {
        parent::setUp();
        eZDB::instance()->query( 'DELETE FROM expmcp_session' );
    }

    private function store( int $tokenId ): expMcpDatabaseSessionStore
    {
        return new expMcpDatabaseSessionStore( $tokenId, self::TTL, eZDB::instance(), function (): int {
            return $this->now;
        } );
    }

    private function row( Uuid $id ): ?array
    {
        $rows = eZDB::instance()->arrayQuery( "SELECT * FROM expmcp_session WHERE id = '" . $id->toRfc4122() . "'" );
        return $rows[0] ?? null;
    }

    public function testRoundTrip(): void
    {
        $store = $this->store( 7 );
        $id = Uuid::v4();
        self::assertFalse( $store->exists( $id ) );
        self::assertFalse( $store->read( $id ) );

        self::assertTrue( $store->write( $id, '{"a":1}' ) );
        self::assertTrue( $store->exists( $id ) );
        self::assertSame( '{"a":1}', $store->read( $id ) );

        $this->now += 10;
        self::assertTrue( $store->write( $id, '{"a":2}' ) );
        self::assertSame( '{"a":2}', $store->read( $id ) );
        $row = $this->row( $id );
        self::assertSame( 7, (int)$row['token_id'] );
        self::assertSame( 1800000000, (int)$row['created'] );
        self::assertSame( 1800000010, (int)$row['updated'] );
        self::assertSame( 1800000010 + self::TTL, (int)$row['expires'] );
    }

    public function testSecondInstanceSameToken(): void
    {
        $id = Uuid::v4();
        self::assertTrue( $this->store( 7 )->write( $id, 'one' ) );
        $other = $this->store( 7 );
        self::assertTrue( $other->exists( $id ) );
        self::assertSame( 'one', $other->read( $id ) );
    }

    public function testOtherTokenSeesNothing(): void
    {
        $id = Uuid::v4();
        self::assertTrue( $this->store( 7 )->write( $id, 'mine' ) );
        $before = $this->row( $id );

        $foreign = $this->store( 8 );
        self::assertFalse( $foreign->exists( $id ) );
        self::assertFalse( $foreign->read( $id ) );
        self::assertFalse( $foreign->write( $id, 'theirs' ) );
        self::assertFalse( $foreign->destroy( $id ) );
        self::assertSame( $before, $this->row( $id ) );
    }

    public function testCollectionStoreRefusesReadAndWrite(): void
    {
        $id = Uuid::v4();
        self::assertTrue( $this->store( 7 )->write( $id, 'mine' ) );
        $collector = $this->store( 0 );
        self::assertFalse( $collector->read( $id ) );
        self::assertFalse( $collector->write( Uuid::v4(), 'x' ) );
    }

    public function testExpired(): void
    {
        $id = Uuid::v4();
        $live = Uuid::v4();
        $store = $this->store( 7 );
        self::assertTrue( $store->write( $id, 'old' ) );
        $this->now += 2;
        self::assertTrue( $this->store( 8 )->write( $live, 'new' ) );

        $this->now += self::TTL - 1;
        self::assertFalse( $store->exists( $id ) );
        self::assertFalse( $store->read( $id ) );

        $gone = $this->store( 0 )->gc();
        self::assertCount( 1, $gone );
        self::assertInstanceOf( Uuid::class, $gone[0] );
        self::assertTrue( $id->equals( $gone[0] ) );
        self::assertNull( $this->row( $id ) );
        self::assertNotNull( $this->row( $live ) );
    }

    public function testDestroy(): void
    {
        $id = Uuid::v4();
        $store = $this->store( 7 );
        self::assertTrue( $store->write( $id, 'x' ) );
        self::assertTrue( $store->destroy( $id ) );
        self::assertFalse( $store->exists( $id ) );
        self::assertNull( $this->row( $id ) );
    }

    public function testWriteAfterGcRecreates(): void
    {
        $id = Uuid::v4();
        $store = $this->store( 7 );
        self::assertTrue( $store->write( $id, 'x' ) );
        $this->now += self::TTL + 1;
        self::assertCount( 1, $this->store( 0 )->gc() );

        self::assertTrue( $store->write( $id, 'y' ) );
        self::assertSame( 'y', $store->read( $id ) );
    }

    public function testCollectionOnlyStoreRemovesExpiredRowsOfAllTokens(): void
    {
        $a = Uuid::v4();
        $b = Uuid::v4();
        $live = Uuid::v4();
        self::assertTrue( $this->store( 7 )->write( $a, 'a' ) );
        self::assertTrue( $this->store( 8 )->write( $b, 'b' ) );
        $this->now += 5;
        self::assertTrue( $this->store( 9 )->write( $live, 'live' ) );
        $this->now += self::TTL;

        // a token-bound store collects only its own rows
        self::assertCount( 1, $this->store( 7 )->gc() );
        self::assertNull( $this->row( $a ) );
        self::assertNotNull( $this->row( $b ) );

        $this->now += 1;
        self::assertTrue( $this->store( 7 )->write( $a, 'again' ) );
        $this->now += self::TTL - 2;
        $gone = array_map( static fn ( Uuid $u ): string => $u->toRfc4122(), $this->store( 0 )->gc() );
        $expected = array( $b->toRfc4122(), $live->toRfc4122() );
        sort( $expected );
        sort( $gone );
        self::assertSame( $expected, $gone );
        self::assertNull( $this->row( $b ) );
        self::assertNull( $this->row( $live ) );
        self::assertNotNull( $this->row( $a ) );
    }
}
