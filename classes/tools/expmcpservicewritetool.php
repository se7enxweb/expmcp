<?php
/**
 * exp_service_write, and the write half of every generated exp_svc_* tool.
 *
 * Security model, write side (doc/services.md):
 *  - registered only behind the three-way write gate (INI, --allow-write,
 *    stdio), like every write tool;
 *  - only services listed in [Services] AllowedWriteServices[]; an empty list
 *    denies all;
 *  - runs as [Security] WriteUserLogin, which must hold ezjscore/call and
 *    pass the service's own access check;
 *  - the service's POST and form-token check is satisfied with
 *    expServiceBase::$trustRequest and its fields come from $postData; both
 *    are set for the one call and put back in a finally block;
 *  - expservices writes its own audit event (service.<domain>.<method>);
 *    expmcp adds AUDIT service.call (log and system.mcp.service.call).
 */
class expMcpServiceWriteTool extends expMcpServiceTool
{
    public static function writeDescription()
    {
        return 'Calls one write service of expservices (ezjscore/call/exp<domain>::<method>) as the write '
             . 'account. Only services listed in [Services] AllowedWriteServices[] are run; an empty list '
             . 'refuses every call. "args" are the URL arguments (by name or in declared order), "post" the '
             . 'POST fields. The answer is the service envelope {ok, data, meta | error}.';
    }

    public static function writeInputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'domain' => array( 'type' => 'string', 'description' => 'The domain, e.g. node.' ),
                'method' => array( 'type' => 'string', 'description' => 'The write service, e.g. setPriority.' ),
                'args'   => array( 'type' => array( 'object', 'array' ), 'description' => 'URL arguments, by name or in declared order.' ),
                'post'   => array( 'type' => 'object', 'description' => 'POST fields, field => value.' ),
            ),
            'required'             => array( 'domain', 'method' ),
            'additionalProperties' => false,
        );
    }

    public function runWrite( $domain, $method, $args = null, $post = null )
    {
        return $this->guard( function () use ( $domain, $method, $args, $post ) {
            $definition = null;
            foreach ( expMcpServiceCatalog::definitions() as $candidate )
            {
                if ( $candidate['domain'] === (string)$domain && $candidate['method'] === (string)$method )
                {
                    $definition = $candidate;
                    break;
                }
            }
            if ( $definition === null )
            {
                return array( 'error' => "There is no service exp{$domain}::{$method}." );
            }
            if ( !$definition['write'] )
            {
                return array( 'error' => "exp{$domain}::{$method} is a read service; use exp_service.", 'hint' => 'action "call".' );
            }

            $values = array();
            $args   = is_array( $args ) ? $args : array();
            foreach ( $definition['params'] as $i => $param )
            {
                if ( $param['type'] === 'post' )
                {
                    $values[] = is_array( $post ) ? $post : null;
                    continue;
                }
                $values[] = array_is_list( $args ) ? ( $args[$i] ?? null ) : ( $args[$param['arg']] ?? ( $args[$param['param']] ?? null ) );
            }

            return $this->invokeWrite( $definition, $values );
        } );
    }

    /**
     * Runs one write service for a generated tool or for exp_service_write.
     */
    public function invokeWrite( array $definition, array $values )
    {
        return $this->guard( function () use ( $definition, $values ) {
            $problem = $this->unusable();
            if ( $problem !== null )
            {
                return $problem;
            }
            $this->assertWritable( 'service write' );
            if ( !$definition['write'] )
            {
                return array( 'error' => 'Not a write service.' );
            }
            if ( !expMcpServiceCatalog::writeAllowed( $this->ini, $definition ) )
            {
                return array(
                    'error' => "exp{$definition['domain']}::{$definition['method']} is not in [Services] AllowedWriteServices[].",
                    'hint'  => 'Every write service is refused unless the operator lists it.',
                );
            }

            $user = $this->writeGuard->user();
            if ( !expMcpIdentity::canCallServices( $user ) )
            {
                return $this->noRoute( $user );
            }

            list( $positional, $post ) = self::split( $definition, $values );

            $trust    = expServiceBase::$trustRequest;
            $postData = expServiceBase::$postData;
            expServiceBase::$trustRequest = true;
            expServiceBase::$postData     = $post;
            try
            {
                $envelope = expServiceBase::invoke( $definition['class'], $definition['method'], $positional );
            }
            finally
            {
                expServiceBase::$trustRequest = $trust;
                expServiceBase::$postData     = $postData;
            }

            // The service may have changed any object; nothing in this
            // long-lived process may keep a stale copy.
            eZContentObject::clearCache();

            $this->writeGuard->audit( 'service.call', array(
                'service'    => 'exp' . $definition['domain'] . '::' . $definition['method'],
                'args'       => $positional,
                'post_keys'  => array_keys( $post ),
                'ok'         => (bool)( $envelope['ok'] ?? false ),
            ) );

            return $this->redact( $envelope );
        } );
    }
}
