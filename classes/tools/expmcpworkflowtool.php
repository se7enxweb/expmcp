<?php
/**
 * exp_workflow — why a publish is stuck: workflows, their events and
 * triggers, running and waiting workflow processes, pending actions (the
 * delayed indexing queue), collaboration items (approvals) and the
 * asynchronous publishing queue.
 *
 * Read-only. Process rows report user and initiator ids only; parameters
 * and mementos (serialized request state) are never returned.
 */
class expMcpWorkflowTool extends expMcpToolBase
{
    const ACTIONS = array( 'workflows', 'workflow', 'triggers', 'processes', 'pending_actions', 'collaboration', 'publishing_queue' );

    public static function description()
    {
        return 'Workflows and what waits on them. "workflows" lists the workflows; "workflow" one with its events '
             . '(workflow_id); "triggers" which module/function runs which workflow before or after; "processes" the '
             . 'workflow processes that are running, deferred to cron or waiting (status filter); "pending_actions" '
             . 'the delayed actions such as index_object (action filter); "collaboration" the collaboration items '
             . '(approvals); "publishing_queue" the asynchronous publishing queue. Answers the question why a '
             . 'publish is stuck. Read-only; user ids only.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'      => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'What to list. Default "workflows".' ),
                'workflow_id' => array( 'type' => 'integer', 'description' => 'workflow: the workflow; processes: only its processes.' ),
                'status'      => array( 'type' => 'integer', 'description' => 'processes: workflow status (1 busy, 2 done, 3 failed, 4 deferred to cron, 5 cancelled, 9 waiting for parent); publishing_queue: 1 working, 2 finished, 3 pending, 4 deferred.' ),
                'pending'     => array( 'type' => 'string', 'description' => 'pending_actions: the action name, default index_object.' ),
                'limit'       => array( 'type' => 'integer', 'description' => 'Rows per page.' ),
                'offset'      => array( 'type' => 'integer', 'description' => 'Rows to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $workflow_id = null, $status = null, $pending = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $workflow_id, $status, $pending, $limit, $offset ) {
            $limit  = $this->clampLimit( $limit );
            $offset = max( 0, (int)$offset );

            switch ( $action ?? 'workflows' )
            {
                case 'workflows':
                    return $this->workflows( $limit, $offset );
                case 'workflow':
                    return $this->workflow( $workflow_id );
                case 'triggers':
                    return $this->triggers();
                case 'processes':
                    return $this->processes( $workflow_id, $status, $limit, $offset );
                case 'pending_actions':
                    return $this->pendingActions( $pending !== null && $pending !== '' ? (string)$pending : 'index_object', $limit, $offset );
                case 'collaboration':
                    return $this->collaboration( $status, $limit, $offset );
                case 'publishing_queue':
                    return $this->publishingQueue( $status, $limit, $offset );
                default:
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
            }
        } );
    }

    private static function statusName( $status )
    {
        $names = array(
            0 => 'none', 1 => 'busy', 2 => 'done', 3 => 'failed', 4 => 'deferred_to_cron', 5 => 'cancelled',
            6 => 'fetch_template', 7 => 'redirect', 8 => 'reset', 9 => 'waiting_parent', 10 => 'fetch_template_repeat',
        );

        return $names[(int)$status] ?? 'unknown';
    }

    private function workflows( $limit, $offset )
    {
        $def   = eZWorkflow::definition();
        $total = (int)eZPersistentObject::count( $def, array( 'version' => 0 ) );
        $rows  = (array)eZPersistentObject::fetchObjectList( $def, null, array( 'version' => 0 ), array( 'id' => 'asc' ),
                                                             array( 'offset' => $offset, 'length' => $limit ), false );
        $out = array();
        foreach ( $rows as $row )
        {
            $out[] = array(
                'id'         => (int)$row['id'],
                'name'       => (string)$row['name'],
                'enabled'    => (bool)$row['is_enabled'],
                'type'       => (string)$row['workflow_type_string'],
                'events'     => count( (array)eZWorkflow::fetchEventsByWorkflowID( (int)$row['id'], false ) ),
                'modified'   => (int)$row['modified'],
            );
        }

        return $this->page( $out, $total, $offset, $limit );
    }

    private function workflow( $workflowId )
    {
        if ( $workflowId === null )
        {
            return array( 'error' => '"workflow" needs workflow_id.', 'hint' => 'action "workflows" lists them.' );
        }
        $workflow = eZWorkflow::fetch( (int)$workflowId );
        if ( !$workflow instanceof eZWorkflow )
        {
            return array( 'error' => "Workflow {$workflowId} does not exist." );
        }

        $events = array();
        foreach ( (array)eZWorkflow::fetchEventsByWorkflowID( (int)$workflowId ) as $event )
        {
            $events[] = array(
                'id'          => (int)$event->attribute( 'id' ),
                'placement'   => (int)$event->attribute( 'placement' ),
                'type'        => (string)$event->attribute( 'workflow_type_string' ),
                'description' => (string)$event->attribute( 'description' ),
            );
        }
        $triggers = array();
        foreach ( (array)eZTrigger::fetchList( array( 'workflow_id' => (int)$workflowId ) ) as $trigger )
        {
            $triggers[] = $this->exportTrigger( $trigger );
        }

        return array(
            'id'       => (int)$workflow->attribute( 'id' ),
            'name'     => (string)$workflow->attribute( 'name' ),
            'enabled'  => (bool)$workflow->attribute( 'is_enabled' ),
            'events'   => $events,
            'triggers' => $triggers,
        );
    }

    private function exportTrigger( eZTrigger $trigger )
    {
        return array(
            'id'           => (int)$trigger->attribute( 'id' ),
            'module'       => (string)$trigger->attribute( 'module_name' ),
            'function'     => (string)$trigger->attribute( 'function_name' ),
            'connect_type' => (string)$trigger->attribute( 'connect_type' ) === 'b' ? 'before' : 'after',
            'workflow_id'  => (int)$trigger->attribute( 'workflow_id' ),
            'name'         => (string)$trigger->attribute( 'name' ),
        );
    }

    private function triggers()
    {
        $out = array();
        foreach ( (array)eZTrigger::fetchList() as $trigger )
        {
            $out[] = $this->exportTrigger( $trigger );
        }

        return array( 'total' => count( $out ), 'triggers' => $out );
    }

    private function processes( $workflowId, $status, $limit, $offset )
    {
        $def   = eZWorkflowProcess::definition();
        $conds = array();
        if ( $workflowId !== null )
        {
            $conds['workflow_id'] = (int)$workflowId;
        }
        if ( $status !== null )
        {
            $conds['status'] = (int)$status;
        }
        $conds = $conds ?: null;
        $total = (int)eZPersistentObject::count( $def, $conds );
        $rows  = (array)eZPersistentObject::fetchObjectList( $def, null, $conds, array( 'modified' => 'desc' ),
                                                             array( 'offset' => $offset, 'length' => $limit ), false );
        $out = array();
        foreach ( $rows as $row )
        {
            $out[] = array(
                'id'              => (int)$row['id'],
                'workflow_id'     => (int)$row['workflow_id'],
                'user_id'         => (int)$row['user_id'],
                'content_id'      => (int)$row['content_id'],
                'content_version' => (int)$row['content_version'],
                'node_id'         => (int)$row['node_id'],
                'event_id'        => (int)$row['event_id'],
                'event_position'  => (int)$row['event_position'],
                'status'          => (int)$row['status'],
                'status_name'     => self::statusName( $row['status'] ),
                'activation_date' => (int)$row['activation_date'],
                'created'         => (int)$row['created'],
                'modified'        => (int)$row['modified'],
            );
        }

        // Counted per status through the persistent object layer, so the
        // answer is the same on every database engine.
        $byStatus = array();
        foreach ( array( 1, 2, 3, 4, 5, 9 ) as $code )
        {
            $c = array( 'status' => $code ) + ( $workflowId !== null ? array( 'workflow_id' => (int)$workflowId ) : array() );
            $n = (int)eZPersistentObject::count( $def, $c );
            if ( $n > 0 )
            {
                $byStatus[self::statusName( $code )] = $n;
            }
        }

        return array( 'by_status' => $byStatus ) + $this->page( $out, $total, $offset, $limit );
    }

    private function pendingActions( $pending, $limit, $offset )
    {
        $def   = eZPendingActions::definition();
        $conds = array( 'action' => $pending );
        $total = (int)eZPersistentObject::count( $def, $conds );
        $rows  = (array)eZPersistentObject::fetchObjectList( $def, null, $conds, array( 'created' => 'asc' ),
                                                             array( 'offset' => $offset, 'length' => $limit ), false );
        $out = array();
        foreach ( $rows as $row )
        {
            $out[] = array(
                'id'      => (int)$row['id'],
                'action'  => (string)$row['action'],
                'created' => (int)$row['created'],
                'param'   => $this->truncate( (string)$row['param'], 200 ),
            );
        }

        return array( 'action' => $pending ) + $this->page( $out, $total, $offset, $limit );
    }

    private function collaboration( $status, $limit, $offset )
    {
        $def   = eZCollaborationItem::definition();
        $conds = $status !== null ? array( 'status' => (int)$status ) : null;
        $total = (int)eZPersistentObject::count( $def, $conds );
        $rows  = (array)eZPersistentObject::fetchObjectList( $def, null, $conds, array( 'modified' => 'desc' ),
                                                             array( 'offset' => $offset, 'length' => $limit ), false );
        $out = array();
        foreach ( $rows as $row )
        {
            $out[] = array(
                'id'         => (int)$row['id'],
                'type'       => (string)$row['type_identifier'],
                'creator_id' => (int)$row['creator_id'],
                'status'     => (int)$row['status'],
                'status_name'=> array( 1 => 'active', 2 => 'inactive', 3 => 'archived' )[(int)$row['status']] ?? 'unknown',
                // ezapprove keeps the object id in data_int1, the version in data_int2
                'data_int1'  => (int)$row['data_int1'],
                'data_int2'  => (int)$row['data_int2'],
                'data_int3'  => (int)$row['data_int3'],
                'created'    => (int)$row['created'],
                'modified'   => (int)$row['modified'],
            );
        }

        return $this->page( $out, $total, $offset, $limit );
    }

    private function publishingQueue( $status, $limit, $offset )
    {
        if ( !class_exists( 'ezpContentPublishingProcess' ) )
        {
            return $this->unavailable( 'the asynchronous publishing queue', 'The publishing queue' );
        }
        $def   = ezpContentPublishingProcess::definition();
        $conds = $status !== null ? array( 'status' => (int)$status ) : null;
        $total = (int)eZPersistentObject::count( $def, $conds );
        $rows  = (array)eZPersistentObject::fetchObjectList( $def, null, $conds, array( 'created' => 'desc' ),
                                                             array( 'offset' => $offset, 'length' => $limit ), false );
        $names = array( 1 => 'working', 2 => 'finished', 3 => 'pending', 4 => 'deferred', 5 => 'unknown' );
        $out   = array();
        foreach ( $rows as $row )
        {
            $out[] = array(
                'version_id'  => (int)$row['ezcontentobject_version_id'],
                'status'      => (int)$row['status'],
                'status_name' => $names[(int)$row['status']] ?? 'unknown',
                'pid'         => (int)$row['pid'],
                'created'     => (int)$row['created'],
                'started'     => (int)$row['started'],
                'finished'    => (int)$row['finished'],
            );
        }
        $enabled = eZINI::instance( 'content.ini' )->hasVariable( 'PublishingSettings', 'AsynchronousPublishing' )
            && eZINI::instance( 'content.ini' )->variable( 'PublishingSettings', 'AsynchronousPublishing' ) === 'enabled';

        return array( 'asynchronous_publishing' => $enabled ) + $this->page( $out, $total, $offset, $limit );
    }
}
