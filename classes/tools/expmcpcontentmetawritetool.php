<?php
/**
 * exp_content_meta_write — what is around an object's content: its section,
 * object states, translations, always-available flag, initial language,
 * remote id, relations, drafts and versions, its published state and its
 * search index entry.
 *
 * Every action names one object (node_id, object_id or remote_id) and checks
 * the write account's rights the way the kernel view for it does. The
 * section applies to a node's whole subtree (as content/action does) unless
 * "section_scope" says otherwise (inherited, object; needs a kernel with
 * eZSection::SCOPE_*), and states can be set on a subtree; both need
 * "confirm_nodes" above one node and become a content job from
 * SynchronousLimit nodes on.
 */
class expMcpContentMetaWriteTool extends expMcpToolBase
{
    const ACTIONS = array( 'set_section', 'set_state', 'remove_translation', 'set_always_available', 'set_initial_language',
                           'add_relation', 'remove_relation', 'remove_drafts', 'restore_version', 'reindex',
                           'remove_archived_versions', 'set_remote_id', 'add_translation', 'republish' );

    /** ezcontentobject.remote_id is varchar(100). */
    const REMOTE_ID_MAX = 100;

    public static function description()
    {
        return 'Changes the metadata of a content object. WRITES TO THE CMS. Name the object with node_id, '
             . 'object_id or remote_id. Actions: "set_section" (section_id; node_id required; section_scope: '
             . '"subtree" (default) the node and its subtree as in the admin, "inherited" the node and the objects '
             . 'below it that have its section, not branches in another section, "object" the object only), "set_state" (state_id; "subtree": true with node_id for every '
             . 'object below), "remove_translation" (language, confirm: true), "add_translation" (language, '
             . 'optional source_language and attributes: publishes a new version with the copied translation), '
             . '"set_always_available" (value), "set_initial_language" (language), "set_remote_id" '
             . '(new_remote_id), "add_relation" / "remove_relation" (to_object_id, common relations), '
             . '"remove_drafts" (every draft of the object, or "version"; confirm: true), '
             . '"remove_archived_versions" (keep: the newest archived versions to keep, default 0; '
             . 'confirm_versions: the count), "restore_version" (version: publishes a copy of that version as the '
             . 'new current one), "republish" (runs the publish operation again for the current version: URL '
             . 'aliases, names, caches, search index) and "reindex" (search index). Subtree changes of more than '
             . 'one node need "confirm_nodes"; from content.ini [ContentJobSettings] SynchronousLimit nodes on they '
             . 'run as a background job. Runs as the write account and is refused where it lacks the right.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'        => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Operation to perform.' ),
                'node_id'       => array( 'type' => 'integer', 'description' => 'The object by one of its nodes (required for set_section and subtree set_state).' ),
                'object_id'     => array( 'type' => 'integer', 'description' => 'The object by id.' ),
                'remote_id'     => array( 'type' => 'string', 'description' => 'The object by remote id.' ),
                'section_id'    => array( 'type' => 'integer', 'description' => 'set_section: the section.' ),
                'section_scope' => array( 'type' => 'string', 'enum' => array( 'subtree', 'inherited', 'object' ), 'default' => 'subtree',
                                          'description' => 'set_section: which objects below the node get the section too: subtree (all), inherited (those in the section the node\'s object has; a branch in another section keeps its section) or object (none).' ),
                'state_id'      => array( 'type' => 'integer', 'description' => 'set_state: the object state.' ),
                'subtree'       => array( 'type' => 'boolean', 'description' => 'set_state: every object below node_id too.' ),
                'language'      => array( 'type' => 'string', 'description' => 'remove_translation / set_initial_language / add_translation: language code, e.g. ger-DE.' ),
                'source_language' => array( 'type' => 'string', 'description' => 'add_translation: the translation to copy from (default: the initial language).' ),
                'attributes'    => array( 'type' => 'object', 'additionalProperties' => true,
                                          'description' => 'add_translation: values for the new translation, keyed by attribute identifier, in the fromString() form; translatable attributes only.' ),
                'new_remote_id' => array( 'type' => 'string', 'description' => 'set_remote_id: the new remote id of the object (1 to 100 characters, no whitespace). "remote_id" only names the object.' ),
                'value'         => array( 'type' => 'boolean', 'description' => 'set_always_available: the new flag.' ),
                'to_object_id'  => array( 'type' => 'integer', 'description' => 'add_relation / remove_relation: the related object.' ),
                'version'       => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647, 'description' => 'remove_drafts: only this draft; restore_version: the version to restore.' ),
                'confirm'       => array( 'type' => 'boolean', 'description' => 'remove_translation / remove_drafts / restore_version: must be true.' ),
                'confirm_nodes' => array( 'type' => 'integer', 'description' => 'set_section / subtree set_state: the number of nodes affected.' ),
                'keep'          => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 2147483647, 'default' => 0,
                                          'description' => 'remove_archived_versions: how many of the newest archived versions to keep.' ),
                'confirm_versions' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 2147483647,
                                             'description' => 'remove_archived_versions: the number of versions removed, as the unconfirmed call reported it.' ),
                'mode'          => array( 'type' => 'string', 'enum' => array( 'auto', 'now', 'job' ), 'description' => 'Subtree changes: auto (default), now or job.' ),
            ),
            'required'             => array( 'action' ),
            'additionalProperties' => false,
        );
    }

    public function run( $action, $node_id = null, $object_id = null, $remote_id = null, $section_id = null, $state_id = null,
                         $subtree = null, $language = null, $value = null, $to_object_id = null, $version = null,
                         $confirm = null, $confirm_nodes = null, $mode = null, $keep = null, $confirm_versions = null,
                         $new_remote_id = null, $source_language = null, $attributes = null, $section_scope = null )
    {
        return $this->guard( function () use ( $action, $node_id, $object_id, $remote_id, $section_id, $state_id, $subtree,
                                               $language, $value, $to_object_id, $version, $confirm, $confirm_nodes, $mode,
                                               $keep, $confirm_versions, $new_remote_id, $source_language, $attributes,
                                               $section_scope ) {
            try
            {
                $this->assertWritable( (string)$action );
                if ( !in_array( $action, self::ACTIONS, true ) )
                {
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
                }
                $resolved = $this->resolveObject( $node_id, $object_id, $remote_id );
                $object   = $resolved['object'];
                $node     = $resolved['node'];
                $this->writeGuard->activate();

                switch ( $action )
                {
                    case 'set_section':
                        return $this->setSection( $node, $section_id, $confirm_nodes, $mode, $section_scope );
                    case 'set_state':
                        return $this->setState( $object, $node, $state_id, (bool)$subtree, $confirm_nodes, $mode );
                    case 'remove_translation':
                        return $this->removeTranslation( $object, $language, $confirm );
                    case 'set_always_available':
                        return $this->setAlwaysAvailable( $object, $value );
                    case 'set_initial_language':
                        return $this->setInitialLanguage( $object, $language );
                    case 'add_relation':
                    case 'remove_relation':
                        return $this->relation( $object, $to_object_id, $action === 'add_relation' );
                    case 'remove_drafts':
                        return $this->removeDrafts( $object, $version, $confirm );
                    case 'restore_version':
                        return $this->restoreVersion( $object, $version, $confirm );
                    case 'reindex':
                        return $this->reindex( $object );
                    case 'remove_archived_versions':
                        return $this->removeArchivedVersions( $object, $keep, $confirm_versions );
                    case 'set_remote_id':
                        return $this->setRemoteId( $object, $new_remote_id );
                    case 'add_translation':
                        return $this->addTranslation( $object, $language, $source_language, $attributes );
                    case 'republish':
                        return $this->republish( $object );
                }
            }
            catch ( RuntimeException $e )
            {
                return array( 'action' => (string)$action, 'siteaccess' => $this->siteAccess, 'performed' => false, 'error' => $e->getMessage() );
            }

            return array( 'error' => 'Unreachable.' );
        } );
    }

    // ── actions ──────────────────────────────────────────────────────────────

    private function setSection( $node, $sectionId, $confirm, $mode, $scope = null )
    {
        $scope = $scope === null || $scope === '' ? 'subtree' : (string)$scope;
        if ( !in_array( $scope, array( 'subtree', 'inherited', 'object' ), true ) )
        {
            throw new RuntimeException( "Unknown section_scope '{$scope}': use subtree, inherited or object." );
        }
        if ( $scope !== 'subtree' && !defined( 'eZSection::SCOPE_OBJECT' ) )
        {
            throw new RuntimeException( "section_scope '{$scope}' needs a kernel that assigns sections by scope (eZSection::SCOPE_*); this one assigns the whole subtree only." );
        }
        if ( !$node instanceof eZContentObjectTreeNode )
        {
            throw new RuntimeException( 'set_section needs "node_id": the section is set on a node and its subtree.' );
        }
        $section = $sectionId ? eZSection::fetch( (int)$sectionId ) : null;
        if ( !$section instanceof eZSection )
        {
            throw new RuntimeException( "Section {$sectionId} does not exist." );
        }
        $user     = $this->writeGuard->user();
        $object   = $node->object();
        $sectionId = (int)$sectionId;
        if ( !$user->canAssignSection( $sectionId ) || !$user->canAssignSectionToObject( $sectionId, $object ) )
        {
            throw new RuntimeException( sprintf( "The write account '%s' may not assign the section '%s' to node %d.",
                $this->writeGuard->login(), (string)$section->attribute( 'name' ), (int)$node->attribute( 'node_id' ) ) );
        }

        // object: one node; inherited: at most the subtree (branches in another section are left out)
        $size = $scope === 'object' ? 1 : expMcpContentJobTool::subtreeSize( $node );
        $refused = $this->confirmNodes( 'set_section', $node, $size, $confirm );
        if ( $refused !== null )
        {
            return $refused;
        }
        $nodeId = (int)$node->attribute( 'node_id' );
        $jobParams = array( 'node_id' => $nodeId, 'section_id' => $sectionId );
        $opParams  = array( 'node_id' => $nodeId, 'selected_section_id' => $sectionId );
        $oldSectionId = false;
        if ( $scope !== 'subtree' )
        {
            $jobParams['scope'] = $opParams['scope'] = $scope;
            if ( $scope === 'inherited' )
            {
                $oldSectionId = $opParams['old_section_id'] = (int)$object->attribute( 'section_id' );
            }
        }
        $result = expMcpContentJobTool::runOrJob( 'section', $jobParams, $mode, $user,
            static function () use ( $nodeId, $sectionId, $opParams, $scope, $oldSectionId ) {
                expMcpLocationWriteTool::operation( 'updatesection', $opParams,
                    static function () use ( $nodeId, $sectionId, $scope, $oldSectionId ) {
                        return $scope === 'subtree'
                            ? eZContentOperationCollection::updateSection( $nodeId, $sectionId )
                            : eZContentOperationCollection::updateSection( $nodeId, $sectionId, true, $scope, $oldSectionId );
                    } );

                return array( 'performed' => true );
            } );

        $details = array( 'node_id' => $nodeId, 'section_id' => $sectionId, 'nodes' => $size );
        if ( $scope !== 'subtree' )
        {
            $details['section_scope'] = $scope;
        }

        return $this->finish( 'set_section', $result + array( 'section_id' => $sectionId, 'nodes' => $size, 'section_scope' => $scope ),
            array( (int)$object->attribute( 'id' ) ), $details );
    }

    private function setState( eZContentObject $object, $node, $stateId, $subtree, $confirm, $mode )
    {
        $state = $stateId ? eZContentObjectState::fetchById( (int)$stateId ) : null;
        if ( !$state instanceof eZContentObjectState )
        {
            throw new RuntimeException( "Object state {$stateId} does not exist." );
        }
        $stateId = (int)$stateId;
        $allowed = array_map( 'intval', (array)$object->attribute( 'allowed_assign_state_id_list' ) );
        if ( !in_array( $stateId, $allowed, true ) )
        {
            throw new RuntimeException( sprintf( "The write account '%s' may not set the state '%s' on object %d.",
                $this->writeGuard->login(), (string)$state->attribute( 'identifier' ), (int)$object->attribute( 'id' ) ) );
        }

        if ( !$subtree )
        {
            $objectId = (int)$object->attribute( 'id' );
            expMcpLocationWriteTool::operation( 'updateobjectstate', array( 'object_id' => $objectId, 'state_id_list' => array( $stateId ) ),
                static function () use ( $objectId, $stateId ) { return eZContentOperationCollection::updateObjectState( $objectId, array( $stateId ) ); } );

            return $this->finish( 'set_state', array( 'mode' => 'now', 'performed' => true, 'state_id' => $stateId,
                                                       'states' => $this->states( $objectId ) ),
                array( $objectId ), array( 'object_id' => $objectId, 'state_id' => $stateId ) );
        }

        if ( !$node instanceof eZContentObjectTreeNode )
        {
            throw new RuntimeException( 'set_state with "subtree" needs "node_id".' );
        }
        $size = expMcpContentJobTool::subtreeSize( $node );
        $refused = $this->confirmNodes( 'set_state', $node, $size, $confirm );
        if ( $refused !== null )
        {
            return $refused;
        }
        $nodeId = (int)$node->attribute( 'node_id' );
        $result = expMcpContentJobTool::runOrJob( 'state', array( 'node_id' => $nodeId, 'state_id' => $stateId ), $mode, $this->writeGuard->user(),
            static function () use ( $node, $stateId ) {
                $done = 0;
                $nodes = array_merge( array( $node ), (array)$node->subTree( array( 'IgnoreVisibility' => true, 'Limitation' => array() ) ) );
                foreach ( $nodes as $n )
                {
                    $o = $n->object();
                    if ( (int)$n->attribute( 'node_id' ) !== (int)$o->attribute( 'main_node_id' )
                         || !in_array( $stateId, array_map( 'intval', (array)$o->attribute( 'allowed_assign_state_id_list' ) ), true ) )
                    {
                        continue;
                    }
                    $oid = (int)$o->attribute( 'id' );
                    expMcpLocationWriteTool::operation( 'updateobjectstate', array( 'object_id' => $oid, 'state_id_list' => array( $stateId ) ),
                        static function () use ( $oid, $stateId ) { return eZContentOperationCollection::updateObjectState( $oid, array( $stateId ) ); } );
                    $done++;
                }

                return array( 'performed' => true, 'objects' => $done );
            } );

        return $this->finish( 'set_state', $result + array( 'state_id' => $stateId, 'nodes' => $size ),
            array( (int)$object->attribute( 'id' ) ), array( 'node_id' => $nodeId, 'state_id' => $stateId, 'subtree' => true, 'nodes' => $size ) );
    }

    private function removeTranslation( eZContentObject $object, $language, $confirm )
    {
        $lang = $this->language( $language );
        $this->writeGuard->assertCan( $object, 'edit' );
        $objectId = (int)$object->attribute( 'id' );
        $codes    = array_keys( (array)$object->allLanguages() );
        if ( !in_array( (string)$lang->attribute( 'locale' ), $codes, true ) )
        {
            throw new RuntimeException( "Object {$objectId} has no {$language} translation." );
        }
        if ( count( $codes ) <= 1 )
        {
            throw new RuntimeException( 'This is the last translation of the object; remove the object instead.' );
        }
        if ( (int)$object->attribute( 'initial_language_id' ) === (int)$lang->attribute( 'id' ) )
        {
            throw new RuntimeException( 'The initial language cannot be removed; set another one first (set_initial_language).' );
        }
        if ( $confirm !== true )
        {
            return array( 'action' => 'remove_translation', 'object_id' => $objectId, 'language' => $language, 'performed' => false,
                          'confirmation_required' => true,
                          'message' => "Removing the {$language} translation of object {$objectId} cannot be undone. Repeat the call with \"confirm\": true." );
        }
        $languageId = (int)$lang->attribute( 'id' );
        expMcpLocationWriteTool::operation( 'removetranslation', array( 'object_id' => $objectId, 'language_id_list' => array( $languageId ), 'node_id' => (int)$object->attribute( 'main_node_id' ) ),
            static function () use ( $objectId, $languageId ) { return eZContentOperationCollection::removeTranslation( $objectId, array( $languageId ) ); } );
        eZContentObject::clearCache( array( $objectId ) );

        return $this->finish( 'remove_translation', array( 'mode' => 'now', 'performed' => true,
                                                            'languages' => array_keys( (array)eZContentObject::fetch( $objectId )->allLanguages() ) ),
            array( $objectId ), array( 'object_id' => $objectId, 'language' => $language ) );
    }

    private function setAlwaysAvailable( eZContentObject $object, $value )
    {
        if ( $value === null )
        {
            throw new RuntimeException( 'set_always_available requires "value".' );
        }
        $this->writeGuard->assertCan( $object, 'edit' );
        $objectId = (int)$object->attribute( 'id' );
        $new      = (bool)$value;
        expMcpLocationWriteTool::operation( 'updatealwaysavailable', array( 'object_id' => $objectId, 'new_always_available' => $new, 'node_id' => (int)$object->attribute( 'main_node_id' ) ),
            static function () use ( $objectId, $new ) { return eZContentOperationCollection::updateAlwaysAvailable( $objectId, $new ); } );
        eZContentObject::clearCache( array( $objectId ) );

        return $this->finish( 'set_always_available', array( 'mode' => 'now', 'performed' => true,
                                                              'always_available' => (bool)eZContentObject::fetch( $objectId )->isAlwaysAvailable() ),
            array( $objectId ), array( 'object_id' => $objectId, 'value' => $new ) );
    }

    private function setInitialLanguage( eZContentObject $object, $language )
    {
        $lang = $this->language( $language );
        $this->writeGuard->assertCan( $object, 'edit' );
        $objectId = (int)$object->attribute( 'id' );
        if ( !in_array( (string)$lang->attribute( 'locale' ), array_keys( (array)$object->allLanguages() ), true ) )
        {
            throw new RuntimeException( "Object {$objectId} has no {$language} translation to make the initial language." );
        }
        $languageId = (int)$lang->attribute( 'id' );
        expMcpLocationWriteTool::operation( 'updateinitiallanguage', array( 'object_id' => $objectId, 'new_initial_language_id' => $languageId, 'node_id' => (int)$object->attribute( 'main_node_id' ) ),
            static function () use ( $objectId, $languageId ) { return eZContentOperationCollection::updateInitialLanguage( $objectId, $languageId ); } );
        eZContentObject::clearCache( array( $objectId ) );
        $fresh = eZContentObject::fetch( $objectId );

        return $this->finish( 'set_initial_language', array( 'mode' => 'now', 'performed' => true,
                                                              'initial_language' => (string)$fresh->attribute( 'initial_language_code' ) ),
            array( $objectId ), array( 'object_id' => $objectId, 'language' => $language ) );
    }

    private function relation( eZContentObject $object, $toId, $add )
    {
        if ( $toId === null )
        {
            throw new RuntimeException( '"to_object_id" is required.' );
        }
        $to = eZContentObject::fetch( (int)$toId );
        if ( !$to instanceof eZContentObject )
        {
            throw new RuntimeException( "Object {$toId} does not exist." );
        }
        $this->writeGuard->assertCan( $object, 'edit' );
        $this->writeGuard->assertCan( $to, 'read' );
        $objectId = (int)$object->attribute( 'id' );
        $toId     = (int)$toId;
        if ( $objectId === $toId )
        {
            throw new RuntimeException( 'An object cannot be related to itself.' );
        }
        $existing = array();
        foreach ( (array)$object->relatedObjects( false, 0, false, false, array( 'AllRelations' => eZContentObject::RELATION_COMMON ) ) as $related )
        {
            $existing[] = (int)$related->attribute( 'id' );
        }
        $has = in_array( $toId, $existing, true );
        if ( $add && $has )
        {
            throw new RuntimeException( "Object {$objectId} is related to {$toId} already." );
        }
        if ( !$add && !$has )
        {
            throw new RuntimeException( "Object {$objectId} has no common relation to {$toId}." );
        }

        expMcpDatasetImportGuard::transactionWithExceptions( eZDB::instance(), static function () use ( $object, $toId, $add )
        {
            if ( $add )
            {
                $object->addContentObjectRelation( $toId, (int)$object->attribute( 'current_version' ), 0, eZContentObject::RELATION_COMMON );
            }
            else
            {
                $object->removeContentObjectRelation( $toId, (int)$object->attribute( 'current_version' ), 0, eZContentObject::RELATION_COMMON );
            }
        } );
        eZContentCacheManager::clearContentCacheIfNeeded( $objectId );

        $action = $add ? 'add_relation' : 'remove_relation';

        return $this->finish( $action, array( 'mode' => 'now', 'performed' => true, 'object_id' => $objectId, 'to_object_id' => $toId ),
            array( $objectId, $toId ), array( 'object_id' => $objectId, 'to_object_id' => $toId ) );
    }

    private function removeDrafts( eZContentObject $object, $version, $confirm )
    {
        $objectId = (int)$object->attribute( 'id' );
        $drafts   = array();
        foreach ( (array)$object->versions() as $v )
        {
            if ( !in_array( (int)$v->attribute( 'status' ), array( eZContentObjectVersion::STATUS_DRAFT, eZContentObjectVersion::STATUS_INTERNAL_DRAFT ), true ) )
            {
                continue;
            }
            if ( $version !== null && (int)$v->attribute( 'version' ) !== (int)$version )
            {
                continue;
            }
            $drafts[] = $v;
        }
        if ( $drafts === array() )
        {
            throw new RuntimeException( $version !== null ? "Object {$objectId} has no draft {$version}." : "Object {$objectId} has no drafts." );
        }
        $numbers = array_map( static function ( $v ) { return (int)$v->attribute( 'version' ); }, $drafts );
        if ( $confirm !== true )
        {
            return array( 'action' => 'remove_drafts', 'object_id' => $objectId, 'drafts' => $numbers, 'performed' => false,
                          'confirmation_required' => true,
                          'message' => sprintf( 'Removing %d draft(s) of object %d cannot be undone. Repeat the call with "confirm": true.', count( $numbers ), $objectId ) );
        }
        foreach ( $drafts as $v )
        {
            if ( !$v->canVersionRemove() )
            {
                throw new RuntimeException( sprintf( "The write account '%s' may not remove version %d of object %d (content/versionremove).",
                    $this->writeGuard->login(), (int)$v->attribute( 'version' ), $objectId ) );
            }
        }
        expMcpDatasetImportGuard::transactionWithExceptions( eZDB::instance(), static function () use ( $drafts )
        {
            foreach ( $drafts as $v )
            {
                $v->removeThis();
            }
        } );

        return $this->finish( 'remove_drafts', array( 'mode' => 'now', 'performed' => true, 'removed' => $numbers ),
            array( $objectId ), array( 'object_id' => $objectId, 'versions' => $numbers ) );
    }

    private function restoreVersion( eZContentObject $object, $version, $confirm )
    {
        if ( $version === null )
        {
            throw new RuntimeException( 'restore_version requires "version".' );
        }
        $objectId = (int)$object->attribute( 'id' );
        $old      = $object->version( (int)$version );
        if ( !$old instanceof eZContentObjectVersion || (int)$old->attribute( 'status' ) === eZContentObjectVersion::STATUS_INTERNAL_DRAFT )
        {
            throw new RuntimeException( "Object {$objectId} has no version {$version} to restore." );
        }
        if ( (int)$version === (int)$object->attribute( 'current_version' ) )
        {
            throw new RuntimeException( "Version {$version} is the current version already." );
        }
        $this->writeGuard->assertCan( $object, 'edit' );
        $language = $old->initialLanguageCode();
        if ( !$object->editAccess( $old, $language ) )
        {
            throw new RuntimeException( "The write account may not edit the {$language} translation of object {$objectId}." );
        }
        if ( $confirm !== true )
        {
            return array( 'action' => 'restore_version', 'object_id' => $objectId, 'version' => (int)$version, 'performed' => false,
                          'confirmation_required' => true,
                          'message' => sprintf( 'Restoring version %d publishes it as a new version of object %d. Repeat the call with "confirm": true.', (int)$version, $objectId ) );
        }

        $new = (int)expMcpDatasetImportGuard::transactionWithExceptions( eZDB::instance(), static function () use ( $object, $version, $language )
        {
            return $object->copyRevertTo( (int)$version, $language );
        } );
        if ( $new <= 0 )
        {
            throw new RuntimeException( 'The copy of the version could not be created.' );
        }
        $result = eZOperationHandler::execute( 'content', 'publish', array( 'object_id' => $objectId, 'version' => $new ) );
        eZContentObject::clearCache( array( $objectId ) );
        $fresh = eZContentObject::fetch( $objectId );
        if ( (int)$fresh->attribute( 'current_version' ) !== $new )
        {
            return array( 'action' => 'restore_version', 'performed' => false, 'draft_version' => $new,
                          'status' => is_array( $result ) ? ( $result['status'] ?? null ) : null,
                          'error' => "The copy was created as draft {$new} but not published (a workflow may hold it)." );
        }

        return $this->finish( 'restore_version', array( 'mode' => 'now', 'performed' => true, 'restored_from' => (int)$version,
                                                         'current_version' => $new ),
            array( $objectId ), array( 'object_id' => $objectId, 'from_version' => (int)$version, 'new_version' => $new ) );
    }

    private function reindex( eZContentObject $object )
    {
        $this->writeGuard->assertCan( $object, 'edit' );
        $objectId = (int)$object->attribute( 'id' );
        $ok = eZSearch::addObject( $object, true );

        return $this->finish( 'reindex', array( 'mode' => 'now', 'performed' => (bool)$ok, 'engine' => get_class( eZSearch::getEngine() ) ),
            array( $objectId ), array( 'object_id' => $objectId ) );
    }

    /**
     * Removes archived versions, as content/history does for the ones ticked
     * there: removeThis() per version, edit on the object and
     * content/versionremove on every version. Never the published version,
     * drafts or pending versions. The newest "keep" archived versions (by
     * modification time, as the kernel's own history limit counts them) stay.
     * An "archived" version that is the object's current version (inconsistent
     * data) is never removed and reported in "skipped_current".
     */
    private function removeArchivedVersions( eZContentObject $object, $keep, $confirm )
    {
        $keep = $keep === null ? 0 : (int)$keep;
        if ( $keep < 0 )
        {
            throw new RuntimeException( '"keep" must be 0 or more.' );
        }
        $objectId = (int)$object->attribute( 'id' );
        $this->writeGuard->assertCan( $object, 'edit' );

        $archived = array();
        $rows     = array();
        $skipped  = array();
        $current  = (int)$object->attribute( 'current_version' );
        foreach ( (array)$object->versions( true, array( 'conditions' => array( 'status' => eZContentObjectVersion::STATUS_ARCHIVED ) ) ) as $v )
        {
            if ( (int)$v->attribute( 'status' ) !== eZContentObjectVersion::STATUS_ARCHIVED )
            {
                continue;
            }
            $number = (int)$v->attribute( 'version' );
            if ( $number === $current )
            {
                $skipped[] = $number;
                continue;
            }
            $archived[$number] = $v;
            $rows[] = array( 'version' => $number, 'modified' => (int)$v->attribute( 'modified' ) );
        }
        list( $remove, $kept ) = self::archivedSelection( $rows, $keep );
        $limit = $this->historyLimit( $object );
        $extra = $skipped === array() ? array() : array(
            'skipped_current' => $skipped,
            'warning'         => sprintf( 'Version %d is marked archived but is the current version of object %d (inconsistent data); it is never removed.', $skipped[0], $objectId ),
        );
        if ( $remove === array() )
        {
            return array( 'action' => 'remove_archived_versions', 'siteaccess' => $this->siteAccess, 'object_id' => $objectId,
                          'performed' => false, 'archived' => count( $rows ), 'kept' => $kept, 'removed' => array(),
                          'history_limit' => $limit ) + $extra + array(
                          'message' => sprintf( 'Object %d has %d archived version(s) and keep is %d: nothing to remove.', $objectId, count( $rows ), $keep ) );
        }

        $denied = array();
        foreach ( $remove as $number )
        {
            if ( !$archived[$number]->canVersionRemove() )
            {
                $denied[] = $number;
            }
        }
        if ( $denied !== array() )
        {
            throw new RuntimeException( sprintf( "The write account '%s' may not remove version(s) %s of object %d (content/versionremove); nothing was removed.",
                $this->writeGuard->login(), implode( ', ', $denied ), $objectId ) );
        }
        if ( $confirm === null || (int)$confirm !== count( $remove ) )
        {
            return array( 'action' => 'remove_archived_versions', 'siteaccess' => $this->siteAccess, 'object_id' => $objectId,
                          'performed' => false, 'confirmation_required' => true,
                          'versions' => $remove, 'affected_versions' => count( $remove ), 'kept' => $kept,
                          'current_version' => $current, 'history_limit' => $limit ) + $extra + array(
                          'message' => sprintf( 'Removing %d archived version(s) of object %d cannot be undone. Repeat the call with "confirm_versions": %d.',
                                                count( $remove ), $objectId, count( $remove ) ) );
        }

        $db = $this->database();
        $this->transaction( $db, static function () use ( $remove, $archived ) {
            foreach ( $remove as $number )
            {
                $archived[$number]->removeThis();
            }
        }, sprintf( 'Removing the archived versions of object %d failed; nothing was removed', $objectId ) );
        eZContentObject::clearCache( array( $objectId ) );

        return $this->finish( 'remove_archived_versions', array( 'mode' => 'now', 'performed' => true, 'removed' => $remove, 'kept' => $kept,
                                                                  'current_version' => $current,
                                                                  'history_limit' => $limit ) + $extra,
            array( $objectId ), array( 'object_id' => $objectId, 'versions' => $remove, 'keep' => $keep ) );
    }

    /**
     * Gives the object a new remote id (ezcontentobject.remote_id, unique).
     * The remote ids of its nodes stay as they are.
     */
    private function setRemoteId( eZContentObject $object, $newRemoteId )
    {
        $problem = self::remoteIdProblem( $newRemoteId );
        if ( $problem !== null )
        {
            throw new RuntimeException( $problem );
        }
        $newRemoteId = (string)$newRemoteId;
        $objectId    = (int)$object->attribute( 'id' );
        $old         = (string)$object->attribute( 'remote_id' );
        // The right first: who may not edit the object learns nothing about
        // which remote ids other objects hold.
        $this->writeGuard->assertCan( $object, 'edit' );
        if ( $old === $newRemoteId )
        {
            throw new RuntimeException( "Object {$objectId} has the remote id '{$newRemoteId}' already." );
        }
        $holder = $this->remoteIdHolder( $newRemoteId );
        if ( $holder !== null && $holder !== $objectId )
        {
            throw new RuntimeException( sprintf( "The remote id '%s' belongs to object %d; remote ids are unique.", $newRemoteId, $holder ) );
        }

        $db = $this->database();
        try
        {
            $this->transaction( $db, static function () use ( $object, $newRemoteId ) {
                $object->setAttribute( 'remote_id', $newRemoteId );
                $object->sync( array( 'remote_id' ) );
            }, 'The remote id could not be written' );
        }
        catch ( RuntimeException $e )
        {
            $object->setAttribute( 'remote_id', $old );
            $holder = $this->remoteIdHolder( $newRemoteId );

            return array( 'action' => 'set_remote_id', 'siteaccess' => $this->siteAccess, 'object_id' => $objectId, 'performed' => false,
                          'remote_id' => $old,
                          'error' => $holder !== null && $holder !== $objectId
                              ? sprintf( "The remote id '%s' was taken by object %d in the meantime; nothing was changed.", $newRemoteId, $holder )
                              : $e->getMessage() );
        }
        eZContentObject::clearCache( array( $objectId ) );
        $fresh = eZContentObject::fetch( $objectId );
        $now   = $fresh instanceof eZContentObject ? (string)$fresh->attribute( 'remote_id' ) : null;
        if ( $now !== $newRemoteId )
        {
            return array( 'action' => 'set_remote_id', 'siteaccess' => $this->siteAccess, 'object_id' => $objectId, 'performed' => false,
                          'remote_id' => $now,
                          'error' => sprintf( "The remote id of object %d reads '%s' after the write, not '%s'; check it with exp_content_meta.",
                                              $objectId, (string)$now, $newRemoteId ) );
        }
        $search = self::registerSearch( $objectId );

        return $this->finish( 'set_remote_id', array( 'mode' => 'now', 'performed' => true, 'object_id' => $objectId,
                                                       'old_remote_id' => $old, 'remote_id' => $now,
                                                       'search_index' => $search ),
            array( $objectId ), array( 'object_id' => $objectId, 'old_remote_id' => $old, 'remote_id' => $newRemoteId ) );
    }

    /**
     * Adds a translation as content/edit does when a new language is chosen:
     * createNewVersionIn( target, source ) copies the source translation into a
     * new version, then the publish operation publishes it. Non-translatable
     * attributes are shared by all translations and cannot be set here.
     */
    private function addTranslation( eZContentObject $object, $language, $sourceLanguage, $attributes )
    {
        $target   = $this->language( $language );
        $locale   = (string)$target->attribute( 'locale' );
        $objectId = (int)$object->attribute( 'id' );
        $existing = array_keys( (array)$object->allLanguages() );
        if ( in_array( $locale, $existing, true ) )
        {
            throw new RuntimeException( "Object {$objectId} has a {$locale} translation already; edit it with exp_content_write." );
        }
        if ( $sourceLanguage === null || $sourceLanguage === '' )
        {
            $source = (string)$object->attribute( 'initial_language_code' );
        }
        else
        {
            $source = (string)$this->language( $sourceLanguage )->attribute( 'locale' );
        }
        if ( !in_array( $source, $existing, true ) )
        {
            throw new RuntimeException( "Object {$objectId} has no {$source} translation to copy from (it has: " . implode( ', ', $existing ) . ').' );
        }
        if ( $attributes !== null && !is_array( $attributes ) )
        {
            throw new RuntimeException( '"attributes" must be an object keyed by attribute identifier.' );
        }
        $attributes = (array)$attributes;
        list( $values, $errors ) = self::stringValues( $attributes );
        $errors = array_merge( $errors, self::translationAttributeErrors( array_keys( $values ), self::classAttributeTranslatable( $object ) ) );
        if ( $errors !== array() )
        {
            return array( 'action' => 'add_translation', 'siteaccess' => $this->siteAccess, 'object_id' => $objectId,
                          'performed' => false, 'errors' => $errors,
                          'error' => 'Attribute values not accepted; nothing was created.' );
        }
        $this->writeGuard->assertCan( $object, 'edit', $locale );

        // createNewVersionIn( ..., versionCheck true ) removes the oldest
        // archived version when the history limit is reached; say which.
        $before = self::versionNumbers( $object );
        $db     = $this->database();
        $db->begin();
        try
        {
            $version = $object->createNewVersionIn( $locale, $source, false, true, eZContentObjectVersion::STATUS_DRAFT );
        }
        catch ( Throwable $e )
        {
            $db->rollback();
            throw new RuntimeException( "The new {$locale} version of object {$objectId} could not be created: " . $e->getMessage() );
        }
        $number = $version instanceof eZContentObjectVersion ? (int)$version->attribute( 'version' ) : 0;
        if ( $number <= 0 )
        {
            $db->rollback();
            throw new RuntimeException( "The new {$locale} version of object {$objectId} could not be created." );
        }
        $historyRemoved = array_values( array_diff( $before, self::versionNumbers( $object ) ) );
        $rejected = array();
        try
        {
            if ( $values !== array() )
            {
                foreach ( (array)$version->contentObjectAttributes( $locale ) as $attribute )
                {
                    $identifier = (string)$attribute->attribute( 'contentclass_attribute_identifier' );
                    if ( !array_key_exists( $identifier, $values ) )
                    {
                        continue;
                    }
                    $accepted = $attribute->fromString( $values[$identifier] ) !== false;
                    $attribute->store();
                    if ( !$accepted || ( $values[$identifier] !== '' && !$attribute->hasContent() ) )
                    {
                        $rejected[] = array( 'attribute' => $identifier, 'reason' => 'the datatype refused the value (fromString())' );
                    }
                }
            }
            if ( $rejected !== array() )
            {
                $version->removeThis();
            }
        }
        catch ( Throwable $e )
        {
            // A datatype that throws must not leave the transaction open or
            // the draft behind.
            $db->rollback();
            throw new RuntimeException( "The new {$locale} version of object {$objectId} could not be filled; nothing was kept: "
                                        . $e->getMessage() );
        }
        if ( $rejected !== array() )
        {
            $db->commit();

            return array( 'action' => 'add_translation', 'siteaccess' => $this->siteAccess, 'object_id' => $objectId,
                          'performed' => false, 'errors' => $rejected, 'history_removed_versions' => $historyRemoved,
                          'error' => 'Attribute values not accepted; the new version was removed again.'
                                   . ( $historyRemoved === array() ? '' : ' Creating it had already removed archived version(s) '
                                       . implode( ', ', $historyRemoved ) . ' (content.ini [VersionManagement] history limit).' ) );
        }
        $db->commit();

        $result = $this->publishSynchronously( $objectId, $number );
        eZContentObject::clearCache( array( $objectId ) );
        $fresh = eZContentObject::fetch( $objectId );
        if ( !$fresh instanceof eZContentObject || (int)$fresh->attribute( 'current_version' ) !== $number )
        {
            $left = $fresh instanceof eZContentObject ? $fresh->version( $number ) : null;

            return array( 'action' => 'add_translation', 'siteaccess' => $this->siteAccess, 'object_id' => $objectId,
                          'performed' => false, 'draft_version' => $number, 'history_removed_versions' => $historyRemoved,
                          'version_status' => $left instanceof eZContentObjectVersion ? (int)$left->attribute( 'status' ) : null,
                          'status' => is_array( $result ) ? ( $result['status'] ?? null ) : null,
                          'error' => "The {$locale} translation was created as version {$number} but not published (a publish workflow, "
                                   . 'such as an approval, holds it). Finish the workflow in the administration interface, or remove '
                                   . 'the version with remove_drafts once it is a draft again.' );
        }

        return $this->finish( 'add_translation', array( 'mode' => 'now', 'performed' => true, 'object_id' => $objectId,
                                                         'language' => $locale, 'copied_from' => $source, 'version' => $number,
                                                         'set_attributes' => array_keys( $values ),
                                                         'history_removed_versions' => $historyRemoved,
                                                         'languages' => array_keys( (array)$fresh->allLanguages() ) ),
            array( $objectId ), array( 'object_id' => $objectId, 'language' => $locale, 'source_language' => $source, 'version' => $number ) );
    }

    /**
     * Runs the publish operation again for the current version, as
     * "eep contentobject republish" does: no new version; names, URL
     * aliases, view caches and the search index entry are regenerated, the
     * publish workflow triggers run and the object's modification time is
     * set to now. The operation first sets the version to pending; an object
     * that already has a pending or queued version is refused, and
     * asynchronous publishing is switched off for the call, so that only a
     * workflow can leave the version pending -- which the answer then says.
     */
    private function republish( eZContentObject $object )
    {
        $objectId = (int)$object->attribute( 'id' );
        $current  = (int)$object->attribute( 'current_version' );
        if ( !(int)$object->attribute( 'main_node_id' ) )
        {
            throw new RuntimeException( "Object {$objectId} is not published (no main node); there is nothing to republish." );
        }
        $this->writeGuard->assertCan( $object, 'edit' );
        $waiting = array();
        foreach ( (array)$object->versions() as $v )
        {
            if ( in_array( (int)$v->attribute( 'status' ), array( eZContentObjectVersion::STATUS_PENDING, eZContentObjectVersion::STATUS_QUEUED ), true ) )
            {
                $waiting[] = (int)$v->attribute( 'version' );
            }
        }
        if ( $waiting !== array() )
        {
            throw new RuntimeException( sprintf( 'Object %d has version(s) %s pending or queued for publishing (an approval or the publishing queue); '
                                               . 'republish it when they are done.', $objectId, implode( ', ', $waiting ) ) );
        }

        $result = $this->publishSynchronously( $objectId, $current );
        eZContentObject::clearCache( array( $objectId ) );
        $fresh   = eZContentObject::fetch( $objectId );
        $version = $fresh instanceof eZContentObject ? $fresh->version( $current ) : null;
        $status  = $version instanceof eZContentObjectVersion ? (int)$version->attribute( 'status' ) : null;
        if ( !$fresh instanceof eZContentObject || (int)$fresh->attribute( 'current_version' ) !== $current
             || $status !== eZContentObjectVersion::STATUS_PUBLISHED )
        {
            return array( 'action' => 'republish', 'siteaccess' => $this->siteAccess, 'object_id' => $objectId, 'performed' => false,
                          'version' => $current, 'version_status' => $status,
                          'status' => is_array( $result ) ? ( $result['status'] ?? null ) : null,
                          'error' => self::leftPendingMessage( $objectId, $current, $status ) );
        }

        return $this->finish( 'republish', array( 'mode' => 'now', 'performed' => true, 'object_id' => $objectId, 'version' => $current,
                                                   'regenerated' => array( 'names', 'url_aliases', 'view_cache' ),
                                                   'modified' => (int)$fresh->attribute( 'modified' ),
                                                   'search_index' => self::delayedIndexing( $fresh ) ? 'queued' : 'indexed',
                                                   'url_alias' => $fresh->mainNode() ? (string)$fresh->mainNode()->attribute( 'url_alias' ) : null ),
            array( $objectId ), array( 'object_id' => $objectId, 'version' => $current ) );
    }

    // ── decisions (kernel-free) ─────────────────────────────────────────────

    /**
     * Which archived versions go: all but the newest $keep, ordered by
     * modification time (then version number), as the kernel's history limit
     * picks the oldest.
     *
     * @param list<array{version: int, modified: int}> $rows
     * @return array( list<int> removed, list<int> kept ), both ascending
     */
    public static function archivedSelection( array $rows, $keep )
    {
        usort( $rows, static function ( $a, $b ) {
            return array( (int)$b['modified'], (int)$b['version'] ) <=> array( (int)$a['modified'], (int)$a['version'] );
        } );
        $kept    = array();
        $removed = array();
        foreach ( $rows as $i => $row )
        {
            if ( $i < (int)$keep )
            {
                $kept[] = (int)$row['version'];
            }
            else
            {
                $removed[] = (int)$row['version'];
            }
        }
        sort( $kept );
        sort( $removed );

        return array( $removed, $kept );
    }

    /**
     * Why $value cannot be a remote id, or null.
     */
    public static function remoteIdProblem( $value )
    {
        if ( !is_string( $value ) || $value === '' )
        {
            return 'set_remote_id requires "new_remote_id" (the new value; "remote_id" only names the object).';
        }
        if ( preg_match( '/\s/u', $value ) || preg_match( '/[\x00-\x1F\x7F]/', $value ) )
        {
            return 'The new remote id must not contain whitespace or control characters.';
        }
        if ( !mb_check_encoding( $value, 'UTF-8' ) )
        {
            return 'The new remote id is not valid UTF-8.';
        }
        if ( mb_strlen( $value, 'UTF-8' ) > self::REMOTE_ID_MAX )
        {
            return sprintf( 'The new remote id has %d characters; ezcontentobject.remote_id holds at most %d.', mb_strlen( $value, 'UTF-8' ), self::REMOTE_ID_MAX );
        }

        return null;
    }

    /**
     * The fromString() text of each value: scalars as text, booleans as 1/0,
     * null as empty; a list or object is an error.
     *
     * @return array( array identifier => string, list errors )
     */
    public static function stringValues( array $attributes )
    {
        $values = array();
        $errors = array();
        foreach ( $attributes as $identifier => $value )
        {
            if ( is_bool( $value ) )
            {
                $value = $value ? '1' : '0';
            }
            elseif ( is_int( $value ) || is_float( $value ) )
            {
                $value = (string)$value;
            }
            elseif ( $value === null )
            {
                $value = '';
            }
            if ( !is_string( $value ) )
            {
                $errors[] = array( 'attribute' => (string)$identifier,
                                   'reason'    => 'needs text (the fromString() form of the datatype), not a list or object' );
                continue;
            }
            $values[(string)$identifier] = $value;
        }

        return array( $values, $errors );
    }

    /**
     * Problems with the attribute identifiers of an add_translation call.
     *
     * @param list<string> $identifiers
     * @param array<string, bool> $translatable identifier => can_translate
     */
    public static function translationAttributeErrors( array $identifiers, array $translatable )
    {
        $errors = array();
        foreach ( $identifiers as $identifier )
        {
            $identifier = (string)$identifier;
            if ( !array_key_exists( $identifier, $translatable ) )
            {
                $errors[] = array( 'attribute' => $identifier, 'reason' => 'the class has no such attribute' );
            }
            elseif ( !$translatable[$identifier] )
            {
                $errors[] = array( 'attribute' => $identifier,
                                   'reason'    => 'not translatable: the value is shared by all translations; change it with exp_content_write' );
            }
        }

        return $errors;
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * identifier => whether the attribute is translatable, for the object's class.
     *
     * @return array<string, bool>
     */
    private static function classAttributeTranslatable( eZContentObject $object )
    {
        $out   = array();
        $class = eZContentClass::fetch( (int)$object->attribute( 'contentclass_id' ) );
        if ( !$class instanceof eZContentClass )
        {
            return $out;
        }
        foreach ( (array)$class->fetchAttributes() as $classAttribute )
        {
            $out[(string)$classAttribute->attribute( 'identifier' )] = (bool)$classAttribute->attribute( 'can_translate' );
        }

        return $out;
    }

    /**
     * Runs $fn in a transaction with database errors as exceptions; on any
     * error the transaction is rolled back and a RuntimeException with
     * "$what: <reason>" is thrown.
     */
    private function transaction( $db, callable $fn, $what )
    {
        expMcpDatasetImportGuard::withDbExceptions( $db, static function () use ( $db, $fn, $what ) {
            $db->begin();
            try
            {
                $fn();
                $db->commit();
            }
            catch ( Throwable $e )
            {
                $db->rollback();
                throw new RuntimeException( $what . ': ' . $e->getMessage(), 0, $e );
            }
        } );
    }

    /** The id of the object holding $remoteId, or null. */
    protected function remoteIdHolder( $remoteId )
    {
        $row = eZContentObject::fetchByRemoteID( (string)$remoteId, false );

        return is_array( $row ) && isset( $row['id'] ) ? (int)$row['id'] : null;
    }

    /** @return list<int> the numbers of all versions of the object, read fresh */
    private static function versionNumbers( eZContentObject $object )
    {
        $out = array();
        foreach ( (array)$object->versions( false ) as $row )
        {
            $out[] = (int)( is_array( $row ) ? $row['version'] : $row->attribute( 'version' ) );
        }

        return $out;
    }

    /**
     * The publish operation with asynchronous publishing switched off for this
     * call (content.ini [PublishingSettings] AsynchronousPublishing would
     * otherwise leave the version queued, i.e. pending, until the publishing
     * daemon runs). The previous behaviour is restored afterwards.
     */
    protected function publishSynchronously( $objectId, $version )
    {
        $property = null;
        $previous = null;
        if ( class_exists( 'ezpContentPublishingBehaviour' ) )
        {
            $property = new ReflectionProperty( 'ezpContentPublishingBehaviour', 'behaviour' );
            $previous = $property->getValue();
            $behaviour = new ezpContentPublishingBehaviour();
            $behaviour->disableAsynchronousPublishing = true;
            ezpContentPublishingBehaviour::setBehaviour( $behaviour );
        }
        try
        {
            return eZOperationHandler::execute( 'content', 'publish', array( 'object_id' => (int)$objectId, 'version' => (int)$version ) );
        }
        finally
        {
            if ( $property !== null )
            {
                $property->setValue( null, $previous );
            }
        }
    }

    /** What to tell when a republish left the current version unpublished. */
    public static function leftPendingMessage( $objectId, $version, $status )
    {
        if ( $status === 2 )
        {
            return sprintf( 'Version %d of object %d was left PENDING: a pre_publish workflow (such as an approval) holds it. It is still '
                          . 'the current version and the site shows it, but it is not marked published. Finish the workflow in the '
                          . 'administration interface (collaboration / approval); when it completes, the version is published again.',
                            (int)$version, (int)$objectId );
        }

        return sprintf( 'The publish operation did not finish for version %d of object %d (status %s); check the version with exp_content_versions.',
                        (int)$version, (int)$objectId, $status === null ? 'unknown' : (string)$status );
    }

    /** The database the new actions write through; eZDB::instance(). */
    protected function database()
    {
        return eZDB::instance();
    }

    /** content.ini [VersionManagement]: how many versions the kernel keeps for the object's class. */
    protected function historyLimit( eZContentObject $object )
    {
        return (int)eZContentClass::versionHistoryLimit( (int)$object->attribute( 'contentclass_id' ) );
    }

    /** Whether site.ini [SearchSettings] DelayedIndexing defers indexing of this object to the indexcontent cronjob. */
    private static function delayedIndexing( eZContentObject $object )
    {
        $ini     = eZINI::instance( 'site.ini' );
        $setting = (string)$ini->variable( 'SearchSettings', 'DelayedIndexing' );
        if ( $setting === 'enabled' )
        {
            return true;
        }

        return $setting === 'classbased'
            && in_array( (string)$object->attribute( 'class_identifier' ), (array)$ini->variable( 'SearchSettings', 'DelayedIndexingClassList' ), true );
    }

    /**
     * Updates the search index entry through the kernel's own step of the
     * publish operation, which honours DelayedIndexing.
     *
     * @return string "queued" or "indexed"
     */
    private static function registerSearch( $objectId )
    {
        $object = eZContentObject::fetch( (int)$objectId );
        eZContentOperationCollection::registerSearchObject( (int)$objectId );

        return $object instanceof eZContentObject && self::delayedIndexing( $object ) ? 'queued' : 'indexed';
    }

    private function language( $code )
    {
        if ( $code === null || $code === '' )
        {
            throw new RuntimeException( '"language" is required, e.g. eng-US.' );
        }
        $lang = eZContentLanguage::fetchByLocale( (string)$code );
        if ( !$lang instanceof eZContentLanguage )
        {
            throw new RuntimeException( "Language {$code} is not configured." );
        }

        return $lang;
    }

    private function states( $objectId )
    {
        $out = array();
        foreach ( (array)eZContentObject::fetch( (int)$objectId )->stateIdentifierArray() as $identifier )
        {
            $out[] = $identifier;
        }

        return $out;
    }

    private function confirmNodes( $action, eZContentObjectTreeNode $node, $size, $confirm )
    {
        if ( $size <= 1 || ( $confirm !== null && (int)$confirm === $size ) )
        {
            return null;
        }

        return array(
            'action'         => $action,
            'node_id'        => (int)$node->attribute( 'node_id' ),
            'affected_nodes' => $size,
            'performed'      => false,
            'confirmation_required' => true,
            'message'        => sprintf( '%s affects %d nodes (the node and its subtree). Repeat the call with "confirm_nodes": %d to proceed.',
                                         $action, $size, $size ),
        );
    }

    private function finish( $action, array $result, array $objectIds, array $details )
    {
        $this->writeGuard->audit( 'meta.' . $action, $details + array( 'mode' => $result['mode'] ?? 'now', 'job_id' => $result['job_id'] ?? null ) );
        $this->writeGuard->invalidate( $objectIds );

        return array( 'action' => $action, 'siteaccess' => $this->siteAccess ) + $result;
    }
}
