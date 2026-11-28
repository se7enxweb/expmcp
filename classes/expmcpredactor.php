<?php
/**
 * Redacts secrets in everything an expmcp tool returns.
 *
 * **Why it exists.** Whatever a tool returns ends up verbatim in the context
 * of the language model that called it — and from there in session logs,
 * summaries and tickets. Before this class existed, `exp_ini_resolve` printed
 * the production `ApiKey`, `SearchServerUserPass`, application secrets and
 * the database password in clear text; `exp_content_get` on a user object
 * printed the password hash (`eZUserType::toString()` is
 * `login|email|hash|hash_type|enabled`); `exp_log_tail` printed every line an
 * auth header or a `password=` had left in the log.
 *
 * **Where it sits.** `expMcpToolBase::guard()` sends every result and every
 * error message through here. Every public `run*` method of a tool goes
 * through `guard()`, and every registered handler calls such a method —
 * `ExpMcpRedactionCoverageTest` fails when a tool returns output past this
 * path. Tools that know the structure of their answer better
 * (`exp_ini_resolve`, `exp_content_get`, `exp_log_tail`) redact on their own
 * as well; the central place is the safety net underneath, not a substitute.
 *
 * **What is redacted.**
 *   1. Values under a key whose name looks like a secret (`isSecretName()`,
 *      list in SECRET_NAME_SUFFIXES). For arrays every leaf on its own; keys
 *      and shape stay.
 *   2. The `value` of an entry whose `setting`/`element`/`identifier`/
 *      `name`/`field` carries such a name — that is how `exp_ini_resolve`
 *      and `exp_content_get` return name and value.
 *   3. In every string: credentials in URLs (`scheme://user:pass@host`),
 *      `Authorization:` headers, `Bearer …`, `Cookie:`, agent tokens, JWTs, bcrypt/argon2
 *      hashes, PEM keys and `name=value` / `name: value` /
 *      `"name": "value"` / `[name] => value` with a secret name.
 *
 * A redacted value becomes `[redacted: set, n chars]` or
 * `[redacted: empty]` — the length tells whether the value is plausible and
 * gives nothing of it away. No prefix, no suffix, no hash of the value.
 *
 * **There is no switch to turn this off.** No tool parameter, no INI
 * setting. The INI can only *extend* the list
 * (`[RedactionSettings] AdditionalSecretNames[]`); the only exceptions are
 * the ones written here in the code and seen in review. Whoever really needs
 * a value reads the INI on disk.
 */
class expMcpRedactor
{
    /**
     * A name counts as secret when — lower-cased and stripped of everything
     * but letters and digits — it ends in one of these pieces. `key` covers
     * `ApiKey`, `APIKey`, `PrivateKey`, `X-Api-Key`, `api_key`; `pass` also
     * `SearchServerUserPass`, `salt` also `PasswordSalt`, `passphrase` also
     * `JWT_PASSPHRASE`.
     *
     * To extend: add here (applies everywhere) or per installation with
     * `[RedactionSettings] AdditionalSecretNames[]` in expmcp.ini.
     */
    const SECRET_NAME_SUFFIXES = array(
        'key',
        'secret',
        'password',
        'passwd',
        'pwd',
        'pass',
        'token',
        'credential',
        'credentials',
        'authorization',
        'passwordhash',
        'salt',
        'passphrase',
        'cookie',
        'sessid',
        'dsn',
    );

    /**
     * Names that end in a secret piece and still carry no secret — each
     * entry checked against a real installation. Here and only here; the INI
     * cannot exempt anything.
     */
    const NON_SECRET_NAMES = array(
        'charspertoken',            // ezfindrag.ini: characters per token, a number
        'iedisablewithpassword',    // site.ini: list of class IDs
        'policylistchangepassword', // role.ini: policy list user/password
        'ezformtoken',              // name of the extension in load lists
        'prompttokens',             // usage figures from a language model's answer
        'completiontokens',
        'totaltokens',
    );

    /**
     * Endings that contain a secret piece without being one. A public key
     * is public; `bypass` ends in `pass`.
     */
    const NON_SECRET_SUFFIXES = array(
        'publickey',
        'bypass',
        'maxtokens',   // MaxTokens, PlanMaxTokens: limits in ezfindrag.ini/ezai.ini
    );

    /**
     * Keys under which an entry carries the *name* of the value next to it
     * (rule 2).
     */
    const NAME_CARRIERS = array( 'setting', 'element', 'identifier', 'name', 'field', 'attribute_identifier' );

    /**
     * Patterns for free text, in this order. The whole value is always
     * replaced, never a part: nothing is left by which the value could be
     * recognised or completed. The one exception is the agent token, which
     * keeps its public prefix.
     */
    const TEXT_PATTERNS = array(
        // PEM blocks first, before the line patterns take them apart.
        '#-----BEGIN ([A-Z0-9 ]*)PRIVATE KEY(?: BLOCK)?-----.*?(?:-----END \1PRIVATE KEY(?: BLOCK)?-----|$)#s' => '[redacted private key]',
        // Credentials in URLs are not handled here but in redactUrlUserinfo():
        // "up to the last @" needs a decision, not a pattern.
        // Auth and cookie headers: the whole rest of the line.
        '#\b((?:proxy-)?authorization|set-cookie|cookie)(\s*[:=]\s*)[^\r\n"\'}]+#i' => '$1$2[redacted]',
        // Agent token (`expmcp_<8-char prefix>_<secret>`): the prefix names the
        // token in the token list and stays, the secret goes.
        '#(expmcp_[a-z0-9]{8}_)[A-Za-z0-9_-]{8,}#' => '$1[redacted]',
        // Bearer token without a header in front.
        '#\bBearer\s+[A-Za-z0-9\-._~+/]+=*#i' => 'Bearer [redacted]',
        // JWT (header and payload both start with "{" → eyJ).
        '#\beyJ[A-Za-z0-9_-]+\.eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*#' => '[redacted jwt]',
        // Password hashes with an identifier ($2y$…, $argon2id$…). The md5
        // hashes of the old eZ hash types look like any remote_id and cannot
        // be recognised here; exp_content_get redacts those at the source.
        '#\$(?:2[abxy]|argon2(?:id|i|d)?)\$[^\s|"\',;]+#' => '[redacted hash]',
    );

    /**
     * A private key spanning several lines (redactLines()).
     */
    const PEM_REDACTED = '[redacted private key]';
    const PEM_BEGIN    = '#-----BEGIN [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----#';
    const PEM_END      = '#-----END [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----#';

    /**
     * Personal data in free text ([Privacy] RedactPersonalData). Unlike the
     * secret patterns above these run only when the tool asks for them
     * (redactPersonalText()), because the setting can turn them off.
     */
    const EMAIL_REDACTED = '[redacted email]';
    const IP_REDACTED    = '[redacted ip]';

    /**
     * An e-mail address. The domain needs a dot and a top-level part of
     * letters; "name@2x.png" style file names are let through by
     * redactEmails(), see EMAIL_FILE_SUFFIXES.
     */
    const EMAIL_PATTERN = '#(?<![A-Za-z0-9._%+\-])[A-Za-z0-9._%+\-]+@[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?)*\.([A-Za-z]{2,})(?![A-Za-z0-9\-])#';

    /**
     * The same for Unicode text: letters of any script in the local part
     * and the domain (an IDN such as "anna@müller.de", "jürgen.x@schule.de"),
     * a punycode top-level part ("xn--p1ai"), and the "@" also URL-encoded
     * as "%40". Used when the text is valid UTF-8; EMAIL_PATTERN (plus
     * "%40") otherwise.
     */
    const EMAIL_PATTERN_UNICODE = '#(?<![\p{L}\p{M}\p{N}._%+\-])[\p{L}\p{M}\p{N}._%+\-]+?(?:@|%40)[\p{L}\p{N}](?:[\p{L}\p{M}\p{N}\-]*[\p{L}\p{M}\p{N}])?(?:\.[\p{L}\p{N}](?:[\p{L}\p{M}\p{N}\-]*[\p{L}\p{M}\p{N}])?)*\.(\p{L}{2,}|xn--[A-Za-z0-9\-]+)(?![\p{L}\p{M}\p{N}\-])#iu';

    /** Retina image names ("icon@2x.png") look like addresses and are none. */
    const EMAIL_FILE_SUFFIXES = array( 'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'avif', 'pdf' );

    /** IPv4, each octet 0-255; not part of a longer dotted number or a word ("v1.2.3.4"). */
    const IPV4_PATTERN = '#(?<![\w.])(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(?!\d|\.\d)#';

    /**
     * IPv6: all eight groups, or the compressed form with "::". A
     * compressed match without any digit ("Face::add", a PHP static call
     * made of hex letters) is no address and is left alone in
     * redactIpAddresses(); times ("10:55:12") never match, they have
     * neither eight groups nor "::".
     */
    const IPV6_PATTERN = '#(?<![\w:])(?:(?:[0-9A-Fa-f]{1,4}:){7}[0-9A-Fa-f]{1,4}|(?:[0-9A-Fa-f]{1,4}(?::[0-9A-Fa-f]{1,4}){0,6})?::(?:[0-9A-Fa-f]{1,4}(?::[0-9A-Fa-f]{1,4}){0,6})?)(?![\w:])#';

    /**
     * Password hashes of the old eZ hash types: md5 (32 hex), sha1 (40),
     * sha256 (64). Outside a known field they cannot be told from a
     * remote_id, so this is only applied to a user account value.
     */
    const LEGACY_HASH_PATTERN = '#(?<![0-9A-Fa-f])(?:[0-9A-Fa-f]{64}|[0-9A-Fa-f]{40}|[0-9A-Fa-f]{32})(?![0-9A-Fa-f])#';

    /** @var string[] */
    private $suffixes;

    /**
     * @param string[] $additionalSuffixes From `[RedactionSettings]
     *        AdditionalSecretNames[]`; extends the list, never shortens it.
     */
    public function __construct( array $additionalSuffixes = array() )
    {
        $suffixes = self::SECRET_NAME_SUFFIXES;
        foreach ( $additionalSuffixes as $suffix )
        {
            $normalised = self::normalise( (string)$suffix );
            if ( $normalised !== '' )
            {
                $suffixes[] = $normalised;
            }
        }

        $this->suffixes = array_values( array_unique( $suffixes ) );
    }

    /**
     * Builds the redactor from expmcp.ini. Without the block, only with the
     * built-in list — missing configuration never means "redact less".
     */
    public static function fromIni( eZINI $ini )
    {
        $extra = array();
        if ( $ini->hasVariable( 'RedactionSettings', 'AdditionalSecretNames' ) )
        {
            $extra = (array)$ini->variable( 'RedactionSettings', 'AdditionalSecretNames' );
        }

        return new self( $extra );
    }

    /**
     * @param string|int $name
     */
    public function isSecretName( $name )
    {
        if ( !is_string( $name ) )
        {
            return false;
        }

        $normalised = self::normalise( $name );
        if ( $normalised === '' || in_array( $normalised, self::NON_SECRET_NAMES, true ) )
        {
            return false;
        }

        foreach ( self::NON_SECRET_SUFFIXES as $suffix )
        {
            if ( str_ends_with( $normalised, $suffix ) )
            {
                return false;
            }
        }

        // Plurals count too: Keys, Tokens, Passwords.
        $singular = str_ends_with( $normalised, 's' ) ? substr( $normalised, 0, -1 ) : $normalised;

        foreach ( $this->suffixes as $suffix )
        {
            if ( str_ends_with( $normalised, $suffix ) || str_ends_with( $singular, $suffix ) )
            {
                return true;
            }
        }

        return false;
    }

    /**
     * Replaces a value by its description. Arrays keep keys and shape, every
     * leaf is replaced on its own. Booleans stay: they say nothing the
     * description would not say as well.
     */
    public function mask( $value )
    {
        if ( is_array( $value ) )
        {
            $masked = array();
            foreach ( $value as $k => $v )
            {
                $masked[$k] = $this->mask( $v );
            }

            return $masked;
        }

        if ( is_object( $value ) )
        {
            return $this->mask( self::toArray( $value ) );
        }

        if ( is_bool( $value ) )
        {
            return $value;
        }

        if ( $value === null || $value === '' )
        {
            return '[redacted: empty]';
        }

        return sprintf( '[redacted: set, %d chars]', mb_strlen( (string)$value ) );
    }

    /**
     * The central redaction: runs over a whole tool answer.
     *
     * @return mixed The same shape, with redacted values.
     */
    public function redact( $data )
    {
        if ( is_object( $data ) )
        {
            $data = self::toArray( $data );
        }

        if ( is_string( $data ) )
        {
            return $this->redactText( $data );
        }

        if ( !is_array( $data ) )
        {
            return $data;
        }

        // A tool that has redacted on its own marks that with
        // `redacted => true` (strictly bool: an INI or a log only yields a
        // string, so the marker cannot be smuggled in). The origin
        // (defined_in, origins) then stays readable instead of the file path
        // being masked as a secret.
        $selfRedacted = ( $data['redacted'] ?? null ) === true;

        $namedSecret = false;
        if ( !$selfRedacted && array_key_exists( 'value', $data ) )
        {
            foreach ( self::NAME_CARRIERS as $carrier )
            {
                if ( isset( $data[$carrier] ) && $this->isSecretName( $data[$carrier] ) )
                {
                    $namedSecret = true;
                    break;
                }
            }
        }

        $result = array();
        foreach ( $data as $key => $value )
        {
            if ( $namedSecret && $key === 'value' )
            {
                $result[$key] = $this->mask( $value );
                continue;
            }

            if ( $this->isSecretName( $key )
                 && !( is_array( $value ) && ( $value['redacted'] ?? null ) === true ) )
            {
                $result[$key] = $this->mask( $value );
                continue;
            }

            $result[$key] = $this->redact( $value );
        }

        return $result;
    }

    /**
     * Redacts secrets in free text: log lines, error messages, URLs, raw
     * Solr responses.
     */
    public function redactText( $text )
    {
        $text = (string)$text;
        if ( $text === '' )
        {
            return $text;
        }

        foreach ( self::TEXT_PATTERNS as $pattern => $replacement )
        {
            $text = self::failClosed( preg_replace( $pattern, $replacement, $text ) );
        }

        $text = $this->redactUrlUserinfo( $text );

        return $this->redactNamedValues( $text );
    }

    /**
     * Redacts a sequence of lines that belong together (a log window).
     * Unlike redactText() line by line, this carries state across the lines:
     * a private key spans many lines, and only the first carries the BEGIN.
     * If the window cuts into a block — the BEGIN lies before it, the END
     * inside —, everything before the END belongs to the block.
     *
     * @param iterable<string> $lines
     * @return string[]
     */
    public function redactLines( $lines )
    {
        $result = array();
        $inPem  = false;

        foreach ( $lines as $line )
        {
            $wasInPem = $inPem;
            $redacted = $this->redactLine( (string)$line, $inPem );

            if ( !$wasInPem && self::endsPemBlock( (string)$line ) && !self::beginsPemBlock( (string)$line ) )
            {
                // END without BEGIN in the window: everything before was key body.
                foreach ( $result as $k => $unused )
                {
                    $result[$k] = self::PEM_REDACTED;
                }
                $redacted = self::PEM_REDACTED . $this->redactText( self::afterPemEnd( (string)$line ) );
            }

            $result[] = $redacted;
        }

        return $result;
    }

    /**
     * One line from a stream, with the caller's PEM state. For readers that
     * walk a file from the start line by line and do not keep everything in
     * memory (exp_log_tail with a filter).
     *
     * @param bool $inPem State before the line; set to the state after it.
     */
    public function redactLine( $line, &$inPem )
    {
        $line = (string)$line;

        if ( $inPem )
        {
            if ( !self::endsPemBlock( $line ) )
            {
                return self::PEM_REDACTED;
            }

            $inPem = false;

            return self::PEM_REDACTED . $this->redactText( self::afterPemEnd( $line ) );
        }

        if ( self::beginsPemBlock( $line ) )
        {
            // If a block starts here that does not end on this line, the
            // state carries on. The TEXT_PATTERN redacts the line from the
            // BEGIN to its end anyway.
            $inPem = preg_match( '#-----BEGIN ([A-Z0-9 ]*)PRIVATE KEY(?: BLOCK)?-----.*?-----END \1PRIVATE KEY(?: BLOCK)?-----#s', $line ) !== 1;
        }

        return $this->redactText( $line );
    }

    // ── Personal data ([Privacy] RedactPersonalData) ─────────────────────────

    /**
     * E-mail addresses in free text become "[redacted email]".
     */
    public function redactEmails( $text )
    {
        $text = (string)$text;
        if ( !str_contains( $text, '@' ) && stripos( $text, '%40' ) === false )
        {
            return $text;
        }

        // Unicode-aware where the text allows it (/u fails on invalid
        // UTF-8, which would black out the whole text); otherwise the ASCII
        // pattern, with a URL-encoded "@" read as one.
        $pattern = preg_match( '//u', $text ) === 1
            ? self::EMAIL_PATTERN_UNICODE
            : str_replace( '+@[', '+?(?:@|%40)[', self::EMAIL_PATTERN ) . 'i';

        return self::failClosed( preg_replace_callback(
            $pattern,
            static function ( array $m ) {
                return in_array( strtolower( $m[1] ), self::EMAIL_FILE_SUFFIXES, true ) ? $m[0] : self::EMAIL_REDACTED;
            },
            $text
        ) );
    }

    /**
     * IPv4 and IPv6 addresses in free text become "[redacted ip]". IPv4
     * first: an IPv4-mapped address ("::ffff:192.0.2.1") would otherwise be
     * cut by the IPv6 pattern at the first dot.
     */
    public function redactIpAddresses( $text )
    {
        $text = self::failClosed( preg_replace( self::IPV4_PATTERN, self::IP_REDACTED, (string)$text ) );
        if ( !str_contains( $text, ':' ) )
        {
            return $text;
        }

        return self::failClosed( preg_replace_callback(
            self::IPV6_PATTERN,
            static function ( array $m ) {
                $compressed = str_contains( $m[0], '::' );

                return ( $compressed && !preg_match( '#\d#', $m[0] ) ) ? $m[0] : self::IP_REDACTED;
            },
            $text
        ) );
    }

    /**
     * E-mail and IP addresses in free text (log lines).
     */
    public function redactPersonalText( $text )
    {
        return $this->redactIpAddresses( $this->redactEmails( $text ) );
    }

    /**
     * A message that leaves the server outside a tool answer (an error
     * message, stderr): secrets always, e-mail and IP addresses as well
     * when $personal ([Privacy] RedactPersonalData) is on.
     */
    public function redactMessage( $text, $personal )
    {
        $text = $this->redactText( (string)$text );

        return $personal ? $this->redactPersonalText( $text ) : $text;
    }

    /**
     * E-mail addresses in every string of a structure (Solr documents);
     * keys and shape stay.
     */
    public function redactEmailsDeep( $data )
    {
        if ( is_string( $data ) )
        {
            return $this->redactEmails( $data );
        }
        if ( is_array( $data ) )
        {
            foreach ( $data as $key => $value )
            {
                $data[$key] = $this->redactEmailsDeep( $value );
            }
        }

        return $data;
    }

    /**
     * The text form of a user account attribute (eZUserType::toString():
     * "login|email|password_hash|hash_type|enabled").
     *
     * The hash position is always masked, whatever it holds, and so is any
     * md5/sha1/sha256 hex string elsewhere in the value (a value in another
     * layout, an import format that moved the field). With $personal
     * ([Privacy] RedactPersonalData) the login becomes "[redacted]" and the
     * e-mail "[redacted email]"; hash type and enabled flag stay, they say
     * nothing about the person.
     */
    public function redactUserAccount( $value, $personal )
    {
        $parts = explode( '|', (string)$value );

        foreach ( $parts as $i => $part )
        {
            if ( $i === 2 && count( $parts ) >= 3 )
            {
                $parts[$i] = $this->mask( $part );
                continue;
            }
            if ( preg_match( self::LEGACY_HASH_PATTERN, $part ) )
            {
                $parts[$i] = self::failClosed( preg_replace_callback(
                    self::LEGACY_HASH_PATTERN,
                    function ( array $m ) {
                        return $this->mask( $m[0] );
                    },
                    $part
                ) );
            }
        }

        if ( $personal )
        {
            if ( count( $parts ) >= 3 )
            {
                $parts[0] = $parts[0] === '' ? '' : '[redacted]';
                $parts[1] = $parts[1] === '' ? '' : self::EMAIL_REDACTED;
            }
            else
            {
                // Not the known layout: no position is safe to keep.
                $parts = array_map( array( $this, 'redactEmails' ), $parts );
            }
        }

        return implode( '|', $parts );
    }

    /**
     * Whether a value is a bare md5/sha1/sha256 hex string.
     */
    public static function isLegacyHash( $value )
    {
        return is_string( $value ) && preg_match( '#^(?:[0-9A-Fa-f]{64}|[0-9A-Fa-f]{40}|[0-9A-Fa-f]{32})$#', $value ) === 1;
    }

    private static function beginsPemBlock( $line )
    {
        return preg_match( self::PEM_BEGIN, $line ) === 1;
    }

    private static function endsPemBlock( $line )
    {
        return preg_match( self::PEM_END, $line ) === 1;
    }

    private static function afterPemEnd( $line )
    {
        $parts = preg_split( self::PEM_END, $line, 2 );

        return is_array( $parts ) && isset( $parts[1] ) ? $parts[1] : '';
    }

    /**
     * Credentials in URLs: `scheme://user:pass@host`, `scheme://token@host`,
     * also JSON-escaped (`https:\/\/…`, as it appears in ezfindrag logs).
     *
     * An earlier version ended the credentials at the first `/`, `@` or `?`
     * — a password containing `/` or `@` stayed wholly or partly visible. By
     * RFC 3986 a password *must not* contain these characters raw, but in a
     * DSN it does anyway. So the rule is now: up to the **last** `@` of the
     * token, as soon as there is a `:` before the first `/` that does not
     * start a port number (`host:8983/…`), or the token has no path at all.
     * Otherwise (`https://host/wiki/@-sign`, `…?q=a@b.de`) the `@` is part of
     * path or query, and only what stands before the first `/` up to an `@`
     * is redacted.
     *
     * Known gap: a password made only of digits that then contains a `/`
     * (`user:12/34@db`) looks like a port and stays visible. Conversely,
     * `u:p@host:8080/x@y` is redacted up to the second `@` — too much, not
     * too little.
     */
    private function redactUrlUserinfo( $text )
    {
        return self::failClosed( preg_replace_callback(
            '#\b([a-z][a-z0-9+.\-]*:(?:\\\\?/){2})([^\s"\'<>]*)@#i',
            static function ( array $m ) {
                $candidate = $m[2];

                if ( str_starts_with( $candidate, '[redacted' ) )
                {
                    return $m[0];
                }

                $split     = preg_split( '#\\\\?/|[?\#]#', $candidate, 2 );
                $authority = is_array( $split ) ? $split[0] : $candidate;
                $hasPath   = $authority !== $candidate;

                $colon       = strpos( $authority, ':' );
                $passwordish = $colon !== false && !preg_match( '#^[^:@]*:\d+$#', $authority );

                if ( !$hasPath || $passwordish )
                {
                    return $m[1] . '[redacted]@';
                }

                $at = strrpos( $authority, '@' );
                if ( $at === false )
                {
                    return $m[0];
                }

                return $m[1] . '[redacted]' . substr( $candidate, $at ) . '@';
            },
            $text
        ) );
    }

    /**
     * name=value, name: value, "name": "value", 'name' => 'value',
     * [name] => value, \"name\":\"value\" — redacted only when the name
     * looks like a secret. isSecretName() decides, so that list and
     * exceptions are the same for text and structure.
     *
     * An earlier version was a single preg_replace_callback whose pattern
     * swallowed the value as well — even for a harmless name. In
     * `{"msg":"password=\"x\""}`, `"msg":` consumed the string up to the
     * first `"` and `password=` never got a match of its own. Now the pattern
     * finds only name and separator; valueAt() determines where the value
     * ends, and it is skipped only for a secret name.
     */
    private function redactNamedValues( $text )
    {
        $pattern = '#(?<name>[A-Za-z_][A-Za-z0-9_.\-]*)(?<sep>(?:\\\\*["\'])?\]?\s*(?:=>|[:=])\s*)#';
        $out     = '';
        $offset  = 0;
        $length  = strlen( $text );

        while ( $offset < $length )
        {
            $found = preg_match( $pattern, $text, $m, PREG_OFFSET_CAPTURE, $offset );
            if ( $found === false )
            {
                return '[redacted: text could not be checked]';
            }
            if ( $found === 0 )
            {
                break;
            }

            $name       = $m['name'][0];
            $nameStart  = $m['name'][1];
            $valueStart = $m['sep'][1] + strlen( $m['sep'][0] );

            if ( !$this->isSecretName( $name ) || $valueStart >= $length )
            {
                // Skip only the name: separator and value may contain
                // further pairs ("msg":"password=…").
                $out    .= substr( $text, $offset, $nameStart + strlen( $name ) - $offset );
                $offset  = $nameStart + strlen( $name );
                continue;
            }

            $value = self::valueAt( $text, $valueStart );
            $out  .= substr( $text, $offset, $valueStart - $offset );

            if ( $value === null )
            {
                // No value (end of line, delimiter): nothing to redact.
                $offset = $valueStart;
                continue;
            }

            $out   .= $value['replacement'];
            $offset = $value['end'];
        }

        return $out . substr( $text, $offset );
    }

    /**
     * Where the value starting at $pos ends and what replaces it.
     *
     * @return array{end:int, replacement:string}|null
     */
    private static function valueAt( $text, $pos )
    {
        $length = strlen( $text );
        $rest   = substr( $text, $pos );

        // Already redacted, also in quotes: stays as it is.
        if ( preg_match( '#^(?:\\\\*["\'])?\[redacted#', $rest ) )
        {
            return null;
        }

        // var_dump (eZDebug::dumpVariable()): string(N) "…" is not
        // escaped, the length in bytes is the only reliable boundary.
        if ( preg_match( '#^string\((\d+)\)\s*"#', $rest, $head ) )
        {
            $end = $pos + strlen( $head[0] ) + (int)$head[1] + 1;
            return array( 'end' => min( $end, $length ), 'replacement' => '[redacted]' );
        }
        if ( preg_match( '#^(?:int|float|bool)\([^)\s]*\)#', $rest, $head ) )
        {
            return array( 'end' => $pos + strlen( $head[0] ), 'replacement' => '[redacted]' );
        }
        // var_dump array(N) { … } and object(Class)#n (m) { … }.
        if ( preg_match( '#^(?:array\(\d+\)|object\([^)]*\)\#\d+\s*\(\d+\))\s*\{#', $rest, $head ) )
        {
            return array( 'end' => self::closingBracket( $text, $pos + strlen( $head[0] ) - 1 ), 'replacement' => '[redacted]' );
        }

        // "value", \"value\", \\\"value\\\" … — a quote behind any number
        // of backslashes (each JSON level doubles them and adds one: 0, 1,
        // 3, 7). It is closed by the same level: a quote preceded by c
        // backslashes with c mod (2n+2) = n. Quotes escaped deeper inside the
        // value (\\\" on level 1) and escaped backslashes therefore do not
        // close too early.
        if ( preg_match( '#^(\\\\*)(["\'])#', $rest, $q ) )
        {
            $n      = strlen( $q[1] );
            $quote  = $q[2];
            $opener = $q[0];
            for ( $i = $pos + $n + 1; $i < $length; $i++ )
            {
                if ( $text[$i] !== $quote )
                {
                    continue;
                }
                $c = 0;
                for ( $k = $i - 1; $k >= 0 && $text[$k] === '\\'; $k-- )
                {
                    $c++;
                }
                if ( $c % ( 2 * $n + 2 ) === $n )
                {
                    return array( 'end' => $i + 1, 'replacement' => $opener . '[redacted]' . $opener );
                }
            }

            return array( 'end' => $length, 'replacement' => $opener . '[redacted]' );
        }

        // print_r "Array ( … )", "stdClass Object ( … )"; var_export
        // "array ( … )", "(object) array( … )", "\Foo::__set_state(array( … ))"
        // — up to the matching bracket.
        if ( preg_match( '#^(?:Array|(?:\(object\)\s*)?array|[A-Za-z_\\\\][A-Za-z0-9_\\\\]* Object|\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*::__set_state)\s*\(#', $rest, $head ) )
        {
            return array( 'end' => self::closingBracket( $text, $pos + strlen( $head[0] ) - 1 ), 'replacement' => '[redacted]' );
        }

        // JSON array, object or parenthesis: up to the matching bracket.
        if ( $rest[0] === '[' || $rest[0] === '{' || $rest[0] === '(' )
        {
            return array( 'end' => self::closingBracket( $text, $pos ), 'replacement' => '[redacted]' );
        }

        if ( preg_match( '#^[^\s&,;"\'<>)\]}]+#', $rest, $bare ) )
        {
            return array( 'end' => $pos + strlen( $bare[0] ), 'replacement' => '[redacted]' );
        }

        return null;
    }

    /**
     * Position after the bracket that closes the one at $open. Strings in
     * double quotes do not count (`["a]b"]`); single ones do, because an
     * apostrophe in print_r output is no string. Without a matching bracket:
     * up to the end of the text — better too much than a leftover.
     */
    private static function closingBracket( $text, $open )
    {
        $pairs   = array( '[' => ']', '{' => '}', '(' => ')' );
        $opening = $text[$open];
        $closing = $pairs[$opening];
        $depth   = 0;
        $length  = strlen( $text );

        for ( $i = $open; $i < $length; $i++ )
        {
            $c = $text[$i];
            if ( $c === '\\' )
            {
                $i++;
                continue;
            }
            // var_dump strings are not escaped: jump over their length.
            if ( $c === 's' && preg_match( '#\Gstring\((\d+)\)\s*"#', $text, $m, 0, $i ) )
            {
                $i += strlen( $m[0] ) + (int)$m[1];
                continue;
            }
            if ( $c === '"' )
            {
                for ( $i++; $i < $length && $text[$i] !== '"'; $i++ )
                {
                    if ( $text[$i] === '\\' )
                    {
                        $i++;
                    }
                }
                continue;
            }
            if ( $c === $opening )
            {
                $depth++;
            }
            elseif ( $c === $closing && --$depth === 0 )
            {
                return $i + 1;
            }
        }

        return $length;
    }

    /**
     * A pattern that fails (backtrack limit on huge text, a broken pattern
     * after a change) returns null. Then not the unchecked text goes out,
     * but none at all.
     */
    private static function failClosed( $result )
    {
        return is_string( $result ) ? $result : '[redacted: text could not be checked]';
    }

    private static function normalise( $name )
    {
        return strtolower( (string)preg_replace( '/[^A-Za-z0-9]/', '', (string)$name ) );
    }

    /**
     * Objects are redacted in the form the client receives them: as JSON.
     * That way redaction sees the same fields the client does.
     */
    private static function toArray( $object )
    {
        $decoded = json_decode( (string)json_encode( $object ), true );

        return is_array( $decoded ) ? $decoded : array();
    }
}
