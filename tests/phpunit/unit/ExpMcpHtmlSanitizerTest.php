<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/classes/richtext/expmcphtmlsanitizer.php';

/**
 * The HTML sanitizer of the rich text input, kernel-free: what is removed
 * (and reported), what is renamed, dissolved or kept, and that UTF-8 text
 * survives the libxml round trip.
 */
final class ExpMcpHtmlSanitizerTest extends TestCase
{
    private static function clean(string $html): array
    {
        return expMcpHtmlSanitizer::sanitize($html);
    }

    private static function warningsMatching(array $result, string $needle): array
    {
        return array_values(array_filter($result['warnings'], static fn (string $w): bool => str_contains($w, $needle)));
    }

    public function testDangerousElementsGoWithTheirContentAndAreReported(): void
    {
        $result = self::clean('<p>a</p><script>alert(1)</script><style>p{}</style><iframe src="x">f</iframe>'
                            . '<object data="x"><param name="a"></object><embed src="x"><form><input name="q"><button>go</button></form>'
                            . '<svg><script>x</script></svg><noscript>n</noscript><p>b</p>');
        self::assertSame('<p>a</p><p>b</p>', $result['html']);
        $removed = self::warningsMatching($result, 'Removed element(s) with their content');
        self::assertCount(1, $removed);
        foreach (['<script>', '<style>', '<iframe>', '<object>', '<embed>', '<input>', '<button>', '<svg>', '<noscript>'] as $tag) {
            self::assertStringContainsString($tag, $removed[0]);
        }
    }

    public function testContentAfterAVoidElementLibxmlDoesNotKnowIsKeptAndCleaned(): void
    {
        // libxml nests what follows <embed> or <source> inside it
        $result = self::clean('<embed src="x"><p>b</p><p>c<source><script>z</script>d</p>');
        self::assertSame('<p>b</p><p>cd</p>', $result['html']);
        self::assertStringContainsString('<script> (1)', $result['warnings'][0]);
    }

    public function testEventHandlersAndOtherAttributesAreRemovedAndReported(): void
    {
        $result = self::clean('<p onclick="x()" onMouseOver="y()" class="c" style="color:red" id="i">t</p>');
        self::assertSame('<p>t</p>', $result['html']);
        self::assertCount(1, self::warningsMatching($result, 'Removed 2 event handler attribute(s)'));
        self::assertCount(1, self::warningsMatching($result, 'class, id, style'));
    }

    public static function unsafeUrls(): array
    {
        return [
            'javascript'           => ['javascript:alert(1)', 'javascript'],
            'upper case'           => ['JaVaScRiPt:alert(1)', 'javascript'],
            'entity encoded'       => ['&#106;avascript:alert(1)', 'javascript'],
            'newline inside'       => ["java\nscript:alert(1)", 'javascript'],
            'tab entity inside'    => ['java&#x09;script:alert(1)', 'javascript'],
            'leading space'        => ['  javascript:alert(1)', 'javascript'],
            'vbscript'             => ['vbscript:msgbox(1)', 'vbscript'],
            'data'                 => ['data:text/html;base64,PHNjcmlwdD4=', 'data'],
            'file'                 => ['file:///etc/passwd', 'file'],
        ];
    }

    #[DataProvider('unsafeUrls')]
    public function testUnsafeLinkUrlsAreRemovedTheTextStays(string $href, string $scheme): void
    {
        $result = self::clean('<p><a href="' . $href . '">text</a></p>');
        self::assertSame('<p>text</p>', $result['html']);
        self::assertCount(1, self::warningsMatching($result, 'scheme "' . $scheme . ':"'));
    }

    public function testUnsafeImagesAreRemoved(): void
    {
        $result = self::clean('<p>a<img src="data:image/png;base64,AAAA">b<img src="javascript:x">c<img alt="none">d</p>');
        self::assertSame('<p>abcd</p>', $result['html']);
        self::assertCount(1, self::warningsMatching($result, 'scheme "data:" in src'));
        self::assertCount(1, self::warningsMatching($result, 'without src'));
    }

    public static function safeUrls(): array
    {
        return [
            ['https://e.org/?a=1&amp;b=2', 'https://e.org/?a=1&amp;b=2'],
            ['http://e.org', 'http://e.org'],
            ['mailto:a@e.org', 'mailto:a@e.org'],
            ['tel:+49123', 'tel:+49123'],
            ['ftp://e.org/f', 'ftp://e.org/f'],
            ['ezobject://12', 'ezobject://12'],
            ['eznode://3', 'eznode://3'],
            ['eznode://about/team', 'eznode://about/team'],
            ['/content/view/full/42', '/content/view/full/42'],
            ['relative/page.html', 'relative/page.html'],
            ['#anchor', '#anchor'],
            ['//cdn.e.org/x', '//cdn.e.org/x'],
        ];
    }

    #[DataProvider('safeUrls')]
    public function testSafeUrlsStay(string $href, string $serialized): void
    {
        $result = self::clean('<p><a href="' . $href . '" title="T" target="_blank">x</a></p>');
        self::assertSame('<p><a href="' . $serialized . '" title="T" target="_blank">x</a></p>', $result['html']);
        self::assertSame([], $result['warnings']);
    }

    public function testRenames(): void
    {
        $result = self::clean('<p><b>b</b><i>i</i><strike>s</strike><del>d</del><tt>t</tt><kbd>k</kbd></p>');
        self::assertSame('<p><strong>b</strong><em>i</em><s>s</s><s>d</s><code>t</code><code>k</code></p>', $result['html']);
    }

    public function testInlineWrappersAreDissolvedSilentlyUnknownOnesReported(): void
    {
        $result = self::clean('<p><span style="x">a</span><font color="red">b</font><mark>c</mark><blink>d</blink><foo-bar>e</foo-bar></p>');
        self::assertSame('<p>abcde</p>', $result['html']);
        self::assertCount(1, self::warningsMatching($result, '<foo-bar> (1)'));
    }

    public function testBlockContainersBecomeParagraphs(): void
    {
        $result = self::clean('<div>loose <em>text</em><p>para</p>tail</div><section><div>deep</div></section>');
        self::assertSame('<p>loose <em>text</em></p><p>para</p><p>tail</p><p>deep</p>', $result['html']);
    }

    public function testDefinitionListsBecomeParagraphs(): void
    {
        $result = self::clean('<dl><dt>Term</dt><dd>Definition</dd></dl>');
        self::assertSame('<p><strong>Term</strong></p><p>Definition</p>', $result['html']);
    }

    public function testUnclosedAndMisnestedHtmlIsRepaired(): void
    {
        $result = self::clean('<p>one <b>bold <i>both</b> after<p>two<ul><li>a<li>b</ul><table><tr><td>c');
        self::assertSame('<p>one <strong>bold <em>both</em></strong> after</p><p>two</p><ul><li>a</li><li>b</li></ul>'
                       . '<table><tr><td>c</td></tr></table>', $result['html']);
    }

    public function testTableStructureAndCellSpansStay(): void
    {
        $result = self::clean('<table border="1"><caption>Cap</caption><thead><tr><th colspan="2" width="5">H</th></tr></thead>'
                            . '<tbody><tr><td rowspan="2">1</td><td>2</td></tr></tbody></table>');
        self::assertSame('<table><caption>Cap</caption><thead><tr><th colspan="2">H</th></tr></thead>'
                       . '<tbody><tr><td rowspan="2">1</td><td>2</td></tr></tbody></table>', $result['html']);
    }

    public function testUtf8TextSurvives(): void
    {
        $result = self::clean('<p>Grüße ÄÖÜß – „Zitat“ 😀 👍🏽 Ω &amp; &lt;tag&gt; &copy; a&nbsp;b</p>');
        self::assertSame("<p>Grüße ÄÖÜß – „Zitat“ 😀 👍🏽 Ω &amp; &lt;tag&gt; © a\u{00A0}b</p>", $result['html']);
        self::assertSame([], $result['warnings']);
    }

    public function testCodeWithSpecialCharactersStaysEscaped(): void
    {
        $result = self::clean('<pre><code>if (a &lt; b &amp;&amp; c &gt; d) {}</code></pre>');
        self::assertSame('<pre><code>if (a &lt; b &amp;&amp; c &gt; d) {}</code></pre>', $result['html']);
    }

    public function testCommentsAndHeadGo(): void
    {
        $result = self::clean('<html><head><title>T</title></head><body><!-- c --><p>x</p></body></html>');
        self::assertSame('<p>x</p>', $result['html']);
        self::assertCount(1, self::warningsMatching($result, '<title> (1)'));
    }

    public function testInvalidUtf8AndControlCharactersAreReported(): void
    {
        $result = self::clean("<p>a\x01b\xC3(c</p>");
        self::assertStringStartsWith('<p>ab', $result['html']);
        self::assertTrue(mb_check_encoding($result['html'], 'UTF-8'));
        self::assertCount(1, self::warningsMatching($result, 'not valid UTF-8'));
        self::assertCount(1, self::warningsMatching($result, '1 control character'));
    }

    public function testEmptyInput(): void
    {
        self::assertSame(['html' => '', 'warnings' => [], 'errors' => []], self::clean(''));
        self::assertSame(['html' => '', 'warnings' => [], 'errors' => []], self::clean("  \n "));
    }

    public function testLibxmlStoppingAtDepth256IsAnErrorNotAnEmptyResult(): void
    {
        $result = self::clean(str_repeat('<div>', 300) . 'deep text' . str_repeat('</div>', 300));
        self::assertSame('', $result['html']);
        self::assertCount(1, $result['errors']);
        self::assertStringContainsString('HTML parser stopped', $result['errors'][0]);
    }

    public function testNestingAboveTheLimitIsAnError(): void
    {
        $result = self::clean(str_repeat('<span>', 150) . 'x' . str_repeat('</span>', 150));
        self::assertSame('', $result['html']);
        self::assertStringContainsString('150 levels deep; at most 100', $result['errors'][0]);

        $result = self::clean(str_repeat('<span>', 90) . 'x' . str_repeat('</span>', 90));
        self::assertSame([], $result['errors']);
        self::assertSame('x', $result['html']);
    }

    public function testTextSwallowedByAnUnclosedElementIsAnError(): void
    {
        $result = self::clean('<p>kept</p><script>never closed <p>lost text</p>');
        self::assertSame('', $result['html']);
        self::assertStringContainsString('Text of the HTML was lost', $result['errors'][0]);

        $result = self::clean('<p>a</p><textarea>open<p>b</p>');
        self::assertNotSame([], $result['errors']);
    }

    public function testIntentionalRemovalsAreNoTextLoss(): void
    {
        $result = self::clean('<p title="a>b">t</p><script>x</script><select><option>a<option>b</select><!-- c -->'
                            . '<style>p{}</style><head><title>T</title></head><p>&copy 2020 AT&T &amp;</p><![CDATA[cd]]>');
        self::assertSame([], $result['errors']);
        self::assertSame('<p>t</p><p>&amp;copy 2020 AT&amp;T &amp;</p>', $result['html']);
    }

    public function testHtml5NamedReferencesAreDecoded(): void
    {
        $result = self::clean('<p>&check; &NotExists; a&Tab;b &unknownentity;</p><a href="javascript&colon;alert(1)">x</a>');
        self::assertSame("<p>✓ ∄ a\tb &amp;unknownentity;</p>x", $result['html']);
        self::assertCount(1, self::warningsMatching($result, 'scheme "javascript:"'));
        self::assertSame([], $result['errors']);
    }

    public function testInvalidCharacterReferencesAndNoncharactersAreReported(): void
    {
        $result = self::clean("<p>a&#0;b&#xD800;c&#x110000;d&#x80;e&#xFFFE;f\u{FDD0}g&#169h&#x1F600;</p>");
        self::assertSame('<p>abcdefg©h😀</p>', $result['html']);
        self::assertCount(1, self::warningsMatching($result, 'Removed 6 invalid character reference(s)'));
        self::assertSame([], $result['errors']);
    }

    public function testRubyTextIsKept(): void
    {
        $result = self::clean('<p><ruby>漢<rp>(</rp><rt>kan</rt><rp>)</rp></ruby></p>');
        self::assertSame('<p>漢(kan)</p>', $result['html']);
    }

    public function testNoExternalEntityIsLoaded(): void
    {
        $result = self::clean('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><p>&e;</p>');
        self::assertStringNotContainsString('root:', $result['html']);
    }
}
