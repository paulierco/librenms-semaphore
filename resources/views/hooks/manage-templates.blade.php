@php
    $repos = $projectInfo['repositories'] ?? [];
    $invs = $projectInfo['inventories'] ?? [];
    $envs = $projectInfo['environments'] ?? [];
    $viewList = $views ?? [];
    $tplList = $templates ?? [];
@endphp
<div data-sem-history-pane="manage-templates" hidden>
    @if(!empty($canManage))
        <div style="margin-top:12px;border:1px solid var(--sem-border);border-radius:7px;padding:12px 14px;background:var(--sem-stripe)">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px">
                <strong style="font-size:13px" data-sem-tpl-form-heading>Create New Task Template</strong>
                <button type="button" class="btn btn-default btn-xs" data-sem-tpl-form-reset hidden>Cancel edit / New template</button>
            </div>
            @if(count($repos) === 0 || count($invs) === 0)
                <div class="alert alert-info" style="margin:0 0 8px;padding:7px 10px;font-size:12px">
                    To create a Task Template, first add at least one <strong>Repository</strong> and one <strong>Inventory</strong> in the <strong>Project info</strong> tab.
                </div>
            @endif
            <form data-sem-tpl-crud-form>
                <input type="hidden" name="edit_template_id" value="0" data-sem-tpl-edit-id>
                <div class="sem-form-grid">
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Template name *</label>
                        <input name="name" type="text" required maxlength="120" class="form-control input-sm" placeholder="e.g. Backup Switch Config" style="width:210px">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Playbook filename *</label>
                        <input name="playbook" type="text" required maxlength="200" class="form-control input-sm" placeholder="e.g. playbooks/backup.yml" style="width:210px">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Repository *</label>
                        <select name="repository_id" required class="form-control input-sm" style="min-width:170px">
                            @forelse($repos as $r)
                                <option value="{{ $r['id'] }}">{{ $r['name'] ?: 'Repository #'.$r['id'] }}</option>
                            @empty
                                <option value="0">— Add repository first —</option>
                            @endforelse
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Inventory *</label>
                        <select name="inventory_id" required class="form-control input-sm" style="min-width:170px">
                            @forelse($invs as $inv)
                                <option value="{{ $inv['id'] }}">{{ $inv['name'] ?: 'Inventory #'.$inv['id'] }}</option>
                            @empty
                                <option value="0">— Add inventory first —</option>
                            @endforelse
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Variable group</label>
                        <select name="environment_id" class="form-control input-sm" style="min-width:160px">
                            <option value="0">— None —</option>
                            @foreach($envs as $env)
                                <option value="{{ $env['id'] }}">{{ $env['name'] ?: 'Environment #'.$env['id'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">View</label>
                        <select name="view_id" class="form-control input-sm" style="min-width:140px">
                            <option value="0">— None —</option>
                            @foreach($viewList as $v)
                                <option value="{{ $v['id'] }}">{{ $v['title'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="display:block;font-size:11px">Type</label>
                        <select name="type" class="form-control input-sm">
                            <option value="">Task</option>
                            <option value="build">Build</option>
                            <option value="deploy">Deploy</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0;flex:1;min-width:220px">
                        <label style="display:block;font-size:11px">Description</label>
                        <input name="description" type="text" maxlength="500" class="form-control input-sm" placeholder="Optional description" style="width:100%">
                    </div>
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;margin-top:8px;font-size:12px">
                    <label style="font-weight:normal;margin:0"><input type="checkbox" name="allow_override_limit" value="1" checked> Allow <code>--limit</code> override (recommended for LibreNMS)</label>
                    <label style="font-weight:normal;margin:0"><input type="checkbox" name="allow_override_branch_in_task" value="1"> Allow Git branch override</label>
                    <label style="font-weight:normal;margin:0"><input type="checkbox" name="allow_override_tags" value="1"> Allow <code>--tags</code></label>
                    <label style="font-weight:normal;margin:0"><input type="checkbox" name="allow_override_skip_tags" value="1"> Allow <code>--skip-tags</code></label>
                    <button type="button" class="btn btn-default btn-xs" data-sem-add-survey-row style="margin-left:auto"><i class="fa fa-plus"></i> Add survey variable</button>
                    <button type="submit" class="btn btn-primary btn-sm" data-sem-tpl-submit-btn>Create template</button>
                </div>
                <div data-sem-survey-builder style="margin-top:8px;display:flex;flex-direction:column;gap:6px"></div>
                <div class="alert alert-success" data-sem-tpl-crud-ok hidden style="margin:8px 0 0;padding:6px 10px;font-size:12px"></div>
                <div class="alert alert-danger" data-sem-tpl-crud-err hidden style="margin:8px 0 0;padding:6px 10px;font-size:12px"></div>
            </form>
        </div>

        <div style="margin-top:12px;border:1px solid var(--sem-border);border-radius:7px;padding:10px 14px;background:var(--sem-stripe)">
            <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between">
                <strong style="font-size:12px">Semaphore Views ({{ count($viewList) }})</strong>
                <form data-sem-create-view-form style="display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap">
                    <input name="title" type="text" required maxlength="80" class="form-control input-sm" placeholder="New view name (e.g. Upgrades)" style="width:200px">
                    <button type="submit" class="btn btn-default btn-xs">Add view</button>
                </form>
            </div>
            @if(count($viewList) > 0)
                <div style="margin-top:8px;display:flex;flex-wrap:wrap;gap:6px">
                    @foreach($viewList as $v)
                        <span class="sem-badge sem-badge-muted" style="display:inline-flex;align-items:center;gap:5px;padding:3px 8px">
                            {{ $v['title'] }}
                            <button type="button" class="btn btn-link btn-xs" style="padding:0;color:#b42318;line-height:1"
                                    data-sem-del-resource="views" data-sem-del-id="{{ $v['id'] }}" data-sem-del-label="{{ $v['title'] }}" title="Delete view">&times;</button>
                        </span>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    @if(count($tplList) > 0)
        <div class="table-responsive" style="margin-top:10px">
            <table class="sem-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Template</th>
                        <th>Playbook</th>
                        <th>Type</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($tplList as $t)
                        <tr data-sem-manage-tpl-row="{{ $t['id'] }}">
                            <td><code>#{{ $t['id'] }}</code></td>
                            <td><strong>{{ $t['name'] }}</strong></td>
                            <td><code>{{ $t['playbook'] }}</code></td>
                            <td><span class="sem-badge sem-badge-muted">{{ $t['type'] !== '' ? $t['type'] : 'task' }}</span></td>
                            <td>
                                @if(!empty($canManage))
                                    <button type="button" class="btn btn-default btn-xs" data-sem-edit-tpl="{{ $t['id'] }}">Edit</button>
                                    <button type="button" class="btn btn-default btn-xs" data-sem-clone-tpl="{{ $t['id'] }}" title="Duplicate this template into the Create form">Clone</button>
                                    <button type="button" class="btn btn-warning btn-xs" data-sem-stop-all-tpl="{{ $t['id'] }}" data-sem-stop-all-label="{{ $t['name'] }}" title="Stop all currently running tasks for this template">Stop all</button>
                                    <button type="button" class="btn btn-danger btn-xs" data-sem-del-resource="templates" data-sem-del-id="{{ $t['id'] }}" data-sem-del-label="{{ $t['name'] }}">Delete</button>
                                @else
                                    <span class="text-muted">Read-only</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
