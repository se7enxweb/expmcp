<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * exp_state_write against a subclass whose kernel access is a set of tables
 * in memory: gate order, free-id checks, translations, the priority rules
 * and the explicit linking of every object to the first state of a group
 * (the kernel skips it for a preset id), deletes with their counts.
 */
final class ExpMcpStateWriteTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        ExpMcpTestSupport::load();
    }

    protected function setUp(): void
    {
        expMcpStructureWriteFixture::reset();
    }

    /**
     * Languages eng-GB (2) and ger-DE (4). Groups: 2 ez_lock (internal),
     * 5 review with states 10 draft (0), 11 checked (1), 12 final (2), and
     * 6 empty without states. Ten objects; state 10 holds 7 of them, 11
     * holds 3.
     */
    private function tool(bool $open = true): expMcpStateWriteTool
    {
        return new class(...expMcpStructureWriteFixture::toolArgs($open)) extends expMcpStateWriteTool {
            public array $groups = [
                2 => ['id' => 2, 'identifier' => 'ez_lock', 'default_language_id' => 2],
                5 => ['id' => 5, 'identifier' => 'review', 'default_language_id' => 2],
                6 => ['id' => 6, 'identifier' => 'empty', 'default_language_id' => 4],
            ];

            public array $states = [
                1  => ['id' => 1, 'group_id' => 2, 'identifier' => 'not_locked', 'priority' => 0, 'default_language_id' => 2],
                10 => ['id' => 10, 'group_id' => 5, 'identifier' => 'draft', 'priority' => 0, 'default_language_id' => 2],
                11 => ['id' => 11, 'group_id' => 5, 'identifier' => 'checked', 'priority' => 1, 'default_language_id' => 2],
                12 => ['id' => 12, 'group_id' => 5, 'identifier' => 'final', 'priority' => 2, 'default_language_id' => 2],
            ];

            /** state id => object count */
            public array $links = [1 => 10, 10 => 7, 11 => 3];

            public int $objects = 10;

            /** state id => policy limitation values naming it */
            public array $policies = [];

            /** What the store calls received. */
            public array $stored = [];

            protected function languages()
            {
                return ['eng-GB' => 2, 'ger-DE' => 4];
            }

            protected function groupRow($id)
            {
                return $this->groups[(int)$id] ?? null;
            }

            protected function groupIdByIdentifier($identifier)
            {
                foreach ($this->groups as $row) {
                    if ($row['identifier'] === $identifier) {
                        return $row['id'];
                    }
                }

                return null;
            }

            protected function stateRow($id)
            {
                return $this->states[(int)$id] ?? null;
            }

            protected function groupStates($groupId)
            {
                $rows = array_values(array_filter($this->states, static fn(array $s): bool => $s['group_id'] === (int)$groupId));
                usort($rows, static fn(array $a, array $b): int => [$a['priority'], $a['id']] <=> [$b['priority'], $b['id']]);

                return $rows;
            }

            protected function linkedObjectCount(array $stateIds)
            {
                $n = 0;
                foreach ($stateIds as $id) {
                    $n += $this->links[(int)$id] ?? 0;
                }

                return $n;
            }

            protected function policyReferences($groupIdentifier, array $stateIds, $wholeGroup)
            {
                $n = 0;
                foreach ($stateIds as $id) {
                    $n += $this->policies[(int)$id] ?? 0;
                }

                return $n;
            }

            protected function storeGroup($presetId, $identifier, array $translations)
            {
                $id = $presetId ?? max(array_keys($this->groups)) + 1;
                ExpMcpFakeKernel::$log[] = 'kernel:storeGroup(' . $id . ')';
                $this->groups[$id] = ['id' => $id, 'identifier' => $identifier, 'default_language_id' => $this->languages()[array_key_first($translations)]];
                $this->stored[]    = ['group', $id, $translations];

                return $id;
            }

            protected function storeState($groupId, $presetId, $identifier, $priority, array $translations)
            {
                $id = $presetId ?? max(array_keys($this->states)) + 1;
                ExpMcpFakeKernel::$log[] = 'kernel:storeState(' . $id . ',p' . $priority . ')';
                $this->states[$id] = ['id' => $id, 'group_id' => (int)$groupId, 'identifier' => $identifier, 'priority' => $priority,
                                      'default_language_id' => $this->languages()[array_key_first($translations)]];
                $this->stored[]    = ['state', $id, $translations];

                return $id;
            }

            protected function linkUnlinkedObjects($groupId, $stateId)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:linkUnlinkedObjects(' . $groupId . ',' . $stateId . ')';
                $this->links[$stateId] = $this->objects;

                return $this->objects;
            }

            protected function changeGroup($id, $identifier, ?array $translations)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:changeGroup(' . $id . ')';
                $this->stored[] = ['change_group', $id, $identifier, $translations];
            }

            protected function changeState($id, $identifier, ?array $translations)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:changeState(' . $id . ')';
                $this->stored[] = ['change_state', $id, $identifier, $translations];
            }

            protected function renumberStates(array $stateIds)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:renumberStates(' . implode(',', $stateIds) . ')';
            }

            protected function removeStates($groupId, array $stateIds, $moveTo)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:removeStates(' . implode(',', $stateIds) . '->' . ($moveTo ?? 'none') . ')';
            }

            protected function removeGroup($id)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:removeGroup(' . $id . ')';
            }

            protected function begin()
            {
                ExpMcpFakeKernel::$log[] = 'db:begin';
            }

            protected function commit()
            {
                ExpMcpFakeKernel::$log[] = 'db:commit';
            }

            protected function rollback()
            {
                ExpMcpFakeKernel::$log[] = 'db:rollback';
            }

            protected function correctSequences(array $tables)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:correctSequences(' . implode(',', $tables) . ')';

                return array_fill_keys($tables, ['action' => 'auto_increment']);
            }

            protected function statesChanged($groupId)
            {
                ExpMcpFakeKernel::$log[] = 'cache:statesChanged(' . $groupId . ')';
            }
        };
    }

    // ── gates ──────────────────────────────────────────────────────────────

    /** @return iterable<string, array{array}> */
    public static function anyAction(): iterable
    {
        yield 'create_group' => [['action' => 'create_group', 'identifier' => 'x', 'translations' => ['eng-GB' => ['name' => 'X']]]];
        yield 'create_state' => [['action' => 'create_state', 'group_id' => 6, 'identifier' => 'x', 'translations' => ['eng-GB' => ['name' => 'X']]]];
        yield 'update'       => [['action' => 'update', 'state_id' => 11, 'priority' => 0]];
        yield 'delete'       => [['action' => 'delete', 'state_id' => 12, 'confirm_objects' => 0]];
    }

    #[DataProvider('anyAction')]
    public function testClosedWriteGateReachesNothing(array $args): void
    {
        $result = $this->tool(false)->run(...$args);

        self::assertFalse($result['performed']);
        self::assertStringContainsString('needs write access, which is off', $result['error']);
        self::assertSame([], ExpMcpFakeKernel::$log);
    }

    #[DataProvider('anyAction')]
    public function testMissingPolicyRefusesBeforeTheKernel(array $args): void
    {
        expMcpStructureWriteFixture::$deniedPolicies = ['state/administrate'];

        $result = $this->tool()->run(...$args);

        self::assertFalse($result['performed']);
        self::assertStringContainsString("no 'state/administrate' policy", $result['error']);
        self::assertSame(['guard:assertPolicy(state/administrate)'], ExpMcpFakeKernel::$log);
    }

    // ── create_group ───────────────────────────────────────────────────────

    public function testCreateGroupWithAFreeIdAndTranslations(): void
    {
        $tool   = $this->tool();
        $result = $tool->run(action: 'create_group', group_id: 9, identifier: 'workflow',
                             translations: ['ger-DE' => ['name' => 'Ablauf', 'description' => 'Stand'], 'eng-GB' => 'Workflow']);

        self::assertTrue($result['performed']);
        self::assertSame(9, $result['group_id']);
        self::assertSame('ger-DE', $result['default_language']);
        self::assertSame(['ger-DE', 'eng-GB'], $result['languages']);
        self::assertSame(['group', 9, ['ger-DE' => ['name' => 'Ablauf', 'description' => 'Stand'], 'eng-GB' => ['name' => 'Workflow', 'description' => '']]],
                         $tool->stored[0]);
        self::assertSame([
            'guard:assertPolicy(state/administrate)',
            'kernel:storeGroup(9)',
            'kernel:correctSequences(ezcobj_state_group)',
            'guard:audit(state.create_group)',
        ], ExpMcpFakeKernel::$log);
    }

    public function testCreateGroupWithoutIdLeavesTheSequenceAlone(): void
    {
        $result = $this->tool()->run(action: 'create_group', identifier: 'workflow', translations: ['eng-GB' => ['name' => 'Workflow']]);

        self::assertSame(7, $result['group_id']);
        self::assertSame(['kernel:storeGroup(7)'], expMcpStructureWriteFixture::kernelCalls());
    }

    /** @return iterable<string, array{array, string}> */
    public static function badGroup(): iterable
    {
        $t = ['eng-GB' => ['name' => 'X']];
        yield 'reserved prefix'     => [['identifier' => 'ez_mine', 'translations' => $t], 'reserved'];
        yield 'upper case'          => [['identifier' => 'Review2', 'translations' => $t], "Identifier 'Review2' is invalid"];
        yield 'too long'            => [['identifier' => str_repeat('a', 46), 'translations' => $t], 'longer than 45'];
        yield 'identifier in use'   => [['identifier' => 'review', 'translations' => $t], 'exists already (group 5)'];
        yield 'no translations'     => [['identifier' => 'x'], '"translations" must map'];
        yield 'unknown locale'      => [['identifier' => 'x', 'translations' => ['fre-FR' => ['name' => 'X']]], 'eng-GB, ger-DE'];
        yield 'no name'             => [['identifier' => 'x', 'translations' => ['eng-GB' => ['description' => 'd']]], '"name" is required'];
        yield 'unknown key'         => [['identifier' => 'x', 'translations' => ['eng-GB' => ['title' => 'X']]], 'unknown key(s) title'];
        yield 'name too long'       => [['identifier' => 'x', 'translations' => ['eng-GB' => ['name' => str_repeat('n', 46)]]], 'longer than 45'];
        yield 'taken id'            => [['identifier' => 'x', 'translations' => $t, 'group_id' => 5], "State group id 5 is taken by group 'review'"];
    }

    #[DataProvider('badGroup')]
    public function testCreateGroupValidatesBeforeWriting(array $args, string $message): void
    {
        $result = $this->tool()->run(...['action' => 'create_group'] + $args);

        self::assertFalse($result['performed']);
        self::assertStringContainsString($message, $result['error']);
        self::assertSame([], expMcpStructureWriteFixture::kernelCalls());
    }

    // ── create_state ───────────────────────────────────────────────────────

    public function testFirstStateWithPresetIdIsTheDefaultAndLinksEveryObject(): void
    {
        $result = $this->tool()->run(action: 'create_state', group_id: 6, state_id: 40, identifier: 'open',
                                     translations: ['ger-DE' => ['name' => 'Offen']]);

        self::assertTrue($result['performed']);
        self::assertSame(40, $result['state_id']);
        self::assertSame(0, $result['priority']);
        self::assertTrue($result['is_default']);
        self::assertSame(10, $result['objects_linked']);
        self::assertSame(10, $result['objects_total']);
        self::assertSame([
            'guard:assertPolicy(state/administrate)',
            'db:begin',
            'kernel:storeState(40,p0)',
            'kernel:linkUnlinkedObjects(6,40)',
            'db:commit',
            'kernel:correctSequences(ezcobj_state)',
            'cache:statesChanged(6)',
            'guard:audit(state.create_state)',
        ], ExpMcpFakeKernel::$log);
        self::assertSame(10, expMcpStructureWriteFixture::$audits[0]['details']['objects_linked']);
    }

    public function testFirstStateRefusesAnotherPriority(): void
    {
        $result = $this->tool()->run(action: 'create_state', group_id: 6, identifier: 'open', priority: 2,
                                     translations: ['eng-GB' => ['name' => 'Open']]);

        self::assertStringContainsString('first state is the default and gets priority 0', $result['error']);
        self::assertSame([], expMcpStructureWriteFixture::kernelCalls());
    }

    public function testLaterStateIsAppendedAndLinksNothing(): void
    {
        $result = $this->tool()->run(action: 'create_state', group_id: 5, identifier: 'published',
                                     translations: ['eng-GB' => ['name' => 'Published']]);

        self::assertSame(3, $result['priority']);
        self::assertFalse($result['is_default']);
        self::assertArrayNotHasKey('objects_linked', $result);
        self::assertNull(expMcpStructureWriteFixture::at('kernel:linkUnlinkedObjects'));
        self::assertNull(expMcpStructureWriteFixture::at('kernel:correctSequences'));
    }

    public function testLaterStateTakesAFreePriority(): void
    {
        $result = $this->tool()->run(action: 'create_state', group_id: 5, identifier: 'published', priority: 7,
                                     translations: ['eng-GB' => ['name' => 'Published']]);

        self::assertSame(7, $result['priority']);
        self::assertNotNull(expMcpStructureWriteFixture::at('kernel:storeState(13,p7)'));
    }

    /** @return iterable<string, array{array, string}> */
    public static function badState(): iterable
    {
        $t = ['eng-GB' => ['name' => 'X']];
        yield 'no group'          => [['identifier' => 'x', 'translations' => $t], 'requires "group_id"'];
        yield 'missing group'     => [['group_id' => 99, 'identifier' => 'x', 'translations' => $t], 'State group 99 does not exist'];
        yield 'internal group'    => [['group_id' => 2, 'identifier' => 'x', 'translations' => $t], 'internal to the kernel'];
        yield 'same identifier'   => [['group_id' => 5, 'identifier' => 'checked', 'translations' => $t], "has a state 'checked' already (state 11)"];
        yield 'priority held'     => [['group_id' => 5, 'identifier' => 'x', 'translations' => $t, 'priority' => 1], "Priority 1 is held by state 'checked'"];
        yield 'default held'      => [['group_id' => 5, 'identifier' => 'x', 'translations' => $t, 'priority' => 0], 'the default state'];
        yield 'taken state id'    => [['group_id' => 5, 'identifier' => 'x', 'translations' => $t, 'state_id' => 1], "State id 1 is taken by state 'not_locked' of group 2"];
    }

    #[DataProvider('badState')]
    public function testCreateStateValidatesBeforeWriting(array $args, string $message): void
    {
        $result = $this->tool()->run(...['action' => 'create_state'] + $args);

        self::assertFalse($result['performed']);
        self::assertStringContainsString($message, $result['error']);
        self::assertSame([], expMcpStructureWriteFixture::kernelCalls());
    }

    // ── update ─────────────────────────────────────────────────────────────

    public function testMovingAStateRenumbersTheGroup(): void
    {
        $result = $this->tool()->run(action: 'update', state_id: 12, priority: 0);

        self::assertTrue($result['performed']);
        self::assertSame([12, 10, 11], $result['order']);
        self::assertSame(['kernel:renumberStates(12,10,11)'], expMcpStructureWriteFixture::kernelCalls());
        self::assertSame('state.update_state', expMcpStructureWriteFixture::$audits[0]['action']);
    }

    public function testMovingPastTheEndAppends(): void
    {
        $result = $this->tool()->run(action: 'update', state_id: 10, priority: 99);

        self::assertSame([11, 12, 10], $result['order']);
    }

    public function testStateTranslationsAndIdentifier(): void
    {
        $tool   = $this->tool();
        $result = $tool->run(action: 'update', state_id: 11, identifier: 'reviewed',
                             translations: ['ger-DE' => ['name' => 'Geprüft']]);

        self::assertSame(['identifier', 'translations'], $result['changed']);
        self::assertSame(['change_state', 11, 'reviewed', ['ger-DE' => ['name' => 'Geprüft', 'description' => '']]], $tool->stored[0]);
    }

    public function testGroupUpdate(): void
    {
        $tool   = $this->tool();
        $result = $tool->run(action: 'update', group_id: 5, translations: ['ger-DE' => ['name' => '', 'description' => '']]);

        self::assertTrue($result['performed']);
        self::assertSame(['change_group', 5, null, ['ger-DE' => ['name' => '', 'description' => '']]], $tool->stored[0]);
        self::assertSame('state.update_group', expMcpStructureWriteFixture::$audits[0]['action']);
    }

    /** @return iterable<string, array{array, string}> */
    public static function badUpdate(): iterable
    {
        yield 'nothing named'            => [[], 'requires "state_id"'];
        yield 'priority on a group'      => [['group_id' => 5, 'priority' => 1], 'pass "state_id" to move a state'];
        yield 'nothing to change'        => [['state_id' => 11], 'needs "identifier", "translations" or "priority"'];
        yield 'wrong group'              => [['state_id' => 11, 'group_id' => 6, 'priority' => 0], 'belongs to group 5, not to group 6'];
        yield 'removes default language' => [['state_id' => 11, 'translations' => ['eng-GB' => ['name' => '']]], 'eng-GB is the default language'];
        yield 'internal group'           => [['state_id' => 1, 'identifier' => 'x'], 'internal to the kernel'];
        yield 'clashing identifier'      => [['state_id' => 11, 'identifier' => 'final'], "has a state 'final' already (state 12)"];
        yield 'description without name' => [['group_id' => 5, 'translations' => ['ger-DE' => ['description' => 'd']]], 'leave both empty to remove'];
    }

    #[DataProvider('badUpdate')]
    public function testUpdateValidatesBeforeWriting(array $args, string $message): void
    {
        $result = $this->tool()->run(...['action' => 'update'] + $args);

        self::assertFalse($result['performed']);
        self::assertStringContainsString($message, $result['error']);
        self::assertSame([], expMcpStructureWriteFixture::kernelCalls());
    }

    // ── delete ─────────────────────────────────────────────────────────────

    public function testDeletingALinkedStateAsksForTheCount(): void
    {
        $tool  = $this->tool();
        $asked = $tool->run(action: 'delete', state_id: 10);

        self::assertFalse($asked['performed']);
        self::assertTrue($asked['confirmation_required']);
        self::assertSame(7, $asked['linked_objects']);
        self::assertSame(11, $asked['objects_move_to_state']);
        self::assertSame([], expMcpStructureWriteFixture::kernelCalls());

        $wrong = $tool->run(action: 'delete', state_id: 10, confirm_objects: 6);
        self::assertTrue($wrong['confirmation_required']);

        $done = $tool->run(action: 'delete', state_id: 10, confirm_objects: 7);

        self::assertTrue($done['performed']);
        self::assertSame(11, $done['objects_moved_to_state']);
        self::assertSame(['kernel:removeStates(10->11)', 'kernel:renumberStates(11,12)'], expMcpStructureWriteFixture::kernelCalls());
        self::assertSame('state.delete_state', expMcpStructureWriteFixture::$audits[0]['action']);
    }

    public function testDeletingAnUnlinkedStateNeedsNoCount(): void
    {
        $result = $this->tool()->run(action: 'delete', state_id: 12);

        self::assertTrue($result['performed']);
        self::assertNull($result['objects_moved_to_state']);
    }

    public function testStateNamedByAPolicyIsNotDeleted(): void
    {
        $tool = $this->tool();
        $tool->policies = [12 => 2];

        $result = $tool->run(action: 'delete', state_id: 12, confirm_objects: 0);

        self::assertFalse($result['performed']);
        self::assertSame(2, $result['policy_limitations']);
        self::assertStringContainsString('exp_role_write', $result['error']);
        self::assertSame([], expMcpStructureWriteFixture::kernelCalls());
    }

    public function testDeletingAGroupCountsAllItsObjects(): void
    {
        $tool  = $this->tool();
        $asked = $tool->run(action: 'delete', group_id: 5);

        self::assertSame(10, $asked['linked_objects']);
        self::assertSame([10, 11, 12], $asked['states']);
        self::assertSame([], expMcpStructureWriteFixture::kernelCalls());

        $done = $tool->run(action: 'delete', group_id: 5, confirm_objects: 10);

        self::assertTrue($done['performed']);
        self::assertSame(['kernel:removeGroup(5)'], expMcpStructureWriteFixture::kernelCalls());
        self::assertSame('state.delete_group', expMcpStructureWriteFixture::$audits[0]['action']);
    }

    public function testInternalGroupIsNotDeleted(): void
    {
        $result = $this->tool()->run(action: 'delete', group_id: 2, confirm_objects: 10);

        self::assertStringContainsString('internal to the kernel', $result['error']);
        self::assertSame([], expMcpStructureWriteFixture::kernelCalls());
    }

    public function testDeleteOfAMissingState(): void
    {
        $result = $this->tool()->run(action: 'delete', state_id: 999999999, confirm_objects: 0);

        self::assertStringContainsString('State 999999999 does not exist', $result['error']);
    }
}
