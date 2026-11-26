/*
 * Copy buttons of Setup > MCP: a button with data-exp-mcp-copy copies the text
 * of the element whose id it names, and shows data-exp-mcp-copied for a moment.
 * When the browser refuses the copy, the button shows data-exp-mcp-copy-failed
 * instead and the text is selected, so it can be copied with the keyboard.
 * Without javascript the buttons stay hidden.
 *
 * Loaded with ezscript_require() from mcp/parts/footer.tpl, as a file and not
 * as an inline <script>, so the pages work under a Content-Security-Policy
 * without 'unsafe-inline'. The admin design loads scripts in <head>, so the
 * buttons are wired once the document is parsed.
 */
(function () {
    // The button's own label comes back after the feedback; ok is false when nothing was copied.
    function feedback(button, ok) {
        var label = button.getAttribute('data-exp-mcp-label');
        var text = button.getAttribute(ok ? 'data-exp-mcp-copied' : 'data-exp-mcp-copy-failed');
        clearTimeout(button.expMcpTimer);
        button.textContent = text || label;
        button.expMcpTimer = setTimeout(function () { button.textContent = label; }, ok ? 1600 : 6000);
    }

    // The copy of a page without the clipboard API, or whose clipboard refused: true only when the browser says it copied.
    function copyFallback(text, button) {
        var area = document.createElement('textarea');
        var copied = false;
        area.value = text;
        area.setAttribute('readonly', '');
        area.style.position = 'absolute';
        area.style.left = '-9999px';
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
        var buttons = document.querySelectorAll('.exp-mcp-page [data-exp-mcp-copy]');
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
