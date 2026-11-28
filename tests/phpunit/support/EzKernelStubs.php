<?php
/**
 * Stubs of the kernel classes that expmcp tools touch on the paths tested
 * here. Only what would come from the installation is faked: resolved INI
 * values and their origin. The tool itself runs for real.
 *
 * A "file" is an entry in eZINI::$fixtures:
 *   'site.ini' => array(
 *       'values'     => array( 'Block' => array( 'Name' => 'Value' ) ),
 *       'placements' => array( 'Block' => array( 'Name' => 'settings/site.ini' ) ),
 *       'files'      => array( '/abs/settings/site.ini', ... ),   // optional
 *   )
 *
 * 'files' is what findInputFiles() hands back: the files read, in load order.
 */

declare(strict_types=1);

if (!class_exists('eZINI', false)) {
    class eZINI
    {
        /** @var array<string, array{values?: array, placements?: array}> */
        public static array $fixtures = [];

        /** How often findInputFiles() was asked, i.e. how often files were read from disk. */
        public static int $inputFileCalls = 0;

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
            self::$fixtures       = [];
            self::$instances      = [];
            self::$inputFileCalls = 0;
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
         * As in the kernel: returns the origin. (That the real call destroys
         * the instance's values in the process is handled by the tool itself.)
         */
        public function groupPlacements()
        {
            return self::$fixtures[$this->file]['placements'] ?? [];
        }

        public function findInputFiles(&$inputFiles, &$iniFile)
        {
            self::$inputFileCalls++;
            $inputFiles = self::$fixtures[$this->file]['files'] ?? [];
            $iniFile    = $this->file;
        }
    }
}

if (!class_exists('eZSiteAccess', false)) {
    class eZSiteAccess
    {
        /** What current() answers; null as without a loaded siteaccess. */
        public static ?array $current = null;

        public static function current()
        {
            return self::$current;
        }

        public static function getIni($siteAccess, $file)
        {
            return eZINI::instance($file);
        }
    }
}
