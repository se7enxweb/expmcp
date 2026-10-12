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
 *    isError: true and the JSON {"error": "<message>"}, the shape of a
 *    refusal a tool returns itself (expMcpPresenter::failure()). The SDK
 *    itself would send a JSON-RPC error with a generic message instead;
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
            // A refusal or a wrong argument is the caller's mistake and goes
            // to the log as a warning; "error" is kept for faults of the
            // server, which an operator has to look at.
            if ( self::isClientMistake( $e ) )
            {
                $this->logger->warning( 'Tool call refused.', array( 'tool' => $reference->tool->name, 'exception' => $e ) );
            }
            else
            {
                $this->logger->error( 'Tool execution failed.', array( 'tool' => $reference->tool->name, 'exception' => $e ) );
            }

            return expMcpPresenter::failure( $e );
        }

        return $result instanceof CallToolResult ? $result : expMcpPresenter::present( $result );
    }

    /**
     * Whether an exception from a tool call is the caller's mistake rather
     * than a fault of the server:
     *
     *  - a plain RuntimeException: the tools (and expMcpSecurity,
     *    expMcpWriteGuard) throw exactly this class to refuse a siteaccess,
     *    an argument or a permission; a fault of the kernel or the database
     *    arrives as another class (Error, PDOException, an eZ exception).
     *    When expMcpToolBase::guard() wrapped an exception to redact its
     *    message, the original decides;
     *  - an InvalidArgumentException or DomainException (the bridge's
     *    argument checks, the SDK's argument casting);
     *  - the SDK's RegistryException for invalid params (-32602).
     */
    public static function isClientMistake( Throwable $e )
    {
        if ( get_class( $e ) === RuntimeException::class )
        {
            $previous = $e->getPrevious();

            return $previous === null || self::isClientMistake( $previous );
        }
        if ( $e instanceof InvalidArgumentException || $e instanceof DomainException )
        {
            return true;
        }

        return $e instanceof Mcp\Exception\RegistryException && $e->getCode() === -32602;
    }
}
