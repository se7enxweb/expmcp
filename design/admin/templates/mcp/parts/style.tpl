{* The look of Setup > MCP, in the visual language of Setup > Extensions (setup/extensions_exp_style.tpl). Everything is
   scoped to .exp-mcp-page and takes admin4's tokens where they exist (--a4-*), with values of its own for the older
   designs, so admin, admin2, admin3, admin4 and admin4l all show the same page. *}
{literal}
<style>
.exp-mcp-page {
    --mcp-ink: var(--a4-ink, #1f2430);
    --mcp-muted: var(--a4-muted, #5d6573);
    --mcp-line: var(--a4-line, #e3e6eb);
    --mcp-soft: var(--a4-soft, #f6f7f9);
    --mcp-card: #fff;
    --mcp-accent: #c2410c;
    --mcp-accent-hover: #9a3412;
    --mcp-ring: rgba(194, 65, 12, 0.45);
    --mcp-ok: #166534;   --mcp-ok-bg: #e7f5ea;
    --mcp-warn: #8a4b00; --mcp-warn-bg: #fff3df;
    --mcp-bad: #b91c1c;  --mcp-bad-bg: #fdecec;
    --mcp-info: #1e4fa8; --mcp-info-bg: #e8effd;
    --mcp-radius: 12px;
    --mcp-mono: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    color: var(--mcp-ink);
    font-size: 14px;
    line-height: 1.5;
}
.exp-mcp-page *, .exp-mcp-page *::before, .exp-mcp-page *::after { box-sizing: border-box; }
.exp-mcp-page [hidden] { display: none !important; }
.exp-mcp-page .box-content { padding-bottom: 20px; }
.exp-mcp-page h1.context-title { margin: 0; overflow-wrap: anywhere; }
.exp-mcp-page h2.exp-mcp-h2 { margin: 0 0 10px; padding: 0; border: 0; background: none; font-size: 16px; font-weight: 650; color: var(--mcp-ink); }
.exp-mcp-page h3 { margin: 0; padding: 0; border: 0; background: none; font-size: 14.5px; font-weight: 650; color: var(--mcp-ink); overflow-wrap: anywhere; }
.exp-mcp-page p { margin: 0; }
.exp-mcp-page p + p { margin-top: 6px; }
.exp-mcp-page code { font-family: var(--mcp-mono); font-size: 12.5px; overflow-wrap: anywhere; }
.exp-mcp-page a { color: var(--mcp-accent-hover); }
.exp-mcp-page a:hover { color: var(--mcp-ink); }
.exp-mcp-page :focus-visible { outline: 3px solid var(--mcp-ring); outline-offset: 2px; }
.exp-mcp-page .exp-mcp-sr { position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; border: 0; }
.exp-mcp-page .exp-mcp-intro { margin: 8px 0 14px; max-width: 80ch; color: var(--mcp-muted); }
.exp-mcp-page .exp-mcp-meta { color: var(--mcp-muted); font-size: 13px; }
.exp-mcp-page .exp-mcp-section { margin: 0 0 22px; }

/* Tabs between the views */
.exp-mcp-page .exp-mcp-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 16px; padding: 0 0 10px; border-bottom: 1px solid var(--mcp-line); list-style: none; }
.exp-mcp-page .exp-mcp-tabs li { margin: 0; }
.exp-mcp-page .exp-mcp-tabs a { display: inline-flex; align-items: center; min-height: 34px; padding: 4px 14px; border: 1px solid #c9ced6; border-radius: 999px; background: #fff; color: var(--mcp-ink); font-size: 13.5px; font-weight: 600; text-decoration: none; }
.exp-mcp-page .exp-mcp-tabs a:hover { border-color: var(--mcp-accent); color: var(--mcp-accent-hover); }
.exp-mcp-page .exp-mcp-tabs a[aria-current="page"] { border-color: var(--mcp-accent); background: var(--mcp-accent); color: #fff; }

/* Messages */
.exp-mcp-page .exp-mcp-feedback { margin: 0 0 14px; padding: 10px 14px; border: 1px solid; border-left-width: 4px; border-radius: 10px; overflow-wrap: anywhere; }
.exp-mcp-page .exp-mcp-feedback.is-ok { border-color: #b7dfc1; border-left-color: var(--mcp-ok); background: var(--mcp-ok-bg); color: var(--mcp-ok); }
.exp-mcp-page .exp-mcp-feedback.is-bad { border-color: #f1b4b4; border-left-color: var(--mcp-bad); background: var(--mcp-bad-bg); color: var(--mcp-bad); }
.exp-mcp-page .exp-mcp-feedback.is-warn { border-color: #f3d19c; border-left-color: var(--mcp-warn); background: var(--mcp-warn-bg); color: var(--mcp-warn); }
.exp-mcp-page .exp-mcp-feedback.is-info { border-color: #bcd0f5; border-left-color: var(--mcp-info); background: var(--mcp-info-bg); color: var(--mcp-info); }
.exp-mcp-page .exp-mcp-feedback strong, .exp-mcp-page .exp-mcp-feedback code { color: inherit; }

/* Figures */
.exp-mcp-page .exp-mcp-figures { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 130px), 1fr)); gap: 10px; margin: 0 0 18px; padding: 0; list-style: none; }
.exp-mcp-page .exp-mcp-figure { display: flex; flex-direction: column; gap: 2px; margin: 0; padding: 10px 14px; border: 1px solid var(--mcp-line); border-radius: var(--mcp-radius); background: var(--mcp-card); min-width: 0; }
.exp-mcp-page .exp-mcp-figure strong { font-size: 20px; line-height: 1.2; font-weight: 700; font-variant-numeric: tabular-nums; color: var(--mcp-ink); overflow-wrap: anywhere; }
.exp-mcp-page .exp-mcp-figure span { font-size: 12.5px; color: var(--mcp-muted); }
.exp-mcp-page .exp-mcp-figure.is-ok strong { color: var(--mcp-ok); }
.exp-mcp-page .exp-mcp-figure.is-bad strong { color: var(--mcp-bad); }
.exp-mcp-page .exp-mcp-figure.is-warn strong { color: var(--mcp-warn); }

/* Cards */
.exp-mcp-page .exp-mcp-grid { container-type: inline-size; display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 340px), 1fr)); gap: 12px; margin: 0 0 18px; }
.exp-mcp-page .exp-mcp-card { min-width: 0; margin: 0; padding: 14px 16px; border: 1px solid var(--mcp-line); border-radius: var(--mcp-radius); background: var(--mcp-card); box-shadow: 0 1px 2px rgba(16, 24, 40, 0.04); }
.exp-mcp-page .exp-mcp-card.is-wide { grid-column: 1 / -1; }
.exp-mcp-page .exp-mcp-card > h2.exp-mcp-h2 { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; }
.exp-mcp-page .exp-mcp-card.is-bad { box-shadow: inset 4px 0 0 var(--mcp-bad), 0 1px 2px rgba(16, 24, 40, 0.04); }
.exp-mcp-page .exp-mcp-card.is-ok { box-shadow: inset 4px 0 0 var(--mcp-ok), 0 1px 2px rgba(16, 24, 40, 0.04); }

/* Facts: term and value */
.exp-mcp-page .exp-mcp-facts { display: grid; grid-template-columns: minmax(110px, max-content) minmax(0, 1fr); gap: 6px 14px; margin: 0; font-size: 13.5px; }
.exp-mcp-page .exp-mcp-facts dt { margin: 0; color: var(--mcp-muted); font-weight: 650; }
.exp-mcp-page .exp-mcp-facts dd { margin: 0; min-width: 0; overflow-wrap: anywhere; }

/* Badges */
.exp-mcp-page .exp-mcp-badges { display: inline-flex; flex-wrap: wrap; gap: 6px; margin: 0; padding: 0; list-style: none; }
.exp-mcp-page .exp-mcp-badge { display: inline-flex; align-items: center; gap: 5px; margin: 0; padding: 2px 9px; border-radius: 999px; font-size: 12px; font-weight: 650; line-height: 1.5; white-space: nowrap; background: var(--mcp-soft); color: var(--mcp-muted); }
.exp-mcp-page .exp-mcp-badge.is-ok { background: var(--mcp-ok-bg); color: var(--mcp-ok); }
.exp-mcp-page .exp-mcp-badge.is-warn { background: var(--mcp-warn-bg); color: var(--mcp-warn); }
.exp-mcp-page .exp-mcp-badge.is-bad { background: var(--mcp-bad-bg); color: var(--mcp-bad); }
.exp-mcp-page .exp-mcp-badge.is-info { background: var(--mcp-info-bg); color: var(--mcp-info); }

/* Checks (write gate, self-test lines) */
.exp-mcp-page .exp-mcp-checks { margin: 0; padding: 0; list-style: none; font-size: 13.5px; }
.exp-mcp-page .exp-mcp-checks li { position: relative; margin: 4px 0 0; padding-left: 20px; overflow-wrap: anywhere; }
.exp-mcp-page .exp-mcp-checks li::before { content: ""; position: absolute; left: 2px; top: .45em; width: 9px; height: 9px; border-radius: 50%; background: var(--mcp-muted); }
.exp-mcp-page .exp-mcp-checks li.is-ok::before { background: var(--mcp-ok); }
.exp-mcp-page .exp-mcp-checks li.is-bad::before { background: var(--mcp-bad); }
.exp-mcp-page .exp-mcp-checks li.is-bad { color: var(--mcp-bad); }
.exp-mcp-page .exp-mcp-checks li.is-unmet::before { background: #c9ced6; }
.exp-mcp-page .exp-mcp-card.is-warn { box-shadow: inset 4px 0 0 var(--mcp-warn), 0 1px 2px rgba(16, 24, 40, 0.04); }

/* Buttons and fields */
.exp-mcp-page .exp-mcp-btn {
    display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-height: 36px; max-width: 100%; margin: 0;
    padding: 6px 14px; border: 1px solid #c9ced6; border-radius: 9px; background: #fff; color: var(--mcp-ink);
    font: 600 13.5px/1.2 inherit; font-family: inherit; cursor: pointer; white-space: nowrap; text-decoration: none;
}
.exp-mcp-page .exp-mcp-btn:hover:not([disabled]) { border-color: var(--mcp-accent); color: var(--mcp-accent-hover); }
.exp-mcp-page .exp-mcp-btn-primary { border-color: var(--mcp-accent); background: var(--mcp-accent); color: #fff; }
.exp-mcp-page .exp-mcp-btn-primary:hover:not([disabled]) { border-color: var(--mcp-accent-hover); background: var(--mcp-accent-hover); color: #fff; }
.exp-mcp-page .exp-mcp-btn-small { min-height: 30px; padding: 3px 10px; font-size: 12.5px; }
.exp-mcp-page .exp-mcp-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 12px 0 0; }
.exp-mcp-page .exp-mcp-toolbar { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 200px), 1fr)); gap: 12px 16px; align-items: end;
    margin: 0 0 16px; padding: 14px 16px; border: 1px solid var(--mcp-line); border-radius: var(--mcp-radius); background: var(--mcp-card); }
.exp-mcp-page .exp-mcp-field { display: flex; flex-direction: column; gap: 5px; min-width: 0; margin: 0; padding: 0; border: 0; }
.exp-mcp-page fieldset.exp-mcp-field { background: none; box-shadow: none; border-radius: 0; }
.exp-mcp-page fieldset.exp-mcp-field > legend { float: left; width: 100%; margin: 0 0 5px; padding: 0; background: none; }
.exp-mcp-page fieldset.exp-mcp-field > legend + * { clear: both; }
.exp-mcp-page .exp-mcp-field > label, .exp-mcp-page .exp-mcp-field > legend, .exp-mcp-page .exp-mcp-label { padding: 0; font-size: 12.5px; font-weight: 650; color: var(--mcp-ink); }
.exp-mcp-page .exp-mcp-field input[type="text"], .exp-mcp-page .exp-mcp-field input[type="search"], .exp-mcp-page .exp-mcp-field input[type="number"],
.exp-mcp-page .exp-mcp-field select, .exp-mcp-page .exp-mcp-field textarea {
    width: 100%; min-height: 38px; margin: 0; padding: 6px 10px; border: 1px solid #8f96a3; border-radius: 9px;
    background: #fff; color: var(--mcp-ink); font: inherit; font-size: 14px; box-shadow: none;
}
.exp-mcp-page .exp-mcp-field textarea { min-height: 140px; font-family: var(--mcp-mono); font-size: 13px; line-height: 1.45; resize: vertical; }
.exp-mcp-page .exp-mcp-field input:focus, .exp-mcp-page .exp-mcp-field select:focus, .exp-mcp-page .exp-mcp-field textarea:focus { border-color: var(--mcp-accent); outline: 3px solid var(--mcp-ring); outline-offset: 0; }
.exp-mcp-page .exp-mcp-field .exp-mcp-hint { font-size: 12.5px; color: var(--mcp-muted); overflow-wrap: anywhere; }
.exp-mcp-page .exp-mcp-field .exp-mcp-field-error { font-size: 12.5px; color: var(--mcp-bad); font-weight: 600; }
.exp-mcp-page .exp-mcp-field-wide { grid-column: 1 / -1; }
.exp-mcp-page .exp-mcp-chips { display: flex; flex-wrap: wrap; gap: 6px; margin: 0; padding: 0; list-style: none; }
.exp-mcp-page .exp-mcp-chip { position: relative; display: inline-flex; margin: 0; }
.exp-mcp-page .exp-mcp-chip input { position: absolute; opacity: 0; width: 1px; height: 1px; }
.exp-mcp-page .exp-mcp-chip span, .exp-mcp-page a.exp-mcp-chip { display: inline-flex; align-items: center; gap: 6px; min-height: 32px; padding: 4px 12px; border: 1px solid #c9ced6; border-radius: 999px; background: #fff; color: var(--mcp-ink); font-size: 13px; font-weight: 400; cursor: pointer; text-decoration: none; }
.exp-mcp-page a.exp-mcp-chip code { font-size: 12.5px; }
.exp-mcp-page .exp-mcp-chip input:checked + span, .exp-mcp-page a.exp-mcp-chip[aria-current="true"] { border-color: var(--mcp-accent); background: var(--mcp-accent); color: #fff; font-weight: 650; }
.exp-mcp-page .exp-mcp-chip input:focus-visible + span { outline: 3px solid var(--mcp-ring); outline-offset: 2px; }
.exp-mcp-page .exp-mcp-chip small { font-size: 12px; font-variant-numeric: tabular-nums; opacity: .85; }

/* Code and JSON */
.exp-mcp-page .exp-mcp-code { position: relative; margin: 8px 0 0; }
.exp-mcp-page .exp-mcp-code pre { max-height: 560px; margin: 0; padding: 12px 14px; overflow: auto; border: 1px solid var(--mcp-line); border-radius: 10px; background: var(--mcp-soft);
    font: 12.5px/1.55 var(--mcp-mono); color: var(--mcp-ink); white-space: pre; tab-size: 4; }
.exp-mcp-page .exp-mcp-code.is-short pre { max-height: 260px; }
.exp-mcp-page .exp-mcp-command { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 8px 0 0; }
.exp-mcp-page .exp-mcp-command code { flex: 1 1 320px; min-width: 0; display: block; padding: 8px 12px; border: 1px solid var(--mcp-line); border-radius: 9px; background: var(--mcp-soft); white-space: pre-wrap; word-break: break-all; }

/* Tables */
.exp-mcp-page .exp-mcp-table-wrap { max-width: 100%; overflow-x: auto; border: 1px solid var(--mcp-line); border-radius: 10px; background: var(--mcp-card); }
.exp-mcp-page table.exp-mcp-table { width: 100%; margin: 0; border-collapse: collapse; font-size: 13px; }
.exp-mcp-page table.exp-mcp-table th, .exp-mcp-page table.exp-mcp-table td { padding: 7px 10px; border: 0; border-bottom: 1px solid var(--mcp-line); text-align: left; vertical-align: top; background: none; }
.exp-mcp-page table.exp-mcp-table th { background: var(--mcp-soft); color: var(--mcp-muted); font-size: 12px; font-weight: 650; text-transform: none; white-space: nowrap; }
.exp-mcp-page table.exp-mcp-table tr:last-child td { border-bottom: 0; }
.exp-mcp-page table.exp-mcp-table td { overflow-wrap: anywhere; }
.exp-mcp-page table.exp-mcp-table td.exp-mcp-nowrap { white-space: nowrap; overflow-wrap: normal; }

/* Tools */
.exp-mcp-page .exp-mcp-tool-list { display: grid; gap: 10px; margin: 0; padding: 0; list-style: none; }
.exp-mcp-page .exp-mcp-tool { min-width: 0; margin: 0; padding: 12px 14px; border: 1px solid var(--mcp-line); border-radius: var(--mcp-radius); background: var(--mcp-card); }
.exp-mcp-page .exp-mcp-tool.is-write { background: var(--mcp-soft); box-shadow: inset 4px 0 0 var(--mcp-warn); }
.exp-mcp-page .exp-mcp-tool-head { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; }
.exp-mcp-page .exp-mcp-tool-head h3 code { font-size: 14.5px; font-weight: 700; color: var(--mcp-ink); }
.exp-mcp-page .exp-mcp-tool-head .exp-mcp-actions { margin: 0 0 0 auto; }
.exp-mcp-page .exp-mcp-tool-desc { margin: 6px 0 0; max-width: 95ch; color: var(--mcp-muted); overflow-wrap: anywhere; }
.exp-mcp-page details.exp-mcp-more { margin: 8px 0 0; font-size: 13px; }
.exp-mcp-page details.exp-mcp-more > summary { cursor: pointer; color: var(--mcp-accent-hover); font-weight: 600; width: max-content; max-width: 100%; }
.exp-mcp-page details.exp-mcp-more[open] > summary { margin-bottom: 6px; }
.exp-mcp-page .exp-mcp-tool .exp-mcp-table-wrap { margin-top: 8px; }

/* Log */
.exp-mcp-page .exp-mcp-log { margin: 0; padding: 0; list-style: none; border: 1px solid var(--mcp-line); border-radius: 10px; background: var(--mcp-card); overflow: hidden; }
.exp-mcp-page .exp-mcp-log li { display: grid; grid-template-columns: max-content max-content minmax(0, 1fr); gap: 2px 10px; margin: 0; padding: 6px 12px; border-bottom: 1px solid var(--mcp-line); font: 12.5px/1.5 var(--mcp-mono); }
.exp-mcp-page .exp-mcp-log li:last-child { border-bottom: 0; }
.exp-mcp-page .exp-mcp-log .exp-mcp-log-time { color: var(--mcp-muted); white-space: nowrap; }
.exp-mcp-page .exp-mcp-log .exp-mcp-log-level { font-weight: 700; text-transform: uppercase; white-space: nowrap; min-width: 7ch; }
.exp-mcp-page .exp-mcp-log .exp-mcp-log-msg { min-width: 0; overflow-wrap: anywhere; }
.exp-mcp-page .exp-mcp-log .exp-mcp-log-ctx { display: block; color: var(--mcp-muted); overflow-wrap: anywhere; }
.exp-mcp-page .exp-mcp-log .exp-mcp-log-extra { display: block; white-space: pre-wrap; color: var(--mcp-muted); }
.exp-mcp-page .exp-mcp-log li.is-warning .exp-mcp-log-level { color: var(--mcp-warn); }
.exp-mcp-page .exp-mcp-log li.is-error .exp-mcp-log-level, .exp-mcp-page .exp-mcp-log li.is-critical .exp-mcp-log-level,
.exp-mcp-page .exp-mcp-log li.is-alert .exp-mcp-log-level, .exp-mcp-page .exp-mcp-log li.is-emergency .exp-mcp-log-level { color: var(--mcp-bad); }
.exp-mcp-page .exp-mcp-log li.is-debug { color: var(--mcp-muted); }
.exp-mcp-page .exp-mcp-log li.is-audit { background: #fff1e8; box-shadow: inset 4px 0 0 var(--mcp-accent); }
.exp-mcp-page .exp-mcp-log li.is-audit .exp-mcp-log-msg strong { color: var(--mcp-accent-hover); }
@container (max-width: 640px) {
    .exp-mcp-page .exp-mcp-log li { grid-template-columns: max-content minmax(0, 1fr); }
    .exp-mcp-page .exp-mcp-log .exp-mcp-log-msg { grid-column: 1 / -1; }
}
.exp-mcp-page .exp-mcp-logwrap { container-type: inline-size; }
.exp-mcp-page .exp-mcp-pager { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 12px; margin: 10px 0; }

/* Self-test lines */
.exp-mcp-page .exp-mcp-probe { margin: 8px 0 0; padding: 10px 12px; border: 1px solid var(--mcp-line); border-radius: 10px; background: var(--mcp-soft); list-style: none; font: 12.5px/1.6 var(--mcp-mono); max-height: 620px; overflow: auto; }
.exp-mcp-page .exp-mcp-probe li { margin: 0; padding: 0 0 0 4px; overflow-wrap: anywhere; }
.exp-mcp-page .exp-mcp-probe li.is-ok { color: var(--mcp-ok); }
.exp-mcp-page .exp-mcp-probe li.is-fail { color: var(--mcp-bad); font-weight: 700; background: var(--mcp-bad-bg); }
.exp-mcp-page .exp-mcp-probe li.is-section { margin-top: 6px; color: var(--mcp-ink); font-weight: 700; }
.exp-mcp-page .exp-mcp-probe li.is-stderr { color: var(--mcp-warn); }
.exp-mcp-page .exp-mcp-probe li.is-skip { color: var(--mcp-muted); font-style: italic; }

.exp-mcp-page .exp-mcp-empty { margin: 0; padding: 16px; border: 1px dashed #c9ced6; border-radius: var(--mcp-radius); color: var(--mcp-muted); text-align: center; }
.exp-mcp-page ol.exp-mcp-asks { margin: 6px 0 0; padding-left: 20px; }
.exp-mcp-page ol.exp-mcp-asks li { margin: 4px 0 0; }
@media (max-width: 600px) {
    .exp-mcp-page .exp-mcp-facts { grid-template-columns: minmax(0, 1fr); gap: 0 0; }
    .exp-mcp-page .exp-mcp-facts dd { margin-bottom: 6px; }
}
</style>
{/literal}
