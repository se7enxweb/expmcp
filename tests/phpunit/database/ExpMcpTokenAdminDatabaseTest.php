<?php
require_once __DIR__ . '/expMcpDatabaseTestCase.php';
#[\PHPUnit\Framework\Attributes\Group('database')]
/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * Token management as the admin view runs it: expMcpTokenAdmin with the real expMcpTokenService and
 * expMcpTokenAudit against the throwaway database. Create, rotate and revoke change the token table and leave one
 * done row each in expmcp_audit with transport admin and no token in the arguments; a user without mcp/use gets no
 * token.
 *
 * @group database
 */
class ExpMcpTokenAdminDatabaseTest extends expMcpDatabaseTestCase
{
    private const ADMIN_ID = 14;
    private const AGENT_ID = 990016;
    private const ROLE_NAME = 'MCP token admin test';

    protected function setUp(): void
    {
        parent::setUp();
        // the throwaway database lives for the whole class, so every test starts from no tokens, audit rows, user or role
        $db = eZDB::instance();
        $db->query( 'DELETE FROM expmcp_token' );
        $db->query( 'DELETE FROM expmcp_audit' );
        foreach ( eZRole::fetchList() as $role )
        {
            if ( (string)$role->attribute( 'name' ) === self::ROLE_NAME )
            {
                $role->removeThis();
            }
        }
        $db->query( 'DELETE FROM ezuser_role WHERE contentobject_id = ' . self::AGENT_ID );
        $db->query( 'DELETE FROM ezuser WHERE contentobject_id = ' . self::AGENT_ID );
        $db->query( 'DELETE FROM ezuser_setting WHERE user_id = ' . self::AGENT_ID );
        $this->forgetAccess();

        $user = eZUser::create( self::AGENT_ID );
        $user->setAttribute( 'login', 'mcp_token_admin_agent' );
        $user->setAttribute( 'email', 'mcp-token-admin-agent@example.org' );
        $user->setAttribute( 'password_hash', '' );
        $user->setAttribute( 'password_hash_type', 0 );
        $user->store();
        eZUserSetting::create( self::AGENT_ID, 1 )->store();
        $this->forgetAccess();
    }

    private function forgetAccess(): void
    {
        eZRole::expireCache();
        eZUser::purgeUserCacheByUserId( self::AGENT_ID );
    }

    private function grantUse(): void
    {
        $role = eZRole::create( self::ROLE_NAME );
        $role->store();
        $role->appendPolicy( 'mcp', 'use' );
        $role->assignToUser( self::AGENT_ID );
        $this->forgetAccess();
    }

    private function service(): expMcpTokenService
    {
        return new expMcpTokenService( eZDB::instance() );
    }

    /** The create context the admin view builds for the agent. */
    private function context(): array
    {
        $target = eZUser::fetch( self::AGENT_ID );
        $context = array(
            'user_id' => self::AGENT_ID, 'user_exists' => $target instanceof eZUser,
            'user_enabled' => $target instanceof eZUser && $target->isEnabled(),
            'user_can_use' => false, 'allowed_profiles' => array(),
            'profiles' => array( 'core', 'content' ), 'default_days' => 90, 'max_days' => 365,
        );
        try
        {
            $context['allowed_profiles'] = expMcpTokenAdmin::profilesFromAccess( (array)$target->hasAccessTo( 'mcp', 'use' ) );
            $context['user_can_use'] = true;
        }
        catch ( InvalidArgumentException $e )
        {
        }
        return $context;
    }

    private function create(): array
    {
        return expMcpTokenAdmin::create( $this->service(), new expMcpTokenAudit(),
            array( 'name' => 'admin view token', 'scopes' => 'core', 'days' => '30' ), $this->context(),
            expMcpTokenAdmin::SCOPE_ANY, self::ADMIN_ID, array( 'transport' => 'admin' ) );
    }

    private function assertRefused( string $token, string $reason ): void
    {
        try
        {
            $this->service()->verify( $token, 'http' );
            self::fail( 'The token was accepted' );
        }
        catch ( expMcpAuthException $e )
        {
            self::assertSame( $reason, $e->reason() );
        }
    }

    private function tokenCount(): int
    {
        $rows = eZDB::instance()->arrayQuery( 'SELECT COUNT(*) AS n FROM expmcp_token' );
        return (int)$rows[0]['n'];
    }

    public function testCreateRotateRevokeWithAudit(): void
    {
        $this->grantUse();
        $now = time();

        $created = $this->create();
        self::assertTrue( $created['ok'], implode( ' ', $created['errors'] ) );
        $first = (string)$created['token'];
        $firstId = (int)$created['row']['id'];
        $stored = $this->service()->fetch( $firstId );
        self::assertSame( self::ADMIN_ID, (int)$stored['created_by'] );
        self::assertSame( self::AGENT_ID, (int)$stored['user_id'] );
        self::assertSame( self::AGENT_ID, $this->service()->verify( $first, 'http' )->userId() );

        $rotated = expMcpTokenAdmin::rotate( $this->service(), new expMcpTokenAudit(), $firstId,
            expMcpTokenAdmin::SCOPE_ANY, self::ADMIN_ID, $now, array( 'transport' => 'admin' ) );
        self::assertTrue( $rotated['ok'], implode( ' ', $rotated['errors'] ) );
        $second = (string)$rotated['token'];
        $secondId = (int)$rotated['row']['id'];
        self::assertNotSame( $first, $second );
        self::assertNotSame( $firstId, $secondId );
        self::assertGreaterThan( 0, (int)$this->service()->fetch( $firstId )['revoked'] );
        $this->assertRefused( $first, expMcpAuthException::REVOKED );
        self::assertSame( self::AGENT_ID, $this->service()->verify( $second, 'http' )->userId() );

        $revoked = expMcpTokenAdmin::revoke( $this->service(), new expMcpTokenAudit(), $secondId,
            expMcpTokenAdmin::SCOPE_ANY, self::ADMIN_ID, $now, array( 'transport' => 'admin' ) );
        self::assertTrue( $revoked['ok'], implode( ' ', $revoked['errors'] ) );
        self::assertGreaterThanOrEqual( $now, (int)$this->service()->fetch( $secondId )['revoked'] );
        $this->assertRefused( $second, expMcpAuthException::REVOKED );

        $rows = eZDB::instance()->arrayQuery( "SELECT * FROM expmcp_audit WHERE tool = 'token_admin' ORDER BY id" );
        $done = array_values( array_filter( $rows, static function ( array $row ): bool {
            return $row['phase'] === 'done';
        } ) );
        self::assertSame( array( 'token.create', 'token.rotate', 'token.revoke' ), array_column( $done, 'action' ) );
        $started = array_values( array_filter( $rows, static function ( array $row ): bool {
            return $row['phase'] === 'started';
        } ) );
        self::assertCount( 3, $started );
        $prefixes = array( expMcpTokenService::parse( $first )['prefix'], expMcpTokenService::parse( $first )['prefix'],
                           expMcpTokenService::parse( $second )['prefix'] );
        foreach ( $started as $i => $row )
        {
            $args = json_decode( (string)$row['arguments'], true );
            self::assertIsArray( $args );
            self::assertSame( $done[$i]['correlation'], $row['correlation'] );
            self::assertSame( $done[$i]['action'], $args['action'] );
            self::assertSame( self::ADMIN_ID, (int)$args['manager'] );
            self::assertSame( self::AGENT_ID, (int)$args['token_user'] );
            self::assertSame( $prefixes[$i], $args['prefix'] );
        }
        foreach ( $rows as $row )
        {
            self::assertStringNotContainsString( $first, (string)$row['arguments'] );
            self::assertStringNotContainsString( $second, (string)$row['arguments'] );
            self::assertSame( 'admin', $row['transport'] );
            self::assertNotSame( 'refused', $row['phase'] );
            foreach ( array( $first, $second ) as $token )
            {
                $secret = expMcpTokenService::parse( $token )['secret'];
                self::assertStringNotContainsString( $secret, (string)$row['arguments'] );
                self::assertStringNotContainsString( $secret, (string)$row['outcome'] );
                self::assertStringNotContainsString( hash( 'sha256', $token ), (string)$row['arguments'] );
            }
        }
    }

    public function testUserWithoutUseIsRefused(): void
    {
        $answer = $this->create();

        self::assertFalse( $answer['ok'] );
        self::assertNull( $answer['token'] );
        self::assertContains( 'The user may not use the MCP server (no mcp/use policy).', $answer['errors'] );
        self::assertSame( 0, $this->tokenCount() );
        $done = eZDB::instance()->arrayQuery( "SELECT id FROM expmcp_audit WHERE phase = 'done'" );
        self::assertSame( array(), $done );
    }
}
