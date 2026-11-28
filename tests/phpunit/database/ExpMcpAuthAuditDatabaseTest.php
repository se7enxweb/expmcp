<?php
require_once __DIR__ . '/expMcpDatabaseTestCase.php';
#[\PHPUnit\Framework\Attributes\Group('database')]
/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * Refused sign-ins reach expmcp_audit through the token service's failure listener, capped per minute.
 *
 * @group database
 */
class ExpMcpAuthAuditDatabaseTest extends expMcpDatabaseTestCase
{
    private int $now = 1800000000;

    protected function setUp(): void
    {
        parent::setUp();
        eZDB::instance()->query( 'DELETE FROM expmcp_audit' );
        expMcpTokenService::resetFailureListeners();
    }

    private ?string $savedCap = null;

    protected function tearDown(): void
    {
        expMcpTokenService::resetFailureListeners();
        if ( $this->savedCap !== null )
        {
            expMcpSettings::ini()->setVariable( 'Audit', 'MaxAuthFailedPerMinute', $this->savedCap );
        }
        parent::tearDown();
    }

    private function listen( ?int $cap = null ): expMcpAuditStore
    {
        $ini = expMcpSettings::ini();
        if ( $cap !== null )
        {
            $this->savedCap = $ini->hasVariable( 'Audit', 'MaxAuthFailedPerMinute' )
                ? (string)$ini->variable( 'Audit', 'MaxAuthFailedPerMinute' ) : '60';
            $ini->setVariable( 'Audit', 'MaxAuthFailedPerMinute', (string)$cap );
        }
        $store = new expMcpAuditStore( 'test_sa', $ini, eZDB::instance(), function (): int {
            return $this->now;
        } );
        expMcpTokenService::addFailureListener( array( $store, 'authFailed' ) );

        return $store;
    }

    private function verifyUnknown(): array
    {
        $prefix = expMcpTokenService::newPrefix();
        $secret = expMcpTokenService::newSecret();
        try
        {
            ( new expMcpTokenService( eZDB::instance(), function (): int { return $this->now; } ) )
                ->verify( expMcpTokenService::formatToken( $prefix, $secret ), 'http' );
            self::fail( 'An unknown token was accepted.' );
        }
        catch ( expMcpAuthException $e )
        {
            self::assertSame( expMcpAuthException::UNKNOWN, $e->reason() );
        }

        return array( $prefix, $secret );
    }

    public function testUnknownTokenOverHttpIsRecordedWithPrefixAndWithoutSecret(): void
    {
        $store = $this->listen();
        list( $prefix, $secret ) = $this->verifyUnknown();

        $rows = $store->query( array( 'phase' => expMcpAuditStore::PHASE_AUTH_FAILED ), 10, 0 );
        self::assertCount( 1, $rows );
        self::assertSame( 'unknown', $rows[0]['action'] );
        self::assertSame( 'http', $rows[0]['transport'] );
        self::assertSame( $prefix, json_decode( $rows[0]['outcome'], true )['prefix'] );
        foreach ( $rows[0] as $column => $value )
        {
            self::assertStringNotContainsString( $secret, (string)$value, $column );
        }
    }

    public function testFloodIsCapped(): void
    {
        $store = $this->listen( 3 );
        for ( $i = 0; $i < 5; $i++ )
        {
            $this->verifyUnknown();
        }

        self::assertSame( 3, $store->count( array( 'phase' => expMcpAuditStore::PHASE_AUTH_FAILED ) ) );
    }
}
