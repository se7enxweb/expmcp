<?php
/**
 * exp_inventory — what else the installation holds: packages, RSS exports
 * and imports, notification handlers with their queue, and sessions.
 *
 * Read-only. Sessions are reported as a count only: a session list would be
 * a list of who is signed in, and the kernel has no handler-neutral way to
 * list them anyway (gap G8).
 */
class expMcpInventoryTool extends expMcpToolBase
{
    const ACTIONS = array( 'packages', 'package', 'rss_exports', 'rss_imports', 'notifications', 'sessions' );

    public static function description()
    {
        return 'Inventory. "packages" lists the packages of the local repositories; "package" one package with '
             . 'version, type, dependencies and install state (name); "rss_exports" and "rss_imports" the RSS feeds '
             . 'the site offers and reads; "notifications" the notification handlers and how many events wait; '
             . '"sessions" the number of active sessions (a count only).';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Default "packages".' ),
                'name'   => array( 'type' => 'string', 'description' => 'package: the package name.' ),
                'limit'  => array( 'type' => 'integer', 'description' => 'Rows per page.' ),
                'offset' => array( 'type' => 'integer', 'description' => 'Rows to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $name = null, $limit = null, $offset = null )
    {
        // [Privacy] RedactPersonalData covers every action: sessions carry
        // logins and IP addresses, notifications and packages names and
        // e-mail addresses.
        return $this->guard( function () use ( $action, $name, $limit, $offset ) {
            return $this->redact( $this->dispatch( $action, $name, $limit, $offset ) );
        } );
    }

    private function dispatch( $action, $name, $limit, $offset )
    {
        $limit  = $this->clampLimit( $limit );
        $offset = max( 0, (int)$offset );
        switch ( $action ?? 'packages' )
        {
            case 'packages':
                return $this->packages( $limit, $offset );
            case 'package':
                return $this->package( $name );
            case 'rss_exports':
                return $this->rss( 'eZRSSExport', array( 'title', 'url', 'site_access', 'rss_version', 'active', 'access_url', 'number_of_objects', 'main_node_only' ), $limit, $offset );
            case 'rss_imports':
                return $this->rss( 'eZRSSImport', array( 'name', 'url', 'destination_node_id', 'class_id', 'active', 'import_description' ), $limit, $offset );
            case 'notifications':
                return $this->notifications();
            case 'sessions':
                return $this->sessions();
            default:
                return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
        }
    }

    private function packages( $limit, $offset )
    {
        $rows = array();
        foreach ( (array)eZPackage::fetchPackages() as $package )
        {
            $rows[] = array(
                'name'         => (string)$package->attribute( 'name' ),
                'summary'      => $this->truncate( (string)$package->attribute( 'summary' ), 200 ),
                'version'      => (string)$package->attribute( 'version-number' ) . '-' . (string)$package->attribute( 'release-number' ),
                'type'         => (string)$package->attribute( 'type' ),
                'install_type' => (string)$package->attribute( 'install_type' ),
                'installed'    => (bool)$package->attribute( 'is_installed' ),
            );
        }
        usort( $rows, static function ( $a, $b ) { return strcmp( $a['name'], $b['name'] ); } );

        return $this->page( array_slice( $rows, $offset, $limit ), count( $rows ), $offset, $limit );
    }

    private function package( $name )
    {
        if ( $name === null || $name === '' )
        {
            return array( 'error' => '"package" needs name.', 'hint' => 'action "packages" lists them.' );
        }
        $package = eZPackage::fetch( (string)$name );
        if ( !$package instanceof eZPackage )
        {
            return array( 'error' => "There is no package '{$name}'." );
        }
        $dependencies = $package->attribute( 'dependencies' );

        return array(
            'name'         => (string)$package->attribute( 'name' ),
            'summary'      => (string)$package->attribute( 'summary' ),
            'description'  => $this->truncate( (string)$package->attribute( 'description' ), 1000 ),
            'version'      => (string)$package->attribute( 'version-number' ) . '-' . (string)$package->attribute( 'release-number' ),
            'type'         => (string)$package->attribute( 'type' ),
            'install_type' => (string)$package->attribute( 'install_type' ),
            'installed'    => (bool)$package->attribute( 'is_installed' ),
            'licence'      => (string)$package->attribute( 'licence' ),
            'state'        => (string)$package->attribute( 'state' ),
            'dependencies' => is_array( $dependencies ) ? $dependencies : array(),
            'files'        => count( (array)$package->attribute( 'simple-file-list' ) ),
        );
    }

    private function rss( $class, array $keys, $limit, $offset )
    {
        $def   = $class::definition();
        $conds = array( 'status' => 1 );
        if ( !isset( $def['fields']['status'] ) )
        {
            $conds = null;
        }
        $total = (int)eZPersistentObject::count( $def, $conds );
        $rows  = (array)eZPersistentObject::fetchObjectList( $def, null, $conds, array( 'id' => 'asc' ),
                                                             array( 'offset' => $offset, 'length' => $limit ), false );
        $out = array();
        foreach ( $rows as $row )
        {
            $item = array( 'id' => (int)$row['id'] );
            foreach ( $keys as $key )
            {
                if ( array_key_exists( $key, $row ) )
                {
                    $item[$key] = is_numeric( $row[$key] ) ? (int)$row[$key] : $this->truncate( (string)$row[$key], 300 );
                }
            }
            $out[] = $item;
        }

        return $this->page( $out, $total, $offset, $limit );
    }

    private function notifications()
    {
        $handlers = array();
        foreach ( (array)eZNotificationEventFilter::availableHandlers() as $id => $handler )
        {
            $handlers[] = array( 'id' => (string)$id, 'class' => get_class( $handler ) );
        }
        $def = eZNotificationEvent::definition();

        return array(
            'handlers'      => $handlers,
            'events'        => array(
                'waiting' => (int)eZPersistentObject::count( $def, array( 'status' => eZNotificationEvent::STATUS_CREATED ) ),
                'handled' => (int)eZPersistentObject::count( $def, array( 'status' => eZNotificationEvent::STATUS_HANDLED ) ),
            ),
            'collections'   => class_exists( 'eZNotificationCollection' ) ? (int)eZPersistentObject::count( eZNotificationCollection::definition() ) : null,
            'hint'          => 'The cronjob part that runs notification.php sends what waits.',
        );
    }

    private function sessions()
    {
        try
        {
            $count = (int)eZSession::countActive();
        }
        catch ( Throwable $e )
        {
            return array( 'error' => 'The session handler cannot count: ' . $e->getMessage() );
        }

        // Handlers that cannot count (or have no store reachable from the
        // command line) answer with a negative number.
        return array(
            'active'  => $count >= 0 ? $count : null,
            'handler' => (string)eZINI::instance()->variable( 'Session', 'Handler' ),
            'note'    => $count >= 0 ? 'A count only; who is signed in is not reported.'
                                     : 'The session handler cannot count sessions from here.',
        );
    }
}
