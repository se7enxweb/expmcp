<?php
/**
 * exp_siteaccess — the siteaccesses of the installation, the settings that
 * make each one what it is, and which one an address reaches.
 *
 * Read-only. "describe" reads another siteaccess's settings and so obeys the
 * allowlist exactly like exp_ini_resolve's siteaccess argument. "match" runs
 * the kernel's own matcher on a host and path; the matcher can answer a
 * normalised siteaccess name with a redirect and an exit (RedirectOnNormalize),
 * so it is called in the mode the kernel uses for "where would this address
 * lead" (eZSiteAccess::$matchingTarget), which never redirects (gap G2).
 */
class expMcpSiteAccessTool extends expMcpToolBase
{
    const TYPE_NAMES = array(
        1 => 'default', 2 => 'uri', 3 => 'port', 4 => 'host', 5 => 'index_file', 6 => 'static',
        7 => 'server_var', 8 => 'url', 9 => 'host_uri', 10 => 'custom',
    );

    public static function description()
    {
        return 'Answers siteaccess questions. "list" (default): every available siteaccess, which are on '
             . 'the expmcp allowlist, the match order and the default. "describe": the key settings of one '
             . 'siteaccess (design, languages, extensions, database, URLs) — allowlisted siteaccesses only. '
             . '"match": which siteaccess a request to url (e.g. https://example.org/ger/news) would get, '
             . 'and by which rule.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'     => array( 'type' => 'string', 'enum' => array( 'list', 'describe', 'match' ),
                                       'description' => 'list (default), describe or match.' ),
                'siteaccess' => array( 'type' => 'string', 'description' => 'describe: the siteaccess (default the one the server runs on).' ),
                'url'        => array( 'type' => 'string', 'description' => 'match: a full URL (scheme and host) or a path ("/ger/news").' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $siteaccess = null, $url = null )
    {
        $action = $action ?? 'list';
        if ( $action === 'describe' )
        {
            $target = ( $siteaccess === null || $siteaccess === '' ) ? $this->siteAccess : (string)$siteaccess;
            try
            {
                return $this->guard( function () use ( $target ) { return $this->describe( $target ); }, $target );
            }
            catch ( RuntimeException $e )
            {
                return array( 'error' => $e->getMessage() );
            }
        }

        return $this->guard( function () use ( $action, $url ) {
            switch ( $action )
            {
                case 'list':
                    return $this->listAll();
                case 'match':
                    if ( $url === null || trim( (string)$url ) === '' )
                    {
                        return array( 'error' => 'match needs "url".', 'hint' => 'e.g. "https://example.org/ger/news" or "/ger/news".' );
                    }
                    return $this->match( (string)$url );
                default:
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => array( 'list', 'describe', 'match' ) );
            }
        } );
    }

    private function listAll()
    {
        $ini     = eZINI::instance( 'site.ini' );
        $allowed = $this->security->allowedSiteAccesses();
        $rows    = array();
        foreach ( eZSiteAccess::siteAccessList() as $item )
        {
            $rows[] = array(
                'name'    => (string)$item['name'],
                'allowed' => in_array( $item['name'], $allowed, true ),
                'current' => $item['name'] === $this->siteAccess,
            );
        }

        return array(
            'current'        => $this->siteAccess,
            'default_access' => (string)$ini->variable( 'SiteSettings', 'DefaultAccess' ),
            'match_order'    => array_values( (array)$ini->variableArray( 'SiteAccessSettings', 'MatchOrder' ) ),
            'total'          => count( $rows ),
            'siteaccesses'   => $rows,
        );
    }

    private function describe( $siteAccess )
    {
        if ( !eZSiteAccess::exists( $siteAccess ) )
        {
            return array( 'error' => "There is no siteaccess '{$siteAccess}'." );
        }

        $site = eZSiteAccess::getIni( $siteAccess, 'site.ini' );
        $get  = static function ( $block, $name ) use ( $site ) {
            return $site->hasVariable( $block, $name ) ? $site->variable( $block, $name ) : null;
        };

        return array(
            'siteaccess'      => $siteAccess,
            'site_name'       => $get( 'SiteSettings', 'SiteName' ),
            'site_url'        => $get( 'SiteSettings', 'SiteURL' ),
            'index_page'      => $get( 'SiteSettings', 'IndexPage' ),
            'design'          => array(
                'site_design'        => $get( 'DesignSettings', 'SiteDesign' ),
                'additional_designs' => array_values( (array)$get( 'DesignSettings', 'AdditionalSiteDesignList' ) ),
            ),
            'languages'       => array(
                'locale'             => $get( 'RegionalSettings', 'Locale' ),
                'content_language'   => $get( 'RegionalSettings', 'ContentObjectLocale' ),
                'site_language_list' => array_values( (array)$get( 'RegionalSettings', 'SiteLanguageList' ) ),
                'show_untranslated'  => $get( 'RegionalSettings', 'ShowUntranslatedObjects' ),
            ),
            'access_extensions' => array_values( (array)$get( 'ExtensionSettings', 'ActiveAccessExtensions' ) ),
            'database'        => array(
                'implementation' => $get( 'DatabaseSettings', 'DatabaseImplementation' ),
                'database'       => $get( 'DatabaseSettings', 'Database' ),
            ),
            'root_node'       => $get( 'NodeSettings', 'RootNode' ),
            'requires_login'  => $get( 'SiteAccessSettings', 'RequireUserLogin' ),
            'related'         => array_values( (array)$get( 'SiteAccessSettings', 'RelatedSiteAccessList' ) ),
            // site.ini [ContentSettings], not content.ini: content.ini has no
            // such block, and asking it wrote "Undefined group" to the error
            // log on every call.
            'view_caching'    => $get( 'ContentSettings', 'ViewCaching' ),
        );
    }

    private function match( $url )
    {
        $parts = parse_url( $url );
        if ( $parts === false )
        {
            return array( 'error' => "'{$url}' is not a URL." );
        }
        $host = isset( $parts['host'] ) ? (string)$parts['host'] : (string)eZSys::hostname();
        $port = isset( $parts['port'] ) ? (int)$parts['port'] : ( ( $parts['scheme'] ?? 'https' ) === 'http' ? 80 : 443 );
        $path = trim( (string)( $parts['path'] ?? '' ), '/' );

        $access = $this->withMatchingTarget( static function () use ( $path, $host, $port ) {
            return eZSiteAccess::match( new eZURI( $path ), $host, $port, '/index.php' );
        } );

        $type = (int)( $access['type'] ?? 0 );

        return array(
            'url'        => $url,
            'host'       => $host,
            'port'       => $port,
            'path'       => '/' . $path,
            'siteaccess' => isset( $access['name'] ) ? (string)$access['name'] : null,
            'type'       => self::TYPE_NAMES[$type] ?? (string)$type,
            'matched_by' => $type === 1 ? 'DefaultAccess (no rule matched)' : ( self::TYPE_NAMES[$type] ?? 'unknown' ),
            'uri_part'   => array_values( (array)( $access['uri_part'] ?? array() ) ),
            'unmatched'  => !empty( $access['unmatched'] ),
            'allowed'    => isset( $access['name'] ) && $this->security->siteAccessAllowed( (string)$access['name'] ),
        );
    }

    /**
     * Runs $fn with eZSiteAccess's "only asking where an address leads"
     * flag set, where the kernel has it, and resets it afterwards.
     */
    private function withMatchingTarget( callable $fn )
    {
        $property = null;
        if ( property_exists( 'eZSiteAccess', 'matchingTarget' ) )
        {
            // Readable without setAccessible() since PHP 8.1 (deprecated in 8.5).
            $property = new ReflectionProperty( 'eZSiteAccess', 'matchingTarget' );
        }

        $before = $property ? $property->getValue() : null;
        if ( $property )
        {
            $property->setValue( null, true );
        }
        try
        {
            return $fn();
        }
        finally
        {
            if ( $property )
            {
                $property->setValue( null, $before );
            }
        }
    }
}
