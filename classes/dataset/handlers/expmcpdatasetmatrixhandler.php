<?php
/**
 * ezmatrix: every cell is replaced by placeholder text of the same shape;
 * cells of credential-like columns (password, token, secret, user, login,
 * credential, pwd) are always emptied, whatever the rule file says about the
 * attribute. Column names and identifiers are class definition, not content,
 * and stay.
 *
 * Serialized form (ezmatrix.php xmlString()): `<ezmatrix><name/><columns
 * number="N"><column num="i" id="..">Name</column>...</columns><rows
 * number="M"/><c>cell</c>...</ezmatrix>`, cells row by row. Columns with the
 * default identifier `col_<i+1>` are not listed. toString() is the rows
 * joined with "&", the cells of a row with "|", both escaped.
 */
class expMcpDatasetMatrixHandler extends expMcpDatasetHandlerBase
{
    /** A column whose identifier or name matches is emptied. */
    const CREDENTIAL_PATTERN = '/pass|pwd|token|secret|user|login|credential/i';

    public function datatypes()
    {
        return array( 'ezmatrix' );
    }

    public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context )
    {
        $words = $context->words( $value->randomKey() );
        $result = $value;
        $credentialColumns = array();
        $columnCount = 0;

        $doc = $this->load( $value->serialized() );
        if ( $doc !== null )
        {
            $root = $doc->documentElement;
            $columns = $this->first( $root, 'columns' );
            $columnCount = $columns !== null ? max( 0, (int)$columns->getAttribute( 'number' ) ) : 0;
            foreach ( $this->elements( $root, 'column' ) as $column )
            {
                if ( preg_match( self::CREDENTIAL_PATTERN, $column->getAttribute( 'id' ) . ' ' . $column->textContent ) )
                {
                    $credentialColumns[(int)$column->getAttribute( 'num' )] = true;
                }
            }
            foreach ( $this->elements( $root, 'name' ) as $name )
            {
                $this->setText( $name, $context->replaceText( $name->textContent, $words ) );
            }
            foreach ( $this->elements( $root, 'c' ) as $index => $cell )
            {
                $col = $columnCount > 0 ? $index % $columnCount : $index;
                $this->setText( $cell, isset( $credentialColumns[$col] ) ? '' : $context->replaceText( $cell->textContent, $words ) );
            }
            $result = $result->withSerialized( $this->save( $doc, $value->serialized() ) );
        }
        elseif ( $value->serialized() !== null && trim( $value->serialized() ) !== '' )
        {
            return $this->emptied( $value, 'unparsable-value', 'serialized value could not be parsed and was emptied' );
        }
        if ( $credentialColumns )
        {
            $result = $result->withNote( 'info', 'credential-column-emptied', 'credential-like matrix columns were emptied' );
        }

        if ( $value->string() !== null && $value->string() !== '' )
        {
            $stringWords = $context->words( $value->randomKey() . '#string' );
            $rows = array();
            foreach ( self::explodeStr( $value->string(), '&' ) as $row )
            {
                $cells = self::explodeStr( $row, '|' );
                foreach ( $cells as $col => $cell )
                {
                    $cells[$col] = isset( $credentialColumns[$col] ) ? '' : $context->replaceText( $cell, $stringWords );
                }
                $rows[] = self::implodeStr( $cells, '|' );
            }
            $result = $result->withString( self::implodeStr( $rows, '&' ) );
        }

        return $result;
    }
}
