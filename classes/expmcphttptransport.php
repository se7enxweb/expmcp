<?php

use Mcp\Server\Server;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * The HTTP listener of `server.php --transport=http`.
 *
 * mcp/sdk's StreamableHttpTransport answers one PSR-7 request per run; it is
 * written for a web server that starts PHP for every request. expmcp boots
 * the kernel once and keeps it, so this class is the long-running part the
 * SDK leaves to the application: it listens on a loopback socket, reads one
 * HTTP/1.1 request per connection, hands it to
 *
 *     $server->run( new StreamableHttpTransport( $request, ..., array( $gate ) ) )
 *
 * and writes the answer back. The sessions live in the server's session
 * store between requests.
 *
 * The middleware list of every transport is exactly the expMcpHttpGate this
 * listener was constructed with; there is no other way in (handle() is the
 * only place a transport is made). The gate checks Host, Origin and the
 * bearer token before the SDK sees the request. What this class answers
 * itself, before the gate, are only requests it cannot read (400, 408,
 * 413, 431); none of them reaches a tool.
 *
 * One request is served at a time, each on a connection of its own
 * ("Connection: close"). That is enough for a local MCP client; a reverse
 * proxy in front can keep connections to its clients open.
 */
class expMcpHttpTransport
{
    /** Request bodies above this are refused with 413, as the SDK does. */
    const MAX_BODY_BYTES = StreamableHttpTransport::DEFAULT_MAX_BODY_BYTES;

    /** Request line and headers together. */
    const MAX_HEADER_BYTES = 65536;

    /**
     * Seconds a client may take to send its whole request, head and body
     * together. The listener serves one connection at a time; without an
     * overall deadline a client sending a byte now and then would hold it
     * indefinitely, before any check of the gate.
     */
    const READ_DEADLINE = 10;

    /** @var Server */
    private $server;

    /** @var expMcpHttpGate */
    private $gate;

    /** @var string */
    private $host;

    /** @var int */
    private $port;

    /** @var string */
    private $path;

    /** @var ServerRequestFactoryInterface */
    private $requestFactory;

    /** @var ResponseFactoryInterface */
    private $responseFactory;

    /** @var StreamFactoryInterface */
    private $streamFactory;

    /** @var Psr\Log\LoggerInterface */
    private $logger;

    /** @var bool Set by SIGINT/SIGTERM; the loop ends after the current request. */
    private $stopping = false;

    /** @var float Seconds for reading one request (READ_DEADLINE). */
    private $readDeadline;

    /** @var float microtime( true ) by which the current request must have arrived. */
    private $deadline = 0.0;

    /** @var bool Whether the answer of the current connection has started. */
    private $responseStarted = false;

    /** @var int Seconds a session stays bound to its caller after its last request. */
    private $sessionTtl;

    /** @var array<string, array{0: string, 1: int}> session id => caller key and last use (unix time) */
    private $sessions = array();

    /**
     * @param float $readDeadline seconds for reading one request; READ_DEADLINE
     *                            unless a test needs a shorter one
     */
    public function __construct( Server $server, expMcpHttpGate $gate, string $host, int $port, string $path,
                                 ServerRequestFactoryInterface $requestFactory, ResponseFactoryInterface $responseFactory,
                                 StreamFactoryInterface $streamFactory, Psr\Log\LoggerInterface $logger,
                                 float $readDeadline = self::READ_DEADLINE, int $sessionTtl = 3600 )
    {
        $this->sessionTtl      = max( 60, $sessionTtl );
        $this->readDeadline    = max( 0.01, $readDeadline );
        $this->server          = $server;
        $this->gate            = $gate;
        $this->host            = $host;
        $this->port            = $port;
        $this->path            = $path;
        $this->requestFactory  = $requestFactory;
        $this->responseFactory = $responseFactory;
        $this->streamFactory   = $streamFactory;
        $this->logger          = $logger;
    }

    /**
     * Answers one request: the gate first, then the SDK. The caller the gate
     * admitted is the current principal while the SDK runs, and a session
     * created by one caller answers only that caller.
     */
    public function handle( ServerRequestInterface $request ): ResponseInterface
    {
        if ( !$this->gate->admitted( $request ) )
        {
            $refusal = $this->gate->check( $request );
            if ( $refusal !== null )
            {
                return $refusal;
            }
        }

        $principal = $this->gate->principal();
        $key       = $principal !== null ? $principal->callerKey() : null;
        $sessionId = $request->getHeaderLine( 'Mcp-Session-Id' );
        $this->expireSessions();

        if ( $sessionId !== '' )
        {
            // The SDK accepts other spellings of the same UUID (upper case,
            // base32, base58); look the session up by its canonical form.
            try
            {
                $sessionId = \Symfony\Component\Uid\Uuid::fromString( $sessionId )->toRfc4122();
            }
            catch ( \Throwable $e )
            {
                // Not a UUID: it is in no entry and is refused below.
            }
            // Only sessions created through this transport exist; an id it
            // does not know is never handed to the SDK. Another caller's
            // session reads as unknown too (404, as the SDK and the web
            // endpoint answer), so a refusal does not confirm that it exists.
            if ( $key !== null
                 && ( !isset( $this->sessions[$sessionId] ) || $this->sessions[$sessionId][0] !== $key ) )
            {
                return $this->plainError( 404, 'Session not found or has expired.' );
            }
            if ( $key !== null )
            {
                $this->sessions[$sessionId][1] = time();
            }
        }

        if ( $principal !== null )
        {
            // A second line behind the table above: the SDK records the
            // caller in a new session and answers any other as unknown (404).
            $bound = $request->withAttribute( StreamableHttpTransport::PRINCIPAL_ATTRIBUTE, $key );
            // The gate admitted $request; it must not verify the copy again.
            $this->gate->adopt( $request, $bound );
            $request = $bound;
        }

        $transport = new StreamableHttpTransport(
            $request,
            $this->responseFactory,
            $this->streamFactory,
            new expMcpSdkLogger( $this->logger ),
            array( $this->gate ),
            self::MAX_BODY_BYTES
        );

        $run      = function () use ( $transport ) { return $this->server->run( $transport ); };
        $response = $principal !== null ? expMcpPrincipal::runWith( $principal, $run ) : $run();

        // A session the SDK just created belongs to the caller that asked.
        $created = $response->getHeaderLine( 'Mcp-Session-Id' );
        if ( $key !== null && $sessionId === '' && $created !== '' )
        {
            $this->sessions[$created] = array( $key, time() );
        }

        return $response;
    }

    private function expireSessions(): void
    {
        $limit = time() - $this->sessionTtl;
        foreach ( $this->sessions as $id => $entry )
        {
            if ( $entry[1] < $limit )
            {
                unset( $this->sessions[$id] );
            }
        }
    }

    /**
     * Binds the socket and serves until SIGINT or SIGTERM.
     *
     * @throws RuntimeException when the address cannot be bound
     */
    public function listen(): void
    {
        $address = 'tcp://' . ( str_contains( $this->host, ':' ) ? '[' . $this->host . ']' : $this->host ) . ':' . $this->port;
        $socket  = @stream_socket_server( $address, $errno, $errstr );
        if ( $socket === false )
        {
            throw new RuntimeException( "Cannot listen on {$address}: {$errstr} ({$errno})" );
        }

        if ( function_exists( 'pcntl_async_signals' ) )
        {
            pcntl_async_signals( true );
            $stop = function () { $this->stopping = true; };
            pcntl_signal( SIGINT, $stop );
            pcntl_signal( SIGTERM, $stop );
        }

        $this->logger->info( 'HTTP transport listening', array( 'url' => 'http://' . $this->host . ':' . $this->port . $this->path ) );

        while ( !$this->stopping )
        {
            $connection = @stream_socket_accept( $socket, 1.0, $peer );
            if ( $connection === false )
            {
                continue;
            }
            try
            {
                $this->serve( $connection, (string)$peer );
            }
            catch ( Throwable $e )
            {
                $this->logger->error( 'HTTP request failed', array( 'exception' => $e ) );
                // The client gets an answer, without details; those are in the log.
                if ( !$this->responseStarted && is_resource( $connection ) )
                {
                    try
                    {
                        $this->writeResponse( $connection, $this->plainError( 500, 'Internal server error.' ) );
                    }
                    catch ( Throwable $ignored )
                    {
                    }
                }
            }
            finally
            {
                if ( is_resource( $connection ) )
                {
                    @fclose( $connection );
                }
            }
        }

        fclose( $socket );
        $this->logger->info( 'HTTP transport stopped' );
    }

    /**
     * @param resource $connection
     */
    private function serve( $connection, string $peer ): void
    {
        $this->responseStarted = false;
        // The deadline is checked with stream_select(); PHP's own read buffer
        // would hold data select() does not see.
        stream_set_read_buffer( $connection, 0 );
        stream_set_timeout( $connection, self::READ_DEADLINE );

        $request  = $this->readRequest( $connection, $peer );
        $response = $request instanceof ResponseInterface ? $request : $this->handle( $request );

        $this->writeResponse( $connection, $response );
    }

    /**
     * Reads from $connection until $buffer holds $needed bytes or $marker,
     * at most until the deadline of the request.
     *
     * @param resource $connection
     * @return string|null null when done; "limit" when $buffer grew past
     *                     $limit, "timeout" at the deadline, "closed" when
     *                     the client stopped sending
     */
    private function fill( $connection, string &$buffer, ?int $needed, ?string $marker, int $limit ): ?string
    {
        while ( ( $needed !== null && strlen( $buffer ) < $needed ) || ( $marker !== null && !str_contains( $buffer, $marker ) ) )
        {
            if ( strlen( $buffer ) > $limit )
            {
                return 'limit';
            }
            $remaining = $this->deadline - microtime( true );
            if ( $remaining <= 0 )
            {
                return 'timeout';
            }
            $read   = array( $connection );
            $write  = null;
            $except = null;
            $ready  = @stream_select( $read, $write, $except, (int)$remaining, (int)( ( $remaining - (int)$remaining ) * 1000000 ) );
            if ( $ready === false )
            {
                return 'closed';
            }
            if ( $ready === 0 )
            {
                return 'timeout';
            }
            $chunk = fread( $connection, 65536 );
            if ( $chunk === false || $chunk === '' )
            {
                if ( feof( $connection ) )
                {
                    return 'closed';
                }
                continue;
            }
            $buffer .= $chunk;
        }

        return null;
    }

    /**
     * The request on $connection, or the error answer when it cannot be read
     * or the gate refuses it.
     *
     * Order: the head (at most MAX_HEADER_BYTES), its syntax, one Host and at
     * most one Content-Length, then the gate (Host, Origin, token) -- and
     * only for a request the gate admits "100 Continue" and the body. All of
     * it within READ_DEADLINE.
     *
     * @param resource $connection
     * @return ServerRequestInterface|ResponseInterface
     */
    private function readRequest( $connection, string $peer )
    {
        $this->deadline = microtime( true ) + $this->readDeadline;

        $buffer  = '';
        $problem = $this->fill( $connection, $buffer, null, "\r\n\r\n", self::MAX_HEADER_BYTES );
        $end     = strpos( $buffer, "\r\n\r\n" );
        if ( $problem === 'limit' || ( $end !== false && $end > self::MAX_HEADER_BYTES ) )
        {
            return $this->plainError( 431, 'Request headers too large.' );
        }
        if ( $problem !== null )
        {
            return $this->plainError( 408, 'Request incomplete.' );
        }
        $head = substr( $buffer, 0, $end );
        $body = substr( $buffer, $end + 4 );

        $lines = explode( "\r\n", $head );
        if ( !preg_match( '#^([A-Z]+) (\S+) HTTP/1\.[01]$#', (string)array_shift( $lines ), $m ) )
        {
            return $this->plainError( 400, 'Malformed request line.' );
        }
        $method = $m[1];
        $target = $m[2];

        $headers = array();
        $counts  = array();
        foreach ( $lines as $line )
        {
            if ( !preg_match( '/^([!#$%&\'*+.^_`|~0-9A-Za-z-]+):[ \t]*(.*?)[ \t]*$/', $line, $h ) )
            {
                return $this->plainError( 400, 'Malformed header line.' );
            }
            $headers[] = array( $h[1], $h[2] );
            $key = strtolower( $h[1] );
            $counts[$key] = ( $counts[$key] ?? 0 ) + 1;
        }
        $header = static function ( $name ) use ( $headers ) {
            foreach ( $headers as $pair )
            {
                if ( strcasecmp( $pair[0], $name ) === 0 )
                {
                    return $pair[1];
                }
            }
            return null;
        };

        // One Host header (RFC 9112 3.2): the gate decides by it, so a second
        // one must not be able to stand next to it. Two Content-Length
        // headers make the end of the body ambiguous.
        if ( ( $counts['host'] ?? 0 ) > 1 )
        {
            return $this->plainError( 400, 'More than one Host header.' );
        }
        if ( ( $counts['content-length'] ?? 0 ) > 1 )
        {
            return $this->plainError( 400, 'More than one Content-Length header.' );
        }

        $hostHeader = (string)$header( 'Host' );
        $uri        = str_starts_with( $target, '/' )
            ? 'http://' . ( $hostHeader !== '' ? $hostHeader : $this->host . ':' . $this->port ) . $target
            : $target;
        $colon      = strrpos( $peer, ':' );

        try
        {
            $request = $this->requestFactory->createServerRequest( $method, $uri, array(
                'REMOTE_ADDR'     => $colon === false ? $peer : substr( $peer, 0, $colon ),
                'REQUEST_METHOD'  => $method,
                'SERVER_PROTOCOL' => 'HTTP/1.1',
            ) );
            foreach ( $headers as $pair )
            {
                // The factory derives a Host header from the URI; the one
                // the client sent replaces it rather than joining it.
                $request = strcasecmp( $pair[0], 'Host' ) === 0
                    ? $request->withHeader( $pair[0], $pair[1] )
                    : $request->withAddedHeader( $pair[0], $pair[1] );
            }
            if ( $hostHeader === '' )
            {
                // No Host header: the gate refuses the request, as before.
                $request = $request->withoutHeader( 'Host' );
            }
        }
        catch ( InvalidArgumentException $e )
        {
            return $this->plainError( 400, 'Malformed request.' );
        }

        // The gate before a single byte of the body is read: a refused
        // client gets neither "100 Continue" nor a reader for 4 MiB. Its
        // decision is carried to the final request (adopt()), so the SDK
        // transport's middleware run in handle() does not verify again.
        $refusal = $this->gate->check( $request );
        if ( $refusal !== null )
        {
            return $refusal;
        }

        $chunked = stripos( (string)$header( 'Transfer-Encoding' ), 'chunked' ) !== false;
        $length  = null;
        if ( !$chunked )
        {
            $length = $header( 'Content-Length' );
            $length = $length === null ? 0 : ( ctype_digit( $length ) ? (int)$length : -1 );
            if ( $length < 0 )
            {
                return $this->plainError( 400, 'Malformed Content-Length.' );
            }
            if ( $length > self::MAX_BODY_BYTES )
            {
                return $this->plainError( 413, sprintf( 'Request body exceeds the maximum allowed size of %d bytes.', self::MAX_BODY_BYTES ) );
            }
        }

        if ( strcasecmp( (string)$header( 'Expect' ), '100-continue' ) === 0 )
        {
            fwrite( $connection, "HTTP/1.1 100 Continue\r\n\r\n" );
        }

        if ( $chunked )
        {
            $body = $this->readChunked( $connection, $body );
            if ( $body instanceof ResponseInterface )
            {
                return $body;
            }
        }
        else
        {
            if ( $this->fill( $connection, $body, $length, null, self::MAX_BODY_BYTES ) !== null )
            {
                return $this->plainError( 408, 'Request body incomplete.' );
            }
            $body = substr( $body, 0, $length );
        }

        $final = $request->withBody( $this->streamFactory->createStream( $body ) );
        $this->gate->adopt( $request, $final );

        return $final;
    }

    /**
     * A chunked body, at most MAX_BODY_BYTES, or the error answer.
     *
     * @param resource $connection
     * @return string|ResponseInterface
     */
    private function readChunked( $connection, string $buffer )
    {
        $body = '';
        while ( true )
        {
            $problem = $this->fill( $connection, $buffer, null, "\r\n", 1024 );
            if ( $problem === 'limit' )
            {
                return $this->plainError( 400, 'Malformed chunked body.' );
            }
            if ( $problem !== null )
            {
                return $this->plainError( 408, 'Request body incomplete.' );
            }
            list( $sizeLine, $buffer ) = explode( "\r\n", $buffer, 2 );
            $sizeText = trim( explode( ';', $sizeLine, 2 )[0] );
            if ( !ctype_xdigit( $sizeText ) || strlen( $sizeText ) > 8 )
            {
                return $this->plainError( 400, 'Malformed chunked body.' );
            }
            $size = (int)hexdec( $sizeText );
            if ( strlen( $body ) + $size > self::MAX_BODY_BYTES )
            {
                return $this->plainError( 413, sprintf( 'Request body exceeds the maximum allowed size of %d bytes.', self::MAX_BODY_BYTES ) );
            }
            if ( $size === 0 )
            {
                // Trailers are not used; the rest of the request is ignored.
                return $body;
            }
            if ( $this->fill( $connection, $buffer, $size + 2, null, self::MAX_BODY_BYTES + 1024 ) !== null )
            {
                return $this->plainError( 408, 'Request body incomplete.' );
            }
            if ( substr( $buffer, $size, 2 ) !== "\r\n" )
            {
                return $this->plainError( 400, 'Malformed chunked body: a chunk does not end with CRLF.' );
            }
            $body  .= substr( $buffer, 0, $size );
            $buffer = substr( $buffer, $size + 2 );
        }
    }

    /**
     * @param resource $connection
     */
    private function writeResponse( $connection, ResponseInterface $response ): void
    {
        $this->responseStarted = true;
        $stream = $response->getBody();
        $size   = $stream->getSize();
        $status = $response->getStatusCode();
        // No body and no Content-Length for these (RFC 9110 8.6).
        $bodyless = $status === 204 || $status === 304 || ( $status >= 100 && $status < 200 );
        if ( $bodyless )
        {
            $size = 0;
        }
        $head   = sprintf( "HTTP/1.1 %d %s\r\n", $response->getStatusCode(), $response->getReasonPhrase() );
        foreach ( $response->withoutHeader( 'Connection' )->withoutHeader( 'Content-Length' )->getHeaders() as $name => $values )
        {
            foreach ( $values as $value )
            {
                $head .= $name . ': ' . str_replace( array( "\r", "\n" ), '', $value ) . "\r\n";
            }
        }
        if ( $size !== null && !$bodyless )
        {
            $head .= 'Content-Length: ' . $size . "\r\n";
        }
        $head .= "Connection: close\r\n\r\n";
        fwrite( $connection, $head );

        if ( $bodyless )
        {
            return;
        }
        if ( $size !== null )
        {
            if ( $stream->isSeekable() )
            {
                $stream->rewind();
            }
            while ( !$stream->eof() )
            {
                $chunk = $stream->read( 65536 );
                if ( $chunk === '' )
                {
                    break;
                }
                fwrite( $connection, $chunk );
            }
            return;
        }

        // A streamed answer (Server-Sent Events): the SDK writes it with echo
        // and flush() while the stream is read. Its output goes to the
        // connection, never to stdout.
        ob_start( static function ( $buffer ) use ( $connection ) {
            if ( $buffer !== '' && is_resource( $connection ) )
            {
                fwrite( $connection, $buffer );
            }
            return '';
        }, 1 );
        try
        {
            $stream->getContents();
        }
        finally
        {
            ob_end_flush();
        }
    }

    private function plainError( int $status, string $message ): ResponseInterface
    {
        $body = json_encode( array( 'jsonrpc' => '2.0', 'id' => null, 'error' => array( 'code' => -32600, 'message' => $message ) ) );

        return $this->responseFactory->createResponse( $status )
            ->withHeader( 'Content-Type', 'application/json' )
            ->withBody( $this->streamFactory->createStream( (string)$body ) );
    }
}
