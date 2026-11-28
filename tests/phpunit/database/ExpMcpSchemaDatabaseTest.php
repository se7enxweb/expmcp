<?php
require_once __DIR__ . '/expMcpDatabaseTestCase.php';
#[\PHPUnit\Framework\Attributes\Group('database')]
/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * ext:expmcp:schema: a dry run changes nothing, and installing twice creates the table once.
 *
 * @group database
 */
class ExpMcpSchemaDatabaseTest extends expMcpDatabaseTestCase
{
    private function dropTable(): void
    {
        eZDB::instance()->query( 'DROP TABLE IF EXISTS expmcp_token' );
    }

    private function cli(): eZCLI
    {
        $cli = eZCLI::instance();
        $cli->setIsQuiet( true );
        return $cli;
    }

    public function testDryRunChangesNothing(): void
    {
        $this->dropTable();
        $statements = expMcpSchema::install( eZDB::instance(), true );
        self::assertNotSame( array(), $statements );
        self::assertStringContainsString( 'expmcp_token', implode( "\n", $statements ) );
        self::assertSame( array( 'expmcp_token' ), expMcpSchema::missingTables() );

        self::assertSame( 0, expMcpSchema::run( array( 'install' => true, 'dry-run' => true ), $this->cli() ) );
        self::assertSame( array( 'expmcp_token' ), expMcpSchema::missingTables() );
    }

    public function testInstallIsIdempotent(): void
    {
        $this->dropTable();
        self::assertSame( 0, expMcpSchema::run( array( 'install' => true ), $this->cli() ) );
        self::assertSame( array(), expMcpSchema::missingTables() );

        self::assertSame( array(), expMcpSchema::install( eZDB::instance(), false ) );
        self::assertSame( 0, expMcpSchema::run( array( 'install' => true ), $this->cli() ) );
        self::assertSame( array(), expMcpSchema::missingTables() );
    }

    public function testCheckReportsMissingTableWithExitCodeOne(): void
    {
        $this->dropTable();
        self::assertSame( 1, expMcpSchema::run( array( 'check' => true ), $this->cli() ) );
        self::assertSame( array( 'expmcp_token' ), expMcpSchema::missingTables() );
    }

    public function testAddsAuditTableToAnInstallationWithTokensOnly(): void
    {
        eZDB::instance()->query( 'DROP TABLE IF EXISTS expmcp_audit' );
        self::assertSame( array( 'expmcp_audit' ), expMcpSchema::missingTables() );

        self::assertSame( array( 'expmcp_audit' ), expMcpSchema::install( eZDB::instance(), false ) );
        self::assertSame( array(), expMcpSchema::missingTables() );
        self::assertSame( array(), expMcpSchema::install( eZDB::instance(), false ) );
    }
}
