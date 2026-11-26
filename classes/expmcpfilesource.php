<?php
/**
 * Reads a file a caller names -- a local path or an http(s) URL -- into a
 * temporary file, for exp_content_write (file attributes, images in rich
 * text). Kernel-free: the settings, the temporary directory, the HTTP
 * transport and the DNS resolver are passed in.
 *
 * Everything is refused unless it is allowed:
 *
 *  - a local path only below [FileImport] AllowedDirectories[], compared
 *    after realpath() (no escape through "..", a symlink or a symlinked
 *    directory), a regular file only, read through the resolved path and
 *    checked again after opening (a swap between the check and the read is
 *    refused);
 *  - a URL only with scheme http or https, no user name or password, port
 *    80 or 443, a host on [FileImport] AllowedHosts[] ("example.org" exactly,
 *    "*.example.org" for its subdomains). The host is resolved here and EVERY
 *    address it resolves to must be public: private, loopback, link-local,
 *    multicast, shared, documentation and other reserved ranges are refused,
 *    for IPv4 and IPv6, including IPv4 addresses embedded in IPv6 (mapped,
 *    compatible, NAT64, 6to4). The connection is then pinned to the checked
 *    address (CURLOPT_RESOLVE), so a second DNS answer cannot redirect it.
 *    Redirects are not followed by curl but here, at most three, each hop
 *    checked like the first; https never downgrades to http. No proxy is
 *    used (it would resolve the host itself);
 *  - the size is capped ([FileImport] MaxBytes) while the bytes arrive, not
 *    after;
 *  - the type is sniffed from the content (finfo), never taken from the file
 *    name or a Content-Type header, and must be on the list of the target
 *    (image, file, media).
 *
 * Every refusal is an expMcpFileSourceException whose message names the
 * source and the reason. Temporary files live in a directory of their own
 * below the temporary directory given (the siteaccess's VarDir cache) and
 * are removed by release(), at the latest when the object is destroyed.
 */
class expMcpFileSourceException extends RuntimeException
{
    /** @var string short reason key: not_allowed, host_not_allowed, private_address, too_large, mime_not_allowed, ... */
    public $reason;

    public function __construct( $reason, $message )
    {
        parent::__construct( (string)$message );
        $this->reason = (string)$reason;
    }
}

/**
 * One HTTP GET without following redirects, connected to a given address.
 */
interface expMcpFileTransport
{
    /**
     * @param string   $url      the URL as requested (Host header, TLS name)
     * @param string   $host     its host name
     * @param int      $port     its port
     * @param string   $ip       the checked address to connect to
     * @param resource $sink     the body is written here
     * @param int      $maxBytes the transfer stops once more than this arrived
     * @param int      $timeout  seconds for the whole request
     * @return array 'status' => int, 'location' => string|null, 'bytes' => int, 'too_large' => bool, 'error' => string|null
     */
    public function get( $url, $host, $port, $ip, $sink, $maxBytes, $timeout );
}

/**
 * The transport of a real run: curl, pinned to the address, no redirects, no
 * proxy, no content decoding (a compressed body is not inflated beyond the cap).
 */
class expMcpCurlFileTransport implements expMcpFileTransport
{
    public function get( $url, $host, $port, $ip, $sink, $maxBytes, $timeout )
    {
        if ( !function_exists( 'curl_init' ) )
        {
            return array( 'status' => 0, 'location' => null, 'bytes' => 0, 'too_large' => false,
                          'error' => 'the PHP curl extension is not installed' );
        }
        $bytes    = 0;
        $tooLarge = false;
        $location = null;
        $handle   = curl_init( $url );
        $pinned   = strpos( $ip, ':' ) !== false ? '[' . $ip . ']' : $ip;
        $wrongIp  = null;
        $options  = array(
            // Both pin the connection: CONNECT_TO for whatever name curl
            // uses ("::" matches every host and port), RESOLVE for its DNS cache.
            CURLOPT_CONNECT_TO     => array( '::' . $pinned . ':' . (int)$port ),
            CURLOPT_RESOLVE        => array( $host . ':' . (int)$port . ':' . $pinned ),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY          => '',
            CURLOPT_NOPROXY        => '*',
            CURLOPT_CONNECTTIMEOUT => max( 1, min( 10, (int)$timeout ) ),
            CURLOPT_TIMEOUT        => max( 1, (int)$timeout ),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT      => 'expmcp-file-import',
            CURLOPT_HTTPGET        => true,
            CURLOPT_HEADERFUNCTION => static function ( $curl, $line ) use ( &$location )
            {
                if ( preg_match( '/^HTTP\//i', $line ) )
                {
                    $location = null;
                }
                elseif ( preg_match( '/^Location:\s*(.+?)\s*$/i', $line, $m ) )
                {
                    $location = $m[1];
                }
                return strlen( $line );
            },
            CURLOPT_WRITEFUNCTION  => static function ( $curl, $data ) use ( $sink, $maxBytes, &$bytes, &$tooLarge )
            {
                $length = strlen( $data );
                if ( $bytes + $length > $maxBytes )
                {
                    $tooLarge = true;
                    return 0; // aborts the transfer
                }
                $bytes += $length;
                return fwrite( $sink, $data ) === $length ? $length : 0;
            },
        );
        if ( defined( 'CURLOPT_PREREQFUNCTION' ) )
        {
            // PHP 8.4+ with curl 7.80+: the connected address is checked
            // after connecting and before the request is sent.
            $options[CURLOPT_PREREQFUNCTION] = static function ( $curl, $primaryIp ) use ( $ip, &$wrongIp )
            {
                if ( !self::sameIp( (string)$primaryIp, (string)$ip ) )
                {
                    $wrongIp = (string)$primaryIp;
                    return CURL_PREREQFUNC_ABORT;
                }
                return CURL_PREREQFUNC_OK;
            };
        }
        if ( defined( 'CURLOPT_PROTOCOLS_STR' ) )
        {
            $options[CURLOPT_PROTOCOLS_STR] = 'http,https';
        }
        else
        {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        curl_setopt_array( $handle, $options );
        $ok      = curl_exec( $handle );
        $status  = (int)curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );
        $error   = $ok === false && !$tooLarge ? curl_error( $handle ) : null;
        $primary = (string)curl_getinfo( $handle, CURLINFO_PRIMARY_IP );
        curl_close( $handle );
        // Checked again after the transfer (and the only check where the
        // pre-request callback does not exist): a body from another address
        // than the checked one is discarded.
        if ( $wrongIp === null && $primary !== '' && !self::sameIp( $primary, (string)$ip ) )
        {
            $wrongIp = $primary;
        }
        if ( $wrongIp !== null )
        {
            return array( 'status' => 0, 'location' => null, 'bytes' => 0, 'too_large' => false,
                          'error' => "connected to {$wrongIp}, not to the checked address {$ip}; the answer was discarded" );
        }
        if ( $primary === '' && $ok !== false )
        {
            return array( 'status' => 0, 'location' => null, 'bytes' => 0, 'too_large' => false,
                          'error' => 'the connected address could not be verified; the answer was discarded' );
        }

        return array( 'status' => $status, 'location' => $location, 'bytes' => $bytes, 'too_large' => $tooLarge,
                      'error' => $error !== null && $error !== '' ? $error : ( $ok === false && !$tooLarge ? 'the request failed' : null ) );
    }

    /**
     * Whether two textual addresses are the same address (IPv6 has many spellings).
     */
    public static function sameIp( $a, $b )
    {
        $x = @inet_pton( trim( (string)$a, '[]' ) );
        $y = @inet_pton( trim( (string)$b, '[]' ) );

        return $x !== false && $x === $y;
    }
}

class expMcpFileSource
{
    const TARGETS = array( 'image', 'file', 'media' );

    const DEFAULT_MAX_BYTES = 20971520;
    const DEFAULT_TIMEOUT   = 20;
    const MAX_REDIRECTS     = 3;
    const PORTS             = array( 80, 443 );

    /** The MIME types accepted per target when [FileImport] does not list its own. SVG and HTML never are. */
    const DEFAULT_MIME_TYPES = array(
        'image' => array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ),
        'file'  => array(
            'application/pdf', 'text/plain', 'text/csv', 'application/rtf', 'text/rtf', 'application/zip', 'application/epub+zip',
            'application/msword', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/vnd.oasis.opendocument.text', 'application/vnd.oasis.opendocument.spreadsheet',
            'application/vnd.oasis.opendocument.presentation',
            'image/jpeg', 'image/png', 'image/gif', 'image/webp',
        ),
        'media' => array( 'audio/mpeg', 'audio/ogg', 'audio/wav', 'audio/x-wav', 'audio/mp4', 'audio/x-m4a',
                          'video/mp4', 'video/webm', 'video/ogg', 'video/quicktime' ),
    );

    /** File name extensions by MIME type; the first is used when a name has none of them. */
    const EXTENSIONS = array(
        'image/jpeg' => array( 'jpg', 'jpeg', 'jpe' ), 'image/png' => array( 'png' ), 'image/gif' => array( 'gif' ),
        'image/webp' => array( 'webp' ), 'application/pdf' => array( 'pdf' ), 'text/plain' => array( 'txt', 'text' ),
        'text/csv' => array( 'csv' ), 'application/rtf' => array( 'rtf' ), 'text/rtf' => array( 'rtf' ),
        'application/zip' => array( 'zip' ), 'application/epub+zip' => array( 'epub' ), 'application/msword' => array( 'doc' ),
        'application/vnd.ms-excel' => array( 'xls' ), 'application/vnd.ms-powerpoint' => array( 'ppt' ),
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => array( 'docx' ),
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => array( 'xlsx' ),
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => array( 'pptx' ),
        'application/vnd.oasis.opendocument.text' => array( 'odt' ), 'application/vnd.oasis.opendocument.spreadsheet' => array( 'ods' ),
        'application/vnd.oasis.opendocument.presentation' => array( 'odp' ), 'audio/mpeg' => array( 'mp3' ),
        'audio/ogg' => array( 'ogg', 'oga' ), 'audio/wav' => array( 'wav' ), 'audio/x-wav' => array( 'wav' ),
        'audio/mp4' => array( 'm4a' ), 'audio/x-m4a' => array( 'm4a' ), 'video/mp4' => array( 'mp4', 'm4v' ),
        'video/webm' => array( 'webm' ), 'video/ogg' => array( 'ogv' ), 'video/quicktime' => array( 'mov' ),
    );

    /**
     * Ranges no source may resolve to. IPv4 as CIDR; IPv6 as CIDR, where
     * "v4:<offset>" marks a range whose last 32 bits (or bits from <offset>
     * on, for 6to4) are an IPv4 address that is checked in turn.
     */
    const BLOCKED_V4 = array(
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24',
        '192.0.2.0/24', '192.31.196.0/24', '192.52.193.0/24', '192.88.99.0/24', '192.168.0.0/16', '192.175.48.0/24',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    );
    const BLOCKED_V6 = array(
        '::/128', '::1/128', '100::/64', '64:ff9b:1::/48', '2001::/23', '2001:db8::/32', '3fff::/20', 'fc00::/7', 'fe80::/10',
        'fec0::/10', 'ff00::/8',
    );
    /** IPv6 ranges that carry an IPv4 address: prefix => bit offset of that address. */
    const EMBEDDED_V4 = array( '::ffff:0:0/96' => 96, '::/96' => 96, '64:ff9b::/96' => 96, '2002::/16' => 16 );

    /** @var list<string> real paths, each with a trailing slash */
    private $directories = array();

    /** @var list<string> */
    private $hosts = array();

    /** @var int */
    private $maxBytes;

    /** @var int */
    private $timeout;

    /** @var array<string, list<string>> */
    private $mimeTypes;

    /** @var string */
    private $tmpDir;

    /** @var expMcpFileTransport */
    private $transport;

    /** @var callable host => list of addresses */
    private $resolver;

    /** @var list<string> temporary directories to remove */
    private $created = array();

    /**
     * @param array  $config 'allowed_directories', 'allowed_hosts', 'max_bytes', 'timeout', 'mime_types' (target => list)
     * @param string $tmpDir where temporary files go (created when missing)
     */
    public function __construct( array $config, $tmpDir, ?expMcpFileTransport $transport = null, ?callable $resolver = null )
    {
        foreach ( (array)( $config['allowed_directories'] ?? array() ) as $dir )
        {
            $real = is_string( $dir ) && trim( $dir ) !== '' ? realpath( trim( $dir ) ) : false;
            if ( $real !== false && is_dir( $real ) )
            {
                $this->directories[] = rtrim( $real, '/' ) . '/';
            }
        }
        foreach ( (array)( $config['allowed_hosts'] ?? array() ) as $host )
        {
            $host = is_string( $host ) ? self::normalizeHost( $host ) : '';
            if ( $host !== '' )
            {
                $this->hosts[] = $host;
            }
        }
        $this->maxBytes  = isset( $config['max_bytes'] ) && (int)$config['max_bytes'] > 0 ? (int)$config['max_bytes'] : self::DEFAULT_MAX_BYTES;
        $this->timeout   = isset( $config['timeout'] ) && (int)$config['timeout'] > 0 ? (int)$config['timeout'] : self::DEFAULT_TIMEOUT;
        $this->mimeTypes = self::DEFAULT_MIME_TYPES;
        foreach ( self::TARGETS as $target )
        {
            $list = isset( $config['mime_types'][$target] ) ? array_values( array_filter( array_map( 'strval', (array)$config['mime_types'][$target] ), 'strlen' ) ) : array();
            if ( $list !== array() )
            {
                $this->mimeTypes[$target] = array_map( 'strtolower', $list );
            }
        }
        $this->tmpDir    = rtrim( (string)$tmpDir, '/' );
        $this->transport = $transport !== null ? $transport : new expMcpCurlFileTransport();
        $this->resolver  = $resolver !== null ? $resolver : array( __CLASS__, 'systemResolve' );
    }

    public function __destruct()
    {
        $this->release();
    }

    /**
     * The [FileImport] block of expmcp.ini.
     *
     * @param object $ini    an eZINI of expmcp.ini (hasVariable(), variable())
     * @param string $rootDir relative directories start here
     */
    public static function fromIni( $ini, $tmpDir, $rootDir, ?expMcpFileTransport $transport = null, ?callable $resolver = null )
    {
        $read = static function ( $key, $default ) use ( $ini )
        {
            return $ini->hasVariable( 'FileImport', $key ) ? $ini->variable( 'FileImport', $key ) : $default;
        };
        $dirs = array();
        foreach ( (array)$read( 'AllowedDirectories', array() ) as $dir )
        {
            $dir = trim( (string)$dir );
            if ( $dir !== '' )
            {
                $dirs[] = $dir[0] === '/' ? $dir : rtrim( (string)$rootDir, '/' ) . '/' . $dir;
            }
        }

        return new self( array(
            'allowed_directories' => $dirs,
            'allowed_hosts'       => (array)$read( 'AllowedHosts', array() ),
            'max_bytes'           => (int)$read( 'MaxBytes', 0 ),
            'timeout'             => (int)$read( 'TimeoutSeconds', 0 ),
            'mime_types'          => array(
                'image' => (array)$read( 'AllowedImageMimeTypes', array() ),
                'file'  => (array)$read( 'AllowedFileMimeTypes', array() ),
                'media' => (array)$read( 'AllowedMediaMimeTypes', array() ),
            ),
        ), $tmpDir, $transport, $resolver );
    }

    public function maxBytes()
    {
        return $this->maxBytes;
    }

    /**
     * @return list<string>
     */
    public function mimeTypes( $target )
    {
        return isset( $this->mimeTypes[$target] ) ? $this->mimeTypes[$target] : array();
    }

    /**
     * 'url' for an http(s) URL, 'path' for an absolute path, null otherwise.
     */
    public static function kind( $source )
    {
        $source = (string)$source;
        if ( preg_match( '#^https?://#i', $source ) )
        {
            return 'url';
        }

        return ( $source !== '' && $source[0] === '/' && strpos( $source, '//' ) !== 0 ) ? 'path' : null;
    }

    // ── checks without a download ────────────────────────────────────────────

    /**
     * Checks a source without downloading it or copying it: a local file is
     * read in place (size, type and sha1 are reported), a URL is checked up
     * to the resolved addresses.
     *
     * @return array 'kind', and for a path 'bytes', 'mime', 'sha1', 'filename'; for a URL 'host', 'addresses'
     * @throws expMcpFileSourceException
     */
    public function check( $source, $target )
    {
        $this->assertTarget( $target );
        $kind = self::kind( $source );
        if ( $kind === 'path' )
        {
            $real  = $this->allowedPath( $source );
            $size  = (int)filesize( $real );
            if ( $size > $this->maxBytes )
            {
                throw $this->tooLarge( $source, $size );
            }
            $mime = $this->assertMime( $source, $real, $target );

            return array( 'kind' => 'path', 'bytes' => $size, 'mime' => $mime, 'sha1' => (string)sha1_file( $real ),
                          'filename' => basename( $real ) );
        }
        if ( $kind === 'url' )
        {
            $target = $this->checkedUrl( $source );

            return array( 'kind' => 'url', 'host' => $target['host'], 'addresses' => $target['addresses'] );
        }

        throw self::refused( $source, 'not_allowed', 'not an absolute path or an http(s) URL' );
    }

    // ── fetch ────────────────────────────────────────────────────────────────

    /**
     * Copies a source into a temporary file named $filename (or the source's
     * own name), with the extension of its sniffed type.
     *
     * @return array 'path' (temporary file), 'filename', 'bytes', 'mime', 'sha1', 'kind'
     * @throws expMcpFileSourceException
     */
    public function fetch( $source, $target, $filename = null )
    {
        $this->assertTarget( $target );
        $kind = self::kind( $source );
        if ( $kind === null )
        {
            throw self::refused( $source, 'not_allowed', 'not an absolute path or an http(s) URL' );
        }
        $dir  = $this->newTempDir();
        $temp = $dir . '/download';
        $sink = fopen( $temp, 'xb' );
        if ( $sink === false )
        {
            throw self::refused( $source, 'tmp', 'the temporary file could not be created' );
        }
        try
        {
            $name = $kind === 'path' ? $this->copyLocal( $source, $sink ) : $this->download( $source, $sink );
        }
        finally
        {
            fclose( $sink );
        }

        $bytes = (int)filesize( $temp );
        if ( $bytes === 0 )
        {
            throw self::refused( $source, 'empty', 'the file is empty' );
        }
        if ( $bytes > $this->maxBytes )
        {
            throw $this->tooLarge( $source, $bytes );
        }
        $mime     = $this->assertMime( $source, $temp, $target );
        $filename = self::safeFilename( $filename !== null && $filename !== '' ? $filename : $name, $mime );
        $final    = $dir . '/' . $filename;
        if ( !rename( $temp, $final ) )
        {
            throw self::refused( $source, 'tmp', 'the temporary file could not be renamed' );
        }

        return array( 'path' => $final, 'filename' => $filename, 'bytes' => $bytes, 'mime' => $mime,
                      'sha1' => (string)sha1_file( $final ), 'kind' => $kind );
    }

    /**
     * Removes every temporary file of this instance.
     */
    public function release()
    {
        foreach ( $this->created as $dir )
        {
            foreach ( (array)@scandir( $dir ) as $entry )
            {
                if ( is_string( $entry ) && $entry !== '.' && $entry !== '..' && is_file( $dir . '/' . $entry ) )
                {
                    @unlink( $dir . '/' . $entry );
                }
            }
            @rmdir( $dir );
        }
        $this->created = array();
    }

    private function copyLocal( $source, $sink )
    {
        $real = $this->allowedPath( $source );
        $size = (int)filesize( $real );
        if ( $size > $this->maxBytes )
        {
            throw $this->tooLarge( $source, $size );
        }
        $in = @fopen( $real, 'rb' );
        if ( $in === false )
        {
            throw self::refused( $source, 'unreadable', 'the file cannot be read' );
        }
        try
        {
            // The path is resolved once more after opening: a symlink put in
            // place between the check and the open is refused.
            $opened = fstat( $in );
            $again  = realpath( (string)$source );
            $stat   = $again !== false ? @stat( $again ) : false;
            if ( $again !== $real || !is_array( $stat ) || !is_array( $opened )
                 || $stat['ino'] !== $opened['ino'] || $stat['dev'] !== $opened['dev'] )
            {
                throw self::refused( $source, 'changed', 'the file changed while it was opened' );
            }
            $copied = stream_copy_to_stream( $in, $sink, $this->maxBytes + 1 );
        }
        finally
        {
            fclose( $in );
        }
        if ( $copied === false )
        {
            throw self::refused( $source, 'unreadable', 'the file could not be copied' );
        }
        if ( $copied > $this->maxBytes )
        {
            throw $this->tooLarge( $source, $copied );
        }

        return basename( $real );
    }

    /**
     * GET with redirects followed by hand, each hop checked as the first.
     *
     * @return string the file name taken from the last URL's path
     */
    private function download( $source, $sink )
    {
        $url  = (string)$source;
        $hops = 0;
        while ( true )
        {
            $target = $this->checkedUrl( $url, $source );
            // The request goes to the URL rebuilt from the checked host
            // (lower case, no trailing dot), so the name curl sees is the
            // name the address was pinned for.
            $url = $target['url'];
            ftruncate( $sink, 0 );
            rewind( $sink );
            $answer = $this->transport->get( $url, $target['host'], $target['port'], $target['addresses'][0], $sink, $this->maxBytes, $this->timeout );
            if ( !empty( $answer['too_large'] ) )
            {
                throw $this->tooLarge( $source, null );
            }
            if ( isset( $answer['error'] ) && $answer['error'] !== null )
            {
                throw self::refused( $source, 'transfer', 'the download failed: ' . $answer['error'] );
            }
            $status = (int)( $answer['status'] ?? 0 );
            if ( in_array( $status, array( 301, 302, 303, 307, 308 ), true ) )
            {
                $location = isset( $answer['location'] ) ? trim( (string)$answer['location'] ) : '';
                if ( $location === '' )
                {
                    throw self::refused( $source, 'redirect', "HTTP {$status} without a Location" );
                }
                if ( ++$hops > self::MAX_REDIRECTS )
                {
                    throw self::refused( $source, 'redirect', 'more than ' . self::MAX_REDIRECTS . ' redirects' );
                }
                $next = self::resolveRedirect( $url, $location );
                if ( $next === null )
                {
                    throw self::refused( $source, 'redirect', 'a redirect to an unusable location' );
                }
                if ( stripos( $url, 'https://' ) === 0 && stripos( $next, 'https://' ) !== 0 )
                {
                    throw self::refused( $source, 'redirect', 'a redirect from https to http' );
                }
                $url = $next;
                continue;
            }
            if ( $status !== 200 )
            {
                throw self::refused( $source, 'http_status', "the server answered HTTP {$status}" );
            }
            $path = (string)parse_url( $url, PHP_URL_PATH );

            return rawurldecode( basename( $path ) );
        }
    }

    // ── policy ───────────────────────────────────────────────────────────────

    /**
     * The real path of an allowed local file.
     *
     * @throws expMcpFileSourceException
     */
    private function allowedPath( $source )
    {
        if ( $this->directories === array() )
        {
            throw self::refused( $source, 'not_allowed', 'local files are not allowed ([FileImport] AllowedDirectories[] is empty)' );
        }
        $source = (string)$source;
        if ( strpos( $source, "\0" ) !== false )
        {
            throw self::refused( $source, 'not_allowed', 'the path contains a NUL byte' );
        }
        $real = realpath( $source );
        if ( $real === false )
        {
            throw self::refused( $source, 'not_found', 'no such file' );
        }
        if ( !self::pathInside( $real, $this->directories ) )
        {
            throw self::refused( $source, 'path_not_allowed', 'the file is not below a directory of [FileImport] AllowedDirectories[] (after resolving links)' );
        }
        if ( !is_file( $real ) )
        {
            throw self::refused( $source, 'not_a_file', 'not a regular file' );
        }
        if ( !is_readable( $real ) )
        {
            throw self::refused( $source, 'unreadable', 'the file cannot be read' );
        }

        return $real;
    }

    /**
     * Whether $real (a resolved path) lies below one of $directories
     * (resolved, with a trailing slash).
     */
    public static function pathInside( $real, array $directories )
    {
        foreach ( $directories as $dir )
        {
            $dir = rtrim( (string)$dir, '/' ) . '/';
            if ( strpos( (string)$real, $dir ) === 0 && strlen( (string)$real ) > strlen( $dir ) )
            {
                return true;
            }
        }

        return false;
    }

    /**
     * Parses and checks a URL up to its resolved addresses.
     *
     * @return array 'host', 'port', 'addresses' (all checked, the first is connected to), 'url' (rebuilt
     *               from the normalized host, without fragment: what is requested)
     * @throws expMcpFileSourceException
     */
    private function checkedUrl( $url, $source = null )
    {
        $source = $source !== null ? $source : $url;
        $hop    = $url !== $source ? " (redirect to {$url})" : '';
        if ( $this->hosts === array() )
        {
            throw self::refused( $source, 'not_allowed', 'URLs are not allowed ([FileImport] AllowedHosts[] is empty)' );
        }
        if ( preg_match( '/[\x00-\x20\x7F]/', (string)$url ) )
        {
            throw self::refused( $source, 'bad_url', 'the URL contains spaces or control characters' . $hop );
        }
        $parts = parse_url( (string)$url );
        if ( !is_array( $parts ) || !isset( $parts['scheme'], $parts['host'] ) )
        {
            throw self::refused( $source, 'bad_url', 'not a valid URL' . $hop );
        }
        $scheme = strtolower( $parts['scheme'] );
        if ( $scheme !== 'http' && $scheme !== 'https' )
        {
            throw self::refused( $source, 'scheme_not_allowed', "scheme \"{$scheme}\" is not allowed, only http and https" . $hop );
        }
        if ( isset( $parts['user'] ) || isset( $parts['pass'] ) )
        {
            throw self::refused( $source, 'credentials', 'credentials in the URL are not allowed' . $hop );
        }
        $port = isset( $parts['port'] ) ? (int)$parts['port'] : ( $scheme === 'https' ? 443 : 80 );
        if ( !in_array( $port, self::PORTS, true ) )
        {
            throw self::refused( $source, 'port_not_allowed', "port {$port} is not allowed, only 80 and 443" . $hop );
        }
        $host = self::normalizeHost( $parts['host'] );
        if ( $host === '' )
        {
            throw self::refused( $source, 'bad_url', 'the host name is not valid (use ASCII/punycode)' . $hop );
        }
        if ( !self::hostAllowed( $host, $this->hosts ) )
        {
            throw self::refused( $source, 'host_not_allowed', "host not allowed: {$host} is not on [FileImport] AllowedHosts[]" . $hop );
        }
        $addresses = array_values( array_unique( array_map( 'strval', (array)call_user_func( $this->resolver, $host ) ) ) );
        if ( $addresses === array() )
        {
            throw self::refused( $source, 'unresolved', "the host {$host} does not resolve" . $hop );
        }
        foreach ( $addresses as $address )
        {
            if ( !self::isPublicIp( $address ) )
            {
                throw self::refused( $source, 'private_address', "resolves to a private or reserved address ({$host} → {$address})" . $hop );
            }
        }

        $hostPart = strpos( $host, ':' ) !== false ? '[' . $host . ']' : $host;
        $rebuilt  = $scheme . '://' . $hostPart . ( isset( $parts['port'] ) ? ':' . $port : '' )
                  . ( isset( $parts['path'] ) && $parts['path'] !== '' ? $parts['path'] : '/' )
                  . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );

        return array( 'host' => $host, 'port' => $port, 'addresses' => $addresses, 'url' => $rebuilt );
    }

    /**
     * Lower case, without a trailing dot and without the brackets of an IPv6
     * literal; '' for a name that is neither an address nor ASCII letters,
     * digits, dots and hyphens.
     */
    public static function normalizeHost( $host )
    {
        $host = rtrim( strtolower( trim( (string)$host ) ), '.' );
        if ( $host !== '' && $host[0] === '[' && substr( $host, -1 ) === ']' )
        {
            $host = substr( $host, 1, -1 );
        }
        if ( filter_var( $host, FILTER_VALIDATE_IP ) !== false )
        {
            return $host;
        }
        if ( strpos( $host, '*.' ) === 0 )
        {
            $rest = substr( $host, 2 );

            return preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $rest ) ? $host : '';
        }

        return preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $host ) ? $host : '';
    }

    /**
     * Whether $host is on the list: an entry equal to it, or "*.domain" for a
     * host that ends in ".domain" (not the domain itself).
     */
    public static function hostAllowed( $host, array $patterns )
    {
        $host = self::normalizeHost( $host );
        if ( $host === '' || strpos( $host, '*' ) !== false )
        {
            return false;
        }
        foreach ( $patterns as $pattern )
        {
            $pattern = self::normalizeHost( $pattern );
            if ( $pattern === '' )
            {
                continue;
            }
            if ( $pattern === $host )
            {
                return true;
            }
            if ( strpos( $pattern, '*.' ) === 0 && filter_var( $host, FILTER_VALIDATE_IP ) === false )
            {
                $suffix = substr( $pattern, 1 ); // ".domain"
                if ( strlen( $host ) > strlen( $suffix ) && substr( $host, -strlen( $suffix ) ) === $suffix )
                {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether an address is a public unicast address: false for every range
     * in BLOCKED_V4 / BLOCKED_V6, for IPv4 embedded in IPv6 when that IPv4
     * address is not public, and for anything that is no address.
     */
    public static function isPublicIp( $ip )
    {
        $ip     = (string)$ip;
        $binary = @inet_pton( $ip );
        if ( $binary === false || filter_var( $ip, FILTER_VALIDATE_IP ) === false )
        {
            return false;
        }
        if ( strlen( $binary ) === 4 )
        {
            foreach ( self::BLOCKED_V4 as $cidr )
            {
                if ( self::inRange( $binary, $cidr ) )
                {
                    return false;
                }
            }

            return true;
        }
        foreach ( self::EMBEDDED_V4 as $cidr => $offset )
        {
            if ( self::inRange( $binary, $cidr ) )
            {
                // ::/96 (IPv4-compatible) also holds ::, ::1 and the like;
                // the embedded address decides, and 0.0.0.0/8 is blocked.
                return self::isPublicIp( (string)inet_ntop( substr( $binary, intdiv( $offset, 8 ), 4 ) ) );
            }
        }
        foreach ( self::BLOCKED_V6 as $cidr )
        {
            if ( self::inRange( $binary, $cidr ) )
            {
                return false;
            }
        }

        return true;
    }

    private static function inRange( $binary, $cidr )
    {
        list( $network, $bits ) = explode( '/', $cidr );
        $net = inet_pton( $network );
        if ( $net === false || strlen( $net ) !== strlen( $binary ) )
        {
            return false;
        }
        $bits  = (int)$bits;
        $bytes = intdiv( $bits, 8 );
        if ( $bytes > 0 && substr( $binary, 0, $bytes ) !== substr( $net, 0, $bytes ) )
        {
            return false;
        }
        $rest = $bits % 8;
        if ( $rest === 0 )
        {
            return true;
        }
        $mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;

        return ( ord( $binary[$bytes] ) & $mask ) === ( ord( $net[$bytes] ) & $mask );
    }

    /**
     * The addresses a host resolves to (A and AAAA); an address is itself.
     *
     * @return list<string>
     */
    public static function systemResolve( $host )
    {
        if ( filter_var( $host, FILTER_VALIDATE_IP ) !== false )
        {
            return array( $host );
        }
        $addresses = array();
        $records   = @dns_get_record( $host, DNS_A | DNS_AAAA );
        foreach ( is_array( $records ) ? $records : array() as $record )
        {
            if ( isset( $record['ip'] ) )
            {
                $addresses[] = $record['ip'];
            }
            if ( isset( $record['ipv6'] ) )
            {
                $addresses[] = $record['ipv6'];
            }
        }
        // The system resolver as well: it also reads /etc/hosts, which a
        // connection by name would use.
        $v4 = @gethostbynamel( $host );
        foreach ( is_array( $v4 ) ? $v4 : array() as $address )
        {
            $addresses[] = $address;
        }

        return array_values( array_unique( $addresses ) );
    }

    /**
     * The absolute URL a Location header points to, or null.
     */
    public static function resolveRedirect( $base, $location )
    {
        $location = trim( (string)$location );
        if ( preg_match( '#^[a-z][a-z0-9+.-]*:#i', $location ) )
        {
            return $location;
        }
        $parts = parse_url( (string)$base );
        if ( !is_array( $parts ) || !isset( $parts['scheme'], $parts['host'] ) )
        {
            return null;
        }
        if ( strpos( $location, '//' ) === 0 )
        {
            return $parts['scheme'] . ':' . $location;
        }
        $origin = $parts['scheme'] . '://' . ( strpos( $parts['host'], ':' ) !== false ? '[' . $parts['host'] . ']' : $parts['host'] )
                . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
        if ( $location === '' )
        {
            return null;
        }
        if ( $location[0] === '/' )
        {
            return $origin . $location;
        }
        if ( $location[0] === '?' )
        {
            return $origin . ( $parts['path'] ?? '/' ) . $location;
        }
        $path = isset( $parts['path'] ) ? $parts['path'] : '/';
        $dir  = substr( $path, 0, (int)strrpos( $path, '/' ) + 1 );
        $segments = array();
        foreach ( explode( '/', $dir . $location ) as $segment )
        {
            if ( $segment === '..' )
            {
                array_pop( $segments );
            }
            elseif ( $segment !== '.' )
            {
                $segments[] = $segment;
            }
        }
        $joined = implode( '/', $segments );

        return $origin . ( $joined !== '' && $joined[0] === '/' ? '' : '/' ) . $joined;
    }

    // ── type and name ────────────────────────────────────────────────────────

    /**
     * The sniffed MIME type, when the target accepts it.
     *
     * @throws expMcpFileSourceException
     */
    private function assertMime( $source, $file, $target )
    {
        $mime = self::sniff( $file );
        if ( $mime === null )
        {
            throw self::refused( $source, 'mime_unknown', 'the file type could not be determined' );
        }
        if ( !in_array( $mime, $this->mimeTypes( $target ), true ) )
        {
            throw self::refused( $source, 'mime_not_allowed', "mime not allowed: {$mime} is not accepted for {$target} attributes" );
        }

        return $mime;
    }

    /**
     * The MIME type of a file's content (finfo), or null.
     */
    public static function sniff( $file )
    {
        if ( !class_exists( 'finfo' ) )
        {
            return null;
        }
        $info = new finfo( FILEINFO_MIME_TYPE );
        $mime = @$info->file( (string)$file );

        return is_string( $mime ) && $mime !== '' ? strtolower( $mime ) : null;
    }

    /**
     * A file name that is safe to store: the base name, without control
     * characters, path separators, "|" (the field separator of the image
     * datatype's string form) and leading dots, at most 120 characters, with
     * an extension that fits the MIME type (appended when it does not; ".bin"
     * for a type without a known extension).
     */
    public static function safeFilename( $name, $mime )
    {
        $name = str_replace( '\\', '/', (string)$name );
        $name = basename( $name );
        $name = preg_replace( '/[\x00-\x1F\x7F|\/:*?"<>]+/u', '_', $name );
        $name = ltrim( trim( (string)$name ), '.' );
        if ( !mb_check_encoding( $name, 'UTF-8' ) )
        {
            $name = '';
        }
        // A type without a known extension (one an administrator added)
        // gets the neutral ".bin": the caller's extension is never kept on
        // its own, so a name like "x.php" cannot survive.
        $extensions = isset( self::EXTENSIONS[$mime] ) ? self::EXTENSIONS[$mime] : array( 'bin' );
        $dot        = strrpos( $name, '.' );
        $extension  = $dot !== false ? strtolower( substr( $name, $dot + 1 ) ) : '';
        $base       = $dot !== false ? substr( $name, 0, $dot ) : $name;
        if ( !in_array( $extension, $extensions, true ) )
        {
            $base      = $name;
            $extension = $extensions[0];
        }
        $base = mb_substr( $base, 0, 120, 'UTF-8' );
        if ( $base === '' )
        {
            $base = 'file';
        }

        return $base . '.' . $extension;
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function assertTarget( $target )
    {
        if ( !in_array( $target, self::TARGETS, true ) )
        {
            throw new InvalidArgumentException( "Unknown file target '{$target}'." );
        }
    }

    private function newTempDir()
    {
        if ( !is_dir( $this->tmpDir ) && !@mkdir( $this->tmpDir, 0700, true ) && !is_dir( $this->tmpDir ) )
        {
            throw new expMcpFileSourceException( 'tmp', "The temporary directory {$this->tmpDir} cannot be created." );
        }
        $dir = $this->tmpDir . '/' . bin2hex( random_bytes( 12 ) );
        if ( !@mkdir( $dir, 0700 ) )
        {
            throw new expMcpFileSourceException( 'tmp', "A temporary directory below {$this->tmpDir} cannot be created." );
        }
        $this->created[] = $dir;

        return $dir;
    }

    private function tooLarge( $source, $bytes )
    {
        return self::refused( $source, 'too_large', 'too large: ' . ( $bytes !== null ? "{$bytes} bytes, " : '' )
                                                  . "more than [FileImport] MaxBytes ({$this->maxBytes})" );
    }

    private static function refused( $source, $reason, $message )
    {
        // A user name or password in a URL is never repeated in the answer.
        $shown = preg_replace( '#^([a-z][a-z0-9+.-]*://)[^/?\#@]*@#i', '$1[credentials]@', (string)$source );

        return new expMcpFileSourceException( $reason, "source '{$shown}': {$message}" );
    }
}
