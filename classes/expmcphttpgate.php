<?php

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The gate in front of the HTTP transport, as PSR-15 middleware of the SDK's
 * StreamableHttpTransport (it replaces the SDK's default stack, see below).
 *
 * The SDK answers every request that reaches its handler. A web page open in
 * a browser on the same machine could therefore call the tools (DNS
 * rebinding makes even the loopback binding reachable). This gate runs
 * first, before the SDK reads the body or classifies the protocol era, so
 * it covers every request of both eras:
 *
 *   - Host header: its host part must be on [TransportSettings] AllowedHosts[]
 *     (default localhost, 127.0.0.1, [::1]);
 *   - Origin header, when sent: the whole origin (scheme, host, port) must be
 *     on [TransportSettings] AllowedOrigins[]. That list is empty by default,
 *     so every request with an Origin -- every request a browser makes from a
 *     web page -- is refused. MCP clients outside a browser send none;
 *   - with [TransportSettings] HttpToken set: "Authorization: Bearer <token>",
 *     compared in constant time (a refusal for it says "WWW-Authenticate:
 *     Bearer");
 *   - a CORS preflight (OPTIONS) is answered by the gate itself, without a
 *     token, and only for an allowed origin; it never reaches the SDK;
 *   - only then the path: anything but [TransportSettings] Path is 404.
 * The CORS header of an answer names the checked origin, never "*".
 *
 * The SDK's default middleware (CorsMiddleware, DnsRebindingProtection-
 * Middleware) is not used: this gate does what both do, with expmcp's
 * settings, and a second, more lenient CORS layer after it could only widen
 * what it allows.
 */
class expMcpHttpGate implements MiddlewareInterface
{
    /** Request headers a browser may send after an allowed preflight. */
    const ALLOWED_HEADERS = 'Accept, Authorization, Content-Type, Last-Event-ID, Mcp-Protocol-Version, Mcp-Session-Id, Mcp-Method, Mcp-Name';

    /** @var string[] lower case */
    private $allowedHosts;

    /** @var string[] normalised by normalizeOrigin() */
    private $allowedOrigins;

    /** @var string */
    private $token;

    /** @var string */
    private $path;

    /** @var ResponseFactoryInterface */
    private $responseFactory;

    /** @var StreamFactoryInterface */
    private $streamFactory;

    /** @var Psr\Log\LoggerInterface */
    private $logger;

    /**
     * @param string[] $allowedHosts   host names; IPv6 in brackets
     * @param string   $token          '' when no token is required
     * @param string[] $allowedOrigins full origins ("http://localhost:3000")
     * @param string   $path           the MCP endpoint path ("/mcp")
     */
    public function __construct( array $allowedHosts, string $token, array $allowedOrigins, string $path,
                                 ResponseFactoryInterface $responseFactory, StreamFactoryInterface $streamFactory,
                                 Psr\Log\LoggerInterface $logger )
    {
        $this->allowedHosts = array_values( array_filter( array_map(
            static function ( $h ) { return strtolower( trim( (string)$h ) ); }, $allowedHosts ), 'strlen' ) );
        $this->allowedOrigins = array_values( array_filter( array_map(
            static function ( $o ) { return self::normalizeOrigin( (string)$o ); }, $allowedOrigins ), 'strlen' ) );
        $this->token           = $token;
        $this->path            = '/' . ltrim( $path, '/' );
        $this->responseFactory = $responseFactory;
        $this->streamFactory   = $streamFactory;
        $this->logger          = $logger;
    }

    /**
     * Why a request is refused, or null when it may pass.
     *
     * @param string|null $hostHeader     the Host header ("localhost:8080")
     * @param string|null $originHeader   the Origin header, null when not sent
     * @param string|null $authorization  the Authorization header
     * @param string[]    $allowedHosts   host names, lower case, IPv6 in brackets
     * @param string      $token          '' when no token is required
     * @param string[]    $allowedOrigins full origins ("http://localhost:3000")
     * @param string      $method         the HTTP method; OPTIONS is a preflight
     * @return array|null status (int), message (string)
     */
    public static function refusal( ?string $hostHeader, ?string $originHeader, ?string $authorization, array $allowedHosts, string $token,
                                    array $allowedOrigins = array(), string $method = 'POST' ): ?array
    {
        $host = self::hostOf( (string)$hostHeader );
        if ( $host === '' || !in_array( $host, $allowedHosts, true ) )
        {
            return array( 'status' => 403, 'message' => 'Host not allowed.' );
        }

        $preflight = strtoupper( $method ) === 'OPTIONS';
        if ( $originHeader !== null && $originHeader !== '' )
        {
            $origin  = self::normalizeOrigin( $originHeader );
            $allowed = array_map( array( self::class, 'normalizeOrigin' ), $allowedOrigins );
            if ( $origin === '' || !in_array( $origin, $allowed, true ) )
            {
                return array( 'status' => 403, 'message' => 'Origin not allowed. Add it to [TransportSettings] AllowedOrigins[] to admit browser requests from it.' );
            }
        }
        elseif ( $preflight )
        {
            return array( 'status' => 403, 'message' => 'A preflight request needs an allowed Origin.' );
        }

        if ( $token !== '' && !$preflight )
        {
            $given = '';
            if ( preg_match( '/^\s*Bearer\s+(\S+)\s*$/i', (string)$authorization, $m ) )
            {
                $given = $m[1];
            }
            if ( $given === '' || !hash_equals( $token, $given ) )
            {
                return array( 'status' => 401, 'message' => 'A valid bearer token is required.' );
            }
        }

        return null;
    }

    /**
     * An origin as "scheme://host[:port]", lower case, the scheme's default
     * port left out and an IPv6 address in brackets; '' when it is none
     * (an opaque "null", a path, a missing scheme).
     */
    public static function normalizeOrigin( string $origin ): string
    {
        $origin = trim( $origin );
        if ( !preg_match( '#^[a-z][a-z0-9+.-]*://[^/?\#]+/?$#i', $origin ) )
        {
            return '';
        }
        $parts  = parse_url( rtrim( $origin, '/' ) );
        $scheme = strtolower( (string)( $parts['scheme'] ?? '' ) );
        $host   = strtolower( (string)( $parts['host'] ?? '' ) );
        if ( $scheme === '' || $host === '' || isset( $parts['user'] ) || isset( $parts['pass'] ) )
        {
            return '';
        }
        if ( str_contains( $host, ':' ) && $host[0] !== '[' )
        {
            $host = '[' . $host . ']';
        }
        $port = isset( $parts['port'] ) ? (int)$parts['port'] : null;
        if ( ( $scheme === 'http' && $port === 80 ) || ( $scheme === 'https' && $port === 443 ) )
        {
            $port = null;
        }

        return $scheme . '://' . $host . ( $port === null ? '' : ':' . $port );
    }

    /**
     * The host part of a Host header, lower case; an IPv6 address keeps its
     * brackets ("[::1]:8080" -> "[::1]").
     */
    public static function hostOf( string $hostHeader ): string
    {
        $hostHeader = strtolower( trim( $hostHeader ) );
        if ( $hostHeader === '' )
        {
            return '';
        }
        if ( $hostHeader[0] === '[' )
        {
            $end = strpos( $hostHeader, ']' );
            return $end === false ? '' : substr( $hostHeader, 0, $end + 1 );
        }

        return explode( ':', $hostHeader, 2 )[0];
    }

    /**
     * The refusal of $request (Host, Origin, token), logged, or null when it
     * may pass. Needs the headers only: expMcpHttpTransport asks before it
     * reads a request body or answers "Expect: 100-continue", so a client
     * the gate refuses cannot make the server read its body.
     */
    public function check( ServerRequestInterface $request ): ?ResponseInterface
    {
        $origin  = $request->getHeaderLine( 'Origin' );
        $method  = strtoupper( $request->getMethod() );
        $refusal = self::refusal(
            $request->getHeaderLine( 'Host' ),
            $origin === '' ? null : $origin,
            $request->getHeaderLine( 'Authorization' ),
            $this->allowedHosts,
            $this->token,
            $this->allowedOrigins,
            $method
        );
        if ( $refusal === null )
        {
            return null;
        }

        $this->logger->warning( 'HTTP request refused', array(
            'status' => $refusal['status'],
            'reason' => $refusal['message'],
            'method' => $method,
            'host'   => $request->getHeaderLine( 'Host' ),
            'origin' => $origin,
        ) );

        $response = $this->errorResponse( $refusal['status'], $refusal['message'] );

        return $refusal['status'] === 401 ? $response->withHeader( 'WWW-Authenticate', 'Bearer' ) : $response;
    }

    /**
     * Refuses with a JSON-RPC error body, answers an allowed preflight
     * itself, or passes the request on and puts the checked origin into the
     * CORS header of the answer.
     */
    public function process( ServerRequestInterface $request, RequestHandlerInterface $handler ): ResponseInterface
    {
        $refusal = $this->check( $request );
        if ( $refusal !== null )
        {
            return $refusal;
        }

        $origin = $request->getHeaderLine( 'Origin' );
        $method = strtoupper( $request->getMethod() );

        if ( $method === 'OPTIONS' )
        {
            return $this->responseFactory->createResponse( 204 )
                ->withHeader( 'Access-Control-Allow-Origin', $origin )
                ->withHeader( 'Access-Control-Allow-Methods', 'GET, POST, DELETE, OPTIONS' )
                ->withHeader( 'Access-Control-Allow-Headers', self::ALLOWED_HEADERS )
                ->withHeader( 'Access-Control-Max-Age', '600' )
                ->withHeader( 'Vary', 'Origin' );
        }

        if ( rtrim( $request->getUri()->getPath(), '/' ) !== rtrim( $this->path, '/' ) )
        {
            return $this->cors( $this->errorResponse( 404, 'Not found. The MCP endpoint is ' . $this->path . '.' ), $origin );
        }

        return $this->cors( $handler->handle( $request ), $origin );
    }

    private function cors( ResponseInterface $response, string $origin ): ResponseInterface
    {
        $response = $response->withoutHeader( 'Access-Control-Allow-Origin' );
        if ( $origin === '' )
        {
            return $response;
        }

        return $response->withHeader( 'Access-Control-Allow-Origin', $origin )
                        ->withHeader( 'Access-Control-Expose-Headers', 'Mcp-Session-Id' )
                        ->withAddedHeader( 'Vary', 'Origin' );
    }

    private function errorResponse( int $status, string $message ): ResponseInterface
    {
        $body = json_encode( array( 'jsonrpc' => '2.0', 'id' => null,
                                    'error' => array( 'code' => -32600, 'message' => $message ) ) );

        return $this->responseFactory->createResponse( $status )
            ->withHeader( 'Content-Type', 'application/json' )
            ->withBody( $this->streamFactory->createStream( (string)$body ) );
    }
}
