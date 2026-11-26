<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/classes/dataset/expmcpdatasetreport.php';

final class ExpMcpDatasetReportTest extends TestCase
{
    private function filled(): expMcpDatasetReport
    {
        $r = new expMcpDatasetReport();
        $r->setMeta('rule_checksum', str_repeat('ab', 32));
        $r->count('objects', 3);
        $r->count('objects');
        $r->count('classes');
        $r->warn('orphan_relation', 'A relation target is missing.', ['object' => 5, 'attr' => 'article/related', 'bad' => 'Max Mustermann <max@firma.example>']);
        $r->clearTextAttribute('article', 'published', 'datatype kept by default');
        $r->clearTextAttribute('article', 'published', 'datatype kept by default');
        $r->cutRelation(5, 99, 'beyond RelationDepth');
        $r->rejectedValue(7, 'article', 'body', 'not accepted by the datatype');
        $r->leakFinding('objects/123.json#attributes.body', 'email', 'ma***@f***.example');
        return $r;
    }

    public function testCountsAndSummary(): void
    {
        $s = $this->filled()->summary();
        self::assertSame(['classes' => 1, 'objects' => 4], $s['counts']);
        self::assertSame(1, $s['warnings']);
        self::assertSame(1, $s['clear_text_attributes']);
        self::assertSame(1, $s['cut_relations']);
        self::assertSame(1, $s['rejected_values']);
        self::assertSame(1, $s['leak_findings']);
    }

    public function testClearTextAttributesAreDeduplicatedWithAnObjectCount(): void
    {
        $a = $this->filled()->toArray();
        self::assertSame([['attribute' => 'article/published', 'reason' => 'datatype kept by default', 'objects' => 2]], $a['clear_text_attributes']);
    }

    public function testFreeTextContextIsDroppedAndCounted(): void
    {
        $a = $this->filled()->toArray();
        self::assertSame(['object' => 5, 'attr' => 'article/related'], $a['warnings'][0]['context']);
        self::assertSame(1, $a['dropped_context']);
        self::assertStringNotContainsString('Mustermann', json_encode($a));
    }

    public function testLeakFindingKindIsRestrictedAndLocationCleaned(): void
    {
        $r = new expMcpDatasetReport();
        $r->leakFinding("objects/1.json#a\nb c", 'whatever', 'x');
        $f = $r->toArray()['leak_findings'][0];
        self::assertSame('other', $f['kind']);
        self::assertSame('objects/1.json#a?b?c', $f['location']);
        self::assertTrue($r->hasLeakFindings());
    }

    public function testWritesJsonAndMarkdown(): void
    {
        $dir = sys_get_temp_dir() . '/expmcp-report-' . bin2hex(random_bytes(4));
        try {
            $paths = $this->filled()->write($dir);
            self::assertSame([$dir . '/report.json', $dir . '/report.md'], $paths);
            $json = json_decode((string)file_get_contents($paths[0]), true);
            self::assertSame(4, $json['counts']['objects']);
            $md = (string)file_get_contents($paths[1]);
            self::assertStringContainsString('## Leak findings', $md);
            self::assertStringContainsString('email at objects/123.json#attributes.body: ma***@f***.example', $md);
            self::assertStringContainsString('article/published', $md);
            self::assertStringContainsString('5 -> 99: beyond RelationDepth', $md);
            self::assertStringContainsString('object 7, article/body', $md);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function testListsAreCapped(): void
    {
        $r = new expMcpDatasetReport();
        for ($i = 0; $i < expMcpDatasetReport::MAX_ENTRIES + 5; $i++) {
            $r->cutRelation($i, 1, 'x');
        }
        $a = $r->toArray();
        self::assertCount(expMcpDatasetReport::MAX_ENTRIES, $a['cut_relations']);
        self::assertSame(['cut_relations' => 5], $a['truncated']);
        self::assertStringContainsString('cut_relations: 5 more', $r->toMarkdown());
    }

    public function testEmptyReportRenders(): void
    {
        $md = (new expMcpDatasetReport())->toMarkdown();
        self::assertStringContainsString('## Leak findings', $md);
        self::assertStringContainsString('- none', $md);
    }
}
