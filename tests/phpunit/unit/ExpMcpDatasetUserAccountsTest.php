<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

$expmcpRoot = dirname(__DIR__, 3);
require_once $expmcpRoot . '/classes/dataset/expmcpdatasetidallocator.php';
require_once $expmcpRoot . '/classes/dataset/expmcpdatasetimportcontext.php';
require_once $expmcpRoot . '/classes/dataset/expmcpdatasetuseraccounts.php';
require_once $expmcpRoot . '/classes/dataset/steps/expmcpdatasetstepusers.php';

final class ExpMcpDatasetUserAccountsTest extends TestCase
{
    private expMcpDatasetFakeUserKernel $k;
    private expMcpDatasetUserAccounts $accounts;

    protected function setUp(): void
    {
        $this->k = new expMcpDatasetFakeUserKernel();
        $this->k->groups = [20, 21];
        $this->accounts = new expMcpDatasetUserAccounts($this->k);
    }

    public function testCreatesAccountWithSyntheticIdentity(): void
    {
        $r = $this->accounts->create('tester', 20, 'Kq7-river-lamp', []);
        $this->assertSame('created', $r['status']);
        $this->assertSame(500, $r['user_id']);
        $this->assertSame(1500, $r['node_id']);
        $c = $this->k->created[0];
        $this->assertSame('tester@example.invalid', $c['email']);
        $this->assertSame('Test', $c['firstName']);
        $this->assertSame('tester', $c['lastName']);
        $this->assertSame(20, $c['groupNodeId']);
    }

    public function testExistingLoginIsIdempotentAndKeepsPassword(): void
    {
        $this->accounts->create('tester', 20, 'Kq7-river-lamp', []);
        $r = $this->accounts->create('tester', 20, 'other-pw', []);
        $this->assertSame('existing', $r['status']);
        $this->assertCount(1, $this->k->created);
        $this->assertSame('Kq7-river-lamp', $this->k->passwords[500]);
    }

    public function testUpdatePasswordOptionChangesPassword(): void
    {
        $this->accounts->create('tester', 20, 'Kq7-river-lamp', []);
        $r = $this->accounts->create('tester', 20, 'Zt4-ocean-mill', ['update_password' => true]);
        $this->assertSame('existing', $r['status']);
        $this->assertSame('Zt4-ocean-mill', $this->k->passwords[500]);
    }

    public function testNonGroupNodeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->accounts->create('tester', 99, 'Kq7-river-lamp', []);
    }

    public function testInvalidLoginIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->accounts->create('bad login', 20, 'Kq7-river-lamp', []);
    }

    public function testEmptyPasswordIsRefusedWithoutLeakingIt(): void
    {
        try {
            $this->accounts->create('tester', 20, '', []);
            $this->fail('expected exception');
        } catch (InvalidArgumentException $e) {
            $this->assertSame([], $this->k->created);
        }
    }

    public function testRejectedPasswordNeverAppearsInMessage(): void
    {
        $this->k->minPassword = 20;
        try {
            $this->accounts->create('tester', 20, 'hunter2-secret', []);
            $this->fail('expected exception');
        } catch (InvalidArgumentException $e) {
            $this->assertStringNotContainsString('hunter2', $e->getMessage());
        }
    }

    public function testResultNeverCarriesPassword(): void
    {
        $r = $this->accounts->create('tester', 20, 'hunter2-secret', []);
        $this->assertStringNotContainsString('hunter2', json_encode($r));
    }

    private function context(string $mode, array $users, array $map = []): expMcpDatasetImportContext
    {
        $alloc = new expMcpDatasetIdAllocator($mode);
        foreach ($map as $old => $new) {
            $alloc->record('node', $old, $new);
        }
        return new expMcpDatasetImportContext($mode, $alloc, ['TestUsers' => $users]);
    }

    public function testStepMapsGroupNodeThroughAllocatorInRemapMode(): void
    {
        $step = new expMcpDatasetStepUsers($this->accounts);
        $c = $this->context('remap', [['login' => 'a', 'group_node' => 5, 'password' => 'Pw1-stone-field']], [5 => 20]);
        $r = $step->run($c, 10);
        $this->assertSame(6, $r['step']);
        $this->assertTrue($r['done']);
        $this->assertSame(1, $r['counts']['users_created']);
        $this->assertSame(20, $this->k->created[0]['groupNodeId']);
    }

    public function testStepWarnsWhenGroupNotInDataset(): void
    {
        $step = new expMcpDatasetStepUsers($this->accounts);
        $c = $this->context('remap', [['login' => 'a', 'group_node' => 5, 'password' => 'Pw1-stone-field']]);
        $r = $step->run($c, 10);
        $this->assertSame(1, $r['counts']['users_skipped']);
        $this->assertSame('testuser-group-missing', $r['warnings'][0]['code']);
        $this->assertSame([], $this->k->created);
    }

    public function testStepWarningsAndCountsNeverContainPassword(): void
    {
        $step = new expMcpDatasetStepUsers($this->accounts);
        $c = $this->context('remap', [['login' => 'a', 'group_node' => 7, 'password' => 'hunter2-secret']], [7 => 99]);
        $r = $step->run($c, 10);
        $this->assertSame(1, $r['counts']['users_skipped']);
        $this->assertStringNotContainsString('hunter2', json_encode([$r, $c->warnings()]));
    }

    public function testStepPreserveModeUsesGroupNodeAsIs(): void
    {
        $step = new expMcpDatasetStepUsers($this->accounts);
        $c = $this->context('preserve', [['login' => 'a', 'group_node' => 21, 'password' => 'Pw1-stone-field']]);
        $step->run($c, 10);
        $this->assertSame(21, $this->k->created[0]['groupNodeId']);
    }

    public function testStepSecondRunReportsExisting(): void
    {
        $step = new expMcpDatasetStepUsers($this->accounts);
        $users = [['login' => 'a', 'group_node' => 5, 'password' => 'Pw1-stone-field']];
        $step->run($this->context('remap', $users, [5 => 20]), 10);
        $r = $step->run($this->context('remap', $users, [5 => 20]), 10);
        $this->assertSame(1, $r['counts']['users_existing']);
        $this->assertCount(1, $this->k->created);
    }
}
