<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The self-test figure of the dashboard (mcp/dashboard) before any self-test
 * has run: $selftest is null, and the template engine evaluates an elseif
 * that reads $selftest.passed even after {if $selftest|not} matched, which
 * logs a template error. The conditions are nested, so nothing reads an
 * attribute of a null. It fails on 5.0.2.
 */
final class ExpMcpDashboardTemplateTest extends TestCase
{
    public function testTheSelfTestFigureReadsPassedOnlyInsideASelfTest(): void
    {
        $tpl = (string)file_get_contents(dirname(__DIR__, 3) . '/design/admin/templates/mcp/dashboard.tpl');
        self::assertStringNotContainsString('{elseif $selftest.passed}', $tpl);
        $lines = array_values(array_filter(explode("\n", $tpl), static fn(string $l): bool => str_contains($l, 'exp-mcp-figure') && str_contains($l, "{'Last self-test'|i18n(")));
        self::assertCount(1, $lines);
        self::assertSame(2, substr_count($lines[0], '{if $selftest}{if $selftest.passed}'), 'the class and the text');
    }
}
