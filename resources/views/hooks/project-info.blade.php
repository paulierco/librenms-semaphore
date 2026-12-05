@php
    $repos = $projectInfo['repositories'] ?? [];
    $invs = $projectInfo['inventories'] ?? [];
    $envs = $projectInfo['environments'] ?? [];
@endphp
<div data-sem-history-pane="project-info" hidden>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;margin-top:12px">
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
    </div>
</div>
