@php
    $rolloutList = is_array($rollouts ?? null) ? $rollouts : [];
    $rolloutGroups = is_array($groups ?? null) ? $groups : [];
    $rolloutTemplates = is_array($templates ?? null) ? $templates : [];
@endphp
<div data-sem-history-pane="rollouts" hidden
     data-sem-rollout-root
     data-sem-rollout-preview-url="{{ route('semaphore.rollouts.preview') }}"
     data-sem-rollout-store-url="{{ route('semaphore.rollouts.store') }}"
     data-sem-rollout-action-base="{{ url('/plugin/semaphore/rollouts') }}"
     data-sem-rollout-project-id="{{ $activeProjectId ?? 0 }}"
     data-sem-rollout-csrf="{{ csrf_token() }}"
     style="margin-top:12px">

    @if(!empty($canRun) && count($rolloutGroups) > 0 && count($rolloutTemplates) > 0)
        <div class="sem-members-box" style="margin-top:0;margin-bottom:14px">
            <strong style="display:block;margin-bottom:8px">Plan a Topology-Aware Rolling Deployment (Canary → Validation → Waves)</strong>
            <form data-sem-rollout-form>
                <div class="sem-form-grid">
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Deployment Name</label>
                        <input type="text" name="name" class="form-control input-sm" placeholder="e.g. AOS8 Q4 Firmware Upgrade" style="width:200px">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Device Group</label>
                        <select name="group_id" class="form-control input-sm" style="width:190px">
                            @foreach($rolloutGroups as $g)
                                <option value="{{ $g['id'] }}">{{ $g['name'] }} ({{ count($g['members']) }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Template</label>
                        <select name="template_id" class="form-control input-sm" style="width:200px">
                            @foreach($rolloutTemplates as $t)
                                <option value="{{ $t['id'] }}">{{ $t['name'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Rollback Template (optional)</label>
                        <select name="rollback_template_id" class="form-control input-sm" style="width:170px">
                            <option value="">None</option>
                            @foreach($rolloutTemplates as $t)
                                <option value="{{ $t['id'] }}">{{ $t['name'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Canary Size</label>
                        <input type="number" name="canary_size" min="0" max="50" value="2" class="form-control input-sm" style="width:75px">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Wave Sizes</label>
                        <input type="text" name="wave_sizes" value="10,40,150" class="form-control input-sm" style="width:110px" title="Comma-separated progressive wave sizes">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Max / Site</label>
                        <input type="number" name="max_per_site" min="0" max="200" value="0" class="form-control input-sm" style="width:75px" title="0 = unlimited per location">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Soak (min)</label>
                        <input type="number" name="soak_minutes" min="0" max="120" value="10" class="form-control input-sm" style="width:75px">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Max Failures</label>
                        <input type="number" name="max_failures" min="0" max="100" value="0" class="form-control input-sm" style="width:75px">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Auto-Maint</label>
                        <select name="maintenance_minutes" class="form-control input-sm">
                            <option value="0">Off</option>
                            <option value="15">15m</option>
                            <option value="30" selected>30m</option>
                            <option value="60">60m</option>
                            <option value="120">2h</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Confirmation (required for risky templates)</label>
                        <input type="text" name="confirm_text" class="form-control input-sm" placeholder="Type deployment name" style="width:180px">
                    </div>
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;margin-top:8px">
                    <label style="font-size:12px;margin:0;cursor:pointer"><input type="checkbox" name="leaf_first" value="1" checked> Leaf-first (access before dist/core)</label>
                    <label style="font-size:12px;margin:0;cursor:pointer"><input type="checkbox" name="protect_redundant_pairs" value="1" checked> Protect redundant pairs (anti-affinity)</label>
                    <label style="font-size:12px;margin:0;cursor:pointer"><input type="checkbox" name="manual_approval" value="1" checked> Manual approval between waves</label>
                    <label style="font-size:12px;margin:0;cursor:pointer"><input type="checkbox" name="dry_run" value="1"> Dry run</label>
                    <button type="button" class="btn btn-default btn-xs" data-sem-rollout-preview-btn>Preview topology waves</button>
                    <button type="submit" class="btn btn-primary btn-xs" data-sem-rollout-create-btn><i class="fa fa-rocket"></i> Create rollout plan</button>
                </div>
                <div data-sem-rollout-preview-out hidden style="margin-top:10px"></div>
                <div class="alert alert-danger" data-sem-rollout-err hidden style="margin:8px 0 0;padding:6px 10px;font-size:12px"></div>
            </form>
        </div>
    @endif

    @if(count($rolloutList) === 0)
        <p class="text-muted" style="margin:6px 0 0">No rolling deployments created yet for this project.</p>
    @else
        <div class="table-responsive">
            <table class="sem-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Deployment</th>
                        <th>Status</th>
                        <th>Progress</th>
                        <th>Waves</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($rolloutList as $ro)
                        @php
                            $roSt = (string) ($ro['status'] ?? 'planned');
                            $roBadge = match ($roSt) {
                                'completed' => 'sem-badge-ok',
                                'running', 'soaking', 'rollback_running' => 'sem-badge-run',
                                'awaiting_approval', 'paused' => 'sem-badge-warn',
                                'failed', 'aborted' => 'sem-badge-err',
                                default => 'sem-badge-muted',
                            };
                            $pct = ($ro['total_devices'] ?? 0) > 0 ? (int) round(((int) ($ro['completed_devices'] ?? 0) / (int) $ro['total_devices']) * 100) : 0;
                        @endphp
                        <tr>
                            <td><code>#{{ $ro['id'] }}</code></td>
                            <td>
                                <strong>{{ $ro['name'] }}</strong>
                                <div class="sem-sub">{{ $ro['template_name'] }} · by {{ $ro['username'] }}</div>
                                @if(!empty($ro['pause_reason']))
                                    <div class="text-warning" style="font-size:11px">{{ $ro['pause_reason'] }}</div>
                                @endif
                            </td>
                            <td><span class="sem-badge {{ $roBadge }}">{{ str_replace('_', ' ', $roSt) }}</span></td>
                            <td style="min-width:130px">
                                <div style="font-size:11px">{{ $ro['completed_devices'] }}/{{ $ro['total_devices'] }} devices ({{ $pct }}%)</div>
                                <div style="height:6px;border-radius:4px;background:var(--sem-rule);overflow:hidden;margin-top:3px">
                                    <div style="height:100%;width:{{ $pct }}%;background:#286fbc"></div>
                                </div>
                            </td>
                            <td>
                                @foreach(($ro['waves'] ?? []) as $w)
                                    <span class="sem-badge {{ $w['status'] === 'completed' ? 'sem-badge-ok' : (in_array($w['status'], ['running', 'rollback_running', 'soaking'], true) ? 'sem-badge-run' : (in_array($w['status'], ['failed', 'validation_failed', 'validation_unavailable', 'rollback_failed'], true) ? 'sem-badge-err' : 'sem-badge-muted')) }}" style="margin:1px" title="{{ $w['label'] }} ({{ $w['tier'] }}, {{ $w['status'] }}): {{ implode(', ', $w['hostnames'] ?? []) }}">
                                        {{ $w['label'] }} ({{ count($w['device_ids'] ?? []) }})
                                    </span>
                                @endforeach
                            </td>
                            <td>
                                @if(!empty($canRun))
                                    @if(in_array($roSt, ['planned', 'running', 'soaking', 'rollback_running'], true))
                                        <button type="button" class="btn btn-primary btn-xs" data-sem-ro-act="advance" data-sem-ro-id="{{ $ro['id'] }}">{{ $roSt === 'planned' ? 'Start' : 'Step / Poll' }}</button>
                                    @endif
                                    @if($roSt === 'awaiting_approval')
                                        <button type="button" class="btn btn-success btn-xs" data-sem-ro-act="approve" data-sem-ro-id="{{ $ro['id'] }}">Approve next wave</button>
                                    @endif
                                    @if(in_array($roSt, ['running', 'soaking'], true))
                                        <button type="button" class="btn btn-warning btn-xs" data-sem-ro-act="pause" data-sem-ro-id="{{ $ro['id'] }}">Pause</button>
                                    @endif
                                    @if($roSt === 'paused')
                                        <button type="button" class="btn btn-default btn-xs" data-sem-ro-act="resume" data-sem-ro-id="{{ $ro['id'] }}">Resume</button>
                                        <button type="button" class="btn btn-default btn-xs" data-sem-ro-act="retry" data-sem-ro-id="{{ $ro['id'] }}">Retry wave</button>
                                        <button type="button" class="btn btn-default btn-xs" data-sem-ro-act="skip" data-sem-ro-id="{{ $ro['id'] }}">Skip wave</button>
                                    @endif
                                    @if(!empty($ro['rollback_template_id']) && !in_array($roSt, ['planned', 'aborted'], true))
                                        <button type="button" class="btn btn-danger btn-xs" data-sem-ro-act="rollback" data-sem-ro-id="{{ $ro['id'] }}">Rollback</button>
                                    @endif
                                    @if(!in_array($roSt, ['completed', 'aborted'], true))
                                        <button type="button" class="btn btn-danger btn-xs" data-sem-ro-act="abort" data-sem-ro-id="{{ $ro['id'] }}">Abort</button>
                                    @endif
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
    const box = document.querySelector('[data-sem-rollout-root]');
    if (!box) return;
    const csrf = box.dataset.semRolloutCsrf || '';
    const projectId = Number(box.dataset.semRolloutProjectId || 0);
    const previewUrl = box.dataset.semRolloutPreviewUrl || '';
    const storeUrl = box.dataset.semRolloutStoreUrl || '';
    const actionBase = box.dataset.semRolloutActionBase || '';
    const form = box.querySelector('[data-sem-rollout-form]');
    const previewBtn = box.querySelector('[data-sem-rollout-preview-btn]');
    const previewOut = box.querySelector('[data-sem-rollout-preview-out]');
    const errBox = box.querySelector('[data-sem-rollout-err]');

    function collectPayload() {
        if (!form) return {};
        const val = n => { const el = form.querySelector('[name="' + n + '"]'); return el ? el.value : ''; };
        const chk = n => { const el = form.querySelector('[name="' + n + '"]'); return !!(el && el.checked); };
        return {
            project_id: projectId,
            name: val('name'),
            group_id: Number(val('group_id') || 0),
            template_id: Number(val('template_id') || 0),
            rollback_template_id: Number(val('rollback_template_id') || 0) || null,
            canary_size: Number(val('canary_size') || 0),
            wave_sizes: val('wave_sizes'),
            max_per_site: Number(val('max_per_site') || 0),
            soak_minutes: Number(val('soak_minutes') || 0),
            max_failures: Number(val('max_failures') || 0),
            maintenance_minutes: Number(val('maintenance_minutes') || 0),
            leaf_first: chk('leaf_first'),
            protect_redundant_pairs: chk('protect_redundant_pairs'),
            manual_approval: chk('manual_approval'),
            dry_run: chk('dry_run'),
            confirm_text: val('confirm_text')
        };
    }

    if (previewBtn && previewUrl) {
        previewBtn.addEventListener('click', async () => {
            if (errBox) { errBox.hidden = true; errBox.textContent = ''; }
            previewBtn.disabled = true;
            try {
                const res = await fetch(previewUrl, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify(collectPayload())
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    if (errBox) { errBox.textContent = data.error || 'Preview failed.'; errBox.hidden = false; }
                    return;
                }
                if (previewOut) {
                    previewOut.textContent = '';
                    previewOut.hidden = false;
                    (data.warnings || []).forEach(w => {
                        const div = document.createElement('div');
                        div.className = 'text-warning';
                        div.style.fontSize = '11px';
                        div.textContent = '⚠ ' + w;
                        previewOut.appendChild(div);
                    });
                    (data.protectedPairs || []).forEach(p => {
                        const div = document.createElement('div');
                        div.className = 'text-info';
                        div.style.fontSize = '11px';
                        div.textContent = '🛡 Protected pair: ' + p.a_name + ' ↔ ' + p.b_name + ' [' + (p.source || 'discovered') + ', ' + (p.confidence || 'medium') + ' confidence]';
                        previewOut.appendChild(div);
                    });
                    if (data.accounting) {
                        const acc = document.createElement('div');
                        acc.className = 'text-muted';
                        acc.style.fontSize = '11px';
                        acc.textContent = 'Plan accounting: ' + (data.accounting.planned_device_ids || []).length + '/' + (data.accounting.requested_device_ids || []).length + ' planned · ' + (data.accounting.excluded_device_ids || []).length + ' excluded · ' + (data.accounting.unplanned_device_ids || []).length + ' unplanned';
                        previewOut.appendChild(acc);
                    }
                    if (data.impact) {
                        const imp = data.impact;
                        const tbl = document.createElement('table');
                        tbl.className = 'sem-table';
                        tbl.style.marginTop = '8px';
                        tbl.style.marginBottom = '8px';
                        const pairs = [
                            ['Selected devices', imp.selected_devices],
                            ['Locations', imp.locations],
                            ['Core / Distribution / Access', imp.core_switches + ' / ' + imp.distribution_switches + ' / ' + imp.access_switches],
                            ['Redundant pairs protected', imp.redundant_pairs],
                            ['Single-uplink devices', imp.single_uplink_devices],
                            ['Potentially affected endpoints', imp.affected_endpoints],
                            ['Estimated duration', imp.estimated_duration_human],
                            ['Missing recent backups', imp.missing_recent_backups]
                        ];
                        pairs.forEach(([k, v]) => {
                            const tr = document.createElement('tr');
                            const td1 = document.createElement('td'); td1.style.fontWeight = '600'; td1.textContent = k;
                            const td2 = document.createElement('td'); td2.textContent = String(v);
                            tr.appendChild(td1); tr.appendChild(td2); tbl.appendChild(tr);
                        });
                        previewOut.appendChild(tbl);
                    }
                    const impWaves = (data.impact && data.impact.wave_impacts) ? data.impact.wave_impacts : [];
                    (data.waves || []).forEach((w, idx) => {
                        const wi = impWaves[idx] || {};
                        const det = document.createElement('details');
                        det.style.marginTop = '4px';
                        const sum = document.createElement('summary');
                        sum.style.cursor = 'pointer';
                        sum.style.fontWeight = '600';
                        sum.textContent = w.label + ' (' + w.devices.length + ' · ' + w.tier + (wi.estimated_minutes ? ' · ~' + wi.estimated_minutes + 'm' : '') + (wi.affected_endpoints ? ' · ' + wi.affected_endpoints + ' endpoints' : '') + (wi.requires_extra_approval ? ' · Approval gate' : '') + ')';
                        det.appendChild(sum);
                        const body = document.createElement('div');
                        body.style.padding = '4px 0 4px 14px';
                        body.style.fontSize = '11px';
                        body.textContent = w.devices.map(d => d.hostname + (d.single_uplink ? ' [single-uplink]' : '')).join(', ');
                        det.appendChild(body);
                        previewOut.appendChild(det);
                    });
                }
            } finally {
                previewBtn.disabled = false;
            }
        });
    }

    if (form && storeUrl) {
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (errBox) { errBox.hidden = true; errBox.textContent = ''; }
            const btn = form.querySelector('[data-sem-rollout-create-btn]');
            if (btn) btn.disabled = true;
            try {
                const res = await fetch(storeUrl, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify(collectPayload())
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    if (errBox) { errBox.textContent = data.error || 'Failed to create rollout.'; errBox.hidden = false; }
                    return;
                }
                window.location.reload();
            } finally {
                if (btn) btn.disabled = false;
            }
        });
    }

    box.querySelectorAll('[data-sem-ro-act]').forEach(btn => {
        btn.addEventListener('click', async () => {
            const act = btn.dataset.semRoAct;
            const id = btn.dataset.semRoId;
            if (!act || !id || !actionBase) return;
            if (typeof confirm === 'function') {
                const confirmPrompts = {
                    rollback: 'Trigger rollback template for rollout #' + id + '?',
                    approve: 'Approve and launch the next wave for rollout #' + id + '?',
                    skip: 'Skip the current failed wave for rollout #' + id + '?',
                    abort: 'Permanently abort rollout #' + id + '? Pending waves will be cancelled.'
                };
                if (confirmPrompts[act] && !confirm(confirmPrompts[act])) return;
            }
            btn.disabled = true;
            try {
                const res = await fetch(actionBase + '/' + id + '/' + act, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ project_id: projectId })
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    if (errBox) { errBox.textContent = data.error || 'Rollout action failed.'; errBox.hidden = false; }
                    btn.disabled = false;
                    return;
                }
                window.location.reload();
            } catch (err) {
                btn.disabled = false;
            }
        });
    });
})();
</script>
