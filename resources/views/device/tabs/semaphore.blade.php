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
     data-sem-evaluate-url="{{ route('semaphore.evaluate') }}"
     data-sem-approvals-url="{{ route('semaphore.approvals.store') }}"
     data-sem-validate-url-template="{{ route('semaphore.tasks.validate', ['task' => 999999]) }}"
     data-sem-oxidized-diff-url-template="{{ route('semaphore.tasks.oxidized_diff', ['task' => 999999]) }}"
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
    @include('semaphore::hooks.styles')

    <div class="col-md-12">
        <div class="sem-card">
            <div class="sem-head">
                <div>
                    <h3><i class="fa fa-cogs sem-head-icon" aria-hidden="true"></i>Semaphore Automation</h3>
                    <div class="sem-sub sem-meta">
                        <span>Ansible target <code>{{ $targetHost ?? 'unavailable' }}</code></span>
                        @if($deviceOs !== '')<span class="sem-badge sem-badge-os">{{ $deviceOs }}</span>@endif
                        @if(!empty($device->hardware))<span class="sem-badge sem-badge-muted">{{ $device->hardware }}</span>@endif
                        @if(!$canRun)<span>· Read-only access (history &amp; logs only)</span>@endif
                    </div>
                </div>
                <div class="sem-head-actions">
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
                        <span class="sem-pill-ok"><span class="sem-dot" aria-hidden="true"></span>Semaphore API reachable</span>
                    @else
                        <span class="sem-pill-err"><span class="sem-dot" aria-hidden="true"></span>Semaphore API unavailable</span>
                    @endif
                </div>
            </div>

            @if($apiReachable && (int) ($stats['total'] ?? 0) > 0)
                @include('semaphore::hooks.kpi-strip', ['stats' => $stats])
            @elseif($apiReachable)
                <div class="sem-kpi-empty" data-sem-kpi-empty><i class="fa fa-history" aria-hidden="true"></i> No runs yet on this device · {{ (int) ($stats['activeSchedules'] ?? 0) }} active of {{ (int) ($stats['totalSchedules'] ?? 0) }} schedules</div>
            @endif
            @if($runningCount > 0)
                <div class="sem-banner sem-banner-run" data-sem-running-banner role="status">
                    <span class="sem-dot is-live" aria-hidden="true"></span> <strong>{{ $runningCount }} job{{ $runningCount === 1 ? '' : 's' }} currently running</strong> on {{ $device->hostname }}.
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
                    <div class="sem-empty">
                        <div class="sem-empty-icon"><i class="fa fa-file-code-o" aria-hidden="true"></i></div>
                        <div>
                            <div class="sem-empty-title">No usable Semaphore templates in this project</div>
                            <div class="sem-empty-body">
                                A template shows up here when:
                                <ul>
                                    <li>it exists in the selected Semaphore project, and</li>
                                    <li>it matches <code>SEMAPHORE_ALLOWED_TEMPLATES</code> (if set).</li>
                                </ul>
                                To run it, also enable <strong>Allow override limit</strong> (the Limit prompt) in its Semaphore settings.
                            </div>
                            @if(!empty($canManage))<div class="sem-empty-action"><a href="{{ route('semaphore.settings') }}" class="btn btn-default btn-xs"><i class="fa fa-sliders"></i> Open Settings</a></div>@endif
                        </div>
                    </div>
                @elseif(count($compatibleTemplates) === 0)
                    <div class="sem-empty">
                        <div class="sem-empty-icon"><i class="fa fa-filter" aria-hidden="true"></i></div>
                        <div>
                            <div class="sem-empty-title">No compatible Semaphore templates for this device</div>
                            <div class="sem-empty-body">
                                OS <code>{{ $device->os }}</code> · Hardware model <code>{{ $device->hardware ?: 'unknown' }}</code>.
                                Templates whose OS/model policy doesn't match this device are hidden.
                            </div>
                        </div>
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
                                 data-sem-risk="{{ (string) ($tpl['riskLevel'] ?? 'low') }}"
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
                                    <div class="sem-tpl-tags">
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
                        <div data-sem-review-panel hidden></div>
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
                    <button type="button" class="btn btn-info btn-xs" data-sem-validate-btn hidden title="Compare before/after LibreNMS device health snapshot"><i class="fa fa-check-circle"></i> Re-validate now</button>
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
            <div data-sem-poll-banner hidden style="margin-top:8px"></div>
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
                                        <th>Impact</th>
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
                                            $valBadge = is_array($task['validation_badge'] ?? null) ? $task['validation_badge'] : null;
                                        @endphp
                                        <tr data-sem-job-row
                                            data-sem-job-status="{{ $stBucket }}"
                                            data-sem-job-text="{{ strtolower('#'.$task['id'].' '.$task['template_name'].' '.$task['limit'].' '.$task['message'].' '.($valBadge['label'] ?? '')) }}">
                                            <td><code>#{{ $task['id'] }}</code></td>
                                            <td>
                                                <strong>{{ $task['template_name'] }}</strong>
                                                @if(!empty($task['dry_run']))<span class="sem-badge sem-badge-warn" style="margin-left:4px">dry-run</span>@endif
                                                @if(!empty($task['diff']))<span class="sem-badge sem-badge-muted" style="margin-left:4px">diff</span>@endif
                                            </td>
                                            <td data-sem-status-cell><span class="sem-badge {{ $statusBadge($st) }}">{{ $st }}</span></td>
                                            <td>
                                                @if($valBadge !== null)
                                                    <span class="sem-badge {{ $valBadge['badgeClass'] }}" data-sem-impact-badge="{{ $valBadge['key'] }}">{{ $valBadge['label'] }}</span>
                                                @else
                                                    <span class="text-muted">—</span>
                                                @endif
                                            </td>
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
