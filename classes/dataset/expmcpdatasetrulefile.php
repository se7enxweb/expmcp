<?php
/**
 * The rule file of a dataset export: what to export, how much, and what
 * stays readable.
 *
 * The file is an ordinary eZ INI file (PHP comment wrapper, "Key[]" and
 * "Key[name]" arrays, "#" comments) and may live anywhere, not only below
 * settings/. It is parsed here without the kernel, so the same class serves
 * the export, the inspection and the unit tests.
 *
 * Validation is strict on purpose: an unknown section or key is an error,
 * never a warning. A misspelled "Keep[...]" or "ExcludeClass[]" would
 * otherwise export more than the author meant to, and nobody would notice.
 *
 * Values are normalised to their types (see values()). The checksum is the
 * sha256 of the raw file, so a package can name the exact rules it was made
 * with. The checksum is public (manifest, report, audit) and is therefore
 * never used as a key: the pseudonyms of a run are keyed with a per-run
 * secret unless `[Dataset] Seed` asks for reproducible output.
 *
 * Defaults that decide what leaves the server lean to the safe side:
 * `UrlAliases` and `Wildcards` are off, `MaxBytes` is 500M, `ShiftDates` is
 * a random per-run offset, `MaxImagePixels` is 4 megapixels and a copied
 * table needs a unique key and stops at `MaxRows` (10000).
 */
class expMcpDatasetRuleFile
{
    const MODES = array( 'preserve', 'remap' );

    const STRATEGIES = array( 'newest', 'oldest', 'random' );

    const TABLE_MODES = array( 'copy', 'empty', 'synthetic' );

    const ID_KINDS = array( 'object', 'node', 'user', 'class', 'section', 'role' );

    const REPLACE_RULES = array( 'keep', 'empty', 'null', 'email', 'name', 'words', 'hash' );

    /**
     * The datatypes `[Anonymize] KeepTypes[]` may name: the ones
     * expMcpDatasetKeepHandler handles. Anything else is a typo or a
     * datatype with its own handler, and an error.
     */
    const KEEP_TYPES = array(
        'ezboolean', 'ezselection', 'ezcountry', 'ezdate', 'ezdatetime', 'eztime',
        'ezinteger', 'ezfloat', 'ezprice', 'ezisbn', 'ezidentifier',
    );

    /** Default `[Dataset] MaxBytes`: 500 MiB. `MaxBytes=0` switches the limit off. */
    const DEFAULT_MAX_BYTES = 524288000;

    /** Default `[Anonymize] MaxImagePixels`: 4 megapixels. */
    const DEFAULT_MAX_IMAGE_PIXELS = 4000000;

    /** Default `[Table_<name>] MaxRows` of a copied table. */
    const DEFAULT_MAX_ROWS = 10000;

    /** Largest random date shift in days, either way (`ShiftDates=random`). */
    const RANDOM_SHIFT_DAYS = 365;

    /**
     * Section => key => kind. Kinds: s string, i int, b bool, l list (Key[]),
     * m map (Key[name]). Table_<name> sections use TABLE_SCHEMA.
     */
    const SCHEMA = array(
        'Dataset' => array(
            'Name' => 's', 'Languages' => 'l', 'Mode' => 's', 'Seed' => 's', 'MaxObjects' => 'i',
            'MaxBytes' => 's', 'IncludeAllClasses' => 'b', 'ShiftDates' => 's', 'OwnerPlaceholder' => 's',
        ),
        'Seeds' => array(
            'IniKey' => 'l', 'SiteAccessList' => 'l', 'OverrideMatches' => 'b', 'NodeID' => 'l', 'ObjectID' => 'l',
        ),
        'Samples' => array(
            'SamplesPerClass' => 'm', 'Strategy' => 's', 'SampleSubtree' => 'm', 'ChildrenPerContainer' => 'i',
            'ExcludeClass' => 'l', 'ExcludeSubtree' => 'l', 'ExcludeSection' => 'l', 'RelationDepth' => 'i',
        ),
        'Anonymize' => array(
            'Keep' => 'm', 'KeepTypes' => 'l', 'KeepLinkDomain' => 'l', 'DenyList' => 's',
            'DatatypeHandler' => 'm', 'MaxPdfPages' => 'i', 'UrlAliases' => 'b', 'Wildcards' => 'b',
            'MaxImagePixels' => 'i', 'LeakAllow' => 'l', 'LeakAllowLocation' => 'l', 'LeakAllowEmailDomain' => 'l',
            'AllowReproducibleHash' => 'b',
        ),
        'Import' => array(
            'DisableWorkflows' => 'b', 'RunEditHandlers' => 'b', 'PostImportTruncate' => 'l', 'TestUser' => 'l',
            'AllowFullAccessRoles' => 'b',
        ),
    );

    const TABLE_SCHEMA = array(
        'Mode' => 's', 'Column' => 'l', 'Replace' => 'm', 'IdColumn' => 'm', 'Row' => 'l', 'Key' => 'l', 'MaxRows' => 'i',
    );

    /** @var string */
    private $raw;

    /** @var string */
    private $source;

    /** @var string[] */
    private $errors = array();

    /** @var array */
    private $values = array();

    private function __construct( $raw, $source )
    {
        $this->raw    = (string)$raw;
        $this->source = (string)$source;
    }

    /**
     * @param string $path absolute path or a path relative to the working directory
     * @throws RuntimeException when the file cannot be read; INI errors are
     *         not thrown but collected, see errors()
     */
    public static function fromFile( $path )
    {
        $path = (string)$path;
        if ( $path === '' || !is_file( $path ) || !is_readable( $path ) )
        {
            throw new RuntimeException( "The rule file '{$path}' does not exist or is not readable." );
        }
        $raw = file_get_contents( $path );
        if ( $raw === false )
        {
            throw new RuntimeException( "The rule file '{$path}' could not be read." );
        }

        return self::fromString( $raw, $path );
    }

    public static function fromString( $raw, $source = '' )
    {
        $file = new self( $raw, $source );
        $file->load();

        return $file;
    }

    /** @return string[] one message per problem, each with its line number */
    public function errors()
    {
        return $this->errors;
    }

    public function isValid()
    {
        return $this->errors === array();
    }

    /**
     * @throws RuntimeException listing every problem when the file is invalid
     */
    public function assertValid()
    {
        if ( $this->errors !== array() )
        {
            throw new RuntimeException(
                'The rule file ' . ( $this->source !== '' ? "'" . basename( $this->source ) . "' " : '' )
                . 'is invalid: ' . implode( '; ', $this->errors )
            );
        }
    }

    /** sha256 of the raw file, hex. */
    public function checksum()
    {
        return hash( 'sha256', $this->raw );
    }

    public function source()
    {
        return $this->source;
    }

    /** The dataset name, or the file's base name without extensions when none is set. */
    public function name()
    {
        $name = (string)$this->values['dataset']['name'];
        if ( $name !== '' )
        {
            return $name;
        }

        return $this->source !== '' ? preg_replace( '/\..*$/', '', basename( $this->source ) ) : '';
    }

    /**
     * The normalised rules: dataset, seeds, samples, anonymize, import, and
     * tables (name => block). Always complete, defaults included.
     *
     * @return array
     */
    public function values()
    {
        return $this->values;
    }

    /** @return array one of dataset, seeds, samples, anonymize, import */
    public function section( $name )
    {
        return isset( $this->values[$name] ) && $name !== 'tables' ? $this->values[$name] : array();
    }

    /** @return array table name => normalised block */
    public function tables()
    {
        return $this->values['tables'];
    }

    // ----- typed value parsers, public so the tools can reuse them -----

    /**
     * "200M", "1.5G", "512K", "1048576" to bytes. Empty means no limit (null).
     *
     * @return int|null
     * @throws InvalidArgumentException
     */
    public static function parseBytes( $value )
    {
        $value = trim( (string)$value );
        if ( $value === '' )
        {
            return null;
        }
        if ( !preg_match( '/^(\d+(?:\.\d+)?)\s*([KMGT]?)B?$/i', $value, $m ) )
        {
            throw new InvalidArgumentException( "'{$value}' is not a size (examples: 200M, 1G, 4096)" );
        }
        $power = array( '' => 0, 'K' => 1, 'M' => 2, 'G' => 3, 'T' => 4 );

        return (int)round( (float)$m[1] * pow( 1024, $power[strtoupper( $m[2] )] ) );
    }

    /**
     * "newest", "oldest", "random" or "random(4711)".
     *
     * @return array array( 'type' => string, 'seed' => int|null )
     * @throws InvalidArgumentException
     */
    public static function parseStrategy( $value )
    {
        $value = trim( (string)$value );
        if ( $value === '' )
        {
            return array( 'type' => 'newest', 'seed' => null );
        }
        if ( preg_match( '/^random\(\s*(-?\d+)\s*\)$/', $value, $m ) )
        {
            return array( 'type' => 'random', 'seed' => (int)$m[1] );
        }
        if ( !in_array( $value, self::STRATEGIES, true ) )
        {
            throw new InvalidArgumentException( "'{$value}' is not a strategy (newest, oldest, random, random(<seed>))" );
        }

        return array( 'type' => $value, 'seed' => null );
    }

    /**
     * "always", "seeds-only" or "node:1,2".
     *
     * @return array array( 'mode' => 'always'|'seeds-only'|'nodes', 'nodes' => int[] )
     * @throws InvalidArgumentException
     */
    public static function parseKeep( $value )
    {
        $value = trim( (string)$value );
        if ( $value === 'always' || $value === 'seeds-only' )
        {
            return array( 'mode' => $value, 'nodes' => array() );
        }
        if ( preg_match( '/^node:\s*(\d+(?:\s*,\s*\d+)*)$/', $value, $m ) )
        {
            $nodes = array_values( array_unique( array_map( 'intval', preg_split( '/\s*,\s*/', $m[1] ) ) ) );

            return array( 'mode' => 'nodes', 'nodes' => $nodes );
        }

        throw new InvalidArgumentException( "'{$value}' is not a Keep value (always, seeds-only, node:<id>[,<id>...])" );
    }

    /**
     * "0d", "30d", "-2w", "6m" (months of 30 days) to a number of days;
     * "random" (a random offset of up to RANDOM_SHIFT_DAYS either way, the
     * same for the whole run) is returned as the string "random". Empty is
     * "random", the default; "0" and "0d" switch the shift off.
     *
     * @return int|string
     * @throws InvalidArgumentException
     */
    public static function parseShift( $value )
    {
        $value = trim( (string)$value );
        if ( $value === '' || strtolower( $value ) === 'random' )
        {
            return 'random';
        }
        if ( $value === '0' )
        {
            return 0;
        }
        if ( !preg_match( '/^([+-]?\d+)\s*([dwm])$/', $value, $m ) )
        {
            throw new InvalidArgumentException( "'{$value}' is not a date shift (examples: random, 0d, 30d, -2w, 6m)" );
        }
        $factor = array( 'd' => 1, 'w' => 7, 'm' => 30 );

        return (int)$m[1] * $factor[$m[2]];
    }

    /**
     * A Replace rule: keep, empty, null, const:<v>, email, name, words,
     * int-range:a-b, hash.
     *
     * @return array array( 'rule' => string, 'arg' => mixed )
     * @throws InvalidArgumentException
     */
    public static function parseReplace( $value )
    {
        $value = trim( (string)$value );
        if ( in_array( $value, self::REPLACE_RULES, true ) )
        {
            return array( 'rule' => $value, 'arg' => null );
        }
        if ( strncmp( $value, 'const:', 6 ) === 0 )
        {
            return array( 'rule' => 'const', 'arg' => substr( $value, 6 ) );
        }
        if ( preg_match( '/^int-range:(-?\d+)-(-?\d+)$/', $value, $m ) && (int)$m[1] <= (int)$m[2] )
        {
            return array( 'rule' => 'int-range', 'arg' => array( (int)$m[1], (int)$m[2] ) );
        }

        throw new InvalidArgumentException(
            "'{$value}' is not a Replace rule (keep, empty, null, const:<v>, email, name, words, int-range:a-b, hash)"
        );
    }

    // ----- parsing -----

    private function load()
    {
        $raw = $this->raw;
        if ( strpos( $raw, "\xEF\xBB\xBF" ) === 0 )
        {
            $raw = substr( $raw, 3 );
        }
        // The PHP wrapper that keeps INI files from being served.
        $raw = preg_replace( '/^\s*<\?php\s*\/\*\s*#\?ini[^\n]*\n/', '', $raw, 1 );
        $raw = preg_replace( '/\n\s*\*\/\s*\?>\s*$/', "\n", $raw, 1 );

        $groups = $this->parseIni( $raw );
        $this->values = $this->defaults();
        foreach ( $groups as $section => $entry )
        {
            $this->applySection( $section, $entry['line'], $entry['keys'] );
        }
        $this->crossCheck();
    }

    /**
     * Line-based reader with eZINI semantics: "Key=Value", "Key[]=Value",
     * "Key[name]=Value", "Key[]" (resets the array), "#" and ";" comments.
     * A scalar key set twice keeps the last value.
     *
     * @return array section => array( 'line' => int, 'keys' => array( name => array( 'line' => int, 'kind' => 's'|'l'|'m', 'value' => mixed ) ) )
     */
    private function parseIni( $text )
    {
        $groups  = array();
        $current = null;
        $lines   = preg_split( '/\r\n|\n|\r/', $text );
        foreach ( $lines as $index => $line )
        {
            $no   = $index + 1;
            $line = trim( $line );
            if ( $line === '' || $line[0] === '#' || $line[0] === ';' )
            {
                continue;
            }
            if ( $line[0] === '[' )
            {
                if ( !preg_match( '/^\[([^\]]+)\]$/', $line, $m ) )
                {
                    $this->errors[] = "line {$no}: malformed section header";
                    $current = null;
                    continue;
                }
                $current = $m[1];
                if ( !isset( $groups[$current] ) )
                {
                    $groups[$current] = array( 'line' => $no, 'keys' => array() );
                }
                continue;
            }
            if ( $current === null )
            {
                $this->errors[] = "line {$no}: setting outside of a section";
                continue;
            }
            if ( !preg_match( '/^([A-Za-z0-9_]+)(?:\[([^\]]*)\])?\s*(?:=(.*))?$/', $line, $m ) )
            {
                $this->errors[] = "line {$no}: cannot read '" . substr( $line, 0, 40 ) . "'";
                continue;
            }
            $name    = $m[1];
            $hasIdx  = (bool)preg_match( '/^[A-Za-z0-9_]+\[/', $line );
            $index2  = $m[2] ?? '';
            $hasEq   = array_key_exists( 3, $m );
            $value   = $hasEq ? trim( $m[3] ) : '';
            $keys    = &$groups[$current]['keys'];
            if ( !$hasIdx )
            {
                if ( !$hasEq )
                {
                    $this->errors[] = "line {$no}: '{$name}' has no value";
                    continue;
                }
                $keys[$name] = array( 'line' => $no, 'kind' => 's', 'value' => $value );
            }
            elseif ( $index2 === '' )
            {
                if ( !isset( $keys[$name] ) || $keys[$name]['kind'] !== 'l' )
                {
                    $keys[$name] = array( 'line' => $no, 'kind' => 'l', 'value' => array() );
                }
                if ( $hasEq )
                {
                    $keys[$name]['value'][] = $value;
                }
                else
                {
                    $keys[$name]['value'] = array();
                }
            }
            else
            {
                if ( !isset( $keys[$name] ) || $keys[$name]['kind'] !== 'm' )
                {
                    $keys[$name] = array( 'line' => $no, 'kind' => 'm', 'value' => array() );
                }
                $keys[$name]['value'][$index2] = $value;
            }
            unset( $keys );
        }

        return $groups;
    }

    private function defaults()
    {
        return array(
            'dataset' => array(
                'name' => '', 'languages' => array(), 'mode' => 'preserve', 'seed' => '', 'max_objects' => null,
                'max_bytes' => self::DEFAULT_MAX_BYTES, 'include_all_classes' => false, 'shift_dates' => 'random',
                'owner_placeholder' => 'target-admin',
            ),
            'seeds' => array(
                'ini_key' => array(), 'site_access_list' => array(), 'override_matches' => true,
                'node_id' => array(), 'object_id' => array(),
            ),
            'samples' => array(
                'samples_per_class' => array(), 'strategy' => array( 'type' => 'newest', 'seed' => null ),
                'sample_subtree' => array(), 'children_per_container' => null, 'exclude_class' => array(),
                'exclude_subtree' => array(), 'exclude_section' => array(), 'relation_depth' => 1,
            ),
            'anonymize' => array(
                'keep' => array(), 'keep_types' => array(), 'keep_link_domain' => array(), 'deny_list' => '',
                'datatype_handler' => array(), 'max_pdf_pages' => 20, 'url_aliases' => false, 'wildcards' => false,
                'max_image_pixels' => self::DEFAULT_MAX_IMAGE_PIXELS, 'leak_allow' => array(), 'leak_allow_location' => array(),
                'leak_allow_email_domain' => array(), 'allow_reproducible_hash' => false,
            ),
            'import' => array(
                'disable_workflows' => true, 'run_edit_handlers' => false, 'post_import_truncate' => array(),
                'test_user' => array(), 'allow_full_access_roles' => false,
            ),
            'tables' => array(),
        );
    }

    private function applySection( $section, $line, array $keys )
    {
        if ( preg_match( '/^Table_([A-Za-z][A-Za-z0-9_]*)$/', $section, $m ) )
        {
            $table = $this->parseTable( $m[1], $keys );
            if ( $table !== null )
            {
                $this->values['tables'][$m[1]] = $table;
            }

            return;
        }
        if ( !isset( self::SCHEMA[$section] ) )
        {
            $this->errors[] = "line {$line}: unknown section [{$section}]";

            return;
        }
        foreach ( $keys as $name => $entry )
        {
            if ( !isset( self::SCHEMA[$section][$name] ) )
            {
                $this->errors[] = "line {$entry['line']}: unknown key {$name} in [{$section}]";
                continue;
            }
            if ( !$this->kindMatches( self::SCHEMA[$section][$name], $entry['kind'] ) )
            {
                $this->errors[] = "line {$entry['line']}: {$name} in [{$section}] must be written as "
                    . $this->kindExample( $name, self::SCHEMA[$section][$name] );
                continue;
            }
            try
            {
                $this->setValue( $section, $name, $entry['value'] );
            }
            catch ( InvalidArgumentException $e )
            {
                $this->errors[] = "line {$entry['line']}: {$name} in [{$section}]: " . $e->getMessage();
            }
        }
    }

    private function kindMatches( $declared, $actual )
    {
        return ( $declared === 'l' && $actual === 'l' ) || ( $declared === 'm' && $actual === 'm' )
            || ( in_array( $declared, array( 's', 'i', 'b' ), true ) && $actual === 's' );
    }

    private function kindExample( $name, $declared )
    {
        return $declared === 'l' ? "{$name}[]=..." : ( $declared === 'm' ? "{$name}[key]=..." : "{$name}=..." );
    }

    /**
     * @throws InvalidArgumentException
     */
    private function setValue( $section, $name, $value )
    {
        // "NodeID" -> node_id, "IniKey" -> ini_key
        $key = strtolower( preg_replace( '/(?<!^)([A-Z])/', '_$1', preg_replace( '/ID$/', 'Id', $name ) ) );
        $target = strtolower( $section );
        $out    = &$this->values[$target];

        switch ( $section . '.' . $name )
        {
            case 'Dataset.Mode':
                if ( !in_array( $value, self::MODES, true ) )
                {
                    throw new InvalidArgumentException( "'{$value}' is not a mode (preserve, remap)" );
                }
                $out['mode'] = $value;
                break;
            case 'Dataset.Languages':
                $out['languages'] = $this->localeList( $value );
                break;
            case 'Dataset.MaxBytes':
                // Empty keeps the default; 0 switches the limit off.
                $bytes = self::parseBytes( $value );
                $out['max_bytes'] = $bytes === null ? self::DEFAULT_MAX_BYTES : ( $bytes === 0 ? null : $bytes );
                break;
            case 'Dataset.ShiftDates':
                $out['shift_dates'] = self::parseShift( $value );
                break;
            case 'Dataset.OwnerPlaceholder':
                if ( !preg_match( '/^[A-Za-z0-9_.@-]+$/', $value ) )
                {
                    throw new InvalidArgumentException( 'must be target-admin or a login' );
                }
                $out['owner_placeholder'] = $value;
                break;
            case 'Seeds.IniKey':
                $out['ini_key'] = $this->iniKeyList( $value );
                break;
            case 'Seeds.SiteAccessList':
                $out['site_access_list'] = $this->patternList( $value, '/^[A-Za-z0-9_-]+$/', 'a siteaccess name' );
                break;
            case 'Seeds.NodeID':
            case 'Seeds.ObjectID':
                $out[$key] = $this->intList( $value, 1 );
                break;
            case 'Samples.SamplesPerClass':
                $out['samples_per_class'] = $this->classIntMap( $value, 0, true );
                break;
            case 'Samples.Strategy':
                $out['strategy'] = self::parseStrategy( $value );
                break;
            case 'Samples.SampleSubtree':
                $out['sample_subtree'] = $this->classIntMap( $value, 1, false );
                break;
            case 'Samples.ChildrenPerContainer':
                $out['children_per_container'] = $this->intValue( $value, 0, true );
                break;
            case 'Samples.ExcludeClass':
                $out['exclude_class'] = $this->patternList( $value, '/^[a-z0-9_]+$/', 'a class identifier' );
                break;
            case 'Samples.ExcludeSubtree':
                $out['exclude_subtree'] = $this->intList( $value, 1 );
                break;
            case 'Samples.ExcludeSection':
                $out['exclude_section'] = $this->patternList( $value, '/^[A-Za-z0-9_]+$/', 'a section id or identifier' );
                break;
            case 'Samples.RelationDepth':
                $out['relation_depth'] = $this->intValue( $value, 0, false );
                break;
            case 'Anonymize.Keep':
                $out['keep'] = $this->keepMap( $value );
                break;
            case 'Anonymize.KeepTypes':
                $out['keep_types'] = $this->patternList( $value, '/^[a-z0-9_]+$/', 'a datatype string' );
                foreach ( $out['keep_types'] as $type )
                {
                    if ( !in_array( $type, self::KEEP_TYPES, true ) )
                    {
                        throw new InvalidArgumentException( "'{$type}' is not a datatype KeepTypes[] can keep (" . implode( ', ', self::KEEP_TYPES ) . ')' );
                    }
                }
                break;
            case 'Anonymize.KeepLinkDomain':
                $out['keep_link_domain'] = $this->patternList(
                    array_map( 'strtolower', $value ), '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', 'a domain name'
                );
                break;
            case 'Anonymize.DatatypeHandler':
                foreach ( $value as $datatype => $handler )
                {
                    if ( !preg_match( '/^[a-z0-9_]+$/', $datatype ) || !preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $handler ) )
                    {
                        throw new InvalidArgumentException( "DatatypeHandler[{$datatype}] needs a datatype string and a class name" );
                    }
                    $out['datatype_handler'][$datatype] = $handler;
                }
                break;
            case 'Anonymize.MaxPdfPages':
                $out['max_pdf_pages'] = max( 1, $this->intValue( $value, 1, false ) );
                break;
            case 'Anonymize.UrlAliases':
                $out['url_aliases'] = $this->boolValue( $value );
                break;
            case 'Anonymize.Wildcards':
                $out['wildcards'] = $this->boolValue( $value );
                break;
            case 'Anonymize.MaxImagePixels':
                $out['max_image_pixels'] = $this->intValue( $value, 1, false );
                break;
            case 'Anonymize.LeakAllow':
                $out['leak_allow'] = $this->leakAllowList( $value );
                break;
            case 'Anonymize.LeakAllowLocation':
                $out['leak_allow_location'] = $this->patternList( $value, '/^[A-Za-z0-9_.\/#\[\]-]{3,160}$/', 'a package location such as tables/name.json' );
                break;
            case 'Anonymize.LeakAllowEmailDomain':
                $out['leak_allow_email_domain'] = $this->patternList(
                    array_map( 'strtolower', $value ), '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', 'a domain name with a dot'
                );
                break;
            case 'Anonymize.AllowReproducibleHash':
                $out['allow_reproducible_hash'] = $this->boolValue( $value );
                break;
            case 'Import.PostImportTruncate':
                $out['post_import_truncate'] = $this->patternList( $value, '/^[a-z][a-z0-9_]*$/', 'a table name' );
                break;
            case 'Import.TestUser':
                $out['test_user'] = $this->testUsers( $value );
                break;
            case 'Dataset.IncludeAllClasses':
            case 'Seeds.OverrideMatches':
            case 'Import.DisableWorkflows':
            case 'Import.RunEditHandlers':
            case 'Import.AllowFullAccessRoles':
                $out[$key] = $this->boolValue( $value );
                break;
            case 'Dataset.MaxObjects':
                $out['max_objects'] = $this->intValue( $value, 1, true );
                break;
            case 'Dataset.Name':
            case 'Dataset.Seed':
            case 'Anonymize.DenyList':
                $out[$key] = $value;
                break;
            default:
                throw new LogicException( "no handler for {$section}.{$name}" );
        }
        unset( $out );
    }

    private function parseTable( $table, array $keys )
    {
        $out = array(
            'mode' => 'copy', 'columns' => array(), 'replace' => array(), 'id_column' => array(), 'rows' => array(),
            'key' => array(), 'max_rows' => self::DEFAULT_MAX_ROWS,
        );
        $ok = true;
        foreach ( $keys as $name => $entry )
        {
            if ( !isset( self::TABLE_SCHEMA[$name] ) )
            {
                $this->errors[] = "line {$entry['line']}: unknown key {$name} in [Table_{$table}]";
                $ok = false;
                continue;
            }
            if ( !$this->kindMatches( self::TABLE_SCHEMA[$name], $entry['kind'] ) )
            {
                $this->errors[] = "line {$entry['line']}: {$name} in [Table_{$table}] must be written as "
                    . $this->kindExample( $name, self::TABLE_SCHEMA[$name] );
                $ok = false;
                continue;
            }
            $value = $entry['value'];
            try
            {
                switch ( $name )
                {
                    case 'Mode':
                        if ( !in_array( $value, self::TABLE_MODES, true ) )
                        {
                            throw new InvalidArgumentException( "'{$value}' is not a table mode (copy, empty, synthetic)" );
                        }
                        $out['mode'] = $value;
                        break;
                    case 'Column':
                        $out['columns'] = $this->patternList( $value, '/^[A-Za-z][A-Za-z0-9_]*$/', 'a column name' );
                        break;
                    case 'Replace':
                        foreach ( $value as $column => $rule )
                        {
                            $this->assertColumn( $column );
                            $out['replace'][$column] = self::parseReplace( $rule );
                        }
                        break;
                    case 'IdColumn':
                        foreach ( $value as $column => $kind )
                        {
                            $this->assertColumn( $column );
                            if ( !in_array( $kind, self::ID_KINDS, true ) )
                            {
                                throw new InvalidArgumentException( "'{$kind}' is not an id kind (" . implode( ', ', self::ID_KINDS ) . ')' );
                            }
                            $out['id_column'][$column] = $kind;
                        }
                        break;
                    case 'Key':
                        $out['key'] = $this->patternList( $value, '/^[A-Za-z][A-Za-z0-9_]*$/', 'a column name' );
                        break;
                    case 'MaxRows':
                        $out['max_rows'] = $this->intValue( $value, 1, false );
                        break;
                    case 'Row':
                        foreach ( $value as $json )
                        {
                            $row = json_decode( $json, true );
                            if ( !is_array( $row ) || $row === array() || array_keys( $row ) === range( 0, count( $row ) - 1 ) )
                            {
                                throw new InvalidArgumentException( 'Row[] needs a JSON object with column => value' );
                            }
                            $out['rows'][] = $row;
                        }
                        break;
                }
            }
            catch ( InvalidArgumentException $e )
            {
                $this->errors[] = "line {$entry['line']}: {$name} in [Table_{$table}]: " . $e->getMessage();
                $ok = false;
            }
        }
        if ( $out['mode'] === 'synthetic' && $out['rows'] === array() )
        {
            $this->errors[] = "[Table_{$table}]: Mode=synthetic needs at least one Row[]";
            $ok = false;
        }
        foreach ( $out['key'] as $column )
        {
            if ( $out['mode'] === 'copy' && $out['columns'] !== array() && !in_array( $column, $out['columns'], true ) )
            {
                $this->errors[] = "[Table_{$table}]: Key[]={$column} is not in Column[]";
                $ok = false;
            }
        }

        return $ok ? $out : null;
    }

    private function crossCheck()
    {
        $d = $this->values['dataset'];
        $s = $this->values['seeds'];
        if ( $s['ini_key'] !== array() && $s['site_access_list'] === array() )
        {
            $this->errors[] = '[Seeds] IniKey[] needs SiteAccessList[]: INI values are read per siteaccess';
        }
        if ( $d['seed'] !== '' && !$this->values['anonymize']['allow_reproducible_hash'] )
        {
            foreach ( $this->values['tables'] as $table => $block )
            {
                foreach ( $block['replace'] as $column => $rule )
                {
                    if ( $rule['rule'] === 'hash' )
                    {
                        $this->errors[] = "[Table_{$table}] Replace[{$column}]=hash with [Dataset] Seed set would let anyone who knows the seed "
                            . 'test candidate values against the hashes; remove Seed, or set [Anonymize] AllowReproducibleHash=true';
                    }
                }
            }
        }
        $anySeed = $s['ini_key'] !== array() || $s['node_id'] !== array() || $s['object_id'] !== array();
        if ( !$anySeed && !$d['include_all_classes'] && $this->values['samples']['samples_per_class'] === array() )
        {
            $this->errors[] = 'nothing selected: set a seed ([Seeds]), SamplesPerClass[] or IncludeAllClasses=true';
        }
    }

    // ----- small value helpers (throw InvalidArgumentException) -----

    private function intValue( $value, $min, $emptyIsNull )
    {
        $value = trim( (string)$value );
        if ( $value === '' && $emptyIsNull )
        {
            return null;
        }
        if ( !preg_match( '/^\d+$/', $value ) || (int)$value < $min )
        {
            throw new InvalidArgumentException( "'{$value}' is not a whole number >= {$min}" );
        }

        return (int)$value;
    }

    private function boolValue( $value )
    {
        $v = strtolower( trim( (string)$value ) );
        if ( in_array( $v, array( 'true', 'enabled', '1' ), true ) )
        {
            return true;
        }
        if ( in_array( $v, array( 'false', 'disabled', '0' ), true ) )
        {
            return false;
        }
        throw new InvalidArgumentException( "'{$value}' is not true/false (or enabled/disabled)" );
    }

    private function intList( array $values, $min )
    {
        $out = array();
        foreach ( $values as $v )
        {
            $out[] = $this->intValue( $v, $min, false );
        }

        return array_values( array_unique( $out ) );
    }

    private function patternList( array $values, $pattern, $what )
    {
        $out = array();
        foreach ( $values as $v )
        {
            $v = trim( (string)$v );
            if ( !preg_match( $pattern, $v ) )
            {
                throw new InvalidArgumentException( "'{$v}' is not {$what}" );
            }
            $out[] = $v;
        }

        return array_values( array_unique( $out ) );
    }

    /**
     * Exact values the leak scanner reports as allowed (case-insensitive).
     * A value the scanner never finds is harmless; an empty or very long one
     * is a mistake.
     */
    private function leakAllowList( array $values )
    {
        $out = array();
        foreach ( $values as $v )
        {
            $v = trim( (string)$v );
            if ( $v === '' || mb_strlen( $v, 'UTF-8' ) > 200 )
            {
                throw new InvalidArgumentException( 'LeakAllow[] needs a value of 1 to 200 characters' );
            }
            $out[] = $v;
        }

        return array_values( array_unique( $out ) );
    }

    private function localeList( array $values )
    {
        return $this->patternList( $values, '/^[a-z]{3}-[A-Z]{2}$/', 'a locale such as ger-DE' );
    }

    private function iniKeyList( array $values )
    {
        $out = array();
        foreach ( $values as $v )
        {
            $v = trim( (string)$v );
            if ( !preg_match( '/^[A-Za-z0-9_.-]+\.ini\/[A-Za-z0-9_-]+\/[A-Za-z0-9_-]+$/', $v ) )
            {
                throw new InvalidArgumentException( "'{$v}' is not file.ini/Section/Key" );
            }
            $out[] = $v;
        }

        return array_values( array_unique( $out ) );
    }

    private function classIntMap( array $map, $min, $allowStar )
    {
        $out = array();
        foreach ( $map as $class => $v )
        {
            if ( !( $allowStar && $class === '*' ) && !preg_match( '/^[a-z0-9_]+$/', $class ) )
            {
                throw new InvalidArgumentException( "'{$class}' is not a class identifier" );
            }
            $out[$class] = $this->intValue( $v, $min, false );
        }

        return $out;
    }

    private function keepMap( array $map )
    {
        $out = array();
        foreach ( $map as $key => $v )
        {
            if ( !preg_match( '/^[a-z0-9_*]+\/[a-z0-9_*]+$/', $key ) )
            {
                throw new InvalidArgumentException( "Keep[{$key}] must be Keep[<class>/<attribute>]" );
            }
            $out[$key] = self::parseKeep( $v );
        }

        return $out;
    }

    private function testUsers( array $values )
    {
        $out = array();
        foreach ( $values as $v )
        {
            $parts = explode( ';', $v );
            if ( count( $parts ) !== 3 || !preg_match( '/^[A-Za-z0-9_.@-]+$/', trim( $parts[0] ) )
                || !preg_match( '/^\d+$/', trim( $parts[1] ) ) || trim( $parts[2] ) === '' )
            {
                throw new InvalidArgumentException( 'TestUser[] needs login;group-node;password' );
            }
            $out[] = array( 'login' => trim( $parts[0] ), 'group_node' => (int)$parts[1], 'password' => $parts[2] );
        }

        return $out;
    }

    private function assertColumn( $column )
    {
        if ( !preg_match( '/^[A-Za-z][A-Za-z0-9_]*$/', $column ) )
        {
            throw new InvalidArgumentException( "'{$column}' is not a column name" );
        }
    }
}
