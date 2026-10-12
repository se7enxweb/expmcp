<?php

use Mcp\Capability\Registry\ElementReference;
use Mcp\Capability\Registry\ReferenceHandler;
use Mcp\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Capability\Registry\ToolReference;
use Mcp\Schema\Result\CallToolResult;

/**
 * Runs a tool handler for the SDK (Builder::setReferenceHandler()).
 *
 * The SDK's own ReferenceHandler does the work: it binds the call's
 * arguments to the handler's parameters by name, or hands an explicitly
 * registered handler (expMcpServiceToolHandler) the argument array. This
 * class adds what the tool contract of expmcp needs around it.
 *
 * Arguments that violate the tool's input schema never get here: the SDK
 * checks them first and answers with a JSON-RPC error (-32602, invalid
 * params). Past that check:
 *
 *  - a handler that throws -- including an argument that passed the schema
 *    but cannot be cast to the parameter's PHP type -- is answered with
 *    isError: true and "Tool execution failed: <message>", as with expmcp
 *    0.3.x. The SDK itself would send a JSON-RPC error with a generic
 *    message instead;
 *  - a result that is not yet a CallToolResult goes through
 *    expMcpPresenter::present() (compact JSON, size limit, isError).
 *
 * Anything but a tool (the server registers no prompts or resources) is
 * passed through unchanged.
 */
class expMcpReferenceHandler implements ReferenceHandlerInterface
{
    /** @var ReferenceHandlerInterface */
    private $inner;

    /** @var Psr\Log\LoggerInterface */
    private $logger;

    public function __construct( Psr\Log\LoggerInterface $logger, ?ReferenceHandlerInterface $inner = null )
    {
        $this->logger = $logger;
        $this->inner  = $inner ?? new ReferenceHandler();
    }

    public function handle( ElementReference $reference, array $arguments ): mixed
    {
        if ( !$reference instanceof ToolReference )
        {
            return $this->inner->handle( $reference, $arguments );
        }

        try
        {
            $result = $this->inner->handle( $reference, $arguments );
        }
        catch ( Throwable $e )
        {
            $this->logger->error( 'Tool execution failed.', array( 'tool' => $reference->tool->name, 'exception' => $e ) );

            return expMcpPresenter::failure( $e );
        }

        return $result instanceof CallToolResult ? $result : expMcpPresenter::present( $result );
    }
}
