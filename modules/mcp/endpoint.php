<?php
/**
 * The view mcp/endpoint: the MCP endpoint inside the web stack.
 *
 * It answers a program, never a person: no page layout, no debug report,
 * never cached, never a cookie. It does not use the web session or the
 * signed-in user; the per-agent bearer token checked by expMcpEndpoint is
 * the only permission ([HttpEndpoint] in expmcp.ini). In order: debug off,
 * an open session closed, the body read with a bound, the PSR-7 request
 * built, expMcpEndpoint::handle(), the answer emitted, then cleanExit()
 * (never inside a catch of Throwable, it ends the request).
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

eZDebug::updateSettings( array( 'debug-enabled' => false ) );

// The kernel may have opened a session (a cookie came along); release it
// at once so nothing of it is read further or written back by this request.
if ( session_status() === PHP_SESSION_ACTIVE )
{
    session_write_close();
}

$expmcpRoot = eZSys::rootDir();
$expmcpLogger = new expMcpLogger( $expmcpRoot . '/var/log/expmcp.log' );

try
{
    $ini = expMcpSettings::ini();
    $logFile = (string)expMcpSettings::value( $ini, 'LogSettings', 'LogFile', 'var/log/expmcp.log' );
    $expmcpLogger = new expMcpLogger(
        str_starts_with( $logFile, '/' ) ? $logFile : $expmcpRoot . '/' . $logFile,
        (string)expMcpSettings::value( $ini, 'LogSettings', 'LogLevel', 'info' ),
        expMcpRedactor::fromIni( $ini ),
        (int)expMcpSettings::value( $ini, 'LogSettings', 'RotateSize', '10485760' ),
        (int)expMcpSettings::value( $ini, 'LogSettings', 'RotateKeep', '5' )
    );

    $siteAccess = isset( $GLOBALS['eZCurrentAccess']['name'] ) ? (string)$GLOBALS['eZCurrentAccess']['name'] : '';
    $maxBody = max( 1, (int)expMcpSettings::value( $ini, 'HttpEndpoint', 'MaxBodyBytes', '4194304' ) );
    $ttl = max( 1, (int)expMcpSettings::value( $ini, 'HttpEndpoint', 'SessionTtlSeconds', '3600' ) );
    $profile = trim( (string)expMcpSettings::value( $ini, 'HttpEndpoint', 'Profile', '' ) );

    // One byte more than the limit, so the endpoint can tell "too large"
    // apart from "exactly at the limit" without reading an unbounded body.
    $body = '';
    $input = @fopen( 'php://input', 'rb' );
    if ( $input )
    {
        $body = (string)stream_get_contents( $input, $maxBody + 1 );
        fclose( $input );
    }

    $requests  = Http\Discovery\Psr17FactoryDiscovery::findServerRequestFactory();
    $responses = Http\Discovery\Psr17FactoryDiscovery::findResponseFactory();
    $streams   = Http\Discovery\Psr17FactoryDiscovery::findStreamFactory();
    $request   = expMcpEndpoint::requestFromGlobals( $_SERVER, $body, $requests, $streams );

    $security = new expMcpSecurity( $ini, false, 'http' );
    $logger = $expmcpLogger;
    $endpoint = new expMcpEndpoint(
        array(
            'enabled'              => expMcpSettings::flag( $ini, 'HttpEndpoint', 'Enabled', false ),
            'allowed_siteaccesses' => $security->allowedSiteAccesses(),
            'allowed_hosts'        => expMcpSettings::listSetting( $ini, 'HttpEndpoint', 'AllowedHosts' ),
            'allowed_origins'      => expMcpSettings::listSetting( $ini, 'HttpEndpoint', 'AllowedOrigins' ),
            'max_body_bytes'       => $maxBody,
            'session_ttl'          => $ttl,
            'profile'              => $profile,
            'shared_token'         => trim( (string)expMcpSettings::value( $ini, 'TransportSettings', 'HttpToken', '' ) ),
            // Refused tokens go to the audit trail; registered before verification.
            'register_listeners'   => static function () use ( $siteAccess, $ini ): void {
                // Once per process and siteaccess: a persistent worker would otherwise record every refusal N times.
                if ( isset( $GLOBALS['expMcpEndpointFailureListener'][$siteAccess] ) )
                {
                    return;
                }
                $GLOBALS['expMcpEndpointFailureListener'][$siteAccess] = true;
                expMcpTokenService::addFailureListener( array( new expMcpAuditStore( $siteAccess, $ini ), 'authFailed' ) );
                // Counts refusals against a request guard in front of the site, if one is loaded.
                expMcpTokenService::addFailureListener( 'expMcpRequestGuard::failedSignIn' );
            },
        ),
        $siteAccess,
        static function ( string $bearer ): expMcpPrincipal {
            return ( new expMcpTokenService() )->verify( $bearer, 'http' );
        },
        static function ( expMcpPrincipal $principal, Mcp\Server\Session\SessionStoreInterface $store ) use ( $ini, $logger, $security, $siteAccess, $profile ): Mcp\Server\Server {
            $factory = new expMcpServerFactory( $ini, $logger, $security, $siteAccess, $profile !== '' ? $profile : null );
            return $factory->setSessionStore( $store )->build();
        },
        static function ( int $tokenId ) use ( $ttl ): Mcp\Server\Session\SessionStoreInterface {
            return new expMcpDatabaseSessionStore( $tokenId, $ttl );
        },
        $responses,
        $streams,
        $logger
    );

    $response = $endpoint->handle( $request );
}
catch ( Throwable $e )
{
    // No detail leaves the server; the log line goes through the redactor.
    $expmcpLogger->error( 'Endpoint request failed', array( 'exception' => $e, 'entry' => 'endpoint' ) );
    $response = null;
}

// Emit: anything the kernel buffered so far is dropped.
if ( method_exists( 'eZExecution', 'discardOutputBuffers' ) )
{
    eZExecution::discardOutputBuffers();
}
else
{
    for ( $level = 0; $level < 64 && ob_get_level() > 0; $level++ )
    {
        ob_end_clean();
    }
}

if ( $response === null )
{
    if ( !headers_sent() )
    {
        http_response_code( 500 );
        header( 'Content-Type: application/json' );
        header( 'Cache-Control: no-store' );
        header_remove( 'Set-Cookie' );
    }
    echo '{"jsonrpc":"2.0","id":null,"error":{"code":-32603,"message":"Internal error."}}';
}
else
{
    if ( !headers_sent() )
    {
        header( sprintf( 'HTTP/%s %d %s', $response->getProtocolVersion(), $response->getStatusCode(), $response->getReasonPhrase() ), true, $response->getStatusCode() );
        header_remove( 'Set-Cookie' );
        foreach ( $response->getHeaders() as $name => $values )
        {
            if ( strcasecmp( (string)$name, 'Set-Cookie' ) === 0 )
            {
                continue;
            }
            foreach ( $values as $i => $value )
            {
                header( $name . ': ' . $value, $i === 0 );
            }
        }
    }
    // A streamed body (CallbackStream) produces its content while read: read to the end.
    $stream = $response->getBody();
    if ( $stream->isSeekable() )
    {
        $stream->rewind();
    }
    while ( !$stream->eof() )
    {
        $chunk = $stream->read( 8192 );
        if ( $chunk === '' )
        {
            break;
        }
        echo $chunk;
        flush();
    }
}

// Nothing in this request may have started a web session; if something did,
// it is a defect worth a log line (the answer itself carried no cookie).
if ( class_exists( 'eZSession' ) && eZSession::hasStarted() )
{
    $expmcpLogger->warning( 'A web session was started during an endpoint request', array( 'entry' => 'endpoint' ) );
}

eZExecution::cleanExit();
