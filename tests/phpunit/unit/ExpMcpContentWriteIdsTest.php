<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * exp_content_write create with fixed ids and serialized values, against a
 * subclass whose kernel access (class lookup, id checks, the two create
 * paths) is recorded: the ids are checked free before the policy and the
 * write, a missing one of the two is the next free id, values are checked
 * before anything is written, and rejected values come back as "errors"
 * with "performed": false and nothing audited.
 */
final class ExpMcpContentWriteIdsTest extends TestCase
{
    private const XML_STRING = '<ezobject:attribute xmlns:ezobject="http://ez.no/object/" type="ezstring"><string>Hello</string></ezobject:attribute>';

    public static function setUpBeforeClass(): void
    {
        ExpMcpTestSupport::load();
    }

    protected function setUp(): void
    {
        expMcpStructureWriteFixture::reset();
        ExpMcpFakeKernel::node(2, 1, 1, ['depth' => 1, 'path_string' => '/1/2/']);
    }

    /**
     * Class folder (name: ezstring, body: ezxmltext, count: ezinteger).
     * Objects 1 and 57 exist, nodes 2 and 60; the next free ids are 58 and
     * 61. $rejectWith makes the create paths answer with rejected values.
     */
    private function tool(?array $rejectWith = null): expMcpContentWriteTool
    {
        $tool = new class(...expMcpStructureWriteFixture::toolArgs(true)) extends expMcpContentWriteTool {
            public ?array $rejectWith = null;

            /** @var list<array> */
            public array $calls = [];

            protected function contentClass($identifier)
            {
                if ($identifier !== 'folder') {
                    return null;
                }
                $class = new eZContentClass();
                $class->setAttribute('identifier', 'folder');
                $class->setAttribute('sort_field', 1);
                $class->setAttribute('sort_order', 1);

                return $class;
            }

            protected function classAttributeTypes(eZContentClass $class)
            {
                return ['name' => 'ezstring', 'body' => 'ezxmltext', 'count' => 'ezinteger'];
            }

            protected function languageRefusal($locale)
            {
                return $locale === 'eng-GB' ? null : "Language '{$locale}' is not a language of this installation.";
            }

            protected function objectRemoteIdTaken($remoteId)
            {
                return $remoteId === 'taken-remote';
            }

            protected function idTaken($kind, $id)
            {
                return in_array((int)$id, $kind === 'object' ? [1, 57] : [2, 60], true);
            }

            protected function nextFreeId($kind)
            {
                return $kind === 'object' ? 58 : 61;
            }

            protected function createThroughKernel(eZContentObjectTreeNode $parentNode, eZContentClass $class, array $values, $format,
                                                   $language, $remoteId)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:createThroughKernel';
                $this->calls[] = ['kernel', $values, $format, $language, $remoteId];

                return $this->rejectWith !== null
                    ? ['rejected' => $this->rejectWith]
                    : ['object_id' => 70, 'node_id' => 71, 'name' => 'Hello', 'remote_id' => 'r70'];
            }

            protected function createWithFixedIds(eZContentObjectTreeNode $parentNode, eZContentClass $class, array $values, $format,
                                                  $language, $remoteId, $objectId, $nodeId)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:createWithFixedIds(' . $objectId . ',' . $nodeId . ')';
                $this->calls[] = ['fixed', $values, $format, $language, $remoteId, $objectId, $nodeId];

                return $this->rejectWith !== null
                    ? ['rejected' => $this->rejectWith]
                    : ['object_id' => $objectId, 'node_id' => $nodeId, 'name' => 'Hello', 'remote_id' => 'r' . $objectId,
                       'sequences' => ['ezcontentobject' => ['action' => 'auto_increment']]];
            }
        };
        $tool->rejectWith = $rejectWith;

        return $tool;
    }

    private function create(expMcpContentWriteTool $tool, array $args): array
    {
        return $tool->run(...['action' => 'create', 'parent_node_id' => 2, 'class_identifier' => 'folder', 'language' => 'eng-GB'] + $args);
    }

    // ── fixed ids ──────────────────────────────────────────────────────────

    public function testFreeIdsGoThroughTheFixedIdPath(): void
    {
        $tool   = $this->tool();
        $result = $this->create($tool, ['object_id' => 500, 'node_id' => 600, 'attributes' => ['name' => 'Hello']]);

        self::assertTrue($result['performed']);
        self::assertSame(500, $result['object_id']);
        self::assertSame(600, $result['node_id']);
        self::assertSame(['object_id' => 500, 'node_id' => 600, 'next_free' => []], $result['fixed_ids']);
        self::assertArrayHasKey('sequences', $result);
        self::assertSame(['fixed', ['name' => 'Hello'], 'string', 'eng-GB', null, 500, 600], $tool->calls[0]);
        self::assertSame([
            'guard:assertCanCreate(2,eng-GB)',
            'kernel:createWithFixedIds(500,600)',
            'guard:audit(content.create)',
            'guard:invalidate(500)',
        ], ExpMcpFakeKernel::$log);
        self::assertTrue(expMcpStructureWriteFixture::$audits[0]['details']['fixed_ids']);
    }

    /** @return iterable<string, array{array, int, int, list<string>}> */
    public static function oneId(): iterable
    {
        yield 'object id only' => [['object_id' => 500], 500, 61, ['node_id']];
        yield 'node id only'   => [['node_id' => 600], 58, 600, ['object_id']];
    }

    #[DataProvider('oneId')]
    public function testTheOtherIdIsTheNextFreeOne(array $ids, int $object, int $node, array $nextFree): void
    {
        $result = $this->create($this->tool(), $ids + ['attributes' => ['name' => 'Hello']]);

        self::assertTrue($result['performed']);
        self::assertSame($nextFree, $result['fixed_ids']['next_free']);
        self::assertSame(["kernel:createWithFixedIds({$object},{$node})"], expMcpStructureWriteFixture::kernelCalls());
    }

    /** @return iterable<string, array{array, string}> */
    public static function takenOrInvalid(): iterable
    {
        yield 'taken object id' => [['object_id' => 57], 'Object id 57 is taken; refusing to overwrite it'];
        yield 'taken node id'   => [['node_id' => 60], 'Node id 60 is taken'];
        yield 'zero object id'  => [['object_id' => 0], '"object_id" must be a positive integer'];
        yield 'taken remote id' => [['object_id' => 500, 'remote_id' => 'taken-remote'], "remote_id 'taken-remote' exists already"];
    }

    #[DataProvider('takenOrInvalid')]
    public function testTakenIdsAreRefusedBeforeThePolicyAndTheWrite(array $args, string $message): void
    {
        $result = $this->create($this->tool(), $args + ['attributes' => ['name' => 'Hello']]);

        self::assertStringContainsString($message, $result['error']);
        self::assertSame([], ExpMcpFakeKernel::$log, 'neither the guard nor the kernel may be reached');
    }

    public function testWithoutIdsTheKernelPathRunsAsBefore(): void
    {
        $tool   = $this->tool();
        $result = $this->create($tool, ['attributes' => ['name' => 'Hello', 'count' => 3]]);

        self::assertTrue($result['performed']);
        self::assertSame(70, $result['object_id']);
        self::assertArrayNotHasKey('fixed_ids', $result);
        self::assertSame(['kernel', ['name' => 'Hello', 'count' => '3'], 'string', 'eng-GB', null], $tool->calls[0]);
        self::assertFalse(expMcpStructureWriteFixture::$audits[0]['details']['fixed_ids']);
    }

    // ── rejected values ────────────────────────────────────────────────────

    /** @return iterable<string, array{array}> */
    public static function bothPaths(): iterable
    {
        yield 'kernel path'   => [[]];
        yield 'fixed-id path' => [['object_id' => 500]];
    }

    #[DataProvider('bothPaths')]
    public function testRejectedValuesAreErrorsAndNothingIsAudited(array $ids): void
    {
        $rejected = [['attribute' => 'count', 'reason' => 'the datatype left the attribute empty (value not accepted)']];
        $result   = $this->create($this->tool($rejected), $ids + ['attributes' => ['name' => 'Hello', 'count' => 'many']]);

        self::assertFalse($result['performed']);
        self::assertSame($rejected, $result['errors']);
        self::assertStringContainsString('1 attribute value(s) rejected (count)', $result['error']);
        self::assertStringContainsString('nothing was created', $result['error']);
        self::assertSame([], expMcpStructureWriteFixture::$audits);
        self::assertNull(expMcpStructureWriteFixture::at('guard:invalidate'));
    }

    /** @return iterable<string, array{string, array, string}> */
    public static function badValues(): iterable
    {
        yield 'list as text'         => ['string', ['name' => ['a', 'b']], 'needs text'];
        yield 'serialized no xml'    => ['serialized', ['name' => 'Hello'], 'no well-formed ezobject:attribute'];
        yield 'serialized wrong root' => ['serialized', ['name' => '<attribute2 type="ezstring"/>'], 'no well-formed ezobject:attribute'];
        yield 'serialized not text'  => ['serialized', ['name' => 5], 'needs the ezobject:attribute XML'];
        yield 'serialized wrong type' => ['serialized', ['count' => self::XML_STRING], 'of datatype ezstring, the attribute is ezinteger'];
    }

    #[DataProvider('badValues')]
    public function testValuesAreCheckedBeforeAnything(string $format, array $attributes, string $reason): void
    {
        $result = $this->create($this->tool(), ['format' => $format, 'object_id' => 500, 'attributes' => $attributes]);

        self::assertFalse($result['performed']);
        self::assertStringContainsString($reason, $result['errors'][0]['reason']);
        self::assertStringContainsString('checked before anything was written', $result['error']);
        self::assertSame([], ExpMcpFakeKernel::$log);
    }

    public function testSerializedValuesArePassedOn(): void
    {
        $tool   = $this->tool();
        $result = $this->create($tool, ['format' => 'serialized', 'node_id' => 600, 'attributes' => ['name' => self::XML_STRING]]);

        self::assertTrue($result['performed']);
        self::assertSame(['fixed', ['name' => self::XML_STRING], 'serialized', 'eng-GB', null, 58, 600], $tool->calls[0]);
        self::assertSame('serialized', expMcpStructureWriteFixture::$audits[0]['details']['format']);
    }

    public function testScalarsBecomeTheirStringForm(): void
    {
        [$values, $errors] = expMcpContentWriteTool::prepareValues(['a' => true, 'b' => false, 'c' => 2.5, 'd' => null], 'string', []);

        self::assertSame([], $errors);
        self::assertSame(['a' => '1', 'b' => '0', 'c' => '2.5', 'd' => ''], $values);
    }

    public function testUnknownFormatIsRefused(): void
    {
        $result = $this->create($this->tool(), ['format' => 'json', 'attributes' => ['name' => 'Hello']]);

        self::assertSame(expMcpContentWriteTool::FORMATS, $result['available']);
        self::assertSame([], ExpMcpFakeKernel::$log);
    }

    public function testSchemaOffersTheFormats(): void
    {
        $schema = expMcpContentWriteTool::inputSchema();

        self::assertSame(['string', 'serialized', 'html', 'markdown'], $schema['properties']['format']['enum']);
        self::assertStringContainsString('only if free', $schema['properties']['object_id']['description']);
        self::assertStringContainsString('only if free', $schema['properties']['node_id']['description']);
    }
}
