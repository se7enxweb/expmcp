<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The copy buttons of Setup > MCP (design/admin/javascript/expmcp.js). When
 * the browser refuses navigator.clipboard.writeText() (permission denied, a
 * policy, an unfocused document), the promise rejects. The rejection used
 * to be swallowed, so the click did nothing; it now takes the same
 * textarea and execCommand('copy') path as a page without the clipboard API.
 * That path confirms a copy only when execCommand('copy') returns true;
 * otherwise the button says the copy failed and the text is selected, and
 * nothing it does can throw out of the click. It fails on 5.1.0.
 */
final class ExpMcpCopyButtonScriptTest extends TestCase
{
    private function script(): string
    {
        return (string)file_get_contents(dirname(__DIR__, 3) . '/design/admin/javascript/expmcp.js');
    }

    public function testARefusedClipboardFallsBackToTheTextareaCopy(): void
    {
        $js = $this->script();
        self::assertSame(1, preg_match('/= navigator\.clipboard\.writeText\(text\);/', $js), 'the clipboard API is tried first');
        self::assertSame(1, preg_match('/written\.then\(function \(\) \{ feedback\(button, true\); \}, (\w+)\);/', $js, $m), 'writeText() has a rejection handler');
        self::assertSame(1, preg_match('/var ' . $m[1] . ' = function \(\) \{(.*?)\n        \};/s', $js, $body), 'the handler is a function of the script');
        self::assertStringContainsString('copyFallback(', $body[1]);
        self::assertSame(1, substr_count($js, "document.execCommand('copy')"), 'one copy path for both cases');
    }

    public function testOnlyACopyTheBrowserConfirmsSaysCopied(): void
    {
        $js = $this->script();
        self::assertStringContainsString("copied = document.execCommand('copy') === true;", $js, 'the result of execCommand() decides');
        self::assertDoesNotMatchRegularExpression("/execCommand\\('copy'\\);\\s*(done|feedback)\\(/", $js, 'no confirmation regardless of the result');
        self::assertSame(1, preg_match('/if \(copyFallback\(text, button\)\) \{\s*feedback\(button, true\);\s*\} else \{(.*?)\}/s', $js, $m), 'success and failure are told apart');
        self::assertStringContainsString('selectSource(source);', $m[1], 'the text is selected for the keyboard');
        self::assertStringContainsString('feedback(button, false);', $m[1], 'the failure is shown');
        self::assertStringContainsString("'data-exp-mcp-copy-failed'", $js);
    }

    public function testNoExceptionLeavesTheClick(): void
    {
        $js = $this->script();
        self::assertSame(1, preg_match("/try \\{[^}]*document\\.execCommand\\('copy'\\)[^}]*\\} catch \\(e\\) \\{/s", $js), 'execCommand() is guarded');
        self::assertSame(1, preg_match('/try \{\s*if \([^\n]*\) \{\s*written = navigator\.clipboard\.writeText\(text\);\s*\}\s*\} catch \(e\) \{/', $js), 'writeText() is guarded');
        self::assertSame(1, preg_match('/var fallback = function \(\) \{\s*try \{.*?\} catch \(e\) \{\}\s*\};/s', $js), 'the rejection handler is guarded');
        self::assertStringContainsString('try { copy(button, source); } catch (e) {}', $js, 'the click handler is guarded');
    }

    public function testTheButtonGetsItsOwnLabelBack(): void
    {
        $js = $this->script();
        self::assertStringContainsString("button.setAttribute('data-exp-mcp-label', button.textContent);", $js, 'the label is kept before the first click');
        self::assertStringContainsString('clearTimeout(button.expMcpTimer);', $js, 'a second click does not keep the feedback as label');
    }

    public function testEveryCopyButtonCarriesTheFailureText(): void
    {
        $dir = dirname(__DIR__, 3) . '/design/admin/templates/mcp';
        $buttons = 0;
        foreach (['console.tpl', 'dashboard.tpl'] as $file) {
            $tpl = (string)file_get_contents($dir . '/' . $file);
            preg_match_all('/<button[^>]*data-exp-mcp-copy="[^>]*>/', $tpl, $m);
            foreach ($m[0] as $button) {
                ++$buttons;
                self::assertStringContainsString("data-exp-mcp-copy-failed=\"{'Copy failed, press Ctrl+C'|i18n( 'extension/mcp' )|wash}\"", $button, $file);
            }
        }
        self::assertSame(3, $buttons);
    }
}
