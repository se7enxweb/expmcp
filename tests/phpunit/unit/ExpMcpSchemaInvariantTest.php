<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * What holds for every native tool, from the table the server registers
 * from: a closed object schema whose required names exist, annotations that
 * never call a write tool read-only, and the same tools as the factory
 * registers, the admin catalog lists and the contract tests.
 */
final class ExpMcpSchemaInvariantTest extends TestCase
{
    protected function setUp(): void
    {
        ExpMcpTestSupport::load();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function toolNames(): iterable
    {
        require_once dirname(__DIR__, 3) . '/classes/expmcptooltable.php';
        foreach (expMcpToolTable::names() as $name) {
            yield $name => [$name];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('toolNames')]
    public function testSchemaIsAClosedObjectWithKnownRequiredNames(string $name): void
    {
        $schema = json_decode((string) json_encode(expMcpToolTable::schema($name, 25, 200)), true);

        self::assertSame('object', $schema['type'] ?? null, "{$name}: schema type");
        self::assertFalse($schema['additionalProperties'] ?? null, "{$name}: additionalProperties must be false");
        $properties = array_keys((array) ($schema['properties'] ?? []));
        foreach ((array) ($schema['required'] ?? []) as $required) {
            self::assertContains($required, $properties, "{$name}: required '{$required}' is not a property");
        }
        self::assertNotSame('', trim(expMcpToolTable::description($name)), "{$name}: no description");

        if (isset($schema['properties']['limit']) && ($schema['properties']['limit']['type'] ?? null) === 'integer') {
            self::assertSame(1, $schema['properties']['limit']['minimum'] ?? null, "{$name}: limit minimum");
            // A tool may set a tighter bound of its own; never a wider one.
            $maximum = $schema['properties']['limit']['maximum'] ?? null;
            $default = $schema['properties']['limit']['default'] ?? null;
            self::assertIsInt($maximum, "{$name}: limit maximum");
            self::assertLessThanOrEqual(200, $maximum, "{$name}: limit maximum above MaxLimit");
            self::assertIsInt($default, "{$name}: limit default");
            self::assertGreaterThanOrEqual(1, $default, "{$name}: limit default");
            self::assertLessThanOrEqual($maximum, $default, "{$name}: limit default above the maximum");
        }
        if (isset($schema['properties']['offset']) && ($schema['properties']['offset']['type'] ?? null) === 'integer') {
            self::assertSame(0, $schema['properties']['offset']['minimum'] ?? null, "{$name}: offset minimum");
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('toolNames')]
    public function testAnnotationsAreComplete(string $name): void
    {
        $hints = expMcpToolTable::annotations($name);

        self::assertNotSame('', $hints['title'], "{$name}: title");
        foreach (['readOnlyHint', 'destructiveHint', 'idempotentHint', 'openWorldHint'] as $key) {
            self::assertIsBool($hints[$key], "{$name}: {$key}");
        }
        self::assertFalse($hints['openWorldHint'], "{$name}: acts on this installation only");
        if (expMcpToolTable::isWrite($name)) {
            self::assertFalse($hints['readOnlyHint'], "{$name} writes and must not claim readOnlyHint");
        } else {
            self::assertFalse($hints['destructiveHint'], "{$name} only reads and cannot be destructive");
        }
    }

    /**
     * Count and number arguments carry the bounds the tool applies, so a
     * client sees them and the SDK refuses a value outside before the tool
     * runs.
     *
     * @return iterable<string, array{string, string, int|null, int|null, int|null}>
     */
    public static function boundedIntegers(): iterable
    {
        yield 'log lines'          => ['exp_log_tail', 'lines', 1, 1000, 50];
        yield 'value length'       => ['exp_content_get', 'max_value_length', 1, 100000, 2000];
        yield 'query depth'        => ['exp_content_query', 'depth', 0, null, 0];
        yield 'version to restore' => ['exp_content_meta_write', 'version', 1, 2147483647, null];
        yield 'node priority'      => ['exp_location_write', 'priority', -2147483648, 2147483647, null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('boundedIntegers')]
    public function testIntegerArgumentsAreBounded(string $tool, string $property, ?int $min, ?int $max, ?int $default): void
    {
        $definition = expMcpToolTable::schema($tool, 25, 200)['properties'][$property] ?? null;
        self::assertIsArray($definition, "{$tool}.{$property} is missing");
        self::assertSame('integer', $definition['type']);
        self::assertSame($min, $definition['minimum'] ?? null, 'minimum');
        self::assertSame($max, $definition['maximum'] ?? null, 'maximum');
        self::assertSame($default, $definition['default'] ?? null, 'default');
    }

    /**
     * An action whose kernel class is missing is not advertised: the unit
     * environment has neither consistency report, so the enums are trimmed;
     * where a class exists, its action stays.
     */
    public function testActionsWithoutTheirPartAreNotAdvertised(): void
    {
        $db     = expMcpToolTable::schema('exp_db_schema')['properties']['action']['enum'];
        $system = expMcpToolTable::schema('exp_system_check')['properties']['action']['enum'];

        self::assertSame(['tables', 'table'], array_values(array_diff($db, ['diff'])));
        self::assertSame(class_exists('expSchemaConsistencyReport'), in_array('diff', $db, true));
        self::assertSame(class_exists('expFileConsistencyReport'), in_array('files', $system, true));
        self::assertSame(class_exists('expSchemaConsistencyReport'), in_array('schema', $system, true));
        self::assertContains('php', $system);
        self::assertContains('translations', $system);
    }

    /** A tool without arguments lists "properties" as {} in the admin catalog and tools.php --json, never []. */
    public function testCatalogKeepsEmptyPropertiesAnObject(): void
    {
        require_once dirname(__DIR__, 3) . '/classes/admin/expmcptoolcatalog.php';
        $emptyObjects = new ReflectionMethod('expMcpToolCatalog', 'emptyObjects');
        $decoded      = json_decode('{"type":"object","properties":{},"items":{"properties":{}}}', true);

        self::assertSame(
            '{"type":"object","properties":{},"items":{"properties":{}}}',
            json_encode($emptyObjects->invoke(null, $decoded))
        );
        self::assertSame(
            '{"properties":{"a":{"type":"string"}}}',
            json_encode($emptyObjects->invoke(null, ['properties' => ['a' => ['type' => 'string']]]))
        );
    }

    public function testEnumsOfTheTableReachTheSchema(): void
    {
        $access = expMcpToolTable::schema('exp_access_check');
        self::assertContains('read', $access['properties']['function']['enum']);
        $audit = expMcpToolTable::schema('exp_audit');
        self::assertContains('access', $audit['properties']['channel']['enum']);
        self::assertContains('warning', $audit['properties']['severity']['enum']);
    }

    public function testTrashAndJobToolsAreSplitIntoReadAndWrite(): void
    {
        self::assertSame(['list'], expMcpToolTable::schema('exp_trash')['properties']['action']['enum']);
        self::assertSame(['restore', 'purge', 'purge_all'], expMcpToolTable::schema('exp_trash_write')['properties']['action']['enum']);
        self::assertSame(['list', 'status'], expMcpToolTable::schema('exp_content_job')['properties']['action']['enum']);
        self::assertSame(['cancel'], expMcpToolTable::schema('exp_content_job_write')['properties']['action']['enum']);
        self::assertFalse(expMcpToolTable::isWrite('exp_trash'));
        self::assertTrue(expMcpToolTable::isWrite('exp_trash_write'));
        self::assertTrue(expMcpToolTable::annotations('exp_trash_write')['destructiveHint']);
        self::assertTrue(expMcpToolTable::isWrite('exp_content_job_write'));
    }

    public function testTableEqualsFactoryRegistrationsAndContract(): void
    {
        $dir    = dirname(__DIR__, 3);
        $source = (string) file_get_contents($dir . '/classes/expmcpserverfactory.php');
        preg_match_all("/\\\$this->addTool\\(.*?name:\\s*'([a-z_]+)'/s", $source, $m);
        $factory = $m[1];
        $table   = expMcpToolTable::names();
        sort($factory);
        sort($table);
        self::assertSame($table, $factory, 'the factory registers other tools than expMcpToolTable lists');

        // Read tools in registerReadOnlyTools, write tools in registerWriteTools.
        $writeStart = (int) strpos($source, 'private function registerWriteTools(');
        foreach (expMcpToolTable::names() as $name) {
            $at = strpos($source, "name: '{$name}'");
            self::assertSame(expMcpToolTable::isWrite($name), $at > $writeStart, "{$name} is registered on the wrong side of the write gate");
        }

        $contract = json_decode((string) file_get_contents($dir . '/tests/acceptance-cases.json'), true);
        foreach ($contract['tools'] as $name => $spec) {
            self::assertTrue(expMcpToolTable::has($name), "the contract names {$name}, the table does not");
            self::assertSame($spec['mode'] === 'write', expMcpToolTable::isWrite($name), "{$name}: contract mode and table disagree");
            self::assertSame(!empty($spec['alias']), expMcpToolSelection::legacyName($name) !== null, "{$name}: alias flag");
        }
        self::assertCount(count($contract['tools']), expMcpToolTable::names());
    }

    public function testCatalogReadsTheTableNotTheFactorySource(): void
    {
        $catalog = (string) file_get_contents(dirname(__DIR__, 3) . '/classes/admin/expmcptoolcatalog.php');
        self::assertStringNotContainsString('expmcpserverfactory.php', $catalog);
        self::assertStringNotContainsString('preg_match_all', $catalog);
        self::assertStringContainsString('expMcpToolTable::names()', $catalog);
        self::assertStringContainsString('expMcpToolTable::schema(', $catalog);
        self::assertStringContainsString('expMcpToolTable::annotations(', $catalog);
        self::assertStringContainsString('expMcpToolTable::missingFeature(', $catalog);
    }

    public function testFeatureNamesOfTheTableExist(): void
    {
        foreach (expMcpToolTable::names() as $name) {
            $feature = expMcpToolTable::entry($name)['feature'];
            if ($feature !== null) {
                self::assertArrayHasKey($feature, expMcpToolBase::FEATURES, "{$name} needs the unknown feature {$feature}");
            }
        }
        self::assertFalse(expMcpToolBase::featureAvailable('no_such_feature'));
    }
}
