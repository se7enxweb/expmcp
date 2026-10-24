/*
 * Copy buttons of Setup > MCP: a button with data-exp-mcp-copy copies the text of the element whose id it names.
 * The result is announced as a toast where the design has them (admin4's window.a4Toast); elsewhere the button
 * shows data-exp-mcp-copied for a moment. When the browser refuses the copy, the button shows
 * data-exp-mcp-copy-failed instead (and the toast says so) and the text is selected, so it can be copied with the
 * keyboard. Without javascript the buttons stay hidden.
 *
 * Loaded on every admin page through design.ini [JavaScriptSettings] BackendJavaScriptList[], as a file and not as
 * an inline <script>, so the pages work under a Content-Security-Policy without 'unsafe-inline'. The admin designs
 * load scripts in <head>, so the buttons are wired once the document is parsed; a page without such buttons is
 * left alone.
 */
(function () {
    // ok is false when nothing was copied; the button's own label comes back after the feedback.
    function feedback(button, ok) {
        var label = button.getAttribute('data-exp-mcp-label') || button.textContent;
        var text = button.getAttribute(ok ? 'data-exp-mcp-copied' : 'data-exp-mcp-copy-failed') || '';
        var toast = null;
        if (typeof window.a4Toast === 'function' && text) {
            try { toast = window.a4Toast(text, ok ? 'ok' : 'warn', button); } catch (e) { toast = null; }
        }
        clearTimeout(button.expMcpTimer);
        // a failure is also said on the button, next to the selected text
        if (toast && ok) { button.textContent = label; return; }
        button.textContent = text || label;
        button.expMcpTimer = setTimeout(function () { button.textContent = label; }, ok ? 1600 : 6000);
    }

    // The copy of a page without the clipboard API, or whose clipboard refused: true only when the browser says it copied.
    function copyFallback(text, button) {
        var area = document.createElement('textarea');
        var copied = false;
        area.value = text;
        area.setAttribute('readonly', '');
        area.className = 'a4-sr-only a4-mcp-copy-area';
        try {
            document.body.appendChild(area);
            area.select();
            copied = document.execCommand('copy') === true;
        } catch (e) {
            copied = false;
        }
        if (area.parentNode) { area.parentNode.removeChild(area); }
        button.focus();
        return copied;
    }

    // Nothing was copied: select the text, so Ctrl+C copies it.
    function selectSource(source) {
        try {
            var range = document.createRange();
            var selection = window.getSelection();
            range.selectNodeContents(source);
            selection.removeAllRanges();
            selection.addRange(range);
        } catch (e) {}
    }

    function copy(button, source) {
        var text = source.textContent;
        var fallback = function () {
            try {
                if (copyFallback(text, button)) {
                    feedback(button, true);
                } else {
                    selectSource(source);
                    feedback(button, false);
                }
            } catch (e) {}
        };
        var written = null;
        try {
            if (navigator.clipboard && window.isSecureContext) {
                written = navigator.clipboard.writeText(text);
            }
        } catch (e) {
            written = null;
        }
        if (written && typeof written.then === 'function') {
            written.then(function () { feedback(button, true); }, fallback);
        } else {
            fallback();
        }
    }

    function init() {
        var buttons = document.querySelectorAll('.a4-mcp-page [data-exp-mcp-copy]');
        Array.prototype.forEach.call(buttons, function (button) {
            button.setAttribute('data-exp-mcp-label', button.textContent);
            button.hidden = false;
            button.addEventListener('click', function () {
                var source = document.getElementById(button.getAttribute('data-exp-mcp-copy'));
                if (!source) { return; }
                try { copy(button, source); } catch (e) {}
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
