/*
 * Copy buttons of Setup > MCP: a button with data-exp-mcp-copy copies the text
 * of the element whose id it names, and shows data-exp-mcp-copied for a moment.
 * Without javascript the buttons stay hidden.
 *
 * Loaded with ezscript_require() from mcp/parts/footer.tpl, as a file and not
 * as an inline <script>, so the pages work under a Content-Security-Policy
 * without 'unsafe-inline'. The admin design loads scripts in <head>, so the
 * buttons are wired once the document is parsed.
 */
(function () {
    function init() {
        var buttons = document.querySelectorAll('.exp-mcp-page [data-exp-mcp-copy]');
        Array.prototype.forEach.call(buttons, function (button) {
            button.hidden = false;
            button.addEventListener('click', function () {
                var source = document.getElementById(button.getAttribute('data-exp-mcp-copy'));
                if (!source) { return; }
                var text = source.textContent;
                var done = function () {
                    var label = button.textContent;
                    button.textContent = button.getAttribute('data-exp-mcp-copied') || label;
                    setTimeout(function () { button.textContent = label; }, 1600);
                };
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(text).then(done, function () {});
                } else {
                    var area = document.createElement('textarea');
                    area.value = text;
                    area.setAttribute('readonly', '');
                    area.style.position = 'absolute';
                    area.style.left = '-9999px';
                    document.body.appendChild(area);
                    area.select();
                    try { document.execCommand('copy'); done(); } catch (e) {}
                    document.body.removeChild(area);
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
