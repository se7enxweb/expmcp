<?php

use Mcp\Server\Capability\Registry\ElementReference;
use Mcp\Server\Capability\Registry\ReferenceHandler;
use Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Server\Capability\Registry\ToolReference;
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
 * A tool in the write set is recorded in the audit store before it runs
 * (a "started" row) and after it ("done" or "failed"). When the started row
 * cannot be written the write is refused, unless the refusal is switched
 * off ([Audit] RequireAuditStore=false). Read tools pass straight through.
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

    /** @var callable|null  fn( expMcpPrincipal $current ): expMcpPrincipal, throws when the token no longer verifies */
    private $verify;

    /** @var callable|null  fn( expMcpPrincipal $fresh, string $toolName ): bool */
    private $permit;

    /** @var expMcpAuditStore|null */
    private $store;

    /** @var array<string, true> Names of the tools that write. */
    private $writeTools = array();

    /** @var bool */
    private $requireStore;

    /** @var callable|null fn(?expMcpPrincipal): bool, whether the caller may write */
    private $writeCheck = null;

    /**
     * @param string[] $writeTools names of the tools recorded in $store
     */
    public function __construct( Psr\Log\LoggerInterface $logger, ?ReferenceHandlerInterface $inner = null, ?callable $verify = null, ?callable $permit = null,
                                 ?expMcpAuditStore $store = null, array $writeTools = array(), bool $requireStore = true )
    {
        $this->logger = $logger;
        $this->store  = $store;
        $this->requireStore = $requireStore;
        $this->setWriteTools( $writeTools );
        $this->verify = $verify;
        $this->permit = $permit;
        $this->inner  = $inner ?? new ReferenceHandler();
    }

    /**
     * Sets the write tools; the server knows them only after registration.
     *
     * @param string[] $names
     */
    public function setWriteTools( array $names ): void
    {
        $this->writeTools = array_fill_keys( array_map( 'strval', $names ), true );
    }

    /**
     * Sets a second check for write tools, behind the registry's filter.
     *
     * @param callable $check fn(?expMcpPrincipal): bool
     */
    public function setWriteCheck( callable $check ): void
    {
        $this->writeCheck = $check;
    }

    public function handle( ElementReference $reference, array $arguments ): mixed
    {
        if ( !$reference instanceof ToolReference )
        {
            return $this->inner->handle( $reference, $arguments );
        }

        try
        {
            // A token is checked again before every call: a revoked or expired
            // token stops at once, and changed profiles apply to this call.
            $principal = expMcpPrincipal::current();
            if ( $principal !== null && $principal->isToken() )
            {
                if ( $this->verify === null )
                {
                    throw new RuntimeException( 'Refused: the token cannot be verified.' );
                }
                try
                {
                    $fresh = ( $this->verify )( $principal );
                }
                catch ( Throwable $e )
                {
                    $this->refuse( $reference, $arguments, $e->getMessage(), $principal );
                    throw $e;
                }
                // The registry checked the tool against the old principal.
                if ( $this->permit !== null && !( $this->permit )( $fresh, $reference->tool->name ) )
                {
                    $this->refuse( $reference, $arguments, 'the tool is not allowed for this token', $fresh );
                    throw new RuntimeException( 'Refused: the tool is not allowed for this token.' );
                }
                $result = expMcpPrincipal::runWith( $fresh, fn() => $this->recorded( $reference, $arguments, $fresh ) );
            }
            else
            {
                $result = $this->recorded( $reference, $arguments, $principal );
            }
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
     * Records a refused call of a write tool; read tools leave no row.
     */
    private function refuse( ToolReference $reference, array $arguments, string $reason, ?expMcpPrincipal $principal ): void
    {
        if ( $this->store !== null && isset( $this->writeTools[$reference->tool->name] ) )
        {
            $this->store->refused( $reference->tool->name, $arguments, $reason, $principal );
        }
    }

    /**
     * Runs the tool; a write tool between its started and outcome rows. An
     * exception of the tool is recorded as failed and thrown on.
     */
    private function recorded( ToolReference $reference, array $arguments, ?expMcpPrincipal $principal ): mixed
    {
        $name = $reference->tool->name;
        if ( $this->store === null || !isset( $this->writeTools[$name] ) )
        {
            return $this->inner->handle( $reference, $arguments );
        }

        if ( $this->writeCheck !== null && !( $this->writeCheck )( $principal ) )
        {
            $this->refuse( $reference, $arguments, 'caller may not write', $principal );
            throw new RuntimeException( 'Refused: the caller may not write.' );
        }

        try
        {
            $correlation = $this->store->started( $name, $arguments, $principal );
        }
        catch ( expMcpAuditUnavailableException $e )
        {
            $reason = $e->getPrevious() !== null ? $e->getPrevious()->getMessage() : $e->getMessage();
            $this->logger->error( 'MCP audit entry not written: ' . $reason, array( 'tool' => $name, 'refused' => $this->requireStore ) );
            if ( $this->requireStore )
            {
                return expMcpPresenter::failure( new RuntimeException(
                    'The audit entry could not be written, so the write was not run: ' . $reason
                    . '. Run ext:expmcp:schema --install or see doc/security.md.' ) );
            }

            return $this->inner->handle( $reference, $arguments );
        }

        $this->store->takeActions();
        try
        {
            $result = $this->inner->handle( $reference, $arguments );
        }
        catch ( Throwable $e )
        {
            $this->finish( $correlation, expMcpAuditStore::PHASE_FAILED, $name, $e->getMessage() );
            throw $e;
        }

        $result = $result instanceof CallToolResult ? $result : expMcpPresenter::present( $result );
        if ( $result->isError )
        {
            $this->finish( $correlation, expMcpAuditStore::PHASE_FAILED, $name, self::resultText( $result ) );
        }
        else
        {
            $this->finish( $correlation, expMcpAuditStore::PHASE_DONE, $name, '' );
        }

        return $result;
    }

    private function finish( string $correlation, string $phase, string $tool, string $error ): void
    {
        // The store redacts the error text before storing it.
        if ( !$this->store->finish( $correlation, $phase, $tool, $this->store->takeActions(), $error ) )
        {
            $this->logger->error( 'AUDIT-UNWRITTEN ' . $correlation . ' ' . $tool );
        }
    }

    private static function resultText( CallToolResult $result ): string
    {
        $parts = array();
        foreach ( $result->content as $content )
        {
            if ( isset( $content->text ) )
            {
                $parts[] = (string)$content->text;
            }
        }

        return implode( "\n", $parts );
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
        if ( $e instanceof expMcpAuthException )
        {
            return true;
        }
        if ( get_class( $e ) === RuntimeException::class )
        {
            $previous = $e->getPrevious();

            return $previous === null || self::isClientMistake( $previous );
        }
        if ( $e instanceof InvalidArgumentException || $e instanceof DomainException )
        {
            return true;
        }

        return $e instanceof Mcp\Server\Exception\RegistryException && $e->getCode() === -32602;
    }
}
