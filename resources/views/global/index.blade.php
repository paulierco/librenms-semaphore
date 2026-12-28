@extends('layouts.librenmsv1')

@section('content')
@php
    $statusBadge = static function (string $status): string {
        return match ($status) {
            'success' => 'sem-badge-ok',
            'running', 'waiting' => 'sem-badge-run',
            'error', 'failed' => 'sem-badge-err',
            'stopped' => 'sem-badge-warn',
            default => 'sem-badge-muted',
        };
    };
@endphp
<div class="container-fluid sem-wrap"
     style="max-width:1400px;margin:22px auto"
     data-sem-root
     data-sem-mode="group"
     data-sem-project-id="{{ $activeProjectId }}"
     data-sem-group-run-url-template="{{ route('semaphore.group.run', ['group' => 999999]) }}"
     data-sem-adhoc-run-url="{{ route('semaphore.adhoc.run') }}"
     data-sem-preflight-url="{{ route('semaphore.preflight') }}"
     data-sem-validate-url-template="{{ route('semaphore.tasks.validate', ['task' => 999999]) }}"
     data-sem-end-maint-url-template="{{ route('semaphore.maintenance.end', ['schedule' => 999999]) }}"
     data-sem-history-url="{{ route('semaphore.history') }}"
     data-sem-task-url-template="{{ route('semaphore.tasks.show', ['task' => 999999]) }}"
     data-sem-download-url-template="{{ route('semaphore.tasks.download', ['task' => 999999]) }}"
     data-sem-task-reports-url-template="{{ route('semaphore.tasks.reports', ['task' => 999999]) }}"
     data-sem-task-report-file-url-template="{{ route('semaphore.tasks.report_file', ['task' => 999999]) }}"
     data-sem-stop-url-template="{{ route('semaphore.tasks.stop', ['task' => 999999]) }}"
     data-sem-task-delete-url-template="{{ route('semaphore.tasks.destroy', ['task' => 999999]) }}"
     data-sem-tpl-stop-all-url-template="{{ route('semaphore.templates.stop_all', ['template' => 999999]) }}"
     data-sem-schedule-create-url="{{ route('semaphore.schedules.store') }}"
     data-sem-schedule-url-template="{{ route('semaphore.schedules.toggle', ['schedule' => 999999]) }}"
     data-sem-schedule-delete-url-template="{{ route('semaphore.schedules.destroy', ['schedule' => 999999]) }}"
     data-sem-manage-templates-url="{{ route('semaphore.templates.store') }}"
     data-sem-manage-views-url="{{ route('semaphore.views.store') }}"
     data-sem-manage-repositories-url="{{ route('semaphore.repositories.store') }}"
     data-sem-manage-inventories-url="{{ route('semaphore.inventories.store') }}"
     data-sem-manage-environments-url="{{ route('semaphore.environments.store') }}"
     data-sem-manage-keys-url="{{ route('semaphore.keys.store') }}"
     data-sem-manage-integrations-url="{{ route('semaphore.integrations.store') }}"
     data-sem-manage-project-url="{{ route('semaphore.project.update') }}"
     data-sem-manage-projects-url="{{ route('semaphore.projects.store') }}"
     data-sem-manage-restore-url="{{ route('semaphore.projects.restore') }}"
     data-sem-manage-users-url="{{ route('semaphore.users.store') }}"
     data-sem-manage-runners-url="{{ url('/plugin/semaphore/runners') }}"
     data-sem-manage-global-users-url="{{ route('semaphore.global_users.store') }}"
     data-sem-manage-tokens-url="{{ route('semaphore.tokens.store') }}"
     data-sem-inventory-sync-url="{{ route('semaphore.inventories.sync') }}"
     data-sem-csrf="{{ csrf_token() }}"
     data-sem-can-run="{{ $canRun ? '1' : '0' }}">
    <style>
        .sem-wrap { --sem-border:#e5eaf2; --sem-card:#fff; --sem-muted:#68758a; --sem-ink:#1f2d42; --sem-stripe:#f6f8fb; --sem-hover:#edf4fd; --sem-rule:#edf0f5; --sem-chip-bg:#ecf3ff; --sem-chip-ink:#205a92; color:var(--sem-ink); }
        .dark .sem-wrap { --sem-border:#3e444c; --sem-card:#2e3338; --sem-muted:#7a8288; --sem-ink:#c8c8c8; --sem-stripe:#353a41; --sem-hover:#3b4450; --sem-rule:#3e444c; --sem-chip-bg:#3e444c; --sem-chip-ink:#c8c8c8; }
        .sem-card { border:1px solid var(--sem-border); background:var(--sem-card); border-radius:9px; padding:16px 18px; margin-bottom:14px; }
        .sem-head { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px; }
        .sem-head h3 { margin:0; font-size:18px; font-weight:650; }
        .sem-sub { color:var(--sem-muted); font-size:12px; margin-top:2px; }
        .sem-pill-ok { display:inline-block; border-radius:16px; padding:4px 10px; font-size:12px; font-weight:600; background:#eaf6ed; color:#18773b; }
        .dark .sem-pill-ok { background:#353a41; color:#62c462; }
        .sem-pill-err { display:inline-block; border-radius:16px; padding:4px 10px; font-size:12px; font-weight:600; background:#fdecea; color:#b42318; }
        .sem-form-grid { display:flex; flex-wrap:wrap; gap:10px 14px; align-items:flex-end; }
        .sem-survey-grid { display:flex; flex-wrap:wrap; gap:10px 14px; align-items:flex-end; margin-top:10px; padding:10px 12px; border-radius:7px; background:var(--sem-stripe); border:1px solid var(--sem-border); }
        .sem-adv-drawer { margin-top:10px; border:1px solid var(--sem-border); border-radius:7px; padding:6px 12px; }
        .sem-adv-drawer > summary { cursor:pointer; font-size:12px; font-weight:600; user-select:none; }
        .sem-confirm-box { margin-top:10px; padding:10px 12px; border-radius:6px; border:1px solid #f0ad4e; background:rgba(240,173,78,.12); font-size:12px; }
        .sem-members-box { margin-top:10px; padding:10px 12px; border-radius:7px; background:var(--sem-stripe); font-size:12px; }
        .sem-member-chip { display:inline-block; margin:3px 4px 3px 0; padding:2px 8px; border-radius:12px; background:var(--sem-chip-bg); color:var(--sem-chip-ink); font-size:11px; text-decoration:none!important; }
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
        .sem-device-table-wrap { margin-top:6px; max-height:340px; overflow:auto; border:1px solid var(--sem-border); border-radius:7px; background:var(--sem-card); }
        .sem-device-table { width:100%; font-size:12px; border-collapse:collapse; margin:0; }
        .sem-device-table thead th { position:sticky; top:0; z-index:1; background:var(--sem-card); padding:7px 10px; border-bottom:1px solid var(--sem-border); text-align:left; color:var(--sem-muted); font-size:11px; font-weight:600; white-space:nowrap; }
        .sem-device-table tbody td { padding:6px 10px; border-bottom:1px solid var(--sem-rule); vertical-align:middle; text-align:left; background:transparent; }
        .sem-device-table tbody tr:nth-child(even) td { background:var(--sem-stripe); }
        .sem-device-table tbody tr:hover td { background:var(--sem-hover); }
        .sem-device-table tbody tr:last-child td { border-bottom:0; }
        .sem-device-table .sem-device-pick-cell { width:30px; text-align:center; padding-right:4px; }
        .sem-device-table .sem-device-host { font-weight:600; color:var(--sem-ink); }
        .sem-device-table .sem-device-host a { color:inherit; text-decoration:none; }
        .sem-device-table .sem-device-host a:hover, .sem-device-table .sem-device-host a:focus-visible { color:#146bad; text-decoration:underline; outline:none; }
        .sem-device-table .sem-device-version, .sem-device-table .sem-device-uptime, .sem-device-table .sem-device-model, .sem-device-table .sem-device-lastjob { white-space:nowrap; }
        .sem-device-table .sem-device-loc { color:var(--sem-muted); }
        .sem-device-table th.sem-device-sort { cursor:pointer; user-select:none; }
        .sem-device-table th.sem-device-sort:hover, .sem-device-table th.sem-device-sort:focus-visible { color:var(--sem-ink); outline:none; }
        .sem-device-table th.sem-device-sort .sem-sort-indicator { display:inline-block; width:10px; margin-left:3px; color:var(--sem-muted); font-size:10px; }
        .sem-device-table th.sem-device-sort.is-asc .sem-sort-indicator::after { content:"▲"; color:#146bad; }
        .sem-device-table th.sem-device-sort.is-desc .sem-sort-indicator::after { content:"▼"; color:#146bad; }
        .sem-device-table .sem-device-maint { white-space:nowrap; }
        .sem-console-head { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; }
        .sem-tabs { display:flex; gap:6px; flex-wrap:wrap; }
        .sem-tabs button { padding:5px 11px; border-radius:6px; border:1px solid var(--sem-border); background:var(--sem-card); color:var(--sem-ink); font-size:12px; font-weight:600; cursor:pointer; }
        .sem-tabs button[aria-selected="true"] { background:var(--sem-chip-bg); color:var(--sem-chip-ink); border-color:#84baf2; }
        .sem-filter-bar { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin-top:10px; }
    </style>

    <div class="sem-card">
        <div class="sem-head">
            <div>
                <h3 style="margin:0"><a href="{{ route('semaphore.global', $activeProjectId > 0 ? ['project' => $activeProjectId] : []) }}" onclick="window.location.reload(); return false;" title="Reload Semaphore Automation" style="color:inherit;text-decoration:none">Semaphore Automation</a></h3>
                <div class="sem-sub">
                    Run allowlisted Ansible playbooks across LibreNMS Device Groups (up to {{ $maxGroupHosts }} hosts per batch)
                    @if($inventoryEnabled && !empty($canManage)) · Dynamic inventory feed enabled at <code>/plugin/semaphore/inventory</code> @endif
                </div>
            </div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                @if(count($projects) > 1)
                    <form method="GET" action="{{ route('semaphore.global') }}" class="form-inline" style="display:inline-flex;align-items:center;gap:6px">
                        <label for="sem-project-select" class="sr-only">Semaphore project</label>
                        <select id="sem-project-select" name="project" class="form-control input-sm" onchange="this.form.submit()" title="Switch Semaphore project">
                            @foreach($projects as $proj)
                                <option value="{{ $proj['id'] }}" @selected($proj['id'] === $activeProjectId)>Project: {{ $proj['name'] }}</option>
                            @endforeach
                        </select>
                    </form>
                @endif
                @if(!empty($lockHealth))
                    @php
                        $lhSt = (string) ($lockHealth['status'] ?? 'ok');
                        $lhCls = $lhSt === 'ok' ? 'sem-pill-ok' : ($lhSt === 'degraded' ? 'sem-badge sem-badge-warn' : 'sem-pill-err');
                    @endphp
                    <span class="{{ $lhCls }}" title="{{ $lockHealth['detail'] ?? '' }}">● Locks: {{ $lockHealth['backend'] ?? 'cache' }}</span>
                @endif
                @if((bool) config('semaphore.read_only_mode', false))
                    <span class="sem-badge sem-badge-warn" style="padding:4px 10px;font-size:12px" title="SEMAPHORE_READ_ONLY_MODE is enabled — playbook triggers and mutations are blocked">⚠ Read-Only Mode</span>
                @endif
                @if($apiReachable)
                    <span class="sem-pill-ok">● Semaphore API reachable</span>
                @else
                    <span class="sem-pill-err">● Semaphore API unavailable</span>
                @endif
            </div>
        </div>

        @if($apiReachable)
            @include('semaphore::hooks.kpi-strip', ['stats' => $stats ?? []])
        @endif
        @if(($runningCount ?? 0) > 0)
            <div class="alert alert-info" data-sem-running-banner style="margin-bottom:10px;padding:8px 12px;font-size:12px">
                <i class="fa fa-spinner fa-spin"></i> <strong>{{ $runningCount }} job{{ $runningCount === 1 ? '' : 's' }} currently running</strong> in this project.
            </div>
        @endif
        @if(!empty($warnings))
            <div class="alert alert-warning" data-sem-degraded-banner style="margin-bottom:10px;padding:8px 12px;font-size:12px">
                <strong>Degraded Semaphore API status:</strong> Some sections could not be loaded (empty tables may reflect an API or permission error rather than no data):
                <ul style="margin:4px 0 0 18px;padding:0">
                    @foreach($warnings as $sec => $msg)
                        <li><code>{{ $sec }}</code>: {{ $msg }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        @if($error !== null)
            <div class="alert alert-warning" style="margin-bottom:0">{{ $error }}</div>
        @elseif($canRun)
            @if(count($groups) === 0 && count($adhocDevices ?? []) === 0)
                <div class="alert alert-info" style="margin-bottom:0">No LibreNMS Device Groups or authorized devices are accessible to your account.</div>
            @elseif(count($templates) === 0)
                <div class="alert alert-info" style="margin-bottom:0">
                    <strong>No usable Semaphore templates in this project.</strong>
                    Check that templates exist in Semaphore, match <code>SEMAPHORE_ALLOWED_TEMPLATES</code> (if set), and have <strong>Allow override limit</strong> (Limit prompt) enabled in Semaphore's template settings.
                    @if(!empty($canManage)) <a href="{{ route('semaphore.settings') }}" style="margin-left:6px">Open Settings →</a> @endif
                </div>
            @else
                <div class="sem-tabs" style="margin-bottom:10px" role="group" aria-label="Target selection mode">
                    <button type="button" aria-selected="{{ count($groups) > 0 ? 'true' : 'false' }}" data-sem-target-mode="group" @if(count($groups) === 0) disabled @endif>LibreNMS Device Group ({{ count($groups) }})</button>
                    <button type="button" aria-selected="{{ count($groups) === 0 ? 'true' : 'false' }}" data-sem-target-mode="adhoc">Ad-hoc Switches ({{ count($adhocDevices ?? []) }})</button>
                </div>
                <form data-sem-run-form>
                    <div class="sem-form-grid">
                        <div class="form-group" style="margin-bottom:0;min-width:240px" data-sem-group-field @if(count($groups) === 0) hidden @endif>
                            <label for="sem-group" style="display:block;font-size:12px">LibreNMS Device Group</label>
                            <select id="sem-group" name="group_id" class="form-control input-sm" data-sem-group style="min-width:240px">
                                @foreach($groups as $grp)
                                    <option value="{{ $grp['id'] }}" data-group-name="{{ $grp['name'] }}">
                                        {{ $grp['name'] }} ({{ count($grp['members']) }} devices)
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group" style="margin-bottom:0;min-width:260px">
                            <label for="sem-template" style="display:block;font-size:12px">Ansible template</label>
                            <select id="sem-template" name="template_id" class="form-control input-sm" data-sem-template style="min-width:260px">
                                @foreach($templates as $tpl)
                                    <option value="{{ $tpl['id'] }}"
                                            data-requires-confirm="{{ $tpl['requiresConfirm'] ? '1' : '0' }}"
                                            data-safe-dry-run="{{ !empty($tpl['safeDryRun']) ? '1' : '0' }}"
                                            data-desc="{{ $tpl['description'] }}"
                                            data-playbook="{{ $tpl['playbook'] }}">
                                        {{ $tpl['name'] }}@if($tpl['requiresConfirm']) (confirm required)@endif
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group" style="margin-bottom:0">
                            <label for="sem-note" style="display:block;font-size:12px">Audit note (optional)</label>
                            <input id="sem-note" name="note" type="text" maxlength="140" class="form-control input-sm" placeholder="e.g. Monthly switch maintenance" style="width:220px">
                        </div>
                        <div class="form-group" style="margin-bottom:0">
                            <label for="sem-maint" style="display:block;font-size:12px">Maintenance mode</label>
                            @php $defMaint = (int) ($defaultMaintMinutes ?? 0); @endphp
                            <select id="sem-maint" name="maintenance_minutes" class="form-control input-sm" title="Silence LibreNMS alerts for selected hosts during upgrades/reboots">
                                <option value="0" @selected($defMaint === 0)>Alerts: Normal</option>
                                <option value="15" @selected($defMaint === 15)>Silence alerts: 15m</option>
                                <option value="30" @selected($defMaint === 30)>Silence alerts: 30m</option>
                                <option value="60" @selected($defMaint === 60)>Silence alerts: 60m</option>
                                <option value="120" @selected($defMaint === 120)>Silence alerts: 2h</option>
                            </select>
                        </div>
                        <div class="checkbox" style="margin:0 4px 5px">
                            <label style="font-size:12px" title="Skip switches that already have an active LibreNMS Scheduled Maintenance window"><input type="checkbox" name="exclude_in_maintenance" value="1" @checked(!empty($defaultExcludeInMaintenance))> Exclude in-maintenance</label>
                        </div>
                        <div class="checkbox" style="margin:0 4px 5px">
                            <label style="font-size:12px"><input type="checkbox" name="dry_run" value="1" data-sem-dry-run> Dry run (<code>--check</code>)</label>
                        </div>
                        <div class="checkbox" style="margin:0 4px 5px">
                            <label style="font-size:12px"><input type="checkbox" name="diff" value="1"> Diff (<code>--diff</code>)</label>
                        </div>
                        <div class="checkbox" style="margin:0 4px 5px">
                            <label style="font-size:12px"><input type="checkbox" name="debug" value="1" checked> Verbose</label>
                        </div>
                        <button type="button" class="btn btn-default btn-sm" data-sem-preflight-btn title="Run LibreNMS readiness checks before executing">
                            <i class="fa fa-check-square-o"></i> Pre-flight check
                        </button>
                        <button type="submit" class="btn btn-primary btn-sm" data-sem-submit>
                            <i class="fa fa-play"></i> Run on group
                        </button>
                    </div>
                    <div class="sem-sub" data-sem-tpl-meta style="margin-top:6px"></div>
                    <div class="sem-survey-grid" data-sem-survey-container hidden></div>
                    <details class="sem-adv-drawer">
                        <summary>Advanced run options (tags, skip-tags, Git branch)</summary>
                        <div class="sem-form-grid" style="margin-top:8px;padding-bottom:4px">
                            <div class="form-group" style="margin-bottom:0">
                                <label for="sem-tags" style="display:block;font-size:11px">Ansible tags (<code>--tags</code>)</label>
                                <input id="sem-tags" name="tags" type="text" maxlength="200" class="form-control input-sm" placeholder="e.g. backup,ntp" style="width:185px">
                            </div>
                            <div class="form-group" style="margin-bottom:0">
                                <label for="sem-skip-tags" style="display:block;font-size:11px">Skip tags (<code>--skip-tags</code>)</label>
                                <input id="sem-skip-tags" name="skip_tags" type="text" maxlength="200" class="form-control input-sm" placeholder="e.g. reboot" style="width:185px">
                            </div>
                            <div class="form-group" style="margin-bottom:0">
                                <label for="sem-branch" style="display:block;font-size:11px">Git branch override</label>
                                <input id="sem-branch" name="git_branch" type="text" maxlength="120" class="form-control input-sm" placeholder="Template default" style="width:170px">
                            </div>
                        </div>
                    </details>
                    <div class="sem-members-box" data-sem-group-preview @if(count($groups) === 0) hidden @endif></div>
                    <div class="sem-members-box" data-sem-adhoc-panel @if(count($groups) > 0) hidden @endif>
                        <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:8px">
                            <select class="form-control input-sm" data-sem-adhoc-os style="width:160px" aria-label="Filter by OS">
                                <option value="">All OS ({{ count($osList ?? []) }})</option>
                                @foreach(($osList ?? []) as $osItem)
                                    <option value="{{ $osItem }}">{{ $osItem }}</option>
                                @endforeach
                            </select>
                            <select class="form-control input-sm" data-sem-adhoc-loc style="width:180px" aria-label="Filter by Location">
                                <option value="">All Locations ({{ count($locationList ?? []) }})</option>
                                @foreach(($locationList ?? []) as $locItem)
                                    <option value="{{ $locItem }}">{{ $locItem }}</option>
                                @endforeach
                            </select>
                            <input type="search" class="form-control input-sm" data-sem-adhoc-search placeholder="Search hostname…" style="width:180px">
                            <button type="button" class="btn btn-default btn-xs" data-sem-adhoc-all>Select filtered</button>
                            <button type="button" class="btn btn-default btn-xs" data-sem-adhoc-none>Clear</button>
                            <button type="button" class="btn btn-default btn-xs" data-sem-adhoc-canary>Pick 1 canary</button>
                            <span class="sem-sub" data-sem-adhoc-count style="margin-left:auto"></span>
                        </div>
                        <div class="sem-device-table-wrap">
                            <table class="sem-device-table" aria-label="Ad-hoc switch list">
                                <thead>
                                    <tr>
                                        <th class="sem-device-pick-cell"><span class="sr-only">Select</span></th>
                                        <th class="sem-device-sort" data-sem-adhoc-sort="hostname" tabindex="0" aria-sort="none" title="Click to sort">Hostname<span class="sem-sort-indicator"></span></th>
                                        <th class="sem-device-sort" data-sem-adhoc-sort="hardware" tabindex="0" aria-sort="none" title="Click to sort">Model<span class="sem-sort-indicator"></span></th>
                                        <th class="sem-device-sort" data-sem-adhoc-sort="version" tabindex="0" aria-sort="none" title="Click to sort">Version<span class="sem-sort-indicator"></span></th>
                                        <th class="sem-device-sort" data-sem-adhoc-sort="uptime" tabindex="0" aria-sort="none" title="Click to sort">Uptime<span class="sem-sort-indicator"></span></th>
                                        <th class="sem-device-sort" data-sem-adhoc-sort="os" tabindex="0" aria-sort="none" title="Click to sort">OS<span class="sem-sort-indicator"></span></th>
                                        <th class="sem-device-sort" data-sem-adhoc-sort="location" tabindex="0" aria-sort="none" title="Click to sort">Location<span class="sem-sort-indicator"></span></th>
                                        <th class="sem-device-sort" data-sem-adhoc-sort="maintenance" tabindex="0" aria-sort="none" title="Click to sort">Maintenance<span class="sem-sort-indicator"></span></th>
                                        <th class="sem-device-sort" data-sem-adhoc-sort="last_job" tabindex="0" aria-sort="none" title="Click to sort">Last job<span class="sem-sort-indicator"></span></th>
                                    </tr>
                                </thead>
                                <tbody data-sem-adhoc-list></tbody>
                            </table>
                        </div>
                    </div>
                    <div class="sem-confirm-box" data-sem-confirm-box hidden>
                        <strong>Safety confirmation:</strong> This template matches a disruptive/upgrade keyword. Type <code data-sem-confirm-target></code> to confirm (or enable <em>Dry run</em>):
                        <input type="text" name="confirm_text" class="form-control input-sm" data-sem-confirm-input style="display:inline-block;width:220px;margin-left:8px">
                    </div>
                    <div class="sem-members-box" data-sem-preflight-panel hidden></div>
                    <div class="alert alert-success" data-sem-form-notice hidden style="margin:10px 0 0;padding:8px 12px;font-size:12px"></div>
                    <div class="alert alert-danger" data-sem-form-error hidden style="margin:10px 0 0;padding:8px 12px;font-size:12px"></div>
                </form>
                <script type="application/json" data-sem-groups-payload>@json($groups)</script>
                <script type="application/json" data-sem-adhoc-payload>@json($adhocDevices ?? [])</script>
                <script type="application/json" data-sem-templates-payload>@json($templates)</script>
            @endif
        @else
            <div class="alert alert-info" style="margin-bottom:0">Read-only access: you can view recent automation jobs, schedules, and console logs below, but only read-write/admin users can trigger or stop jobs.</div>
        @endif
    </div>

    {{-- Live Colored Console Output Viewer --}}
    <div class="sem-card" data-sem-log-panel hidden>
        <div class="sem-console-head">
            <div>
                <strong data-sem-log-title>Task output</strong>
                <span class="sem-badge sem-badge-muted" data-sem-log-status style="margin-left:6px">loading</span>
                <span class="sem-sub" data-sem-log-meta style="margin-left:8px"></span>
            </div>
            <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
                @if($canRun)
                    <button type="button" class="btn btn-warning btn-xs" data-sem-end-maint hidden title="End the auto-created LibreNMS maintenance window now and resume alerts"><i class="fa fa-bell"></i> End maintenance now</button>
                    <button type="button" class="btn btn-danger btn-xs" data-sem-stop hidden><i class="fa fa-stop"></i> Stop task</button>
                @endif
                <button type="button" class="btn btn-info btn-xs" data-sem-validate-btn hidden title="Compare before/after LibreNMS device health snapshot"><i class="fa fa-check-circle"></i> Validate after-state</button>
                <button type="button" class="btn btn-default btn-xs" data-sem-console-fullscreen title="Toggle full-screen console" aria-pressed="false"><i class="fa fa-expand"></i> Full screen</button>
                <button type="button" class="btn btn-default btn-xs" data-sem-copy-log>Copy log</button>
                <a href="#" class="btn btn-default btn-xs" data-sem-download-log hidden><i class="fa fa-download"></i> Download .log</a>
                <button type="button" class="btn btn-default btn-xs" data-sem-reports-btn hidden title="View per-switch report files, logs, transcripts and baselines from the runner"><i class="fa fa-folder-open"></i> Reports</button>
                <a href="#" target="_blank" rel="noopener noreferrer" class="btn btn-default btn-xs" data-sem-external hidden>Open in Semaphore</a>
                <button type="button" class="btn btn-default btn-xs" data-sem-close-log>Close</button>
            </div>
        </div>
        <div data-sem-recap-panel hidden style="margin-top:10px"></div>
        <div data-sem-validation-panel hidden style="margin-top:10px"></div>
        <div data-sem-reports-panel hidden style="margin-top:10px"></div>
        <div class="sem-console-tools">
            <input type="search" class="form-control input-sm" data-sem-log-search placeholder="Search in console output…" aria-label="Search console output" style="width:230px">
            <span class="sem-sub" data-sem-log-matches></span>
            <button type="button" class="btn btn-default btn-xs" data-sem-console-font-down title="Decrease console font size" aria-label="Decrease console font size">A−</button>
            <button type="button" class="btn btn-default btn-xs" data-sem-console-font-up title="Increase console font size" aria-label="Increase console font size">A+</button>
            <label style="font-size:12px;font-weight:normal;margin:0 0 0 auto;cursor:pointer">
                <input type="checkbox" data-sem-notify-done> Notify when done
            </label>
            <label style="font-size:12px;font-weight:normal;margin:0 0 0 10px;cursor:pointer">
                <input type="checkbox" data-sem-autoscroll checked> Auto-scroll
            </label>
        </div>
        <div class="sem-console" data-sem-console role="log" aria-live="polite">Waiting for output…</div>
            <div class="sem-console-resize" data-sem-console-resize role="separator" aria-orientation="horizontal" aria-label="Resize console height" title="Drag to resize console height (double-click to reset)" tabindex="0"></div>
    </div>

    {{-- Recent Jobs & Schedules --}}
    @if($apiReachable)
    <div class="sem-card">
        <div class="sem-head" style="margin-bottom:8px">
            <div>
                <h4 style="margin:0;font-size:14px;font-weight:650">Operations &amp; Campaigns</h4>
                <div class="sem-sub">Delegated workspace: switch between everyday automation, fleet campaigns, and administration</div>
            </div>
            <div class="btn-group btn-group-xs" role="group" aria-label="Workspace mode" data-sem-ops-mode-bar>
                <button type="button" class="btn btn-primary" data-sem-ops-mode="run">Run automation</button>
                <button type="button" class="btn btn-default" data-sem-ops-mode="campaigns">Deployment campaigns</button>
                @if(!empty($canManage))
                    <button type="button" class="btn btn-default" data-sem-ops-mode="admin">Administration</button>
                @endif
            </div>
        </div>
        <div class="sem-head" style="margin-bottom:4px">
            <div class="sem-tabs" role="tablist">
                <button type="button" role="tab" aria-selected="true" data-sem-history-tab="all" data-sem-tab-group="run">Recent jobs (<span data-sem-count-all>{{ count($recentTasks) }}</span>)</button>
                <button type="button" role="tab" aria-selected="false" data-sem-history-tab="rollouts" data-sem-tab-group="campaigns">Rolling deployments ({{ count($rollouts ?? []) }})</button>
                @php
                    $fwTotalPol = (int) ($firmwareReport['totalDevices'] ?? 0);
                    $fwLabel = $fwTotalPol > 0
                        ? 'Firmware compliance ('.number_format((float) ($firmwareReport['compliancePercent'] ?? 0), 0).'%)'
                        : 'Firmware compliance (not configured)';
                @endphp
                <button type="button" role="tab" aria-selected="false" data-sem-history-tab="firmware" data-sem-tab-group="campaigns">{{ $fwLabel }}</button>
                <button type="button" role="tab" aria-selected="false" data-sem-history-tab="approvals" data-sem-tab-group="campaigns">Approvals ({{ count(array_filter($approvals ?? [], static fn ($a) => ($a['status'] ?? '') === 'pending')) }})</button>
                <button type="button" role="tab" aria-selected="false" data-sem-history-tab="schedules" data-sem-tab-group="run">Schedules ({{ count($schedules) }})</button>
                <button type="button" role="tab" aria-selected="false" data-sem-history-tab="events" data-sem-tab-group="run">Activity ({{ count($events ?? []) }})</button>
                @if(!empty($canManage))
                    <button type="button" role="tab" aria-selected="false" data-sem-history-tab="manage-templates" data-sem-tab-group="admin">Manage templates ({{ count($templates) }})</button>
                @endif
                <button type="button" role="tab" aria-selected="false" data-sem-history-tab="project-info" data-sem-tab-group="admin">Project info</button>
                @if(!empty($canManage))
                    <button type="button" class="btn btn-default btn-xs" data-sem-refresh-history title="Refresh job history" aria-label="Refresh job history"><i class="fa fa-refresh" aria-hidden="true"></i></button>
                @endif
            </div>
        </div>
        <script>
        (function(){
            const bar = document.querySelector('[data-sem-ops-mode-bar]');
            if (!bar) return;
            const applyMode = (mode) => {
                bar.querySelectorAll('[data-sem-ops-mode]').forEach(b => {
                    const active = b.dataset.semOpsMode === mode;
                    b.classList.toggle('btn-primary', active);
                    b.classList.toggle('btn-default', !active);
                });
                let firstVisible = null;
                document.querySelectorAll('[data-sem-tab-group]').forEach(tab => {
                    const show = tab.dataset.semTabGroup === mode;
                    tab.hidden = !show;
                    if (show && !firstVisible) firstVisible = tab;
                });
                if (firstVisible) firstVisible.click();
            };
            bar.querySelectorAll('[data-sem-ops-mode]').forEach(btn => {
                btn.addEventListener('click', () => applyMode(btn.dataset.semOpsMode));
            });
        })();
        </script>

        <div class="sem-filter-bar" data-sem-history-filters>
            <div class="btn-group btn-group-xs" role="group" aria-label="Filter jobs by status">
                <button type="button" class="btn btn-primary" data-sem-status-filter="all">All</button>
                <button type="button" class="btn btn-default" data-sem-status-filter="running">Running</button>
                <button type="button" class="btn btn-default" data-sem-status-filter="success">Success</button>
                <button type="button" class="btn btn-default" data-sem-status-filter="failed">Failed</button>
            </div>
            <input type="search" class="form-control input-sm" data-sem-history-search aria-label="Filter jobs" placeholder="Filter jobs…" style="width:200px">
        </div>

        <div data-sem-history-pane="all">
            @if(count($recentTasks) === 0)
                <p class="text-muted" style="margin:10px 0 0">No recent tasks reported by Semaphore.</p>
            @else
                <div class="table-responsive">
                    <table class="sem-table">
                        <thead>
                            <tr>
                                <th>Task</th>
                                <th>Template</th>
                                <th>Status</th>
                                <th>Limit</th>
                                <th>Message</th>
                                <th>Created</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody data-sem-history-tbody="all">
                            @foreach($recentTasks as $task)
                                @php
                                    $st = (string) $task['status'];
                                    $stBucket = in_array($st, ['running', 'waiting'], true) ? 'running' : ($st === 'success' ? 'success' : (in_array($st, ['error', 'failed', 'stopped'], true) ? 'failed' : 'other'));
                                @endphp
                                <tr data-sem-job-row
                                    data-sem-job-status="{{ $stBucket }}"
                                    data-sem-job-text="{{ strtolower('#'.$task['id'].' '.$task['template_name'].' '.$task['limit'].' '.$task['message']) }}">
                                    <td><code>#{{ $task['id'] }}</code></td>
                                    <td>
                                        <strong>{{ $task['template_name'] }}</strong>
                                        @if(!empty($task['dry_run']))<span class="sem-badge sem-badge-warn" style="margin-left:4px">dry-run</span>@endif
                                        @if(!empty($task['diff']))<span class="sem-badge sem-badge-muted" style="margin-left:4px">diff</span>@endif
                                    </td>
                                    <td><span class="sem-badge {{ $statusBadge($st) }}">{{ $st }}</span></td>
                                    <td><code>{{ $task['limit'] !== '' ? $task['limit'] : 'all' }}</code></td>
                                    <td>{{ $task['message'] !== '' ? $task['message'] : '—' }}</td>
                                    <td class="text-nowrap">{{ $task['created'] !== '' ? str_replace(['T', 'Z'], [' ', ' UTC'], substr($task['created'], 0, 19)) : '—' }}</td>
                                    <td>
                                        <button type="button" class="btn btn-default btn-xs" data-sem-view-task="{{ $task['id'] }}" data-sem-task-label="#{{ $task['id'] }} · {{ $task['template_name'] }}">View log</button>
                                        @if(!empty($task['url']))
                                            <a href="{{ $task['url'] }}" target="_blank" rel="noopener noreferrer" class="btn btn-default btn-xs">Semaphore</a>
                                        @endif
                                        @if($canRun)
                                            <button type="button" class="btn btn-link btn-xs" style="color:#b42318;padding:0 4px" data-sem-delete-task="{{ $task['id'] }}" title="Delete task from Semaphore history">&times;</button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        @include('semaphore::hooks.rollouts-pane', ['rollouts' => $rollouts ?? [], 'groups' => $groups, 'templates' => $templates, 'canRun' => $canRun, 'activeProjectId' => $activeProjectId])
        @include('semaphore::hooks.firmware-pane', ['firmwareReport' => $firmwareReport ?? [], 'firmwarePolicies' => $firmwarePolicies ?? [], 'templates' => $templates, 'canRun' => $canRun, 'canApprove' => !empty($canApprove), 'activeProjectId' => $activeProjectId])
        @include('semaphore::hooks.approvals-pane', ['approvals' => $approvals ?? [], 'canApprove' => !empty($canApprove)])
        @include('semaphore::hooks.schedules-pane', ['schedules' => $schedules, 'templates' => $templates, 'canRun' => $canRun])
        @include('semaphore::hooks.events-pane', ['events' => $events ?? []])
        @if(!empty($canManage))
            @include('semaphore::hooks.manage-templates', ['templates' => $templates, 'views' => $views ?? [], 'projectInfo' => $projectInfo, 'canManage' => !empty($canManage)])
        @endif
        @include('semaphore::hooks.project-info', ['projectInfo' => $projectInfo, 'templates' => $templates, 'canRun' => $canRun, 'canManage' => !empty($canManage), 'canManageUsers' => !empty($canManageUsers), 'syncGroups' => $syncGroups ?? [], 'activeProjectId' => $activeProjectId])
    </div>
    @endif
</div>
@include('semaphore::hooks.task-script')
@endsection
