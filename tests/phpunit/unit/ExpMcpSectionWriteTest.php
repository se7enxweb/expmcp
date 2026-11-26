<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * exp_section_write against a subclass whose kernel access is a table in
 * memory: gate order, free-id check before a fixed-id insert, the sequence
 * correction after it, the refusal of a delete while the section is used,
 * and the audit lines.
 */
final class ExpMcpSectionWriteTest extends TestCase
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
     * Sections 1 (standard) and 3 (media) exist; section 3 is used by two
     * objects.
     */
    private function tool(bool $open = true): expMcpSectionWriteTool
    {
        return new class(...expMcpStructureWriteFixture::toolArgs($open)) extends expMcpSectionWriteTool {
            /** @var array<int, array<string, mixed>> */
            public array $sections = [
                1 => ['id' => 1, 'name' => 'Standard', 'identifier' => 'standard', 'navigation_part_identifier' => 'ezcontentnavigationpart'],
                3 => ['id' => 3, 'name' => 'Media', 'identifier' => 'media', 'navigation_part_identifier' => 'ezmedianavigationpart'],
            ];

            /** @var array<int, array<string, int>> */
            public array $usage = [3 => ['objects' => 2, 'policy_limitations' => 0, 'role_assignments' => 1]];

            protected function sectionRow($id)
            {
                return $this->sections[(int)$id] ?? null;
            }

            protected function sectionIdByIdentifier($identifier)
            {
                foreach ($this->sections as $row) {
                    if ($row['identifier'] === $identifier) {
                        return (int)$row['id'];
                    }
                }

                return null;
            }

            protected function navigationParts()
            {
                return ['ezcontentnavigationpart', 'ezmedianavigationpart', 'ezusernavigationpart'];
            }

            protected function sectionUsage($id)
            {
                return $this->usage[(int)$id] ?? ['objects' => 0, 'policy_limitations' => 0, 'role_assignments' => 0];
            }

            protected function insertSection(array $row, $presetId)
            {
                $id = $presetId ?? max(array_keys($this->sections)) + 1;
                ExpMcpFakeKernel::$log[] = 'kernel:insertSection(' . $id . ')';
                $this->sections[$id] = ['id' => $id] + $row;

                return $id;
            }

            protected function updateSection($id, array $fields)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:updateSection(' . $id . ')';
                $this->sections[$id] = $fields + $this->sections[$id];
            }

            protected function removeSection($id)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:removeSection(' . $id . ')';
                unset($this->sections[$id]);
            }

            protected function correctSequences(array $tables)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:correctSequences(' . implode(',', $tables) . ')';

                return array_fill_keys($tables, ['action' => 'auto_increment']);
            }
        };
    }

    // ── gates ──────────────────────────────────────────────────────────────

    /** @return iterable<string, array{array}> */
    public static function anyAction(): iterable
    {
        yield 'create' => [['action' => 'create', 'name' => 'X', 'identifier' => 'x', 'section_id' => 9]];
        yield 'update' => [['action' => 'update', 'section_id' => 1, 'name' => 'X']];
        yield 'delete' => [['action' => 'delete', 'section_id' => 1, 'confirm' => true]];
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
        expMcpStructureWriteFixture::$deniedPolicies = ['section/edit'];

        $result = $this->tool()->run(...$args);

        self::assertFalse($result['performed']);
        self::assertStringContainsString("no 'section/edit' policy", $result['error']);
        self::assertSame(['guard:assertPolicy(section/edit)'], ExpMcpFakeKernel::$log);
    }

    public function testUnknownActionIsRefusedBeforeThePolicy(): void
    {
        $result = $this->tool()->run(action: 'rename');

        self::assertSame(expMcpSectionWriteTool::ACTIONS, $result['available']);
        self::assertSame([], ExpMcpFakeKernel::$log);
    }

    // ── create ─────────────────────────────────────────────────────────────

    public function testCreateWithAFreeIdKeepsItAndCorrectsTheSequenceAfterwards(): void
    {
        $result = $this->tool()->run(action: 'create', section_id: 7, name: 'Archive', identifier: 'archive');

        self::assertTrue($result['performed']);
        self::assertSame(7, $result['section_id']);
        self::assertSame('ezcontentnavigationpart', $result['navigation_part_identifier']);
        self::assertSame(['ezsection' => ['action' => 'auto_increment']], $result['sequences']);
        self::assertSame([
            'guard:assertPolicy(section/edit)',
            'kernel:insertSection(7)',
            'kernel:correctSequences(ezsection)',
            'guard:audit(section.create)',
        ], ExpMcpFakeKernel::$log);
        self::assertSame(['section_id' => 7, 'identifier' => 'archive', 'preset_id' => true], expMcpStructureWriteFixture::$audits[0]['details']);
    }

    public function testCreateWithATakenIdIsRefusedWithoutWriting(): void
    {
        $result = $this->tool()->run(action: 'create', section_id: 3, name: 'Archive', identifier: 'archive');

        self::assertFalse($result['performed']);
        self::assertStringContainsString("Section id 3 is taken by section 'Media'", $result['error']);
        self::assertStringContainsString('Leave out "section_id"', $result['error']);
        self::assertSame([], expMcpStructureWriteFixture::kernelCalls());
    }

    public function testCreateWithoutIdLeavesTheSequenceAlone(): void
    {
        $result = $this->tool()->run(action: 'create', name: 'Archive', identifier: 'archive', navigation_part_identifier: 'ezmedianavigationpart');

        self::assertTrue($result['performed']);
        self::assertSame(4, $result['section_id']);
        self::assertArrayNotHasKey('sequences', $result);
        self::assertSame(['kernel:insertSection(4)'], expMcpStructureWriteFixture::kernelCalls());
    }

    /** @return iterable<string, array{array, string}> */
    public static function badCreate(): iterable
    {
        yield 'no name'             => [['identifier' => 'x'], 'non-empty "name"'];
        yield 'no identifier'       => [['name' => 'X'], 'non-empty "identifier"'];
        yield 'digit first'         => [['name' => 'X', 'identifier' => '1x'], "Identifier '1x' is invalid"];
        yield 'dash'                => [['name' => 'X', 'identifier' => 'a-b'], "Identifier 'a-b' is invalid"];
        yield 'identifier in use'   => [['name' => 'X', 'identifier' => 'media'], 'used by section 3 already'];
        yield 'unknown nav part'    => [['name' => 'X', 'identifier' => 'x', 'navigation_part_identifier' => 'nope'], 'ezusernavigationpart'];
        yield 'id not positive'     => [['name' => 'X', 'identifier' => 'x', 'section_id' => 0], 'positive integer'];
    }

    #[DataProvider('badCreate')]
    public function testCreateValidatesBeforeWriting(array $args, string $message): void
    {
        $result = $this->tool()->run(...['action' => 'create'] + $args);

        self::assertFalse($result['performed']);
        self::assertStringContainsString($message, $result['error']);
        self::assertSame([], expMcpStructureWriteFixture::kernelCalls());
    }

    // ── update ─────────────────────────────────────────────────────────────

    public function testUpdateChangesTheNamedFieldsOnly(): void
    {
        $tool   = $this->tool();
        $result = $tool->run(action: 'update', section_id: 3, identifier: 'media_files');

        self::assertTrue($result['performed']);
        self::assertSame(['identifier' => 'media'], $result['before']);
        self::assertSame(['identifier' => 'media_files'], $result['after']);
        self::assertSame(['guard:assertPolicy(section/edit)', 'kernel:updateSection(3)', 'guard:audit(section.update)'], ExpMcpFakeKernel::$log);
    }

    public function testUpdateMayKeepItsOwnIdentifier(): void
    {
        $result = $this->tool()->run(action: 'update', section_id: 3, identifier: 'media', name: 'Media files');

        self::assertTrue($result['performed']);
    }

    /** @return iterable<string, array{array, string}> */
    public static function badUpdate(): iterable
    {
        yield 'no section'      => [['name' => 'X'], 'requires "section_id"'];
        yield 'missing section' => [['section_id' => 99, 'name' => 'X'], 'Section 99 does not exist'];
        yield 'nothing to do'   => [['section_id' => 3], 'needs at least one of'];
        yield 'foreign ident'   => [['section_id' => 3, 'identifier' => 'standard'], 'used by section 1 already'];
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

    public function testDeleteOfAUsedSectionIsRefusedWithTheCounts(): void
    {
        $result = $this->tool()->run(action: 'delete', section_id: 3, confirm: true);

        self::assertFalse($result['performed']);
        self::assertSame(['objects' => 2, 'policy_limitations' => 0, 'role_assignments' => 1], $result['usage']);
        self::assertStringContainsString('2 object(s)', $result['error']);
        self::assertStringContainsString('exp_content_meta_write', $result['error']);
        self::assertSame([], expMcpStructureWriteFixture::kernelCalls());
    }

    public function testDeleteOfAnUnusedSectionNeedsConfirm(): void
    {
        $tool   = $this->tool();
        $asked  = $tool->run(action: 'delete', section_id: 1);

        self::assertFalse($asked['performed']);
        self::assertTrue($asked['confirmation_required']);
        self::assertSame([], expMcpStructureWriteFixture::kernelCalls());

        $done = $tool->run(action: 'delete', section_id: 1, confirm: true);

        self::assertTrue($done['performed']);
        self::assertSame('standard', $done['identifier']);
        self::assertSame(['kernel:removeSection(1)'], expMcpStructureWriteFixture::kernelCalls());
        self::assertSame('section.delete', expMcpStructureWriteFixture::$audits[0]['action']);
        self::assertLessThan(expMcpStructureWriteFixture::at('guard:audit'), expMcpStructureWriteFixture::at('kernel:removeSection'));
    }

    public function testDeleteOfAMissingSection(): void
    {
        $result = $this->tool()->run(action: 'delete', section_id: 999999999, confirm: true);

        self::assertStringContainsString('Section 999999999 does not exist', $result['error']);
    }
}
