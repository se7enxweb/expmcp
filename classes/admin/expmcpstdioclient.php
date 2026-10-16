<?php
/**
 * A minimal MCP client for the admin module: starts the real expmcp server
 * over stdio, performs the handshake, optionally lists the tools, makes one or
 * more tools/call requests and stops the server again.
 *
 * Going through the process rather than calling the tool classes in the web
 * request keeps two promises: the result is byte for byte what an AI client
 * receives, and the web request never boots a second siteaccess in-process.
 *
 * The server is never started with --allow-write. Write tools are therefore
 * not registered in it at all, whatever is asked of it.
 */
class expMcpStdioClient
{
    /**
     * The protocol version asked for in the handshake: the newest one that is
     * negotiated through initialize (2025-11-25). A server may answer with an
     * older one it supports; SUPPORTED_PROTOCOL_VERSIONS are those this
     * client can continue with (it uses nothing a later version added).
     */
    const PROTOCOL_VERSION = '2025-11-25';

    const SUPPORTED_PROTOCOL_VERSIONS = array( '2024-11-05', '2025-03-26', '2025-06-18', '2025-11-25' );

    /** @var string */
    private $siteAccess;

    /** @var float */
    private $timeout;

    /** @var resource|null */
    private $process = null;

    /** @var array */
    private $pipes = array();

    /** @var string */
    private $stdoutBuffer = '';

    /** @var string */
    private $stderr = '';

    /** @var array Responses by id. */
    private $responses = array();

    /** @var int */
    private $nextId = 0;

    /** @var float */
    private $deadline = 0.0;

    /** @var array The command, for display. */
    private $command = array();

    /** @var bool Pass --allow-write to the server. Only the CLI command "call" does, on request. */
    private $allowWrite = false;

    /**
     * @param bool $allowWrite Start the server with --allow-write. The admin module never does;
     *                         the server still registers write tools only when [Security] AllowWrite=true.
     */
    /** @var string|null Tool profile passed as --profile, null for [Tools] Profile. */
    private $profile = null;

    public function __construct( $siteAccess, $timeout = 30, $allowWrite = false, ?string $profile = null )
    {
        $this->siteAccess = (string)$siteAccess;
        $this->timeout    = max( 5.0, (float)$timeout );
        $this->allowWrite = (bool)$allowWrite;
        $this->profile    = ( $profile === null || $profile === '' ) ? null : $profile;
    }

    /**
     * The profile a call of $toolName needs: null (the configured one) when
     * that profile registers the tool, else "all", so the console and the
     * call command reach every tool the server can have.
     */
    public static function profileFor( $toolName )
    {
        $selection = new expMcpToolSelection( expMcpAdmin::ini() );
        if ( $selection->error() === '' && $selection->isActive( (string)$toolName ) )
        {
            return null;
        }

        return isset( $selection->profiles()['all'] ) ? 'all' : null;
    }

    /**
     * Runs one session.
     *
     * @param array[] $calls     Each array( 'name' => tool, 'arguments' => array ).
     * @param bool    $listTools Ask for tools/list after the handshake.
     * @return array ok, error, server, tools, results (one per call: request,
     *               response, payload, is_error, elapsed_ms), stderr,
     *               elapsed_ms, command.
     */
    public function run( array $calls, $listTools = true )
    {
        $started = microtime( true );
        $report  = array(
            'ok'         => false,
            'error'      => '',
            'siteaccess' => $this->siteAccess,
            'server'     => null,
            'tools'      => null,
            'results'    => array(),
            'stderr'     => '',
            'elapsed_ms' => 0,
            'command'    => '',
            'time'       => time(),
        );

        if ( !in_array( $this->siteAccess, expMcpAdmin::allowedSiteAccesses(), true ) )
        {
            $report['error'] = ezpI18n::tr( 'extension/mcp', 'The siteaccess %siteaccess is not on the allowlist of expmcp.ini.', null,
                                            array( '%siteaccess' => $this->siteAccess ) );
            return $report;
        }

        try
        {
            $this->start();
            $report['command'] = implode( ' ', $this->command );

            $init = $this->request( 'initialize', array(
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities'    => new stdClass(),
                'clientInfo'      => array( 'name' => 'exponential-admin-mcp', 'version' => '1.0' ),
            ) );
            if ( !isset( $init['result'] ) )
            {
                throw new RuntimeException( $this->describeFailure( 'initialize', $init ) );
            }
            $report['server'] = array(
                'name'            => (string)( $init['result']['serverInfo']['name'] ?? '' ),
                'version'         => (string)( $init['result']['serverInfo']['version'] ?? '' ),
                'protocolVersion' => (string)( $init['result']['protocolVersion'] ?? '' ),
            );
            if ( !in_array( $report['server']['protocolVersion'], self::SUPPORTED_PROTOCOL_VERSIONS, true ) )
            {
                throw new RuntimeException( sprintf( 'The server answered the handshake with protocol version "%s", which this client does not speak (it asked for %s).',
                                                     $report['server']['protocolVersion'], self::PROTOCOL_VERSION ) );
            }

            $this->notify( 'notifications/initialized' );

            if ( $listTools )
            {
                // Follow nextCursor: the list can come in pages.
                $cursor = null;
                $pages  = 0;
                do
                {
                    $list = $this->request( 'tools/list', $cursor === null ? null : array( 'cursor' => $cursor ) );
                    if ( !isset( $list['result']['tools'] ) || !is_array( $list['result']['tools'] ) )
                    {
                        break;
                    }
                    $report['tools'] = array_merge( (array)$report['tools'], $list['result']['tools'] );
                    $cursor = $list['result']['nextCursor'] ?? null;
                }
                while ( is_string( $cursor ) && $cursor !== '' && ++$pages < 100 );
            }

            foreach ( $calls as $call )
            {
                $callStart = microtime( true );
                $arguments = isset( $call['arguments'] ) && is_array( $call['arguments'] ) && $call['arguments'] !== array()
                    ? $call['arguments']
                    : new stdClass();
                $params    = array( 'name' => (string)$call['name'], 'arguments' => $arguments );
                $response  = $this->request( 'tools/call', $params );

                // The first text item is the tool's answer (JSON); items after
                // it are notes, such as the deprecation note of an old ez_*
                // name. They are kept apart, so the answer stays parseable.
                $texts   = array();
                $isError = true;
                if ( isset( $response['result'] ) )
                {
                    $isError = !empty( $response['result']['isError'] );
                    foreach ( (array)( $response['result']['content'] ?? array() ) as $item )
                    {
                        if ( ( $item['type'] ?? '' ) === 'text' )
                        {
                            $texts[] = (string)( $item['text'] ?? '' );
                        }
                    }
                }
                elseif ( isset( $response['error'] ) )
                {
                    $texts[] = (string)( $response['error']['message'] ?? '' );
                }

                $payload = json_decode( $texts[0] ?? '', true );
                $report['results'][] = array(
                    'name'       => (string)$call['name'],
                    'request'    => array( 'jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => $params ),
                    'response'   => $response,
                    'text'       => implode( "\n", $texts ),
                    'notes'      => array_slice( $texts, 1 ),
                    'payload'    => ( json_last_error() === JSON_ERROR_NONE && is_array( $payload ) ) ? $payload : null,
                    'is_error'   => $isError,
                    'elapsed_ms' => (int)round( ( microtime( true ) - $callStart ) * 1000 ),
                );
            }

            $report['ok'] = true;
        }
        catch ( Throwable $e )
        {
            $report['error'] = $e->getMessage();
        }

        $this->stop();

        $report['stderr']     = $this->trimStderr( $this->stderr );
        $report['elapsed_ms'] = (int)round( ( microtime( true ) - $started ) * 1000 );

        return $report;
    }

    private function start()
    {
        $php = expMcpAdmin::phpBinary();
        if ( $php === false )
        {
            throw new RuntimeException( ezpI18n::tr( 'extension/mcp', 'No PHP command line binary was found. Set [AdminSettings] PhpBinary in expmcp.ini.' ) );
        }

        $script = expMcpAdmin::serverScript();
        if ( !is_file( $script ) )
        {
            throw new RuntimeException( ezpI18n::tr( 'extension/mcp', 'The server script is missing.' ) );
        }

        // --allow-write only when asked for explicitly (CLI "call --allow-write"); the admin module never asks.
        $this->command = array_merge(
            expMcpAdmin::nicePrefix(),
            array( $php, $script, '--siteaccess=' . $this->siteAccess ),
            $this->allowWrite ? array( '--allow-write' ) : array(),
            $this->profile !== null ? array( '--profile=' . $this->profile ) : array()
        );

        $this->process = proc_open(
            $this->command,
            array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
            $this->pipes,
            expMcpAdmin::rootDir(),
            expMcpAdmin::processEnvironment()
        );

        if ( !is_resource( $this->process ) )
        {
            throw new RuntimeException( ezpI18n::tr( 'extension/mcp', 'The server process could not be started.' ) );
        }

        stream_set_blocking( $this->pipes[1], false );
        stream_set_blocking( $this->pipes[2], false );
        $this->deadline = microtime( true ) + $this->timeout;
    }

    private function send( array $message )
    {
        $line = json_encode( $message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
        if ( @fwrite( $this->pipes[0], $line ) === false )
        {
            throw new RuntimeException( ezpI18n::tr( 'extension/mcp', 'The server closed its input before the request was sent.' ) );
        }
        @fflush( $this->pipes[0] );
    }

    private function notify( $method )
    {
        $this->send( array( 'jsonrpc' => '2.0', 'method' => $method ) );
    }

    private function request( $method, $params )
    {
        $id      = ++$this->nextId;
        $message = array( 'jsonrpc' => '2.0', 'id' => $id, 'method' => $method );
        if ( $params !== null )
        {
            $message['params'] = $params;
        }
        $this->send( $message );

        return $this->await( $id, $method );
    }

    /**
     * Reads stdout (and drains stderr, so a chatty server cannot block on a
     * full pipe) until the response with $id arrives or the deadline passes.
     */
    private function await( $id, $method )
    {
        while ( true )
        {
            if ( isset( $this->responses[$id] ) )
            {
                $response = $this->responses[$id];
                unset( $this->responses[$id] );
                return $response;
            }

            $remaining = $this->deadline - microtime( true );
            if ( $remaining <= 0 )
            {
                throw new RuntimeException( ezpI18n::tr( 'extension/mcp', 'No answer to %method within %seconds seconds.', null,
                    array( '%method' => $method, '%seconds' => (int)$this->timeout ) ) );
            }

            $read = array( $this->pipes[1] );
            if ( !feof( $this->pipes[2] ) )
            {
                $read[] = $this->pipes[2];
            }
            $write  = null;
            $except = null;
            $ready  = @stream_select( $read, $write, $except, 0, (int)min( 200000, $remaining * 1000000 ) );

            if ( $ready === false )
            {
                usleep( 20000 );
            }

            foreach ( (array)$read as $stream )
            {
                $chunk = @fread( $stream, 65536 );
                if ( $chunk === false || $chunk === '' )
                {
                    continue;
                }
                if ( $stream === $this->pipes[1] )
                {
                    $this->stdoutBuffer .= $chunk;
                    $this->parseStdout();
                }
                else
                {
                    $this->stderr .= $chunk;
                }
            }

            if ( !isset( $this->responses[$id] ) && feof( $this->pipes[1] ) )
            {
                $this->parseStdout( true );
                if ( !isset( $this->responses[$id] ) )
                {
                    throw new RuntimeException( ezpI18n::tr( 'extension/mcp', 'The server ended before it answered %method.', null,
                        array( '%method' => $method ) ) );
                }
            }
        }
    }

    private function parseStdout( $flush = false )
    {
        while ( ( $pos = strpos( $this->stdoutBuffer, "\n" ) ) !== false || ( $flush && $this->stdoutBuffer !== '' ) )
        {
            if ( $pos === false )
            {
                $line = $this->stdoutBuffer;
                $this->stdoutBuffer = '';
            }
            else
            {
                $line = substr( $this->stdoutBuffer, 0, $pos );
                $this->stdoutBuffer = (string)substr( $this->stdoutBuffer, $pos + 1 );
            }

            $decoded = json_decode( trim( $line ), true );
            if ( is_array( $decoded ) && array_key_exists( 'id', $decoded ) && $decoded['id'] !== null )
            {
                $this->responses[(int)$decoded['id']] = $decoded;
            }
            elseif ( trim( $line ) !== '' && !is_array( $decoded ) )
            {
                // Anything on stdout that is not JSON-RPC breaks a real client.
                $this->stderr .= '[stdout, not JSON-RPC] ' . $line . "\n";
            }
        }
    }

    /**
     * Closing stdin ends the stdio transport; the server shuts down on its own.
     * One that does not within a few seconds is terminated.
     */
    private function stop()
    {
        if ( !is_resource( $this->process ) )
        {
            return;
        }

        if ( isset( $this->pipes[0] ) && is_resource( $this->pipes[0] ) )
        {
            @fclose( $this->pipes[0] );
        }

        $until = microtime( true ) + 5.0;
        while ( microtime( true ) < $until )
        {
            $status = proc_get_status( $this->process );
            foreach ( array( 1, 2 ) as $n )
            {
                if ( isset( $this->pipes[$n] ) && is_resource( $this->pipes[$n] ) )
                {
                    $chunk = @fread( $this->pipes[$n], 65536 );
                    if ( is_string( $chunk ) && $chunk !== '' && $n === 2 )
                    {
                        $this->stderr .= $chunk;
                    }
                }
            }
            if ( !$status['running'] )
            {
                break;
            }
            usleep( 50000 );
        }

        $status = proc_get_status( $this->process );
        if ( $status['running'] )
        {
            @proc_terminate( $this->process, 15 );
            usleep( 300000 );
            $status = proc_get_status( $this->process );
            if ( $status['running'] )
            {
                @proc_terminate( $this->process, 9 );
            }
        }

        foreach ( array( 1, 2 ) as $n )
        {
            if ( isset( $this->pipes[$n] ) && is_resource( $this->pipes[$n] ) )
            {
                @fclose( $this->pipes[$n] );
            }
        }

        @proc_close( $this->process );
        $this->process = null;
    }

    private function describeFailure( $method, $response )
    {
        if ( is_array( $response ) && isset( $response['error']['message'] ) )
        {
            return $method . ': ' . $response['error']['message'];
        }

        return ezpI18n::tr( 'extension/mcp', 'The server gave no usable answer to %method.', null, array( '%method' => $method ) );
    }

    /**
     * The server's stderr as it is shown (admin page, CLI): the last 8000
     * bytes, redacted like a tool answer -- a boot error or a PHP warning
     * can carry a DSN, a token or an address. Secrets always, personal data
     * while [Privacy] RedactPersonalData is on (on as well when expmcp.ini
     * cannot be read).
     */
    private function trimStderr( $stderr )
    {
        $stderr = trim( (string)$stderr );
        if ( strlen( $stderr ) > 8000 )
        {
            $stderr = substr( $stderr, -8000 );
        }

        return self::redactStderr( $stderr );
    }

    /**
     * @param eZINI|null $ini expmcp.ini; null reads the current one.
     */
    public static function redactStderr( $stderr, ?eZINI $ini = null )
    {
        try
        {
            $ini      = $ini ?? expMcpAdmin::ini();
            $redactor = expMcpRedactor::fromIni( $ini );
            $personal = expMcpSettings::flag( $ini, 'Privacy', 'RedactPersonalData', true );
        }
        catch ( Throwable $e )
        {
            $redactor = new expMcpRedactor();
            $personal = true;
        }

        return $redactor->redactMessage( (string)$stderr, $personal );
    }
}
