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
    /** A bare INI file name; the first character excludes "." so "..ini" and hidden files do not pass. */
    const FILE_NAME_PATTERN = '^[A-Za-z0-9_-][A-Za-z0-9_.-]*\\.ini$';

    /** Include nesting limit of the replay, as eZINI::INCLUDE_MAX_DEPTH. */
    const INCLUDE_MAX_DEPTH = 16;

    public static function description()
    {
        return 'Resolves an Exponential INI setting for a siteaccess and reports which file each '
             . 'value came from, in load order. Use this instead of reading settings/*.ini by hand: '
             . 'values are merged across kernel defaults, extensions, siteaccess and override '
             . 'directories, and only the merged result reflects what the running system sees. '
             . 'Works for any INI the running system can resolve, including the ones extensions '
             . 'bring along (ezfind.ini, ezfindrag.ini, ...), not just the files under settings/. '
             . 'Omit "setting" to get a whole block, omit "block" to list available blocks. '
             . 'For arrays, "origins" names the file of every element: the value comes from the INI '
             . 'cache, the origins from the files on disk, and a "note" says when the two disagree. '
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
                                   . 'Files provided by an extension resolve as well as those under settings/. '
                                   . 'A bare name only: no directory, no path.',
                    'pattern'     => self::FILE_NAME_PATTERN,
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
            // The kernel joins the name to settings/ and every extension's settings/, so a path in it
            // would read any INI-shaped file outside the installation's settings ("../.git/config").
            if ( !is_string( $file ) || preg_match( '/' . self::FILE_NAME_PATTERN . '/D', $file ) !== 1 )
            {
                return array(
                    'error' => 'The file argument is not an INI file name: give a bare name such as "site.ini", '
                             . 'without a directory.',
                );
            }

            $unknown = $this->rejectUnknownSiteAccess( $target );
            if ( $unknown !== null )
            {
                return $unknown;
            }

            // Two separate instances, because reading placement rewrites the
            // values on the object it is read from. The placement one must in
            // addition never be an instance anything else reads.
            $placementIni = $this->isolatedIni( $target, $file );
            $placements   = $placementIni->groupPlacements();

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

            $values  = $this->valuesIni( $target, $file );
            // Read from disk only when an array setting asks for it: a scalar
            // lookup or a block listing never needs the replay.
            $replayed = null;
            $origins  = function () use ( $placementIni, &$replayed ) {
                return $replayed ??= self::elementOrigins(
                    $this->inputFiles( $placementIni ),
                    method_exists( 'eZINI', 'parseIncludes' )
                );
            };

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
                    $entries[$name] = $this->describeSetting( $values, $placements, $origins, $block, $name );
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
            ) + $this->describeSetting( $values, $placements, $origins, $block, $setting );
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
     * The files the instance reads, in load order.
     *
     * @return string[]
     */
    private function inputFiles( eZINI $ini )
    {
        $inputFiles = array();
        $iniFile    = null;
        $ini->findInputFiles( $inputFiles, $iniFile );

        return is_array( $inputFiles ) ? array_values( $inputFiles ) : array();
    }

    /**
     * For every array setting: the file each element of the merged value
     * comes from, and the file of the last reset.
     *
     * Replays the lines of the files the way eZINI::parseFile() merges them
     * (same line rules, same regular expressions): "Var[]" empties the array,
     * "Var[]=v" appends, "Var[key]=v" sets the key -- where a key that is
     * falsy in PHP ("0") appends, as it does in the kernel -- and "Var=v"
     * replaces the setting with a plain value. With $followIncludes, an
     * "[Include <pattern>]" line reads the matching files (relative to the
     * including file, name order) at that point, as eZINI::parseIncludes()
     * does; kernels without that method read the line as a block header.
     *
     * Kernel-free: it reads files and nothing else. Lines are compared as
     * bytes, without the text codec eZINI applies to a file that declares a
     * charset other than UTF-8; a hash key with non-ASCII characters in such
     * a file therefore does not match the merged key, and the element ends
     * up without a file (counted in the tool's note).
     *
     * @param string[] $files          In load order, as findInputFiles() gives them
     * @param bool     $followIncludes Whether the kernel reads [Include ...] lines
     * @return array block => name => array( 'elements' => key => file, 'reset_in' => file|null )
     */
    public static function elementOrigins( array $files, $followIncludes )
    {
        $state = array();
        $stack = array();

        foreach ( $files as $file )
        {
            if ( is_string( $file ) && is_file( $file ) )
            {
                self::replayFile( $file, (bool)$followIncludes, $state, $stack );
            }
        }

        $result = array();
        foreach ( $state as $block => $settings )
        {
            foreach ( $settings as $name => $entry )
            {
                if ( $entry['elements'] !== null )
                {
                    $result[$block][$name] = $entry;
                }
            }
        }

        return $result;
    }

    private static function replayFile( $file, $followIncludes, array &$state, array &$stack )
    {
        $contents = @file_get_contents( $file );
        if ( $contents === false )
        {
            return;
        }

        $block = '';

        foreach ( explode( "\n", str_replace( "\r", '', $contents ) ) as $line )
        {
            if ( $line == '' || $line[0] == '#' )
            {
                continue;
            }
            if ( preg_match( "/^(.+)##.*/", $line, $regs ) )
            {
                $line = $regs[1];
            }
            if ( trim( $line ) == '' )
            {
                continue;
            }

            if ( $followIncludes && $line[0] === '[' && preg_match( "#^\[Include\s+(\S.*?)\s*\]\s*$#", $line, $include ) )
            {
                self::replayIncludes( $file, $include[1], $state, $stack );
                $block = '';
                continue;
            }

            if ( preg_match( "#^\[(.+)\]\s*$#", $line, $header ) )
            {
                $block = trim( $header[1] );
                continue;
            }

            if ( preg_match( "#^([\w_*@-]+)\[\]$#", $line, $reset ) )
            {
                $state[$block][trim( $reset[1] )] = array( 'elements' => array(), 'reset_in' => $file );
                continue;
            }

            if ( !preg_match( "#^([\w_*@-]+)(\[([^\]]*)\])?=(.*)$#", $line, $assign ) )
            {
                continue;
            }

            $name = trim( $assign[1] );

            if ( !$assign[2] )
            {
                // A plain value: no elements, and no reset that still applies.
                $state[$block][$name] = array( 'elements' => null, 'reset_in' => null );
                continue;
            }

            if ( !isset( $state[$block][$name] ) || $state[$block][$name]['elements'] === null )
            {
                $state[$block][$name] = array( 'elements' => array(), 'reset_in' => null );
            }

            if ( $assign[3] )
            {
                $state[$block][$name]['elements'][$assign[3]] = $file;
            }
            else
            {
                $state[$block][$name]['elements'][] = $file;
            }
        }
    }

    private static function replayIncludes( $file, $pattern, array &$state, array &$stack )
    {
        $dir         = dirname( $file );
        $fullPattern = ( $dir === '.' ? '' : $dir . '/' ) . ltrim( $pattern, '/' );
        $matches     = glob( $fullPattern );
        $matches     = is_array( $matches ) ? array_values( array_filter( $matches, 'is_file' ) ) : array();
        sort( $matches, SORT_STRING );

        if ( $matches === array() )
        {
            return;
        }

        $self   = realpath( $file );
        $pushed = false;
        if ( $self !== false && !in_array( $self, $stack, true ) )
        {
            $stack[] = $self;
            $pushed  = true;
        }

        if ( count( $stack ) <= self::INCLUDE_MAX_DEPTH )
        {
            foreach ( $matches as $includeFile )
            {
                $real = realpath( $includeFile );
                if ( $real !== false && in_array( $real, $stack, true ) )
                {
                    continue;
                }
                self::replayFile( $includeFile, true, $state, $stack );
            }
        }

        if ( $pushed )
        {
            array_pop( $stack );
        }
    }

    /**
     * Builds the value/provenance pair for one setting.
     *
     * Arrays carry one origin per element of the merged value, which is what
     * makes it possible to see that e.g. ActiveExtensions[] was appended to by
     * six different extensions. Scalars carry a single file.
     *
     * @param callable $origins Gives elementOrigins() of the files eZINI reads; called for arrays only
     */
    private function describeSetting( eZINI $values, array $placements, callable $origins, $block, $setting )
    {
        $value     = $values->hasVariable( $block, $setting ) ? $values->variable( $block, $setting ) : null;
        $placement = $placements[$block][$setting];

        // A setting whose name looks like a secret (ApiKey, AppSecret,
        // SearchServerUserPass, Password, ...) is reported as set/empty with
        // its length, never with its value. Done here rather than left
        // to the central pass in guard(), because only this method knows which
        // fields are the value and which are provenance: the central pass
        // would mask the file path in defined_in along with the secret, and
        // "which layer sets AppSecret" is exactly what one asks here.
        // There is no parameter to turn this off; whoever needs the value
        // reads the INI on disk.
        $secret = $this->redactor()->isSecretName( $setting );
        if ( $secret )
        {
            $value = $this->redactor()->mask( $value );
        }

        if ( is_array( $placement ) )
        {
            $limit    = $this->clampLimit( null );
            $replayed = $origins()[$block][$setting] ?? null;
            $elements = $replayed['elements'] ?? array();
            $list     = array();
            $unknown  = 0;

            // One origin per element of the merged value, from the replay of
            // the files (elementOrigins()). The placement records cannot be
            // paired with the elements by index: eZINI records a "Var[]" reset
            // line as one more placement and never drops the records from
            // before a reset, so every record after a reset named the file of
            // an earlier one.
            foreach ( is_array( $value ) ? $value : array() as $key => $element )
            {
                $origin = array( 'element' => $key );

                if ( isset( $elements[$key] ) )
                {
                    $origin['file'] = $this->relativePath( $elements[$key] );
                }
                else
                {
                    // Injected settings, or a file this process could not read:
                    // better no file than a wrong one.
                    $unknown++;
                }

                $origin['value'] = $element;
                $list[] = $origin;
            }

            $result = array(
                'value'    => $value,
                'is_array' => true,
                // Named distinctly from the INI file name: the two are merged
                // into one response and a shared key would silently drop this.
                // Every file that touches the setting, including those whose
                // elements a later reset dropped.
                'defined_in_files' => array_values( array_unique( array_map(
                    function ( $f ) { return $this->relativePath( $f ); },
                    array_values( $placement )
                ) ) ),
                'origins' => array_slice( $list, 0, $limit ),
            );

            if ( isset( $replayed['reset_in'] ) )
            {
                // The last "Var[]" line: whatever earlier files added is gone.
                $result['reset_in'] = $this->relativePath( $replayed['reset_in'] );
            }

            if ( count( $list ) > $limit )
            {
                $result['origins_truncated'] = count( $list ) - $limit;
            }

            if ( $secret )
            {
                $result['redacted'] = true;
            }

            // The value comes from the INI cache, the origins from the files
            // as they are on disk now. Different keys mean the two disagree:
            // a file changed after the cache was written, or a value was
            // injected at runtime.
            $replayedKeys = array_keys( $elements );
            $mergedKeys   = is_array( $value ) ? array_keys( $value ) : array();
            if ( $replayedKeys !== $mergedKeys )
            {
                $result['note'] = sprintf(
                    'The files on disk give %d elements, the merged value has %d%s; %d of them could not be '
                    . 'traced to a file and carry no "file". The value comes from the INI cache, the origins '
                    . 'from the files as they are now: a settings file changed since the cache was written '
                    . '(clear the INI cache), a setting is injected at runtime, or a file is not readable by '
                    . 'this process. Use defined_in_files for the contributing layers.',
                    count( $replayedKeys ),
                    count( $mergedKeys ),
                    $replayedKeys !== array() && count( $replayedKeys ) === count( $mergedKeys ) ? ' with other keys or in another order' : '',
                    $unknown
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
