<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * exp_workflow_instance_write, action transition, against a subclass that
 * feeds expworkflow's in-memory repository and the recording stage effects
 * instead of the kernel, and a write guard whose acting user is a fake.
 */
final class ExpMcpWorkflowInstanceWriteToolTest extends TestCase
{
    /** The account the server writes as; the acting user of the guard is a different one (a token user). */
    private const ACCOUNT_ID = 42;
    private const TOKEN_USER = 77;

    protected function setUp(): void
    {
        ExpMcpExpWorkflowLoader::requireExtension($this);
    }

    public static function setUpBeforeClass(): void
    {
        ExpMcpTestSupport::load();
    }

    private static function definition(): expWorkflowDefinition
    {
        return new expWorkflowDefinition([
            'identifier' => 'editorial',
            'name'       => 'Editorial review',
            'start'      => 'draft',
            'stages'     => [
                ['id' => 'draft', 'name' => 'Draft', 'kind' => 'draft'],
                ['id' => 'review', 'name' => 'In review', 'kind' => 'waiting'],
                ['id' => 'live', 'kind' => 'published'],
            ],
            'transitions' => [
                ['id' => 'submit', 'name' => 'Submit', 'from' => 'draft', 'to' => 'review', 'by' => 'person', 'comment' => 'required'],
                ['id' => 'approve', 'name' => 'Approve', 'from' => 'review', 'to' => 'live', 'by' => 'person', 'quorum' => ['min' => 2]],
                ['id' => 'reject', 'name' => 'Send back', 'from' => 'review', 'to' => 'draft', 'by' => 'person', 'veto' => true],
                ['id' => 'timeout', 'name' => 'Timeout', 'from' => 'review', 'to' => 'draft', 'by' => 'timer'],
            ],
        ]);
    }

    public static function definitionFor(): expWorkflowDefinition
    {
        return self::definition();
    }

    /** @return array{0: expWorkflowArrayInstanceRepository, 1: expWorkflowInstance} */
    private static function repositoryWith(string $stage, int $objectId = 10, int $votesReset = 0): array
    {
        $repository       = new expWorkflowArrayInstanceRepository();
        $i                = new expWorkflowInstance();
        $i->uuid          = 'uuid-running';
        $i->definitionId  = 1;
        $i->objectId      = $objectId;
        $i->version       = 2;
        $i->stage         = $stage;
        $i->status        = 'running';
        $i->entered       = 1990;
        $i->created       = 1900;
        $i->modified      = 2000;
        $i->votesReset    = $votesReset;

        return [$repository, $repository->insert($i)];
    }

    /**
     * A user as the kernel would hand it out after activation: id, the
     * policy check of expworkflow/transition and role ids.
     */
    public static function fakeUser(int $id, array $access = ['accessWord' => 'yes'], array $roles = [1]): object
    {
        return new class($id, $access, $roles) {
            public function __construct(private int $id, private array $access, private array $roles)
            {
            }

            public function attribute($name)
            {
                return $name === 'contentobject_id' ? $this->id : null;
            }

            public function hasAccessTo($module, $function)
            {
                return $module === 'expworkflow' && $function === 'transition' ? $this->access : ['accessWord' => 'no'];
            }

            public function roleIDList()
            {
                return $this->roles;
            }
        };
    }

    /**
     * A write guard whose userId() is the write account and whose user() is
     * the acting (token) user; records its calls into $log.
     */
    private static function guard(ArrayObject $log, object $user, bool $denyPolicy = false, ?string $activationError = null): expMcpWriteGuard
    {
        return new class($log, $user, $denyPolicy, $activationError) extends expMcpWriteGuard {
            public array $audits = [];

            public function __construct(private ArrayObject $log, public object $acting, private bool $deny, private ?string $activationError)
            {
            }

            public function activate()
            {
                $this->log[] = 'activate';
                if ($this->activationError !== null) {
                    throw new RuntimeException($this->activationError);
                }
            }

            public function userId()
            {
                return 42;
            }

            public function login()
            {
                return 'agent-login';
            }

            public function user()
            {
                $this->log[] = 'user';

                return $this->acting;
            }

            public function assertPolicy($module, $function)
            {
                $this->log[] = 'policy:' . $module . '/' . $function;
                if ($this->deny) {
                    throw new RuntimeException("The write account 'agent-login' has no '{$module}/{$function}' policy.");
                }

                return ['accessWord' => 'yes'];
            }

            public function audit($action, array $details)
            {
                $this->log[]    = 'audit';
                $this->audits[] = ['action' => $action, 'details' => $details];
            }

            public function invalidate(array $objectIds)
            {
                $this->log[] = 'invalidate:' . implode(',', $objectIds);
            }
        };
    }

    private function tool(expWorkflowInstanceRepository $repository, ?object $user = null, bool $open = true, bool $denyPolicy = false, ?string $activationError = null): object
    {
        $log  = new ArrayObject();
        $args = expMcpStructureWriteFixture::toolArgs($open);
        if ($open) {
            $args[4] = self::guard($log, $user ?? self::fakeUser(self::TOKEN_USER), $denyPolicy, $activationError);
        }

        return new class($repository, $log, ...$args) extends expMcpWorkflowInstanceWriteTool {
            public array $readable = [10 => true, 11 => true];
            public array $facts = ['class' => 'article', 'section' => 1, 'paths' => ['/1/2/50/'], 'language' => 'eng-GB'];
            public ?expWorkflowRecordingStageEffects $effects = null;
            public ?expWorkflowDefinition $definition = null;

            public function __construct(private expWorkflowInstanceRepository $repo, public ArrayObject $log, ...$args)
            {
                parent::__construct(...$args);
            }

            public function guardOf(): ?expMcpWriteGuard
            {
                return $this->writeGuard;
            }

            protected function assertWritable($action)
            {
                $this->log[] = 'writable';
                parent::assertWritable($action);
            }

            protected function repository()
            {
                $this->log[] = 'repository';

                return $this->repo;
            }

            protected function canReadObject($objectId)
            {
                $this->log[] = 'read';

                return !empty($this->readable[(int)$objectId]);
            }

            protected function objectFacts($objectId)
            {
                $this->log[] = 'facts';

                return $this->facts;
            }

            protected function definitionOfInstance(expWorkflowInstance $instance)
            {
                $this->log[] = 'definition';

                return $this->definition ?? ExpMcpWorkflowInstanceWriteToolTest::definitionFor();
            }

            protected function engine(expWorkflowInstanceRepository $repository)
            {
                $this->log[]   = 'engine';
                $this->effects = new expWorkflowRecordingStageEffects();

                return new expWorkflowEngine($repository, $this->effects);
            }
        };
    }

    private static function stored(expWorkflowArrayInstanceRepository $repository): expWorkflowInstance
    {
        return $repository->loadByUuid('uuid-running');
    }

    private static function assertNothingRecorded(expWorkflowArrayInstanceRepository $repository, expWorkflowInstance $before, string $message = ''): void
    {
        $now = self::stored($repository);
        self::assertSame($before->stage, $now->stage, $message);
        self::assertSame($before->modified, $now->modified, $message);
        self::assertSame([], $repository->history($before->id), $message);
        foreach (['submit', 'approve', 'reject'] as $transition) {
            self::assertSame(0, $repository->countVotes($before->id, $before->stage, $transition), $message);
        }
    }

    public function testTransitionFired(): void
    {
        [$repository, $instance] = self::repositoryWith('draft');
        $tool = $this->tool($repository);

        $answer = $tool->run('transition', 'uuid-running', 'submit', 'draft', 2000, 'please check');

        $this->assertTrue($answer['performed']);
        $this->assertSame('fired', $answer['outcome']);
        $this->assertSame('review', $answer['stage']);
        $this->assertSame('uuid-running', $answer['instance']);
        $this->assertSame('submit', $answer['transition']);
        $this->assertSame(self::stored($repository)->modified, $answer['modified'], 'the value the next call needs');
        $this->assertSame('review', self::stored($repository)->stage);

        $history = $repository->history($instance->id);
        $this->assertCount(1, $history);
        $this->assertSame(self::TOKEN_USER, (int)$history[0]->userId);
        $this->assertSame('please check', $history[0]->note);
        $this->assertContains('setState:review', $tool->effects->calls);
        $this->assertContains('invalidate:10', (array)$tool->log);
    }

    public function testOneVoteOfTwo(): void
    {
        [$repository, $instance] = self::repositoryWith('review');

        $answer = $this->tool($repository)->run('transition', 'uuid-running', 'approve', 'review', 2000);

        $this->assertTrue($answer['performed']);
        $this->assertSame('voted', $answer['outcome']);
        $this->assertSame(1, $answer['votes']);
        $this->assertSame(2, $answer['needed']);
        $this->assertSame('review', $answer['stage']);
        $this->assertSame('review', self::stored($repository)->stage);
        $this->assertSame('approve', $repository->voteOf($instance->id, 'review', self::TOKEN_USER));
    }

    public function testSecondVoteFires(): void
    {
        [$repository] = self::repositoryWith('review');
        $this->tool($repository, self::fakeUser(7))->run('transition', 'uuid-running', 'approve', 'review', 2000);
        $seen = self::stored($repository)->modified;

        $answer = $this->tool($repository, self::fakeUser(8))->run('transition', 'uuid-running', 'approve', 'review', $seen);

        $this->assertTrue($answer['performed']);
        $this->assertSame('fired', $answer['outcome']);
        $this->assertSame('live', $answer['stage']);
        $this->assertSame('live', self::stored($repository)->stage);
    }

    public function testTheSameUserCannotVoteTwice(): void
    {
        [$repository] = self::repositoryWith('review');
        $this->tool($repository, self::fakeUser(7))->run('transition', 'uuid-running', 'approve', 'review', 2000);
        $seen = self::stored($repository)->modified;

        $answer = $this->tool($repository, self::fakeUser(7))->run('transition', 'uuid-running', 'approve', 'review', $seen);

        $this->assertFalse($answer['performed']);
        $this->assertSame('already_voted', $answer['code']);
        $this->assertSame('review', self::stored($repository)->stage);
    }

    public function testVeto(): void
    {
        [$repository, $instance] = self::repositoryWith('review');
        $this->tool($repository, self::fakeUser(7))->run('transition', 'uuid-running', 'approve', 'review', 2000);
        $seen = self::stored($repository)->modified;

        $answer = $this->tool($repository, self::fakeUser(8))->run('transition', 'uuid-running', 'reject', 'review', $seen);

        $this->assertSame('fired', $answer['outcome']);
        $this->assertSame('draft', $answer['stage']);
        $this->assertSame('draft', self::stored($repository)->stage);
    }

    /** @return iterable<string, array{0: array, 1: string}> */
    public static function limitations(): iterable
    {
        yield 'workflow' => [['Workflow' => ['other']], 'submit'];
        yield 'transition' => [['Transition' => ['editorial/reject']], 'submit'];
        yield 'class' => [['Class' => ['folder']], 'submit'];
        yield 'section' => [['Section' => ['3']], 'submit'];
        yield 'subtree' => [['Subtree' => ['/1/2/99/']], 'submit'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('limitations')]
    public function testNotPermittedByALimitation(array $policy, string $transition): void
    {
        [$repository, $instance] = self::repositoryWith('draft');
        $user = self::fakeUser(self::TOKEN_USER, ['accessWord' => 'limited', 'policies' => [$policy]]);
        $tool = $this->tool($repository, $user);

        $answer = $tool->run('transition', 'uuid-running', $transition, 'draft', 2000, 'a comment');

        $this->assertFalse($answer['performed']);
        $this->assertSame('permission', $answer['code']);
        $this->assertStringContainsString('may not', $answer['error']);
        $this->assertNothingRecorded($repository, $instance);
        $this->assertSame([], $tool->effects->calls);
    }

    public function testTheLimitationThatFitsAllows(): void
    {
        [$repository] = self::repositoryWith('draft');
        $user = self::fakeUser(self::TOKEN_USER, ['accessWord' => 'limited', 'policies' => [
            ['Workflow' => ['editorial'], 'Transition' => ['editorial/submit'], 'Class' => ['article'], 'Section' => ['1'], 'Subtree' => ['/1/2/']],
        ]]);

        $answer = $this->tool($repository, $user)->run('transition', 'uuid-running', 'submit', 'draft', 2000, 'ok');

        $this->assertSame('fired', $answer['outcome']);
    }

    public function testWithoutTheWorkflowPolicyNothingIsLookedUp(): void
    {
        [$repository, $instance] = self::repositoryWith('draft');
        $tool = $this->tool($repository, null, true, true);

        $answer = $tool->run('transition', 'uuid-running', 'submit', 'draft', 2000, 'x');

        $this->assertFalse($answer['performed']);
        $this->assertSame('no_policy', $answer['code']);
        $this->assertStringNotContainsString('agent-login', json_encode($answer, JSON_THROW_ON_ERROR), 'no login in the answer');
        $this->assertNotContains('repository', (array)$tool->log);
        $this->assertNothingRecorded($repository, $instance);
    }

    /** @return iterable<string, array{0: string, 1: int}> */
    public static function stalePages(): iterable
    {
        yield 'stage moved' => ['review', 2000];
        yield 'modified moved' => ['draft', 1999];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stalePages')]
    public function testStalePage(string $stage, int $seen): void
    {
        [$repository, $instance] = self::repositoryWith('draft');
        $tool = $this->tool($repository);

        $answer = $tool->run('transition', 'uuid-running', 'submit', $stage, $seen, 'a comment');

        $this->assertFalse($answer['performed']);
        $this->assertSame('outdated', $answer['code']);
        $this->assertStringContainsString('read the status again', $answer['error']);
        $this->assertNothingRecorded($repository, $instance);
        $this->assertNotContains('engine', (array)$tool->log, 'compared by the tool before the engine');
    }

    public function testAVotePredatingAReEntryIsOutdated(): void
    {
        [$repository, $instance] = self::repositoryWith('review', 10, 2100);

        $answer = $this->tool($repository)->run('transition', 'uuid-running', 'approve', 'review', 2000);

        $this->assertFalse($answer['performed']);
        $this->assertSame('outdated', $answer['code']);
        $this->assertStringContainsString('read the status again', $answer['error']);
        $this->assertNothingRecorded($repository, $instance);
    }

    public function testACommentIsRequired(): void
    {
        [$repository, $instance] = self::repositoryWith('draft');

        foreach ([null, '', '   '] as $comment) {
            $answer = $this->tool($repository)->run('transition', 'uuid-running', 'submit', 'draft', 2000, $comment);

            $this->assertFalse($answer['performed']);
            $this->assertSame('comment_required', $answer['code']);
            $this->assertStringContainsString('comment', $answer['error']);
            $this->assertNothingRecorded($repository, $instance);
        }
    }

    /** @return iterable<string, array<int, mixed>> */
    public static function missingValues(): iterable
    {
        yield 'no instance' => [null, 'submit', 'draft', 2000];
        yield 'empty instance' => ['', 'submit', 'draft', 2000];
        yield 'no transition' => ['uuid-running', null, 'draft', 2000];
        yield 'no stage' => ['uuid-running', 'submit', null, 2000];
        yield 'empty stage' => ['uuid-running', 'submit', '', 2000];
        yield 'no modified' => ['uuid-running', 'submit', 'draft', null];
        yield 'zero modified' => ['uuid-running', 'submit', 'draft', 0];
        yield 'negative modified' => ['uuid-running', 'submit', 'draft', -5];
        yield 'text modified' => ['uuid-running', 'submit', 'draft', 'yesterday'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('missingValues')]
    public function testMissingValues(?string $instance, ?string $transition, ?string $stage, mixed $seen): void
    {
        [$repository, $row] = self::repositoryWith('draft');
        $tool = $this->tool($repository);

        $answer = $tool->run('transition', $instance, $transition, $stage, $seen, 'a comment');

        $this->assertFalse($answer['performed']);
        $this->assertSame('invalid', $answer['code']);
        $this->assertNotContains('repository', (array)$tool->log, 'refused before any lookup');
        $this->assertNotContains('policy:expworkflow/transition', (array)$tool->log);
        $this->assertNothingRecorded($repository, $row);
    }

    public function testAnActivationFailureHidesTheLogin(): void
    {
        [$repository, $instance] = self::repositoryWith('draft');
        $tool = $this->tool($repository, null, true, false, "The write account 'agent-login' is disabled.");

        $answer = $tool->run('transition', 'uuid-running', 'submit', 'draft', 2000, 'x');

        $this->assertFalse($answer['performed']);
        $this->assertSame('write_account', $answer['code']);
        $this->assertSame('The write account is missing or disabled.', $answer['error']);
        $this->assertStringNotContainsString('agent-login', json_encode($answer, JSON_THROW_ON_ERROR));
        $this->assertNotContains('repository', (array)$tool->log, 'refused before any lookup');
        $this->assertNothingRecorded($repository, $instance);
    }

    public function testATooLongCommentIsRefused(): void
    {
        [$repository, $instance] = self::repositoryWith('draft');

        $tool   = $this->tool($repository);
        $answer = $tool->run('transition', 'uuid-running', 'submit', 'draft', 2000, str_repeat('ä', 2001));

        $this->assertFalse($answer['performed']);
        $this->assertSame('invalid', $answer['code']);
        $this->assertNotContains('repository', (array)$tool->log, 'refused before any lookup');
        $this->assertNothingRecorded($repository, $instance);

        $fired = $this->tool($repository)->run('transition', 'uuid-running', 'submit', 'draft', 2000, str_repeat('ä', 2000));
        $this->assertTrue($fired['performed'], '2000 multibyte characters are allowed');
    }

    public function testAnUnreadableObjectLooksLikeAnUnknownInstance(): void
    {
        [$repository, $instance] = self::repositoryWith('draft', 12);

        $unreadable = $this->tool($repository);
        $unknown    = $this->tool($repository);

        $a = $unreadable->run('transition', 'uuid-running', 'submit', 'draft', 2000, 'x');
        $b = $unknown->run('transition', 'uuid-missing', 'submit', 'draft', 2000, 'x');

        $this->assertSame($b, $a, 'same answer, same shape');
        $this->assertSame('not_found', $a['code']);
        $this->assertSame((array)$unknown->log, (array)$unreadable->log, 'same steps');
        $this->assertNotContains('engine', (array)$unreadable->log);
        $this->assertNotContains('facts', (array)$unreadable->log);
        $this->assertNothingRecorded($repository, $instance);
        $this->assertSame([], $unreadable->guardOf()->audits);
    }

    public function testTheUserArrayHoldsTheTokenUser(): void
    {
        [$repository, $instance] = self::repositoryWith('review');
        $tool = $this->tool($repository, self::fakeUser(self::TOKEN_USER));

        $tool->run('transition', 'uuid-running', 'approve', 'review', 2000, 'fine');

        $this->assertSame(self::ACCOUNT_ID, $tool->guardOf()->userId(), 'the account differs from the acting user');
        $this->assertSame('approve', $repository->voteOf($instance->id, 'review', self::TOKEN_USER));
        $this->assertEmpty($repository->voteOf($instance->id, 'review', self::ACCOUNT_ID), 'no vote for the write account');
        $this->assertSame(self::TOKEN_USER, (int)$repository->history($instance->id)[0]->userId);
    }

    public function testRolesOfTheActingUserDecide(): void
    {
        $definition = new expWorkflowDefinition([
            'identifier' => 'editorial', 'name' => 'E', 'start' => 'draft',
            'stages'      => [['id' => 'draft', 'kind' => 'draft'], ['id' => 'review', 'kind' => 'waiting']],
            'transitions' => [['id' => 'submit', 'from' => 'draft', 'to' => 'review', 'by' => 'person', 'roles' => [5]]],
        ]);

        [$repository] = self::repositoryWith('draft');
        $other = $this->tool($repository, self::fakeUser(self::TOKEN_USER, ['accessWord' => 'yes'], [1]));
        $other->definition = $definition;
        $this->assertSame('permission', $other->run('transition', 'uuid-running', 'submit', 'draft', 2000)['code']);

        $member = $this->tool($repository, self::fakeUser(self::TOKEN_USER, ['accessWord' => 'yes'], [5]));
        $member->definition = $definition;
        $this->assertSame('fired', $member->run('transition', 'uuid-running', 'submit', 'draft', 2000)['outcome']);
    }

    public function testGateOrderAndAudit(): void
    {
        [$repository] = self::repositoryWith('draft');
        $tool = $this->tool($repository);

        $tool->run('transition', 'uuid-running', 'submit', 'draft', 2000, 'secret comment text');

        $log    = (array)$tool->log;
        $policy = array_search('policy:expworkflow/transition', $log, true);
        $this->assertSame('writable', $log[0]);
        $this->assertNotFalse($policy);
        $this->assertLessThan(array_search('repository', $log, true), $policy, 'policy before any lookup');
        $this->assertLessThan(array_search('audit', $log, true), array_search('engine', $log, true), 'audit with the outcome after the engine');

        $audits = $tool->guardOf()->audits;
        $this->assertCount(1, $audits);
        $this->assertSame('workflow.transition', $audits[0]['action']);
        $this->assertSame(['instance' => 'uuid-running', 'transition' => 'submit', 'stage' => 'draft', 'outcome' => 'fired'], $audits[0]['details']);
        $this->assertStringNotContainsString('secret comment text', json_encode($audits, JSON_THROW_ON_ERROR));
    }

    public function testARefusalIsAuditedWithItsReason(): void
    {
        [$repository] = self::repositoryWith('draft');
        $tool = $this->tool($repository);

        $tool->run('transition', 'uuid-running', 'submit', 'draft', 2000, '');

        $this->assertSame(
            ['instance' => 'uuid-running', 'transition' => 'submit', 'stage' => 'draft', 'outcome' => 'refused', 'reason' => 'comment_required'],
            $tool->guardOf()->audits[0]['details']
        );
    }

    public function testEveryReasonHasASentence(): void
    {
        $reasons = ['stale', 'outdated', 'permission', 'comment_required', 'source', 'unknown_transition', 'not_running', 'wrong_stage',
                    'reviewers_too_few', 'reviewers_too_many', 'reviewer_not_allowed', 'queue_unavailable', 'changed', 'already_voted'];
        $map = expMcpWorkflowInstanceWriteTool::REASONS;
        foreach ($reasons as $reason) {
            $this->assertArrayHasKey($reason, $map, $reason);
            $this->assertMatchesRegularExpression('/^[A-Z].*\.$/', $map[$reason], $reason);
        }
        foreach (['outdated', 'stale', 'wrong_stage'] as $reason) {
            $this->assertStringContainsString('read the status again', $map[$reason]);
        }
    }

    public function testAnUnknownReasonGetsTheGenericSentence(): void
    {
        [$repository] = self::repositoryWith('draft');
        $tool = new class($repository, new ArrayObject(), ...self::openArgs()) extends expMcpWorkflowInstanceWriteTool {
            public function __construct(private expWorkflowInstanceRepository $repo, public ArrayObject $log, ...$args)
            {
                parent::__construct(...$args);
            }

            protected function repository()
            {
                return $this->repo;
            }

            protected function canReadObject($objectId)
            {
                return true;
            }

            protected function objectFacts($objectId)
            {
                return [];
            }

            protected function definitionOfInstance(expWorkflowInstance $instance)
            {
                return ExpMcpWorkflowInstanceWriteToolTest::definitionFor();
            }

            protected function engine(expWorkflowInstanceRepository $repository)
            {
                return new class($repository, new expWorkflowRecordingStageEffects()) extends expWorkflowEngine {
                    public function fire(expWorkflowInstance $instance, expWorkflowDefinition $definition, $transitionId, $by, array $options = array())
                    {
                        return new expWorkflowFireResult(false, 'brand_new_reason', $instance);
                    }
                };
            }
        };

        $answer = $tool->run('transition', 'uuid-running', 'submit', 'draft', 2000, 'c');

        $this->assertSame('brand_new_reason', $answer['code']);
        $this->assertSame(expMcpWorkflowInstanceWriteTool::REFUSED, $answer['error']);
    }

    private static function openArgs(): array
    {
        $args    = expMcpStructureWriteFixture::toolArgs(true);
        $args[4] = self::guard(new ArrayObject(), self::fakeUser(self::TOKEN_USER));

        return $args;
    }

    public function testGateClosed(): void
    {
        [$repository, $instance] = self::repositoryWith('draft');
        $tool = $this->tool($repository, null, false);

        $answer = $tool->run('transition', 'uuid-running', 'submit', 'draft', 2000, 'x');

        $this->assertFalse($answer['performed']);
        $this->assertStringContainsString('needs write access', $answer['error']);
        $this->assertNotContains('repository', (array)$tool->log);
        $this->assertNothingRecorded($repository, $instance);
    }

    public function testUnknownActionListsTheActions(): void
    {
        [$repository] = self::repositoryWith('draft');

        $answer = $this->tool($repository)->run('cancel', 'uuid-running', 'submit', 'draft', 2000);

        $this->assertArrayHasKey('error', $answer);
        $this->assertSame(['transition'], $answer['available']);
    }

    public function testEveryAnswerNamesTheSiteaccessAndNoPerson(): void
    {
        [$repository] = self::repositoryWith('review');
        $calls = [
            [true, false, ['transition', 'uuid-running', 'approve', 'review', 2000, 'mail jane@example.org']],
            [true, false, ['transition', 'uuid-missing', 'approve', 'review', 2000]],
            [true, false, ['transition', 'uuid-running', 'approve', 'draft', 2000]],
            [true, false, ['transition', 'uuid-running', 'approve', 'review', 0]],
            [true, true, ['transition', 'uuid-running', 'approve', 'review', 2000]],
            [true, false, ['bogus']],
            [false, false, ['transition', 'uuid-running', 'approve', 'review', 2000]],
        ];
        foreach ($calls as [$open, $deny, $args]) {
            $answer = $this->tool($repository, null, $open, $deny)->run(...$args);
            $this->assertSame(expMcpStructureWriteFixture::SA, $answer['siteaccess'], json_encode($args));
            $this->assertStringContainsString('not looked at', $answer['not_looked_at']);
            $text = json_encode($answer, JSON_THROW_ON_ERROR);
            foreach (['"login"', '"email"', '"name"', 'agent-login', '@example.org'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $text, json_encode($args));
            }
        }
    }
}
