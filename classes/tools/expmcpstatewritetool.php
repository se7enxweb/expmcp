<?php
/**
 * exp_state_write — creates, changes and deletes object state groups and
 * object states.
 *
 * States take part in policies (StateGroup_<identifier> and NewState
 * limitations), so a change here changes who may do what. Gates, in this
 * order:
 *  - the write gate;
 *  - the policy state/administrate of the write account (what the state
 *    views of the admin check);
 *  - internal groups (identifier "ez...", e.g. ez_lock) are refused, as the
 *    state views refuse them;
 *  - "create_group" and "create_state" with an id only when that id is free
 *    (a dataset import keeps the ids of the source). storeObject() UPDATEs a
 *    row whose key exists, so the id is looked up raw first and refused when
 *    taken; after the insert the sequence of ezcobj_state_group or
 *    ezcobj_state is corrected, outside any transaction;
 *  - "delete" is refused while a policy limitation names the state or the
 *    group, and while objects are linked unless "confirm_objects" equals
 *    their number;
 *  - every change is audited through the write guard.
 *
 * **The first state of a group.** eZContentObjectState::store() computes the
 * priority and links every object to the first state of a group only in the
 * branch for a new row without id; a preset id skips both
 * (kernel/private/classes/ezcontentobjectstate.php, store()). Every object
 * needs a link in every group -- eZContentObject::assignState() only UPDATEs
 * an existing link -- so this tool sets the priority itself and, for the
 * first state of a group, links every object that has no state of the group
 * yet to it. Generic: it runs for a preset id and for a kernel-allocated one
 * (where it finds nothing left to link), and the answer says how many
 * objects were linked.
 *
 * **Priorities.** Priority 0 is the default state of a group: the state new
 * objects get. The first state of a group always gets 0; a later state is
 * appended unless "priority" names a free position. "update" with
 * "priority" moves a state to that position and renumbers the group, as
 * state/group reorders it. Existing objects keep their states either way.
 *
 * Group and state rows are read raw (eZPersistentObject::fetchObject()),
 * not through fetchById(): the kernel's fetches join the translations in the
 * languages of the siteaccess and miss a group whose translations are all in
 * other languages.
 *
 * Everything that touches the kernel is in the protected methods at the end
 * ("kernel access"), so the rules above run in the unit tests against a
 * subclass without a database.
 */
class expMcpStateWriteTool extends expMcpToolBase
{
    const ACTIONS = array( 'create_group', 'create_state', 'update', 'delete' );

    /** eZContentObjectStateGroup/eZContentObjectState::MAX_IDENTIFIER_LENGTH, and the name column. */
    const MAX_LENGTH = 45;

    public static function description()
    {
        return 'Creates, changes or deletes object state groups and object states. WRITES TO THE CMS: states take '
             . 'part in StateGroup_ policy limitations. Actions: "create_group" ("identifier", "translations", '
             . 'optional "group_id" -- only when free); "create_state" ("group_id", "identifier", "translations", '
             . 'optional "state_id" -- only when free, optional "priority"; the first state of a group is its '
             . 'default, priority 0, and every object is linked to it); "update" ("group_id" or "state_id" '
             . 'plus any of "identifier", "translations", "priority" -- a state\'s position in its group); '
             . '"delete" ("group_id" or "state_id"; refused while a policy names it, and while objects are linked '
             . 'unless "confirm_objects" equals their number). "translations" maps a locale to {"name", '
             . '"description"}, e.g. {"eng-GB": {"name": "Draft"}}; on create the first locale is the default '
             . 'language, on update an empty name and description remove that translation. Internal groups '
             . '(identifier "ez...") are refused. Needs the write gate and the policy state/administrate of the '
             . 'write account.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'          => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Operation to perform.' ),
                'group_id'        => array( 'type' => 'integer', 'minimum' => 1,
                                            'description' => 'The state group. create_group: the id to use, only if free.' ),
                'state_id'        => array( 'type' => 'integer', 'minimum' => 1,
                                            'description' => 'The state. create_state: the id to use, only if free.' ),
                'identifier'      => array( 'type' => 'string',
                                            'description' => 'create/update: the identifier: a-z, 0-9 and "_", at most 45 characters (unique; a state within its group).' ),
                'translations'    => array( 'type' => 'object',
                                            'description' => 'create/update: locale => {"name": ..., "description": ...}. Create: the first locale is the default language.' ),
                'priority'        => array( 'type' => 'integer', 'minimum' => 0,
                                            'description' => 'create_state/update of a state: the position within the group; 0 is the default state.' ),
                'confirm_objects' => array( 'type' => 'integer', 'description' => 'delete: the number of objects linked to the state or group.' ),
            ),
            'required'             => array( 'action' ),
            'additionalProperties' => false,
        );
    }

    public function run( $action, $group_id = null, $state_id = null, $identifier = null, $translations = null, $priority = null,
                         $confirm_objects = null )
    {
        return $this->guard( function () use ( $action, $group_id, $state_id, $identifier, $translations, $priority, $confirm_objects ) {
            try
            {
                $this->assertWritable( (string)$action );
                if ( !in_array( $action, self::ACTIONS, true ) )
                {
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
                }
                $this->writeGuard->assertPolicy( 'state', 'administrate' );

                switch ( $action )
                {
                    case 'create_group':
                        return $this->createGroup( $group_id, $identifier, $translations );
                    case 'create_state':
                        return $this->createState( $group_id, $state_id, $identifier, $translations, $priority );
                    case 'update':
                        return $state_id !== null
                            ? $this->updateState( $state_id, $group_id, $identifier, $translations, $priority )
                            : $this->updateGroup( $group_id, $identifier, $translations, $priority );
                    case 'delete':
                        return $state_id !== null
                            ? $this->deleteState( $state_id, $group_id, $confirm_objects )
                            : $this->deleteGroup( $group_id, $confirm_objects );
                }
            }
            catch ( RuntimeException $e )
            {
                return array( 'action' => (string)$action, 'performed' => false, 'error' => $e->getMessage() );
            }

            return array( 'error' => 'Unreachable.' );
        } );
    }

    // ── create ───────────────────────────────────────────────────────────────

    private function createGroup( $groupId, $identifier, $translations )
    {
        $identifier = $this->validIdentifier( $identifier, 'create_group' );
        if ( strncmp( $identifier, 'ez', 2 ) === 0 )
        {
            throw new RuntimeException( "Identifier '{$identifier}': identifiers starting with \"ez\" are reserved for the "
                                        . "kernel's internal groups." );
        }
        $other = $this->groupIdByIdentifier( $identifier );
        if ( $other !== null )
        {
            throw new RuntimeException( "A state group '{$identifier}' exists already (group {$other})." );
        }
        $translations = $this->validTranslations( $translations, true );

        $presetId = $this->presetId( $groupId, 'group_id' );
        if ( $presetId !== null && ( $taken = $this->groupRow( $presetId ) ) !== null )
        {
            throw new RuntimeException( sprintf(
                "State group id %d is taken by group '%s'; refusing to overwrite it. Leave out \"group_id\" to get a new id.",
                $presetId, (string)$taken['identifier']
            ) );
        }

        $newId = $this->storeGroup( $presetId, $identifier, $translations );
        if ( $presetId !== null && $newId !== $presetId )
        {
            throw new RuntimeException( "The state group was stored as {$newId} instead of {$presetId}." );
        }
        $sequences = $presetId !== null ? $this->correctSequences( array( 'ezcobj_state_group' ) ) : null;

        $this->writeGuard->audit( 'state.create_group', array(
            'group_id'   => $newId,
            'identifier' => $identifier,
            'preset_id'  => $presetId !== null,
        ) );

        $answer = array(
            'action'           => 'create_group',
            'performed'        => true,
            'group_id'         => $newId,
            'identifier'       => $identifier,
            'default_language' => (string)array_key_first( $translations ),
            'languages'        => array_keys( $translations ),
            'note'             => 'The group has no states yet. Its first state (create_state) becomes the default and '
                                . 'every object is linked to it.',
        );
        if ( $sequences !== null )
        {
            $answer['sequences'] = $sequences;
        }

        return $answer;
    }

    private function createState( $groupId, $stateId, $identifier, $translations, $priority )
    {
        if ( $groupId === null )
        {
            throw new RuntimeException( 'create_state requires "group_id", the group the state belongs to.' );
        }
        $group      = $this->requireGroup( $groupId );
        $groupId    = (int)$group['id'];
        $identifier = $this->validIdentifier( $identifier, 'create_state' );
        $states     = $this->groupStates( $groupId );
        foreach ( $states as $state )
        {
            if ( (string)$state['identifier'] === $identifier )
            {
                throw new RuntimeException( "Group '{$group['identifier']}' has a state '{$identifier}' already (state {$state['id']})." );
            }
        }
        $translations = $this->validTranslations( $translations, true );
        $first        = $states === array();
        $priority     = $this->newStatePriority( $states, $priority );

        $presetId = $this->presetId( $stateId, 'state_id' );
        if ( $presetId !== null && ( $taken = $this->stateRow( $presetId ) ) !== null )
        {
            throw new RuntimeException( sprintf(
                "State id %d is taken by state '%s' of group %d; refusing to overwrite it. Leave out \"state_id\" to get a new id.",
                $presetId, (string)$taken['identifier'], (int)$taken['group_id']
            ) );
        }

        $this->begin();
        try
        {
            $newId = $this->storeState( $groupId, $presetId, $identifier, $priority, $translations );
            if ( $presetId !== null && $newId !== $presetId )
            {
                throw new RuntimeException( "The state was stored as {$newId} instead of {$presetId}." );
            }
            // The kernel links the objects only for a first state without a
            // preset id; doing it here covers both (see the class comment).
            $linked = $first ? $this->linkUnlinkedObjects( $groupId, $newId ) : 0;
            $this->commit();
        }
        catch ( Throwable $e )
        {
            $this->rollback();
            throw $e instanceof RuntimeException ? $e : new RuntimeException( $e->getMessage(), 0, $e );
        }
        $sequences = $presetId !== null ? $this->correctSequences( array( 'ezcobj_state' ) ) : null;
        $this->statesChanged( $groupId );

        $this->writeGuard->audit( 'state.create_state', array(
            'state_id'       => $newId,
            'group_id'       => $groupId,
            'identifier'     => $identifier,
            'priority'       => $priority,
            'preset_id'      => $presetId !== null,
            'objects_linked' => $linked,
        ) );

        $answer = array(
            'action'           => 'create_state',
            'performed'        => true,
            'state_id'         => $newId,
            'group_id'         => $groupId,
            'identifier'       => $identifier,
            'priority'         => $priority,
            'is_default'       => $priority === 0,
            'default_language' => (string)array_key_first( $translations ),
            'languages'        => array_keys( $translations ),
        );
        if ( $first )
        {
            $answer['objects_linked'] = $linked;
            $answer['objects_total']  = $this->linkedObjectCount( array( $newId ) );
            $answer['note']           = 'First state of the group: it is the default, and every object without a state in '
                                      . 'this group was linked to it.';
        }
        if ( $sequences !== null )
        {
            $answer['sequences'] = $sequences;
        }

        return $answer;
    }

    /**
     * The first state of a group is its default (0); later ones are appended
     * unless a free position is named.
     */
    private function newStatePriority( array $states, $priority )
    {
        if ( $states === array() )
        {
            if ( $priority !== null && (int)$priority !== 0 )
            {
                throw new RuntimeException( 'The group has no states yet: its first state is the default and gets priority 0. '
                                            . 'Leave out "priority" or pass 0.' );
            }

            return 0;
        }
        if ( $priority === null )
        {
            $max = 0;
            foreach ( $states as $state )
            {
                $max = max( $max, (int)$state['priority'] );
            }

            return $max + 1;
        }
        $priority = (int)$priority;
        if ( $priority < 0 )
        {
            throw new RuntimeException( '"priority" must not be negative.' );
        }
        foreach ( $states as $state )
        {
            if ( (int)$state['priority'] === $priority )
            {
                throw new RuntimeException( sprintf(
                    "Priority %d is held by state '%s' (%d)%s. Leave out \"priority\" to append the state, then move it "
                    . 'with "update".',
                    $priority, (string)$state['identifier'], (int)$state['id'], $priority === 0 ? ', the default state' : ''
                ) );
            }
        }

        return $priority;
    }

    // ── update ───────────────────────────────────────────────────────────────

    private function updateGroup( $groupId, $identifier, $translations, $priority )
    {
        if ( $groupId === null )
        {
            throw new RuntimeException( 'update requires "state_id" (a state) or "group_id" (a group).' );
        }
        if ( $priority !== null )
        {
            throw new RuntimeException( '"priority" is the position of a state; pass "state_id" to move a state.' );
        }
        $group = $this->requireGroup( $groupId );
        $id    = (int)$group['id'];

        $changes = array();
        if ( $identifier !== null )
        {
            $identifier = $this->validIdentifier( $identifier, 'update' );
            if ( strncmp( $identifier, 'ez', 2 ) === 0 )
            {
                throw new RuntimeException( "Identifier '{$identifier}': identifiers starting with \"ez\" are reserved for the "
                                            . "kernel's internal groups." );
            }
            $other = $this->groupIdByIdentifier( $identifier );
            if ( $other !== null && $other !== $id )
            {
                throw new RuntimeException( "A state group '{$identifier}' exists already (group {$other})." );
            }
            $changes['identifier'] = $identifier;
        }
        if ( $translations !== null )
        {
            $changes['translations'] = $this->validTranslations( $translations, false );
            $this->assertKeepsDefault( $changes['translations'], (int)$group['default_language_id'] );
        }
        if ( $changes === array() )
        {
            throw new RuntimeException( 'update of a group needs "identifier" or "translations".' );
        }

        $this->changeGroup( $id, $changes['identifier'] ?? null, $changes['translations'] ?? null );
        $this->statesChanged( $id );

        $this->writeGuard->audit( 'state.update_group', array( 'group_id' => $id, 'fields' => array_keys( $changes ) ) );

        return array(
            'action'    => 'update',
            'performed' => true,
            'group_id'  => $id,
            'changed'   => array_keys( $changes ),
            'identifier' => $changes['identifier'] ?? (string)$group['identifier'],
        );
    }

    private function updateState( $stateId, $groupId, $identifier, $translations, $priority )
    {
        $state   = $this->requireState( $stateId, $groupId );
        $id      = (int)$state['id'];
        $group   = $this->requireGroup( (int)$state['group_id'] );
        $groupId = (int)$group['id'];

        $changes = array();
        if ( $identifier !== null )
        {
            $identifier = $this->validIdentifier( $identifier, 'update' );
            foreach ( $this->groupStates( $groupId ) as $other )
            {
                if ( (string)$other['identifier'] === $identifier && (int)$other['id'] !== $id )
                {
                    throw new RuntimeException( "Group '{$group['identifier']}' has a state '{$identifier}' already (state {$other['id']})." );
                }
            }
            $changes['identifier'] = $identifier;
        }
        if ( $translations !== null )
        {
            $changes['translations'] = $this->validTranslations( $translations, false );
            $this->assertKeepsDefault( $changes['translations'], (int)$state['default_language_id'] );
        }

        $order = null;
        if ( $priority !== null )
        {
            $order = $this->movedOrder( $this->groupStates( $groupId ), $id, (int)$priority );
            $changes['priority'] = (int)$priority;
        }
        if ( $changes === array() )
        {
            throw new RuntimeException( 'update of a state needs "identifier", "translations" or "priority".' );
        }

        $this->begin();
        try
        {
            if ( isset( $changes['identifier'] ) || isset( $changes['translations'] ) )
            {
                $this->changeState( $id, $changes['identifier'] ?? null, $changes['translations'] ?? null );
            }
            if ( $order !== null )
            {
                $this->renumberStates( $order );
            }
            $this->commit();
        }
        catch ( Throwable $e )
        {
            $this->rollback();
            throw $e instanceof RuntimeException ? $e : new RuntimeException( $e->getMessage(), 0, $e );
        }
        $this->statesChanged( $groupId );

        $this->writeGuard->audit( 'state.update_state', array( 'state_id' => $id, 'group_id' => $groupId, 'fields' => array_keys( $changes ) ) );

        $answer = array(
            'action'     => 'update',
            'performed'  => true,
            'state_id'   => $id,
            'group_id'   => $groupId,
            'changed'    => array_keys( $changes ),
            'identifier' => $changes['identifier'] ?? (string)$state['identifier'],
        );
        if ( $order !== null )
        {
            $answer['order'] = $order;
            $answer['note']  = 'The state at position 0 is the default for new objects; existing objects keep their states.';
        }

        return $answer;
    }

    /**
     * The group's state ids in their new order, with $stateId at $position
     * (clamped to the end).
     *
     * @return int[]
     */
    private function movedOrder( array $states, $stateId, $position )
    {
        if ( $position < 0 )
        {
            throw new RuntimeException( '"priority" must not be negative.' );
        }
        $ids = array();
        foreach ( $states as $state )
        {
            if ( (int)$state['id'] !== $stateId )
            {
                $ids[] = (int)$state['id'];
            }
        }
        array_splice( $ids, min( $position, count( $ids ) ), 0, array( $stateId ) );

        return $ids;
    }

    // ── delete ───────────────────────────────────────────────────────────────

    private function deleteState( $stateId, $groupId, $confirmObjects )
    {
        $state   = $this->requireState( $stateId, $groupId );
        $id      = (int)$state['id'];
        $group   = $this->requireGroup( (int)$state['group_id'] );
        $groupId = (int)$group['id'];

        $policies = $this->policyReferences( (string)$group['identifier'], array( $id ), false );
        if ( $policies > 0 )
        {
            return array(
                'action'             => 'delete',
                'performed'          => false,
                'state_id'           => $id,
                'policy_limitations' => $policies,
                'error'              => sprintf(
                    "%d policy limitation value(s) (StateGroup_%s or NewState) name state %d. Remove them with exp_role_write "
                    . 'first: a policy limited to a missing state matches nothing.',
                    $policies, (string)$group['identifier'], $id
                ),
            );
        }

        $remaining = array();
        foreach ( $this->groupStates( $groupId ) as $other )
        {
            if ( (int)$other['id'] !== $id )
            {
                $remaining[] = (int)$other['id'];
            }
        }
        $linked = $this->linkedObjectCount( array( $id ) );
        $target = $remaining !== array() ? $remaining[0] : null;

        if ( $linked > 0 && ( $confirmObjects === null || (int)$confirmObjects !== $linked ) )
        {
            return array(
                'action'                => 'delete',
                'performed'             => false,
                'state_id'              => $id,
                'identifier'            => (string)$state['identifier'],
                'linked_objects'        => $linked,
                'objects_move_to_state' => $target,
                'confirmation_required' => true,
                'message'               => sprintf(
                    '%d object(s) are in this state. %s Repeat the call with "confirm_objects": %d to delete it.',
                    $linked,
                    $target !== null
                        ? "They move to state {$target}, the first remaining state of the group."
                        : 'It is the last state of its group: their link to the group is removed.',
                    $linked
                ),
            );
        }

        $this->begin();
        try
        {
            $this->removeStates( $groupId, array( $id ), $target );
            if ( $remaining !== array() )
            {
                $this->renumberStates( $remaining );
            }
            $this->commit();
        }
        catch ( Throwable $e )
        {
            $this->rollback();
            throw $e instanceof RuntimeException ? $e : new RuntimeException( $e->getMessage(), 0, $e );
        }
        $this->statesChanged( $groupId );

        $this->writeGuard->audit( 'state.delete_state', array( 'state_id' => $id, 'group_id' => $groupId, 'linked_objects' => $linked ) );

        return array(
            'action'                => 'delete',
            'performed'             => true,
            'state_id'              => $id,
            'group_id'              => $groupId,
            'identifier'            => (string)$state['identifier'],
            'linked_objects'        => $linked,
            'objects_moved_to_state' => $linked > 0 ? $target : null,
        );
    }

    private function deleteGroup( $groupId, $confirmObjects )
    {
        if ( $groupId === null )
        {
            throw new RuntimeException( 'delete requires "state_id" (a state) or "group_id" (a group with all its states).' );
        }
        $group = $this->requireGroup( $groupId );
        $id    = (int)$group['id'];

        $stateIds = array();
        foreach ( $this->groupStates( $id ) as $state )
        {
            $stateIds[] = (int)$state['id'];
        }

        $policies = $this->policyReferences( (string)$group['identifier'], $stateIds, true );
        if ( $policies > 0 )
        {
            return array(
                'action'             => 'delete',
                'performed'          => false,
                'group_id'           => $id,
                'policy_limitations' => $policies,
                'error'              => sprintf(
                    "%d policy limitation(s) use the group '%s' (StateGroup_%s, or NewState with one of its states). Remove "
                    . 'them with exp_role_write first.',
                    $policies, (string)$group['identifier'], (string)$group['identifier']
                ),
            );
        }

        $linked = $this->linkedObjectCount( $stateIds );
        if ( $linked > 0 && ( $confirmObjects === null || (int)$confirmObjects !== $linked ) )
        {
            return array(
                'action'                => 'delete',
                'performed'             => false,
                'group_id'              => $id,
                'identifier'            => (string)$group['identifier'],
                'states'                => $stateIds,
                'linked_objects'        => $linked,
                'confirmation_required' => true,
                'message'               => sprintf(
                    'Deleting the group removes its %d state(s) and the state of %d object(s) in it. Repeat the call with '
                    . '"confirm_objects": %d to delete it.',
                    count( $stateIds ), $linked, $linked
                ),
            );
        }

        $this->removeGroup( $id );
        $this->statesChanged( $id );

        $this->writeGuard->audit( 'state.delete_group', array( 'group_id' => $id, 'states' => count( $stateIds ), 'linked_objects' => $linked ) );

        return array(
            'action'         => 'delete',
            'performed'      => true,
            'group_id'       => $id,
            'identifier'     => (string)$group['identifier'],
            'states_removed' => $stateIds,
            'linked_objects' => $linked,
        );
    }

    // ── validation ───────────────────────────────────────────────────────────

    private function presetId( $id, $name )
    {
        if ( $id === null )
        {
            return null;
        }
        if ( (int)$id < 1 )
        {
            throw new RuntimeException( "\"{$name}\" must be a positive integer." );
        }

        return (int)$id;
    }

    private function requireGroup( $groupId )
    {
        $group = $this->groupRow( (int)$groupId );
        if ( $group === null )
        {
            throw new RuntimeException( "State group {$groupId} does not exist." );
        }
        if ( strncmp( (string)$group['identifier'], 'ez', 2 ) === 0 )
        {
            throw new RuntimeException( "State group '{$group['identifier']}' is internal to the kernel; expmcp does not change it, "
                                        . 'as the state views of the admin do not.' );
        }

        return $group;
    }

    private function requireState( $stateId, $groupId )
    {
        $state = $this->stateRow( (int)$stateId );
        if ( $state === null )
        {
            throw new RuntimeException( "State {$stateId} does not exist." );
        }
        if ( $groupId !== null && (int)$groupId !== (int)$state['group_id'] )
        {
            throw new RuntimeException( "State {$stateId} belongs to group {$state['group_id']}, not to group {$groupId}." );
        }

        return $state;
    }

    /**
     * The rule of the kernel's isValid(): the identifier transformation
     * leaves it unchanged (a-z, 0-9, "_") and it has at most 45 characters.
     */
    private function validIdentifier( $identifier, $action )
    {
        $identifier = trim( (string)$identifier );
        if ( $identifier === '' )
        {
            throw new RuntimeException( "{$action} requires \"identifier\"." );
        }
        if ( !preg_match( '/^[a-z0-9_]+$/', $identifier ) )
        {
            throw new RuntimeException( "Identifier '{$identifier}' is invalid: only a-z, 0-9 and '_'." );
        }
        if ( strlen( $identifier ) > self::MAX_LENGTH )
        {
            throw new RuntimeException( "Identifier '{$identifier}' is longer than " . self::MAX_LENGTH . ' characters.' );
        }

        return $identifier;
    }

    /**
     * locale => array( 'name' => string, 'description' => string ), in the
     * order given. On create every entry needs a name; on update an entry
     * with neither name nor description removes that translation.
     *
     * @return array<string, array{name: string, description: string}>
     */
    private function validTranslations( $translations, $create )
    {
        if ( !is_array( $translations ) || $translations === array() )
        {
            throw new RuntimeException( '"translations" must map at least one locale to {"name": ..., "description": ...}, '
                                        . 'e.g. {"eng-GB": {"name": "Draft"}}.' );
        }
        $languages = $this->languages();
        $out       = array();
        foreach ( $translations as $locale => $value )
        {
            $locale = (string)$locale;
            if ( !isset( $languages[$locale] ) )
            {
                throw new RuntimeException( "Unknown language '{$locale}'. Languages of this installation: "
                                            . implode( ', ', array_keys( $languages ) ) . '.' );
            }
            if ( is_string( $value ) )
            {
                $value = array( 'name' => $value );
            }
            if ( !is_array( $value ) )
            {
                throw new RuntimeException( "Translation {$locale}: expected {\"name\": ..., \"description\": ...}." );
            }
            $unknown = array_diff( array_keys( $value ), array( 'name', 'description' ) );
            if ( $unknown !== array() )
            {
                throw new RuntimeException( "Translation {$locale}: unknown key(s) " . implode( ', ', $unknown ) . '; use "name" and "description".' );
            }
            $name        = trim( (string)( $value['name'] ?? '' ) );
            $description = trim( (string)( $value['description'] ?? '' ) );
            if ( $name === '' && ( $create || $description !== '' ) )
            {
                throw new RuntimeException( "Translation {$locale}: \"name\" is required"
                                            . ( $create ? '.' : ' when a description is given; leave both empty to remove the translation.' ) );
            }
            if ( mb_strlen( $name ) > self::MAX_LENGTH )
            {
                throw new RuntimeException( "Translation {$locale}: the name is longer than " . self::MAX_LENGTH . ' characters.' );
            }
            $out[$locale] = array( 'name' => $name, 'description' => $description );
        }

        return $out;
    }

    /**
     * An update must not remove the translation in the default language.
     */
    private function assertKeepsDefault( array $translations, $defaultLanguageId )
    {
        $languages = $this->languages();
        foreach ( $translations as $locale => $value )
        {
            if ( $value['name'] === '' && $value['description'] === '' && ( (int)$languages[$locale] & ~1 ) === ( $defaultLanguageId & ~1 ) )
            {
                throw new RuntimeException( "{$locale} is the default language; its translation cannot be removed." );
            }
        }
    }

    // ── kernel access (overridden in the unit tests) ─────────────────────────

    /**
     * @return array<string, int> locale => language id
     */
    protected function languages()
    {
        $out = array();
        foreach ( eZContentLanguage::fetchList() as $language )
        {
            $out[(string)$language->attribute( 'locale' )] = (int)$language->attribute( 'id' );
        }

        return $out;
    }

    /**
     * @return array|null the raw ezcobj_state_group row
     */
    protected function groupRow( $id )
    {
        $row = eZPersistentObject::fetchObject( eZContentObjectStateGroup::definition(), null, array( 'id' => (int)$id ), false );

        return is_array( $row ) ? $row : null;
    }

    /**
     * @return int|null
     */
    protected function groupIdByIdentifier( $identifier )
    {
        $row = eZPersistentObject::fetchObject( eZContentObjectStateGroup::definition(), null, array( 'identifier' => (string)$identifier ), false );

        return is_array( $row ) ? (int)$row['id'] : null;
    }

    /**
     * @return array|null the raw ezcobj_state row
     */
    protected function stateRow( $id )
    {
        $row = eZPersistentObject::fetchObject( eZContentObjectState::definition(), null, array( 'id' => (int)$id ), false );

        return is_array( $row ) ? $row : null;
    }

    /**
     * @return array[] the raw state rows of the group, by priority
     */
    protected function groupStates( $groupId )
    {
        $rows = eZPersistentObject::fetchObjectList( eZContentObjectState::definition(), null, array( 'group_id' => (int)$groupId ),
                                                     array( 'priority' => 'asc', 'id' => 'asc' ), null, false );

        return is_array( $rows ) ? array_values( $rows ) : array();
    }

    /**
     * Distinct objects linked to any of the states.
     */
    protected function linkedObjectCount( array $stateIds )
    {
        $stateIds = array_values( array_unique( array_map( 'intval', $stateIds ) ) );
        if ( $stateIds === array() )
        {
            return 0;
        }
        $rows = eZDB::instance()->arrayQuery( 'SELECT COUNT( DISTINCT contentobject_id ) AS n FROM ezcobj_state_link WHERE contentobject_state_id IN ( '
                                              . implode( ', ', $stateIds ) . ' )' );

        return isset( $rows[0]['n'] ) ? (int)$rows[0]['n'] : 0;
    }

    /**
     * Policy limitations that name the states: values of StateGroup_<group>
     * and NewState limitations; with $wholeGroup also every StateGroup_<group>
     * limitation, whatever its values.
     */
    protected function policyReferences( $groupIdentifier, array $stateIds, $wholeGroup )
    {
        $db       = eZDB::instance();
        $identity = $db->escapeString( 'StateGroup_' . $groupIdentifier );
        $count    = 0;
        $stateIds = array_values( array_unique( array_map( 'intval', $stateIds ) ) );
        if ( $stateIds !== array() )
        {
            $values = array();
            foreach ( $stateIds as $stateId )
            {
                $values[] = "'" . $stateId . "'";
            }
            $rows = $db->arrayQuery( 'SELECT COUNT(*) AS n FROM ezpolicy_limitation l, ezpolicy_limitation_value v '
                                     . "WHERE v.limitation_id = l.id AND l.identifier IN ( '{$identity}', 'NewState' ) "
                                     . 'AND v.value IN ( ' . implode( ', ', $values ) . ' )' );
            $count += isset( $rows[0]['n'] ) ? (int)$rows[0]['n'] : 0;
        }
        if ( $wholeGroup )
        {
            $rows = $db->arrayQuery( "SELECT COUNT(*) AS n FROM ezpolicy_limitation l WHERE l.identifier = '{$identity}' "
                                     . 'AND NOT EXISTS ( SELECT 1 FROM ezpolicy_limitation_value v WHERE v.limitation_id = l.id )' );
            $count += isset( $rows[0]['n'] ) ? (int)$rows[0]['n'] : 0;
        }

        return $count;
    }

    /**
     * Stores a new group with its translations; the first locale is the
     * default language.
     *
     * @return int the group id
     */
    protected function storeGroup( $presetId, $identifier, array $translations )
    {
        $group = new eZContentObjectStateGroup( array( 'identifier' => $identifier ) );
        $group->allTranslations();
        $group->setAttribute( 'default_language_id', $this->languageId( array_key_first( $translations ) ) );
        $this->applyTranslations( $group, $translations );
        if ( $presetId !== null )
        {
            $group->setAttribute( 'id', (int)$presetId );
        }
        $this->assertValid( $group );
        $group->store();

        return (int)$group->attribute( 'id' );
    }

    /**
     * Stores a new state with its translations and the priority decided by
     * the caller (set before store() for a preset id, synced after it
     * otherwise, since the kernel computes its own then).
     *
     * @return int the state id
     */
    protected function storeState( $groupId, $presetId, $identifier, $priority, array $translations )
    {
        $state = new eZContentObjectState( array( 'group_id' => (int)$groupId, 'identifier' => $identifier ) );
        $state->allTranslations();
        $state->setAttribute( 'default_language_id', $this->languageId( array_key_first( $translations ) ) );
        $this->applyTranslations( $state, $translations );
        if ( $presetId !== null )
        {
            $state->setAttribute( 'id', (int)$presetId );
            $state->setAttribute( 'priority', (int)$priority );
        }
        $this->assertValid( $state );
        $state->store();
        if ( (int)$state->attribute( 'priority' ) !== (int)$priority )
        {
            $state->setAttribute( 'priority', (int)$priority );
            $state->sync( array( 'priority' ) );
        }

        return (int)$state->attribute( 'id' );
    }

    /**
     * Links every object that has no state of the group yet to $stateId.
     *
     * @return int the number of links added
     */
    protected function linkUnlinkedObjects( $groupId, $stateId )
    {
        $db     = eZDB::instance();
        $before = $this->linkedObjectCount( array( (int)$stateId ) );
        $db->query( 'INSERT INTO ezcobj_state_link ( contentobject_id, contentobject_state_id ) '
                    . 'SELECT o.id, ' . (int)$stateId . ' FROM ezcontentobject o WHERE NOT EXISTS ( '
                    . 'SELECT 1 FROM ezcobj_state_link l, ezcobj_state s WHERE l.contentobject_id = o.id '
                    . 'AND l.contentobject_state_id = s.id AND s.group_id = ' . (int)$groupId . ' )' );

        return $this->linkedObjectCount( array( (int)$stateId ) ) - $before;
    }

    protected function changeGroup( $id, $identifier, ?array $translations )
    {
        $group = new eZContentObjectStateGroup( (array)$this->groupRow( $id ) );
        $group->allTranslations();
        if ( $identifier !== null )
        {
            $group->setAttribute( 'identifier', $identifier );
        }
        if ( $translations !== null )
        {
            $this->applyTranslations( $group, $translations );
        }
        $this->assertValid( $group );
        $group->store();
    }

    protected function changeState( $id, $identifier, ?array $translations )
    {
        $state = new eZContentObjectState( (array)$this->stateRow( $id ) );
        $state->allTranslations();
        if ( $identifier !== null )
        {
            $state->setAttribute( 'identifier', $identifier );
        }
        if ( $translations !== null )
        {
            $this->applyTranslations( $state, $translations );
        }
        $this->assertValid( $state );
        $state->store();
    }

    /**
     * Priorities 0..n-1 in the given order, as state/group reorders.
     *
     * @param int[] $stateIds
     */
    protected function renumberStates( array $stateIds )
    {
        $db = eZDB::instance();
        foreach ( array_values( $stateIds ) as $position => $stateId )
        {
            $db->query( 'UPDATE ezcobj_state SET priority = ' . (int)$position . ' WHERE id = ' . (int)$stateId );
        }
    }

    /**
     * What eZContentObjectStateGroup::removeStatesByID() does, on raw rows:
     * links move to $moveTo (the first remaining state), then the states and
     * their translations go.
     */
    protected function removeStates( $groupId, array $stateIds, $moveTo )
    {
        $db  = eZDB::instance();
        $ids = implode( ', ', array_map( 'intval', $stateIds ) );
        if ( $moveTo !== null )
        {
            $db->query( 'UPDATE ezcobj_state_link SET contentobject_state_id = ' . (int)$moveTo . " WHERE contentobject_state_id IN ( {$ids} )" );
        }
        foreach ( $stateIds as $stateId )
        {
            eZContentObjectState::removeByID( (int)$stateId );
        }
    }

    /**
     * What eZContentObjectStateGroup::removeByID() does, with the states read
     * raw (its fetchByGroup() misses states without a translation in the
     * siteaccess languages, and would leave them behind).
     */
    protected function removeGroup( $id )
    {
        $this->begin();
        try
        {
            foreach ( $this->groupStates( $id ) as $state )
            {
                eZContentObjectState::removeByID( (int)$state['id'] );
            }
            eZPersistentObject::removeObject( eZContentObjectStateGroupLanguage::definition(), array( 'contentobject_state_group_id' => (int)$id ) );
            eZPersistentObject::removeObject( eZContentObjectStateGroup::definition(), array( 'id' => (int)$id ) );
            $this->commit();
        }
        catch ( Throwable $e )
        {
            $this->rollback();
            throw $e;
        }
    }

    /** @var int[] error handling modes to restore, one per open begin() */
    private $errorModes = array();

    /**
     * Opens a transaction with database errors as exceptions (a failing
     * statement rolls back and answers an error instead of stopping the
     * process); commit() and rollback() restore the mode found here.
     */
    protected function begin()
    {
        $db = eZDB::instance();
        $this->errorModes[] = expMcpDatasetImportGuard::errorHandlingOf( $db );
        if ( defined( 'eZDB::ERROR_HANDLING_EXCEPTIONS' ) )
        {
            $db->setErrorHandling( eZDB::ERROR_HANDLING_EXCEPTIONS );
        }
        $db->begin();
    }

    protected function commit()
    {
        $db = eZDB::instance();
        try
        {
            if ( $db->commit() === false )
            {
                throw new RuntimeException( 'The database refused the transaction; it was rolled back.' );
            }
        }
        finally
        {
            $this->restoreErrorMode( $db );
        }
    }

    protected function rollback()
    {
        $db = eZDB::instance();
        if ( $db->transactionCounter() > 0 )
        {
            $db->rollback();
        }
        // eZDB::rollback() closes every level: restore the mode found by the outermost begin().
        if ( $this->errorModes !== array() )
        {
            $mode = $this->errorModes[0];
            $this->errorModes = array();
            if ( $mode !== null )
            {
                $db->setErrorHandling( $mode );
            }
        }
    }

    private function restoreErrorMode( $db )
    {
        $mode = array_pop( $this->errorModes );
        if ( $mode !== null )
        {
            $db->setErrorHandling( $mode );
        }
    }

    /**
     * @return array per table what was done
     */
    protected function correctSequences( array $tables )
    {
        $allocator = new expMcpDatasetIdAllocator( expMcpDatasetIdAllocator::MODE_PRESERVE, eZDB::instance() );

        return $allocator->correctSequences( $tables );
    }

    /**
     * The caches the state views reset: the default states of
     * eZContentObjectState::defaults(), the state limitation lists
     * ('state-limitations' expiry) and the state events.
     */
    protected function statesChanged( $groupId )
    {
        eZContentObjectState::cleanDefaultsCache();
        if ( class_exists( 'eZExpiryHandler' ) )
        {
            eZExpiryHandler::instance()->setTimestamp( 'state-limitations', time() );
        }
        if ( class_exists( 'ezpEvent' ) )
        {
            ezpEvent::getInstance()->notify( 'content/state/group/cache', array( (int)$groupId ) );
        }
    }

    private function languageId( $locale )
    {
        $languages = $this->languages();
        if ( !isset( $languages[$locale] ) )
        {
            throw new RuntimeException( "Unknown language '{$locale}'." );
        }

        return $languages[$locale];
    }

    /**
     * @param eZContentObjectStateGroup|eZContentObjectState $object
     */
    private function applyTranslations( $object, array $translations )
    {
        foreach ( $translations as $locale => $value )
        {
            $translation = $object->translationByLocale( $locale );
            if ( !$translation )
            {
                throw new RuntimeException( "No translation slot for language '{$locale}'." );
            }
            $translation->setAttribute( 'name', $value['name'] );
            $translation->setAttribute( 'description', $value['description'] );
        }
    }

    /**
     * The kernel's own validation as the last net (messages of the admin
     * form).
     *
     * @param eZContentObjectStateGroup|eZContentObjectState $object
     */
    private function assertValid( $object )
    {
        $messages = array();
        if ( !$object->isValid( $messages ) )
        {
            throw new RuntimeException( 'The kernel refuses the values: ' . implode( ' ', array_map( 'strval', $messages ) ) );
        }
    }
}
