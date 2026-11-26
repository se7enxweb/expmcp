<?php
/**
 * Scans a finished (staged) dataset package for personal data that got
 * through the anonymizer.
 *
 * The anonymizer is default-deny, but a positive list, a project handler or
 * a table in copy mode can still let a real value through. This is the
 * second line: every text the package carries is searched for
 *
 *   - e-mail addresses outside example.invalid (and the domains in
 *     `allowed_email_domains`);
 *   - IBANs, confirmed by the mod-97 check digits (so a random number run
 *     is not reported);
 *   - phone numbers: international (+49 ..., 0049 ...) or national with a
 *     leading 0 and separators, at least 8 digits;
 *   - IPv4 addresses, except 0.0.0.0, 127.0.0.0/8, 255.255.255.255 and the
 *     documentation ranges 192.0.2.0/24, 198.51.100.0/24, 203.0.113.0/24;
 *   - IPv6 addresses, except ::, ::1 and the documentation prefix
 *     2001:db8::/32;
 *   - names from the deny list (case-insensitive, whole words).
 *
 * A finding is reported masked (`ma***@d***.de`, `DE89***00`), with its
 * location: `objects/123.json#attributes.body` for JSON, `report.md#L12`
 * for text files. A finding whose value is on the allow list
 * (`allow`, case-insensitive) or whose location starts with an entry of
 * `allow_locations` is reported as allowed and does not block (the rule
 * file sets them: `[Anonymize] LeakAllow[]`, `LeakAllowLocation[]`,
 * `LeakAllowEmailDomain[]`). The caller aborts the export when
 * hasBlocking() is true, unless the operator on the shell passed
 * `--allow-findings` (the CLI only; the admin view and the MCP tool have
 * no override).
 *
 * A long scan runs in slices: scanFile() per file, findings() saved between
 * slices and handed back with restoreFindings().
 *
 * The clear value of a finding is never stored or returned.
 *
 * Kernel-free.
 */
class expMcpDatasetLeakScanner
{
    const KINDS = array( 'email', 'iban', 'phone', 'ipv4', 'ipv6', 'denylist' );

    /** Files read as text, by extension. */
    const TEXT_EXTENSIONS = array( 'md', 'txt', 'csv', 'tsv', 'xml', 'html', 'htm', 'ini', 'php', 'svg', 'rtf' );

    const EMAIL_PATTERN = '#(?<![\p{L}\p{M}\p{N}._%+\-])[\p{L}\p{M}\p{N}._%+\-]+@[\p{L}\p{N}](?:[\p{L}\p{M}\p{N}\-]*[\p{L}\p{M}\p{N}])?(?:\.[\p{L}\p{N}](?:[\p{L}\p{M}\p{N}\-]*[\p{L}\p{M}\p{N}])?)*\.(\p{L}{2,}|xn--[A-Za-z0-9\-]+)(?![\p{L}\p{M}\p{N}\-])#u';

    /** Image names like "icon@2x.png" look like addresses and are none. */
    const EMAIL_FILE_SUFFIXES = array( 'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'avif', 'pdf' );

    /** Upper case only: lower-case hex strings (remote ids) would otherwise pass the check by chance. */
    const IBAN_PATTERN = '#(?<![A-Za-z0-9])[A-Z]{2}\d{2}(?: ?[A-Z0-9]){11,30}#';

    /** IBAN length per country (ISO 13616 registry). */
    const IBAN_LENGTHS = array(
        'AD' => 24, 'AE' => 23, 'AL' => 28, 'AT' => 20, 'AZ' => 28, 'BA' => 20, 'BE' => 16, 'BG' => 22,
        'BH' => 22, 'BR' => 29, 'BY' => 28, 'CH' => 21, 'CR' => 22, 'CY' => 28, 'CZ' => 24, 'DE' => 22,
        'DK' => 18, 'DO' => 28, 'EE' => 20, 'EG' => 29, 'ES' => 24, 'FI' => 18, 'FO' => 18, 'FR' => 27,
        'GB' => 22, 'GE' => 22, 'GI' => 23, 'GL' => 18, 'GR' => 27, 'GT' => 28, 'HR' => 21, 'HU' => 28,
        'IE' => 22, 'IL' => 23, 'IQ' => 23, 'IS' => 26, 'IT' => 27, 'JO' => 30, 'KW' => 30, 'KZ' => 20,
        'LB' => 28, 'LC' => 32, 'LI' => 21, 'LT' => 20, 'LU' => 20, 'LV' => 21, 'MC' => 27, 'MD' => 24,
        'ME' => 22, 'MK' => 19, 'MR' => 27, 'MT' => 31, 'MU' => 30, 'NL' => 18, 'NO' => 15, 'PK' => 24,
        'PL' => 28, 'PS' => 29, 'PT' => 25, 'QA' => 29, 'RO' => 24, 'RS' => 22, 'SA' => 24, 'SC' => 31,
        'SE' => 24, 'SI' => 19, 'SK' => 24, 'SM' => 27, 'ST' => 25, 'SV' => 28, 'TL' => 23, 'TN' => 24,
        'TR' => 26, 'UA' => 29, 'VA' => 22, 'VG' => 24, 'XK' => 20,
    );

    const PHONE_INTERNATIONAL = '#(?<![\w+.:/\-])(?:\+|00)[1-9][0-9 ()/\-]{6,22}[0-9](?![\w])#';

    const PHONE_NATIONAL = '#(?<![\w.:/\-])(?:\(0[1-9][0-9]{1,4}\)\s?[0-9][0-9 /\-]{3,14}[0-9]|0[1-9][0-9]{1,4}[ /\-][0-9][0-9 /\-]{3,14}[0-9])(?![\w])#';

    const IPV4_PATTERN = '#(?<![\w.])(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(?!\d|\.\d)#';

    const IPV6_PATTERN = '#(?<![\w:])(?:(?:[0-9A-Fa-f]{1,4}:){7}[0-9A-Fa-f]{1,4}|(?:[0-9A-Fa-f]{1,4}(?::[0-9A-Fa-f]{1,4}){0,6})?::(?:[0-9A-Fa-f]{1,4}(?::[0-9A-Fa-f]{1,4}){0,6})?)(?![\w:])#';

    /** JSON path segments that name the value field of an attribute; cut from locations. */
    const VALUE_SEGMENTS = array( 'serialized', 'string', 'value', 'text', 'data_text' );

    /** @var string[] */
    private $denyList = array();

    /** @var string[] lower case */
    private $allow = array();

    /** @var string[] */
    private $allowLocations = array();

    /** @var string[] lower case */
    private $emailDomains = array( 'example.invalid' );

    /** @var array<string, array> */
    private $findings = array();

    /**
     * @param array $options deny_list (string[]), allow (string[] exact values),
     *                       allow_locations (string[] prefixes),
     *                       allowed_email_domains (string[], example.invalid always included)
     */
    public function __construct( array $options = array() )
    {
        foreach ( (array)( $options['deny_list'] ?? array() ) as $name )
        {
            $name = trim( (string)$name );
            if ( $name !== '' )
            {
                $this->denyList[] = $name;
            }
        }
        foreach ( (array)( $options['allow'] ?? array() ) as $value )
        {
            $this->allow[] = mb_strtolower( trim( (string)$value ), 'UTF-8' );
        }
        $this->allowLocations = array_values( array_filter( array_map( 'strval', (array)( $options['allow_locations'] ?? array() ) ), 'strlen' ) );
        foreach ( (array)( $options['allowed_email_domains'] ?? array() ) as $domain )
        {
            $this->emailDomains[] = strtolower( trim( (string)$domain, " .\t" ) );
        }
    }

    /**
     * Read a deny-list file: one name per line, "#" starts a comment.
     *
     * @param string $path
     * @return string[]
     */
    public static function loadDenyList( $path )
    {
        if ( !is_file( $path ) || !is_readable( $path ) )
        {
            throw new RuntimeException( 'Deny list file is not readable' );
        }
        $names = array();
        foreach ( preg_split( '/\R/', (string)file_get_contents( $path ) ) as $line )
        {
            $line = trim( preg_replace( '/#.*$/', '', $line ) );
            if ( $line !== '' )
            {
                $names[] = $line;
            }
        }

        return $names;
    }

    /**
     * Scan every file below a staging directory.
     *
     * @param string $dir
     * @return array[] all findings so far
     */
    public function scanDirectory( $dir )
    {
        $dir = rtrim( (string)$dir, '/' );
        $paths = array();
        $iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
        foreach ( $iterator as $file )
        {
            if ( $file->isFile() )
            {
                $paths[] = $file->getPathname();
            }
        }
        sort( $paths );
        foreach ( $paths as $path )
        {
            $this->scanFile( $path, ltrim( substr( $path, strlen( $dir ) ), '/' ) );
        }

        return $this->findings();
    }

    /**
     * Scan one file. JSON and JSON lines are walked value by value; text
     * files line by line; PDFs by their text operators; other binaries are
     * skipped.
     *
     * @param string $path
     * @param string $relative the location prefix (path inside the package)
     */
    public function scanFile( $path, $relative )
    {
        $extension = strtolower( pathinfo( $relative, PATHINFO_EXTENSION ) );
        if ( $extension === 'json' )
        {
            $this->scanJson( (string)file_get_contents( $path ), $relative );
        }
        elseif ( $extension === 'jsonl' )
        {
            $handle = fopen( $path, 'rb' );
            $line = 0;
            while ( $handle && ( $row = fgets( $handle ) ) !== false )
            {
                $line++;
                if ( trim( $row ) !== '' )
                {
                    $this->scanJson( $row, $relative, 'L' . $line );
                }
            }
            if ( $handle )
            {
                fclose( $handle );
            }
        }
        elseif ( in_array( $extension, self::TEXT_EXTENSIONS, true ) )
        {
            foreach ( preg_split( '/\R/', (string)file_get_contents( $path ) ) as $i => $line )
            {
                $this->scanText( $line, $relative . '#L' . ( $i + 1 ) );
            }
        }
        elseif ( $extension === 'pdf' )
        {
            foreach ( expMcpDatasetPdf::textLines( (string)file_get_contents( $path ) ) as $i => $line )
            {
                $this->scanText( $line, $relative . '#page' . ( $i + 1 ) );
            }
        }
    }

    /**
     * Scan a JSON document; every string (and key) is scanned with its path.
     * Unparsable JSON is scanned as text.
     *
     * @param string $json
     * @param string $file   location prefix, e.g. objects/123.json
     * @param string $prefix path prefix inside the document
     */
    public function scanJson( $json, $file, $prefix = '' )
    {
        $data = json_decode( (string)$json, true );
        if ( $data === null && trim( (string)$json ) !== 'null' )
        {
            $this->scanText( (string)$json, $file . ( $prefix !== '' ? '#' . $prefix : '' ) );

            return;
        }
        $this->walk( $data, $file, $prefix === '' ? array() : array( $prefix ) );
    }

    /**
     * Scan a text.
     *
     * @param string $text
     * @param string $location
     * @return array[] the findings of this text
     */
    public function scanText( $text, $location )
    {
        $text = (string)$text;
        $found = array();
        if ( $text === '' )
        {
            return $found;
        }
        $utf8 = (bool)preg_match( '//u', $text );
        if ( !$utf8 )
        {
            $text = mb_convert_encoding( $text, 'UTF-8', 'ISO-8859-1' );
        }

        if ( strpos( $text, '@' ) !== false && preg_match_all( self::EMAIL_PATTERN, $text, $m ) )
        {
            foreach ( $m[0] as $i => $email )
            {
                $domain = strtolower( substr( $email, strrpos( $email, '@' ) + 1 ) );
                if ( in_array( strtolower( $m[1][$i] ), self::EMAIL_FILE_SUFFIXES, true ) || $this->allowedDomain( $domain ) )
                {
                    continue;
                }
                $found[] = $this->add( 'email', $email, $location );
            }
        }

        if ( preg_match_all( self::IBAN_PATTERN, $text, $m ) )
        {
            foreach ( $m[0] as $candidate )
            {
                $iban = self::validIbanPrefix( $candidate );
                if ( $iban !== null )
                {
                    $found[] = $this->add( 'iban', $iban, $location );
                }
            }
        }

        // Digit groups of an IBAN-like run (valid or not) are no phone numbers.
        $withoutIbans = preg_replace_callback( self::IBAN_PATTERN, function ( $m )
        {
            return str_repeat( ' ', strlen( $m[0] ) );
        }, $text );
        foreach ( array( self::PHONE_INTERNATIONAL, self::PHONE_NATIONAL ) as $pattern )
        {
            if ( preg_match_all( $pattern, $withoutIbans, $m ) )
            {
                foreach ( $m[0] as $phone )
                {
                    if ( self::looksLikePhone( $phone ) )
                    {
                        $found[] = $this->add( 'phone', trim( $phone ), $location );
                    }
                }
            }
        }

        if ( preg_match_all( self::IPV4_PATTERN, $text, $m ) )
        {
            foreach ( $m[0] as $ip )
            {
                if ( !self::isReservedIpv4( $ip ) )
                {
                    $found[] = $this->add( 'ipv4', $ip, $location );
                }
            }
        }

        if ( strpos( $text, ':' ) !== false && preg_match_all( self::IPV6_PATTERN, $text, $m ) )
        {
            foreach ( $m[0] as $ip )
            {
                if ( preg_match( '/\d/', $ip ) && substr_count( $ip, ':' ) >= 2 && !self::isReservedIpv6( $ip ) )
                {
                    $found[] = $this->add( 'ipv6', $ip, $location );
                }
            }
        }

        foreach ( $this->denyList as $name )
        {
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $name, '/' ) . '(?![\p{L}\p{N}])/iu';
            if ( preg_match_all( $pattern, $text, $m ) )
            {
                foreach ( $m[0] as $hit )
                {
                    $found[] = $this->add( 'denylist', $hit, $location );
                }
            }
        }

        return $found;
    }

    /**
     * All findings: kind, location, masked, allowed.
     *
     * @return array[]
     */
    public function findings()
    {
        return array_values( $this->findings );
    }

    /**
     * Continue a scan with the findings of an earlier slice (findings()).
     * Only masked values are restored; nothing clear was ever stored.
     *
     * @param array[] $findings
     */
    public function restoreFindings( array $findings )
    {
        foreach ( $findings as $finding )
        {
            if ( !is_array( $finding ) || !isset( $finding['kind'], $finding['location'], $finding['masked'] ) )
            {
                continue;
            }
            $entry = array(
                'kind' => (string)$finding['kind'], 'location' => (string)$finding['location'],
                'masked' => (string)$finding['masked'], 'allowed' => (bool)( $finding['allowed'] ?? false ),
            );
            $this->findings[$entry['kind'] . "\0" . $entry['location'] . "\0" . $entry['masked']] = $entry;
        }
    }

    /**
     * Findings that are not allowed.
     *
     * @return array[]
     */
    public function blocking()
    {
        return array_values( array_filter( $this->findings, function ( $f )
        {
            return !$f['allowed'];
        } ) );
    }

    /** @return bool */
    public function hasBlocking()
    {
        return (bool)$this->blocking();
    }

    /**
     * Hand the findings to a report (expMcpDatasetReport::leakFinding()).
     *
     * @param object $report
     */
    public function reportTo( $report )
    {
        foreach ( $this->findings as $finding )
        {
            $report->leakFinding( $finding['location'] . ( $finding['allowed'] ? ' (allowed)' : '' ), $finding['kind'], $finding['masked'] );
        }
    }

    /**
     * Mask a value so that it can be shown in a report.
     *
     * @param string $kind
     * @param string $value
     * @return string
     */
    public static function mask( $kind, $value )
    {
        $value = (string)$value;
        switch ( $kind )
        {
            case 'email':
                $at = strrpos( $value, '@' );
                $local = substr( $value, 0, $at );
                $domain = substr( $value, $at + 1 );
                $dot = strrpos( $domain, '.' );
                $tld = $dot === false ? '' : substr( $domain, $dot );

                return mb_substr( $local, 0, 2, 'UTF-8' ) . '***@' . mb_substr( $domain, 0, 1, 'UTF-8' ) . '***' . $tld;

            case 'iban':
                $compact = preg_replace( '/\s+/', '', $value );

                return substr( $compact, 0, 4 ) . '***' . substr( $compact, -2 );

            case 'phone':
                $digits = preg_replace( '/\D/', '', $value );

                return mb_substr( trim( $value ), 0, 3, 'UTF-8' ) . '***' . substr( $digits, -2 );

            case 'ipv4':
                return strtok( $value, '.' ) . '.***.***.***';

            case 'ipv6':
                return strtok( $value, ':' ) . ':***';

            default:
                return mb_substr( $value, 0, 1, 'UTF-8' ) . '***';
        }
    }

    /**
     * The IBAN at the start of a candidate (spaces ignored), checked with
     * the country's length and the mod-97 check digits, or null.
     *
     * @param string $candidate
     * @return string|null compact upper-case IBAN
     */
    public static function validIbanPrefix( $candidate )
    {
        $compact = strtoupper( preg_replace( '/\s+/', '', (string)$candidate ) );
        $country = substr( $compact, 0, 2 );
        if ( isset( self::IBAN_LENGTHS[$country] ) )
        {
            $iban = substr( $compact, 0, self::IBAN_LENGTHS[$country] );

            return ( strlen( $iban ) === self::IBAN_LENGTHS[$country] && self::isValidIban( $iban ) ) ? $iban : null;
        }
        // Unknown country: not reported. Trying every prefix length would
        // pass the mod-97 check by chance for about one in five codes.
        return null;
    }

    /**
     * ISO 13616 check: country letters, two check digits, mod 97 == 1.
     *
     * @param string $iban compact
     * @return bool
     */
    public static function isValidIban( $iban )
    {
        $iban = strtoupper( (string)$iban );
        if ( !preg_match( '/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban ) )
        {
            return false;
        }
        $rearranged = substr( $iban, 4 ) . substr( $iban, 0, 4 );
        $remainder = 0;
        $length = strlen( $rearranged );
        for ( $i = 0; $i < $length; $i++ )
        {
            $c = $rearranged[$i];
            $digits = ctype_digit( $c ) ? $c : (string)( ord( $c ) - 55 );
            for ( $j = 0, $n = strlen( $digits ); $j < $n; $j++ )
            {
                $remainder = ( $remainder * 10 + (int)$digits[$j] ) % 97;
            }
        }

        return $remainder === 1;
    }

    /**
     * @param string $ip
     * @return bool
     */
    public static function isReservedIpv4( $ip )
    {
        if ( $ip === '0.0.0.0' || $ip === '255.255.255.255' || strpos( $ip, '127.' ) === 0 )
        {
            return true;
        }
        foreach ( array( '192.0.2.', '198.51.100.', '203.0.113.' ) as $documentation )
        {
            if ( strpos( $ip, $documentation ) === 0 )
            {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $ip
     * @return bool
     */
    public static function isReservedIpv6( $ip )
    {
        $packed = @inet_pton( $ip );
        if ( $packed === false )
        {
            // Not a real address (e.g. a hex word with "::"): nothing to report.
            return true;
        }
        if ( $packed === str_repeat( "\0", 16 ) || $packed === str_repeat( "\0", 15 ) . "\1" )
        {
            return true;
        }

        // 2001:db8::/32
        return substr( $packed, 0, 4 ) === "\x20\x01\x0d\xb8";
    }

    /**
     * @param string $candidate
     * @return bool
     */
    private static function looksLikePhone( $candidate )
    {
        $digits = preg_replace( '/\D/', '', $candidate );
        if ( strpos( ltrim( $candidate ), '00' ) === 0 )
        {
            $digits = substr( $digits, 2 );
        }
        if ( strlen( $digits ) < 8 || strlen( $digits ) > 15 )
        {
            return false;
        }
        // Dates such as 01-10-2026 or 01/10/2026.
        if ( preg_match( '#^\s*\d{1,2}[\-/]\d{1,2}[\-/]\d{2,4}\s*$#', $candidate ) )
        {
            return false;
        }

        return true;
    }

    private function allowedDomain( $domain )
    {
        foreach ( $this->emailDomains as $allowed )
        {
            if ( $allowed !== '' && ( $domain === $allowed || substr( $domain, -strlen( $allowed ) - 1 ) === '.' . $allowed ) )
            {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed    $data
     * @param string   $file
     * @param string[] $path
     */
    private function walk( $data, $file, array $path )
    {
        if ( is_array( $data ) )
        {
            $isList = array_is_list( $data );
            foreach ( $data as $key => $child )
            {
                if ( $isList )
                {
                    $segment = ( is_array( $child ) && isset( $child['identifier'] ) && is_string( $child['identifier'] ) ) ? $child['identifier'] : (string)$key;
                }
                else
                {
                    $segment = (string)$key;
                    $this->scanText( $segment, $this->location( $file, $path ) );
                }
                $this->walk( $child, $file, array_merge( $path, array( $segment ) ) );
            }

            return;
        }
        if ( is_string( $data ) )
        {
            $this->scanText( $data, $this->location( $file, $path ) );
        }
    }

    /**
     * objects/1.json + attributes, body, serialized => objects/1.json#attributes.body
     */
    private function location( $file, array $path )
    {
        while ( count( $path ) > 2 && in_array( end( $path ), self::VALUE_SEGMENTS, true ) )
        {
            array_pop( $path );
        }

        return $file . ( $path ? '#' . implode( '.', $path ) : '' );
    }

    /**
     * Record a finding (deduplicated per kind, location and masked value).
     */
    private function add( $kind, $value, $location )
    {
        $masked = self::mask( $kind, $value );
        $allowed = in_array( mb_strtolower( trim( $value ), 'UTF-8' ), $this->allow, true );
        if ( !$allowed )
        {
            foreach ( $this->allowLocations as $prefix )
            {
                if ( strpos( $location, $prefix ) === 0 )
                {
                    $allowed = true;
                    break;
                }
            }
        }
        $finding = array( 'kind' => $kind, 'location' => (string)$location, 'masked' => $masked, 'allowed' => $allowed );
        $this->findings[$kind . "\0" . $location . "\0" . $masked] = $finding;

        return $finding;
    }
}
