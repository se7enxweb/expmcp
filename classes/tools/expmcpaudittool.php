<?php
/**
 * exp_audit — the kernel's audit trail (expAudit): recent events, one event,
 * counts and the state of the hash chains.
 *
 * Runs as [Services] ServiceUserLogin: the audit trail answers by the
 * audit/read policy (and its Channel limitation) of the current user, so
 * the anonymous user sees nothing. Personal data is redacted while
 * [Privacy] RedactPersonalData is on (default): logins, the actor, IP
 * addresses, user agents, e-mail addresses and the names of user objects.
 * The audit trail records the read itself as access.audit.* where reads are
 * audited, exactly as the console does.
 */
class expMcpAuditTool extends expMcpToolBase
{
    const ACTIONS = array( 'recent', 'event', 'count', 'chain_status' );

    /** Keys of an audit event that carry personal data. */
    /** Object types whose names are kept in a redacted event. */
    const NAMED_TYPES = array( 'node', 'object', 'class', 'section', 'state', 'role', 'policy', 'workflow', 'cache', 'setting',
                               'ini', 'file', 'job', 'trash', 'version', 'url', 'urlalias', 'translation', 'language', 'tag',
                               'extension', 'package', 'cronjob', 'token', 'module', 'view', 'channel', 'vat', 'currency' );

    const AUDIT_PERSONAL_KEYS = array( 'login', 'actor', 'actor_login', 'user_login', 'ip', 'login_url', 'user_agent', 'useragent', 'email' );

    public static function description()
    {
        return 'The audit trail. "recent" lists events, newest first, filtered by channel, name (taxonomy name or '
             . 'pattern, e.g. content.node.*), user_id, object (type:id), result, severity, from/to (dates) and q; '
             . '"event" one event (id); "count" how many events match; "chain_status" the stored state of the '
             . 'tamper-evident hash chains. Runs as [Services] ServiceUserLogin, which needs the audit/read policy. '
             . 'Logins, IP addresses and user agents are redacted unless [Privacy] RedactPersonalData=false.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'   => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Default "recent".' ),
                'id'       => array( 'type' => 'string', 'description' => 'event: the event id (a ULID).' ),
                'channel'  => array( 'type' => 'string', 'description' => 'content, access, system, commerce, read.' ),
                'name'     => array( 'type' => 'string', 'description' => 'Taxonomy name or pattern, e.g. content.node.* .' ),
                'user_id'  => array( 'type' => 'integer', 'description' => 'Only events of this user id.' ),
                'object'   => array( 'type' => 'string', 'description' => 'Only events about this object, type:id (node:2).' ),
                'result'   => array( 'type' => 'string', 'description' => 'success, failure, denied, ...' ),
                'severity' => array( 'type' => 'string', 'description' => 'Minimum severity (info, notice, warning, ...).' ),
                'from'     => array( 'type' => 'string', 'description' => 'From this date/time.' ),
                'to'       => array( 'type' => 'string', 'description' => 'Up to this date/time.' ),
                'q'        => array( 'type' => 'string', 'description' => 'Free text.' ),
                'limit'    => array( 'type' => 'integer', 'maximum' => 100, 'description' => 'Events per page (at most 100).' ),
                'offset'   => array( 'type' => 'integer', 'description' => 'Events to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $id = null, $channel = null, $name = null, $user_id = null, $object = null, $result = null,
                         $severity = null, $from = null, $to = null, $q = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $id, $channel, $name, $user_id, $object, $result, $severity, $from, $to, $q, $limit, $offset ) {
            if ( !class_exists( 'expAuditFunctionCollection' ) || !self::featureAvailable( 'audit' ) )
            {
                return $this->unavailable( 'the audit trail (expAudit)', 'The audit trail' );
            }
            $action = $action ?? 'recent';
            if ( !in_array( $action, self::ACTIONS, true ) )
            {
                return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
            }

            return $this->asServiceUser( function ( eZUser $user ) use ( $action, $id, $channel, $name, $user_id, $object, $result, $severity, $from, $to, $q, $limit, $offset ) {
                if ( class_exists( 'expAuditConsole' ) && !expAuditConsole::canRead( $user ) )
                {
                    return array(
                        'error' => sprintf( "The account '%s' has no audit/read policy, so the audit trail shows it nothing.", (string)$user->attribute( 'login' ) ),
                        'hint'  => 'Set [Services] ServiceUserLogin to an account that may read the audit trail.',
                    );
                }

                $f = array(
                    'channel'  => $channel ?? false, 'name' => $name ?? false, 'user' => $user_id ?? false, 'login' => false,
                    'object'   => $object ?? false, 'target' => false, 'result' => $result ?? false, 'severity' => $severity ?? false,
                    'request'  => false, 'job' => false, 'run' => false, 'from' => $from ?? false, 'to' => $to ?? false, 'q' => $q ?? false,
                );

                switch ( $action )
                {
                    case 'recent':
                        $limit  = $this->clampLimitTo( $limit, 100 );
                        $offset = max( 0, (int)$offset );
                        $rows   = (array)( expAuditFunctionCollection::fetchEvents( ...array_values( $f + array( 'offset' => $offset, 'limit' => $limit ) ) )['result'] ?? array() );
                        $total  = (int)( expAuditFunctionCollection::fetchCount( ...array_values( $f ) )['result'] ?? 0 );
                        $events = array_map( array( $this, 'event' ), $rows );

                        return $this->page( $events, $total, $offset, $limit ) + array( 'redacted' => $this->redacting() );
                    case 'count':
                        return array( 'count' => (int)( expAuditFunctionCollection::fetchCount( ...array_values( $f ) )['result'] ?? 0 ) );
                    case 'event':
                        if ( $id === null || $id === '' )
                        {
                            return array( 'error' => '"event" needs id.', 'hint' => 'action "recent" lists the ids.' );
                        }
                        $row = expAuditFunctionCollection::fetchEvent( (string)$id )['result'] ?? false;
                        if ( !is_array( $row ) )
                        {
                            return array( 'error' => "There is no readable audit event '{$id}'." );
                        }

                        return array( 'event' => $this->event( $row ), 'redacted' => $this->redacting() );
                    case 'chain_status':
                        return array( 'channels' => (array)( expAuditFunctionCollection::fetchChainStatus( $channel ?? false, false )['result'] ?? array() ) );
                }

                return array( 'error' => 'Unreachable.' );
            } );
        } );
    }

    /**
     * One event without the console's link fields, redacted.
     */
    private function event( array $row )
    {
        unset( $row['login_url'], $row['object_url'], $row['request_url'], $row['time_short'], $row['date'] );
        if ( $this->redacting() )
        {
            // The console writes object and target as "type id name". The
            // name stays only for things that are not people: an account,
            // a session or an order may carry a login or a person's name.
            foreach ( array( 'object', 'target' ) as $key )
            {
                $type = (string)( $row[$key . '_type'] ?? '' );
                if ( $type !== '' && !in_array( $type, self::NAMED_TYPES, true ) && is_string( $row[$key] ?? null ) )
                {
                    $row[$key] = trim( $type . ' ' . (string)( $row[$key . '_id'] ?? '' ) );
                }
            }
        }

        return $this->redact( $row, array_merge( self::PERSONAL_KEYS, self::AUDIT_PERSONAL_KEYS ) );
    }
}
