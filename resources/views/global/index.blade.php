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
     data-sem-evaluate-url="{{ route('semaphore.evaluate') }}"
     data-sem-approvals-url="{{ route('semaphore.approvals.store') }}"
     data-sem-validate-url-template="{{ route('semaphore.tasks.validate', ['task' => 999999]) }}"
     data-sem-oxidized-diff-url-template="{{ route('semaphore.tasks.oxidized_diff', ['task' => 999999]) }}"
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
    @include('semaphore::hooks.styles')

    <div class="sem-card">
        <div class="sem-head">
            <div>
                <h3><i class="fa fa-cogs sem-head-icon" aria-hidden="true"></i><a href="{{ route('semaphore.global', $activeProjectId > 0 ? ['project' => $activeProjectId] : []) }}" onclick="window.location.reload(); return false;" title="Reload Semaphore Automation" style="color:inherit;text-decoration:none">Semaphore Automation</a></h3>
                <div class="sem-sub">
                    Run allowlisted Ansible playbooks across LibreNMS Device Groups (up to {{ $maxGroupHosts }} hosts per batch)
                    @if($inventoryEnabled && !empty($canManage)) · Dynamic inventory feed enabled at <code>/plugin/semaphore/inventory</code> @endif
                </div>
            </div>
            <div class="sem-head-actions">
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
                    <span class="{{ $lhCls }}" title="{{ $lockHealth['detail'] ?? '' }}"><span class="sem-dot" aria-hidden="true"></span>Locks: {{ $lockHealth['backend'] ?? 'cache' }}</span>
                @endif
                @if((bool) config('semaphore.read_only_mode', false))
                    <span class="sem-badge sem-badge-warn" style="padding:4px 10px;font-size:12px" title="SEMAPHORE_READ_ONLY_MODE is enabled — playbook triggers and mutations are blocked">⚠ Read-Only Mode</span>
                @endif
                @if($apiReachable)
                    @php $semVer = trim((string) ($projectInfo['system']['version'] ?? '')); @endphp
                    <span class="sem-pill-ok"><span class="sem-dot" aria-hidden="true"></span>Semaphore API reachable{{ $semVer !== '' ? ' · '.$semVer : '' }}</span>
                @else
                    <span class="sem-pill-err"><span class="sem-dot" aria-hidden="true"></span>Semaphore API unavailable</span>
                @endif
            </div>
        </div>

        @if($apiReachable && (int) (($stats ?? [])['total'] ?? 0) > 0)
            @include('semaphore::hooks.kpi-strip', ['stats' => $stats ?? []])
        @elseif($apiReachable)
            <div class="sem-kpi-empty" data-sem-kpi-empty><i class="fa fa-history" aria-hidden="true"></i> No runs yet in this project · {{ (int) (($stats ?? [])['activeSchedules'] ?? 0) }} active of {{ (int) (($stats ?? [])['totalSchedules'] ?? 0) }} schedules</div>
        @endif
        @if(($runningCount ?? 0) > 0)
            <div class="sem-banner sem-banner-run" data-sem-running-banner role="status">
                <span class="sem-dot is-live" aria-hidden="true"></span> <strong>{{ $runningCount }} job{{ $runningCount === 1 ? '' : 's' }} currently running</strong> in this project.
            </div>
        @endif
        @if(($waitingApprovalsCount ?? 0) > 0)
            <div class="sem-banner sem-banner-warn" data-sem-approvals-waiting-banner role="status">
                <strong>Approvals waiting for you: {{ (int) $waitingApprovalsCount }}</strong> — open the <em>Approvals</em> tab to review and approve or reject.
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
                <div class="sem-empty">
                    <div class="sem-empty-icon"><i class="fa fa-sitemap" aria-hidden="true"></i></div>
                    <div>
                        <div class="sem-empty-title">No device groups or devices available</div>
                        <div class="sem-empty-body">No LibreNMS Device Groups or authorized devices are accessible to your account.</div>
                    </div>
                </div>
            @elseif(count($templates) === 0)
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
                    <div data-sem-review-panel hidden></div>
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

        @php
            $impactFailCount = count(array_filter($recentTasks ?? [], static fn ($t): bool => ($t['validation_badge']['key'] ?? '') === 'failed'));
            $pausedRolloutsCount = count(array_filter($rollouts ?? [], static fn ($r): bool => in_array((string) ($r['status'] ?? ''), ['paused', 'pending'], true)));
            $lostRunsCount = count(array_filter($recentTasks ?? [], static fn ($t): bool => strtolower((string) ($t['status'] ?? '')) === 'lost'));
            $waitingAppr = (int) ($waitingApprovalsCount ?? 0);
            $attentionTotal = $impactFailCount + $pausedRolloutsCount + $lostRunsCount + $waitingAppr;
        @endphp
        <div class="sem-overview-grid" data-sem-overview-grid>
        <div class="sem-overview-main">
        <div data-sem-history-pane="all">
            @if(count($recentTasks) === 0)
                <p class="text-muted" style="margin:10px 0 0">No recent tasks reported by Semaphore.</p>
            @else
                <div class="table-responsive sem-table-wrap">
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
                        <tbody data-sem-history-tbody="all">
                            @foreach($recentTasks as $task)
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
        </div>
        <aside class="sem-overview-side" aria-label="Needs attention and quick run">
            <div class="sem-attention-card" data-sem-needs-attention>
                <h4>Needs attention ({{ $attentionTotal }})</h4>
                @if($attentionTotal === 0)
                    <div class="sem-empty" style="padding:12px">
                        <div class="sem-sub">All clear — no failures, paused rollouts, or pending approvals.</div>
                    </div>
                @else
                    <ul class="sem-attention-list">
                        @if($impactFailCount > 0)
                            <li class="sem-attention-item">
                                <span><strong>Change impact failed</strong><small>Post-run LibreNMS validation failed</small></span>
                                <span class="sem-badge sem-badge-err">{{ $impactFailCount }}</span>
                            </li>
                        @endif
                        @if($waitingAppr > 0)
                            <li class="sem-attention-item">
                                <span><strong>Approvals waiting</strong><small>Pending your review</small></span>
                                <span class="sem-badge sem-badge-warn">{{ $waitingAppr }}</span>
                            </li>
                        @endif
                        @if($pausedRolloutsCount > 0)
                            <li class="sem-attention-item">
                                <span><strong>Rollouts paused</strong><small>Awaiting operator action</small></span>
                                <span class="sem-badge sem-badge-warn">{{ $pausedRolloutsCount }}</span>
                            </li>
                        @endif
                        @if($lostRunsCount > 0)
                            <li class="sem-attention-item">
                                <span><strong>Lost runs</strong><small>Open &gt;24h, lock released</small></span>
                                <span class="sem-badge sem-badge-err">{{ $lostRunsCount }}</span>
                            </li>
                        @endif
                    </ul>
                @endif
            </div>
            <div class="sem-attention-card" data-sem-quick-run>
                <h4>Quick run</h4>
                @php $quickPresets = is_array($presets ?? null) ? $presets : []; @endphp
                @if(count($quickPresets) === 0)
                    <div class="sem-empty" style="padding:12px">
                        <div class="sem-sub">No saved run presets yet.</div>
                    </div>
                @else
                    <ul class="sem-attention-list">
                        @foreach($quickPresets as $pr)
                            <li class="sem-attention-item">
                                <span>
                                    <strong>{{ $pr['name'] }}</strong>
                                    <small>{{ !empty($pr['is_shared']) ? 'Shared' : 'Personal' }} · {{ count($pr['device_ids'] ?? []) > 0 ? count($pr['device_ids']).' device(s)' : ($pr['target_mode'] ?? 'adhoc') }}</small>
                                </span>
                                <a href="{{ route('semaphore.templates.show', ['template' => (int) $pr['template_id'], 'project' => (int) ($activeProjectId ?? 0)]) }}" class="btn btn-default btn-xs">Open</a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </aside>
        </div>

        @include('semaphore::hooks.rollouts-pane', ['rollouts' => $rollouts ?? [], 'groups' => $groups, 'templates' => $templates, 'canRun' => $canRun, 'activeProjectId' => $activeProjectId])
        @include('semaphore::hooks.firmware-pane', ['firmwareReport' => $firmwareReport ?? [], 'firmwarePolicies' => $firmwarePolicies ?? [], 'templates' => $templates, 'canRun' => $canRun, 'canApprove' => !empty($canApprove), 'activeProjectId' => $activeProjectId])
        @include('semaphore::hooks.approvals-pane', ['approvals' => $approvals ?? [], 'canApprove' => !empty($canApprove), 'currentUserId' => (int) ($currentUserId ?? 0)])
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
