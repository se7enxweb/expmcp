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
             . 'name and container flag. Use it to discover what content types exist before querying '
             . 'content or describing a class in detail.';
    }

    public static function listInputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'filter' => array(
                    'type'        => 'string',
                    'description' => 'Case-insensitive substring matched against identifier and name.',
                ),
                'limit' => array(
                    'type'        => 'integer',
                    'description' => 'Maximum classes to return.',
                ),
            ),
            'additionalProperties' => false,
        );
    }

    public function runList( $filter = null, $limit = null )
    {
        return $this->guard( function () use ( $filter, $limit ) {
            $limit   = $this->clampLimit( $limit );
            $classes = eZContentClass::fetchList();

            if ( !is_array( $classes ) )
            {
                return array( 'error' => 'Could not fetch the content class list.' );
            }

            $rows = array();
            foreach ( $classes as $class )
            {
                $identifier = (string)$class->attribute( 'identifier' );
                $name       = (string)$class->attribute( 'name' );

                if ( $filter !== null && $filter !== '' )
                {
                    $needle = mb_strtolower( (string)$filter );
                    if ( !str_contains( mb_strtolower( $identifier ), $needle )
                        && !str_contains( mb_strtolower( $name ), $needle ) )
                    {
                        continue;
                    }
                }

                $rows[] = array(
                    'id'           => (int)$class->attribute( 'id' ),
                    'identifier'   => $identifier,
                    'name'         => $name,
                    'is_container' => (bool)$class->attribute( 'is_container' ),
                );
            }

            $total = count( $rows );

            return array(
                'total'     => $total,
                'returned'  => min( $total, $limit ),
                'truncated' => $total > $limit,
                'classes'   => array_slice( $rows, 0, $limit ),
            );
        } );
    }

    // ── exp_class_describe ────────────────────────────────────────────────────

    public static function describeDescription()
    {
        return 'Describes one content class: its internal fields (object naming pattern, url alias '
             . 'pattern, container flag) and every attribute with identifier, datatype, required flag '
             . 'and translatability. This is the authoritative attribute layout — prefer it over '
             . 'inferring field names from templates or SQL.';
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
                );
            }

            return array(
                'id'                  => (int)$class->attribute( 'id' ),
                'identifier'          => (string)$class->attribute( 'identifier' ),
                'name'                => (string)$class->attribute( 'name' ),
                'is_container'        => (bool)$class->attribute( 'is_container' ),
                'contentobject_name'  => (string)$class->attribute( 'contentobject_name' ),
                'url_alias_name'      => (string)$class->attribute( 'url_alias_name' ),
                'always_available'    => (bool)$class->attribute( 'always_available' ),
                'attribute_count'     => count( $attributes ),
                'attributes'          => $attributes,
            );
        } );
    }
}
