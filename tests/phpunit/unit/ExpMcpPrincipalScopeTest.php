<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * Which tools a principal may call: token scope, user policy profiles and the write rule.
 */
final class ExpMcpPrincipalScopeTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
        require_once dirname(__DIR__, 3) . '/classes/expmcpprincipal.php';
    }

    private static function principal(array $scopes, ?array $policy = null): expMcpPrincipal
    {
        return new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'http', 14, 'admin', 1, 'ab12cd34', $scopes, $policy);
    }

    private static function allows(expMcpPrincipal $p, string $tool, bool $write = false, bool $mayWrite = true): bool
    {
        return $p->allowsTool($tool, $write, $mayWrite, expMcpPrincipal::profileDecider(ExpMcpTestSupport::ini()));
    }

    public function testScopeCoreAllowsCoreToolsAndRefusesOthers(): void
    {
        $p = self::principal(['core']);
        self::assertTrue(self::allows($p, 'exp_system_info'));
        self::assertFalse(self::allows($p, 'exp_role_write'));
    }

    public function testWorkflowInstanceWriteToolFollowsTheProfiles(): void
    {
        $tool = 'exp_workflow_instance_write';
        self::assertFalse(self::allows(self::principal(['core']), $tool, true));
        self::assertFalse(self::allows(self::principal(['system']), $tool, true));
        self::assertTrue(self::allows(self::principal(['content']), $tool, true));
        self::assertFalse(self::allows(self::principal(['content']), $tool, true, false), 'the write rule still applies');
    }

    public function testScopeAllIsBoundedOnlyByTheRegisteredTools(): void
    {
        // the profile "all" matches every name; the registry decides what exists
        self::assertTrue(self::allows(self::principal(['all']), 'exp_role_write'));
        self::assertTrue(self::allows(self::principal(['all']), 'exp_anything'));
    }

    public function testMissingScopeProfileRefusesEverything(): void
    {
        self::assertFalse(self::allows(self::principal(['gone']), 'exp_system_info'));
        self::assertFalse(self::allows(self::principal(['gone', 'also_gone']), 'exp_system_info'));
    }

    public function testAnyScopeProfileMayAllow(): void
    {
        self::assertTrue(self::allows(self::principal(['gone', 'users']), 'exp_role_write'));
    }

    public function testPolicyNarrowsTheScope(): void
    {
        $p = self::principal(['all'], ['content']);
        self::assertTrue(self::allows($p, 'exp_content_get'));
        self::assertFalse(self::allows($p, 'exp_role_write'));
    }

    public function testEmptyPolicyAllowsNoTool(): void
    {
        self::assertFalse(self::allows(self::principal([], []), 'exp_system_info'));
        self::assertFalse(self::allows(self::principal(['all'], []), 'exp_system_info'));
    }

    public function testUnknownPolicyProfileMatchesNothing(): void
    {
        self::assertFalse(self::allows(self::principal([], ['gone']), 'exp_system_info'));
    }

    public function testLegacyPrincipalIsOnlyBoundByTheWriteRule(): void
    {
        $p = new expMcpPrincipal(expMcpPrincipal::KIND_LEGACY, 'stdio');
        self::assertTrue(self::allows($p, 'exp_system_info'));
        self::assertFalse(self::allows($p, 'exp_content_write', true, false));
        self::assertTrue(self::allows($p, 'exp_content_write', true, true));
    }

    public function testWriteRuleAppliesToTokenPrincipalsToo(): void
    {
        self::assertFalse(self::allows(self::principal(['all']), 'exp_content_write', true, false));
    }

    public function testEnabledListAppliesToEveryExistingProfileAsDocumented(): void
    {
        $ini = ExpMcpTestSupport::ini(['Tools' => ['Enabled' => ['exp_role_write']]]);
        $decide = expMcpPrincipal::profileDecider($ini);
        self::assertTrue(self::principal(['core'])->allowsTool('exp_role_write', false, true, $decide));
        self::assertFalse(self::principal(['gone'])->allowsTool('exp_role_write', false, true, $decide));
    }

    public function testLegacyAliasIsMatchedUnderItsCurrentName(): void
    {
        self::assertTrue(self::allows(self::principal(['core']), 'ez_system_info'));
    }

    public function testDisabledListStillRemovesAToolFromAProfile(): void
    {
        self::assertFalse(self::allows(self::principal(['all']), 'exp_render'));
    }

    public function testDeciderIsAskedOncePerProfileAndStopsAtTheFirstYes(): void
    {
        $calls = [];
        $decide = static function (string $profile, string $tool) use (&$calls): bool {
            $calls[] = $profile . ':' . $tool;
            return $profile === 'b';
        };
        self::assertTrue(self::principal(['a', 'b', 'c'])->allowsTool('t', false, true, $decide));
        self::assertSame(['a:t', 'b:t'], $calls);
    }
}
