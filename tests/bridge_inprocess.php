#!/usr/bin/env php
<?php
/**
 * In-process bridge test with two users: an administrator and a restricted
 * user the test creates for the run and removes afterwards.
 *
 *   php extension/expmcp/tests/bridge_inprocess.php --siteaccess=<name> [--admin=admin] [--keep]
 *
 * The siteaccess must be on [Security] AllowedSiteAccesses. The test picks
 * two subtrees directly below node 2 that hold content: the restricted user
 * gets a role that reads only the first ({allowed_node_id}); the second
 * ({forbidden_node_id}) is the one he must get nothing from. It then runs
 * the cases of the "bridge" section of tests/acceptance-cases.json through
 * expMcpBridge::call() as each user, and checks that a tool built the way
 * the servers build it still answers as before.
 *
 * What it writes, and removes again in a finally block (also when a case
 * fails): a user group below the users' top node, a user in it whose
 * password hash is random bytes (no password matches it, so nobody can sign
 * in with it; a disabled account would not do, the kernel treats a disabled
 * current user as the anonymous user), and one role.
 * --keep leaves them for inspection.
 *
 * Exit code 0 when every check passed.
 */

require __DIR__ . '/bridge_bootstrap.php';

$script = eZScript::instance( array( 'description' => 'In-process bridge test with an administrator and a restricted user.',
                                     'use-session' => false, 'use-modules' => true, 'use-extensions' => true ) );
$script->startup();
$options = $script->getOptions( '[admin:][keep]', '', array( 'admin' => 'Login of the administrator, default admin',
                                                              'keep'  => 'Leave the test user, group and role in place' ) );
$script->initialize();

const EXPMCP_BRIDGE_TEST_GROUP_REMOTE_ID = 'expmcp-bridge-test-group';
const EXPMCP_BRIDGE_TEST_ROLE            = 'expmcp bridge test';

$t        = 'expMcpBridgeTestRun';
$contract = json_decode( (string)file_get_contents( __DIR__ . '/acceptance-cases.json' ), true );
$bridge   = (array)( $contract['bridge'] ?? array() );

$t::check( 'the contract lists the bridge-safe set', ( $bridge['safe'] ?? null ) === expMcpBridge::toolNames(),
           implode( ',', (array)( $bridge['safe'] ?? array() ) ) );

$admin = eZUser::fetchByName( $options['admin'] ? (string)$options['admin'] : 'admin' );
if ( !$admin instanceof eZUser )
{
    echo "FAIL the administrator account does not exist\n";
    $script->shutdown( 1 );
}

/** Makes $user the current user of the process, as a signed-in request has it. */
function expMcpBridgeTestBecome( eZUser $user )
{
    $id = (int)$user->attribute( 'contentobject_id' );
    $GLOBALS['eZUserGlobalInstance_']      = $user;
    $GLOBALS["eZUserGlobalInstance_{$id}"] = $user;
}

/** Removes what an earlier, interrupted run may have left. */
function expMcpBridgeTestCleanup()
{
    $group = eZContentObject::fetchByRemoteID( EXPMCP_BRIDGE_TEST_GROUP_REMOTE_ID );
    if ( $group instanceof eZContentObject && $group->attribute( 'main_node_id' ) )
    {
        eZContentObjectTreeNode::removeSubtrees( array( (int)$group->attribute( 'main_node_id' ) ), false );
    }
    elseif ( $group instanceof eZContentObject )
    {
        $group->purge();
    }
    $role = eZRole::fetchByName( EXPMCP_BRIDGE_TEST_ROLE );
    if ( $role instanceof eZRole )
    {
        eZRole::removeRole( (int)$role->attribute( 'id' ) );
    }
    eZRole::expireCache();
}

expMcpBridgeTestBecome( $admin );

// Two subtrees below node 2 that hold content, as the administrator sees them.
$children = eZContentObjectTreeNode::subTreeByNodeID( array( 'Depth' => 1, 'Limitation' => array(), 'IgnoreVisibility' => false ), 2 );
$candidates = array();
foreach ( (array)$children as $child )
{
    $count = (int)$child->subTreeCount( array( 'Limitation' => array(), 'IgnoreVisibility' => false ) );
    if ( $count > 0 )
    {
        $candidates[] = array( $count, $child );
    }
}
usort( $candidates, static function ( $a, $b ) { return $b[0] <=> $a[0]; } );
if ( count( $candidates ) < 2 )
{
    echo "FAIL the test needs two visible subtrees with content below node 2\n";
    $script->shutdown( 1 );
}
$allowed   = $candidates[0][1];
$forbidden = $candidates[1][1];

$firstChild = eZContentObjectTreeNode::subTreeByNodeID( array( 'Depth' => 1, 'Limit' => 1, 'Limitation' => array() ), (int)$forbidden->attribute( 'node_id' ) );
$word = 'a';
if ( $firstChild )
{
    foreach ( preg_split( '/[^\p{L}\p{N}]+/u', (string)$firstChild[0]->attribute( 'name' ) ) as $part )
    {
        if ( mb_strlen( $part ) > 3 )
        {
            $word = $part;
            break;
        }
    }
}

// An object of the allowed subtree with relations, for the relation cases.
$relatedObjectId = (int)$allowed->attribute( 'contentobject_id' );
foreach ( (array)eZContentObjectTreeNode::subTreeByNodeID( array( 'Limit' => 300, 'Limitation' => array() ), (int)$allowed->attribute( 'node_id' ) ) as $node )
{
    $object = $node->attribute( 'object' );
    if ( $object instanceof eZContentObject
         && ( $object->relatedObjectCount( false, 0, false, array( 'AllRelations' => true ) ) > 0
              || $object->reverseRelatedObjectCount( false, 0, array( 'AllRelations' => true ) ) > 0 ) )
    {
        $relatedObjectId = (int)$object->attribute( 'id' );
        break;
    }
}

echo sprintf( "allowed subtree %d (%s), forbidden subtree %d (%s), search word '%s', related object %d\n",
              $allowed->attribute( 'node_id' ), $allowed->attribute( 'path_string' ),
              $forbidden->attribute( 'node_id' ), $forbidden->attribute( 'path_string' ), $word, $relatedObjectId );

$restricted = null;
$exit       = 1;
expMcpBridgeTestCleanup();
try
{
    // The restricted user: a group of his own below the users' top node (so
    // no role of another group reaches him), a random password hash, and one
    // role that reads the allowed subtree and its versions.
    $placement   = eZContentObjectTreeNode::fetch( (int)eZINI::instance()->variable( 'UserSettings', 'DefaultUserPlacement' ) );
    $usersTop    = $placement instanceof eZContentObjectTreeNode ? (int)$placement->attribute( 'parent_node_id' ) : 5;
    $groupObject = eZContentFunctions::createAndPublishObject( array(
        'parent_node_id'   => $usersTop,
        'class_identifier' => 'user_group',
        'creator_id'       => (int)$admin->attribute( 'contentobject_id' ),
        'remote_id'        => EXPMCP_BRIDGE_TEST_GROUP_REMOTE_ID,
        'attributes'       => array( 'name' => 'expmcp bridge test' ),
    ) );
    if ( !$groupObject instanceof eZContentObject )
    {
        throw new RuntimeException( 'could not create the test user group' );
    }
    $login      = 'expmcp_bridge_test_' . bin2hex( random_bytes( 3 ) );
    $userObject = eZContentFunctions::createAndPublishObject( array(
        'parent_node_id'   => (int)$groupObject->attribute( 'main_node_id' ),
        'class_identifier' => 'user',
        'creator_id'       => (int)$admin->attribute( 'contentobject_id' ),
        'attributes'       => array(
            'first_name'   => 'expmcp',
            'last_name'    => 'bridge test',
            'user_account' => $login . '|' . $login . '@example.invalid|' . bin2hex( random_bytes( 16 ) ) . '|md5_user|1',
        ),
    ) );
    $restricted = $userObject instanceof eZContentObject ? eZUser::fetch( (int)$userObject->attribute( 'id' ) ) : null;
    if ( !$restricted instanceof eZUser )
    {
        throw new RuntimeException( 'could not create the restricted test user' );
    }

    $role = eZRole::create( EXPMCP_BRIDGE_TEST_ROLE );
    $role->store();
    $subtree = array( 'Subtree' => array( (string)$allowed->attribute( 'path_string' ) ) );
    $role->appendPolicy( 'content', 'read', $subtree );
    $role->appendPolicy( 'content', 'versionread', $subtree );
    $role->assignToUser( (int)$restricted->attribute( 'contentobject_id' ) );
    eZRole::expireCache();
    $restricted = eZUser::fetch( (int)$restricted->attribute( 'contentobject_id' ) );

    expMcpBridgeTestBecome( $restricted );
    $t::check( 'the restricted user is the current user', (int)eZUser::currentUser()->attribute( 'contentobject_id' ) === (int)$restricted->attribute( 'contentobject_id' ) );
    $readAccess = $restricted->hasAccessTo( 'content', 'read' );
    $t::check( 'the restricted user reads with a limitation', ( $readAccess['accessWord'] ?? '' ) === 'limited',
               (string)( $readAccess['accessWord'] ?? '?' ) );
    $t::check( 'the restricted user has no administration policy', !in_array( $restricted->hasAccessTo( 'url', 'list' )['accessWord'] ?? 'no', array( 'yes', 'limited' ), true ) );

    $userIds = array( 'admin' => (int)$admin->attribute( 'contentobject_id' ), 'restricted' => (int)$restricted->attribute( 'contentobject_id' ) );
    $users   = array( 'admin' => $admin, 'restricted' => $restricted );
    $showHidden = eZINI::instance( 'site.ini' )->variable( 'SiteAccessSettings', 'ShowHiddenNodes' ) === 'true';

    $placeholders = array(
        '{allowed_node_id}'           => (int)$allowed->attribute( 'node_id' ),
        '{forbidden_node_id}'         => (int)$forbidden->attribute( 'node_id' ),
        '{forbidden_object_id}'       => (int)$forbidden->attribute( 'contentobject_id' ),
        '{forbidden_path}'            => '/' . ltrim( (string)$forbidden->urlAlias(), '/' ),
        '{allowed_path}'              => '/' . ltrim( (string)$allowed->urlAlias(), '/' ),
        '{forbidden_child_word}'      => $word,
        '{allowed_related_object_id}' => $relatedObjectId,
        '{restricted_user_id}'        => $userIds['restricted'],
    );
    $fill = static function ( $value ) use ( &$fill, $placeholders ) {
        if ( is_array( $value ) )
        {
            return array_map( $fill, $value );
        }
        return is_string( $value ) && array_key_exists( $value, $placeholders ) ? $placeholders[$value] : $value;
    };

    $forbiddenPath = (string)$forbidden->attribute( 'path_string' );
    $readable = static function ( array $row ) use ( $userIds, $showHidden ) {
        if ( !empty( $row['node_id'] ) )
        {
            $node = eZContentObjectTreeNode::fetch( (int)$row['node_id'] );
            return $node instanceof eZContentObjectTreeNode
                && ( $showHidden || !(int)$node->attribute( 'is_invisible' ) )
                && (int)$node->checkAccess( 'read', false, false, false, false, $userIds['restricted'] ) === 1;
        }
        if ( !empty( $row['object_id'] ) )
        {
            $object = eZContentObject::fetch( (int)$row['object_id'] );
            return $object instanceof eZContentObject
                && (int)$object->checkAccess( 'read', false, false, false, false, $userIds['restricted'] ) === 1;
        }
        return false;
    };
    $outside = static function ( array $row ) use ( $forbiddenPath ) {
        $path = $row['path_string'] ?? null;
        if ( $path === null && !empty( $row['node_id'] ) )
        {
            $node = eZContentObjectTreeNode::fetch( (int)$row['node_id'] );
            $path = $node instanceof eZContentObjectTreeNode ? (string)$node->attribute( 'path_string' ) : '';
        }
        return $path === null || !str_starts_with( (string)$path, $forbiddenPath );
    };

    foreach ( (array)( $bridge['cases'] ?? array() ) as $case )
    {
        $who = (string)$case['user'];
        expMcpBridgeTestBecome( $users[$who] );
        $label = "[{$who}] {$case['tool']}: {$case['name']}";
        try
        {
            $answer = expMcpBridge::call( $case['tool'], (array)$fill( $case['arguments'] ?? array() ) );
        }
        catch ( Throwable $e )
        {
            $t::check( $label, false, get_class( $e ) . ': ' . $e->getMessage() );
            continue;
        }
        $answer = is_array( $answer ) ? $answer : array( 'result' => $answer );
        $expect = (array)$fill( $case['expect'] ?? array() );
        $ok     = true;
        $why    = array();

        if ( array_key_exists( 'error', $expect ) && (bool)$expect['error'] !== isset( $answer['error'] ) )
        {
            $ok    = false;
            $why[] = isset( $answer['error'] ) ? 'error: ' . $answer['error'] : 'no error';
        }
        if ( isset( $expect['error_contains'] ) && !str_contains( (string)( $answer['error'] ?? '' ), (string)$expect['error_contains'] ) )
        {
            $ok    = false;
            $why[] = 'error does not contain ' . $expect['error_contains'];
        }
        foreach ( (array)( $expect['equals'] ?? array() ) as $key => $value )
        {
            if ( !array_key_exists( $key, $answer ) || $answer[$key] !== $value )
            {
                $ok    = false;
                $why[] = "{$key}=" . json_encode( $answer[$key] ?? '(missing)' ) . ', expected ' . json_encode( $value );
            }
        }
        foreach ( (array)( $expect['min'] ?? array() ) as $key => $value )
        {
            if ( (int)( $answer[$key] ?? -1 ) < (int)$value )
            {
                $ok    = false;
                $why[] = "{$key}=" . json_encode( $answer[$key] ?? '(missing)' ) . " < {$value}";
            }
        }
        foreach ( array( 'rows_readable' => $readable, 'rows_outside_forbidden' => $outside ) as $kind => $test )
        {
            if ( !isset( $expect[$kind] ) )
            {
                continue;
            }
            foreach ( (array)( $answer[$expect[$kind]] ?? array() ) as $row )
            {
                if ( !$test( (array)$row ) )
                {
                    $ok    = false;
                    $why[] = "{$kind}: " . json_encode( $row );
                    break;
                }
            }
        }
        $t::check( $label, $ok, implode( '; ', $why ) );
    }

    // The servers' construction does not change: the same tool built as the
    // stdio server builds it still reads the whole installation, even with
    // the restricted user as the process's current user.
    expMcpBridgeTestBecome( $restricted );
    $serverIni = eZINI::instance( 'expmcp.ini' );
    $served    = new expMcpContentTool( new expMcpSecurity( $serverIni, false, 'stdio' ), new Psr\Log\NullLogger(),
                                        expMcpToolBase::currentSiteAccessName(), $serverIni );
    $answer = $served->runGet( (int)$forbidden->attribute( 'node_id' ) );
    $t::check( 'server construction: exp_content_get answers as before (no bridge filter)', !isset( $answer['error'] )
               && ( $answer['node_id'] ?? null ) === (int)$forbidden->attribute( 'node_id' ) );
    $versions = new expMcpContentVersionsTool( new expMcpSecurity( $serverIni, false, 'stdio' ), new Psr\Log\NullLogger(),
                                               expMcpToolBase::currentSiteAccessName(), $serverIni );
    $answer = $versions->run( 'list', null, (int)$forbidden->attribute( 'contentobject_id' ) );
    $t::check( 'server construction: exp_content_versions answers as before', !isset( $answer['error'] ) && ( $answer['total'] ?? 0 ) >= 1 );

    // A bridge tool built by hand behaves like the facade.
    $bridged = expMcpContentTool::forBridge();
    $answer  = $bridged->runQuery( (int)$forbidden->attribute( 'node_id' ) );
    $t::check( 'forBridge(): the restricted user gets nothing below the forbidden subtree', ( $answer['total'] ?? -1 ) === 0 );
    expMcpBridgeTestBecome( $admin );
    $answer = $bridged->runQuery( (int)$forbidden->attribute( 'node_id' ) );
    $t::check( 'forBridge(): the same object answers the next current user (admin) for himself', ( $answer['total'] ?? 0 ) > 0 );

    $exit = 0;
}
catch ( Throwable $e )
{
    $t::check( 'test setup', false, get_class( $e ) . ': ' . $e->getMessage() );
}
finally
{
    expMcpBridgeTestBecome( $admin );
    if ( $options['keep'] )
    {
        echo "NOTE --keep: the test group (remote id " . EXPMCP_BRIDGE_TEST_GROUP_REMOTE_ID . ") and the role '" . EXPMCP_BRIDGE_TEST_ROLE . "' stay\n";
    }
    else
    {
        expMcpBridgeTestCleanup();
        $leftUser = $restricted instanceof eZUser ? eZUser::fetch( (int)$restricted->attribute( 'contentobject_id' ) ) : null;
        $t::check( 'cleanup: the test user is gone', !$leftUser instanceof eZUser );
        $t::check( 'cleanup: the test group is gone', !eZContentObject::fetchByRemoteID( EXPMCP_BRIDGE_TEST_GROUP_REMOTE_ID ) instanceof eZContentObject );
        $t::check( 'cleanup: the test role is gone', !eZRole::fetchByName( EXPMCP_BRIDGE_TEST_ROLE ) instanceof eZRole );
    }
}

$script->shutdown( $t::finish() );
