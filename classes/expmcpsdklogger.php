<?php

use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * The logger the SDK gets: expmcp's own, one level quieter for routine
 * messages.
 *
 * mcp/sdk logs every message it receives and every answer it queues at
 * "info", the received message in full. At the shipped [LogSettings]
 * LogLevel=info that would put each tool call with its arguments into
 * var/log/expmcp.log. Those lines become "debug" here, where they are for
 * whoever turns debugging on; warnings and errors pass unchanged, except the
 * call of an unknown tool (a client mistake: error becomes warning). Redaction
 * stays with expMcpLogger.
 */
class expMcpSdkLogger extends AbstractLogger
{
    /** @var Psr\Log\LoggerInterface */
    private $logger;

    public function __construct( Psr\Log\LoggerInterface $logger )
    {
        $this->logger = $logger;
    }

    public function log( $level, $message, array $context = array() ): void
    {
        if ( $level === LogLevel::INFO || $level === LogLevel::NOTICE )
        {
            $level = LogLevel::DEBUG;
        }
        // The SDK logs a call of an unknown tool as an error. That is the
        // client's mistake (an old tool name, a typo), answered with
        // "invalid params"; nothing on the server needs fixing.
        elseif ( $level === LogLevel::ERROR && self::isUnknownTool( (string)$message, $context ) )
        {
            $level = LogLevel::WARNING;
        }

        $this->logger->log( $level, $message, $context );
    }

    /**
     * Whether an SDK log entry reports a call of a tool that does not exist:
     * by the exception in the context, or by the message the SDK uses.
     */
    public static function isUnknownTool( $message, array $context )
    {
        if ( isset( $context['exception'] ) && $context['exception'] instanceof Mcp\Server\Exception\ToolNotFoundException )
        {
            return true;
        }

        return $message === 'Tool not found' || str_starts_with( $message, 'Tool not found:' );
    }
}
