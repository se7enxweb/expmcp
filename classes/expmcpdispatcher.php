<?php

use PhpMcp\Schema\Content\Content;
use PhpMcp\Schema\Content\TextContent;
use PhpMcp\Schema\Request\CallToolRequest;
use PhpMcp\Schema\Result\CallToolResult;
use PhpMcp\Server\Dispatcher;
use PhpMcp\Server\Protocol;
use PhpMcp\Server\Server;

/**
 * How a tool's answer reaches the client.
 *
 * php-mcp/server 3.3.0 turns a handler's return value into content itself:
 * pretty-printed JSON, and isError only when the handler throws. Neither fits
 * the tools here. They report refusals as data (array( 'error' => … ), with
 * hints next to it), which then arrived as a successful call, and the pretty
 * printing roughly doubles the size of every answer.
 *
 * So the factory hands every native tool's result to present() instead:
 *
 *  - compact JSON (no indentation, slashes and Unicode unescaped);
 *  - at most [ToolSettings] ResponseMaxBytes bytes: a larger answer keeps as
 *    many rows of its biggest list as fit and says so under
 *    "response_truncated" (an answer without a list is cut and wrapped);
 *  - an error answer (isErrorResult()) is marked, and this dispatcher, which
 *    replaces the SDK's in the server's protocol (install()), sends it with
 *    isError: true. The text is the same JSON, hints included.
 *
 * Answers that did not pass through present() -- the generated service
 * tools, whose handlers the service catalog builds -- are given the same
 * treatment here when they consist of one JSON text item.
 *
 * The SDK offers no hook for either; the dispatcher is the class that makes
 * the CallToolResult, and Protocol takes one as a constructor argument but
 * ServerBuilder::build() never passes it. install() sets it afterwards and
 * refuses to start the server when that is no longer possible.
 */
class expMcpDispatcher extends Dispatcher
{
    /** Default of [ToolSettings] ResponseMaxBytes. */
    const DEFAULT_MAX_BYTES = 100000;

    /**
     * A key that makes an answer with an "error" key a record rather than a
     * failure: a content job carries the error it failed with. See
     * isErrorResult().
     */
    const DATA_MARKERS = array( 'job_id' );

    /** @var WeakMap|null Content => bool (true: an error answer), for what present() made. */
    private static $presented = null;

    /** @var int */
    private static $maxBytes = self::DEFAULT_MAX_BYTES;

    /**
     * Puts this dispatcher into the server's protocol.
     *
     * Protocol keeps its dispatcher in a non-public property; install() sets
     * it through reflection and fails closed: when the property is gone (an
     * SDK update) or does not hold this dispatcher afterwards, the server
     * does not start -- it would otherwise send every refusal as a success
     * and every answer unlimited.
     *
     * @throws RuntimeException
     */
    public static function install( Server $server, int $maxBytes = self::DEFAULT_MAX_BYTES ): void
    {
        self::$maxBytes = $maxBytes;

        $protocol      = $server->getProtocol();
        $dispatcher    = self::sdkProperty( Protocol::class, 'dispatcher' );
        $subscriptions = self::sdkProperty( Protocol::class, 'subscriptionManager' );

        $dispatcher->setValue( $protocol, new expMcpDispatcher(
            $server->getConfiguration(), $server->getRegistry(), $subscriptions->getValue( $protocol ) ) );

        if ( !$dispatcher->getValue( $protocol ) instanceof expMcpDispatcher )
        {
            throw new RuntimeException( 'expmcp could not install its dispatcher into ' . Protocol::class
                                        . '::$dispatcher (php-mcp/server changed?). Refusing to start.' );
        }
    }

    /**
     * A property the class declares (not one added at run time), or a
     * RuntimeException that says which one is missing.
     *
     * @throws RuntimeException
     */
    public static function sdkProperty( string $class, string $name ): ReflectionProperty
    {
        if ( !class_exists( $class ) || !( new ReflectionClass( $class ) )->hasProperty( $name ) )
        {
            throw new RuntimeException( "expmcp needs the property {$class}::\${$name} of php-mcp/server 3.3; "
                                        . 'the installed version does not declare it. Refusing to start.' );
        }
        $property = new ReflectionProperty( $class, $name );
        if ( $property->isStatic() )
        {
            throw new RuntimeException( "{$class}::\${$name} is static in the installed php-mcp/server. Refusing to start." );
        }

        return $property;
    }

    public function handleToolCall( CallToolRequest $request ): CallToolResult
    {
        $result = parent::handleToolCall( $request );
        if ( $result->isError )
        {
            return $result;
        }

        $content = $result->content;
        if ( !self::wasPresented( $content ) )
        {
            $content = self::presentForeign( $content );
        }

        foreach ( $content as $item )
        {
            if ( self::marksError( $item ) )
            {
                return new CallToolResult( $content, true );
            }
        }

        return $content === $result->content ? $result : new CallToolResult( $content, false );
    }

    /**
     * The rule for "this answer is an error" (isError: true):
     *
     *   a top-level "error" that is a non-empty string,
     *   unless the answer did its work ("performed": true; the error then
     *   reports a part of it) or is a job record ("job_id"; a job keeps the
     *   error it failed with).
     *
     * Nothing else counts. A confirmation the tool asks for is not an error:
     * it is answered with "confirmation_required": true, "performed": false
     * and a "message", without an "error" key. Errors nested deeper (one
     * failed row in a list) are data.
     */
    public static function isErrorResult( $result ): bool
    {
        if ( !is_array( $result ) || !isset( $result['error'] ) || !is_string( $result['error'] ) || trim( $result['error'] ) === '' )
        {
            return false;
        }
        if ( ( $result['performed'] ?? null ) === true )
        {
            return false;
        }
        foreach ( self::DATA_MARKERS as $marker )
        {
            if ( array_key_exists( $marker, $result ) )
            {
                return false;
            }
        }

        return true;
    }

    /**
     * A tool result as content items: one compact JSON text, marked as error
     * where isErrorResult() says so. Content items a tool returns itself are
     * passed on unchanged.
     *
     * @return Content[]
     */
    public static function present( $result, ?int $maxBytes = null ): array
    {
        $maxBytes = $maxBytes ?? self::$maxBytes;

        if ( $result instanceof Content )
        {
            return array( self::mark( $result, false ) );
        }

        $text = TextContent::make( self::encode( $result, $maxBytes ) );

        return array( self::mark( $text, self::isErrorResult( $result ) ) );
    }

    /**
     * Compact JSON of $result, at most $maxBytes bytes (0: no limit).
     */
    public static function encode( $result, int $maxBytes ): string
    {
        $json = self::json( $result );
        if ( $maxBytes <= 0 || strlen( $json ) <= $maxBytes )
        {
            return $json;
        }

        if ( is_array( $result ) && $result !== array() && !array_is_list( $result ) )
        {
            $path = self::largestList( $result );
            if ( $path !== null )
            {
                $list  = self::pathGet( $result, $path );
                $total = count( $list );
                $best  = null;
                $low   = 0;
                $high  = $total - 1;
                while ( $low <= $high )
                {
                    $keep      = intdiv( $low + $high, 2 );
                    $candidate = self::cut( $result, $path, $list, $keep );
                    $candidate = $candidate + array(
                        'response_truncated' => self::truncationNote( $maxBytes, strlen( $json ), implode( '.', $path ), $keep, $total,
                                                                      self::nextOffset( $result, $path, $keep ) ),
                    );
                    $encoded = self::json( $candidate );
                    if ( strlen( $encoded ) <= $maxBytes )
                    {
                        $best = $encoded;
                        $low  = $keep + 1;
                    }
                    else
                    {
                        $high = $keep - 1;
                    }
                }
                if ( $best !== null )
                {
                    return $best;
                }
            }
        }

        // No list to shorten, or not even an empty one fits: the start of
        // the answer as a string, inside an answer that says what happened.
        return self::json( array(
            'response_truncated' => self::truncationNote( $maxBytes, strlen( $json ), null, null, null ),
            'partial'            => mb_strcut( $json, 0, max( 0, intdiv( $maxBytes, 2 ) - 512 ), 'UTF-8' ),
        ) );
    }

    /**
     * $result with the list at $path cut to $keep rows. When the list is a
     * page of items -- its container carries "returned", "has_more" or
     * "total" -- those say what was sent: "returned" becomes the new count
     * and "has_more" true, so a client paging by them does not skip the
     * rows cut here.
     */
    private static function cut( array $result, array $path, array $list, int $keep ): array
    {
        $result    = self::pathSet( $result, $path, array_slice( $list, 0, $keep ) );
        $parent    = array_slice( $path, 0, -1 );
        $container = self::pathGet( $result, $parent );
        if ( !self::isPage( $container ) )
        {
            return $result;
        }
        if ( array_key_exists( 'returned', $container ) )
        {
            $container['returned'] = $keep;
        }
        $container['has_more'] = true;

        return $parent === array() ? $container : self::pathSet( $result, $parent, $container );
    }

    private static function isPage( $container ): bool
    {
        return is_array( $container )
            && ( array_key_exists( 'returned', $container ) || array_key_exists( 'has_more', $container ) || array_key_exists( 'total', $container ) );
    }

    /**
     * The offset to continue with after a cut page, or null when the answer
     * names no offset of its own.
     */
    private static function nextOffset( array $result, array $path, int $keep ): ?int
    {
        $container = self::pathGet( $result, array_slice( $path, 0, -1 ) );
        if ( !self::isPage( $container ) || !isset( $container['offset'] ) || !is_numeric( $container['offset'] ) )
        {
            return null;
        }

        return (int)$container['offset'] + $keep;
    }

    private static function truncationNote( int $maxBytes, int $bytes, ?string $list, ?int $kept, ?int $total, ?int $nextOffset = null ): array
    {
        $note = array(
            'reason'    => sprintf( 'The answer had %d bytes; [ToolSettings] ResponseMaxBytes allows %d.', $bytes, $maxBytes ),
            'max_bytes' => $maxBytes,
        );
        if ( $list !== null )
        {
            $note['list']     = $list;
            $note['returned'] = $kept;
            $note['of']       = $total;
        }
        if ( $nextOffset !== null )
        {
            $note['next_offset'] = $nextOffset;
            $note['hint'] = sprintf( 'Use offset/limit to page: continue with offset=%d, or ask for fewer rows ("limit") or narrow the query.', $nextOffset );
        }
        else
        {
            $note['hint'] = 'Use offset/limit to page: ask for fewer rows ("limit", "offset") or narrow the query.';
        }

        return $note;
    }

    private static function json( $value ): string
    {
        try
        {
            return json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR );
        }
        catch ( JsonException $e )
        {
            return json_encode( array( 'error' => 'The answer could not be encoded as JSON: ' . $e->getMessage() ) );
        }
    }

    /**
     * The key path of the list (at the top level or one level down) whose
     * JSON is largest, or null when there is none.
     *
     * @return string[]|null
     */
    private static function largestList( array $result ): ?array
    {
        $best     = null;
        $bestSize = -1;
        foreach ( $result as $key => $value )
        {
            if ( !is_array( $value ) || $value === array() )
            {
                continue;
            }
            $candidates = array_is_list( $value ) ? array( array( (string)$key ) ) : array();
            if ( !array_is_list( $value ) )
            {
                foreach ( $value as $inner => $innerValue )
                {
                    if ( is_array( $innerValue ) && $innerValue !== array() && array_is_list( $innerValue ) )
                    {
                        $candidates[] = array( (string)$key, (string)$inner );
                    }
                }
            }
            foreach ( $candidates as $path )
            {
                $size = strlen( self::json( self::pathGet( $result, $path ) ) );
                if ( $size > $bestSize )
                {
                    $best     = $path;
                    $bestSize = $size;
                }
            }
        }

        return $best;
    }

    private static function pathGet( array $data, array $path )
    {
        foreach ( $path as $key )
        {
            $data = $data[$key];
        }

        return $data;
    }

    private static function pathSet( array $data, array $path, $value ): array
    {
        $key = array_shift( $path );
        $data[$key] = $path === array() ? $value : self::pathSet( $data[$key], $path, $value );

        return $data;
    }

    private static function mark( Content $content, bool $isError ): Content
    {
        if ( self::$presented === null )
        {
            self::$presented = new WeakMap();
        }
        self::$presented[$content] = $isError;

        return $content;
    }

    /**
     * Whether present() made the answer's first item (a deprecation note
     * after it does not count).
     */
    private static function wasPresented( array $content ): bool
    {
        return isset( $content[0] ) && self::$presented !== null && isset( self::$presented[$content[0]] );
    }

    public static function marksError( $content ): bool
    {
        return $content instanceof Content && self::$presented !== null && ( self::$presented[$content] ?? false ) === true;
    }

    /**
     * Content a handler returned without present(): one JSON text item is
     * decoded and presented like a native tool's answer; anything else is
     * only held to the size limit.
     *
     * @param Content[] $content
     * @return Content[]
     */
    private static function presentForeign( array $content ): array
    {
        if ( count( $content ) === 1 && $content[0] instanceof TextContent )
        {
            $decoded = json_decode( $content[0]->text, true );
            if ( is_array( $decoded ) )
            {
                return self::present( $decoded );
            }
        }

        $out = array();
        foreach ( $content as $item )
        {
            if ( $item instanceof TextContent && self::$maxBytes > 0 && strlen( $item->text ) > self::$maxBytes )
            {
                $item = TextContent::make( mb_strcut( $item->text, 0, self::$maxBytes, 'UTF-8' )
                                           . sprintf( "\n[response truncated: [ToolSettings] ResponseMaxBytes is %d]", self::$maxBytes ) );
            }
            $out[] = $item;
        }

        return $out;
    }
}
