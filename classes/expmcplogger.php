<?php

use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * PSR-3 logger writing to var/log/expmcp.log.
 *
 * Deliberately never writes to stdout: while the stdio transport is active,
 * stdout belongs exclusively to the JSON-RPC stream. php-mcp/server accepts
 * any PSR-3 logger, so this is what gets handed to the builder.
 *
 * Every message and every context goes through expMcpRedactor before it is
 * written (#756). Callers log whatever they have — the SDK the failing tool's
 * exception, guardOutput() the kernel's stray stdout, boot() its errors — and
 * the log is read back by ez_log_tail and by whoever opens the file. Redacting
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
            // Keine Other-Rechte auf dem Log-Verzeichnis (#574). Regulaer macht das
            // eZDir::mkdir() (nimmt bei $perm === false automatisch [FileSettings]
            // StorageDirPermissions), ABER: der erste expMcpLogger wird in
            // bin/php/server.php bewusst VOR expMcpBootstrap::boot() angelegt, damit
            // Bootstrap-Fehler ueberhaupt irgendwo landen -- an dieser Stelle gibt es
            // weder eZDir noch eZINI. Deshalb hier ein hartes Literal als Fallback,
            // das dieselbe Vorgabe erfuellt. Nach dem Boot benutzt der zweite
            // expMcpLogger denselben Pfad, das Verzeichnis existiert dann bereits und
            // dieser Zweig greift nicht mehr.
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

        // Der Zweig oben haelt Other-Rechte vom Verzeichnis fern, das deckt die
        // Logdatei selbst aber nicht ab (#574): file_put_contents() legt sie beim
        // ersten Schreiben mit dem an, was die umask des Prozesses uebriglaesst --
        // bei umask 022 also 0644, samt Other-Bit. Also einmal, direkt nach der
        // Ersterzeugung, explizit chmod'en; dieselbe Lage wie oben, eZINI muss
        // noch nicht existieren, deshalb derselbe harte Fallback.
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
