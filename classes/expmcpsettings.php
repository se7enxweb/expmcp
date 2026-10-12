<?php
/**
 * expmcp.ini, with the settings of an installation that still names the old
 * file ezmcp.ini.
 *
 * The extension was called ezmcp up to 0.2.0, and its settings file ezmcp.ini.
 * An installation configured then keeps its allowlist, write account and the
 * rest in settings/override/ezmcp.ini.append.php, a siteaccess directory or an
 * settings extension. Those files are no longer read under their old name, and
 * an empty allowlist refuses every siteaccess, so after the rename the server
 * would simply stop answering.
 *
 * [Security] is taken from ezmcp.ini only while no expmcp.ini of the
 * installation's own exists at all; see applyLegacy().
 *
 * While [Compatibility] LegacySettings is enabled, every setting an ezmcp.ini
 * file sets is therefore applied to expmcp.ini in memory -- unless expmcp.ini
 * sets that value itself anywhere outside this extension's own defaults, in
 * which case expmcp.ini wins. The defaults of the old extension
 * (extension/ezmcp/settings) are not applied: nobody chose them for this
 * installation. Each applied value is reported, so the server log, the status
 * command and the dashboard can say which file still has to be renamed.
 */
class expMcpSettings
{
    const FILE        = 'expmcp.ini';
    const LEGACY_FILE = 'ezmcp.ini';

    /** Settings directories whose values are defaults, not choices. */
    const OWN_DEFAULTS    = 'extension/expmcp/settings/';
    const LEGACY_DEFAULTS = 'extension/ezmcp/settings/';

    /** @var WeakMap|null eZINI instance => list of applied legacy settings */
    private static $merged = null;

    /**
     * @return eZINI expmcp.ini of the current siteaccess, with legacy
     *               ezmcp.ini values applied where expmcp.ini sets nothing.
     */
    public static function ini()
    {
        $ini = eZINI::instance( self::FILE );

        if ( self::$merged === null )
        {
            self::$merged = new WeakMap();
        }

        // eZINI instances are replaced when the override directories change
        // (a tool reading another siteaccess does that), so the merge is kept
        // per instance rather than once per process.
        if ( !isset( self::$merged[$ini] ) )
        {
            self::$merged[$ini] = self::applyLegacy( $ini );
        }

        return $ini;
    }

    /**
     * @return array[] One entry per applied setting: block, setting and the
     *                 ezmcp.ini file(s) the value came from. Empty when nothing
     *                 was taken from an ezmcp.ini file.
     */
    public static function legacyApplied()
    {
        $ini = self::ini();

        return self::$merged[$ini] ?? array();
    }

    /**
     * @return bool [Compatibility] LegacyToolNames: register the ez_* tool
     *              names of 0.2.0 as deprecated aliases of the exp_* tools.
     *              Off unless set to enabled (or true/yes/1).
     */
    public static function legacyToolNames( ?eZINI $ini = null )
    {
        return self::flag( $ini ?? self::ini(), 'Compatibility', 'LegacyToolNames', false );
    }

    /**
     * A boolean setting: true/enabled/yes/1 and false/disabled/no/0, $default
     * when the setting is missing or empty.
     */
    public static function flag( eZINI $ini, $block, $name, $default )
    {
        if ( !$ini->hasVariable( $block, $name ) )
        {
            return (bool)$default;
        }

        $value = strtolower( trim( (string)$ini->variable( $block, $name ) ) );
        if ( in_array( $value, array( 'true', 'enabled', 'yes', '1', 'on' ), true ) )
        {
            return true;
        }
        if ( in_array( $value, array( 'false', 'disabled', 'no', '0', 'off' ), true ) )
        {
            return false;
        }

        return (bool)$default;
    }

    /**
     * A list setting without its empty entries.
     *
     * @return string[]
     */
    public static function listSetting( eZINI $ini, $block, $name )
    {
        if ( !$ini->hasVariable( $block, $name ) )
        {
            return array();
        }

        $value = $ini->variable( $block, $name );

        return array_values( array_filter( array_map( 'trim', (array)$value ), static function ( $v ) {
            return is_string( $v ) && $v !== '';
        } ) );
    }

    /**
     * A scalar setting, $default when missing or empty.
     */
    public static function value( eZINI $ini, $block, $name, $default = '' )
    {
        if ( !$ini->hasVariable( $block, $name ) )
        {
            return $default;
        }

        $value = $ini->variable( $block, $name );

        return ( $value === '' || $value === null || is_array( $value ) ) ? $default : $value;
    }

    private static function enabled( eZINI $ini, $name )
    {
        if ( !$ini->hasVariable( 'Compatibility', $name ) )
        {
            return true;
        }

        return !in_array( strtolower( trim( (string)$ini->variable( 'Compatibility', $name ) ) ),
                          array( 'disabled', 'false', '0', 'no' ), true );
    }

    private static function applyLegacy( eZINI $ini )
    {
        $applied = array();

        if ( !self::enabled( $ini, 'LegacySettings' ) )
        {
            return $applied;
        }

        $legacy       = eZINI::instance( self::LEGACY_FILE );
        $legacyGroups = $legacy->groups();
        if ( !is_array( $legacyGroups ) || $legacyGroups === array() )
        {
            return $applied;
        }

        // groupPlacements() parses the files again and resets the values of
        // the instance it is called on, so it is asked on copies: the shared
        // instances keep their values.
        $legacyPlacements = ( clone $legacy )->groupPlacements();
        $placements       = ( clone $ini )->groupPlacements();

        // [Security] -- allowlist, write gate, write account -- moves over as
        // a whole or not at all. Once any expmcp.ini of its own exists, the
        // installation is being moved over, and a half-renamed setup must not
        // keep an old AllowWrite=true or WriteUserLogin nobody sees in
        // expmcp.ini. The old file then only fills the other blocks.
        $migrating = false;
        foreach ( $placements as $variables )
        {
            foreach ( (array)$variables as $placement )
            {
                foreach ( self::files( $placement ) as $file )
                {
                    if ( !str_starts_with( $file, self::OWN_DEFAULTS ) )
                    {
                        $migrating = true;
                        break 3;
                    }
                }
            }
        }

        foreach ( $legacyGroups as $block => $variables )
        {
            if ( !is_array( $variables ) )
            {
                continue;
            }

            if ( $migrating && $block === 'Security' )
            {
                continue;
            }

            foreach ( $variables as $name => $value )
            {
                $from = array_values( array_filter(
                    self::files( $legacyPlacements[$block][$name] ?? array() ),
                    static function ( $file ) { return !str_starts_with( $file, self::LEGACY_DEFAULTS ); }
                ) );
                if ( $from === array() )
                {
                    continue;
                }

                $own = array_filter(
                    self::files( $placements[$block][$name] ?? array() ),
                    static function ( $file ) { return !str_starts_with( $file, self::OWN_DEFAULTS ); }
                );
                if ( $own !== array() )
                {
                    continue;
                }

                $ini->setVariable( $block, $name, $value );
                $applied[] = array(
                    'block'   => (string)$block,
                    'setting' => (string)$name,
                    'files'   => array_values( array_unique( $from ) ),
                );
            }
        }

        return $applied;
    }

    /**
     * @param string|array $placement A setting's placement as eZINI records
     *                                it: one file, or one per array entry.
     * @return string[] Files relative to the installation root.
     */
    private static function files( $placement )
    {
        $files = array();
        $root  = rtrim( (string)eZSys::rootDir(), '/' );

        foreach ( (array)$placement as $file )
        {
            if ( !is_string( $file ) || $file === '' )
            {
                continue;
            }
            if ( $root !== '' && str_starts_with( $file, $root . '/' ) )
            {
                $file = substr( $file, strlen( $root ) + 1 );
            }
            $files[] = ltrim( preg_replace( '#^\./#', '', $file ), '/' );
        }

        return array_values( array_unique( $files ) );
    }
}
