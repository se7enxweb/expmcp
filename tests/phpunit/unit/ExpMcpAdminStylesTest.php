<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The look of Setup > MCP takes the administration's shared components: the
 * badges are .a4-badge of components.css (which every admin design loads
 * before expmcp.css), and the colours are its --a4-* tokens, so the pages
 * follow the dark look. Reads the files only.
 *
 *  ST-01 - the templates use .a4-badge, no badge of their own
 *  ST-02 - expmcp.css draws no badge of its own
 *  ST-03 - every colour in expmcp.css is a token: a hex value or rgba() only as
 *          the fallback of a var(--a4-*), or in a shadow
 */
final class ExpMcpAdminStylesTest extends TestCase
{
    private static function design(): string
    {
        return dirname(__DIR__, 3) . '/design/admin';
    }

    /** ST-01 */
    public function testTheTemplatesUseTheSharedBadge(): void
    {
        $templates = glob(self::design() . '/templates/mcp/*.tpl') ?: [];
        self::assertNotEmpty($templates);
        $badges = 0;
        foreach ($templates as $file) {
            $source = (string)file_get_contents($file);
            self::assertDoesNotMatchRegularExpression('/\bexp-mcp-badge\b(?!s)/', $source, basename($file));
            $badges += preg_match_all('/class="a4-badge(?: is-(?:ok|warn|bad|info))?"/', $source);
        }
        self::assertGreaterThan(0, $badges);
    }

    /** ST-02 */
    public function testTheStylesheetDrawsNoBadgeOfItsOwn(): void
    {
        $css = (string)file_get_contents(self::design() . '/stylesheets/expmcp.css');
        self::assertDoesNotMatchRegularExpression('/\.exp-mcp-badge\b(?!s)/', $css);
        self::assertDoesNotMatchRegularExpression('/\.a4-badge\s*[{.,]/', $css, 'components.css draws the badge');
    }

    /** ST-03 */
    public function testEveryColourIsAToken(): void
    {
        $css = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents(self::design() . '/stylesheets/expmcp.css'));
        // the fallbacks of the tokens and the shadows may name a colour
        $css = (string)preg_replace('/var\(--a4-[a-z0-9-]+,[^()]*(?:\([^()]*\))?[^()]*\)/', 'var()', $css);
        $css = (string)preg_replace('/box-shadow:[^;}]*/', '', $css);
        self::assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b|rgba?\(/i', $css);
    }
}
