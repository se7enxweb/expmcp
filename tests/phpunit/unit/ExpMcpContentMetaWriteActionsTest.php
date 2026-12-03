<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * The actions remove_archived_versions, set_remote_id, add_translation and
 * republish of exp_content_meta_write: their kernel-free decisions, the
 * refusals that come before any kernel call, and the confirmation of
 * remove_archived_versions against the fakes in support/MetaWriteStubs.php.
 * What needs the publish operation (add_translation, republish) is checked
 * as an order in the source by ExpMcpWriteToolBehaviourTest and live in a
 * throwaway database.
 */
final class ExpMcpContentMetaWriteActionsTest extends TestCase
{
    private const SA = 'sa';

    public static function setUpBeforeClass(): void
    {
        ExpMcpTestSupport::load();
    }

    protected function setUp(): void
    {
        ExpMcpFakeKernel::reset();
    }

    // ── fixtures ───────────────────────────────────────────────────────────

    private function guard(): expMcpWriteGuard
    {
        return new class extends expMcpWriteGuard {
            public function __construct()
            {
            }

            public function activate()
            {
                ExpMcpFakeKernel::$log[] = 'guard:activate';
            }

            public function login()
            {
                return 'agent';
            }

            public function assertCan(eZContentObject $object, $function, $language = null)
            {
                ExpMcpFakeKernel::$log[] = 'guard:assertCan(' . $object->attribute('id') . ',' . $function . ($language ? ',' . $language : '') . ')';
            }

            public function audit($action, array $details)
            {
                ExpMcpFakeKernel::$log[] = 'guard:audit(' . $action . ')';
            }

            public function invalidate(array $objectIds)
            {
            }
        };
    }

    private function tool(): expMcpContentMetaWriteTool
    {
        $ini = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA], 'AllowWrite' => 'true']]);

        return new class(new expMcpSecurity($ini, true, 'stdio'), new NullLogger(), self::SA, $ini, $this->guard()) extends expMcpContentMetaWriteTool {
            protected function historyLimit(eZContentObject $object)
            {
                return 10;
            }

            protected function database()
            {
                return new ExpMcpFakeMetaDb();
            }

            /** remote id => object id */
            public array $holders = [];

            protected function remoteIdHolder($remoteId)
            {
                ExpMcpFakeKernel::$log[] = 'lookup:holder';

                return $this->holders[$remoteId] ?? null;
            }

            protected function publishSynchronously($objectId, $version)
            {
                ExpMcpFakeKernel::$log[] = 'kernel:publish';

                return ['status' => 1];
            }
        };
    }

    private function call(expMcpContentMetaWriteTool $tool, string $method, ...$args)
    {
        return (new ReflectionMethod(expMcpContentMetaWriteTool::class, $method))->invoke($tool, ...$args);
    }

    /** Object 70: published version 5, archived 1 to 4 (modified 100..400), draft 6. */
    private function versioned(array $denied = []): ExpMcpFakeVersionedObject
    {
        $object = new ExpMcpFakeVersionedObject(['id' => 70, 'current_version' => 5, 'class_identifier' => 'folder', 'contentclass_id' => 1]);
        foreach ([1 => 3, 2 => 3, 3 => 3, 4 => 3, 5 => 1, 6 => 0] as $number => $status) {
            $object->versionList[] = new eZContentObjectVersion([
                'version'    => $number,
                'status'     => $status,
                'modified'   => $number * 100,
                'can_remove' => !in_array($number, $denied, true),
            ]);
        }

        return $object;
    }

    private function removeArchived(eZContentObject $object, ?int $keep, ?int $confirm): array
    {
        $tool   = $this->tool();
        $method = new ReflectionMethod(expMcpContentMetaWriteTool::class, 'removeArchivedVersions');

        return $method->invoke($tool, $object, $keep, $confirm);
    }

    // ── schema ─────────────────────────────────────────────────────────────

    public function testSchemaAdvertisesTheNewActionsAndArguments(): void
    {
        $schema = expMcpContentMetaWriteTool::inputSchema();

        foreach (['remove_archived_versions', 'set_remote_id', 'add_translation', 'republish'] as $action) {
            self::assertContains($action, $schema['properties']['action']['enum']);
            self::assertStringContainsString('"' . $action . '"', expMcpContentMetaWriteTool::description());
        }
        self::assertSame(['type' => 'integer', 'minimum' => 0, 'maximum' => 2147483647, 'default' => 0],
            array_intersect_key($schema['properties']['keep'], array_flip(['type', 'minimum', 'maximum', 'default'])));
        self::assertSame('integer', $schema['properties']['confirm_versions']['type']);
        self::assertSame('string', $schema['properties']['new_remote_id']['type']);
        self::assertSame('string', $schema['properties']['source_language']['type']);
        self::assertSame('object', $schema['properties']['attributes']['type']);
    }

    /** Every schema property is a parameter of run(), and the factory closure passes each one on. */
    public function testRunAndFactoryTakeEverySchemaProperty(): void
    {
        $params = array_map(static fn(ReflectionParameter $p): string => $p->getName(),
            (new ReflectionMethod(expMcpContentMetaWriteTool::class, 'run'))->getParameters());
        $properties = array_keys(expMcpContentMetaWriteTool::inputSchema()['properties']);
        self::assertSame([], array_values(array_diff($properties, $params)));

        $factory = (string)file_get_contents(dirname(__DIR__, 3) . '/classes/expmcpserverfactory.php');
        $start   = strpos($factory, '$metaWrite = new expMcpContentMetaWriteTool');
        $block   = substr($factory, $start, strpos($factory, "name: 'exp_content_meta_write'", $start) - $start);
        foreach ($properties as $property) {
            self::assertMatchesRegularExpression('/\?\w+ \$' . $property . ' = null|string \$' . $property . '\b/', $block, "closure parameter {$property}");
            self::assertSame(2, substr_count($block, '$' . $property . ' ') + substr_count($block, '$' . $property . ',') + substr_count($block, '$' . $property . "\n"),
                "{$property} is declared and passed on once each");
        }
    }

    // ── set_section: section_scope ─────────────────────────────────────────

    public function testAnUnknownSectionScopeIsRefusedBeforeAnyKernelCall(): void
    {
        try {
            $this->call($this->tool(), 'setSection', null, 1, null, null, 'everything');
            self::fail('no refusal');
        } catch (RuntimeException $e) {
            self::assertStringContainsString("Unknown section_scope 'everything'", $e->getMessage());
        }
        self::assertSame([], ExpMcpFakeKernel::$log);
    }

    public function testInheritedAndObjectNeedAKernelWithSectionScopes(): void
    {
        // Standalone, the suite has no kernel and eZSection::SCOPE_* is undefined (an older kernel); inside an
        // installation whose kernel has the scopes, the same call passes the scope check and stops at the node check.
        $hasScopes = defined('eZSection::SCOPE_OBJECT');
        foreach (['inherited', 'object'] as $scope) {
            try {
                $this->call($this->tool(), 'setSection', null, 1, null, null, $scope);
                self::fail("no refusal for {$scope}");
            } catch (RuntimeException $e) {
                if ($hasScopes) {
                    self::assertStringContainsString('set_section needs "node_id"', $e->getMessage());
                } else {
                    self::assertStringContainsString("section_scope '{$scope}' needs a kernel", $e->getMessage());
                }
            }
        }
        // subtree, the default, goes on to the node check as before
        try {
            $this->call($this->tool(), 'setSection', null, 1, null, null, null);
            self::fail('no refusal without a node');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('set_section needs "node_id"', $e->getMessage());
        }
    }

    // ── remove_archived_versions ───────────────────────────────────────────

    /** @return iterable<string, array{int, list<int>, list<int>}> */
    public static function selections(): iterable
    {
        yield 'keep none'          => [0, [1, 2, 3, 4], []];
        yield 'keep the newest two' => [2, [1, 2], [3, 4]];
        yield 'keep more than exist' => [9, [], [1, 2, 3, 4]];
    }

    #[DataProvider('selections')]
    public function testArchivedSelectionKeepsTheNewestByModification(int $keep, array $removed, array $kept): void
    {
        $rows = [
            ['version' => 3, 'modified' => 300],
            ['version' => 1, 'modified' => 100],
            ['version' => 4, 'modified' => 400],
            ['version' => 2, 'modified' => 200],
        ];

        self::assertSame([$removed, $kept], expMcpContentMetaWriteTool::archivedSelection($rows, $keep));
    }

    public function testArchivedSelectionOrdersByModificationNotNumber(): void
    {
        // Version 2 was archived last (e.g. after a restore): it is the newest.
        $rows = [['version' => 1, 'modified' => 100], ['version' => 2, 'modified' => 900], ['version' => 3, 'modified' => 500]];

        self::assertSame([[1, 3], [2]], expMcpContentMetaWriteTool::archivedSelection($rows, 1));
        // Same time: the higher number counts as newer.
        self::assertSame([[1], [2]], expMcpContentMetaWriteTool::archivedSelection([['version' => 1, 'modified' => 5], ['version' => 2, 'modified' => 5]], 1));
    }

    public function testUnconfirmedRemovalReportsCountAndNumbersAndChangesNothing(): void
    {
        $asked = $this->removeArchived($this->versioned(), null, null);

        self::assertFalse($asked['performed']);
        self::assertTrue($asked['confirmation_required']);
        self::assertSame([1, 2, 3, 4], $asked['versions']);
        self::assertSame(4, $asked['affected_versions']);
        self::assertSame(5, $asked['current_version']);
        self::assertSame(10, $asked['history_limit']);
        self::assertSame(self::SA, $asked['siteaccess']);
        self::assertStringContainsString('"confirm_versions": 4', $asked['message']);
        self::assertSame([], ExpMcpFakeKernel::mutated());

        $wrong = $this->removeArchived($this->versioned(), null, 3);
        self::assertTrue($wrong['confirmation_required']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testConfirmedRemovalRemovesOnlyArchivedVersionsAfterTheGuard(): void
    {
        $done = $this->removeArchived($this->versioned(), 1, 3);

        self::assertTrue($done['performed']);
        self::assertSame([1, 2, 3], $done['removed']);
        self::assertSame([4], $done['kept']);
        self::assertSame(['kernel:removeThis(1)', 'kernel:removeThis(2)', 'kernel:removeThis(3)'], ExpMcpFakeKernel::mutated());
        self::assertLessThan(array_search('kernel:removeThis(1)', ExpMcpFakeKernel::$log, true),
            array_search('guard:assertCan(70,edit)', ExpMcpFakeKernel::$log, true));
        self::assertContains('guard:audit(meta.remove_archived_versions)', ExpMcpFakeKernel::$log);
    }

    public function testNothingArchivedIsAnAnswerNotARemoval(): void
    {
        $answer = $this->removeArchived($this->versioned(), 4, null);

        self::assertFalse($answer['performed']);
        self::assertArrayNotHasKey('confirmation_required', $answer);
        self::assertSame([1, 2, 3, 4], $answer['kept']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testAVersionWithoutVersionRemoveRefusesTheWholeCall(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('may not remove version(s) 2 of object 70 (content/versionremove); nothing was removed');
        try {
            $this->removeArchived($this->versioned([2]), 0, 4);
        } finally {
            self::assertSame([], ExpMcpFakeKernel::mutated());
        }
    }

    public function testAnArchivedCurrentVersionIsNeverRemoved(): void
    {
        $object = $this->versioned();
        $object->setAttribute('current_version', 4);   // inconsistent: version 4 is archived and current

        $asked = $this->removeArchived($object, 0, null);
        self::assertSame([1, 2, 3], $asked['versions']);
        self::assertSame([4], $asked['skipped_current']);
        self::assertStringContainsString('inconsistent data', $asked['warning']);

        $done = $this->removeArchived($object, 0, 3);
        self::assertSame([1, 2, 3], $done['removed']);
        self::assertSame([4], $done['skipped_current']);
        self::assertNotContains('kernel:removeThis(4)', ExpMcpFakeKernel::$log);
    }

    public function testAFailedRemovalRollsBack(): void
    {
        $object = $this->versioned();
        $object->versionList[1]->setAttribute('fails', true);   // version 2

        try {
            $this->removeArchived($object, 0, 4);
            self::fail('no exception');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('failed; nothing was removed: deadlock', $e->getMessage());
        }
        self::assertContains('db:rollback', ExpMcpFakeKernel::$log);
        self::assertNotContains('db:commit', ExpMcpFakeKernel::$log);
        self::assertNotContains('guard:audit(meta.remove_archived_versions)', ExpMcpFakeKernel::$log);
    }

    public function testNegativeKeepIsRefusedThroughRun(): void
    {
        ExpMcpFakeKernel::node(10, 2, 50);
        $result = $this->tool()->run(action: 'remove_archived_versions', object_id: 50, keep: -1);

        self::assertFalse($result['performed']);
        self::assertStringContainsString('"keep" must be 0 or more', $result['error']);
        self::assertSame(self::SA, $result['siteaccess']);
    }

    // ── set_remote_id ──────────────────────────────────────────────────────

    /** @return iterable<string, array{mixed, string|null}> */
    public static function remoteIds(): iterable
    {
        yield 'missing'        => [null, 'requires "new_remote_id"'];
        yield 'empty'          => ['', 'requires "new_remote_id"'];
        yield 'a space'        => ['a b', 'whitespace'];
        yield 'a tab'          => ["a\tb", 'whitespace'];
        yield 'a no-break space' => ["a\u{00A0}b", 'whitespace'];
        yield 'a control char' => ["a\x01b", 'control characters'];
        yield 'invalid utf-8'  => ["a\xC3", 'UTF-8'];
        yield '101 characters' => [str_repeat('a', 101), 'at most 100'];
        yield 'not a string'   => [123, 'requires "new_remote_id"'];
        yield '100 characters' => [str_repeat('a', 100), null];
        yield '100 multibyte'  => [str_repeat('ä', 100), null];
        yield 'an md5'         => [md5('x'), null];
        yield 'punctuation'    => ['import:page/42#a', null];
    }

    #[DataProvider('remoteIds')]
    public function testRemoteIdValidation(mixed $value, ?string $problem): void
    {
        $answer = expMcpContentMetaWriteTool::remoteIdProblem($value);
        if ($problem === null) {
            self::assertNull($answer);
        } else {
            self::assertStringContainsString($problem, (string)$answer);
        }
    }

    public function testSetRemoteIdRefusesBeforeTheKernel(): void
    {
        ExpMcpFakeKernel::node(10, 2, 50);
        ExpMcpFakeKernel::$objects[50]['remote_id'] = 'same';
        $tool = $this->tool();

        $missing = $tool->run(action: 'set_remote_id', object_id: 50, remote_id: 'ignored');
        self::assertStringContainsString('"remote_id" only names the object', $missing['error']);
        self::assertNotContains('guard:assertCan(50,edit)', ExpMcpFakeKernel::$log, 'an invalid value is refused before any check');

        $same = $tool->run(action: 'set_remote_id', object_id: 50, new_remote_id: 'same');
        self::assertStringContainsString("has the remote id 'same' already", $same['error']);

        self::assertSame([], ExpMcpFakeKernel::mutated());
        self::assertNotContains('lookup:holder', ExpMcpFakeKernel::$log);
    }

    private function remoteObject(): ExpMcpFakeVersionedObject
    {
        ExpMcpFakeKernel::$objects[70] = ['id' => 70, 'remote_id' => 'old', 'class_identifier' => 'folder'];

        return new ExpMcpFakeVersionedObject(ExpMcpFakeKernel::$objects[70]);
    }

    /** No existence oracle: the right is checked before another object's remote ids are looked at. */
    public function testSetRemoteIdChecksTheRightBeforeLookingUpTheHolder(): void
    {
        $tool          = $this->tool();
        $tool->holders = ['taken' => 9];

        try {
            $this->call($tool, 'setRemoteId', $this->remoteObject(), 'taken');
            self::fail('no exception');
        } catch (RuntimeException $e) {
            self::assertStringContainsString("belongs to object 9", $e->getMessage());
        }
        self::assertLessThan(array_search('lookup:holder', ExpMcpFakeKernel::$log, true),
            array_search('guard:assertCan(70,edit)', ExpMcpFakeKernel::$log, true));
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    public function testSetRemoteIdReportsAFailedWriteCleanly(): void
    {
        $object            = $this->remoteObject();
        $object->syncFails = new RuntimeException("Lock wait timeout exceeded");
        $answer = $this->call($this->tool(), 'setRemoteId', $object, 'new');

        self::assertFalse($answer['performed']);
        self::assertSame('old', $answer['remote_id']);
        self::assertStringContainsString('The remote id could not be written: Lock wait timeout exceeded', $answer['error']);
        self::assertContains('db:rollback', ExpMcpFakeKernel::$log);
        self::assertNotContains('db:commit', ExpMcpFakeKernel::$log);
        self::assertSame('old', $object->attribute('remote_id'), 'the in-memory object is reset');
    }

    /** The unique key refuses the write because another object took the value after the check. */
    public function testSetRemoteIdNamesTheObjectThatWonTheRace(): void
    {
        $tool = $this->tool();
        $tool->holders = [];
        $object = $this->remoteObject();
        $object->syncFails = new RuntimeException("Duplicate entry 'new' for key 'ezcontentobject_remote_id'");
        // sync() fails; by then object 12 holds the value.
        $object->onSyncFail = static function () use ($tool): void {
            $tool->holders = ['new' => 12];
        };
        $answer = $this->call($tool, 'setRemoteId', $object, 'new');

        self::assertFalse($answer['performed']);
        self::assertStringContainsString("'new' was taken by object 12 in the meantime; nothing was changed", $answer['error']);
        self::assertContains('db:rollback', ExpMcpFakeKernel::$log);
    }

    public function testSetRemoteIdReportsAWriteThatDidNotStick(): void
    {
        $object             = $this->remoteObject();
        $object->syncStores = 'old';
        $answer = $this->call($this->tool(), 'setRemoteId', $object, 'new');

        self::assertFalse($answer['performed']);
        self::assertStringContainsString("reads 'old' after the write, not 'new'", $answer['error']);
        self::assertNotContains('guard:audit(meta.set_remote_id)', ExpMcpFakeKernel::$log);
    }

    // ── add_translation ────────────────────────────────────────────────────

    public function testTranslationAttributeErrors(): void
    {
        $errors = expMcpContentMetaWriteTool::translationAttributeErrors(
            ['title', 'price', 'nope'],
            ['title' => true, 'price' => false]
        );

        self::assertSame(['price', 'nope'], array_column($errors, 'attribute'));
        self::assertStringContainsString('shared by all translations', $errors[0]['reason']);
        self::assertStringContainsString('no such attribute', $errors[1]['reason']);
        self::assertSame([], expMcpContentMetaWriteTool::translationAttributeErrors(['title'], ['title' => true]));
    }

    public function testStringValues(): void
    {
        [$values, $errors] = expMcpContentMetaWriteTool::stringValues(['a' => 'x', 'b' => 3, 'c' => true, 'd' => null, 'e' => ['no']]);

        self::assertSame(['a' => 'x', 'b' => '3', 'c' => '1', 'd' => ''], $values);
        self::assertSame('e', $errors[0]['attribute']);
    }

    public function testAddTranslationNeedsALanguage(): void
    {
        ExpMcpFakeKernel::node(10, 2, 50);
        $result = $this->tool()->run(action: 'add_translation', object_id: 50);

        self::assertStringContainsString('"language" is required', $result['error']);
        self::assertSame([], ExpMcpFakeKernel::mutated());
    }

    // ── republish ──────────────────────────────────────────────────────────

    public function testRepublishRefusesAnObjectWithoutAMainNode(): void
    {
        ExpMcpFakeKernel::$objects[80] = ['id' => 80, 'main_node_id' => null, 'current_version' => 1];
        $result = $this->tool()->run(action: 'republish', object_id: 80);

        self::assertFalse($result['performed']);
        self::assertStringContainsString('not published (no main node)', $result['error']);
        self::assertNotContains('guard:assertCan(80,edit)', ExpMcpFakeKernel::$log);
    }

    /** @return iterable<string, array{int}> */
    public static function waitingStatuses(): iterable
    {
        yield 'pending (approval)' => [eZContentObjectVersion::STATUS_PENDING];
        yield 'queued (asynchronous publishing)' => [eZContentObjectVersion::STATUS_QUEUED];
    }

    #[DataProvider('waitingStatuses')]
    public function testRepublishRefusesAnObjectWithAWaitingVersion(int $status): void
    {
        $object = $this->versioned();
        $object->setAttribute('main_node_id', 71);
        $object->versionList[] = new eZContentObjectVersion(['version' => 7, 'status' => $status, 'modified' => 700]);

        try {
            $this->call($this->tool(), 'republish', $object);
            self::fail('no exception');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('version(s) 7 pending or queued', $e->getMessage());
        }
        self::assertNotContains('kernel:publish', ExpMcpFakeKernel::$log);
    }

    public function testLeftPendingMessageSaysWhatHappenedAndWhatToDo(): void
    {
        $pending = expMcpContentMetaWriteTool::leftPendingMessage(70, 5, eZContentObjectVersion::STATUS_PENDING);
        self::assertStringContainsString('Version 5 of object 70 was left PENDING', $pending);
        self::assertStringContainsString('Finish the workflow', $pending);

        self::assertStringContainsString('(status unknown)', expMcpContentMetaWriteTool::leftPendingMessage(70, 5, null));
    }
}
