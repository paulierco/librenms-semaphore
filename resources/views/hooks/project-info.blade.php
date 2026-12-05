@php
    $repos = $projectInfo['repositories'] ?? [];
    $invs = $projectInfo['inventories'] ?? [];
    $envs = $projectInfo['environments'] ?? [];
    $keys = $projectInfo['keys'] ?? [];
    $integrations = $projectInfo['integrations'] ?? [];
    $runners = $projectInfo['runners'] ?? [];
    $sysInfo = $projectInfo['system'] ?? ['version' => '', 'ansible' => ''];
    $projMeta = $projectInfo['project'] ?? ['id' => 0, 'name' => '', 'alert' => false, 'alert_chat' => '', 'max_parallel_tasks' => 0];
    $projUsers = $projectInfo['users'] ?? [];
    $currentRole = (string) ($projectInfo['currentRole'] ?? '');
    $secretStorages = $projectInfo['secretStorages'] ?? [];
    $allUsers = $projectInfo['allUsers'] ?? [];
    $apiTokens = $projectInfo['apiTokens'] ?? [];
    $allowManageUsers = !empty($canManageUsers);
    $memberIds = [];
    foreach ($projUsers as $pu0) {
        $memberIds[(int) ($pu0['id'] ?? 0)] = true;
    }
    $pickableUsers = [];
    foreach ($allUsers as $au) {
        if (! isset($memberIds[(int) $au['id']])) {
            $pickableUsers[] = $au;
        }
    }
    $groupsForSync = $syncGroups ?? [];
    $tplList = $templates ?? [];
    $tplNames = [];
    foreach ($tplList as $t) {
        $tplNames[(int) ($t['id'] ?? 0)] = (string) ($t['name'] ?? '');
    }
    $backupProjectId = (int) ($activeProjectId ?? 0);
    $allowManage = !empty($canManage);
@endphp
<div data-sem-history-pane="project-info" hidden>
    @if(!empty($canRun) && $backupProjectId > 0)
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-top:12px;padding:10px 12px;border:1px solid var(--sem-border);border-radius:7px;background:var(--sem-stripe)">
            <div style="font-size:12px">
                <strong>Project: {{ ($projMeta['name'] ?? '') !== '' ? $projMeta['name'] : '#'.$backupProjectId }}</strong>
                @if($currentRole !== '')<span class="sem-badge sem-badge-muted" style="margin-left:6px">API role: {{ $currentRole }}</span>@endif
                @if((int) ($projMeta['max_parallel_tasks'] ?? 0) > 0)
                    <span class="sem-sub" style="margin-left:6px">Max parallel tasks: <code>{{ $projMeta['max_parallel_tasks'] }}</code></span>
                @endif
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                <a href="{{ route('semaphore.backup', ['project' => $backupProjectId]) }}" class="btn btn-default btn-xs" data-sem-backup-btn>
                    <i class="fa fa-download"></i> Download Backup (JSON)
                </a>
            </div>
        </div>
    @endif

    @if($allowManage && $backupProjectId > 0)
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:10px;margin-top:10px">
            <details style="border:1px solid var(--sem-border);border-radius:7px;padding:8px 12px;background:var(--sem-stripe);font-size:12px">
                <summary style="cursor:pointer;font-weight:600">Project Settings (parallel limit &amp; alerts)</summary>
                <form data-sem-update-project-form style="margin-top:8px;display:flex;flex-direction:column;gap:6px">
                    <input name="name" type="text" required maxlength="100" value="{{ $projMeta['name'] ?? '' }}" class="form-control input-sm" placeholder="Project name">
                    <input name="max_parallel_tasks" type="number" min="0" max="100" value="{{ (int) ($projMeta['max_parallel_tasks'] ?? 0) }}" class="form-control input-sm" placeholder="Max parallel tasks (0 = unlimited)">
                    <input name="alert_chat" type="text" maxlength="120" value="{{ $projMeta['alert_chat'] ?? '' }}" class="form-control input-sm" placeholder="Alert chat ID (optional)">
                    <label style="font-weight:normal;margin:0"><input type="checkbox" name="alert" value="1" @checked(!empty($projMeta['alert']))> Enable Semaphore task alerts</label>
                    <button type="submit" class="btn btn-primary btn-xs">Save project settings</button>
                </form>
            </details>
            <details style="border:1px solid var(--sem-border);border-radius:7px;padding:8px 12px;background:var(--sem-stripe);font-size:12px">
                <summary style="cursor:pointer;font-weight:600">+ Create New Project / Restore Backup</summary>
                <form data-sem-create-project-form style="margin-top:8px;display:flex;flex-direction:column;gap:6px;padding-bottom:8px;border-bottom:1px solid var(--sem-border)">
                    <input name="name" type="text" required maxlength="100" class="form-control input-sm" placeholder="New project name">
                    <input name="max_parallel_tasks" type="number" min="0" max="100" value="0" class="form-control input-sm" placeholder="Max parallel tasks (0 = unlimited)">
                    <button type="submit" class="btn btn-primary btn-xs">Create project</button>
                </form>
                <form data-sem-restore-project-form style="margin-top:8px;display:flex;flex-direction:column;gap:6px">
                    <textarea name="backup_json" rows="2" required class="form-control input-sm" placeholder="Paste Semaphore project backup JSON here…"></textarea>
                    <button type="submit" class="btn btn-default btn-xs">Restore project from JSON</button>
                </form>
            </details>
        </div>
    @endif

    <div class="alert alert-success" data-sem-proj-ok hidden style="margin:10px 0 0;padding:6px 10px;font-size:12px"></div>
    <div class="alert alert-danger" data-sem-proj-err hidden style="margin:10px 0 0;padding:6px 10px;font-size:12px"></div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;margin-top:12px">
        <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <strong style="font-size:12px">Repositories ({{ count($repos) }})</strong>
            @forelse($repos as $repo)
                @php
                    $repoEditJson = json_encode(['id' => $repo['id'], 'name' => $repo['name'], 'git_url' => $repo['git_url'], 'git_branch' => $repo['git_branch']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                @endphp
                <div style="margin-top:8px;font-size:12px;display:flex;justify-content:space-between;align-items:flex-start;gap:6px">
                    <div>
                        <div><strong>{{ $repo['name'] ?: 'Repository #'.$repo['id'] }}</strong></div>
                        @if($repo['git_url'] !== '')<div class="sem-sub"><code>{{ $repo['git_url'] }}</code></div>@endif
                        @if($repo['git_branch'] !== '')<div class="sem-sub">Branch: <code>{{ $repo['git_branch'] }}</code></div>@endif
                    </div>
                    @if($allowManage)
                        <span style="white-space:nowrap">
                            <button type="button" class="btn btn-link btn-xs" style="padding:0 4px" data-sem-edit-resource="repositories" data-sem-edit-payload="{{ $repoEditJson }}" title="Edit repository">Edit</button>
                            <button type="button" class="btn btn-link btn-xs" style="color:#b42318;padding:0" data-sem-del-resource="repositories" data-sem-del-id="{{ $repo['id'] }}" data-sem-del-label="{{ $repo['name'] }}" title="Delete repository">&times;</button>
                        </span>
                    @endif
                </div>
            @empty
                <div class="sem-sub" style="margin-top:6px">No repositories returned.</div>
            @endforelse
            @if($allowManage)
                <details style="margin-top:10px;font-size:12px" data-sem-resource-details="repositories">
                    <summary style="cursor:pointer;font-weight:600" data-sem-resource-summary="repositories">+ Add Repository</summary>
                    <form data-sem-create-resource="repositories" style="margin-top:8px;display:flex;flex-direction:column;gap:6px">
                        <input type="hidden" name="edit_id" value="0">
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
                        <button type="submit" class="btn btn-primary btn-xs" data-sem-resource-submit="repositories">Create repository</button>
                    </form>
                </details>
            @endif
        </div>

        <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <strong style="font-size:12px">Inventories ({{ count($invs) }})</strong>
            @forelse($invs as $inv)
                @php
                    $invEditJson = json_encode(['id' => $inv['id'], 'name' => $inv['name'], 'type' => $inv['type']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                @endphp
                <div style="margin-top:8px;font-size:12px;display:flex;justify-content:space-between;align-items:center;gap:6px">
                    <div>
                        <strong>{{ $inv['name'] ?: 'Inventory #'.$inv['id'] }}</strong>
                        @if($inv['type'] !== '')<span class="sem-badge sem-badge-muted" style="margin-left:4px">{{ $inv['type'] }}</span>@endif
                    </div>
                    @if($allowManage)
                        <span style="white-space:nowrap">
                            <button type="button" class="btn btn-link btn-xs" style="padding:0 4px" data-sem-edit-resource="inventories" data-sem-edit-payload="{{ $invEditJson }}" title="Edit inventory">Edit</button>
                            <button type="button" class="btn btn-link btn-xs" style="color:#b42318;padding:0" data-sem-del-resource="inventories" data-sem-del-id="{{ $inv['id'] }}" data-sem-del-label="{{ $inv['name'] }}" title="Delete inventory">&times;</button>
                        </span>
                    @endif
                </div>
            @empty
                <div class="sem-sub" style="margin-top:6px">No inventories returned.</div>
            @endforelse
            @if($allowManage)
                <details style="margin-top:10px;font-size:12px" data-sem-resource-details="inventories">
                    <summary style="cursor:pointer;font-weight:600" data-sem-resource-summary="inventories">+ Add Inventory</summary>
                    <form data-sem-create-resource="inventories" style="margin-top:8px;display:flex;flex-direction:column;gap:6px">
                        <input type="hidden" name="edit_id" value="0">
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
                        <button type="submit" class="btn btn-primary btn-xs" data-sem-resource-submit="inventories">Create inventory</button>
                    </form>
                </details>
                <details style="margin-top:8px;font-size:12px">
                    <summary style="cursor:pointer;font-weight:600"><i class="fa fa-refresh"></i> Sync from LibreNMS</summary>
                    <form data-sem-sync-inventory-form style="margin-top:8px;display:flex;flex-direction:column;gap:6px">
                        <div class="sem-sub" style="margin:0">Pushes authorized LibreNMS devices as a static INI inventory with <code>ansible_host</code>, <code>ansible_network_os</code>, and <code>os_*</code> groups.</div>
                        <select name="group_id" class="form-control input-sm">
                            <option value="0">All authorized LibreNMS devices</option>
                            @foreach($groupsForSync as $sg)
                                <option value="{{ $sg['id'] }}">Device Group: {{ $sg['name'] }} ({{ $sg['count'] }})</option>
                            @endforeach
                        </select>
                        <select name="inventory_id" class="form-control input-sm">
                            <option value="0">Create a new inventory</option>
                            @foreach($invs as $inv)
                                <option value="{{ $inv['id'] }}">Overwrite: {{ $inv['name'] ?: 'Inventory #'.$inv['id'] }}</option>
                            @endforeach
                        </select>
                        <input name="name" type="text" maxlength="100" class="form-control input-sm" placeholder="Inventory name (default: LibreNMS - &lt;group&gt;)">
                        <select name="ssh_key_id" required class="form-control input-sm">
                            @forelse($keys as $k)
                                <option value="{{ $k['id'] }}">SSH Key: {{ $k['name'] ?: 'Key #'.$k['id'] }} ({{ $k['type'] }})</option>
                            @empty
                                <option value="0">— Create a Key Store entry first —</option>
                            @endforelse
                        </select>
                        <button type="submit" class="btn btn-success btn-xs">Sync to Semaphore</button>
                    </form>
                </details>
            @endif
        </div>

        <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <strong style="font-size:12px">Variable Groups ({{ count($envs) }})</strong>
            <div class="sem-sub">Names only — secret values are never exposed by this plugin.</div>
            @forelse($envs as $env)
                @php
                    $envEditJson = json_encode(['id' => $env['id'], 'name' => $env['name']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                @endphp
                <div style="margin-top:6px;font-size:12px;display:flex;justify-content:space-between;align-items:center;gap:6px">
                    <strong>{{ $env['name'] ?: 'Environment #'.$env['id'] }}</strong>
                    @if($allowManage)
                        <span style="white-space:nowrap">
                            <button type="button" class="btn btn-link btn-xs" style="padding:0 4px" data-sem-edit-resource="environments" data-sem-edit-payload="{{ $envEditJson }}" title="Overwrite variable group">Edit</button>
                            <button type="button" class="btn btn-link btn-xs" style="color:#b42318;padding:0" data-sem-del-resource="environments" data-sem-del-id="{{ $env['id'] }}" data-sem-del-label="{{ $env['name'] }}" title="Delete variable group">&times;</button>
                        </span>
                    @endif
                </div>
            @empty
                <div class="sem-sub" style="margin-top:6px">No variable groups returned.</div>
            @endforelse
            @if($allowManage)
                <details style="margin-top:10px;font-size:12px" data-sem-resource-details="environments">
                    <summary style="cursor:pointer;font-weight:600" data-sem-resource-summary="environments">+ Add Variable Group</summary>
                    <form data-sem-create-resource="environments" style="margin-top:8px;display:flex;flex-direction:column;gap:6px">
                        <input type="hidden" name="edit_id" value="0">
                        <input name="name" type="text" required maxlength="100" class="form-control input-sm" placeholder="Variable group name">
                        <textarea name="json" rows="2" class="form-control input-sm" placeholder='Extra vars JSON: {"ansible_network_os":"routeros"}'>{}</textarea>
                        <textarea name="env" rows="2" class="form-control input-sm" placeholder='Env vars JSON: {}'>{}</textarea>
                        <button type="submit" class="btn btn-primary btn-xs" data-sem-resource-submit="environments">Create variable group</button>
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
                <div style="margin-top:6px;font-size:12px;display:flex;justify-content:space-between;align-items:flex-start;gap:6px">
                    <div>
                        <strong>{{ $intg['name'] ?: 'Integration #'.$intg['id'] }}</strong>
                        @if($intgTplName !== '')<div class="sem-sub">Template: {{ $intgTplName }}</div>@endif
                    </div>
                    @if($allowManage)
                        <span style="white-space:nowrap">
                            <button type="button" class="btn btn-link btn-xs" style="padding:0 4px" data-sem-inspect-intg="{{ $intg['id'] }}" data-sem-intg-name="{{ $intg['name'] ?: 'Integration #'.$intg['id'] }}" title="Configure aliases, matchers, and extracted values">Configure</button>
                            <button type="button" class="btn btn-link btn-xs" style="color:#b42318;padding:0" data-sem-del-resource="integrations" data-sem-del-id="{{ $intg['id'] }}" data-sem-del-label="{{ $intg['name'] }}" title="Delete integration">&times;</button>
                        </span>
                    @endif
                </div>
            @empty
                <div class="sem-sub" style="margin-top:6px">No webhook integrations configured.</div>
            @endforelse
            @if($allowManage && count($tplList) > 0)
                <details style="margin-top:10px;font-size:12px">
                    <summary style="cursor:pointer;font-weight:600">+ Add Webhook Integration</summary>
                    <form data-sem-create-resource="integrations" style="margin-top:8px;display:flex;flex-direction:column;gap:6px">
                        <input name="name" type="text" required maxlength="100" class="form-control input-sm" placeholder="Integration name (e.g. LibreNMS Alert Hook)">
                        <select name="template_id" required class="form-control input-sm">
                            @foreach($tplList as $t)
                                <option value="{{ $t['id'] }}">{{ $t['name'] }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="btn btn-primary btn-xs">Create integration</button>
                    </form>
                </details>
            @endif
        </div>

        <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <strong style="font-size:12px">Project Team ({{ count($projUsers) }})</strong>
            @forelse($projUsers as $pu)
                <div style="margin-top:6px;font-size:12px;display:flex;justify-content:space-between;align-items:center;gap:6px">
                    <div>
                        <strong>{{ $pu['name'] ?: ($pu['username'] ?: 'User #'.$pu['id']) }}</strong>
                        @if($pu['username'] !== '')<span class="sem-sub">({{ $pu['username'] }})</span>@endif
                    </div>
                    <div style="display:inline-flex;align-items:center;gap:4px">
                        @if($allowManage && (int) $pu['id'] > 0)
                            <select class="form-control input-sm" style="height:22px;padding:0 4px;font-size:11px;width:auto" data-sem-user-role="{{ $pu['id'] }}">
                                @foreach(['owner', 'manager', 'task_runner', 'guest'] as $rOpt)
                                    <option value="{{ $rOpt }}" @selected($pu['role'] === $rOpt)>{{ $rOpt }}</option>
                                @endforeach
                            </select>
                            <button type="button" class="btn btn-link btn-xs" style="color:#b42318;padding:0" data-sem-del-resource="users" data-sem-del-id="{{ $pu['id'] }}" data-sem-del-label="{{ $pu['username'] ?: 'User #'.$pu['id'] }}" title="Remove member">&times;</button>
                        @else
                            <span class="sem-badge sem-badge-muted">{{ $pu['role'] ?: 'member' }}</span>
                        @endif
                    </div>
                </div>
            @empty
                <div class="sem-sub" style="margin-top:6px">No project team members returned.</div>
            @endforelse
            @if($allowManage)
                <details style="margin-top:10px;font-size:12px">
                    <summary style="cursor:pointer;font-weight:600">+ Add Team Member</summary>
                    <form data-sem-create-resource="users" style="margin-top:8px;display:flex;flex-direction:column;gap:6px">
                        @if(count($pickableUsers) > 0)
                            <select name="user_id" required class="form-control input-sm">
                                @foreach($pickableUsers as $au)
                                    <option value="{{ $au['id'] }}">{{ $au['name'] !== '' ? $au['name'] : 'User #'.$au['id'] }}@if($au['username'] !== '') ({{ $au['username'] }})@endif</option>
                                @endforeach
                            </select>
                        @else
                            <input name="user_id" type="number" min="1" required class="form-control input-sm" placeholder="Semaphore User ID">
                            <div class="sem-sub" style="margin:0">User list requires a Semaphore admin API token; enter the numeric user ID instead.</div>
                        @endif
                        <select name="role" class="form-control input-sm">
                            <option value="task_runner">task_runner</option>
                            <option value="manager">manager</option>
                            <option value="owner">owner</option>
                            <option value="guest">guest</option>
                        </select>
                        <button type="submit" class="btn btn-primary btn-xs">Add member</button>
                    </form>
                </details>
            @endif
        </div>

        <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <strong style="font-size:12px">System, Runners &amp; Secret Storages</strong>
            @if(($sysInfo['version'] ?? '') !== '' || ($sysInfo['ansible'] ?? '') !== '')
                <div class="sem-sub" style="margin-top:4px">
                    @if(($sysInfo['version'] ?? '') !== '')Semaphore <code>{{ $sysInfo['version'] }}</code>@endif
                    @if(($sysInfo['ansible'] ?? '') !== '') · Ansible <code>{{ $sysInfo['ansible'] }}</code>@endif
                </div>
            @endif
            @forelse($runners as $runner)
                <div style="margin-top:6px;font-size:12px;display:flex;justify-content:space-between;align-items:center;gap:6px">
                    <div>
                        <strong>{{ $runner['name'] ?: 'Runner #'.$runner['id'] }}</strong>
                        <span class="sem-badge {{ !empty($runner['active']) ? 'sem-badge-ok' : 'sem-badge-warn' }}" style="margin-left:4px" data-sem-runner-badge="{{ $runner['id'] }}">
                            {{ ($runner['state'] ?? '') !== '' ? $runner['state'] : (!empty($runner['active']) ? 'active' : 'inactive') }}
                        </span>
                        @if(($runner['tag'] ?? '') !== '')<span class="sem-badge sem-badge-muted" style="margin-left:4px">{{ $runner['tag'] }}</span>@endif
                    </div>
                    @if($allowManage && (int) ($runner['id'] ?? 0) > 0)
                        <span style="white-space:nowrap">
                            <button type="button" class="btn btn-default btn-xs" data-sem-toggle-runner="{{ $runner['id'] }}" data-sem-runner-active="{{ !empty($runner['active']) ? '1' : '0' }}">{{ !empty($runner['active']) ? 'Pause' : 'Resume' }}</button>
                            <button type="button" class="btn btn-link btn-xs" style="color:#b42318;padding:0 2px" data-sem-del-resource="runners" data-sem-del-id="{{ $runner['id'] }}" data-sem-del-label="{{ $runner['name'] ?: 'Runner #'.$runner['id'] }}" title="Delete runner">&times;</button>
                        </span>
                    @endif
                </div>
            @empty
                <div class="sem-sub" style="margin-top:6px">Built-in local Semaphore runner (no remote runners configured).</div>
            @endforelse
            @if(count($secretStorages) > 0)
                <div style="margin-top:10px;padding-top:8px;border-top:1px solid var(--sem-border)">
                    <strong style="font-size:11px">Secret Storages ({{ count($secretStorages) }})</strong>
                    @foreach($secretStorages as $ss)
                        <div style="margin-top:4px;font-size:12px">
                            <strong>{{ $ss['name'] ?: 'Storage #'.$ss['id'] }}</strong>
                            @if(($ss['type'] ?? '') !== '')<span class="sem-badge sem-badge-muted" style="margin-left:4px">{{ $ss['type'] }}</span>@endif
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        @if($allowManageUsers)
            <div style="border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
                <strong style="font-size:12px">Semaphore Users ({{ count($allUsers) }}) &amp; API Tokens ({{ count($apiTokens) }})</strong>
                <div class="sem-sub">Global Semaphore administration — gated by <code>SEMAPHORE_MANAGE_USERS</code>.</div>
                @foreach($allUsers as $gu)
                    <div style="margin-top:6px;font-size:12px;display:flex;justify-content:space-between;align-items:center;gap:6px">
                        <div>
                            <strong>{{ $gu['name'] ?: $gu['username'] }}</strong>
                            @if($gu['username'] !== '')<span class="sem-sub">({{ $gu['username'] }})</span>@endif
                            @if(!empty($gu['admin']))<span class="sem-badge sem-badge-warn" style="margin-left:4px">admin</span>@endif
                        </div>
                        <button type="button" class="btn btn-link btn-xs" style="color:#b42318;padding:0" data-sem-del-resource="global_users" data-sem-del-id="{{ $gu['id'] }}" data-sem-del-label="{{ $gu['username'] ?: 'User #'.$gu['id'] }}" title="Delete Semaphore user">&times;</button>
                    </div>
                @endforeach
                <details style="margin-top:8px;font-size:12px">
                    <summary style="cursor:pointer;font-weight:600">+ Create Semaphore User</summary>
                    <form data-sem-create-resource="global_users" style="margin-top:8px;display:flex;flex-direction:column;gap:6px">
                        <input name="name" type="text" required maxlength="100" class="form-control input-sm" placeholder="Full name">
                        <input name="username" type="text" required maxlength="64" class="form-control input-sm" placeholder="Username">
                        <input name="email" type="email" required maxlength="120" class="form-control input-sm" placeholder="Email">
                        <input name="password" type="password" required minlength="8" maxlength="128" class="form-control input-sm" placeholder="Password (min 8 chars)">
                        <label style="font-weight:normal;margin:0"><input type="checkbox" name="admin" value="1"> Semaphore global admin</label>
                        <button type="submit" class="btn btn-primary btn-xs">Create user</button>
                    </form>
                </details>

                <div style="margin-top:10px;padding-top:8px;border-top:1px solid var(--sem-border)">
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:6px">
                        <strong style="font-size:11px">API Tokens</strong>
                        <button type="button" class="btn btn-default btn-xs" data-sem-create-token>Generate token</button>
                    </div>
                    <div class="alert alert-warning" data-sem-new-token-box hidden style="margin:6px 0 0;padding:6px 8px;font-size:11px;word-break:break-all"></div>
                    @forelse($apiTokens as $tok)
                        <div style="margin-top:5px;font-size:11px;display:flex;justify-content:space-between;align-items:center;gap:6px">
                            <span>
                                <code>{{ substr((string) $tok['id'], 0, 12) }}…</code>
                                @if(!empty($tok['expired']))<span class="sem-badge sem-badge-err" style="margin-left:4px">expired</span>@endif
                            </span>
                            <button type="button" class="btn btn-link btn-xs" style="color:#b42318;padding:0" data-sem-revoke-token="{{ $tok['id'] }}" title="Revoke API token">Revoke</button>
                        </div>
                    @empty
                        <div class="sem-sub" style="margin-top:4px">No API tokens returned.</div>
                    @endforelse
                </div>
            </div>
        @endif
    </div>

    @if($allowManage)
        <div style="margin-top:12px;border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)" data-sem-intg-panel hidden>
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:8px">
                <strong style="font-size:13px" data-sem-intg-title>Webhook Integration Details</strong>
                <button type="button" class="btn btn-default btn-xs" data-sem-intg-close>Close</button>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:12px;font-size:12px">
                <div>
                    <div style="display:flex;justify-content:space-between;align-items:center">
                        <strong>Webhook Aliases (URLs)</strong>
                        <button type="button" class="btn btn-primary btn-xs" data-sem-intg-add-alias>+ Generate URL</button>
                    </div>
                    <div data-sem-intg-aliases style="margin-top:6px"></div>
                </div>
                <div>
                    <strong>Matchers (Filter Rules)</strong>
                    <div data-sem-intg-matchers style="margin-top:6px"></div>
                    <form data-sem-intg-matcher-form style="margin-top:8px;display:flex;flex-direction:column;gap:5px">
                        <input name="name" type="text" required class="form-control input-sm" placeholder="Matcher name (e.g. Match alert)">
                        <div style="display:flex;gap:4px">
                            <select name="match_type" class="form-control input-sm"><option value="body">body</option><option value="header">header</option></select>
                            <select name="method" class="form-control input-sm"><option value="equals">equals</option><option value="contains">contains</option><option value="unequals">unequals</option></select>
                        </div>
                        <input name="key" type="text" required class="form-control input-sm" placeholder="JSON path or header (e.g. state)">
                        <input name="value" type="text" required class="form-control input-sm" placeholder="Expected value (e.g. alert)">
                        <button type="submit" class="btn btn-default btn-xs">Add matcher</button>
                    </form>
                </div>
                <div>
                    <strong>Extracted Values (Payload → Ansible Vars)</strong>
                    <div data-sem-intg-values style="margin-top:6px"></div>
                    <form data-sem-intg-value-form style="margin-top:8px;display:flex;flex-direction:column;gap:5px">
                        <input name="name" type="text" required class="form-control input-sm" placeholder="Extractor name (e.g. Device host)">
                        <div style="display:flex;gap:4px">
                            <select name="value_source" class="form-control input-sm"><option value="body">body</option><option value="header">header</option></select>
                            <select name="variable_type" class="form-control input-sm"><option value="environment">environment</option><option value="task">task</option></select>
                        </div>
                        <input name="key" type="text" required class="form-control input-sm" placeholder="Payload key (e.g. hostname)">
                        <input name="variable" type="text" required class="form-control input-sm" placeholder="Ansible var name (e.g. target_host)">
                        <button type="submit" class="btn btn-default btn-xs">Add extractor</button>
                    </form>
                </div>
            </div>
        </div>
    @endif
</div>
