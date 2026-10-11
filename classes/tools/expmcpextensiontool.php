<?php
/**
 * exp_extension — the active extensions in load order, and what one of them
 * is: version, license, dependencies and what it brings (settings, modules,
 * designs, classes).
 *
 * Read-only. The load order is the kernel's own (eZExtension, with the
 * extension.xml dependencies applied), which is also the order in which
 * their settings override each other.
 */
class expMcpExtensionTool extends expMcpToolBase
{
    public static function description()
    {
        return 'Lists the active extensions in load order and describes one. "list" (default): every active '
             . 'extension with its position, whether it is active globally (ActiveExtensions) or for this '
             . 'siteaccess (ActiveAccessExtensions) and its version. "info": one extension\'s metadata '
             . '(extension.xml or ezinfo.php), load-order dependencies, and which settings files, modules, '
             . 'designs and autoload classes it ships.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array( 'type' => 'string', 'enum' => array( 'list', 'info' ), 'description' => 'list (default) or info.' ),
                'name'   => array( 'type' => 'string', 'description' => 'info: the extension directory name.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $name = null )
    {
        return $this->guard( function () use ( $action, $name ) {
            switch ( $action ?? 'list' )
            {
                case 'list':
                    return $this->listAll();
                case 'info':
                    if ( $name === null || $name === '' )
                    {
                        return array( 'error' => 'info needs "name".' );
                    }
                    return $this->info( (string)$name );
                default:
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => array( 'list', 'info' ) );
            }
        } );
    }

    private function listAll()
    {
        $global = (array)eZExtension::activeExtensions( 'default' );
        $access = (array)eZExtension::activeExtensions( 'access' );
        $order  = (array)eZExtension::activeExtensions();

        $rows = array();
        foreach ( array_values( $order ) as $position => $extension )
        {
            $info   = $this->metadata( $extension );
            $rows[] = array(
                'position' => $position + 1,
                'name'     => (string)$extension,
                'source'   => in_array( $extension, $global, true ) ? 'global' : ( in_array( $extension, $access, true ) ? 'access' : 'other' ),
                'version'  => isset( $info['version'] ) ? (string)$info['version'] : ( isset( $info['Version'] ) ? (string)$info['Version'] : null ),
            );
        }

        return array(
            'siteaccess' => $this->siteAccess,
            'total'      => count( $rows ),
            'global'     => count( $global ),
            'access'     => count( array_diff( $access, $global ) ),
            'extensions' => $rows,
        );
    }

    private function info( $name )
    {
        $path = eZExtension::extensionPath( $name );
        if ( $path === false || !is_dir( $path ) )
        {
            return array( 'error' => "There is no extension '{$name}'.", 'hint' => 'action "list" names the active ones.' );
        }

        $order  = array_values( (array)eZExtension::activeExtensions() );
        $active = in_array( $name, $order, true );
        $ext    = ezpExtension::getInstance( $name );
        $load   = $ext->getLoadingOrder();

        $settings = array();
        foreach ( (array)glob( $path . '/settings/*.ini*' ) as $file )
        {
            $settings[] = basename( $file );
        }
        foreach ( (array)glob( $path . '/settings/siteaccess/*', GLOB_ONLYDIR ) as $dir )
        {
            $settings[] = 'siteaccess/' . basename( $dir ) . '/';
        }

        $modules = array();
        foreach ( (array)glob( $path . '/modules/*/module.php' ) as $file )
        {
            $modules[] = basename( dirname( $file ) );
        }

        $designs = array();
        foreach ( (array)glob( $path . '/design/*', GLOB_ONLYDIR ) as $dir )
        {
            $designs[] = basename( $dir );
        }

        $classes  = null;
        $root     = expMcpBootstrap::rootDir() !== '' ? expMcpBootstrap::rootDir() : rtrim( (string)eZSys::rootDir(), '/' );
        $autoload = $root . '/var/autoload/ezp_extension.php';
        if ( is_file( $autoload ) )
        {
            $map = include $autoload;
            if ( is_array( $map ) )
            {
                $prefix  = 'extension/' . basename( $path ) . '/';
                $classes = count( array_filter( $map, static function ( $file ) use ( $prefix ) {
                    return str_starts_with( (string)$file, $prefix );
                } ) );
            }
        }

        return array(
            'name'         => $name,
            'path'         => $this->relativePath( $path ),
            'active'       => $active,
            'position'     => $active ? array_search( $name, $order, true ) + 1 : null,
            'metadata'     => $this->redact( (array)$this->metadata( $name ) ),
            'load_order'   => is_array( $load ) ? $load : null,
            'settings'     => $settings,
            'modules'      => $modules,
            'designs'      => $designs,
            'autoload_classes' => $classes,
        );
    }

    private function metadata( $name )
    {
        try
        {
            $info = ezpExtension::getInstance( (string)$name )->getInfo();
        }
        catch ( Throwable $e )
        {
            return array();
        }
        if ( !is_array( $info ) )
        {
            return array();
        }
        foreach ( $info as $key => $value )
        {
            if ( is_string( $value ) )
            {
                $info[$key] = $this->truncate( $value, 500 );
            }
        }

        return $info;
    }
}
