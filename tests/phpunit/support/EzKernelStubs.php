<?php
/**
 * Attrappen der Kernel-Klassen, die ezmcp-Werkzeuge in den hier getesteten
 * Pfaden berühren (#756). Nachgestellt ist nur, was aus der Installation käme:
 * aufgelöste INI-Werte und ihre Herkunft. Das Werkzeug selbst läuft echt.
 *
 * Eine "Datei" ist ein Eintrag in eZINI::$fixtures:
 *   'site.ini' => array(
 *       'values'     => array( 'Block' => array( 'Name' => 'Wert' ) ),
 *       'placements' => array( 'Block' => array( 'Name' => 'settings/site.ini' ) ),
 *   )
 */

declare(strict_types=1);

if (!class_exists('eZINI', false)) {
    class eZINI
    {
        /** @var array<string, array{values?: array, placements?: array}> */
        public static array $fixtures = [];

        /** @var array<string, eZINI> */
        private static array $instances = [];

        private string $file;

        /** @var array<string, array<string, mixed>> */
        private array $values;

        public function __construct(string $file = 'site.ini', ?array $values = null)
        {
            $this->file   = $file;
            $this->values = $values ?? (self::$fixtures[$file]['values'] ?? []);
        }

        public static function reset(): void
        {
            self::$fixtures  = [];
            self::$instances = [];
        }

        public static function instance($file = 'site.ini')
        {
            return self::$instances[$file] ??= new self($file);
        }

        public static function create($file = 'site.ini')
        {
            return new self($file);
        }

        public function hasVariable($block, $name)
        {
            return isset($this->values[$block]) && array_key_exists($name, $this->values[$block]);
        }

        public function variable($block, $name)
        {
            return $this->values[$block][$name] ?? null;
        }

        /**
         * Wie im Kernel: gibt die Herkunft zurück. (Dass der echte Aufruf die
         * Werte der Instanz dabei zerstört, fängt das Werkzeug selbst ab.)
         */
        public function groupPlacements()
        {
            return self::$fixtures[$this->file]['placements'] ?? [];
        }
    }
}

if (!class_exists('eZSiteAccess', false)) {
    class eZSiteAccess
    {
        public static function getIni($siteAccess, $file)
        {
            return eZINI::instance($file);
        }
    }
}
