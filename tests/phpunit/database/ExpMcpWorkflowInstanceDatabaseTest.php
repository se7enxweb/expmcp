<?php
require_once __DIR__ . '/expMcpDatabaseTestCase.php';
#[\PHPUnit\Framework\Attributes\Group('database')]
/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * exp_workflow_instance_write against a throwaway database with expworkflow's tables: the tool, the write guard, the
 * audit store, the engine and the repository are the real ones. Two accounts vote through the tool, each with a guard
 * of its own (the tool acts as the account of its guard), and the tables are read back.
 *
 * @group database
 */
class ExpMcpWorkflowInstanceDatabaseTest extends expMcpDatabaseTestCase
{
    private const ADMIN_ID = 14;
    private const VOTER_ID = 990021;
    private const VOTER_LOGIN = 'mcp_wf_voter';
    private const ROLE_NAME = 'MCP workflow voter test';
    private const SITEACCESS = 'wf_test';

    private eZContentObject $object;

    /** The user that was current before setUp(), put back by tearDown(). */
    private ?eZUser $previousUser = null;

    /** @var array<string,array{bool,mixed}> [Security] settings as they were before toolFor() changed them */
    private array $previousSecurity = array();

    protected function setUp(): void
    {
        // expworkflow's settings append to those of expqueue; loading re-reads the settings, which parent::setUp()
        // points to the throwaway database again
        $loaded = false;
        foreach ( array( 'expqueue', 'expworkflow' ) as $extension )
        {
            $loaded = ezpExtensionHelper::load( $extension ) || $loaded;
        }
        if ( $loaded )
        {
            ezpEvent::resetInstance();
            ezpEvent::getInstance()->registerEventListeners();
            unset( $GLOBALS['eZCollaborationHandlerObjectCache'] );
        }
        parent::setUp();
        $this->previousUser     = eZUser::currentUser();
        $this->previousSecurity = array();
        self::assertTrue( class_exists( 'expWorkflowSchema' ), 'expworkflow is not loadable in the expmcp database base' );

        $db = eZDB::instance();
        list( , $errors ) = expWorkflowSchema::ensure( $db );
        self::assertSame( array(), $errors );
        foreach ( array( 'expwf_instance', 'expwf_history', 'expwf_vote', 'expwf_reviewer', 'expwf_binding', 'expwf_definition' ) as $table )
        {
            $db->query( 'DELETE FROM ' . $table );
        }
        $this->ensureLanguage( 'eng-GB' );
        $this->ensureLanguage( eZContentObject::defaultLanguage() );
        expWorkflowStateSync::resetCache();

        $this->createVoter();
        eZUser::setCurrentlyLoggedInUser( eZUser::fetch( self::ADMIN_ID ), self::ADMIN_ID, eZUser::NO_SESSION_REGENERATE );
        $class = eZContentClass::fetchByIdentifier( 'folder' );
        self::assertNotNull( $class, 'the clean data holds the folder class' );
        $this->object = eZContentObject::createWithNodeAssignment( eZContentObjectTreeNode::fetch( 2 ), (int)$class->attribute( 'id' ), 'eng-GB' );
        $this->object->setAttribute( 'section_id', 1 );
        $this->object->store();
    }

    protected function tearDown(): void
    {
        $ini = eZINI::instance( 'expmcp.ini' );
        foreach ( $this->previousSecurity as $name => list( $existed, $value ) )
        {
            if ( $existed )
            {
                $ini->setVariable( 'Security', $name, $value );
            }
            else
            {
                $ini->removeSetting( 'Security', $name );
            }
        }
        $this->previousSecurity = array();
        if ( $this->previousUser instanceof eZUser )
        {
            eZUser::setCurrentlyLoggedInUser( $this->previousUser, (int)$this->previousUser->attribute( 'contentobject_id' ), eZUser::NO_SESSION_REGENERATE );
        }
        parent::tearDown();
    }

    private function ensureLanguage( string $locale ): void
    {
        if ( $locale === '' || eZContentLanguage::fetchByLocale( $locale ) instanceof eZContentLanguage )
        {
            return;
        }
        self::assertInstanceOf( eZContentLanguage::class, eZContentLanguage::addLanguage( $locale, $locale ) );
        eZContentLanguage::expireCache();
        eZContentLanguage::clearPrioritizedLanguages();
    }

    /** A second account that may fire transitions and read content, through a role of its own. */
    private function createVoter(): void
    {
        $db = eZDB::instance();
        foreach ( eZRole::fetchList() as $role )
        {
            if ( (string)$role->attribute( 'name' ) === self::ROLE_NAME )
            {
                $role->removeThis();
            }
        }
        $db->query( 'DELETE FROM ezuser_role WHERE contentobject_id = ' . self::VOTER_ID );
        $db->query( 'DELETE FROM ezuser WHERE contentobject_id = ' . self::VOTER_ID );
        $db->query( 'DELETE FROM ezuser_setting WHERE user_id = ' . self::VOTER_ID );

        $user = eZUser::create( self::VOTER_ID );
        $user->setAttribute( 'login', self::VOTER_LOGIN );
        $user->setAttribute( 'email', 'voter@example.org' );
        $user->setAttribute( 'password_hash', '' );
        $user->setAttribute( 'password_hash_type', 0 );
        $user->store();
        eZUserSetting::create( self::VOTER_ID, 1 )->store();

        $role = eZRole::create( self::ROLE_NAME );
        $role->store();
        $role->appendPolicy( 'expworkflow', 'transition' );
        $role->appendPolicy( 'content', 'read' );
        $role->assignToUser( self::VOTER_ID );
        eZRole::expireCache();
        eZUser::purgeUserCacheByUserId( self::VOTER_ID );
    }

    private function definition(): expWorkflowDefinition
    {
        return new expWorkflowDefinition( array(
            'identifier' => 'editorial', 'name' => 'Editorial review', 'start' => 'draft',
            'stages' => array(
                array( 'id' => 'draft', 'name' => 'Draft', 'kind' => 'draft' ),
                array( 'id' => 'review', 'name' => 'In review', 'kind' => 'waiting' ),
                array( 'id' => 'live', 'name' => 'Live', 'kind' => 'published' ),
            ),
            'transitions' => array(
                array( 'id' => 'approve', 'from' => 'review', 'to' => 'live', 'by' => 'person', 'quorum' => array( 'min' => 2 ) ),
                array( 'id' => 'reject', 'from' => 'review', 'to' => 'draft', 'by' => 'person', 'veto' => true ),
            ),
        ) );
    }

    /** Stores the definition and starts a running instance of it in the stage review; returns the instance. */
    private function startInstance(): expWorkflowInstance
    {
        $definition = $this->definition();
        expWorkflowStateSync::ensure( $definition );
        $db = eZDB::instance();
        $db->query( "INSERT INTO expwf_definition (identifier, def_version, status, name, body, creator_id, created, modified) VALUES ('editorial', 1, 'published', 'Editorial review', '"
            . $db->escapeString( $definition->toJson() ) . "', " . self::ADMIN_ID . ', 1000, 1000)' );
        $definitionId = (int)$db->lastSerialID( 'expwf_definition', 'id' );

        $instance               = new expWorkflowInstance();
        $instance->uuid         = 'wf-mcp-db-instance';
        $instance->definitionId = $definitionId;
        $instance->objectId     = (int)$this->object->attribute( 'id' );
        $instance->version      = (int)$this->object->attribute( 'current_version' );
        $instance->stage        = 'review';
        $instance->status       = 'running';
        $instance->entered      = 1990;
        $instance->created      = 1900;
        $instance->modified     = 2000;

        return ( new expWorkflowDbInstanceRepository() )->insert( $instance );
    }

    /** The tool with the real write guard of the account $login and an audit store of its own. */
    private function toolFor( string $login ): array
    {
        $ini = eZINI::instance( 'expmcp.ini' );
        foreach ( array( 'AllowedSiteAccesses', 'AllowWrite', 'WriteUserLogin' ) as $name )
        {
            if ( !isset( $this->previousSecurity[$name] ) )
            {
                $existed = $ini->hasVariable( 'Security', $name );
                $this->previousSecurity[$name] = array( $existed, $existed ? $ini->variable( 'Security', $name ) : null );
            }
        }
        $ini->setVariable( 'Security', 'AllowedSiteAccesses', array( self::SITEACCESS ) );
        $ini->setVariable( 'Security', 'AllowWrite', 'true' );
        $ini->setVariable( 'Security', 'WriteUserLogin', $login );
        $security = new expMcpSecurity( $ini, true, 'stdio' );
        $store    = new expMcpAuditStore( self::SITEACCESS, $ini );
        $guard    = new expMcpWriteGuard( $security, new Psr\Log\NullLogger() );
        $guard->setAuditStore( $store );

        return array( new expMcpWorkflowInstanceWriteTool( $security, new Psr\Log\NullLogger(), self::SITEACCESS, $ini, $guard ), $store );
    }

    private function modifiedOf( string $uuid ): int
    {
        return (int)eZDB::instance()->arrayQuery( "SELECT modified FROM expwf_instance WHERE uuid = '" . $uuid . "'" )[0]['modified'];
    }

    /** @return array expwf_instance row */
    private function row( string $uuid ): array
    {
        return eZDB::instance()->arrayQuery( "SELECT * FROM expwf_instance WHERE uuid = '" . $uuid . "'" )[0];
    }

    public function testTwoVotersThroughTheToolFireTheTransition(): void
    {
        $instance = $this->startInstance();
        $uuid     = $instance->uuid;
        $id       = (int)$instance->id;
        $db       = eZDB::instance();
        $admin    = eZUser::fetch( self::ADMIN_ID )->attribute( 'login' );

        // First vote: recorded, the instance stays in review.
        list( $first, $firstStore ) = $this->toolFor( $admin );
        $answer1 = $first->run( 'transition', $uuid, 'approve', 'review', 2000, 'looks fine' );
        self::assertTrue( $answer1['performed'], (string)( $answer1['error'] ?? '' ) );
        self::assertSame( 'voted', $answer1['outcome'] );
        self::assertSame( 1, $answer1['votes'] );
        self::assertSame( 2, $answer1['needed'] );
        self::assertSame( 'review', $answer1['stage'] );
        self::assertSame( self::SITEACCESS, $answer1['siteaccess'] );
        self::assertSame( 'review', $this->row( $uuid )['stage'] );
        self::assertSame( 'running', $this->row( $uuid )['status'] );
        $votes = $db->arrayQuery( 'SELECT user_id, stage, transition FROM expwf_vote WHERE instance_id = ' . $id );
        self::assertCount( 1, $votes );
        self::assertSame( self::ADMIN_ID, (int)$votes[0]['user_id'] );
        self::assertSame( 'approve', $votes[0]['transition'] );

        // The audit names instance, transition, stage and outcome from the real tool, never the comment.
        $actions = $firstStore->takeActions();
        self::assertCount( 1, $actions );
        self::assertSame( 'workflow.transition', $actions[0]['action'] );
        self::assertSame( $uuid, $actions[0]['details']['instance'] );
        self::assertSame( 'approve', $actions[0]['details']['transition'] );
        self::assertSame( 'review', $actions[0]['details']['stage'] );
        self::assertSame( 'voted', $actions[0]['details']['outcome'] );
        self::assertStringNotContainsString( 'looks fine', json_encode( $actions ) );

        // The same account again does not count twice, and the engine says why.
        $again = $first->run( 'transition', $uuid, 'approve', 'review', $answer1['modified'] );
        self::assertFalse( $again['performed'] );
        self::assertSame( 'already_voted', $again['code'] );
        self::assertSame( 'review', $this->row( $uuid )['stage'] );
        self::assertSame( 1, (int)$db->arrayQuery( 'SELECT COUNT(*) AS n FROM expwf_vote WHERE instance_id = ' . $id )[0]['n'] );
        self::assertSame( 'refused', $firstStore->takeActions()[0]['details']['outcome'] );

        // Second vote by another account: the quorum is met, the transition fires.
        list( $second, $secondStore ) = $this->toolFor( self::VOTER_LOGIN );
        $answer2 = $second->run( 'transition', $uuid, 'approve', 'review', $answer1['modified'] );
        self::assertTrue( $answer2['performed'], (string)( $answer2['error'] ?? '' ) );
        self::assertSame( 'fired', $answer2['outcome'] );
        self::assertSame( 'live', $answer2['stage'] );
        self::assertSame( 'live', $this->row( $uuid )['stage'] );
        self::assertSame( $answer2['modified'], $this->modifiedOf( $uuid ) );

        $actions = $secondStore->takeActions();
        self::assertSame( 'fired', $actions[0]['details']['outcome'] );
        self::assertSame( 'approve', $actions[0]['details']['transition'] );

        // The history holds the vote of the first account and the firing by the second.
        $history = $db->arrayQuery( 'SELECT * FROM expwf_history WHERE instance_id = ' . $id . ' ORDER BY id ASC' );
        self::assertNotEmpty( $history );
        $users = array_map( static fn( array $r ): int => (int)$r['user_id'], $history );
        self::assertContains( self::ADMIN_ID, $users );
        self::assertContains( self::VOTER_ID, $users );
        $kinds = array_column( $history, 'kind' );
        self::assertContains( 'vote', $kinds );
        self::assertContains( 'fire', $kinds );
        $last = end( $history );
        self::assertSame( 'fire', $last['kind'] );
        self::assertSame( 'live', $last['to_stage'] );

        // Nothing about the accounts is in the answers.
        $encoded = json_encode( array( $answer1, $again, $answer2 ) );
        foreach ( array( $admin, self::VOTER_LOGIN, 'voter@example.org' ) as $secret )
        {
            self::assertStringNotContainsString( $secret, $encoded );
        }
    }
}
