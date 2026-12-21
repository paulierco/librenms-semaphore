@php
    $approvalList = is_array($approvals ?? null) ? $approvals : [];
@endphp
<div data-sem-history-pane="approvals" hidden
     data-sem-approvals-root
     data-sem-approvals-base="{{ url('/plugin/semaphore/approvals') }}"
     data-sem-approvals-csrf="{{ csrf_token() }}"
     style="margin-top:12px">
    <div class="sem-sub" style="margin-bottom:8px">
        Change approval queue for high/critical templates and RBAC-gated executions. Requesters cannot self-approve (separation of duties).
    </div>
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
                        <th>Target</th>
                        <th>Approvals</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($approvalList as $ap)
                        @php
                            $apSt = (string) ($ap['status'] ?? 'pending');
                            $apCls = match ($apSt) {
                                'approved', 'executed' => 'sem-badge-ok',
                                'pending' => 'sem-badge-warn',
                                'rejected' => 'sem-badge-err',
                                default => 'sem-badge-muted',
                            };
                            $votes = is_array($ap['approvals'] ?? null) ? $ap['approvals'] : [];
                        @endphp
                        <tr>
                            <td><code>#{{ $ap['id'] }}</code></td>
                            <td>
                                <strong>{{ $ap['template_name'] }}</strong>
                                <span class="sem-badge sem-badge-err" style="margin-left:4px">{{ $ap['risk_level'] }}</span>
                            </td>
                            <td><code>{{ $ap['change_ticket'] ?: '—' }}</code></td>
                            <td>{{ $ap['requester_username'] }}</td>
                            <td>{{ $ap['target_summary'] ?: '—' }}</td>
                            <td>{{ count($votes) }}/{{ $ap['required_approvals'] }}</td>
                            <td><span class="sem-badge {{ $apCls }}">{{ $apSt }}</span></td>
                            <td>
                                @if($apSt === 'pending' && !empty($canApprove))
                                    <button type="button" class="btn btn-success btn-xs" data-sem-appr-act="approve" data-sem-appr-id="{{ $ap['id'] }}">Approve</button>
                                    <button type="button" class="btn btn-danger btn-xs" data-sem-appr-act="reject" data-sem-appr-id="{{ $ap['id'] }}">Reject</button>
                                @elseif($apSt === 'approved')
                                    <span class="sem-sub">Use <code>approval_id={{ $ap['id'] }}</code></span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
<script>
(function () {
    'use strict';
    const root = document.querySelector('[data-sem-approvals-root]');
    if (!root) return;
    const base = root.dataset.semApprovalsBase || '';
    const csrf = root.dataset.semApprovalsCsrf || '';
    const err = root.querySelector('[data-sem-appr-err]');
    root.querySelectorAll('[data-sem-appr-act]').forEach(btn => {
        btn.addEventListener('click', async () => {
            const act = btn.dataset.semApprAct;
            const id = btn.dataset.semApprId;
            if (!act || !id || !base) return;
            if (typeof confirm === 'function') {
                const verb = act === 'approve' ? 'Approve' : (act === 'reject' ? 'Reject' : act);
                if (!confirm(verb + ' change request #' + id + '?')) return;
            }
            if (err) { err.hidden = true; err.textContent = ''; }
            btn.disabled = true;
            try {
                const res = await fetch(base + '/' + id + '/' + act, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({})
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    if (err) { err.textContent = data.error || 'Approval action failed.'; err.hidden = false; }
                    btn.disabled = false;
                    return;
                }
                window.location.reload();
            } catch (e) {
                btn.disabled = false;
            }
        });
    });
})();
</script>
