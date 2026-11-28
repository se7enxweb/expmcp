<?php
require_once __DIR__ . '/expMcpDatabaseTestCase.php';
#[\PHPUnit\Framework\Attributes\Group('database')]
/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * expMcpTokenService against the database: create, verify, revoke, rotate, the last-use throttle and the failure
 * listeners. The clock is a closure over $this->now, which the tests advance.
 *
 * @group database
 */
class ExpMcpTokenServiceDatabaseTest extends expMcpDatabaseTestCase
{
    private const ADMIN_ID = 14;
    private const OTHER_ID = 990014;

    private int $now = 1800000000;

    /** @var array[] arguments of every failure listener call */
    private array $failures = array();

    protected function setUp(): void
    {
        parent::setUp();
        // the throwaway database lives for the whole class, so every test starts from no tokens and no extra user
        $db = eZDB::instance();
        $db->query( 'DELETE FROM expmcp_token' );
        $db->query( 'DELETE FROM ezuser_role WHERE contentobject_id = ' . self::OTHER_ID );
        $db->query( 'DELETE FROM ezuser WHERE contentobject_id = ' . self::OTHER_ID );
        $db->query( 'DELETE FROM ezuser_setting WHERE user_id = ' . self::OTHER_ID );
        expMcpTokenService::resetFailureListeners();
        $this->failures = array();
        expMcpTokenService::addFailureListener( function ( string $reason, string $prefix, string $transport, array $context ): void
        {
            $this->failures[] = array( $reason, $prefix, $transport, $context );
        } );
    }

    protected function tearDown(): void
    {
        expMcpTokenService::resetFailureListeners();
        parent::tearDown();
    }

    private function service(): expMcpTokenService
    {
        return new expMcpTokenService( eZDB::instance(), function (): int { return $this->now; } );
    }

    private function createOtherUser( bool $enabled = true ): int
    {
        $user = eZUser::create( self::OTHER_ID );
        $user->setAttribute( 'login', 'mcp_token_agent' );
        $user->setAttribute( 'email', 'mcp-token-agent@example.org' );
        $user->setAttribute( 'password_hash', '' );
        $user->setAttribute( 'password_hash_type', 0 );
        $user->store();
        eZUserSetting::create( self::OTHER_ID, $enabled ? 1 : 0 )->store();
        // verify() accepts a token only while its user holds mcp/use; these tests are about the token, so the user
        // gets an unlimited policy (ExpMcpTokenPolicyDatabaseTest covers the policy step)
        $role = eZRole::fetchByName( 'MCP token test agent' );
        if ( !$role instanceof eZRole )
        {
            $role = eZRole::create( 'MCP token test agent' );
            $role->store();
            $role->appendPolicy( 'mcp', 'use' );
        }
        $role->assignToUser( self::OTHER_ID );
        eZRole::expireCache();
        eZUser::purgeUserCacheByUserId( self::OTHER_ID );
        return self::OTHER_ID;
    }

    private function setEnabled( int $userId, bool $enabled ): void
    {
        $setting = eZUserSetting::fetch( $userId );
        $setting->setAttribute( 'is_enabled', $enabled ? 1 : 0 );
        $setting->store();
    }

    private function storedRow( int $id ): array
    {
        $rows = eZDB::instance()->arrayQuery( 'SELECT * FROM expmcp_token WHERE id = ' . $id );
        self::assertCount( 1, $rows );
        return $rows[0];
    }

    private function assertRefused( expMcpTokenService $service, string $token, string $reason ): expMcpAuthException
    {
        try
        {
            $service->verify( $token, 'stdio' );
        }
        catch ( expMcpAuthException $e )
        {
            self::assertSame( $reason, $e->reason() );
            return $e;
        }
        self::fail( 'The token was accepted, expected the refusal ' . $reason );
    }

    public function testStoredRowCannotBeTurnedBackIntoAToken(): void
    {
        $created = $this->service()->create( self::ADMIN_ID, 'laptop, content work' );
        $parts = expMcpTokenService::parse( $created['token'] );
        self::assertNotNull( $parts );

        $row = $this->storedRow( $created['row']['id'] );
        self::assertSame( $parts['prefix'], $row['prefix'] );
        self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', $row['token_hash'] );
        self::assertSame( hash( 'sha256', $created['token'] ), $row['token_hash'] );
        foreach ( $row as $column => $value )
        {
            self::assertStringNotContainsString( $parts['secret'], (string)$value, "column $column holds the secret" );
        }

        self::assertArrayNotHasKey( 'token_hash', $created['row'] );
        self::assertArrayNotHasKey( 'token_hash', $this->service()->fetch( $created['row']['id'] ) );
        self::assertArrayNotHasKey( 'token_hash', $this->service()->fetchByPrefix( $parts['prefix'] ) );
        foreach ( $this->service()->listTokens() as $listed )
        {
            self::assertArrayNotHasKey( 'token_hash', $listed );
        }
    }

    public function testWrongSecretIsRefusedAsUnknown(): void
    {
        $created = $this->service()->create( self::ADMIN_ID, 'wrong secret' );
        $parts = expMcpTokenService::parse( $created['token'] );
        $other = expMcpTokenService::formatToken( $parts['prefix'], expMcpTokenService::newSecret() );

        $e = $this->assertRefused( $this->service(), $other, expMcpAuthException::UNKNOWN );
        self::assertSame( $parts['prefix'], $e->prefix() );

        $this->assertRefused( $this->service(), expMcpTokenService::formatToken( 'zzzzzzzz', $parts['secret'] ),
                              expMcpAuthException::UNKNOWN );
        $this->assertRefused( $this->service(), 'expmcp_ABC_x', expMcpAuthException::MALFORMED );
    }

    public function testDefaultLifetimeIsNinetyDays(): void
    {
        $created = $this->service()->create( self::ADMIN_ID, 'default lifetime' );
        self::assertSame( $this->now, $created['row']['created'] );
        self::assertSame( $this->now + 90 * 86400, $created['row']['expires'] );
        self::assertSame( $created['row']['expires'], (int)$this->storedRow( $created['row']['id'] )['expires'] );
    }

    public function testExpiredTokenIsRefused(): void
    {
        $created = $this->service()->create( self::ADMIN_ID, 'expires' );
        $this->now += 91 * 86400;
        $this->assertRefused( $this->service(), $created['token'], expMcpAuthException::EXPIRED );
    }

    public function testValidTokenIsAcceptedAsItsUserAndToken(): void
    {
        $created = $this->service()->create( self::ADMIN_ID, 'valid', 30, array( 'core' ), 7 );
        $principal = $this->service()->verify( $created['token'], 'http' );

        self::assertTrue( $principal->isToken() );
        self::assertSame( expMcpPrincipal::KIND_TOKEN, $principal->kind() );
        self::assertSame( self::ADMIN_ID, $principal->userId() );
        self::assertSame( 'admin', $principal->login() );
        self::assertSame( $created['row']['id'], $principal->tokenId() );
        self::assertSame( $created['row']['prefix'], $principal->prefix() );
        self::assertSame( array( 'core' ), $principal->scopes() );
        self::assertNull( $principal->policyProfiles() );
        self::assertSame( 'http', $principal->transport() );
        self::assertSame( 'token:' . $created['row']['id'], $principal->callerKey() );
        self::assertArrayNotHasKey( 'rawToken', $principal->toArray() );
        self::assertSame( 7, $created['row']['created_by'] );
        self::assertSame( array(), $this->failures );
    }

    public function testDisabledUserIsRefusedAndAcceptedAgainOnceEnabled(): void
    {
        $userId = $this->createOtherUser();
        $created = $this->service()->create( $userId, 'agent of another user' );
        self::assertSame( 'mcp_token_agent', $this->service()->verify( $created['token'], 'stdio' )->login() );

        $this->setEnabled( $userId, false );
        $this->assertRefused( $this->service(), $created['token'], expMcpAuthException::USER_DISABLED );

        $this->setEnabled( $userId, true );
        self::assertSame( $userId, $this->service()->verify( $created['token'], 'stdio' )->userId() );
    }

    public function testMissingUserIsRefused(): void
    {
        $userId = $this->createOtherUser();
        $created = $this->service()->create( $userId, 'user goes away' );
        eZDB::instance()->query( 'DELETE FROM ezuser WHERE contentobject_id = ' . $userId );
        $this->assertRefused( $this->service(), $created['token'], expMcpAuthException::USER_MISSING );
    }

    public function testRefusalNeverRevealsTheSecret(): void
    {
        $created = $this->service()->create( self::ADMIN_ID, 'refusals' );
        $parts = expMcpTokenService::parse( $created['token'] );
        $wrong = expMcpTokenService::formatToken( $parts['prefix'], expMcpTokenService::newSecret() );
        $wrongSecret = expMcpTokenService::parse( $wrong )['secret'];

        $messages = array();
        $messages[] = $this->assertRefused( $this->service(), $wrong, expMcpAuthException::UNKNOWN )->getMessage();
        $this->service()->revoke( $created['row']['id'] );
        $messages[] = $this->assertRefused( $this->service(), $created['token'], expMcpAuthException::REVOKED )->getMessage();
        $messages[] = $this->assertRefused( $this->service(), $created['token'] . 'x', expMcpAuthException::MALFORMED )->getMessage();

        self::assertCount( 3, $this->failures );
        self::assertSame( array( 'unknown', 'revoked', 'malformed' ), array_column( $this->failures, 0 ) );
        self::assertSame( array( $parts['prefix'], $parts['prefix'], '' ), array_column( $this->failures, 1 ) );
        $everything = implode( "\n", $messages ) . "\n" . json_encode( $this->failures );
        self::assertStringContainsString( $parts['prefix'], $everything );
        foreach ( array( $parts['secret'], $wrongSecret ) as $secret )
        {
            self::assertStringNotContainsString( $secret, $everything );
        }
        self::assertStringNotContainsString( hash( 'sha256', $created['token'] ), $everything );
    }

    public function testRevokedTokenIsRefusedFromTheNextCallOn(): void
    {
        $service = $this->service();
        $created = $service->create( self::ADMIN_ID, 'revoked' );
        $service->verify( $created['token'], 'http' );

        $this->now += 5;
        self::assertTrue( $service->revoke( $created['row']['id'] ) );
        $this->assertRefused( $service, $created['token'], expMcpAuthException::REVOKED );
        self::assertSame( $this->now, $service->fetch( $created['row']['id'] )['revoked'] );

        $this->now += 5;
        self::assertTrue( $service->revoke( $created['row']['id'] ), 'revoking again is harmless' );
        self::assertSame( $this->now - 5, $service->fetch( $created['row']['id'] )['revoked'] );
        self::assertFalse( $service->revoke( 987654 ) );
    }

    public function testLastUseIsThrottled(): void
    {
        $created = $this->service()->create( self::ADMIN_ID, 'throttle' );
        $id = $created['row']['id'];
        self::assertSame( 0, $this->service()->fetch( $id )['last_used'] );

        $first = $this->now;
        $this->service()->verify( $created['token'], 'stdio' );
        self::assertSame( $first, $this->service()->fetch( $id )['last_used'] );

        $this->now = $first + 10;
        $this->service()->verify( $created['token'], 'stdio' );
        self::assertSame( $first, $this->service()->fetch( $id )['last_used'], 'second use within the minute is not written' );

        $this->now = $first + 61;
        $this->service()->verify( $created['token'], 'stdio' );
        self::assertSame( $first + 61, $this->service()->fetch( $id )['last_used'] );
    }

    public function testRotateRevokesTheOldTokenAndKeepsUserNameAndScopes(): void
    {
        $service = $this->service();
        $old = $service->create( self::ADMIN_ID, 'rotated agent', 30, array( 'core', 'content' ) );

        $this->now += 3600;
        $new = $service->rotate( $old['row']['id'], 3 );

        self::assertNotSame( $old['token'], $new['token'] );
        self::assertNotSame( $old['row']['prefix'], $new['row']['prefix'] );
        self::assertSame( self::ADMIN_ID, $new['row']['user_id'] );
        self::assertSame( 'rotated agent', $new['row']['name'] );
        self::assertSame( array( 'core', 'content' ), $new['row']['scopes'] );
        self::assertSame( 3, $new['row']['created_by'] );
        self::assertSame( $this->now + 30 * 86400, $new['row']['expires'] );

        $this->assertRefused( $service, $old['token'], expMcpAuthException::REVOKED );
        self::assertSame( array( 'core', 'content' ), $service->verify( $new['token'], 'stdio' )->scopes() );

        $listed = $service->listTokens( self::ADMIN_ID );
        self::assertSame( array( $new['row']['id'], $old['row']['id'] ), array_column( $listed, 'id' ) );
    }

    public function testLifetimeAboveMaximumIsRefusedAndNothingIsStored(): void
    {
        try
        {
            $this->service()->create( self::ADMIN_ID, 'too long', 366 );
            self::fail( 'A lifetime of 366 days was accepted' );
        }
        catch ( InvalidArgumentException $e )
        {
            self::assertStringContainsString( '365', $e->getMessage() );
        }
        self::assertSame( array(), $this->service()->listTokens() );
        self::assertSame( 0, (int)eZDB::instance()->arrayQuery( 'SELECT COUNT(*) AS n FROM expmcp_token' )[0]['n'] );
    }

    public function testCreateRefusesBadInput(): void
    {
        $cases = array(
            'unknown user' => array( 987654, 'x', null, array() ),
            'empty name' => array( self::ADMIN_ID, '  ', null, array() ),
            'long name' => array( self::ADMIN_ID, str_repeat( 'n', 101 ), null, array() ),
            'zero days' => array( self::ADMIN_ID, 'x', 0, array() ),
            'unknown scope' => array( self::ADMIN_ID, 'x', null, array( 'no_such_profile' ) ),
        );
        foreach ( $cases as $label => $args )
        {
            try
            {
                $this->service()->create( ...$args );
                self::fail( "create() accepted: $label" );
            }
            catch ( InvalidArgumentException $e )
            {
                self::assertNotSame( '', $e->getMessage() );
            }
        }

        $userId = $this->createOtherUser( false );
        $this->expectException( InvalidArgumentException::class );
        try
        {
            $this->service()->create( $userId, 'disabled user' );
        }
        finally
        {
            self::assertSame( array(), $this->service()->listTokens() );
        }
    }
}
