<?php
/**
 * The write-ahead audit trail of the MCP server, table expmcp_audit. A write
 * tool records a "started" row before it changes anything and a "done" or
 * "failed" row with the same correlation afterwards; a refused call gets one
 * "refused" row. Arguments and outcomes are redacted and capped before they
 * are stored.
 *
 * insertRow() is the only writer. started() throws when the row cannot be
 * stored, so the caller can refuse the write; finish() and refused() never
 * throw, because the write (or the refusal) has already happened.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
class expMcpAuditStore
{
    public const PHASE_STARTED     = 'started';
    public const PHASE_DONE        = 'done';
    public const PHASE_FAILED      = 'failed';
    public const PHASE_REFUSED     = 'refused';
    public const PHASE_AUTH_FAILED = 'auth_failed';

    public const TABLE = 'expmcp_audit';
    public const DEFAULT_MAX_ARGUMENT_BYTES = 8192;
    public const DEFAULT_MAX_AUTH_FAILED_PER_MINUTE = 60;

    private const ACTION_MAX = 255;
    private const TOOL_MAX = 100;
    private const SDK_KEYS = array( '_session', '_request' );

    private string $siteAccess;
    private ?eZINI $ini;
    /** @var eZDBInterface|null */
    private $db;
    /** @var callable(): int */
    private $clock;
    private expMcpRedactor $redactor;

    private string $correlation = '';
    /** @var array<int, array{action: string, details: array}> */
    private array $actions = array();
    private ?int $writeAccountId = null;
    private ?expMcpPrincipal $principal = null;
    private int $capWarnedMinute = -1;

    /**
     * @param eZINI|null         $ini   expmcp.ini, default expMcpSettings::ini() (read when first needed)
     * @param eZDBInterface|null $db    default eZDB::instance() (taken when first needed)
     * @param callable|null      $clock returns the current Unix time, default time()
     */
    public function __construct( string $siteAccess, ?eZINI $ini = null, $db = null,
                                 ?callable $clock = null, ?expMcpRedactor $redactor = null )
    {
        $this->siteAccess = $siteAccess;
        $this->ini = $ini;
        $this->db = $db;
        $this->clock = $clock ?? static function (): int {
            return time();
        };
        $this->redactor = $redactor ?? new expMcpRedactor();
    }

    /**
     * Records the start of a write and returns its correlation.
     *
     * @throws expMcpAuditUnavailableException when the row cannot be stored
     */
    public function started( string $tool, array $arguments, ?expMcpPrincipal $p ): string
    {
        try
        {
            $correlation = bin2hex( random_bytes( 16 ) );
            $row = $this->baseRow( self::PHASE_STARTED, $tool, self::actionArgument( $arguments ), $p, $correlation );
            $row['arguments'] = $this->encode( $arguments );
            $row['outcome'] = '';
            $this->insertRow( $row );
        }
        catch ( Throwable $e )
        {
            throw new expMcpAuditUnavailableException(
                'The MCP audit trail is unavailable, so the write was not run: ' . $e->getMessage(), 0, $e );
        }
        $this->correlation = $correlation;
        $this->principal = $p;
        $this->actions = array();

        return $correlation;
    }

    /**
     * Records the outcome of a started write. $actions are entries as
     * returned by takeActions().
     *
     * @param string $phase PHASE_DONE or PHASE_FAILED
     */
    public function finish( string $correlation, string $phase, string $tool, array $actions, string $error = '' ): bool
    {
        try
        {
            if ( $phase !== self::PHASE_DONE && $phase !== self::PHASE_FAILED )
            {
                throw new InvalidArgumentException( 'Unknown outcome phase: ' . $phase );
            }
            $names = array();
            $details = array();
            foreach ( $actions as $entry )
            {
                $name = is_array( $entry ) ? (string)( $entry['action'] ?? '' ) : (string)$entry;
                $names[] = $name;
                $details[] = array( 'action' => $name, 'details' => is_array( $entry ) ? ( $entry['details'] ?? array() ) : array() );
            }
            // The caller of the started row; another correlation falls back to the current caller.
            $principal = $correlation === $this->correlation ? $this->principal : expMcpPrincipal::current();
            $row = $this->baseRow( $phase, $tool, implode( ',', $names ), $principal, $correlation );
            $row['arguments'] = '';
            $row['outcome'] = $phase === self::PHASE_DONE
                ? $this->encode( $details )
                : $this->encodeMessage( $error, $details );
            $this->insertRow( $row );
            if ( $correlation === $this->correlation )
            {
                $this->correlation = '';
                $this->principal = null;
            }

            return true;
        }
        catch ( Throwable $e )
        {
            $this->warn( 'Could not record the outcome of an MCP write', $e );

            return false;
        }
    }

    /**
     * Records a write that was refused before it started.
     */
    public function refused( string $tool, array $arguments, string $reason, ?expMcpPrincipal $p ): bool
    {
        try
        {
            $row = $this->baseRow( self::PHASE_REFUSED, $tool, self::actionArgument( $arguments ), $p,
                                   bin2hex( random_bytes( 16 ) ) );
            $row['arguments'] = $this->encode( $arguments );
            $row['outcome'] = $this->encodeMessage( $reason );
            $this->insertRow( $row );

            return true;
        }
        catch ( Throwable $e )
        {
            $this->warn( 'Could not record a refused MCP write', $e );

            return false;
        }
    }

    /**
     * Records a refused sign-in: reason and token prefix, the user and token
     * ids when $context carries them (user_id, token_id). At most
     * [Audit] MaxAuthFailedPerMinute rows per 60 seconds; above that nothing
     * is stored and one warning per minute is logged. Never throws; usable as
     * an expMcpTokenService failure listener.
     */
    public function authFailed( string $reason, string $prefix, string $transport, array $context = array() ): bool
    {
        try
        {
            $now = (int)( $this->clock )();
            if ( $this->countRecentAuthFailures( $now - 60 ) >= $this->maxAuthFailedPerMinute() )
            {
                $minute = intdiv( $now, 60 );
                if ( $this->capWarnedMinute !== $minute )
                {
                    $this->capWarnedMinute = $minute;
                    $this->warn( 'MCP refused sign-ins over the cap were not recorded', null );
                }

                return false;
            }
            $row = array(
                'created'     => $now,
                'phase'       => self::PHASE_AUTH_FAILED,
                'tool'        => '',
                'action'      => self::cut( $reason, self::ACTION_MAX ),
                'user_id'     => (int)( $context['user_id'] ?? 0 ),
                'token_id'    => (int)( $context['token_id'] ?? 0 ),
                'transport'   => self::cut( $transport, 16 ),
                'siteaccess'  => self::cut( $this->siteAccess, 100 ),
                'correlation' => bin2hex( random_bytes( 16 ) ),
                'arguments'   => '',
                // The prefix only; a token secret never reaches this method.
                'outcome'     => self::json( array( 'reason' => $reason, 'prefix' => self::cut( $prefix, 64 ) ) ),
            );
            $this->insertRow( $row );

            return true;
        }
        catch ( Throwable $e )
        {
            $this->warn( 'Could not record a refused MCP sign-in', $e );

            return false;
        }
    }

    /** The number of auth_failed rows created at or after $since. A test replaces it. */
    protected function countRecentAuthFailures( int $since ): int
    {
        $rows = $this->db()->arrayQuery( 'SELECT COUNT(*) AS n FROM ' . self::TABLE
            . " WHERE phase = '" . self::PHASE_AUTH_FAILED . "' AND created >= " . $since );

        return is_array( $rows ) && isset( $rows[0]['n'] ) ? (int)$rows[0]['n'] : 0;
    }

    /**
     * Collects an action reported during the current call (what the write
     * guard audits), for the outcome row.
     */
    public function noteAction( string $action, array $details ): void
    {
        $this->actions[] = array( 'action' => $action, 'details' => $details );
    }

    /**
     * The actions collected since the last call; empties the list.
     *
     * @return array<int, array{action: string, details: array}>
     */
    public function takeActions(): array
    {
        $actions = $this->actions;
        $this->actions = array();

        return $actions;
    }

    /** The correlation of the write in progress, '' when none is. */
    public function currentCorrelation(): string
    {
        return $this->correlation;
    }

    /**
     * Rows, newest first. Filters: phase, tool, transport (strings),
     * user_id, since, until (ints; since/until are Unix times, inclusive).
     *
     * @return array<int, array<string, mixed>>
     */
    public function query( array $filters, int $limit, int $offset ): array
    {
        $rows = $this->db()->arrayQuery(
            'SELECT * FROM ' . self::TABLE . $this->where( $filters ) . ' ORDER BY created DESC, id DESC',
            array( 'limit' => max( 1, $limit ), 'offset' => max( 0, $offset ) ) );

        return is_array( $rows ) ? $rows : array();
    }

    /**
     * The filters of query() from the parameters of the view mcp/audit
     * (phase, user, tool, transport, since, until, unfinished, offset).
     * Unknown or malformed values are dropped; since/until take a Unix time
     * or a date (YYYY-MM-DD, UTC, whole day). Adds 'offset' (int) and
     * 'unfinished' (bool), which query() ignores.
     *
     * @return array<string, mixed>
     */
    public static function filtersFromParams( array $params ): array
    {
        $value = static function ( string $key ) use ( $params ): string {
            return isset( $params[$key] ) && is_scalar( $params[$key] ) ? trim( (string)$params[$key] ) : '';
        };
        $filters = array();

        $phases = array( self::PHASE_STARTED, self::PHASE_DONE, self::PHASE_FAILED,
                         self::PHASE_REFUSED, self::PHASE_AUTH_FAILED );
        if ( in_array( $value( 'phase' ), $phases, true ) )
        {
            $filters['phase'] = $value( 'phase' );
        }
        if ( ctype_digit( $value( 'user' ) ) )
        {
            $filters['user_id'] = (int)$value( 'user' );
        }
        if ( preg_match( '/^[A-Za-z0-9_.-]{1,' . self::TOOL_MAX . '}$/', $value( 'tool' ) ) )
        {
            $filters['tool'] = $value( 'tool' );
        }
        if ( preg_match( '/^[a-z0-9_-]{1,16}$/', $value( 'transport' ) ) )
        {
            $filters['transport'] = $value( 'transport' );
        }
        foreach ( array( 'since' => false, 'until' => true ) as $key => $endOfDay )
        {
            $raw = $value( $key );
            if ( ctype_digit( $raw ) )
            {
                $filters[$key] = (int)$raw;
            }
            elseif ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m ) && checkdate( (int)$m[2], (int)$m[3], (int)$m[1] ) )
            {
                $filters[$key] = $endOfDay
                    ? gmmktime( 23, 59, 59, (int)$m[2], (int)$m[3], (int)$m[1] )
                    : gmmktime( 0, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1] );
            }
        }
        $filters['unfinished'] = $value( 'unfinished' ) === '1';
        $filters['offset'] = ctype_digit( $value( 'offset' ) ) ? (int)$value( 'offset' ) : 0;

        return $filters;
    }

    /** The number of rows matching the filters of query(). */
    public function count( array $filters ): int
    {
        $rows = $this->db()->arrayQuery( 'SELECT COUNT(*) AS n FROM ' . self::TABLE . $this->where( $filters ) );

        return is_array( $rows ) && isset( $rows[0]['n'] ) ? (int)$rows[0]['n'] : 0;
    }

    /**
     * Started rows older than 60 seconds without any other row of the same
     * correlation: writes whose process died before the outcome was stored.
     * Newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function unfinished( int $limit ): array
    {
        $db = $this->db();
        $cutoff = (int)( $this->clock )() - 60;
        $sql = 'SELECT a.* FROM ' . self::TABLE . ' a'
             . " WHERE a.phase = '" . self::PHASE_STARTED . "' AND a.created < " . $cutoff
             . ' AND NOT EXISTS (SELECT 1 FROM ' . self::TABLE . ' b WHERE b.correlation = a.correlation'
             . " AND b.phase <> '" . self::PHASE_STARTED . "')"
             . ' ORDER BY a.created DESC, a.id DESC';
        $rows = $db->arrayQuery( $sql, array( 'limit' => max( 1, $limit ), 'offset' => 0 ) );

        return is_array( $rows ) ? $rows : array();
    }

    /**
     * Deletes rows older than the given number of days; with $dryRun only
     * counts them. Returns the number of rows (to be) removed.
     */
    public function prune( int $olderThanDays, bool $dryRun ): int
    {
        $cutoff = (int)( $this->clock )() - max( 0, $olderThanDays ) * 86400;
        $where = ' WHERE created < ' . $cutoff;
        $db = $this->db();
        $rows = $db->arrayQuery( 'SELECT COUNT(*) AS n FROM ' . self::TABLE . $where );
        $count = is_array( $rows ) && isset( $rows[0]['n'] ) ? (int)$rows[0]['n'] : 0;
        if ( !$dryRun && $count > 0 )
        {
            $db->query( 'DELETE FROM ' . self::TABLE . $where );
        }

        return $count;
    }

    /**
     * The command ext:expmcp:audit: lists entries (filters --phase, --tool,
     * --user, --since, --limit; --unfinished; --json) or prunes them
     * (--prune --older-than-days=<n> [--dry-run]). Returns the exit code.
     */
    public function runCommand( array $options, eZCLI $cli ): int
    {
        $db = $this->db();
        $json = !empty( $options['json'] );
        $access = isset( $GLOBALS['eZCurrentAccess']['name'] ) ? (string)$GLOBALS['eZCurrentAccess']['name'] : $this->siteAccess;
        $head = array( 'siteaccess' => $access, 'database' => (string)$db->DB );
        if ( !$json )
        {
            $cli->output( 'siteaccess: ' . $head['siteaccess'] );
            $cli->output( 'database: ' . $head['database'] );
        }
        // The read methods turn a failed query into an empty list; probe first so an error is not shown as "nothing".
        if ( !is_array( $db->arrayQuery( 'SELECT COUNT(*) AS n FROM ' . self::TABLE ) ) )
        {
            $cli->error( 'FAIL cannot read ' . self::TABLE . ' (run ext:expmcp:schema --install?)' );
            return 1;
        }

        if ( !empty( $options['prune'] ) )
        {
            return $this->runPrune( $options, $cli, $head, $json );
        }

        $limit = isset( $options['limit'] ) && (int)$options['limit'] > 0 ? (int)$options['limit'] : 50;
        if ( !empty( $options['unfinished'] ) )
        {
            $rows = $this->unfinished( $limit );
        }
        else
        {
            $filters = array();
            foreach ( array( 'phase', 'tool' ) as $key )
            {
                if ( isset( $options[$key] ) && (string)$options[$key] !== '' )
                {
                    $filters[$key] = (string)$options[$key];
                }
            }
            if ( isset( $options['user'] ) && (string)$options['user'] !== '' )
            {
                $user = (string)$options['user'];
                if ( ctype_digit( $user ) )
                {
                    $filters['user_id'] = (int)$user;
                }
                else
                {
                    $found = class_exists( 'eZUser' ) ? eZUser::fetchByName( $user ) : null;
                    if ( !$found )
                    {
                        $cli->error( "FAIL unknown user login '$user'" );
                        return 1;
                    }
                    $filters['user_id'] = (int)$found->attribute( 'contentobject_id' );
                }
            }
            if ( isset( $options['since'] ) && (string)$options['since'] !== '' )
            {
                $since = DateTime::createFromFormat( '!Y-m-d', (string)$options['since'] );
                if ( !$since )
                {
                    $cli->error( 'FAIL --since expects Y-m-d' );
                    return 1;
                }
                $filters['since'] = $since->getTimestamp();
            }
            $rows = $this->query( $filters, $limit, 0 );
        }

        if ( $json )
        {
            $cli->output( json_encode( $head + array( 'entries' => $rows ),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) );
            return 0;
        }
        foreach ( $rows as $row )
        {
            $cli->output( sprintf( '%s  #%d  %-11s %-24s %-14s user=%d token=%d %s %s',
                date( 'Y-m-d H:i:s', (int)$row['created'] ), (int)$row['id'], self::cliSafe( $row['phase'] ),
                self::cliSafe( $row['tool'] ), self::cliSafe( $row['action'] ), (int)$row['user_id'],
                (int)$row['token_id'], self::cliSafe( $row['transport'] ), self::cliSafe( $row['correlation'] ) ) );
        }
        $cli->output( count( $rows ) . ' entr' . ( count( $rows ) === 1 ? 'y' : 'ies' )
            . ( !empty( $options['unfinished'] ) ? ' unfinished' : '' ) );
        return 0;
    }

    /**
     * Replaces C0/C1 controls, DEL and invalid UTF-8 with '?' so stored client values cannot drive the terminal.
     */
    public static function cliSafe( $value ): string
    {
        $value = (string)$value;
        if ( !mb_check_encoding( $value, 'UTF-8' ) )
        {
            $value = mb_convert_encoding( $value, 'UTF-8', 'UTF-8' );
        }
        return (string)preg_replace( '/[\x{00}-\x{1F}\x{7F}-\x{9F}]/u', '?', $value );
    }

    private function runPrune( array $options, eZCLI $cli, array $head, bool $json ): int
    {
        $days = isset( $options['older-than-days'] ) ? (string)$options['older-than-days'] : '';
        if ( !ctype_digit( $days ) )
        {
            $ini = $this->ini();
            $suggested = $ini->hasVariable( 'Audit', 'RetentionDays' ) ? (int)$ini->variable( 'Audit', 'RetentionDays' ) : 365;
            $cli->error( "FAIL --prune needs --older-than-days=<n> (suggested: [Audit] RetentionDays=$suggested)" );
            return 1;
        }
        $dryRun = !empty( $options['dry-run'] );
        $count = $this->prune( (int)$days, $dryRun );
        if ( $json )
        {
            $cli->output( json_encode( $head + array( 'older_than_days' => (int)$days, 'dry_run' => $dryRun,
                ( $dryRun ? 'would_remove' : 'removed' ) => $count ), JSON_PRETTY_PRINT ) );
            return 0;
        }
        $cli->output( sprintf( '%d entr%s older than %d days %s', $count, $count === 1 ? 'y' : 'ies', (int)$days,
            $dryRun ? 'would be removed (dry run, nothing removed)' : 'removed' ) );
        return 0;
    }

    private function where( array $filters ): string
    {
        $db = $this->db();
        $parts = array();
        foreach ( array( 'phase', 'tool', 'transport' ) as $key )
        {
            if ( isset( $filters[$key] ) && (string)$filters[$key] !== '' )
            {
                $parts[] = $key . " = '" . $db->escapeString( (string)$filters[$key] ) . "'";
            }
        }
        if ( isset( $filters['user_id'] ) && $filters['user_id'] !== '' )
        {
            $parts[] = 'user_id = ' . (int)$filters['user_id'];
        }
        if ( isset( $filters['since'] ) && $filters['since'] !== '' )
        {
            $parts[] = 'created >= ' . (int)$filters['since'];
        }
        if ( isset( $filters['until'] ) && $filters['until'] !== '' )
        {
            $parts[] = 'created <= ' . (int)$filters['until'];
        }

        return $parts === array() ? '' : ' WHERE ' . implode( ' AND ', $parts );
    }

    /** @return eZDBInterface */
    private function db()
    {
        return $this->db ?? ( $this->db = eZDB::instance() );
    }

    /**
     * Inserts one row. The only writer; a test replaces it. Runs outside any
     * transaction of the tool: a rollback would take the row with it, so an
     * open transaction is logged.
     */
    protected function insertRow( array $row ): void
    {
        $db = $this->db ?? ( $this->db = eZDB::instance() );
        if ( method_exists( $db, 'transactionCounter' ) && $db->transactionCounter() > 0 )
        {
            $this->warn( 'MCP audit row written inside an open transaction; a rollback would remove it', null );
        }

        $values = array();
        foreach ( $row as $value )
        {
            $values[] = is_int( $value ) ? (string)$value : "'" . $db->escapeString( (string)$value ) . "'";
        }
        $sql = 'INSERT INTO ' . self::TABLE . ' (' . implode( ', ', array_keys( $row ) ) . ') VALUES ('
             . implode( ', ', $values ) . ')';

        $canSwitch = method_exists( $db, 'setErrorHandling' );
        if ( $canSwitch )
        {
            $db->setErrorHandling( eZDB::ERROR_HANDLING_EXCEPTIONS );
        }
        try
        {
            if ( $db->query( $sql ) === false )
            {
                throw new RuntimeException( 'INSERT into ' . self::TABLE . ' failed.' );
            }
        }
        finally
        {
            if ( $canSwitch )
            {
                $db->setErrorHandling( eZDB::ERROR_HANDLING_STANDARD );
            }
        }
    }

    /**
     * The content object id of [Security] WriteUserLogin, the account a call
     * without a token writes as; 0 when it is not configured or not found.
     */
    protected function writeAccountId(): int
    {
        if ( $this->writeAccountId === null )
        {
            $this->writeAccountId = 0;
            $ini = $this->ini();
            $login = $ini->hasVariable( 'Security', 'WriteUserLogin' )
                ? trim( (string)$ini->variable( 'Security', 'WriteUserLogin' ) ) : '';
            if ( $login !== '' && class_exists( 'eZUser' ) )
            {
                $user = eZUser::fetchByName( $login );
                if ( $user instanceof eZUser )
                {
                    $this->writeAccountId = (int)$user->attribute( 'contentobject_id' );
                }
            }
        }

        return $this->writeAccountId;
    }

    private function baseRow( string $phase, string $tool, string $action, ?expMcpPrincipal $p, string $correlation ): array
    {
        $isToken = $p !== null && $p->isToken();

        return array(
            'created'     => (int)( $this->clock )(),
            'phase'       => $phase,
            'tool'        => self::cut( $tool, self::TOOL_MAX ),
            'action'      => self::cut( $action, self::ACTION_MAX ),
            'user_id'     => $isToken ? $p->userId() : $this->writeAccountId(),
            'token_id'    => $isToken ? $p->tokenId() : 0,
            'transport'   => $p !== null ? self::cut( $p->transport(), 16 ) : 'stdio',
            'siteaccess'  => self::cut( $this->siteAccess, 100 ),
            'correlation' => $correlation,
        );
    }

    private static function actionArgument( array $arguments ): string
    {
        return isset( $arguments['action'] ) && is_scalar( $arguments['action'] ) ? (string)$arguments['action'] : '';
    }

    /** Redacted, capped JSON of a structure; the SDK's own entries are dropped. */
    private function encode( array $data ): string
    {
        foreach ( self::SDK_KEYS as $key )
        {
            unset( $data[$key] );
        }
        $data = $this->redactor->redact( $data );
        if ( $this->personal() )
        {
            $data = $this->redactor->redactEmailsDeep( $data );
        }

        return $this->cap( self::json( $data ) );
    }

    private function encodeMessage( string $message, array $actions = array() ): string
    {
        $data = array( 'message' => $this->redactor->redactMessage( $message, $this->personal() ) );
        if ( $actions !== array() )
        {
            $data['actions'] = $actions;
        }

        return $this->encode( $data );
    }

    /**
     * Above the limit: {"truncated":true,"bytes":n,"head":"..."}, never
     * longer than the limit itself (escaping in the head can grow it, so the
     * head is shortened until it fits).
     */
    private function cap( string $json ): string
    {
        $max = $this->maxBytes();
        $bytes = strlen( $json );
        if ( $bytes <= $max )
        {
            return $json;
        }
        $budget = max( 0, $max - 200 );
        while ( true )
        {
            $head = mb_strcut( $json, 0, $budget, 'UTF-8' );
            $value = self::json( array( 'truncated' => true, 'bytes' => $bytes, 'head' => $head ) );
            if ( strlen( $value ) <= $max || $budget === 0 )
            {
                return $value;
            }
            $budget = max( 0, $budget - ( strlen( $value ) - $max ) );
        }
    }

    private static function json( $data ): string
    {
        $json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR );

        return $json === false ? '{}' : $json;
    }

    private function maxBytes(): int
    {
        $ini = $this->ini();
        $value = $ini->hasVariable( 'Audit', 'MaxArgumentBytes' ) ? (int)$ini->variable( 'Audit', 'MaxArgumentBytes' ) : 0;

        return $value > 256 ? $value : self::DEFAULT_MAX_ARGUMENT_BYTES;
    }

    private function maxAuthFailedPerMinute(): int
    {
        $ini = $this->ini();

        return $ini->hasVariable( 'Audit', 'MaxAuthFailedPerMinute' )
            ? max( 0, (int)$ini->variable( 'Audit', 'MaxAuthFailedPerMinute' ) )
            : self::DEFAULT_MAX_AUTH_FAILED_PER_MINUTE;
    }

    private function personal(): bool
    {
        $ini = $this->ini();

        return $ini->hasVariable( 'Privacy', 'RedactPersonalData' )
            && strtolower( trim( (string)$ini->variable( 'Privacy', 'RedactPersonalData' ) ) ) === 'true';
    }

    private function ini(): eZINI
    {
        return $this->ini ?? ( $this->ini = expMcpSettings::ini() );
    }

    private static function cut( string $value, int $max ): string
    {
        return strlen( $value ) <= $max ? $value : mb_strcut( $value, 0, $max, 'UTF-8' );
    }

    protected function warn( string $message, ?Throwable $e ): void
    {
        if ( class_exists( 'eZDebug', false ) )
        {
            eZDebug::writeWarning( $message . ( $e !== null ? ': ' . $e->getMessage() : '' ), __CLASS__ );
        }
    }
}
