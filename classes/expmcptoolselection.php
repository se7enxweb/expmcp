<?php
/**
 * Which tools a server registers: a profile, plus or minus single tools.
 *
 * Some AI clients cap the number of tools they accept (around 40), and a
 * client that is shown several hundred tools picks worse among them. So a
 * server does not register everything it could; it registers a profile:
 *
 *   [Tools] Profile=core                  the profile, unless --profile=<name>
 *                                         was given to the server
 *   [ToolProfile_<name>] Tools[]          tool names in the profile
 *   [ToolProfile_<name>] Patterns[]       shell patterns (exp_svc_node_*)
 *   [Tools] Enabled[]                     names or patterns added to any profile
 *   [Tools] Disabled[]                    names or patterns removed; wins over
 *                                         the profile and over Enabled[]
 *
 * A tool still has to exist to be registered: write tools only behind the
 * write gate, generated service tools only with [Services] Enabled. The
 * selection only ever narrows what the other gates allow.
 *
 * Every decision carries its reason, for the admin tools view,
 * ext:expmcp:tools and exp_system_info.
 */
class expMcpToolSelection
{
    /** The tools of 0.2.0, the only ones with a legacy ez_* alias. */
    const ORIGINAL_TOOLS = array(
        'exp_system_info', 'exp_ini_resolve', 'exp_template_resolve', 'exp_class_list', 'exp_class_describe',
        'exp_content_query', 'exp_content_get', 'exp_fetch', 'exp_solr_query', 'exp_log_tail', 'exp_role_describe',
        'exp_trash', 'exp_user_get', 'exp_content_write', 'exp_cache_clear', 'exp_autoload_regen', 'exp_class_write',
        'exp_user_write',
    );

    const DEFAULT_PROFILE = 'core';

    /**
     * The 0.2.0 name of a tool (exp_trash -> ez_trash). Only the tools of
     * ORIGINAL_TOOLS had one; exp_trash_write and the other tools added
     * since never had another name.
     *
     * @return string|null
     */
    public static function legacyName( $name )
    {
        $name = (string)$name;

        return in_array( $name, self::ORIGINAL_TOOLS, true ) ? 'ez_' . substr( $name, strlen( 'exp_' ) ) : null;
    }

    /**
     * The current name of an old ez_* name, or null when it never was one.
     *
     * @return string|null
     */
    public static function currentName( $legacyName )
    {
        $legacyName = (string)$legacyName;
        if ( !str_starts_with( $legacyName, 'ez_' ) )
        {
            return null;
        }
        $current = 'exp_' . substr( $legacyName, strlen( 'ez_' ) );

        return in_array( $current, self::ORIGINAL_TOOLS, true ) ? $current : null;
    }

    /** @var eZINI */
    private $ini;

    /** @var string */
    private $profile;

    /** @var string option | ini | default */
    private $source;

    /** @var array|null name => array( description, tools, patterns ) */
    private $profiles = null;

    public function __construct( eZINI $ini, ?string $profileOverride = null )
    {
        $this->ini = $ini;

        if ( $profileOverride !== null && trim( $profileOverride ) !== '' )
        {
            $this->profile = trim( $profileOverride );
            $this->source  = 'option';
        }
        else
        {
            $configured    = trim( (string)expMcpSettings::value( $ini, 'Tools', 'Profile', '' ) );
            $this->profile = $configured !== '' ? $configured : self::DEFAULT_PROFILE;
            $this->source  = $configured !== '' ? 'ini' : 'default';
        }
    }

    public function profile()
    {
        return $this->profile;
    }

    /**
     * @return string option (--profile), ini ([Tools] Profile) or default.
     */
    public function source()
    {
        return $this->source;
    }

    /**
     * @return array name => array( name, description, tools, patterns ), from
     *               the [ToolProfile_<name>] blocks.
     */
    public function profiles()
    {
        if ( $this->profiles !== null )
        {
            return $this->profiles;
        }

        $this->profiles = array();
        foreach ( array_keys( (array)$this->ini->groups() ) as $group )
        {
            if ( !str_starts_with( (string)$group, 'ToolProfile_' ) )
            {
                continue;
            }
            $name = substr( (string)$group, strlen( 'ToolProfile_' ) );
            if ( $name === '' )
            {
                continue;
            }
            $this->profiles[$name] = array(
                'name'        => $name,
                'description' => (string)expMcpSettings::value( $this->ini, $group, 'Description', '' ),
                'tools'       => expMcpSettings::listSetting( $this->ini, $group, 'Tools' ),
                'patterns'    => expMcpSettings::listSetting( $this->ini, $group, 'Patterns' ),
            );
        }
        ksort( $this->profiles );

        return $this->profiles;
    }

    /**
     * @return string '' when the profile exists, else why not.
     */
    public function error()
    {
        if ( isset( $this->profiles()[$this->profile] ) )
        {
            return '';
        }

        return sprintf(
            "There is no tool profile '%s' (%s). Known: %s. Profiles are the [ToolProfile_<name>] blocks of expmcp.ini.",
            $this->profile,
            $this->source === 'option' ? '--profile' : '[Tools] Profile',
            implode( ', ', array_keys( $this->profiles() ) )
        );
    }

    /**
     * @throws RuntimeException for an unknown profile: a server that would
     *                          silently register nothing helps nobody.
     */
    public function assertValid()
    {
        $error = $this->error();
        if ( $error !== '' )
        {
            throw new RuntimeException( $error );
        }
    }

    public function enabledList()
    {
        return expMcpSettings::listSetting( $this->ini, 'Tools', 'Enabled' );
    }

    public function disabledList()
    {
        return expMcpSettings::listSetting( $this->ini, 'Tools', 'Disabled' );
    }

    /**
     * @return array active (bool), reason (string)
     */
    public function decide( $name )
    {
        $name = (string)$name;

        $disabled = self::matchAny( $name, $this->disabledList() );
        if ( $disabled !== null )
        {
            return array( 'active' => false, 'reason' => "[Tools] Disabled[]={$disabled}" );
        }

        $profile = $this->profiles()[$this->profile] ?? null;
        if ( $profile !== null )
        {
            if ( in_array( $name, $profile['tools'], true ) )
            {
                return array( 'active' => true, 'reason' => "profile {$this->profile}" );
            }
            $pattern = self::matchAny( $name, $profile['patterns'] );
            if ( $pattern !== null )
            {
                return array( 'active' => true, 'reason' => "profile {$this->profile} ({$pattern})" );
            }
        }

        $enabled = self::matchAny( $name, $this->enabledList() );
        if ( $enabled !== null )
        {
            return array( 'active' => true, 'reason' => "[Tools] Enabled[]={$enabled}" );
        }

        return array( 'active' => false, 'reason' => "not in profile {$this->profile}" );
    }

    public function isActive( $name )
    {
        return $this->decide( $name )['active'];
    }

    /**
     * @return string|null The first entry of $list that names or matches $name.
     */
    public static function matchAny( $name, array $list )
    {
        foreach ( $list as $entry )
        {
            if ( $entry === $name || ( strpbrk( $entry, '*?[' ) !== false && fnmatch( $entry, $name ) ) )
            {
                return $entry;
            }
        }

        return null;
    }

    /**
     * For exp_system_info and the status report.
     */
    public function summary()
    {
        return array(
            'profile'  => $this->profile,
            'source'   => $this->source,
            'profiles' => array_keys( $this->profiles() ),
            'enabled'  => $this->enabledList(),
            'disabled' => $this->disabledList(),
        );
    }
}
