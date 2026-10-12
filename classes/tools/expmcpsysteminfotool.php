<?php
/**
 * exp_system_info — the Phase 0 tool.
 *
 * Deliberately trivial in scope: its purpose is to prove that the MCP
 * handshake works, that the kernel is reachable from inside a tool call, and
 * that structured data survives the round trip. Everything it reports is
 * runtime state an agent cannot read off the source tree.
 */
class expMcpSystemInfoTool extends expMcpToolBase
{
    /** @var Closure|null Returns the server's tool report (expMcpServerFactory::toolReport()). */
    private $reporter = null;

    public function setReporter( Closure $reporter )
    {
        $this->reporter = $reporter;
    }

    /**
     * JSON Schema handed to the MCP client. No parameters — the tool reports
     * on the siteaccess the server was started with.
     */
    public static function inputSchema()
    {
        return array(
            'type'                 => 'object',
            'properties'           => new stdClass(),
            'additionalProperties' => false,
        );
    }

    public static function description()
    {
        return 'Reports live Exponential runtime state: active siteaccess, available siteaccesses, '
             . 'the tool profile and which tools are registered (and why others are not), whether write tools are '
             . 'enabled, which optional parts are installed, active extensions, database handler, PHP and kernel '
             . 'versions. Use this to ground '
             . 'assumptions about how the installation is actually configured.';
    }

    /**
     * @return array Structured report; php-mcp/server JSON-encodes it into a
     *               single TextContent item.
     */
    public function run()
    {
        return $this->guard( function () {
            $siteIni = eZINI::instance( 'site.ini' );

            return array(
                'active_siteaccess'     => $this->siteAccess,
                'available_siteaccesses'=> $this->availableSiteAccesses( $siteIni ),
                'allowed_siteaccesses'  => $this->security->allowedSiteAccesses(),
                'write_enabled'         => $this->security->writeEnabled(),
                'legacy_tool_names'     => expMcpSettings::legacyToolNames( $this->ini ),
                'tools'                 => $this->reporter instanceof Closure ? ( $this->reporter )() : null,
                'features'              => array(
                    'expservices'               => self::featureAvailable( 'expservices' ),
                    'content_jobs'              => self::featureAvailable( 'contentjobs' ),
                    'audit'                     => self::featureAvailable( 'audit' ),
                    'eztags'                    => self::featureAvailable( 'eztags' ),
                    'access_report'             => self::featureAvailable( 'accessreport' ),
                    'file_consistency_report'   => self::featureAvailable( 'fileconsistency' ),
                    'schema_consistency_report' => self::featureAvailable( 'schemaconsistency' ),
                    'solr'                      => self::featureAvailable( 'solr' ),
                    'shop'                      => self::featureAvailable( 'shop' ),
                ),
                'redact_personal_data'  => $this->redacting(),
                'active_extensions'     => $this->activeExtensions( $siteIni ),
                'database'              => $this->databaseInfo(),
                'versions'              => $this->versions(),
                'root_dir'              => expMcpBootstrap::rootDir(),
            );
        } );
    }

    private function availableSiteAccesses( eZINI $siteIni )
    {
        if ( !$siteIni->hasVariable( 'SiteAccessSettings', 'AvailableSiteAccessList' ) )
        {
            return array();
        }

        $list = $siteIni->variable( 'SiteAccessSettings', 'AvailableSiteAccessList' );

        return is_array( $list ) ? array_values( $list ) : array( $list );
    }

    private function activeExtensions( eZINI $siteIni )
    {
        if ( !$siteIni->hasVariable( 'ExtensionSettings', 'ActiveExtensions' ) )
        {
            return array();
        }

        $list = $siteIni->variable( 'ExtensionSettings', 'ActiveExtensions' );

        return is_array( $list ) ? array_values( $list ) : array( $list );
    }

    /**
     * Reports the configured handler and whether a connection actually stands
     * up — the difference between the two is often the whole answer.
     */
    private function databaseInfo()
    {
        $siteIni = eZINI::instance( 'site.ini' );
        $info    = array(
            'implementation' => $siteIni->hasVariable( 'DatabaseSettings', 'DatabaseImplementation' )
                ? $siteIni->variable( 'DatabaseSettings', 'DatabaseImplementation' )
                : null,
            'database'       => $siteIni->hasVariable( 'DatabaseSettings', 'Database' )
                ? $siteIni->variable( 'DatabaseSettings', 'Database' )
                : null,
            'connected'      => false,
        );

        try
        {
            $db = eZDB::instance();
            $info['connected'] = $db instanceof eZDBInterface && $db->isConnected();
        }
        catch ( Throwable $e )
        {
            $info['error'] = $e->getMessage();
        }

        return $info;
    }

    private function versions()
    {
        $versions = array(
            'php' => PHP_VERSION,
        );

        if ( class_exists( 'eZPublishSDK' ) )
        {
            $versions['exponential'] = eZPublishSDK::version();
        }

        return $versions;
    }
}
