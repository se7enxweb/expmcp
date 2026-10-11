<?php
/**
 * The generated tools: one MCP tool per expservices service.
 *
 * expservices (part of the Exponential 6 distribution) declares every remote
 * service in static::$services of its domain classes: a summary, an access
 * rule (public, user or a module/function policy), whether it writes, its
 * typed arguments and what it returns. This class turns each declaration
 * into a tool definition:
 *
 *   name         exp_svc_<domain>_<method>, the method in snake case
 *                (getByRemoteId -> get_by_remote_id); characters outside
 *                [a-z0-9_] become "_", and a name longer than MaxNameLength
 *                (64, the limit of the strictest clients) is cut and given an
 *                eight-digit hash of the full name, so it stays stable.
 *   description  the summary, the service (exp<domain>::<method>), its access
 *                rule and what it returns.
 *   inputSchema  one property per declared argument: int -> integer, bool ->
 *                boolean, list -> array, json -> object/array/string, string
 *                -> string (with an enum where the declaration lists the
 *                values, "string asc|desc"). An argument is required when the
 *                service's own code reads it without a default
 *                (self::arg( $args, n, 'type' ) or self::post( 'name', 'type' )
 *                with no default) -- the declaration does not say, the code
 *                does. Arguments the declaration marks POST are sent as POST
 *                fields; write tools take further POST fields in "post".
 *   annotations  readOnlyHint for reads; writes are marked destructive when
 *                the method removes, deletes, purges, empties, revokes or
 *                cancels.
 *
 * The SDK binds call arguments to the handler's parameter *names*, so every
 * generated tool needs a handler whose parameters carry its argument names.
 * They are written once per distinct parameter list into a PHP file in the
 * cache directory (var/cache/expmcp/<uid>/), whose name is the hash of the
 * lists it holds; only names matching [a-z_][a-z0-9_]* ever reach it. The
 * descriptors themselves are cached next to it, keyed by the modification
 * times of the domain class files, so a server start reads them in a few
 * milliseconds.
 */
class expMcpServiceCatalog
{
    const PREFIX          = 'exp_svc_';
    const MAX_NAME_LENGTH = 64;
    const CACHE_VERSION   = 3;

    /** @var array|null */
    private static $definitions = null;

    /** @var string */
    private static $error = '';

    /**
     * @return bool expservices is installed and active.
     */
    public static function available()
    {
        return class_exists( 'expServicesCatalog' ) && class_exists( 'expServiceBase' );
    }

    /**
     * @return bool [Services] Enabled of expmcp.ini.
     */
    public static function enabled( eZINI $ini )
    {
        return expMcpSettings::flag( $ini, 'Services', 'Enabled', false );
    }

    public static function error()
    {
        return self::$error;
    }

    /**
     * Every generated tool definition, reads and writes, before any setting
     * narrows them.
     *
     * @return array[] name => definition
     */
    public static function definitions()
    {
        if ( self::$definitions !== null )
        {
            return self::$definitions;
        }

        self::$definitions = array();
        if ( !self::available() )
        {
            self::$error = 'expservices is not active in this installation.';
            return self::$definitions;
        }

        $domains = expServicesCatalog::domainClasses();
        $stamp   = array( self::CACHE_VERSION );
        foreach ( $domains as $domain => $class )
        {
            $file    = ( new ReflectionClass( $class ) )->getFileName();
            $stamp[] = $domain . ':' . $class . ':' . ( $file ? @filemtime( $file ) : 0 );
        }
        $key   = md5( implode( '|', $stamp ) );
        $cache = self::cacheDir() . '/catalogue-' . $key . '.json';

        if ( is_file( $cache ) )
        {
            $cached = json_decode( (string)@file_get_contents( $cache ), true );
            if ( is_array( $cached ) )
            {
                return self::$definitions = self::normalise( $cached );
            }
        }

        $names = array();
        foreach ( $domains as $domain => $class )
        {
            $sources = self::methodSources( $class );
            foreach ( $class::$services as $method => $decl )
            {
                $definition = self::define( (string)$domain, $class, (string)$method, (array)$decl, $sources[$method] ?? '' );
                $name = $definition['name'];
                if ( isset( $names[$name] ) )
                {
                    // Two services whose names map to one tool name (getId
                    // and get_id): the second keeps its hash.
                    $name = self::shorten( $name . '_' . $method, true );
                    $definition['name'] = $name;
                }
                $names[$name] = true;
                self::$definitions[$name] = $definition;
            }
        }
        ksort( self::$definitions );

        $json = json_encode( self::$definitions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        if ( $json !== false )
        {
            self::writeAtomically( $cache, $json );
        }

        return self::$definitions = self::normalise( self::$definitions );
    }

    /**
     * An empty property list stays a JSON object ({}), also after the cache.
     */
    private static function normalise( array $definitions )
    {
        foreach ( $definitions as $name => $definition )
        {
            if ( empty( (array)$definition['schema']['properties'] ) )
            {
                $definitions[$name]['schema']['properties'] = new stdClass();
            }
        }

        return $definitions;
    }

    /**
     * The definitions this server may register: [Services] Enabled, the read
     * domains of AllowedReadDomains[], and writes only when $writeOpen and
     * listed in AllowedWriteServices[].
     *
     * @return array[] name => definition, each with 'allowed' and 'reason'
     */
    public static function forServer( eZINI $ini, $writeOpen )
    {
        $out = array();
        foreach ( self::definitions() as $name => $definition )
        {
            $definition['allowed'] = true;
            $definition['reason']  = '';
            if ( $definition['write'] )
            {
                if ( !$writeOpen )
                {
                    $definition['allowed'] = false;
                    $definition['reason']  = 'write gate closed';
                }
                elseif ( !self::writeAllowed( $ini, $definition ) )
                {
                    $definition['allowed'] = false;
                    $definition['reason']  = 'not in [Services] AllowedWriteServices[]';
                }
            }
            elseif ( !self::readDomainAllowed( $ini, $definition['domain'] ) )
            {
                $definition['allowed'] = false;
                $definition['reason']  = 'domain not in [Services] AllowedReadDomains[]';
            }
            $out[$name] = $definition;
        }

        return $out;
    }

    public static function readDomainAllowed( eZINI $ini, $domain )
    {
        return expMcpToolSelection::matchAny( (string)$domain, expMcpSettings::listSetting( $ini, 'Services', 'AllowedReadDomains' ) ) !== null;
    }

    /**
     * A write service is allowed when AllowedWriteServices[] names it as
     * <domain>::<method> (patterns allowed) or by its tool name.
     */
    public static function writeAllowed( eZINI $ini, array $definition )
    {
        $list = expMcpSettings::listSetting( $ini, 'Services', 'AllowedWriteServices' );
        if ( $list === array() )
        {
            return false;
        }

        return expMcpToolSelection::matchAny( $definition['domain'] . '::' . $definition['method'], $list ) !== null
            || expMcpToolSelection::matchAny( $definition['name'], $list ) !== null;
    }

    /**
     * The tool name of a service.
     */
    public static function toolName( $domain, $method )
    {
        $snake = strtolower( preg_replace( '/(?<=[a-z0-9])([A-Z])/', '_$1', (string)$method ) );
        $name  = self::PREFIX . strtolower( (string)$domain ) . '_' . $snake;
        $name  = trim( preg_replace( '/_+/', '_', preg_replace( '/[^a-z0-9_]+/', '_', $name ) ), '_' );

        return self::shorten( $name, false );
    }

    private static function shorten( $name, $force )
    {
        if ( !$force && strlen( $name ) <= self::MAX_NAME_LENGTH )
        {
            return $name;
        }
        $hash = sprintf( '%08x', crc32( $name ) );

        return substr( $name, 0, self::MAX_NAME_LENGTH - 9 ) . '_' . $hash;
    }

    /**
     * One definition from one declaration.
     */
    private static function define( $domain, $class, $method, array $decl, $source )
    {
        $write      = !empty( $decl['write'] );
        $access     = $decl['access'] ?? 'user';
        $accessText = is_array( $access ) ? implode( '/', array_slice( $access, 0, 2 ) ) : (string)$access;
        $required   = self::requiredFromSource( $source );

        $params     = array();
        $properties = array();
        $requiredNames = array();
        $position   = 0;

        foreach ( (array)( $decl['args'] ?? array() ) as $argName => $typeText )
        {
            $typeText = (string)$typeText;
            $parsed   = self::parseType( $typeText );
            $param    = self::paramName( (string)$argName, $params );
            $entry    = array( 'param' => $param, 'arg' => (string)$argName, 'type' => $parsed['type'] );

            if ( $parsed['post'] )
            {
                $entry['post'] = (string)$argName;
                $isRequired    = in_array( (string)$argName, $required['post'], true );
            }
            else
            {
                $entry['position'] = $position;
                $isRequired        = in_array( $position, $required['args'], true );
                $position++;
            }

            $property = self::schemaFor( $parsed['type'] );
            if ( $parsed['enum'] )
            {
                $property['enum'] = $parsed['enum'];
            }
            $property['description'] = trim( ( $parsed['post'] ? 'POST field ' : 'Argument ' ) . $argName
                . ( $parsed['note'] !== '' ? ' (' . $parsed['note'] . ')' : '' )
                . ( $isRequired ? '. Required.' : '. Optional.' ) );

            $properties[$param] = $property;
            if ( $isRequired )
            {
                $requiredNames[] = $param;
            }
            $params[$param] = $entry;
        }

        if ( $write && !isset( $params['post'] ) )
        {
            $postFields = self::postFieldsFromSummary( (string)( $decl['summary'] ?? '' ) );
            $properties['post'] = array(
                'type'        => 'object',
                'description' => 'Further POST fields of the service'
                    . ( $postFields ? ' (' . implode( ', ', $postFields ) . ')' : '' )
                    . ', as field => value.',
            );
            $params['post'] = array( 'param' => 'post', 'arg' => 'post', 'type' => 'post' );
        }

        $schema = array(
            'type'                 => 'object',
            'properties'           => $properties ?: new stdClass(),
            'additionalProperties' => false,
        );
        if ( $requiredNames )
        {
            $schema['required'] = $requiredNames;
        }

        $name    = self::toolName( $domain, $method );
        $summary = trim( (string)( $decl['summary'] ?? '' ) );
        $description = ( $summary !== '' ? rtrim( $summary, '.' ) . '.' : "The service exp{$domain}::{$method}." )
            . " Service exp{$domain}::{$method}, access {$accessText}"
            . ( !empty( $decl['returns'] ) ? ', returns ' . $decl['returns'] : '' ) . '.'
            . ( $write
                ? ' Write service: runs as the write account, only when listed in [Services] AllowedWriteServices[].'
                : ' Runs as [Services] ServiceUserLogin.' );
        if ( $name !== self::PREFIX . $domain . '_' . strtolower( preg_replace( '/(?<=[a-z0-9])([A-Z])/', '_$1', $method ) ) )
        {
            $description .= ' (Tool name shortened.)';
        }

        return array(
            'name'        => $name,
            'domain'      => $domain,
            'class'       => $class,
            'method'      => $method,
            'write'       => $write,
            'destructive' => $write && (bool)preg_match( '/remove|delete|purge|empty|revoke|cancel|drop|kill|clear|unassign|trash/i', $method ),
            'access'      => $accessText,
            'description' => $description,
            'schema'      => $schema,
            'params'      => array_values( $params ),
        );
    }

    /**
     * "int", "string asc|desc", "json POST", "int POST (1-365, default 90)".
     *
     * @return array type, post, enum, note
     */
    private static function parseType( $text )
    {
        $text = trim( $text );
        $post = (bool)preg_match( '/\bPOST\b/', $text );
        $rest = trim( preg_replace( '/\(?\bPOST\b\)?/', '', $text ) );
        $type = strtolower( (string)strtok( $rest, " \t" ) );
        $rest = trim( substr( $rest, strlen( $type ) ) );
        if ( !in_array( $type, array( 'int', 'string', 'bool', 'json', 'list' ), true ) )
        {
            $type = 'string';
        }

        $enum = array();
        if ( preg_match( '/^([A-Za-z0-9_.-]+(?:\|[A-Za-z0-9_.-]+)+)/', $rest, $m ) )
        {
            $enum = explode( '|', $m[1] );
            $rest = trim( substr( $rest, strlen( $m[1] ) ) );
        }

        return array( 'type' => $type, 'post' => $post, 'enum' => $type === 'string' ? $enum : array(),
                      'note' => trim( $rest, " ()" ) . ( $enum && $type !== 'string' ? ' ' . implode( '|', $enum ) : '' ) );
    }

    private static function schemaFor( $type )
    {
        switch ( $type )
        {
            case 'int':
                return array( 'type' => 'integer' );
            case 'bool':
                return array( 'type' => 'boolean' );
            case 'list':
                return array( 'type' => 'array' );
            case 'json':
                return array( 'type' => array( 'object', 'array', 'string' ) );
            default:
                return array( 'type' => 'string' );
        }
    }

    /**
     * A parameter name for the generated handler: [a-z_][a-z0-9_]*, unique,
     * never "this".
     */
    private static function paramName( $argName, array $taken )
    {
        $name = strtolower( preg_replace( '/[^A-Za-z0-9_]+/', '_', $argName ) );
        if ( $name === '' || !preg_match( '/^[a-z_]/', $name ) || $name === 'this' )
        {
            $name = 'arg_' . $name;
        }
        $base = $name;
        $i    = 2;
        while ( isset( $taken[$name] ) || $name === 'post' )
        {
            $name = $base . '_' . $i++;
        }

        return $name;
    }

    /**
     * Positions and POST fields the method reads without a default.
     */
    private static function requiredFromSource( $source )
    {
        $args = array();
        $post = array();
        if ( preg_match_all( "/::arg\(\s*\\\$args\s*,\s*(\d+)\s*,\s*'[a-z]+'\s*\)/", $source, $m ) )
        {
            $args = array_map( 'intval', $m[1] );
        }
        if ( preg_match_all( "/::post\(\s*'([A-Za-z0-9_]+)'\s*,\s*'[a-z]+'\s*\)/", $source, $m ) )
        {
            $post = $m[1];
        }

        return array( 'args' => array_values( array_unique( $args ) ), 'post' => array_values( array_unique( $post ) ) );
    }

    private static function postFieldsFromSummary( $summary )
    {
        if ( !preg_match( '/POST:\s*(.+)$/', $summary, $m ) )
        {
            return array();
        }
        $fields = array();
        foreach ( preg_split( '/,(?![^(]*\))/', $m[1] ) as $part )
        {
            if ( preg_match( '/^\s*([a-z_][a-z0-9_]*)/i', $part, $f ) )
            {
                $fields[] = $f[1];
            }
        }

        return $fields;
    }

    /**
     * method => its source code, for the required-argument scan.
     */
    private static function methodSources( $class )
    {
        $out = array();
        try
        {
            $reflection = new ReflectionClass( $class );
            $file       = $reflection->getFileName();
            $lines      = $file ? @file( $file ) : false;
            if ( !is_array( $lines ) )
            {
                return $out;
            }
            foreach ( array_keys( $class::$services ) as $method )
            {
                if ( !$reflection->hasMethod( $method ) )
                {
                    continue;
                }
                $m = $reflection->getMethod( $method );
                if ( $m->getFileName() !== $file )
                {
                    $other = @file( $m->getFileName() );
                    $out[$method] = is_array( $other ) ? implode( '', array_slice( $other, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1 ) ) : '';
                    continue;
                }
                $out[$method] = implode( '', array_slice( $lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1 ) );
            }
        }
        catch ( Throwable $e )
        {
            self::$error = $e->getMessage();
        }

        return $out;
    }

    // ── handlers ─────────────────────────────────────────────────────────────

    /**
     * Handler factories for the given definitions: signature => callable
     * that takes a Closure( array $values ) and returns the tool handler.
     *
     * @return array signature => Closure
     * @throws RuntimeException when the handler file can be neither found
     *                          nor written.
     */
    public static function handlerFactories( array $definitions )
    {
        $signatures = array();
        foreach ( $definitions as $definition )
        {
            $signatures[self::signature( $definition )] = array_column( $definition['params'], 'param' );
        }
        ksort( $signatures );

        $file = self::cacheDir() . '/handlers-' . md5( json_encode( $signatures ) ) . '.php';
        if ( !is_file( $file ) )
        {
            $code = "<?php\n// Generated by expmcp (expMcpServiceCatalog): one handler per parameter list of the\n"
                  . "// generated service tools. The SDK binds arguments by parameter name. Do not edit; it is\n"
                  . "// rewritten under a new name when the lists change.\nreturn array(\n";
            foreach ( $signatures as $signature => $params )
            {
                foreach ( $params as $param )
                {
                    if ( !preg_match( '/^[a-z_][a-z0-9_]*$/', $param ) || $param === 'this' )
                    {
                        throw new RuntimeException( "Refusing to generate a handler for parameter '{$param}'." );
                    }
                }
                $list  = implode( ', ', array_map( static function ( $p ) { return '$' . $p . ' = null'; }, $params ) );
                $code .= "    '" . $signature . "' => static function ( Closure \$call ) { return static function ( {$list} ) use ( \$call ) { return \$call( func_get_args() ); }; },\n";
            }
            $code .= ");\n";
            if ( !self::writeAtomically( $file, $code ) )
            {
                throw new RuntimeException( 'The handler file of the generated tools could not be written to ' . self::cacheDir() . '.' );
            }
        }

        $factories = include $file;
        if ( !is_array( $factories ) )
        {
            throw new RuntimeException( "The handler file {$file} is not valid." );
        }

        return $factories;
    }

    public static function signature( array $definition )
    {
        return implode( ',', array_column( $definition['params'], 'param' ) );
    }

    /**
     * var/cache/expmcp/<uid>: one directory per system user, since the web
     * server, the command line and Velocity run as different users.
     */
    public static function cacheDir()
    {
        $base = class_exists( 'eZSys' ) ? rtrim( eZSys::cacheDirectory(), '/' ) : 'var/cache';
        if ( $base !== '' && $base[0] !== '/' && class_exists( 'expMcpBootstrap' ) && expMcpBootstrap::rootDir() !== '' )
        {
            $base = expMcpBootstrap::rootDir() . '/' . $base;
        }
        $dir = $base . '/expmcp/' . ( function_exists( 'posix_geteuid' ) ? posix_geteuid() : 'u' );
        if ( !is_dir( $dir ) )
        {
            @mkdir( $dir, 0755, true );
        }

        return $dir;
    }

    private static function writeAtomically( $file, $content )
    {
        $tmp = $file . '.' . getmypid() . '.tmp';
        if ( @file_put_contents( $tmp, $content ) === false )
        {
            return false;
        }

        return @rename( $tmp, $file );
    }
}
