@php
    $approvalList = is_array($approvals ?? null) ? $approvals : [];
    $uid = (int) ($currentUserId ?? 0);
@endphp
<div data-sem-history-pane="approvals" hidden
     data-sem-approvals-root
     data-sem-approvals-base="{{ url('/plugin/semaphore/approvals') }}"
     data-sem-adhoc-run-url="{{ route('semaphore.adhoc.run') }}"
     data-sem-device-run-tpl="{{ route('semaphore.device.run', ['device' => 999999]) }}"
     data-sem-approvals-csrf="{{ csrf_token() }}"
     style="margin-top:12px">
    <div class="sem-sub" style="margin-bottom:8px">
        Change approval queue for high/critical templates and RBAC-gated executions. Requesters cannot self-approve (separation of duties).
    </div>
    <div class="alert alert-success" data-sem-appr-notice hidden style="margin-bottom:8px;padding:6px 10px;font-size:12px"></div>
    <div class="alert alert-danger" data-sem-appr-err hidden style="margin-bottom:8px;padding:6px 10px;font-size:12px"></div>
    @if(count($approvalList) === 0)
        <p class="text-muted" style="margin:6px 0 0">No change approval requests recorded for this project.</p>
    @else
        <div class="table-responsive">
            <table class="sem-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Template &amp; Risk</th>
                        <th>Change Ticket</th>
                        <th>Requester</th>
                        <th>What will run</th>
                        <th>Approvals</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($approvalList as $ap)
                        @php
                            $apSt = (string) ($ap['status'] ?? 'pending');
                            $apType = (string) ($ap['approval_type'] ?? 'single');
                            $apCls = match ($apSt) {
                                'approved', 'executed' => 'sem-badge-ok',
                                'pending' => 'sem-badge-warn',
                                'rejected' => 'sem-badge-err',
                                default => 'sem-badge-muted',
                            };
                            $votes = is_array($ap['approvals'] ?? null) ? $ap['approvals'] : [];
                            $payload = is_array($ap['payload'] ?? null) ? $ap['payload'] : [];
                            $prepared = is_array($payload['prepared_params'] ?? null) ? $payload['prepared_params'] : [];
                            $hosts = is_array($payload['target_hostnames'] ?? null) ? $payload['target_hostnames'] : [];
                            $survey = is_array($prepared['survey'] ?? null) ? $prepared['survey'] : [];
                            $reason = trim((string) ($payload['reason'] ?? ''));
                            $expiresAt = (string) ($ap['expires_at'] ?? '');
                            $isExpired = $expiresAt !== '' && strtotime($expiresAt) !== false && strtotime($expiresAt) < time();
                            $isRequester = $uid > 0 && (int) ($ap['requester_user_id'] ?? 0) === $uid;
                            $canExecute = $apSt === 'approved' && $apType !== 'rollout' && ! $isExpired && ($isRequester || ! empty($canApprove));
                            $requiresConfirm = ! empty($ap['requires_confirm']);
                            $confirmExpected = (string) ($ap['confirm_expected'] ?? (count($hosts) === 1 ? $hosts[0] : 'CONFIRM'));
                            $runJson = json_encode([
                                'id' => (int) ($ap['id'] ?? 0),
                                'project_id' => (int) ($ap['project_id'] ?? 0),
                                'template_id' => (int) ($ap['template_id'] ?? 0),
                                'change_ticket' => $ap['change_ticket'] ?? null,
                                'requires_confirm' => $requiresConfirm,
                                'confirm_expected' => $confirmExpected,
                                'payload' => [
                                    'device_ids' => $payload['device_ids'] ?? [],
                                    'prepared_params' => $prepared,
                                ],
                            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        @endphp
                        <tr>
                            <td><code>#{{ $ap['id'] }}</code></td>
                            <td>
                                <strong>{{ $ap['template_name'] }}</strong>
                                <span class="sem-badge sem-badge-err" style="margin-left:4px">{{ $ap['risk_level'] }}</span>
                            </td>
                            <td><code>{{ $ap['change_ticket'] ?: '—' }}</code></td>
                            <td>{{ $ap['requester_username'] }}</td>
                            <td>
                                <details class="sem-approval-summary">
                                    <summary>{{ $ap['target_summary'] ?: 'View details' }}@if(!empty($prepared['dry_run'])) · dry-run @endif</summary>
                                    <dl class="sem-approval-dl">
                                        @if($reason !== '')
                                            <dt>Reason</dt>
                                            <dd>{{ $reason }}</dd>
                                        @endif
                                        @if(count($hosts) > 0)
                                            <dt>Devices</dt>
                                            <dd>{{ implode(', ', array_slice($hosts, 0, 10)) }}@if(count($hosts) > 10) (+{{ count($hosts) - 10 }} more)@endif</dd>
                                        @endif
                                        @if(count($survey) > 0)
                                            <dt>Parameters</dt>
                                            <dd>
                                                @foreach($survey as $sk => $sv)
                                                    <code>{{ $sk }}={{ is_scalar($sv) ? $sv : json_encode($sv) }}</code>@if(!$loop->last), @endif
                                                @endforeach
                                            </dd>
                                        @endif
                                        @if(!empty($prepared['git_branch']))
                                            <dt>Branch</dt>
                                            <dd><code>{{ $prepared['git_branch'] }}</code></dd>
                                        @endif
                                        @if(!empty($prepared['tags']))
                                            <dt>Tags</dt>
                                            <dd><code>{{ $prepared['tags'] }}</code></dd>
                                        @endif
                                        @if(!empty($prepared['skip_tags']))
                                            <dt>Skip tags</dt>
                                            <dd><code>{{ $prepared['skip_tags'] }}</code></dd>
                                        @endif
                                        @if((int) ($prepared['maintenance_minutes'] ?? 0) > 0)
                                            <dt>Maintenance</dt>
                                            <dd>{{ (int) $prepared['maintenance_minutes'] }} min</dd>
                                        @endif
                                        @if($expiresAt !== '')
                                            <dt>Expires</dt>
                                            <dd>{{ $expiresAt }}@if($isExpired) (expired)@endif</dd>
                                        @endif
                                    </dl>
                                </details>
                            </td>
                            <td>{{ count($votes) }}/{{ $ap['required_approvals'] }}</td>
                            <td><span class="sem-badge {{ $apCls }}">{{ $isExpired && $apSt === 'approved' ? 'expired' : $apSt }}</span></td>
                            <td>
                                @if($apSt === 'pending' && !empty($canApprove))
                                    <button type="button" class="btn btn-success btn-xs" data-sem-appr-act="approve" data-sem-appr-id="{{ $ap['id'] }}">Approve</button>
                                    <button type="button" class="btn btn-danger btn-xs" data-sem-appr-act="reject" data-sem-appr-id="{{ $ap['id'] }}">Reject</button>
                                @elseif($canExecute)
                                    <div style="display:flex;gap:4px;align-items:center;flex-wrap:wrap">
                                        @if($requiresConfirm)
                                            <input type="text" class="form-control input-sm" data-sem-appr-confirm="{{ $ap['id'] }}" placeholder="Type {{ $confirmExpected }}" aria-label="Type {{ $confirmExpected }} to confirm" autocomplete="off" style="width:150px">
                                        @endif
                                        <button type="button" class="btn btn-primary btn-xs" data-sem-appr-act="run" data-sem-appr-id="{{ $ap['id'] }}" data-sem-appr-payload="{{ $runJson }}">Run approved change</button>
                                    </div>
                                @elseif($apSt === 'approved' && $apType === 'rollout')
                                    <span class="sem-sub">Bound to rollout</span>
                                @elseif($apSt === 'approved' && $isExpired)
                                    <span class="sem-sub">Expired</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
<script src="{{ route('semaphore.asset', ['file' => 'approvals.js']) }}"></script>
<script>
(function () {
    'use strict';
    const root = document.querySelector('[data-sem-approvals-root]');
    if (root && window.SemaphoreModules && window.SemaphoreModules.approvals) {
        window.SemaphoreModules.approvals.wireApprovalsPane(root);
    }
})();
</script>
