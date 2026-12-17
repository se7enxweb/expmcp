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
 *   - "Authorization: Bearer <token>". A bearer starting with "expmcp_" is a
 *     per-agent token and is verified by the verifier callable (failure: 401
 *     with "WWW-Authenticate: Bearer", or 403 when the user lacks the policy
 *     mcp/use); a wrong per-agent token never falls back to "no token
 *     required". Any other bearer must equal the deprecated shared
 *     [TransportSettings] HttpToken (constant-time compare). Only with no
 *     shared token configured and no bearer sent does a request pass as a
 *     legacy caller. A query parameter is never read as a token;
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

    /** @var callable|null string token -> expMcpPrincipal, throws expMcpAuthException */
    private $verify;

    /** @var expMcpPrincipal|null principal of the last admitted request */
    private $principal = null;

    /** @var WeakReference|null the request that check() admitted (an object id alone could be reused) */
    private $checkedRequest = null;

    /** @var array added to every log line and failure report (e.g. which entry point refused) */
    private $context;

    /** @var bool admit a request that sends no token while no shared token is set */
    private $allowAnonymous;

    /**
     * @param string[] $allowedHosts   host names; IPv6 in brackets
     * @param string   $token          '' when no token is required
     * @param string[] $allowedOrigins full origins ("http://localhost:3000")
     * @param string   $path           the MCP endpoint path ("/mcp")
     * @param callable|null $verify    verifies a per-agent token; null: such tokens are refused
     * @param array    $context        added to log lines and failure reports ("entry" => "endpoint")
     */
    public function __construct( array $allowedHosts, string $token, array $allowedOrigins, string $path,
                                 ResponseFactoryInterface $responseFactory, StreamFactoryInterface $streamFactory,
                                 Psr\Log\LoggerInterface $logger, ?callable $verify = null, array $context = array(),
                                 bool $allowAnonymous = false )
    {
        $this->context         = $context;
        $this->allowAnonymous  = $allowAnonymous;
        $this->verify          = $verify;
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
     * @param callable|null $verify       verifies a per-agent token
     * @return array|null status (int), message (string), challenge (bool: send WWW-Authenticate)
     */
    public static function refusal( ?string $hostHeader, ?string $originHeader, ?string $authorization, array $allowedHosts, string $token,
                                    array $allowedOrigins = array(), string $method = 'POST', ?callable $verify = null,
                                    bool $allowAnonymous = false ): ?array
    {
        return self::evaluate( $hostHeader, $originHeader, $authorization, $allowedHosts, $token, $allowedOrigins, $method, $verify, array(), $allowAnonymous )['refusal'];
    }

    /**
     * Host, Origin and token decision in one pass.
     *
     * @return array refusal (array|null, see refusal()), principal (expMcpPrincipal|null),
     *               reason (string, the token refusal reason or '')
     */
    private static function evaluate( ?string $hostHeader, ?string $originHeader, ?string $authorization, array $allowedHosts, string $token,
                                      array $allowedOrigins, string $method, ?callable $verify, array $context,
                                      bool $allowAnonymous = false ): array
    {
        $refuse = static function ( int $status, string $message, bool $challenge = false, string $reason = '' ): array {
            return array( 'refusal' => array( 'status' => $status, 'message' => $message, 'challenge' => $challenge ),
                          'principal' => null, 'reason' => $reason );
        };

        $host = self::hostOf( (string)$hostHeader );
        if ( $host === '' || !in_array( $host, $allowedHosts, true ) )
        {
            return $refuse( 403, 'Host not allowed.' );
        }

        $preflight = strtoupper( $method ) === 'OPTIONS';
        if ( $originHeader !== null && $originHeader !== '' )
        {
            $origin  = self::normalizeOrigin( $originHeader );
            $allowed = array_map( array( self::class, 'normalizeOrigin' ), $allowedOrigins );
            if ( $origin === '' || !in_array( $origin, $allowed, true ) )
            {
                return $refuse( 403, 'Origin not allowed. Add it to [TransportSettings] AllowedOrigins[] to admit browser requests from it.' );
            }
        }
        elseif ( $preflight )
        {
            return $refuse( 403, 'A preflight request needs an allowed Origin.' );
        }

        if ( $preflight )
        {
            return array( 'refusal' => null, 'principal' => null, 'reason' => '' );
        }

        // Only an absent or empty header may pass as legacy; anything else
        // must be exactly one Bearer token, or it is refused.
        $given  = '';
        $header = trim( (string)$authorization );
        if ( $header !== '' )
        {
            if ( !preg_match( '/^Bearer\s+(\S+)$/i', $header, $m ) )
            {
                return $refuse( 401, 'A valid bearer token is required.', true, 'malformed' );
            }
            $given = $m[1];
        }

        if ( str_starts_with( $given, 'expmcp_' ) )
        {
            if ( $verify === null )
            {
                return $refuse( 401, 'A valid bearer token is required.', true, 'no_verifier' );
            }
            try
            {
                return array( 'refusal' => null, 'principal' => $verify( $given ), 'reason' => '' );
            }
            catch ( expMcpAuthException $e )
            {
                $noPolicy = $e->reason() === expMcpAuthException::NO_POLICY;
                $message  = $noPolicy ? 'The token\'s user may not use expmcp (policy mcp/use missing).'
                                      : 'A valid bearer token is required.';

                return $refuse( $noPolicy ? 403 : 401, $message, !$noPolicy, $e->reason() . ' (prefix ' . $e->prefix() . ')' );
            }
        }

        if ( $given !== '' && $token !== '' && hash_equals( $token, $given ) )
        {
            return array( 'refusal' => null, 'reason' => '',
                          'principal' => new expMcpPrincipal( expMcpPrincipal::KIND_SHARED, 'http' ) );
        }
        if ( $given === '' && $token === '' )
        {
            // Without a token any local process could call the tools; that is opt-in, not the default.
            if ( !$allowAnonymous )
            {
                expMcpTokenService::reportFailure( 'anonymous', '', 'http', $context );

                return $refuse( 401, 'A bearer token is required.', true, 'anonymous' );
            }

            return array( 'refusal' => null, 'reason' => '',
                          'principal' => new expMcpPrincipal( expMcpPrincipal::KIND_LEGACY, 'http' ) );
        }

        if ( $given !== '' )
        {
            // The value itself is never reported. Without a shared token any
            // bearer that is not a per-agent token is simply malformed.
            expMcpTokenService::reportFailure( $token === '' ? 'malformed' : 'shared_token_mismatch', '', 'http', $context );
        }

        return $refuse( 401, 'A valid bearer token is required.', true );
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
        $this->principal = null;
        $this->checkedRequest = null;

        $origin   = $request->getHeaderLine( 'Origin' );
        $method   = strtoupper( $request->getMethod() );
        $decision = self::evaluate(
            $request->getHeaderLine( 'Host' ),
            $origin === '' ? null : $origin,
            $request->getHeaderLine( 'Authorization' ),
            $this->allowedHosts,
            $this->token,
            $this->allowedOrigins,
            $method,
            $this->verify,
            $this->context,
            $this->allowAnonymous
        );
        $refusal = $decision['refusal'];
        if ( $refusal === null )
        {
            $this->principal = $decision['principal'];
            $this->checkedRequest = WeakReference::create( $request );

            return null;
        }

        // Never the token itself: only the refusal reason and public prefix.
        $this->logger->warning( 'HTTP request refused', array(
            'status' => $refusal['status'],
            'reason' => $decision['reason'] !== '' ? $decision['reason'] : $refusal['message'],
            'method' => $method,
            'host'   => $request->getHeaderLine( 'Host' ),
            'origin' => $origin,
        ) + $this->context );

        $response = $this->errorResponse( $refusal['status'], $refusal['message'] );

        return $refusal['challenge'] ? $response->withHeader( 'WWW-Authenticate', 'Bearer' ) : $response;
    }

    /**
     * Carries the decision of check() over to the request the transport built
     * from $checked once it had read the body ($final is a new object). Only
     * when $checked is the request check() admitted last.
     */
    public function adopt( ServerRequestInterface $checked, ServerRequestInterface $final ): void
    {
        if ( $this->checkedRequest !== null && $this->checkedRequest->get() === $checked )
        {
            $this->checkedRequest = WeakReference::create( $final );
        }
    }

    /**
     * Whether check() admitted exactly this request object (or the request
     * adopt() carried its decision to).
     */
    public function admitted( ServerRequestInterface $request ): bool
    {
        return $this->checkedRequest !== null && $this->checkedRequest->get() === $request;
    }

    /**
     * The principal of the last request check() admitted (null after a
     * refusal or for a preflight).
     */
    public function principal(): ?expMcpPrincipal
    {
        return $this->principal;
    }

    /**
     * Refuses with a JSON-RPC error body, answers an allowed preflight
     * itself, or passes the request on and puts the checked origin into the
     * CORS header of the answer.
     */
    public function process( ServerRequestInterface $request, RequestHandlerInterface $handler ): ResponseInterface
    {
        // The transport checked this request before reading its body and
        // adopt()ed the decision for the final request; do not verify again.
        $checked = $this->checkedRequest !== null && $this->checkedRequest->get() === $request;
        if ( !$checked )
        {
            $refusal = $this->check( $request );
            if ( $refusal !== null )
            {
                return $refusal;
            }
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
