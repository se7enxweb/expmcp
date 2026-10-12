<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * exp_class_write create, export and add_attribute with "fields" and
 * "serialized", against a subclass whose kernel access is in memory: the
 * definition round trip through expMcpDatasetClassCodec, the free-id check
 * before a fixed-id create and the sequence correction after it, the
 * identifier and datatype refusals, and the field checks.
 */
final class ExpMcpClassWriteCreateTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        ExpMcpTestSupport::load();
    }

    protected function setUp(): void
    {
        expMcpClassRoleWriteFixture::reset();
    }

    /** Class 2 "article" exists (with a stale version-1 row of class 40 "draft"). */
    private function tool(): expMcpClassWriteTool
    {
        return new class(...expMcpClassRoleWriteFixture::toolArgs()) extends expMcpClassWriteTool {
            /** @var array<string, array<string, mixed>> */
            public array $classes = [
                'article' => ['id' => 2, 'identifier' => 'article', 'version' => 0, 'remote_id' => 'r-article',
                              'serialized_name_list' => 'a:2:{s:6:"eng-GB";s:7:"Article";s:16:"always-available";s:6:"eng-GB";}',
                              'contentobject_name' => '<title>', 'is_container' => 1],
            ];

            /** @var array<int, array<string, mixed>> raw rows by id, any version */
            public array $rawRows = [
                2  => ['id' => 2, 'identifier' => 'article', 'version' => 0],
                40 => ['id' => 40, 'identifier' => 'draft', 'version' => 1],
            ];

            /** @var array<string, list<string>> */
            public array $attributes = ['article' => ['title', 'body']];

            public ?array $created = null;

            public ?array $stored = null;

            protected function assertMayModifyClasses()
            {
                ExpMcpFakeKernel::$log[] = 'guard:assertMayModifyClasses';
            }

            protected function fetchClass($identifier)
            {
                return isset($this->classes[$identifier]) ? expMcpClassRoleWriteFixture::row($this->classes[$identifier], 'class') : null;
            }

            protected function classRow($id)
            {
                return $this->rawRows[(int)$id] ?? null;
            }

            protected function attributeIdentifiers($class)
            {
                return $this->attributes[$class->attribute('identifier')] ?? [];
            }

            protected function datatypeExists($datatype)
            {
                return in_array($datatype, ['ezstring', 'ezxmltext', 'ezinteger', 'ezselection', 'ezinisetting', 'ezuser'], true);
            }

            protected function availableDatatypes()
            {
                return ['ezstring', 'ezxmltext', 'ezinteger', 'ezselection'];
            }

            protected function exportDefinition($class)
            {
                $attributes = [
                    ['id' => 101, 'identifier' => 'title', 'data_type_string' => 'ezstring', 'placement' => 1,
                     'is_required' => 1, 'is_searchable' => 1, 'can_translate' => 1, 'data_int1' => 255,
                     'serialized_name_list' => 'a:1:{s:6:"eng-GB";s:5:"Title";}'],
                    ['id' => 102, 'identifier' => 'body', 'data_type_string' => 'ezxmltext', 'placement' => 2,
                     'data_int1' => 10],
                ];
                $serialized = [101 => '<attribute datatype="ezstring"><identifier>title</identifier><datatype-parameters/></attribute>'];

                return expMcpDatasetClassCodec::fromRows($this->classes[$class->attribute('identifier')], $attributes,
                                                         [['id' => 1, 'name' => 'Content']], $serialized, ['eng-GB' => 'Article']);
            }

            protected function createFromDefinition(array $definition, array $options)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:createClass(' . ($options['class_id'] ?? 'new') . ')';
                $this->created = ['definition' => $definition, 'options' => $options];
                $ids = [];
                foreach ($definition['attributes'] as $i => $attribute) {
                    $ids[$attribute['identifier']] = 500 + $i;
                }

                return ['class_id' => $options['class_id'] ?? 77, 'attribute_ids' => $ids, 'warnings' => []];
            }

            protected function storeNewAttribute($class, $datatype, array $base, array $fields, array $i18n, $element)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:storeNewAttribute(' . $base['identifier'] . ')';
                $this->stored = compact('datatype', 'base', 'fields', 'i18n', 'element');

                return [601, 3];
            }

            protected function correctSequences(array $tables)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:correctSequences(' . implode(',', $tables) . ')';

                return array_fill_keys($tables, ['max' => 0, 'next' => 0, 'action' => 'test']);
            }
        };
    }

    // ── untrusted definitions ──────────────────────────────────────────────

    public function testCreateRefusesDeniedDatatypesAndObjectPayloads(): void
    {
        $tool = $this->tool();
        $definition = ['format' => expMcpDatasetClassCodec::FORMAT, 'identifier' => 'site_switch',
                       'attributes' => [['identifier' => 'setting', 'data_type_string' => 'ezinisetting']]];
        $denied = $tool->run(action: 'create', class_identifier: 'site_switch', definition: $definition);
        self::assertFalse($denied['performed']);
        self::assertStringContainsString('setting (ezinisetting)', $denied['error']);

        $definition = ['format' => expMcpDatasetClassCodec::FORMAT, 'identifier' => 'plain',
                       'attributes' => [['identifier' => 'title', 'data_type_string' => 'ezstring',
                                         'serialized_name_list' => 'O:8:"stdClass":0:{}']]];
        $object = $tool->run(action: 'create', class_identifier: 'plain', definition: $definition);
        self::assertFalse($object['performed']);
        self::assertStringContainsString('objects are refused', $object['error']);
        self::assertNull($tool->created, 'nothing reached the kernel');
    }

    public function testAddAttributeRefusesDeniedDatatypes(): void
    {
        $tool = $this->tool();
        foreach (['ezuser', 'ezinisetting'] as $datatype) {
            $result = $tool->run(action: 'add_attribute', class_identifier: 'article', attribute_identifier: 'x', datatype: $datatype);
            self::assertArrayNotHasKey('performed', $result);
            self::assertStringContainsString('never added', $result['error'], $datatype);
        }
        self::assertNull($tool->stored);
    }

    // ── export and create ──────────────────────────────────────────────────

    public function testExportReturnsTheCodecDefinitionWithoutWriting(): void
    {
        $result = $this->tool()->run(action: 'export', class_identifier: 'article');

        self::assertTrue($result['read_only']);
        self::assertFalse($result['performed']);
        self::assertSame(2, $result['class_id']);
        $definition = $result['definition'];
        self::assertSame(expMcpDatasetClassCodec::FORMAT, $definition['format']);
        self::assertSame('article', $definition['identifier']);
        self::assertSame(['title', 'body'], array_column($definition['attributes'], 'identifier'));
        self::assertSame([], expMcpDatasetClassCodec::validate($definition));
        self::assertSame([], ExpMcpFakeKernel::mutated());
        self::assertSame([], expMcpClassRoleWriteFixture::$audits);
    }

    public function testExportedDefinitionCreatesACopyUnderAFreeId(): void
    {
        $tool       = $this->tool();
        $definition = $tool->run(action: 'export', class_identifier: 'article')['definition'];
        $definition['identifier'] = 'article_copy';
        $definition['remote_id']  = '';

        $result = $tool->run(action: 'create', class_identifier: 'article_copy', definition: $definition, class_id: 41);

        self::assertTrue($result['performed'], json_encode($result));
        self::assertSame(41, $result['class_id']);
        self::assertSame(['title' => 500, 'body' => 501], $result['attribute_ids']);
        self::assertSame(['ezcontentclass'], array_keys($result['sequences']));

        $options = $tool->created['options'];
        self::assertSame(41, $options['class_id']);
        self::assertFalse($options['preserve_attribute_ids']);
        self::assertTrue($options['use_raw']);
        self::assertSame(42, $options['user_id']);
        self::assertArrayNotHasKey('remote_id', $tool->created['definition'], 'an empty remote_id must leave the kernel to generate one');
        self::assertSame(255, $tool->created['definition']['attributes'][0]['data_int1']);

        // The policy check comes first, the sequences only after the create.
        self::assertLessThan(expMcpClassRoleWriteFixture::at('kernel:createClass'), expMcpClassRoleWriteFixture::at('guard:assertMayModifyClasses'));
        self::assertLessThan(expMcpClassRoleWriteFixture::at('kernel:correctSequences(ezcontentclass)'), expMcpClassRoleWriteFixture::at('kernel:createClass(41)'));
        self::assertSame('class.create', expMcpClassRoleWriteFixture::$audits[0]['action']);
        self::assertTrue(expMcpClassRoleWriteFixture::$audits[0]['details']['preset_id']);
    }

    public function testCreateWithoutClassIdLeavesTheSequencesAlone(): void
    {
        $tool       = $this->tool();
        $definition = $tool->run(action: 'export', class_identifier: 'article')['definition'];
        $definition['identifier'] = 'news';
        $definition['remote_id']  = 'r-news';

        $result = $tool->run(action: 'create', class_identifier: 'news', definition: $definition);

        self::assertTrue($result['performed']);
        self::assertSame(77, $result['class_id']);
        self::assertArrayNotHasKey('sequences', $result);
        self::assertNull($tool->created['options']['class_id']);
        self::assertSame('r-news', $tool->created['definition']['remote_id']);
        self::assertNull(expMcpClassRoleWriteFixture::at('kernel:correctSequences'));
    }

    /** @return iterable<string, array{int, string}> */
    public static function takenIds(): iterable
    {
        yield 'defined class'     => [2, "taken by class 'article' (version 0)"];
        yield 'temporary version' => [40, "taken by class 'draft' (version 1)"];
    }

    #[DataProvider('takenIds')]
    public function testCreateRefusesATakenClassIdOfAnyVersion(int $id, string $message): void
    {
        $definition = ['identifier' => 'news', 'attributes' => [['identifier' => 'title', 'data_type_string' => 'ezstring']]];

        $result = $this->tool()->run(action: 'create', class_identifier: 'news', definition: $definition, class_id: $id);

        self::assertFalse($result['performed']);
        self::assertStringContainsString($message, $result['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    /** @return iterable<string, array{array, string, ?int, string}> */
    public static function refusedCreates(): iterable
    {
        $ok = ['identifier' => 'news', 'attributes' => [['identifier' => 'title', 'data_type_string' => 'ezstring']]];

        yield 'no definition'         => [[], 'news', null, 'create requires'];
        yield 'identifier mismatch'   => [$ok, 'other', null, "must equal the definition's identifier"];
        yield 'identifier exists'     => [['identifier' => 'article'] + $ok, 'article', null, "A class 'article' exists already"];
        yield 'unknown datatype'      => [['identifier' => 'news', 'attributes' => [['identifier' => 'map', 'data_type_string' => 'ezgmaplocation']]],
                                          'news', null, 'map (ezgmaplocation)'];
        yield 'invalid definition'    => [['identifier' => 'News!', 'attributes' => []], 'News!', null, 'not usable'];
        yield 'attribute twice'       => [['identifier' => 'news', 'attributes' => [['identifier' => 'a', 'data_type_string' => 'ezstring'],
                                                                                   ['identifier' => 'a', 'data_type_string' => 'ezstring']]],
                                          'news', null, 'not usable'];
        yield 'zero class id'         => [$ok, 'news', 0, 'positive integer'];
    }

    #[DataProvider('refusedCreates')]
    public function testCreateRefusals(array $definition, string $identifier, ?int $classId, string $message): void
    {
        $result = $this->tool()->run(action: 'create', class_identifier: $identifier, definition: $definition, class_id: $classId);

        self::assertStringContainsString($message, json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        self::assertSame([], ExpMcpFakeKernel::mutated());
        self::assertSame([], expMcpClassRoleWriteFixture::$audits);
    }

    public function testCreateReportsAKernelRefusalAsAnError(): void
    {
        $tool = new class(...expMcpClassRoleWriteFixture::toolArgs()) extends expMcpClassWriteTool {
            protected function assertMayModifyClasses()
            {
            }

            protected function fetchClass($identifier)
            {
                return null;
            }

            protected function datatypeExists($datatype)
            {
                return true;
            }

            protected function createFromDefinition(array $definition, array $options)
            {
                throw new RuntimeException('A class with this remote_id exists already.');
            }
        };

        $result = $tool->run(action: 'create', class_identifier: 'news', definition: [
            'identifier' => 'news', 'remote_id' => 'r-article', 'attributes' => [['identifier' => 'title', 'data_type_string' => 'ezstring']],
        ]);

        self::assertSame('A class with this remote_id exists already.', $result['error']);
        self::assertSame([], expMcpClassRoleWriteFixture::$audits);
    }

    // ── add_attribute with fields and serialized ───────────────────────────

    public function testAddAttributeHandsTheTypedFieldsToTheKernel(): void
    {
        $tool   = $this->tool();
        $result = $tool->run(action: 'add_attribute', class_identifier: 'article', attribute_identifier: 'rating',
                             datatype: 'ezinteger', name: 'Rating', fields: [
                                 'data_int1' => '1', 'data_int2' => 5, 'data_float1' => '0.5', 'data_text5' => 'x',
                                 'is_searchable' => 'false', 'can_translate' => true, 'category' => 'meta', 'placement' => 1,
                                 'data_text_i18n' => ['eng-GB' => 'Default', 'ger-DE' => 'Vorgabe'], 'data_int3' => null,
                             ]);

        self::assertTrue($result['performed'], json_encode($result));
        self::assertSame(601, $result['attribute_id']);
        self::assertSame(3, $result['objects_initialised']);
        $stored = $tool->stored;
        self::assertSame(['data_int1' => 1, 'data_int2' => 5, 'data_float1' => 0.5, 'data_text5' => 'x', 'is_searchable' => 0,
                          'can_translate' => 1, 'category' => 'meta', 'placement' => 1], $stored['fields']);
        self::assertSame(['eng-GB' => 'Default', 'ger-DE' => 'Vorgabe'], $stored['i18n']);
        self::assertSame(3, $stored['base']['placement'], 'the default placement is after the existing attributes');
        self::assertSame('Rating', $stored['base']['name']);
        self::assertNull($stored['element']);
        self::assertSame('class.add_attribute', expMcpClassRoleWriteFixture::$audits[0]['action']);
        self::assertContains('data_text_i18n', expMcpClassRoleWriteFixture::$audits[0]['details']['fields']);
    }

    public function testAddAttributeWithoutFieldsKeepsTheOldBehaviour(): void
    {
        $tool   = $this->tool();
        $result = $tool->run(action: 'add_attribute', class_identifier: 'article', attribute_identifier: 'teaser', datatype: 'ezstring');

        self::assertTrue($result['performed']);
        self::assertArrayNotHasKey('fields', $result);
        self::assertSame([], $tool->stored['fields']);
        self::assertSame('teaser', $tool->stored['base']['name']);
    }

    public function testAddAttributeAppliesASerializedElement(): void
    {
        $xml = '<attribute datatype="ezselection"><identifier>colour</identifier><datatype-parameters>'
             . '<options><option id="0" name="red"/></options></datatype-parameters></attribute>';
        $tool   = $this->tool();
        $result = $tool->run(action: 'add_attribute', class_identifier: 'article', attribute_identifier: 'colour',
                             datatype: 'ezselection', serialized: $xml);

        self::assertTrue($result['serialized_applied']);
        self::assertInstanceOf(DOMElement::class, $tool->stored['element']);
        self::assertSame('attribute', $tool->stored['element']->nodeName);
        self::assertTrue(expMcpClassRoleWriteFixture::$audits[0]['details']['serialized']);
    }

    /** @return iterable<string, array{array, ?string, string}> */
    public static function refusedAttributes(): iterable
    {
        yield 'unknown field'         => [['data_int9' => 1], null, "Unknown attribute field 'data_int9'"];
        yield 'is_required in fields' => [['is_required' => 1], null, "Unknown attribute field 'is_required'"];
        yield 'int not an int'        => [['data_int1' => 'abc'], null, "'data_int1' must be an integer"];
        yield 'int is a bool'         => [['data_int1' => true], null, "'data_int1' must be an integer"];
        yield 'float not a number'    => [['data_float2' => 'pi'], null, "'data_float2' must be a number"];
        yield 'flag not a boolean'    => [['is_searchable' => 'maybe'], null, "'is_searchable' must be a boolean"];
        yield 'text too long'         => [['data_text1' => str_repeat('x', 51)], null, "'data_text1' holds at most 50"];
        yield 'category too long'     => [['category' => str_repeat('x', 26)], null, "'category' holds at most 25"];
        yield 'text not a string'     => [['data_text4' => ['a']], null, "'data_text4' must be a string"];
        yield 'placement zero'        => [['placement' => 0], null, "'placement' must be 1 or more"];
        yield 'bad i18n locale'       => [['data_text_i18n' => ['english' => 'x']], null, 'locale (e.g. eng-GB)'];
        yield 'i18n and serialized'   => [['data_text_i18n' => 'x', 'serialized_data_text' => 'a:0:{}'], null, 'not both'];
        yield 'serialized not xml'    => [[], 'not xml', 'not an <attribute> element'];
        yield 'serialized other tag'  => [[], '<class/>', 'not an <attribute> element'];
        yield 'serialized other type' => [[], '<attribute datatype="ezxmltext"><datatype-parameters/></attribute>', "datatype 'ezxmltext', not 'ezstring'"];
        yield 'serialized unsupported' => [[], '<attribute datatype="ezstring" unsupported="true"/>', 'could not serialize'];
    }

    #[DataProvider('refusedAttributes')]
    public function testAddAttributeRefusesBadFields(array $fields, ?string $serialized, string $message): void
    {
        $result = $this->tool()->run(action: 'add_attribute', class_identifier: 'article', attribute_identifier: 'extra',
                                     datatype: 'ezstring', fields: $fields, serialized: $serialized);

        self::assertStringContainsString($message, (string)($result['error'] ?? ''));
        self::assertSame([], ExpMcpFakeKernel::mutated());
        self::assertSame([], expMcpClassRoleWriteFixture::$audits);
    }

    public function testAddAttributeRefusesATakenIdentifierAndAnUnknownDatatype(): void
    {
        $tool = $this->tool();

        self::assertStringContainsString("already has an attribute 'title'",
            $tool->run(action: 'add_attribute', class_identifier: 'article', attribute_identifier: 'title', datatype: 'ezstring')['error']);
        $unknown = $tool->run(action: 'add_attribute', class_identifier: 'article', attribute_identifier: 'map', datatype: 'ezgmaplocation');
        self::assertStringContainsString("Unknown datatype 'ezgmaplocation'", $unknown['error']);
        self::assertContains('ezstring', $unknown['available']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testNormaliseFieldsIsKernelFree(): void
    {
        $out = expMcpClassWriteTool::normaliseFields(['data_int4' => '-3', 'data_text_i18n' => 'Plain', 'data_float4' => 2]);

        self::assertSame(['data_int4' => -3, 'data_float4' => 2.0], $out['fields']);
        self::assertSame(['' => 'Plain'], $out['i18n']);
    }

    public function testSchemaListsTheNewActionsAndParameters(): void
    {
        $schema = expMcpClassWriteTool::inputSchema();

        self::assertContains('create', $schema['properties']['action']['enum']);
        self::assertContains('export', $schema['properties']['action']['enum']);
        foreach (['definition' => 'object', 'class_id' => 'integer', 'fields' => 'object', 'serialized' => 'string'] as $name => $type) {
            self::assertSame($type, $schema['properties'][$name]['type'], $name);
        }
        self::assertStringContainsString('exp_class_describe', expMcpClassWriteTool::description());
    }
}
