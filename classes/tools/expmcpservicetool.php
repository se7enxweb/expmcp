<?php
/**
 * exp_service, and the read half of every generated exp_svc_* tool: the
 * bridge to the remote services of expservices.
 *
 * Security model, read side (doc/services.md):
 *  - off unless [Services] Enabled=true, and only where expservices is active;
 *  - only the domains of [Services] AllowedReadDomains[];
 *  - a service declared "write" is never run here;
 *  - every call runs as [Services] ServiceUserLogin (anonymous when empty),
 *    which must hold the ezjscore/call policy -- the web route needs it, and
 *    the bridge is never more permissive than the web route -- and then
 *    passes the service's own access check (public, user, module/function);
 *  - the answer is redacted ([Privacy] RedactPersonalData).
 */
class expMcpServiceTool extends expMcpToolBase
{
    public static function description()
    {
        return 'The remote services of expservices (ezjscore/call/exp<domain>::<method>), read side. '
             . '"domains" lists the domains with their service counts; "describe" lists the services of a '
             . 'domain (or one, with "method") with their arguments and access rule; "call" runs a read '
             . 'service with "args" (by name, or a list in declared order). Runs as [Services] '
             . 'ServiceUserLogin; write services are refused here (exp_service_write). Every service also '
             . 'has a tool of its own, exp_svc_<domain>_<method>, in the profiles that include it.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array( 'type' => 'string', 'enum' => array( 'domains', 'describe', 'call' ),
                                   'description' => 'domains (default), describe or call.' ),
                'domain' => array( 'type' => 'string', 'description' => 'describe/call: the domain, e.g. node (without the exp prefix).' ),
                'method' => array( 'type' => 'string', 'description' => 'describe: one service; call: the service to run.' ),
                'args'   => array( 'type' => array( 'object', 'array' ),
                                   'description' => 'call: the arguments, by name ({"node_id": 2}) or as a list in declared order.' ),
                'limit'  => array( 'type' => 'integer', 'description' => 'describe: services per page.' ),
                'offset' => array( 'type' => 'integer', 'description' => 'describe: services to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $domain = null, $method = null, $args = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $domain, $method, $args, $limit, $offset ) {
            $problem = $this->unusable();
            if ( $problem !== null )
            {
                return $problem;
            }

            switch ( $action ?? 'domains' )
            {
                case 'domains':
                    return $this->domains();
                case 'describe':
                    return $this->describe( (string)$domain, $method, $limit, $offset );
                case 'call':
                    return $this->callByName( (string)$domain, (string)$method, $args );
                default:
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => array( 'domains', 'describe', 'call' ) );
            }
        } );
    }

    /**
     * @return array|null An error answer when the bridge cannot be used.
     */
    protected function unusable()
    {
        if ( !expMcpServiceCatalog::available() )
        {
            return $this->unavailable( 'the extension expservices', 'The services bridge' );
        }
        if ( !expMcpServiceCatalog::enabled( $this->ini ) )
        {
            return array( 'error' => 'The services bridge is off: [Services] Enabled is not true in expmcp.ini.',
                          'hint'  => 'See doc/services.md before switching it on.' );
        }

        return null;
    }

    private function domains()
    {
        $rows = array();
        foreach ( expMcpServiceCatalog::definitions() as $definition )
        {
            $d = $definition['domain'];
            if ( !isset( $rows[$d] ) )
            {
                $rows[$d] = array( 'domain' => $d, 'class' => $definition['class'], 'read' => 0, 'write' => 0,
                                   'read_allowed' => expMcpServiceCatalog::readDomainAllowed( $this->ini, $d ) );
            }
            $rows[$d][$definition['write'] ? 'write' : 'read']++;
        }
        ksort( $rows );

        return array( 'total' => count( $rows ), 'domains' => array_values( $rows ) );
    }

    private function describe( $domain, $method, $limit, $offset )
    {
        $rows = array();
        foreach ( expMcpServiceCatalog::definitions() as $definition )
        {
            if ( $definition['domain'] !== $domain || ( $method !== null && $method !== '' && $definition['method'] !== $method ) )
            {
                continue;
            }
            $rows[] = array(
                'tool'        => $definition['name'],
                'method'      => $definition['method'],
                'write'       => $definition['write'],
                'access'      => $definition['access'],
                'description' => $definition['description'],
                'arguments'   => $definition['schema']['properties'],
                'required'    => $definition['schema']['required'] ?? array(),
            );
        }
        if ( $rows === array() )
        {
            return array( 'error' => $method ? "There is no service exp{$domain}::{$method}." : "There is no domain '{$domain}'.",
                          'hint'  => 'action "domains" lists them.' );
        }
        $limit  = $this->clampLimit( $limit );
        $offset = max( 0, (int)$offset );

        return array( 'domain' => $domain ) + $this->page( array_slice( $rows, $offset, $limit ), count( $rows ), $offset, $limit );
    }

    private function callByName( $domain, $method, $args )
    {
        if ( $domain === '' || $method === '' )
        {
            return array( 'error' => 'call needs "domain" and "method".' );
        }

        if ( !in_array( $domain . '::' . $method, $this->nativeAllowed(), true ) )
        {
            $definition = null;
            foreach ( expMcpServiceCatalog::definitions() as $candidate )
            {
                if ( $candidate['domain'] === $domain && $candidate['method'] === $method )
                {
                    $definition = $candidate;
                    break;
                }
            }
            if ( $definition === null )
            {
                return array( 'error' => "There is no service exp{$domain}::{$method}.", 'hint' => 'action "describe" lists the services of a domain.' );
            }
            if ( $definition['write'] )
            {
                return array( 'error' => "exp{$domain}::{$method} is a write service; exp_service runs read services only.",
                              'hint'  => 'Write services go through exp_service_write, behind the write gate and [Services] AllowedWriteServices[].' );
            }

            $values = array();
            $args   = is_array( $args ) ? $args : array();
            foreach ( $definition['params'] as $i => $param )
            {
                if ( array_is_list( $args ) )
                {
                    $values[] = $args[$i] ?? null;
                }
                else
                {
                    $values[] = $args[$param['arg']] ?? ( $args[$param['param']] ?? null );
                }
            }

            return $this->invokeRead( $definition, $values );
        }

        // A native function reads the request itself and may write (ratings,
        // uploads, ...); nothing tells which. It runs only behind the write
        // gate, like a write service.
        if ( $this->runAsCurrentUser || !$this->security->callerMayWrite() )
        {
            return array( 'error' => "{$domain}::{$method} is a native server function; those run only behind the write gate.",
                          'hint'  => implode( '; ', $this->security->writeBlockedReasons() ) );
        }

        return $this->callNative( $domain, $method, is_array( $args ) ? array_values( $args ) : array() );
    }

    private function nativeAllowed()
    {
        return expMcpSettings::listSetting( $this->ini, 'Services', 'AllowedNativeFunctions' );
    }

    /**
     * A native ezjscore server function, only when [Services]
     * AllowedNativeFunctions[] names it. They read the web request
     * themselves, so each one is a decision of the operator.
     *
     * Since it may write, it runs as the write account like a write service
     * (exp_service_write), not as ServiceUserLogin, and leaves an AUDIT line.
     */
    private function callNative( $class, $function, array $args )
    {
        if ( !class_exists( 'ezjscServerRouter' ) )
        {
            return $this->unavailable( 'ezjscore', 'A native server function' );
        }
        // Checked again here, not only by the caller: this method switches to
        // the write account.
        if ( $this->runAsCurrentUser || !$this->security->callerMayWrite() )
        {
            return array( 'error' => 'Native server functions run only behind the write gate.' );
        }

        $guard = $this->writeGuard instanceof expMcpWriteGuard
            ? $this->writeGuard
            : new expMcpWriteGuard( $this->security, $this->logger );
        // An empty login would mean the anonymous user to runAs().
        if ( $guard->login() === '' )
        {
            return array( 'error' => 'No write account configured: set [Security] WriteUserLogin in expmcp.ini.' );
        }

        // runAs() refuses a missing or disabled account and puts the previous
        // user back afterwards.
        return expMcpIdentity::runAs( $guard->login(), function ( eZUser $user ) use ( $class, $function, $args, $guard ) {
            if ( !expMcpIdentity::canCallServices( $user ) )
            {
                return $this->noRoute( $user );
            }
            $router = ezjscServerRouter::getInstance( array_merge( array( $class, $function ), array_map( 'strval', $args ) ), true, true );
            if ( !$router instanceof ezjscServerRouter )
            {
                return array( 'error' => "ezjscore refuses {$class}::{$function} (no such function, or its Functions[] policy)." );
            }
            $env    = array();
            $result = $router->call( $env );

            // The function may have changed any object.
            eZContentObject::clearCache();

            $guard->audit( 'service.native', array(
                'function' => "{$class}::{$function}",
                'args'     => array_map( 'strval', $args ),
            ) );

            return array( 'native' => "{$class}::{$function}", 'result' => $this->redact( $result ) );
        } );
    }

    /**
     * Runs one read service for a generated tool or for "call".
     *
     * @param array $values in the order of $definition['params']
     */
    public function invokeRead( array $definition, array $values )
    {
        return $this->guard( function () use ( $definition, $values ) {
            $problem = $this->unusable();
            if ( $problem !== null )
            {
                return $problem;
            }
            // Checked against the live declaration, not only the definition
            // handed in, which came through a cache file.
            $class = $definition['class'] ?? '';
            $decl  = ( $class !== '' && class_exists( $class ) ) ? ( $class::$services[$definition['method']] ?? null ) : null;
            if ( !is_array( $decl ) || $definition['write'] || expMcpServiceCatalog::isWrite( (string)$definition['method'], $decl ) )
            {
                return array( 'error' => 'A write service is not run by the read bridge.' );
            }
            if ( !expMcpServiceCatalog::readDomainAllowed( $this->ini, $definition['domain'] ) )
            {
                return array( 'error' => "The domain '{$definition['domain']}' is not in [Services] AllowedReadDomains[]." );
            }

            list( $positional, $post ) = self::split( $definition, $values );
            if ( $post !== array() )
            {
                return array( 'error' => 'A read service takes no POST fields.' );
            }

            return $this->asServiceUser( function ( eZUser $user ) use ( $definition, $positional ) {
                if ( !expMcpIdentity::canCallServices( $user ) )
                {
                    return $this->noRoute( $user );
                }
                $envelope = expServiceBase::invoke( $definition['class'], $definition['method'], $positional );

                return $this->redact( $envelope );
            } );
        } );
    }

    protected function noRoute( eZUser $user )
    {
        return array(
            'ok'    => false,
            'error' => array( 'code' => 403, 'message' => sprintf(
                "The account '%s' has no ezjscore/call policy, so the web route would refuse it too.",
                (string)$user->attribute( 'login' ) ) ),
        );
    }

    /**
     * The values of a generated tool as the service takes them: positional
     * arguments (trailing empty ones dropped) and POST fields.
     *
     * @return array array( positional, post )
     */
    public static function split( array $definition, array $values )
    {
        $positional = array();
        $post       = array();
        foreach ( $definition['params'] as $i => $param )
        {
            $value = $values[$i] ?? null;
            if ( $param['type'] === 'post' )
            {
                if ( is_array( $value ) )
                {
                    $post = array_merge( $value, $post );
                }
                continue;
            }
            if ( isset( $param['post'] ) )
            {
                if ( $value !== null )
                {
                    $post[$param['post']] = $value;
                }
                continue;
            }
            $positional[(int)$param['position']] = $value;
        }
        if ( $positional !== array() )
        {
            $max  = max( array_keys( $positional ) );
            $full = array();
            for ( $i = 0; $i <= $max; $i++ )
            {
                $full[$i] = $positional[$i] ?? null;
            }
            while ( $full !== array() && end( $full ) === null )
            {
                array_pop( $full );
            }
            $positional = $full;
        }

        return array( $positional, $post );
    }
}
