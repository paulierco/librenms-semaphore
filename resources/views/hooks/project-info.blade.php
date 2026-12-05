@php
    $repos = $projectInfo['repositories'] ?? [];
    $invs = $projectInfo['inventories'] ?? [];
    $envs = $projectInfo['environments'] ?? [];
    $keys = $projectInfo['keys'] ?? [];
    $integrations = $projectInfo['integrations'] ?? [];
    $runners = $projectInfo['runners'] ?? [];
    $sysInfo = $projectInfo['system'] ?? ['version' => '', 'ansible' => ''];
    $tplNames = [];
    foreach (($templates ?? []) as $t) {
        $tplNames[(int) ($t['id'] ?? 0)] = (string) ($t['name'] ?? '');
    }
    $backupProjectId = (int) ($activeProjectId ?? 0);
@endphp
<div data-sem-history-pane="project-info" hidden>
    @if(!empty($canRun) && $backupProjectId > 0)
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-top:12px;padding:10px 12px;border:1px solid var(--sem-border);border-radius:7px;background:var(--sem-stripe)">
            <div style="font-size:12px">
                <strong>Project Backup</strong>
                <span class="sem-sub" style="margin-left:6px">Download a Semaphore JSON snapshot of this project (admin-only, uncached).</span>
            </div>
            <a href="{{ route('semaphore.backup', ['project' => $backupProjectId]) }}" class="btn btn-default btn-xs" data-sem-backup-btn>
                <i class="fa fa-download"></i> Download Project Backup (JSON)
            </a>
        </div>
    @endif
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px;margin-top:12px">
        <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <strong style="font-size:12px">Repositories ({{ count($repos) }})</strong>
            @forelse($repos as $repo)
                <div style="margin-top:8px;font-size:12px">
                    <div><strong>{{ $repo['name'] ?: 'Repository #'.$repo['id'] }}</strong></div>
                    @if($repo['git_url'] !== '')<div class="sem-sub"><code>{{ $repo['git_url'] }}</code></div>@endif
                    @if($repo['git_branch'] !== '')<div class="sem-sub">Branch: <code>{{ $repo['git_branch'] }}</code></div>@endif
                </div>
            @empty
                <div class="sem-sub" style="margin-top:6px">No repositories returned.</div>
            @endforelse
        </div>
        <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <strong style="font-size:12px">Inventories ({{ count($invs) }})</strong>
            @forelse($invs as $inv)
                <div style="margin-top:8px;font-size:12px">
                    <strong>{{ $inv['name'] ?: 'Inventory #'.$inv['id'] }}</strong>
                    @if($inv['type'] !== '')<span class="sem-badge sem-badge-muted" style="margin-left:4px">{{ $inv['type'] }}</span>@endif
                </div>
            @empty
                <div class="sem-sub" style="margin-top:6px">No inventories returned.</div>
            @endforelse
        </div>
        <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <strong style="font-size:12px">Variable Groups ({{ count($envs) }})</strong>
            <div class="sem-sub">Names only — secret values are never exposed by this plugin.</div>
            @forelse($envs as $env)
                <div style="margin-top:6px;font-size:12px"><strong>{{ $env['name'] ?: 'Environment #'.$env['id'] }}</strong></div>
            @empty
                <div class="sem-sub" style="margin-top:6px">No variable groups returned.</div>
            @endforelse
        </div>
        <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <strong style="font-size:12px">Key Store ({{ count($keys) }})</strong>
            <div class="sem-sub">Names &amp; types only — private keys &amp; passwords are never exposed.</div>
            @forelse($keys as $key)
                <div style="margin-top:6px;font-size:12px">
                    <strong>{{ $key['name'] ?: 'Key #'.$key['id'] }}</strong>
                    @if(($key['type'] ?? '') !== '')<span class="sem-badge sem-badge-muted" style="margin-left:4px">{{ $key['type'] }}</span>@endif
                </div>
            @empty
                <div class="sem-sub" style="margin-top:6px">No keys returned.</div>
            @endforelse
        </div>
        <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <strong style="font-size:12px">Integrations ({{ count($integrations) }})</strong>
            @forelse($integrations as $intg)
                @php
                    $intgTplId = (int) ($intg['template_id'] ?? 0);
                    $intgTplName = $tplNames[$intgTplId] ?? ($intgTplId > 0 ? 'Template #'.$intgTplId : '');
                @endphp
                <div style="margin-top:6px;font-size:12px">
                    <strong>{{ $intg['name'] ?: 'Integration #'.$intg['id'] }}</strong>
                    @if($intgTplName !== '')<div class="sem-sub">Template: {{ $intgTplName }}</div>@endif
                </div>
            @empty
                <div class="sem-sub" style="margin-top:6px">No webhook integrations configured.</div>
            @endforelse
        </div>
        <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <strong style="font-size:12px">System &amp; Runners ({{ count($runners) }})</strong>
            @if(($sysInfo['version'] ?? '') !== '' || ($sysInfo['ansible'] ?? '') !== '')
                <div class="sem-sub" style="margin-top:4px">
                    @if(($sysInfo['version'] ?? '') !== '')Semaphore <code>{{ $sysInfo['version'] }}</code>@endif
                    @if(($sysInfo['ansible'] ?? '') !== '') · Ansible <code>{{ $sysInfo['ansible'] }}</code>@endif
                </div>
            @endif
            @forelse($runners as $runner)
                <div style="margin-top:6px;font-size:12px">
                    <strong>{{ $runner['name'] ?: 'Runner #'.$runner['id'] }}</strong>
                    <span class="sem-badge {{ !empty($runner['active']) ? 'sem-badge-ok' : 'sem-badge-warn' }}" style="margin-left:4px">
                        {{ ($runner['state'] ?? '') !== '' ? $runner['state'] : (!empty($runner['active']) ? 'active' : 'inactive') }}
                    </span>
                    @if(($runner['tag'] ?? '') !== '')<span class="sem-badge sem-badge-muted" style="margin-left:4px">{{ $runner['tag'] }}</span>@endif
                </div>
            @empty
                <div class="sem-sub" style="margin-top:6px">Built-in local Semaphore runner (no remote runners configured).</div>
            @endforelse
        </div>
    </div>
</div>
