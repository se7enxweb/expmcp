<?php
/**
 * exp_workflow_instance -- workflow definitions, the instances of a content
 * object, their history and the transitions the read identity may fire.
 *
 * Read-only. Needs the extension expworkflow. For the kernel's own workflow
 * processes and the publishing queue use exp_workflow; to fire or vote on a
 * transition use exp_workflow_instance_write.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
class expMcpWorkflowInstanceTool extends expMcpToolBase
{
    const ACTIONS = array( 'definitions', 'status', 'history', 'transitions' );

    const NOT_LOOKED_AT = 'Only the workflow instances of this siteaccess were read; other siteaccesses and their databases were not looked at.';

    /** How many ended instances status reports besides the running ones. */
    const ENDED_LIMIT = 5;

    public static function description()
    {
        return 'Workflow instances of the extension expworkflow (stages, transitions, votes). "definitions" lists the '
             . 'published workflows ("identifier" for one); "status" the instances of a content object ("object_id" or '
             . '"node_id"); "history" the entries of an instance ("instance", paged); "transitions" the transitions the '
             . 'read identity may fire now ("instance"). Read-only. Not the kernel workflow processes: those are in '
             . 'exp_workflow. To fire or vote use exp_workflow_instance_write.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'     => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'What to read. Default "status".' ),
                'identifier' => array( 'type' => 'string', 'description' => 'definitions: only this workflow.' ),
                'object_id'  => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'status: the content object.' ),
                'node_id'    => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'status: the node of the content object.' ),
                'instance'   => array( 'type' => 'string', 'description' => 'history, transitions: the instance (uuid).' ),
                'limit'      => array( 'type' => 'integer', 'description' => 'history: entries per page.' ),
                'offset'     => array( 'type' => 'integer', 'description' => 'history: entries to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $identifier = null, $object_id = null, $node_id = null, $instance = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $identifier, $object_id, $node_id, $instance, $limit, $offset ) {
            switch ( $action ?? 'status' )
            {
                case 'definitions':
                    $answer = $this->listDefinitions( $identifier !== null && $identifier !== '' ? (string)$identifier : null );
                    break;
                case 'status':
                    $answer = $this->status( $object_id, $node_id );
                    break;
                case 'history':
                    $answer = $this->history( $instance, $limit, $offset );
                    break;
                case 'transitions':
                    $answer = $this->transitions( $instance );
                    break;
                default:
                    $answer = array( 'error' => "Action '{$action}' is not available.", 'available' => self::ACTIONS );
            }

            // Every answer, errors included, names the siteaccess it was read on.
            return array( 'siteaccess' => $this->siteAccess, 'not_looked_at' => self::NOT_LOOKED_AT ) + $answer;
        } );
    }

    private function listDefinitions( $identifier )
    {
        // One entry per workflow: the highest published version.
        $newest = array();
        foreach ( $this->definitions( $identifier ) as $row )
        {
            $key = $row['definition']->identifier();
            if ( !isset( $newest[$key] ) || (int)$row['version'] >= (int)$newest[$key]['version'] )
            {
                $newest[$key] = $row;
            }
        }

        $out = array();
        foreach ( $newest as $row )
        {
            /** @var expWorkflowDefinition $definition */
            $definition = $row['definition'];

            $stages = array();
            foreach ( $definition->stages() as $stage )
            {
                $id       = (string)( $stage['id'] ?? '' );
                $stages[] = array(
                    'identifier' => $id,
                    'name'       => self::labelOf( $stage, $id ),
                    'kind'       => (string)( $stage['kind'] ?? '' ),
                );
            }

            $transitions = array();
            foreach ( $definition->transitions() as $transition )
            {
                if ( ( $transition['by'] ?? null ) !== 'person' )
                {
                    continue;
                }
                $id    = (string)( $transition['id'] ?? '' );
                $entry = array(
                    'id'               => $id,
                    'name'             => self::labelOf( $transition, $id ),
                    'from'             => (string)( $transition['from'] ?? '' ),
                    'to'               => (string)( $transition['to'] ?? '' ),
                    'comment_required' => ( $transition['comment'] ?? 'none' ) === 'required',
                );
                $vote = self::voteOf( $transition );
                if ( $vote !== null )
                {
                    $entry['vote'] = $vote;
                }
                $transitions[] = $entry;
            }

            $out[] = array(
                'identifier'  => $definition->identifier(),
                'name'        => $definition->name(),
                'version'     => (int)$row['version'],
                'stages'      => $stages,
                'transitions' => $transitions,
            );
        }

        return array( 'action' => 'definitions', 'definitions' => $out );
    }

    /** The name of a stage or transition, its identifier when it has none. */
    private static function labelOf( array $part, $id )
    {
        return isset( $part['name'] ) && is_scalar( $part['name'] ) && (string)$part['name'] !== '' ? (string)$part['name'] : (string)$id;
    }

    /** @return array|string|null array( 'min' => n ) for a quorum, 'veto' for a veto, null for a plain transition. */
    private static function voteOf( array $transition )
    {
        if ( ( $transition['veto'] ?? false ) === true )
        {
            return 'veto';
        }
        $quorum = $transition['quorum'] ?? null;
        if ( is_array( $quorum ) && isset( $quorum['min'] ) && is_int( $quorum['min'] ) && $quorum['min'] > 1 )
        {
            return array( 'min' => $quorum['min'] );
        }

        return null;
    }

    private function status( $objectId, $nodeId )
    {
        if ( $objectId === null && $nodeId === null )
        {
            return array( 'error' => '"status" needs object_id or node_id.' );
        }

        // One path for "unknown" and "not readable": the same steps run, also
        // for an id of 0, and nothing else is looked at before the answer.
        $readable = $this->asServiceUser( function () use ( $objectId, $nodeId ) {
            $id   = $nodeId !== null ? (int)$this->objectIdOfNode( (int)$nodeId ) : (int)$objectId;
            $read = $this->canReadObject( $id );

            return $id > 0 && $read ? $id : 0;
        } );
        if ( $readable === 0 )
        {
            return array( 'action' => 'status', 'found' => false, 'error' => self::NOT_READABLE );
        }

        $rows = array();
        foreach ( $this->instancesOfObject( $readable ) as $instance )
        {
            $rows[] = $this->instanceRow( $instance );
        }

        $answer = array( 'action' => 'status', 'found' => true, 'object_id' => $readable, 'instances' => $rows );
        if ( $rows === array() )
        {
            $answer['message'] = 'The content object has no workflow instance.';
        }

        return $answer;
    }

    /** History comments are cut to this many characters (plus "..." when cut) before redaction. */
    const COMMENT_LIMIT = 500;

    private function history( $uuid, $limit, $offset )
    {
        if ( $uuid === null || (string)$uuid === '' )
        {
            return array( 'error' => '"history" needs instance.' );
        }
        $limit  = $this->clampLimit( $limit );
        $offset = max( 0, (int)$offset );

        $found = $this->readableInstance( (string)$uuid, false );
        if ( $found === null )
        {
            return array( 'action' => 'history', 'found' => false, 'error' => self::NOT_READABLE );
        }

        $entries = array_values( (array)$this->repository()->history( $found['instance']->id ) );
        $rows    = array();
        foreach ( array_slice( $entries, $offset, $limit ) as $entry )
        {
            $rows[] = array(
                'kind'       => (string)$entry->kind,
                'from'       => (string)$entry->fromStage,
                'to'         => (string)$entry->toStage,
                'transition' => (string)$entry->transition,
                'user_id'    => (int)$entry->userId,
                'comment'    => $this->cutComment( (string)$entry->note ),
                'time'       => (int)$entry->created,
            );
        }

        return array( 'action' => 'history', 'found' => true, 'instance' => (string)$found['instance']->uuid )
             + $this->page( $rows, count( $entries ), $offset, $limit );
    }

    /**
     * E-mail addresses masked before the cut (a cut would leave half an
     * address that no pattern finds), then the text redacted, cut, and
     * redacted again (a secret split by the cut); redactText() does not mask addresses itself.
     */
    private function cutComment( $text )
    {
        $text = $this->redactor()->redactText( $this->redactor()->redactEmails( $text ) );
        if ( mb_strlen( $text ) > self::COMMENT_LIMIT )
        {
            $text = mb_substr( $text, 0, self::COMMENT_LIMIT ) . '...';
        }

        return $this->redactor()->redactText( $text );
    }

    private function transitions( $uuid )
    {
        if ( $uuid === null || (string)$uuid === '' )
        {
            return array( 'error' => '"transitions" needs instance.' );
        }

        $found = $this->readableInstance( (string)$uuid, true );
        if ( $found === null )
        {
            return array( 'action' => 'transitions', 'found' => false, 'error' => self::NOT_READABLE );
        }

        $instance   = $found['instance'];
        $definition = $this->definitionOfInstance( $instance );
        $rows       = array();
        if ( $definition instanceof expWorkflowDefinition )
        {
            $available = $this->engine( $this->repository() )->availableTransitions( $instance, $definition, $found['user'] );
            foreach ( $available as $transition )
            {
                $id  = (string)( $transition['id'] ?? '' );
                $row = array(
                    'id'               => $id,
                    'label'            => self::labelOf( $transition, $id ),
                    'from'             => (string)( $transition['from'] ?? '' ),
                    'to'               => (string)( $transition['to'] ?? '' ),
                    'comment_required' => ( $transition['comment'] ?? 'none' ) === 'required',
                );
                if ( isset( $transition['needed'] ) )
                {
                    $row['votes']    = (int)( $transition['votes'] ?? 0 );
                    $row['needed']   = (int)$transition['needed'];
                    $row['own_vote'] = (bool)( $transition['ownVote'] ?? false );
                }
                $rows[] = $row;
            }
        }

        return array( 'action' => 'transitions', 'found' => true, 'instance' => (string)$instance->uuid, 'transitions' => $rows );
    }

    /**
     * The instance with that uuid when the read identity may read its content
     * object, else null: the same steps for an unknown uuid and an unreadable
     * object, and nothing else is looked at before the answer.
     *
     * @return array|null instance, and user (the engine's user array of the read identity) when asked for
     */
    private function readableInstance( $uuid, $withUser )
    {
        return $this->asServiceUser( function () use ( $uuid, $withUser ) {
            $instance = $this->repository()->loadByUuid( $uuid );
            $objectId = $instance instanceof expWorkflowInstance ? (int)$instance->objectId : 0;
            $read     = $this->canReadObject( $objectId );
            if ( !$instance instanceof expWorkflowInstance || !$read )
            {
                return null;
            }

            return array( 'instance' => $instance, 'user' => $withUser ? $this->readerFor( $objectId ) : array() );
        } );
    }

    /**
     * The running instance of each version of the object, then the newest
     * ended instances.
     *
     * @return expWorkflowInstance[]
     */
    protected function instancesOfObject( $objectId )
    {
        $repository = $this->repository();

        $running = array();
        foreach ( $this->versionsOfObject( $objectId ) as $version )
        {
            $instance = $repository->runningForVersion( $objectId, $version );
            if ( $instance !== null )
            {
                $running[$instance->id] = $instance;
            }
        }

        return array_merge( array_values( $running ), $repository->endedForObject( $objectId, self::ENDED_LIMIT ) );
    }

    private function instanceRow( expWorkflowInstance $instance )
    {
        $definition = $this->definitionOfInstance( $instance );
        $running    = $instance->isRunning();

        $row = array(
            'instance'  => (string)$instance->uuid,
            'workflow'  => $definition instanceof expWorkflowDefinition ? $definition->identifier() : '',
            'version'   => (int)$instance->version,
            'stage'     => (string)$instance->stage,
            'status'    => (string)$instance->status,
            'modified'  => (int)$instance->modified,
            'votes'     => $running && $definition instanceof expWorkflowDefinition ? $this->votesOf( $instance, $definition ) : array(),
            'reviewers' => $running ? array_map( 'intval', $this->repository()->reviewers( $instance->id, (string)$instance->stage ) ) : array(),
            'entered'   => (int)$instance->entered,
        );
        // Instances bound to a content change carry the kind of change; whatever it names is passed on. 'publish' is what
        // an instance gates unless a change gate started it, so it is not a change and stays out of the answer.
        if ( property_exists( $instance, 'operation' ) && (string)$instance->operation !== '' && (string)$instance->operation !== 'publish' )
        {
            $row['operation'] = (string)$instance->operation;
        }

        return $row;
    }

    /** Votes cast and votes needed for the person transitions that leave the stage with a quorum or a veto. */
    private function votesOf( expWorkflowInstance $instance, expWorkflowDefinition $definition )
    {
        $options = new expWorkflowReviewOptions( $definition );
        $votes   = array();
        foreach ( $definition->transitions() as $transition )
        {
            if ( ( $transition['from'] ?? null ) !== $instance->stage || ( $transition['by'] ?? null ) !== 'person'
                 || self::voteOf( $transition ) === null )
            {
                continue;
            }
            $id      = (string)( $transition['id'] ?? '' );
            $votes[] = array(
                'transition' => $id,
                'votes'      => (int)$this->repository()->countVotes( $instance->id, (string)$instance->stage, $id ),
                'needed'     => $options->votesNeeded( $transition ),
            );
        }

        return $votes;
    }

    // Kernel access: everything below is replaced in tests.

    /** @return array[] version, definition (expWorkflowDefinition) of the published definitions; one identifier when given */
    protected function definitions( $identifier )
    {
        $sql = "SELECT def_version, body FROM expwf_definition WHERE status = 'published'";
        if ( $identifier !== null )
        {
            $sql .= " AND identifier = '" . eZDB::instance()->escapeString( $identifier ) . "'";
        }
        $out = array();
        foreach ( (array)eZDB::instance()->arrayQuery( $sql . ' ORDER BY identifier, def_version' ) as $row )
        {
            try
            {
                $out[] = array( 'version' => (int)$row['def_version'], 'definition' => expWorkflowDefinition::fromJson( $row['body'] ) );
            }
            catch ( InvalidArgumentException $e )
            {
                // A body that is not a definition is left out.
            }
        }

        return $out;
    }

    /** @return int[] the version numbers of the content object */
    protected function versionsOfObject( $objectId )
    {
        $rows = (array)eZDB::instance()->arrayQuery( 'SELECT version FROM ezcontentobject_version WHERE contentobject_id = ' . (int)$objectId );

        return array_map( 'intval', array_column( $rows, 'version' ) );
    }

    /** @return int the content object of the node, 0 when there is none */
    protected function objectIdOfNode( $nodeId )
    {
        $node = eZContentObjectTreeNode::fetch( (int)$nodeId );

        return $node instanceof eZContentObjectTreeNode ? (int)$node->attribute( 'contentobject_id' ) : 0;
    }

    /** @return bool whether the current user may read the object; false when it does not exist */
    protected function canReadObject( $objectId )
    {
        $object = eZContentObject::fetch( (int)$objectId );

        return $object instanceof eZContentObject && $object->canRead();
    }

    /**
     * The engine's user array for the current user: userId, access (policy
     * expworkflow/transition), userRoleIds and the object's facts.
     *
     * @return array
     */
    protected function readerFor( $objectId )
    {
        $user   = $this->currentUser();
        $facts  = array();
        $object = eZContentObject::fetch( (int)$objectId );
        if ( $object instanceof eZContentObject )
        {
            $paths = array();
            foreach ( $object->assignedNodes() as $node )
            {
                $paths[] = $node->attribute( 'path_string' );
            }
            $facts = array( 'class' => $object->attribute( 'class_identifier' ), 'section' => (int)$object->attribute( 'section_id' ),
                            'paths' => $paths, 'language' => (string)$object->attribute( 'initial_language_code' ) );
        }

        return array(
            'userId'      => (int)$user->attribute( 'contentobject_id' ),
            'access'      => (array)$user->hasAccessTo( 'expworkflow', 'transition' ),
            'userRoleIds' => $user->roleIDList(),
            'facts'       => $facts,
        );
    }

    /** @return expWorkflowEngine */
    protected function engine( expWorkflowInstanceRepository $repository )
    {
        return new expWorkflowEngine( $repository, new expWorkflowKernelStageEffects() );
    }

    /** @return expWorkflowInstanceRepository */
    protected function repository()
    {
        return new expWorkflowDbInstanceRepository();
    }

    /** @return expWorkflowDefinition|null the definition version the instance is pinned to */
    protected function definitionOfInstance( expWorkflowInstance $instance )
    {
        $rows = (array)eZDB::instance()->arrayQuery( 'SELECT body FROM expwf_definition WHERE id = ' . (int)$instance->definitionId );
        try
        {
            return $rows ? expWorkflowDefinition::fromJson( $rows[0]['body'] ) : null;
        }
        catch ( InvalidArgumentException $e )
        {
            return null;
        }
    }
}
