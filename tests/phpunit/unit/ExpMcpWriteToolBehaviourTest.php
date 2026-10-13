<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Behaviour of the write tools' guard paths. ExpMcpWritePermissionTest
 * reads the source; this runs the tools against a recording guard and the fake
 * content kernel in support/EzContentStubs.php:
 *
 *  - with the write gate closed, nothing reaches the kernel,
 *  - the write account (and the groups it takes roles from) is refused BEFORE
 *    the mutation, and a normal object passes (the control that proves the
 *    refusal is the guard and not a broken fixture),
 *  - subtree operations and emptying the trash ask for a matching count.
 *
 * What a tool cannot do without the real kernel (role, url, class and
 * content-meta writes: eZRole, eZURLAlias, eZContentClass::store(), operations
 * on versions) is checked as an ORDER in the source instead: the guard call
 * precedes the mutating call and does not sit in a branch the mutation can
 * leave through (testGuardPrecedesMutation).
 */
final class ExpMcpWriteToolBehaviourTest extends TestCase
{
    private const SA = 'sa';

    /** The write account's object and the group above it (see guard()). */
    private const ACCOUNT = 42;
    private const GROUP   = 12;

    public static function setUpBeforeClass(): void
    {
        ExpMcpTestSupport::load();
    }

    protected function setUp(): void
    {
        ExpMcpFakeKernel::reset();
    }

    // ── fixtures ───────────────────────────────────────────────────────────

    private function security(bool $open): expMcpSecurity
    {
        $ini = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA], 'AllowWrite' => $open ? 'true' : 'false']]);

        return new expMcpSecurity($ini, $open, 'stdio');
    }

    private function ini(): eZINI
    {
        return new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA]]]);
    }

    /**
     * Account 42 in the groups 12 and 4. The assert* methods write what they
     * were asked to "guard:..." into the kernel log and do not look at rights
     * (the fake kernel grants everything), except assertNotWriteAccount(),
     * whose real implementation runs on the identity above.
     */
    private function guard(): expMcpWriteGuard
    {
        return new class extends expMcpWriteGuard {
            public function __construct()
            {
            }

            private function note(string $entry): void
            {
                ExpMcpFakeKernel::$log[] = 'guard:' . $entry;
            }

            public function activate()
            {
                $this->note('activate');
            }

            public function userId()
            {
                return 42;
            }

            public function login()
            {
                return 'agent';
            }

            public function ownIdentity()
            {
                return [12, 4, 42];
            }

            public function user()
            {
                return new eZUser(['contentobject_id' => 42, 'login' => 'agent']);
            }

            public function assertNotWriteAccount($objectId, $what, $withGroups = false)
            {
                $this->note('assertNotWriteAccount(' . (int)$objectId . ',' . ($withGroups ? 'groups' : 'self') . ')');
                parent::assertNotWriteAccount($objectId, $what, $withGroups);
            }

            public function assertCan(eZContentObject $object, $function, $language = null)
            {
                $this->note('assertCan(' . $object->attribute('id') . ',' . $function . ')');
            }

            public function assertCanNode(eZContentObjectTreeNode $node, $function)
            {
                $this->note('assertCanNode(' . $node->attribute('node_id') . ',' . $function . ')');
            }

            public function assertCanCreate(eZContentObjectTreeNode $parentNode, eZContentClass $class, $language = null)
            {
                $this->note('assertCanCreate(' . $parentNode->attribute('node_id') . ')');
            }

            public function assertPolicy($module, $function)
            {
                $this->note('assertPolicy(' . $module . '/' . $function . ')');

                return ['accessWord' => 'yes'];
            }

            public function audit($action, array $details)
            {
                $this->note('audit(' . $action . ')');
            }

            public function invalidate(array $objectIds)
            {
                $this->note('invalidate');
            }
        };
    }

    /** @template T of expMcpToolBase @param class-string<T> $class @return T */
    private function tool(string $class, bool $open = true)
    {
        return new $class($this->security($open), new NullLogger(), self::SA, $this->ini(), $open ? $this->guard() : null);
    }

    /** Index of the first log entry that starts with $prefix, or null. */
    private static function at(string $prefix): ?int
    {
        foreach (ExpMcpFakeKernel::$log as $i => $entry) {
            if (str_starts_with($entry, $prefix)) {
                return $i;
            }
        }

        return null;
    }

    private static function assertGuardThenMutation(string $guard, string $mutation): void
    {
        $g = self::at($guard);
        $m = self::at($mutation);
        self::assertNotNull($g, "{$guard} was not called: " . implode(', ', ExpMcpFakeKernel::$log));
        self::assertNotNull($m, "{$mutation} did not run: " . implode(', ', ExpMcpFakeKernel::$log));
        self::assertLessThan($m, $g, "{$guard} must precede {$mutation}");
    }

    private static function assertRefusedBeforeMutation(array $result, string $guard): void
    {
        self::assertFalse($result['performed'] ?? true);
        self::assertStringContainsString("the write account 'agent'", (string)($result['error'] ?? ''));
        self::assertSame([], ExpMcpFakeKernel::mutated(), 'the kernel was changed: ' . implode(', ', ExpMcpFakeKernel::$log));
        self::assertNotNull(self::at($guard), "{$guard} was not reached");
    }

    // ── the write gate ─────────────────────────────────────────────────────

    /** @return iterable<string, array{string, string, array}> */
    public static function closedGate(): iterable
    {
        yield 'location move'      => [expMcpLocationWriteTool::class, 'run', ['action' => 'move', 'node_id' => 10, 'target_node_id' => 20]];
        yield 'location add'       => [expMcpLocationWriteTool::class, 'run', ['action' => 'add_location', 'node_id' => 10, 'target_node_id' => 20]];
        yield 'location remove'    => [expMcpLocationWriteTool::class, 'run', ['action' => 'remove_location', 'node_id' => 10]];
        yield 'location swap'      => [expMcpLocationWriteTool::class, 'run', ['action' => 'swap', 'node_id' => 10, 'other_node_id' => 11]];
        yield 'role assign'        => [expMcpRoleWriteTool::class, 'run', ['action' => 'assign', 'role' => 'Editor', 'target_object_id' => 42]];
        yield 'role create'        => [expMcpRoleWriteTool::class, 'run', ['action' => 'create_role', 'role' => 'X', 'confirm' => true]];
        yield 'url alias'          => [expMcpUrlWriteTool::class, 'run', ['action' => 'alias_add', 'path' => 'a', 'node_id' => 10]];
        yield 'url wildcard'       => [expMcpUrlWriteTool::class, 'run', ['action' => 'wildcard_add', 'source' => 'a/*', 'destination' => 'b/{1}']];
        yield 'content meta'       => [expMcpContentMetaWriteTool::class, 'run', ['action' => 'set_section', 'node_id' => 10, 'section_id' => 1]];
        yield 'user assign_group'  => [expMcpUserTool::class, 'runWrite', ['action' => 'assign_group', 'user_id' => 42, 'group_node_id' => 30]];
        yield 'user create'        => [expMcpUserTool::class, 'runWrite', ['action' => 'create', 'login' => 'x']];
        yield 'trash restore'      => [expMcpTrashTool::class, 'runWrite', ['action' => 'restore', 'object_id' => 5]];
        yield 'trash purge'        => [expMcpTrashTool::class, 'runWrite', ['action' => 'purge', 'object_id' => 5, 'confirm' => true]];
        yield 'trash purge_all'    => [expMcpTrashTool::class, 'runWrite', ['action' => 'purge_all', 'confirm_objects' => 3]];
    }

    #[DataProvider('closedGate')]
    public function testWriteGateRefusesWhenClosed(string $class, string $method, array $args): void
    {
        ExpMcpFakeKernel::node(10, 2, 50);
        ExpMcpFakeKernel::node(11, 2, 51);
        ExpMcpFakeKernel::node(20, 2, 52);
        ExpMcpFakeKernel::$trashCount = 3;

        $tool   = new $class($this->security(false), new NullLogger(), self::SA, $this->ini(), null);
        $result = $tool->$method(...$args);

        self::assertStringContainsString('needs write access, which is off', (string)($result['error'] ?? ''));
        self::assertStringContainsString('AllowWrite', (string)$result['error']);
        self::assertSame([], ExpMcpFakeKernel::$log, 'a closed gate must not reach the guard or the kernel');
    }

    public function testWriteGateIsClosedOverHttpEvenWithTheFlag(): void
    {
        $ini      = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA], 'AllowWrite' => 'true']]);
        $security = new expMcpSecurity($ini, true, 'http');
        self::assertFalse($security->writeEnabled());

        $tool   = new expMcpLocationWriteTool($security, new NullLogger(), self::SA, $ini, null);
        $result = $tool->run(action: 'move', node_id: 10, target_node_id: 20);

        self::assertStringContainsString('cannot authenticate callers', (string)$result['error']);
        self::assertSame([], ExpMcpFakeKernel::$log);
    }

    public function testBridgeModeNeverWrites(): void
    {
        $tool = $this->tool(expMcpLocationWriteTool::class);
        $tool->setRunAsCurrentUser(true);

        $result = $tool->run(action: 'move', node_id: 10, target_node_id: 20);

        self::assertStringContainsString('the in-process bridge never has', (string)$result['error']);
        self::assertSame([], ExpMcpFakeKernel::$log);
    }

    // ── locations: self-protection ─────────────────────────────────────────

    /** Two ordinary objects (50, 51) with a target, and the write account (42) with a second location. */
    private function tree(): void
    {
        ExpMcpFakeKernel::node(10, 2, 50);
        ExpMcpFakeKernel::node(11, 2, 51);
        ExpMcpFakeKernel::node(12, 5, 51);
        ExpMcpFakeKernel::node(20, 1, 52, ['depth' => 2, 'path_array' => [1, 20], 'path_string' => '/1/20/']);
        ExpMcpFakeKernel::node(40, 2, self::ACCOUNT);
        ExpMcpFakeKernel::node(41, 5, self::ACCOUNT);
        ExpMcpFakeKernel::node(42, 2, self::GROUP);
    }

    public function testMoveOfAnOrdinaryNodeGuardsThenMoves(): void
    {
        $this->tree();
        $result = $this->tool(expMcpLocationWriteTool::class)->run(action: 'move', node_id: 10, target_node_id: 20);

        self::assertTrue($result['performed']);
        self::assertSame(20, ExpMcpFakeKernel::$nodes[10]['parent_node_id']);
        self::assertGuardThenMutation('guard:assertNotWriteAccount(50,groups)', 'kernel:moveNode');
        self::assertGuardThenMutation('guard:assertCanNode(10,moveFrom)', 'kernel:moveNode');
    }

    #[DataProvider('protectedObjects')]
    public function testMoveRefusesTheWriteAccountAndItsGroups(int $nodeId): void
    {
        $this->tree();
        $result = $this->tool(expMcpLocationWriteTool::class)->run(action: 'move', node_id: $nodeId, target_node_id: 20);

        self::assertFalse($result['performed']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
        self::assertSame(2, ExpMcpFakeKernel::$nodes[$nodeId]['parent_node_id'], 'the node moved');
        // The identity check comes first: no other guard was consulted.
        self::assertStringStartsWith('guard:assertNotWriteAccount(', ExpMcpFakeKernel::$log[0]);
        self::assertStringContainsString("the write account 'agent'", (string)$result['error']);
    }

    /** @return iterable<string, array{int}> */
    public static function protectedObjects(): iterable
    {
        yield 'the account itself' => [40];
        yield 'a group above it'   => [42];
    }

    public function testAddLocationGuardsThenAdds(): void
    {
        $this->tree();
        $result = $this->tool(expMcpLocationWriteTool::class)->run(action: 'add_location', node_id: 10, target_node_id: 20);

        self::assertTrue($result['performed']);
        self::assertGuardThenMutation('guard:assertNotWriteAccount(50,groups)', 'kernel:addAssignment');
    }

    public function testAddLocationRefusesTheWriteAccount(): void
    {
        $this->tree();
        $result = $this->tool(expMcpLocationWriteTool::class)->run(action: 'add_location', node_id: 40, target_node_id: 20);

        self::assertRefusedBeforeMutation($result, 'guard:assertNotWriteAccount(42,groups)');
        self::assertSame(2, count(array_filter(ExpMcpFakeKernel::$nodes, static fn($n) => $n['contentobject_id'] === 42)));
    }

    public function testRemoveLocationGuardsThenRemoves(): void
    {
        $this->tree();
        $result = $this->tool(expMcpLocationWriteTool::class)->run(action: 'remove_location', node_id: 12);

        self::assertTrue($result['performed']);
        self::assertGuardThenMutation('guard:assertNotWriteAccount(51,groups)', 'kernel:removeNodes');
        self::assertArrayNotHasKey(12, ExpMcpFakeKernel::$nodes);
    }

    public function testRemoveLocationRefusesTheWriteAccount(): void
    {
        $this->tree();
        $result = $this->tool(expMcpLocationWriteTool::class)->run(action: 'remove_location', node_id: 41);

        self::assertRefusedBeforeMutation($result, 'guard:assertNotWriteAccount(42,groups)');
        self::assertArrayHasKey(41, ExpMcpFakeKernel::$nodes);
    }

    public function testSwapGuardsThenSwaps(): void
    {
        $this->tree();
        $result = $this->tool(expMcpLocationWriteTool::class)->run(action: 'swap', node_id: 10, other_node_id: 11);

        self::assertTrue($result['performed']);
        self::assertGuardThenMutation('guard:assertNotWriteAccount(50,groups)', 'kernel:swapNode');
        self::assertGuardThenMutation('guard:assertNotWriteAccount(51,groups)', 'kernel:swapNode');
    }

    /** Either side of the swap may be the protected one. */
    public function testSwapRefusesTheWriteAccountOnEitherSide(): void
    {
        $this->tree();
        $tool = $this->tool(expMcpLocationWriteTool::class);

        self::assertRefusedBeforeMutation($tool->run(action: 'swap', node_id: 40, other_node_id: 11), 'guard:assertNotWriteAccount(42,groups)');

        ExpMcpFakeKernel::$log = [];
        self::assertRefusedBeforeMutation($tool->run(action: 'swap', node_id: 10, other_node_id: 40), 'guard:assertNotWriteAccount(42,groups)');
    }

    // ── locations: confirmation ────────────────────────────────────────────

    public function testMoveOfASubtreeNeedsTheMatchingCount(): void
    {
        $this->tree();
        ExpMcpFakeKernel::$nodes[10]['subtree'] = 4;
        $tool = $this->tool(expMcpLocationWriteTool::class);

        $asked = $tool->run(action: 'move', node_id: 10, target_node_id: 20);
        self::assertTrue($asked['confirmation_required']);
        self::assertFalse($asked['performed']);
        self::assertSame(5, $asked['affected_nodes']);

        $wrong = $tool->run(action: 'move', node_id: 10, target_node_id: 20, confirm_nodes: 4);
        self::assertTrue($wrong['confirmation_required']);
        self::assertSame([], ExpMcpFakeKernel::mutated());

        $right = $tool->run(action: 'move', node_id: 10, target_node_id: 20, confirm_nodes: 5);
        self::assertTrue($right['performed']);
        self::assertSame(['kernel:moveNode'], ExpMcpFakeKernel::mutated());
    }

    // ── content delete ─────────────────────────────────────────────────────

    private function deletable(): void
    {
        ExpMcpFakeKernel::node(60, 2, 61, ['subtree' => 3]);
        ExpMcpFakeKernel::$removalInfo = ['delete_list' => [['node_name' => 'Ordner', 'can_remove' => true, 'can_remove_subtree' => true, 'child_count' => 3]]];
    }

    public function testDeleteAsksForTheCountBeforeRemoving(): void
    {
        $this->deletable();
        $tool = $this->tool(expMcpContentWriteTool::class);

        $asked = $tool->run(action: 'delete', node_id: 60);
        self::assertTrue($asked['confirmation_required']);
        self::assertSame(4, $asked['affected_nodes']);

        $wrong = $tool->run(action: 'delete', node_id: 60, confirm_nodes: 3);
        self::assertTrue($wrong['confirmation_required']);
        self::assertSame([], ExpMcpFakeKernel::mutated());

        $right = $tool->run(action: 'delete', node_id: 60, confirm_nodes: 4);
        self::assertTrue($right['performed']);
        self::assertSame(['kernel:removeSubtrees'], ExpMcpFakeKernel::mutated());
        self::assertGuardThenMutation('guard:assertNotWriteAccount(61,groups)', 'kernel:removeSubtrees');
        self::assertGuardThenMutation('guard:assertCan(61,remove)', 'kernel:removeSubtrees');
    }

    #[DataProvider('protectedObjects')]
    public function testDeleteRefusesTheWriteAccountAndItsGroups(int $nodeId): void
    {
        $this->tree();
        $this->deletable();
        ExpMcpFakeKernel::$nodes[$nodeId]['subtree'] = 0;

        $result = $this->tool(expMcpContentWriteTool::class)->run(action: 'delete', node_id: $nodeId, confirm_nodes: 1);

        self::assertStringContainsString("the write account 'agent'", (string)$result['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testDeleteHonoursTheKernelsRefusal(): void
    {
        $this->deletable();
        ExpMcpFakeKernel::$removalInfo['delete_list'][0]['can_remove'] = false;

        $result = $this->tool(expMcpContentWriteTool::class)->run(action: 'delete', node_id: 60, confirm_nodes: 4);

        self::assertFalse($result['performed']);
        self::assertStringContainsString("may not remove 'Ordner'", $result['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    // ── user: groups ───────────────────────────────────────────────────────

    /** agent (42) and alice (50) in group 30; a second group 31. */
    private function accounts(): void
    {
        ExpMcpFakeKernel::$users = [
            'agent' => ['contentobject_id' => 42, 'login' => 'agent'],
            'alice' => ['contentobject_id' => 50, 'login' => 'alice'],
        ];
        ExpMcpFakeKernel::node(30, 2, 300);
        ExpMcpFakeKernel::node(31, 2, 310);
        ExpMcpFakeKernel::node(43, 30, 42);
        ExpMcpFakeKernel::node(44, 31, 42);
        ExpMcpFakeKernel::node(51, 30, 50);
        ExpMcpFakeKernel::node(52, 31, 50);
    }

    public function testAssignGroupGuardsThenAdds(): void
    {
        $this->accounts();
        ExpMcpFakeKernel::$nodes[52]['parent_node_id'] = 99;
        ExpMcpFakeKernel::node(99, 2, 990);

        $result = $this->tool(expMcpUserTool::class)->runWrite(action: 'assign_group', login: 'alice', group_node_id: 31);

        self::assertTrue($result['performed'], json_encode($result));
        self::assertGuardThenMutation('guard:assertNotWriteAccount(50,self)', 'kernel:addAssignment');
        self::assertGuardThenMutation('guard:assertCanCreate(31)', 'kernel:addAssignment');
    }

    public function testAssignGroupRefusesTheWriteAccount(): void
    {
        $this->accounts();
        ExpMcpFakeKernel::$nodes[44]['parent_node_id'] = 99;
        ExpMcpFakeKernel::node(99, 2, 990);

        $result = $this->tool(expMcpUserTool::class)->runWrite(action: 'assign_group', login: 'agent', group_node_id: 31);

        self::assertStringContainsString("is the write account 'agent' itself", (string)$result['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
        self::assertNotNull(self::at('guard:assertNotWriteAccount(42,self)'));
        self::assertNull(self::at('guard:assertCanCreate'), 'the identity check must come before the rights');
    }

    public function testRemoveGroupGuardsThenRemoves(): void
    {
        $this->accounts();

        $result = $this->tool(expMcpUserTool::class)->runWrite(action: 'remove_group', login: 'alice', group_node_id: 31);

        self::assertTrue($result['performed'], json_encode($result));
        self::assertGuardThenMutation('guard:assertNotWriteAccount(50,self)', 'kernel:removeNodes');
        self::assertArrayNotHasKey(52, ExpMcpFakeKernel::$nodes);
    }

    public function testRemoveGroupRefusesTheWriteAccount(): void
    {
        $this->accounts();

        $result = $this->tool(expMcpUserTool::class)->runWrite(action: 'remove_group', login: 'agent', group_node_id: 31);

        self::assertStringContainsString("is the write account 'agent' itself", (string)$result['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
        self::assertArrayHasKey(44, ExpMcpFakeKernel::$nodes);
    }

    // ── trash ──────────────────────────────────────────────────────────────

    public function testPurgeAllNeedsTheCurrentCount(): void
    {
        ExpMcpFakeKernel::$trashCount = 3;
        $tool = $this->tool(expMcpTrashTool::class);

        foreach ([null, 2, 4] as $confirm) {
            $result = $tool->runWrite(action: 'purge_all', confirm_objects: $confirm);
            self::assertTrue($result['confirmation_required'], 'confirm_objects=' . var_export($confirm, true));
            self::assertFalse($result['performed']);
            self::assertSame(3, $result['trashed_objects']);
        }
        self::assertSame([], ExpMcpFakeKernel::mutated(), 'the trash was touched without a matching count');
        self::assertNotNull(self::at('guard:assertPolicy(content/cleantrash)'));
    }

    public function testPurgeAnEmptyTrashIsANoOp(): void
    {
        $result = $this->tool(expMcpTrashTool::class)->runWrite(action: 'purge_all', confirm_objects: 0);

        self::assertFalse($result['performed']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    // ── order checks for what needs the real kernel ────────────────────────

    /**
     * @return iterable<string, array{string, string, list<string>, list<string>, bool}>
     *   file, method, guard needles, mutation needles, check nesting. Needles
     *   are the code without whitespace and comments.
     */
    public static function guardOrder(): iterable
    {
        $role = 'classes/tools/expmcprolewritetool.php';
        yield 'role assign'        => [$role, 'assignment', ['assertPolicy(\'role\',\'assign\')', 'in_array($targetObjectId,$own,true)'], ['->assignToUser(', '->removeUserAssignment('], true];
        yield 'role add_policy'    => [$role, 'addPolicy', ['assertPolicy(\'role\',\'update\')', 'assertNotOwnRole('], ['->appendPolicy('], true];
        yield 'role remove_policy' => [$role, 'removePolicy', ['assertPolicy(\'role\',\'update\')', 'assertNotOwnRole('], ['->removeThis('], true];
        yield 'role create_role'   => [$role, 'createRole', ['assertPolicy(\'role\',\'create\')'], ['->store('], true];
        yield 'role gate'          => [$role, 'run', ['assertWritable('], ['assignment(', 'addPolicy(', 'removePolicy(', 'createRole('], true];

        $url = 'classes/tools/expmcpurlwritetool.php';
        yield 'url wildcard_add'    => [$url, 'wildcardAdd', ['assertPolicy(\'content\',\'urltranslator\')'], ['eZURLWildcard::removeByIDs(', '->store('], true];
        yield 'url wildcard_remove' => [$url, 'wildcardRemove', ['assertPolicy(\'content\',\'urltranslator\')'], ['eZURLWildcard::removeByIDs('], true];
        yield 'url alias_add'       => [$url, 'aliasAdd', ['assertCan(', 'assertPolicy(\'content\',\'urltranslator\')', 'assertMayRemoveAliasTo('], ['removeElements('], false];
        yield 'url alias_remove'    => [$url, 'aliasRemove', ['assertMayRemoveAliasTo('], ['removeElements('], false];
        yield 'url gate'            => [$url, 'run', ['assertWritable('], ['aliasAdd(', 'aliasRemove(', 'wildcardAdd(', 'wildcardRemove('], true];

        $class = 'classes/tools/expmcpclasswritetool.php';
        yield 'class write'  => [$class, 'run', ['assertMayModifyClasses()'], ['setField(', 'addAttribute(', 'removeAttribute(', 'setAttributeField('], true];
        yield 'class policy' => [$class, 'assertMayModifyClasses', ['->activate()'], ['hasAccessTo('], true];

        $meta = 'classes/tools/expmcpcontentmetawritetool.php';
        yield 'meta gate'              => [$meta, 'run', ['assertWritable(', 'resolveObject(', '->activate()'], ['setSection(', 'setState(', 'removeTranslation(', 'reindex('], true];
        yield 'meta remove_translation' => [$meta, 'removeTranslation', ['assertCan($object,\'edit\')'], ['::operation('], true];
        yield 'meta always_available'   => [$meta, 'setAlwaysAvailable', ['assertCan($object,\'edit\')'], ['::operation('], true];
        yield 'meta initial_language'   => [$meta, 'setInitialLanguage', ['assertCan($object,\'edit\')'], ['::operation('], true];
        yield 'meta relation'           => [$meta, 'relation', ['assertCan($object,\'edit\')'], ['->addRelatedObject(', '->removeContentObjectRelation(', '::operation('], false];
        yield 'meta restore_version'    => [$meta, 'restoreVersion', ['assertCan($object,\'edit\')'], ['->store(', '::operation(', 'copyRevertTo('], false];
        yield 'meta reindex'            => [$meta, 'reindex', ['assertCan($object,\'edit\')'], ['eZSearch::', 'addObject('], true];
        yield 'meta remove_archived'    => [$meta, 'removeArchivedVersions', ['assertCan($object,\'edit\')', '->canVersionRemove()'], ['->removeThis('], true];
        yield 'meta set_remote_id'      => [$meta, 'setRemoteId', ['assertCan($object,\'edit\')'], ['remoteIdHolder(', '->setAttribute(', '->sync(', 'registerSearch('], true];
        yield 'meta add_translation'    => [$meta, 'addTranslation', ['assertCan($object,\'edit\',$locale)'], ['createNewVersionIn(', '->fromString(', 'publishSynchronously('], true];
        yield 'meta republish'          => [$meta, 'republish', ['assertCan($object,\'edit\')'], ['publishSynchronously('], true];

        $trash = 'classes/tools/expmcptrashtool.php';
        yield 'trash restore' => [$trash, 'restore', ['assertCan($object,\'restore\')', 'assertCanCreate($parent,$class)'], ['->assignToNode(', '->store('], true];
        yield 'trash purge'   => [$trash, 'purge', ['assertCan($object,\'remove\')'], ['$object->purge('], true];

        $user = 'classes/tools/expmcpusertool.php';
        yield 'user set_password' => [$user, 'setPassword', ['assertCan($object,\'edit\')'], ['eZUserOperationCollection::password('], true];
        yield 'user set_enabled'  => [$user, 'setEnabled', ['assertCan($object,\'edit\')'], ['->store(', '->setAttribute('], true];
    }

    /**
     * @param list<string> $guards
     * @param list<string> $mutations
     */
    #[DataProvider('guardOrder')]
    public function testGuardPrecedesMutation(string $file, string $method, array $guards, array $mutations, bool $checkNesting): void
    {
        [$code, $depthAt] = self::methodCode($file, $method);

        self::assertDoesNotMatchRegularExpression('/if\((false|0|!true)\)|&&false|\|\|true\)/', $code, "{$method}() has a dead or always-true branch");

        $mutationAt = null;
        foreach ($mutations as $needle) {
            $pos = strpos($code, $needle);
            if ($pos !== false && ($mutationAt === null || $pos < $mutationAt)) {
                $mutationAt = $pos;
            }
        }
        self::assertNotNull($mutationAt, "{$method}(): none of the mutating calls found: " . implode(', ', $mutations));

        foreach ($guards as $needle) {
            $pos = strpos($code, $needle);
            self::assertNotFalse($pos, "{$method}(): guard {$needle} is gone");
            self::assertLessThan($mutationAt, $pos, "{$method}(): {$needle} must come before the first mutation");
            if ($checkNesting) {
                self::assertLessThanOrEqual(
                    $depthAt($mutationAt),
                    $depthAt($pos),
                    "{$method}(): {$needle} sits in a deeper block than the mutation, so it can be skipped"
                );
            }
        }
    }

    /**
     * The method's code without comments and whitespace, and a function from
     * an offset in it to the brace depth there.
     *
     * @return array{string, Closure(int): int}
     */
    private static function methodCode(string $relative, string $name): array
    {
        $tokens = token_get_all((string)file_get_contents(dirname(__DIR__, 3) . '/' . $relative));
        $count  = count($tokens);
        $code   = '';
        $marks  = [];
        $depth  = 0;
        $inBody = false;
        $found  = false;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $text  = is_array($token) ? $token[1] : $token;
            $id    = is_array($token) ? $token[0] : null;

            if (!$found) {
                if ($id === T_FUNCTION) {
                    for ($j = $i + 1; $j < $count; $j++) {
                        if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                            continue;
                        }
                        $found = is_array($tokens[$j]) && $tokens[$j][0] === T_STRING && $tokens[$j][1] === $name;
                        break;
                    }
                }
                continue;
            }

            if (in_array($id, [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
                continue;
            }
            $opens = $text === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES;
            if ($opens && !$inBody) {
                $inBody = true;
            } elseif (!$inBody) {
                continue;
            }

            if ($opens) {
                $depth++;
            }
            $marks[] = [strlen($code), $depth];
            $code   .= $text;
            if ($text === '}') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
        }

        self::assertTrue($found && $inBody, "{$name}() not found in {$relative}");

        return [$code, static function (int $offset) use ($marks): int {
            $depth = 0;
            foreach ($marks as [$start, $at]) {
                if ($start > $offset) {
                    break;
                }
                $depth = $at;
            }

            return $depth;
        }];
    }
}
