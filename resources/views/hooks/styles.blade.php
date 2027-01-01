{{-- Shared Semaphore plugin stylesheet. Included once by the device tab, the global page and the settings page. --}}
<style>
/* ---- Design tokens -------------------------------------------------
   One place for spacing, radius and colour. Status colours follow the
   LibreNMS / Bootstrap meaning (success, info, warning, danger). */
.sem-wrap {
    --sem-border:#e3e8ef; --sem-card:#fff; --sem-muted:#6b7785; --sem-ink:#1f2d3d; --sem-stripe:#f7f9fb;
    --sem-hover:#eef4fb; --sem-rule:#edf0f4; --sem-chip-bg:#eef3f9; --sem-chip-ink:#2c4a6b;
    --sem-accent:#337ab7; --sem-accent-soft:rgba(51,122,183,.12);
    --sem-ok:#3c873c; --sem-info:#2f7fc1; --sem-warn:#c27a12; --sem-err:#c9302c; --sem-idle:#9aa5b1;
    --sem-code-bg:#f1f4f8; --sem-code-ink:#34495e;
    --sem-radius:8px; --sem-radius-sm:6px;
    margin-top:12px; color:var(--sem-ink);
}
.dark .sem-wrap {
    --sem-border:#3e444c; --sem-card:#2e3338; --sem-muted:#8d959d; --sem-ink:#d0d3d6; --sem-stripe:#33383e;
    --sem-hover:#3a414a; --sem-rule:#3e444c; --sem-chip-bg:#3a4048; --sem-chip-ink:#cfd6dd;
    --sem-accent:#5fa2dd; --sem-accent-soft:rgba(95,162,221,.16);
    --sem-ok:#62c462; --sem-info:#7cc0ff; --sem-warn:#f0b35a; --sem-err:#f07c78; --sem-idle:#6f7780;
    --sem-code-bg:#262a2f; --sem-code-ink:#d0d3d6;
}
.sem-wrap [hidden] { display:none !important; }
.sem-wrap code { color:var(--sem-code-ink); background:var(--sem-code-bg); border:1px solid var(--sem-border); border-radius:4px; padding:0 5px; font-size:.92em; white-space:nowrap; }
.sem-wrap .alert { border-radius:var(--sem-radius-sm); }
.sem-wrap .btn:focus-visible, .sem-wrap button:focus-visible, .sem-wrap summary:focus-visible { outline:2px solid var(--sem-accent); outline-offset:2px; }

/* ---- Cards & page header -------------------------------------------- */
.sem-card { border:1px solid var(--sem-border); background:var(--sem-card); border-radius:var(--sem-radius); padding:16px 18px; margin-bottom:14px; }
.sem-head { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px; }
.sem-head h3 { margin:0; font-size:16px; font-weight:600; letter-spacing:.1px; }
.sem-head h3 .sem-head-icon { color:var(--sem-accent); margin-right:6px; font-size:15px; }
.sem-sub { color:var(--sem-muted); font-size:12px; margin-top:3px; }
.sem-meta { display:inline-flex; align-items:center; gap:6px; flex-wrap:wrap; }
.sem-head-actions { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }

/* ---- Status pills (API / locks / maintenance) ------------------------ */
.sem-pill-ok, .sem-pill-err { display:inline-flex; align-items:center; gap:6px; border-radius:999px; padding:3px 10px; font-size:12px; font-weight:600; border:1px solid transparent; }
.sem-pill-ok { background:rgba(60,135,60,.10); color:var(--sem-ok); border-color:rgba(60,135,60,.22); }
.dark .sem-pill-ok { background:rgba(98,196,98,.12); color:#62c462; border-color:rgba(98,196,98,.25); }
.sem-pill-err { background:rgba(201,48,44,.09); color:var(--sem-err); border-color:rgba(201,48,44,.22); }
.dark .sem-pill-err { background:#452325; color:#f98e8b; border-color:rgba(240,124,120,.3); }
.sem-dot { width:7px; height:7px; border-radius:50%; background:currentColor; display:inline-block; flex:0 0 auto; }
.sem-dot.is-live { animation:sem-pulse 1.6s ease-in-out infinite; }
@keyframes sem-pulse { 0%,100% { opacity:1; } 50% { opacity:.35; } }
@media (prefers-reduced-motion: reduce) { .sem-dot.is-live { animation:none; } }

/* ---- KPI strip ---------------------------------------------------- */
.sem-kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(140px,1fr)); gap:10px; margin-bottom:14px; }
.sem-kpi { border:1px solid var(--sem-border); border-radius:var(--sem-radius-sm); padding:9px 12px; background:var(--sem-card); position:relative; overflow:hidden; }
.sem-kpi::before { content:""; position:absolute; left:0; top:0; bottom:0; width:3px; background:transparent; }
.sem-kpi.is-ok::before { background:var(--sem-ok); }
.sem-kpi.is-err::before { background:var(--sem-err); }
.sem-kpi.is-run::before { background:var(--sem-info); }
.sem-kpi-label { color:var(--sem-muted); font-size:11px; text-transform:uppercase; letter-spacing:.4px; font-weight:600; }
.sem-kpi-value { font-size:20px; font-weight:650; line-height:1.3; font-variant-numeric:tabular-nums; }
.sem-kpi.is-err .sem-kpi-value { color:var(--sem-err); }
.sem-kpi.is-run .sem-kpi-value { color:var(--sem-info); }
.sem-kpi-unit { color:var(--sem-muted); font-size:12px; font-weight:500; }
.sem-kpi-empty { display:flex; align-items:center; gap:8px; color:var(--sem-muted); font-size:12px; margin-bottom:14px; }

/* ---- Inline banners (running jobs) ------------------------------------ */
.sem-banner { display:block; padding:8px 12px; border-radius:var(--sem-radius-sm); font-size:12px; margin-bottom:12px; border:1px solid transparent; }
.sem-banner-run { background:var(--sem-accent-soft); color:var(--sem-info); border-color:rgba(47,127,193,.25); }
.sem-banner-warn { background:rgba(194,122,18,.10); color:var(--sem-warn); border-color:rgba(194,122,18,.28); display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px; }
.sem-banner-err { background:rgba(201,48,44,.09); color:var(--sem-err); border-color:rgba(201,48,44,.25); }
.dark .sem-banner-warn { background:#42341e; color:#f6c478; border-color:rgba(240,179,90,.30); }
.dark .sem-banner-err { background:#452325; color:#f98e8b; border-color:rgba(240,124,120,.30); }
.sem-banner strong { font-weight:650; }
.sem-banner .sem-dot { vertical-align:middle; margin:-2px 6px 0 0; }

/* ---- Empty states --------------------------------------------------- */
.sem-empty { display:flex; gap:14px; align-items:flex-start; padding:18px; border:1px dashed var(--sem-border); border-radius:var(--sem-radius); background:var(--sem-stripe); }
.sem-empty-icon { width:36px; height:36px; border-radius:50%; background:var(--sem-accent-soft); color:var(--sem-accent); display:flex; align-items:center; justify-content:center; font-size:16px; flex:0 0 auto; }
.sem-empty-title { font-weight:650; font-size:13px; margin-bottom:3px; }
.sem-empty-body { color:var(--sem-muted); font-size:12px; line-height:1.5; }
.sem-empty-body ul { margin:4px 0 0; padding-left:18px; }
.sem-empty-action { margin-top:8px; }

/* ---- Template cards --------------------------------------------------- */
.sem-tpl-toolbar { display:flex; flex-wrap:wrap; gap:8px; align-items:center; justify-content:space-between; margin-bottom:10px; }
.sem-tpl-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(260px,1fr)); gap:12px; margin-bottom:16px; }
.sem-tpl-card { --sem-risk:var(--sem-idle); border:1px solid var(--sem-border); border-left:4px solid var(--sem-risk); background:var(--sem-card); border-radius:var(--sem-radius-sm); padding:11px 13px 11px 12px; display:flex; flex-direction:column; justify-content:space-between; gap:10px; transition:border-color .12s ease, background-color .12s ease, box-shadow .12s ease; }
.sem-tpl-card[data-sem-risk="read_only"] { --sem-risk:var(--sem-ok); }
.sem-tpl-card[data-sem-risk="low"] { --sem-risk:var(--sem-info); }
.sem-tpl-card[data-sem-risk="medium"] { --sem-risk:var(--sem-warn); }
.sem-tpl-card[data-sem-risk="high"], .sem-tpl-card[data-sem-risk="critical"] { --sem-risk:var(--sem-err); }
.sem-tpl-card:hover { background:var(--sem-hover); }
.sem-tpl-card.is-active { border-color:var(--sem-accent); border-left-color:var(--sem-risk); box-shadow:0 0 0 2px var(--sem-accent-soft); }
.sem-tpl-title { font-weight:650; font-size:13px; display:flex; align-items:flex-start; justify-content:space-between; gap:8px; line-height:1.35; }
.sem-tpl-desc { font-size:11.5px; color:var(--sem-muted); line-height:1.45; }
.sem-tpl-desc code { font-size:11px; }
.sem-tpl-tags { margin-top:7px; display:flex; gap:4px; flex-wrap:wrap; }
.sem-tpl-actions { display:flex; gap:6px; flex-wrap:wrap; align-items:center; padding-top:9px; border-top:1px solid var(--sem-rule); }

.sem-members-box { margin-top:10px; padding:10px 12px; border-radius:var(--sem-radius-sm); border:1px solid var(--sem-border); background:var(--sem-stripe); font-size:12px; }

/* ---- Run form --------------------------------------------------------- */
.sem-form-grid { display:flex; flex-wrap:wrap; gap:10px 14px; align-items:flex-end; }
.sem-survey-grid { display:flex; flex-wrap:wrap; gap:10px 14px; align-items:flex-end; margin-top:10px; padding:10px 12px; border-radius:var(--sem-radius-sm); background:var(--sem-stripe); border:1px solid var(--sem-border); }
.sem-adv-drawer { margin-top:10px; border:1px solid var(--sem-border); border-radius:var(--sem-radius-sm); padding:7px 12px; }
.sem-adv-drawer > summary { cursor:pointer; font-size:12px; font-weight:600; user-select:none; color:var(--sem-muted); }
.sem-adv-drawer[open] > summary { color:var(--sem-ink); margin-bottom:8px; }
.sem-confirm-box { margin-top:10px; padding:10px 12px; border-radius:var(--sem-radius-sm); border:1px solid #f0ad4e; background:rgba(240,173,78,.12); font-size:12px; }

/* ---- Tables (job history, inspector, panes) ---------------------------- */
.sem-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; margin-top:10px; }
.sem-table th { padding:8px 10px; border-bottom:1px solid var(--sem-border); text-align:left; color:var(--sem-muted); font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:.4px; }
.sem-table td { padding:8px 10px; border:0; border-bottom:1px solid var(--sem-rule); text-align:left; vertical-align:middle; }
.sem-table tbody tr:last-child td { border-bottom:0; }
.sem-table tbody tr:hover td { background:var(--sem-hover); }
.sem-table tbody tr td:first-child { box-shadow:inset 3px 0 0 transparent; }
.sem-table tbody tr:not([data-sem-job-row]):has(.sem-badge-ok) td:first-child,
.sem-table tbody tr[data-sem-job-row]:has(td[data-sem-status-cell] .sem-badge-ok) td:first-child { box-shadow:inset 3px 0 0 var(--sem-ok); }
.sem-table tbody tr:not([data-sem-job-row]):has(.sem-badge-err) td:first-child,
.sem-table tbody tr[data-sem-job-row]:has(td[data-sem-status-cell] .sem-badge-err) td:first-child { box-shadow:inset 3px 0 0 var(--sem-err); }
.sem-table tbody tr:not([data-sem-job-row]):has(.sem-badge-run) td:first-child,
.sem-table tbody tr[data-sem-job-row]:has(td[data-sem-status-cell] .sem-badge-run) td:first-child { box-shadow:inset 3px 0 0 var(--sem-info); }
.sem-table tbody tr:not([data-sem-job-row]):has(.sem-badge-warn) td:first-child,
.sem-table tbody tr[data-sem-job-row]:has(td[data-sem-status-cell] .sem-badge-warn) td:first-child { box-shadow:inset 3px 0 0 var(--sem-warn); }
.sem-table tbody tr td:last-child, .sem-table thead th:last-child { text-align:right; white-space:nowrap; }
.sem-table td code { border-color:transparent; }

/* ---- Badges ----------------------------------------------------------- */
.sem-badge { display:inline-block; padding:2px 8px; border-radius:999px; font-size:11px; font-weight:600; text-transform:capitalize; line-height:1.5; }
.sem-badge-ok { background:#e9f5ea; color:#2f6f2f; }
.sem-badge-run { background:#e5f0fb; color:#1f65a3; }
.sem-badge-err { background:#fbe9e8; color:#a8231f; }
.sem-badge-warn { background:#fdf1df; color:#9a5a00; }
.sem-badge-muted { background:var(--sem-stripe); color:var(--sem-muted); border:1px solid var(--sem-border); padding:1px 7px; }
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
/* Pill-style filter groups (views, target mode) */
.sem-tabs { display:flex; gap:6px; flex-wrap:wrap; }
.sem-tabs button { padding:4px 11px; border-radius:999px; border:1px solid var(--sem-border); background:var(--sem-card); color:var(--sem-ink); font-size:12px; font-weight:600; cursor:pointer; transition:background-color .12s ease, border-color .12s ease; }
.sem-tabs button:hover { background:var(--sem-hover); }
.sem-tabs button[aria-selected="true"] { background:var(--sem-accent-soft); color:var(--sem-accent); border-color:var(--sem-accent); }
/* Section navigation (role="tablist"): underline tabs like the LibreNMS device tab bar */
.sem-tabs[role="tablist"] { gap:2px; border-bottom:1px solid var(--sem-border); flex-wrap:wrap; align-items:flex-end; }
.sem-tabs[role="tablist"] button { border:0; border-bottom:2px solid transparent; border-radius:0; background:transparent; color:var(--sem-muted); padding:7px 12px 8px; margin-bottom:-1px; font-weight:600; }
.sem-tabs[role="tablist"] button:hover { color:var(--sem-ink); background:transparent; border-bottom-color:var(--sem-border); }
.sem-tabs[role="tablist"] button[aria-selected="true"] { color:var(--sem-accent); border-bottom-color:var(--sem-accent); background:transparent; }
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
/* Change impact summary cards (light & dark mode via shared tokens) */
.sem-impact-box { border:1px solid var(--sem-border); border-radius:var(--sem-radius-sm); background:var(--sem-stripe); padding:10px 12px; }
.sem-impact-head { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; }
.sem-impact-title-wrap { display:inline-flex; align-items:baseline; flex-wrap:wrap; gap:2px; font-size:13px; color:var(--sem-ink); }
.sem-impact-note { margin-top:6px; font-size:12px; color:var(--sem-muted); line-height:1.45; }
.sem-impact-note.is-err { color:var(--sem-err); font-weight:600; }
.sem-impact-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(290px,1fr)); gap:10px; margin-top:10px; }
.sem-impact-card { border:1px solid var(--sem-border); border-left:4px solid var(--sem-idle); border-radius:var(--sem-radius-sm); background:var(--sem-card); padding:10px 12px; color:var(--sem-ink); }
.sem-impact-card.is-ok { border-left-color:var(--sem-ok); }
.sem-impact-card.is-warn { border-left-color:var(--sem-warn); }
.sem-impact-card.is-err { border-left-color:var(--sem-err); }
.sem-impact-card.is-pending { border-left-color:var(--sem-info); }
.sem-impact-card-head { display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:6px; }
.sem-impact-host { font-size:13px; font-weight:650; word-break:break-word; }
.sem-impact-facts { display:grid; grid-template-columns:auto 1fr; gap:3px 10px; margin:0; font-size:12px; line-height:1.45; }
.sem-impact-facts dt { margin:0; color:var(--sem-muted); font-weight:600; white-space:nowrap; }
.sem-impact-facts dd { margin:0; color:var(--sem-ink); font-variant-numeric:tabular-nums; word-break:break-word; }
.sem-impact-val.is-ok { color:var(--sem-ok); font-weight:600; }
.sem-impact-val.is-warn { color:var(--sem-warn); font-weight:600; }
.sem-impact-val.is-err { color:var(--sem-err); font-weight:650; }
.sem-impact-ports-down { margin-top:7px; padding:5px 8px; border-radius:4px; font-size:11.5px; font-weight:600; line-height:1.4; word-break:break-word; }
.sem-impact-ports-down.is-err { background:rgba(201,48,44,.09); color:var(--sem-err); border:1px solid rgba(201,48,44,.22); }
.sem-impact-ports-down.is-warn { background:rgba(194,122,18,.10); color:var(--sem-warn); border:1px solid rgba(194,122,18,.24); }
.dark .sem-impact-ports-down.is-err { background:#452325; color:#f98e8b; border-color:rgba(240,124,120,.30); }
.dark .sem-impact-ports-down.is-warn { background:#42341e; color:#f6c478; border-color:rgba(240,179,90,.30); }
.sem-impact-oxidized { margin-top:7px; padding-top:6px; border-top:1px solid var(--sem-rule); font-size:12px; color:var(--sem-muted); display:flex; align-items:center; flex-wrap:wrap; gap:2px; }
.sem-impact-diff-toggle { padding:0 2px; font-size:12px; font-weight:600; color:var(--sem-accent); }
.sem-impact-diff { margin:6px 0 0; padding:8px 10px; border:1px solid var(--sem-border); border-radius:4px; background:var(--sem-code-bg); color:var(--sem-code-ink); font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace; font-size:11px; line-height:1.45; max-height:240px; overflow:auto; white-space:pre; }
.sem-impact-details { margin-top:7px; padding-top:6px; border-top:1px solid var(--sem-rule); }
.sem-impact-details > summary { cursor:pointer; font-size:11.5px; font-weight:600; color:var(--sem-muted); user-select:none; }
.sem-impact-details[open] > summary { color:var(--sem-ink); margin-bottom:4px; }
.sem-impact-table { margin-top:4px; font-size:11.5px; }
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
/* Review step & approval summary (A2 / C2) */
.sem-review-panel { margin-top:12px; border:1px solid var(--sem-border); background:var(--sem-card); border-radius:9px; padding:14px 16px; }
.sem-stepper { display:flex; flex-wrap:wrap; gap:6px; align-items:center; margin-bottom:12px; padding-bottom:10px; border-bottom:1px solid var(--sem-rule); font-size:11.5px; }
.sem-step { padding:3px 10px; border-radius:999px; border:1px solid var(--sem-border); color:var(--sem-muted); background:var(--sem-stripe); font-weight:600; }
.sem-step.is-done { color:var(--sem-ink); }
.sem-step.is-active { color:var(--sem-accent); border-color:var(--sem-accent); background:var(--sem-card); }
.sem-review-summary { background:var(--sem-stripe); border:1px solid var(--sem-border); border-radius:7px; padding:10px 12px; margin-bottom:12px; }
.sem-review-summary-title { font-size:10.5px; font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:var(--sem-muted); margin-bottom:4px; }
.sem-review-summary-text { margin:0; font-size:13px; line-height:1.45; color:var(--sem-ink); }
.sem-review-checklist { display:grid; grid-template-columns:repeat(auto-fit,minmax(240px,1fr)); gap:8px; margin-bottom:12px; }
.sem-review-check { display:flex; gap:8px; align-items:flex-start; border:1px solid var(--sem-border); border-radius:7px; padding:8px 10px; background:var(--sem-card); }
.sem-review-check-icon { display:inline-flex; align-items:center; justify-content:center; width:20px; height:20px; border-radius:50%; font-size:11px; font-weight:700; flex-shrink:0; background:var(--sem-stripe); color:var(--sem-ink); }
.sem-review-check.is-ok .sem-review-check-icon { color:var(--sem-ok); }
.sem-review-check.is-warn .sem-review-check-icon { color:var(--sem-warn); }
.sem-review-check.is-block .sem-review-check-icon { color:var(--sem-err); }
.sem-review-check-body { display:flex; flex-direction:column; gap:1px; min-width:0; }
.sem-review-check-label { font-size:12px; color:var(--sem-ink); }
.sem-review-check-detail { font-size:11px; color:var(--sem-muted); line-height:1.35; }
.sem-review-approval { border:1px solid var(--sem-border); background:var(--sem-stripe); border-radius:7px; padding:10px 12px; margin-bottom:12px; }
.sem-review-approval-head { font-size:12px; font-weight:700; color:var(--sem-ink); margin-bottom:8px; }
.sem-review-field { margin-bottom:8px; }
.sem-review-field label { display:block; font-size:11.5px; font-weight:600; color:var(--sem-ink); margin-bottom:3px; }
.sem-review-footer { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; padding-top:10px; border-top:1px solid var(--sem-rule); }
.sem-review-footer-left, .sem-review-footer-right { display:flex; align-items:center; gap:6px; flex-wrap:wrap; }
.sem-approval-summary > summary { cursor:pointer; font-size:12px; color:var(--sem-accent); }
.sem-approval-dl { display:grid; grid-template-columns:max-content 1fr; gap:2px 10px; margin:6px 0 0; font-size:11.5px; }
.sem-approval-dl dt { font-weight:600; color:var(--sem-muted); }
.sem-approval-dl dd { margin:0; color:var(--sem-ink); word-break:break-word; }
.sem-banner-warn { border-color:var(--sem-warn); color:var(--sem-ink); background:var(--sem-stripe); }
.sem-banner-err { border-color:var(--sem-err); color:var(--sem-err); background:var(--sem-stripe); }
/* Overview v2 two-column layout & Needs attention (C1) */
.sem-overview-grid { display:grid; grid-template-columns:minmax(0,1fr) 290px; gap:14px; align-items:start; }
@media (max-width:1500px) {
    .sem-overview-grid { grid-template-columns:1fr; }
    .sem-overview-side { order:-1; display:grid; grid-template-columns:repeat(auto-fit,minmax(280px,1fr)); gap:12px; }
    .sem-overview-side .sem-attention-card { margin-bottom:0; }
}
.sem-attention-card { border:1px solid var(--sem-border); background:var(--sem-stripe); border-radius:var(--sem-radius); padding:12px 14px; margin-bottom:12px; }
.sem-attention-card h4 { margin:0 0 8px; font-size:13px; font-weight:650; color:var(--sem-ink); }
.sem-attention-list { list-style:none; margin:0; padding:0; display:flex; flex-direction:column; gap:6px; }
.sem-attention-item { display:flex; justify-content:space-between; align-items:center; gap:8px; padding:6px 8px; border-radius:var(--sem-radius-sm); border:1px solid var(--sem-border); background:var(--sem-card); font-size:12px; color:var(--sem-ink); }
.sem-attention-item small { display:block; color:var(--sem-muted); font-size:11px; }
.sem-table-wrap { overflow-x:auto; -webkit-overflow-scrolling:touch; }
/* Settings v2 left-navigation & diagnostics (C3) */
.sem-settings-layout { display:grid; grid-template-columns:220px minmax(0,1fr); gap:16px; align-items:start; }
@media (max-width:900px) { .sem-settings-layout { grid-template-columns:1fr; } }
.sem-settings-nav { display:flex; flex-direction:column; gap:3px; border:1px solid var(--sem-border); background:var(--sem-stripe); border-radius:var(--sem-radius); padding:8px; position:sticky; top:12px; }
.sem-settings-nav-btn { display:flex; justify-content:space-between; align-items:center; gap:8px; width:100%; text-align:left; border:1px solid transparent; background:transparent; color:var(--sem-ink); border-radius:var(--sem-radius-sm); padding:7px 10px; font-size:12px; font-weight:500; cursor:pointer; }
.sem-settings-nav-btn:hover { background:var(--sem-card); border-color:var(--sem-border); }
.sem-settings-nav-btn.is-active { background:var(--sem-card); border-color:var(--sem-accent); color:var(--sem-accent); font-weight:650; }
.sem-dirty-badge { display:inline-flex; align-items:center; gap:4px; padding:2px 8px; border-radius:999px; font-size:11px; font-weight:600; border:1px solid var(--sem-warn); color:var(--sem-warn); background:var(--sem-card); }
.sem-diag-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(190px,1fr)); gap:8px; margin-bottom:10px; }
.sem-diag-tile { border:1px solid var(--sem-border); border-radius:var(--sem-radius-sm); background:var(--sem-card); padding:8px 10px; }
.sem-diag-tile-label { font-size:10.5px; text-transform:uppercase; letter-spacing:.04em; color:var(--sem-muted); font-weight:600; }
.sem-diag-tile-val { font-size:13px; font-weight:650; color:var(--sem-ink); margin-top:2px; }
.sem-diag-pre { margin:0; padding:8px 10px; border:1px solid var(--sem-border); border-radius:var(--sem-radius-sm); background:var(--sem-code-bg); color:var(--sem-code-ink); font-size:11px; max-height:200px; overflow:auto; white-space:pre; }
/* Accessibility & touch targets (C5) */
.sem-icon-btn { min-width:44px; min-height:44px; display:inline-flex; align-items:center; justify-content:center; }
.sem-wrap [role="tab"]:focus-visible, .sem-settings-nav-btn:focus-visible { outline:2px solid var(--sem-accent); outline-offset:2px; }
/* Playbook viewer (B1 / C4) */
.sem-pb-layout { display:grid; grid-template-columns:240px minmax(0,1fr); gap:12px; align-items:start; }
@media (max-width:900px) { .sem-pb-layout { grid-template-columns:1fr; } }
.sem-pb-tree { display:flex; flex-direction:column; gap:3px; border:1px solid var(--sem-border); background:var(--sem-stripe); border-radius:var(--sem-radius-sm); padding:8px; max-height:480px; overflow:auto; font-size:12px; }
.sem-pb-file-btn { text-align:left; border:1px solid transparent; background:transparent; color:var(--sem-ink); border-radius:4px; padding:4px 6px; font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace; font-size:11.5px; cursor:pointer; word-break:break-all; }
.sem-pb-file-btn:hover { background:var(--sem-card); border-color:var(--sem-border); color:var(--sem-accent); }
.sem-pb-code-wrap { min-width:0; }
.sem-pb-code { border:1px solid var(--sem-border); border-radius:var(--sem-radius-sm); background:#1d2128; color:#d8dee9; font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace; font-size:12px; line-height:1.5; max-height:480px; overflow:auto; padding:8px 0; }
.sem-yaml-line { display:flex; padding:0 12px 0 0; }
.sem-yaml-ln { width:44px; flex:0 0 44px; text-align:right; padding-right:10px; color:#6b7785; user-select:none; }
.sem-yaml-src { white-space:pre; }
.sem-yaml-key { color:#88c0d0; }
.sem-yaml-string { color:#a3be8c; }
.sem-yaml-scalar { color:#ebcb8b; }
.sem-yaml-comment { color:#7b8896; font-style:italic; }
.sem-yaml-dash, .sem-yaml-punct { color:#d08770; }
.sem-pb-hints { margin-top:6px; font-size:11.5px; color:var(--sem-muted); }
</style>
