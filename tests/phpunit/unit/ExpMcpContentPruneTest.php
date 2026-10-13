<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * exp_content_write prune against a subclass whose kernel access is an
 * in-memory tree: the scope refusals, the dry run that writes nothing, the
 * confirmed run (deepest first, to the trash, audited), the skips with their
 * reasons (outside the subtree, children that stay, the write account, no
 * permission), the cap, and the re-check right before each removal.
 */
final class ExpMcpContentPruneTest extends TestCase
{
    private const ARTICLE = 16;
    private const FOLDER  = 1;
    private const USER    = 4;

    public static function setUpBeforeClass(): void
    {
        ExpMcpTestSupport::load();
    }

    protected function setUp(): void
    {
        expMcpStructureWriteFixture::reset();
    }

    /**
     * Subtree root node 50 (/1/2/50/). Objects:
     *  100 feed-a   article  node 101 below 50
     *  102 feed-b   article  node 103 below 50
     *  104 feed-c   article  nodes 105 (below 50) and 106 (below 60: outside)
     *  107 feed-d   folder   node 108 below 50, with 109 other-x (no prefix) below it
     *  111 feed-e   folder   node 112 below 50, with 113 feed-f below it
     *   42 feed-me  article  node 43 below 50 (the write account)
     *  120 feed-k   article  node 121 below 50 (kept)
     *  122 feed-z   article  node 123 below 60 (outside the subtree)
     */
    private function tool(array $ini = []): expMcpContentWriteTool
    {
        $args    = expMcpStructureWriteFixture::toolArgs(true);
        $args[3] = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [expMcpStructureWriteFixture::SA]], 'ToolSettings' => $ini]);

        $tool = new class(...$args) extends expMcpContentWriteTool {
            /** @var array<int, array> object id => row */
            public array $objects = [];

            /** @var list<int> node ids the write account may not remove */
            public array $noRemove = [];

            /** object id to archive "concurrently" after the first removal */
            public ?int $vanish = null;

            public bool $kernelIgnoresDelete = false;

            public function add(int $id, string $remote, int $class, array $nodes): void
            {
                $this->objects[$id] = [
                    'object_id' => $id, 'remote_id' => $remote, 'name' => 'Object ' . $id, 'class_id' => $class, 'status' => 1,
                    'main_node_id' => $nodes[0][0],
                    'nodes' => array_map(static fn(array $n): array => ['node_id' => $n[0], 'path_string' => $n[1],
                                                                         'depth' => substr_count($n[1], '/') - 2], $nodes),
                ];
            }

            protected function pruneRoot($nodeId)
            {
                return match ((int)$nodeId) {
                    50      => ['node_id' => 50, 'path_string' => '/1/2/50/', 'name' => 'Feed'],
                    1       => ['node_id' => 1, 'path_string' => '/1/', 'name' => 'Top'],
                    default => null,
                };
            }

            protected function pruneClass($identifier)
            {
                $classes = ['article' => ExpMcpContentPruneTest::article(), 'folder' => ExpMcpContentPruneTest::folder(),
                            'user' => ['id' => 4, 'identifier' => 'user', 'user_account' => true],
                            'member' => ['id' => 30, 'identifier' => 'member', 'user_account' => false]];

                return $classes[$identifier] ?? null;
            }

            protected function userClassIds()
            {
                return [4, 30];
            }

            protected function pruneCandidateIds($rootPath, $rootNodeId, array $classIds, $prefix)
            {
                ExpMcpFakeKernel::$log[] = 'read:candidates';
                $ids = [];
                foreach ($this->objects as $id => $row) {
                    if ($row['status'] !== 1 || !in_array($row['class_id'], $classIds, true) || !str_starts_with($row['remote_id'], $prefix)) {
                        continue;
                    }
                    foreach ($row['nodes'] as $node) {
                        if (str_starts_with($node['path_string'], $rootPath) && $node['node_id'] !== $rootNodeId) {
                            $ids[] = $id;
                            break;
                        }
                    }
                }

                return $ids;
            }

            protected function objectRows(array $ids)
            {
                return array_intersect_key($this->objects, array_flip($ids));
            }

            protected function subtreeNodes($rootPath)
            {
                ExpMcpFakeKernel::$log[] = 'read:subtree';
                $out = [];
                foreach ($this->objects as $id => $row) {
                    foreach ($row['nodes'] as $node) {
                        if ($row['status'] === 1 && str_starts_with($node['path_string'], $rootPath)) {
                            $out[] = ['node_id' => $node['node_id'], 'object_id' => $id, 'path_string' => $node['path_string']];
                        }
                    }
                }

                return $out;
            }

            protected function descendantObjectIds(array $nodes)
            {
                ExpMcpFakeKernel::$log[] = 'read:descendants';
                $ids = [];
                foreach ($nodes as $node) {
                    foreach ($this->objects as $id => $row) {
                        if ($row['status'] !== 1) {
                            continue;
                        }
                        foreach ($row['nodes'] as $other) {
                            if ($other['node_id'] !== $node['node_id'] && str_starts_with($other['path_string'], $node['path_string'])) {
                                $ids[$id] = true;
                            }
                        }
                    }
                }

                return array_keys($ids);
            }

            protected function pruneRemovalRefusal(array $nodeIds)
            {
                ExpMcpFakeKernel::$log[] = 'guard:canRemove(' . implode(',', $nodeIds) . ')';
                if (array_intersect($nodeIds, $this->noRemove) !== []) {
                    return ['reason' => 'no_permission', 'message' => "The write account 'agent' has no 'remove' right."];
                }

                return null;
            }

            protected function pruneToTrash(array $nodeIds)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:trash(' . implode(',', $nodeIds) . ')';
                if ($this->kernelIgnoresDelete) {
                    return;
                }
                foreach ($this->objects as $id => $row) {
                    if ($row['nodes'] !== [] && $row['nodes'][0]['node_id'] === $nodeIds[0]) {
                        $this->objects[$id]['status'] = 2;
                        $this->objects[$id]['nodes']  = [];
                    }
                }
                if ($this->vanish !== null) {
                    $this->objects[$this->vanish]['status'] = 2;
                    $this->vanish = null;
                }
            }
        };

        $tool->add(100, 'feed-a', self::ARTICLE, [[101, '/1/2/50/101/']]);
        $tool->add(102, 'feed-b', self::ARTICLE, [[103, '/1/2/50/103/']]);
        $tool->add(104, 'feed-c', self::ARTICLE, [[105, '/1/2/50/105/'], [106, '/1/2/60/106/']]);
        $tool->add(107, 'feed-d', self::FOLDER, [[108, '/1/2/50/108/']]);
        $tool->add(109, 'other-x', self::ARTICLE, [[110, '/1/2/50/108/110/']]);
        $tool->add(111, 'feed-e', self::FOLDER, [[112, '/1/2/50/112/']]);
        $tool->add(113, 'feed-f', self::ARTICLE, [[114, '/1/2/50/112/114/']]);
        $tool->add(42, 'feed-me', self::ARTICLE, [[43, '/1/2/50/43/']]);
        $tool->add(120, 'feed-k', self::ARTICLE, [[121, '/1/2/50/121/']]);
        $tool->add(122, 'feed-z', self::ARTICLE, [[123, '/1/2/60/123/']]);

        return $tool;
    }

    public static function article(): array
    {
        return ['id' => self::ARTICLE, 'identifier' => 'article', 'user_account' => false];
    }

    public static function folder(): array
    {
        return ['id' => self::FOLDER, 'identifier' => 'folder', 'user_account' => false];
    }

    private function prune(expMcpContentWriteTool $tool, array $args): array
    {
        return $tool->run(...['action' => 'prune'] + $args + [
            'parent_node_id'    => 50,
            'class_identifiers' => ['article', 'folder'],
            'remote_id_prefix'  => 'feed-',
            'keep_remote_ids'   => ['feed-k'],
        ]);
    }

    /** A confirmed call with the count and plan_hash of a dry run just before it. */
    private function confirmed(expMcpContentWriteTool $tool, array $args = []): array
    {
        $dry = $this->prune($tool, $args);

        return $this->prune($tool, $args + ['confirm_objects' => $dry['count'], 'confirm_plan' => $dry['plan_hash']]);
    }

    private static function bySkip(array $result): array
    {
        $out = [];
        foreach ($result['skipped'] as $entry) {
            $out[$entry['remote_id']] = $entry['reason'];
        }
        ksort($out);

        return $out;
    }

    // ── dry run ────────────────────────────────────────────────────────────

    public function testWithoutConfirmationItListsAndWritesNothing(): void
    {
        $tool   = $this->tool();
        $result = $this->prune($tool, []);

        self::assertSame('prune', $result['action']);
        self::assertSame('sa', $result['siteaccess']);
        self::assertFalse($result['performed']);
        self::assertTrue($result['confirmation_required']);
        self::assertSame(4, $result['count']);
        // Deepest first: the child feed-f goes before its folder feed-e.
        self::assertSame(['feed-f', 'feed-a', 'feed-b', 'feed-e'], array_column($result['candidates'], 'remote_id'));
        self::assertSame(['object_id' => 113, 'remote_id' => 'feed-f', 'name' => 'Object 113', 'class_identifier' => 'article',
                          'main_node_id' => 114, 'node_ids' => [114]], $result['candidates'][0]);
        self::assertSame(['feed-c' => 'outside_scope', 'feed-d' => 'has_children', 'feed-me' => 'write_account'], self::bySkip($result));
        self::assertSame(1, $result['kept']);
        self::assertSame(0, $result['deferred']);
        self::assertSame(50, $result['max_removals']);
        self::assertStringContainsString('"confirm_objects": 4', $result['message']);
        self::assertSame(['parent_node_id' => 50, 'parent_name' => 'Feed', 'class_identifiers' => ['article', 'folder'],
                          'remote_id_prefix' => 'feed-', 'keep_given' => 1], $result['scope']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
        self::assertSame([], expMcpStructureWriteFixture::$audits);
    }

    public function testOutsideScopeNamesTheOtherLocationsAndHasChildrenTheBlockers(): void
    {
        $result = $this->prune($this->tool(), []);
        $skips  = array_column($result['skipped'], null, 'remote_id');

        self::assertSame([106], $skips['feed-c']['outside_node_ids']);
        self::assertSame([109], $skips['feed-d']['blocking_object_ids']);
    }

    public function testAnEmptyKeepListMustBeExplicitAndIsWarnedAbout(): void
    {
        $missing = $this->tool()->run(action: 'prune', parent_node_id: 50, class_identifier: 'article', remote_id_prefix: 'feed-');
        self::assertStringContainsString('"keep_remote_ids": [] explicitly', $missing['error']);

        $result = $this->prune($this->tool(), ['keep_remote_ids' => []]);
        self::assertSame(5, $result['count']);
        self::assertContains('feed-k', array_column($result['candidates'], 'remote_id'));
        self::assertStringContainsString('every object in scope', $result['warnings'][0]);
    }

    public function testASingleClassNarrowsTheScope(): void
    {
        $result = $this->prune($this->tool(), ['class_identifiers' => null, 'class_identifier' => 'article']);

        // feed-e is a folder, so its child feed-f is free to go; folders are not touched.
        self::assertSame(['feed-f', 'feed-a', 'feed-b'], array_column($result['candidates'], 'remote_id'));
    }

    // ── confirmed run ──────────────────────────────────────────────────────

    public function testConfirmedRunMovesToTheTrashDeepestFirstAndAudits(): void
    {
        $tool   = $this->tool();
        $result = $this->confirmed($tool);

        self::assertTrue($result['performed']);
        self::assertSame(4, $result['count_removed']);
        self::assertSame(['feed-f', 'feed-a', 'feed-b', 'feed-e'], array_column($result['removed'], 'remote_id'));
        self::assertSame(['kernel:trash(114)', 'kernel:trash(101)', 'kernel:trash(103)', 'kernel:trash(112)'], ExpMcpFakeKernel::mutated());
        foreach ([100, 102, 111, 113] as $id) {
            self::assertSame(2, $tool->objects[$id]['status']);
        }
        foreach ([104, 107, 109, 42, 120, 122] as $id) {
            self::assertSame(1, $tool->objects[$id]['status'], "object {$id} must stay");
        }
        self::assertSame(array_fill(0, 4, 'content.prune'), array_column(expMcpStructureWriteFixture::$audits, 'action'));
        self::assertTrue(expMcpStructureWriteFixture::$audits[0]['details']['move_to_trash']);
        self::assertSame(['feed-c' => 'outside_scope', 'feed-d' => 'has_children', 'feed-me' => 'write_account'], self::bySkip($result));
    }

    public function testEveryPermissionIsCheckedBeforeTheFirstRemoval(): void
    {
        $this->confirmed($this->tool());
        ExpMcpFakeKernel::$log = array_slice(ExpMcpFakeKernel::$log, array_search('read:candidates', array_slice(ExpMcpFakeKernel::$log, 1), true) + 1);

        $firstTrash = expMcpStructureWriteFixture::at('kernel:trash');
        $checks     = array_keys(array_filter(ExpMcpFakeKernel::$log, static fn(string $e): bool => str_starts_with($e, 'guard:canRemove')));
        // Four checks while planning, all before the first removal, then one again before each removal.
        self::assertCount(8, $checks);
        self::assertLessThan($firstTrash, $checks[3]);
    }

    public function testAWrongCountRemovesNothing(): void
    {
        $tool   = $this->tool();
        $dry    = $this->prune($tool, []);
        $result = $this->prune($tool, ['confirm_objects' => 3, 'confirm_plan' => $dry['plan_hash']]);

        self::assertFalse($result['performed']);
        self::assertStringContainsString('"confirm_objects" is 3, but the scope holds 4', $result['error']);
        self::assertSame(4, $result['count']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testTheDryRunGivesAPlanHashOfTheSortedObjectIds(): void
    {
        $result = $this->prune($this->tool(), []);

        self::assertSame(sha1('100,102,111,113'), $result['plan_hash']);
        self::assertSame($result['plan_hash'], expMcpContentWriteTool::prunePlanHash([113, 100, 111, 102]));
        self::assertStringContainsString('"confirm_plan": "' . $result['plan_hash'] . '"', $result['message']);
    }

    public function testASwappedCandidateOfTheSameCountIsRefused(): void
    {
        $tool = $this->tool();
        $dry  = $this->prune($tool, []);
        // Between dry run and confirmation one candidate leaves the scope, another enters.
        $tool->objects[102]['remote_id'] = 'kept-b';
        $tool->add(130, 'feed-n', self::ARTICLE, [[131, '/1/2/50/131/']]);
        ExpMcpFakeKernel::$log = [];

        $result = $this->prune($tool, ['confirm_objects' => $dry['count'], 'confirm_plan' => $dry['plan_hash']]);

        self::assertSame($dry['count'], $result['count']);
        self::assertNotSame($dry['plan_hash'], $result['plan_hash']);
        self::assertStringContainsString('The candidates changed', $result['error']);
        self::assertFalse($result['performed']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testConfirmObjectsWithoutThePlanIsRefused(): void
    {
        $tool   = $this->tool();
        $result = $this->prune($tool, ['confirm_objects' => 4]);

        self::assertStringContainsString('"confirm_objects" and "confirm_plan" go together', $result['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());

        $planOnly = $this->prune($tool, ['confirm_plan' => $result['plan_hash']]);
        self::assertStringContainsString('go together', $planOnly['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testTheListReadsTheSubtreeOnceNotOncePerObject(): void
    {
        $this->prune($this->tool(), []);

        self::assertSame(['read:candidates', 'read:subtree'],
                         array_values(array_filter(ExpMcpFakeKernel::$log, static fn(string $e): bool => str_starts_with($e, 'read:'))));
    }

    public function testNoPermissionIsASkipAndKeepsItsParent(): void
    {
        $tool           = $this->tool();
        $tool->noRemove = [114];
        $result         = $this->prune($tool, []);

        self::assertSame(['feed-a', 'feed-b'], array_column($result['candidates'], 'remote_id'));
        self::assertSame('no_permission', self::bySkip($result)['feed-f']);
        self::assertSame('has_children', self::bySkip($result)['feed-e']);
    }

    public function testTheCapDefersTheRestAndAParentWaitsForItsChildren(): void
    {
        $result = $this->prune($this->tool(['ContentWritePruneMax' => 2]), []);

        self::assertSame(['feed-f', 'feed-a'], array_column($result['candidates'], 'remote_id'));
        self::assertSame(2, $result['deferred']);
        self::assertSame(2, $result['max_removals']);

        $one = $this->prune($this->tool(['ContentWritePruneMax' => 3]), []);
        self::assertSame(['feed-f', 'feed-a', 'feed-b'], array_column($one['candidates'], 'remote_id'));
        self::assertSame(1, $one['deferred']);
    }

    public function testEachObjectIsCheckedAgainRightBeforeItsRemoval(): void
    {
        $tool         = $this->tool();
        $tool->vanish = 102;
        $result       = $this->confirmed($tool);

        self::assertSame(['feed-f', 'feed-a', 'feed-e'], array_column($result['removed'], 'remote_id'));
        self::assertSame('gone', self::bySkip($result)['feed-b']);
        self::assertNotContains('kernel:trash(103)', ExpMcpFakeKernel::mutated());
    }

    public function testARemovalTheKernelDidNotPerformIsReported(): void
    {
        $tool                      = $this->tool();
        $tool->kernelIgnoresDelete = true;
        $result                    = $this->confirmed($tool);

        self::assertFalse($result['performed']);
        self::assertSame([], $result['removed']);
        // The folder still has its child, so the re-check stops before the kernel call.
        self::assertSame('has_children', self::bySkip($result)['feed-e']);
        self::assertSame('not_removed', self::bySkip($result)['feed-a']);
        self::assertSame([], expMcpStructureWriteFixture::$audits);
    }

    // ── refusals ───────────────────────────────────────────────────────────

    /**
     * @return array<string, array{array, string}>
     */
    public static function refusals(): array
    {
        return [
            'no parent'          => [['parent_node_id' => null], 'requires "parent_node_id"'],
            'tree root'          => [['parent_node_id' => 1], 'is the root of the tree'],
            'unknown node'       => [['parent_node_id' => 77], 'Node 77 does not exist'],
            'no class'           => [['class_identifiers' => null], 'exactly one of "class_identifier" and "class_identifiers"'],
            'both class forms'   => [['class_identifier' => 'article'], 'exactly one of'],
            'unknown class'      => [['class_identifiers' => ['nope']], "Unknown class 'nope'"],
            'user class'         => [['class_identifiers' => ['article', 'user']], 'holds user accounts or user groups'],
            'user group class'   => [['class_identifiers' => ['member']], 'holds user accounts or user groups'],
            'no prefix'          => [['remote_id_prefix' => null], 'requires "remote_id_prefix"'],
            'short prefix'       => [['remote_id_prefix' => 'fe'], 'at least 3 characters'],
            'hex prefix'         => [['remote_id_prefix' => 'a3f9'], 'hexadecimal digits only'],
            'no keep list'       => [['keep_remote_ids' => null], 'requires "keep_remote_ids"'],
            'keep without prefix' => [['keep_remote_ids' => ['other-1']], 'None of the keep_remote_ids starts with \'feed-\''],
            'keep not strings'   => [['keep_remote_ids' => ['feed-a', 3]], 'non-empty strings only'],
            'foreign argument'   => [['move_to_trash' => false], 'prune does not take "move_to_trash"'],
            'upsert argument'    => [['dry_run' => true], '"dry_run" belongs to action upsert'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testScopeRefusalsWriteNothing(array $args, string $message): void
    {
        $result = $this->prune($this->tool(), $args);

        self::assertStringContainsString($message, $result['error']);
        self::assertSame([], ExpMcpFakeKernel::$log);
    }

    public function testTheKeepListIsCapped(): void
    {
        $result = $this->prune($this->tool(['ContentWritePruneKeepMax' => 2]), ['keep_remote_ids' => ['feed-1', 'feed-2', 'feed-3']]);

        self::assertStringContainsString('at most 2 are allowed', $result['error']);
        self::assertSame(2, $result['keep_max']);
    }

    public function testPruneArgumentsBelongToPruneOnly(): void
    {
        $result = $this->tool()->run(action: 'delete', node_id: 101, confirm_objects: 1);

        self::assertSame('"confirm_objects" belongs to action prune, not delete.', $result['error']);
    }

    public function testPrefixRule(): void
    {
        self::assertNull(expMcpContentWriteTool::prunePrefixRefusal('feed-'));
        self::assertNull(expMcpContentWriteTool::prunePrefixRefusal('news_2026'));
        self::assertNotNull(expMcpContentWriteTool::prunePrefixRefusal('0123456789abcdef'));
        self::assertNotNull(expMcpContentWriteTool::prunePrefixRefusal('ABCDEF'));
        self::assertNotNull(expMcpContentWriteTool::prunePrefixRefusal('xy'));
        self::assertNotNull(expMcpContentWriteTool::prunePrefixRefusal(''));
    }

    public function testSchemaOffersPrune(): void
    {
        $schema = expMcpContentWriteTool::inputSchema();

        self::assertContains('prune', $schema['properties']['action']['enum']);
        foreach (['class_identifiers', 'remote_id_prefix', 'keep_remote_ids', 'confirm_objects', 'confirm_plan'] as $key) {
            self::assertArrayHasKey($key, $schema['properties']);
        }
    }
}
