<?php

use PhpMcp\Server\Contracts\ServerTransportInterface;
use PhpMcp\Server\Exception\TransportException;
use PhpMcp\Server\Transports\StreamableHttpServerTransport;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\HttpServer;
use React\Http\Message\Response as HttpResponse;
use React\Socket\SocketServer;

/**
 * The SDK's streamable HTTP transport with a gate in front of it.
 *
 * php-mcp/server 3.3.0 answers every request that reaches its port: it
 * checks no Host or Origin header and sends "Access-Control-Allow-Origin: *".
 * A web page open in a browser on the same machine could therefore call the
 * tools (DNS rebinding makes even the loopback binding reachable). The
 * transport's request handler is private, so this class puts a middleware
 * in front of it -- the one place the SDK leaves open is ReactPHP's
 * HttpServer, which takes middlewares before the handler. listen() is the
 * SDK's own, with that one addition; it reaches the parent's private state
 * through a closure bound to the parent class.
 *
 * The gate (refusal()):
 *   - Host header: its host part must be on [TransportSettings] AllowedHosts[]
 *     (default localhost, 127.0.0.1, [::1]);
 *   - Origin header, when sent: the whole origin (scheme, host, port) must be
 *     on [TransportSettings] AllowedOrigins[]. That list is empty by default,
 *     so every request with an Origin -- every request a browser makes from a
 *     web page -- is refused. MCP clients outside a browser send none;
 *   - with [TransportSettings] HttpToken set: "Authorization: Bearer <token>"
 *     (a refusal for it says "WWW-Authenticate: Bearer");
 *   - a CORS preflight (OPTIONS) is answered by the gate itself, without a
 *     token, and only for an allowed origin; it never reaches the SDK.
 * The CORS header of the answer names the checked origin instead of "*".
 *
 * listen() reaches into the parent's private members. assertSdkShape()
 * checks before that they are still there, so an SDK update that renames
 * one stops the server instead of starting it without the gate.
 */
class expMcpHttpTransport extends StreamableHttpServerTransport
{
    /**
     * The members of StreamableHttpServerTransport listen() uses, by name.
     * Methods of the event emitter (emit, on) and close() are public.
     */
    const SDK_PROPERTIES = array( 'listening', 'closing', 'host', 'port', 'sslContext', 'socket', 'http', 'loop', 'logger', 'mcpPath' );
    const SDK_METHODS    = array( 'createRequestHandler', 'close', 'emit', 'listen' );

    /**
     * What a transport is asked to do by the SDK: Server::listen() starts it
     * with listen(), the protocol sends with sendMessage() and stops with
     * close(). A further method on the interface could be a second way to
     * start one that the gate does not cover.
     */
    const SDK_TRANSPORT_METHODS = array( 'listen', 'sendMessage', 'close' );

    /** @var string[] lower case */
    private $allowedHosts;

    /** @var string[] normalised by normalizeOrigin() */
    private $allowedOrigins;

    /** @var string */
    private $token;

    public function __construct( string $host, int $port, string $mcpPath, bool $enableJsonResponse, bool $stateless,
                                 array $allowedHosts, string $token, array $allowedOrigins = array() )
    {
        parent::__construct(
            host: $host,
            port: $port,
            mcpPath: $mcpPath,
            enableJsonResponse: $enableJsonResponse,
            stateless: $stateless
        );
        $this->allowedHosts = array_values( array_filter( array_map(
            static function ( $h ) { return strtolower( trim( (string)$h ) ); }, $allowedHosts ), 'strlen' ) );
        $this->allowedOrigins = array_values( array_filter( array_map(
            static function ( $o ) { return self::normalizeOrigin( (string)$o ); }, $allowedOrigins ), 'strlen' ) );
        $this->token = $token;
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
     * The middleware: refuses with a JSON-RPC error body, answers an
     * allowed preflight itself, or passes the request on and puts the
     * checked origin into the CORS header.
     */
    public function gate(): Closure
    {
        $allowed = $this->allowedHosts;
        $origins = $this->allowedOrigins;
        $token   = $this->token;
        $logger  = $this->logger;

        return static function ( ServerRequestInterface $request, callable $next ) use ( $allowed, $origins, $token, $logger ) {
            $origin  = $request->getHeaderLine( 'Origin' );
            $method  = strtoupper( $request->getMethod() );
            $refusal = self::refusal(
                $request->getHeaderLine( 'Host' ),
                $origin === '' ? null : $origin,
                $request->getHeaderLine( 'Authorization' ),
                $allowed,
                $token,
                $origins,
                $method
            );
            if ( $refusal !== null )
            {
                $logger->warning( 'HTTP request refused', array(
                    'status' => $refusal['status'],
                    'reason' => $refusal['message'],
                    'method' => $method,
                    'host'   => $request->getHeaderLine( 'Host' ),
                    'origin' => $origin,
                ) );

                $headers = array( 'Content-Type' => 'application/json' );
                if ( $refusal['status'] === 401 )
                {
                    $headers['WWW-Authenticate'] = 'Bearer';
                }

                return new HttpResponse(
                    $refusal['status'],
                    $headers,
                    json_encode( array( 'jsonrpc' => '2.0', 'id' => null,
                                        'error' => array( 'code' => -32600, 'message' => $refusal['message'] ) ) )
                );
            }

            if ( $method === 'OPTIONS' )
            {
                return new HttpResponse( 204, array(
                    'Access-Control-Allow-Origin'  => $origin,
                    'Access-Control-Allow-Methods' => 'GET, POST, DELETE, OPTIONS',
                    'Access-Control-Allow-Headers' => 'Content-Type, Mcp-Session-Id, Last-Event-ID, Authorization',
                    'Access-Control-Max-Age'       => '600',
                    'Vary'                         => 'Origin',
                ) );
            }

            $cors = static function ( $response ) use ( $origin ) {
                if ( !$response instanceof ResponseInterface )
                {
                    return $response;
                }
                $response = $response->withoutHeader( 'Access-Control-Allow-Origin' );

                return $origin === '' ? $response : $response->withHeader( 'Access-Control-Allow-Origin', $origin )->withAddedHeader( 'Vary', 'Origin' );
            };

            return React\Promise\resolve( $next( $request ) )->then( $cors );
        };
    }

    /**
     * Throws unless the SDK still has what listen() relies on: the parent's
     * members of SDK_PROPERTIES and SDK_METHODS, and a transport interface
     * that starts a transport only through listen().
     *
     * @param string $parentClass   the transport class whose members listen() uses
     * @param string $interfaceName the SDK's transport interface
     * @throws RuntimeException
     */
    public static function assertSdkShape( string $parentClass = StreamableHttpServerTransport::class,
                                           string $interfaceName = ServerTransportInterface::class ): void
    {
        $problems = array();
        if ( !class_exists( $parentClass ) )
        {
            $problems[] = "class {$parentClass} is missing";
        }
        else
        {
            $class = new ReflectionClass( $parentClass );
            foreach ( self::SDK_PROPERTIES as $name )
            {
                if ( !$class->hasProperty( $name ) || $class->getProperty( $name )->isStatic() )
                {
                    $problems[] = "property {$parentClass}::\${$name} is missing";
                }
            }
            foreach ( self::SDK_METHODS as $name )
            {
                if ( !$class->hasMethod( $name ) )
                {
                    $problems[] = "method {$parentClass}::{$name}() is missing";
                }
            }
        }

        if ( !interface_exists( $interfaceName ) )
        {
            $problems[] = "interface {$interfaceName} is missing";
        }
        else
        {
            $interface = new ReflectionClass( $interfaceName );
            $inherited = array();
            foreach ( $interface->getInterfaces() as $parent )
            {
                foreach ( $parent->getMethods() as $method )
                {
                    $inherited[] = $method->getName();
                }
            }
            foreach ( $interface->getMethods() as $method )
            {
                $name = $method->getName();
                if ( !in_array( $name, self::SDK_TRANSPORT_METHODS, true ) && !in_array( $name, $inherited, true ) )
                {
                    $problems[] = "{$interfaceName}::{$name}() is new; it may start a transport without the gate";
                }
            }
            if ( !$interface->hasMethod( 'listen' ) )
            {
                $problems[] = "{$interfaceName}::listen() is missing";
            }
        }

        if ( $problems !== array() )
        {
            throw new RuntimeException(
                'The HTTP transport does not fit the installed php-mcp/server (written for 3.3.0): '
                . implode( '; ', $problems ) . '. Refusing to start without the Host/Origin/token gate.'
            );
        }
    }

    /**
     * StreamableHttpServerTransport::listen() of 3.3.0, with the gate
     * passed to the HttpServer before the SDK's handler.
     */
    public function listen(): void
    {
        self::assertSdkShape();
        $gate = $this->gate();

        Closure::bind( function () use ( $gate ) {
            if ( $this->listening )
            {
                throw new TransportException( 'StreamableHttp transport is already listening.' );
            }
            if ( $this->closing )
            {
                throw new TransportException( 'Cannot listen, transport is closing/closed.' );
            }

            $listenAddress = "{$this->host}:{$this->port}";
            $protocol      = $this->sslContext ? 'https' : 'http';

            try
            {
                $this->socket = new SocketServer( $listenAddress, $this->sslContext ?? array(), $this->loop );
                $this->http   = new HttpServer( $this->loop, $gate, $this->createRequestHandler() );
                $this->http->listen( $this->socket );

                $this->socket->on( 'error', function ( Throwable $error ) {
                    $this->logger->error( 'Socket server error (StreamableHttp).', array( 'error' => $error->getMessage() ) );
                    $this->emit( 'error', array( new TransportException( "Socket server error: {$error->getMessage()}", 0, $error ) ) );
                    $this->close();
                } );

                $this->logger->info( "Server is listening on {$protocol}://{$listenAddress}{$this->mcpPath}" );

                $this->listening = true;
                $this->closing   = false;
                $this->emit( 'ready' );
            }
            catch ( Throwable $e )
            {
                $this->logger->error( "Failed to start StreamableHttp listener on {$listenAddress}", array( 'exception' => $e ) );
                throw new TransportException( "Failed to start StreamableHttp listener on {$listenAddress}: {$e->getMessage()}", 0, $e );
            }
        }, $this, StreamableHttpServerTransport::class )();
    }
}
