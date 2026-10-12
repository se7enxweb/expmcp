<?php

declare(strict_types=1);

/**
 * Shared helpers of the server-frame tests (selection, security, schemas,
 * factory): an expmcp.ini with groups(), and the classes the unit bootstrap
 * does not load.
 */
final class ExpMcpTestSupport
{
    public static function load(): void
    {
        $dir = dirname(__DIR__, 3);
        foreach (['expmcpsettings', 'expmcptoolselection', 'expmcptooltable', 'expmcpwriteguard', 'expmcpservicecatalog'] as $class) {
            require_once $dir . '/classes/' . $class . '.php';
        }
        if (class_exists(\PhpMcp\Server\Server::class)) {
            require_once $dir . '/classes/expmcpdispatcher.php';
            require_once $dir . '/classes/expmcphttptransport.php';
            require_once $dir . '/classes/expmcpserverfactory.php';
        }
    }

    /**
     * expmcp.ini as the extension ships it, with $override merged per block.
     */
    public static function ini(array $override = []): eZINI
    {
        $values = self::shippedIni();
        foreach ($override as $block => $settings) {
            $values[$block] = $settings + ($values[$block] ?? []);
        }

        return new class ('expmcp.ini', $values) extends eZINI {
            private array $groupValues;

            public function __construct(string $file, array $values)
            {
                parent::__construct($file, $values);
                $this->groupValues = $values;
            }

            public function groups()
            {
                return $this->groupValues;
            }
        };
    }

    /**
     * Parses settings/expmcp.ini.append.php the way eZINI does for the
     * parts used here: blocks, Key=Value, Key[]=Value, Key[] resets.
     */
    public static function shippedIni(): array
    {
        $text   = (string) file_get_contents(dirname(__DIR__, 3) . '/settings/expmcp.ini.append.php');
        $values = [];
        $block  = null;
        foreach (preg_split('/\R/', $text) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || str_starts_with($line, '<?php') || str_starts_with($line, '*/')) {
                continue;
            }
            if (preg_match('/^\[(.+)\]$/', $line, $m)) {
                $block = $m[1];
                $values[$block] ??= [];
                continue;
            }
            if ($block === null) {
                continue;
            }
            if (preg_match('/^(\w+)\[\]$/', $line, $m)) {
                $values[$block][$m[1]] = [];
                continue;
            }
            if (preg_match('/^(\w+)\[\]=(.*)$/', $line, $m)) {
                $values[$block][$m[1]][] = $m[2];
                continue;
            }
            if (preg_match('/^(\w+)=(.*)$/', $line, $m)) {
                $values[$block][$m[1]] = $m[2];
            }
        }

        return $values;
    }

    public static function stubIniAvailable(): bool
    {
        return method_exists('eZINI', 'reset');
    }
}
