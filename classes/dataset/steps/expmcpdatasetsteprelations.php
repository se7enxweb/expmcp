<?php
/**
 * Import step 4: everything that names another object, once all objects
 * exist.
 *
 *   - ezobjectrelation / ezobjectrelationlist: the package value (relation
 *     items carry contentobject-remote-id) is set now and resolved with the
 *     datatype's postUnserializeContentObjectAttribute(); storing the
 *     attribute rewrites its ezcontentobject_link rows.
 *   - ezxmltext: the value was set in step 3; postUnserialize turns
 *     object_remote_id / node_remote_id of links and embeds into ids and
 *     adds the link/embed relations (ezxmltexttype.php).
 *   - ezurl: the attribute is stored again, which registers the URL and its
 *     eZURLObjectLink (ezurltype::postStore()).
 *
 * Nothing is dropped silently: a relation item whose target is not in the
 * target installation is removed by the kernel; the step compares the item
 * counts before and after and warns ('relation-target-missing'), and a
 * relation that was not empty and ends up empty is a rejected value. An
 * XML link or embed that still carries a remote id afterwards is warned
 * about ('embed-target-missing').
 *
 * Names are recomputed afterwards (a name pattern may use a relation); an
 * object whose name changed is remembered for step 8, which rebuilds the URL
 * aliases of its nodes.
 *
 * Objects of a user class are never written (see step 3).
 *
 * Idempotent: setting and resolving the same value again yields the same
 * attribute; the kernel removes the attribute's relations before adding
 * them. Resumable: the index into the package's object list is kept as
 * 'relations_cursor'.
 */
class expMcpDatasetStepRelations extends expMcpDatasetStepBase
{
    const STEP = 4;

    const RELATION_DATATYPES = array( 'ezobjectrelation', 'ezobjectrelationlist' );

    const XML_DATATYPES = array( 'ezxmltext' );

    const URL_DATATYPES = array( 'ezurl' );

    public function run( expMcpDatasetImportContext $context, $budgetSeconds = null )
    {
        $result   = new expMcpDatasetStepResult( self::STEP, 'relations', $context );
        $deadline = $this->env->deadline( $budgetSeconds );
        $ids      = $this->env->package()->objectIds();
        $start    = (int)$this->env->get( 'relations_cursor', 0 );

        for ( $i = $start, $n = count( $ids ); $i < $n; $i++ )
        {
            $this->handleObject( $context, $result, $ids[$i] );
            $this->env->set( 'relations_cursor', $i + 1 );
            if ( ( $i + 1 ) % 100 === 0 )
            {
                eZContentObject::clearCache();
            }
            if ( $this->env->expired( $deadline ) && $i + 1 < $n )
            {
                $result->interrupt( $i + 1 );
                return $result->toArray();
            }
        }
        $this->env->set( 'relations_cursor', null );
        eZContentObject::clearCache();
        return $result->toArray();
    }

    /**
     * Number of relation items in a serialized ezobjectrelationlist value,
     * or 1/0 for an ezobjectrelation value. Kernel-free.
     */
    public static function sourceRelationCount( $datatype, $serialized )
    {
        $serialized = (string)$serialized;
        if ( $serialized === '' )
        {
            return 0;
        }
        if ( $datatype === 'ezobjectrelation' )
        {
            return preg_match( '#<related-object-remote-id>\s*[^<\s]+#', $serialized ) ? 1 : 0;
        }
        return preg_match_all( '#<relation-item\b#', $serialized );
    }

    /**
     * Resolved relation items in a stored ezobjectrelationlist data_text.
     */
    public static function resolvedRelationCount( $dataText )
    {
        return preg_match_all( '#<relation-item\b[^>]*\bcontentobject-id="[1-9][0-9]*"#', (string)$dataText );
    }

    /**
     * Whether an XML text still names a link or embed by remote id.
     */
    public static function hasUnresolvedRemoteIds( $dataText )
    {
        return (bool)preg_match( '#\b(object_remote_id|node_remote_id)="#', (string)$dataText );
    }

    private function handleObject( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result, $packageId )
    {
        $packageObject = $this->env->package()->object( $packageId );
        if ( !is_array( $packageObject ) || !isset( $packageObject['id'] ) || (int)$packageObject['id'] !== (int)$packageId
             || ( isset( $packageObject['attributes'] ) && !is_array( $packageObject['attributes'] ) ) )
        {
            $result->count( 'objects_refused' );
            return;
        }
        $targetId = $context->allocator()->newId( 'object', $packageId );
        if ( $targetId === null )
        {
            $remoteId = isset( $packageObject['remote_id'] ) ? (string)$packageObject['remote_id'] : '';
            $row = $remoteId !== '' ? self::rawRow( eZContentObject::definition(), array( 'remote_id' => $remoteId ) ) : null;
            if ( !$row )
            {
                $result->count( 'objects_not_in_target' );
                return;
            }
            $targetId = (int)$row['id'];
        }
        $object = eZContentObject::fetch( $targetId );
        if ( !$object instanceof eZContentObject || (int)$object->attribute( 'status' ) !== eZContentObject::STATUS_PUBLISHED )
        {
            $result->count( 'objects_not_in_target' );
            return;
        }
        $classIdentifier = (string)$object->attribute( 'class_identifier' );
        if ( self::isAccountClass( $object->contentClass() ) )
        {
            $result->warn( 'object-account-class', 'The object matches an object of a class with a denied datatype (a user account) in the target; it is never written by an import.',
                           array( 'object_id' => $targetId, 'class' => $classIdentifier ) );
            $result->count( 'objects_refused' );
            return;
        }
        $version = (int)$object->attribute( 'current_version' );
        $touched = false;

        try
        {
            expMcpDatasetImportGuard::transaction( eZDB::instance(), function () use ( $context, $result, $object, $packageObject, $version, $targetId, $classIdentifier, &$touched )
            {
                foreach ( isset( $packageObject['attributes'] ) ? (array)$packageObject['attributes'] : array() as $locale => $values )
                {
                    $dataMap = $object->fetchDataMap( $version, $locale ) ?: array();
                    foreach ( (array)$values as $identifier => $value )
                    {
                        if ( !isset( $dataMap[$identifier] ) )
                        {
                            continue; // step 3 warned already
                        }
                        $attribute = $dataMap[$identifier];
                        $datatype  = (string)$attribute->attribute( 'data_type_string' );
                        $ctx = array( 'object_id' => $targetId, 'class' => $classIdentifier, 'attribute' => (string)$identifier );

                        if ( in_array( $datatype, self::RELATION_DATATYPES, true ) )
                        {
                            $touched = $this->setRelation( $context, $result, $attribute, $datatype, $value, $ctx ) || $touched;
                        }
                        elseif ( in_array( $datatype, self::XML_DATATYPES, true ) )
                        {
                            $touched = $this->resolveXml( $context, $result, $attribute, $ctx ) || $touched;
                        }
                        elseif ( in_array( $datatype, self::URL_DATATYPES, true ) )
                        {
                            if ( $attribute->hasContent() )
                            {
                                $attribute->store();
                                $result->count( 'urls_registered' );
                            }
                        }
                    }
                }
            } );
        }
        catch ( Throwable $e )
        {
            $result->warn( 'relations-failed', 'The relations of the object could not be set; nothing of them was written.',
                           array( 'object_id' => $targetId, 'error' => substr( $e->getMessage(), 0, 200 ) ) );
            $result->count( 'objects_failed' );
            return;
        }

        if ( $touched )
        {
            eZContentObject::clearCache( array( $targetId ) );
            $object = eZContentObject::fetch( $targetId );
            if ( $object instanceof eZContentObject && expMcpDatasetStepTree::refreshNames( $object ) )
            {
                $renamed = (array)$this->env->get( 'renamed_objects', array() );
                $renamed[] = $targetId;
                $this->env->set( 'renamed_objects', array_values( array_unique( $renamed ) ) );
                $result->count( 'objects_renamed' );
            }
        }
    }

    private function setRelation( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result,
                                  eZContentObjectAttribute $attribute, $datatype, $value, array $ctx )
    {
        list( $serialized, $string, $dropped ) = expMcpDatasetStepTree::unpackValue( $value );
        if ( $dropped || $serialized === null || $serialized === '' )
        {
            if ( !$dropped && $string !== null && $string !== '' )
            {
                // a relation given as ids only cannot be trusted across installations
                $context->rejectValue( $ctx['object_id'], $ctx['class'], $ctx['attribute'], 'relation without remote ids' );
                $result->count( 'values_rejected' );
            }
            return false;
        }
        $source = self::sourceRelationCount( $datatype, $serialized );
        $node = expMcpDatasetStepTree::attributeNode( $serialized );
        if ( $node === null )
        {
            $context->rejectValue( $ctx['object_id'], $ctx['class'], $ctx['attribute'], 'value could not be read' );
            $result->count( 'values_rejected' );
            return false;
        }
        $attribute->unserialize( $context->package(), $node );
        $attribute->dataType()->postUnserializeContentObjectAttribute( $context->package(), $attribute );
        $attribute->store();

        if ( $datatype === 'ezobjectrelationlist' )
        {
            $resolved = self::resolvedRelationCount( $attribute->attribute( 'data_text' ) );
        }
        else
        {
            $resolved = (int)$attribute->attribute( 'data_int' ) > 0 ? 1 : 0;
        }
        $result->count( 'relations_resolved', $resolved );
        if ( $resolved < $source )
        {
            $result->warn( 'relation-target-missing', 'Relation targets are not in the target installation; those items were removed.',
                           $ctx + array( 'items' => $source, 'resolved' => $resolved ) );
        }
        if ( $source > 0 && $resolved === 0 )
        {
            $context->rejectValue( $ctx['object_id'], $ctx['class'], $ctx['attribute'], 'no relation target exists' );
            $result->count( 'values_rejected' );
        }
        return true;
    }

    private function resolveXml( expMcpDatasetImportContext $context, expMcpDatasetStepResult $result,
                                 eZContentObjectAttribute $attribute, array $ctx )
    {
        $before = (string)$attribute->attribute( 'data_text' );
        if ( !self::hasUnresolvedRemoteIds( $before ) )
        {
            return false;
        }
        $changed = $attribute->dataType()->postUnserializeContentObjectAttribute( $context->package(), $attribute );
        if ( $changed )
        {
            $attribute->store();
            $result->count( 'xml_links_resolved' );
        }
        if ( self::hasUnresolvedRemoteIds( $attribute->attribute( 'data_text' ) ) )
        {
            $result->warn( 'embed-target-missing', 'An XML link or embed names an object or node that is not in the target installation.',
                           $ctx );
        }
        return (bool)$changed;
    }
}
