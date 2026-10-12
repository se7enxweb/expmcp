<?php

use Mcp\Schema\Content\Content;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;

/**
 * How a tool's answer reaches the client.
 *
 * Left to itself, the SDK turns a handler's return value into content:
 * pretty-printed JSON, a "structuredContent" copy next to it, and isError
 * only when the handler throws. None of that fits the tools here. They
 * report refusals as data (array( 'error' => ... ), with hints next to it),
 * which would arrive as a successful call, and pretty printing plus the copy
 * roughly triples the size of every answer.
 *
 * So every tool handler returns what present() makes of its result, a
 * finished CallToolResult, which the SDK sends as it is:
 *
 *  - compact JSON (no indentation, slashes and Unicode unescaped);
 *  - at most [ToolSettings] ResponseMaxBytes bytes: a larger answer keeps as
 *    many rows of its biggest list as fit and says so under
 *    "response_truncated" (an answer without a list is cut and wrapped);
 *  - an error answer (isErrorResult()) is sent with isError: true. The text
 *    is the same JSON, hints included.
 *
 * A handler that throws is answered by expMcpReferenceHandler with
 * failure(), as isError: true, not as a JSON-RPC error, and in the same
 * shape as a refusal a tool returns: {"error": "<message>"}.
 */
class expMcpPresenter
{
    /** Default of [ToolSettings] ResponseMaxBytes. */
    const DEFAULT_MAX_BYTES = 100000;

    /**
     * A key that makes an answer with an "error" key a record rather than a
     * failure: a content job carries the error it failed with. See
     * isErrorResult().
     */
    const DATA_MARKERS = array( 'job_id' );

    /** @var int */
    private static $maxBytes = self::DEFAULT_MAX_BYTES;

    /**
     * Sets the limit present() applies when it is not given one; the
     * factory sets [ToolSettings] ResponseMaxBytes here.
     */
    public static function setMaxBytes( int $maxBytes ): void
    {
        self::$maxBytes = max( 0, $maxBytes );
    }

    public static function maxBytes(): int
    {
        return self::$maxBytes;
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
     * A tool result as the call result sent to the client: one compact JSON
     * text, with isError where isErrorResult() says so. A CallToolResult a
     * handler made itself is passed on unchanged, a content item is wrapped.
     */
    public static function present( $result, ?int $maxBytes = null ): CallToolResult
    {
        $maxBytes = $maxBytes ?? self::$maxBytes;

        if ( $result instanceof CallToolResult )
        {
            return $result;
        }
        if ( $result instanceof Content )
        {
            return new CallToolResult( array( $result ), false );
        }

        return new CallToolResult( array( new TextContent( self::encode( $result, $maxBytes ) ) ), self::isErrorResult( $result ) );
    }

    /**
     * $result with one more text item after its content, isError kept. The
     * first item stays what the client saw before.
     */
    public static function withNote( CallToolResult $result, string $note ): CallToolResult
    {
        return new CallToolResult( array_merge( $result->content, array( new TextContent( $note ) ) ), $result->isError );
    }

    /**
     * The answer to a handler that threw: isError: true and the JSON
     * {"error": "<message>"}, the shape a tool's own refusal has, so a
     * client reads every failure the same way. The message is
     * redacted here as well, not only by the tools before they throw
     * (expMcpToolBase::guard()): an exception from outside the guard -- the
     * argument binding of the SDK, a service handler, the kernel -- reaches
     * this point unredacted. Secrets always; e-mail and IP addresses while
     * [Privacy] RedactPersonalData is on, and when expmcp.ini cannot be read.
     *
     * @param expMcpRedactor|null $redactor null: built from expmcp.ini
     * @param bool|null           $personal null: [Privacy] RedactPersonalData
     */
    public static function failure( Throwable $e, ?expMcpRedactor $redactor = null, ?bool $personal = null ): CallToolResult
    {
        if ( $redactor === null || $personal === null )
        {
            try
            {
                $ini       = expMcpSettings::ini();
                $redactor ??= expMcpRedactor::fromIni( $ini );
                $personal ??= expMcpSettings::flag( $ini, 'Privacy', 'RedactPersonalData', true );
            }
            catch ( Throwable $ignored )
            {
                $redactor ??= new expMcpRedactor();
                $personal ??= true;
            }
        }

        return new CallToolResult(
            array( new TextContent( self::json( array( 'error' => $redactor->redactMessage( $e->getMessage(), $personal ) ) ) ) ),
            true
        );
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
}
