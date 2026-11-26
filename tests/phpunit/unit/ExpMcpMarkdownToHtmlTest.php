<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/classes/richtext/expmcpmarkdowntohtml.php';

/**
 * The Markdown subset of the rich text input, kernel-free: block structure,
 * inline markup, links, escapes, entities and raw HTML pass-through.
 */
final class ExpMcpMarkdownToHtmlTest extends TestCase
{
    private static function md(string $markdown): string
    {
        return expMcpMarkdownToHtml::convert($markdown);
    }

    public static function blockCases(): array
    {
        return [
            'atx heading'               => ["# One\n###### Six ###", "<h1>One</h1>\n<h6>Six</h6>"],
            'atx needs a space'         => ['#hashtag', '<p>#hashtag</p>'],
            'setext headings'           => ["Big\n===\n\nSmall\n---", "<h1>Big</h1>\n<h2>Small</h2>"],
            'paragraphs'                => ["one\ntwo\n\nthree", "<p>one\ntwo</p>\n<p>three</p>"],
            'hard break by spaces'      => ["a  \nb", "<p>a<br />\nb</p>"],
            'hard break by backslash'   => ["a\\\nb", "<p>a<br />\nb</p>"],
            'thematic breaks'           => ["a\n\n***\n\n- - -\n\n___", "<p>a</p>\n<hr />\n<hr />\n<hr />"],
            'fenced code keeps < & >'   => ["```php\nif (\$a < \$b && \$c) {}\n```", "<pre><code>if (\$a &lt; \$b &amp;&amp; \$c) {}</code></pre>"],
            'tilde fence, unclosed'     => ["~~~\nx\n  y", "<pre><code>x\n  y</code></pre>"],
            'fence strips its indent'   => ["  ```\n  a\n    b\n  ```", "<pre><code>a\n  b</code></pre>"],
            'indented code'             => ["    a <b>\n\n    c", "<pre><code>a &lt;b&gt;\n\nc</code></pre>"],
            'blockquote with lazy line' => ["> a\nb\n> > c", "<blockquote><p>a\nb</p>\n<blockquote><p>c</p></blockquote></blockquote>"],
            'tight nested list'         => ["- a\n- b\n  - c\n    1. d\n- e", "<ul><li>a</li><li>b\n<ul><li>c\n<ol><li>d</li></ol></li></ul></li><li>e</li></ul>"],
            'loose list'                => ["* a\n\n* b", "<ul><li><p>a</p></li><li><p>b</p></li></ul>"],
            'ordered start'             => ["3. a\n4. b", '<ol start="3"><li>a</li><li>b</li></ol>'],
            'other bullet ends list'    => ["- a\n+ b", "<ul><li>a</li></ul>\n<ul><li>b</li></ul>"],
            'list item with code'       => ["- a\n\n  ```\n  x\n  ```", "<ul><li><p>a</p>\n<pre><code>x</code></pre></li></ul>"],
            'only 1. interrupts a paragraph' => ["text\n2. no list", "<p>text\n2. no list</p>"],
            'table'                     => ["| A | B \\| c |\n|:--|--:|\n| 1 | **2** |\n| x |", '<table><thead><tr><th>A</th><th>B | c</th></tr></thead><tbody><tr><td>1</td><td><strong>2</strong></td></tr><tr><td>x</td><td></td></tr></tbody></table>'],
            'not a table without delimiter row' => ["a | b\nc | d", "<p>a | b\nc | d</p>"],
            'html block passes through' => ["<div class=\"x\">\n*not md*\n</div>\n\nafter", "<div class=\"x\">\n*not md*\n</div>\n<p>after</p>"],
            'script block kept for the sanitizer' => ["<script>\n\nalert(1)\n</script>", "<script>\n\nalert(1)\n</script>"],
            'empty input'               => ['', ''],
            'only blank lines'          => ["\n  \n", ''],
            'crlf'                      => ["# A\r\nb\r\n", "<h1>A</h1>\n<p>b</p>"],
        ];
    }

    #[DataProvider('blockCases')]
    public function testBlocks(string $markdown, string $html): void
    {
        self::assertSame($html, self::md($markdown));
    }

    public static function inlineCases(): array
    {
        return [
            'em and strong'       => ['*a* _b_ **c** __d__', '<em>a</em> <em>b</em> <strong>c</strong> <strong>d</strong>'],
            'triple'              => ['***x***', '<em><strong>x</strong></em>'],
            'nested'              => ['*a **b** c*', '<em>a <strong>b</strong> c</em>'],
            'intraword underscore' => ['snake_case_name', 'snake_case_name'],
            'intraword star'      => ['foo*bar*baz', 'foo<em>bar</em>baz'],
            'unmatched'           => ['a * b ** c', 'a * b ** c'],
            'code span'           => ['`a < b && c`', '<code>a &lt; b &amp;&amp; c</code>'],
            'code span backticks' => ['`` a ` b ``', '<code>a ` b</code>'],
            'no emphasis in code' => ['`*x*`', '<code>*x*</code>'],
            'escapes'             => ['\\*a\\* \\_b\\_ \\# \\[c\\]', '*a* _b_ # [c]'],
            'entities kept'       => ['&copy; &#169; &#xA9; & AT&T', '&copy; &#169; &#xA9; &amp; AT&amp;T'],
            'lone < escaped'      => ['a < b > c', 'a &lt; b &gt; c'],
            'inline html'         => ['a <span class="x">b</span> <br/>', 'a <span class="x">b</span> <br/>'],
            'umlauts and emoji'   => ['Grüße 😀 *ä*', 'Grüße 😀 <em>ä</em>'],
            'unicode punctuation flanking' => ['„*zitiert*“', '„<em>zitiert</em>“'],
        ];
    }

    #[DataProvider('inlineCases')]
    public function testInline(string $markdown, string $inner): void
    {
        self::assertSame('<p>' . $inner . '</p>', self::md($markdown));
    }

    public static function linkCases(): array
    {
        return [
            'inline with title'   => ['[a](https://e.org/?x=1&y=2 "T")', '<a href="https://e.org/?x=1&amp;y=2" title="T">a</a>'],
            'entity in url'       => ['[a](https://e.org/?x=1&amp;y=2)', '<a href="https://e.org/?x=1&amp;y=2">a</a>'],
            'angle destination'   => ['[a](<my page.html>)', '<a href="my%20page.html">a</a>'],
            'parens in url'       => ['[w](https://e.org/a_(b))', '<a href="https://e.org/a_(b)">w</a>'],
            'emphasis in text'    => ['[*a*](x)', '<a href="x"><em>a</em></a>'],
            'internal targets'    => ['[n](eznode://2) [o](ezobject://12) [p](/content/view/full/42)', '<a href="eznode://2">n</a> <a href="ezobject://12">o</a> <a href="/content/view/full/42">p</a>'],
            'autolink'            => ['<https://e.org/a?b=c>', '<a href="https://e.org/a?b=c">https://e.org/a?b=c</a>'],
            'email autolink'      => ['<me@example.org>', '<a href="mailto:me@example.org">me@example.org</a>'],
            'bare url'            => ['see https://e.org/x?y=1.', 'see <a href="https://e.org/x?y=1">https://e.org/x?y=1</a>.'],
            'bare www'            => ['www.e.org', '<a href="http://www.e.org">www.e.org</a>'],
            'no bare url in link' => ['[https://a.org](https://b.org)', '<a href="https://b.org">https://a.org</a>'],
            'image'               => ['![Alt *x*](https://e.org/i.png "T")', '<img src="https://e.org/i.png" alt="Alt x" title="T" />'],
            'image embed source'  => ['![](ezobject://12)', '<img src="ezobject://12" alt="" />'],
            'unmatched bracket'   => ['[a] (b)', '[a] (b)'],
            'javascript kept for the sanitizer' => ['[x](javascript:alert(1))', '<a href="javascript:alert(1)">x</a>'],
        ];
    }

    #[DataProvider('linkCases')]
    public function testLinks(string $markdown, string $inner): void
    {
        self::assertSame('<p>' . $inner . '</p>', self::md($markdown));
    }

    public function testReferenceLinks(): void
    {
        $markdown = "[full][Ref], [collapsed][], [shortcut] and [unknown][nope].\n\n[ref]: https://e.org/r \"Title\"\n[collapsed]: <https://e.org/c>\n[shortcut]: /s";
        self::assertSame(
            '<p><a href="https://e.org/r" title="Title">full</a>, <a href="https://e.org/c">collapsed</a>, '
            . '<a href="/s">shortcut</a> and [unknown][nope].</p>',
            self::md($markdown)
        );
    }

    public function testReferenceDefinitionInsideCodeIsCode(): void
    {
        self::assertSame("<pre><code>[x]: https://e.org</code></pre>", self::md("```\n[x]: https://e.org\n```"));
    }

    public function testTabsAreExpanded(): void
    {
        self::assertSame("<pre><code>code</code></pre>", self::md("\tcode"));
        self::assertSame("<ul><li>a\n<ul><li>b</li></ul></li></ul>", self::md("- a\n\t- b"));
    }

    public function testNestedImageLabelKeepsItsAltText(): void
    {
        self::assertSame('<p><img src="e" alt="a b d" /></p>', self::md('![a ![b](c) d](e)'));
    }

    public function testNestingDeeperThanTheLimitStaysTextAndIsReported(): void
    {
        $converter = new expMcpMarkdownToHtml();
        $html = $converter->render(str_repeat('> ', 40) . 'x');
        self::assertSame(expMcpMarkdownToHtml::MAX_NESTING, substr_count($html, '<blockquote>'));
        self::assertStringContainsString('&gt; &gt;', $html);
        self::assertCount(1, $converter->warnings());

        $converter = new expMcpMarkdownToHtml();
        $html = $converter->render(str_repeat('- ', 40) . 'x');
        self::assertSame(expMcpMarkdownToHtml::MAX_NESTING, substr_count($html, '<ul>'));
        self::assertCount(1, $converter->warnings());

        $converter = new expMcpMarkdownToHtml();
        self::assertSame('<p>x</p>', $converter->render('x'));
        self::assertSame([], $converter->warnings());
    }

    public static function pathologicalInputs(): array
    {
        return [
            'unmatched brackets' => [str_repeat('[', 20000)],
            'unmatched images'   => [str_repeat('![', 10000)],
            'emphasis runs'      => [str_repeat('*a_', 10000)],
            'long star runs'     => [str_repeat('*', 10000) . 'a' . str_repeat('*', 10000)],
            'many links'         => [str_repeat('[a](b) ', 10000)],
            'many lt'            => [str_repeat('<a', 10000)],
            'backtick runs'      => [str_repeat('` `` ', 5000)],
            'deep quotes'        => [str_repeat('> ', 20000) . 'x'],
            'deep list'          => [str_repeat('- ', 20000) . 'x'],
            'deep labels'        => [str_repeat('![', 3000) . 'x' . str_repeat('](y)', 3000)],
        ];
    }

    #[DataProvider('pathologicalInputs')]
    public function testPathologicalInputStaysFast(string $markdown): void
    {
        $start = microtime(true);
        $html  = self::md($markdown);
        self::assertNotSame('', $html);
        self::assertLessThan(2.0, microtime(true) - $start, 'linear work expected');
    }

    public function testHeadingInsideListItem(): void
    {
        self::assertSame("<ul><li><h2>H</h2>\ntext</li></ul>", self::md("- ## H\n  text"));
    }
}
