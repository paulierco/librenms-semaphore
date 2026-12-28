{{-- Shared Semaphore plugin stylesheet. Included once by the device tab, the global page and the settings page. --}}
<style>
.sem-wrap { --sem-border:#e5eaf2; --sem-card:#fff; --sem-muted:#68758a; --sem-ink:#1f2d42; --sem-stripe:#f6f8fb; --sem-hover:#edf4fd; --sem-rule:#edf0f5; --sem-chip-bg:#ecf3ff; --sem-chip-ink:#205a92; margin-top:12px; color:var(--sem-ink); }
.dark .sem-wrap { --sem-border:#3e444c; --sem-card:#2e3338; --sem-muted:#7a8288; --sem-ink:#c8c8c8; --sem-stripe:#353a41; --sem-hover:#3b4450; --sem-rule:#3e444c; --sem-chip-bg:#3e444c; --sem-chip-ink:#c8c8c8; }
.sem-card { border:1px solid var(--sem-border); background:var(--sem-card); border-radius:9px; padding:16px 18px; margin-bottom:14px; }
.sem-head { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px; }
.sem-head h3 { margin:0; font-size:17px; font-weight:650; }
.sem-sub { color:var(--sem-muted); font-size:12px; margin-top:2px; }
.sem-pill-ok { display:inline-block; border-radius:16px; padding:4px 10px; font-size:12px; font-weight:600; background:#eaf6ed; color:#18773b; }
.dark .sem-pill-ok { background:#353a41; color:#62c462; }
.sem-pill-err { display:inline-block; border-radius:16px; padding:4px 10px; font-size:12px; font-weight:600; background:#fdecea; color:#b42318; }
.dark .sem-pill-err { background:#452325; color:#f98e8b; }
.sem-members-box { margin-top:10px; padding:10px 12px; border-radius:7px; border:1px solid var(--sem-border); background:var(--sem-stripe); font-size:12px; }
.sem-tpl-toolbar { display:flex; flex-wrap:wrap; gap:8px; align-items:center; justify-content:space-between; margin-bottom:10px; }
.sem-tpl-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(250px,1fr)); gap:10px; margin-bottom:14px; }
.sem-tpl-card { border:1px solid var(--sem-border); background:var(--sem-stripe); border-radius:8px; padding:11px 13px; display:flex; flex-direction:column; justify-content:space-between; gap:8px; transition:border-color .12s ease, background-color .12s ease; }
.sem-tpl-card:hover { background:var(--sem-hover); }
.sem-tpl-card.is-active { border-color:#286fbc; box-shadow:0 0 0 1px rgba(40,111,188,.25); }
.sem-tpl-title { font-weight:650; font-size:13px; display:flex; align-items:center; justify-content:space-between; gap:6px; }
.sem-tpl-desc { font-size:11px; color:var(--sem-muted); line-height:1.4; }
.sem-tpl-actions { display:flex; gap:6px; flex-wrap:wrap; align-items:center; }
.sem-form-grid { display:flex; flex-wrap:wrap; gap:10px 14px; align-items:flex-end; }
.sem-survey-grid { display:flex; flex-wrap:wrap; gap:10px 14px; align-items:flex-end; margin-top:10px; padding:10px 12px; border-radius:7px; background:var(--sem-stripe); border:1px solid var(--sem-border); }
.sem-adv-drawer { margin-top:10px; border:1px solid var(--sem-border); border-radius:7px; padding:6px 12px; }
.sem-adv-drawer > summary { cursor:pointer; font-size:12px; font-weight:600; user-select:none; }
.sem-confirm-box { margin-top:10px; padding:10px 12px; border-radius:6px; border:1px solid #f0ad4e; background:rgba(240,173,78,.12); font-size:12px; }
.sem-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; margin-top:10px; }
.sem-table th { padding:7px 10px; border-bottom:1px solid var(--sem-rule); text-align:left; color:var(--sem-muted); font-size:11px; font-weight:600; }
.sem-table td { padding:7px 10px; border:0; text-align:left; vertical-align:middle; }
.sem-table tbody tr:nth-child(even) td { background:var(--sem-stripe); }
.sem-table tbody tr:hover td { background:var(--sem-hover); }
.sem-table tbody tr td:first-child { border-radius:5px 0 0 5px; }
.sem-table tbody tr td:last-child { border-radius:0 5px 5px 0; text-align:right; white-space:nowrap; }
.sem-badge { display:inline-block; padding:2px 8px; border-radius:12px; font-size:11px; font-weight:600; text-transform:capitalize; }
.sem-badge-ok { background:#eaf6ed; color:#18773b; }
.sem-badge-run { background:#e6f2ff; color:#146bad; }
.sem-badge-err { background:#fdecea; color:#b42318; }
.sem-badge-warn { background:#fff4e5; color:#b54708; }
.sem-badge-muted { background:var(--sem-stripe); color:var(--sem-muted); }
.sem-badge-os { background:var(--sem-chip-bg); color:var(--sem-chip-ink); text-transform:none; }
.dark .sem-badge-ok { background:#243c2b; color:#62c462; }
.dark .sem-badge-run { background:#23384d; color:#7cc0ff; }
.dark .sem-badge-err { background:#452325; color:#f98e8b; }
.dark .sem-badge-warn { background:#42341e; color:#f6c478; }
.sem-console-tools { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin-top:8px; }
.sem-console { background:#11161d; color:#e5ecf4; border-radius:7px; padding:12px 14px; font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace; font-size:12px; line-height:1.5; height:440px; min-height:160px; max-height:none; overflow:auto; white-space:pre-wrap; word-break:break-word; margin-top:8px; resize:none; box-sizing:border-box; }
.sem-console-resize { height:16px; margin:2px 0 2px; cursor:ns-resize; display:flex; align-items:center; justify-content:center; touch-action:none; user-select:none; }
.sem-console-resize::before { content:""; width:72px; height:4px; border-radius:999px; background:#9aa4b2; opacity:.75; transition:opacity .15s ease, background .15s ease; }
.sem-console-resize:hover::before, .sem-console-resize:focus-visible::before, .sem-console-resize.is-dragging::before { opacity:1; background:#5b6675; }
.sem-console-resize:focus-visible { outline:2px solid #84baf2; outline-offset:2px; border-radius:4px; }
.sem-card.sem-log-fullscreen { position:fixed; inset:0; z-index:2050; margin:0 !important; border-radius:0; background:var(--sem-card,#fff); display:flex; flex-direction:column; padding:14px 18px; overflow:hidden; box-shadow:none; }
.sem-card.sem-log-fullscreen .sem-console { flex:1 1 auto; height:auto !important; min-height:0; margin-bottom:0; }
.sem-card.sem-log-fullscreen .sem-console-resize { display:none; }
.sem-card.sem-log-fullscreen .sem-console-head,
.sem-card.sem-log-fullscreen .sem-console-tools,
.sem-card.sem-log-fullscreen [data-sem-recap-panel],
.sem-card.sem-log-fullscreen [data-sem-validation-panel] { flex:0 0 auto; }
body.sem-log-fullscreen-open { overflow:hidden; }
.sem-console-line { min-height:1.4em; }
.sem-console-line.is-match { background:rgba(246,196,120,.2); border-radius:3px; }
.sem-ansi-red { color:#ff7b72; }
.sem-ansi-green { color:#7ee787; }
.sem-ansi-yellow { color:#f2cc60; }
.sem-ansi-blue { color:#79c0ff; }
.sem-ansi-magenta { color:#d2a8ff; }
.sem-ansi-cyan { color:#56d4dd; }
.sem-ansi-gray { color:#8b949e; }
.sem-ansi-bold { font-weight:700; }
.sem-hl-before { color:#79c0ff !important; font-weight:600; }
.sem-hl-after { color:#d2a8ff !important; font-weight:600; }
.sem-hl-up { color:#56d4dd !important; font-weight:700; }
.sem-hl-down { color:#ffa657 !important; font-weight:700; }
.sem-hl-bad { color:#ff7b72 !important; font-weight:700; }
.sem-hl-change { color:#f2cc60 !important; font-weight:700; }
.sem-hl-good { color:#7ee787 !important; font-weight:700; }
.sem-console-line.sem-console-title, .sem-console-line.sem-console-title span { color:#ffd166 !important; font-weight:700; }
.sem-console-line.sem-console-diff, .sem-console-line.sem-console-diff span { color:#f2cc60 !important; }
.sem-console-line.sem-console-result-line,
.sem-console-line.sem-console-result-line span { color:#f0f6fc !important; }
.sem-console-line.sem-console-result-line span.sem-hl-good { color:#7ee787 !important; font-weight:700; }
.sem-console-line.sem-console-result-line span.sem-hl-bad { color:#ff7b72 !important; font-weight:700; }
.sem-confirm-overlay { position:fixed; inset:0; z-index:2100; background:rgba(15,23,42,.55); display:flex; align-items:center; justify-content:center; padding:20px; }
.sem-confirm-dialog { background:var(--sem-card,#fff); color:var(--sem-ink,#1f2d42); border:1px solid var(--sem-border,#e5eaf2); border-radius:9px; padding:18px 20px; max-width:480px; width:100%; box-shadow:0 18px 40px rgba(0,0,0,.35); }
.dark .sem-confirm-dialog { background:#2e3338; color:#c8c8c8; border-color:#3e444c; }
.sem-confirm-dialog h4 { margin:0 0 8px; font-size:16px; font-weight:650; }
.sem-confirm-dialog p { margin:0 0 14px; font-size:13px; line-height:1.45; }
.sem-confirm-actions { display:flex; justify-content:flex-end; gap:8px; flex-wrap:wrap; }
.sem-console-head { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; }
.sem-tabs { display:flex; gap:6px; flex-wrap:wrap; }
.sem-tabs button { padding:5px 11px; border-radius:6px; border:1px solid var(--sem-border); background:var(--sem-card); color:var(--sem-ink); font-size:12px; font-weight:600; cursor:pointer; }
.sem-tabs button[aria-selected="true"] { background:var(--sem-chip-bg); color:var(--sem-chip-ink); border-color:#84baf2; }
.sem-filter-bar { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin-top:10px; }
/* Global page: device picker table & group members */
.sem-device-table .sem-device-host a { color:inherit; text-decoration:none; }
.sem-device-table .sem-device-host a:hover, .sem-device-table .sem-device-host a:focus-visible { color:#146bad; text-decoration:underline; outline:none; }
.sem-device-table .sem-device-host { font-weight:600; color:var(--sem-ink); }
.sem-device-table .sem-device-loc { color:var(--sem-muted); }
.sem-device-table .sem-device-maint { white-space:nowrap; }
.sem-device-table .sem-device-pick-cell { width:30px; text-align:center; padding-right:4px; }
.sem-device-table .sem-device-version, .sem-device-table .sem-device-uptime, .sem-device-table .sem-device-model, .sem-device-table .sem-device-lastjob { white-space:nowrap; }
.sem-device-table tbody td { padding:6px 10px; border-bottom:1px solid var(--sem-rule); vertical-align:middle; text-align:left; background:transparent; }
.sem-device-table tbody tr:hover td { background:var(--sem-hover); }
.sem-device-table tbody tr:last-child td { border-bottom:0; }
.sem-device-table tbody tr:nth-child(even) td { background:var(--sem-stripe); }
.sem-device-table th.sem-device-sort .sem-sort-indicator { display:inline-block; width:10px; margin-left:3px; color:var(--sem-muted); font-size:10px; }
.sem-device-table th.sem-device-sort { cursor:pointer; user-select:none; }
.sem-device-table th.sem-device-sort.is-asc .sem-sort-indicator::after { content:"▲"; color:#146bad; }
.sem-device-table th.sem-device-sort.is-desc .sem-sort-indicator::after { content:"▼"; color:#146bad; }
.sem-device-table th.sem-device-sort:hover, .sem-device-table th.sem-device-sort:focus-visible { color:var(--sem-ink); outline:none; }
.sem-device-table thead th { position:sticky; top:0; z-index:1; background:var(--sem-card); padding:7px 10px; border-bottom:1px solid var(--sem-border); text-align:left; color:var(--sem-muted); font-size:11px; font-weight:600; white-space:nowrap; }
.sem-device-table { width:100%; font-size:12px; border-collapse:collapse; margin:0; }
.sem-device-table-wrap { margin-top:6px; max-height:340px; overflow:auto; border:1px solid var(--sem-border); border-radius:7px; background:var(--sem-card); }
.sem-member-chip { display:inline-block; margin:3px 4px 3px 0; padding:2px 8px; border-radius:12px; background:var(--sem-chip-bg); color:var(--sem-chip-ink); font-size:11px; text-decoration:none!important; }
/* Settings page */
.sem-settings-wrap { --sem-border:#e5eaf2; --sem-card:#fff; --sem-muted:#68758a; --sem-ink:#1f2d42; --sem-stripe:#f6f8fb; color:var(--sem-ink); }
.dark .sem-settings-wrap { --sem-border:#3e444c; --sem-card:#2e3338; --sem-muted:#9aa3ad; --sem-ink:#d6d9dd; --sem-stripe:#353a41; }
.sem-set-card { border:1px solid var(--sem-border); background:var(--sem-card); border-radius:9px; padding:16px 18px; margin-bottom:14px; }
.sem-set-section { border:1px solid var(--sem-border); background:var(--sem-stripe); border-radius:7px; padding:12px 14px; margin-bottom:12px; }
.sem-set-section h4 { margin:0 0 10px; font-size:13px; font-weight:650; }
.sem-set-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(260px,1fr)); gap:12px 16px; align-items:start; }
.sem-set-sub { color:var(--sem-muted); font-size:11px; margin-top:3px; line-height:1.4; }
.sem-set-check { display:block; position:relative; padding-left:22px; font-size:12px; font-weight:normal; line-height:1.45; margin:6px 0; cursor:pointer; }
.sem-set-check > input[type="checkbox"] { position:absolute; left:0; top:3px; margin:0; }
.sem-set-checks-grid { grid-column:1 / -1; display:grid; grid-template-columns:1fr; gap:2px; padding-top:4px; }
.sem-settings-wrap label > code { color:var(--sem-muted); background:rgba(127,127,127,.10); font-size:10px; font-weight:500; padding:1px 4px; border-radius:3px; }
</style>
