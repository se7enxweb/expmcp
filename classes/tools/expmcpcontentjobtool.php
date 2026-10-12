<?php
/**
 * exp_content_job — the background content jobs of the kernel (expContentJob):
 * large subtree moves, copies, removals, hide/reveal, section and state
 * changes that run in batches in a worker instead of in one request.
 *
 * Hybrid, like exp_trash: "list" and "status" are read-only and always
 * available; "cancel" changes a running operation and needs the write gate.
 * The write tools hand their large operations to a job (runOrJob() below)
 * and answer with its id; this tool is how a caller follows it.
 *
 * Where the kernel has no content jobs (an installation without
 * expContentJob), every action says so as data.
 */
class expMcpContentJobTool extends expMcpToolBase
{
    public static function description()
    {
        return 'Background content jobs (large subtree move, copy, remove, hide, reveal, section, state and '
             . 'location changes run in batches by a worker). "list" shows the jobs, newest first, optionally '
             . 'filtered by "state" or to the write account\'s own ("mine"); "status" shows one job by "job_id" '
             . 'with its progress and the last log lines. "cancel" stops a queued, running or failed job; it '
             . 'needs write access and is allowed for the write account\'s own jobs, or with the content/jobs '
             . 'policy. The write tools answer with a job_id when they hand work to a job.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array(
                    'type'        => 'string',
                    'enum'        => array( 'list', 'status', 'cancel' ),
                    'description' => 'Defaults to "list".',
                ),
                'job_id' => array(
                    'type'        => 'string',
                    'description' => 'status/cancel: the job id.',
                ),
                'state' => array(
                    'type'        => 'string',
                    'enum'        => array( 'queued', 'running', 'done', 'failed', 'cancelled' ),
                    'description' => 'list: only jobs in this state.',
                ),
                'mine' => array(
                    'type'        => 'boolean',
                    'description' => 'list: only the jobs of the write account (needs write access).',
                ),
                'log_lines' => array(
                    'type'        => 'integer',
                    'description' => 'status: last log lines to include (default 20, at most 200).',
                ),
                'limit'  => array( 'type' => 'integer', 'description' => 'list: maximum rows.' ),
                'offset' => array( 'type' => 'integer', 'description' => 'list: rows to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $job_id = null, $state = null, $mine = null, $log_lines = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $job_id, $state, $mine, $log_lines, $limit, $offset ) {
            if ( !self::featureAvailable( 'contentjobs' ) )
            {
                return $this->unavailable( 'content jobs (expContentJob)', 'exp_content_job' );
            }

            $action = $action === null ? 'list' : (string)$action;
            try
            {
                switch ( $action )
                {
                    case 'list':
                        return $this->listJobs( $state, (bool)$mine, $limit, $offset );
                    case 'status':
                        return $this->status( $job_id, $log_lines );
                    case 'cancel':
                        $this->assertWritable( 'cancel' );
                        return $this->cancel( $job_id );
                    default:
                        return array( 'error' => "Unknown action '{$action}'.", 'available' => array( 'list', 'status', 'cancel' ) );
                }
            }
            catch ( RuntimeException $e )
            {
                return array( 'error' => $e->getMessage() );
            }
        } );
    }

    private function listJobs( $state, $mine, $limit, $offset )
    {
        $user = null;
        if ( $mine )
        {
            $this->assertWritable( 'list mine' );
            $user = $this->writeGuard->user();
        }
        $jobs = expContentJob::listFor( $user, $state === null || $state === '' ? null : (string)$state );
        usort( $jobs, static function ( $a, $b ) { return $b->created() <=> $a->created(); } );

        $limit  = $this->clampLimit( $limit );
        $offset = max( 0, (int)$offset );
        $rows   = array();
        foreach ( array_slice( $jobs, $offset, $limit ) as $job )
        {
            $rows[] = self::summary( $job );
        }

        return array(
            'synchronous_limit' => (int)expContentJob::setting( 'SynchronousLimit' ),
        ) + $this->page( $rows, count( $jobs ), $offset, $limit );
    }

    private function status( $jobId, $logLines )
    {
        $job = $this->job( $jobId );
        $lines = $logLines === null ? 20 : max( 0, min( 200, (int)$logLines ) );
        $data  = $job->toArray( $lines );
        unset( $data['server'], $data['batches'] );
        $data['worker_alive'] = $job->workerAlive();

        return $data;
    }

    private function cancel( $jobId )
    {
        $job = $this->job( $jobId );
        if ( $job->userID() !== $this->writeGuard->userId() )
        {
            // Someone else's job: only with the policy the job pages ask for.
            $this->writeGuard->assertPolicy( 'content', 'jobs' );
        }
        if ( !$job->canCancel() )
        {
            return array( 'error' => "Job {$job->id()} is {$job->state()} and cannot be cancelled.", 'job' => self::summary( $job ) );
        }
        $done = $job->cancel();
        $job  = expContentJob::fetch( $job->id() ) ?: $job;
        $this->writeGuard->audit( 'job.cancel', array( 'job_id' => $job->id(), 'type' => $job->type(), 'state' => $job->state() ) );

        return array(
            'action'    => 'cancel',
            'performed' => (bool)$done,
            'job'       => self::summary( $job ),
            'note'      => $job->state() === expContentJob::STATE_CANCELLED
                ? 'Cancelled.'
                : 'Cancel requested: the worker stops after its current batch.',
        );
    }

    private function job( $jobId )
    {
        if ( $jobId === null || $jobId === '' )
        {
            throw new RuntimeException( 'Give "job_id".' );
        }
        if ( !preg_match( '/^[A-Za-z0-9_-]{1,64}$/', (string)$jobId ) )
        {
            throw new RuntimeException( 'Not a job id.' );
        }
        $job = expContentJob::fetch( (string)$jobId );
        if ( !$job instanceof expContentJob )
        {
            throw new RuntimeException( "There is no job '{$jobId}'." );
        }

        return $job;
    }

    public static function summary( expContentJob $job )
    {
        return array(
            'job_id'      => $job->id(),
            'type'        => $job->type(),
            'state'       => $job->state(),
            'description' => $job->description(),
            'user_id'     => $job->userID(),
            'progress'    => $job->progress(),
            'created'     => $job->created() ? gmdate( 'c', $job->created() ) : null,
            'finished'    => $job->finished() ? gmdate( 'c', $job->finished() ) : null,
            'error'       => $job->error(),
            'can_cancel'  => $job->canCancel(),
        );
    }

    /**
     * The hand-off the write tools share: runs $now in the request when the
     * operation is small, or creates a content job for it as $user when it
     * reaches content.ini [ContentJobSettings] SynchronousLimit nodes (or the
     * caller asked for mode "job"). Without the kernel's content jobs the
     * work always runs now.
     *
     * @param string  $type   a job type: move, copy, remove, hide, reveal, section, state, addlocation, removelocation
     * @param array   $params the job's parameters
     * @param string|null $mode auto (default), now or job
     * @param Closure $now    does the work in the request and returns the answer
     * @return array  the answer of $now with mode "now", or {mode: job, job_id, state, ...}
     */
    public static function runOrJob( $type, array $params, $mode, eZUser $user, Closure $now )
    {
        $mode = in_array( $mode, array( 'auto', 'now', 'job' ), true ) ? $mode : 'auto';
        if ( !class_exists( 'expContentJob' ) || !isset( expContentJob::types()[$type] ) )
        {
            if ( $mode === 'job' )
            {
                throw new RuntimeException( "Content jobs of type '{$type}' are not available here; use mode \"now\"." );
            }
            return array( 'mode' => 'now' ) + $now();
        }

        $params['mode'] = $mode;
        try
        {
            if ( expContentJob::shouldRunAsJob( $type, $params ) )
            {
                $job     = expContentJob::create( $type, $params, $user );
                $spawned = $job->spawn();

                return array(
                    'mode'      => 'job',
                    'job_id'    => $job->id(),
                    'type'      => $type,
                    'state'     => $job->state(),
                    'nodes'     => (int)( $job->progress()['total'] ?? 0 ),
                    'spawned'   => (bool)$spawned,
                    'performed' => true,
                    'note'      => 'Running in the background; follow it with exp_content_job action "status".',
                );
            }
            expContentJob::checkNow( $type, $params );
        }
        catch ( expContentJobException $e )
        {
            throw new RuntimeException( $e->getMessage() );
        }
        if ( class_exists( 'expContentJobLock' ) )
        {
            $ids = array();
            foreach ( array( 'node_id', 'new_parent_node_id', 'source_node_id', 'destination_node_id', 'target_node_id' ) as $key )
            {
                if ( isset( $params[$key] ) )
                {
                    $ids[] = (int)$params[$key];
                }
            }
            foreach ( (array)( $params['node_ids'] ?? array() ) as $id )
            {
                $ids[] = (int)$id;
            }
            $holder = $ids ? expContentJobLock::checkNodes( $ids ) : null;
            if ( $holder )
            {
                throw new RuntimeException( 'The subtree is being changed by background job ' . $holder->id() . '; try again when it is done.' );
            }
        }

        return array( 'mode' => 'now' ) + $now();
    }

    /**
     * Nodes in a subtree, the node itself included.
     */
    public static function subtreeSize( eZContentObjectTreeNode $node )
    {
        return 1 + (int)$node->subTreeCount( array( 'IgnoreVisibility' => true, 'Limitation' => array() ) );
    }
}
