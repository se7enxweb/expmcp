<?php
/**
 * exp_section_write — creates, changes and deletes sections.
 *
 * Sections decide which policies apply to content (Section limitations) and
 * which navigation part the admin shows, so a change here changes who may
 * read or edit what. Gates, in this order:
 *  - the write gate;
 *  - the policy section/edit of the write account (what section/edit and
 *    section/list check before they store or remove);
 *  - "create" with a "section_id" only when that id is free (a dataset
 *    import keeps the ids of the source). eZPersistentObject::storeObject()
 *    UPDATEs a row whose key exists, so a taken id would silently overwrite
 *    another section: the id is looked up raw first and refused. After a
 *    fixed-id insert the sequence of ezsection is corrected
 *    (expMcpDatasetIdAllocator::correctSequences()), outside any transaction;
 *  - "delete" is refused while anything uses the section -- objects, Section
 *    policy limitations or Section-limited role assignments, as
 *    eZSection::canBeRemoved() decides -- and the answer counts each; an
 *    unused section needs "confirm": true;
 *  - every change is audited through the write guard.
 *
 * Everything that touches the kernel is in the protected methods at the end
 * ("kernel access"), so the rules above run in the unit tests against a
 * subclass without a database.
 */
class expMcpSectionWriteTool extends expMcpToolBase
{
    const ACTIONS = array( 'create', 'update', 'delete' );

    /** The navigation part a section gets when none is named (as section/edit). */
    const DEFAULT_NAVIGATION_PART = 'ezcontentnavigationpart';

    public static function description()
    {
        return 'Creates, changes or deletes sections. WRITES TO THE CMS: sections decide which Section-limited '
             . 'policies apply to content. Actions: "create" ("name", "identifier", optional '
             . '"navigation_part_identifier", optional "section_id" -- only when that id is free); "update" '
             . '("section_id" plus any of "name", "identifier", "navigation_part_identifier"); "delete" '
             . '("section_id", "confirm": true; refused while objects, policies or role assignments use the '
             . 'section, the answer names how many). Needs the write gate and the policy section/edit of the '
             . 'write account.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'                     => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Operation to perform.' ),
                'section_id'                 => array( 'type' => 'integer', 'minimum' => 1,
                                                       'description' => 'update/delete: the section. create: the id to use, only if free.' ),
                'name'                       => array( 'type' => 'string', 'description' => 'create/update: the name.' ),
                'identifier'                 => array( 'type' => 'string',
                                                       'description' => 'create/update: the identifier (unique; a letter, then letters, digits or "_").' ),
                'navigation_part_identifier' => array( 'type' => 'string',
                                                       'description' => 'create/update: the admin navigation part, e.g. ezcontentnavigationpart (default).' ),
                'confirm'                    => array( 'type' => 'boolean', 'description' => 'delete: must be true.' ),
            ),
            'required'             => array( 'action' ),
            'additionalProperties' => false,
        );
    }

    public function run( $action, $section_id = null, $name = null, $identifier = null, $navigation_part_identifier = null,
                         $confirm = null )
    {
        return $this->guard( function () use ( $action, $section_id, $name, $identifier, $navigation_part_identifier, $confirm ) {
            try
            {
                $this->assertWritable( (string)$action );
                if ( !in_array( $action, self::ACTIONS, true ) )
                {
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
                }
                $this->writeGuard->assertPolicy( 'section', 'edit' );

                switch ( $action )
                {
                    case 'create':
                        return $this->create( $section_id, $name, $identifier, $navigation_part_identifier );
                    case 'update':
                        return $this->update( $section_id, $name, $identifier, $navigation_part_identifier );
                    case 'delete':
                        return $this->delete( $section_id, $confirm );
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

    private function create( $sectionId, $name, $identifier, $navigationPart )
    {
        $name       = $this->validName( $name, 'create' );
        $identifier = $this->validIdentifier( $identifier, null, 'create' );
        $part       = $this->validNavigationPart( $navigationPart === null ? self::DEFAULT_NAVIGATION_PART : $navigationPart );

        $presetId = null;
        if ( $sectionId !== null )
        {
            $presetId = (int)$sectionId;
            if ( $presetId < 1 )
            {
                throw new RuntimeException( '"section_id" must be a positive integer.' );
            }
            $taken = $this->sectionRow( $presetId );
            if ( $taken !== null )
            {
                throw new RuntimeException( sprintf(
                    "Section id %d is taken by section '%s' (identifier '%s'); refusing to overwrite it. Leave out "
                    . '"section_id" to get a new id, or change that section with "update".',
                    $presetId, (string)$taken['name'], (string)$taken['identifier']
                ) );
            }
        }

        $row   = array( 'name' => $name, 'identifier' => $identifier, 'navigation_part_identifier' => $part );
        $newId = $this->insertSection( $row, $presetId );
        if ( $presetId !== null && $newId !== $presetId )
        {
            throw new RuntimeException( "The section was stored as {$newId} instead of {$presetId}." );
        }

        // Sequences only after the insert is committed: on MySQL the
        // correction is an ALTER TABLE, which commits implicitly.
        $sequences = $presetId !== null ? $this->correctSequences( array( 'ezsection' ) ) : null;

        $this->writeGuard->audit( 'section.create', array(
            'section_id' => $newId,
            'identifier' => $identifier,
            'preset_id'  => $presetId !== null,
        ) );

        $answer = array( 'action' => 'create', 'performed' => true, 'section_id' => $newId ) + $row;
        if ( $sequences !== null )
        {
            $answer['sequences'] = $sequences;
        }

        return $answer;
    }

    private function update( $sectionId, $name, $identifier, $navigationPart )
    {
        $section = $this->requireSection( $sectionId, 'update' );
        $id      = (int)$section['id'];

        $fields = array();
        if ( $name !== null )
        {
            $fields['name'] = $this->validName( $name, 'update' );
        }
        if ( $identifier !== null )
        {
            $fields['identifier'] = $this->validIdentifier( $identifier, $id, 'update' );
        }
        if ( $navigationPart !== null )
        {
            $fields['navigation_part_identifier'] = $this->validNavigationPart( $navigationPart );
        }
        if ( $fields === array() )
        {
            throw new RuntimeException( 'update needs at least one of "name", "identifier", "navigation_part_identifier".' );
        }

        $before = array_intersect_key( $section, $fields );
        $this->updateSection( $id, $fields );

        $this->writeGuard->audit( 'section.update', array( 'section_id' => $id, 'fields' => array_keys( $fields ) ) );

        return array(
            'action'     => 'update',
            'performed'  => true,
            'section_id' => $id,
            'before'     => $before,
            'after'      => $fields,
        );
    }

    private function delete( $sectionId, $confirm )
    {
        $section = $this->requireSection( $sectionId, 'delete' );
        $id      = (int)$section['id'];
        $usage   = $this->sectionUsage( $id );

        if ( array_sum( $usage ) > 0 )
        {
            return array(
                'action'     => 'delete',
                'performed'  => false,
                'section_id' => $id,
                'usage'      => $usage,
                'error'      => sprintf(
                    "Section %d ('%s') is in use: %d object(s), %d Section policy limitation(s), %d Section-limited role "
                    . 'assignment(s). Move the objects to another section (exp_content_meta_write set_section) and '
                    . 'remove the limitations and assignments (exp_role_write) first; the kernel refuses the same.',
                    $id, (string)$section['name'], $usage['objects'], $usage['policy_limitations'], $usage['role_assignments']
                ),
            );
        }

        if ( $confirm !== true )
        {
            return array(
                'action'                => 'delete',
                'performed'             => false,
                'section_id'            => $id,
                'name'                  => (string)$section['name'],
                'identifier'            => (string)$section['identifier'],
                'usage'                 => $usage,
                'confirmation_required' => true,
                'message'               => 'The section is unused. Repeat the call with "confirm": true to delete it.',
            );
        }

        $this->removeSection( $id );
        $this->writeGuard->audit( 'section.delete', array( 'section_id' => $id, 'identifier' => (string)$section['identifier'] ) );

        return array(
            'action'     => 'delete',
            'performed'  => true,
            'section_id' => $id,
            'name'       => (string)$section['name'],
            'identifier' => (string)$section['identifier'],
        );
    }

    // ── validation ───────────────────────────────────────────────────────────

    private function requireSection( $sectionId, $action )
    {
        if ( $sectionId === null )
        {
            throw new RuntimeException( "{$action} requires \"section_id\"." );
        }
        $row = $this->sectionRow( (int)$sectionId );
        if ( $row === null )
        {
            throw new RuntimeException( "Section {$sectionId} does not exist." );
        }

        return $row;
    }

    private function validName( $name, $action )
    {
        $name = trim( (string)$name );
        if ( $name === '' )
        {
            throw new RuntimeException( "{$action} requires a non-empty \"name\"." );
        }
        if ( mb_strlen( $name ) > 255 )
        {
            throw new RuntimeException( '"name" is longer than 255 characters.' );
        }

        return $name;
    }

    /**
     * The rule of section/edit: not empty, a letter first, then letters,
     * digits or "_", and no other section with it.
     */
    private function validIdentifier( $identifier, $ownId, $action )
    {
        $identifier = trim( (string)$identifier );
        if ( $identifier === '' )
        {
            throw new RuntimeException( "{$action} requires a non-empty \"identifier\"." );
        }
        if ( preg_match( '/(^[^A-Za-z])|\W/', $identifier ) || strlen( $identifier ) > 255 )
        {
            throw new RuntimeException( "Identifier '{$identifier}' is invalid: a letter first, then letters, digits or '_'." );
        }
        $other = $this->sectionIdByIdentifier( $identifier );
        if ( $other !== null && $other !== $ownId )
        {
            throw new RuntimeException( "Identifier '{$identifier}' is used by section {$other} already." );
        }

        return $identifier;
    }

    private function validNavigationPart( $part )
    {
        $part  = trim( (string)$part );
        $known = $this->navigationParts();
        if ( !in_array( $part, $known, true ) )
        {
            throw new RuntimeException( "Unknown navigation part '{$part}'. menu.ini [NavigationPart] Part[] knows: "
                                        . implode( ', ', $known ) . '.' );
        }

        return $part;
    }

    // ── kernel access (overridden in the unit tests) ─────────────────────────

    /**
     * The raw row of a section, past eZSection::fetch() and its in-process
     * cache.
     *
     * @return array|null
     */
    protected function sectionRow( $id )
    {
        $row = eZPersistentObject::fetchObject( eZSection::definition(), null, array( 'id' => (int)$id ), false );

        return is_array( $row ) ? $row : null;
    }

    /**
     * @return int|null the id of the section with this identifier
     */
    protected function sectionIdByIdentifier( $identifier )
    {
        $row = eZPersistentObject::fetchObject( eZSection::definition(), null, array( 'identifier' => (string)$identifier ), false );

        return is_array( $row ) && isset( $row['id'] ) ? (int)$row['id'] : null;
    }

    /**
     * @return string[] the navigation part identifiers of menu.ini
     */
    protected function navigationParts()
    {
        return array_map( 'strval', array_keys( eZNavigationPart::fetchList() ) );
    }

    /**
     * What eZSection::canBeRemoved() looks at, counted.
     *
     * @return array{objects: int, policy_limitations: int, role_assignments: int}
     */
    protected function sectionUsage( $id )
    {
        $id = (int)$id;

        return array(
            'objects'            => (int)eZPersistentObject::count( eZContentObject::definition(), array( 'section_id' => $id ) ),
            'policy_limitations' => count( (array)eZPolicyLimitation::findByType( 'Section', (string)$id, false, false ) ),
            'role_assignments'   => count( (array)eZRole::fetchRolesByLimitation( 'Section', (string)$id ) ),
        );
    }

    /**
     * Stores a new section, with $presetId as its id when given (checked
     * free by the caller).
     *
     * @return int the id
     */
    protected function insertSection( array $row, $presetId )
    {
        if ( $presetId !== null )
        {
            $row['id'] = (int)$presetId;
        }
        $section = new eZSection( $row );
        // A database error is an exception, not a stopped process.
        expMcpDatasetImportGuard::withDbExceptions( null, static function () use ( $section )
        {
            $section->store();
        } );
        $id = (int)$section->attribute( 'id' );
        $this->notify( $id );

        return $id;
    }

    protected function updateSection( $id, array $fields )
    {
        $row = $this->sectionRow( $id );
        if ( $row === null )
        {
            throw new RuntimeException( "Section {$id} does not exist." );
        }
        $section = new eZSection( $row );
        foreach ( $fields as $field => $value )
        {
            $section->setAttribute( $field, $value );
        }
        $section->store();
        $this->forgetCached( (int)$id, array( (string)$row['identifier'], (string)$section->attribute( 'identifier' ) ) );
        if ( class_exists( 'eZContentCacheManager' ) )
        {
            eZContentCacheManager::clearContentCacheIfNeededBySectionID( (int)$id );
        }
        $this->notify( (int)$id );
    }

    protected function removeSection( $id )
    {
        $row = $this->sectionRow( $id );
        if ( $row === null )
        {
            throw new RuntimeException( "Section {$id} does not exist." );
        }
        $section = new eZSection( $row );
        // Asked again right before removing: the counts above came from
        // separate queries, and the kernel's own rule is the last word.
        if ( !$section->canBeRemoved() )
        {
            throw new RuntimeException( "The kernel refuses to remove section {$id}: it is in use." );
        }
        expMcpDatasetImportGuard::transactionWithExceptions( eZDB::instance(), static function () use ( $section, $id )
        {
            if ( class_exists( 'eZContentCacheManager' ) )
            {
                eZContentCacheManager::clearContentCacheIfNeededBySectionID( (int)$id );
            }
            $section->remove();
        } );
        $this->forgetCached( (int)$id, array( (string)$row['identifier'] ) );
        $this->notify( (int)$id );
    }

    /**
     * Moves the sequences of $tables past their highest id. Runs outside
     * any transaction (ALTER TABLE commits implicitly on MySQL).
     *
     * @return array per table what was done
     */
    protected function correctSequences( array $tables )
    {
        $allocator = new expMcpDatasetIdAllocator( expMcpDatasetIdAllocator::MODE_PRESERVE, eZDB::instance() );

        return $allocator->correctSequences( $tables );
    }

    /**
     * eZSection::fetch() and fetchByIdentifier() keep sections for the
     * lifetime of the process; a long-running server would otherwise keep
     * answering with the old row.
     */
    private function forgetCached( $id, array $identifiers )
    {
        if ( !isset( $GLOBALS['eZContentSectionObjectCache'] ) || !is_array( $GLOBALS['eZContentSectionObjectCache'] ) )
        {
            return;
        }
        unset( $GLOBALS['eZContentSectionObjectCache'][$id] );
        foreach ( $identifiers as $identifier )
        {
            unset( $GLOBALS['eZContentSectionObjectCache'][$identifier] );
        }
    }

    private function notify( $id )
    {
        if ( class_exists( 'ezpEvent' ) )
        {
            ezpEvent::getInstance()->notify( 'content/section/cache', array( $id ) );
        }
    }
}
