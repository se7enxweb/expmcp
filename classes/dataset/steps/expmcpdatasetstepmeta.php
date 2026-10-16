<?php
/**
 * Import step 1: languages, sections and object states.
 *
 * Package files:
 *
 *   languages.json  [{"id": 4, "locale": "ger-DE", "name": "German"}]
 *   sections.json   [{"id": 6, "identifier": "media2", "name": "...",
 *                     "navigation_part_identifier": "ezcontentnavigationpart", "locale": ""}]
 *   states.json     [{"id": 3, "identifier": "review", "default_language": "eng-GB",
 *                     "translations": {"eng-GB": {"name": "...", "description": "..."}},
 *                     "states": [{"id": 5, "identifier": "draft", "priority": 0,
 *                                 "translations": {"eng-GB": {"name": "...", "description": ""}}}]}]
 *
 * Every record is found again first (by id in preserve mode, by locale /
 * identifier in remap mode):
 *
 *   - same id, same key (locale, identifier)  -> matched; sections and
 *     state translations are updated unless SkipExisting
 *   - same id, other key                      -> refused (a warning, nothing written):
 *     storeObject() would UPDATE the foreign record
 *   - key in use under another id (preserve)  -> refused
 *   - otherwise created, with the package id in preserve mode
 *
 * Languages are bit flags (language_mask), so a language is never created
 * under an id that is not a single free bit; the preflight already refuses
 * a target whose languages differ.
 *
 * States: a state stored with a preset id skips the kernel's "first state of
 * a new group links every object" (eZContentObjectState::store()), so the
 * step links every existing object without a state in a new group to the
 * group's default state (lowest priority) itself.
 */
class expMcpDatasetStepMeta extends expMcpDatasetStepBase
{
    const STEP = 1;

    public function run( expMcpDatasetImportContext $context, $budgetSeconds = null )
    {
        $result = new expMcpDatasetStepResult( self::STEP, 'meta', $context );
        $db     = eZDB::instance();

        $this->importLanguages( $context, $result );
        $this->importSections( $context, $result );
        $this->importStates( $context, $result, $db );

        return $result->toArray();
    }

    // ----- languages -----

    private function importLanguages( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result )
    {
        $created = false;
        foreach ( $this->packageList( 'languages.json' ) as $row )
        {
            $id     = isset( $row['id'] ) ? (int)$row['id'] : 0;
            $locale = isset( $row['locale'] ) && is_string( $row['locale'] ) ? $row['locale'] : '';
            $name   = isset( $row['name'] ) && is_scalar( $row['name'] ) && $row['name'] !== '' ? (string)$row['name'] : $locale;
            if ( $id <= 0 || !preg_match( '/^[a-z]{3}-[A-Z]{2}(@[A-Za-z0-9]+)?\z/', $locale ) )
            {
                $result->warn( 'language-invalid', 'A language of the package has no valid id or locale.', array( 'id' => $id ) );
                continue;
            }
            $byLocale = self::rawRow( eZContentLanguage::definition(), array( 'locale' => $locale ) );

            if ( !$context->isPreserve() )
            {
                if ( $byLocale )
                {
                    $context->allocator()->record( 'language', $id, (int)$byLocale['id'] );
                    $result->count( 'languages_matched' );
                    continue;
                }
                $language = eZContentLanguage::addLanguage( $locale, $name );
                if ( !$language instanceof eZContentLanguage )
                {
                    $result->warn( 'language-refused', 'The target could not add a language (no free language bit).',
                                   array( 'id' => $id, 'locale' => $locale ) );
                    continue;
                }
                $context->allocator()->record( 'language', $id, (int)$language->attribute( 'id' ) );
                $result->count( 'languages_created' );
                $created = true;
                continue;
            }

            $byId = self::rawRow( eZContentLanguage::definition(), array( 'id' => $id ) );
            if ( $byId )
            {
                if ( $byId['locale'] === $locale )
                {
                    $context->allocator()->record( 'language', $id, $id );
                    $result->count( 'languages_matched' );
                }
                else
                {
                    $result->warn( 'language-id-taken', 'The language id is used by another locale in the target; nothing written.',
                                   array( 'id' => $id, 'locale' => $locale, 'target_locale' => (string)$byId['locale'] ) );
                }
                continue;
            }
            if ( $byLocale )
            {
                $result->warn( 'language-locale-taken', 'The locale exists under another id in the target; nothing written.',
                               array( 'id' => $id, 'locale' => $locale, 'target_id' => (int)$byLocale['id'] ) );
                continue;
            }
            if ( $id < 2 || ( $id & ( $id - 1 ) ) !== 0 )
            {
                $result->warn( 'language-id-invalid', 'A language id must be a single bit above 1; nothing written.',
                               array( 'id' => $id, 'locale' => $locale ) );
                continue;
            }
            $language = new eZContentLanguage( array( 'id' => $id, 'locale' => $locale, 'name' => $name, 'disabled' => 0 ) );
            $language->store();
            $context->allocator()->record( 'language', $id, $id );
            $result->count( 'languages_created' );
            $created = true;
        }
        if ( $created )
        {
            eZContentLanguage::expireCache();
        }
    }

    // ----- sections -----

    private function importSections( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result )
    {
        $skip = (bool)$context->option( 'SkipExisting', false );
        foreach ( $this->packageList( 'sections.json' ) as $row )
        {
            $id         = isset( $row['id'] ) ? (int)$row['id'] : 0;
            $identifier = isset( $row['identifier'] ) && is_scalar( $row['identifier'] ) ? (string)$row['identifier'] : '';
            // The section identifier is optional in the kernel (a section
            // created in the admin interface without one has ''). Such a
            // section is found again by id (preserve) or by its name among
            // the sections without identifier (remap).
            $name = isset( $row['name'] ) && is_scalar( $row['name'] ) ? (string)$row['name'] : '';
            if ( $id <= 0 || ( $identifier === '' && $name === '' ) )
            {
                $result->warn( 'section-invalid', 'A section of the package has no id, or neither identifier nor name.', array( 'id' => $id ) );
                continue;
            }
            $fields = array(
                'name'                       => $name !== '' ? $name : $identifier,
                'navigation_part_identifier' => isset( $row['navigation_part_identifier'] ) && is_string( $row['navigation_part_identifier'] )
                                                && preg_match( '/^[a-z0-9_]+\z/', $row['navigation_part_identifier'] )
                                                ? $row['navigation_part_identifier'] : 'ezcontentnavigationpart',
                'locale'                     => isset( $row['locale'] ) && is_string( $row['locale'] ) ? $row['locale'] : '',
            );
            $byIdentifier = $identifier !== ''
                          ? self::rawRow( eZSection::definition(), array( 'identifier' => $identifier ) )
                          : ( $context->isPreserve() ? null : self::rawRow( eZSection::definition(), array( 'identifier' => '', 'name' => $name ) ) );
            $byId         = $context->isPreserve() ? self::rawRow( eZSection::definition(), array( 'id' => $id ) ) : null;

            $existing = null;
            if ( $context->isPreserve() )
            {
                if ( $byId && $byId['identifier'] !== $identifier )
                {
                    $result->warn( 'section-id-taken', 'The section id is used by another section in the target; nothing written.',
                                   array( 'id' => $id, 'identifier' => $identifier ) );
                    continue;
                }
                if ( !$byId && $byIdentifier )
                {
                    $result->warn( 'section-identifier-taken', 'The section identifier exists under another id in the target; nothing written.',
                                   array( 'id' => $id, 'identifier' => $identifier, 'target_id' => (int)$byIdentifier['id'] ) );
                    continue;
                }
                $existing = $byId;
            }
            else
            {
                $existing = $byIdentifier;
            }

            if ( $existing )
            {
                $context->allocator()->record( 'section', $id, (int)$existing['id'] );
                if ( $skip )
                {
                    $result->count( 'sections_skipped' );
                    continue;
                }
                $section = eZSection::fetch( (int)$existing['id'] );
                $changed = false;
                foreach ( $fields as $field => $value )
                {
                    if ( (string)$section->attribute( $field ) !== $value )
                    {
                        $section->setAttribute( $field, $value );
                        $changed = true;
                    }
                }
                if ( $changed )
                {
                    $section->store();
                    $result->count( 'sections_updated' );
                }
                else
                {
                    $result->count( 'sections_matched' );
                }
                continue;
            }

            $section = new eZSection( $fields + array( 'identifier' => $identifier ) );
            $targetId = $context->allocator()->targetId( 'section', $id );
            if ( $targetId !== null )
            {
                $section->setAttribute( 'id', $targetId );
            }
            $section->store();
            $newId = (int)$section->attribute( 'id' );
            if ( $targetId !== null )
            {
                $context->allocator()->touch( 'ezsection' );
            }
            $context->allocator()->record( 'section', $id, $newId );
            $result->count( 'sections_created' );
        }
    }

    // ----- states -----

    private function importStates( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result, $db )
    {
        $skip = (bool)$context->option( 'SkipExisting', false );
        foreach ( $this->packageList( 'states.json' ) as $groupRow )
        {
            $groupId    = isset( $groupRow['id'] ) ? (int)$groupRow['id'] : 0;
            $identifier = isset( $groupRow['identifier'] ) && is_scalar( $groupRow['identifier'] ) ? (string)$groupRow['identifier'] : '';
            if ( $groupId <= 0 || $identifier === '' )
            {
                $result->warn( 'state-group-invalid', 'A state group of the package has no id or identifier.', array( 'id' => $groupId ) );
                continue;
            }
            $byIdentifier = self::rawRow( eZContentObjectStateGroup::definition(), array( 'identifier' => $identifier ) );
            $byId         = $context->isPreserve() ? self::rawRow( eZContentObjectStateGroup::definition(), array( 'id' => $groupId ) ) : null;

            if ( $context->isPreserve() )
            {
                if ( $byId && $byId['identifier'] !== $identifier )
                {
                    $result->warn( 'state-group-id-taken', 'The state group id is used by another group in the target; nothing written.',
                                   array( 'id' => $groupId, 'identifier' => $identifier ) );
                    continue;
                }
                if ( !$byId && $byIdentifier )
                {
                    $result->warn( 'state-group-identifier-taken', 'The state group identifier exists under another id in the target; nothing written.',
                                   array( 'id' => $groupId, 'identifier' => $identifier, 'target_id' => (int)$byIdentifier['id'] ) );
                    continue;
                }
                $existing = $byId;
            }
            else
            {
                $existing = $byIdentifier;
            }

            // internal groups (ez*) may only be written with this switch, as the kernel's own setup does
            $previousInternal = eZContentObjectStateGroup::$allowInternalCUD;
            eZContentObjectStateGroup::$allowInternalCUD = true;
            $snapshot = $context->allocator()->toArray();
            try
            {
                expMcpDatasetImportGuard::transaction( $db, function () use ( $context, $result, $existing, $groupRow, $groupId, $identifier, $skip, $db )
                {
                    $newGroup = false;
                    if ( $existing )
                    {
                        $group = eZContentObjectStateGroup::fetchById( (int)$existing['id'] );
                        $context->allocator()->record( 'state_group', $groupId, (int)$existing['id'] );
                        if ( $skip )
                        {
                            $result->count( 'state_groups_skipped' );
                        }
                        else
                        {
                            $this->applyTranslations( $group, isset( $groupRow['translations'] ) ? $groupRow['translations'] : array() );
                            $group->store();
                            $result->count( 'state_groups_matched' );
                        }
                    }
                    else
                    {
                        $group = new eZContentObjectStateGroup( array( 'identifier' => $identifier ) );
                        $targetId = $context->allocator()->targetId( 'state_group', $groupId );
                        if ( $targetId !== null )
                        {
                            $group->setAttribute( 'id', $targetId );
                        }
                        $this->setDefaultLanguage( $group, $groupRow );
                        $this->applyTranslations( $group, isset( $groupRow['translations'] ) ? $groupRow['translations'] : array() );
                        $group->store();
                        if ( $targetId !== null )
                        {
                            $context->allocator()->touch( 'ezcobj_state_group' );
                        }
                        $context->allocator()->record( 'state_group', $groupId, (int)$group->attribute( 'id' ) );
                        $result->count( 'state_groups_created' );
                        $newGroup = true;
                    }

                    $this->importGroupStates( $context, $result, $group, $groupRow, $skip );

                    if ( $newGroup )
                    {
                        $linked = $this->linkObjectsToDefault( $db, (int)$group->attribute( 'id' ) );
                        $result->count( 'state_links_added', $linked );
                    }
                } );
            }
            catch ( Throwable $e )
            {
                $context->allocator()->restore( $snapshot );
                $result->warn( 'state-group-failed', 'The state group could not be written; nothing of it was changed.',
                               array( 'id' => $groupId, 'identifier' => $identifier, 'error' => substr( $e->getMessage(), 0, 200 ) ) );
            }
            finally
            {
                eZContentObjectStateGroup::$allowInternalCUD = $previousInternal;
            }
        }
        eZContentObjectState::cleanDefaultsCache();
    }

    private function importGroupStates( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result,
                                        eZContentObjectStateGroup $group, array $groupRow, $skip )
    {
        $targetGroupId = (int)$group->attribute( 'id' );
        foreach ( isset( $groupRow['states'] ) ? (array)$groupRow['states'] : array() as $stateRow )
        {
            if ( !is_array( $stateRow ) )
            {
                $result->warn( 'state-invalid', 'A state of the package is not a JSON object.', array( 'group_id' => $targetGroupId ) );
                continue;
            }
            $stateId    = isset( $stateRow['id'] ) ? (int)$stateRow['id'] : 0;
            $identifier = isset( $stateRow['identifier'] ) && is_scalar( $stateRow['identifier'] ) ? (string)$stateRow['identifier'] : '';
            if ( $stateId <= 0 || $identifier === '' )
            {
                $result->warn( 'state-invalid', 'A state of the package has no id or identifier.', array( 'id' => $stateId ) );
                continue;
            }
            $byIdentifier = self::rawRow( eZContentObjectState::definition(), array( 'group_id' => $targetGroupId, 'identifier' => $identifier ) );
            $byId         = $context->isPreserve() ? self::rawRow( eZContentObjectState::definition(), array( 'id' => $stateId ) ) : null;

            if ( $context->isPreserve() )
            {
                if ( $byId && ( (int)$byId['group_id'] !== $targetGroupId || $byId['identifier'] !== $identifier ) )
                {
                    $result->warn( 'state-id-taken', 'The state id is used by another state in the target; nothing written.',
                                   array( 'id' => $stateId, 'identifier' => $identifier ) );
                    continue;
                }
                if ( !$byId && $byIdentifier )
                {
                    $result->warn( 'state-identifier-taken', 'The state exists under another id in the target; nothing written.',
                                   array( 'id' => $stateId, 'identifier' => $identifier, 'target_id' => (int)$byIdentifier['id'] ) );
                    continue;
                }
                $existing = $byId;
            }
            else
            {
                $existing = $byIdentifier;
            }

            if ( $existing )
            {
                $context->allocator()->record( 'state', $stateId, (int)$existing['id'] );
                if ( $skip )
                {
                    $result->count( 'states_skipped' );
                    continue;
                }
                $state = eZContentObjectState::fetchById( (int)$existing['id'] );
                $this->applyTranslations( $state, isset( $stateRow['translations'] ) ? $stateRow['translations'] : array() );
                $state->store();
                $result->count( 'states_matched' );
                continue;
            }

            $state = $group->newState( $identifier );
            $targetId = $context->allocator()->targetId( 'state', $stateId );
            if ( $targetId !== null )
            {
                $state->setAttribute( 'id', $targetId );
                // a preset id skips the kernel's priority computation
                $state->setAttribute( 'priority', isset( $stateRow['priority'] ) ? (int)$stateRow['priority'] : 0 );
            }
            $this->setDefaultLanguage( $state, $groupRow );
            $this->applyTranslations( $state, isset( $stateRow['translations'] ) ? $stateRow['translations'] : array() );
            $state->store();
            if ( $targetId !== null )
            {
                $context->allocator()->touch( 'ezcobj_state' );
            }
            $context->allocator()->record( 'state', $stateId, (int)$state->attribute( 'id' ) );
            $result->count( 'states_created' );
        }
    }

    /**
     * @param eZContentObjectStateGroup|eZContentObjectState $record
     */
    private function applyTranslations( $record, $translations )
    {
        foreach ( is_array( $translations ) ? $translations : array() as $locale => $texts )
        {
            if ( !is_array( $texts ) )
            {
                continue;
            }
            $translation = $record->translationByLocale( (string)$locale );
            if ( !$translation )
            {
                continue; // language not in the target; step 1 warned about it already
            }
            $translation->setAttribute( 'name', isset( $texts['name'] ) && is_scalar( $texts['name'] ) ? (string)$texts['name'] : '' );
            $translation->setAttribute( 'description', isset( $texts['description'] ) && is_scalar( $texts['description'] ) ? (string)$texts['description'] : '' );
        }
    }

    private function setDefaultLanguage( $record, array $groupRow )
    {
        if ( !isset( $groupRow['default_language'] ) || !is_string( $groupRow['default_language'] ) || $groupRow['default_language'] === '' )
        {
            return;
        }
        $languageId = eZContentLanguage::idByLocale( (string)$groupRow['default_language'] );
        if ( $languageId )
        {
            $record->setAttribute( 'default_language_id', (int)$languageId );
        }
    }

    /**
     * Links every object that has no state of the group yet to the group's
     * default state (lowest priority). In batches; ids from the database
     * only, so the statement carries integers alone.
     *
     * @return int links added
     */
    private function linkObjectsToDefault( $db, $groupId )
    {
        $states = eZContentObjectState::fetchByGroup( $groupId );
        if ( !$states )
        {
            return 0;
        }
        $default = null;
        foreach ( $states as $state )
        {
            if ( $default === null || (int)$state->attribute( 'priority' ) < (int)$default->attribute( 'priority' ) )
            {
                $default = $state;
            }
        }
        $stateIds = array();
        foreach ( $states as $state )
        {
            $stateIds[] = (int)$state->attribute( 'id' );
        }

        $linkedRows = $db->arrayQuery( 'SELECT DISTINCT contentobject_id FROM ezcobj_state_link WHERE '
                                       . $db->generateSQLINStatement( $stateIds, 'contentobject_state_id', false, true, 'int' ) );
        $linked = array();
        foreach ( $linkedRows ?: array() as $row )
        {
            $linked[(int)$row['contentobject_id']] = true;
        }
        $defaultId = (int)$default->attribute( 'id' );
        return expMcpDatasetImportGuard::transaction( $db, function () use ( $db, $linked, $defaultId )
        {
            $added = 0;
            foreach ( $db->arrayQuery( 'SELECT id FROM ezcontentobject' ) ?: array() as $row )
            {
                $objectId = (int)$row['id'];
                if ( isset( $linked[$objectId] ) )
                {
                    continue;
                }
                $db->query( 'INSERT INTO ezcobj_state_link (contentobject_id, contentobject_state_id) VALUES (' . $objectId . ', ' . $defaultId . ')' );
                $added++;
            }
            return $added;
        } );
    }
}
