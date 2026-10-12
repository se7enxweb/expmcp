<?php
/**
 * Datatypes whose values carry little on their own: booleans, selections,
 * countries, dates and times, numbers, prices, ISBNs and identifiers.
 *
 * What happens to them by default:
 *
 *   - **kept in clear** (DEFAULT_TYPES): ezboolean, ezselection, ezcountry.
 *     A kept value is marked clear text, so the report lists it.
 *   - **moved in time** (DATE_TYPES): ezdate, ezdatetime, eztime are shifted
 *     by the date offset of the run (`[Dataset] ShiftDates`, by default a
 *     random number of days within a year either way, the same for every
 *     value of the run, so intervals between dates stay; `ShiftDates=0`
 *     keeps them as they are). A time of day moves by whole days and so
 *     stays what it was.
 *   - **replaced by a value of the same shape** (SHAPED_TYPES): ezinteger,
 *     ezfloat and ezprice keep their number of digits, sign and decimal
 *     point; ezisbn keeps its form and its 978/979 prefix and gets a valid
 *     check digit; ezidentifier keeps its pattern (letters stay letters,
 *     digits stay digits).
 *
 * `[Anonymize] KeepTypes[]` replaces the kept set: a type listed there is
 * kept in clear (a date unshifted); a default type missing from it is
 * replaced - a boolean at random, a country emptied, a selection kept anyway
 * (its values are option ids of the class definition, reported as such).
 *
 * Nothing here derives a replacement from a value and the seed alone: the
 * random stream of a number is keyed by the value's place and by the
 * position of the number in the run's numbering, so a known seed does not
 * let anybody test candidate values.
 *
 * A rule file may register this handler for any other datatype
 * (`DatatypeHandler[ezstring]=expMcpDatasetKeepHandler`); such values are
 * kept unchanged and reported as clear text.
 */
class expMcpDatasetKeepHandler extends expMcpDatasetHandlerBase
{
    /** Kept in clear unless `[Anonymize] KeepTypes[]` says otherwise. */
    const DEFAULT_TYPES = array( 'ezboolean', 'ezselection', 'ezcountry' );

    /** Shifted by the run's date offset unless kept. */
    const DATE_TYPES = array( 'ezdate', 'ezdatetime', 'eztime' );

    /** Replaced by a value of the same shape unless kept. */
    const SHAPED_TYPES = array( 'ezinteger', 'ezfloat', 'ezprice', 'ezisbn', 'ezidentifier' );

    public function datatypes()
    {
        return array_merge( self::DEFAULT_TYPES, self::DATE_TYPES, self::SHAPED_TYPES );
    }

    public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context )
    {
        $datatype = $value->datatype();
        if ( !in_array( $datatype, $this->datatypes(), true ) )
        {
            return $value->withClearText( 'datatype ' . $datatype . ' kept by DatatypeHandler[]' );
        }
        if ( $context->keepsType( $datatype ) )
        {
            return $value->withClearText( 'datatype ' . $datatype . ' kept' . ( in_array( $datatype, self::DEFAULT_TYPES, true ) ? '' : ' (KeepTypes[])' ) );
        }
        if ( $datatype === 'ezselection' )
        {
            return $value->withClearText( 'ezselection keeps the option ids of the class' );
        }
        if ( $datatype === 'ezcountry' )
        {
            return $this->emptied( $value, 'scrambled', 'datatype ezcountry not in KeepTypes, emptied' );
        }
        if ( in_array( $datatype, self::DATE_TYPES, true ) && $context->shiftSeconds() === 0 )
        {
            return $value->withClearText( 'datatype ' . $datatype . ' kept (ShiftDates=0)' );
        }

        $result = $value;
        $doc = $this->load( $value->serialized() );
        if ( $doc !== null )
        {
            $xpath = new DOMXPath( $doc );
            foreach ( iterator_to_array( $xpath->query( '//text()' ) ) as $text )
            {
                $text->nodeValue = $this->replaceScalar( $text->nodeValue, $datatype, $context, $value );
            }
            $result = $result->withSerialized( $this->save( $doc, $value->serialized() ) );
        }
        elseif ( $value->serialized() !== null && trim( $value->serialized() ) !== '' )
        {
            return $this->emptied( $value, 'unparsable-value', 'serialized value could not be parsed and was emptied' );
        }
        if ( $value->string() !== null )
        {
            $string = $value->string();
            if ( $datatype === 'ezprice' && strpos( $string, '|' ) !== false )
            {
                // price|vat type id|vat included: only the price is content.
                $parts = explode( '|', $string );
                $parts[0] = $this->replaceScalar( $parts[0], $datatype, $context, $value );
                $result = $result->withString( implode( '|', $parts ) );
            }
            else
            {
                $result = $result->withString( $this->replaceScalar( $string, $datatype, $context, $value ) );
            }
        }

        return $result;
    }

    /**
     * One scalar (a text node of the serialized form, or the string form).
     * The serialized form and the string form of one value come out the
     * same, because every random stream is keyed by the value and by the
     * run's number for the replaced part.
     */
    private function replaceScalar( $text, $datatype, expMcpDatasetContext $context, expMcpDatasetValue $value )
    {
        $text = (string)$text;
        if ( trim( $text ) === '' )
        {
            return $text;
        }
        if ( in_array( $datatype, self::DATE_TYPES, true ) )
        {
            return $this->shiftDate( $text, $context->shiftSeconds() );
        }
        if ( $datatype === 'ezboolean' )
        {
            return (string)$context->words( $value->randomKey() . '#boolean' )->int( 0, 1 );
        }
        $shaped = $this->shape( $text, $context, $value, $datatype === 'ezidentifier', $datatype === 'ezisbn' );

        return $datatype === 'ezisbn' ? self::fixIsbn( $shaped ) : $shaped;
    }

    /**
     * A date as a Unix time stamp or in the RFC 1123 form the kernel
     * serializes, moved by $shift seconds. 0 stays 0 (no date).
     */
    private function shiftDate( $text, $shift )
    {
        $trimmed = trim( $text );
        if ( preg_match( '/^-?\d+$/', $trimmed ) )
        {
            return (string)( (int)$trimmed === 0 ? 0 : (int)$trimmed + $shift );
        }
        $stamp = strtotime( $trimmed );

        return $stamp === false ? '' : gmdate( 'D, d M Y H:i:s', $stamp + $shift ) . ' GMT';
    }

    /**
     * Digits replaced by digits (same count, a leading non-zero digit stays
     * non-zero), with $letters also letters by letters of the same case;
     * everything else stays. An ISBN keeps its first three digits (the
     * 978/979 prefix).
     */
    private function shape( $text, expMcpDatasetContext $context, expMcpDatasetValue $value, $letters, $isbn )
    {
        $key = $value->randomKey();
        $out = '';
        $digitsSeen = 0;
        foreach ( preg_split( '/(\p{L}[\p{L}\p{M}]*|[0-9]+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE ) as $i => $part )
        {
            if ( $i % 2 === 0 || $part === '' )
            {
                $out .= $part;
                continue;
            }
            if ( ctype_digit( $part ) )
            {
                $keep = $isbn ? max( 0, min( strlen( $part ), 3 - $digitsSeen ) ) : 0;
                $digitsSeen += strlen( $part );
                $stream = $context->words( $key . '#n' . $context->sequence( 'number', $key . "\0" . $part ) );
                $out .= substr( $part, 0, $keep ) . ( $keep < strlen( $part ) ? $stream->digits( substr( $part, $keep ) ) : '' );
                continue;
            }
            $out .= $letters
                ? $context->words( 'shape#' . $context->sequence( 'shape', mb_strtolower( $part, 'UTF-8' ) ) )->shapeLike( $part )
                : $part;
        }

        return $out;
    }

    /**
     * A shaped ISBN with a valid check digit again (ISBN-13 mod 10, ISBN-10
     * mod 11); other lengths unchanged.
     *
     * @param string $isbn
     * @return string
     */
    public static function fixIsbn( $isbn )
    {
        $isbn = (string)$isbn;
        $chars = preg_replace( '/[^0-9Xx]/', '', $isbn );
        $n = strlen( $chars );
        if ( ( $n !== 13 && $n !== 10 ) || !ctype_digit( substr( $chars, 0, $n - 1 ) ) )
        {
            return $isbn;
        }
        $sum = 0;
        if ( $n === 13 )
        {
            for ( $i = 0; $i < 12; $i++ )
            {
                $sum += (int)$chars[$i] * ( $i % 2 === 0 ? 1 : 3 );
            }
            $check = (string)( ( 10 - $sum % 10 ) % 10 );
        }
        else
        {
            for ( $i = 0; $i < 9; $i++ )
            {
                $sum += (int)$chars[$i] * ( 10 - $i );
            }
            $digit = ( 11 - $sum % 11 ) % 11;
            $check = $digit === 10 ? 'X' : (string)$digit;
        }
        // The last digit (or X) of the original form is the check digit.
        if ( !preg_match( '/[0-9Xx](?=[^0-9Xx]*$)/', $isbn, $m, PREG_OFFSET_CAPTURE ) )
        {
            return $isbn;
        }
        $position = $m[0][1];

        return substr( $isbn, 0, $position ) . $check . substr( $isbn, $position + 1 );
    }
}
