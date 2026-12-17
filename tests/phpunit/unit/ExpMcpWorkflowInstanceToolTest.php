<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * exp_workflow_instance, actions definitions and status, against a subclass
 * that feeds expworkflow's in-memory repository and definition objects
 * instead of the kernel.
 */
final class ExpMcpWorkflowInstanceToolTest extends TestCase
{
    private const SECRETS = ['s3cr3t-signing-value', 'hooks.example.invalid', 'param-value-42', 'hook-body-7'];

    protected function setUp(): void
    {
        ExpMcpExpWorkflowLoader::requireExtension($this);
    }

    public static function setUpBeforeClass(): void
    {
        ExpMcpTestSupport::load();
    }

    private static function definition(string $identifier = 'editorial'): expWorkflowDefinition
    {
        return new expWorkflowDefinition([
            'identifier' => $identifier,
            'name'       => 'Editorial review',
            'start'      => 'draft',
            'stages'     => [
                ['id' => 'draft', 'name' => 'Draft', 'kind' => 'draft'],
                ['id' => 'review', 'name' => 'In review', 'kind' => 'waiting',
                 'on_enter' => [['type' => 'notify', 'params' => ['text' => 'param-value-42']]]],
                ['id' => 'live', 'kind' => 'published'],
            ],
            'transitions' => [
                ['id' => 'submit', 'name' => 'Submit', 'from' => 'draft', 'to' => 'review', 'by' => 'person', 'comment' => 'required',
                 'actions' => [['type' => 'webhook', 'url' => 'https://hooks.example.invalid/in', 'secret' => 's3cr3t-signing-value']]],
                ['id' => 'approve', 'name' => 'Approve', 'from' => 'review', 'to' => 'live', 'by' => 'person', 'quorum' => ['min' => 2],
                 'hooks' => [['body' => 'hook-body-7']]],
                ['id' => 'reject', 'name' => 'Send back', 'from' => 'review', 'to' => 'draft', 'by' => 'person', 'veto' => true],
                ['id' => 'timeout', 'name' => 'Timeout', 'from' => 'review', 'to' => 'draft', 'by' => 'timer'],
            ],
        ]);
    }

    private static function instance(int $objectId, int $version, string $stage, string $status, int $modified, string $uuid): expWorkflowInstance
    {
        $i               = new expWorkflowInstance();
        $i->uuid         = $uuid;
        $i->definitionId = 1;
        $i->objectId     = $objectId;
        $i->version      = $version;
        $i->stage        = $stage;
        $i->status       = $status;
        $i->entered      = $modified - 10;
        $i->created      = $modified - 100;
        $i->modified     = $modified;

        return $i;
    }

    private function tool(?expWorkflowInstanceRepository $repository = null): object
    {
        $repository ??= new expWorkflowArrayInstanceRepository();

        return new class($repository, ...expMcpStructureWriteFixture::toolArgs(false)) extends expMcpWorkflowInstanceTool {
            public array $log = [];
            public array $readable = [10 => true, 11 => true];
            public array $nodes = [500 => 10, 501 => 11];
            public array $versions = [1, 2, 3];
            public bool $inside = false;
            /** the engine user array of the read identity, per object */
            public array $reader = [];

            public function __construct(private expWorkflowInstanceRepository $repo, ...$args)
            {
                parent::__construct(...$args);
            }

            protected function asServiceUser(callable $fn)
            {
                $this->inside = true;
                try {
                    return $fn(null);
                } finally {
                    $this->inside = false;
                }
            }

            protected function versionsOfObject($objectId)
            {
                return $this->versions;
            }

            protected function definitions($identifier)
            {
                $this->log[] = 'definitions';
                $rows = [['version' => 2, 'definition' => ExpMcpWorkflowInstanceToolTest::definitionFor('editorial')],
                         ['version' => 3, 'definition' => ExpMcpWorkflowInstanceToolTest::definitionFor('editorial')],
                         ['version' => 1, 'definition' => ExpMcpWorkflowInstanceToolTest::definitionFor('other')]];

                return array_values(array_filter($rows, static fn(array $r): bool => $identifier === null || $r['definition']->identifier() === $identifier));
            }

            protected function objectIdOfNode($nodeId)
            {
                $this->log[] = $this->inside ? 'node:inside' : 'node:outside';

                return $this->nodes[(int)$nodeId] ?? 0;
            }

            protected function canReadObject($objectId)
            {
                $this->log[] = $this->inside ? 'read:inside' : 'read:outside';

                return !empty($this->readable[(int)$objectId]);
            }

            protected function repository()
            {
                $this->log[] = 'repository';

                return $this->repo;
            }

            protected function readerFor($objectId)
            {
                $this->log[] = $this->inside ? 'reader:inside' : 'reader:outside';

                return $this->reader;
            }

            protected function engine(expWorkflowInstanceRepository $repository)
            {
                return new expWorkflowEngine($repository, new expWorkflowRecordingStageEffects());
            }

            protected function definitionOfInstance(expWorkflowInstance $instance)
            {
                $this->log[] = 'definition';

                return ExpMcpWorkflowInstanceToolTest::definitionFor('editorial');
            }
        };
    }

    public static function definitionFor(string $identifier): expWorkflowDefinition
    {
        return self::definition($identifier);
    }

    public function testDefinitionsAreListed(): void
    {
        $answer = $this->tool()->run('definitions');

        $this->assertSame(['editorial', 'other'], array_column($answer['definitions'], 'identifier'), 'one entry per workflow');
        $first = $answer['definitions'][0];
        $this->assertSame(['identifier', 'name', 'version', 'stages', 'transitions'], array_keys($first));
        $this->assertSame('editorial', $first['identifier']);
        $this->assertSame('Editorial review', $first['name']);
        $this->assertSame(3, $first['version']);
        $this->assertSame(['identifier' => 'review', 'name' => 'In review', 'kind' => 'waiting'], $first['stages'][1]);
        $this->assertSame('live', $first['stages'][2]['name'], 'a stage without a name is named by its identifier');

        $byId = array_column($first['transitions'], null, 'id');
        $this->assertSame(['submit', 'approve', 'reject'], array_keys($byId), 'person transitions only');
        $this->assertSame(['id' => 'submit', 'name' => 'Submit', 'from' => 'draft', 'to' => 'review', 'comment_required' => true], $byId['submit']);
        $this->assertSame(['min' => 2], $byId['approve']['vote']);
        $this->assertFalse($byId['approve']['comment_required']);
        $this->assertSame('veto', $byId['reject']['vote']);

        $text = json_encode($answer, JSON_THROW_ON_ERROR);
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
        foreach (['actions', 'hooks', 'params', 'url', 'secret', 'on_enter'] as $key) {
            $this->assertStringNotContainsString('"' . $key . '"', $text);
        }
    }

    public function testDefinitionsCanBeNarrowedToOneIdentifier(): void
    {
        $answer = $this->tool()->run('definitions', 'other');

        $this->assertSame(['other'], array_column($answer['definitions'], 'identifier'));
        $this->assertSame([], $this->tool()->run('definitions', 'missing')['definitions']);
    }

    public function testItemInReview(): void
    {
        $repository = new expWorkflowArrayInstanceRepository();
        $running    = $repository->insert(self::instance(10, 2, 'review', 'running', 2000, 'uuid-running'));
        $repository->insert(self::instance(10, 1, 'live', 'finished', 1000, 'uuid-ended'));
        $repository->insert(self::instance(11, 1, 'review', 'running', 3000, 'uuid-other-object'));
        $repository->saveVote($running->id, 'review', 'approve', 7, '', 1900);
        $repository->saveReviewers($running->id, 'review', [7, 9]);

        $answer = $this->tool($repository)->run('status', null, 10);

        $this->assertSame(10, $answer['object_id']);
        $this->assertCount(2, $answer['instances']);
        $row = $answer['instances'][0];
        $this->assertSame(
            ['instance', 'workflow', 'version', 'stage', 'status', 'modified', 'votes', 'reviewers', 'entered'],
            array_keys($row)
        );
        $this->assertSame('uuid-running', $row['instance']);
        $this->assertSame('editorial', $row['workflow']);
        $this->assertSame(2, $row['version']);
        $this->assertSame('review', $row['stage']);
        $this->assertSame('running', $row['status']);
        $this->assertSame(2000, $row['modified']);
        $this->assertSame(1990, $row['entered']);
        $this->assertSame([7, 9], $row['reviewers']);
        $this->assertSame([
            ['transition' => 'approve', 'votes' => 1, 'needed' => 2],
            ['transition' => 'reject', 'votes' => 0, 'needed' => 1],
        ], $row['votes']);

        $ended = $answer['instances'][1];
        $this->assertSame('uuid-ended', $ended['instance']);
        $this->assertSame('finished', $ended['status']);
        $this->assertSame([], $ended['votes']);
        $this->assertSame([], $ended['reviewers']);
        $this->assertArrayNotHasKey('operation', $ended);

        $text = json_encode($answer, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('uuid-other-object', $text);
        foreach (['login', 'email', 'name'] as $key) {
            $this->assertStringNotContainsString('"' . $key . '"', $text);
        }
    }

    public function testItemByNodeId(): void
    {
        $repository = new expWorkflowArrayInstanceRepository();
        $repository->insert(self::instance(10, 1, 'review', 'running', 2000, 'uuid-running'));

        $answer = $this->tool($repository)->run('status', null, null, 500);

        $this->assertSame(10, $answer['object_id']);
        $this->assertSame('uuid-running', $answer['instances'][0]['instance']);
    }

    public function testAnOperationIsReportedOnlyWhenTheRowHasOne(): void
    {
        $withOperation = new class extends expWorkflowInstance {
            public $operation = 'delete';
        };
        $withOperation->uuid = 'uuid-op';
        $withOperation->objectId = 10;
        $withOperation->version = 1;
        $withOperation->stage = 'review';
        $withOperation->status = 'running';
        $withOperation->modified = 5;
        $repository = new class($withOperation) extends expWorkflowArrayInstanceRepository {
            public function __construct(private expWorkflowInstance $row)
            {
            }

            public function runningForObject($objectId)
            {
                return $this->row;
            }

            public function runningForVersion($objectId, $version)
            {
                return $this->row;
            }

            public function endedForObject($objectId, $limit)
            {
                return [];
            }
        };

        $answer = $this->tool($repository)->run('status', null, 10);

        $this->assertSame('delete', $answer['instances'][0]['operation']);
    }

    public function testItemTheUserMayNotReadLooksLikeAnUnknownId(): void
    {
        $repository = new expWorkflowArrayInstanceRepository();
        $repository->insert(self::instance(12, 1, 'review', 'running', 2000, 'uuid-hidden'));

        $unreadable = $this->tool($repository);
        $unreadable->readable[12] = false;
        $unreadable->nodes[502]   = 12;
        $unknown                  = $this->tool($repository);

        $a = $unreadable->run('status', null, 12);
        $b = $unknown->run('status', null, 999);

        $this->assertSame($b, $a, 'same answer, same shape');
        $this->assertSame($b, $unreadable->run('status', null, null, 502));
        $this->assertSame($b, $unknown->run('status', null, null, 999));
        $this->assertStringNotContainsString('uuid-hidden', json_encode($a, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('12', json_encode($a, JSON_THROW_ON_ERROR));
        $this->assertNotContains('repository', $unreadable->log, 'the instances of an unreadable item are not looked up');
        $this->assertNotContains('repository', $unknown->log);

        $byNode = $this->tool($repository);
        $byNode->nodes[502] = 12;
        $byNode->readable[12] = false;
        $byNode->run('status', null, null, 502);
        $unknownNode = $this->tool($repository);
        $unknownNode->run('status', null, null, 999);
        $this->assertSame($byNode->log, $unknownNode->log, 'an unknown node takes the same steps as an unreadable one');
        $this->assertNotContains('definition', $unreadable->log);
    }

    public function testItemWithoutAWorkflow(): void
    {
        $answer = $this->tool()->run('status', null, 11);

        $this->assertSame(11, $answer['object_id']);
        $this->assertSame([], $answer['instances']);
        $this->assertStringContainsString('no workflow', strtolower($answer['message']));
    }

    public function testStatusNeedsAnObject(): void
    {
        $answer = $this->tool()->run('status');

        $this->assertArrayHasKey('error', $answer);
    }

    public function testStatusIsTheDefaultAction(): void
    {
        $this->assertSame('status', $this->tool()->run(null, null, 11)['action']);
    }

    public function testTheReadCheckRunsAsTheReadIdentity(): void
    {
        $tool = $this->tool();
        $tool->run('status', null, null, 500);
        $tool->run('status', null, 10);

        $this->assertSame(['node:inside', 'read:inside', 'repository', 'read:inside', 'repository'], array_values(array_filter(
            $tool->log,
            static fn(string $l): bool => $l !== 'definition'
        )));
        $this->assertNotContains('node:outside', $tool->log);
        $this->assertNotContains('read:outside', $tool->log);
    }

    public function testEachVersionReportsItsRunningInstance(): void
    {
        $repository = new expWorkflowArrayInstanceRepository();
        $repository->insert(self::instance(10, 1, 'review', 'running', 1000, 'uuid-v1'));
        $repository->insert(self::instance(10, 2, 'draft', 'running', 2000, 'uuid-v2'));
        $repository->insert(self::instance(10, 3, 'review', 'running', 3000, 'uuid-v3'));
        $repository->insert(self::instance(10, 3, 'live', 'finished', 500, 'uuid-ended'));

        $answer = $this->tool($repository)->run('status', null, 10);

        $uuids = array_column($answer['instances'], 'instance');
        sort($uuids);
        $this->assertSame(['uuid-ended', 'uuid-v1', 'uuid-v2', 'uuid-v3'], $uuids);
    }

    private function reviewRepository(): array
    {
        $repository = new expWorkflowArrayInstanceRepository();
        $running    = $repository->insert(self::instance(10, 2, 'review', 'running', 2000, 'uuid-running'));
        $repository->insert(self::instance(11, 1, 'review', 'running', 3000, 'uuid-other'));

        return [$repository, $running];
    }

    private static function entry(int $instanceId, string $kind, string $from, string $to, string $transition, int $user, string $note, int $created): expWorkflowHistoryEntry
    {
        $e             = new expWorkflowHistoryEntry();
        $e->instanceId = $instanceId;
        $e->kind       = $kind;
        $e->fromStage  = $from;
        $e->toStage    = $to;
        $e->transition = $transition;
        $e->firedBy    = 'person';
        $e->userId     = $user;
        $e->note       = $note;
        $e->created    = $created;

        return $e;
    }

    public function testHistoryWithAVote(): void
    {
        [$repository, $running] = $this->reviewRepository();
        $repository->appendHistory(self::entry($running->id, 'fire', 'draft', 'review', 'submit', 5, 'please check', 1000));
        $repository->appendHistory(self::entry($running->id, 'vote', 'review', 'review', 'approve', 7, 'looks fine', 1500));

        $answer = $this->tool($repository)->run('history', null, null, null, 'uuid-running');

        $this->assertSame('history', $answer['action']);
        $this->assertSame(2, $answer['total']);
        $this->assertSame(['fire', 'vote'], array_column($answer['items'], 'kind'), 'oldest first');
        $this->assertSame(
            ['kind' => 'vote', 'from' => 'review', 'to' => 'review', 'transition' => 'approve', 'user_id' => 7, 'comment' => 'looks fine', 'time' => 1500],
            $answer['items'][1]
        );
        $this->assertSame(5, $answer['items'][0]['user_id']);
    }

    public function testHistoryIsPaged(): void
    {
        [$repository, $running] = $this->reviewRepository();
        foreach ([1, 2, 3, 4] as $n) {
            $repository->appendHistory(self::entry($running->id, 'comment', 'review', 'review', '', 5, "c$n", 1000 + $n));
        }

        $answer = $this->tool($repository)->run('history', null, null, null, 'uuid-running', 2, 1);

        $this->assertSame(['c2', 'c3'], array_column($answer['items'], 'comment'));
        $this->assertSame(4, $answer['total']);
        $this->assertTrue($answer['has_more']);

        $clamped = $this->tool($repository)->run('history', null, null, null, 'uuid-running', 100000);
        $this->assertSame(200, $clamped['applied_limit']);
    }

    public function testAHistoryCommentIsCutAndRedacted(): void
    {
        [$repository, $running] = $this->reviewRepository();
        $repository->appendHistory(self::entry($running->id, 'comment', 'review', 'review', '', 5, 'mail me at jane.doe@example.org ' . str_repeat('x', 700), 1000));
        $repository->appendHistory(self::entry($running->id, 'comment', 'review', 'review', '', 5, str_repeat('y', 480) . ' jane.doe@example.org', 1001));

        $answer = $this->tool($repository)->run('history', null, null, null, 'uuid-running');

        $long = $answer['items'][0]['comment'];
        $this->assertStringNotContainsString('jane.doe@example.org', $long);
        $this->assertLessThanOrEqual(520, mb_strlen($long), 'cut at 500 characters');
        $this->assertStringNotContainsString('jane.doe', $answer['items'][1]['comment'], 'an address cut in two leaves no fragment');
        $this->assertStringNotContainsString('@example', $answer['items'][1]['comment']);
    }

    public function testHistoryOfAnUnreadableOrUnknownInstanceIsTheSameAnswer(): void
    {
        [$repository] = $this->reviewRepository();
        $repository->insert(self::instance(12, 1, 'review', 'running', 2000, 'uuid-hidden'));

        foreach (['history', 'transitions'] as $action) {
            $unreadable = $this->tool($repository);
            $unreadable->readable[12] = false;
            $unknown = $this->tool($repository);

            $a = $unreadable->run($action, null, null, null, 'uuid-hidden');
            $b = $unknown->run($action, null, null, null, 'uuid-missing');

            $this->assertSame($b, $a, $action);
            $this->assertFalse($a['found']);
            $this->assertStringNotContainsString('uuid-hidden', json_encode($a, JSON_THROW_ON_ERROR));
            $this->assertSame($unknown->log, array_slice($unreadable->log, 0, count($unknown->log)), 'same steps');
            $this->assertNotContains('definition', $unreadable->log);
            $this->assertNotContains('reader:inside', $unreadable->log);
        }
    }

    public function testHistoryOfAnUnreadableInstanceReadsNoEntries(): void
    {
        $repository = new class extends expWorkflowArrayInstanceRepository {
            public int $historyCalls = 0;

            public function history($instanceId)
            {
                $this->historyCalls++;

                return parent::history($instanceId);
            }
        };
        $repository->insert(self::instance(12, 1, 'review', 'running', 2000, 'uuid-hidden'));
        $tool = $this->tool($repository);
        $tool->readable[12] = false;

        $this->assertFalse($tool->run('history', null, null, null, 'uuid-hidden')['found']);
        $this->assertSame(0, $repository->historyCalls);
    }

    public function testEveryAnswerNamesTheSiteaccess(): void
    {
        [$repository] = $this->reviewRepository();
        $calls = [
            ['definitions'],
            ['status', null, 10],
            ['status', null, 99],
            ['status'],
            ['history', null, null, null, 'uuid-running'],
            ['history', null, null, null, 'uuid-missing'],
            ['history'],
            ['transitions', null, null, null, 'uuid-running'],
            ['transitions'],
            ['bogus'],
        ];
        foreach ($calls as $args) {
            $answer = $this->tool($repository)->run(...$args);
            $this->assertSame(expMcpStructureWriteFixture::SA, $answer['siteaccess'], json_encode($args));
            $this->assertStringContainsString('not looked at', $answer['not_looked_at']);
        }
    }

    public function testHistoryAndTransitionsNeedAnInstance(): void
    {
        $this->assertArrayHasKey('error', $this->tool()->run('history'));
        $this->assertArrayHasKey('error', $this->tool()->run('transitions'));
    }

    private static function policy(array $limits = []): array
    {
        return ['accessWord' => 'limited', 'policies' => [$limits]];
    }

    public function testAReviewerWithThePolicy(): void
    {
        [$repository, $running] = $this->reviewRepository();
        $repository->saveVote($running->id, 'review', 'approve', 8, '', 1900);
        $tool         = $this->tool($repository);
        $tool->reader = ['userId' => 7, 'access' => ['accessWord' => 'yes'], 'userRoleIds' => [], 'facts' => ['class' => 'article', 'section' => 1, 'paths' => []]];

        $answer = $tool->run('transitions', null, null, null, 'uuid-running');

        $this->assertSame('transitions', $answer['action']);
        $this->assertTrue($answer['found']);
        $byId = array_column($answer['transitions'], null, 'id');
        $this->assertSame(['approve', 'reject'], array_keys($byId));
        $this->assertSame(1, $byId['approve']['votes']);
        $this->assertSame(2, $byId['approve']['needed']);
        $this->assertFalse($byId['approve']['own_vote']);
        $this->assertSame('Approve', $byId['approve']['label']);
        $this->assertSame('review', $byId['approve']['from']);
        $this->assertSame('live', $byId['approve']['to']);
        $this->assertFalse($byId['approve']['comment_required']);
        $this->assertArrayNotHasKey('needed', $byId['reject'], 'a veto is no counted vote');
        $this->assertArrayNotHasKey('votes', $byId['reject']);
        $this->assertContains('reader:inside', $tool->log);
        $this->assertNotContains('reader:outside', $tool->log);
    }

    public function testOwnVoteIsReported(): void
    {
        [$repository, $running] = $this->reviewRepository();
        $repository->saveVote($running->id, 'review', 'approve', 7, '', 1900);
        $tool         = $this->tool($repository);
        $tool->reader = ['userId' => 7, 'access' => ['accessWord' => 'yes'], 'userRoleIds' => [], 'facts' => []];

        $byId = array_column($tool->run('transitions', null, null, null, 'uuid-running')['transitions'], null, 'id');

        $this->assertTrue($byId['approve']['own_vote']);
    }

    public function testAUserWithoutThePolicy(): void
    {
        [$repository] = $this->reviewRepository();

        $tool         = $this->tool($repository);
        $tool->reader = ['userId' => 7, 'access' => ['accessWord' => 'no'], 'userRoleIds' => [], 'facts' => []];
        $answer       = $tool->run('transitions', null, null, null, 'uuid-running');
        $this->assertSame([], $answer['transitions'], 'no workflow policy at all: empty list');
        $this->assertTrue($answer['found']);

        $limited         = $this->tool($repository);
        $limited->reader = ['userId' => 7, 'access' => self::policy(['Transition' => ['editorial/reject']]), 'userRoleIds' => [], 'facts' => ['class' => 'article']];
        $this->assertSame(['reject'], array_column($limited->run('transitions', null, null, null, 'uuid-running')['transitions'], 'id'));

        $anonymous         = $this->tool($repository);
        $anonymous->reader = [];
        $this->assertSame([], $anonymous->run('transitions', null, null, null, 'uuid-running')['transitions']);
    }

    public function testChosenReviewers(): void
    {
        [$repository, $running] = $this->reviewRepository();
        $repository->saveReviewers($running->id, 'review', [7, 9]);
        $access = ['accessWord' => 'yes'];

        $third         = $this->tool($repository);
        $third->reader = ['userId' => 3, 'access' => $access, 'userRoleIds' => [], 'facts' => []];
        $this->assertSame([], $third->run('transitions', null, null, null, 'uuid-running')['transitions']);

        $chosen         = $this->tool($repository);
        $chosen->reader = ['userId' => 9, 'access' => $access, 'userRoleIds' => [], 'facts' => []];
        $this->assertSame(['approve', 'reject'], array_column($chosen->run('transitions', null, null, null, 'uuid-running')['transitions'], 'id'));
    }

    public function testAnEndedInstanceHasNoTransitions(): void
    {
        $repository = new expWorkflowArrayInstanceRepository();
        $repository->insert(self::instance(10, 1, 'live', 'finished', 1000, 'uuid-ended'));
        $tool         = $this->tool($repository);
        $tool->reader = ['userId' => 7, 'access' => ['accessWord' => 'yes'], 'userRoleIds' => [], 'facts' => []];

        $answer = $tool->run('transitions', null, null, null, 'uuid-ended');

        $this->assertSame([], $answer['transitions']);
    }

    public function testNoLoginAddressOrNameAppearsInAnyAnswer(): void
    {
        [$repository, $running] = $this->reviewRepository();
        $repository->saveVote($running->id, 'review', 'approve', 7, '', 1900);
        $repository->saveReviewers($running->id, 'review', [7, 9]);
        $repository->appendHistory(self::entry($running->id, 'vote', 'review', 'review', 'approve', 7, 'ok, write to jane@example.org', 1500));
        $tool         = $this->tool($repository);
        $tool->reader = ['userId' => 7, 'access' => ['accessWord' => 'yes'], 'userRoleIds' => [], 'facts' => []];

        $answers = [
            $tool->run('definitions'),
            $tool->run('status', null, 10),
            $tool->run('history', null, null, null, 'uuid-running'),
            $tool->run('transitions', null, null, null, 'uuid-running'),
        ];

        $forbidden = ['login', 'email', 'e_mail', 'mail', 'user_name', 'username', 'full_name', 'first_name', 'last_name', 'address'];
        $walk = function ($value, string $path) use (&$walk, $forbidden): void {
            if (is_array($value)) {
                foreach ($value as $key => $inner) {
                    if (is_string($key)) {
                        $this->assertNotContains($key, $forbidden, "key $key at $path");
                    }
                    $walk($inner, $path . '/' . $key);
                }
            } elseif (is_string($value)) {
                $this->assertDoesNotMatchRegularExpression('/[^\s@]+@[^\s@]+\.[a-z]{2,}/i', $value, "address at $path");
            }
        };
        foreach ($answers as $i => $answer) {
            $walk($answer, (string)$i);
        }
        // history and transitions name no person by "name" either; transition labels are "label".
        foreach ([2, 3] as $i) {
            $this->assertStringNotContainsString('"name"', json_encode($answers[$i], JSON_THROW_ON_ERROR));
        }
    }
}
