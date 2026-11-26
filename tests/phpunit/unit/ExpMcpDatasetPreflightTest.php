<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/classes/dataset/expmcpdatasetpreflight.php';

/**
 * Target checks before a dataset import: every collision is a
 * refusal that names the ids, matched kernel records pass, and SQLite's
 * INSERT OR REPLACE turns even a matching record into a refusal.
 */
final class ExpMcpDatasetPreflightTest extends TestCase
{
    private function probe(): expMcpDatasetImportFakeProbe
    {
        $probe = new expMcpDatasetImportFakeProbe();
        $probe->records = [
            'object'  => [1 => 'kernel-object-1', 14 => 'kernel-admin'],
            'node'    => [2 => 'kernel-node-2'],
            'section' => [1 => 'standard'],
        ];
        return $probe;
    }

    private static function codes(array $entries): array
    {
        return array_column($entries, 'code');
    }

    private static function entry(array $entries, string $code): array
    {
        foreach ($entries as $entry) {
            if ($entry['code'] === $code) {
                return $entry;
            }
        }
        self::fail("no entry {$code}");
    }

    public function testCleanTargetPassesAndMatchesKernelRecords(): void
    {
        $result = (new expMcpDatasetPreflight($this->probe()))->check([
            'objects'   => [1 => 'kernel-object-1', 500 => 'pkg-500'],
            'nodes'     => [2 => ['remote_id' => 'kernel-node-2'], 600 => ['remote_id' => 'pkg-node-600']],
            'sections'  => [1 => 'standard'],
            'languages' => [2 => 'eng-GB'],
            'datatypes' => ['ezstring' => 'kernel'],
        ]);

        self::assertTrue($result['ok'], json_encode($result['errors']));
        self::assertSame([], $result['errors']);
        self::assertSame([1], $result['matched']['objects']);
        self::assertSame([2], $result['matched']['nodes']);
        self::assertSame([1], $result['matched']['sections']);
        self::assertSame('preserve', $result['mode']);
    }

    public function testSameIdDifferentRemoteIdIsRefusedWithTheIds(): void
    {
        $result = (new expMcpDatasetPreflight($this->probe()))->check([
            'objects' => [14 => 'pkg-object-14', 500 => 'pkg-500'],
        ]);

        self::assertFalse($result['ok']);
        $entry = self::entry($result['errors'], 'id-collision');
        self::assertSame('objects', $entry['kind']);
        self::assertSame(1, $entry['count']);
        self::assertSame([['id' => 14, 'package_key' => 'pkg-object-14', 'target_key' => 'kernel-admin']], $entry['ids']);
    }

    public function testRemoteIdUnderAnotherIdIsRefused(): void
    {
        $result = (new expMcpDatasetPreflight($this->probe()))->check([
            'objects' => [700 => 'kernel-object-1'],
        ]);

        self::assertFalse($result['ok']);
        $entry = self::entry($result['errors'], 'remote-id-collision');
        self::assertSame([['package_id' => 700, 'target_id' => 1, 'key' => 'kernel-object-1']], $entry['ids']);
    }

    public function testSqliteRefusesEvenMatchingRecords(): void
    {
        $probe = $this->probe();
        $probe->type = 'sqlite';
        $result = (new expMcpDatasetPreflight($probe))->check(['objects' => [1 => 'kernel-object-1']]);

        self::assertFalse($result['ok']);
        $entry = self::entry($result['errors'], 'sqlite-collision');
        self::assertSame([1], $entry['ids']);
        self::assertStringContainsString('INSERT OR REPLACE', $entry['message']);
    }

    public function testSqliteRemapStillRefusesRemoteIdClash(): void
    {
        $probe = $this->probe();
        $probe->type = 'sqlite';
        $result = (new expMcpDatasetPreflight($probe))->check(['objects' => [900 => 'kernel-object-1']], ['mode' => 'remap']);

        self::assertFalse($result['ok']);
        self::assertContains('remote-id-collision', self::codes($result['errors']));
    }

    public function testMongoRefusesPreserve(): void
    {
        $probe = $this->probe();
        $probe->type = 'mongo';
        $result = (new expMcpDatasetPreflight($probe))->check([]);

        self::assertFalse($result['ok']);
        self::assertSame(['database-unsupported'], self::codes($result['errors']));
    }

    public function testRemapTurnsIdCollisionsIntoWarnings(): void
    {
        $result = (new expMcpDatasetPreflight($this->probe()))->check(
            ['objects' => [14 => 'pkg-object-14', 1 => 'kernel-object-1']],
            ['mode' => 'remap']
        );

        self::assertTrue($result['ok'], json_encode($result['errors']));
        self::assertContains('id-in-use', self::codes($result['warnings']));
    }

    public function testLanguageMismatchIsRefusedInBothDirections(): void
    {
        $probe = $this->probe();
        $probe->languageList = [2 => 'eng-GB', 4 => 'ger-DE'];
        $result = (new expMcpDatasetPreflight($probe))->check([
            'languages' => [2 => 'ger-DE', 8 => 'eng-GB'],
        ]);

        self::assertFalse($result['ok']);
        $entry = self::entry($result['errors'], 'language-mismatch');
        self::assertSame([
            ['id' => 2, 'package_locale' => 'ger-DE', 'target_locale' => 'eng-GB'],
            ['locale' => 'eng-GB', 'package_id' => 8, 'target_id' => 2],
        ], $entry['languages']);
    }

    public function testMissingDatatypeNamesTheExtension(): void
    {
        $result = (new expMcpDatasetPreflight($this->probe()))->check([
            'datatypes' => ['ezstring' => 'kernel', 'eztags' => 'eztags', 'ezfancy' => 'unknown'],
        ]);

        self::assertFalse($result['ok']);
        $entry = self::entry($result['errors'], 'datatype-missing');
        self::assertSame([
            ['datatype' => 'eztags', 'extension' => 'eztags'],
            ['datatype' => 'ezfancy', 'extension' => 'unknown'],
        ], $entry['datatypes']);
    }

    public function testTargetWithForeignObjectsIsRefusedInPreserveOnly(): void
    {
        $probe = $this->probe();
        $probe->objectIds[] = 57;
        $probe->objectIds[] = 58;

        $preserve = (new expMcpDatasetPreflight($probe))->check([]);
        self::assertFalse($preserve['ok']);
        self::assertSame(2, self::entry($preserve['errors'], 'target-not-empty')['foreign_objects']);

        $remap = (new expMcpDatasetPreflight($probe))->check([], ['mode' => 'remap']);
        self::assertTrue($remap['ok']);
        self::assertContains('target-not-empty', self::codes($remap['warnings']));
    }

    public function testCustomDefaultObjectList(): void
    {
        $probe = $this->probe();
        $probe->objectIds = [1, 2, 3];
        $result = (new expMcpDatasetPreflight($probe))->check([], ['default_object_ids' => [1, 2, 3]]);
        self::assertTrue($result['ok']);
    }

    public function testWarningsForTriggersAndDiskSpace(): void
    {
        $probe = $this->probe();
        $probe->triggers = ['content/publish/b'];
        $probe->free = 1000;
        $result = (new expMcpDatasetPreflight($probe))->check([], ['package_bytes' => 600]);

        self::assertTrue($result['ok']);
        self::assertSame(['workflow-triggers', 'disk-space'], self::codes($result['warnings']));
    }

    public function testWriteAccountWithoutAllRightsIsRefused(): void
    {
        $result = (new expMcpDatasetPreflight($this->probe()))->check([], ['write_account_all' => false]);
        self::assertFalse($result['ok']);
        self::assertSame(['write-account-rights'], self::codes($result['errors']));

        $unknown = (new expMcpDatasetPreflight($this->probe()))->check([], ['write_account_all' => null]);
        self::assertTrue($unknown['ok']);
    }

    public function testStatesAreKeyedByGroupAndIdentifier(): void
    {
        $probe = $this->probe();
        $probe->records['state'] = [1 => '2/not_locked', 2 => '2/locked'];
        $result = (new expMcpDatasetPreflight($probe))->check([
            'states' => [
                1 => ['group_id' => 2, 'identifier' => 'not_locked'],
                2 => ['group_id' => 2, 'identifier' => 'published'],
            ],
        ]);

        self::assertFalse($result['ok']);
        self::assertSame([1], $result['matched']['states']);
        self::assertSame(2, self::entry($result['errors'], 'id-collision')['ids'][0]['id']);
    }

    public function testCollisionListIsCapped(): void
    {
        $probe = $this->probe();
        $objects = [];
        for ($id = 1000; $id < 1100; $id++) {
            $probe->records['object'][$id] = "target-{$id}";
            $objects[$id] = "pkg-{$id}";
        }
        $entry = self::entry((new expMcpDatasetPreflight($probe))->check(['objects' => $objects])['errors'], 'id-collision');
        self::assertSame(100, $entry['count']);
        self::assertCount(expMcpDatasetPreflight::MAX_LISTED_IDS, $entry['ids']);
    }

    public function testUnknownModeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new expMcpDatasetPreflight($this->probe()))->check([], ['mode' => 'merge']);
    }
}
