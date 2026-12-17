<?php
/**
 * exp_workflow_instance_write -- fires or votes on a transition of a
 * workflow instance of the extension expworkflow.
 *
 * Needs the write gate. Read the instance first with exp_workflow_instance
 * (status, transitions). Order: write gate, the write user's policy
 * expworkflow/transition, read access to the content, the stage and modified
 * value the caller read, then the engine, which decides permission
 * limitations, comment, quorum and veto. The engine gets the user the server
 * writes as, never a user named by the caller.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
class expMcpWorkflowInstanceWriteTool extends expMcpToolBase
{
    const ACTIONS = array( 'transition' );

    public static function description()
    {
        return 'Fires or votes on a transition of a workflow instance (extension expworkflow). WRITES TO THE CMS. '
             . 'Action "transition": "instance" (uuid), "transition" (id), "stage" (the stage the caller saw), '
             . '"seen_modified" (the instance\'s modified value the caller saw) and optional "comment". The answer is '
             . '"fired" with the new stage, or "voted" with the votes and the number needed. Read the instance with '
             . 'exp_workflow_instance first. Needs the write gate.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'        => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Operation to perform.' ),
                'instance'      => array( 'type' => 'string', 'description' => 'The instance (uuid).' ),
                'transition'    => array( 'type' => 'string', 'description' => 'The transition id.' ),
                'stage'         => array( 'type' => 'string', 'description' => 'The stage the instance is in, as read.' ),
                'seen_modified' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'The modified value of the instance, as read.' ),
                'comment'       => array( 'type' => 'string', 'maxLength' => self::COMMENT_MAX, 'description' => 'Comment; required by some transitions.' ),
            ),
            'required'             => array( 'action', 'instance', 'transition', 'stage', 'seen_modified' ),
            'additionalProperties' => false,
        );
    }

    const COMMENT_MAX = 2000;

    const NOT_LOOKED_AT = 'Only the workflow instances of this siteaccess were read; other siteaccesses and their databases were not looked at.';

    /** The refusal of an unknown instance and of one whose content the write user may not read: the same. */
    const NOT_FOUND = 'The workflow instance was not found, or the acting account may not read its content.';

    /** The refusal of a reason the table below does not know. */
    const REFUSED = 'The workflow engine refused the transition.';

    /** The engine's refusal reasons as sentences; the reason itself is the answer's code. */
    const REASONS = array(
        'permission'           => 'The acting account may not fire this transition here: its expworkflow/transition policy or the chosen reviewers exclude it.',
        'comment_required'     => 'This transition needs a comment.',
        'outdated'             => 'The instance changed since it was read; read the status again.',
        'stale'                => 'Another change moved the instance first; read the status again.',
        'wrong_stage'          => 'The transition does not leave the stage the instance is in; read the status again.',
        'not_running'          => 'The instance has ended; no transition can be fired on it.',
        'unknown_transition'   => 'The workflow has no such transition, or it leads to no stage.',
        'source'               => 'This transition is not fired by a person.',
        'already_voted'        => 'The acting account has already voted for this transition.',
        'queue_unavailable'    => 'The vote could not be recorded because the queue is unavailable; try again later.',
        'reviewers_too_few'    => 'Too few reviewers were chosen.',
        'reviewers_too_many'   => 'Too many reviewers were chosen.',
        'reviewer_not_allowed' => 'A chosen reviewer is not allowed for this stage.',
        'changed'              => 'Another change moved the instance first; read the status again.',
    );

    public function run( $action, $instance = null, $transition = null, $stage = null, $seen_modified = null, $comment = null )
    {
        return $this->guard( function () use ( $action, $instance, $transition, $stage, $seen_modified, $comment ) {
            try
            {
                $answer = $this->transitionAnswer( $action, $instance, $transition, $stage, $seen_modified, $comment );
            }
            catch ( RuntimeException $e )
            {
                $answer = array( 'action' => (string)$action, 'performed' => false, 'error' => $e->getMessage() );
            }

            // Every answer, refusals included, names the siteaccess it was made for.
            return array( 'siteaccess' => $this->siteAccess, 'not_looked_at' => self::NOT_LOOKED_AT ) + $answer;
        } );
    }

    private function transitionAnswer( $action, $uuid, $transitionId, $stage, $seenModified, $comment )
    {
        $this->assertWritable( (string)$action );
        if ( !in_array( $action, self::ACTIONS, true ) )
        {
            return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
        }

        $seen    = is_int( $seenModified ) || ( is_string( $seenModified ) && ctype_digit( $seenModified ) ) ? (int)$seenModified : 0;
        $missing = array();
        foreach ( array( 'instance' => $uuid, 'transition' => $transitionId, 'stage' => $stage ) as $name => $value )
        {
            if ( !is_scalar( $value ) || trim( (string)$value ) === '' )
            {
                $missing[] = $name;
            }
        }
        if ( $seen < 1 )
        {
            $missing[] = 'seen_modified';
        }
        if ( $missing !== array() )
        {
            return $this->refusal( 'invalid', 'Missing or invalid: ' . implode( ', ', $missing )
                . '. Give the instance, transition, stage and modified value (a positive integer) as read with exp_workflow_instance.' );
        }
        if ( is_scalar( $comment ) && mb_strlen( (string)$comment ) > self::COMMENT_MAX )
        {
            return $this->refusal( 'invalid', 'The comment is longer than ' . self::COMMENT_MAX . ' characters.' );
        }

        // Guard messages name the login; answer with fixed sentences instead.
        try
        {
            $this->writeGuard->activate();
        }
        catch ( RuntimeException $e )
        {
            return $this->refusal( 'write_account', 'The write account is missing or disabled.' );
        }
        try
        {
            $this->writeGuard->assertPolicy( 'expworkflow', 'transition' );
        }
        catch ( RuntimeException $e )
        {
            return $this->refusal( 'no_policy', 'The acting account has no expworkflow/transition policy.' );
        }

        // One path for "unknown" and "not readable": the same steps run for both.
        $repository = $this->repository();
        $instance   = $repository->loadByUuid( (string)$uuid );
        $readable   = $this->canReadObject( $instance instanceof expWorkflowInstance ? (int)$instance->objectId : 0 );
        $definition = $instance instanceof expWorkflowInstance && $readable ? $this->definitionOfInstance( $instance ) : null;
        if ( !$definition instanceof expWorkflowDefinition )
        {
            return $this->refusal( 'not_found', self::NOT_FOUND );
        }

        // The engine only compares the vote reset time; the stage and modified the caller read are compared here.
        if ( (string)$stage !== (string)$instance->stage || $seen !== (int)$instance->modified )
        {
            return $this->refusal( 'outdated', self::REASONS['outdated'] );
        }

        $user   = $this->writeUser();
        $result = $this->engine( $repository )->fire( $instance, $definition, (string)$transitionId, 'person', array(
            'userId'       => (int)$user->attribute( 'contentobject_id' ),
            'access'       => (array)$user->hasAccessTo( 'expworkflow', 'transition' ),
            'userRoleIds'  => (array)$user->roleIDList(),
            'facts'        => $this->objectFacts( (int)$instance->objectId ),
            'comment'      => is_scalar( $comment ) ? (string)$comment : '',
            'seenModified' => $seen,
        ) );

        // The audit names what was fired and how it ended, never the comment.
        $audit = array( 'instance' => (string)$instance->uuid, 'transition' => (string)$transitionId, 'stage' => (string)$stage,
                        'outcome' => $result->ok ? (string)$result->outcome : 'refused' );
        if ( !$result->ok )
        {
            $audit['reason'] = (string)$result->reason;
        }
        $this->writeGuard->audit( 'workflow.transition', $audit );

        if ( !$result->ok )
        {
            return $this->refusal( (string)$result->reason, self::REASONS[(string)$result->reason] ?? self::REFUSED );
        }

        $after  = $result->instance;
        $answer = array(
            'action'     => 'transition',
            'performed'  => true,
            'outcome'    => (string)$result->outcome,
            'instance'   => (string)$after->uuid,
            'transition' => (string)$transitionId,
            'stage'      => (string)$after->stage,
            'modified'   => (int)$after->modified,
        );
        if ( $result->outcome === 'voted' )
        {
            $answer['votes']  = (int)$result->votes;
            $answer['needed'] = (int)$result->needed;
        }
        else
        {
            // A fired transition may change the content's state, visibility or published version.
            $this->writeGuard->invalidate( array( (int)$instance->objectId ) );
        }

        return $answer;
    }

    private function refusal( $code, $sentence )
    {
        return array( 'action' => 'transition', 'performed' => false, 'code' => (string)$code, 'error' => (string)$sentence );
    }

    // Kernel access: everything below is replaced in tests.

    /**
     * The user the server writes as, after activation: the token's user over
     * HTTP, else the write account. Never a user named by the caller.
     *
     * @return eZUser
     */
    protected function writeUser()
    {
        return $this->writeGuard->user();
    }

    /** @return bool whether the current (write) user may read the object; false when it does not exist */
    protected function canReadObject( $objectId )
    {
        // No short-cut for 0: an unknown instance costs the same fetch as an unreadable one.
        $object = eZContentObject::fetch( (int)$objectId );

        return $object instanceof eZContentObject && $object->canRead();
    }

    /** @return array class, section, paths and language of the object: what the policy limitations are checked against */
    protected function objectFacts( $objectId )
    {
        $object = eZContentObject::fetch( (int)$objectId );
        if ( !$object instanceof eZContentObject )
        {
            return array();
        }
        $paths = array();
        foreach ( $object->assignedNodes() as $node )
        {
            $paths[] = $node->attribute( 'path_string' );
        }

        return array( 'class' => $object->attribute( 'class_identifier' ), 'section' => (int)$object->attribute( 'section_id' ),
                      'paths' => $paths, 'language' => (string)$object->attribute( 'initial_language_code' ) );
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
