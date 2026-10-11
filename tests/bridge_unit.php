#!/usr/bin/env php
<?php
/**
 * Unit tests of the in-process bridge seam. Reads settings and class
 * metadata only; writes nothing.
 *
 *   php extension/expmcp/tests/bridge_unit.php --siteaccess=<name>
 *
 * Checks: the tool base builds without a security object or logger and in
 * bridge mode runs as the current user and never writes; the declared
 * bridge-safe set is exactly the audited one; every declaration names real
 * methods whose parameters cover the input schema; tools that are not
 * bridge-safe are refused; tools built as the servers build them keep
 * bridge mode off. Exit code 0 when everything passed.
 */

require __DIR__ . '/bridge_bootstrap.php';

$script = eZScript::instance( array( 'description' => 'Unit tests of the expmcp in-process bridge seam.',
                                     'use-session' => false, 'use-modules' => true, 'use-extensions' => true ) );
$script->startup();
$script->getOptions( '', '', array() );
$script->initialize();

$t = 'expMcpBridgeTestRun';

// The audited set (doc/bridge.md). A change here is a security decision.
$expected = array(
    'exp_access_check', 'exp_class_describe', 'exp_class_list', 'exp_content_get', 'exp_content_meta',
    'exp_content_query', 'exp_content_relations', 'exp_content_versions', 'exp_search', 'exp_url',
);
$names = expMcpBridge::toolNames();
$t::check( 'the bridge-safe set is the audited one', $names === $expected, implode( ',', $names ) );

foreach ( expMcpBridge::tools() as $name => $spec )
{
    $t::check( "{$name}: method {$spec['class']}::{$spec['method']} exists", method_exists( $spec['class'], $spec['method'] ) );
    $description = expMcpBridge::description( $name );
    $schema      = expMcpBridge::inputSchema( $name );
    $t::check( "{$name}: description and schema", $description !== '' && ( $schema['type'] ?? '' ) === 'object' );

    $parameters = array();
    $required   = array();
    foreach ( ( new ReflectionMethod( $spec['class'], $spec['method'] ) )->getParameters() as $parameter )
    {
        $parameters[] = $parameter->getName();
        if ( !$parameter->isDefaultValueAvailable() )
        {
            $required[] = $parameter->getName();
        }
    }
    $properties = array_keys( (array)( $schema['properties'] ?? array() ) );
    $t::check( "{$name}: every schema property is a method parameter", array_diff( $properties, $parameters ) === array(),
               implode( ',', array_diff( $properties, $parameters ) ) );
    $t::check( "{$name}: every parameter without default is required by the schema",
               array_diff( $required, (array)( $schema['required'] ?? array() ) ) === array() );

    $tool = expMcpBridge::tool( $name );
    $t::check( "{$name}: built in bridge mode", $tool instanceof expMcpToolBase && $tool->runsAsCurrentUser() );
}

// Construction without a security object and logger.
$bare = new expMcpContentTool();
$read = static function ( $object, $property ) {
    $p = new ReflectionProperty( $object, $property );
    $p->setAccessible( true );
    return $p->getValue( $object );
};
$call = static function ( $object, $method, array $args = array() ) {
    $m = new ReflectionMethod( $object, $method );
    $m->setAccessible( true );
    return $m->invokeArgs( $object, $args );
};
$t::check( 'bare construction: a security gate', $read( $bare, 'security' ) instanceof expMcpSecurity );
$t::check( 'bare construction: the security gate never writes', !$read( $bare, 'security' )->writeEnabled() );
$t::check( 'bare construction: a logger that drops everything', $read( $bare, 'logger' ) instanceof Psr\Log\NullLogger );
$t::check( 'bare construction: the current siteaccess', $read( $bare, 'siteAccess' ) === expMcpToolBase::currentSiteAccessName() );
$t::check( 'bare construction: expmcp.ini', $read( $bare, 'ini' ) === eZINI::instance( 'expmcp.ini' ) );
$t::check( 'bare construction: bridge mode is off until asked for', !$bare->runsAsCurrentUser() );
$reasons = $read( $bare, 'security' )->writeBlockedReasons();
$t::check( 'the bridge transport names itself as read-only', (bool)preg_grep( '/bridge are read-only/', $reasons ), implode( '; ', $reasons ) );

// Bridge mode never writes, even with a write guard handed in.
$bridged = expMcpContentTool::forBridge();
$t::check( 'forBridge(): bridge mode on', $bridged->runsAsCurrentUser() );
$t::check( 'forBridge(): no write guard', $read( $bridged, 'writeGuard' ) === null );
$t::throws( 'bridge mode: assertWritable() refuses', static function () use ( $call, $bridged ) {
    $call( $bridged, 'assertWritable', array( 'test' ) );
}, RuntimeException::class );

// The servers' construction is unchanged: bridge mode off, all nodes counted.
$serverIni = eZINI::instance( 'expmcp.ini' );
$served = new expMcpContentTool( new expMcpSecurity( $serverIni, false, 'stdio' ), new Psr\Log\NullLogger(),
                                 expMcpToolBase::currentSiteAccessName(), $serverIni );
$t::check( 'server construction: bridge mode off', !$served->runsAsCurrentUser() );
$t::check( 'server construction: hidden nodes count as before', $call( $served, 'showsHiddenNodes' ) === true );

// Refusals.
foreach ( array( 'exp_fetch', 'exp_content_write', 'exp_service', 'exp_render', 'exp_solr_query', 'exp_user_get', 'exp_nonexistent' ) as $name )
{
    $t::check( "{$name} is not bridge-safe", !expMcpBridge::isBridgeSafe( $name ) );
    $t::throws( "{$name}: call() refuses", static function () use ( $name ) {
        expMcpBridge::call( $name, array() );
    }, InvalidArgumentException::class );
}
foreach ( array( 'expMcpFetchTool', 'expMcpSolrQueryTool', 'expMcpServiceTool', 'expMcpRenderTool', 'expMcpSystemInfoTool' ) as $class )
{
    $t::throws( "{$class}::forBridge() refuses", static function () use ( $class ) {
        $class::forBridge();
    }, RuntimeException::class );
}
$t::throws( 'call(): an unknown argument is refused', static function () {
    expMcpBridge::call( 'exp_class_list', array( 'nonsense' => 1 ) );
}, InvalidArgumentException::class );
$t::throws( 'call(): a missing required argument is refused', static function () {
    expMcpBridge::call( 'exp_search', array() );
}, InvalidArgumentException::class );

$script->shutdown( $t::finish() );
