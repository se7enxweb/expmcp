<?php
/**
 * exp_content_meta — the vocabulary content is filed under: sections,
 * object states, languages and tags, and where one object stands in each.
 *
 * Read-only. Tags need the eztags extension; without it "tags" says so and
 * everything else works.
 */
class expMcpContentMetaTool extends expMcpToolBase
{
    /**
     * Bridge-safe: sections, states and languages are the installation's
     * vocabulary, not content; in bridge mode "object" and an object's
     * "tags" need an object the current user may read, and the tag tree
     * needs the tags/read policy.
     */
    public static function bridgeSafe()
    {
        return array( 'exp_content_meta' => array( 'run', 'description', 'inputSchema' ) );
    }

    public static function description()
    {
        return 'Lists the metadata vocabulary of the installation and of one object. "sections": every '
             . 'section; "states": the object state groups with their states; "languages": the content '
             . 'languages and the siteaccess\'s language list; "object": section, states, languages, '
             . 'always-available flag, owner and remote id of one object (node_id, object_id or remote_id); '
             . '"tags": the tags of one object, or the tags below parent_tag_id (eztags only).';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'        => array( 'type' => 'string', 'enum' => array( 'sections', 'states', 'languages', 'object', 'tags' ),
                                          'description' => 'sections (default), states, languages, object or tags.' ),
                'node_id'       => array( 'type' => 'integer', 'description' => 'object/tags: the object by one of its nodes.' ),
                'object_id'     => array( 'type' => 'integer', 'description' => 'object/tags: the object by id.' ),
                'remote_id'     => array( 'type' => 'string', 'description' => 'object/tags: the object by remote id.' ),
                'parent_tag_id' => array( 'type' => 'integer', 'description' => 'tags without an object: list the tags below this tag (default 0, the top level).' ),
                'limit'         => array( 'type' => 'integer', 'description' => 'Rows to return.' ),
                'offset'        => array( 'type' => 'integer', 'description' => 'Rows to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $node_id = null, $object_id = null, $remote_id = null, $parent_tag_id = null,
                         $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $node_id, $object_id, $remote_id, $parent_tag_id, $limit, $offset ) {
            $limit  = $this->clampLimit( $limit );
            $offset = max( 0, (int)$offset );
            $named  = $node_id !== null || $object_id !== null || ( $remote_id !== null && $remote_id !== '' );

            try
            {
                switch ( $action ?? 'sections' )
                {
                    case 'sections':
                        return $this->sections( $limit, $offset );
                    case 'states':
                        return $this->states( $limit, $offset );
                    case 'languages':
                        return $this->languages();
                    case 'object':
                        return $this->objectMeta( $this->resolveObject( $node_id, $object_id, $remote_id )['object'] );
                    case 'tags':
                        if ( !self::featureAvailable( 'eztags' ) )
                        {
                            return $this->unavailable( 'the extension eztags', 'Listing tags' );
                        }
                        if ( !$named && $this->runAsCurrentUser && !$this->userHasAccessTo( 'tags', 'read' ) )
                        {
                            return array( 'error' => 'The current user may not read the tag tree (policy tags/read).' );
                        }
                        return $named
                            ? $this->objectTags( $this->resolveObject( $node_id, $object_id, $remote_id )['object'] )
                            : $this->tagList( (int)$parent_tag_id, $limit, $offset );
                    default:
                        return array( 'error' => "Unknown action '{$action}'.",
                                      'available' => array( 'sections', 'states', 'languages', 'object', 'tags' ) );
                }
            }
            catch ( RuntimeException $e )
            {
                return array( 'error' => $e->getMessage() );
            }
        } );
    }

    private function sections( $limit, $offset )
    {
        $all  = (array)eZSection::fetchList();
        $rows = array();
        foreach ( array_slice( $all, $offset, $limit ) as $section )
        {
            $rows[] = array(
                'id'                         => (int)$section->attribute( 'id' ),
                'name'                       => (string)$section->attribute( 'name' ),
                'identifier'                 => (string)$section->attribute( 'identifier' ),
                'navigation_part_identifier' => (string)$section->attribute( 'navigation_part_identifier' ),
            );
        }

        return $this->page( $rows, count( $all ), $offset, $limit );
    }

    private function states( $limit, $offset )
    {
        $groups = (array)eZContentObjectStateGroup::fetchByOffset( false, false );
        $rows   = array();
        foreach ( array_slice( $groups, $offset, $limit ) as $group )
        {
            $states = array();
            foreach ( (array)$group->states() as $state )
            {
                $translation = $state->attribute( 'current_translation' );
                $states[] = array(
                    'id'         => (int)$state->attribute( 'id' ),
                    'identifier' => (string)$state->attribute( 'identifier' ),
                    'name'       => $translation ? (string)$translation->attribute( 'name' ) : null,
                    'priority'   => (int)$state->attribute( 'priority' ),
                );
            }
            $translation = $group->attribute( 'current_translation' );
            $rows[] = array(
                'id'          => (int)$group->attribute( 'id' ),
                'identifier'  => (string)$group->attribute( 'identifier' ),
                'name'        => $translation ? (string)$translation->attribute( 'name' ) : null,
                'is_internal' => (bool)$group->isInternal(),
                'states'      => $states,
            );
        }

        return $this->page( $rows, count( $groups ), $offset, $limit );
    }

    private function languages()
    {
        $rows = array();
        foreach ( (array)eZContentLanguage::fetchList() as $language )
        {
            $rows[] = array(
                'id'     => (int)$language->attribute( 'id' ),
                'locale' => (string)$language->attribute( 'locale' ),
                'name'   => (string)$language->attribute( 'name' ),
            );
        }

        $prioritized = array();
        foreach ( (array)eZContentLanguage::prioritizedLanguages() as $language )
        {
            $prioritized[] = (string)$language->attribute( 'locale' );
        }

        $siteIni = eZINI::instance( 'site.ini' );

        return array(
            'total'                 => count( $rows ),
            'languages'             => $rows,
            'prioritized'           => $prioritized,
            'site_language_list'    => array_values( (array)$siteIni->variable( 'RegionalSettings', 'SiteLanguageList' ) ),
            'show_untranslated'     => $siteIni->variable( 'RegionalSettings', 'ShowUntranslatedObjects' ) === 'enabled',
        );
    }

    private function objectMeta( eZContentObject $object )
    {
        $section = eZSection::fetch( (int)$object->attribute( 'section_id' ) );

        $states = array();
        foreach ( (array)$object->stateIdentifierArray() as $identifier )
        {
            $states[] = (string)$identifier;
        }

        return array(
            'object_id'        => (int)$object->attribute( 'id' ),
            'name'             => (string)$object->attribute( 'name' ),
            'class_identifier' => (string)$object->attribute( 'class_identifier' ),
            'remote_id'        => (string)$object->attribute( 'remote_id' ),
            'owner_id'         => (int)$object->attribute( 'owner_id' ),
            'section'          => array(
                'id'         => (int)$object->attribute( 'section_id' ),
                'identifier' => $section instanceof eZSection ? (string)$section->attribute( 'identifier' ) : null,
                'name'       => $section instanceof eZSection ? (string)$section->attribute( 'name' ) : null,
            ),
            'states'           => $states,
            'initial_language' => (string)$object->initialLanguageCode(),
            'languages'        => array_values( (array)$object->availableLanguages() ),
            'always_available' => (bool)$object->attribute( 'always_available' ),
            'main_node_id'     => (int)$object->mainNodeID() ?: null,
            'current_version'  => (int)$object->attribute( 'current_version' ),
            'published'        => $object->attribute( 'published' ) ? gmdate( 'c', (int)$object->attribute( 'published' ) ) : null,
            'modified'         => $object->attribute( 'modified' ) ? gmdate( 'c', (int)$object->attribute( 'modified' ) ) : null,
        );
    }

    private function objectTags( eZContentObject $object )
    {
        $byAttribute = array();
        foreach ( (array)$object->dataMap() as $identifier => $attribute )
        {
            if ( (string)$attribute->attribute( 'data_type_string' ) !== 'eztags' )
            {
                continue;
            }
            $tags    = $attribute->content();
            $entries = array();
            if ( is_object( $tags ) && method_exists( $tags, 'tags' ) )
            {
                foreach ( (array)$tags->tags() as $tag )
                {
                    $entries[] = $this->tagRow( $tag );
                }
            }
            $byAttribute[(string)$identifier] = $entries;
        }

        return array(
            'object_id'  => (int)$object->attribute( 'id' ),
            'attributes' => $byAttribute,
            'note'       => $byAttribute === array() ? 'The object has no attribute of the datatype eztags.' : null,
        );
    }

    private function tagList( $parentId, $limit, $offset )
    {
        $params = array( 'parent_id' => $parentId, 'main_tag_id' => 0 );
        $total  = (int)eZTagsObject::fetchListCount( $params );
        $list   = eZTagsObject::fetchList( $params, array( 'offset' => $offset, 'length' => $limit ), array( 'keyword' => 'asc' ) );

        $rows = array();
        foreach ( (array)$list as $tag )
        {
            $rows[] = $this->tagRow( $tag );
        }

        return array( 'parent_tag_id' => $parentId ) + $this->page( $rows, $total, $offset, $limit );
    }

    private function tagRow( $tag )
    {
        if ( !$tag instanceof eZTagsObject )
        {
            return null;
        }

        return array(
            'id'          => (int)$tag->attribute( 'id' ),
            'keyword'     => (string)$tag->attribute( 'keyword' ),
            'parent_id'   => (int)$tag->attribute( 'parent_id' ),
            'main_tag_id' => (int)$tag->attribute( 'main_tag_id' ),
            'remote_id'   => (string)$tag->attribute( 'remote_id' ),
        );
    }
}
