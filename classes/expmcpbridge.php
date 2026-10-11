<?php
/**
 * The in-process bridge: expmcp tools called inside another extension's own
 * request (a web module, a panel, a queue worker) instead of over MCP.
 *
 * A tool called this way runs in bridge mode (expMcpToolBase::forBridge()):
 * no security object or logger has to be built, it acts as
 * eZUser::currentUser() rather than as [Services] ServiceUserLogin or a
 * write account, it answers only what that user may read, and it never
 * writes. Only tools whose class declares them in bridgeSafe() are offered;
 * every other name is refused. The siteaccess allowlist of expmcp.ini
 * ([Security] AllowedSiteAccesses) still applies.
 *
 *   if ( expMcpBridge::isBridgeSafe( 'exp_content_get' ) )
 *       $answer = expMcpBridge::call( 'exp_content_get', array( 'node_id' => 2 ) );
 *
 * See doc/bridge.md.
 */
class expMcpBridge
{
    /** The tool classes that may declare bridge-safe tools. */
    const TOOL_CLASSES = array(
        'expMcpContentTool',
        'expMcpClassTool',
        'expMcpSearchTool',
        'expMcpContentRelationsTool',
        'expMcpContentVersionsTool',
        'expMcpContentMetaTool',
        'expMcpUrlTool',
        'expMcpAccessCheckTool',
    );

    /**
     * Every bridge-safe tool, as name => array( 'class', 'method',
     * 'description', 'schema' ) ('description' and 'schema' are static
     * methods of the class).
     *
     * @return array
     */
    public static function tools()
    {
        $tools = array();
        foreach ( self::TOOL_CLASSES as $class )
        {
            foreach ( $class::bridgeSafe() as $name => $spec )
            {
                $tools[$name] = array(
                    'class'       => $class,
                    'method'      => $spec[0],
                    'description' => $spec[1],
                    'schema'      => $spec[2],
                );
            }
        }
        ksort( $tools );

        return $tools;
    }

    /**
     * @return string[] the names of the bridge-safe tools
     */
    public static function toolNames()
    {
        return array_keys( self::tools() );
    }

    public static function isBridgeSafe( $name )
    {
        return isset( self::tools()[(string)$name] );
    }

    /**
     * @throws InvalidArgumentException for a tool that is not bridge-safe
     */
    public static function description( $name )
    {
        $spec = self::spec( $name );

        return (string)call_user_func( array( $spec['class'], $spec['description'] ) );
    }

    /**
     * @return array the tool's JSON input schema
     * @throws InvalidArgumentException for a tool that is not bridge-safe
     */
    public static function inputSchema( $name )
    {
        $spec = self::spec( $name );

        return (array)call_user_func( array( $spec['class'], $spec['schema'] ) );
    }

    /**
     * The tool object in bridge mode.
     *
     * @param string|null $siteAccess default: the current siteaccess
     * @param eZINI|null  $ini        default: expmcp.ini
     * @return expMcpToolBase
     * @throws InvalidArgumentException for a tool that is not bridge-safe
     */
    public static function tool( $name, $siteAccess = null, ?eZINI $ini = null )
    {
        $spec  = self::spec( $name );
        $class = $spec['class'];

        return $class::forBridge( $siteAccess, $ini );
    }

    /**
     * Runs a bridge-safe tool as the current user with the arguments of its
     * input schema, by name, and returns its answer (an array; a refusal or
     * a miss is an answer with an "error" key, as over MCP).
     *
     * @param array $input argument name => value, as the input schema names them
     * @return mixed
     * @throws InvalidArgumentException for a tool that is not bridge-safe, an
     *         argument the tool does not take or a required one left out
     * @throws RuntimeException when the siteaccess is not on the allowlist
     */
    public static function call( $name, array $input = array(), $siteAccess = null, ?eZINI $ini = null )
    {
        $spec = self::spec( $name );
        $tool = self::tool( $name, $siteAccess, $ini );

        return call_user_func_array( array( $tool, $spec['method'] ), self::arguments( $spec, $input ) );
    }

    /**
     * The positional arguments of the tool method for named input.
     */
    private static function arguments( array $spec, array $input )
    {
        $method    = new ReflectionMethod( $spec['class'], $spec['method'] );
        $arguments = array();
        $known     = array();
        foreach ( $method->getParameters() as $parameter )
        {
            $known[$parameter->getName()] = true;
            if ( array_key_exists( $parameter->getName(), $input ) )
            {
                $arguments[] = $input[$parameter->getName()];
            }
            elseif ( $parameter->isDefaultValueAvailable() )
            {
                $arguments[] = $parameter->getDefaultValue();
            }
            else
            {
                throw new InvalidArgumentException( "The tool needs the argument '{$parameter->getName()}'." );
            }
        }

        $unknown = array_diff( array_keys( $input ), array_keys( $known ) );
        if ( $unknown !== array() )
        {
            throw new InvalidArgumentException( 'The tool takes no argument ' . implode( ', ', $unknown ) . '.' );
        }

        return $arguments;
    }

    private static function spec( $name )
    {
        $tools = self::tools();
        if ( !isset( $tools[(string)$name] ) )
        {
            throw new InvalidArgumentException( "The tool '{$name}' is not safe for the in-process bridge." );
        }

        return $tools[(string)$name];
    }
}
