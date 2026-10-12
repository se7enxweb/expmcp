<?php
/**
 * Schwärzt Geheimnisse in allem, was ein ezmcp-Werkzeug zurückgibt (#756).
 *
 * **Warum es das gibt.** Was ein Werkzeug liefert, landet wörtlich im Kontext
 * des Sprachmodells, das es aufruft — und von dort in Sitzungsprotokollen,
 * Zusammenfassungen und Tickets. `ez_ini_resolve` gab bis #756 den
 * produktiven `ApiKey`, `SearchServerUserPass`, `MargeriteSecret` und das
 * Datenbankpasswort im Klartext aus; `ez_content_get` auf einem Benutzerobjekt
 * den Passwort-Hash (`eZUserType::toString()` ist
 * `login|email|hash|hash_type|enabled`); `ez_log_tail` jede Zeile, die ein
 * Auth-Header oder ein `password=` im Log hinterlassen hat.
 *
 * **Wo es sitzt.** `expMcpToolBase::guard()` schickt jedes Ergebnis und jede
 * Fehlermeldung hier durch. Jede öffentliche `run*`-Methode eines Werkzeugs
 * läuft über `guard()`, und jeder registrierte Handler ruft eine solche
 * Methode — `ExpMcpRedactionCoverageTest` wird rot, wenn ein Werkzeug an diesem
 * Weg vorbei ausgibt. Werkzeuge, die die Struktur ihrer Antwort besser kennen
 * (`ez_ini_resolve`, `ez_content_get`, `ez_log_tail`), schwärzen zusätzlich
 * selbst; die zentrale Stelle ist das Netz darunter, nicht der Ersatz.
 *
 * **Was geschwärzt wird.**
 *   1. Werte unter einem Schlüssel, dessen Name nach Geheimnis aussieht
 *      (`isSecretName()`, Liste in SECRET_NAME_SUFFIXES). Bei Arrays jedes
 *      Blatt einzeln; Schlüssel und Form bleiben stehen.
 *   2. Das `value` eines Eintrags, dessen `setting`/`element`/`identifier`/
 *      `name`/`field` einen solchen Namen trägt — so geben `ez_ini_resolve`
 *      und `ez_content_get` Name und Wert aus.
 *   3. In jeder Zeichenkette: Zugang in URLs (`scheme://user:pass@host`),
 *      `Authorization:`-Kopfzeilen, `Bearer …`, `Cookie:`, JWTs, bcrypt-/
 *      argon2-Hashes, PEM-Schlüssel und `name=wert` / `name: wert` /
 *      `"name": "wert"` / `[name] => wert` mit geheimem Namen.
 *
 * Ein geschwärzter Wert wird zu `[redacted: set, n chars]` oder
 * `[redacted: empty]` — die Länge sagt, ob der Wert plausibel ist, und gibt
 * nichts von ihm preis. Kein Präfix, keine Endung, kein Hash des Werts.
 *
 * **Es gibt keinen Schalter, der das abstellt.** Kein Werkzeug-Parameter,
 * keine INI-Einstellung. Die INI kann die Liste nur *verlängern*
 * (`[RedactionSettings] AdditionalSecretNames[]`); ausgenommen wird nur, was
 * hier im Code steht und im Review gesehen wurde. Wer einen Wert wirklich
 * braucht, liest die INI auf der Platte.
 */
class expMcpRedactor
{
    /**
     * Ein Name gilt als geheim, wenn er — kleingeschrieben und ohne alles
     * außer Buchstaben und Ziffern — auf eines dieser Stücke endet. `key`
     * deckt `ApiKey`, `APIKey`, `PrivateKey`, `X-Api-Key`, `api_key` ab,
     * `pass` auch `SearchServerUserPass`, `salt` auch `PasswordSalt`,
     * `passphrase` auch `JWT_PASSPHRASE`.
     *
     * Erweitern: hier ergänzen (gilt überall) oder in der Installation per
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
     * Namen, die auf ein geheimes Stück enden und trotzdem keins tragen —
     * jeder Eintrag in dieser Installation nachgesehen (#756). Hier und nur
     * hier; die INI kann nichts ausnehmen.
     */
    const NON_SECRET_NAMES = array(
        'charspertoken',            // ezfindrag.ini: Zeichen je Token, eine Zahl
        'iedisablewithpassword',    // site.ini: Liste von Klassen-IDs
        'policylistchangepassword', // role.ini: Richtlinienliste user/password
        'ezformtoken',              // Name der Extension in Ladelisten
        'prompttokens',             // Verbrauch aus der Antwort des Modells (#818)
        'completiontokens',
        'totaltokens',
    );

    /**
     * Endungen, die ein geheimes Stück enthalten, ohne eins zu sein. Ein
     * öffentlicher Schlüssel ist öffentlich; `bypass` endet auf `pass`.
     */
    const NON_SECRET_SUFFIXES = array(
        'publickey',
        'bypass',
        'maxtokens',   // MaxTokens, PlanMaxTokens: Deckel in ezfindrag.ini/ezai.ini (#818)
    );

    /**
     * Schlüssel, unter denen ein Eintrag den *Namen* des Werts neben sich
     * trägt (Regel 2).
     */
    const NAME_CARRIERS = array( 'setting', 'element', 'identifier', 'name', 'field', 'attribute_identifier' );

    /**
     * Muster für Freitext, in dieser Reihenfolge. Ersetzt wird immer der
     * ganze Wert, nie ein Teil: nichts bleibt stehen, woran sich der Wert
     * wiedererkennen oder ergänzen ließe.
     */
    const TEXT_PATTERNS = array(
        // PEM-Blöcke zuerst, bevor die Zeilenmuster sie zerlegen.
        '#-----BEGIN ([A-Z0-9 ]*)PRIVATE KEY(?: BLOCK)?-----.*?(?:-----END \1PRIVATE KEY(?: BLOCK)?-----|$)#s' => '[redacted private key]',
        // Zugang in URLs steht nicht hier, sondern in redactUrlUserinfo():
        // bis zum letzten "@" braucht eine Entscheidung, kein Muster (#818).
        // Auth- und Cookie-Kopfzeilen: der ganze Rest der Zeile.
        '#\b((?:proxy-)?authorization|set-cookie|cookie)(\s*[:=]\s*)[^\r\n"\'}]+#i' => '$1$2[redacted]',
        // Bearer-Token ohne Kopfzeile davor.
        '#\bBearer\s+[A-Za-z0-9\-._~+/]+=*#i' => 'Bearer [redacted]',
        // JWT (Kopf und Nutzlast beginnen beide mit "{" → eyJ).
        '#\beyJ[A-Za-z0-9_-]+\.eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*#' => '[redacted jwt]',
        // Passwort-Hashes mit Kennung ($2y$…, $argon2id$…). Die md5-Hashes
        // der alten eZ-Hash-Typen sehen aus wie jede remote_id und lassen
        // sich hier nicht erkennen; die schwärzt ez_content_get an der Quelle.
        '#\$(?:2[abxy]|argon2(?:id|i|d)?)\$[^\s|"\',;]+#' => '[redacted hash]',
    );

    /**
     * Ein privater Schlüssel über mehrere Zeilen (redactLines(), #818).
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
     * @param string[] $additionalSuffixes Aus `[RedactionSettings]
     *        AdditionalSecretNames[]`; verlängert die Liste, verkürzt sie nie.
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
     * Baut den Redactor aus expmcp.ini. Ohne Block nur mit der eingebauten
     * Liste — fehlende Konfiguration heißt nie „weniger schwärzen".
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

        // Plural zählt mit: Keys, Tokens, Passwords.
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
     * Ersetzt einen Wert durch seine Beschreibung. Arrays behalten Schlüssel
     * und Form, jedes Blatt wird einzeln ersetzt. Wahrheitswerte bleiben: sie
     * sagen nichts, was die Beschreibung nicht auch sagte.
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
     * Die zentrale Schwärzung: läuft über eine ganze Werkzeug-Antwort.
     *
     * @return mixed Dieselbe Form, mit geschwärzten Werten.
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

        // Ein Werkzeug, das selbst geschwärzt hat, markiert das mit
        // `redacted => true` (strikt bool: aus einer INI oder einem Log kommt
        // nur eine Zeichenkette, also lässt sich die Marke nicht einschleusen).
        // Dann bleibt die Herkunft (defined_in, origins) lesbar, statt dass
        // der Pfad der Datei als Geheimnis maskiert wird.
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
     * Schwärzt Geheimnisse in Freitext: Logzeilen, Fehlermeldungen, URLs,
     * rohe Solr-Antworten.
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
     * Schwärzt eine Folge von Zeilen, die zusammengehören (ein Logfenster).
     * Anders als redactText() Zeile für Zeile führt das einen Zustand über
     * die Zeilen: ein privater Schlüssel steht über viele Zeilen, und nur die
     * erste trägt das BEGIN (#818). Schneidet das Fenster mitten in einen
     * Block — das BEGIN liegt davor, das END darin —, gehört alles vor dem
     * END zum Block.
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
                // END ohne BEGIN im Fenster: alles davor war Körper.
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
     * Eine Zeile aus einem Strom, mit dem PEM-Zustand des Aufrufers. Für
     * Leser, die eine Datei von vorn Zeile für Zeile durchgehen und nicht
     * alles im Speicher halten (ez_log_tail mit Filter).
     *
     * @param bool $inPem Zustand vor der Zeile; wird auf den danach gesetzt.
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
            // Beginnt hier ein Block, der in dieser Zeile nicht endet, läuft
            // der Zustand weiter. Das TEXT_PATTERN schwärzt die Zeile ab dem
            // BEGIN ohnehin bis zum Ende.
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
        if ( !str_contains( $text, '@' ) )
        {
            return $text;
        }

        return self::failClosed( preg_replace_callback(
            self::EMAIL_PATTERN,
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
     * Zugang in URLs: `scheme://user:pass@host`, `scheme://token@host`, auch
     * JSON-escapt (`https:\/\/…`, so steht es in ezfindrag-Logs).
     *
     * Bis #818 endete der Zugang am ersten `/`, `@` oder `?` — ein Passwort
     * mit `/` oder `@` blieb ganz oder zum Rest stehen. Ein Passwort *darf*
     * diese Zeichen nach RFC 3986 nicht roh enthalten, tut es in einer
     * DSN aber trotzdem. Deshalb gilt jetzt: bis zum **letzten** `@` des
     * Tokens, sobald vor dem ersten `/` ein `:` steht, das keine Portnummer
     * einleitet (`host:8983/…`), oder das Token gar keinen Pfad hat. Sonst
     * (`https://host/wiki/@-Zeichen`, `…?q=a@b.de`) ist das `@` Teil von Pfad
     * oder Abfrage, und geschwärzt wird nur, was vor dem ersten `/` bis zu
     * einem `@` steht.
     *
     * Bekannte Lücke: ein Passwort, das nur aus Ziffern besteht und dann ein
     * `/` enthält (`user:12/34@db`), sieht aus wie ein Port und bleibt
     * stehen. Umgekehrt schwärzt `u:p@host:8080/x@y` bis zum zweiten `@` —
     * zu viel, nicht zu wenig.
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
     * name=wert, name: wert, "name": "wert", 'name' => 'wert',
     * [name] => wert, \"name\":\"wert\" — geschwärzt nur, wenn der Name nach
     * Geheimnis aussieht. Die Entscheidung trifft isSecretName(), damit Liste
     * und Ausnahmen für Text und Struktur dieselben sind.
     *
     * Bis #818 war das ein einziges preg_replace_callback, dessen Muster den
     * Wert mitverschluckte — auch bei einem harmlosen Namen. In
     * `{"msg":"password=\"x\""}` fraß `"msg":` den String bis zum ersten `"`
     * und `password=` bekam nie einen eigenen Treffer. Jetzt findet das
     * Muster nur Name und Trenner; das Ende des Werts bestimmt
     * valueEnd(), und nur bei einem geheimen Namen wird er übersprungen.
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
                // Nur den Namen überspringen: im Trenner und im Wert können
                // weitere Paare stehen ("msg":"password=…").
                $out    .= substr( $text, $offset, $nameStart + strlen( $name ) - $offset );
                $offset  = $nameStart + strlen( $name );
                continue;
            }

            $value = self::valueAt( $text, $valueStart );
            $out  .= substr( $text, $offset, $valueStart - $offset );

            if ( $value === null )
            {
                // Kein Wert (Zeilenende, Trennzeichen): nichts zu schwärzen.
                $offset = $valueStart;
                continue;
            }

            $out   .= $value['replacement'];
            $offset = $value['end'];
        }

        return $out . substr( $text, $offset );
    }

    /**
     * Wo der Wert ab $pos endet und wodurch er ersetzt wird.
     *
     * @return array{end:int, replacement:string}|null
     */
    private static function valueAt( $text, $pos )
    {
        $length = strlen( $text );
        $rest   = substr( $text, $pos );

        // Schon geschwärzt, auch in Anführungszeichen: bleibt, wie es ist.
        if ( preg_match( '#^(?:\\\\*["\'])?\[redacted#', $rest ) )
        {
            return null;
        }

        // var_dump (eZDebug::dumpVariable()): string(N) "…" ist nicht
        // escapt, die Länge in Bytes ist die einzige verlässliche Grenze.
        if ( preg_match( '#^string\((\d+)\)\s*"#', $rest, $head ) )
        {
            $end = $pos + strlen( $head[0] ) + (int)$head[1] + 1;
            return array( 'end' => min( $end, $length ), 'replacement' => '[redacted]' );
        }
        if ( preg_match( '#^(?:int|float|bool)\([^)\s]*\)#', $rest, $head ) )
        {
            return array( 'end' => $pos + strlen( $head[0] ), 'replacement' => '[redacted]' );
        }
        // var_dump array(N) { … } und object(Klasse)#n (m) { … }.
        if ( preg_match( '#^(?:array\(\d+\)|object\([^)]*\)\#\d+\s*\(\d+\))\s*\{#', $rest, $head ) )
        {
            return array( 'end' => self::closingBracket( $text, $pos + strlen( $head[0] ) - 1 ), 'replacement' => '[redacted]' );
        }

        // "wert", \"wert\", \\\"wert\\\" … — eine Anführung hinter beliebig
        // vielen Backslashes (jede JSON-Ebene verdoppelt sie und legt einen
        // dazu: 0, 1, 3, 7). Geschlossen wird von derselben Ebene: ein Quote,
        // vor dem c Backslashes stehen mit c mod (2n+2) = n. Tiefer escapte
        // Quotes im Wert (\\\" auf Ebene 1) und escapte Backslashes schließen
        // damit nicht zu früh.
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
        // — bis zur Gegenklammer.
        if ( preg_match( '#^(?:Array|(?:\(object\)\s*)?array|[A-Za-z_\\\\][A-Za-z0-9_\\\\]* Object|\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*::__set_state)\s*\(#', $rest, $head ) )
        {
            return array( 'end' => self::closingBracket( $text, $pos + strlen( $head[0] ) - 1 ), 'replacement' => '[redacted]' );
        }

        // JSON-Array, -Objekt oder Klammer: bis zur Gegenklammer.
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
     * Position hinter der Klammer, die die bei $open schließt. Zeichenketten
     * in doppelten Anführungszeichen zählen nicht mit (`["a]b"]`); einfache
     * schon, weil ein Apostroph in print_r-Ausgabe kein String ist. Ohne
     * Gegenklammer: bis zum Ende des Texts — lieber zu viel als ein Rest.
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
            // var_dump-Strings sind nicht escapt: über die Länge springen.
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
     * Ein Muster, das scheitert (Backtrack-Limit bei riesigem Text, kaputtes
     * Muster nach einer Änderung), liefert null. Dann geht nicht der
     * ungeprüfte Text hinaus, sondern gar keiner.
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
     * Objekte gehen so weiter, wie php-mcp sie ohnehin serialisieren würde:
     * als JSON. Dadurch sieht die Schwärzung dieselben Felder wie der Client.
     */
    private static function toArray( $object )
    {
        $decoded = json_decode( (string)json_encode( $object ), true );

        return is_array( $decoded ) ? $decoded : array();
    }
}
