<?php
require_once __DIR__ . '/expMcpDatabaseTestCase.php';
#[\PHPUnit\Framework\Attributes\Group('database')]
/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * The policy step of expMcpTokenService::verify(): a token is accepted only while its user holds mcp/use, and the
 * Profile values of the user's limited mcp/use policies become the principal's policyProfiles. Roles are created in
 * the throwaway database; limitation values are stored as given, the role editor offers the INI's profiles.
 *
 * @group database
 */
class ExpMcpTokenPolicyDatabaseTest extends expMcpDatabaseTestCase
{
    private const ADMIN_ID = 14;
    private const AGENT_ID = 990015;
    private const ROLE_PREFIX = 'MCP policy test ';

    /** @var array[] arguments of every failure listener call */
    private array $failures = array();

    protected function setUp(): void
    {
        parent::setUp();
        // the throwaway database lives for the whole class, so every test starts from no tokens, user or test roles
        $db = eZDB::instance();
        $db->query( 'DELETE FROM expmcp_token' );
        foreach ( eZRole::fetchList() as $role )
        {
            if ( str_starts_with( (string)$role->attribute( 'name' ), self::ROLE_PREFIX ) )
            {
                $role->removeThis();
            }
        }
        $db->query( 'DELETE FROM ezuser_role WHERE contentobject_id = ' . self::AGENT_ID );
        $db->query( 'DELETE FROM ezuser WHERE contentobject_id = ' . self::AGENT_ID );
        $db->query( 'DELETE FROM ezuser_setting WHERE user_id = ' . self::AGENT_ID );
        $this->forgetAccess();
        $this->createAgent();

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
        return new expMcpTokenService( eZDB::instance() );
    }

    private function createAgent(): void
    {
        $user = eZUser::create( self::AGENT_ID );
        $user->setAttribute( 'login', 'mcp_policy_agent' );
        $user->setAttribute( 'email', 'mcp-policy-agent@example.org' );
        $user->setAttribute( 'password_hash', '' );
        $user->setAttribute( 'password_hash_type', 0 );
        $user->store();
        eZUserSetting::create( self::AGENT_ID, 1 )->store();
    }

    /** What the role editor does after a change: the cached access arrays go. */
    private function forgetAccess(): void
    {
        eZRole::expireCache();
        eZUser::purgeUserCacheByUserId( self::AGENT_ID );
    }

    /**
     * @param array[] $policies one limitation array per mcp/use policy, array() for an unlimited one
     */
    private function assignRole( string $name, array $policies ): eZRole
    {
        $role = eZRole::create( self::ROLE_PREFIX . $name );
        $role->store();
        foreach ( $policies as $limitations )
        {
            $role->appendPolicy( 'mcp', 'use', $limitations );
        }
        $role->assignToUser( self::AGENT_ID );
        $this->forgetAccess();
        return $role;
    }

    private function agentToken(): string
    {
        return $this->service()->create( self::AGENT_ID, 'policy agent' )['token'];
    }

    public function testUserWithoutMcpUseIsRefusedNamingThePolicy(): void
    {
        $token = $this->agentToken();
        $prefix = expMcpTokenService::parse( $token )['prefix'];

        try
        {
            $this->service()->verify( $token, 'http' );
            self::fail( 'A token of a user without mcp/use was accepted' );
        }
        catch ( expMcpAuthException $e )
        {
            self::assertSame( expMcpAuthException::NO_POLICY, $e->reason() );
            self::assertSame( $prefix, $e->prefix() );
            self::assertStringContainsString( 'mcp/use', $e->getMessage() );
            self::assertStringNotContainsString( expMcpTokenService::parse( $token )['secret'], $e->getMessage() );
        }

        self::assertCount( 1, $this->failures );
        self::assertSame( array( expMcpAuthException::NO_POLICY, $prefix, 'http' ), array_slice( $this->failures[0], 0, 3 ) );
        self::assertSame( self::AGENT_ID, $this->failures[0][3]['user_id'] );
    }

    public function testAnotherModulesPolicyIsNotMcpUse(): void
    {
        $role = eZRole::create( self::ROLE_PREFIX . 'dashboard only' );
        $role->store();
        $role->appendPolicy( 'mcp', 'dashboard' );
        $role->assignToUser( self::AGENT_ID );
        $this->forgetAccess();

        try
        {
            $this->service()->verify( $this->agentToken(), 'stdio' );
            self::fail( 'mcp/dashboard was taken for mcp/use' );
        }
        catch ( expMcpAuthException $e )
        {
            self::assertSame( expMcpAuthException::NO_POLICY, $e->reason() );
        }
    }

    public function testPolicyLimitedToAProfileBecomesThePolicyProfiles(): void
    {
        $this->assignRole( 'content', array( array( 'Profile' => array( 'content' ) ) ) );

        $principal = $this->service()->verify( $this->agentToken(), 'stdio' );
        self::assertSame( array( 'content' ), $principal->policyProfiles() );
        self::assertSame( array(), $this->failures );
    }

    public function testTokenOutsideTheProfileDoesNotReachTheWorkflowWriteTool(): void
    {
        $decide = expMcpPrincipal::profileDecider( eZINI::instance( 'expmcp.ini' ) );
        $tool = 'exp_workflow_instance_write';

        $this->assignRole( 'core only', array( array( 'Profile' => array( 'core' ) ) ) );
        $outside = $this->service()->verify( $this->agentToken(), 'stdio' );
        self::assertFalse( $outside->allowsTool( $tool, true, true, $decide ) );

        $this->assignRole( 'content', array( array( 'Profile' => array( 'content' ) ) ) );
        $this->forgetAccess();
        // Both roles are assigned now: the policies are united, so the profile content opens the tool.
        $inside = $this->service()->verify( $this->agentToken(), 'stdio' );
        self::assertTrue( $inside->allowsTool( $tool, true, true, $decide ) );
    }

    public function testSeveralLimitedPoliciesAreUnited(): void
    {
        $this->assignRole( 'two policies', array(
            array( 'Profile' => array( 'content' ) ),
            array( 'Profile' => array( 'core', 'content' ) ),
        ) );

        $profiles = $this->service()->verify( $this->agentToken(), 'stdio' )->policyProfiles();
        self::assertNotNull( $profiles );
        self::assertEqualsCanonicalizing( array( 'content', 'core' ), $profiles );
        self::assertSame( count( $profiles ), count( array_unique( $profiles ) ) );
    }

    public function testUnlimitedPolicyAllowsEveryProfile(): void
    {
        $this->assignRole( 'unlimited', array( array() ) );
        self::assertNull( $this->service()->verify( $this->agentToken(), 'stdio' )->policyProfiles() );
    }

    public function testUnlimitedPolicyBesideALimitedOneAllowsEveryProfile(): void
    {
        $this->assignRole( 'mixed', array( array( 'Profile' => array( 'content' ) ), array() ) );
        self::assertNull( $this->service()->verify( $this->agentToken(), 'stdio' )->policyProfiles() );
    }

    public function testAdministratorHoldsEveryProfile(): void
    {
        $token = $this->service()->create( self::ADMIN_ID, 'administrator' )['token'];
        self::assertNull( $this->service()->verify( $token, 'stdio' )->policyProfiles() );
    }

    public function testRemovedRoleStopsTheTokenAtTheNextVerification(): void
    {
        $role = $this->assignRole( 'removed later', array( array( 'Profile' => array( 'content' ) ) ) );
        $token = $this->agentToken();
        self::assertSame( array( 'content' ), $this->service()->verify( $token, 'stdio' )->policyProfiles() );

        $role->removeUserAssignment( self::AGENT_ID );
        $this->forgetAccess();

        try
        {
            $this->service()->verify( $token, 'stdio' );
            self::fail( 'The token was accepted after the role was removed' );
        }
        catch ( expMcpAuthException $e )
        {
            self::assertSame( expMcpAuthException::NO_POLICY, $e->reason() );
        }
    }

    public function testRemovedRoleStopsTheTokenWhileTheUserCacheIsStale(): void
    {
        $role = $this->assignRole( 'removed stale', array( array( 'Profile' => array( 'content' ) ) ) );
        $token = $this->agentToken();
        self::assertSame( array( 'content' ), $this->service()->verify( $token, 'stdio' )->policyProfiles() );

        // A long-running process never sees the expiry: the cached access array stays as it was.
        $role->removeUserAssignment( self::AGENT_ID );

        $this->expectException( expMcpAuthException::class );
        $this->service()->verify( $token, 'stdio' );
    }

    public function testRoleEditorOffersTheToolProfilesOfTheIni(): void
    {
        $functions = ( static function (): array
        {
            include dirname( __DIR__, 3 ) . '/modules/mcp/module.php';
            return $FunctionList;
        } )();
        $profile = $functions['use']['Profile'];
        $object = new $profile['class']( array() );
        $values = call_user_func_array( array( $object, $profile['function'] ), $profile['parameter'] );

        self::assertContains( array( 'id' => 'content', 'name' => 'content' ), $values );
        self::assertContains( array( 'id' => 'core', 'name' => 'core' ), $values );
    }
}
