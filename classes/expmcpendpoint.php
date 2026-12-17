<?php
/**
 * The MCP endpoint of the web stack: checks a PSR-7 request and answers it.
 * Kernel-free; the module view turns the globals into the request
 * (requestFromGlobals()) and emits the answer.
 *
 * Order of the checks in handle():
 *   1. endpoint switched off or siteaccess not on the MCP allowlist: 404;
 *   2. Host, Origin and CORS preflight through expMcpHttpGate with the
 *      endpoint's own lists (an empty host list refuses every host) and no
 *      shared token, so a non-"expmcp_" bearer is always refused;
 *   3. only a verified per-agent token passes: a request the gate let through
 *      without one (no Authorization header) is 401 with
 *      "WWW-Authenticate: Bearer";
 *   4. a server is built for this request with the session store bound to
 *      the token id and answers inside expMcpPrincipal::runWith() through
 *      StreamableHttpTransport, with the gate as its middleware (it reuses
 *      its decision, so the token is verified once) and the body limit
 *      max_body_bytes (larger: 413). A session id that is not a UUID is
 *      answered as an unknown session before any store sees it. The request
 *      carries "token:<id>" as the SDK's principal attribute, so a session
 *      serves only the token that opened it (any other: 404). The write
 *      guard is session-free meanwhile (expMcpWriteGuard::sessionFree());
 *   5. every answer carries "Cache-Control: no-store" and no Set-Cookie.
 * The callable settings['register_listeners'], when given, runs once per
 * request before the token is verified (it registers the failure listeners
 * that record refused tokens). A token is never read from the query string.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Mcp\Server\Transport\StreamableHttpTransport;
use Symfony\Component\Uid\Uuid;

final class expMcpEndpoint
{
    private array $settings;
    private string $siteAccess;
    /** @var callable string token -> expMcpPrincipal, throws expMcpAuthException */
    private $verify;
    /** @var callable (expMcpPrincipal, SessionStoreInterface) -> Mcp\Server\Server */
    private $buildServer;
    /** @var callable (int tokenId) -> SessionStoreInterface */
    private $storeFor;
    private ResponseFactoryInterface $responses;
    private StreamFactoryInterface $streams;
    private Psr\Log\LoggerInterface $logger;
    private ?expMcpHttpGate $gate = null;

    /**
     * @param array $settings enabled (bool), allowed_siteaccesses, allowed_hosts, allowed_origins (string[]),
     *                        max_body_bytes, session_ttl (int), profile (string),
     *                        shared_token (string, only to recognise it; never accepted),
     *                        register_listeners (callable, optional, called once per request)
     */
    public function __construct( array $settings, string $siteAccess, callable $verify, callable $buildServer,
                                 callable $storeFor, ResponseFactoryInterface $responses,
                                 StreamFactoryInterface $streams, Psr\Log\LoggerInterface $logger )
    {
        $this->settings    = $settings;
        $this->siteAccess  = $siteAccess;
        $this->verify      = $verify;
        $this->buildServer = $buildServer;
        $this->storeFor    = $storeFor;
        $this->responses   = $responses;
        $this->streams     = $streams;
        $this->logger      = $logger;
    }

    public function handle( ServerRequestInterface $request ): ResponseInterface
    {
        return self::finish( $this->answer( $request ) );
    }

    private function answer( ServerRequestInterface $request ): ResponseInterface
    {
        // 1. Switched off or not allowlisted: indistinguishable from no endpoint.
        $siteAccesses = array_map( 'strval', (array)( $this->settings['allowed_siteaccesses'] ?? array() ) );
        if ( ( $this->settings['enabled'] ?? false ) !== true || !in_array( $this->siteAccess, $siteAccesses, true ) )
        {
            return $this->error( 404, 'Not found.' );
        }

        // Before verification, so a refused token is recorded too.
        if ( isset( $this->settings['register_listeners'] ) && is_callable( $this->settings['register_listeners'] ) )
        {
            ( $this->settings['register_listeners'] )();
        }

        // 2. Host, Origin, preflight. No shared token ('') and no loopback
        // default: an empty host list refuses every host.
        $gate = new expMcpHttpGate(
            (array)( $this->settings['allowed_hosts'] ?? array() ),
            '',
            (array)( $this->settings['allowed_origins'] ?? array() ),
            $request->getUri()->getPath(),
            $this->responses,
            $this->streams,
            $this->logger,
            $this->verify,
            array( 'entry' => 'endpoint' ),
            // The endpoint refuses a caller without an agent token itself, after the gate (step 3).
            true
        );
        $this->gate = $gate;

        return $gate->process( $request, new class( $this, $gate ) implements RequestHandlerInterface {
            public function __construct( private expMcpEndpoint $endpoint, private expMcpHttpGate $gate )
            {
            }

            public function handle( ServerRequestInterface $request ): ResponseInterface
            {
                return $this->endpoint->admitted( $request, $this->gate->principal() );
            }
        } );
    }

    /**
     * Called by the gate's inner handler for a request that passed Host and
     * Origin. Only a verified per-agent token goes further.
     *
     * @internal
     */
    public function admitted( ServerRequestInterface $request, ?expMcpPrincipal $principal ): ResponseInterface
    {
        // 3. Without a shared token the gate passes a request without bearer
        // as legacy; the endpoint never accepts that.
        if ( $principal === null || !$principal->isToken() || $principal->tokenId() <= 0 )
        {
            expMcpTokenService::reportFailure( 'malformed', '', 'http', array( 'entry' => 'endpoint' ) );
            $this->logger->warning( 'HTTP request refused', array( 'status' => 401, 'reason' => 'no per-agent token', 'entry' => 'endpoint' ) );

            return $this->error( 401, 'A valid bearer token is required.' )->withHeader( 'WWW-Authenticate', 'Bearer' );
        }

        // 4. A session id that is not a UUID never reaches the store; it is
        // answered exactly like a session the store does not know.
        $sessionIds = $request->getHeader( 'Mcp-Session-Id' );
        if ( count( $sessionIds ) === 1 && $sessionIds[0] !== '' && !Uuid::isValid( $sessionIds[0] ) )
        {
            return $this->error( 404, 'Session not found or has expired.' );
        }

        // The SDK records this principal in a new session and answers any
        // other principal, or a session without the record, as unknown (404).
        $bound = $request->withAttribute( StreamableHttpTransport::PRINCIPAL_ATTRIBUTE, $principal->callerKey() );
        if ( $this->gate !== null )
        {
            // The gate verified $request; it must not verify the copy again.
            $this->gate->adopt( $request, $bound );
        }
        $request = $bound;

        $server = ( $this->buildServer )( $principal, ( $this->storeFor )( $principal->tokenId() ) );
        $limit  = max( 1, (int)( $this->settings['max_body_bytes'] ?? StreamableHttpTransport::DEFAULT_MAX_BODY_BYTES ) );
        $middleware = $this->gate !== null ? array( $this->gate ) : array();

        // A write tool must not start a web session for its acting user.
        $guarded = class_exists( 'expMcpWriteGuard' );
        try
        {
            if ( $guarded )
            {
                expMcpWriteGuard::sessionFree( true );
            }

            return expMcpPrincipal::runWith( $principal, function () use ( $server, $request, $middleware, $limit ): ResponseInterface {
                return $server->run( new StreamableHttpTransport( $request, $this->responses, $this->streams, $this->logger, $middleware, $limit ) );
            } );
        }
        finally
        {
            if ( $guarded )
            {
                expMcpWriteGuard::sessionFree( false );
            }
        }
    }

    /**
     * The request the module view hands to handle(), built from $_SERVER and
     * the raw body. Authorization comes from HTTP_AUTHORIZATION, else from
     * REDIRECT_HTTP_AUTHORIZATION (set by a rewrite that hides the header);
     * the query string is never consulted for a token.
     */
    public static function requestFromGlobals( array $server, string $body, ServerRequestFactoryInterface $requests,
                                               StreamFactoryInterface $streams ): ServerRequestInterface
    {
        $method = strtoupper( (string)( $server['REQUEST_METHOD'] ?? 'GET' ) );
        $uri    = (string)( $server['REQUEST_URI'] ?? '/' );
        if ( $uri === '' || $uri[0] !== '/' )
        {
            $uri = '/';
        }

        $request = $requests->createServerRequest( $method, $uri );

        foreach ( $server as $key => $value )
        {
            if ( !is_string( $key ) || !is_scalar( $value ) || !str_starts_with( $key, 'HTTP_' ) || $key === 'HTTP_AUTHORIZATION' )
            {
                continue;
            }
            $name = str_replace( ' ', '-', ucwords( strtolower( str_replace( '_', ' ', substr( $key, 5 ) ) ) ) );
            if ( $name === '' )
            {
                continue;
            }
            $request = $request->withHeader( $name, (string)$value );
        }
        foreach ( array( 'CONTENT_TYPE' => 'Content-Type', 'CONTENT_LENGTH' => 'Content-Length' ) as $key => $name )
        {
            if ( isset( $server[$key] ) && is_scalar( $server[$key] ) && (string)$server[$key] !== '' )
            {
                $request = $request->withHeader( $name, (string)$server[$key] );
            }
        }

        $authorization = '';
        foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key )
        {
            if ( isset( $server[$key] ) && is_string( $server[$key] ) && $server[$key] !== '' )
            {
                $authorization = $server[$key];
                break;
            }
        }
        if ( $authorization !== '' )
        {
            $request = $request->withHeader( 'Authorization', $authorization );
        }

        return $request->withBody( $streams->createStream( $body ) );
    }

    private static function finish( ResponseInterface $response ): ResponseInterface
    {
        return $response->withoutHeader( 'Set-Cookie' )->withHeader( 'Cache-Control', 'no-store' );
    }

    private function error( int $status, string $message ): ResponseInterface
    {
        $body = json_encode( array( 'jsonrpc' => '2.0', 'id' => null,
                                    'error' => array( 'code' => -32600, 'message' => $message ) ) );

        return $this->responses->createResponse( $status )
            ->withHeader( 'Content-Type', 'application/json' )
            ->withBody( $this->streams->createStream( (string)$body ) );
    }
}
