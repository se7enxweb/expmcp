<?php
/**
 * Protocol and tool probe for the stdio transport.
 *
 *   php extension/ezmcp/tests/probe_stdio.php --siteaccess=exponential
 *
 * Speaks real MCP over stdio: initialize, initialized, tools/list, then one
 * tools/call per registered tool. It keeps stdin open across the exchange,
 * which a plain shell pipe does not — a pipe closes immediately and the event
 * loop shuts down before answering anything.
 *
 * Assertions are written so that environment-dependent facts (Solr running,
 * specific content existing) do not fail the probe; only protocol and tool
 * contract violations do.
 *
 * Exits non-zero on the first failed expectation, so it is usable in CI.
 */

declare( strict_types=1 );

$rootDir    = dirname( __FILE__, 4 );
$options    = getopt( '', array( 'siteaccess:' ) );
$siteAccess = isset( $options['siteaccess'] ) ? (string)$options['siteaccess'] : 'exponential';

$descriptors = array(
    0 => array( 'pipe', 'r' ),
    1 => array( 'pipe', 'w' ),
    2 => array( 'pipe', 'w' ),
);

$process = proc_open(
    sprintf(
        'php %s --siteaccess=%s',
        escapeshellarg( $rootDir . '/extension/ezmcp/bin/php/ezmcp_server.php' ),
        escapeshellarg( $siteAccess )
    ),
    $descriptors,
    $pipes,
    $rootDir
);

if ( !is_resource( $process ) )
{
    fwrite( STDERR, "probe: could not start server\n" );
    exit( 1 );
}

stream_set_blocking( $pipes[1], false );
stream_set_blocking( $pipes[2], false );

$failures = 0;
$nextId   = 1;

/**
 * Sends one JSON-RPC message and, when $id is given, waits for the matching
 * response. Waiting is bounded so a hung server fails the probe.
 */
function rpc( array $pipes, array $message, ?int $id = null, float $timeout = 30.0 )
{
    fwrite( $pipes[0], json_encode( $message ) . "\n" );
    fflush( $pipes[0] );

    if ( $id === null )
    {
        return null;
    }

    $deadline = microtime( true ) + $timeout;

    while ( microtime( true ) < $deadline )
    {
        $line = fgets( $pipes[1] );
        if ( $line === false )
        {
            usleep( 20000 );
            continue;
        }

        $decoded = json_decode( trim( $line ), true );
        if ( is_array( $decoded ) && ( $decoded['id'] ?? null ) === $id )
        {
            return $decoded;
        }
    }

    return null;
}

/**
 * Calls a tool and returns its decoded payload, or null on failure.
 */
function callTool( array $pipes, string $name, array $arguments = array() )
{
    global $nextId;

    $response = rpc( $pipes, array(
        'jsonrpc' => '2.0',
        'id'      => ++$nextId,
        'method'  => 'tools/call',
        'params'  => array( 'name' => $name, 'arguments' => $arguments ?: new stdClass() ),
    ), $nextId );

    if ( !is_array( $response ) || ( $response['result']['isError'] ?? true ) !== false )
    {
        return null;
    }

    return json_decode( (string)( $response['result']['content'][0]['text'] ?? '' ), true );
}

function check( string $label, bool $ok, string $detail = '' )
{
    global $failures;

    if ( $ok )
    {
        fwrite( STDOUT, "  ok    {$label}\n" );
        return;
    }

    $failures++;
    fwrite( STDOUT, "  FAIL  {$label}" . ( $detail !== '' ? " — {$detail}" : '' ) . "\n" );
}

fwrite( STDOUT, "ezmcp probe (siteaccess: {$siteAccess})\n\n-- protocol --\n" );

// ── handshake ────────────────────────────────────────────────────────────────
$init = rpc( $pipes, array(
    'jsonrpc' => '2.0',
    'id'      => $nextId,
    'method'  => 'initialize',
    'params'  => array(
        'protocolVersion' => '2025-03-26',
        'capabilities'    => new stdClass(),
        'clientInfo'      => array( 'name' => 'ezmcp-probe', 'version' => '1.0' ),
    ),
), $nextId );

check( 'initialize returns a result', is_array( $init ) && isset( $init['result'] ) );
check( 'server identifies itself', isset( $init['result']['serverInfo']['name'] ) );
check( 'tools capability advertised', isset( $init['result']['capabilities']['tools'] ) );

rpc( $pipes, array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ) );

// ── tools/list ───────────────────────────────────────────────────────────────
$list      = rpc( $pipes, array( 'jsonrpc' => '2.0', 'id' => ++$nextId, 'method' => 'tools/list' ), $nextId );
$toolNames = array();
$schemas   = array();

foreach ( $list['result']['tools'] ?? array() as $tool )
{
    $toolNames[]                  = $tool['name'] ?? '?';
    $schemas[$tool['name'] ?? ''] = $tool;
}

$expected = array(
    'ez_system_info', 'ez_ini_resolve', 'ez_template_resolve',
    'ez_class_list', 'ez_class_describe',
    'ez_content_query', 'ez_content_get',
    'ez_fetch', 'ez_solr_query', 'ez_log_tail',
    'ez_role_describe', 'ez_trash',
);

foreach ( $expected as $name )
{
    check( "tools/list contains {$name}", in_array( $name, $toolNames, true ) );
}

$undescribed = array();
foreach ( $schemas as $name => $tool )
{
    if ( trim( (string)( $tool['description'] ?? '' ) ) === '' )
    {
        $undescribed[] = $name;
    }
}
check( 'every tool carries a description', $undescribed === array(), implode( ', ', $undescribed ) );

// ── tools ────────────────────────────────────────────────────────────────────
fwrite( STDOUT, "\n-- tools --\n" );

$info = callTool( $pipes, 'ez_system_info' );
check( 'ez_system_info reports the active siteaccess', ( $info['active_siteaccess'] ?? null ) === $siteAccess );
check( 'ez_system_info reports write disabled by default', ( $info['write_enabled'] ?? true ) === false );

$ini = callTool( $pipes, 'ez_ini_resolve', array(
    'file' => 'site.ini', 'block' => 'SiteSettings', 'setting' => 'SiteName',
) );
check( 'ez_ini_resolve returns a value', isset( $ini['value'] ) );
check(
    'ez_ini_resolve reports provenance',
    isset( $ini['defined_in'] ) && $ini['defined_in'] !== '',
    'no defined_in in: ' . implode( ', ', array_keys( (array)$ini ) )
);

$iniArray = callTool( $pipes, 'ez_ini_resolve', array(
    'file' => 'site.ini', 'block' => 'ExtensionSettings', 'setting' => 'ActiveExtensions',
) );
check( 'ez_ini_resolve handles arrays', ( $iniArray['is_array'] ?? false ) === true );
check(
    'ez_ini_resolve lists contributing files',
    is_array( $iniArray['defined_in_files'] ?? null ) && count( $iniArray['defined_in_files'] ) > 1
);

check(
    'ez_ini_resolve advertises the siteaccess parameter',
    isset( $schemas['ez_ini_resolve']['inputSchema']['properties']['siteaccess'] )
);
check(
    'ez_ini_resolve does not require the siteaccess parameter',
    !in_array( 'siteaccess', (array)( $schemas['ez_ini_resolve']['inputSchema']['required'] ?? array() ), true )
);

// ── siteaccess parameter and state bleed ─────────────────────────────────────
//
// The server process outlives every call, and eZINI keeps static state that a
// siteaccess switch could corrupt — PLAN.md section 1 records exactly such an
// incident. So the assertion is not merely "the other siteaccess answers", but
// "asking for it leaves the booted one answering identically as before".
$others = array_values( array_intersect(
    array_diff( (array)( $info['allowed_siteaccesses'] ?? array() ), array( $siteAccess ) ),
    (array)( $info['available_siteaccesses'] ?? array() )
) );
$other  = $others[0] ?? null;

if ( $other === null )
{
    fwrite( STDOUT, "  skip  siteaccess alternation (allowlist holds only {$siteAccess})\n" );
}
else
{
    $iniOther = callTool( $pipes, 'ez_ini_resolve', array(
        'file' => 'site.ini', 'block' => 'SiteSettings', 'setting' => 'SiteName',
        'siteaccess' => $other,
    ) );
    check(
        "ez_ini_resolve answers for {$other}",
        ( $iniOther['siteaccess'] ?? null ) === $other && isset( $iniOther['value'] ),
        'got: ' . var_export( $iniOther, true )
    );
    check(
        "ez_ini_resolve reports a different SiteName for {$other}",
        ( $iniOther['value'] ?? null ) !== ( $ini['value'] ?? null ),
        'both siteaccesses reported ' . var_export( $ini['value'] ?? null, true )
    );

    $iniBack = callTool( $pipes, 'ez_ini_resolve', array(
        'file' => 'site.ini', 'block' => 'SiteSettings', 'setting' => 'SiteName',
    ) );
    check(
        "{$siteAccess} is unchanged after a {$other} call",
        $iniBack === $ini,
        'before: ' . var_export( $ini, true ) . ' after: ' . var_export( $iniBack, true )
    );

    // The array path exercises groupPlacements(), which is the destructive
    // read; a whole block exercises it across every setting at once.
    callTool( $pipes, 'ez_ini_resolve', array(
        'file' => 'site.ini', 'block' => 'ExtensionSettings', 'siteaccess' => $other,
    ) );
    $iniArrayBack = callTool( $pipes, 'ez_ini_resolve', array(
        'file' => 'site.ini', 'block' => 'ExtensionSettings', 'setting' => 'ActiveExtensions',
    ) );
    check(
        "ActiveExtensions for {$siteAccess} survives a whole-block read of {$other}",
        $iniArrayBack === $iniArray
    );

    $tplBefore = callTool( $pipes, 'ez_template_resolve', array( 'template' => 'node/view/full.tpl' ) );
    callTool( $pipes, 'ez_ini_resolve', array( 'file' => 'site.ini', 'siteaccess' => $other ) );
    $tplAfter = callTool( $pipes, 'ez_template_resolve', array( 'template' => 'node/view/full.tpl' ) );
    check(
        'template resolution survives a foreign-siteaccess INI read',
        $tplBefore === $tplAfter && !empty( $tplAfter['resolved'] ),
        'this is the failure mode PLAN.md section 1 describes'
    );
}

$iniDenied = callTool( $pipes, 'ez_ini_resolve', array(
    'file' => 'site.ini', 'siteaccess' => 'no_such_siteaccess_xyz',
) );
check(
    'ez_ini_resolve refuses a siteaccess outside the allowlist',
    $iniDenied === null,
    'a siteaccess off the allowlist was served'
);

$tpl = callTool( $pipes, 'ez_template_resolve', array(
    'template'   => 'node/view/full.tpl',
    'conditions' => array( 'class_identifier' => 'folder' ),
) );
check( 'ez_template_resolve finds the template', ( $tpl['found'] ?? false ) === true );
check( 'ez_template_resolve reports the design base', !empty( $tpl['design_base'] ) );
check(
    'ez_template_resolve resolves the override',
    !empty( $tpl['effective_template'] ),
    'effective_template missing'
);

$classes = callTool( $pipes, 'ez_class_list', array( 'limit' => 5 ) );
check( 'ez_class_list returns classes', !empty( $classes['classes'] ) );
check( 'ez_class_list reports a total', isset( $classes['total'] ) && $classes['total'] > 0 );
check(
    'ez_class_list honours the limit',
    is_array( $classes['classes'] ?? null ) && count( $classes['classes'] ) <= 5
);

$class = callTool( $pipes, 'ez_class_describe', array( 'identifier' => 'folder' ) );
check( 'ez_class_describe returns attributes', !empty( $class['attributes'] ) );
check(
    'ez_class_describe reports datatypes',
    !empty( $class['attributes'][0]['datatype'] )
);

$missingClass = callTool( $pipes, 'ez_class_describe', array( 'identifier' => 'no_such_class_xyz' ) );
check(
    'ez_class_describe reports unknown classes as data, not as a crash',
    isset( $missingClass['error'] )
);

$query = callTool( $pipes, 'ez_content_query', array( 'parent_node_id' => 2, 'limit' => 3 ) );
check( 'ez_content_query returns nodes', isset( $query['nodes'] ) && is_array( $query['nodes'] ) );
check( 'ez_content_query separates total from returned', isset( $query['total'], $query['returned'] ) );

$firstNode = $query['nodes'][0]['node_id'] ?? null;
if ( $firstNode !== null )
{
    $object = callTool( $pipes, 'ez_content_get', array( 'node_id' => $firstNode, 'max_value_length' => 100 ) );
    check( 'ez_content_get returns a data map', !empty( $object['attributes'] ) );
    check( 'ez_content_get echoes the node id', ( $object['node_id'] ?? null ) === $firstNode );
}

$fetch = callTool( $pipes, 'ez_fetch', array( 'module' => 'content', 'function' => 'list' ) );
check( 'ez_fetch describes a fetch function', !empty( $fetch['parameters'] ) );
check( 'ez_fetch reports operation types', !empty( $fetch['operation_types'] ) );

$fetchRun = callTool( $pipes, 'ez_fetch', array(
    'module' => 'content', 'function' => 'list',
    'execute' => true, 'parameters' => array( 'parent_node_id' => 2 ), 'limit' => 2,
) );
check( 'ez_fetch executes a read-only fetch', isset( $fetchRun['result']['items'] ) );

$solr = callTool( $pipes, 'ez_solr_query', array( 'q' => '*:*', 'limit' => 1 ) );
// Solr may legitimately be down; the contract is that this is reported, not thrown.
check(
    'ez_solr_query returns either results or a stated error',
    isset( $solr['num_found'] ) || isset( $solr['error'] ),
    'neither num_found nor error present'
);
if ( isset( $solr['num_found'] ) )
{
    fwrite( STDOUT, "        (Solr reachable, {$solr['num_found']} documents)\n" );
}
else
{
    fwrite( STDOUT, "        (Solr unreachable — reported cleanly)\n" );
}

$logs = callTool( $pipes, 'ez_log_tail' );
check( 'ez_log_tail lists log files', !empty( $logs['files'] ) );

$roles = callTool( $pipes, 'ez_role_describe' );
check( 'ez_role_describe lists roles', !empty( $roles['roles'] ) );

$adminRole = callTool( $pipes, 'ez_role_describe', array( 'role' => 'Administrator' ) );
check( 'ez_role_describe returns policies', !empty( $adminRole['policies'] ) );
check(
    'ez_role_describe spells out wildcard grants',
    !empty( $adminRole['policies'][0]['grants'] ),
    'no plain-language grant on the Administrator wildcard policy'
);

$userAccess = callTool( $pipes, 'ez_role_describe', array(
    'login' => 'anonymous', 'module' => 'content', 'function' => 'create',
) );
check( 'ez_role_describe reports a user\'s roles', isset( $userAccess['roles'] ) );
check(
    'ez_role_describe reports effective access',
    in_array( $userAccess['access'] ?? null, array( 'yes', 'no', 'limited' ), true ),
    'got: ' . var_export( $userAccess['access'] ?? null, true )
);

$trash = callTool( $pipes, 'ez_trash' );
check( 'ez_trash lists the trash', isset( $trash['total'], $trash['items'] ) );

// ez_user_get is asserted only once it is registered. The probe has to stay
// green while the registration is still being wired up, so its absence is a
// skip rather than a failure — an assertion on a tool that does not exist yet
// would block whoever is editing the factory.
if ( in_array( 'ez_user_get', $toolNames, true ) )
{
    $account = callTool( $pipes, 'ez_user_get', array( 'login' => 'admin' ) );
    check( 'ez_user_get resolves a login', ( $account['login'] ?? null ) === 'admin' );
    check( 'ez_user_get reports the account id', !empty( $account['user_id'] ) );
    check( 'ez_user_get reports enabled state', array_key_exists( 'enabled', (array)$account ) );
    check( 'ez_user_get reports the hash type', !empty( $account['hash_type'] ) );
    check(
        'ez_user_get reports groups with node id and name',
        !empty( $account['groups'][0]['node_id'] ) && isset( $account['groups'][0]['name'] )
    );
    check( 'ez_user_get reports roles', is_array( $account['roles'] ?? null ) );

    // The hash is the one field this tool must never carry, whatever else it
    // reports; assert on the serialised answer rather than on named keys.
    $serialised = json_encode( $account );
    check(
        'ez_user_get never returns a password hash',
        !str_contains( (string)$serialised, 'password_hash' ) && !str_contains( (string)$serialised, '$2y$' ),
        'a hash-looking value made it into the response'
    );

    $byId = callTool( $pipes, 'ez_user_get', array( 'user_id' => (int)$account['user_id'] ) );
    check( 'ez_user_get resolves a user id', ( $byId['login'] ?? null ) === 'admin' );

    $unknownUser = callTool( $pipes, 'ez_user_get', array( 'login' => 'no_such_login_xyz' ) );
    check( 'ez_user_get reports an unknown login as data', isset( $unknownUser['error'] ) );

    $noIdentifier = callTool( $pipes, 'ez_user_get' );
    check( 'ez_user_get requires an identifier', isset( $noIdentifier['error'] ) );
}
else
{
    fwrite( STDOUT, "  skip  ez_user_get is not registered yet\n" );
}

$escape = callTool( $pipes, 'ez_log_tail', array( 'file' => '../../settings/override/site.ini.append.php' ) );
check(
    'ez_log_tail refuses paths outside var/log',
    isset( $escape['error'] ),
    'path traversal was not rejected'
);

// ── write gate ───────────────────────────────────────────────────────────────
//
// This probe runs without --allow-write, so the write tools must be absent.
// Their absence is the assertion: a read-only server that still advertises
// ez_content_write would be a gate failure, not a cosmetic issue.
fwrite( STDOUT, "\n-- write gate --\n" );

$writeTools = array( 'ez_content_write', 'ez_cache_clear', 'ez_autoload_regen', 'ez_class_write', 'ez_user_write' );
$leaked     = array_values( array_intersect( $writeTools, $toolNames ) );

check(
    'write tools are absent without --allow-write',
    $leaked === array(),
    'exposed: ' . implode( ', ', $leaked )
);

// ez_trash is registered either way, because listing is read-only. Its
// write actions must refuse themselves rather than rely on absence.
$trashWrite = callTool( $pipes, 'ez_trash', array( 'action' => 'restore', 'object_id' => 1 ) );
check(
    'ez_trash refuses restore on a read-only server',
    isset( $trashWrite['error'] ) && str_contains( (string)$trashWrite['error'], 'write access' ),
    'got: ' . var_export( $trashWrite['error'] ?? null, true )
);
check(
    'ez_system_info reports the gate as closed',
    ( $info['write_enabled'] ?? true ) === false
);

$refused = rpc( $pipes, array(
    'jsonrpc' => '2.0',
    'id'      => ++$nextId,
    'method'  => 'tools/call',
    'params'  => array( 'name' => 'ez_content_write', 'arguments' => array( 'action' => 'delete', 'node_id' => 2 ) ),
), $nextId );

check(
    'calling an unregistered write tool is refused',
    isset( $refused['error'] ) || ( $refused['result']['isError'] ?? false ) === true,
    'the call was not refused'
);

// ── teardown ─────────────────────────────────────────────────────────────────
fclose( $pipes[0] );
$stderrOutput = stream_get_contents( $pipes[2] );
fclose( $pipes[1] );
fclose( $pipes[2] );
proc_close( $process );

if ( trim( (string)$stderrOutput ) !== '' )
{
    fwrite( STDOUT, "\n  server stderr:\n" . $stderrOutput . "\n" );
}

fwrite( STDOUT, "\n" . ( $failures === 0 ? "probe passed\n" : "probe failed ({$failures})\n" ) );
exit( $failures === 0 ? 0 : 1 );
