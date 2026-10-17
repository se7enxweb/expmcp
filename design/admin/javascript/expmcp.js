/*
 * Copy buttons of Setup > MCP: a button with data-exp-mcp-copy copies the text of the element whose id it names.
 * The result is announced as a toast where the design has them (admin4's window.a4Toast); elsewhere the button
 * shows data-exp-mcp-copied for a moment. Without javascript the buttons stay hidden.
 *
 * Loaded on every admin page through design.ini [JavaScriptSettings] BackendJavaScriptList[], as a file and not as
 * an inline <script>, so the pages work under a Content-Security-Policy without 'unsafe-inline'. The admin designs
 * load scripts in <head>, so the buttons are wired once the document is parsed; a page without such buttons is
 * left alone.
 */
(function () {
    function feedback(button) {
        var copied = button.getAttribute('data-exp-mcp-copied') || '';
        if (typeof window.a4Toast === 'function' && copied) {
            window.a4Toast(copied, 'ok', button);
            return;
        }
        var label = button.textContent;
        button.textContent = copied || label;
        setTimeout(function () { button.textContent = label; }, 1600);
    }

    function copyFallback(text, button) {
        var area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.className = 'a4-sr-only';
        document.body.appendChild(area);
        area.select();
        try { document.execCommand('copy'); feedback(button); } catch (e) {}
        document.body.removeChild(area);
    }

    function init() {
        var buttons = document.querySelectorAll('.a4-mcp-page [data-exp-mcp-copy]');
        Array.prototype.forEach.call(buttons, function (button) {
            button.hidden = false;
            button.addEventListener('click', function () {
                var source = document.getElementById(button.getAttribute('data-exp-mcp-copy'));
                if (!source) { return; }
                var text = source.textContent;
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(text).then(function () { feedback(button); }, function () { copyFallback(text, button); });
                } else {
                    copyFallback(text, button);
                }
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
