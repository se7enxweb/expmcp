<?php
/**
 * exp_cronjob — the cronjob parts of cronjob.ini, their scripts resolved to
 * files (kernel and extension cronjob directories), whether a launched part
 * is running, and content jobs that wait too long.
 *
 * Read-only. Nothing is launched, no crontab is read (that needs exec), and
 * the launch history of the admin console is not touched (reading it
 * rewrites it).
 */
class expMcpCronjobTool extends expMcpToolBase
{
    const ACTIONS = array( 'parts', 'part', 'status' );

    public static function description()
    {
        return 'Cronjob parts as cronjob.ini defines them. "parts" lists every part (the global scripts as part '
             . '"global") with its scripts and how many are missing; "part" one part with each script resolved to '
             . 'its file (part); "status" whether a part launched from the administration is running, when the '
             . 'cronjob logs were last written, and content jobs that are queued or stale. Read-only; runs nothing.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Default "parts".' ),
                'part'   => array( 'type' => 'string', 'description' => 'part: the part name, e.g. frequent, or global.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $part = null )
    {
        return $this->guard( function () use ( $action, $part ) {
            switch ( $action ?? 'parts' )
            {
                case 'parts':
                    $parts = $this->parts();
                    $out   = array();
                    foreach ( $parts as $p )
                    {
                        $out[] = array( 'name' => $p['name'], 'group' => $p['group'], 'scripts' => count( $p['scripts'] ),
                                        'missing' => $p['missing'], 'forbidden_in_console' => $p['forbidden'] );
                    }
                    return array( 'total' => count( $out ), 'parts' => $out );
                case 'part':
                    if ( $part === null || $part === '' )
                    {
                        return array( 'error' => '"part" needs part.', 'hint' => 'action "parts" lists them.' );
                    }
                    foreach ( $this->parts() as $p )
                    {
                        if ( $p['name'] === $part )
                        {
                            return $p;
                        }
                    }
                    return array( 'error' => "There is no cronjob part '{$part}'.",
                                  'available' => array_column( $this->parts(), 'name' ) );
                case 'status':
                    return $this->status();
                default:
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
            }
        } );
    }

    /**
     * The parts with their scripts resolved, as the cronjobs console of the
     * administration reads them (expCronjobRunner::parts()), or the same
     * from cronjob.ini where that class is missing.
     */
    private function parts()
    {
        if ( class_exists( 'expCronjobRunner' ) )
        {
            $parts = expCronjobRunner::parts();
        }
        else
        {
            $ini   = eZINI::instance( 'cronjob.ini' );
            $dirs  = array_merge( (array)$ini->variable( 'CronjobSettings', 'ScriptDirectories' ),
                                  eZExtension::expandedPathList( (array)$ini->variable( 'CronjobSettings', 'ExtensionDirectories' ), 'cronjobs' ) );
            $groups = array( 'global' => 'CronjobSettings' );
            foreach ( array_keys( $ini->groups() ) as $group )
            {
                if ( preg_match( '/^CronjobPart-(.+)$/i', $group, $m ) )
                {
                    $groups[$m[1]] = $group;
                }
            }
            $parts = array();
            foreach ( $groups as $name => $group )
            {
                if ( !$ini->hasVariable( $group, 'Scripts' ) )
                {
                    continue;
                }
                $scripts = array();
                $missing = 0;
                foreach ( (array)$ini->variable( $group, 'Scripts' ) as $script )
                {
                    $path = false;
                    foreach ( $dirs as $dir )
                    {
                        if ( file_exists( $dir . '/' . $script ) )
                        {
                            $path = $dir . '/' . $script;
                            break;
                        }
                    }
                    $missing += $path === false ? 1 : 0;
                    $scripts[] = array( 'name' => $script, 'path' => $path );
                }
                $parts[] = array( 'name' => $name, 'group' => $group, 'forbidden' => false, 'scripts' => $scripts, 'missing' => $missing );
            }
        }

        $out = array();
        foreach ( $parts as $p )
        {
            $scripts = array();
            foreach ( $p['scripts'] as $s )
            {
                $scripts[] = array(
                    'name'      => (string)$s['name'],
                    'file'      => $s['path'] === false ? null : $this->relativePath( $s['path'] ),
                    'extension' => ( $s['path'] !== false && preg_match( '#(^|/)extension/([^/]+)/#', (string)$s['path'], $m ) ) ? $m[2] : null,
                );
            }
            $out[] = array(
                'name'      => (string)$p['name'],
                'group'     => (string)$p['group'],
                'forbidden' => (bool)$p['forbidden'],
                'scripts'   => $scripts,
                'missing'   => (int)$p['missing'],
            );
        }

        return $out;
    }

    private function status()
    {
        $out = array(
            'launched'      => null,
            'logs'          => array(),
            'content_jobs'  => null,
            'max_script_execution_time' => (int)eZINI::instance( 'cronjob.ini' )->variable( 'CronjobSettings', 'MaxScriptExecutionTime' ),
        );

        if ( class_exists( 'expCronjobRunner' ) )
        {
            $state = expCronjobRunner::status();
            $out['launched'] = array(
                'running'    => (bool)$state['running'],
                'part'       => (string)$state['part'],
                'siteaccess' => (string)$state['siteaccess'],
                'started'    => (int)$state['started'],
                'elapsed'    => (int)$state['elapsed'],
            );
            foreach ( array( 'output' => expCronjobRunner::logFile(), 'error' => expCronjobRunner::errorFile() ) as $kind => $file )
            {
                $out['logs'][] = array(
                    'kind'     => $kind,
                    'file'     => $this->relativePath( $file ),
                    'exists'   => is_file( $file ),
                    'modified' => is_file( $file ) ? (int)filemtime( $file ) : null,
                    'bytes'    => is_file( $file ) ? (int)filesize( $file ) : null,
                );
            }
        }

        $logDir = eZSys::varDirectory() . '/log';
        foreach ( array( 'cronjob.log', 'cronjobs.log' ) as $name )
        {
            $file = $logDir . '/' . $name;
            if ( is_file( $file ) )
            {
                $out['logs'][] = array( 'kind' => 'log', 'file' => $this->relativePath( $file ), 'exists' => true,
                                        'modified' => (int)filemtime( $file ), 'bytes' => (int)filesize( $file ) );
            }
        }

        if ( self::featureAvailable( 'contentjobs' ) )
        {
            $jobs   = array();
            $stale  = 0;
            $active = 0;
            foreach ( (array)expContentJob::listFor( null, array( expContentJob::STATE_QUEUED, expContentJob::STATE_RUNNING ) ) as $job )
            {
                if ( !$job instanceof expContentJob )
                {
                    continue;
                }
                $active++;
                $isStale = $job->isStale();
                $stale  += $isStale ? 1 : 0;
                if ( count( $jobs ) < 25 )
                {
                    $jobs[] = array( 'id' => $job->id(), 'type' => $job->type(), 'state' => $job->state(),
                                     'created' => $job->created(), 'heartbeat' => $job->heartbeat(), 'stale' => $isStale );
                }
            }
            $out['content_jobs'] = array( 'active' => $active, 'stale' => $stale, 'jobs' => $jobs,
                                          'hint' => 'The cronjob part contentjobs resumes a stale job.' );
        }

        return $out;
    }
}
