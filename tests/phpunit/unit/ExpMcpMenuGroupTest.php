<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The MCP link of the Setup menu (settings/menu.ini.append.php). A kernel
 * that draws the Setup menu in groups shows a link in no group under
 * "More"; the extension puts its link in the group "ai", by the key it
 * declares in Links[]. It fails on 5.1.0.
 */
final class ExpMcpMenuGroupTest extends TestCase
{
    public function testTheMcpLinkStandsInTheAiGroup(): void
    {
        $ini = (string)file_get_contents(dirname(__DIR__, 3) . '/settings/menu.ini.append.php');
        self::assertSame(1, preg_match('/^\[Leftmenu_setup\]\n(.*?)(?=^\[|^\*\/)/ms', $ini, $block), 'one block [Leftmenu_setup]');
        $lines = array_values(array_filter(array_map('trim', explode("\n", $block[1])), static fn(string $l): bool => $l !== '' && $l[0] !== '#'));
        self::assertContains('Links[mcp]=mcp/dashboard', $lines);
        self::assertContains('GroupLinks_ai[]=mcp', $lines);
        self::assertNotContains('GroupLinks_ai[]', $lines, 'appends to the group, never empties it');
    }
}
