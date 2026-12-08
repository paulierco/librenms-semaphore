@php
    $v = $values ?? [];
    $tokSource = (string) ($tokenSource ?? 'not set');
    $hasDb = !empty($hasDbSettings);
    $hasDbTok = !empty($hasDbToken);
    $isEmbedded = !empty($embedded);
@endphp
<div class="sem-settings-wrap" data-sem-settings-root data-sem-test-url="{{ route('semaphore.settings.test') }}" data-sem-csrf="{{ csrf_token() }}">
    <style>
        .sem-settings-wrap { --sem-border:#e5eaf2; --sem-card:#fff; --sem-muted:#68758a; --sem-ink:#1f2d42; --sem-stripe:#f6f8fb; color:var(--sem-ink); }
        .dark .sem-settings-wrap { --sem-border:#3e444c; --sem-card:#2e3338; --sem-muted:#9aa3ad; --sem-ink:#d6d9dd; --sem-stripe:#353a41; }
        .sem-set-card { border:1px solid var(--sem-border); background:var(--sem-card); border-radius:9px; padding:16px 18px; margin-bottom:14px; }
        .sem-set-section { border:1px solid var(--sem-border); background:var(--sem-stripe); border-radius:7px; padding:12px 14px; margin-bottom:12px; }
        .sem-set-section h4 { margin:0 0 10px; font-size:13px; font-weight:650; }
        .sem-set-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(260px,1fr)); gap:10px 14px; }
        .sem-set-sub { color:var(--sem-muted); font-size:11px; margin-top:3px; }
        .sem-set-check { display:flex; align-items:center; gap:7px; font-size:12px; font-weight:normal; margin:4px 0; cursor:pointer; }
    </style>

    <div class="sem-set-card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px">
            <div>
                <h3 style="margin:0;font-size:17px;font-weight:650">Semaphore Automation — Plugin Settings</h3>
                <div class="sem-set-sub">
                    Settings saved here are stored in LibreNMS (with the API token encrypted at rest) and override <code>.env</code> without requiring <code>config:clear</code>.
                    @if($hasDb) <strong>Database overrides active.</strong> @else Currently using <code>.env</code> defaults. @endif
                </div>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <a href="{{ route('semaphore.global') }}" class="btn btn-default btn-sm"><i class="fa fa-cogs"></i> Open Group Runner</a>
            </div>
        </div>

        @if(session('semaphore_settings_ok'))
            <div class="alert alert-success" style="padding:8px 12px;font-size:12px">{{ session('semaphore_settings_ok') }}</div>
        @endif
        @if(session('semaphore_settings_err'))
            <div class="alert alert-danger" style="padding:8px 12px;font-size:12px">{{ session('semaphore_settings_err') }}</div>
        @endif

        <form method="POST" action="{{ route('semaphore.settings.update') }}">
            @csrf

            <div class="sem-set-section">
                <h4>1. Semaphore API Connection</h4>
                <div class="sem-set-grid">
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-url" style="font-size:12px">Semaphore Base URL (<code>SEMAPHORE_URL</code>)</label>
                        <input id="sem-set-url" name="url" type="text" class="form-control input-sm" value="{{ old('url', $v['url'] ?? '') }}" placeholder="https://semaphore.example.net" data-sem-set-url>
                        <div class="sem-set-sub">HTTPS required unless <em>Allow plain HTTP</em> is enabled below.</div>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-token" style="font-size:12px">API Bearer Token (<code>SEMAPHORE_TOKEN</code>)</label>
                        <input id="sem-set-token" name="token" type="password" autocomplete="new-password" class="form-control input-sm" placeholder="Leave blank to keep existing token" data-sem-set-token>
                        <div class="sem-set-sub">
                            Current token source: <strong>{{ $tokSource }}</strong> (never echoed back).
                            @if($hasDbTok)
                                <label style="font-weight:normal;margin-left:8px;cursor:pointer"><input type="checkbox" name="clear_token" value="1"> Clear stored token</label>
                            @endif
                        </div>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-project" style="font-size:12px">Project ID(s) (<code>SEMAPHORE_PROJECT_ID</code>)</label>
                        <input id="sem-set-project" name="project_id" type="text" class="form-control input-sm" value="{{ old('project_id', $v['project_id'] ?? '0') }}" placeholder="1 or 1,2,3 or auto" data-sem-set-project>
                        <div class="sem-set-sub">Single ID (<code>1</code>), comma-separated (<code>1,2</code>), or <code>auto</code> for all accessible projects.</div>
                    </div>
                    <div class="form-group" style="margin-bottom:0;display:flex;flex-direction:column;justify-content:flex-end">
                        <label class="sem-set-check">
                            <input type="checkbox" name="allow_http" value="1" @checked((bool) old('allow_http', !empty($v['allow_http']))) data-sem-set-http>
                            Allow plain HTTP (<code>SEMAPHORE_ALLOW_HTTP</code>) — lab/internal only
                        </label>
                        <div style="margin-top:6px">
                            <button type="button" class="btn btn-default btn-xs" data-sem-test-btn><i class="fa fa-plug"></i> Test connection &amp; list projects</button>
                        </div>
                    </div>
                </div>
                <div class="alert alert-info" data-sem-test-out hidden style="margin:10px 0 0;padding:8px 10px;font-size:12px"></div>
            </div>

            <div class="sem-set-section">
                <h4>2. UI, Caching &amp; Timeouts</h4>
                <div class="sem-set-grid">
                    <div>
                        <label class="sem-set-check">
                            <input type="checkbox" name="device_tab" value="1" @checked((bool) old('device_tab', !empty($v['device_tab'])))>
                            Show <strong>Automation</strong> tab on device pages (<code>SEMAPHORE_DEVICE_TAB</code>)
                        </label>
                        <label class="sem-set-check">
                            <input type="checkbox" name="overview_panel" value="1" @checked((bool) old('overview_panel', !empty($v['overview_panel'])))>
                            Show compact status card on device Overview (<code>SEMAPHORE_OVERVIEW_PANEL</code>)
                        </label>
                        <label class="sem-set-check">
                            <input type="checkbox" name="show_direct_link" value="1" @checked((bool) old('show_direct_link', !empty($v['show_direct_link'])))>
                            Show direct links to Semaphore UI tasks (<code>SEMAPHORE_SHOW_LINK</code>)
                        </label>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-timeout" style="font-size:12px">API Timeout seconds (<code>2–30</code>)</label>
                        <input id="sem-set-timeout" name="timeout_seconds" type="number" min="2" max="30" class="form-control input-sm" value="{{ old('timeout_seconds', $v['timeout_seconds'] ?? 10) }}">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-cache" style="font-size:12px">Template cache TTL seconds (<code>0–600</code>)</label>
                        <input id="sem-set-cache" name="template_cache_seconds" type="number" min="0" max="600" class="form-control input-sm" value="{{ old('template_cache_seconds', $v['template_cache_seconds'] ?? 60) }}">
                    </div>
                </div>
            </div>

            <div class="sem-set-section">
                <h4>3. Safety Guardrails &amp; Management Permissions</h4>
                <div class="sem-set-grid">
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-allow" style="font-size:12px">Allowed Template IDs (<code>SEMAPHORE_ALLOWED_TEMPLATES</code>)</label>
                        <input id="sem-set-allow" name="allowed_templates" type="text" class="form-control input-sm" value="{{ old('allowed_templates', $v['allowed_templates'] ?? '') }}" placeholder="Empty = all templates (e.g. 1,4,7)">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-safedry" style="font-size:12px">Reviewed Safe Dry-Run Template IDs (<code>SEMAPHORE_SAFE_DRY_RUN_TEMPLATES</code>)</label>
                        <input id="sem-set-safedry" name="safe_dry_run_templates" type="text" class="form-control input-sm" value="{{ old('safe_dry_run_templates', $v['safe_dry_run_templates'] ?? '') }}" placeholder="Empty = dry-run never bypasses guards">
                        <div class="sem-set-sub">Only templates explicitly listed here may bypass confirmation &amp; maintenance guards under <code>--check</code>.</div>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-confirm" style="font-size:12px">Confirmation Keywords (<code>SEMAPHORE_CONFIRM_KEYWORDS</code>)</label>
                        <input id="sem-set-confirm" name="confirm_keywords" type="text" class="form-control input-sm" value="{{ old('confirm_keywords', $v['confirm_keywords'] ?? 'upgrade,firmware,reboot,reload,reset,wipe,factory') }}">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-maxhosts" style="font-size:12px">Max hosts per group batch (<code>1–200</code>)</label>
                        <input id="sem-set-maxhosts" name="max_group_hosts" type="number" min="1" max="200" class="form-control input-sm" value="{{ old('max_group_hosts', $v['max_group_hosts'] ?? 50) }}">
                    </div>
                    <div>
                        <label class="sem-set-check">
                            <input type="checkbox" name="manage_project" value="1" @checked((bool) old('manage_project', !empty($v['manage_project'])))>
                            Allow Project &amp; Template CRUD inside LibreNMS (<code>SEMAPHORE_MANAGE_PROJECT</code>)
                        </label>
                        <label class="sem-set-check">
                            <input type="checkbox" name="manage_users" value="1" @checked((bool) old('manage_users', !empty($v['manage_users'])))>
                            Allow Global Semaphore Users &amp; API Tokens (<code>SEMAPHORE_MANAGE_USERS</code>)
                        </label>
                        <label class="sem-set-check">
                            <input type="checkbox" name="allow_team_task_control" value="1" @checked((bool) old('allow_team_task_control', !empty($v['allow_team_task_control'])))>
                            Allow team members with <code>update</code> access on all targets to stop/delete each other's tasks &amp; end maintenance (<code>SEMAPHORE_ALLOW_TEAM_TASK_CONTROL</code>)
                        </label>
                        <label class="sem-set-check">
                            <input type="checkbox" name="allow_disruptive_schedules" value="1" @checked((bool) old('allow_disruptive_schedules', !empty($v['allow_disruptive_schedules'])))>
                            Allow unattended Semaphore cron schedules for disruptive/upgrade templates (<code>SEMAPHORE_ALLOW_DISRUPTIVE_SCHEDULES</code>)
                        </label>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-git-refs" style="font-size:12px">Allowed Git Branches / Tags / SHAs (<code>SEMAPHORE_ALLOWED_GIT_REFS</code>)</label>
                        <input id="sem-set-git-refs" type="text" name="allowed_git_refs" class="form-control input-sm" value="{{ old('allowed_git_refs', $v['allowed_git_refs'] ?? '') }}" placeholder="Empty = any (when template allows); e.g. main,release/*,v*,sha">
                        <div class="sem-set-sub">Restrict Git branch/tag overrides to approved patterns. Include <code>sha</code> to allow 7–40 hex commit pinning.</div>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-sched-tz" style="font-size:12px">Semaphore Schedule Timezone (<code>SEMAPHORE_SCHEDULE_TIMEZONE</code>)</label>
                        <input id="sem-set-sched-tz" type="text" name="schedule_timezone" class="form-control input-sm" value="{{ old('schedule_timezone', $v['schedule_timezone'] ?? 'UTC') }}" placeholder="UTC (e.g. Europe/London, America/New_York)">
                        <div class="sem-set-sub">Matches Semaphore's configured cron timezone for next-run previews.</div>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-max-logs" style="font-size:12px">Max Console Output Lines (<code>SEMAPHORE_MAX_LOG_LINES</code>)</label>
                        <input id="sem-set-max-logs" type="number" min="100" max="50000" name="max_log_lines" class="form-control input-sm" value="{{ old('max_log_lines', $v['max_log_lines'] ?? 5000) }}">
                        <div class="sem-set-sub">Caps retained/rendered live console lines (100–50000) for large multi-switch playbooks.</div>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-pf-rules" style="font-size:12px">Per-Template Pre-flight Rules (<code>SEMAPHORE_PREFLIGHT_RULES</code>)</label>
                        <input id="sem-set-pf-rules" type="text" name="preflight_rules" class="form-control input-sm" value="{{ old('preflight_rules', $v['preflight_rules'] ?? '') }}" placeholder="e.g. 2:snmp,ssh,storage,alerts,maintenance,jobs; 1:snmp,jobs">
                        <div class="sem-set-sub">Optional <code>templateId:checks</code> rules (<code>snmp,ssh,storage,alerts,maintenance,jobs</code>). Empty uses smart defaults.</div>
                    </div>
                    <div>
                        <label class="sem-set-check">
                            <input type="checkbox" name="preflight_enforce" value="1" @checked((bool) old('preflight_enforce', !empty($v['preflight_enforce'])))>
                            Hard-block job execution when Pre-flight checks report blockers (<code>SEMAPHORE_PREFLIGHT_ENFORCE</code>)
                        </label>
                        <label class="sem-set-check">
                            <input type="checkbox" name="preflight_ssh" value="1" @checked((bool) old('preflight_ssh', !empty($v['preflight_ssh'])))>
                            Include TCP port 22 SSH reachability probe in Pre-flight checks (<code>SEMAPHORE_PREFLIGHT_SSH</code>)
                        </label>
                    </div>
                </div>
            </div>

            <div class="sem-set-section">
                <h4>4. LibreNMS Scheduled Maintenance Sync &amp; Exclusion</h4>
                <div class="sem-set-grid">
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-automaint" style="font-size:12px">Default Auto-Maintenance Duration (<code>SEMAPHORE_AUTO_MAINTENANCE_MINUTES</code>)</label>
                        @php
                            $curAutoMaint = (int) old('auto_maintenance_minutes', $v['auto_maintenance_minutes'] ?? 0);
                        @endphp
                        <select id="sem-set-automaint" name="auto_maintenance_minutes" class="form-control input-sm">
                            <option value="0" @selected($curAutoMaint === 0)>Off (manual per-run)</option>
                            <option value="15" @selected($curAutoMaint === 15)>15 minutes</option>
                            <option value="30" @selected($curAutoMaint === 30)>30 minutes</option>
                            <option value="60" @selected($curAutoMaint === 60)>60 minutes</option>
                            <option value="120" @selected($curAutoMaint === 120)>2 hours</option>
                        </select>
                        <div class="sem-set-sub">Pre-selects auto-maintenance on Run forms (skips devices already in a LibreNMS maintenance window).</div>
                    </div>
                    <div>
                        <label class="sem-set-check">
                            <input type="checkbox" name="require_maintenance" value="1" @checked((bool) old('require_maintenance', !empty($v['require_maintenance'])))>
                            Require active LibreNMS Maintenance Window (or Auto-Maintenance) for disruptive/upgrade jobs (<code>SEMAPHORE_REQUIRE_MAINTENANCE</code>)
                        </label>
                        <label class="sem-set-check">
                            <input type="checkbox" name="exclude_in_maintenance" value="1" @checked((bool) old('exclude_in_maintenance', !empty($v['exclude_in_maintenance'])))>
                            Exclude switches already in a LibreNMS maintenance window by default during Group/Ad-hoc runs (<code>SEMAPHORE_EXCLUDE_IN_MAINTENANCE</code>)
                        </label>
                    </div>
                </div>
            </div>

            <div class="sem-set-section">
                <h4>5. Ansible Target &amp; Dynamic Inventory</h4>
                <div class="sem-set-grid">
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-target" style="font-size:12px">Ansible Target Field (<code>SEMAPHORE_TARGET_FIELD</code>)</label>
                        <select id="sem-set-target" name="target_field" class="form-control input-sm">
                            <option value="hostname" @selected(old('target_field', $v['target_field'] ?? 'hostname') === 'hostname')>hostname (default)</option>
                            <option value="ip" @selected(old('target_field', $v['target_field'] ?? 'hostname') === 'ip')>ip</option>
                        </select>
                    </div>
                    <div style="display:flex;align-items:center">
                        <label class="sem-set-check">
                            <input type="checkbox" name="inventory_enabled" value="1" @checked((bool) old('inventory_enabled', !empty($v['inventory_enabled'])))>
                            Enable Sanctum dynamic inventory endpoint <code>/plugin/semaphore/inventory</code> (<code>SEMAPHORE_INVENTORY_ENABLED</code>)
                        </label>
                    </div>
                </div>
            </div>

            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save Semaphore Settings</button>
            </div>
        </form>

        @if($hasDb)
            <form method="POST" action="{{ route('semaphore.settings.reset') }}" style="margin-top:10px" onsubmit="return confirm('Clear all saved database settings and revert to .env defaults?');">
                @csrf
                <button type="submit" class="btn btn-default btn-xs">Reset to <code>.env</code> defaults</button>
            </form>
        @endif
    </div>
</div>
<script>
(function () {
    'use strict';
    const root = document.querySelector('[data-sem-settings-root]');
    if (!root) return;
    const testBtn = root.querySelector('[data-sem-test-btn]');
    const testOut = root.querySelector('[data-sem-test-out]');
    const urlIn = root.querySelector('[data-sem-set-url]');
    const tokIn = root.querySelector('[data-sem-set-token]');
    const httpIn = root.querySelector('[data-sem-set-http]');
    const projIn = root.querySelector('[data-sem-set-project]');
    const testUrl = root.dataset.semTestUrl || '';
    const csrf = root.dataset.semCsrf || '';

    if (testBtn && testUrl) {
        testBtn.addEventListener('click', async () => {
            testBtn.disabled = true;
            if (testOut) {
                testOut.hidden = false;
                testOut.className = 'alert alert-info';
                testOut.textContent = 'Testing connection to Semaphore API…';
            }
            try {
                const res = await fetch(testUrl, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({
                        url: urlIn ? urlIn.value : '',
                        token: tokIn ? tokIn.value : '',
                        allow_http: !!(httpIn && httpIn.checked)
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    if (testOut) {
                        testOut.className = 'alert alert-danger';
                        testOut.textContent = data.error || 'Connection test failed.';
                    }
                    return;
                }
                if (testOut) {
                    testOut.className = 'alert alert-success';
                    testOut.textContent = '';
                    const head = document.createElement('div');
                    const verBits = [];
                    if (data.version) verBits.push('Semaphore ' + data.version);
                    if (data.ansible) verBits.push('Ansible ' + data.ansible);
                    head.textContent = 'Connected!' + (verBits.length ? ' (' + verBits.join(' · ') + ')' : '') + ' Found ' + (data.projects ? data.projects.length : 0) + ' project(s):';
                    testOut.appendChild(head);
                    if (Array.isArray(data.projects) && data.projects.length) {
                        const row = document.createElement('div');
                        row.style.marginTop = '6px';
                        row.style.display = 'flex';
                        row.style.flexWrap = 'wrap';
                        row.style.gap = '6px';
                        data.projects.forEach(p => {
                            const b = document.createElement('button');
                            b.type = 'button';
                            b.className = 'btn btn-default btn-xs';
                            b.textContent = '#' + p.id + ' ' + p.name;
                            b.title = 'Click to use Project ID ' + p.id;
                            b.addEventListener('click', () => { if (projIn) projIn.value = String(p.id); });
                            row.appendChild(b);
                        });
                        testOut.appendChild(row);
                    }
                }
            } catch (err) {
                if (testOut) {
                    testOut.className = 'alert alert-danger';
                    testOut.textContent = 'Request error: ' + String(err);
                }
            } finally {
                testBtn.disabled = false;
            }
        });
    }
})();
</script>
