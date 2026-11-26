<?php
/**
 * exp_class_list and exp_class_describe — content class introspection.
 *
 * The attribute layout of a class is the single most-needed fact when writing
 * templates, fetches or import scripts against this CMS, and it lives only in
 * the database. Reading it from a class export or from SQL is slow and easy to
 * get wrong; this reports what the running system has.
 */
class expMcpClassTool extends expMcpToolBase
{
    /**
     * Both tools are bridge-safe: class definitions are the schema of the
     * installation, the same for every user, and no content.
     */
    public static function bridgeSafe()
    {
        return array(
            'exp_class_list'     => array( 'runList', 'listDescription', 'listInputSchema' ),
            'exp_class_describe' => array( 'runDescribe', 'describeDescription', 'describeInputSchema' ),
        );
    }

    // ── exp_class_list ────────────────────────────────────────────────────────

    public static function listDescription()
    {
        return 'Lists content classes defined in this installation with their identifier, numeric id, '
             . 'name, container flag and class groups. Use it to discover what content types exist before querying '
             . 'content or describing a class in detail. "group" (id or name) keeps the classes of one class group; '
             . '"groups": true lists the class groups instead, with their class counts.';
    }

    public static function listInputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'filter' => array(
                    'type'        => 'string',
                    'description' => 'Case-insensitive substring matched against identifier and name (with "groups": the group name).',
                ),
                'limit' => array(
                    'type'        => 'integer',
                    'description' => 'Maximum classes (or groups) to return.',
                ),
                'group' => array(
                    'type'        => 'string',
                    'description' => 'Only the classes of this class group, by numeric id or by name.',
                ),
                'groups' => array(
                    'type'        => 'boolean',
                    'description' => 'List the class groups (id, name, class count) instead of the classes.',
                ),
            ),
            'additionalProperties' => false,
        );
    }

    public function runList( $filter = null, $limit = null, $group = null, $groups = null )
    {
        return $this->guard( function () use ( $filter, $limit, $group, $groups ) {
            $limit   = $this->clampLimit( $limit );
            $needle  = $filter !== null && $filter !== '' ? mb_strtolower( (string)$filter ) : null;
            $members = $this->groupMemberships();

            if ( $groups === true )
            {
                $counts = array();
                foreach ( $members as $classGroups )
                {
                    foreach ( $classGroups as $classGroup )
                    {
                        $counts[$classGroup['id']] = ( $counts[$classGroup['id']] ?? 0 ) + 1;
                    }
                }
                $rows = array();
                foreach ( $this->fetchGroups() as $row )
                {
                    if ( $needle !== null && !str_contains( mb_strtolower( $row['name'] ), $needle ) )
                    {
                        continue;
                    }
                    $rows[] = $row + array( 'class_count' => $counts[$row['id']] ?? 0 );
                }
                $total = count( $rows );

                return array(
                    'total'     => $total,
                    'returned'  => min( $total, $limit ),
                    'truncated' => $total > $limit,
                    'groups'    => array_slice( $rows, 0, $limit ),
                );
            }

            $groupFilter = null;
            if ( $group !== null && trim( (string)$group ) !== '' )
            {
                $groupFilter = $this->resolveGroup( trim( (string)$group ) );
                if ( isset( $groupFilter['error'] ) )
                {
                    return $groupFilter;
                }
            }

            $classes = $this->fetchClasses();
            if ( !is_array( $classes ) )
            {
                return array( 'error' => 'Could not fetch the content class list.' );
            }

            $rows = array();
            foreach ( $classes as $class )
            {
                $identifier = (string)$class->attribute( 'identifier' );
                $name       = (string)$class->attribute( 'name' );
                $id         = (int)$class->attribute( 'id' );
                $inGroups   = $members[$id] ?? array();

                if ( $needle !== null
                    && !str_contains( mb_strtolower( $identifier ), $needle )
                    && !str_contains( mb_strtolower( $name ), $needle ) )
                {
                    continue;
                }
                if ( $groupFilter !== null && !in_array( $groupFilter['id'], array_column( $inGroups, 'id' ), true ) )
                {
                    continue;
                }

                $rows[] = array(
                    'id'           => $id,
                    'identifier'   => $identifier,
                    'name'         => $name,
                    'is_container' => (bool)$class->attribute( 'is_container' ),
                    'groups'       => array_column( $inGroups, 'name' ),
                );
            }

            $total  = count( $rows );
            $answer = array(
                'total'     => $total,
                'returned'  => min( $total, $limit ),
                'truncated' => $total > $limit,
                'classes'   => array_slice( $rows, 0, $limit ),
            );
            if ( $groupFilter !== null )
            {
                $answer['group'] = $groupFilter;
            }

            return $answer;
        } );
    }

    /**
     * The group "group" names (a number is an id), or an error answer.
     *
     * @return array id, name -- or error (and groups)
     */
    private function resolveGroup( $group )
    {
        $all = $this->fetchGroups();
        foreach ( $all as $row )
        {
            if ( ctype_digit( $group ) ? $row['id'] === (int)$group : $row['name'] === $group )
            {
                return $row;
            }
        }

        return array(
            'error'  => ctype_digit( $group ) ? "No class group with id {$group}." : "No class group named '{$group}'.",
            'groups' => $all,
        );
    }

    // ── exp_class_describe ────────────────────────────────────────────────────

    public static function describeDescription()
    {
        return 'Describes one content class: its internal fields (object naming pattern, url alias '
             . 'pattern, container flag), its class groups, its names and descriptions per language with the '
             . 'main language, whether it is open in the class editor, and every attribute with identifier, '
             . 'datatype, required flag, translatability and names per language. This is the authoritative '
             . 'attribute layout — prefer it over inferring field names from templates or SQL.';
    }

    public static function describeInputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'identifier' => array(
                    'type'        => 'string',
                    'description' => 'Class identifier, e.g. "folder" or "pdf_page".',
                ),
                'id' => array(
                    'type'        => 'integer',
                    'description' => 'Numeric class id. Use instead of identifier.',
                ),
            ),
            'additionalProperties' => false,
        );
    }

    public function runDescribe( $identifier = null, $id = null )
    {
        return $this->guard( function () use ( $identifier, $id ) {
            if ( $identifier === null && $id === null )
            {
                return array( 'error' => 'Provide either "identifier" or "id".' );
            }

            $class = $id !== null
                ? eZContentClass::fetch( (int)$id )
                : eZContentClass::fetchByIdentifier( (string)$identifier );

            if ( !$class instanceof eZContentClass )
            {
                return array(
                    'error' => $id !== null
                        ? "No content class with id {$id}."
                        : "No content class with identifier '{$identifier}'.",
                    'hint'  => 'Use exp_class_list to see what exists.',
                );
            }

            $attributes = array();
            foreach ( $class->fetchAttributes() as $attribute )
            {
                $attributes[] = array(
                    'id'              => (int)$attribute->attribute( 'id' ),
                    'identifier'      => (string)$attribute->attribute( 'identifier' ),
                    'name'            => (string)$attribute->attribute( 'name' ),
                    'datatype'        => (string)$attribute->attribute( 'data_type_string' ),
                    'is_required'     => (bool)$attribute->attribute( 'is_required' ),
                    'is_searchable'   => (bool)$attribute->attribute( 'is_searchable' ),
                    'is_information_collector' => (bool)$attribute->attribute( 'is_information_collector' ),
                    'can_translate'   => (bool)$attribute->attribute( 'can_translate' ),
                    'placement'       => (int)$attribute->attribute( 'placement' ),
                    'names'           => self::texts( $attribute->nameList() ),
                );
                $descriptions = array_filter( self::texts( $attribute->descriptionList() ), 'strlen' );
                if ( $descriptions !== array() )
                {
                    $attributes[count( $attributes ) - 1]['descriptions'] = $descriptions;
                }
            }

            $initial = eZContentLanguage::fetch( (int)$class->attribute( 'initial_language_id' ) );
            $main    = $class->alwaysAvailableLanguageLocale();
            $pending = $this->pendingVersions( (int)$class->attribute( 'id' ) );

            $answer = array(
                'id'                  => (int)$class->attribute( 'id' ),
                'identifier'          => (string)$class->attribute( 'identifier' ),
                'name'                => (string)$class->attribute( 'name' ),
                'names'               => self::texts( $class->nameList() ),
                'descriptions'        => array_filter( self::texts( $class->descriptionList() ), 'strlen' ),
                'main_language'       => $main ? (string)$main : null,
                'initial_language'    => $initial instanceof eZContentLanguage ? (string)$initial->attribute( 'locale' ) : null,
                'groups'              => $this->groupMemberships()[(int)$class->attribute( 'id' )] ?? array(),
                'is_container'        => (bool)$class->attribute( 'is_container' ),
                'contentobject_name'  => (string)$class->attribute( 'contentobject_name' ),
                'url_alias_name'      => (string)$class->attribute( 'url_alias_name' ),
                'always_available'    => (bool)$class->attribute( 'always_available' ),
                'attribute_count'     => count( $attributes ),
                'attributes'          => $attributes,
            );
            if ( $pending !== array() )
            {
                $answer['pending_versions'] = $pending;
            }

            return $answer;
        } );
    }

    /** @return array locale => text, without the always-available marker */
    private static function texts( $list )
    {
        $list = (array)$list;
        unset( $list['always-available'] );

        return $list;
    }

    // ── kernel access ────────────────────────────────────────────────────────

    /** @return eZContentClass[]|mixed the defined classes */
    protected function fetchClasses()
    {
        return eZContentClass::fetchList();
    }

    /** @return array[] every class group: id, name */
    protected function fetchGroups()
    {
        $out = array();
        foreach ( (array)eZContentClassGroup::fetchList( false, false ) as $row )
        {
            $out[] = array( 'id' => (int)$row['id'], 'name' => (string)$row['name'] );
        }

        return $out;
    }

    /** @return array class id => list of groups (id, name) of the defined classes, in one query */
    protected function groupMemberships()
    {
        $rows = eZPersistentObject::fetchObjectList( eZContentClassClassGroup::definition(), null,
                                                     array( 'contentclass_version' => eZContentClass::VERSION_STATUS_DEFINED ),
                                                     array( 'group_id' => 'asc' ), null, false );
        $out = array();
        foreach ( (array)$rows as $row )
        {
            $out[(int)$row['contentclass_id']][] = array( 'id' => (int)$row['group_id'], 'name' => (string)$row['group_name'] );
        }

        return $out;
    }

    /**
     * Versions 1 (open in the class editor) and 2 (waiting for the object
     * update) of the class, when there are any.
     *
     * @return array[] version, modifier_id, modified (ISO 8601)
     */
    protected function pendingVersions( $classId )
    {
        $rows = eZPersistentObject::fetchObjectList(
            eZContentClass::definition(),
            array( 'version', 'modifier_id', 'modified' ),
            array( 'id'      => (int)$classId,
                   'version' => array( array( eZContentClass::VERSION_STATUS_TEMPORARY, eZContentClass::VERSION_STATUS_MODIFIED ) ) ),
            null,
            null,
            false
        );
        $out = array();
        foreach ( (array)$rows as $row )
        {
            $out[] = array( 'version' => (int)$row['version'], 'modifier_id' => (int)$row['modifier_id'],
                            'modified' => date( 'c', (int)$row['modified'] ) );
        }

        return $out;
    }
}
