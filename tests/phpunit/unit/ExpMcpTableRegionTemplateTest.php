<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The wide tables of Setup > MCP scroll inside their wrapper
 * (exp-mcp-table-wrap) on a narrow window. A keyboard user can only scroll a
 * wrapper that takes the focus, and a screen reader announces it by its
 * name, so every wrapper is a region (role="region", tabindex="0") labelled
 * by the heading of its table, and that heading's id is in the same
 * template. It fails on 5.1.0.
 */
final class ExpMcpTableRegionTemplateTest extends TestCase
{
    public function testEveryScrollingTableIsANamedRegionAKeyboardCanReach(): void
    {
        $wraps = 0;
        foreach (glob(dirname(__DIR__, 3) . '/design/admin/templates/mcp/*.tpl') ?: [] as $file) {
            $tpl  = (string)file_get_contents($file);
            $name = basename($file);
            preg_match_all('/<div class="exp-mcp-table-wrap[^"]*"[^>]*>/', $tpl, $matches);
            foreach ($matches[0] as $div) {
                ++$wraps;
                self::assertStringContainsString(' role="region"', $div, $name . ': ' . $div);
                self::assertStringContainsString(' tabindex="0"', $div, $name . ': ' . $div);
                self::assertSame(1, preg_match('/ aria-labelledby="([^"]+)"/', $div, $label), $name . ': ' . $div);
                self::assertStringContainsString(' id="' . $label[1] . '"', $tpl, $name . ': no element has the id ' . $label[1]);
            }
        }
        self::assertSame(13, $wraps, 'tools 3, dataset 6, dashboard 1, settings 1, audit 1, tokens 1');
    }
}
