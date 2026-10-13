<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * exp_class_write delete, the class group actions and the names per
 * language, against a subclass whose kernel access is in memory: the
 * refusals of classes the kernel depends on, the object-count
 * confirmation, the last-group rule, the empty-group rule, the main and
 * initial language, and the refusal while the class editor holds a copy.
 * The read side (exp_class_list with groups) is at the end.
 */
final class ExpMcpClassWriteManageTest extends TestCase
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
     * Classes: 2 article (groups Content, Media; eng-GB main, ger-DE),
     * 4 user (ezuser), 5 note (group Content only, no objects).
     * Groups: 1 Content, 2 Users, 3 Media, 4 Empty, 5 Twin, 6 Twin.
     */
    private function tool(): expMcpClassWriteTool
    {
        return new class(...expMcpClassRoleWriteFixture::toolArgs()) extends expMcpClassWriteTool {
            /** @var array<string, array<string, mixed>> */
            public array $classes = [
                'article' => ['id' => 2, 'identifier' => 'article'],
                'user'    => ['id' => 4, 'identifier' => 'user'],
                'note'    => ['id' => 5, 'identifier' => 'note'],
            ];

            /** @var array<int, list<array<string, mixed>>> */
            public array $pending = [];

            /** @var list<array{id: int, name: string}> */
            public array $groups = [
                ['id' => 1, 'name' => 'Content'], ['id' => 2, 'name' => 'Users'], ['id' => 3, 'name' => 'Media'],
                ['id' => 4, 'name' => 'Empty'], ['id' => 5, 'name' => 'Twin'], ['id' => 6, 'name' => 'Twin'],
            ];

            /** @var array<int, list<int>> class id => group ids */
            public array $members = [2 => [1, 3], 4 => [2], 5 => [1]];

            /** @var array<int, int> */
            public array $objects = [2 => 3, 4 => 10, 5 => 0];

            /** @var array<int, list<string>> */
            public array $removable = [];

            /** @var array<string, array<string, string>> "class:<id>" / "attribute:<id>.<identifier>" => locale => text */
            public array $names = [
                'class:2'           => ['eng-GB' => 'Article', 'ger-DE' => 'Artikel'],
                'attribute:2.title' => ['eng-GB' => 'Title', 'ger-DE' => 'Titel'],
                'class:5'           => ['eng-GB' => 'Note'],
            ];

            /** @var array<string, array<string, string>> */
            public array $descriptions = [];

            /** @var array<int, array{main_language: ?string, initial_language: ?string}> */
            public array $main = [
                2 => ['main_language' => 'eng-GB', 'initial_language' => 'eng-GB'],
                5 => ['main_language' => 'eng-GB', 'initial_language' => 'eng-GB'],
            ];

            /** @var list<array{setting: string, value: string, refuse: bool}> */
            public array $classRefs = [
                ['setting' => 'site.ini [UserSettings] UserClassID', 'value' => '4', 'refuse' => true],
                ['setting' => 'site.ini [UserSettings] UserGroupClassID', 'value' => '3', 'refuse' => true],
                ['setting' => 'upload.ini [CreateSettings] DefaultClass', 'value' => 'note', 'refuse' => false],
            ];

            /** @var list<array{setting: string, value: string, refuse: bool}> */
            public array $groupRefs = [
                ['setting' => 'site.ini [UserSettings] UserClassGroupID', 'value' => '2', 'refuse' => true],
                ['setting' => 'content.ini [ClassGroupIDs] Setup', 'value' => '4', 'refuse' => false],
            ];

            /** @var array<string, int> */
            public array $accounts = ['write account' => 4, 'anonymous user' => 4];

            protected function assertMayModifyClasses()
            {
                ExpMcpFakeKernel::$log[] = 'guard:assertMayModifyClasses';
            }

            protected function fetchClass($identifier)
            {
                return isset($this->classes[$identifier]) ? expMcpClassRoleWriteFixture::row($this->classes[$identifier], 'class') : null;
            }

            protected function attributeIdentifiers($class)
            {
                return $class->attribute('id') === 2 ? ['title', 'body'] : [];
            }

            protected function pendingVersions($classId)
            {
                return $this->pending[(int)$classId] ?? [];
            }

            protected function iniClassReferences()
            {
                return $this->classRefs;
            }

            protected function iniGroupReferences()
            {
                return $this->groupRefs;
            }

            protected function accountClassIds()
            {
                return $this->accounts;
            }

            protected function classDatatypes($class)
            {
                return $class->attribute('id') === 4 ? ['ezstring', 'ezuser'] : ['ezstring'];
            }

            protected function removableReasons($class)
            {
                return $this->removable[(int)$class->attribute('id')] ?? [];
            }

            protected function objectCount($classId)
            {
                return $this->objects[(int)$classId] ?? 0;
            }

            /** @var array<string, mixed>|null what removeClass() answers instead of success */
            public ?array $removal = null;

            /** @var array<int, int> object counts after a failed removal */
            public array $objectsAfter = [];

            protected function removeClass($classId)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:removeClass(' . $classId . ')';
                if ($this->removal !== null) {
                    $this->objects = $this->objectsAfter + $this->objects;
                }

                return $this->removal ?? ['removed' => true, 'failure' => null, 'rolled_back' => false];
            }

            protected function classGroups($class)
            {
                $out = [];
                foreach ($this->members[(int)$class->attribute('id')] ?? [] as $id) {
                    $out[] = $this->groupById($id);
                }

                return $out;
            }

            protected function groupById($id)
            {
                foreach ($this->groups as $group) {
                    if ($group['id'] === (int)$id) {
                        return $group;
                    }
                }

                return null;
            }

            protected function allGroups()
            {
                return $this->groups;
            }

            protected function groupClasses($groupId)
            {
                $out = [];
                foreach ($this->members as $classId => $groupIds) {
                    if (in_array((int)$groupId, $groupIds, true)) {
                        $out[] = ['id' => $classId, 'identifier' => 'class' . $classId, 'version' => 0];
                    }
                }

                return $out;
            }

            protected function linkClassToGroup($classId, array $group)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:link(' . $classId . ',' . $group['id'] . ')';
                $this->members[(int)$classId][] = $group['id'];
            }

            protected function unlinkClassFromGroup($classId, $groupId)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:unlink(' . $classId . ',' . $groupId . ')';
            }

            protected function createGroup($name)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:createGroup(' . $name . ')';

                return 7;
            }

            protected function renameGroup($groupId, $name)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:renameGroup(' . $groupId . ',' . $name . ')';
            }

            protected function deleteGroup($groupId)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:deleteGroup(' . $groupId . ')';
            }

            protected function languageId($locale)
            {
                return ['eng-GB' => 2, 'ger-DE' => 4, 'fre-FR' => 8][$locale] ?? null;
            }

            protected function installedLanguages()
            {
                return ['eng-GB', 'ger-DE', 'fre-FR'];
            }

            private function key($target): string
            {
                return $target->attribute('class_id') !== null
                    ? 'attribute:' . $target->attribute('class_id') . '.' . $target->attribute('identifier')
                    : 'class:' . $target->attribute('id');
            }

            protected function texts($target, $kind)
            {
                return ($kind === 'description' ? $this->descriptions : $this->names)[$this->key($target)] ?? [];
            }

            protected function storeText($target, $kind, $text, $locale)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:storeText(' . $this->key($target) . ',' . $kind . ',' . $locale . ')';
                if ($kind === 'description') {
                    $this->descriptions[$this->key($target)][$locale] = $text;
                } else {
                    $this->names[$this->key($target)][$locale] = $text;
                }
            }

            protected function findAttribute($class, $identifier)
            {
                return in_array($identifier, $this->attributeIdentifiers($class), true)
                    ? expMcpClassRoleWriteFixture::row(['id' => 101, 'class_id' => $class->attribute('id'), 'identifier' => $identifier], 'attribute')
                    : null;
            }

            protected function mainLanguage($class)
            {
                return $this->main[(int)$class->attribute('id')];
            }

            protected function kernelRemoveTranslation($class, $languageId)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:removeTranslation(' . $languageId . ')';
                $locale = array_search($languageId, ['eng-GB' => 2, 'ger-DE' => 4, 'fre-FR' => 8], true);
                unset($this->names['class:' . $class->attribute('id')][$locale]);

                return true;
            }

            protected function kernelSetMainLanguage($class, $languageId)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:setMainLanguage(' . $languageId . ')';
                $locale = array_search($languageId, ['eng-GB' => 2, 'ger-DE' => 4, 'fre-FR' => 8], true);
                $this->main[(int)$class->attribute('id')] = ['main_language' => $locale, 'initial_language' => $locale];
            }
        };
    }

    // ── delete ─────────────────────────────────────────────────────────────

    public function testDeleteAsksForTheObjectCountFirst(): void
    {
        $tool = $this->tool();

        $first = $tool->run(action: 'delete', class_identifier: 'article');
        self::assertFalse($first['performed']);
        self::assertTrue($first['confirmation_required']);
        self::assertSame(3, $first['affected_objects']);
        self::assertSame(['Content', 'Media'], array_column($first['groups'], 'name'));
        self::assertSame('sa', $first['siteaccess']);

        $wrong = $tool->run(action: 'delete', class_identifier: 'article', confirm_objects: 2);
        self::assertFalse($wrong['performed']);
        self::assertSame([], ExpMcpFakeKernel::mutated());

        $done = $tool->run(action: 'delete', class_identifier: 'article', confirm_objects: 3);
        self::assertTrue($done['performed']);
        self::assertSame(['kernel:removeClass(2)'], ExpMcpFakeKernel::mutated());
        self::assertSame('class.delete', expMcpClassRoleWriteFixture::$audits[0]['action']);
        self::assertSame(3, expMcpClassRoleWriteFixture::$audits[0]['details']['affected_objects']);
        self::assertLessThan(expMcpClassRoleWriteFixture::at('kernel:removeClass'), expMcpClassRoleWriteFixture::at('guard:assertMayModifyClasses'));
    }

    public function testAFailedDeleteThatWasRolledBackStillWarnsAboutFilesAndIndex(): void
    {
        $tool = $this->tool();
        $tool->removal = ['removed' => false, 'failure' => 'Deadlock found', 'rolled_back' => true];

        $result = $tool->run(action: 'delete', class_identifier: 'article', confirm_objects: 3);

        self::assertFalse($result['performed']);
        self::assertStringContainsString('Deadlock found', $result['error']);
        self::assertStringContainsString('rolled back', $result['error']);
        self::assertTrue($result['rolled_back']);
        self::assertTrue($result['partially_deleted'], 'files and index entries are outside the transaction');
        self::assertSame(3, $result['remaining_objects']);
        self::assertStringContainsString('reindex', $result['note']);
        self::assertSame('class.delete_failed', expMcpClassRoleWriteFixture::$audits[0]['action']);
    }

    public function testAFailedDeleteWithoutRollbackReportsTheFreshObjectCount(): void
    {
        $tool = $this->tool();
        $tool->removal      = ['removed' => false, 'failure' => 'Lost connection', 'rolled_back' => false];
        $tool->objectsAfter = [2 => 1];

        $result = $tool->run(action: 'delete', class_identifier: 'article', confirm_objects: 3);

        self::assertFalse($result['rolled_back']);
        self::assertTrue($result['partially_deleted']);
        self::assertSame(3, $result['affected_objects']);
        self::assertSame(1, $result['remaining_objects']);
        self::assertStringContainsString('2 of 3 object(s) are gone', $result['note']);
    }

    public function testAFailedDeleteOfAnEmptyClassThatWasRolledBackIsNotPartial(): void
    {
        $tool = $this->tool();
        $tool->removal = ['removed' => false, 'failure' => 'Deadlock found', 'rolled_back' => true];

        $result = $tool->run(action: 'delete', class_identifier: 'note', confirm_objects: 0);

        self::assertFalse($result['partially_deleted']);
        self::assertArrayNotHasKey('note', $result);
    }

    public function testAKernelRefusalIsNoFailure(): void
    {
        $tool = $this->tool();
        $tool->removal = ['removed' => false, 'failure' => null, 'rolled_back' => false];

        $result = $tool->run(action: 'delete', class_identifier: 'article', confirm_objects: 3);

        self::assertStringContainsString('returned false', $result['error']);
        self::assertArrayNotHasKey('partially_deleted', $result);
    }

    public function testDeleteOfAnEmptyClassStillNeedsTheZero(): void
    {
        $tool = $this->tool();

        $first = $tool->run(action: 'delete', class_identifier: 'note');
        self::assertFalse($first['performed']);
        self::assertSame(0, $first['affected_objects']);
        self::assertStringContainsString('upload.ini [CreateSettings] DefaultClass=note', $first['warnings'][0]);
        self::assertSame([], ExpMcpFakeKernel::mutated());

        $done = $tool->run(action: 'delete', class_identifier: 'note', confirm_objects: 0);
        self::assertTrue($done['performed']);
        self::assertNotEmpty($done['warnings']);
    }

    public function testDeleteRefusesWhatTheKernelDependsOn(): void
    {
        $tool   = $this->tool();
        $result = $tool->run(action: 'delete', class_identifier: 'user', confirm_objects: 10);

        self::assertFalse($result['performed']);
        $reasons = implode(' | ', $result['reasons']);
        self::assertStringContainsString('UserClassID=4', $reasons);
        self::assertStringContainsString('write account', $reasons);
        self::assertStringContainsString('anonymous user', $reasons);
        self::assertStringContainsString('ezuser attribute', $reasons);
        self::assertSame([], ExpMcpFakeKernel::mutated());
        self::assertSame([], expMcpClassRoleWriteFixture::$audits);
    }

    public function testDeleteRefusesWhatTheKernelCannotRemoveAndAPendingUpdate(): void
    {
        $tool = $this->tool();
        $tool->removable[2] = ['The class is used by a top-level node and cannot be removed.'];
        $tool->pending[2]   = [['version' => 2, 'status' => 'modified', 'modifier_id' => 14, 'modified' => '2026-10-13T10:00:00+00:00']];

        $result = $tool->run(action: 'delete', class_identifier: 'article', confirm_objects: 3);

        self::assertFalse($result['performed']);
        self::assertStringContainsString('top-level node', $result['error']);
        self::assertStringContainsString('version 2', $result['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testDeleteOfAClassOpenInTheEditorSaysTheEditGoesWithIt(): void
    {
        $tool = $this->tool();
        $tool->pending[2] = [['version' => 1, 'status' => 'temporary', 'modifier_id' => 14, 'modified' => '2026-10-13T10:00:00+00:00']];

        $first = $tool->run(action: 'delete', class_identifier: 'article');
        self::assertStringContainsString('class editor', $first['note']);
        self::assertTrue($tool->run(action: 'delete', class_identifier: 'article', confirm_objects: 3)['performed']);
    }

    // ── class in groups ────────────────────────────────────────────────────

    public function testAddToGroupByNameAndById(): void
    {
        $tool = $this->tool();

        $byName = $tool->run(action: 'add_to_group', class_identifier: 'note', group: 'Media');
        self::assertTrue($byName['performed']);
        self::assertSame(['Content', 'Media'], array_column($byName['groups'], 'name'));

        $again = $tool->run(action: 'add_to_group', class_identifier: 'note', group: '3');
        self::assertFalse($again['performed']);
        self::assertStringContainsString('already', $again['message']);
        self::assertSame(['kernel:link(5,3)'], ExpMcpFakeKernel::mutated());
    }

    #[DataProvider('unusableGroups')]
    public function testUnusableGroupsAreRefused(string $group, string $message): void
    {
        $result = $this->tool()->run(action: 'add_to_group', class_identifier: 'note', group: $group);

        self::assertStringContainsString($message, $result['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public static function unusableGroups(): array
    {
        return [
            'unknown name' => ['Nope', "No class group named 'Nope'. Groups: 1 Content"],
            'unknown id'   => ['99', 'No class group with id 99'],
            'ambiguous'    => ['Twin', 'ids 5, 6'],
            'empty'        => ['  ', '"group"'],
        ];
    }

    public function testRemoveFromGroupKeepsTheLastGroup(): void
    {
        $tool = $this->tool();

        $last = $tool->run(action: 'remove_from_group', class_identifier: 'note', group: 'Content');
        self::assertFalse($last['performed']);
        self::assertStringContainsString('only group', $last['error']);

        $notIn = $tool->run(action: 'remove_from_group', class_identifier: 'article', group: 'Users');
        self::assertFalse($notIn['performed']);
        self::assertStringContainsString('not in group', $notIn['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());

        $done = $tool->run(action: 'remove_from_group', class_identifier: 'article', group: 'Media');
        self::assertTrue($done['performed']);
        self::assertSame(['Content'], array_column($done['groups'], 'name'));
        self::assertSame(['kernel:unlink(2,3)'], ExpMcpFakeKernel::mutated());
    }

    // ── groups ─────────────────────────────────────────────────────────────

    public function testGroupActionsNeedNoClass(): void
    {
        $tool = $this->tool();

        $created = $tool->run(action: 'group_create', name: ' Courses ');
        self::assertTrue($created['performed']);
        self::assertSame(['id' => 7, 'name' => 'Courses'], $created['group']);
        self::assertSame('sa', $created['siteaccess']);

        self::assertStringContainsString('exists already (id 1)', $tool->run(action: 'group_create', name: 'Content')['error']);
        self::assertStringContainsString('requires "name"', $tool->run(action: 'group_create')['error']);

        $renamed = $tool->run(action: 'group_rename', group: 'Media', name: 'Files');
        self::assertTrue($renamed['performed']);
        self::assertSame(['Media', 'Files'], [$renamed['before'], $renamed['after']]);
        self::assertStringContainsString('exists already', $tool->run(action: 'group_rename', group: '3', name: 'Content')['error']);

        self::assertSame(['kernel:createGroup(Courses)', 'kernel:renameGroup(3,Files)'], ExpMcpFakeKernel::mutated());
    }

    public function testGroupDeleteOnlyEmptiesAndNotTheUserClassGroup(): void
    {
        $tool = $this->tool();

        $full = $tool->run(action: 'group_delete', group: 'Content');
        self::assertFalse($full['performed']);
        self::assertSame([2, 5], array_column($full['classes'], 'id'));

        $tool->members[4] = [];
        $users = $tool->run(action: 'group_delete', group: 'Users');
        self::assertFalse($users['performed']);
        self::assertStringContainsString('UserClassGroupID=2', $users['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());

        $empty = $tool->run(action: 'group_delete', group: 'Empty');
        self::assertTrue($empty['performed']);
        self::assertStringContainsString('content.ini [ClassGroupIDs] Setup=4', $empty['warnings'][0]);
        self::assertSame(['kernel:deleteGroup(4)'], ExpMcpFakeKernel::mutated());
    }

    public function testClassActionsStillNeedAClass(): void
    {
        $result = $this->tool()->run(action: 'set_name', language: 'eng-GB', name: 'x');

        self::assertStringContainsString('requires "class_identifier"', $result['error']);
    }

    // ── names per language ─────────────────────────────────────────────────

    public function testSetNameAddsALanguageAndAttributeNamesFollowTheClass(): void
    {
        $tool = $this->tool();

        $class = $tool->run(action: 'set_name', class_identifier: 'article', language: 'fre-FR', name: 'Article FR');
        self::assertTrue($class['performed']);
        self::assertTrue($class['new_language']);
        self::assertNull($class['before']);

        $attribute = $tool->run(action: 'set_attribute_name', class_identifier: 'article', attribute_identifier: 'title',
                                language: 'ger-DE', name: 'Überschrift');
        self::assertTrue($attribute['performed']);
        self::assertSame('Titel', $attribute['before']);

        $orphan = $tool->run(action: 'set_attribute_name', class_identifier: 'note', attribute_identifier: 'title',
                             language: 'ger-DE', name: 'Titel');
        self::assertStringContainsString('has no name in ger-DE', $orphan['error']);

        $unknown = $tool->run(action: 'set_attribute_name', class_identifier: 'article', attribute_identifier: 'nope',
                              language: 'ger-DE', name: 'x');
        self::assertSame(['title', 'body'], $unknown['available']);

        self::assertSame(['kernel:storeText(class:2,name,fre-FR)', 'kernel:storeText(attribute:2.title,name,ger-DE)'],
                         ExpMcpFakeKernel::mutated());
    }

    public function testNameRefusals(): void
    {
        $tool = $this->tool();

        $language = $tool->run(action: 'set_name', class_identifier: 'article', language: 'xxx-YY', name: 'x');
        self::assertStringContainsString("Language 'xxx-YY' does not exist", $language['error']);
        self::assertStringContainsString('eng-GB, ger-DE, fre-FR', $language['error']);
        self::assertStringContainsString('requires "language"', $tool->run(action: 'set_name', class_identifier: 'article', name: 'x')['error']);
        self::assertStringContainsString('must not be empty', $tool->run(action: 'set_name', class_identifier: 'article', language: 'eng-GB', name: ' ')['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testSetDescriptionOfClassAndAttribute(): void
    {
        $tool = $this->tool();

        self::assertTrue($tool->run(action: 'set_description', class_identifier: 'article', language: 'eng-GB', description: 'News')['performed']);
        $attribute = $tool->run(action: 'set_description', class_identifier: 'article', attribute_identifier: 'title',
                                language: 'eng-GB', description: '');
        self::assertTrue($attribute['performed']);
        self::assertSame('title', $attribute['attribute_identifier']);
        self::assertStringContainsString('requires "description"', $tool->run(action: 'set_description', class_identifier: 'article', language: 'eng-GB')['error']);
    }

    public function testRemoveTranslationNeverTheMainOrLastLanguage(): void
    {
        $tool = $this->tool();

        self::assertStringContainsString('main or initial', $tool->run(action: 'remove_translation', class_identifier: 'article', language: 'eng-GB')['error']);
        self::assertStringContainsString('has no name in fre-FR', $tool->run(action: 'remove_translation', class_identifier: 'article', language: 'fre-FR')['error']);
        $tool->main[5] = ['main_language' => 'ger-DE', 'initial_language' => 'ger-DE'];
        self::assertStringContainsString('only language', $tool->run(action: 'remove_translation', class_identifier: 'note', language: 'eng-GB')['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());

        $done = $tool->run(action: 'remove_translation', class_identifier: 'article', language: 'ger-DE');
        self::assertTrue($done['performed']);
        self::assertSame(['eng-GB'], $done['languages']);
        self::assertSame(['kernel:removeTranslation(4)'], ExpMcpFakeKernel::mutated());
    }

    public function testSetMainLanguage(): void
    {
        $tool = $this->tool();

        self::assertStringContainsString('has no name in fre-FR', $tool->run(action: 'set_main_language', class_identifier: 'article', language: 'fre-FR')['error']);
        self::assertFalse($tool->run(action: 'set_main_language', class_identifier: 'article', language: 'eng-GB')['performed']);

        $done = $tool->run(action: 'set_main_language', class_identifier: 'article', language: 'ger-DE');
        self::assertTrue($done['performed']);
        self::assertSame('eng-GB', $done['before']['main_language']);
        self::assertSame(['main_language' => 'ger-DE', 'initial_language' => 'ger-DE'], $done['after']);
        self::assertSame(['kernel:setMainLanguage(4)'], ExpMcpFakeKernel::mutated());
    }

    // ── the class editor ───────────────────────────────────────────────────

    #[DataProvider('editorSensitiveCalls')]
    public function testRefusedWhileTheClassEditorHoldsACopy(array $arguments): void
    {
        $tool = $this->tool();
        $tool->pending[2] = [['version' => 1, 'status' => 'temporary', 'modifier_id' => 14, 'modified' => '2026-10-13T10:00:00+00:00']];

        $result = $tool->run(...$arguments);

        self::assertFalse($result['performed']);
        self::assertStringContainsString('open in the class editor (version 1, last changed 2026-10-13T10:00:00+00:00 by user 14)', $result['error']);
        self::assertSame(1, $result['pending_versions'][0]['version']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public static function editorSensitiveCalls(): array
    {
        $base = ['class_identifier' => 'article'];

        return [
            'add_to_group'       => [$base + ['action' => 'add_to_group', 'group' => 'Users']],
            'remove_from_group'  => [$base + ['action' => 'remove_from_group', 'group' => 'Media']],
            'set_name'           => [$base + ['action' => 'set_name', 'language' => 'eng-GB', 'name' => 'x']],
            'set_attribute_name' => [$base + ['action' => 'set_attribute_name', 'attribute_identifier' => 'title', 'language' => 'eng-GB', 'name' => 'x']],
            'set_description'    => [$base + ['action' => 'set_description', 'language' => 'eng-GB', 'description' => 'x']],
            'remove_translation' => [$base + ['action' => 'remove_translation', 'language' => 'ger-DE']],
            'set_main_language'  => [$base + ['action' => 'set_main_language', 'language' => 'ger-DE']],
        ];
    }

    // ── schema ─────────────────────────────────────────────────────────────

    public function testSchemaOnlyRequiresTheActionAndMatchesRun(): void
    {
        $schema = expMcpClassWriteTool::inputSchema();

        self::assertSame(['action'], $schema['required']);
        foreach (['delete', 'add_to_group', 'remove_from_group', 'group_create', 'group_rename', 'group_delete',
                  'set_name', 'set_attribute_name', 'set_description', 'remove_translation', 'set_main_language'] as $action) {
            self::assertContains($action, $schema['properties']['action']['enum']);
        }
        $parameters = array_map(static fn(ReflectionParameter $p): string => $p->getName(),
                                (new ReflectionMethod(expMcpClassWriteTool::class, 'run'))->getParameters());
        self::assertEqualsCanonicalizing(array_keys($schema['properties']), $parameters);
    }

    // ── read side: exp_class_list ──────────────────────────────────────────

    private function listTool(): expMcpClassTool
    {
        return new class(...expMcpClassRoleWriteFixture::toolArgs()) extends expMcpClassTool {
            protected function fetchClasses()
            {
                return [
                    expMcpClassRoleWriteFixture::row(['id' => 1, 'identifier' => 'folder', 'name' => 'Folder', 'is_container' => 1]),
                    expMcpClassRoleWriteFixture::row(['id' => 4, 'identifier' => 'user', 'name' => 'User', 'is_container' => 0]),
                    expMcpClassRoleWriteFixture::row(['id' => 5, 'identifier' => 'image', 'name' => 'Image', 'is_container' => 0]),
                ];
            }

            protected function fetchGroups()
            {
                return [['id' => 1, 'name' => 'Content'], ['id' => 2, 'name' => 'Users'], ['id' => 3, 'name' => 'Media'], ['id' => 4, 'name' => 'Setup']];
            }

            protected function groupMemberships()
            {
                return [1 => [['id' => 1, 'name' => 'Content']], 4 => [['id' => 2, 'name' => 'Users']],
                        5 => [['id' => 1, 'name' => 'Content'], ['id' => 3, 'name' => 'Media']]];
            }
        };
    }

    public function testClassListShowsAndFiltersGroups(): void
    {
        $tool = $this->listTool();

        $all = $tool->runList();
        self::assertSame(['Content', 'Media'], $all['classes'][2]['groups']);

        $media = $tool->runList(group: 'Media');
        self::assertSame(['image'], array_column($media['classes'], 'identifier'));
        self::assertSame(['id' => 3, 'name' => 'Media'], $media['group']);
        self::assertSame(['folder', 'image'], array_column($tool->runList(group: '1')['classes'], 'identifier'));

        $unknown = $tool->runList(group: 'Nope');
        self::assertStringContainsString("No class group named 'Nope'", $unknown['error']);
        self::assertCount(4, $unknown['groups']);
    }

    public function testClassListListsGroupsWithTheirClassCounts(): void
    {
        $groups = $this->listTool()->runList(groups: true);

        self::assertSame(4, $groups['total']);
        self::assertSame([2, 1, 1, 0], array_column($groups['groups'], 'class_count'));
        self::assertSame(['Media'], array_column($this->listTool()->runList(filter: 'med', groups: true)['groups'], 'name'));
        self::assertSame(['action'], expMcpClassWriteTool::inputSchema()['required']);
        self::assertSame([], expMcpClassTool::listInputSchema()['required'] ?? []);
    }
}
