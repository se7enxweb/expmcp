<?php
/**
 * ezobjectrelation and ezobjectrelationlist: a relation survives only when
 * its target object is part of the dataset. Others are removed and recorded
 * as cut relations. Structural: it also runs for values kept by Keep[], since
 * a relation to an object the target will not have cannot be imported.
 *
 * ezobjectrelation, serialized: `<related-object-remote-id>..</...>`;
 * toString() is the object id.
 *
 * ezobjectrelationlist, serialized (ezobjectrelationlisttype.php):
 * `<related-objects><relation-list><relation-item priority=".."
 * contentobject-remote-id=".."/>...</relation-list></related-objects>`. The
 * kernel's own serialize fails fatally on an orphan item, so the serializer
 * may hand over the raw data_text instead, with `contentobject-id` and the
 * other bookkeeping attributes; this handler then writes the same form the
 * kernel would (only `priority` and `contentobject-remote-id`), taking the
 * remote id from the context. toString() is the ids joined with "-".
 *
 * Remote ids that survive are written as the context's public form
 * (expMcpDatasetContext::publicRemoteId()): a remote id the kernel did not
 * generate is replaced by the run's pseudonym, the same one the object
 * document and nodes.jsonl carry.
 */
class expMcpDatasetRelationHandler extends expMcpDatasetHandlerBase
{
    public function datatypes()
    {
        return array( 'ezobjectrelation', 'ezobjectrelationlist' );
    }

    public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context )
    {
        $result = $value;
        $cut = 0;
        $doc = $this->load( $value->serialized() );
        if ( $doc !== null )
        {
            $root = $doc->documentElement;
            $stringId = $value->string() !== null && ctype_digit( trim( (string)$value->string() ) ) ? (int)trim( (string)$value->string() ) : 0;
            foreach ( $this->elements( $root, 'related-object-remote-id' ) as $element )
            {
                $remoteId = trim( $element->textContent );
                if ( !$context->hasObjectRemoteId( $remoteId ) )
                {
                    $element->parentNode->removeChild( $element );
                    $context->cutRelation( $value->objectId(), $stringId, 'relation target not in dataset' );
                    $cut++;
                    continue;
                }
                $this->setText( $element, $context->publicRemoteId( 'object', $remoteId ) );
            }
            foreach ( $this->elements( $root, 'relation-item' ) as $item )
            {
                $remoteId = $item->getAttribute( 'contentobject-remote-id' );
                $objectId = (int)$item->getAttribute( 'contentobject-id' );
                if ( $remoteId === '' && $objectId > 0 )
                {
                    $remoteId = (string)$context->objectRemoteId( $objectId );
                }
                if ( $remoteId === '' || !$context->hasObjectRemoteId( $remoteId ) )
                {
                    $item->parentNode->removeChild( $item );
                    $context->cutRelation( $value->objectId(), $objectId, 'relation target not in dataset' );
                    $cut++;
                    continue;
                }
                foreach ( iterator_to_array( $item->attributes ) as $attribute )
                {
                    if ( $attribute->nodeName !== 'priority' )
                    {
                        $item->removeAttributeNode( $attribute );
                    }
                }
                $item->setAttribute( 'contentobject-remote-id', $context->publicRemoteId( 'object', $remoteId ) );
            }
            $result = $result->withSerialized( $this->save( $doc, $value->serialized() ) );
        }
        elseif ( $value->serialized() !== null && trim( $value->serialized() ) !== '' )
        {
            return $this->emptied( $value, 'unparsable-value', 'serialized value could not be parsed and was emptied' );
        }

        if ( $value->string() !== null && $value->string() !== '' )
        {
            $kept = array();
            foreach ( preg_split( '/-/', $value->string() ) as $id )
            {
                if ( ctype_digit( trim( $id ) ) && $context->hasObjectId( (int)$id ) )
                {
                    $kept[] = (int)$id;
                }
                elseif ( $doc === null && trim( $id ) !== '' )
                {
                    $context->cutRelation( $value->objectId(), (int)$id, 'relation target not in dataset' );
                    $cut++;
                }
            }
            $result = $result->withString( implode( '-', $kept ) );
        }
        if ( $cut > 0 )
        {
            $result = $result->withNote( 'info', 'relation-cut', 'relations to objects outside the dataset were removed' );
        }

        return $result;
    }
}
