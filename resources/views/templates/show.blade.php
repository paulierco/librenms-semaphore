@extends('layouts.librenmsv1')
@section('title', ($template['name'] ?? 'Template').' — Semaphore')
@section('content')
@php
    $tpl = $template ?? [];
    $pol = $policy ?? [];
    $hist = is_array($history ?? null) ? $history : [];
    $risk = (string) ($pol['risk_level'] ?? 'low');
    $riskCls = in_array($risk, ['critical', 'high'], true) ? 'sem-badge-err' : ($risk === 'medium' ? 'sem-badge-warn' : 'sem-badge-ok');
@endphp
<div class="sem-wrap" data-sem-template-root
     data-sem-tree-url="{{ route('semaphore.templates.playbook.tree', ['template' => (int) ($tpl['id'] ?? 0), 'project' => (int) ($projectId ?? 0)]) }}"
     data-sem-file-url="{{ route('semaphore.templates.playbook.file', ['template' => (int) ($tpl['id'] ?? 0), 'project' => (int) ($projectId ?? 0)]) }}">
    @include('semaphore::hooks.styles')

    <div class="sem-card">
        <div class="sem-head">
            <div>
                <h3><i class="fa fa-file-code-o sem-head-icon" aria-hidden="true"></i>{{ $tpl['name'] ?? ('Template #'.($tpl['id'] ?? '')) }}</h3>
                <div class="sem-meta" style="margin-top:6px">
                    <span class="sem-badge {{ $riskCls }}">{{ strtoupper($risk) }}</span>
                    @if(!empty($pol['supported_os']))
                        <span class="sem-badge sem-badge-muted">OS: {{ implode(', ', $pol['supported_os']) }}</span>
                    @endif
                    @if(!empty($pol['requires_confirm']))
                        <span class="sem-badge sem-badge-warn">Confirm required</span>
                    @endif
                    @if(!empty($tpl['surveyVars']))
                        <span class="sem-badge sem-badge-muted">{{ count($tpl['surveyVars']) }} survey field(s)</span>
                    @endif
                </div>
            </div>
            <div class="sem-head-actions">
                <a href="{{ route('semaphore.global', ['project' => (int) ($projectId ?? 0)]) }}" class="btn btn-default btn-sm">Back to Automation</a>
                @if(!empty($canRun))
                    <a href="{{ route('semaphore.global', ['project' => (int) ($projectId ?? 0)]) }}" class="btn btn-primary btn-sm"><i class="fa fa-play"></i> Run…</a>
                @endif
            </div>
        </div>

        <div class="sem-tabs" role="tablist" aria-label="Template details">
            <button type="button" role="tab" aria-selected="true" data-sem-tpl-tab="overview">Overview</button>
            <button type="button" role="tab" aria-selected="false" data-sem-tpl-tab="playbook">Playbook</button>
            <button type="button" role="tab" aria-selected="false" data-sem-tpl-tab="history">Run history ({{ count($hist) }})</button>
            <button type="button" role="tab" aria-selected="false" data-sem-tpl-tab="presets">Presets</button>
        </div>

        <div data-sem-tpl-pane="overview" style="margin-top:12px">
            <p class="sem-sub" style="font-size:13px">{{ ($tpl['description'] ?? '') !== '' ? $tpl['description'] : 'No description provided in Semaphore.' }}</p>
            <div class="sem-diag-grid" style="margin-top:10px">
                <div class="sem-diag-tile">
                    <div class="sem-diag-tile-label">Playbook</div>
                    <div class="sem-diag-tile-val"><code>{{ $tpl['playbook'] ?? '—' }}</code></div>
                </div>
                <div class="sem-diag-tile">
                    <div class="sem-diag-tile-label">Success rate</div>
                    <div class="sem-diag-tile-val">{{ $successRate !== null ? number_format((float) $successRate, 1).'%' : '—' }}</div>
                </div>
                <div class="sem-diag-tile">
                    <div class="sem-diag-tile-label">Maintenance required</div>
                    <div class="sem-diag-tile-val">{{ !empty($pol['require_maintenance']) ? 'Yes' : 'No' }}</div>
                </div>
                <div class="sem-diag-tile">
                    <div class="sem-diag-tile-label">Approval required</div>
                    <div class="sem-diag-tile-val">{{ !empty($pol['require_approval']) ? 'Yes' : 'No' }}</div>
                </div>
            </div>
        </div>

        <div data-sem-tpl-pane="playbook" hidden style="margin-top:12px">
            @if(empty($playbookEnabled))
                <div class="sem-empty">
                    <div class="sem-sub">Playbook viewer is disabled. Enable <code>SEMAPHORE_PLAYBOOK_VIEWER=true</code> and configure the reports service to browse repository files read-only.</div>
                </div>
            @else
                <div class="sem-sub" data-sem-pb-meta style="margin-bottom:8px">Select a file from the repository tree.</div>
                <div class="sem-pb-layout">
                    <div class="sem-pb-tree" data-sem-pb-tree aria-label="Repository files">Loading file tree…</div>
                    <div class="sem-pb-code-wrap">
                        <div class="sem-pb-code" data-sem-pb-code role="region" aria-label="Playbook source code"></div>
                        <div class="sem-pb-hints" data-sem-pb-hints hidden></div>
                    </div>
                </div>
            @endif
        </div>

        <div data-sem-tpl-pane="history" hidden style="margin-top:12px">
            @if(count($hist) === 0)
                <div class="sem-empty"><div class="sem-sub">No recent runs recorded for this template.</div></div>
            @else
                <div class="table-responsive sem-table-wrap">
                    <table class="sem-table">
                        <thead><tr><th>Task</th><th>Status</th><th>Limit</th><th>Message</th><th>Created</th></tr></thead>
                        <tbody>
                            @foreach($hist as $t)
                                <tr>
                                    <td><code>#{{ $t['id'] ?? '' }}</code></td>
                                    <td><span class="sem-badge sem-badge-muted">{{ $t['status'] ?? '' }}</span></td>
                                    <td><code>{{ $t['limit'] ?? '—' }}</code></td>
                                    <td>{{ $t['message'] ?? '' }}</td>
                                    <td>{{ $t['created'] ?? '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <div data-sem-tpl-pane="presets" hidden style="margin-top:12px">
            @php $tplPresets = is_array($presets ?? null) ? $presets : []; @endphp
            @if(count($tplPresets) === 0)
                <div class="sem-empty">
                    <div class="sem-sub">No saved run presets for this template yet. Presets always go through the normal Review step before executing.</div>
                </div>
            @else
                <div class="table-responsive sem-table-wrap">
                    <table class="sem-table">
                        <thead><tr><th>Name</th><th>Scope</th><th>Targets</th><th>Options</th><th>By</th></tr></thead>
                        <tbody>
                            @foreach($tplPresets as $pr)
                                <tr>
                                    <td><strong>{{ $pr['name'] }}</strong></td>
                                    <td><span class="sem-badge {{ !empty($pr['is_shared']) ? 'sem-badge-ok' : 'sem-badge-muted' }}">{{ !empty($pr['is_shared']) ? 'Shared' : 'Personal' }}</span></td>
                                    <td>{{ count($pr['device_ids'] ?? []) > 0 ? count($pr['device_ids']).' device(s)' : ($pr['target_mode'] ?? 'adhoc') }}</td>
                                    <td>
                                        @if(!empty($pr['dry_run']))<code>dry-run</code> @endif
                                        @if(!empty($pr['diff']))<code>diff</code> @endif
                                        @if(($pr['git_branch'] ?? '') !== '')<code>branch={{ $pr['git_branch'] }}</code> @endif
                                        @if((int) ($pr['maintenance_minutes'] ?? 0) > 0)<code>{{ (int) $pr['maintenance_minutes'] }}m maint</code>@endif
                                    </td>
                                    <td>{{ $pr['username'] ?? '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</div>
<script src="{{ route('semaphore.asset', ['file' => 'ui-a11y.js']) }}"></script>
<script src="{{ route('semaphore.asset', ['file' => 'yaml-highlight.js']) }}"></script>
<script>
(function () {
    'use strict';
    const root = document.querySelector('[data-sem-template-root]');
    if (!root) return;
    if (window.SemaphoreModules && window.SemaphoreModules.uiA11y) {
        window.SemaphoreModules.uiA11y.initTablists(root);
    }

    let treeLoaded = false;
    const tabs = root.querySelectorAll('[data-sem-tpl-tab]');
    const panes = root.querySelectorAll('[data-sem-tpl-pane]');

    async function loadFile(relPath) {
        const meta = root.querySelector('[data-sem-pb-meta]');
        const code = root.querySelector('[data-sem-pb-code]');
        const hints = root.querySelector('[data-sem-pb-hints]');
        const url = (root.dataset.semFileUrl || '') + '&path=' + encodeURIComponent(relPath);
        try {
            const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                if (meta) meta.textContent = (data && data.error) || 'Failed to load file.';
                return;
            }
            const parts = ['File: ' + data.path];
            if (data.mtime) parts.push('changed ' + data.mtime);
            if (data.commit) parts.push('sha ' + data.commit);
            if (meta) meta.textContent = parts.join(' · ');
            if (code && window.SemaphoreModules && window.SemaphoreModules.yamlHighlight) {
                window.SemaphoreModules.yamlHighlight.renderYaml(code, data.content || '');
            } else if (code) {
                code.textContent = data.content || '';
            }
            if (hints) {
                const list = Array.isArray(data.hints) ? data.hints : [];
                if (list.length > 0) {
                    hints.textContent = 'Hint only: ' + list.join(' · ');
                    hints.hidden = false;
                } else {
                    hints.hidden = true;
                }
            }
        } catch (e) {
            if (meta) meta.textContent = 'Network error loading playbook file.';
        }
    }

    async function loadTree() {
        const treeEl = root.querySelector('[data-sem-pb-tree]');
        if (!treeEl || treeLoaded) return;
        treeLoaded = true;
        try {
            const res = await fetch(root.dataset.semTreeUrl || '', { headers: { 'Accept': 'application/json' } });
            const data = await res.json();
            while (treeEl.firstChild) treeEl.removeChild(treeEl.firstChild);
            if (!res.ok || !data.ok) {
                treeEl.textContent = (data && data.error) || 'Unable to load repository tree.';
                return;
            }
            const files = Array.isArray(data.files) ? data.files : [];
            if (files.length === 0) {
                treeEl.textContent = 'No viewable files found.';
                return;
            }
            files.forEach(function (f) {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'sem-pb-file-btn';
                btn.textContent = f.path;
                btn.addEventListener('click', function () { loadFile(f.path); });
                treeEl.appendChild(btn);
            });
            loadFile(files[0].path);
        } catch (e) {
            treeEl.textContent = 'Network error loading file tree.';
        }
    }

    tabs.forEach(function (btn) {
        btn.addEventListener('click', function () {
            const target = btn.dataset.semTplTab;
            tabs.forEach(function (t) { t.setAttribute('aria-selected', t === btn ? 'true' : 'false'); });
            panes.forEach(function (p) { p.hidden = p.dataset.semTplPane !== target; });
            if (target === 'playbook') loadTree();
        });
    });
})();
</script>
@endsection
