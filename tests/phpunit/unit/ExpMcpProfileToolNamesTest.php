<?php
/**
 * expMcpToolTable::profileToolNames(): the native tool names plus the
 * generated service tool names a profile lists, nothing else.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

final class ExpMcpProfileToolNamesTest extends TestCase
{
    protected function setUp(): void
    {
        ExpMcpTestSupport::load();
    }

    private function names(array $tools): array
    {
        $ini = ExpMcpTestSupport::ini(['ToolProfile_a' => ['Description' => 'A', 'Tools' => $tools]]);

        return expMcpToolTable::profileToolNames($ini);
    }

    public function testNativeToolNameIsIncluded(): void
    {
        $this->assertContains('exp_system_info', $this->names(['exp_system_info']));
    }

    public function testGeneratedServiceToolNamedByAProfileIsIncluded(): void
    {
        $this->assertContains('exp_svc_node_get', $this->names(['exp_system_info', 'exp_svc_node_get']));
    }

    public function testUnknownToolNameIsNotIncluded(): void
    {
        $this->assertNotContains('exp_does_not_exist', $this->names(['exp_system_info', 'exp_does_not_exist']));
    }

    public function testResultIsUniqueAndSorted(): void
    {
        $result = $this->names(['exp_svc_b_get', 'exp_svc_a_get', 'exp_svc_b_get']);
        $this->assertSame(array_values(array_unique($result)), $result);
        $sorted = $result;
        sort($sorted);
        $this->assertSame($sorted, $result);
        $this->assertSame(1, count(array_keys($result, 'exp_svc_b_get', true)));
        $this->assertLessThan(array_search('exp_svc_b_get', $result, true), array_search('exp_svc_a_get', $result, true));
    }
}
