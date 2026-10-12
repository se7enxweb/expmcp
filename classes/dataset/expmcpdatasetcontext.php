<?php
/**
 * What the anonymizer and its handlers know about the run.
 *
 * One context per export run. It carries the settings derived from the rule
 * file (normalised by the caller, typically expMcpDatasetRuleFile), the
 * membership of the dataset (which objects and nodes are exported, so links,
 * embeds and relations can be kept or dissolved), the deterministic random
 * streams and the dataset-wide counters (`user<n>@example.invalid`,
 * `file-<n>.<ext>`), and it collects what the handlers report.
 *
 * **The seed is a secret.** It keys every random stream and every
 * pseudonym. By default it is a random per-run secret that lives only in the
 * run directory; a rule file's `[Dataset] Seed` replaces it for byte-identical
 * repeat runs, and then anybody who knows the seed can recompute the
 * streams. Nothing here derives an output from the content of a value and
 * the seed alone: names, keywords and other replacements that must be equal
 * for equal inputs are numbered in order of appearance (sequence()), so a
 * known seed is no dictionary oracle for them.
 *
 * Kernel-free: nothing here reads INI files, the database or the cluster.
 *
 * **Settings** (constructor `$settings`, every key optional):
 *
 *   - `objects`            array( object id => remote id ) of every object in
 *                          the dataset.
 *   - `nodes`              array( node id => remote id ) of every node in the
 *                          dataset.
 *   - `seed_nodes`         int[] node ids that came in as seeds (`seeds-only`).
 *   - `keep`               array( 'class/attribute' => rule ) - the positive
 *                          list `[Anonymize] Keep[]`. A rule is the raw string
 *                          (`always`, `seeds-only`, `node:1,2`) or the array
 *                          expMcpDatasetRuleFile::parseKeep() returns.
 *   - `keep_link_domains`  string[] `[Anonymize] KeepLinkDomain[]`; a host
 *                          equal to or below one of them keeps its URL.
 *   - `keep_types`         string[]|null datatypes kept by default. Null
 *                          means expMcpDatasetKeepHandler::DEFAULT_TYPES; a
 *                          list replaces it (`[Anonymize] KeepTypes[]`).
 *   - `datatype_handlers`  array( datatype => class name ) project handlers.
 *   - `max_pdf_pages`      int, default 20.
 *   - `max_image_pixels`   int, default 4 000 000; larger placeholders are
 *                          scaled down proportionally (with a note).
 *   - `staging_dir`        string, the package staging directory; generated
 *                          files go to `<staging_dir>/files/<sha1>.<ext>`.
 *                          Without it file datatypes are emptied and reported.
 *   - `urls`               array( ezurl id => url ) for raw ezxmltext that
 *                          still carries `url_id` (the serialized form carries
 *                          `href` and needs none).
 *   - `deny_list`          string[] names the leak scanner must not find.
 *   - `shift_days`         int, the date offset of the run in days (dates of
 *                          ezdate, ezdatetime, eztime values are moved by it).
 *   - `sequence_state`     array, the counters of an earlier slice of the same
 *                          run (sequenceState()); numbering goes on from there.
 *
 * **Report.** `note()`, `recordClearText()` and `cutRelation()` collect
 * locally (readable through `notes()`, `clearText()`, `cutRelations()`) and,
 * when a report object was attached with `setReport()`, also forward to it
 * (expMcpDatasetReport: `warn()`, `clearTextAttribute()`, `cutRelation()`).
 */
class expMcpDatasetContext
{
    const DEFAULT_MAX_PDF_PAGES = 20;

    /** URL schemes that name a person, not a host (regex alternation, with colon). */
    const PERSONAL_SCHEMES = 'mailto:|tel:|sms:|callto:';
    const DEFAULT_MAX_IMAGE_PIXELS = 4000000;

    /** The form of a remote id the kernel generates (md5 hex); copied as it is. */
    const GENERATED_REMOTE_ID = '/^[0-9a-f]{32}$/';

    /** @var string */
    private $seed;

    /** @var array */
    private $settings;

    /** @var array<int, string> object id => remote id */
    private $objects;

    /** @var array<string, int> remote id => object id */
    private $objectRemoteIds;

    /** @var array<int, string> */
    private $nodes;

    /** @var array<string, int> */
    private $nodeRemoteIds;

    /** @var array<int, bool> */
    private $seedNodes;

    /** @var array<string, array> class/attribute => array( mode, nodes ) */
    private $keep = array();

    /** @var array<string, array<string, int>> kind => keyed hash of the original => number */
    private $sequences = array();

    /** @var array<string, string> kind/remote id => pseudonym, a cache */
    private $remoteIds = array();

    /** @var array[] */
    private $notes = array();

    /** @var array<string, array> */
    private $clearText = array();

    /** @var array[] */
    private $cutRelations = array();

    /** @var object|null expMcpDatasetReport or compatible */
    private $report = null;

    /** @var expMcpDatasetFileFactory|null */
    private $fileFactory = null;

    /**
     * @param string $seed     the run seed; the same seed gives the same package
     * @param array  $settings see class comment
     */
    public function __construct( $seed, array $settings = array() )
    {
        $this->seed     = (string)$seed;
        $this->settings = $settings;

        $this->objects = array();
        foreach ( (array)( $settings['objects'] ?? array() ) as $id => $remoteId )
        {
            $this->objects[(int)$id] = (string)$remoteId;
        }
        $this->objectRemoteIds = array();
        foreach ( $this->objects as $id => $remoteId )
        {
            if ( $remoteId !== '' )
            {
                $this->objectRemoteIds[$remoteId] = $id;
            }
        }
        $this->nodes = array();
        foreach ( (array)( $settings['nodes'] ?? array() ) as $id => $remoteId )
        {
            $this->nodes[(int)$id] = (string)$remoteId;
        }
        $this->nodeRemoteIds = array();
        foreach ( $this->nodes as $id => $remoteId )
        {
            if ( $remoteId !== '' )
            {
                $this->nodeRemoteIds[$remoteId] = $id;
            }
        }
        $this->seedNodes = array();
        foreach ( (array)( $settings['seed_nodes'] ?? array() ) as $nodeId )
        {
            $this->seedNodes[(int)$nodeId] = true;
        }
        foreach ( (array)( $settings['keep'] ?? array() ) as $key => $rule )
        {
            $this->keep[strtolower( (string)$key )] = self::normaliseKeep( $rule );
        }
        foreach ( (array)( $settings['sequence_state'] ?? array() ) as $kind => $numbers )
        {
            foreach ( (array)$numbers as $hash => $number )
            {
                if ( preg_match( '/^[0-9a-f]{64}$/', (string)$hash ) )
                {
                    $this->sequences[(string)$kind][(string)$hash] = (int)$number;
                }
            }
        }
    }

    /** @return string */
    public function seed()
    {
        return $this->seed;
    }

    /**
     * A raw setting (see class comment).
     *
     * @param string $name
     * @param mixed  $default
     * @return mixed
     */
    public function setting( $name, $default = null )
    {
        return array_key_exists( $name, $this->settings ) ? $this->settings[$name] : $default;
    }

    /**
     * A deterministic random stream for $key (usually
     * `$value->randomKey()`, optionally with a suffix).
     *
     * @param string $key
     * @return expMcpDatasetWords
     */
    public function words( $key )
    {
        return new expMcpDatasetWords( $this->seed, (string)$key );
    }

    /**
     * A dataset-wide number for $original within $kind, starting at 1. The
     * same original always gets the same number within one run, so an
     * address used in five objects becomes the same `user<n>` five times.
     * Numbers follow first appearance, so the run order must be stable for
     * byte-identical packages (the exporter walks objects by id). The
     * original is kept only as an HMAC keyed with the run seed, so the state
     * a slice leaves behind (sequenceState()) holds no clear value.
     *
     * @param string $kind     e.g. "email", "file", "url", "anchor"
     * @param string $original the value being replaced
     * @return int
     */
    public function sequence( $kind, $original )
    {
        $kind = (string)$kind;
        $key  = hash_hmac( 'sha256', $kind . "\0" . (string)$original, $this->seed );
        if ( !isset( $this->sequences[$kind][$key] ) )
        {
            $this->sequences[$kind][$key] = isset( $this->sequences[$kind] ) ? count( $this->sequences[$kind] ) + 1 : 1;
        }

        return $this->sequences[$kind][$key];
    }

    /**
     * The numbering so far, for the next slice of the run: kind => keyed
     * hash => number. Never a clear value.
     *
     * @return array
     */
    public function sequenceState()
    {
        return $this->sequences;
    }

    /**
     * An invented "First Last" name for $name; the same name (case
     * insensitive) gets the same invented name in the whole run.
     *
     * @param string $name
     * @return string
     */
    public function placeholderName( $name )
    {
        $name = trim( (string)$name );
        if ( $name === '' )
        {
            return '';
        }

        return $this->words( 'name#' . $this->sequence( 'name', mb_strtolower( $name, 'UTF-8' ) ) )->name();
    }

    /**
     * Placeholder words of the shape of $keyword; the same keyword (case
     * insensitive) gets the same replacement in the whole run.
     *
     * @param string $keyword
     * @return string
     */
    public function placeholderKeyword( $keyword )
    {
        $keyword = trim( (string)$keyword );
        if ( $keyword === '' )
        {
            return '';
        }
        $words = $this->words( 'keyword#' . $this->sequence( 'keyword', mb_strtolower( $keyword, 'UTF-8' ) ) );

        return $this->replaceText( $keyword, $words );
    }

    /**
     * A URL path segment (URL alias, wildcard) replaced by a slug of the
     * same shape: letters by placeholder letters, digits by digits, the
     * separators kept, lower case. The same segment (case insensitive) gets
     * the same slug in the whole run, so a path shared by an alias and a
     * wildcard stays shared.
     *
     * @param string $segment
     * @return string
     */
    public function placeholderSegment( $segment )
    {
        $segment = (string)$segment;
        if ( $segment === '' || $segment === '*' )
        {
            return $segment;
        }
        $lower = mb_strtolower( $segment, 'UTF-8' );
        $words = $this->words( 'segment#' . $this->sequence( 'segment', $lower ) );
        $out = '';
        foreach ( preg_split( '/(\p{L}[\p{L}\p{M}]*|\p{N}+)/u', $lower, -1, PREG_SPLIT_DELIM_CAPTURE ) as $i => $part )
        {
            if ( $i % 2 === 0 )
            {
                $out .= preg_replace( '/[^a-z0-9_.~-]/', '-', $part );
                continue;
            }
            $out .= preg_match( '/^\p{N}+$/u', $part ) ? $words->digits( preg_match( '/^[0-9]+$/', $part ) ? $part : '1' ) : $words->word( mb_strlen( $part, 'UTF-8' ) );
        }

        return $out === '' ? 'segment-' . $this->sequence( 'segment', $lower ) : $out;
    }

    /**
     * A URL path (alias or wildcard) with every segment replaced
     * (placeholderSegment()); the slashes and the wildcard tokens `*` and
     * `{<n>}` stay.
     *
     * @param string $path
     * @return string
     */
    public function placeholderPath( $path )
    {
        $out = array();
        foreach ( explode( '/', (string)$path ) as $segment )
        {
            // Wildcard tokens (`*`, `{1}`) stay, the text around them is replaced.
            $parts = preg_split( '/(\*|\{\d+\})/', $segment, -1, PREG_SPLIT_DELIM_CAPTURE );
            foreach ( $parts as $i => $part )
            {
                $parts[$i] = $i % 2 === 1 ? $part : $this->placeholderSegment( $part );
            }
            $out[] = implode( '', $parts );
        }

        return implode( '/', $out );
    }

    /**
     * The remote id to write for a source remote id of $kind (object, node,
     * class). The form the kernel generates (32 hex digits) is copied: the
     * import needs it to match kernel defaults and to find its own records
     * again. Any other form can carry a name or a source system's key and is
     * replaced by a pseudonym: an HMAC with the run seed, 32 hex digits, the
     * same everywhere it is referenced within the run.
     *
     * @param string $kind
     * @param string $remoteId
     * @return string
     */
    public function publicRemoteId( $kind, $remoteId )
    {
        $remoteId = (string)$remoteId;
        $cache = (string)$kind . "\0" . $remoteId;
        if ( !isset( $this->remoteIds[$cache] ) )
        {
            $this->remoteIds[$cache] = self::pseudonymRemoteId( $this->seed, (string)$kind, $remoteId );
        }

        return $this->remoteIds[$cache];
    }

    /**
     * publicRemoteId() without a context.
     *
     * @param string $seed
     * @param string $kind
     * @param string $remoteId
     * @return string
     */
    public static function pseudonymRemoteId( $seed, $kind, $remoteId )
    {
        $remoteId = (string)$remoteId;
        if ( $remoteId === '' || self::isGeneratedRemoteId( $remoteId ) )
        {
            return $remoteId;
        }

        return substr( hash_hmac( 'sha256', 'remote_id/' . (string)$kind . '/' . $remoteId, (string)$seed ), 0, 32 );
    }

    /**
     * @param string $remoteId
     * @return bool whether the remote id has the form the kernel generates
     */
    public static function isGeneratedRemoteId( $remoteId )
    {
        return (bool)preg_match( self::GENERATED_REMOTE_ID, (string)$remoteId );
    }

    /** @return int the date offset of the run in seconds */
    public function shiftSeconds()
    {
        return (int)$this->setting( 'shift_days', 0 ) * 86400;
    }

    /**
     * Next number of $kind without an original (each call a new one).
     *
     * @param string $kind
     * @return int
     */
    public function next( $kind )
    {
        return $this->sequence( (string)$kind, "\0#" . ( isset( $this->sequences[$kind] ) ? count( $this->sequences[$kind] ) : 0 ) );
    }

    /**
     * `user<n>@example.invalid` for an address (case-insensitive).
     *
     * @param string $email
     * @return string
     */
    public function placeholderEmail( $email )
    {
        $email = trim( (string)$email );
        if ( $email === '' )
        {
            return '';
        }
        if ( self::isPlaceholderEmail( $email ) )
        {
            return $email;
        }

        return 'user' . $this->sequence( 'email', mb_strtolower( $email, 'UTF-8' ) ) . '@example.invalid';
    }

    /**
     * Whether an address is already in the reserved placeholder domain.
     *
     * @param string $email
     * @return bool
     */
    public static function isPlaceholderEmail( $email )
    {
        return (bool)preg_match( '/@example\.invalid$/i', (string)$email );
    }

    /**
     * The URL to write for $url: an in-page anchor (`#...`) unchanged;
     * `mailto:`, `tel:`, `sms:` and `callto:` through placeholderContactUrl()
     * (KeepLinkDomain[] never applies to them); a host in
     * `keep_link_domains` keeps scheme, host and path only (query, fragment,
     * user info and port are dropped: they carry session ids, tracking
     * parameters, logins); example.invalid stays; everything else
     * `https://example.invalid/link-<n>`.
     *
     * @param string $url
     * @return string
     */
    public function placeholderUrl( $url )
    {
        $url = trim( (string)$url );
        if ( $url === '' || $url[0] === '#' )
        {
            return $url;
        }
        if ( preg_match( '#^(mailto|tel|sms|callto):(.*)$#is', $url, $m ) )
        {
            return $this->placeholderContactUrl( strtolower( $m[1] ), $m[2] );
        }
        if ( $this->keepsUrl( $url ) )
        {
            return self::reducedUrl( $url );
        }

        return 'https://example.invalid/link-' . $this->sequence( 'url', $url );
    }

    /**
     * A kept URL reduced to scheme, host and path. Placeholder URLs of the
     * reserved domain come back unchanged.
     *
     * @param string $url
     * @return string
     */
    private static function reducedUrl( $url )
    {
        $bare = stripos( $url, 'www.' ) === 0;
        $parts = parse_url( $bare ? 'http://' . $url : $url );
        if ( !is_array( $parts ) || !isset( $parts['host'] ) )
        {
            return 'https://example.invalid/';
        }
        $host = strtolower( (string)$parts['host'] );
        if ( $host === 'example.invalid' || substr( $host, -16 ) === '.example.invalid' )
        {
            return $url;
        }
        $path = isset( $parts['path'] ) ? (string)$parts['path'] : '';

        return ( $bare ? '' : strtolower( (string)( $parts['scheme'] ?? 'https' ) ) . '://' ) . $host . $path;
    }

    /**
     * A URL of a scheme that names a person rather than a host
     * (PERSONAL_SCHEMES). The query (`?cc=`, `?bcc=`, `?subject=`, `?body=`)
     * is dropped: it carries further addresses or free text.
     *
     *   mailto:a@x,b@y  -> mailto:user<n>@example.invalid,user<m>@example.invalid
     *   tel:/sms:       -> the number with every digit 0 (the reserved form of
     *                      the text handler, never reported by the leak scanner)
     *   callto:         -> a number like tel:, a name as `contact-<n>`
     *
     * @param string $scheme lower case, without colon
     * @param string $rest   everything after the colon
     * @return string
     */
    private function placeholderContactUrl( $scheme, $rest )
    {
        $query = strpos( $rest, '?' );
        if ( $query !== false )
        {
            $rest = substr( $rest, 0, $query );
        }
        $rest = trim( rawurldecode( $rest ) );
        if ( $scheme === 'mailto' )
        {
            $out = array();
            foreach ( preg_split( '/[,;]/', $rest ) as $address )
            {
                if ( trim( $address ) !== '' )
                {
                    $out[] = $this->placeholderEmail( $address );
                }
            }

            return 'mailto:' . implode( ',', $out );
        }
        $rest = preg_replace( '#^//#', '', $rest );
        if ( $rest === '' )
        {
            return $scheme . ':';
        }
        if ( preg_match( '#^[0-9+()\-./\s]+$#', $rest ) )
        {
            return $scheme . ':' . preg_replace( '/\s+/', '', preg_replace( '/[0-9]/', '0', $rest ) );
        }

        return $scheme . ':contact-' . $this->sequence( 'contact', mb_strtolower( $rest, 'UTF-8' ) );
    }

    /**
     * @param string $url
     * @return bool true when the URL's host is example.invalid or covered by KeepLinkDomain[]
     */
    public function keepsUrl( $url )
    {
        $url = (string)$url;
        if ( stripos( $url, 'www.' ) === 0 )
        {
            $url = 'http://' . $url;
        }
        $host = parse_url( $url, PHP_URL_HOST );
        if ( !is_string( $host ) || $host === '' )
        {
            return false;
        }
        $host = strtolower( rtrim( $host, '.' ) );
        $domains = array_merge( array( 'example.invalid' ), (array)$this->setting( 'keep_link_domains', array() ) );
        foreach ( $domains as $domain )
        {
            $domain = strtolower( trim( (string)$domain, " .\t" ) );
            if ( $domain === '' )
            {
                continue;
            }
            if ( $host === $domain || substr( $host, -strlen( $domain ) - 1 ) === '.' . $domain )
            {
                return true;
            }
        }

        return false;
    }

    /**
     * Replace all words, numbers, addresses and URLs in $text (see
     * expMcpDatasetWords::replaceText()), with addresses and URLs mapped
     * through this context.
     *
     * @param string             $text
     * @param expMcpDatasetWords $words the value's stream
     * @return string
     */
    public function replaceText( $text, expMcpDatasetWords $words )
    {
        return $words->replaceText(
            $text,
            array( $this, 'placeholderEmail' ),
            array( $this, 'placeholderUrl' )
        );
    }

    /** @return bool */
    public function hasObjectId( $objectId )
    {
        return isset( $this->objects[(int)$objectId] );
    }

    /** @return bool */
    public function hasObjectRemoteId( $remoteId )
    {
        return isset( $this->objectRemoteIds[(string)$remoteId] );
    }

    /** @return bool */
    public function hasNodeId( $nodeId )
    {
        return isset( $this->nodes[(int)$nodeId] );
    }

    /** @return bool */
    public function hasNodeRemoteId( $remoteId )
    {
        return isset( $this->nodeRemoteIds[(string)$remoteId] );
    }

    /**
     * @param int $objectId
     * @return string|null the remote id of a dataset object
     */
    public function objectRemoteId( $objectId )
    {
        return $this->objects[(int)$objectId] ?? null;
    }

    /**
     * @param int $nodeId
     * @return string|null the remote id of a dataset node
     */
    public function nodeRemoteId( $nodeId )
    {
        return $this->nodes[(int)$nodeId] ?? null;
    }

    /** @return bool */
    public function isSeedNode( $nodeId )
    {
        return isset( $this->seedNodes[(int)$nodeId] );
    }

    /**
     * The Keep[] rule for class/attribute, or null.
     *
     * @param string $classIdentifier
     * @param string $attributeIdentifier
     * @return array|null array( 'mode' => 'always'|'seeds-only'|'nodes', 'nodes' => int[] )
     */
    public function keepRule( $classIdentifier, $attributeIdentifier )
    {
        $key = strtolower( $classIdentifier . '/' . $attributeIdentifier );

        return $this->keep[$key] ?? null;
    }

    /**
     * Whether the positive list keeps this value, and why.
     *
     * @param expMcpDatasetValue $value
     * @return string|null the reason ("Keep[class/attr]=always") or null
     */
    public function keepReason( expMcpDatasetValue $value )
    {
        $rule = $this->keepRule( $value->classIdentifier(), $value->attributeIdentifier() );
        if ( $rule === null )
        {
            return null;
        }
        $label = 'Keep[' . $value->classIdentifier() . '/' . $value->attributeIdentifier() . ']';
        if ( $rule['mode'] === 'always' )
        {
            return $label . '=always';
        }
        foreach ( $value->nodeIds() as $nodeId )
        {
            if ( $rule['mode'] === 'seeds-only' && $this->isSeedNode( $nodeId ) )
            {
                return $label . '=seeds-only';
            }
            if ( $rule['mode'] === 'nodes' && in_array( $nodeId, $rule['nodes'], true ) )
            {
                return $label . '=node';
            }
        }

        return null;
    }

    /**
     * Whether a keep-by-default datatype is still kept (`[Anonymize] KeepTypes[]`).
     *
     * @param string $datatype
     * @return bool
     */
    public function keepsType( $datatype )
    {
        $types = $this->setting( 'keep_types', null );
        if ( $types === null )
        {
            $types = expMcpDatasetKeepHandler::DEFAULT_TYPES;
        }

        return in_array( (string)$datatype, (array)$types, true );
    }

    /** @return int */
    public function maxPdfPages()
    {
        return max( 1, (int)$this->setting( 'max_pdf_pages', self::DEFAULT_MAX_PDF_PAGES ) );
    }

    /** @return int */
    public function maxImagePixels()
    {
        return max( 1, (int)$this->setting( 'max_image_pixels', self::DEFAULT_MAX_IMAGE_PIXELS ) );
    }

    /**
     * The placeholder file factory, or null without a staging directory.
     *
     * @return expMcpDatasetFileFactory|null
     */
    public function fileFactory()
    {
        if ( $this->fileFactory === null )
        {
            $dir = (string)$this->setting( 'staging_dir', '' );
            if ( $dir === '' )
            {
                return null;
            }
            $this->fileFactory = new expMcpDatasetFileFactory( $dir, $this->maxImagePixels() );
        }

        return $this->fileFactory;
    }

    /**
     * Attach a report (expMcpDatasetReport or anything with warn(),
     * clearTextAttribute() and cutRelation()).
     *
     * @param object|null $report
     */
    public function setReport( $report )
    {
        $this->report = is_object( $report ) ? $report : null;
    }

    /**
     * @param string $level    info, warning, error
     * @param string $code
     * @param string $location e.g. objects/12.json#attributes.body
     * @param string $message  fixed wording, never the value
     */
    public function note( $level, $code, $location, $message )
    {
        $this->notes[] = array(
            'level'    => (string)$level,
            'code'     => (string)$code,
            'location' => (string)$location,
            'message'  => (string)$message,
        );
        if ( $this->report !== null && method_exists( $this->report, 'warn' ) && $level !== 'info' )
        {
            $this->report->warn( (string)$code, (string)$message, array( 'location' => (string)$location ) );
        }
    }

    /**
     * An attribute that leaves the run unchanged. Counted per class/attribute.
     *
     * @param string $classIdentifier
     * @param string $attributeIdentifier
     * @param string $reason
     */
    public function recordClearText( $classIdentifier, $attributeIdentifier, $reason )
    {
        $key = $classIdentifier . '/' . $attributeIdentifier;
        if ( !isset( $this->clearText[$key] ) )
        {
            $this->clearText[$key] = array( 'attribute' => $key, 'reason' => (string)$reason, 'values' => 0 );
        }
        $this->clearText[$key]['values']++;
        if ( $this->report !== null && method_exists( $this->report, 'clearTextAttribute' ) )
        {
            $this->report->clearTextAttribute( $classIdentifier, $attributeIdentifier, $reason );
        }
    }

    /**
     * A relation, link or embed that was removed because its target is not
     * in the dataset.
     *
     * @param int    $fromObjectId
     * @param int    $toObjectId 0 when only a remote id is known
     * @param string $reason
     */
    public function cutRelation( $fromObjectId, $toObjectId, $reason )
    {
        $this->cutRelations[] = array( 'from' => (int)$fromObjectId, 'to' => (int)$toObjectId, 'reason' => (string)$reason );
        if ( $this->report !== null && method_exists( $this->report, 'cutRelation' ) )
        {
            $this->report->cutRelation( (int)$fromObjectId, (int)$toObjectId, (string)$reason );
        }
    }

    /** @return array[] */
    public function notes()
    {
        return $this->notes;
    }

    /** @return array[] class/attribute => array( attribute, reason, values ) */
    public function clearText()
    {
        return $this->clearText;
    }

    /** @return array[] */
    public function cutRelations()
    {
        return $this->cutRelations;
    }

    /**
     * @param string|array $rule
     * @return array
     */
    private static function normaliseKeep( $rule )
    {
        if ( is_array( $rule ) && isset( $rule['mode'] ) )
        {
            return array( 'mode' => (string)$rule['mode'], 'nodes' => array_map( 'intval', (array)( $rule['nodes'] ?? array() ) ) );
        }
        $rule = trim( (string)$rule );
        if ( $rule === 'seeds-only' )
        {
            return array( 'mode' => 'seeds-only', 'nodes' => array() );
        }
        if ( preg_match( '/^node:\s*([\d,\s]+)$/', $rule, $m ) )
        {
            return array( 'mode' => 'nodes', 'nodes' => array_values( array_map( 'intval', array_filter( preg_split( '/\s*,\s*/', trim( $m[1] ) ), 'strlen' ) ) ) );
        }

        if ( $rule === 'always' )
        {
            return array( 'mode' => 'always', 'nodes' => array() );
        }

        // Anything else keeps nothing: a typo must not widen the positive list.
        return array( 'mode' => 'nodes', 'nodes' => array() );
    }
}
