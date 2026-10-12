<?php
/**
 * Old -> new id translation of a dataset import, for everything that holds
 * an id as data rather than as a key: policy limitation values, role
 * assignment limits, the id columns of extra tables and the INI override
 * proposal.
 *
 * The mapping comes from expMcpDatasetIdAllocator (kind => old => new). In
 * preserve mode every id maps to itself. In remap mode an id the package
 * did not carry (a kernel default such as node 2 or section 1) is kept as
 * it is and remembered in unmapped(): the import cannot know a better
 * target, and the report names it instead of guessing silently.
 *
 * Limitation identifiers and the kind of id their values hold:
 *
 *   Class, ParentClass                  class ids
 *   Section, NewSection, UserSection    section ids
 *   Node                                node ids
 *   Subtree, UserSubtree                path strings (/1/2/60/), element by element
 *   State, NewState, StateGroup_<x>     state ids
 *   Owner, Group, ParentOwner, ParentGroup, ParentDepth, Language,
 *   SiteAccess                          no ids (unchanged)
 *
 * **Carried ids.** With setCarried() the remap knows which ids the package
 * itself carries. A carried id that the import did not map (the record was
 * refused or skipped) is never kept: limitation values and assignment
 * limits that name it are dropped (dropped() lists them), because keeping
 * the id would point at whatever record of the target has it.
 *
 * Kernel-free.
 */
class expMcpDatasetRemap
{
    const MODE_PRESERVE = 'preserve';
    const MODE_REMAP    = 'remap';

    /** Limitation identifier => id kind ('subtree' = path string). */
    const LIMITATION_KINDS = array(
        'Class'       => 'class',
        'ParentClass' => 'class',
        'Section'     => 'section',
        'NewSection'  => 'section',
        'UserSection' => 'section',
        'Node'        => 'node',
        'Subtree'     => 'subtree',
        'UserSubtree' => 'subtree',
        'State'       => 'state',
        'NewState'    => 'state',
    );

    /** Kinds an IdColumn[] of a rule file may name (expMcpDatasetRuleFile::ID_KINDS). */
    const TABLE_KINDS = array( 'object', 'node', 'user', 'class', 'section', 'role' );

    /** @var string */
    private $mode;

    /** @var array kind => array( old => new ) */
    private $map = array();

    /** @var array kind => array( old => true ) */
    private $unmapped = array();

    /** @var array kind => array( id => true ), the ids the package carries */
    private $carried = array();

    /** @var array kind => array( old => true ) */
    private $dropped = array();

    /**
     * @param array $mapping kind => array( oldId => newId ), as expMcpDatasetIdAllocator::mapping()
     * @param string $mode preserve or remap
     */
    public function __construct( array $mapping, $mode = self::MODE_REMAP )
    {
        if ( $mode !== self::MODE_PRESERVE && $mode !== self::MODE_REMAP )
        {
            throw new InvalidArgumentException( "Unknown remap mode '{$mode}'." );
        }
        $this->mode = $mode;
        foreach ( $mapping as $kind => $pairs )
        {
            foreach ( (array)$pairs as $old => $new )
            {
                $this->map[(string)$kind][(int)$old] = (int)$new;
            }
        }
    }

    /**
     * @return expMcpDatasetRemap
     */
    public static function fromAllocator( expMcpDatasetIdAllocator $allocator )
    {
        return new self( $allocator->mapping(), $allocator->mode() );
    }

    public function mode()
    {
        return $this->mode;
    }

    /**
     * The new id of a package id, or null when the package did not map it
     * (preserve: always the id itself).
     *
     * @return int|null
     */
    public function id( $kind, $oldId )
    {
        $oldId = (int)$oldId;
        if ( $this->mode === self::MODE_PRESERVE )
        {
            return $oldId;
        }
        foreach ( $this->lookupKinds( $kind ) as $lookup )
        {
            if ( isset( $this->map[$lookup][$oldId] ) )
            {
                return $this->map[$lookup][$oldId];
            }
        }
        return null;
    }

    /**
     * The new id, or the old one when unmapped (recorded in unmapped()).
     *
     * @return int
     */
    public function idOrKeep( $kind, $oldId )
    {
        $new = $this->id( $kind, $oldId );
        if ( $new === null )
        {
            $this->unmapped[(string)$kind][(int)$oldId] = true;
            return (int)$oldId;
        }
        return $new;
    }

    /**
     * The ids the package carries, per kind (node, object, class, section,
     * state, ...).
     *
     * @param array $carried kind => int[]
     */
    public function setCarried( array $carried )
    {
        $this->carried = array();
        foreach ( $carried as $kind => $ids )
        {
            foreach ( (array)$ids as $id )
            {
                $this->carried[(string)$kind][(int)$id] = true;
            }
        }
    }

    /**
     * The new id; the old one for an id the package does not carry
     * (recorded in unmapped()); null for a carried id the import did not
     * map (recorded in dropped()).
     *
     * @return int|null
     */
    public function idOrDrop( $kind, $oldId )
    {
        $oldId = (int)$oldId;
        foreach ( $this->lookupKinds( $kind ) as $lookup )
        {
            if ( isset( $this->map[$lookup][$oldId] ) )
            {
                return $this->map[$lookup][$oldId];
            }
        }
        foreach ( $this->lookupKinds( $kind ) as $lookup )
        {
            if ( isset( $this->carried[$lookup][$oldId] ) )
            {
                $this->dropped[(string)$kind][$oldId] = true;
                return null;
            }
        }
        if ( $this->mode === self::MODE_PRESERVE )
        {
            return $oldId;
        }
        $this->unmapped[(string)$kind][$oldId] = true;
        return $oldId;
    }

    /**
     * @return array kind => int[] carried ids that were dropped because the import did not map them
     */
    public function dropped()
    {
        $out = array();
        foreach ( $this->dropped as $kind => $ids )
        {
            $list = array_keys( $ids );
            sort( $list );
            $out[$kind] = $list;
        }
        return $out;
    }

    /**
     * Maps every element of a node path string: /1/2/60/ -> /1/2/75/.
     * A value that is not a path string comes back unchanged; null when an
     * element is a carried node the import did not map.
     *
     * @return string|null
     */
    public function pathString( $path )
    {
        $path = (string)$path;
        if ( !preg_match( '#^/(\d+/)+\z#', $path ) )
        {
            return $path;
        }
        $out = array();
        foreach ( explode( '/', trim( $path, '/' ) ) as $element )
        {
            $id = $this->idOrDrop( 'node', (int)$element );
            if ( $id === null )
            {
                return null;
            }
            $out[] = $id;
        }
        return '/' . implode( '/', $out ) . '/';
    }

    /**
     * Maps one policy limitation value by its identifier.
     *
     * @return string|null null when the value names a carried record the import did not map
     */
    public function limitationValue( $identifier, $value )
    {
        $kind = self::limitationKind( $identifier );
        if ( $kind === null )
        {
            return (string)$value;
        }
        if ( $kind === 'subtree' )
        {
            return $this->pathString( $value );
        }
        $value = (string)$value;
        if ( !ctype_digit( $value ) )
        {
            return $value;
        }
        $id = $this->idOrDrop( $kind, (int)$value );
        return $id === null ? null : (string)$id;
    }

    /**
     * @return string|null the id kind of a limitation identifier, null when it holds no ids
     */
    public static function limitationKind( $identifier )
    {
        $identifier = (string)$identifier;
        if ( isset( self::LIMITATION_KINDS[$identifier] ) )
        {
            return self::LIMITATION_KINDS[$identifier];
        }
        if ( strncmp( $identifier, 'StateGroup_', 11 ) === 0 )
        {
            return 'state';
        }
        return null;
    }

    /**
     * Maps the id columns of one extra-table row. Empty values (null, '',
     * 0) stay as they are; a non-numeric value in an id column is an error.
     *
     * @param array $row column => value
     * @param array $idColumns column => kind (IdColumn[] of the rule file)
     * @return array the row with mapped ids
     * @throws InvalidArgumentException on an unknown kind or a non-numeric id
     */
    public function row( array $row, array $idColumns )
    {
        foreach ( $idColumns as $column => $kind )
        {
            if ( !in_array( $kind, self::TABLE_KINDS, true ) )
            {
                throw new InvalidArgumentException( "Unknown id kind '{$kind}' for column '{$column}'." );
            }
            if ( !array_key_exists( $column, $row ) )
            {
                continue;
            }
            $value = $row[$column];
            if ( $value === null || $value === '' || $value === 0 || $value === '0' )
            {
                continue;
            }
            if ( !is_int( $value ) && !( is_string( $value ) && ctype_digit( $value ) ) )
            {
                throw new InvalidArgumentException( "Column '{$column}' holds a non-numeric {$kind} id." );
            }
            $row[$column] = $this->idOrKeep( $kind, (int)$value );
        }
        return $row;
    }

    /**
     * @return array kind => array( old => new ), every recorded pair
     */
    public function mapping()
    {
        return $this->map;
    }

    /**
     * @return array kind => array( old => new ), only the pairs whose id changed
     */
    public function changes()
    {
        $out = array();
        foreach ( $this->map as $kind => $pairs )
        {
            foreach ( $pairs as $old => $new )
            {
                if ( $old !== $new )
                {
                    $out[$kind][$old] = $new;
                }
            }
        }
        return $out;
    }

    /**
     * @return array kind => int[] package ids that had no mapping and were kept
     */
    public function unmapped()
    {
        $out = array();
        foreach ( $this->unmapped as $kind => $ids )
        {
            $list = array_keys( $ids );
            sort( $list );
            $out[$kind] = $list;
        }
        return $out;
    }

    /**
     * The allocator kinds to look an id up in. Users are content objects, so
     * a user id falls back to the object map.
     */
    private function lookupKinds( $kind )
    {
        return $kind === 'user' ? array( 'user', 'object' ) : array( (string)$kind );
    }
}
