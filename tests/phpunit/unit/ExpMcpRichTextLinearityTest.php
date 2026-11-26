<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/classes/richtext/expmcpmarkdowntohtml.php';
require_once dirname(__DIR__, 3) . '/classes/richtext/expmcphtmlsanitizer.php';

/**
 * Inputs that were quadratic before: a long paragraph of short lines in
 * Markdown (the hard-break check ran over the whole buffer on every line)
 * and many unclosed openers of elements the sanitizer drops with their
 * content (a lazy regex rescanned to the end for each of them). Both must
 * stay far below the time a quadratic run takes at this size.
 */
final class ExpMcpRichTextLinearityTest extends TestCase
{
    public function testLongParagraphOfShortLinesIsFast(): void
    {
        $markdown = str_repeat("x y\n", 40000);
        $start = microtime(true);
        $html = expMcpMarkdownToHtml::convert($markdown);
        self::assertLessThan(2.0, microtime(true) - $start);
        self::assertStringContainsString('x y', $html);
    }

    public function testHardBreaksAndSoftBreaksStillWork(): void
    {
        self::assertSame("<p>a<br />\nb\nc</p>", expMcpMarkdownToHtml::convert("a  \nb \nc"));
    }

    public function testManyUnclosedDroppedOpenersAreFast(): void
    {
        $html = '<p>x</p>' . str_repeat('<option>', 50000);
        $start = microtime(true);
        expMcpHtmlSanitizer::sanitize($html);
        self::assertLessThan(2.0, microtime(true) - $start);
    }

    public function testClosedDroppedElementsLoseNoCountedText(): void
    {
        $result = expMcpHtmlSanitizer::sanitize('<p>keep</p><script>alert(1)</script><p>also</p><style>p{}</style>');
        self::assertSame([], $result['errors']);
        self::assertStringContainsString('keep', $result['html']);
        self::assertStringContainsString('also', $result['html']);
        self::assertStringNotContainsString('alert', $result['html']);
    }
}
