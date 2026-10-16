<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * exp_role_write with fixed ids and full limitations, against a subclass
 * whose kernel access is in memory: create_role with role_id and add_policy
 * with policy_id only when the id is free (and the sequence corrected after
 * the insert), limitation identifiers and values checked against the
 * module's function definition, Subtree values stored as path strings,
 * Node values as node ids, and assign with a Subtree or Section limit.
 */
final class ExpMcpRoleWriteIdsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        ExpMcpTestSupport::load();
    }

    protected function setUp(): void
    {
        expMcpClassRoleWriteFixture::reset();
    }

    /**
     * Roles 1 "Anonymous" (held by the write account) and 3 "Editor";
     * policy 10 exists; nodes 2, 5, 60; sections 1 and 3; object 70 is a
     * group with 4 accounts, 80 a user.
     */
    private function tool(bool $roleWrite = true, mixed $grantCheck = true): expMcpRoleWriteTool
    {
        $tool = new class(...expMcpClassRoleWriteFixture::toolArgs($roleWrite)) extends expMcpRoleWriteTool {
            public array $roles = [1 => 'Anonymous', 3 => 'Editor'];

            public array $rawRoles = [1 => ['id' => 1, 'name' => 'Anonymous', 'version' => 0],
                                      3 => ['id' => 3, 'name' => 'Editor', 'version' => 0],
                                      8 => ['id' => 8, 'name' => 'Editor', 'version' => 3]];

            public array $policies = [10 => ['id' => 10, 'role_id' => 3, 'module_name' => 'content', 'function_name' => 'read']];

            public array $paths = [2 => '/1/2/', 5 => '/1/5/', 60 => '/1/2/60/'];

            public mixed $grant = true;

            public ?array $appended = null;

            public ?array $assigned = null;

            protected function roleById($id)
            {
                return isset($this->roles[(int)$id]) ? expMcpClassRoleWriteFixture::row(['id' => (int)$id, 'name' => $this->roles[(int)$id]], 'role') : null;
            }

            protected function roleByName($name)
            {
                $id = array_search((string)$name, $this->roles, true);

                return $id === false ? null : $this->roleById($id);
            }

            protected function roleRow($id)
            {
                return $this->rawRoles[(int)$id] ?? null;
            }

            protected function policyRow($id)
            {
                return $this->policies[(int)$id] ?? null;
            }

            protected function heldRoleIds(array $objectIds)
            {
                return $objectIds === [12, 42] ? [1] : [];
            }

            protected function moduleFunctions($module)
            {
                $class   = ['name' => 'Class', 'values' => [], 'class' => 'X', 'function' => 'classes', 'parameter' => []];
                $section = ['name' => 'Section', 'values' => [], 'class' => 'X', 'function' => 'sections', 'parameter' => []];
                $owner   = ['name' => 'Owner', 'values' => [['Name' => 'Self', 'value' => '1']]];
                $node    = ['name' => 'Node', 'values' => []];
                $subtree = ['name' => 'Subtree', 'values' => []];
                $lock    = ['name' => 'StateGroup_review', 'values' => [], 'class' => 'X', 'function' => 'states', 'parameter' => [2]];
                $lang    = ['name' => 'Language', 'values' => [], 'class' => 'X', 'function' => 'languages', 'parameter' => []];
                $depth   = ['name' => 'ParentDepth', 'values' => [], 'class' => 'X', 'function' => 'broken', 'parameter' => []];

                return match ($module) {
                    'content' => [
                        'read'   => ['Class' => $class, 'Section' => $section, 'Owner' => $owner, 'Node' => $node,
                                     'Subtree' => $subtree, 'StateGroup_review' => $lock],
                        'create' => ['Class' => $class, 'ParentClass' => ['name' => 'ParentClass'] + $class, 'Language' => $lang,
                                     'ParentDepth' => $depth, 'Subtree' => $subtree],
                        'dashboard' => [],
                    ],
                    'section' => ['assign' => ['Class' => $class, 'Section' => $section, 'Owner' => $owner,
                                               'NewSection' => ['name' => 'NewSection'] + $section]],
                    'user'    => ['login' => ['SiteAccess' => ['name' => 'SiteAccess', 'values' => [], 'class' => 'X',
                                                               'function' => 'siteaccesses', 'parameter' => []]]],
                    default   => null,
                };
            }

            protected function limitationValueIds(array $definition)
            {
                return match ($definition['function']) {
                    'classes'      => ['1', '2', '16'],
                    'sections'     => ['1', '3'],
                    'states'       => ['1', '2'],
                    'languages'    => ['eng-GB', 'ger-DE'],
                    'siteaccesses' => [(string)crc32('site')],
                    default        => null,
                };
            }

            protected function nodePath($nodeId)
            {
                return $this->paths[(int)$nodeId] ?? null;
            }

            protected function sectionExists($sectionId)
            {
                return in_array((int)$sectionId, [1, 3], true);
            }

            protected function target($objectId, $login)
            {
                return match ((int)$objectId) {
                    70      => ['id' => 70, 'is_group' => true, 'users' => 4],
                    80      => ['id' => 80, 'is_group' => false, 'users' => 1],
                    12      => ['id' => 12, 'is_group' => true, 'users' => 1],
                    default => throw new RuntimeException("Object {$objectId} does not exist."),
                };
            }

            protected function assignToUser($role, $targetObjectId, $limitIdent, $limitValue)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:assignToUser(' . $targetObjectId . ')';
                $this->assigned = [(int)$role->attribute('id'), $targetObjectId, $limitIdent, $limitValue];
            }

            protected function removeUserAssignment($role, $targetObjectId)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:removeUserAssignment(' . $targetObjectId . ')';
            }

            protected function newRole($name, $presetId)
            {
                return expMcpClassRoleWriteFixture::row(['id' => $presetId, 'name' => $name], 'role');
            }

            protected function appendPolicy($role, $module, $function, array $limits, $presetId)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:appendPolicy(' . ($presetId ?? 'new') . ')';
                $this->appended = ['role_id' => (int)$role->attribute('id'), 'module' => $module, 'function' => $function,
                                   'limits' => $limits, 'preset' => $presetId];

                return $presetId ?? 950;
            }

            protected function correctSequences(array $tables)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:correctSequences(' . implode(',', $tables) . ')';

                return array_fill_keys($tables, ['max' => 0, 'next' => 0, 'action' => 'test']);
            }

            protected function expire(array $objectIds)
            {
                ExpMcpFakeKernel::$log[] = 'expire(' . implode(',', $objectIds) . ')';
            }

            protected function grantCheck()
            {
                return $this->grant;
            }
        };
        $tool->grant = $grantCheck;

        return $tool;
    }

    // ── create_role ────────────────────────────────────────────────────────

    public function testCreateRoleWithAFreeIdStoresItAndThenCorrectsTheSequence(): void
    {
        $result = $this->tool()->run(action: 'create_role', role: 'Reviewer', role_id: 20, confirm: true);

        self::assertTrue($result['performed'], json_encode($result));
        self::assertSame(20, $result['role_id']);
        self::assertSame(['ezrole'], array_keys($result['sequences']));
        self::assertLessThan(expMcpClassRoleWriteFixture::at('kernel:correctSequences(ezrole)'), expMcpClassRoleWriteFixture::at('kernel:role.store(20)'));
        self::assertLessThan(expMcpClassRoleWriteFixture::at('kernel:role.store'), expMcpClassRoleWriteFixture::at('guard:assertPolicy(role/create)'));
        self::assertSame(['action' => 'role.create_role', 'details' => ['role_id' => 20, 'role' => 'Reviewer', 'preset_id' => true]],
                         expMcpClassRoleWriteFixture::$audits[0]);
    }

    public function testCreateRoleWithoutIdGetsAKernelId(): void
    {
        $result = $this->tool()->run(action: 'create_role', role: 'Reviewer', confirm: true);

        self::assertSame(900, $result['role_id']);
        self::assertArrayNotHasKey('sequences', $result);
        self::assertNull(expMcpClassRoleWriteFixture::at('kernel:correctSequences'));
    }

    /** @return iterable<string, array{int, string}> */
    public static function takenRoleIds(): iterable
    {
        yield 'defined role'  => [3, "Role id 3 is taken by role 'Editor'"];
        yield 'other version' => [8, "Role id 8 is taken by role 'Editor'"];
        yield 'zero'          => [0, 'positive integer'];
    }

    #[DataProvider('takenRoleIds')]
    public function testCreateRoleRefusesATakenId(int $id, string $message): void
    {
        $result = $this->tool()->run(action: 'create_role', role: 'Reviewer', role_id: $id, confirm: true);

        self::assertFalse($result['performed']);
        self::assertStringContainsString($message, $result['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
        self::assertSame([], expMcpClassRoleWriteFixture::$audits);
    }

    public function testCreateRoleWithoutConfirmNamesTheIdAndWritesNothing(): void
    {
        $result = $this->tool()->run(action: 'create_role', role: 'Reviewer', role_id: 20);

        self::assertTrue($result['confirmation_required']);
        self::assertSame(20, $result['role_id']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testRoleWritesStayOffWithoutAllowRoleWrite(): void
    {
        $result = $this->tool(false)->run(action: 'create_role', role: 'Reviewer', role_id: 20, confirm: true);

        self::assertStringContainsString('AllowRoleWrite', $result['error']);
        self::assertSame([], ExpMcpFakeKernel::$log);
    }

    // ── add_policy: ids ────────────────────────────────────────────────────

    public function testAddPolicyWithAFreeIdAndSubtreePlusClassLimitations(): void
    {
        $tool   = $this->tool();
        $result = $tool->run(action: 'add_policy', role_id: 3, module: 'content', function: 'read', policy_id: 30,
                             limitations: ['Subtree' => [60, '/1/5/'], 'Class' => [16, '2'], 'Node' => 2], confirm: true);

        self::assertTrue($result['performed'], json_encode($result));
        self::assertSame(30, $result['policy_id']);
        $expected = ['Subtree' => ['/1/2/60/', '/1/5/'], 'Class' => ['16', '2'], 'Node' => ['2']];
        self::assertSame($expected, $result['limitations']);
        self::assertSame(['role_id' => 3, 'module' => 'content', 'function' => 'read', 'limits' => $expected, 'preset' => 30], $tool->appended);
        self::assertSame(['ezpolicy'], array_keys($result['sequences']));
        self::assertLessThan(expMcpClassRoleWriteFixture::at('kernel:correctSequences(ezpolicy)'), expMcpClassRoleWriteFixture::at('kernel:appendPolicy(30)'));
        self::assertTrue(expMcpClassRoleWriteFixture::$audits[0]['details']['preset_id']);
    }

    public function testAddPolicyWithoutIdUsesTheKernelAndNoSequences(): void
    {
        $result = $this->tool()->run(action: 'add_policy', role: 'Editor', module: 'content', function: 'read', confirm: true);

        self::assertSame(950, $result['policy_id']);
        self::assertArrayNotHasKey('sequences', $result);
        self::assertSame([], $result['limitations']);
    }

    public function testAddPolicyRefusesATakenPolicyId(): void
    {
        $result = $this->tool()->run(action: 'add_policy', role_id: 3, module: 'content', function: 'read', policy_id: 10, confirm: true);

        self::assertStringContainsString('Policy id 10 is taken (role 3, content/read)', $result['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testAddPolicyRefusesARoleTheWriteAccountHolds(): void
    {
        $result = $this->tool()->run(action: 'add_policy', role_id: 1, module: 'content', function: 'read', policy_id: 30, confirm: true);

        self::assertStringContainsString("holds the role 'Anonymous' itself", $result['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testTheGrantCheckSeesThePathStrings(): void
    {
        $check = new class {
            public array $seen = [];

            public function covers($module, $function, array $limits)
            {
                $this->seen = [$module, $function, $limits];

                return false;
            }
        };
        $result = $this->tool(true, $check)->run(action: 'add_policy', role_id: 3, module: 'content', function: 'read',
                                                  limitations: ['Subtree' => [60]], confirm: true);

        self::assertFalse($result['performed']);
        self::assertStringContainsString('PreventPrivilegeEscalation', $result['error']);
        self::assertSame(['content', 'read', ['Subtree' => ['/1/2/60/']]], $check->seen);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    // ── add_policy: limitation checks ──────────────────────────────────────

    /** @return iterable<string, array{string, string, array}> */
    public static function acceptedLimitations(): iterable
    {
        yield 'state group'   => ['content', 'read', ['StateGroup_review' => [1, 2]]];
        yield 'owner self'    => ['content', 'read', ['Owner' => [1]]];
        yield 'section'       => ['content', 'read', ['Section' => '3']];
        yield 'parent class'  => ['content', 'create', ['ParentClass' => [1], 'Class' => [16]]];
        yield 'language'      => ['content', 'create', ['Language' => ['ger-DE']]];
        yield 'new section'   => ['section', 'assign', ['NewSection' => [1, 3], 'Section' => [1]]];
        yield 'siteaccess'    => ['user', 'login', ['SiteAccess' => [crc32('site')]]];
    }

    #[DataProvider('acceptedLimitations')]
    public function testLimitationsTheFunctionAllowsAreStored(string $module, string $function, array $limitations): void
    {
        $result = $this->tool()->run(action: 'add_policy', role_id: 3, module: $module, function: $function,
                                     limitations: $limitations, confirm: true);

        self::assertTrue($result['performed'], json_encode($result));
        self::assertSame(array_keys($limitations), array_keys($result['limitations']));
        self::assertArrayNotHasKey('warnings', $result);
    }

    /** @return iterable<string, array{string, string, array, string}> */
    public static function refusedLimitations(): iterable
    {
        yield 'unknown module'       => ['nomodule', 'read', [], "There is no module 'nomodule'"];
        yield 'unknown function'     => ['content', 'fly', [], "Module 'content' has no function 'fly'"];
        yield 'unknown identifier'   => ['content', 'read', ['Language' => ['eng-GB']], "content/read has no limitation 'Language'"];
        yield 'none allowed'         => ['content', 'dashboard', ['Class' => [1]], 'It allows: (none)'];
        yield 'identifier case'      => ['content', 'read', ['subtree' => [2]], "has no limitation 'subtree'"];
        yield 'unknown class'        => ['content', 'read', ['Class' => [1, 99]], "Limitation 'Class' does not allow 99"];
        yield 'unknown section'      => ['content', 'read', ['Section' => [2]], "Limitation 'Section' does not allow 2"];
        yield 'owner not listed'     => ['content', 'read', ['Owner' => [2]], "Limitation 'Owner' does not allow 2"];
        yield 'unknown state'        => ['content', 'read', ['StateGroup_review' => [7]], 'does not allow 7'];
        yield 'unknown language'     => ['content', 'create', ['Language' => ['fre-FR']], 'does not allow fre-FR'];
        yield 'missing subtree node' => ['content', 'read', ['Subtree' => [61]], "'Subtree': node 61 does not exist"];
        yield 'wrong subtree path'   => ['content', 'read', ['Subtree' => ['/1/3/60/']], 'no node has the path /1/3/60/'];
        yield 'subtree text'         => ['content', 'read', ['Subtree' => ['media']], 'neither a node id nor a path string'];
        yield 'missing node'         => ['content', 'read', ['Node' => [61]], "'Node': node 61 does not exist"];
        yield 'node path'            => ['content', 'read', ['Node' => ['/1/2/']], "'Node': node /1/2/ does not exist"];
        yield 'empty values'         => ['content', 'read', ['Class' => []], 'needs at least one value'];
        yield 'nested value'         => ['content', 'read', ['Class' => [[1]]], 'must be a number or a string'];
        yield 'all modules'          => ['*', '*', ['Class' => [1]], 'Limitations need one module and one function'];
    }

    #[DataProvider('refusedLimitations')]
    public function testLimitationsTheFunctionDoesNotAllowAreRefused(string $module, string $function, array $limitations, string $message): void
    {
        $result = $this->tool()->run(action: 'add_policy', role_id: 3, module: $module, function: $function,
                                     limitations: $limitations, confirm: true);

        self::assertFalse($result['performed'] ?? true);
        self::assertStringContainsString($message, (string)$result['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
        self::assertSame([], expMcpClassRoleWriteFixture::$audits);
    }

    public function testValuesThatCannotBeListedAreStoredWithAWarning(): void
    {
        $result = $this->tool()->run(action: 'add_policy', role_id: 3, module: 'content', function: 'create',
                                     limitations: ['ParentDepth' => [2]], confirm: true);

        self::assertTrue($result['performed']);
        self::assertSame(['ParentDepth' => ['2']], $result['limitations']);
        self::assertStringContainsString("'ParentDepth' could not be listed", $result['warnings'][0]);
    }

    // ── assign with Subtree and Section ────────────────────────────────────

    public function testAssignWithASubtreeLimitPassesTheNodeId(): void
    {
        $tool   = $this->tool();
        $result = $tool->run(action: 'assign', role_id: 3, target_object_id: 80, limit_identifier: 'Subtree', limit_value: '60', confirm: true);

        self::assertTrue($result['performed'], json_encode($result));
        self::assertSame([3, 80, 'subtree', '60'], $tool->assigned);
        self::assertSame('Subtree', $result['limit_identifier']);
        self::assertLessThan(expMcpClassRoleWriteFixture::at('kernel:assignToUser'), expMcpClassRoleWriteFixture::at('guard:assertPolicy(role/assign)'));
        self::assertSame(['Subtree' => '60'], expMcpClassRoleWriteFixture::$audits[0]['details']['limit']);
    }

    public function testAssignWithASectionLimitToAGroupNeedsTheUserCount(): void
    {
        $tool = $this->tool();

        $first = $tool->run(action: 'assign', role: 'Editor', target_object_id: 70, limit_identifier: 'Section', limit_value: '3', confirm: true);
        self::assertTrue($first['confirmation_required']);
        self::assertSame(4, $first['users']);
        self::assertSame([], ExpMcpFakeKernel::mutated());

        $second = $tool->run(action: 'assign', role: 'Editor', target_object_id: 70, limit_identifier: 'Section', limit_value: '3',
                             confirm: true, confirm_users: 4);
        self::assertTrue($second['performed']);
        self::assertSame([3, 70, 'section', '3'], $tool->assigned);
    }

    /** @return iterable<string, array{int, string, string, string}> */
    public static function refusedAssignments(): iterable
    {
        yield 'missing node'     => [80, 'Subtree', '61', 'Node 61 does not exist'];
        yield 'subtree not id'   => [80, 'Subtree', '/1/2/', 'Node /1/2/ does not exist'];
        yield 'missing section'  => [80, 'Section', '2', 'Section 2 does not exist'];
        yield 'section not id'   => [80, 'Section', 'standard', 'Section standard does not exist'];
        yield 'other identifier' => [80, 'Class', '1', 'Subtree or Section'];
        yield 'own group'        => [12, 'Section', '1', 'is the write account'];
    }

    #[DataProvider('refusedAssignments')]
    public function testAssignRefusals(int $target, string $ident, string $value, string $message): void
    {
        $result = $this->tool()->run(action: 'assign', role_id: 3, target_object_id: $target, limit_identifier: $ident,
                                     limit_value: $value, confirm: true);

        self::assertFalse($result['performed']);
        self::assertStringContainsString($message, $result['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testSchemaDescribesTheIds(): void
    {
        $schema = expMcpRoleWriteTool::inputSchema();

        self::assertStringContainsString('create_role: the id to use, only if free', $schema['properties']['role_id']['description']);
        self::assertStringContainsString('add_policy: the id to use, only if free', $schema['properties']['policy_id']['description']);
    }
}
