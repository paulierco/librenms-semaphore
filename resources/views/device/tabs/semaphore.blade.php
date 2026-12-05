@extends('layouts.librenmsv1')

@section('content')
<x-device.page :device="$device">
@php
    $canRun = !empty($data['canRun']);
    $targetHost = $data['targetHost'] ?? null;
    $templates = $data['templates'] ?? [];
    $deviceTasks = $data['deviceTasks'] ?? [];
    $allTasks = $data['allTasks'] ?? [];
    $apiReachable = !empty($data['apiReachable']);
    $error = $data['error'] ?? null;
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
     data-sem-target-name="{{ $device->hostname }}"
     data-sem-run-url="{{ route('semaphore.device.run', ['device' => $device->device_id]) }}"
     data-sem-task-url-template="{{ route('semaphore.tasks.show', ['task' => 999999]) }}"
     data-sem-stop-url-template="{{ route('semaphore.tasks.stop', ['task' => 999999]) }}"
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
        .sem-form-grid { display:flex; flex-wrap:wrap; gap:10px 14px; align-items:flex-end; }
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
        .dark .sem-badge-ok { background:#243c2b; color:#62c462; }
        .dark .sem-badge-run { background:#23384d; color:#7cc0ff; }
        .dark .sem-badge-err { background:#452325; color:#f98e8b; }
        .dark .sem-badge-warn { background:#42341e; color:#f6c478; }
        .sem-console { background:#11161d; color:#e5ecf4; border-radius:7px; padding:12px 14px; font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace; font-size:12px; line-height:1.5; max-height:420px; overflow:auto; white-space:pre-wrap; word-break:break-word; margin-top:10px; }
        .sem-console-head { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; }
        .sem-tabs { display:flex; gap:6px; margin-top:10px; }
        .sem-tabs button { padding:5px 11px; border-radius:6px; border:1px solid var(--sem-border); background:var(--sem-card); color:var(--sem-ink); font-size:12px; font-weight:600; cursor:pointer; }
        .sem-tabs button[aria-selected="true"] { background:var(--sem-chip-bg); color:var(--sem-chip-ink); border-color:#84baf2; }
    </style>

    <div class="col-md-12">
        <div class="sem-card">
            <div class="sem-head">
                <div>
                    <h3>Semaphore Automation — {{ $device->hostname }}</h3>
                    <div class="sem-sub">
                        Ansible target: <code>{{ $targetHost ?? 'unavailable' }}</code>
                        @if(!$canRun) · Read-only access (history &amp; logs only) @endif
                    </div>
                </div>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    <a href="{{ route('semaphore.global') }}" class="btn btn-default btn-sm"><i class="fa fa-object-group"></i> Group runner &amp; jobs</a>
                    @if($apiReachable)
                        <span class="sem-pill-ok">● Semaphore API reachable</span>
                    @else
                        <span class="sem-pill-err">● Semaphore API unavailable</span>
                    @endif
                </div>
            </div>

            @if($error !== null)
                <div class="alert alert-warning" style="margin-bottom:0">{{ $error }}</div>
            @elseif($canRun && $targetHost !== null)
                @if(count($templates) === 0)
                    <div class="alert alert-info" style="margin-bottom:0">No allowlisted Semaphore templates were found in this project.</div>
                @else
                    <form data-sem-run-form>
                        <div class="sem-form-grid">
                            <div class="form-group" style="margin-bottom:0;min-width:260px">
                                <label for="sem-template" style="display:block;font-size:12px">Ansible template</label>
                                <select id="sem-template" name="template_id" class="form-control input-sm" data-sem-template style="min-width:260px">
                                    @foreach($templates as $tpl)
                                        <option value="{{ $tpl['id'] }}"
                                                data-requires-confirm="{{ $tpl['requiresConfirm'] ? '1' : '0' }}"
                                                data-desc="{{ $tpl['description'] }}"
                                                data-playbook="{{ $tpl['playbook'] }}">
                                            {{ $tpl['name'] }}@if($tpl['requiresConfirm']) (confirm required)@endif
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group" style="margin-bottom:0">
                                <label for="sem-note" style="display:block;font-size:12px">Audit note (optional)</label>
                                <input id="sem-note" name="note" type="text" maxlength="140" class="form-control input-sm" placeholder="e.g. Scheduled OS upgrade" style="width:230px">
                            </div>
                            <div class="checkbox" style="margin:0 4px 5px">
                                <label style="font-size:12px"><input type="checkbox" name="dry_run" value="1" data-sem-dry-run> Dry run (<code>--check</code>)</label>
                            </div>
                            <div class="checkbox" style="margin:0 4px 5px">
                                <label style="font-size:12px"><input type="checkbox" name="debug" value="1"> Verbose</label>
                            </div>
                            <button type="submit" class="btn btn-primary btn-sm" data-sem-submit>
                                <i class="fa fa-play"></i> Run on {{ $device->hostname }}
                            </button>
                        </div>
                        <div class="sem-sub" data-sem-tpl-meta style="margin-top:6px"></div>
                        <div class="sem-confirm-box" data-sem-confirm-box hidden>
                            <strong>Safety confirmation:</strong> This template matches a disruptive/upgrade keyword. Type <code>{{ $device->hostname }}</code> to confirm (or enable <em>Dry run</em>):
                            <input type="text" name="confirm_text" class="form-control input-sm" data-sem-confirm-input placeholder="{{ $device->hostname }}" style="display:inline-block;width:220px;margin-left:8px">
                        </div>
                        <div class="alert alert-danger" data-sem-form-error hidden style="margin:10px 0 0;padding:8px 12px;font-size:12px"></div>
                    </form>
                @endif
            @elseif(!$canRun)
                <div class="alert alert-info" style="margin-bottom:0">You have read-only access to this device. You can inspect job history and console logs below, but only read-write/admin users can trigger or stop Ansible jobs.</div>
            @else
                <div class="alert alert-warning" style="margin-bottom:0">This device has no valid hostname or IP target for Ansible <code>--limit</code>.</div>
            @endif
        </div>

        {{-- Live Console Output Viewer --}}
        <div class="sem-card" data-sem-log-panel hidden>
            <div class="sem-console-head">
                <div>
                    <strong data-sem-log-title>Task output</strong>
                    <span class="sem-badge sem-badge-muted" data-sem-log-status style="margin-left:6px">loading</span>
                    <span class="sem-sub" data-sem-log-meta style="margin-left:8px"></span>
                </div>
                <div style="display:flex;gap:6px;align-items:center">
                    @if($canRun)
                        <button type="button" class="btn btn-danger btn-xs" data-sem-stop hidden><i class="fa fa-stop"></i> Stop task</button>
                    @endif
                    <button type="button" class="btn btn-default btn-xs" data-sem-copy-log>Copy log</button>
                    <a href="#" target="_blank" rel="noopener noreferrer" class="btn btn-default btn-xs" data-sem-external hidden>Open in Semaphore</a>
                    <button type="button" class="btn btn-default btn-xs" data-sem-close-log>Close</button>
                </div>
            </div>
            <pre class="sem-console" data-sem-console>Waiting for output…</pre>
        </div>

        {{-- Task History --}}
        @if($apiReachable)
        <div class="sem-card">
            <div class="sem-head" style="margin-bottom:4px">
                <div>
                    <h4 style="margin:0;font-size:14px;font-weight:650">Job history</h4>
                    <div class="sem-sub">Click <strong>View log</strong> on any job to inspect its console output</div>
                </div>
                <div class="sem-tabs" role="tablist">
                    <button type="button" role="tab" aria-selected="true" data-sem-history-tab="device">This device ({{ count($deviceTasks) }})</button>
                    <button type="button" role="tab" aria-selected="false" data-sem-history-tab="all">All recent project jobs ({{ count($allTasks) }})</button>
                </div>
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
                                <tbody>
                                    @foreach($rows as $task)
                                        <tr>
                                            <td><code>#{{ $task['id'] }}</code></td>
                                            <td>
                                                <strong>{{ $task['template_name'] }}</strong>
                                                @if(!empty($task['dry_run']))<span class="sem-badge sem-badge-warn" style="margin-left:4px">dry-run</span>@endif
                                            </td>
                                            <td><span class="sem-badge {{ $statusBadge((string) $task['status']) }}">{{ $task['status'] }}</span></td>
                                            <td><code>{{ $task['limit'] !== '' ? $task['limit'] : 'all' }}</code></td>
                                            <td>{{ $task['message'] !== '' ? $task['message'] : '—' }}</td>
                                            <td class="text-nowrap">{{ $task['created'] !== '' ? str_replace(['T', 'Z'], [' ', ' UTC'], substr($task['created'], 0, 19)) : '—' }}</td>
                                            <td>
                                                <button type="button" class="btn btn-default btn-xs" data-sem-view-task="{{ $task['id'] }}" data-sem-task-label="#{{ $task['id'] }} · {{ $task['template_name'] }}">View log</button>
                                                @if(!empty($task['url']))
                                                    <a href="{{ $task['url'] }}" target="_blank" rel="noopener noreferrer" class="btn btn-default btn-xs">Semaphore</a>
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
        </div>
        @endif
    </div>
</div>
@include('semaphore::hooks.task-script')
</x-device.page>
@endsection
