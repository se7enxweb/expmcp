<?php
/**
 * Fakes for the dataset import core tests (allocator, preflight). They
 * carry their own names and never stand in for a kernel class, so they
 * cannot shadow the kernel stubs of the other support files, whatever the
 * order the bootstrap loads them in.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/classes/dataset/expmcpdatasetpreflight.php';

if (!class_exists('expMcpDatasetImportFakeDb', false)) {
    /**
     * eZDB look-alike: records queries, answers MAX() from a table => max map.
     */
    final class expMcpDatasetImportFakeDb
    {
        public string $type;

        /** @var array<string, int> */
        public array $max = [];

        /** @var string[] */
        public array $queries = [];

        public int $transactions = 0;

        /** @var array<string, int> current AUTO_INCREMENT per table (MySQL) */
        public array $autoIncrement = [];

        public string $version = '8.0.36';

        public function __construct(string $type = 'mysql', array $max = [])
        {
            $this->type = $type;
            $this->max  = $max;
        }

        public function databaseName()
        {
            return $this->type;
        }

        public function transactionCounter()
        {
            return $this->transactions;
        }

        public function arrayQuery($sql)
        {
            $this->queries[] = $sql;
            if (preg_match('/^SELECT MAX\((\w+)\) AS max_id FROM (\w+)$/', $sql, $m)) {
                return [['max_id' => $this->max[$m[2]] ?? null]];
            }
            if (preg_match("/information_schema\.TABLES .*TABLE_NAME = '(\w+)'/", $sql, $m)) {
                return [['next_id' => $this->autoIncrement[$m[1]] ?? null]];
            }
            if (preg_match("/^SHOW TABLE STATUS LIKE '(\w+)'$/", $sql, $m)) {
                return [['Name' => $m[1], 'Auto_increment' => $this->autoIncrement[$m[1]] ?? null]];
            }
            if ($sql === 'SELECT VERSION() AS v') {
                return [['v' => $this->version]];
            }
            return [];
        }

        public function query($sql)
        {
            $this->queries[] = $sql;
            return true;
        }

        public function escapeString($value)
        {
            return addslashes((string)$value);
        }
    }
}

if (!class_exists('expMcpDatasetImportFakePostgresDb', false)) {
    final class expMcpDatasetImportFakePostgresDb
    {
        public int $correctCalls = 0;

        /** @var string[] */
        public array $queries = [];

        public function databaseName()
        {
            return 'postgresql';
        }

        public function correctSequenceValues()
        {
            $this->correctCalls++;
            return true;
        }

        /** @var array<string, int> last_value per sequence */
        public array $lastValue = [];

        public function arrayQuery($sql)
        {
            $this->queries[] = $sql;
            if (preg_match("/^SELECT setval\( '(\w+)', GREATEST\( \( SELECT COALESCE\( MAX\( \w+ \), 0 \) FROM \w+ \), \( SELECT last_value FROM \w+ \), 1 \) \) AS next_value$/", $sql, $m)) {
                $this->lastValue[$m[1]] = max(7, $this->lastValue[$m[1]] ?? 1, 1);
                return [['next_value' => $this->lastValue[$m[1]]]];
            }
            if (preg_match('/^SELECT last_value, is_called FROM (\w+)$/', $sql, $m)) {
                return [['last_value' => $this->lastValue[$m[1]] ?? 1, 'is_called' => isset($this->lastValue[$m[1]]) ? 't' : 'f']];
            }
            return [['max_id' => 7]];
        }

        public function query($sql)
        {
            $this->queries[] = $sql;
            return true;
        }
    }
}

if (!class_exists('expMcpDatasetImportFakeProbe', false)) {
    /**
     * Target probe over plain arrays: kind => array( id => key ).
     */
    final class expMcpDatasetImportFakeProbe implements expMcpDatasetTargetProbe
    {
        public string $type = 'mysql';

        /** @var array<string, array<int, string>> */
        public array $records = [];

        /** @var array<int, string> */
        public array $languageList = [2 => 'eng-GB'];

        /** @var int[] */
        public array $objectIds = [1, 4, 10, 11, 12, 13, 14, 41, 42, 45, 49, 50, 51, 52, 54, 56];

        /** @var string[] */
        public array $datatypes = ['ezstring', 'eztext', 'ezxmltext', 'ezimage', 'ezuser'];

        /** @var string[] */
        public array $triggers = [];

        public ?int $free = null;

        public function databaseType()
        {
            return $this->type;
        }

        public function keysById($kind, array $ids)
        {
            $out = [];
            foreach ($ids as $id) {
                if (isset($this->records[$kind][$id])) {
                    $out[$id] = $this->records[$kind][$id];
                }
            }
            return $out;
        }

        public function idsByKey($kind, array $keys)
        {
            $out = [];
            foreach ($this->records[$kind] ?? [] as $id => $key) {
                if (in_array($key, $keys, true)) {
                    $out[$key] = $id;
                }
            }
            return $out;
        }

        public function objectCountExcluding(array $ids)
        {
            return count(array_diff($this->objectIds, $ids));
        }

        public function languages()
        {
            return $this->languageList;
        }

        public function missingDatatypes(array $datatypes)
        {
            return array_values(array_diff($datatypes, $this->datatypes));
        }

        public function activeTriggers()
        {
            return $this->triggers;
        }

        public function freeBytes()
        {
            return $this->free;
        }
    }
}
