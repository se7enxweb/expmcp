<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Rich text converter stand-in: ezxmltext is rich text, "<b>" becomes a
 * conversion error, "<i>" a warning.
 */
final class ExpMcpUpsertConverterStub
{
    public static function supportsDatatype(string $type): bool
    {
        return $type === 'ezxmltext';
    }

    public static function convert(string $text, string $format, string $type): array
    {
        if (str_contains($text, '<b>')) {
            return ['xml' => null, 'errors' => ['bold is not allowed'], 'warnings' => []];
        }

        return [
            'xml'      => '<?xml version="1.0" encoding="utf-8"?><section><paragraph>' . strip_tags($text) . '</paragraph></section>',
            'errors'   => [],
            'warnings' => str_contains($text, '<i>') ? ['italic dropped'] : [],
        ];
    }
}

/**
 * exp_content_write upsert against a subclass whose kernel access is an
 * in-memory store of objects by remote id: create and update paths, an
 * update with equal values that publishes nothing, skip, a parent created
 * earlier in the same batch, an item error that does not stop the batch,
 * the item cap, a dry run that writes nothing, the placement steps and the
 * rich text formats.
 */
final class ExpMcpContentUpsertTest extends TestCase
{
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
     * Class "article" (title: ezstring, body: ezxmltext, count: ezinteger),
     * class "folder" (name: ezstring). The store holds objects by remote id.
     */
    private function tool(array $ini = []): expMcpContentWriteTool
    {
        $args    = expMcpStructureWriteFixture::toolArgs(true);
        $args[3] = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [expMcpStructureWriteFixture::SA]], 'ToolSettings' => $ini]);

        return new class(...$args) extends expMcpContentWriteTool {
            /** @var array<string, array> remote id => object row incl. 'values', 'version', 'parent', 'node' */
            public array $store = [];

            public int $nextId = 100;

            /** @var list<array> */
            public array $placementCalls = [];

            /** @var list<string> attributes whose value the datatype "rejects" */
            public array $rejectOnWrite = [];

            protected function contentClass($identifier)
            {
                if (!in_array($identifier, ['article', 'folder'], true)) {
                    return null;
                }
                $class = new eZContentClass();
                $class->setAttribute('identifier', $identifier);

                return $class;
            }

            protected function classAttributeTypes(eZContentClass $class)
            {
                return $class->attribute('identifier') === 'folder'
                    ? ['name' => 'ezstring']
                    : ['title' => 'ezstring', 'body' => 'ezxmltext', 'count' => 'ezinteger'];
            }

            protected function richTextConverter()
            {
                return ExpMcpUpsertConverterStub::class;
            }

            protected function objectByRemoteId($remoteId)
            {
                return isset($this->store[$remoteId]) ? new eZContentObject($this->store[$remoteId]) : null;
            }

            private function rowById(int $id): array
            {
                foreach ($this->store as $row) {
                    if ($row['id'] === $id) {
                        return $row;
                    }
                }
                throw new LogicException("no object {$id}");
            }

            protected function languageRefusal($locale)
            {
                return in_array($locale, ['eng-GB', 'ger-DE'], true) ? null : "Language '{$locale}' is not a language of this installation.";
            }

            protected function nonTranslatableAttributes(eZContentClass $class)
            {
                return ['count'];
            }

            protected function defaultLanguage()
            {
                return 'eng-GB';
            }

            protected function initialLanguage(eZContentObject $object)
            {
                return $this->rowById((int)$object->attribute('id'))['initial'] ?? 'eng-GB';
            }

            protected function placementState(eZContentObject $object)
            {
                $row = $this->rowById((int)$object->attribute('id'));

                return [
                    'main_node_id'    => $row['node'],
                    'parent_node_id'  => $row['parent'],
                    'hidden'          => $row['hidden'] ?? false,
                    'priority'        => $row['priority'] ?? 0,
                    'section_id'      => $row['section_id'] ?? 1,
                    'parent_node_ids' => [$row['parent']],
                ];
            }

            protected function currentValues(eZContentObject $object, $language, array $identifiers, $format)
            {
                $values = $this->rowById((int)$object->attribute('id'))['translations'][$language] ?? null;
                $out    = [];
                foreach ($identifiers as $identifier) {
                    // A language the object lacks has no values at all.
                    $out[$identifier] = $values === null ? null : ($values[$identifier] ?? '');
                }

                return $out;
            }

            protected function updateThroughKernel(eZContentObject $object, array $values, $format, $language)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:update(' . $object->attribute('id') . ':' . implode(',', array_keys($values)) . ')';
                $rejected = array_values(array_map(
                    static fn(string $a): array => ['attribute' => $a, 'reason' => 'refused'],
                    array_intersect(array_keys($values), $this->rejectOnWrite)
                ));
                if ($rejected !== []) {
                    return ['rejected' => $rejected];
                }
                $remote  = (string)$object->attribute('remote_id');
                $row     = &$this->store[$remote];
                $before  = $row['version'];
                // A new translation is a copy of the initial language; "count" is shared by every translation.
                $row['translations'][$language] = $values + ($row['translations'][$language] ?? $row['translations'][$row['initial']]);
                if (isset($values['count'])) {
                    foreach (array_keys($row['translations']) as $code) {
                        $row['translations'][$code]['count'] = $values['count'];
                    }
                }
                $row['values']  = $row['translations'][$row['initial']];
                $row['version'] = $before + 1;
                unset($row);

                return ['version_before' => $before, 'version_after' => $before + 1, 'name' => 'n'];
            }

            protected function createThroughKernel(eZContentObjectTreeNode $parentNode, eZContentClass $class, array $values, $format,
                                                   $language, $remoteId)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:create(' . $remoteId . ')';
                $rejected = array_values(array_map(
                    static fn(string $a): array => ['attribute' => $a, 'reason' => 'refused'],
                    array_intersect(array_keys($values), $this->rejectOnWrite)
                ));
                if ($rejected !== []) {
                    return ['rejected' => $rejected];
                }
                $id   = $this->nextId++;
                $node = $id + 1000;
                $this->store[$remoteId] = [
                    'id' => $id, 'remote_id' => $remoteId, 'status' => 1, 'class_identifier' => $class->attribute('identifier'),
                    'values' => $values, 'version' => 1, 'parent' => (int)$parentNode->attribute('node_id'), 'node' => $node,
                    'initial' => $language ?? 'eng-GB', 'translations' => [$language ?? 'eng-GB' => $values],
                ];
                ExpMcpFakeKernel::node($node, (int)$parentNode->attribute('node_id'), $id);

                return ['object_id' => $id, 'node_id' => $node, 'name' => 'n', 'remote_id' => $remoteId];
            }

            protected function runPlacementTool($tool, $action, array $arguments)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:placement(' . $tool . ':' . $action . ')';
                $this->placementCalls[] = ['tool' => $tool, 'action' => $action] + $arguments;

                return ($arguments['section_id'] ?? null) === 99
                    ? ['action' => $action, 'performed' => false, 'error' => 'Section 99 does not exist.']
                    : ['action' => $action, 'performed' => true];
            }
        };
    }

    private function upsert(expMcpContentWriteTool $tool, array $args): array
    {
        return $tool->run(...['action' => 'upsert'] + $args);
    }

    private static function article(string $remote, array $values, array $extra = []): array
    {
        return $extra + ['remote_id' => $remote, 'class_identifier' => 'article', 'parent_node_id' => 2, 'attributes' => $values];
    }

    private static function versions(expMcpContentWriteTool $tool): array
    {
        return array_map(static fn(array $row): int => $row['version'], $tool->store);
    }

    // ── create / update / unchanged / skip ─────────────────────────────────

    public function testCreatesWhatIsMissingAndChecksCreateRights(): void
    {
        $tool   = $this->tool();
        $result = $this->upsert($tool, self::article('a1', ['title' => 'One', 'count' => 3]));

        self::assertSame('upsert', $result['action']);
        self::assertSame('sa', $result['siteaccess']);
        self::assertFalse($result['dry_run']);
        self::assertSame(['create' => 1, 'update' => 0, 'unchanged' => 0, 'skip' => 0, 'error' => 0], $result['summary']);
        self::assertSame('create', $result['items'][0]['outcome']);
        self::assertTrue($result['items'][0]['performed']);
        self::assertSame(100, $result['items'][0]['object_id']);
        self::assertSame(['title' => 'One', 'count' => '3'], $tool->store['a1']['values']);
        self::assertSame(['guard:assertCanCreate(2,eng-GB)', 'kernel:create(a1)', 'guard:audit(content.upsert)', 'guard:invalidate(100)'],
                         ExpMcpFakeKernel::$log);
    }

    public function testUpdatesOnlyChangedValuesAndChecksEditRights(): void
    {
        $tool = $this->tool();
        $this->upsert($tool, self::article('a1', ['title' => 'One', 'count' => 3]));
        ExpMcpFakeKernel::$log = [];

        $result = $this->upsert($tool, self::article('a1', ['title' => 'Two', 'count' => 3]));
        $item   = $result['items'][0];

        self::assertSame('update', $item['outcome']);
        self::assertTrue($item['performed']);
        self::assertSame(['title'], $item['changed_attributes']);
        self::assertSame(1, $item['version_before']);
        self::assertSame(2, $item['version_after']);
        self::assertSame(['title' => 'text', 'count' => 'normalized'], $item['compared']);
        self::assertSame(['guard:assertCan(100,edit)', 'kernel:update(100:title)', 'guard:audit(content.upsert)', 'guard:invalidate(100)'],
                         ExpMcpFakeKernel::$log);
    }

    public function testEqualValuesPublishNoNewVersion(): void
    {
        $tool  = $this->tool();
        $batch = ['items' => [self::article('a1', ['title' => 'One', 'count' => 3]), self::article('a2', ['title' => 'Two'])]];
        $this->upsert($tool, $batch);
        $versions = self::versions($tool);
        ExpMcpFakeKernel::$log = [];
        expMcpStructureWriteFixture::$audits = [];

        $again = $this->upsert($tool, $batch);

        self::assertSame(['create' => 0, 'update' => 0, 'unchanged' => 2, 'skip' => 0, 'error' => 0], $again['summary']);
        self::assertSame($versions, self::versions($tool));
        self::assertSame([], ExpMcpFakeKernel::mutated());
        self::assertSame([], expMcpStructureWriteFixture::$audits);
        self::assertFalse($again['items'][0]['performed']);
    }

    public function testEqualXmlInAnotherFormIsUnchanged(): void
    {
        self::assertTrue(expMcpContentWriteTool::sameValue('<a  y="2" x="1"><b/></a>', "<?xml version=\"1.0\"?>\n<a x=\"1\" y=\"2\">\n  <b></b>\n</a>"));
        self::assertFalse(expMcpContentWriteTool::sameValue('<a>1</a>', '<a>2</a>'));
        self::assertFalse(expMcpContentWriteTool::sameValue(null, ''));
        self::assertTrue(expMcpContentWriteTool::sameValue('', ''));
    }

    public function testNullLeavesAnAttributeAloneAndEmptyStringClears(): void
    {
        $tool = $this->tool();
        $this->upsert($tool, self::article('a1', ['title' => 'One', 'count' => 3]));
        ExpMcpFakeKernel::$log = [];

        $untouched = $this->upsert($tool, self::article('a1', ['title' => null, 'count' => 3]));
        self::assertSame('unchanged', $untouched['items'][0]['outcome']);

        $cleared = $this->upsert($tool, self::article('a1', ['title' => '']));
        self::assertSame(['title'], $cleared['items'][0]['changed_attributes']);
        self::assertSame('', $tool->store['a1']['values']['title']);
    }

    public function testSkipLeavesAnExistingObject(): void
    {
        $tool = $this->tool();
        $this->upsert($tool, self::article('a1', ['title' => 'One']));
        ExpMcpFakeKernel::$log = [];

        $result = $this->upsert($tool, self::article('a1', ['title' => 'Other'], ['if_exists' => 'skip']));

        self::assertSame('skip', $result['items'][0]['outcome']);
        self::assertSame(100, $result['items'][0]['object_id']);
        self::assertSame('One', $tool->store['a1']['values']['title']);
        self::assertSame([], ExpMcpFakeKernel::$log);
    }

    public function testIfExistsOutsideTheItemsIsTheirDefault(): void
    {
        $tool = $this->tool();
        $this->upsert($tool, self::article('a1', ['title' => 'One']));

        $result = $this->upsert($tool, ['if_exists' => 'skip', 'items' => [self::article('a1', ['title' => 'x']), self::article('a2', ['title' => 'y'])]]);

        self::assertSame(['skip', 'create'], array_column($result['items'], 'outcome'));
    }

    // ── refusals per item ──────────────────────────────────────────────────

    public function testTrashedDraftAndOtherClassAreErrorsNotSilent(): void
    {
        $tool = $this->tool();
        $tool->store['t'] = ['id' => 7, 'remote_id' => 't', 'status' => 2, 'class_identifier' => 'article'];
        $tool->store['d'] = ['id' => 8, 'remote_id' => 'd', 'status' => 0, 'class_identifier' => 'article'];
        $tool->store['f'] = ['id' => 9, 'remote_id' => 'f', 'status' => 1, 'class_identifier' => 'folder'];

        $result = $this->upsert($tool, ['items' => [
            self::article('t', ['title' => 'x']),
            self::article('d', ['title' => 'x']),
            self::article('f', ['title' => 'x']),
        ]]);

        self::assertSame(3, $result['summary']['error']);
        self::assertStringContainsString('is in the trash', $result['items'][0]['error']);
        self::assertStringContainsString('never published', $result['items'][1]['error']);
        self::assertStringContainsString("is of class 'folder', not 'article'", $result['items'][2]['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testADifferentParentIsReportedNotMoved(): void
    {
        $tool = $this->tool();
        ExpMcpFakeKernel::node(5, 2, 50);
        $this->upsert($tool, self::article('a1', ['title' => 'One']));

        $result = $this->upsert($tool, self::article('a1', ['title' => 'One'], ['parent_node_id' => 5]));
        $item   = $result['items'][0];

        self::assertSame('unchanged', $item['outcome']);
        self::assertSame('parent_differs', $item['warnings'][0]['code']);
        self::assertSame(2, $item['warnings'][0]['current_parent_node_id']);
        self::assertSame(5, $item['warnings'][0]['requested_parent_node_id']);
    }

    public function testAnItemErrorDoesNotStopTheBatch(): void
    {
        $tool                = $this->tool();
        $tool->rejectOnWrite = ['count'];

        $result = $this->upsert($tool, ['items' => [
            self::article('a1', ['title' => 'One']),
            self::article('a2', ['title' => 'Two', 'count' => 'many']),
            ['remote_id' => 'a3', 'class_identifier' => 'nope', 'parent_node_id' => 2, 'attributes' => ['x' => 1]],
            self::article('a4', ['title' => 'Four']),
        ]]);

        self::assertSame(['create', 'error', 'error', 'create'], array_column($result['items'], 'outcome'));
        self::assertSame([['attribute' => 'count', 'reason' => 'refused']], $result['items'][1]['errors']);
        self::assertStringContainsString('rolled back', $result['items'][1]['error']);
        self::assertStringContainsString("Unknown content class 'nope'", $result['items'][2]['error']);
        self::assertSame(['create' => 2, 'update' => 0, 'unchanged' => 0, 'skip' => 0, 'error' => 2], $result['summary']);
        self::assertSame([0, 1, 2, 3], array_column($result['items'], 'index'));
        self::assertArrayHasKey('a4', $tool->store);
    }

    public function testRemoteIdAndClassAreRequired(): void
    {
        $result = $this->upsert($this->tool(), ['items' => [['class_identifier' => 'article', 'parent_node_id' => 2, 'attributes' => ['title' => 'x']],
                                                            ['remote_id' => 'r']]]);

        self::assertStringContainsString('requires "remote_id"', $result['items'][0]['error']);
        self::assertStringContainsString('requires "class_identifier"', $result['items'][1]['error']);
        self::assertSame([], ExpMcpFakeKernel::$log);
    }

    public function testCreateNeedsAParent(): void
    {
        $result = $this->upsert($this->tool(), ['remote_id' => 'a1', 'class_identifier' => 'article', 'attributes' => ['title' => 'x']]);

        self::assertStringContainsString('needs "parent_node_id" or "parent_remote_id"', $result['items'][0]['error']);
    }

    public function testRefusedPermissionIsAnItemError(): void
    {
        $tool = $this->tool();
        $this->upsert($tool, self::article('a1', ['title' => 'One']));
        $guard = new class extends expMcpWriteGuard {
            public function __construct()
            {
            }

            public function assertCan(eZContentObject $object, $function, $language = null)
            {
                throw new RuntimeException("The write account 'agent' may not {$function} this object.");
            }
        };
        $property = new ReflectionProperty(expMcpContentWriteTool::class, 'guardian');
        $property->setValue($tool, $guard);

        $result = $this->upsert($tool, self::article('a1', ['title' => 'Two']));

        self::assertSame('error', $result['items'][0]['outcome']);
        self::assertStringContainsString('may not edit', $result['items'][0]['error']);
        self::assertSame('One', $tool->store['a1']['values']['title']);
    }

    // ── batches ────────────────────────────────────────────────────────────

    public function testAParentCreatedEarlierInTheBatchIsFoundByRemoteId(): void
    {
        $tool   = $this->tool();
        $result = $this->upsert($tool, ['items' => [
            ['remote_id' => 'folder-1', 'class_identifier' => 'folder', 'parent_node_id' => 2, 'attributes' => ['name' => 'F']],
            ['remote_id' => 'a1', 'class_identifier' => 'article', 'parent_remote_id' => 'folder-1', 'attributes' => ['title' => 'A']],
        ]]);

        self::assertSame(['create', 'create'], array_column($result['items'], 'outcome'));
        self::assertSame(1100, $result['items'][1]['parent_node_id']);
        self::assertSame(1100, $tool->store['a1']['parent']);
    }

    public function testAnUnknownParentRemoteIdIsAnError(): void
    {
        $result = $this->upsert($this->tool(), ['remote_id' => 'a1', 'class_identifier' => 'article', 'parent_remote_id' => 'nowhere',
                                                'attributes' => ['title' => 'A']]);

        self::assertStringContainsString("No published object has parent_remote_id 'nowhere'", $result['items'][0]['error']);
    }

    public function testTheItemCapIsEnforcedBeforeAnything(): void
    {
        $tool  = $this->tool(['ContentWriteMaxItems' => '2']);
        $items = [self::article('a1', ['title' => '1']), self::article('a2', ['title' => '2']), self::article('a3', ['title' => '3'])];

        $result = $this->upsert($tool, ['items' => $items]);

        self::assertSame(2, $result['max_items']);
        self::assertStringContainsString('3 items given, at most 2', $result['error']);
        self::assertSame([], ExpMcpFakeKernel::$log);
        self::assertSame([], $tool->store);
    }

    public function testDefaultCapIsFifty(): void
    {
        $items = [];
        for ($i = 0; $i < 51; $i++) {
            $items[] = self::article('a' . $i, ['title' => (string)$i]);
        }

        self::assertSame(50, $this->upsert($this->tool(), ['items' => $items])['max_items']);
    }

    public function testItemsAndTopLevelItemFieldsDoNotMix(): void
    {
        $result = $this->upsert($this->tool(), ['remote_id' => 'x', 'items' => [self::article('a1', ['title' => '1'])]]);

        self::assertStringContainsString('give "remote_id" inside each item', $result['error']);
    }

    public function testDryRunWritesNothingAndPlansEveryItem(): void
    {
        $tool = $this->tool();
        $this->upsert($tool, ['items' => [self::article('a1', ['title' => 'One']), self::article('a2', ['title' => 'Two'])]]);
        ExpMcpFakeKernel::$log = [];
        expMcpStructureWriteFixture::$audits = [];
        $store = $tool->store;

        $result = $this->upsert($tool, ['dry_run' => true, 'items' => [
            self::article('a1', ['title' => 'One']),
            self::article('a2', ['title' => 'Changed']),
            ['remote_id' => 'f', 'class_identifier' => 'folder', 'parent_node_id' => 2, 'attributes' => ['name' => 'F']],
            ['remote_id' => 'a3', 'class_identifier' => 'article', 'parent_remote_id' => 'f', 'attributes' => ['title' => 'x'], 'hidden' => true],
            self::article('a1', ['title' => 'x'], ['if_exists' => 'skip']),
            ['remote_id' => 'a4', 'class_identifier' => 'nope'],
        ]]);

        self::assertTrue($result['dry_run']);
        self::assertSame(['unchanged', 'update', 'create', 'create', 'skip', 'error'], array_column($result['items'], 'outcome'));
        self::assertSame(['title'], $result['items'][1]['changed_attributes']);
        self::assertTrue($result['items'][3]['parent_planned']);
        self::assertSame([['step' => 'hide', 'performed' => false, 'planned' => true]], $result['items'][3]['placement']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
        self::assertSame([], expMcpStructureWriteFixture::$audits);
        self::assertSame($store, $tool->store);
        self::assertSame([], $tool->placementCalls);
    }

    public function testUpsertOnlyArgumentsAreRefusedElsewhere(): void
    {
        $tool = $this->tool();

        self::assertStringContainsString('"dry_run" belongs to action upsert',
            $tool->run(action: 'create', parent_node_id: 2, class_identifier: 'article', attributes: ['title' => 'x'], dry_run: true)['error']);
        self::assertStringContainsString('"items" belongs to action upsert', $tool->run(action: 'update', items: [])['error']);
        self::assertStringContainsString('belong to create and upsert', $tool->run(action: 'delete', node_id: 2, hidden: true)['error']);
        self::assertStringContainsString('upsert does not take "object_id"', $tool->run(action: 'upsert', object_id: 5, remote_id: 'r')['error']);
        self::assertSame([], ExpMcpFakeKernel::$log);
    }

    // ── placement ──────────────────────────────────────────────────────────

    public function testPlacementOnCreateRunsThroughTheOwningTools(): void
    {
        $tool = $this->tool();
        ExpMcpFakeKernel::node(5, 2, 50);
        $tool->store['other'] = ['id' => 50, 'remote_id' => 'other', 'status' => 1, 'class_identifier' => 'folder', 'values' => [],
                                 'version' => 1, 'parent' => 2, 'node' => 5];

        $result = $this->upsert($tool, self::article('a1', ['title' => 'One'], [
            'additional_parent_remote_ids' => ['other'], 'hidden' => true, 'priority' => 4, 'section_id' => 3,
        ]));

        self::assertSame([
            ['tool' => 'location', 'action' => 'add_location', 'node_id' => 1100, 'target_node_id' => 5],
            ['tool' => 'meta', 'action' => 'set_section', 'node_id' => 1100, 'section_id' => 3],
            ['tool' => 'location', 'action' => 'hide', 'node_id' => 1100],
            ['tool' => 'location', 'action' => 'set_priority', 'node_id' => 1100, 'priority' => 4],
        ], $tool->placementCalls);
        self::assertSame([true, true, true, true], array_column($result['items'][0]['placement'], 'performed'));
    }

    public function testPlacementAppliesOnlyDifferencesAndReportsRefusals(): void
    {
        $tool = $this->tool();
        $this->upsert($tool, self::article('a1', ['title' => 'One']));
        $tool->store['a1']['priority'] = 4;

        $result = $this->upsert($tool, self::article('a1', ['title' => 'One'], ['priority' => 4, 'hidden' => false, 'section_id' => 99,
                                                                                 'additional_parent_node_ids' => [2]]));
        $item = $result['items'][0];

        self::assertSame('unchanged', $item['outcome']);
        self::assertSame([['tool' => 'meta', 'action' => 'set_section', 'node_id' => 1100, 'section_id' => 99]], $tool->placementCalls);
        self::assertSame([['step' => 'set_section', 'section_id' => 99, 'performed' => false, 'error' => 'Section 99 does not exist.']],
                         $item['placement']);
    }

    public function testMalformedPlacementIsRefused(): void
    {
        $result = $this->upsert($this->tool(), self::article('a1', ['title' => 'x'], ['additional_parent_node_ids' => ['two']]));

        self::assertStringContainsString('must list node ids', $result['items'][0]['error']);
    }

    // ── rich text ──────────────────────────────────────────────────────────

    public function testRichTextFormatsConvertOnlyRichTextAttributes(): void
    {
        $tool   = $this->tool();
        $result = $this->upsert($tool, self::article('a1', ['title' => 'Plain <i>t</i>', 'body' => 'Hello <i>w</i>'], ['format' => 'html']));

        self::assertSame('create', $result['items'][0]['outcome']);
        self::assertSame('Plain <i>t</i>', $tool->store['a1']['values']['title']);
        self::assertStringContainsString('<paragraph>Hello w</paragraph>', $tool->store['a1']['values']['body']);
        self::assertSame([['attribute' => 'body', 'code' => 'conversion', 'message' => 'italic dropped']], $result['items'][0]['warnings']);

        $again = $this->upsert($tool, self::article('a1', ['body' => 'Hello <i>w</i>'], ['format' => 'html']));
        self::assertSame('unchanged', $again['items'][0]['outcome']);
    }

    public function testConversionErrorsRejectTheValue(): void
    {
        $tool   = $this->tool();
        $result = $this->upsert($tool, self::article('a1', ['body' => '<b>x</b>'], ['format' => 'markdown']));

        self::assertSame('error', $result['items'][0]['outcome']);
        self::assertStringContainsString('bold is not allowed', $result['items'][0]['errors'][0]['reason']);
        self::assertSame([], $tool->store);
    }

    public function testWithoutConverterRichFormatsAreRefused(): void
    {
        [$values, $errors] = expMcpContentWriteTool::prepareValues(['body' => 'x'], 'html', ['body' => 'ezxmltext'], null);

        self::assertSame([], $values);
        self::assertStringContainsString('needs the rich text converter', $errors[0]['reason']);
    }

    // ── normalized comparison ──────────────────────────────────────────────

    /** @return iterable<string, array{string, string, string, bool}> */
    public static function normalizedPairs(): iterable
    {
        yield 'integer leading zeros'      => ['ezinteger', '7', '007', true];
        yield 'integer other value'        => ['ezinteger', '7', '8', false];
        yield 'boolean stored int'         => ['ezboolean', '1', '01', true];
        yield 'relation id'                => ['ezobjectrelation', '42', ' 42', true];
        yield 'float trailing zero'        => ['ezfloat', '1.5', '1.50', true];
        yield 'float six decimals'         => ['ezfloat', '1.234568', '1.2345678', true];
        yield 'float other value'          => ['ezfloat', '1.5', '1.6', false];
        yield 'date empty and zero'        => ['ezdate', '', '0', true];
        yield 'datetime stamp'             => ['ezdatetime', '1700000000', '1700000000 ', true];
        yield 'time padded'                => ['eztime', '9:5:0', '09:05', true];
        yield 'time other'                 => ['eztime', '9:5:0', '09:06', false];
        yield 'price forms'                => ['ezprice', '10|1|1', '10.00|1|true', true];
        yield 'price vat flag'             => ['ezprice', '10|1|1', '10|1|0', false];
        yield 'keywords as a set'          => ['ezkeyword', 'a, b', 'b,a, ,a', true];
        yield 'keywords differ'            => ['ezkeyword', 'a, b', 'a, c', false];
        yield 'relation list spacing'      => ['ezobjectrelationlist', '3-5', '3 - 5', true];
        yield 'relation list order counts' => ['ezobjectrelationlist', '3-5', '5-3', false];
        yield 'selection'                  => ['ezselection', 'Red|Blue', 'Red|Blue', true];
        yield 'text is exact'              => ['ezstring', 'a', 'a ', false];
        yield 'relation not a number'      => ['ezobjectrelation', '', 'abc', false];
        yield 'integer not a number'       => ['ezinteger', '0', 'abc', false];
        yield 'float not a number'         => ['ezfloat', '0', 'x', false];
        yield 'date not a number'          => ['ezdate', '0', 'tomorrow', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('normalizedPairs')]
    public function testValuesTheKernelStoresAlikeCompareEqual(string $type, string $current, string $new, bool $equal): void
    {
        self::assertSame($equal, expMcpContentWriteTool::sameValue($current, $new, $type));
    }

    public function testCompareKinds(): void
    {
        self::assertSame('normalized', expMcpContentWriteTool::compareKind('ezinteger', 'string'));
        self::assertSame('xml', expMcpContentWriteTool::compareKind('ezxmltext', 'string'));
        self::assertSame('xml', expMcpContentWriteTool::compareKind('ezinteger', 'serialized'));
        self::assertSame('sha1', expMcpContentWriteTool::compareKind('ezimage', 'string', true));
        self::assertSame('text', expMcpContentWriteTool::compareKind('ezurl', 'string'));
    }

    public function testANormalizedEqualValueIsUnchanged(): void
    {
        $tool = $this->tool();
        $this->upsert($tool, self::article('a1', ['title' => 'One', 'count' => 7]));

        $again = $this->upsert($tool, self::article('a1', ['title' => 'One', 'count' => '007']));

        self::assertSame('unchanged', $again['items'][0]['outcome']);
        self::assertSame(1, $tool->store['a1']['version']);
    }

    public function testBooleanWordsAreTakenForWhatTheySay(): void
    {
        [$values, $errors] = expMcpContentWriteTool::prepareValues(['a' => 'true', 'b' => 'No', 'c' => '01', 'd' => 'maybe'], 'string',
                                                                    ['a' => 'ezboolean', 'b' => 'ezboolean', 'c' => 'ezboolean', 'd' => 'ezboolean']);

        self::assertSame(['a' => '1', 'b' => '0', 'c' => '1'], $values);
        self::assertSame('d', $errors[0]['attribute']);
    }

    // ── remote ids and languages ───────────────────────────────────────────

    /** @return iterable<string, array{array, string}> */
    public static function badRemoteIds(): iterable
    {
        yield 'too long'          => [['remote_id' => str_repeat('r', 101)], '"remote_id" has 101 characters'];
        yield 'whitespace'        => [['remote_id' => 'a b'], '"remote_id" must not contain whitespace'];
        yield 'control character' => [['remote_id' => "a\x01"], 'must not contain whitespace or control characters'];
        yield 'parent too long'   => [['parent_remote_id' => str_repeat('p', 101), 'parent_node_id' => null], '"parent_remote_id" has 101'];
        yield 'additional parent' => [['additional_parent_remote_ids' => ['x y']], '"additional_parent_remote_ids" must not contain'];
        yield 'unknown language'  => [['language' => 'xx-XX'], "Language 'xx-XX' is not a language of this installation"];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badRemoteIds')]
    public function testRemoteIdsAndLanguagesAreCheckedBeforeAnything(array $override, string $message): void
    {
        $item   = array_filter($override + self::article('a1', ['title' => 'x']), static fn($v) => $v !== null);
        $result = $this->upsert($this->tool(), ['items' => [$item]]);

        self::assertSame('error', $result['items'][0]['outcome']);
        self::assertStringContainsString($message, $result['items'][0]['error']);
        self::assertSame([], ExpMcpFakeKernel::$log);
    }

    public function testAHundredCharacterRemoteIdIsAccepted(): void
    {
        self::assertNull(expMcpContentWriteTool::remoteIdRefusal(str_repeat('ä', 100), 'remote_id'));
    }

    public function testCreateRefusesALongRemoteIdAndAnUnknownLanguage(): void
    {
        $tool = $this->tool();

        self::assertStringContainsString('"remote_id" has 101 characters', $tool->run(action: 'create', parent_node_id: 2,
            class_identifier: 'article', attributes: ['title' => 'x'], remote_id: str_repeat('r', 101))['error']);
        self::assertStringContainsString("Language 'xx-XX'", $tool->run(action: 'create', parent_node_id: 2,
            class_identifier: 'article', attributes: ['title' => 'x'], language: 'xx-XX')['error']);
        self::assertSame([], ExpMcpFakeKernel::$log);
    }

    // ── languages ──────────────────────────────────────────────────────────

    public function testEachLanguageIsComparedWithItsOwnValues(): void
    {
        $tool  = $this->tool();
        $batch = ['items' => [
            self::article('m1', ['title' => 'Hallo', 'count' => 3], ['language' => 'ger-DE']),
            self::article('m1', ['title' => 'Hello', 'count' => 3], ['language' => 'eng-GB']),
        ]];

        $first = $this->upsert($tool, $batch);
        self::assertSame(['create', 'update'], array_column($first['items'], 'outcome'));
        self::assertSame(['title'], $first['items'][1]['changed_attributes'], 'the shared count equals the initial language');
        self::assertSame('Hallo', $tool->store['m1']['translations']['ger-DE']['title']);
        self::assertSame('Hello', $tool->store['m1']['translations']['eng-GB']['title']);

        $again = $this->upsert($tool, $batch);
        self::assertSame(['unchanged', 'unchanged'], array_column($again['items'], 'outcome'));
        self::assertSame(['ger-DE', 'eng-GB'], array_column($again['items'], 'language'));
        self::assertSame(2, $tool->store['m1']['version']);
    }

    public function testALanguageTheObjectLacksIsNeverComparedWithAnother(): void
    {
        $tool = $this->tool();
        $this->upsert($tool, self::article('m1', ['title' => 'Same'], ['language' => 'ger-DE']));

        $result = $this->upsert($tool, self::article('m1', ['title' => 'Same'], ['language' => 'eng-GB']));

        self::assertSame('update', $result['items'][0]['outcome']);
        self::assertSame(['title'], $result['items'][0]['changed_attributes']);
    }

    public function testASharedAttributeOutsideTheInitialLanguageIsRefusedWhenItDiffers(): void
    {
        $tool = $this->tool();
        $this->upsert($tool, self::article('m1', ['title' => 'Hallo', 'count' => 3], ['language' => 'ger-DE']));
        ExpMcpFakeKernel::$log = [];

        $result = $this->upsert($tool, self::article('m1', ['title' => 'Hello', 'count' => 4], ['language' => 'eng-GB']));

        self::assertSame('error', $result['items'][0]['outcome']);
        self::assertSame('count', $result['items'][0]['errors'][0]['attribute']);
        self::assertStringContainsString('set it in the initial language ger-DE', $result['items'][0]['errors'][0]['reason']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testSchemaOffersUpsert(): void
    {
        $schema = expMcpContentWriteTool::inputSchema();

        self::assertContains('upsert', $schema['properties']['action']['enum']);
        self::assertSame(['update', 'skip'], $schema['properties']['if_exists']['enum']);
        self::assertSame(['remote_id', 'class_identifier'], $schema['properties']['items']['items']['required']);
        self::assertFalse($schema['properties']['items']['items']['additionalProperties']);
        self::assertSame(['string', 'serialized', 'html', 'markdown'], $schema['properties']['items']['items']['properties']['format']['enum']);
    }
}
