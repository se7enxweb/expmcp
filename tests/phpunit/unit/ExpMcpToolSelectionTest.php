<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Which tools a profile registers, and the old ez_* names.
 */
final class ExpMcpToolSelectionTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
    }

    public function testShippedProfilesNameOnlyKnownTools(): void
    {
        $selection = new expMcpToolSelection(ExpMcpTestSupport::ini());
        foreach ($selection->profiles() as $name => $profile) {
            foreach ($profile['tools'] as $tool) {
                self::assertTrue(expMcpToolTable::has($tool), "profile {$name} names the unknown tool {$tool}");
            }
        }
    }

    public function testCoreIsTheDefaultAndCarriesTheSplitTrashTools(): void
    {
        $selection = new expMcpToolSelection(ExpMcpTestSupport::ini());
        self::assertSame('core', $selection->profile());
        self::assertSame('', $selection->error());
        self::assertTrue($selection->isActive('exp_trash'));
        self::assertTrue($selection->isActive('exp_trash_write'));
        self::assertFalse($selection->isActive('exp_content_job_write'));
        self::assertFalse($selection->isActive('exp_render'));
    }

    public function testContentProfileCarriesBothJobTools(): void
    {
        $selection = new expMcpToolSelection(ExpMcpTestSupport::ini(), 'content');
        self::assertSame('option', $selection->source());
        self::assertTrue($selection->isActive('exp_content_job'));
        self::assertTrue($selection->isActive('exp_content_job_write'));
        self::assertTrue($selection->isActive('exp_trash_write'));
        self::assertTrue($selection->isActive('exp_svc_node_children'));
    }

    public function testWorkflowInstanceToolsAreInTheTable(): void
    {
        self::assertTrue(expMcpToolTable::has('exp_workflow_instance'));
        self::assertTrue(expMcpToolTable::has('exp_workflow_instance_write'));
        self::assertFalse(expMcpToolTable::isWrite('exp_workflow_instance'));
        self::assertTrue(expMcpToolTable::isWrite('exp_workflow_instance_write'));
        foreach (['exp_workflow_instance', 'exp_workflow_instance_write'] as $name) {
            self::assertSame('expworkflow', expMcpToolTable::entry($name)['feature']);
        }
        $annotations = expMcpToolTable::annotations('exp_workflow_instance_write');
        self::assertFalse($annotations['readOnlyHint']);
        self::assertFalse($annotations['destructiveHint']);
        self::assertFalse($annotations['idempotentHint']);
        self::assertTrue(expMcpToolTable::annotations('exp_workflow_instance')['readOnlyHint']);
    }

    public function testContentProfileCarriesTheWorkflowInstanceTools(): void
    {
        $tools = ['exp_workflow_instance', 'exp_workflow_instance_write'];
        foreach (['content', 'all'] as $profile) {
            $selection = new expMcpToolSelection(ExpMcpTestSupport::ini(), $profile);
            foreach ($tools as $tool) {
                self::assertTrue($selection->isActive($tool), "{$profile} selects {$tool}");
            }
        }
        foreach (['core', 'system', 'users', 'shop', 'services'] as $profile) {
            $selection = new expMcpToolSelection(ExpMcpTestSupport::ini(), $profile);
            foreach ($tools as $tool) {
                self::assertFalse($selection->isActive($tool), "{$profile} does not select {$tool}");
            }
        }
    }

    public function testDisabledWinsOverProfileAndEnabled(): void
    {
        $ini = ExpMcpTestSupport::ini(['Tools' => ['Enabled' => ['exp_render', 'exp_cronjob'], 'Disabled' => ['exp_render', 'exp_url*']]]);
        $selection = new expMcpToolSelection($ini, 'all');

        $render = $selection->decide('exp_render');
        self::assertFalse($render['active']);
        self::assertSame('[Tools] Disabled[]=exp_render', $render['reason']);
        self::assertFalse($selection->isActive('exp_url_write'), 'a pattern in Disabled[] matches');
        self::assertTrue($selection->isActive('exp_trash'));
    }

    public function testEnabledAddsToAProfile(): void
    {
        $selection = new expMcpToolSelection(ExpMcpTestSupport::ini(['Tools' => ['Enabled' => ['exp_cron*']]]));
        $decision  = $selection->decide('exp_cronjob');
        self::assertTrue($decision['active']);
        self::assertSame('[Tools] Enabled[]=exp_cron*', $decision['reason']);
    }

    public function testUnknownProfileIsAnError(): void
    {
        $selection = new expMcpToolSelection(ExpMcpTestSupport::ini(), 'nosuchprofile');
        $this->expectException(RuntimeException::class);
        $selection->assertValid();
    }

    public function testLegacyToolNamesAreOffByDefault(): void
    {
        self::assertFalse(expMcpSettings::legacyToolNames(ExpMcpTestSupport::ini()));
        self::assertTrue(expMcpSettings::legacyToolNames(ExpMcpTestSupport::ini(['Compatibility' => ['LegacyToolNames' => 'enabled']])));
        self::assertFalse(expMcpSettings::legacyToolNames(new eZINI('expmcp.ini', ['Compatibility' => []])), 'unset means off');
    }

    public function testOnlyTheOriginalToolsHaveAnOldName(): void
    {
        self::assertSame('ez_trash', expMcpToolSelection::legacyName('exp_trash'));
        self::assertNull(expMcpToolSelection::legacyName('exp_trash_write'));
        self::assertNull(expMcpToolSelection::legacyName('exp_content_job'));
        self::assertSame('exp_system_info', expMcpToolSelection::currentName('ez_system_info'));
        self::assertNull(expMcpToolSelection::currentName('ez_trash_write'));
        self::assertNull(expMcpToolSelection::currentName('exp_trash'));

        foreach (expMcpToolSelection::ORIGINAL_TOOLS as $tool) {
            self::assertTrue(expMcpToolTable::has($tool), "{$tool} of 0.2.0 is not in the tool table");
        }
    }
}
