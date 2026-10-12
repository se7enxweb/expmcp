<?php
/**
 * exp_ini_resolve — resolves an INI setting and reports where it came from.
 *
 * The value alone is rarely the interesting part. Exponential merges settings
 * from the kernel defaults, every active extension, siteaccess directories and
 * settings/override, and the question that actually costs time is *which* layer
 * won. eZINI tracks this internally as "placement"; this tool surfaces it.
 *
 * Placement is read through eZINI::create() rather than eZINI::instance().
 * Calling groupPlacements() on a shared instance replaces its values with
 * placement data, after which ordinary reads on that instance fail with
 * "Undefined group" — an isolated instance avoids poisoning global state.
 *
 * The optional "siteaccess" argument answers a question a single-siteaccess
 * server cannot: how the same setting resolves for a frontend siteaccess
 * versus the matching admin one. It goes
 * through eZSiteAccess::getIni(), which builds the foreign environment on
 * instances carrying their own override directories, so nothing the process
 * shares is touched and a later call under the booted siteaccess sees exactly
 * what it saw before. Verified against a process booted under the foreign
 * siteaccess: the merged result is identical either way.
 */
class expMcpIniResolveTool extends expMcpToolBase
{
    public static function description()
    {
        return 'Resolves an Exponential INI setting for a siteaccess and reports which file each '
             . 'value came from, in load order. Use this instead of reading settings/*.ini by hand: '
             . 'values are merged across kernel defaults, extensions, siteaccess and override '
             . 'directories, and only the merged result reflects what the running system sees. '
             . 'Works for any INI the running system can resolve, including the ones extensions '
             . 'bring along (ezfind.ini, ezfindrag.ini, ...), not just the files under settings/. '
             . 'Omit "setting" to get a whole block, omit "block" to list available blocks. '
             . 'Pass "siteaccess" to resolve for another siteaccess than the one this server runs '
             . 'under, e.g. to compare a frontend siteaccess against its admin counterpart. '
             . 'Settings whose name looks like a secret (…Key, …Secret, …Password, …Pass, …Token, '
             . '…Credentials) report only "[redacted: set, n chars]" or "[redacted: empty]" plus '
             . 'where they are defined; credentials inside URLs are redacted as well.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'file' => array(
                    'type'        => 'string',
                    'description' => 'INI file name, e.g. "site.ini", "override.ini", "ezfind.ini". '
                                   . 'Files provided by an extension resolve as well as those under settings/.',
                ),
                'block' => array(
                    'type'        => 'string',
                    'description' => 'Section name, e.g. "SiteSettings". Omit to list all blocks.',
                ),
                'setting' => array(
                    'type'        => 'string',
                    'description' => 'Setting name within the block. Omit to return the whole block.',
                ),
                'siteaccess' => array(
                    'type'        => 'string',
                    'description' => 'Siteaccess to resolve for. Defaults to the one this server was '
                                   . 'started with. Must be on the expmcp.ini allowlist.',
                ),
            ),
            'required'             => array( 'file' ),
            'additionalProperties' => false,
        );
    }

    /**
     * @return array
     */
    public function run( $file, $block = null, $setting = null, $siteAccess = null )
    {
        $target = ( $siteAccess === null || $siteAccess === '' ) ? $this->siteAccess : (string)$siteAccess;

        return $this->guard( function () use ( $file, $block, $setting, $target ) {
            $unknown = $this->rejectUnknownSiteAccess( $target );
            if ( $unknown !== null )
            {
                return $unknown;
            }

            // Two separate instances, because reading placement rewrites the
            // values on the object it is read from. The placement one must in
            // addition never be an instance anything else reads.
            $placements = $this->isolatedIni( $target, $file )->groupPlacements();

            // Existence is decided by what the merge produced, not by
            // eZINI::exists(). That helper only stats settings/<file> and its
            // .append variants — it consults neither settings/override/ nor any
            // extension's settings/ directory. Every INI an extension brings
            // along (ezfind.ini, ezfindrag.ini, expmcp.ini itself) therefore
            // reported "does not exist" here while resolving perfectly well
            // through the instance below, which is the whole point of this
            // tool. A file that genuinely exists nowhere yields no placements.
            if ( !is_array( $placements ) || $placements === array() )
            {
                return array(
                    'error'    => "INI file '{$file}' resolves to nothing for siteaccess '{$target}'.",
                    'hint'     => 'Check the file name, or whether the extension providing it is listed '
                                . 'in ActiveExtensions[] for this siteaccess.',
                    'searched' => $this->searchedLocations( $file, $target ),
                );
            }

            $values = $this->valuesIni( $target, $file );

            if ( $block === null )
            {
                return array(
                    'file'       => $file,
                    'siteaccess' => $target,
                    'blocks'     => array_keys( $placements ),
                );
            }

            if ( !isset( $placements[$block] ) )
            {
                return array(
                    'file'             => $file,
                    'siteaccess'       => $target,
                    'error'            => "Block '[{$block}]' is not defined in {$file}.",
                    'available_blocks' => array_keys( $placements ),
                );
            }

            if ( $setting === null )
            {
                $entries = array();
                foreach ( array_keys( $placements[$block] ) as $name )
                {
                    $entries[$name] = $this->describeSetting( $values, $placements, $block, $name );
                }

                return array(
                    'file'       => $file,
                    'siteaccess' => $target,
                    'block'      => $block,
                    'settings'   => $entries,
                );
            }

            if ( !isset( $placements[$block][$setting] ) )
            {
                return array(
                    'file'               => $file,
                    'siteaccess'         => $target,
                    'block'              => $block,
                    'error'              => "Setting '{$setting}' is not defined in [{$block}].",
                    'available_settings' => array_keys( $placements[$block] ),
                );
            }

            return array(
                'file'       => $file,
                'siteaccess' => $target,
                'block'      => $block,
                'setting'    => $setting,
            ) + $this->describeSetting( $values, $placements, $block, $setting );
        }, $target );
    }

    /**
     * The allowlist decides what may be asked for, not what exists. A name
     * that is allowed but unknown would otherwise resolve against the plain
     * settings/ layer and look like a real answer, so it is refused by name.
     *
     * @return array|null Error payload, or null when the siteaccess is known.
     */
    private function rejectUnknownSiteAccess( $siteAccess )
    {
        $siteIni = eZINI::instance( 'site.ini' );
        $known   = $siteIni->hasVariable( 'SiteAccessSettings', 'AvailableSiteAccessList' )
            ? (array)$siteIni->variable( 'SiteAccessSettings', 'AvailableSiteAccessList' )
            : array();

        if ( $known === array() || in_array( $siteAccess, $known, true ) )
        {
            return null;
        }

        return array(
            'error'                  => "Siteaccess '{$siteAccess}' is not in [SiteAccessSettings] AvailableSiteAccessList.",
            'available_siteaccesses' => array_values( $known ),
        );
    }

    /**
     * The instance value lookups run against.
     *
     * For the booted siteaccess this is deliberately the shared instance —
     * that is what every other tool reads, so answering from anything else
     * could report a value the rest of the server does not see.
     */
    private function valuesIni( $siteAccess, $file )
    {
        return eZSiteAccess::getIni( $siteAccess, $file );
    }

    /**
     * An instance safe to call groupPlacements() on, which is destructive:
     * it replaces the values on the object with placement records, and every
     * later read of that object fails with "Undefined group".
     *
     * eZSiteAccess::getIni() hands back the *shared* eZINI::instance() when
     * the requested siteaccess is the one the process booted under, so its
     * return value cannot be assumed to be a throwaway. Comparing identities
     * is a stronger check than comparing siteaccess names, because it holds
     * regardless of how the kernel decides to short-circuit.
     */
    private function isolatedIni( $siteAccess, $file )
    {
        $ini = eZSiteAccess::getIni( $siteAccess, $file );

        if ( $ini === eZINI::instance( $file ) )
        {
            return eZINI::create( $file );
        }

        return $ini;
    }

    /**
     * The directories a caller would have to look in to see why a file did not
     * resolve. Reported only on failure, and only as paths — reading them is
     * the caller's business, and the whole point of the tool is that the merged
     * result is not visible in any single one of them.
     *
     * ActiveExtensions[] is read for the *target* siteaccess, not the booted
     * one: which extensions contribute is exactly what can differ between a
     * frontend siteaccess and its admin counterpart, and naming the wrong set
     * would misdirect the search.
     *
     * @return array
     */
    private function searchedLocations( $file, $siteAccess )
    {
        $locations = array(
            'settings/' . $file,
            'settings/siteaccess/' . $siteAccess . '/' . $file,
            'settings/override/' . $file,
        );

        $siteIni = eZSiteAccess::getIni( $siteAccess, 'site.ini' );

        if ( $siteIni->hasVariable( 'ExtensionSettings', 'ActiveExtensions' ) )
        {
            foreach ( $siteIni->variable( 'ExtensionSettings', 'ActiveExtensions' ) as $extension )
            {
                $locations[] = 'extension/' . $extension . '/settings/' . $file;
            }
        }

        // Each entry also matches its .append.php and .append siblings; listing
        // all three per directory would triple the noise without adding an
        // answer.
        return $locations;
    }

    /**
     * Builds the value/provenance pair for one setting.
     *
     * Arrays carry one placement per element, which is what makes it possible
     * to see that e.g. ActiveExtensions[] was appended to by six different
     * extensions. Scalars carry a single file.
     */
    private function describeSetting( eZINI $values, array $placements, $block, $setting )
    {
        $value     = $values->hasVariable( $block, $setting ) ? $values->variable( $block, $setting ) : null;
        $placement = $placements[$block][$setting];

        // A setting whose name looks like a secret (ApiKey, MargeriteSecret,
        // SearchServerUserPass, Password, ...) is reported as set/empty with
        // its length, never with its value (#756). Done here rather than left
        // to the central pass in guard(), because only this method knows which
        // fields are the value and which are provenance: the central pass
        // would mask the file path in defined_in along with the secret, and
        // "which layer sets MargeriteSecret" is exactly what one asks here.
        // There is no parameter to turn this off; whoever needs the value
        // reads the INI on disk.
        $secret = $this->redactor()->isSecretName( $setting );
        if ( $secret )
        {
            $value = $this->redactor()->mask( $value );
        }

        if ( is_array( $placement ) )
        {
            $limit   = $this->clampLimit( null );
            $origins = array();

            foreach ( $placement as $key => $file )
            {
                $origin = array(
                    'element' => $key,
                    'file'    => $this->relativePath( $file ),
                );

                // Placement records every append across every file, while the
                // value array is the merged result — ResetArrays[] and
                // overrides can make the two diverge. Only report a value when
                // the index actually exists, rather than emitting null, which
                // would read as "this element is null".
                if ( is_array( $value ) && array_key_exists( $key, $value ) )
                {
                    $origin['value'] = $value[$key];
                }

                $origins[] = $origin;
            }

            $result = array(
                'value'    => $value,
                'is_array' => true,
                // Named distinctly from the INI file name: the two are merged
                // into one response and a shared key would silently drop this.
                'defined_in_files' => array_values( array_unique( array_map(
                    function ( $f ) { return $this->relativePath( $f ); },
                    array_values( $placement )
                ) ) ),
                'origins' => array_slice( $origins, 0, $limit ),
            );

            if ( count( $origins ) > $limit )
            {
                $result['origins_truncated'] = count( $origins ) - $limit;
            }

            if ( $secret )
            {
                $result['redacted'] = true;
            }

            if ( is_array( $value ) && count( $value ) !== count( $placement ) )
            {
                $result['note'] = sprintf(
                    'The merged value has %d entries but %d placement records exist; element indices '
                    . 'do not correspond one to one. Use defined_in_files for the contributing layers.',
                    count( $value ),
                    count( $placement )
                );
            }

            return $result;
        }

        $result = array(
            'value'      => $value,
            'is_array'   => false,
            'defined_in' => $this->relativePath( $placement ),
        );

        if ( $secret )
        {
            $result['redacted'] = true;
        }

        return $result;
    }
}
