<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';
require_once dirname(__DIR__, 3) . '/classes/admin/expmcpadmin.php';

/**
 * The web endpoint in the status (expMcpAdmin::transportInfo(), read by the
 * dashboard and ext:expmcp:status): on or off, its hosts, and the address
 * /<siteaccess>/mcp/endpoint of the siteaccess the status runs for.
 */
final class ExpMcpEndpointStatusTest extends TestCase
{
    protected function setUp(): void
    {
        eZINI::reset();
        eZSiteAccess::$current = ['name' => 'exponential'];
    }

    protected function tearDown(): void
    {
        eZINI::reset();
        eZSiteAccess::$current = null;
    }

    public function testEndpointOffByDefault(): void
    {
        eZINI::$fixtures['expmcp.ini'] = ['values' => ['Compatibility' => ['LegacySettings' => 'disabled'], 'HttpEndpoint' => ['Enabled' => 'false', 'AllowedHosts' => []]]];

        $endpoint = expMcpAdmin::transportInfo()['endpoint'];

        self::assertFalse($endpoint['enabled']);
        self::assertSame([], $endpoint['allowed_hosts']);
        self::assertSame('/exponential/mcp/endpoint', $endpoint['address']);
    }

    public function testEndpointOnWithHosts(): void
    {
        eZINI::$fixtures['expmcp.ini'] = ['values' => ['Compatibility' => ['LegacySettings' => 'disabled'], 'HttpEndpoint' => [
            'Enabled' => 'true', 'AllowedHosts' => ['example.org', ' ', 'www.example.org'],
        ]]];

        $endpoint = expMcpAdmin::transportInfo()['endpoint'];

        self::assertTrue($endpoint['enabled']);
        self::assertSame(['example.org', 'www.example.org'], $endpoint['allowed_hosts']);
        self::assertSame('/exponential/mcp/endpoint', $endpoint['address']);
    }

    public function testDashboardAndCliShowTheEndpoint(): void
    {
        $root = dirname(__DIR__, 3);
        $tpl = (string)file_get_contents($root . '/design/admin/templates/mcp/dashboard.tpl');
        self::assertStringContainsString('$transport.endpoint.address', $tpl);
        self::assertMatchesRegularExpression('/\$transport\.endpoint\.enabled.*a4-badge/s', $tpl);
        $cli = (string)file_get_contents($root . '/bin/php/status.php');
        self::assertStringContainsString("\$t['endpoint']['address']", $cli);
        self::assertStringContainsString("\$t['endpoint']['allowed_hosts']", $cli);
    }
}
