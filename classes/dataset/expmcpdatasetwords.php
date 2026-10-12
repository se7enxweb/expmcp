<?php
/**
 * Deterministic placeholder words, names and numbers.
 *
 * An instance is a random stream bound to one key: the bytes come from
 * HMAC-SHA256( key . counter, seed ), so the same seed and key always give
 * the same sequence, on every platform and PHP version (no mt_rand(), no
 * integer overflow). The context hands out one stream per value
 * (expMcpDatasetContext::words()).
 *
 * The word list is Lorem-like and language-neutral on purpose: no word in it
 * is a name, a place or a term from any real installation.
 *
 * Kernel-free.
 */
class expMcpDatasetWords
{
    const WORDS = array(
        'a', 'e', 'i', 'o', 'u',
        'ab', 'ad', 'at', 'et', 'ex', 'id', 'in', 'is', 'ne', 'ut',
        'aut', 'cum', 'del', 'est', 'non', 'per', 'qui', 'sed', 'sit', 'vel',
        'alta', 'amet', 'arcu', 'cras', 'diam', 'duis', 'enim', 'erat', 'eros', 'nisi',
        'nunc', 'odio', 'orci', 'pede', 'quam', 'quis', 'sint', 'urna', 'vita', 'nova',
        'augue', 'dolor', 'donec', 'ipsum', 'lorem', 'magna', 'massa', 'mauris', 'nulla', 'porta',
        'risus', 'sapien', 'tempor', 'velit', 'vitae', 'lacus', 'ligula', 'metus', 'neque', 'netus',
        'aliquam', 'blandit', 'commodo', 'congue', 'cursus', 'dictum', 'egestas', 'eleifend', 'feugiat', 'gravida',
        'lacinia', 'laoreet', 'mattis', 'molestie', 'pharetra', 'posuere', 'pretium', 'pulvinar', 'rhoncus', 'sodales',
        'accumsan', 'bibendum', 'facilisis', 'fermentum', 'hendrerit', 'imperdiet', 'malesuada', 'phasellus', 'placerat', 'praesent',
        'tincidunt', 'tristique', 'ultricies', 'vehicula', 'venenatis', 'vestibulum', 'vulputate', 'scelerisque', 'condimentum', 'consectetur',
        'adipiscing', 'elementum', 'curabitur', 'dignissim', 'efficitur', 'habitasse', 'pellentesque', 'suspendisse', 'ullamcorper', 'sollicitudin',
    );

    /** Syllables for invented names. None of the combinations is meant to be a real person. */
    const NAME_HEADS = array( 'Al', 'Bre', 'Cal', 'Dor', 'El', 'Fen', 'Gar', 'Hal', 'Il', 'Jor', 'Kel', 'Lun', 'Mar', 'Nor', 'Or', 'Pel', 'Quin', 'Ral', 'Sel', 'Tor', 'Ul', 'Ver', 'Wen', 'Yor', 'Zel' );
    const NAME_TAILS = array( 'a', 'en', 'is', 'o', 'an', 'ia', 'on', 'ek', 'ina', 'ur', 'eth', 'ani', 'ova', 'em', 'ix' );
    const FAMILY_TAILS = array( 'den', 'mar', 'vik', 'stal', 'brin', 'holm', 'dar', 'wen', 'rok', 'lind', 'tor', 'mel' );

    /** @var string */
    private $key;

    /** @var string */
    private $seed;

    /** @var string unread random bytes */
    private $buffer = '';

    /** @var int */
    private $counter = 0;

    /** @var array<int, string[]>|null words grouped by length */
    private static $byLength = null;

    /**
     * @param string $seed run seed (from the rule file)
     * @param string $key  what the stream is for, e.g. "article/title/42/ger-DE"
     */
    public function __construct( $seed, $key )
    {
        $this->seed = (string)$seed;
        $this->key  = (string)$key;
    }

    /**
     * A uniformly chosen integer in [$min, $max].
     *
     * @param int $min
     * @param int $max
     * @return int
     */
    public function int( $min, $max )
    {
        $min = (int)$min;
        $max = (int)$max;
        if ( $max <= $min )
        {
            return $min;
        }
        $range = $max - $min + 1;
        $raw = unpack( 'N', $this->bytes( 4 ) );

        return $min + (int)( $raw[1] % $range );
    }

    /**
     * @param array $list non-empty list
     * @return mixed one element of $list
     */
    public function pick( array $list )
    {
        $list = array_values( $list );

        return $list[$this->int( 0, count( $list ) - 1 )];
    }

    /**
     * A word of exactly $length characters (concatenated when the list has
     * none that long).
     *
     * @param int $length at least 1
     * @return string lower case
     */
    public function word( $length )
    {
        $length = max( 1, (int)$length );
        $groups = self::byLength();
        if ( isset( $groups[$length] ) )
        {
            return $this->pick( $groups[$length] );
        }
        $word = '';
        while ( strlen( $word ) < $length )
        {
            $rest = $length - strlen( $word );
            $take = min( $rest, max( array_keys( $groups ) ) );
            while ( !isset( $groups[$take] ) )
            {
                $take--;
            }
            $word .= $this->pick( $groups[$take] );
        }

        return substr( $word, 0, $length );
    }

    /**
     * A run of placeholder words, about $length characters long.
     *
     * @param int $length
     * @return string
     */
    public function words( $length )
    {
        $length = max( 1, (int)$length );
        $out = array();
        $total = 0;
        while ( $total < $length )
        {
            $rest = $length - $total - ( $out ? 1 : 0 );
            if ( $rest <= 0 )
            {
                break;
            }
            $w = $this->word( min( $rest, $this->int( 2, 10 ) ) );
            $out[] = $w;
            $total += strlen( $w ) + ( count( $out ) > 1 ? 1 : 0 );
        }

        return $out ? ucfirst( implode( ' ', $out ) ) : $this->word( 1 );
    }

    /**
     * An invented first name.
     *
     * @return string
     */
    public function firstName()
    {
        return $this->pick( self::NAME_HEADS ) . $this->pick( self::NAME_TAILS );
    }

    /**
     * An invented family name.
     *
     * @return string
     */
    public function lastName()
    {
        return $this->pick( self::NAME_HEADS ) . $this->pick( self::FAMILY_TAILS );
    }

    /**
     * "First Last".
     *
     * @return string
     */
    public function name()
    {
        return $this->firstName() . ' ' . $this->lastName();
    }

    /**
     * Digits of the same count as $digits; a leading non-zero digit stays
     * non-zero so a number keeps its magnitude.
     *
     * @param string $digits
     * @return string
     */
    public function digits( $digits )
    {
        $digits = (string)$digits;
        $out = '';
        $n = strlen( $digits );
        for ( $i = 0; $i < $n; $i++ )
        {
            $out .= ( $i === 0 && $digits[0] !== '0' && $n > 1 ) ? (string)$this->int( 1, 9 ) : (string)$this->int( 0, 9 );
        }

        return $out;
    }

    /**
     * Replace every word and every number in $text, keep everything else.
     *
     * Words keep their length (in characters) and roughly their
     * capitalisation (first letter upper, or all upper); numbers keep their
     * digit count; punctuation, white space and line breaks stay. E-mail
     * addresses and URLs are handed to the mappers first, so the result
     * never contains a scrambled address that still looks like a real one;
     * IBANs, phone numbers and IP addresses get reserved forms
     * (replaceNumbers()) for the same reason.
     *
     * @param string        $text
     * @param callable|null $emailMapper function( string $email ): string
     * @param callable|null $urlMapper   function( string $url ): string
     * @return string
     */
    public function replaceText( $text, $emailMapper = null, $urlMapper = null )
    {
        $text = (string)$text;
        if ( $text === '' )
        {
            return '';
        }
        if ( !preg_match( '//u', $text ) )
        {
            // Not UTF-8: replace by length, nothing of it survives.
            return $this->words( strlen( $text ) );
        }

        $pattern = '#(' . self::URL_PATTERN . '|' . self::EMAIL_PATTERN . ')#iu';
        $parts = preg_split( $pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE );
        $out = '';
        foreach ( $parts as $i => $part )
        {
            if ( $i % 2 === 1 )
            {
                if ( strpos( $part, '@' ) !== false && !preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $part ) && stripos( $part, 'www.' ) !== 0 )
                {
                    $out .= $emailMapper ? (string)call_user_func( $emailMapper, $part ) : 'user@example.invalid';
                }
                else
                {
                    $out .= $urlMapper ? (string)call_user_func( $urlMapper, $part ) : 'https://example.invalid/';
                }
                continue;
            }
            $out .= $this->replaceNumbers( $part );
        }

        return $out;
    }

    /**
     * Number shapes the leak scanner looks for (IBAN, phone, IP) are not
     * scrambled digit by digit - random digits could again form a valid
     * IBAN or a plausible phone number - but written in reserved forms the
     * scanner never reports: IBAN-like runs as "XX00 0000 ...", phone
     * numbers with every digit 0, IPv4 in 192.0.2.0/24, IPv6 in 2001:db8::/32.
     *
     * @param string $text UTF-8 without e-mail addresses and URLs
     * @return string
     */
    private function replaceNumbers( $text )
    {
        $patterns = array(
            'iban'  => expMcpDatasetLeakScanner::IBAN_PATTERN,
            'phone' => expMcpDatasetLeakScanner::PHONE_INTERNATIONAL,
            'nat'   => expMcpDatasetLeakScanner::PHONE_NATIONAL,
            'ipv4'  => expMcpDatasetLeakScanner::IPV4_PATTERN,
            'ipv6'  => expMcpDatasetLeakScanner::IPV6_PATTERN,
        );
        foreach ( $patterns as $kind => $pattern )
        {
            if ( !preg_match( $pattern, $text, $m, PREG_OFFSET_CAPTURE ) )
            {
                continue;
            }
            $match = $m[0][0];
            if ( $kind === 'ipv6' && ( !preg_match( '/\d/', $match ) || substr_count( $match, ':' ) < 2 ) )
            {
                continue;
            }
            $offset = $m[0][1];

            return $this->replaceNumbers( substr( $text, 0, $offset ) )
                . $this->reservedForm( $kind, $match )
                . $this->replaceNumbers( substr( $text, $offset + strlen( $match ) ) );
        }

        return $this->replacePlain( $text );
    }

    /**
     * @param string $kind  iban, phone, nat, ipv4, ipv6
     * @param string $match
     * @return string
     */
    private function reservedForm( $kind, $match )
    {
        switch ( $kind )
        {
            case 'iban':
                return 'XX' . preg_replace( '/[A-Za-z0-9]/', '0', substr( $match, 2 ) );
            case 'ipv4':
                return '192.0.2.' . $this->int( 1, 254 );
            case 'ipv6':
                return '2001:db8::' . dechex( $this->int( 1, 65535 ) );
            default:
                return preg_replace( '/[0-9]/', '0', $match );
        }
    }

    /** E-mail address inside free text. */
    const EMAIL_PATTERN = '(?<![\p{L}\p{N}._%+\-])[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}](?:[\p{L}\p{N}\-]*[\p{L}\p{N}])?(?:\.[\p{L}\p{N}](?:[\p{L}\p{N}\-]*[\p{L}\p{N}])?)+';

    /** URL inside free text: scheme://... or www.... up to white space or a closing bracket/quote. */
    const URL_PATTERN = '(?:[a-z][a-z0-9+.\-]*://|www\.)[^\s<>"\'()\[\]]+';

    /**
     * @param string $text UTF-8 without addresses
     * @return string
     */
    private function replacePlain( $text )
    {
        $tokens = preg_split( '/(\p{L}[\p{L}\p{M}]*|\p{N}+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
        $out = '';
        foreach ( $tokens as $i => $token )
        {
            if ( $i % 2 === 0 )
            {
                $out .= $token;
                continue;
            }
            if ( preg_match( '/^\p{N}+$/u', $token ) )
            {
                $out .= $this->digits( preg_match( '/^[0-9]+$/', $token ) ? $token : str_repeat( '1', mb_strlen( $token, 'UTF-8' ) ) );
                continue;
            }
            $out .= $this->shapeLike( $token );
        }

        return $out;
    }

    /**
     * A word of the same length with the capitalisation of $original.
     *
     * @param string $original
     * @return string
     */
    public function shapeLike( $original )
    {
        $length = mb_strlen( (string)$original, 'UTF-8' );
        $word = $this->word( $length );
        $first = mb_substr( (string)$original, 0, 1, 'UTF-8' );
        if ( $length > 1 && mb_strtoupper( $original, 'UTF-8' ) === $original && mb_strtolower( $original, 'UTF-8' ) !== $original )
        {
            return strtoupper( $word );
        }
        if ( mb_strtoupper( $first, 'UTF-8' ) === $first && mb_strtolower( $first, 'UTF-8' ) !== $first )
        {
            return ucfirst( $word );
        }

        return $word;
    }

    /**
     * @param int $count
     * @return string raw bytes
     */
    private function bytes( $count )
    {
        while ( strlen( $this->buffer ) < $count )
        {
            $this->buffer .= hash_hmac( 'sha256', $this->key . "\0" . $this->counter, $this->seed, true );
            $this->counter++;
        }
        $out = substr( $this->buffer, 0, $count );
        $this->buffer = (string)substr( $this->buffer, $count );

        return $out;
    }

    /**
     * @return array<int, string[]>
     */
    private static function byLength()
    {
        if ( self::$byLength === null )
        {
            $groups = array();
            foreach ( self::WORDS as $word )
            {
                $groups[strlen( $word )][] = $word;
            }
            ksort( $groups );
            self::$byLength = $groups;
        }

        return self::$byLength;
    }
}
