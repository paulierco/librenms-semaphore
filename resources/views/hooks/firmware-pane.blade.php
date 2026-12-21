@php
    $fwReport = is_array($firmwareReport ?? null) ? $firmwareReport : ['total' => 0, 'counts' => ['approved' => 0, 'upgrade_recommended' => 0, 'unsupported' => 0, 'unknown' => 0], 'compliancePercent' => 0.0, 'platforms' => [], 'nonCompliant' => [], 'nonCompliantDeviceIds' => []];
    $fwPolicies = is_array($firmwarePolicies ?? null) ? $firmwarePolicies : [];
    $fwCounts = $fwReport['counts'] ?? ['approved' => 0, 'upgrade_recommended' => 0, 'unsupported' => 0, 'unknown' => 0];
    $fwPct = (float) ($fwReport['compliancePercent'] ?? 0.0);
    $fwTotal = (int) ($fwReport['total'] ?? 0);
    $fwPlatforms = is_array($fwReport['platforms'] ?? null) ? $fwReport['platforms'] : [];
    $fwNonCompliant = is_array($fwReport['nonCompliant'] ?? null) ? $fwReport['nonCompliant'] : [];
    $fwTemplates = is_array($templates ?? null) ? $templates : [];
@endphp
<div data-sem-history-pane="firmware" hidden
     data-sem-fw-root
     data-sem-fw-rollout-url="{{ route('semaphore.rollouts.store') }}"
     data-sem-fw-project-id="{{ $activeProjectId ?? 0 }}"
     data-sem-fw-csrf="{{ csrf_token() }}"
     style="margin-top:12px">

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;margin-bottom:14px">
        <div class="sem-members-box" style="margin:0">
            <div style="display:flex;justify-content:space-between;align-items:baseline">
                <div>
                    <div style="font-size:28px;font-weight:700;line-height:1.1">{{ number_format($fwPct, 1) }}%</div>
                    <div class="sem-sub">Running approved firmware ({{ $fwTotal }} devices)</div>
                </div>
                <a href="{{ route('semaphore.firmware.export') }}" class="btn btn-default btn-xs"><i class="fa fa-download"></i> Export JSON</a>
            </div>
            <div style="margin-top:10px;display:grid;grid-template-columns:1fr auto;gap:4px 10px;font-size:12px">
                <span><span class="sem-badge sem-badge-ok">Approved</span></span><strong>{{ $fwCounts['approved'] ?? 0 }}</strong>
                <span><span class="sem-badge sem-badge-warn">Upgrade recommended</span></span><strong>{{ $fwCounts['upgrade_recommended'] ?? 0 }}</strong>
                <span><span class="sem-badge sem-badge-warn">Unapproved (newer)</span></span><strong>{{ $fwCounts['unapproved'] ?? 0 }}</strong>
                <span><span class="sem-badge sem-badge-err">Unsupported / Vulnerable</span></span><strong>{{ $fwCounts['unsupported'] ?? 0 }}</strong>
                <span><span class="sem-badge sem-badge-muted">Unknown / No policy</span></span><strong>{{ $fwCounts['unknown'] ?? 0 }}</strong>
            </div>
        </div>

        <div class="sem-members-box" style="margin:0">
            <strong style="display:block;margin-bottom:8px">Compliance by Platform</strong>
            @if(count($fwPlatforms) === 0)
                <div class="sem-sub">No LibreNMS devices available.</div>
            @else
                @foreach(array_slice($fwPlatforms, 0, 8) as $pl)
                    @php
                        $pPct = (float) ($pl['percent'] ?? 0.0);
                        $barColor = $pPct >= 90 ? '#18773b' : ($pPct >= 70 ? '#d97706' : '#b42318');
                    @endphp
                    <div style="margin-bottom:7px">
                        <div style="display:flex;justify-content:space-between;font-size:11px">
                            <span><strong>{{ $pl['label'] }}</strong> <span class="text-muted">({{ $pl['approved'] }}/{{ $pl['total'] }})</span></span>
                            <span>{{ number_format($pPct, 1) }}%</span>
                        </div>
                        <div style="height:6px;border-radius:4px;background:var(--sem-rule);overflow:hidden;margin-top:2px">
                            <div style="height:100%;width:{{ min(100, max(0, $pPct)) }}%;background:{{ $barColor }}"></div>
                        </div>
                    </div>
                @endforeach
            @endif
        </div>
    </div>

    @if(count($fwNonCompliant) > 0)
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:6px">
            <strong style="font-size:13px">Non-Compliant &amp; Vulnerable Devices ({{ count($fwNonCompliant) }})</strong>
            @if(!empty($canRun) && count($fwTemplates) > 0)
                <div style="display:inline-flex;gap:6px;align-items:center">
                    <select class="form-control input-sm" data-sem-fw-campaign-tpl style="width:200px">
                        @foreach($fwTemplates as $t)
                            <option value="{{ $t['id'] }}">{{ $t['name'] }}</option>
                        @endforeach
                    </select>
                    <button type="button" class="btn btn-primary btn-xs" data-sem-fw-launch-campaign>
                        <i class="fa fa-rocket"></i> Launch Rolling Upgrade Campaign ({{ count($fwNonCompliant) }})
                    </button>
                </div>
            @endif
        </div>
        <div class="alert alert-danger" data-sem-fw-err hidden style="margin-bottom:8px;padding:6px 10px;font-size:12px"></div>
        <div class="table-responsive" style="margin-bottom:14px">
            <table class="sem-table">
                <thead>
                    <tr>
                        <th>Device</th>
                        <th>OS / Model</th>
                        <th>Running</th>
                        <th>Approved</th>
                        <th>Status</th>
                        <th>CVE / Notes</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach(array_slice($fwNonCompliant, 0, 100) as $nc)
                        <tr>
                            <td><strong>{{ $nc['hostname'] }}</strong>@if(!empty($nc['location'])) <div class="sem-sub">{{ $nc['location'] }}</div>@endif</td>
                            <td><code>{{ $nc['os'] }}</code>@if(!empty($nc['hardware'])) <span class="sem-sub">· {{ $nc['hardware'] }}</span>@endif</td>
                            <td><code>{{ $nc['current_version'] }}</code></td>
                            <td><code>{{ $nc['approved_version'] }}</code></td>
                            <td><span class="sem-badge {{ $nc['status'] === 'unsupported' ? 'sem-badge-err' : 'sem-badge-warn' }}">{{ str_replace('_', ' ', $nc['status']) }}</span></td>
                            <td style="font-size:11px">{{ $nc['cve_notes'] !== '' ? $nc['cve_notes'] : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <script type="application/json" data-sem-fw-nc-ids>@json($fwReport['nonCompliantDeviceIds'] ?? [])</script>
    @endif

    @if(!empty($canApprove))
        <details class="sem-adv-drawer">
            <summary>Manage Approved Firmware Matrix &amp; Offline JSON/CSV Import ({{ count($fwPolicies) }} rules)</summary>
            <div style="padding:10px 0 6px">
                @if(count($fwPolicies) > 0)
                    <div class="table-responsive" style="margin-bottom:10px">
                        <table class="sem-table" style="margin-top:0">
                            <thead>
                                <tr><th>OS</th><th>Model</th><th>Approved</th><th>Min Supported</th><th>Image / SHA-256</th><th>CVE Notes</th><th></th></tr>
                            </thead>
                            <tbody>
                                @foreach($fwPolicies as $fp)
                                    <tr>
                                        <td><code>{{ $fp['os'] }}</code></td>
                                        <td><code>{{ $fp['model_pattern'] }}</code></td>
                                        <td><strong>{{ $fp['approved_version'] }}</strong></td>
                                        <td>{{ $fp['min_supported_version'] !== '' ? $fp['min_supported_version'] : '—' }}</td>
                                        <td style="font-size:11px">{{ $fp['image_filename'] !== '' ? $fp['image_filename'] : '—' }}@if(!empty($fp['image_sha256'])) <code>{{ substr($fp['image_sha256'], 0, 12) }}…</code>@endif</td>
                                        <td style="font-size:11px">{{ $fp['cve_notes'] !== '' ? $fp['cve_notes'] : '—' }}</td>
                                        <td>
                                            <form method="POST" action="{{ route('semaphore.firmware.destroy', ['policy' => $fp['id']]) }}" style="display:inline">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-danger btn-xs">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                <form method="POST" action="{{ route('semaphore.firmware.store') }}" style="margin-bottom:12px">
                    @csrf
                    <div class="sem-form-grid">
                        <div class="form-group" style="margin-bottom:0"><label style="display:block;font-size:11px">OS</label><input type="text" name="os" class="form-control input-sm" placeholder="aos8" required style="width:100px"></div>
                        <div class="form-group" style="margin-bottom:0"><label style="display:block;font-size:11px">Platform Label</label><input type="text" name="platform_label" class="form-control input-sm" placeholder="Alcatel AOS8" style="width:130px"></div>
                        <div class="form-group" style="margin-bottom:0"><label style="display:block;font-size:11px">Model Pattern</label><input type="text" name="model_pattern" value="*" class="form-control input-sm" style="width:110px"></div>
                        <div class="form-group" style="margin-bottom:0"><label style="display:block;font-size:11px">Approved Version</label><input type="text" name="approved_version" class="form-control input-sm" placeholder="8.10.95" required style="width:110px"></div>
                        <div class="form-group" style="margin-bottom:0"><label style="display:block;font-size:11px">Min Supported</label><input type="text" name="min_supported_version" class="form-control input-sm" placeholder="8.9.200" style="width:110px"></div>
                        <div class="form-group" style="margin-bottom:0"><label style="display:block;font-size:11px">Image Filename</label><input type="text" name="image_filename" class="form-control input-sm" placeholder="Uos.img" style="width:130px"></div>
                        <div class="form-group" style="margin-bottom:0"><label style="display:block;font-size:11px">SHA-256 (optional)</label><input type="text" name="image_sha256" maxlength="64" class="form-control input-sm" placeholder="64-hex sha256" style="width:150px"></div>
                        <div class="form-group" style="margin-bottom:0"><label style="display:block;font-size:11px">CVE / Advisory</label><input type="text" name="cve_notes" class="form-control input-sm" placeholder="CVE-2025-xxxx" style="width:150px"></div>
                        <button type="submit" class="btn btn-primary btn-xs">Save rule</button>
                    </div>
                </form>
                <form method="POST" action="{{ route('semaphore.firmware.import') }}">
                    @csrf
                    <label style="font-size:11px;display:block">Offline Import (paste JSON or CSV firmware/vulnerability catalog — no internet required)</label>
                    <textarea name="catalog" rows="3" class="form-control input-sm" style="font-family:monospace;font-size:11px;margin-bottom:6px" placeholder="os,platform_label,model_pattern,approved_version,min_supported_version,image_filename,image_sha256,cve_notes&#10;aos8,Alcatel AOS8,*,8.10.95,8.9.200,Uos.img,,Fixes CVE-2025-1234"></textarea>
                    <button type="submit" class="btn btn-default btn-xs"><i class="fa fa-upload"></i> Import Offline Catalog</button>
                </form>
            </div>
        </details>
    @endif
</div>
<script>
(function () {
    'use strict';
    const root = document.querySelector('[data-sem-fw-root]');
    if (!root) return;
    const btn = root.querySelector('[data-sem-fw-launch-campaign]');
    const tplSel = root.querySelector('[data-sem-fw-campaign-tpl]');
    const idsEl = root.querySelector('[data-sem-fw-nc-ids]');
    const errBox = root.querySelector('[data-sem-fw-err]');
    const url = root.dataset.semFwRolloutUrl || '';
    const proj = Number(root.dataset.semFwProjectId || 0);
    const csrf = root.dataset.semFwCsrf || '';

    if (btn && url && idsEl) {
        btn.addEventListener('click', async () => {
            let ids = [];
            try { ids = JSON.parse(idsEl.textContent || '[]'); } catch (e) { ids = []; }
            if (!ids.length) return;
            const canarySize = Math.min(2, ids.length);
            const waveSizes = '10,40,150';
            const soakMinutes = 10;
            const maintMinutes = 30;
            if (typeof confirm === 'function') {
                const summary = 'Launch rolling firmware upgrade campaign?\n\n'
                    + '• Target devices: ' + ids.length + '\n'
                    + '• Canary size: ' + canarySize + '\n'
                    + '• Wave sizes: ' + waveSizes + '\n'
                    + '• Soak timer: ' + soakMinutes + ' min\n'
                    + '• Maintenance window: ' + maintMinutes + ' min\n'
                    + '• Manual approval between waves: Yes';
                if (!confirm(summary)) return;
            }
            if (errBox) { errBox.hidden = true; errBox.textContent = ''; }
            btn.disabled = true;
            try {
                const res = await fetch(url, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({
                        project_id: proj,
                        template_id: Number(tplSel ? tplSel.value : 0),
                        name: 'Firmware Compliance Campaign (' + ids.length + ' devices)',
                        selected_device_ids: ids,
                        canary_size: canarySize,
                        wave_sizes: waveSizes,
                        soak_minutes: soakMinutes,
                        manual_approval: true,
                        leaf_first: true,
                        protect_redundant_pairs: true,
                        maintenance_minutes: maintMinutes
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    if (errBox) { errBox.textContent = data.error || 'Failed to launch firmware rollout campaign.'; errBox.hidden = false; }
                    btn.disabled = false;
                    return;
                }
                window.location.reload();
            } catch (e) {
                btn.disabled = false;
            }
        });
    }
})();
</script>
