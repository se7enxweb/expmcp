<?php
require_once __DIR__ . '/expMcpDatabaseTestCase.php';
#[\PHPUnit\Framework\Attributes\Group('database')]
/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * ext:expmcp:audit: unfinished writes, phase filter, JSON output, a prune dry run that removes nothing.
 *
 * @group database
 */
class ExpMcpAuditCommandDatabaseTest extends expMcpDatabaseTestCase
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

    /** @return array{0: int, 1: string} exit code and captured output */
    private function command( array $options ): array
    {
        $cli = eZCLI::instance();
        $cli->setIsQuiet( false );
        ob_start();
        try
        {
            $code = $this->store()->runCommand( $options, $cli );
        }
        finally
        {
            $out = (string)ob_get_clean();
        }
        return array( $code, $out );
    }

    public function testUnfinishedListsStartedWithoutOutcome(): void
    {
        $store = $this->store();
        $open = $store->started( 'exp_content_write', array( 'action' => 'create' ), null );
        $closed = $store->started( 'exp_content_write', array( 'action' => 'update' ), null );
        $store->finish( $closed, expMcpAuditStore::PHASE_DONE, 'exp_content_write', array() );
        $this->now += 120;

        [ $code, $out ] = $this->command( array( 'unfinished' => true ) );
        self::assertSame( 0, $code );
        self::assertStringContainsString( 'siteaccess:', $out );
        self::assertStringContainsString( 'database:', $out );
        self::assertStringContainsString( $open, $out );
        self::assertStringNotContainsString( $closed, $out );
    }

    public function testPhaseFilter(): void
    {
        $store = $this->store();
        $store->authFailed( 'bad token', 'abc', 'http' );
        $store->refused( 'exp_content_write', array(), 'not allowed', null );

        [ $code, $out ] = $this->command( array( 'phase' => 'auth_failed' ) );
        self::assertSame( 0, $code );
        self::assertStringContainsString( 'auth_failed', $out );
        self::assertStringNotContainsString( 'refused', $out );
    }

    public function testJsonIsValid(): void
    {
        $this->store()->refused( 'exp_content_write', array(), 'not allowed', null );

        [ $code, $out ] = $this->command( array( 'json' => true ) );
        self::assertSame( 0, $code );
        $data = json_decode( $out, true, 512, JSON_THROW_ON_ERROR );
        self::assertSame( 'refused', $data['entries'][0]['phase'] );
        self::assertArrayHasKey( 'database', $data );
    }

    public function testPruneDryRunRemovesNothing(): void
    {
        $store = $this->store();
        $store->refused( 'exp_content_write', array(), 'old', null );
        $this->now += 40 * 86400;
        $store->refused( 'exp_content_write', array(), 'new', null );

        [ $code, $out ] = $this->command( array( 'prune' => true, 'older-than-days' => '30', 'dry-run' => true ) );
        self::assertSame( 0, $code );
        self::assertStringContainsString( '1 ', $out );
        self::assertSame( 2, $store->count( array() ) );
    }
}
