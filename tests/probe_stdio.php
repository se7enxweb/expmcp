<?php
/**
 * Protocol and tool probe for the stdio transport.
 *
 *   php extension/expmcp/tests/probe_stdio.php --siteaccess=exponential
 *   php extension/expmcp/tests/probe_stdio.php --siteaccess=exponential --allow-write
 *   php extension/expmcp/tests/probe_stdio.php --siteaccess=exponential --profile=all
 *
 * --profile starts the server with that tool profile. A contract tool the
 * server reports as left out by its selection (exp_system_info, tools.
 * not_registered: profile, [Tools] Disabled[]) is skipped with the reason,
 * not failed; a registered tool the contract does not name still fails.
 * The generated service tools (exp_svc_*) are checked by the "generated"
 * section of the contract: a count, sample calls and a refused write.
 *
 * Speaks real MCP over stdio: initialize, initialized, tools/list, then the
 * cases from tests/acceptance-cases.json. It keeps stdin open across the
 * exchange, which a plain shell pipe does not — a pipe closes immediately and
 * the server ends its session before answering anything.
 *
 * The server is checked against that contract, never against its own
 * tools/list. A registered tool the contract does not name fails the probe
 * just like a named tool that is missing, and every tool needs at least one
 * positive case unless the contract excludes it with a reason. Without that,
 * a new tool goes untested and a removed one goes unnoticed.
 *
 * What cannot be written as a single call stays in code below: the siteaccess
 * alternation, calls that depend on an earlier answer, and the write gate.
 *
 * --allow-write starts the server with its write tools. The contract only
 * holds refusals for them, so this mode changes nothing in the database.
 *
 * Assertions are written so that environment-dependent facts (Solr running,
 * specific content existing) do not fail the probe; only protocol and tool
 * contract violations do.
 *
 * Exits non-zero when any expectation failed, so it is usable in CI.
 */

declare( strict_types=1 );

// The newest protocol version negotiated through initialize; the server must
// answer with exactly this one. (Older versions are covered by
// ExpMcpProtocolTest.)
const PROBE_PROTOCOL_VERSION = '2025-11-25';

$rootDir    = dirname( __FILE__, 4 );
$options    = getopt( '', array( 'siteaccess:', 'allow-write', 'cases:', 'profile:' ) );
$profile    = isset( $options['profile'] ) ? (string)$options['profile'] : '';
$siteAccess = isset( $options['siteaccess'] ) ? (string)$options['siteaccess'] : 'exponential';
$allowWrite = isset( $options['allow-write'] );
$mode       = $allowWrite ? 'write' : 'read_only';
$casesFile  = isset( $options['cases'] ) ? (string)$options['cases'] : __DIR__ . '/acceptance-cases.json';

$contract = json_decode( (string)@file_get_contents( $casesFile ), true );
if ( !is_array( $contract ) || ( $contract['schema_version'] ?? null ) !== 1 )
{
    fwrite( STDERR, "probe: {$casesFile} is missing or not a schema_version 1 contract\n" );
    exit( 1 );
}

$descriptors = array(
    0 => array( 'pipe', 'r' ),
    1 => array( 'pipe', 'w' ),
    2 => array( 'pipe', 'w' ),
);

// PHP_BINARY, not "php" from PATH: the server must run on the interpreter the
// probe was started with, or a green probe says nothing about that version.
$serverCommand = sprintf(
    '%s %s --siteaccess=%s%s%s',
    escapeshellarg( PHP_BINARY ),
    escapeshellarg( $rootDir . '/extension/expmcp/bin/php/server.php' ),
    escapeshellarg( $siteAccess ),
    $allowWrite ? ' --allow-write' : '',
    $profile !== '' ? ' --profile=' . escapeshellarg( $profile ) : ''
);
$process = proc_open(
    $serverCommand,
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

$failures     = 0;
$nextId       = 1;
$stderrOutput = '';

/**
 * Sends one JSON-RPC message and, when $id is given, waits for the matching
 * response. Waiting is bounded so a hung server fails the probe.
 *
 * $acceptIdless also takes an error response without an id as the answer:
 * the SDK sends some protocol errors that way (see the conformance section).
 */
function rpc( array $pipes, array $message, ?int $id = null, float $timeout = 30.0, bool $acceptIdless = false )
{
    fwrite( $pipes[0], json_encode( $message ) . "\n" );
    fflush( $pipes[0] );

    if ( $id === null )
    {
        return null;
    }

    global $stderrOutput;

    $deadline = microtime( true ) + $timeout;

    while ( microtime( true ) < $deadline )
    {
        // Drain stderr while waiting: the kernel's deprecation notices would
        // otherwise fill the pipe buffer and block the server mid-answer.
        $stderrOutput .= (string)stream_get_contents( $pipes[2] );

        // Non-blocking reads can return part of a long line (a tools/list
        // of several hundred tools is a few hundred kilobytes); keep the
        // part until the newline arrives.
        static $partial = '';
        $chunk = fgets( $pipes[1] );
        if ( $chunk !== false )
        {
            $partial .= $chunk;
            if ( !str_ends_with( $partial, "\n" ) )
            {
                continue;
            }
            $line    = $partial;
            $partial = '';
        }
        else
        {
            $line = false;
        }
        if ( $line === false )
        {
            // A server that died will never answer; waiting out the timeout
            // on every remaining call would only hide the reason.
            if ( feof( $pipes[1] ) )
            {
                return null;
            }
            usleep( 20000 );
            continue;
        }

        $decoded = json_decode( trim( $line ), true );
        if ( is_array( $decoded ) && ( $decoded['id'] ?? null ) === $id )
        {
            return $decoded;
        }
        if ( $acceptIdless && is_array( $decoded ) && ( $decoded['id'] ?? null ) === null && isset( $decoded['error'] ) )
        {
            return $decoded;
        }
    }

    return null;
}

/**
 * Calls a tool and returns everything a case may assert on: the decoded
 * payload, and whether and how the call was refused. A tool reports ordinary
 * failures as data ("error" in the payload), which the server sends with
 * isError: true; the SDK reports invalid arguments and unknown tools as a
 * JSON-RPC error. All count as a refusal. The refusal text is the payload's
 * "error" where there is one, so a case matches the message, not its JSON
 * escaping.
 *
 * "text" is the payload pretty-printed as the SDK used to send it: the
 * server now sends compact JSON, and the expect_absent_text fragments of the
 * contract are written for the pretty form ('"ip": "1').
 */
function callToolRaw( array $pipes, string $name, array $arguments = array() )
{
    global $nextId;

    $response = rpc( $pipes, array(
        'jsonrpc' => '2.0',
        'id'      => ++$nextId,
        'method'  => 'tools/call',
        'params'  => array( 'name' => $name, 'arguments' => $arguments ?: new stdClass() ),
    ), $nextId );

    $text = (string)( $response['result']['content'][0]['text'] ?? '' );
    $data = json_decode( $text, true );
    if ( is_array( $data ) )
    {
        $text = (string)json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    }

    $errorText = null;
    if ( !is_array( $response ) )
    {
        $errorText = 'no response within the timeout';
    }
    elseif ( isset( $response['error'] ) )
    {
        $errorText = (string)( $response['error']['message'] ?? 'JSON-RPC error' );
    }
    elseif ( is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) )
    {
        $errorText = $data['error'];
    }
    elseif ( ( $response['result']['isError'] ?? true ) !== false )
    {
        $errorText = $text;
    }

    return array(
        'answered'  => is_array( $response ),
        'transport' => !is_array( $response ) || isset( $response['error'] ) || ( $response['result']['isError'] ?? true ) !== false,
        'data'      => is_array( $data ) ? $data : null,
        'text'      => $text,
        'error'     => $errorText,
    );
}

/**
 * Calls a tool and returns its decoded payload, or null when the call failed
 * at the transport. A payload carrying "error" is still returned.
 */
function callTool( array $pipes, string $name, array $arguments = array() )
{
    $raw = callToolRaw( $pipes, $name, $arguments );

    return $raw['transport'] ? null : $raw['data'];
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

/**
 * A JSON-RPC conformance point the SDK is known to get wrong. The expected
 * behaviour passes as "ok"; the behaviour recorded as the known deviation
 * passes as well, but prints a note, so a change of the SDK in either
 * direction is noticed. Anything else fails: then the SDK changed into a
 * third behaviour nobody has looked at.
 */
function conformance( string $label, bool $expected, bool $knownDeviation, string $note, string $actual )
{
    if ( $expected )
    {
        fwrite( STDOUT, "  ok    {$label} (the SDK conforms now; the known deviation can go)\n" );
        return;
    }
    if ( $knownDeviation )
    {
        fwrite( STDOUT, "  note  {$label} -- known deviation: {$note}\n" );
        return;
    }

    check( $label, false, 'neither the expected behaviour nor the known deviation: ' . $actual );
}

/**
 * Resolves a dotted path ("policies.0.grants") in a decoded payload.
 * Returns array( found, value ).
 */
function pathGet( $data, string $path )
{
    foreach ( explode( '.', $path ) as $segment )
    {
        if ( !is_array( $data ) || !array_key_exists( $segment, $data ) )
        {
            return array( false, null );
        }
        $data = $data[$segment];
    }

    return array( true, $data );
}

/**
 * Recursive subset match: objects may carry more keys, lists and scalars must
 * match exactly. Returns the first mismatching path, or null.
 */
function subsetMismatch( $expected, $actual, string $path = '' )
{
    if ( is_array( $expected ) && $expected !== array() && !array_is_list( $expected ) )
    {
        foreach ( $expected as $key => $value )
        {
            $child = $path === '' ? (string)$key : "{$path}.{$key}";
            if ( !is_array( $actual ) || !array_key_exists( $key, $actual ) )
            {
                return "{$child} missing";
            }
            $mismatch = subsetMismatch( $value, $actual[$key], $child );
            if ( $mismatch !== null )
            {
                return $mismatch;
            }
        }

        return null;
    }

    return $expected === $actual
        ? null
        : ( $path === '' ? 'payload' : $path ) . ' is ' . json_encode( $actual ) . ', expected ' . json_encode( $expected );
}

/**
 * Replaces "{siteaccess}" in every string of a case.
 */
function substitute( $value, string $siteAccess )
{
    if ( is_string( $value ) )
    {
        return str_replace( '{siteaccess}', $siteAccess, $value );
    }
    if ( is_array( $value ) )
    {
        foreach ( $value as $key => $item )
        {
            $value[$key] = substitute( $item, $siteAccess );
        }
    }

    return $value;
}

/**
 * Evaluates one contract case and returns a list of failure reasons.
 */
function evaluateCase( array $case, array $raw )
{
    $problems = array();
    $data     = $raw['data'];

    if ( !$raw['answered'] )
    {
        return array( 'no response within the timeout' );
    }

    if ( array_key_exists( 'error_contains', $case ) )
    {
        if ( $raw['error'] === null )
        {
            $problems[] = 'expected a refusal, got a successful answer';
        }
        elseif ( !str_contains( $raw['error'], (string)$case['error_contains'] ) )
        {
            $problems[] = 'refusal does not contain ' . json_encode( $case['error_contains'] ) . ': ' . $raw['error'];
        }
    }
    elseif ( $raw['error'] !== null && !isset( $case['expect_one_of'] ) )
    {
        return array( 'refused: ' . $raw['error'] );
    }

    if ( isset( $case['expect_subset'] ) )
    {
        $mismatch = subsetMismatch( $case['expect_subset'], $data );
        if ( $mismatch !== null )
        {
            $problems[] = $mismatch;
        }
    }

    foreach ( (array)( $case['expect_present'] ?? array() ) as $path )
    {
        if ( !pathGet( $data, $path )[0] )
        {
            $problems[] = "{$path} missing";
        }
    }

    foreach ( (array)( $case['expect_nonempty'] ?? array() ) as $path )
    {
        list( $found, $value ) = pathGet( $data, $path );
        if ( !$found || empty( $value ) )
        {
            $problems[] = "{$path} " . ( $found ? 'is empty' : 'missing' );
        }
    }

    if ( isset( $case['expect_one_of'] ) )
    {
        $present = array_values( array_filter(
            (array)$case['expect_one_of'],
            function ( $path ) use ( $data ) { return pathGet( $data, $path )[0]; }
        ) );
        if ( $present === array() )
        {
            $problems[] = 'none of ' . implode( ', ', (array)$case['expect_one_of'] ) . ' present';
        }
    }

    foreach ( (array)( $case['expect_in'] ?? array() ) as $path => $allowed )
    {
        list( , $value ) = pathGet( $data, $path );
        if ( !in_array( $value, (array)$allowed, true ) )
        {
            $problems[] = "{$path} is " . json_encode( $value ) . ', expected one of ' . json_encode( $allowed );
        }
    }

    foreach ( array( 'expect_min_items' => 'at least', 'expect_max_items' => 'at most' ) as $key => $word )
    {
        foreach ( (array)( $case[$key] ?? array() ) as $path => $bound )
        {
            list( $found, $value ) = pathGet( $data, $path );
            $count = is_array( $value ) ? count( $value ) : null;
            $ok    = $count !== null && ( $key === 'expect_min_items' ? $count >= $bound : $count <= $bound );
            if ( !$ok )
            {
                $problems[] = "{$path} should hold {$word} {$bound} items, has " . ( $found ? var_export( $count, true ) : 'none' );
            }
        }
    }

    foreach ( (array)( $case['expect_absent_text'] ?? array() ) as $fragment )
    {
        if ( str_contains( $raw['text'], (string)$fragment ) )
        {
            $problems[] = 'answer contains ' . json_encode( $fragment );
        }
    }

    return $problems;
}

fwrite( STDOUT, "expmcp probe (siteaccess: {$siteAccess}, mode: {$mode}" . ( $profile !== '' ? ", profile: {$profile}" : '' ) . ")\n\n-- protocol --\n" );

// ── handshake ────────────────────────────────────────────────────────────────
$init = rpc( $pipes, array(
    'jsonrpc' => '2.0',
    'id'      => $nextId,
    'method'  => 'initialize',
    'params'  => array(
        'protocolVersion' => PROBE_PROTOCOL_VERSION,
        'capabilities'    => new stdClass(),
        'clientInfo'      => array( 'name' => 'expmcp-probe', 'version' => '1.0' ),
    ),
), $nextId );

check( 'initialize returns a result', is_array( $init ) && isset( $init['result'] ) );
check( 'server identifies itself', isset( $init['result']['serverInfo']['name'] ) );
check( 'tools capability advertised', isset( $init['result']['capabilities']['tools'] ) );
check( 'protocol version ' . PROBE_PROTOCOL_VERSION . ' negotiated', ( $init['result']['protocolVersion'] ?? null ) === PROBE_PROTOCOL_VERSION,
       'answered ' . json_encode( $init['result']['protocolVersion'] ?? null ) );

if ( !is_array( $init ) )
{
    $stderrOutput .= (string)stream_get_contents( $pipes[2] );
    fwrite( STDOUT, "\n  server did not answer the handshake; stderr:\n" . $stderrOutput . "\n\nprobe failed\n" );
    exit( 1 );
}

rpc( $pipes, array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ) );

// --allow-write is only one of three conditions. If the INI side is not set
// up, the server stays read-only and every write case would fail for a reason
// none of them names; say it once instead.
if ( $mode === 'write' && ( callTool( $pipes, 'exp_system_info' )['write_enabled'] ?? false ) !== true )
{
    check(
        'the server opened the write gate',
        false,
        '--allow-write was passed, but [Security] AllowWrite/WriteUserLogin in expmcp.ini are not set up'
        . ' (README, "Enabling write access"; the startup log in var/log/expmcp.log names the missing condition)'
    );
    fwrite( STDOUT, "\nprobe failed ({$failures})\n" );
    exit( 1 );
}

// ── inventory against the contract ───────────────────────────────────────────
fwrite( STDOUT, "\n-- inventory ({$casesFile}) --\n" );

// The list may come in pages: follow nextCursor like a client must.
$listed    = array();
$cursor    = null;
$pages     = 0;
$listStart = microtime( true );
do
{
    $list = rpc( $pipes, array( 'jsonrpc' => '2.0', 'id' => ++$nextId, 'method' => 'tools/list' )
        + ( $cursor !== null ? array( 'params' => array( 'cursor' => $cursor ) ) : array() ), $nextId );
    $listed = array_merge( $listed, (array)( $list['result']['tools'] ?? array() ) );
    $cursor = $list['result']['nextCursor'] ?? null;
    $pages++;
}
while ( is_string( $cursor ) && $cursor !== '' && $pages < 100 );
fwrite( STDOUT, sprintf( "  info  tools/list: %d tools in %d page(s), %d ms\n", count( $listed ), $pages, (int)round( ( microtime( true ) - $listStart ) * 1000 ) ) );

$toolNames = array();
$schemas   = array();
// Old ez_* names ([Compatibility] LegacyToolNames) are aliases of contract
// tools, not tools of their own; they are checked in a section of their own.
$aliasNames = array();
// The generated service tools are checked by the "generated" section.
$generatedNames = array();

foreach ( $listed as $tool )
{
    $name = $tool['name'] ?? '?';
    $schemas[$name] = $tool;
    if ( str_starts_with( $name, 'ez_' ) )
    {
        $aliasNames[] = $name;
        continue;
    }
    if ( str_starts_with( $name, 'exp_svc_' ) )
    {
        $generatedNames[] = $name;
        continue;
    }
    $toolNames[] = $name;
}

// What the server says its selection left out, with the reason.
$serverTools = callTool( $pipes, 'exp_system_info' )['tools'] ?? array();
$leftOut     = (array)( $serverTools['not_registered'] ?? array() );

// The write mode registers the read-only tools as well.
$expected = array();
foreach ( $contract['tools'] ?? array() as $name => $spec )
{
    if ( ( $spec['mode'] ?? '' ) === 'read_only' || $mode === 'write' )
    {
        if ( isset( $leftOut[$name] ) && !in_array( $name, $toolNames, true ) )
        {
            fwrite( STDOUT, "  skip  {$name} is not registered: {$leftOut[$name]}\n" );
            continue;
        }
        $expected[] = $name;
    }
}

$missing    = array_values( array_diff( $expected, $toolNames ) );
$unexpected = array_values( array_diff( $toolNames, $expected ) );

check( 'every contract tool is registered', $missing === array(), 'missing: ' . implode( ', ', $missing ) );
check(
    'no tool is registered that the contract does not name',
    $unexpected === array(),
    'add to acceptance-cases.json: ' . implode( ', ', $unexpected )
);

$undescribed = array();
$wrongInput  = array();
foreach ( $expected as $name )
{
    if ( !isset( $schemas[$name] ) )
    {
        continue;
    }

    if ( trim( (string)( $schemas[$name]['description'] ?? '' ) ) === '' )
    {
        $undescribed[] = $name;
    }

    $actualRequired   = (array)( $schemas[$name]['inputSchema']['required'] ?? array() );
    $expectedRequired = (array)( $contract['tools'][$name]['required'] ?? array() );
    sort( $actualRequired );
    sort( $expectedRequired );
    if ( $actualRequired !== $expectedRequired )
    {
        $wrongInput[] = "{$name} requires [" . implode( ', ', $actualRequired ) . '], contract says ['
                      . implode( ', ', $expectedRequired ) . ']';
    }
}
check( 'every tool carries a description', $undescribed === array(), implode( ', ', $undescribed ) );

// Annotations: every native tool says whether it only reads; a write tool
// never claims to, and none reaches beyond this installation.
$unannotated = array();
$wrongHints  = array();
foreach ( $toolNames as $name )
{
    $hints = $schemas[$name]['annotations'] ?? null;
    if ( !is_array( $hints ) || !isset( $hints['title'], $hints['readOnlyHint'] ) || !array_key_exists( 'openWorldHint', $hints ) )
    {
        $unannotated[] = $name;
        continue;
    }
    $isWrite = ( $contract['tools'][$name]['mode'] ?? '' ) === 'write';
    if ( ( $isWrite && $hints['readOnlyHint'] !== false ) || $hints['openWorldHint'] !== false )
    {
        $wrongHints[] = $name;
    }
}
check( 'every tool carries annotations (title, readOnlyHint, openWorldHint)', $unannotated === array(), implode( ', ', $unannotated ) );
check( 'no write tool is annotated read-only, none open-world', $wrongHints === array(), implode( ', ', $wrongHints ) );
check( 'required inputs match the contract', $wrongInput === array(), implode( '; ', $wrongInput ) );

check(
    'exp_ini_resolve advertises the optional siteaccess parameter',
    isset( $schemas['exp_ini_resolve']['inputSchema']['properties']['siteaccess'] )
);

// ── old tool names ───────────────────────────────────────────────────────────
// Up to 0.2.0 the tools were called ez_*. With [Compatibility]
// LegacyToolNames enabled (exp_system_info reports it) every tool is
// registered under its old name too, deprecated, with the same input and
// the same result plus a note; disabled, an old name is an unknown tool.
$legacyOn = ( callTool( $pipes, 'exp_system_info' )['legacy_tool_names'] ?? null ) === true;
fwrite( STDOUT, "\n-- old tool names (" . ( $legacyOn ? 'enabled' : 'disabled' ) . ") --\n" );

if ( $legacyOn )
{
    $expectedAliases = array();
    foreach ( $toolNames as $name )
    {
        // Only the tools of 0.2.0 had an ez_* name ("alias": true in the contract).
        if ( str_starts_with( $name, 'exp_' ) && !empty( $contract['tools'][$name]['alias'] ) )
        {
            $expectedAliases[] = 'ez_' . substr( $name, strlen( 'exp_' ) );
        }
    }
    $missingAliases = array_values( array_diff( $expectedAliases, $aliasNames ) );
    $strayAliases   = array_values( array_diff( $aliasNames, $expectedAliases ) );
    check( 'every 0.2.0 tool is registered under its old ez_ name too', $missingAliases === array(), 'missing: ' . implode( ', ', $missingAliases ) );
    check( 'no old name is registered without its current tool', $strayAliases === array(), implode( ', ', $strayAliases ) );

    $notDeprecated = array();
    $otherSchema   = array();
    foreach ( $aliasNames as $alias )
    {
        $current = 'exp_' . substr( $alias, strlen( 'ez_' ) );
        if ( !str_starts_with( (string)( $schemas[$alias]['description'] ?? '' ), 'Deprecated' ) )
        {
            $notDeprecated[] = $alias;
        }
        if ( json_encode( $schemas[$alias]['inputSchema'] ?? null ) !== json_encode( $schemas[$current]['inputSchema'] ?? null ) )
        {
            $otherSchema[] = $alias;
        }
    }
    check( 'every old name is described as deprecated', $notDeprecated === array(), implode( ', ', $notDeprecated ) );
    check( 'every old name takes the input of its current tool', $otherSchema === array(), implode( ', ', $otherSchema ) );

    $legacyCall = rpc( $pipes, array(
        'jsonrpc' => '2.0',
        'id'      => ++$nextId,
        'method'  => 'tools/call',
        'params'  => array( 'name' => 'ez_system_info', 'arguments' => new stdClass() ),
    ), $nextId );
    $legacyContent = (array)( $legacyCall['result']['content'] ?? array() );
    $legacyPayload = json_decode( (string)( $legacyContent[0]['text'] ?? '' ), true );
    $legacyNote    = (string)( end( $legacyContent )['text'] ?? '' );
    check(
        'ez_system_info answers with the result of exp_system_info',
        ( $legacyCall['result']['isError'] ?? true ) === false
            && is_array( $legacyPayload ) && ( $legacyPayload['active_siteaccess'] ?? null ) === $siteAccess
    );
    check(
        'the answer to an old name carries a deprecation note naming the new one',
        count( $legacyContent ) >= 2 && str_contains( $legacyNote, 'exp_system_info' ) && str_contains( $legacyNote, 'Deprecated' ),
        $legacyNote
    );
}
else
{
    check( 'no old ez_ name is registered', $aliasNames === array(), implode( ', ', $aliasNames ) );
    $legacyCall = callToolRaw( $pipes, 'ez_system_info' );
    check( 'a call through an old name is refused', $legacyCall['answered'] && $legacyCall['transport'], (string)$legacyCall['error'] );
}

// ── contract cases ───────────────────────────────────────────────────────────
fwrite( STDOUT, "\n-- cases --\n" );

$exclusions = (array)( $contract['exclusions'] ?? array() );
$positive   = array();

foreach ( $contract['cases'] ?? array() as $case )
{
    $case = substitute( $case, $siteAccess );
    if ( !in_array( $mode, (array)( $case['modes'] ?? array( 'read_only', 'write' ) ), true ) )
    {
        continue;
    }

    if ( isset( $leftOut[$case['tool']] ) && !in_array( $case['tool'], $toolNames, true ) )
    {
        continue;
    }

    $raw      = callToolRaw( $pipes, (string)$case['tool'], (array)( $case['arguments'] ?? array() ) );

    // A tool that needs a kernel class or an extension this installation
    // does not have (an older kernel, no expservices) says so instead of
    // answering. That is not a failure of the tool; the case is skipped and
    // the tool needs no positive case.
    $answerText = json_encode( array( $raw['error'] ?? null, $raw['data'] ?? null ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    if ( preg_match( '/needs ([^.,]+?), which is not available in this installation/', (string)$answerText, $missing ) )
    {
        fwrite( STDOUT, "  skip  {$case['tool']}: {$case['name']} -- needs {$missing[1]}, which is missing here\n" );
        if ( !isset( $positive[$case['tool']] ) )
        {
            $exclusions[$case['tool']] = "needs {$missing[1]}, which this installation does not have";
        }
        continue;
    }

    $problems = evaluateCase( $case, $raw );

    check( "{$case['tool']}: {$case['name']}", $problems === array(), implode( '; ', $problems ) );

    if ( $problems === array() && !array_key_exists( 'error_contains', $case ) )
    {
        $positive[$case['tool']] = true;
    }

    if ( isset( $case['expect_one_of'] ) && $problems === array() )
    {
        $present = array_values( array_filter(
            (array)$case['expect_one_of'],
            function ( $path ) use ( $raw ) { return pathGet( $raw['data'], $path )[0]; }
        ) );
        fwrite( STDOUT, '        (answered with ' . implode( ', ', $present ) . ")\n" );
    }
}

// A refusal proves the tool is wired, not that it works. Every tool needs a
// passing positive case, or a stated reason why none can exist.
$uncovered = array();
foreach ( $expected as $name )
{
    if ( isset( $positive[$name] ) )
    {
        continue;
    }
    if ( isset( $exclusions[$name] ) )
    {
        fwrite( STDOUT, "  skip  {$name} has no positive case: {$exclusions[$name]}\n" );
        continue;
    }
    $uncovered[] = $name;
}
check( 'every tool passed a positive case', $uncovered === array(), 'uncovered: ' . implode( ', ', $uncovered ) );

// ── generated service tools ──────────────────────────────────────────────────
//
// One tool per expservices service would be some thousand cases; the
// contract holds a generic probe instead: the server reports how many it
// registered, a few read services answer, and a write service that is not
// on [Services] AllowedWriteServices[] is refused.
$generated = (array)( $contract['generated'] ?? array() );
fwrite( STDOUT, "\n-- generated service tools --\n" );
$features = callTool( $pipes, 'exp_system_info' )['features'] ?? array();
$bridgeOn = ( $features['expservices'] ?? false ) === true && ( $serverTools['services_error'] ?? 'x' ) === '';

if ( !$bridgeOn )
{
    check( 'no generated tool without the bridge', $generatedNames === array(), count( $generatedNames ) . ' registered' );
    fwrite( STDOUT, '  skip  generated tools: ' . ( ( $features['expservices'] ?? false ) ? (string)( $serverTools['services_error'] ?? '' ) : 'expservices is not active' ) . "\n" );
}
else
{
    $reported = (int)( $serverTools['generated_read'] ?? 0 ) + (int)( $serverTools['generated_write'] ?? 0 );
    check( 'the listed generated tools match the count the server reports', $reported === count( $generatedNames ),
           "reported {$reported}, listed " . count( $generatedNames ) );

    $badNames = array_filter( $generatedNames, static function ( $n ) { return !preg_match( '/^exp_svc_[a-z0-9_]{1,56}$/', $n ); } );
    check( 'generated tool names are exp_svc_[a-z0-9_], 64 characters at most', $badNames === array(), implode( ', ', $badNames ) );

    if ( $generatedNames === array() )
    {
        fwrite( STDOUT, "  skip  the profile registers no generated tool\n" );
    }
    else
    {
        check( 'generated read tools are registered', (int)( $serverTools['generated_read'] ?? 0 ) >= (int)( $generated['min_read'] ?? 1 ),
               'generated_read ' . (int)( $serverTools['generated_read'] ?? 0 ) );

        $badSchema = array();
        foreach ( $generatedNames as $name )
        {
            $schema = $schemas[$name]['inputSchema'] ?? null;
            if ( !is_array( $schema ) || ( $schema['type'] ?? '' ) !== 'object' || trim( (string)( $schemas[$name]['description'] ?? '' ) ) === '' )
            {
                $badSchema[] = $name;
            }
        }
        check( 'every generated tool has a description and an object input schema', $badSchema === array(), implode( ', ', array_slice( $badSchema, 0, 5 ) ) );

        foreach ( (array)( $generated['cases'] ?? array() ) as $case )
        {
            $case = substitute( $case, $siteAccess );
            if ( !in_array( $mode, (array)( $case['modes'] ?? array( 'read_only', 'write' ) ), true ) )
            {
                continue;
            }
            if ( !in_array( $case['tool'], $generatedNames, true ) && !in_array( $case['tool'], $toolNames, true ) )
            {
                fwrite( STDOUT, "  skip  {$case['tool']}: not registered by this profile\n" );
                continue;
            }
            $raw      = callToolRaw( $pipes, (string)$case['tool'], (array)( $case['arguments'] ?? array() ) );
            $problems = evaluateCase( $case, $raw );
            check( "{$case['tool']}: {$case['name']}", $problems === array(), implode( '; ', $problems ) );
        }
    }

    // A generated write tool exists only behind the write gate and the
    // allowlist; in read-only mode none may be registered.
    if ( $mode === 'read_only' )
    {
        $writeTools = (int)( $serverTools['generated_write'] ?? 0 );
        check( 'no generated write tool on a read-only server', $writeTools === 0, "{$writeTools} registered" );
    }
}

// ── error answers ────────────────────────────────────────────────────────────
//
// A tool that refuses answers with "error" in its payload, and the server
// marks that answer isError: true; a successful answer is never marked.
fwrite( STDOUT, "\n-- error answers --\n" );
$refusal = rpc( $pipes, array(
    'jsonrpc' => '2.0',
    'id'      => ++$nextId,
    'method'  => 'tools/call',
    'params'  => array( 'name' => 'exp_class_describe', 'arguments' => array( 'identifier' => 'no_such_class_xyz' ) ),
), $nextId );
$refusalData = json_decode( (string)( $refusal['result']['content'][0]['text'] ?? '' ), true );
check(
    'a refusal as data is sent with isError: true and its JSON intact',
    ( $refusal['result']['isError'] ?? null ) === true && is_array( $refusalData ) && isset( $refusalData['error'] ),
    (string)json_encode( $refusal )
);
$success = rpc( $pipes, array(
    'jsonrpc' => '2.0',
    'id'      => ++$nextId,
    'method'  => 'tools/call',
    'params'  => array( 'name' => 'exp_system_info', 'arguments' => new stdClass() ),
), $nextId );
$successText = (string)( $success['result']['content'][0]['text'] ?? '' );
check( 'a successful answer is sent with isError: false', ( $success['result']['isError'] ?? null ) === false );
check( 'answers are compact JSON', $successText !== '' && !str_contains( $successText, "\n    " ) );

// ── calls that depend on an earlier answer ───────────────────────────────────
fwrite( STDOUT, "\n-- chained --\n" );

$account = callTool( $pipes, 'exp_user_get', array( 'login' => 'admin' ) );
if ( !empty( $account['user_id'] ) )
{
    // Looked up by id, the login is masked while [Privacy] RedactPersonalData
    // is on (the caller did not name it); the id is what has to match.
    $byId = callTool( $pipes, 'exp_user_get', array( 'user_id' => (int)$account['user_id'] ) );
    check(
        'exp_user_get resolves a user id',
        ( $byId['user_id'] ?? null ) === (int)$account['user_id'] && in_array( $byId['login'] ?? null, array( 'admin', '[redacted]' ), true ),
        json_encode( array( 'user_id' => $byId['user_id'] ?? null, 'login' => $byId['login'] ?? null ) )
    );
}
else
{
    check( 'exp_user_get resolves a user id', false, 'no user_id for admin to look up' );
}

// ── siteaccess parameter and state bleed ─────────────────────────────────────
//
// The server process outlives every call, and eZINI keeps static state that a
// siteaccess switch could corrupt — PLAN.md section 1 records exactly such an
// incident. So the assertion is not merely "the other siteaccess answers", but
// "asking for it leaves the booted one answering identically as before".
fwrite( STDOUT, "\n-- siteaccess alternation --\n" );

$info     = callTool( $pipes, 'exp_system_info' );
$ini      = callTool( $pipes, 'exp_ini_resolve', array(
    'file' => 'site.ini', 'block' => 'SiteSettings', 'setting' => 'SiteName',
) );
$iniArray = callTool( $pipes, 'exp_ini_resolve', array(
    'file' => 'site.ini', 'block' => 'ExtensionSettings', 'setting' => 'ActiveExtensions',
) );

$others = array_values( array_intersect(
    array_diff( (array)( $info['allowed_siteaccesses'] ?? array() ), array( $siteAccess ) ),
    (array)( $info['available_siteaccesses'] ?? array() )
) );
$other  = $others[0] ?? null;

// Language siteaccesses share the SiteName of their main siteaccess, so the
// alternation needs one whose SiteName differs; without one only the answer
// itself is checked.
$iniOther = null;
$differs  = false;
foreach ( $others as $candidate )
{
    $answer = callTool( $pipes, 'exp_ini_resolve', array(
        'file' => 'site.ini', 'block' => 'SiteSettings', 'setting' => 'SiteName',
        'siteaccess' => $candidate,
    ) );
    if ( $iniOther === null || ( $answer['value'] ?? null ) !== ( $ini['value'] ?? null ) )
    {
        $other    = $candidate;
        $iniOther = $answer;
    }
    if ( ( $answer['value'] ?? null ) !== ( $ini['value'] ?? null ) )
    {
        $differs = true;
        break;
    }
}

if ( $other === null )
{
    fwrite( STDOUT, "  skip  siteaccess alternation (allowlist holds only {$siteAccess})\n" );
}
else
{
    check(
        "exp_ini_resolve answers for {$other}",
        ( $iniOther['siteaccess'] ?? null ) === $other && isset( $iniOther['value'] ),
        'got: ' . var_export( $iniOther, true )
    );
    if ( $differs )
    {
        check(
            "exp_ini_resolve reports a different SiteName for {$other}",
            true,
            ''
        );
    }
    else
    {
        fwrite( STDOUT, "  skip  different SiteName (every allowed siteaccess reports " . var_export( $ini['value'] ?? null, true ) . ")\n" );
    }

    $iniBack = callTool( $pipes, 'exp_ini_resolve', array(
        'file' => 'site.ini', 'block' => 'SiteSettings', 'setting' => 'SiteName',
    ) );
    check(
        "{$siteAccess} is unchanged after a {$other} call",
        $iniBack === $ini,
        'before: ' . var_export( $ini, true ) . ' after: ' . var_export( $iniBack, true )
    );

    // The array path exercises groupPlacements(), which is the destructive
    // read; a whole block exercises it across every setting at once.
    callTool( $pipes, 'exp_ini_resolve', array(
        'file' => 'site.ini', 'block' => 'ExtensionSettings', 'siteaccess' => $other,
    ) );
    $iniArrayBack = callTool( $pipes, 'exp_ini_resolve', array(
        'file' => 'site.ini', 'block' => 'ExtensionSettings', 'setting' => 'ActiveExtensions',
    ) );
    check(
        "ActiveExtensions for {$siteAccess} survives a whole-block read of {$other}",
        $iniArrayBack === $iniArray
    );

    $tplBefore = callTool( $pipes, 'exp_template_resolve', array( 'template' => 'node/view/full.tpl' ) );
    callTool( $pipes, 'exp_ini_resolve', array( 'file' => 'site.ini', 'siteaccess' => $other ) );
    $tplAfter = callTool( $pipes, 'exp_template_resolve', array( 'template' => 'node/view/full.tpl' ) );
    check(
        'template resolution survives a foreign-siteaccess INI read',
        $tplBefore === $tplAfter && !empty( $tplAfter['resolved'] ),
        'this is the failure mode PLAN.md section 1 describes'
    );
}

// ── write gate ───────────────────────────────────────────────────────────────
//
// Without --allow-write the write tools must be absent; the inventory check
// above already demands that, since the contract lists them under mode
// "write". Calling one anyway must be refused by the transport, not answered.
if ( $mode === 'read_only' )
{
    fwrite( STDOUT, "\n-- write gate --\n" );

    $refused = rpc( $pipes, array(
        'jsonrpc' => '2.0',
        'id'      => ++$nextId,
        'method'  => 'tools/call',
        'params'  => array( 'name' => 'exp_content_write', 'arguments' => array( 'action' => 'delete', 'node_id' => 2 ) ),
    ), $nextId );

    check(
        'calling an unregistered write tool is refused',
        isset( $refused['error'] ) || ( $refused['result']['isError'] ?? false ) === true,
        'the call was not refused'
    );
}

// ── JSON-RPC conformance ─────────────────────────────────────────────────────
//
// Points where mcp/sdk deviates from JSON-RPC 2.0 or the MCP lifecycle. They
// are not expmcp's to fix, so the deviation is recorded and passes with a
// note; the probe fails only when the behaviour turns into something else.
// The second initialize runs last: it may leave the session in any state.
fwrite( STDOUT, "\n-- JSON-RPC conformance --\n" );

$unknown = rpc( $pipes, array( 'jsonrpc' => '2.0', 'id' => ++$nextId, 'method' => 'expmcp/no-such-method' ), $nextId, 10.0, true );
$code    = $unknown['error']['code'] ?? null;
conformance(
    'an unknown method is answered with -32601 (method not found)',
    $code === -32601,
    $code === -32600,
    'answered -32600 (invalid request)',
    (string)json_encode( $unknown )
);

$fresh = proc_open( $serverCommand, $descriptors, $freshPipes, $rootDir );
if ( is_resource( $fresh ) )
{
    stream_set_blocking( $freshPipes[1], false );
    stream_set_blocking( $freshPipes[2], false );
    $ping = rpc( $freshPipes, array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ), 1, 15.0, true );
    fclose( $freshPipes[0] );
    $stderrOutput .= (string)stream_get_contents( $freshPipes[2] );
    fclose( $freshPipes[1] );
    fclose( $freshPipes[2] );
    proc_close( $fresh );

    conformance(
        'ping before initialize is answered',
        is_array( $ping ) && isset( $ping['result'] ) && ( $ping['id'] ?? null ) === 1,
        // mcp/sdk 0.8 refused without an id, 0.9 and 0.10 with the request's id
        is_array( $ping ) && ( $ping['error']['code'] ?? null ) === -32600,
        'refused with -32600 ("a valid session id is required")',
        (string)json_encode( $ping )
    );
}
else
{
    check( 'ping before initialize is answered', false, 'could not start a second server' );
}

$again = rpc( $pipes, array(
    'jsonrpc' => '2.0',
    'id'      => ++$nextId,
    'method'  => 'initialize',
    'params'  => array(
        'protocolVersion' => PROBE_PROTOCOL_VERSION,
        'capabilities'    => new stdClass(),
        'clientInfo'      => array( 'name' => 'expmcp-probe', 'version' => '1.0' ),
    ),
), $nextId, 10.0, true );
conformance(
    'a second initialize is refused with an error that carries its id',
    is_array( $again ) && isset( $again['error'] ) && ( $again['id'] ?? null ) === $nextId,
    is_array( $again ) && ( $again['error']['code'] ?? null ) === -32600 && !isset( $again['id'] ),
    'refused with -32600 but without the request id',
    (string)json_encode( $again )
);

// ── teardown ─────────────────────────────────────────────────────────────────
fclose( $pipes[0] );
$stderrOutput .= (string)stream_get_contents( $pipes[2] );
fclose( $pipes[1] );
fclose( $pipes[2] );
proc_close( $process );

if ( trim( (string)$stderrOutput ) !== '' )
{
    fwrite( STDOUT, "\n  server stderr:\n" . $stderrOutput . "\n" );
}

fwrite( STDOUT, "\n" . ( $failures === 0 ? "probe passed\n" : "probe failed ({$failures})\n" ) );
exit( $failures === 0 ? 0 : 1 );
