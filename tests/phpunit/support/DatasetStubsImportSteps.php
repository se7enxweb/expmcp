<?php
/**
 * Fakes for the dataset import step machine tests (importer, steps, remap,
 * INI override, extra tables). They carry their own names and never stand
 * in for a kernel class.
 */

declare(strict_types=1);

$expmcpStepsRoot = dirname(__DIR__, 3) . '/classes/dataset/';
foreach (['expmcpdatasetidallocator.php', 'expmcpdatasetimportcontext.php', 'expmcpdatasetpreflight.php',
          'expmcpdatasetremap.php', 'expmcpdatasetinioverride.php', 'expmcpdatasettableimporter.php',
          'steps/expmcpdatasetstep.php', 'steps/expmcpdatasetsteptree.php', 'steps/expmcpdatasetsteprelations.php',
          'steps/expmcpdatasetsteproles.php', 'steps/expmcpdatasetsteptables.php', 'steps/expmcpdatasetstepfinish.php',
          'expmcpdatasetimporter.php'] as $expmcpStepsFile) {
    require_once $expmcpStepsRoot . $expmcpStepsFile;
}
unset($expmcpStepsRoot, $expmcpStepsFile);

if (!class_exists('expMcpDatasetStepsFakeDb', false)) {
    /**
     * eZDB look-alike for the extra-table importer: records every statement,
     * answers COUNT(*) queries from a callback.
     */
    final class expMcpDatasetStepsFakeDb
    {
        public string $type = 'mysql';

        /** @var string[] */
        public array $queries = [];

        /** @var string[]|null */
        public ?array $tables = null;

        /** @var callable|null function (string $sql): int */
        public $counter = null;

        public int $begins = 0;

        public int $commits = 0;

        public int $rollbacks = 0;

        public ?int $maxNotification = 0;

        public function databaseName()
        {
            return $this->type;
        }

        public function relationList()
        {
            return $this->tables;
        }

        public function escapeString($value)
        {
            return str_replace(["\\", "'"], ["\\\\", "\\'"], (string)$value);
        }

        public function arrayQuery($sql)
        {
            $this->queries[] = $sql;
            if (str_starts_with($sql, 'SELECT MAX(id) AS max_id FROM eznotificationevent')) {
                return [['max_id' => $this->maxNotification]];
            }
            if (str_starts_with($sql, 'SELECT COUNT(*) AS c')) {
                return [['c' => $this->counter !== null ? (int)($this->counter)($sql) : 0]];
            }
            return [];
        }

        public function query($sql)
        {
            $this->queries[] = $sql;
            return true;
        }

        public function begin()
        {
            $this->begins++;
        }

        public function commit()
        {
            $this->commits++;
        }

        public function rollback()
        {
            $this->rollbacks++;
        }

        /** @return string[] statements that write */
        public function writes(): array
        {
            return array_values(array_filter($this->queries, static function ($q) {
                return (bool)preg_match('/^(INSERT|UPDATE|DELETE)/', $q);
            }));
        }
    }
}

if (!class_exists('expMcpDatasetStepsFakePackage', false)) {
    /**
     * The parts of expMcpDatasetPackageReader the importer and the pure step
     * helpers use, over plain arrays.
     */
    final class expMcpDatasetStepsFakePackage
    {
        /** @param array<string, mixed> $json relative path => decoded content */
        public function __construct(public array $json = [], public array $inventoryData = [], public string $dir = '/nonexistent')
        {
        }

        public function inventory()
        {
            return $this->inventoryData + ['objects' => [], 'nodes' => [], 'classes' => [], 'sections' => [],
                                           'languages' => [], 'state_groups' => [], 'states' => [], 'roles' => [],
                                           'datatypes' => []];
        }

        public function readJson($relative, $default = null)
        {
            return array_key_exists($relative, $this->json) ? $this->json[$relative] : $default;
        }

        public function directory()
        {
            return $this->dir;
        }

        public function objectIds()
        {
            return array_keys($this->inventory()['objects']);
        }
    }
}

if (!class_exists('expMcpDatasetStepsFakeStep', false)) {
    /**
     * A step that records its calls and answers from a script of results.
     */
    final class expMcpDatasetStepsFakeStep implements expMcpDatasetStep
    {
        /** @var array<int, array{budget: mixed}> */
        public array $calls = [];

        /** @param array<int, mixed> $answers one per call; the last one repeats */
        public function __construct(public int $number, public array $answers = [], public ?Throwable $throw = null,
                                    public ?Closure $effect = null)
        {
        }

        public function run(expMcpDatasetImportContext $context, $budgetSeconds = null)
        {
            $this->calls[] = ['budget' => $budgetSeconds];
            if ($this->effect !== null) {
                ($this->effect)($context);
            }
            if ($this->throw !== null) {
                throw $this->throw;
            }
            $index = min(count($this->calls) - 1, count($this->answers) - 1);
            return $this->answers === []
                ? ['step' => $this->number, 'done' => true, 'counts' => ['ran' => 1], 'warnings' => []]
                : $this->answers[$index];
        }
    }
}

if (!class_exists('expMcpDatasetStepsFakeAudit', false)) {
    final class expMcpDatasetStepsFakeAudit
    {
        /** @var array<int, array{action: string, details: array}> */
        public array $records = [];

        public function record($action, array $details)
        {
            $this->records[] = ['action' => $action, 'details' => $details];
            return $details;
        }
    }
}
