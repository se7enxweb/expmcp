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
 * whoever turns debugging on; warnings and errors pass unchanged. Redaction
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

        $this->logger->log( $level, $message, $context );
    }
}
