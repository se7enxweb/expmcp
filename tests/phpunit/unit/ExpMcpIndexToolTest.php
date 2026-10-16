<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * exp_index_check and exp_index_write against a subclass whose database is
 * a table in memory and whose Solr core is a list of documents with a small
 * filter evaluator for exactly the filters the tool builds: what is
 * expected, missing, stale and orphaned, that only documents of this
 * installation and never of user classes are looked at or deleted, the
 * dry run and its count, and the re-check right before a delete.
 */
final class ExpMcpIndexToolTest extends TestCase
{
    private const INSTALLATION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const OTHER        = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public static function setUpBeforeClass(): void
    {
        ExpMcpTestSupport::load();
    }

    protected function setUp(): void
    {
        expMcpStructureWriteFixture::reset();
    }

    private static function guid(int $objectId, string $language, string $installation = self::INSTALLATION): string
    {
        return md5($installation . '-' . $objectId . '-' . $language);
    }

    private static function parent(int $objectId, string $language, array $extra = [], string $installation = self::INSTALLATION): array
    {
        return $extra + [
            'id'                       => self::guid($objectId, $language, $installation),
            'content_type_s'           => 'ezcontentobject',
            'meta_guid_ms'             => self::guid($objectId, $language, $installation),
            'meta_id_si'               => $objectId,
            'meta_language_code_ms'    => $language,
            'meta_installation_id_ms'  => $installation,
            'meta_class_identifier_ms' => ['article'],
            'meta_modified_dt'         => '2026-01-01T00:00:00Z',
            'meta_current_version_si'  => ['1'],
            'meta_path_si'             => [1, 2, 50, 100 + $objectId],
            'meta_main_path_element_2_si' => ['50'],
            'timestamp'                => '2026-01-02T00:00:00Z',
        ];
    }

    private static function child(array $parent, int $n, string $type = 'ezcontentobject_chunk'): array
    {
        return [
            'id'                       => $parent['id'] . '_chunk_' . $n,
            'content_type_s'           => $type,
            'meta_guid_ms'             => $parent['id'],
            'meta_id_si'               => $parent['meta_id_si'],
            'meta_language_code_ms'    => $parent['meta_language_code_ms'],
            'meta_installation_id_ms'  => $parent['meta_installation_id_ms'],
            'meta_class_identifier_ms' => $parent['meta_class_identifier_ms'],
            'meta_path_si'             => $parent['meta_path_si'],
            '_root_'                   => $parent['id'],
        ];
    }

    /**
     * Objects:
     *   10 article, eng-GB + ger-DE, indexed in eng-GB only (ger-DE missing)
     *   11 article, eng-GB, indexed before its last change (stale)
     *   12 article, eng-GB, in sync, two chunk children
     *   13 article, in the trash; its document is an orphan
     *   15 user, published; its document is never looked at
     *   16 hidden_class (IndexExclude), published; its document is an orphan
     * Documents of object 14 (deleted) and of another installation, and
     * chunks whose parent document is gone (object 17).
     */
    private function tool(bool $open = true): expMcpIndexTool
    {
        $doc12 = self::parent(12, 'eng-GB');
        $gone  = self::parent(17, 'eng-GB');

        $tool = new class(...expMcpStructureWriteFixture::toolArgs($open)) extends expMcpIndexTool {
            public array $objects = [];
            public array $docs = [];
            public array $deletes = [];
            public int $commits = 0;
            public array $reindexed = [];
            public array $pending = [];
            public bool $jobAvailable = false;
            public array $jobs = [];
            /** @var callable|null runs before the second detection (the confirmed call) */
            public $beforeDelete = null;

            protected function solrAvailable() { return true; }
            protected function installationId() { return 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'; }
            protected function solrEndpoint() { return ['uri' => 'https://solr:secret@localhost:8983/solr/testcore', 'multicore' => false]; }
            protected function excludedClasses() { return ['hidden_class']; }
            protected function userClasses() { return ['user']; }
            protected function guidFor($objectId, $language) { return md5('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-' . $objectId . '-' . $language); }
            protected function pendingIndexIds(array $ids) { return array_values(array_intersect($ids, $this->pending)); }

            protected function resolveObjectId($nodeId, $objectId, $remoteId)
            {
                if ($nodeId !== null) {
                    foreach ($this->objects as $row) {
                        if ($row['main_node_id'] === (int)$nodeId) {
                            return $row['id'];
                        }
                    }
                    throw new RuntimeException("Node {$nodeId} does not exist.");
                }
                if ($objectId === null) {
                    throw new RuntimeException('Provide one of "node_id", "object_id" or "remote_id".');
                }

                return (int)$objectId;
            }

            protected function nodePathString($nodeId)
            {
                return (int)$nodeId === 50 ? '/1/2/50/' : null;
            }

            protected function objectRows(array $ids)
            {
                return array_intersect_key($this->objects, array_flip(array_map('intval', $ids)));
            }

            private function inScope(array $row, $path, $classes, array $skip): bool
            {
                if ($row['status'] !== 1 || $row['main_node_id'] === null || in_array($row['class_identifier'], $skip, true)) {
                    return false;
                }
                if ($classes !== null && !in_array($row['class_identifier'], $classes, true)) {
                    return false;
                }

                return $path === null || str_starts_with($row['main_path'] ?? '/1/2/50/', (string)$path);
            }

            protected function reindexJobAvailable()
            {
                return $this->jobAvailable;
            }

            protected function reindexJob($nodeId, $count)
            {
                $this->jobs[] = [(int)$nodeId, (int)$count];

                return ['action' => 'reindex', 'mode' => 'job', 'objects' => (int)$count, 'performed' => true];
            }

            protected function scopeTotal($path, $classes, array $skip)
            {
                return count(array_filter($this->objects, fn($row) => $this->inScope($row, $path, $classes, $skip)));
            }

            protected function scopeObjects($path, $classes, array $skip, $offset, $limit)
            {
                $rows = array_values(array_filter($this->objects, fn($row) => $this->inScope($row, $path, $classes, $skip)));
                usort($rows, fn($a, $b) => $a['id'] <=> $b['id']);

                return array_slice($rows, (int)$offset, (int)$limit);
            }

            protected function reindexObject($objectId)
            {
                $this->reindexed[] = (int)$objectId;

                return true;
            }

            protected function solrCommit()
            {
                $this->commits++;

                return true;
            }

            protected function solrDeleteIds(array $ids)
            {
                $this->deletes[] = 'ids:' . implode(',', $ids);
                $this->docs = array_values(array_filter($this->docs, fn($d) => !in_array($d['id'], $ids, true)));

                return true;
            }

            protected function solrDeleteByQuery($query)
            {
                $this->deletes[] = 'query:' . $query;
                // The two forms the tool sends: children by guid, a block by _root_.
                if (preg_match('/^\+meta_guid_ms:"(\w+)" \+meta_installation_id_ms:"(\w+)" \+(content_type_s:\(.*\))$/', $query, $m)) {
                    $this->docs = array_values(array_filter($this->docs, fn($d) => !(
                        ($d['meta_guid_ms'] ?? '') === $m[1] && $d['meta_installation_id_ms'] === $m[2] && ExpMcpIndexToolTest::docMatches($d, $m[3]))));
                } elseif (preg_match('/^\+_root_:"(\w+)" \+meta_installation_id_ms:"(\w+)"$/', $query, $m)) {
                    $this->docs = array_values(array_filter($this->docs, fn($d) => !(
                        (($d['_root_'] ?? $d['id']) === $m[1]) && $d['meta_installation_id_ms'] === $m[2])));
                } else {
                    throw new LogicException('unexpected delete query ' . $query);
                }

                return true;
            }

            protected function solrSelect(array $params)
            {
                if ($this->beforeDelete !== null && str_starts_with((string)($params['fq'][0] ?? ''), 'id:')) {
                    ($this->beforeDelete)($this);
                    $this->beforeDelete = null;
                }
                $hits = array_values(array_filter($this->docs, function (array $doc) use ($params) {
                    foreach ((array)$params['fq'] as $fq) {
                        if (!ExpMcpIndexToolTest::docMatches($doc, $fq)) {
                            return false;
                        }
                    }

                    return true;
                }));
                $answer = ['response' => ['numFound' => count($hits), 'docs' => array_slice($hits, 0, (int)$params['rows'])]];
                if (($params['facet'] ?? '') === 'true') {
                    $field  = $params['facet.field'];
                    $counts = [];
                    foreach ($hits as $doc) {
                        $value = (string)(is_array($doc[$field] ?? null) ? reset($doc[$field]) : ($doc[$field] ?? ''));
                        $counts[$value] = ($counts[$value] ?? 0) + 1;
                    }
                    ksort($counts);
                    $answer['facet_counts']['facet_fields'][$field] = $counts;
                }

                return $answer;
            }
        };

        $tool->objects = [
            10 => ['id' => 10, 'status' => 1, 'modified' => 1700000000, 'current_version' => 1, 'class_identifier' => 'article', 'main_node_id' => 110, 'languages' => ['eng-GB', 'ger-DE']],
            11 => ['id' => 11, 'status' => 1, 'modified' => 1900000000, 'current_version' => 2, 'class_identifier' => 'article', 'main_node_id' => 111, 'languages' => ['eng-GB']],
            12 => ['id' => 12, 'status' => 1, 'modified' => 1700000000, 'current_version' => 1, 'class_identifier' => 'article', 'main_node_id' => 112, 'languages' => ['eng-GB']],
            13 => ['id' => 13, 'status' => 2, 'modified' => 1700000000, 'current_version' => 1, 'class_identifier' => 'article', 'main_node_id' => null, 'languages' => ['eng-GB']],
            15 => ['id' => 15, 'status' => 1, 'modified' => 1700000000, 'current_version' => 1, 'class_identifier' => 'user', 'main_node_id' => 115, 'languages' => ['eng-GB']],
            16 => ['id' => 16, 'status' => 1, 'modified' => 1700000000, 'current_version' => 1, 'class_identifier' => 'hidden_class', 'main_node_id' => 116, 'languages' => ['eng-GB']],
        ];
        $tool->docs = [
            self::parent(10, 'eng-GB'),
            self::parent(11, 'eng-GB', ['meta_current_version_si' => ['1']]),
            $doc12,
            self::child($doc12, 0),
            self::child($doc12, 1, 'pdf_page'),
            self::parent(13, 'eng-GB'),
            self::parent(14, 'eng-GB'),
            self::parent(15, 'eng-GB', ['meta_class_identifier_ms' => ['user']]),
            self::parent(16, 'eng-GB', ['meta_class_identifier_ms' => ['hidden_class']]),
            self::parent(14, 'eng-GB', [], self::OTHER),
            self::child($gone, 0),
            self::child($gone, 1),
        ];

        return $tool;
    }

    /** The filters the tool builds, evaluated on one document. */
    public static function docMatches(array $doc, string $fq): bool
    {
        $values = static function ($field) use ($doc): array {
            return array_map('strval', (array)($doc[$field] ?? []));
        };
        $list = static function (string $inner): array {
            preg_match_all('/"([^"]*)"/', $inner, $m);

            return $m[1];
        };
        if (preg_match('/^-(\w+):\((.*)\)$/', $fq, $m)) {
            return array_intersect($values($m[1]), $list($m[2])) === [];
        }
        if ($fq === '(content_type_s:ezcontentobject OR (*:* -content_type_s:[* TO *]))') {
            return !isset($doc['content_type_s']) || $doc['content_type_s'] === 'ezcontentobject';
        }
        if (preg_match('/^(\w+):\{(\d+) TO (\d+|\*)\]$/', $fq, $m)) {
            $v = (int)($values($m[1])[0] ?? -1);

            return $v > (int)$m[2] && ($m[3] === '*' || $v <= (int)$m[3]);
        }
        if (preg_match('/^(\w+):\((.*)\)$/', $fq, $m)) {
            return array_intersect($values($m[1]), $list($m[2])) !== [];
        }
        if (preg_match('/^(\w+):"([^"]*)"$/', $fq, $m) || preg_match('/^(\w+):([\w\-]+)$/', $fq, $m)) {
            return in_array($m[2], $values($m[1]), true);
        }
        throw new LogicException('unexpected filter ' . $fq);
    }

    // ── check ──────────────────────────────────────────────────────────────

    public function testDriftFindsMissingStaleOrphansAndOrphanChildren(): void
    {
        $out = $this->tool(false)->runCheck('drift');

        self::assertSame('drift', $out['action']);
        self::assertSame('sa', $out['siteaccess']);
        self::assertSame('testcore', $out['solr']['core']);
        self::assertStringNotContainsString('secret', $out['solr']['server_uri'], 'credentials in the URI are redacted');
        self::assertStringContainsString('not looked at', $out['not_looked_at']);

        self::assertSame(3, $out['batch']['objects'], 'objects 10, 11, 12: trash, user and excluded classes are not expected');
        self::assertSame(4, $out['counts']['expected_documents']);
        self::assertSame(1, $out['counts']['missing']);
        self::assertSame(['object_id' => 10, 'language' => 'ger-DE'], array_intersect_key($out['missing'][0], ['object_id' => 1, 'language' => 1]));
        self::assertSame(1, $out['counts']['stale']);
        self::assertSame(11, $out['stale'][0]['object_id']);
        self::assertSame('modified_after_indexing', $out['stale'][0]['reason']);

        $reasons = array_column($out['orphans'], 'reason', 'object_id');
        ksort($reasons);
        self::assertSame([13 => 'object_not_published (archived (in the trash))', 14 => 'object_missing', 16 => 'class_excluded'], $reasons);
        self::assertSame(1, $out['counts']['orphan_child_groups']);
        self::assertSame(2, $out['counts']['orphan_child_documents']);
        self::assertSame(self::guid(17, 'eng-GB'), $out['orphan_children'][0]['parent_document_id']);
        self::assertSame(1, $out['by_class']['article']['missing']);
    }

    public function testDriftNeverListsUserDocumentsOrOtherInstallations(): void
    {
        $text = json_encode($this->tool(false)->runCheck('drift'));

        self::assertStringNotContainsString(self::guid(15, 'eng-GB'), $text);
        self::assertStringNotContainsString(self::guid(14, 'eng-GB', self::OTHER), $text);
        self::assertStringNotContainsString('"user"', $text === false ? '' : str_replace('"user_classes_left_out":["user"]', '', $text));
    }

    public function testDriftBatchesCoverContiguousIdRanges(): void
    {
        $tool  = $this->tool(false);
        $first = $tool->runCheck('drift', null, null, null, null, null, 2, 0);
        self::assertTrue($first['batch']['has_more']);
        self::assertSame(['after' => 0, 'up_to' => 11], $first['batch']['object_id_range']);
        self::assertSame(2, $first['batch']['next_offset']);

        $second = $tool->runCheck('drift', null, null, null, null, null, 2, 2);
        self::assertFalse($second['batch']['has_more']);
        self::assertSame(['after' => 11, 'up_to' => null], $second['batch']['object_id_range']);
        // Orphans above the last object (13, 14, 16) fall into the last batch.
        self::assertSame(3, $second['counts']['orphan_documents']);
        self::assertSame(0, $first['counts']['orphan_documents']);
    }

    public function testDriftRefusesAMissingSubtreeAndABadClass(): void
    {
        self::assertSame('Node 999 does not exist.', $this->tool(false)->runCheck('drift', null, null, null, 999)['error']);
        self::assertStringContainsString('invalid', $this->tool(false)->runCheck('drift', null, null, null, null, ['a b'])['error']);
    }

    public function testObjectReportsTranslationsChildrenAndGuid(): void
    {
        $out = $this->tool(false)->runCheck('object', null, 12);

        self::assertTrue($out['in_sync']);
        self::assertTrue($out['should_be_indexed']);
        $entry = $out['translations'][0];
        self::assertTrue($entry['indexed']);
        self::assertTrue($entry['guid_matches']);
        self::assertSame(2, $entry['children']['total']);
        self::assertSame(1, $entry['children']['pdf_page']);
        self::assertSame('sa', $out['siteaccess']);
    }

    public function testObjectNamesMissingTranslationAndPending(): void
    {
        $tool          = $this->tool(false);
        $tool->pending = [10];
        $out           = $tool->runCheck('object', 110);

        self::assertFalse($out['in_sync']);
        self::assertTrue($out['pending_index']);
        self::assertStringContainsString('ger-DE missing', $out['summary']);
    }

    public function testObjectThatIsGoneListsItsDocuments(): void
    {
        $out = $this->tool(false)->runCheck('object', null, 14);

        self::assertFalse($out['exists']);
        self::assertSame('object_missing', $out['not_indexed_because']);
        self::assertSame('object_missing', $out['translations'][0]['orphan_reason']);
        self::assertCount(1, $out['translations'], 'the document of the other installation is not counted');
    }

    public function testUserAccountsAreRefused(): void
    {
        self::assertStringContainsString('user account', $this->tool(false)->runCheck('object', null, 15)['error']);
    }

    public function testUnknownActionIsAnError(): void
    {
        self::assertSame(['object', 'drift'], $this->tool(false)->runCheck('nope')['available']);
    }

    // ── write ──────────────────────────────────────────────────────────────

    public function testClosedWriteGateReachesNothing(): void
    {
        $tool = $this->tool(false);
        $out  = $tool->runWrite('remove_orphans', null, null, null, null, null, null, null, null, 5);

        self::assertFalse($out['performed']);
        self::assertStringContainsString('needs write access, which is off', $out['error']);
        self::assertSame([], $tool->deletes);
    }

    public function testWriteChecksThePolicyMcpIndex(): void
    {
        expMcpStructureWriteFixture::$deniedPolicies = ['mcp/index'];
        $tool = $this->tool();
        $out  = $tool->runWrite('reindex', [12]);

        self::assertStringContainsString("'mcp/index' policy", $out['error']);
        self::assertSame([], $tool->reindexed);
    }

    public function testRemoveOrphansIsADryRunWithoutConfirmCount(): void
    {
        $tool = $this->tool();
        $out  = $tool->runWrite('remove_orphans');

        self::assertTrue($out['dry_run']);
        self::assertSame(4, $out['count'], 'three orphan documents and one group of orphan children');
        self::assertTrue($out['confirmation_required']);
        self::assertSame([], $tool->deletes);
    }

    public function testRemoveOrphansRefusesAWrongCount(): void
    {
        $tool = $this->tool();
        $out  = $tool->runWrite('remove_orphans', null, null, null, null, null, null, null, null, 3);

        self::assertFalse($out['performed']);
        self::assertStringContainsString('now has 4', $out['error']);
        self::assertSame([], $tool->deletes);
    }

    public function testRemoveOrphansDeletesOnlyOwnOrphansAndCommitsOnce(): void
    {
        $tool = $this->tool();
        $out  = $tool->runWrite('remove_orphans', null, null, null, null, null, null, null, null, 4);

        self::assertTrue($out['performed']);
        self::assertSame(4, $out['deleted']);
        self::assertSame(1, $tool->commits);
        $left = array_column($tool->docs, 'id');
        self::assertContains(self::guid(15, 'eng-GB'), $left, 'user documents stay');
        self::assertContains(self::guid(14, 'eng-GB', self::OTHER), $left, 'documents of another installation stay');
        self::assertContains(self::guid(12, 'eng-GB'), $left);
        self::assertNotContains(self::guid(13, 'eng-GB'), $left);
        self::assertNotContains(self::guid(17, 'eng-GB') . '_chunk_0', $left);
        self::assertSame('index.remove_orphans', expMcpStructureWriteFixture::$audits[0]['action']);
    }

    public function testRemoveOrphansKeepsWhatIsNoLongerAnOrphan(): void
    {
        $tool = $this->tool();
        // Object 13 is restored from the trash between detection and delete.
        $tool->beforeDelete = static function ($t): void {
            $t->objects[13]['status']       = 1;
            $t->objects[13]['main_node_id'] = 113;
        };
        $out = $tool->runWrite('remove_orphans', null, null, null, null, null, null, null, null, 4);

        self::assertSame(3, $out['deleted']);
        self::assertSame(1, $out['kept']);
        self::assertContains(self::guid(13, 'eng-GB'), array_column($tool->docs, 'id'));
    }

    public function testRemoveDocumentRefusesALiveDocumentAndAnotherInstallation(): void
    {
        $tool = $this->tool();
        self::assertStringContainsString('Use action "reindex"', $tool->runWrite('remove_document', null, null, null, null, null, null, null,
            self::guid(12, 'eng-GB'), null, true)['error']);
        self::assertStringContainsString('another installation', $tool->runWrite('remove_document', null, null, null, null, null, null, null,
            self::guid(14, 'eng-GB', self::OTHER), null, true)['error']);
        self::assertStringContainsString('user-account class', $tool->runWrite('remove_document', null, null, null, null, null, null, null,
            self::guid(15, 'eng-GB'), null, true)['error']);
        self::assertStringContainsString('child of', $tool->runWrite('remove_document', null, null, null, null, null, null, null,
            self::guid(12, 'eng-GB') . '_chunk_0', null, true)['error']);
        self::assertSame([], $tool->deletes);
    }

    public function testRemoveDocumentNeedsConfirmThenDeletesWithChildren(): void
    {
        $tool = $this->tool();
        $id   = self::guid(14, 'eng-GB');

        $dry = $tool->runWrite('remove_document', null, null, null, null, null, null, null, $id);
        self::assertTrue($dry['confirmation_required']);
        self::assertSame('object_missing', $dry['document']['reason']);
        self::assertSame([], $tool->deletes);

        $done = $tool->runWrite('remove_document', null, null, null, null, null, null, null, $id, null, true);
        self::assertTrue($done['performed']);
        self::assertNotContains($id, array_column($tool->docs, 'id'));
        self::assertSame(1, $tool->commits);
    }

    public function testReindexSkipsWhatEzfindWouldNotIndex(): void
    {
        $tool = $this->tool();
        $out  = $tool->runWrite('reindex', [11, 13, 16, 99]);

        self::assertSame([11], $tool->reindexed);
        self::assertSame(1, $out['reindexed']);
        self::assertSame(['object_not_published (archived (in the trash))', 'class_excluded', 'object_missing'],
            array_values(array_filter(array_column($out['results'], 'skipped'))));
        self::assertSame(1, $tool->commits);
    }

    public function testReindexSubtreeNeedsTheCount(): void
    {
        $tool = $this->tool();
        $dry  = $tool->runWrite('reindex', null, 50, true);
        self::assertTrue($dry['confirmation_required']);
        self::assertSame(3, $dry['objects'], 'the user account and the excluded class are not counted');
        self::assertSame([], $tool->reindexed);

        $tool->runWrite('reindex', null, 50, true, null, null, null, null, null, 3);
        self::assertSame([10, 11, 12], $tool->reindexed);
    }

    public function testReindexSkipsUserAccounts(): void
    {
        $tool = $this->tool();
        $out  = $tool->runWrite('reindex', [12, 15]);

        self::assertSame([12], $tool->reindexed);
        self::assertSame('user_account', $out['results'][1]['skipped']);
    }

    public function testLargeSubtreeIsConfirmedBeforeAJobIsQueued(): void
    {
        $tool = new ReflectionProperty(expMcpIndexTool::class, 'ini');
        $t    = $this->tool();
        $tool->setValue($t, new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => ['sa']], 'ToolSettings' => ['IndexReindexMax' => '2']]));

        $refused = $t->runWrite('reindex', null, 50, true);
        self::assertStringContainsString('content jobs cannot reindex here', $refused['error'], 'no job type: refused at once');

        $t->jobAvailable = true;
        $dry = $t->runWrite('reindex', null, 50, true);
        self::assertTrue($dry['confirmation_required']);
        self::assertTrue($dry['as_job']);
        self::assertSame([], $t->jobs, 'nothing queued without the count');

        // The job reindexes by node and cannot leave the account (object 15) out.
        $withAccount = $t->runWrite('reindex', null, 50, true, null, null, null, null, null, 3);
        self::assertStringContainsString('holds user accounts', $withAccount['error']);
        self::assertSame([], $t->jobs);

        unset($t->objects[15]);
        $job = $t->runWrite('reindex', null, 50, true, null, null, null, null, null, 3);
        self::assertSame('job', $job['mode']);
        self::assertSame([[50, 3]], $t->jobs);
        self::assertSame([], $t->reindexed);
    }

    public function testReindexRefusesMoreThanTheCap(): void
    {
        $out = $this->tool()->runWrite('reindex', range(1, 51));
        self::assertStringContainsString('at most 50', $out['error']);
    }

    // ── legacy parents, children, scope ─────────────────────────────────────

    /** Object 12's parent document as written before ezfind set content_type_s. */
    private function legacyTool(): expMcpIndexTool
    {
        $tool = $this->tool();
        foreach ($tool->docs as $i => $doc) {
            if ($doc['id'] === self::guid(12, 'eng-GB')) {
                unset($tool->docs[$i]['content_type_s']);
            }
        }

        return $tool;
    }

    public function testLegacyParentWithoutContentTypeCountsAsParent(): void
    {
        $tool  = $this->legacyTool();
        $drift = $tool->runCheck('drift');
        self::assertSame(1, $drift['counts']['missing'], 'only ger-DE of object 10');
        self::assertSame(1, $drift['counts']['orphan_child_groups'], 'only the children of object 17');

        $object = $tool->runCheck('object', null, 12);
        self::assertTrue($object['in_sync']);
        self::assertSame(2, $object['translations'][0]['children']['total']);
    }

    public function testLegacyParentAndItsChildrenAreNeverRemovedAsOrphans(): void
    {
        $tool = $this->legacyTool();
        $tool->runWrite('remove_orphans', null, null, null, null, null, null, null, null, 4);
        $left = array_column($tool->docs, 'id');
        self::assertContains(self::guid(12, 'eng-GB'), $left);
        self::assertContains(self::guid(12, 'eng-GB') . '_chunk_0', $left);
        foreach ($tool->deletes as $delete) {
            if (str_starts_with($delete, 'query:+meta_guid_ms')) {
                self::assertStringContainsString('+content_type_s:("ezcontentobject_chunk" OR "pdf_page" OR "external_chunk")', $delete,
                    'children are deleted by their types, never by "not a parent"');
            }
        }

        $refused = $tool->runWrite('remove_document', null, null, null, null, null, null, null, self::guid(12, 'eng-GB'), null, true);
        self::assertStringContainsString('Use action "reindex"', $refused['error'], 'a legacy parent of a live object is a parent');
    }

    public function testChildOfAnExistingParentIsNeverRemoved(): void
    {
        $tool = $this->tool();
        // A pdf_page child without a language of its own.
        foreach ($tool->docs as $i => $doc) {
            if ($doc['id'] === self::guid(12, 'eng-GB') . '_chunk_1') {
                unset($tool->docs[$i]['meta_language_code_ms']);
            }
        }
        $out = $tool->runWrite('remove_document', null, null, null, null, null, null, null, self::guid(12, 'eng-GB') . '_chunk_1', null, true);

        self::assertStringContainsString('which is in the core', $out['error']);
        self::assertSame([], $tool->deletes);
    }

    public function testChildOfAMissingParentIsRemoved(): void
    {
        $tool = $this->tool();
        $id   = self::guid(17, 'eng-GB') . '_chunk_0';
        $out  = $tool->runWrite('remove_document', null, null, null, null, null, null, null, $id, null, true);

        self::assertTrue($out['performed']);
        self::assertSame('parent_document_missing', $out['document']['reason']);
        self::assertSame(['ids:' . $id], $tool->deletes);
    }

    public function testSubtreeDriftUsesTheMainLocationOnBothSides(): void
    {
        $tool = $this->tool();
        // Object 18: main location outside the subtree, a second one inside it.
        $tool->objects[18] = ['id' => 18, 'status' => 1, 'modified' => 1700000000, 'current_version' => 1, 'class_identifier' => 'article',
                              'main_node_id' => 118, 'languages' => ['eng-GB'], 'main_path' => '/1/2/60/118/'];
        $tool->docs[] = self::parent(18, 'eng-GB', ['meta_main_path_element_2_si' => ['60'], 'meta_path_si' => [1, 2, 60, 118, 50, 218]]);

        $out = $tool->runCheck('drift', null, null, null, 50);
        self::assertSame(1, $out['counts']['stale'], 'only object 11, not the object with a secondary location');
        self::assertSame(11, $out['stale'][0]['object_id']);
        self::assertSame(3, $out['counts']['orphan_documents'], 'the orphans of the subtree (13, 14, 16), nothing more');
    }

    public function testMainLocationFilterNamesTheDepthOfTheNode(): void
    {
        $context = ['installation_id' => 'x', 'user_classes' => ['user']];
        self::assertContains('meta_main_path_element_2_si:50', expMcpIndexTool::scopeFilters($context, 0, null, '/1/2/50/', null, true));
        self::assertContains('meta_path_si:50', expMcpIndexTool::scopeFilters($context, 0, null, '/1/2/50/', null, false));
    }

    public function testBridgeModeIsRefused(): void
    {
        $tool = $this->tool(false)->setRunAsCurrentUser(true);
        self::assertStringContainsString('in-process bridge', $tool->runCheck('drift')['error']);
        self::assertStringContainsString('in-process bridge', $tool->runWrite('remove_orphans')['error']);
    }

    public function testLimitDefaultsAndEmptyBatchKeepItsScope(): void
    {
        $tool = $this->tool(false);
        self::assertSame(100, $tool->runCheck('drift', null, null, null, null, null, 0)['batch']['limit']);
        self::assertSame(100, $tool->runCheck('drift')['batch']['limit']);

        $past = $tool->runCheck('drift', null, null, null, 50, null, 10, 500);
        self::assertSame(50, $past['scope']['parent_node_id']);
        self::assertSame(0, $past['batch']['objects']);
    }

    public function testFacetCapIsNoTruncationWhenExactlyReached(): void
    {
        $tool = $this->tool(false);
        (new ReflectionProperty(expMcpIndexTool::class, 'ini'))->setValue($tool,
            new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => ['sa']], 'ToolSettings' => ['IndexSolrMaxRows' => '2']]));
        // Two child groups (12 and 17), two parents per batch would exceed; read only the facet.
        $facet = (new ReflectionMethod($tool, 'solrFacet'))->invoke($tool, [expMcpIndexTool::childFilter()], 'meta_guid_ms', 2);
        self::assertFalse($facet['truncated']);
        self::assertCount(2, $facet['counts']);
        $facet = (new ReflectionMethod($tool, 'solrFacet'))->invoke($tool, [expMcpIndexTool::childFilter()], 'meta_guid_ms', 1);
        self::assertTrue($facet['truncated']);
        self::assertCount(1, $facet['counts']);
    }

    // ── rules ──────────────────────────────────────────────────────────────

    public function testOrphanReasons(): void
    {
        $row = ['status' => 1, 'main_node_id' => 5, 'class_identifier' => 'a', 'languages' => ['eng-GB']];
        self::assertNull(expMcpIndexTool::orphanReason($row, 'eng-GB', []));
        self::assertSame('translation_removed', expMcpIndexTool::orphanReason($row, 'ger-DE', []));
        self::assertSame('class_excluded', expMcpIndexTool::orphanReason($row, 'eng-GB', ['a']));
        self::assertSame('no_location', expMcpIndexTool::orphanReason(['main_node_id' => null] + $row, 'eng-GB', []));
        self::assertSame('object_missing', expMcpIndexTool::orphanReason(null, 'eng-GB', []));
    }

    public function testCoreNameAndGuidShape(): void
    {
        self::assertSame('lernapp', expMcpIndexTool::coreName('https://u:p@host:8983/solr/lernapp/'));
        self::assertTrue(expMcpIndexTool::isGuid(md5('x')));
        self::assertFalse(expMcpIndexTool::isGuid(md5('x') . '_chunk_0'));
    }
}
