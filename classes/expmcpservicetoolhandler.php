<?php

use Mcp\Server\ClientGateway;
use Mcp\Server\Handler\ToolHandlerInterface;

/**
 * The handler of one generated service tool (expMcpServiceCatalog),
 * registered with Builder::add() next to its Tool definition.
 *
 * The SDK hands an explicitly registered handler the call's arguments as
 * one array, so a generated tool needs no handler of its own with matching
 * parameter names: execute() puts the values in the order of the tool's
 * parameter list, null for each one not given, and passes that list on --
 * what the per-signature closures cached under var/cache/expmcp-<uid>/ did
 * up to expmcp 0.3.x. Arguments the list does not name are dropped.
 */
class expMcpServiceToolHandler implements ToolHandlerInterface
{
    /** @var Closure function ( array $values ): mixed */
    private $call;

    /** @var string[] */
    private $params;

    /**
     * @param Closure  $call   takes the positional values, returns the tool's raw answer
     * @param string[] $params parameter names in the order the service expects them
     */
    public function __construct( Closure $call, array $params )
    {
        $this->call   = $call;
        $this->params = array_values( $params );
    }

    public function execute( array $arguments, ClientGateway $gateway ): mixed
    {
        // 0.10 passes nested JSON objects as \stdClass; the services read arrays.
        $arguments = json_decode( json_encode( $arguments, JSON_THROW_ON_ERROR ), true, 512, JSON_THROW_ON_ERROR );

        $values = array();
        foreach ( $this->params as $param )
        {
            $values[] = $arguments[$param] ?? null;
        }

        return expMcpPresenter::present( ( $this->call )( $values ) );
    }
}
