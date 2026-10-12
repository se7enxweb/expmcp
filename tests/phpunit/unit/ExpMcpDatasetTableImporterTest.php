<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Extra tables of a dataset import (step 7 and PostImportTruncate[]).
 */
final class ExpMcpDatasetTableImporterTest extends TestCase
{
    private expMcpDatasetStepsFakeDb $db;

    protected function setUp(): void
    {
        $this->db = new expMcpDatasetStepsFakeDb();
        $this->db->tables = ['project_log', 'ezcontentobject'];
    }

    private function importer(array $map = [], string $mode = 'remap', array $options = []): expMcpDatasetTableImporter
    {
        return new expMcpDatasetTableImporter($this->db, new expMcpDatasetRemap($map, $mode), $options);
    }

    public function testInsertsWithEscapedValuesAndMappedIds(): void
    {
        $result = $this->importer(['object' => [505 => 57]])->import('project_log', [
            'mode' => 'synthetic', 'columns' => ['id', 'owner_id', 'message', 'score', 'flag', 'note'],
            'id_column' => ['owner_id' => 'user'],
            'rows' => [['id' => 1, 'owner_id' => 505, 'message' => "it's", 'score' => 1.5, 'flag' => true, 'note' => null]],
        ]);
        self::assertSame(1, $result['inserted']);
        self::assertSame(["INSERT INTO project_log (id, owner_id, message, score, flag, note) VALUES (1, 57, 'it\\'s', 1.5, 1, NULL)"],
                         $this->db->writes());
        self::assertSame(1, $this->db->commits);
    }

    public function testExistingKeyIsUpdatedOrSkipped(): void
    {
        $this->db->counter = static fn (string $sql) => str_contains($sql, 'WHERE id = 1') ? 1 : 0;
        $result = $this->importer()->import('project_log', [
            'mode' => 'copy', 'columns' => ['id', 'message'],
            'rows' => [['id' => 1, 'message' => 'a'], ['id' => 2, 'message' => 'b']],
        ]);
        self::assertSame(['inserted' => 1, 'updated' => 1], ['inserted' => $result['inserted'], 'updated' => $result['updated']]);
        self::assertSame(["UPDATE project_log SET message = 'a' WHERE id = 1",
                          "INSERT INTO project_log (id, message) VALUES (2, 'b')"], $this->db->writes());

        $this->db->queries = [];
        $skip = $this->importer([], 'remap', ['skip_existing' => true])->import('project_log', [
            'mode' => 'copy', 'columns' => ['id', 'message'], 'rows' => [['id' => 1, 'message' => 'a']],
        ]);
        self::assertSame(1, $skip['skipped']);
        self::assertSame([], $this->db->writes());
    }

    public function testExplicitKeyColumns(): void
    {
        $this->db->counter = static fn (string $sql) => str_contains($sql, "WHERE name = 'colour' AND scope IS NULL") ? 1 : 0;
        $result = $this->importer()->import('project_log', [
            'mode' => 'synthetic', 'key' => ['name', 'scope'],
            'rows' => [['name' => 'colour', 'scope' => null, 'value' => 'blue']],
        ]);
        self::assertSame(1, $result['updated']);
        self::assertSame(["UPDATE project_log SET value = 'blue' WHERE name = 'colour' AND scope IS NULL"], $this->db->writes());
    }

    public function testTableWithoutKeyIsOnlyFilledWhileEmpty(): void
    {
        $this->db->counter = static fn (string $sql) => $sql === 'SELECT COUNT(*) AS c FROM project_log' ? 3 : 0;
        $result = $this->importer()->import('project_log', [
            'mode' => 'copy', 'columns' => ['message'], 'rows' => [['message' => 'a']],
        ]);
        self::assertSame(0, $result['inserted']);
        self::assertSame(1, $result['skipped']);
        self::assertSame('table-not-empty', $result['warnings'][0]['code']);
        self::assertSame([], $this->db->writes());
    }

    public function testRowsOutsideColumnsOrWithoutKeyAreReported(): void
    {
        $result = $this->importer()->import('project_log', [
            'mode' => 'copy', 'columns' => ['id', 'message'],
            'rows' => [['id' => 1, 'secret' => 'x'], ['message' => 'no id'], 'not a row'],
        ]);
        $codes = array_column($result['warnings'], 'code');
        self::assertSame(['table-row-unknown-column', 'table-row-no-key', 'table-row-invalid'], $codes);
        self::assertSame(3, $result['skipped']);
        self::assertStringNotContainsString('x', json_encode($result['warnings'][0]['context']));
    }

    public function testEmptyModeAndTruncate(): void
    {
        $this->db->counter = static fn () => 4;
        $result = $this->importer()->import('project_log', ['mode' => 'empty']);
        self::assertSame(4, $result['deleted']);
        self::assertSame(['DELETE FROM project_log'], $this->db->writes());
    }

    public function testRefusals(): void
    {
        foreach (['ezcontentobject', 'EZUSER', 'bad-name', 'x;DROP', ''] as $name) {
            try {
                $this->importer()->truncate($name);
                self::fail("table {$name} accepted");
            } catch (RuntimeException $e) {
                self::assertStringStartsWith('Refused', $e->getMessage());
            }
        }
        try {
            $this->importer()->import('missing_table', ['mode' => 'copy', 'rows' => []]);
            self::fail('missing table accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('does not exist', $e->getMessage());
        }
        try {
            $this->importer()->import('project_log', ['mode' => 'copy', 'columns' => ['ok', 'no good'], 'rows' => []]);
            self::fail('bad column accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('column', $e->getMessage());
        }
        $this->db->type = 'mongo';
        $this->expectException(RuntimeException::class);
        $this->importer()->import('project_log', ['mode' => 'copy', 'rows' => []]);
    }

    public function testUnknownModeAndFailingWriteRollsBack(): void
    {
        try {
            $this->importer()->import('project_log', ['mode' => 'merge']);
            self::fail('mode accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('merge', $e->getMessage());
        }
        try {
            $this->importer()->import('project_log', [
                'mode' => 'copy', 'columns' => ['id', 'owner_id'], 'id_column' => ['owner_id' => 'object'],
                'rows' => [['id' => 1, 'owner_id' => 'abc']],
            ]);
            self::fail('non-numeric id accepted');
        } catch (RuntimeException $e) {
            self::assertSame(1, $this->db->rollbacks);
        }
    }

    public function testIsAllowedName(): void
    {
        self::assertTrue(expMcpDatasetTableImporter::isAllowedName('project_log'));
        self::assertFalse(expMcpDatasetTableImporter::isAllowedName('ezpolicy'));
        self::assertFalse(expMcpDatasetTableImporter::isAllowedName('a b'));
    }
}
