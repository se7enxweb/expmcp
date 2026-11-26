<?php
/**
 * Stubs of the dataset rule file, INI resolver, run and audit tests: an
 * eZINI-like object with a fixed set of values and groups, and a logger that
 * keeps its records.
 */

declare(strict_types=1);

if (!class_exists('ExpMcpDatasetFakeIni', false)) {
    final class ExpMcpDatasetFakeIni
    {
        /** @param array<string, array<string, mixed>> $values */
        public function __construct(private array $values)
        {
        }

        public function hasVariable($block, $name)
        {
            return isset($this->values[$block]) && array_key_exists($name, $this->values[$block]);
        }

        public function variable($block, $name)
        {
            return $this->values[$block][$name] ?? null;
        }

        public function groups()
        {
            return $this->values;
        }
    }
}

if (!class_exists('ExpMcpDatasetMemoryLogger', false)) {
    final class ExpMcpDatasetMemoryLogger extends \Psr\Log\AbstractLogger
    {
        /** @var array<int, array{level: string, message: string, context: array}> */
        public array $records = [];

        public function log($level, $message, array $context = []): void
        {
            $this->records[] = ['level' => (string)$level, 'message' => (string)$message, 'context' => $context];
        }
    }
}
