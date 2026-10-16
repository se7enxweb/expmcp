<?php

use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * PSR-3 logger writing to var/log/expmcp.log.
 *
 * Deliberately never writes to stdout: while the stdio transport is active,
 * stdout belongs exclusively to the JSON-RPC stream. mcp/sdk accepts any
 * PSR-3 logger; it gets this one, wrapped in expMcpSdkLogger.
 *
 * Every message and every context goes through expMcpRedactor before it is
 * written. Callers log whatever they have — the SDK the failing tool's
 * exception, guardOutput() the kernel's stray stdout, boot() its errors — and
 * the log is read back by exp_log_tail and by whoever opens the file. Redacting
 * here covers every caller at once.
 */
class expMcpLogger extends AbstractLogger
{
    /** Severity ranking used to apply the configured threshold. */
    private const LEVELS = array(
        LogLevel::DEBUG     => 0,
        LogLevel::INFO      => 1,
        LogLevel::NOTICE    => 2,
        LogLevel::WARNING   => 3,
        LogLevel::ERROR     => 4,
        LogLevel::CRITICAL  => 5,
        LogLevel::ALERT     => 6,
        LogLevel::EMERGENCY => 7,
    );

    /** @var string */
    private $logFile;

    /** @var int */
    private $threshold;

    /** @var expMcpRedactor */
    private $redactor;

    /** @var int Bytes at which the file is rotated before the next line; 0: never. */
    private $rotateSize;

    /** @var int Rotated copies kept (expmcp.log.1 ... .N). */
    private $rotateKeep;

    /**
     * @param string $logFile   Absolute path to the log file.
     * @param string $minLevel  Lowest level that gets written.
     * @param expMcpRedactor|null $redactor With the list from expmcp.ini once
     *        INI is readable; before the boot, the built-in list. Never none.
     * @param int $rotateSize [LogSettings] RotateSize; the file is rotated on
     *        write once it is this large, as eZLog does, so no cron job is
     *        needed for it. 0 switches rotation off.
     * @param int $rotateKeep [LogSettings] RotateKeep.
     */
    public function __construct( $logFile, $minLevel = LogLevel::INFO, ?expMcpRedactor $redactor = null,
                                 $rotateSize = 10485760, $rotateKeep = 5 )
    {
        $this->logFile    = $logFile;
        $this->threshold  = self::LEVELS[$minLevel] ?? self::LEVELS[LogLevel::INFO];
        $this->redactor   = $redactor ?? new expMcpRedactor();
        $this->rotateSize = max( 0, (int)$rotateSize );
        $this->rotateKeep = max( 1, (int)$rotateKeep );

        $dir = dirname( $this->logFile );
        if ( !is_dir( $dir ) )
        {
            // No "other" permissions on the log directory. Normally eZDir::mkdir()
            // takes care of that (with $perm === false it uses [FileSettings]
            // StorageDirPermissions), BUT: the first expMcpLogger is created in
            // bin/php/server.php deliberately BEFORE expMcpBootstrap::boot(), so
            // that bootstrap errors land anywhere at all -- at this point neither
            // eZDir nor eZINI exists. Hence a hard-coded literal as fallback that
            // meets the same requirement. After the boot the second expMcpLogger
            // uses the same path; the directory exists by then and this branch
            // no longer applies.
            if ( class_exists( 'eZDir' ) )
            {
                eZDir::mkdir( $dir, false, true );
            }
            else
            {
                $oldUmask = umask( 0 );
                @mkdir( $dir, 0750, true );
                umask( $oldUmask );
            }
        }
    }

    public function log( $level, $message, array $context = array() ): void
    {
        $rank = self::LEVELS[$level] ?? self::LEVELS[LogLevel::INFO];
        if ( $rank < $this->threshold )
        {
            return;
        }

        $line = sprintf(
            "[%s] %-9s %s%s\n",
            date( 'Y-m-d H:i:s' ),
            strtoupper( (string)$level ),
            $this->redactor->redactText( (string)$message ),
            $context ? ' ' . $this->encodeContext( $context ) : ''
        );

        // The branch above keeps "other" permissions off the directory, but that
        // does not cover the log file itself: file_put_contents() creates it on
        // the first write with whatever the process umask leaves -- with umask
        // 022 that is 0644, including the "other" bit. So chmod it explicitly
        // once, right after it was created; same situation as above, eZINI may
        // not exist yet, hence the same hard-coded fallback.
        $this->rotateIfFull();
        $isNewFile = !file_exists( $this->logFile );
        $written = @file_put_contents( $this->logFile, $line, FILE_APPEND | LOCK_EX );
        if ( $written !== false && $isNewFile )
        {
            $perm = 0640;
            if ( class_exists( 'eZINI' ) )
            {
                $ini = eZINI::instance();
                if ( $ini->hasVariable( 'FileSettings', 'LogFilePermissions' ) )
                {
                    $perm = octdec( $ini->variable( 'FileSettings', 'LogFilePermissions' ) );
                }
            }
            @chmod( $this->logFile, $perm );
        }
    }

    /**
     * Rotation on write, the way eZLog::write() does it: once the file has
     * reached RotateSize it becomes expmcp.log.1, older copies move up, the
     * one past RotateKeep is dropped. Without eZ classes, since the first
     * logger exists before the kernel boots. Two processes rotating at once
     * cost at most one shifted copy; every line still lands in a file.
     */
    private function rotateIfFull()
    {
        if ( $this->rotateSize === 0 )
        {
            return;
        }
        clearstatcache( true, $this->logFile );
        $size = @filesize( $this->logFile );
        if ( $size === false || $size < $this->rotateSize )
        {
            return;
        }
        @unlink( $this->logFile . '.' . $this->rotateKeep );
        for ( $n = $this->rotateKeep - 1; $n >= 1; $n-- )
        {
            if ( is_file( $this->logFile . '.' . $n ) )
            {
                @rename( $this->logFile . '.' . $n, $this->logFile . '.' . ( $n + 1 ) );
            }
        }
        @rename( $this->logFile, $this->logFile . '.1' );
    }

    /**
     * Context may contain exceptions and other non-serialisable values, so
     * encoding must not be allowed to throw — a failing logger would be worse
     * than a lossy one.
     */
    private function encodeContext( array $context )
    {
        foreach ( $context as $key => $value )
        {
            if ( $value instanceof Throwable )
            {
                $context[$key] = get_class( $value ) . ': ' . $value->getMessage()
                    . ' @ ' . $value->getFile() . ':' . $value->getLine();
            }
        }

        $context = $this->redactor->redact( $context );

        $json = json_encode( $context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );

        return $json === false ? '{"context":"<unencodable>"}' : $json;
    }
}
