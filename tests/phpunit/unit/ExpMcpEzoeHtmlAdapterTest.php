<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/classes/expmcprichtextconverter.php';

/**
 * The step between the sanitizer and the Online Editor parser, kernel-free:
 * which HTML becomes which input the parser understands, what an ezxmltext
 * attribute cannot hold (reported), the astral-plane protection, and the
 * parts of expMcpRichTextConverter that run before the kernel is needed.
 */
final class ExpMcpEzoeHtmlAdapterTest extends TestCase
{
    private const ALL_TAGS = ['quote', 'strike', 'sub', 'sup', 'underline'];

    private static function adapt(string $xhtml, array $tags = self::ALL_TAGS): array
    {
        return expMcpEzoeHtmlAdapter::adapt($xhtml, $tags);
    }

    private static function warningsMatching(array $result, string $needle): array
    {
        return array_values(array_filter($result['warnings'], static fn (string $w): bool => str_contains($w, $needle)));
    }

    public function testCustomTagsWhenEnabled(): void
    {
        $result = self::adapt('<blockquote><p>q</p></blockquote><p><s>s</s><u>u</u><sub>b</sub><sup>p</sup></p>');
        self::assertSame('<div type="custom" class="quote"><p>q</p></div><p><span type="custom" class="strike">s</span><u>u</u><sub>b</sub><sup>p</sup></p>', $result['html']);
        self::assertSame([], $result['warnings']);
    }

    public function testCustomTagsWhenNotEnabledKeepTheTextAndReport(): void
    {
        $result = self::adapt('<blockquote><p>q</p></blockquote><p><s>s</s><u>u</u><sub>b</sub><sup>p</sup></p>', []);
        self::assertSame('<p>q</p><p>subp</p>', $result['html']);
        foreach (['"quote"', '"strike"', '"underline"', '"sub"', '"sup"'] as $tag) {
            self::assertCount(1, self::warningsMatching($result, $tag), $tag);
        }
    }

    public function testInlineCodeKeepsTheText(): void
    {
        $result = self::adapt('<p>a <code>x &lt; y</code> b <code>z</code></p>');
        self::assertSame('<p>a x &lt; y b z</p>', $result['html']);
        self::assertCount(1, self::warningsMatching($result, '2 inline code span(s)'));
    }

    public function testPreformattedBecomesTextWithLineBreaks(): void
    {
        $result = self::adapt("<pre><code>\nif (a &lt; b &amp;&amp; c) {\n  x();\n}\n</code></pre>");
        self::assertSame('<pre>if (a &lt; b &amp;&amp; c) {<br/>  x();<br/>}</pre>', $result['html']);
        self::assertSame([], $result['warnings']);
    }

    public function testMarkupInsidePreIsFlattenedAndReported(): void
    {
        $result = self::adapt('<pre>a <strong>b</strong><br/>c</pre>');
        self::assertSame('<pre>a b<br/>c</pre>', $result['html']);
        self::assertCount(1, self::warningsMatching($result, 'flattened'));
    }

    public function testHorizontalRuleIsRemovedAndReported(): void
    {
        $result = self::adapt('<p>a</p><hr/><p>b</p>');
        self::assertSame('<p>a</p><p>b</p>', $result['html']);
        self::assertCount(1, self::warningsMatching($result, 'horizontal rule'));
    }

    public function testImagesOfContentObjectsBecomeEmbeds(): void
    {
        $result = self::adapt('<p><img src="ezobject://12" alt="x"/><img src="eznode://3/" alt="y"/></p>');
        self::assertSame('<p><img id="eZObject_12" view="embed"/><img id="eZNode_3" view="embed"/></p>', $result['html']);
        self::assertSame([], $result['warnings']);
    }

    public function testEmbedWithoutANumericIdIsAnError(): void
    {
        foreach (['eznode://about/team', 'ezobject://abc', 'EZNODE://'] as $src) {
            $result = self::adapt('<p>a<img src="' . $src . '"/></p>');
            self::assertSame('', $result['html'], $src);
            self::assertStringContainsString('Invalid image source', $result['errors'][0], $src);
        }
        $result = self::adapt('<p><img src="EZOBJECT://12"/></p>');
        self::assertSame('<p><img id="eZObject_12" view="embed"/></p>', $result['html']);
    }

    public static function internalLinks(): array
    {
        return [
            ['EZOBJECT://5', 'ezobject://5'],
            ['ezobject://007#top', 'ezobject://7#top'],
            ['EzNode://12/#x', 'eznode://12#x'],
            ['eznode://about/team', 'eznode://about/team'],
            ['eznode://über/straße', 'eznode://über/straße'],
            ['ezobject://abc', null],
            ['ezobject://0', null],
            ['ezobject://', null],
            ['eznode://', null],
            ['eznode:///', null],
            ['eznode://a b', null],
            ['eznode://x?y=1', null],
        ];
    }

    #[PHPUnit\Framework\Attributes\DataProvider('internalLinks')]
    public function testInternalLinkNormalization(string $href, ?string $expected): void
    {
        self::assertSame($expected, expMcpEzoeHtmlAdapter::internalLink($href));
    }

    public function testInvalidInternalLinksAreErrorsSoTheyNeverBecomeExternalUrls(): void
    {
        $result = self::adapt('<p><a href="ezobject://abc">x</a></p>');
        self::assertSame('', $result['html']);
        self::assertStringContainsString('Invalid internal link "ezobject://abc"', $result['errors'][0]);

        $result = self::adapt('<p><a href="EZOBJECT://5#top">x</a><a href="EzNode://2">y</a></p>');
        self::assertSame([], $result['errors']);
        self::assertSame('<p><a href="ezobject://5#top">x</a><a href="eznode://2">y</a></p>', $result['html']);
    }

    public function testExternalImagesBecomeLinks(): void
    {
        $result = self::adapt('<p><img src="https://e.org/i.png?a=1&amp;b=2" alt="Logo" title="T"/> <img src="/x.png"/></p>');
        self::assertSame('<p><a href="https://e.org/i.png?a=1&amp;b=2" title="T">Logo</a> <a href="/x.png">/x.png</a></p>', $result['html']);
        self::assertCount(1, self::warningsMatching($result, '2 image(s) turned into a link'));
    }

    public function testImageInsideALinkBecomesItsAltText(): void
    {
        $result = self::adapt('<p><a href="https://e.org"><img src="https://e.org/i.png" alt="Logo"/></a></p>');
        self::assertSame('<p><a href="https://e.org">Logo</a></p>', $result['html']);
        self::assertCount(1, self::warningsMatching($result, 'alt text'));
    }

    public function testLinks(): void
    {
        $result = self::adapt('<p><a href="/content/view/full/42">n</a><a href="/content/view/full/7/#top">m</a>'
                            . '<a href="/content/view/full/42/x">alias</a><a href="ezobject://1" target="_blank">o</a>'
                            . '<a href="https://e.org" target="evil">e</a><a name="here"></a></p>');
        self::assertSame('<p><a href="eznode://42">n</a><a href="eznode://7#top">m</a><a href="/content/view/full/42/x">alias</a>'
                       . '<a href="ezobject://1" target="_blank">o</a><a href="https://e.org">e</a><a name="here"/></p>', $result['html']);
        self::assertCount(1, self::warningsMatching($result, 'link target'));
    }

    public function testOrderedListStartIsReported(): void
    {
        $result = self::adapt('<ol start="3"><li>a</li></ol><ol start="1"><li>b</li></ol>');
        self::assertSame('<ol><li>a</li></ol><ol><li>b</li></ol>', $result['html']);
        self::assertCount(1, self::warningsMatching($result, '1 ordered list'));
    }

    public function testCaptionMovesBeforeTheTable(): void
    {
        $result = self::adapt('<table><caption>Cap</caption><tr><td>1</td></tr></table>');
        self::assertSame('<p>Cap</p><table><tr><td>1</td></tr></table>', $result['html']);
        self::assertCount(1, self::warningsMatching($result, 'caption'));
    }

    public function testHeadingsInsideListsTablesAndQuotesBecomeBoldParagraphs(): void
    {
        $result = self::adapt('<h2>Top</h2><ul><li><h3>In list</h3></li></ul><table><tr><td><h4>In cell</h4></td></tr></table>'
                            . '<blockquote><h1>In quote</h1></blockquote>');
        self::assertSame('<h2>Top</h2><ul><li><p><strong>In list</strong></p></li></ul><table><tr><td><p><strong>In cell</strong></p></td></tr></table>'
                       . '<div type="custom" class="quote"><p><strong>In quote</strong></p></div>', $result['html']);
        self::assertCount(1, self::warningsMatching($result, '3 heading(s)'));
    }

    public function testNewlinesInTextBecomeSpaces(): void
    {
        $result = self::adapt("<p>one\ntwo\r\nthree</p>");
        // XML reads \r\n as one newline
        self::assertSame('<p>one two three</p>', $result['html']);
    }

    public function testUtf8TextIsKeptLiterally(): void
    {
        $result = self::adapt("<p>Grüße 😀 Ω \u{00A0}</p>");
        self::assertSame("<p>Grüße 😀 Ω \u{00A0}</p>", $result['html']);
    }

    public function testEmptyInput(): void
    {
        self::assertSame(['html' => '', 'warnings' => [], 'errors' => []], self::adapt(''));
    }

    public function testAstralCharactersRoundTrip(): void
    {
        $text = "a 😀 b 👍🏽 c 😀 \u{E000}";
        [$protected, $map] = expMcpEzoeHtmlAdapter::protectAstral($text);
        self::assertSame(0, preg_match('/[\x{10000}-\x{10FFFF}]/u', $protected));
        self::assertCount(3, $map, 'the skin tone modifier is a character of its own');
        self::assertNotContains("\u{E000}", array_keys($map), 'a private-use character in the text is not reused');
        self::assertSame($text, expMcpEzoeHtmlAdapter::restoreAstral($protected, $map));
        self::assertSame(['abc', []], expMcpEzoeHtmlAdapter::protectAstral('abc'));
    }

    public function testAstralProtectionUsesTheLastPrivateUseCharacter(): void
    {
        // every private-use character but U+F8FF is taken
        $taken = '';
        for ($code = 0xE000; $code < 0xF8FF; $code++) {
            $taken .= mb_chr($code, 'UTF-8');
        }
        [$protected, $map] = expMcpEzoeHtmlAdapter::protectAstral($taken . '😀');
        self::assertSame(["\u{F8FF}" => '😀'], $map);
        self::assertSame($taken . "\u{F8FF}", $protected);

        // none left: the character stays (the converter refuses it then)
        [$protected, $map] = expMcpEzoeHtmlAdapter::protectAstral($taken . "\u{F8FF}" . '😀');
        self::assertSame([], $map);
        self::assertStringEndsWith('😀', $protected);
    }

    public function testConverterRefusesTextAboveTheSizeLimit(): void
    {
        // the limit is read through eZINI::instance(); the stub caches that
        // instance, and other tests set their expmcp.ini fixtures later
        $instances = new ReflectionProperty('eZINI', 'instances');
        $before    = $instances->getValue();
        try {
            $limit  = expMcpRichTextConverter::maxInputBytes();
            $result = expMcpRichTextConverter::convert(str_repeat('a', $limit + 1), 'markdown', 'ezxmltext');
        } finally {
            $instances->setValue(null, $before);
        }
        self::assertSame(expMcpRichTextConverter::DEFAULT_MAX_INPUT_BYTES, $limit);
        self::assertNull($result['xml']);
        self::assertStringContainsString('at most ' . $limit, $result['errors'][0]);
    }

    public function testConverterSupportsOnlyEzxmltext(): void
    {
        self::assertTrue(expMcpRichTextConverter::supportsDatatype('ezxmltext'));
        self::assertFalse(expMcpRichTextConverter::supportsDatatype('ezrichtext'));
        self::assertFalse(expMcpRichTextConverter::supportsDatatype('ezstring'));
    }

    public function testConverterRefusesBeforeParsing(): void
    {
        $result = expMcpRichTextConverter::convert('<p>x</p>', 'html', 'eztext');
        self::assertNull($result['xml']);
        self::assertStringContainsString('only available for ezxmltext', $result['errors'][0]);

        $result = expMcpRichTextConverter::convert('x', 'rst', 'ezxmltext');
        self::assertNull($result['xml']);
        self::assertStringContainsString('Unknown rich text format "rst"', $result['errors'][0]);

        $result = expMcpRichTextConverter::convert("\xC3(", 'markdown', 'ezxmltext');
        self::assertNull($result['xml']);
        self::assertSame(['The text is not valid UTF-8.'], $result['errors']);
        self::assertSame([], $result['warnings']);
    }

    public function testTextComparison(): void
    {
        $xml = '<?xml version="1.0" encoding="utf-8"?><section><paragraph>Grüße  &amp;   mehr</paragraph></section>';
        self::assertNull(expMcpRichTextConverter::compareText("<p>Grüße\n&amp; mehr</p>", $xml));
        self::assertStringContainsString('"undmehr"', (string) expMcpRichTextConverter::compareText('<p>Grüße &amp; mehr und mehr</p>', $xml));
        self::assertSame('the result has text the input did not have', expMcpRichTextConverter::compareText('<p>Grüße &amp;</p>', $xml));
    }
}
