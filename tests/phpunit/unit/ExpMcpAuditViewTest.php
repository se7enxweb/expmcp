<?php
/**
 * The admin view mcp/audit: filter parsing, the module definition and the
 * template. Reads the files only.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ExpMcpAuditViewTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    public function testKnownFiltersAreKept(): void
    {
        $f = expMcpAuditStore::filtersFromParams([
            'phase' => 'auth_failed', 'user' => '14', 'tool' => 'exp_content_write',
            'transport' => 'http', 'since' => '2026-11-01', 'until' => '2026-11-02', 'offset' => '50',
        ]);
        self::assertSame('auth_failed', $f['phase']);
        self::assertSame(14, $f['user_id']);
        self::assertSame('exp_content_write', $f['tool']);
        self::assertSame('http', $f['transport']);
        self::assertSame(gmmktime(0, 0, 0, 11, 1, 2026), $f['since']);
        self::assertSame(gmmktime(23, 59, 59, 11, 2, 2026), $f['until']);
        self::assertSame(50, $f['offset']);
        self::assertFalse($f['unfinished']);
    }

    public function testUnknownPhaseIsDropped(): void
    {
        $f = expMcpAuditStore::filtersFromParams(['phase' => 'deleted']);
        self::assertArrayNotHasKey('phase', $f);
    }

    public function testNonNumericValuesAreDropped(): void
    {
        $f = expMcpAuditStore::filtersFromParams(['offset' => 'abc', 'user' => '1 OR 1=1', 'transport' => 'http\'x', 'tool' => 'a b', 'since' => 'yesterday']);
        self::assertSame(0, $f['offset']);
        self::assertArrayNotHasKey('user_id', $f);
        self::assertArrayNotHasKey('transport', $f);
        self::assertArrayNotHasKey('tool', $f);
        self::assertArrayNotHasKey('since', $f);
    }

    public function testUnfinishedFlag(): void
    {
        self::assertTrue(expMcpAuditStore::filtersFromParams(['unfinished' => '1'])['unfinished']);
    }

    public function testTheModuleDefinesTheViewAndThePolicy(): void
    {
        $Module = $ViewList = $FunctionList = null;
        include self::root() . '/modules/mcp/module.php';
        self::assertSame(['audit'], $ViewList['audit']['functions']);
        self::assertSame('audit.php', $ViewList['audit']['script']);
        self::assertArrayHasKey('audit', $FunctionList);
        self::assertFileExists(self::root() . '/modules/mcp/audit.php');
    }

    public function testTheTemplateWashesClientInputAndHasNoInlineCode(): void
    {
        $file = self::root() . '/design/admin/templates/mcp/audit.tpl';
        self::assertFileExists($file);
        $tpl = (string)file_get_contents($file);
        self::assertDoesNotMatchRegularExpression('/style=|<script|<style/i', $tpl);
        foreach (['arguments', 'outcome'] as $field) {
            self::assertMatchesRegularExpression('/\$row\.' . $field . '\|wash/', $tpl);
            self::assertSame(0, preg_match_all('/\$row\.' . $field . '(?!\|wash)/', $tpl), $field . ' unwashed');
        }
    }

    public function testTheTabAndTheMenuCheckThePolicy(): void
    {
        $header = (string)file_get_contents(self::root() . '/design/admin/templates/mcp/parts/header.tpl');
        self::assertStringContainsString("'function', 'audit'", $header);
        $menu = (string)file_get_contents(self::root() . '/settings/menu.ini.append.php');
        self::assertStringContainsString('PolicyList_mcp_audit[]=mcp/audit', $menu);
    }
}
