<?php
/**
 * exp_content_meta_write — what is around an object's content: its section,
 * object states, translations, always-available flag, initial language,
 * relations, drafts and versions, and its search index entry.
 *
 * Every action names one object (node_id, object_id or remote_id) and checks
 * the write account's rights the way the kernel view for it does. The
 * section always applies to a node's whole subtree (as content/action
 * does), and states can be set on a subtree; both need "confirm_nodes" above
 * one node and become a content job from SynchronousLimit nodes on.
 */
class expMcpContentMetaWriteTool extends expMcpToolBase
{
    const ACTIONS = array( 'set_section', 'set_state', 'remove_translation', 'set_always_available', 'set_initial_language',
                           'add_relation', 'remove_relation', 'remove_drafts', 'restore_version', 'reindex' );

    public static function description()
    {
        return 'Changes the metadata of a content object. WRITES TO THE CMS. Name the object with node_id, '
             . 'object_id or remote_id. Actions: "set_section" (section_id, applied to the node and its subtree '
             . 'as in the admin; node_id required), "set_state" (state_id; "subtree": true with node_id for every '
             . 'object below), "remove_translation" (language, confirm: true), "set_always_available" (value), '
             . '"set_initial_language" (language), "add_relation" / "remove_relation" (to_object_id, common '
             . 'relations), "remove_drafts" (every draft of the object, or "version"; confirm: true), '
             . '"restore_version" (version: publishes a copy of that version as the new current one) and '
             . '"reindex" (search index). Subtree changes of more than one node need "confirm_nodes"; from '
             . 'content.ini [ContentJobSettings] SynchronousLimit nodes on they run as a background job. Runs '
             . 'as the write account and is refused where it lacks the right.';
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
                'state_id'      => array( 'type' => 'integer', 'description' => 'set_state: the object state.' ),
                'subtree'       => array( 'type' => 'boolean', 'description' => 'set_state: every object below node_id too.' ),
                'language'      => array( 'type' => 'string', 'description' => 'remove_translation / set_initial_language: language code, e.g. ger-DE.' ),
                'value'         => array( 'type' => 'boolean', 'description' => 'set_always_available: the new flag.' ),
                'to_object_id'  => array( 'type' => 'integer', 'description' => 'add_relation / remove_relation: the related object.' ),
                'version'       => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647, 'description' => 'remove_drafts: only this draft; restore_version: the version to restore.' ),
                'confirm'       => array( 'type' => 'boolean', 'description' => 'remove_translation / remove_drafts / restore_version: must be true.' ),
                'confirm_nodes' => array( 'type' => 'integer', 'description' => 'set_section / subtree set_state: the number of nodes affected.' ),
                'mode'          => array( 'type' => 'string', 'enum' => array( 'auto', 'now', 'job' ), 'description' => 'Subtree changes: auto (default), now or job.' ),
            ),
            'required'             => array( 'action' ),
            'additionalProperties' => false,
        );
    }

    public function run( $action, $node_id = null, $object_id = null, $remote_id = null, $section_id = null, $state_id = null,
                         $subtree = null, $language = null, $value = null, $to_object_id = null, $version = null,
                         $confirm = null, $confirm_nodes = null, $mode = null )
    {
        return $this->guard( function () use ( $action, $node_id, $object_id, $remote_id, $section_id, $state_id, $subtree,
                                               $language, $value, $to_object_id, $version, $confirm, $confirm_nodes, $mode ) {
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
                        return $this->setSection( $node, $section_id, $confirm_nodes, $mode );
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
                }
            }
            catch ( RuntimeException $e )
            {
                return array( 'action' => (string)$action, 'performed' => false, 'error' => $e->getMessage() );
            }

            return array( 'error' => 'Unreachable.' );
        } );
    }

    // ── actions ──────────────────────────────────────────────────────────────

    private function setSection( $node, $sectionId, $confirm, $mode )
    {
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

        $size = expMcpContentJobTool::subtreeSize( $node );
        $refused = $this->confirmNodes( 'set_section', $node, $size, $confirm );
        if ( $refused !== null )
        {
            return $refused;
        }
        $nodeId = (int)$node->attribute( 'node_id' );
        $result = expMcpContentJobTool::runOrJob( 'section', array( 'node_id' => $nodeId, 'section_id' => $sectionId ), $mode, $user,
            static function () use ( $nodeId, $sectionId ) {
                expMcpLocationWriteTool::operation( 'updatesection', array( 'node_id' => $nodeId, 'selected_section_id' => $sectionId ),
                    static function () use ( $nodeId, $sectionId ) { return eZContentOperationCollection::updateSection( $nodeId, $sectionId ); } );

                return array( 'performed' => true );
            } );

        return $this->finish( 'set_section', $result + array( 'section_id' => $sectionId, 'nodes' => $size ),
            array( (int)$object->attribute( 'id' ) ), array( 'node_id' => $nodeId, 'section_id' => $sectionId, 'nodes' => $size ) );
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

        $db = eZDB::instance();
        $db->begin();
        if ( $add )
        {
            $object->addContentObjectRelation( $toId, (int)$object->attribute( 'current_version' ), 0, eZContentObject::RELATION_COMMON );
        }
        else
        {
            $object->removeContentObjectRelation( $toId, (int)$object->attribute( 'current_version' ), 0, eZContentObject::RELATION_COMMON );
        }
        $db->commit();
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
        $db = eZDB::instance();
        $db->begin();
        foreach ( $drafts as $v )
        {
            $v->removeThis();
        }
        $db->commit();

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

        $db = eZDB::instance();
        $db->begin();
        $new = (int)$object->copyRevertTo( (int)$version, $language );
        $db->commit();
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

    // ── helpers ──────────────────────────────────────────────────────────────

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

        return array( 'action' => $action ) + $result;
    }
}
