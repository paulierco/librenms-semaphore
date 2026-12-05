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
    $allowManage = !empty($canManage);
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
    <div class="alert alert-danger" data-sem-proj-err hidden style="margin:10px 0 0;padding:6px 10px;font-size:12px"></div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;margin-top:12px">
        <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <strong style="font-size:12px">Repositories ({{ count($repos) }})</strong>
            @forelse($repos as $repo)
                <div style="margin-top:8px;font-size:12px;display:flex;justify-content:space-between;align-items:flex-start;gap:6px">
                    <div>
                        <div><strong>{{ $repo['name'] ?: 'Repository #'.$repo['id'] }}</strong></div>
                        @if($repo['git_url'] !== '')<div class="sem-sub"><code>{{ $repo['git_url'] }}</code></div>@endif
                        @if($repo['git_branch'] !== '')<div class="sem-sub">Branch: <code>{{ $repo['git_branch'] }}</code></div>@endif
                    </div>
                    @if($allowManage)
                        <button type="button" class="btn btn-link btn-xs" style="color:#b42318;padding:0" data-sem-del-resource="repositories" data-sem-del-id="{{ $repo['id'] }}" data-sem-del-label="{{ $repo['name'] }}" title="Delete repository">&times;</button>
                    @endif
                </div>
            @empty
                <div class="sem-sub" style="margin-top:6px">No repositories returned.</div>
            @endforelse
            @if($allowManage)
                <details style="margin-top:10px;font-size:12px">
                    <summary style="cursor:pointer;font-weight:600">+ Add Repository</summary>
                    <form data-sem-create-resource="repositories" style="margin-top:8px;display:flex;flex-direction:column;gap:6px">
                        <input name="name" type="text" required maxlength="100" class="form-control input-sm" placeholder="Name (e.g. Network Playbooks)">
                        <input name="git_url" type="text" required maxlength="300" class="form-control input-sm" placeholder="Git URL or local path">
                        <input name="git_branch" type="text" maxlength="120" value="main" class="form-control input-sm" placeholder="Branch (e.g. main)">
                        <select name="ssh_key_id" required class="form-control input-sm">
                            @forelse($keys as $k)
                                <option value="{{ $k['id'] }}">Key: {{ $k['name'] ?: 'Key #'.$k['id'] }} ({{ $k['type'] }})</option>
                            @empty
                                <option value="0">— Create a Key Store entry first —</option>
                            @endforelse
                        </select>
                        <button type="submit" class="btn btn-primary btn-xs">Create repository</button>
                    </form>
                </details>
            @endif
        </div>

        <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <strong style="font-size:12px">Inventories ({{ count($invs) }})</strong>
            @forelse($invs as $inv)
                <div style="margin-top:8px;font-size:12px;display:flex;justify-content:space-between;align-items:center;gap:6px">
                    <div>
                        <strong>{{ $inv['name'] ?: 'Inventory #'.$inv['id'] }}</strong>
                        @if($inv['type'] !== '')<span class="sem-badge sem-badge-muted" style="margin-left:4px">{{ $inv['type'] }}</span>@endif
                    </div>
                    @if($allowManage)
                        <button type="button" class="btn btn-link btn-xs" style="color:#b42318;padding:0" data-sem-del-resource="inventories" data-sem-del-id="{{ $inv['id'] }}" data-sem-del-label="{{ $inv['name'] }}" title="Delete inventory">&times;</button>
                    @endif
                </div>
            @empty
                <div class="sem-sub" style="margin-top:6px">No inventories returned.</div>
            @endforelse
            @if($allowManage)
                <details style="margin-top:10px;font-size:12px">
                    <summary style="cursor:pointer;font-weight:600">+ Add Inventory</summary>
                    <form data-sem-create-resource="inventories" style="margin-top:8px;display:flex;flex-direction:column;gap:6px">
                        <input name="name" type="text" required maxlength="100" class="form-control input-sm" placeholder="Inventory name">
                        <select name="type" class="form-control input-sm">
                            <option value="static">Static (INI)</option>
                            <option value="static-yaml">Static YAML</option>
                            <option value="file">File / Dynamic script path</option>
                        </select>
                        <textarea name="inventory" rows="3" required class="form-control input-sm" placeholder="[switches]&#10;sw1.lan ansible_host=10.0.0.1"></textarea>
                        <select name="ssh_key_id" required class="form-control input-sm">
                            @forelse($keys as $k)
                                <option value="{{ $k['id'] }}">SSH Key: {{ $k['name'] ?: 'Key #'.$k['id'] }} ({{ $k['type'] }})</option>
                            @empty
                                <option value="0">— Create a Key Store entry first —</option>
                            @endforelse
                        </select>
                        <button type="submit" class="btn btn-primary btn-xs">Create inventory</button>
                    </form>
                </details>
            @endif
        </div>

        <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <strong style="font-size:12px">Variable Groups ({{ count($envs) }})</strong>
            <div class="sem-sub">Names only — secret values are never exposed by this plugin.</div>
            @forelse($envs as $env)
                <div style="margin-top:6px;font-size:12px;display:flex;justify-content:space-between;align-items:center;gap:6px">
                    <strong>{{ $env['name'] ?: 'Environment #'.$env['id'] }}</strong>
                    @if($allowManage)
                        <button type="button" class="btn btn-link btn-xs" style="color:#b42318;padding:0" data-sem-del-resource="environments" data-sem-del-id="{{ $env['id'] }}" data-sem-del-label="{{ $env['name'] }}" title="Delete variable group">&times;</button>
                    @endif
                </div>
            @empty
                <div class="sem-sub" style="margin-top:6px">No variable groups returned.</div>
            @endforelse
            @if($allowManage)
                <details style="margin-top:10px;font-size:12px">
                    <summary style="cursor:pointer;font-weight:600">+ Add Variable Group</summary>
                    <form data-sem-create-resource="environments" style="margin-top:8px;display:flex;flex-direction:column;gap:6px">
                        <input name="name" type="text" required maxlength="100" class="form-control input-sm" placeholder="Variable group name">
                        <textarea name="json" rows="2" class="form-control input-sm" placeholder='Extra vars JSON: {"ansible_network_os":"routeros"}'>{}</textarea>
                        <textarea name="env" rows="2" class="form-control input-sm" placeholder='Env vars JSON: {}'>{}</textarea>
                        <button type="submit" class="btn btn-primary btn-xs">Create variable group</button>
                    </form>
                </details>
            @endif
        </div>

        <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <strong style="font-size:12px">Key Store ({{ count($keys) }})</strong>
            <div class="sem-sub">Write-only creation — private keys &amp; passwords are never displayed.</div>
            @forelse($keys as $key)
                <div style="margin-top:6px;font-size:12px;display:flex;justify-content:space-between;align-items:center;gap:6px">
                    <div>
                        <strong>{{ $key['name'] ?: 'Key #'.$key['id'] }}</strong>
                        @if(($key['type'] ?? '') !== '')<span class="sem-badge sem-badge-muted" style="margin-left:4px">{{ $key['type'] }}</span>@endif
                    </div>
                    @if($allowManage)
                        <button type="button" class="btn btn-link btn-xs" style="color:#b42318;padding:0" data-sem-del-resource="keys" data-sem-del-id="{{ $key['id'] }}" data-sem-del-label="{{ $key['name'] }}" title="Delete key">&times;</button>
                    @endif
                </div>
            @empty
                <div class="sem-sub" style="margin-top:6px">No keys returned.</div>
            @endforelse
            @if($allowManage)
                <details style="margin-top:10px;font-size:12px">
                    <summary style="cursor:pointer;font-weight:600">+ Add Access Key</summary>
                    <form data-sem-create-resource="keys" style="margin-top:8px;display:flex;flex-direction:column;gap:6px">
                        <input name="name" type="text" required maxlength="100" class="form-control input-sm" placeholder="Key name (e.g. Switch Admin)">
                        <select name="type" class="form-control input-sm" data-sem-key-type>
                            <option value="none">None (no auth / public Git)</option>
                            <option value="login_password">Login with password</option>
                            <option value="ssh">SSH private key</option>
                        </select>
                        <input name="login" type="text" class="form-control input-sm" placeholder="Username (optional for None)">
                        <input name="password" type="password" class="form-control input-sm" placeholder="Password (for login_password)" data-sem-key-pass hidden>
                        <textarea name="private_key" rows="3" class="form-control input-sm" placeholder="-----BEGIN OPENSSH PRIVATE KEY-----" data-sem-key-ssh hidden></textarea>
                        <input name="passphrase" type="password" class="form-control input-sm" placeholder="SSH key passphrase (optional)" data-sem-key-ssh hidden>
                        <button type="submit" class="btn btn-primary btn-xs">Create access key</button>
                    </form>
                </details>
            @endif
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
