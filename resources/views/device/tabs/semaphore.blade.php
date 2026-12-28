@extends('layouts.librenmsv1')

@section('content')
<x-device.page :device="$device">
@php
    $canRun = !empty($data['canRun']);
    $canManage = !empty($data['canManage']);
    $canManageUsers = !empty($data['canManageUsers']);
    $inMaintenance = !empty($data['inMaintenance']);
    $defaultMaintMinutes = (int) ($data['defaultMaintMinutes'] ?? 0);
    $syncGroups = $data['syncGroups'] ?? [];
    $targetHost = $data['targetHost'] ?? null;
    $deviceOs = (string) ($data['deviceOs'] ?? '');
    $projects = $data['projects'] ?? [];
    $activeProjectId = (int) ($data['activeProjectId'] ?? 0);
    $templates = $data['templates'] ?? [];
    $compatibleTemplates = array_values(array_filter(
        $templates,
        static fn (array $t): bool => ! array_key_exists('compatible', $t) || ! empty($t['compatible'])
    ));
    $deviceTasks = $data['deviceTasks'] ?? [];
    $allTasks = $data['allTasks'] ?? [];
    $schedules = $data['schedules'] ?? [];
    $views = $data['views'] ?? [];
    $events = $data['events'] ?? [];
    $projectInfo = $data['projectInfo'] ?? ['repositories' => [], 'inventories' => [], 'environments' => [], 'keys' => [], 'integrations' => []];
    $stats = $data['stats'] ?? ['total' => 0, 'success' => 0, 'failed' => 0, 'running' => 0, 'successRate' => null, 'activeSchedules' => 0, 'totalSchedules' => 0];
    $runningCount = (int) ($data['runningCount'] ?? 0);
    $warnings = is_array($data['warnings'] ?? null) ? $data['warnings'] : [];
    $apiReachable = !empty($data['apiReachable']);
    $error = $data['error'] ?? null;
    $hasOsMatch = false;
    foreach ($compatibleTemplates as $t) {
        if (!empty($t['matchesOs'])) {
            $hasOsMatch = true;
            break;
        }
    }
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
<div class="row sem-wrap"
     data-sem-root
     data-sem-mode="device"
     data-sem-device-id="{{ $device->device_id }}"
     data-sem-project-id="{{ $activeProjectId }}"
     data-sem-target-name="{{ $device->hostname }}"
     data-sem-run-url="{{ route('semaphore.device.run', ['device' => $device->device_id]) }}"
     data-sem-preflight-url="{{ route('semaphore.preflight') }}"
     data-sem-validate-url-template="{{ route('semaphore.tasks.validate', ['task' => 999999]) }}"
     data-sem-rediscover-url="{{ route('semaphore.device.rediscover', ['device' => $device->device_id]) }}"
     data-sem-end-maint-url-template="{{ route('semaphore.maintenance.end', ['schedule' => 999999]) }}"
     data-sem-history-url="{{ route('semaphore.history', ['device' => $device->device_id]) }}"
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
     data-sem-tpl-tasks-url-template="{{ route('semaphore.templates.tasks', ['template' => 999999]) }}"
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
    </style>

    <div class="col-md-12">
        <div class="sem-card">
            <div class="sem-head">
                <div>
                    <h3>Semaphore Automation — {{ $device->hostname }}</h3>
                    <div class="sem-sub">
                        Ansible target: <code>{{ $targetHost ?? 'unavailable' }}</code>
                        @if($deviceOs !== '') · OS: <code>{{ $deviceOs }}</code> @endif
                        @if(!$canRun) · Read-only access (history &amp; logs only) @endif
                    </div>
                </div>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    @if(count($projects) > 1)
                        <form method="GET" action="{{ route('device.semaphore', ['device' => $device->device_id]) }}" class="form-inline" style="display:inline-flex;align-items:center;gap:6px">
                            <label for="sem-project-select" class="sr-only">Semaphore project</label>
                            <select id="sem-project-select" name="project" class="form-control input-sm" onchange="this.form.submit()" title="Switch Semaphore project">
                                @foreach($projects as $proj)
                                    <option value="{{ $proj['id'] }}" @selected($proj['id'] === $activeProjectId)>Project: {{ $proj['name'] }}</option>
                                @endforeach
                            </select>
                        </form>
                    @endif
                    <a href="{{ route('semaphore.global', $activeProjectId > 0 ? ['project' => $activeProjectId] : []) }}" class="btn btn-default btn-sm"><i class="fa fa-object-group"></i> Group runner &amp; jobs</a>
                    @if($inMaintenance)
                        <span class="sem-badge sem-badge-warn" style="padding:4px 10px;font-size:12px" title="This device is currently covered by an active LibreNMS Scheduled Maintenance window"><i class="fa fa-wrench"></i> In LibreNMS Maintenance</span>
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

            @if($apiReachable && (int) ($stats['total'] ?? 0) > 0)
                @include('semaphore::hooks.kpi-strip', ['stats' => $stats])
            @elseif($apiReachable)
                <div class="sem-sub" style="margin-bottom:10px" data-sem-kpi-empty>No runs yet on this device · {{ (int) ($stats['activeSchedules'] ?? 0) }} active of {{ (int) ($stats['totalSchedules'] ?? 0) }} schedules</div>
            @endif
            @if($runningCount > 0)
                <div class="alert alert-info" data-sem-running-banner style="margin-bottom:10px;padding:8px 12px;font-size:12px">
                    <i class="fa fa-spinner fa-spin"></i> <strong>{{ $runningCount }} job{{ $runningCount === 1 ? '' : 's' }} currently running</strong> on {{ $device->hostname }}.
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
            @elseif($canRun && $targetHost !== null)
                @if(count($templates) === 0)
                    <div class="alert alert-info" style="margin-bottom:0">
                        <strong>No usable Semaphore templates in this project.</strong>
                        Check that templates exist in Semaphore, match <code>SEMAPHORE_ALLOWED_TEMPLATES</code> (if set), and have <strong>Allow override limit</strong> (Limit prompt) enabled in Semaphore's template settings.
                        @if(!empty($canManage)) <a href="{{ route('semaphore.settings') }}" style="margin-left:6px">Open Settings →</a> @endif
                    </div>
                @elseif(count($compatibleTemplates) === 0)
                    <div class="alert alert-info" style="margin-bottom:0">
                        <strong>No compatible Semaphore templates for this device.</strong>
                        OS: <code>{{ $device->os }}</code> · Hardware model: <code>{{ $device->hardware ?: 'unknown' }}</code>.
                        Incompatible templates are hidden based on template OS/model policies.
                    </div>
                @else
                    {{-- Semaphore Views filter pills --}}
                    @if(count($views) > 0)
                        <div class="sem-tabs" style="margin-bottom:10px" role="group" aria-label="Filter templates by Semaphore view">
                            <button type="button" aria-selected="true" data-sem-view-filter="all">All views</button>
                            @foreach($views as $v)
                                <button type="button" aria-selected="false" data-sem-view-filter="{{ $v['id'] }}">{{ $v['title'] }}</button>
                            @endforeach
                        </div>
                    @endif

                    {{-- Semaphore-style Template Cards --}}
                    <div class="sem-tpl-toolbar">
                        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                            <input type="search" class="form-control input-sm" data-sem-tpl-search placeholder="Filter templates…" aria-label="Filter templates" style="width:210px">
                            @if($hasOsMatch)
                                <label style="font-size:12px;font-weight:normal;margin:0;cursor:pointer">
                                    <input type="checkbox" data-sem-os-only> Only {{ $deviceOs }} matches
                                </label>
                            @endif
                        </div>
                        <span class="sem-sub">{{ count($compatibleTemplates) }} template{{ count($compatibleTemplates) === 1 ? '' : 's' }} available</span>
                    </div>

                    <div class="sem-tpl-grid" data-sem-tpl-grid>
                        @foreach($compatibleTemplates as $tpl)
                            @php
                                $hasReqSurvey = false;
                                foreach (($tpl['surveyVars'] ?? []) as $sv) {
                                    if (!empty($sv['required'])) {
                                        $hasReqSurvey = true;
                                        break;
                                    }
                                }
                            @endphp
                            <div class="sem-tpl-card"
                                 data-sem-tpl-card="{{ $tpl['id'] }}"
                                 data-sem-tpl-text="{{ strtolower($tpl['name'].' '.$tpl['description'].' '.$tpl['playbook']) }}"
                                 data-sem-tpl-os="{{ !empty($tpl['matchesOs']) ? '1' : '0' }}"
                                 data-sem-tpl-view="{{ (int) ($tpl['view_id'] ?? 0) }}">
                                <div>
                                    <div class="sem-tpl-title">
                                        <span>{{ $tpl['name'] }}</span>
                                        @if(!empty($tpl['deviceLastStatus']))
                                            <span class="sem-badge {{ $statusBadge((string) $tpl['deviceLastStatus']) }}">{{ $tpl['deviceLastStatus'] }}</span>
                                        @endif
                                    </div>
                                    <div class="sem-tpl-desc" style="margin-top:4px">
                                        @if($tpl['playbook'] !== '')<code>{{ $tpl['playbook'] }}</code>@endif
                                        @if($tpl['description'] !== '') · {{ \Illuminate\Support\Str::limit($tpl['description'], 80) }}@endif
                                    </div>
                                    <div style="margin-top:5px;display:flex;gap:4px;flex-wrap:wrap">
                                        @php
                                            $rLvl = (string) ($tpl['riskLevel'] ?? 'low');
                                            $rLbl = (string) ($tpl['riskLabel'] ?? 'Low');
                                            $rCls = match ($rLvl) {
                                                'read_only' => 'sem-badge-ok',
                                                'low' => 'sem-badge-run',
                                                'medium' => 'sem-badge-warn',
                                                'high', 'critical' => 'sem-badge-err',
                                                default => 'sem-badge-muted',
                                            };
                                            $polOs = is_array($tpl['policy']['supported_os'] ?? null) ? $tpl['policy']['supported_os'] : [];
                                            $polModels = is_array($tpl['policy']['supported_models'] ?? null) ? $tpl['policy']['supported_models'] : [];
                                        @endphp
                                        <span class="sem-badge {{ $rCls }}" title="Template risk level">{{ $rLbl }}</span>
                                        @if($polOs !== [])<span class="sem-badge sem-badge-os">OS: {{ implode(', ', $polOs) }}</span>@endif
                                        @if($polModels !== [])<span class="sem-badge sem-badge-muted">Models: {{ implode(', ', array_slice($polModels, 0, 3)) }}</span>@endif
                                        @if(!empty($tpl['matchesOs']))<span class="sem-badge sem-badge-os">{{ $deviceOs }} match</span>@endif
                                        @if(count($tpl['surveyVars'] ?? []) > 0)<span class="sem-badge sem-badge-muted">{{ count($tpl['surveyVars']) }} survey var{{ count($tpl['surveyVars']) === 1 ? '' : 's' }}</span>@endif
                                        @if(!empty($tpl['requiresConfirm']))<span class="sem-badge sem-badge-warn">confirm</span>@endif
                                    </div>
                                </div>
                                <div class="sem-tpl-actions">
                                    <button type="button" class="btn btn-primary btn-xs" data-sem-select-tpl="{{ $tpl['id'] }}">Select</button>
                                    @if(!$hasReqSurvey)
                                        <button type="button" class="btn btn-default btn-xs" data-sem-quick-dry="{{ $tpl['id'] }}" title="Immediately run with --check (dry run)">Quick dry run</button>
                                    @endif
                                    <button type="button" class="btn btn-default btn-xs" data-sem-inspect-tpl="{{ $tpl['id'] }}" title="Inspect template details and recent runs">Inspect</button>
                                </div>
                            </div>
                        @endforeach
                    </div>

                    {{-- Full Task Runner Form --}}
                    <form data-sem-run-form>
                        <div class="sem-form-grid">
                            <div class="form-group" style="margin-bottom:0;min-width:260px">
                                <label for="sem-template" style="display:block;font-size:12px">Selected template</label>
                                <select id="sem-template" name="template_id" class="form-control input-sm" data-sem-template style="min-width:260px">
                                    @foreach($compatibleTemplates as $tpl)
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
                                <input id="sem-note" name="note" type="text" maxlength="140" class="form-control input-sm" placeholder="e.g. Scheduled OS upgrade" style="width:220px">
                            </div>
                            <div class="form-group" style="margin-bottom:0">
                                <label for="sem-maint" style="display:block;font-size:12px">Maintenance mode</label>
                                <select id="sem-maint" name="maintenance_minutes" class="form-control input-sm" title="Silence LibreNMS alerts for this switch during upgrades/reboots">
                                    <option value="0" @selected($defaultMaintMinutes === 0)>Alerts: Normal</option>
                                    <option value="15" @selected($defaultMaintMinutes === 15)>Silence alerts: 15m</option>
                                    <option value="30" @selected($defaultMaintMinutes === 30)>Silence alerts: 30m</option>
                                    <option value="60" @selected($defaultMaintMinutes === 60)>Silence alerts: 60m</option>
                                    <option value="120" @selected($defaultMaintMinutes === 120)>Silence alerts: 2h</option>
                                </select>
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
                                <i class="fa fa-play"></i> Run on {{ $device->hostname }}
                            </button>
                        </div>
                        <div class="sem-sub" data-sem-tpl-meta style="margin-top:6px"></div>

                        {{-- Dynamic Survey Variables --}}
                        <div class="sem-survey-grid" data-sem-survey-container hidden></div>

                        {{-- Advanced Run Options --}}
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

                        <div class="sem-confirm-box" data-sem-confirm-box hidden>
                            <strong>Safety confirmation:</strong> This template matches a disruptive/upgrade keyword. Type <code>{{ $device->hostname }}</code> to confirm (or enable <em>Dry run</em>):
                            <input type="text" name="confirm_text" class="form-control input-sm" data-sem-confirm-input placeholder="{{ $device->hostname }}" style="display:inline-block;width:220px;margin-left:8px">
                        </div>
                        <div class="sem-members-box" data-sem-preflight-panel hidden></div>
                        <div class="alert alert-success" data-sem-form-notice hidden style="margin:10px 0 0;padding:8px 12px;font-size:12px"></div>
                        <div class="alert alert-danger" data-sem-form-error hidden style="margin:10px 0 0;padding:8px 12px;font-size:12px"></div>
                    </form>
                    @php
                        $safeProjectInfo = [
                            'repositories' => array_map(static fn ($r) => ['id' => (int) ($r['id'] ?? 0), 'name' => (string) ($r['name'] ?? '')], $projectInfo['repositories'] ?? []),
                            'inventories' => array_map(static fn ($r) => ['id' => (int) ($r['id'] ?? 0), 'name' => (string) ($r['name'] ?? '')], $projectInfo['inventories'] ?? []),
                            'environments' => array_map(static fn ($r) => ['id' => (int) ($r['id'] ?? 0), 'name' => (string) ($r['name'] ?? '')], $projectInfo['environments'] ?? []),
                        ];
                    @endphp
                    <script type="application/json" data-sem-templates-payload>@json($templates)</script>
                    <script type="application/json" data-sem-project-info-payload>@json($safeProjectInfo)</script>
                @endif
            @elseif(!$canRun)
                <div class="alert alert-info" style="margin-bottom:0">You have read-only access to this device. You can inspect job history, schedules, and console logs below, but only read-write/admin users can trigger or stop Ansible jobs.</div>
            @else
                <div class="alert alert-warning" style="margin-bottom:0">This device has no valid hostname or IP target for Ansible <code>--limit</code>.</div>
            @endif
        </div>

        {{-- Template Inspector & Per-Template History --}}
        <div class="sem-card" data-sem-inspector-panel hidden>
            <div class="sem-console-head">
                <div>
                    <strong data-sem-inspector-title>Template details</strong>
                    <span class="sem-sub" data-sem-inspector-meta style="margin-left:8px"></span>
                </div>
                <button type="button" class="btn btn-default btn-xs" data-sem-inspector-close>Close</button>
            </div>
            <div class="sem-sub" data-sem-inspector-links style="margin-top:8px"></div>
            <div class="table-responsive" style="margin-top:8px">
                <table class="sem-table">
                    <thead>
                        <tr>
                            <th>Task</th>
                            <th>Status</th>
                            <th>Limit</th>
                            <th>Message</th>
                            <th>Created</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody data-sem-inspector-tbody></tbody>
                </table>
            </div>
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
                        <button type="button" class="btn btn-success btn-xs" data-sem-rediscover hidden title="Schedule LibreNMS discovery now to refresh OS/firmware details"><i class="fa fa-refresh"></i> Force LibreNMS discovery</button>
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

        {{-- History & Schedules --}}
        @if($apiReachable)
        <div class="sem-card">
            <div class="sem-head" style="margin-bottom:4px">
                <div>
                    <h4 style="margin:0;font-size:14px;font-weight:650">Activity &amp; Schedules</h4>
                    <div class="sem-sub">Inspect job logs, re-run past jobs, or manage Semaphore schedules</div>
                </div>
                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                    <div class="sem-tabs" role="tablist" aria-label="Automation history sections">
                        <button type="button" role="tab" aria-selected="true" aria-controls="sem-pane-device" data-sem-history-tab="device">This device (<span data-sem-count-device>{{ count($deviceTasks) }}</span>)</button>
                        <button type="button" role="tab" aria-selected="false" aria-controls="sem-pane-all" data-sem-history-tab="all">All recent jobs (<span data-sem-count-all>{{ count($allTasks) }}</span>)</button>
                        <button type="button" role="tab" aria-selected="false" aria-controls="sem-pane-schedules" data-sem-history-tab="schedules">Schedules ({{ count($schedules) }})</button>
                        <button type="button" role="tab" aria-selected="false" aria-controls="sem-pane-events" data-sem-history-tab="events">Activity ({{ count($events) }})</button>
                        @if($canManage)
                            <button type="button" role="tab" aria-selected="false" aria-controls="sem-pane-manage-templates" data-sem-history-tab="manage-templates">Manage templates ({{ count($templates) }})</button>
                            <button type="button" role="tab" aria-selected="false" aria-controls="sem-pane-project-info" data-sem-history-tab="project-info">Project info</button>
                        @endif
                    </div>
                    <button type="button" class="btn btn-default btn-xs" data-sem-refresh-history title="Refresh job history" aria-label="Refresh job history"><i class="fa fa-refresh" aria-hidden="true"></i></button>
                </div>
            </div>

            <div class="sem-filter-bar" data-sem-history-filters>
                <div class="btn-group btn-group-xs" role="group" aria-label="Filter jobs by status">
                    <button type="button" class="btn btn-primary" data-sem-status-filter="all">All</button>
                    <button type="button" class="btn btn-default" data-sem-status-filter="running">Running</button>
                    <button type="button" class="btn btn-default" data-sem-status-filter="success">Success</button>
                    <button type="button" class="btn btn-default" data-sem-status-filter="failed">Failed</button>
                </div>
                <input type="search" class="form-control input-sm" data-sem-history-search aria-label="Filter jobs" placeholder="Filter jobs…" style="width:200px">
            </div>

            @foreach(['device' => $deviceTasks, 'all' => $allTasks] as $tabKey => $rows)
                <div data-sem-history-pane="{{ $tabKey }}" @if($tabKey !== 'device') hidden @endif>
                    @if(count($rows) === 0)
                        <p class="text-muted" style="margin:12px 0 2px">No matching Semaphore tasks found in recent history.</p>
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
                                <tbody data-sem-history-tbody="{{ $tabKey }}">
                                    @foreach($rows as $task)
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
                                                @if($canRun && (int) $task['template_id'] > 0)
                                                    @php
                                                        $replayJson = json_encode([
                                                            'template_id' => (int) $task['template_id'],
                                                            'dry_run' => !empty($task['dry_run']),
                                                            'diff' => !empty($task['diff']),
                                                            'debug' => !empty($task['debug']),
                                                            'tags' => (string) ($task['tags'] ?? ''),
                                                            'skip_tags' => (string) ($task['skip_tags'] ?? ''),
                                                            'git_branch' => (string) ($task['git_branch'] ?? ''),
                                                            'survey' => is_array($task['survey'] ?? null) ? $task['survey'] : [],
                                                        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                                                    @endphp
                                                    <button type="button" class="btn btn-default btn-xs" data-sem-rerun-tpl="{{ $task['template_id'] }}" data-sem-rerun-params="{{ $replayJson }}" title="Load this template and its run parameters into the runner above">Re-run</button>
                                                @endif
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
            @endforeach

            @include('semaphore::hooks.schedules-pane', ['schedules' => $schedules, 'templates' => $templates, 'canRun' => $canRun])
            @include('semaphore::hooks.events-pane', ['events' => $events])
            @if($canManage)
                @include('semaphore::hooks.manage-templates', ['templates' => $templates, 'views' => $views, 'projectInfo' => $projectInfo, 'canManage' => $canManage])
            @endif
            @include('semaphore::hooks.project-info', ['projectInfo' => $projectInfo, 'templates' => $templates, 'canRun' => $canRun, 'canManage' => $canManage, 'canManageUsers' => $canManageUsers, 'syncGroups' => $syncGroups, 'activeProjectId' => $activeProjectId])
        </div>
        @endif
    </div>
</div>
@include('semaphore::hooks.task-script')
</x-device.page>
@endsection
