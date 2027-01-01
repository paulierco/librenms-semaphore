@php
    $v = $values ?? [];
    $tokSource = (string) ($tokenSource ?? 'not set');
    $hasDb = !empty($hasDbSettings);
    $hasDbTok = !empty($hasDbToken);
    $isEmbedded = !empty($embedded);
@endphp
<div class="sem-settings-wrap" data-sem-settings-root data-sem-test-url="{{ route('semaphore.settings.test') }}" data-sem-notif-test-url="{{ route('semaphore.settings.notifications.test') }}" data-sem-csrf="{{ csrf_token() }}">
@include('semaphore::hooks.styles')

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
                <span class="sem-dirty-badge" data-sem-dirty-badge hidden>Unsaved changes</span>
                <a href="{{ route('semaphore.global') }}" class="btn btn-default btn-sm"><i class="fa fa-cogs"></i> Open Group Runner</a>
            </div>
        </div>

        @if(session('semaphore_settings_ok'))
            <div class="alert alert-success" style="padding:8px 12px;font-size:12px">{{ session('semaphore_settings_ok') }}</div>
        @endif
        @if(session('semaphore_settings_warn'))
            <div class="alert alert-warning" style="padding:8px 12px;font-size:12px" data-sem-settings-warn>{{ session('semaphore_settings_warn') }}</div>
        @endif
        @if(session('semaphore_settings_err'))
            <div class="alert alert-danger" style="padding:8px 12px;font-size:12px">{{ session('semaphore_settings_err') }}</div>
        @endif

        @php
            $diag = is_array($diagnostics ?? null) ? $diagnostics : [];
            $savedPoliciesCount = is_array($templatePolicies ?? null) ? count($templatePolicies) : 0;
            $waitApprCount = (int) ($waitingApprovalsCount ?? 0);
            $userPickerList = is_array($availableUsers ?? null) ? $availableUsers : [];
        @endphp
        <div class="sem-settings-layout">
            <nav class="sem-settings-nav" role="tablist" aria-label="Settings sections" data-sem-settings-nav>
                <button type="button" role="tab" aria-selected="true" class="sem-settings-nav-btn is-active" data-sem-settings-nav-btn="connection">
                    <span>Connection</span>
                    <span class="sem-badge {{ !empty($diag['configured']) ? 'sem-badge-ok' : 'sem-badge-muted' }}">{{ !empty($diag['configured']) ? 'On' : 'Off' }}</span>
                </button>
                <button type="button" role="tab" aria-selected="false" class="sem-settings-nav-btn" data-sem-settings-nav-btn="safety">
                    <span>Safety &amp; UI</span>
                    @if(!empty($v['read_only_mode']))<span class="sem-badge sem-badge-warn">RO</span>@endif
                </button>
                <button type="button" role="tab" aria-selected="false" class="sem-settings-nav-btn" data-sem-settings-nav-btn="maintenance">
                    <span>Maintenance &amp; inventory</span>
                </button>
                <button type="button" role="tab" aria-selected="false" class="sem-settings-nav-btn" data-sem-settings-nav-btn="policies">
                    <span>Template policies</span>
                    <span class="sem-badge sem-badge-muted">{{ $savedPoliciesCount }}</span>
                </button>
                <button type="button" role="tab" aria-selected="false" class="sem-settings-nav-btn" data-sem-settings-nav-btn="rbac">
                    <span>Roles &amp; access</span>
                    @if($waitApprCount > 0)<span class="sem-badge sem-badge-warn">{{ $waitApprCount }}</span>@endif
                </button>
                <button type="button" role="tab" aria-selected="false" class="sem-settings-nav-btn" data-sem-settings-nav-btn="notifications">
                    <span>Notifications</span>
                    @if(!empty($diag['notifications_webhook_configured']) || !empty($diag['notifications_email_configured']))<span class="sem-badge sem-badge-ok">On</span>@endif
                </button>
                <button type="button" role="tab" aria-selected="false" class="sem-settings-nav-btn" data-sem-settings-nav-btn="diagnostics">
                    <span>Diagnostics</span>
                    @if(!empty($diag['tick_stale']))<span class="sem-badge sem-badge-warn">!</span>@endif
                </button>
            </nav>
            <div class="sem-settings-body">

        <form method="POST" action="{{ route('semaphore.settings.update') }}" data-sem-settings-main-form>
            @csrf

            <div class="sem-set-section" data-sem-settings-section="connection">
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
                    <div class="sem-set-checks-grid" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;padding-top:2px">
                        <label class="sem-set-check" style="margin:0">
                            <input type="checkbox" name="allow_http" value="1" @checked((bool) old('allow_http', !empty($v['allow_http']))) data-sem-set-http>
                            Allow plain HTTP (<code>SEMAPHORE_ALLOW_HTTP</code>) — internal only
                        </label>
                        <button type="button" class="btn btn-default btn-xs" data-sem-test-btn><i class="fa fa-plug"></i> Test connection &amp; list projects</button>
                    </div>
                </div>
                <div class="alert alert-info" data-sem-test-out hidden style="margin:10px 0 0;padding:8px 10px;font-size:12px"></div>
                <div style="margin-top:10px"><button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save settings</button></div>
            </div>

            <div class="sem-set-section" data-sem-settings-section="safety" hidden>
                <h4>2. UI, Caching &amp; Timeouts</h4>
                <div class="sem-set-grid">
                    <div class="sem-set-checks-grid">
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

            <div class="sem-set-section" data-sem-settings-section="safety" hidden>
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
                    <div class="sem-set-checks-grid">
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
                    <div class="sem-set-checks-grid">
                        <label class="sem-set-check">
                            <input type="checkbox" name="preflight_enforce" value="1" @checked((bool) old('preflight_enforce', !empty($v['preflight_enforce'])))>
                            Hard-block job execution when Pre-flight checks report blockers (<code>SEMAPHORE_PREFLIGHT_ENFORCE</code>)
                        </label>
                        <label class="sem-set-check">
                            <input type="checkbox" name="preflight_ssh" value="1" @checked((bool) old('preflight_ssh', !empty($v['preflight_ssh'])))>
                            Include TCP port 22 SSH reachability probe in Pre-flight checks (<code>SEMAPHORE_PREFLIGHT_SSH</code>)
                        </label>
                        <label class="sem-set-check">
                            <input type="checkbox" name="rbac_enabled" value="1" @checked((bool) old('rbac_enabled', !empty($v['rbac_enabled'])))>
                            Enable Granular Automation RBAC roles (<code>SEMAPHORE_RBAC_ENABLED</code>)
                        </label>
                        <label class="sem-set-check">
                            <input type="checkbox" name="read_only_mode" value="1" @checked((bool) old('read_only_mode', !empty($v['read_only_mode'])))>
                            Emergency Read-Only Mode — block all task triggers &amp; mutations (<code>SEMAPHORE_READ_ONLY_MODE</code>)
                        </label>
                        <label class="sem-set-check">
                            <input type="checkbox" name="redact_logs" value="1" @checked((bool) old('redact_logs', !array_key_exists('redact_logs', $v) || !empty($v['redact_logs'])))>
                            Redact sensitive passwords/tokens/private keys in console logs (<code>SEMAPHORE_REDACT_LOGS</code>)
                        </label>
                        <label class="sem-set-check">
                            <input type="checkbox" name="servicenow_require_ticket" value="1" @checked((bool) old('servicenow_require_ticket', !empty($v['servicenow_require_ticket'])))>
                            Require Change Ticket number (e.g. <code>CHG0012345</code>) on high/critical runs (<code>SEMAPHORE_SERVICENOW_REQUIRE_TICKET</code>)
                        </label>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-ca" style="font-size:12px">Internal CA Certificate Bundle (<code>SEMAPHORE_CA_BUNDLE</code>)</label>
                        <input id="sem-set-ca" type="text" name="ca_bundle" class="form-control input-sm" value="{{ old('ca_bundle', $v['ca_bundle'] ?? '') }}" placeholder="Optional PEM path (e.g. /etc/ssl/certs/corp-ca.pem)">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-snow-url" style="font-size:12px">ServiceNow Base URL (<code>SEMAPHORE_SERVICENOW_URL</code>)</label>
                        <input id="sem-set-snow-url" type="url" name="servicenow_url" class="form-control input-sm" value="{{ old('servicenow_url', $v['servicenow_url'] ?? '') }}" placeholder="https://company.service-now.com">
                    </div>
                </div>
            </div>

            <div class="sem-set-section" data-sem-settings-section="maintenance" hidden>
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

            <div class="sem-set-section" data-sem-settings-section="maintenance" hidden>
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
                <div style="margin-top:10px"><button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save settings</button></div>
            </div>

            <div class="sem-set-section" data-sem-settings-section="notifications" hidden>
                <h4>Notifications</h4>
                <div class="sem-set-sub" style="margin-bottom:10px">
                    Events are queued into <code>semaphore_notifications</code> and delivered asynchronously by <code>semaphore:rollout-tick</code> (never inside a web request or blocking a run). Timeout: 5s, 3 retries with backoff.
                </div>
                @php
                    $notifEvents = is_array($v['notifications_events'] ?? null) ? $v['notifications_events'] : [];
                    $notifFormat = (string) old('notifications_format', $v['notifications_format'] ?? 'generic');
                    $notifUrlSource = (string) ($notificationsWebhookUrlSource ?? 'not set');
                    $notifUrlMasked = (string) ($notificationsWebhookUrlMasked ?? '');
                    $hasDbNotifUrl = !empty($hasDbNotificationsWebhookUrl);
                    $notifSecretSource = (string) ($notificationsSecretSource ?? 'not set');
                    $hasDbNotifSec = !empty($hasDbNotificationsSecret);
                    $allNotifEvents = \LibreNMS\Plugins\Semaphore\Services\NotificationService::EVENTS;
                    $allNotifFormats = \LibreNMS\Plugins\Semaphore\Services\NotificationService::FORMATS;
                @endphp
                <div class="sem-set-grid">
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-notif-url" style="font-size:12px">Webhook URL (<code>SEMAPHORE_NOTIFICATIONS_WEBHOOK_URL</code>)</label>
                        <input id="sem-set-notif-url" name="notifications_webhook_url" type="password" autocomplete="new-password" class="form-control input-sm" placeholder="Leave blank to keep existing webhook URL">
                        <div class="sem-set-sub">
                            Status: <strong>{{ $notifUrlSource !== 'not set' ? 'configured' : 'not set' }}</strong>@if($notifUrlSource !== 'not set') ({{ $notifUrlSource }}@if($notifUrlMasked !== '') · <code>{{ $notifUrlMasked }}</code>@endif)@endif — HTTPS required unless <em>Allow plain HTTP</em> is enabled.
                            @if($hasDbNotifUrl)
                                <label style="margin-left:8px;font-weight:400"><input type="checkbox" name="clear_notifications_webhook_url" value="1"> Clear saved URL</label>
                            @endif
                        </div>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-notif-secret" style="font-size:12px">HMAC Signing Secret (<code>SEMAPHORE_NOTIFICATIONS_WEBHOOK_SECRET</code>)</label>
                        <input id="sem-set-notif-secret" name="notifications_webhook_secret" type="password" autocomplete="new-password" class="form-control input-sm" placeholder="Leave blank to keep existing secret">
                        <div class="sem-set-sub">
                            Status: <strong>{{ $notifSecretSource }}</strong> (sent as <code>X-Semaphore-Signature: sha256=…</code>, never echoed back).
                            @if($hasDbNotifSec)
                                <label style="margin-left:8px;font-weight:400"><input type="checkbox" name="clear_notifications_secret" value="1"> Clear saved secret</label>
                            @endif
                        </div>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-notif-format" style="font-size:12px">Payload Format Preset (<code>SEMAPHORE_NOTIFICATIONS_FORMAT</code>)</label>
                        <select id="sem-set-notif-format" name="notifications_format" class="form-control input-sm">
                            @foreach($allNotifFormats as $fmtKey => $fmtLabel)
                                <option value="{{ $fmtKey }}" @selected($notifFormat === $fmtKey)>{{ $fmtLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label for="sem-set-notif-emails" style="font-size:12px">Email Recipients (<code>SEMAPHORE_NOTIFICATIONS_EMAIL_RECIPIENTS</code>)</label>
                        <input id="sem-set-notif-emails" name="notifications_email_recipients" type="text" class="form-control input-sm" value="{{ old('notifications_email_recipients', $v['notifications_email_recipients'] ?? '') }}" placeholder="netops@example.net, oncall@example.net">
                        <div class="sem-set-sub">Comma-separated; sent using LibreNMS mail settings.</div>
                    </div>
                </div>
                <div style="margin-top:12px">
                    <div style="font-size:12px;font-weight:600;margin-bottom:4px">Enabled Events (<code>SEMAPHORE_NOTIFICATIONS_EVENTS</code>)</div>
                    <div class="sem-set-grid">
                        @foreach($allNotifEvents as $evKey => $evLabel)
                            <label class="sem-set-check">
                                <input type="checkbox" name="notifications_events[]" value="{{ $evKey }}" @checked(in_array($evKey, $notifEvents, true))>
                                {{ $evLabel }} (<code>{{ $evKey }}</code>)
                            </label>
                        @endforeach
                    </div>
                </div>
                <div style="margin-top:12px;display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save settings</button>
                    <button type="button" class="btn btn-default btn-sm" data-sem-notif-test-btn><i class="fa fa-paper-plane"></i> Send test notification</button>
                    <span class="sem-set-sub" data-sem-notif-test-out hidden></span>
                </div>
                <div class="sem-set-sub" style="margin-top:6px">Note: <em>Send test notification</em> is blocked while Read-Only Mode is active.</div>
            </div>

            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px" data-sem-settings-section="safety" hidden>
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save Semaphore Settings</button>
            </div>
        </form>

        @if($hasDb)
            <form method="POST" action="{{ route('semaphore.settings.reset') }}" style="margin-top:10px" onsubmit="return confirm('Clear all saved database settings and revert to .env defaults?');">
                @csrf
                <button type="submit" class="btn btn-default btn-xs">Reset to <code>.env</code> defaults</button>
            </form>
        @endif

        @php
            $savedPolicies = is_array($templatePolicies ?? null) ? $templatePolicies : [];
            $policyMeta = is_array($templatePolicyMeta ?? null) ? $templatePolicyMeta : [];
            $policyTemplates = is_array($availableTemplates ?? null) ? $availableTemplates : [];
        @endphp
        <div class="sem-set-section" data-sem-settings-section="policies" hidden style="margin-top:18px;padding-top:16px">
            <h4>6. Explicit Template Risk &amp; OS/Model Compatibility Policies</h4>
            <div class="sem-set-sub" style="margin-bottom:8px">
                Classify templates explicitly (<code>read_only</code>, <code>low</code>, <code>medium</code>, <code>high</code>, <code>critical</code>) and restrict execution to approved LibreNMS <code>os</code> and hardware <code>model</code> patterns so an AOS8 playbook can never accidentally run on an AOS6 switch.
                <strong>Applies to every path that starts this template: runs, retries, rollouts and schedules.</strong>
            </div>
            @if(count($savedPolicies) > 0)
                <div style="margin-bottom:8px">
                    <input type="search" class="form-control input-sm" data-sem-policy-search placeholder="Filter policies by template name, ID, risk, OS, or model…" style="max-width:340px" aria-label="Filter template policies">
                </div>
                <div class="table-responsive sem-table-wrap" style="margin-bottom:10px">
                    <table class="table table-condensed table-striped" style="font-size:12px;margin-bottom:0">
                        <thead>
                            <tr>
                                <th>Template</th>
                                <th>Risk</th>
                                <th>Supported OS</th>
                                <th>Supported Models</th>
                                <th>Requirements</th>
                                <th>Max Parallel</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($savedPolicies as $pol)
                                @php
                                    $polProjectId = (int) ($pol['project_id'] ?? 0);
                                    $polTemplateId = (int) ($pol['template_id'] ?? 0);
                                    $polMeta = $policyMeta[$polProjectId][$polTemplateId] ?? null;
                                    $polSearchText = strtolower($polTemplateId.' '.($polMeta['name'] ?? '').' '.($pol['risk_level'] ?? '').' '.implode(' ', $pol['supported_os'] ?? []).' '.implode(' ', $pol['supported_models'] ?? []));
                                @endphp
                                <tr data-sem-policy-row data-sem-policy-search-text="{{ $polSearchText }}">
                                    <td>
                                        <code>#{{ $polTemplateId }}</code>@if($polProjectId > 0) <small class="text-muted">(proj #{{ $polProjectId }})</small>@endif
                                        @if(is_array($polMeta))
                                            <div style="margin-top:2px"><strong>{{ ($polMeta['name'] ?? '') !== '' ? $polMeta['name'] : 'Unnamed template' }}</strong></div>
                                            @if(($polMeta['playbook'] ?? '') !== '')<div><code>{{ $polMeta['playbook'] }}</code></div>@endif
                                        @elseif($polProjectId > 0)
                                            <div class="text-muted" style="font-size:11px"><em>Template metadata unavailable</em></div>
                                        @endif
                                    </td>
                                    <td><strong>{{ $pol['risk_level'] }}</strong></td>
                                    <td>{{ !empty($pol['supported_os']) ? implode(', ', $pol['supported_os']) : 'Any' }}</td>
                                    <td>{{ !empty($pol['supported_models']) ? implode(', ', $pol['supported_models']) : 'Any' }}</td>
                                    <td>
                                        @php
                                            $reqBits = [];
                                            if (!empty($pol['require_maintenance'])) $reqBits[] = 'maintenance';
                                            if (!empty($pol['require_backup'])) $reqBits[] = 'backup';
                                            if (!empty($pol['require_approval'])) $reqBits[] = 'approval';
                                        @endphp
                                        {{ $reqBits !== [] ? implode(', ', $reqBits) : 'Default' }}
                                    </td>
                                    <td>{{ $pol['max_parallel_hosts'] ?? 'Default' }}</td>
                                    <td class="text-right">
                                        <div style="display:flex;gap:4px;justify-content:flex-end">
                                            <button type="button" class="btn btn-default btn-xs"
                                                data-sem-pol-edit
                                                data-project-id="{{ (int) ($pol['project_id'] ?? 0) }}"
                                                data-template-id="{{ (int) $pol['template_id'] }}"
                                                data-risk-level="{{ $pol['risk_level'] }}"
                                                data-supported-os="{{ !empty($pol['supported_os']) ? implode(',', $pol['supported_os']) : '' }}"
                                                data-supported-models="{{ !empty($pol['supported_models']) ? implode(',', $pol['supported_models']) : '' }}"
                                                data-max-parallel="{{ $pol['max_parallel_hosts'] ?? '' }}"
                                                data-req-maintenance="{{ !empty($pol['require_maintenance']) ? '1' : '0' }}"
                                                data-req-backup="{{ !empty($pol['require_backup']) ? '1' : '0' }}"
                                                data-req-approval="{{ !empty($pol['require_approval']) ? '1' : '0' }}">Edit</button>
                                            <form method="POST" action="{{ route('semaphore.policies.destroy', ['template' => $pol['template_id']]) }}" style="display:inline">
                                                @csrf
                                                @method('DELETE')
                                                <input type="hidden" name="project_id" value="{{ $pol['project_id'] ?? 0 }}">
                                                <button type="submit" class="btn btn-danger btn-xs">Remove</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <form method="POST" action="{{ route('semaphore.policies.store') }}" data-sem-pol-form>
                @csrf
                <input type="hidden" name="project_id" value="0" data-sem-pol-project-id>
                <div class="sem-set-grid">
                    <div class="form-group" style="margin-bottom:0">
                        @if(count($policyTemplates) > 0)
                            <label style="font-size:12px">Semaphore template</label>
                            <select class="form-control input-sm" data-sem-pol-template-select aria-label="Semaphore template">
                                <option value="" data-project-id="0" data-template-id="">— Select a template —</option>
                                @foreach($policyTemplates as $ptpl)
                                    <option value="{{ $ptpl['project_id'] }}:{{ $ptpl['id'] }}"
                                            data-project-id="{{ $ptpl['project_id'] }}"
                                            data-template-id="{{ $ptpl['id'] }}">
                                        Project #{{ $ptpl['project_id'] }} · #{{ $ptpl['id'] }} — {{ $ptpl['name'] }}@if($ptpl['playbook'] !== '') ({{ $ptpl['playbook'] }})@endif
                                    </option>
                                @endforeach
                            </select>
                            <input type="hidden" name="template_id" value="" data-sem-pol-template-id>
                            <div class="sem-set-sub">Loaded from Semaphore API. Selecting a template fills its project and ID automatically.</div>
                        @else
                            <label style="font-size:12px">Template ID</label>
                            <input type="number" min="1" name="template_id" class="form-control input-sm" placeholder="e.g. 42">
                            <div class="sem-set-sub">Semaphore template list unavailable; enter the numeric template ID manually.</div>
                        @endif
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="font-size:12px">Risk Level</label>
                        <select name="risk_level" class="form-control input-sm">
                            <option value="read_only">Read-only (Immediate)</option>
                            <option value="low" selected>Low (Audit)</option>
                            <option value="medium">Medium (Confirmation)</option>
                            <option value="high">High (Maintenance &amp; approval)</option>
                            <option value="critical">Critical (Multiple approvals)</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="font-size:12px">Supported OS (comma-separated)</label>
                        <input type="text" name="supported_os" class="form-control input-sm" placeholder="e.g. aos7,aos8">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="font-size:12px">Supported Models (comma-separated)</label>
                        <input type="text" name="supported_models" class="form-control input-sm" placeholder="e.g. OS6860,OS6860N,OS6900">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="font-size:12px">Max Parallel Hosts</label>
                        <input type="number" min="1" max="500" name="max_parallel_hosts" class="form-control input-sm" placeholder="Optional (e.g. 5)">
                    </div>
                    <div>
                        <label class="sem-set-check"><input type="checkbox" name="require_maintenance" value="1"> Require maintenance window</label>
                        <label class="sem-set-check"><input type="checkbox" name="require_backup" value="1"> Require configuration backup</label>
                        <label class="sem-set-check"><input type="checkbox" name="require_approval" value="1"> Require change approval</label>
                    </div>
                </div>
                <div class="form-group" style="margin-top:8px;margin-bottom:8px">
                    <label style="font-size:12px">Or paste YAML / JSON policy spec (overrides fields above when non-empty)</label>
                    <textarea name="policy_spec" rows="3" class="form-control input-sm" style="font-family:monospace;font-size:11px" placeholder="template_id: 42&#10;risk: high&#10;supported_os:&#10;  - aos7&#10;  - aos8"></textarea>
                </div>
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                    <button type="submit" class="btn btn-default btn-sm" data-sem-pol-submit><i class="fa fa-shield"></i> Save Template Policy</button>
                    <button type="button" class="btn btn-link btn-xs" data-sem-pol-cancel hidden>Cancel edit</button>
                </div>
            </form>
        </div>

        @php
            $savedRoles = is_array($rbacRoles ?? null) ? $rbacRoles : [];
        @endphp
        <div class="sem-set-section" data-sem-settings-section="rbac" hidden style="margin-top:18px;padding-top:16px">
            <h4>7. Granular Automation RBAC Role Assignments</h4>
            <div class="sem-set-sub" style="margin-bottom:10px">
                Assign automation-specific roles (<code>noc</code>, <code>engineer</code>, <code>senior</code>, <code>admin</code>) with optional project, OS, site, and max-risk scopes.
            </div>
            @if(count($savedRoles) > 0)
                <div class="table-responsive" style="margin-bottom:10px">
                    <table class="table table-condensed table-striped" style="font-size:12px;margin-bottom:0">
                        <thead>
                            <tr><th>User ID</th><th>Username</th><th>Role</th><th>Scope</th><th></th></tr>
                        </thead>
                        <tbody>
                            @foreach($savedRoles as $rr)
                                <tr>
                                    <td><code>#{{ $rr['user_id'] }}</code></td>
                                    <td><strong>{{ $rr['username'] }}</strong></td>
                                    <td><code>{{ $rr['role'] }}</code></td>
                                    <td>
                                        @php
                                            $sc = is_array($rr['scope'] ?? null) ? $rr['scope'] : [];
                                            $scBits = [];
                                            if (!empty($sc['allowed_projects'])) $scBits[] = 'proj: '.implode(',', $sc['allowed_projects']);
                                            if (!empty($sc['allowed_os'])) $scBits[] = 'os: '.implode(',', $sc['allowed_os']);
                                            if (!empty($sc['allowed_locations'])) $scBits[] = 'sites: '.implode(',', $sc['allowed_locations']);
                                            if (!empty($sc['max_risk'])) $scBits[] = 'max-risk: '.$sc['max_risk'];
                                        @endphp
                                        {{ $scBits !== [] ? implode(' · ', $scBits) : 'Unrestricted' }}
                                    </td>
                                    <td class="text-right">
                                        <form method="POST" action="{{ route('semaphore.rbac.roles.destroy', ['user' => $rr['user_id']]) }}" style="display:inline">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-danger btn-xs">Remove</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <form method="POST" action="{{ route('semaphore.rbac.roles.store') }}">
                @csrf
                <div class="sem-set-grid">
                    @if(count($userPickerList) > 0)
                        <div class="form-group" style="margin-bottom:0;grid-column:1 / -1">
                            <label for="sem-rbac-user-picker" style="font-size:12px">Pick LibreNMS User (auto-fills ID &amp; Username)</label>
                            <select id="sem-rbac-user-picker" class="form-control input-sm" onchange="const opt=this.selectedOptions[0];if(opt&&opt.value){this.form.user_id.value=opt.value;this.form.username.value=opt.dataset.username||'';}">
                                <option value="">— Select user —</option>
                                @foreach($userPickerList as $u)
                                    <option value="{{ $u['user_id'] }}" data-username="{{ $u['username'] }}">{{ $u['username'] }}@if($u['realname'] !== '') ({{ $u['realname'] }})@endif — #{{ $u['user_id'] }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <div class="form-group" style="margin-bottom:0">
                        <label style="font-size:12px">LibreNMS User ID</label>
                        <input type="number" min="1" name="user_id" class="form-control input-sm" placeholder="e.g. 5" required>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="font-size:12px">Username</label>
                        <input type="text" name="username" class="form-control input-sm" placeholder="e.g. jdoe" required>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="font-size:12px">Automation Role</label>
                        <select name="role" class="form-control input-sm">
                            <option value="noc">NOC (view + diagnostics)</option>
                            <option value="engineer" selected>Engineer (+ config, approval for firmware)</option>
                            <option value="senior">Senior (+ firmware, templates, approve changes)</option>
                            <option value="admin">Admin (full control)</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="font-size:12px">Allowed OS (optional CSV)</label>
                        <input type="text" name="allowed_os" class="form-control input-sm" placeholder="e.g. aos7,aos8">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="font-size:12px">Allowed Sites (optional CSV)</label>
                        <input type="text" name="allowed_locations" class="form-control input-sm" placeholder="e.g. Plant-A,Plant-B">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label style="font-size:12px">Max Risk Level (optional)</label>
                        <select name="max_risk" class="form-control input-sm">
                            <option value="">Role default</option>
                            <option value="read_only">Read-only</option>
                            <option value="low">Low</option>
                            <option value="medium">Medium</option>
                            <option value="high">High</option>
                            <option value="critical">Critical</option>
                        </select>
                    </div>
                </div>
                <button type="submit" class="btn btn-default btn-sm" style="margin-top:8px"><i class="fa fa-user-plus"></i> Save Role Assignment</button>
            </form>
        </div>

        <div class="sem-set-section" data-sem-settings-section="diagnostics" hidden>
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
                <h4 style="margin:0">Diagnostics</h4>
                <button type="button" class="btn btn-default btn-xs" data-sem-copy-diag>Copy diagnostics</button>
            </div>
            @php
                $lockStatus = (string) ($diag['lock_health']['status'] ?? 'unknown');
                $lockBackend = (string) ($diag['lock_health']['backend'] ?? 'unknown');
                $tickLabel = !empty($diag['last_rollout_tick_at'])
                    ? $diag['last_rollout_tick_at'].' ('.((int) ($diag['tick_age_minutes'] ?? 0)).'m ago)'
                    : 'Not recorded yet';
                $diagText = implode("\n", [
                    'Plugin: librenms-semaphore',
                    'PHP: '.($diag['php_version'] ?? PHP_VERSION),
                    'Configured: '.(!empty($diag['configured']) ? 'yes' : 'no'),
                    'Semaphore URL scheme: '.($diag['url_scheme'] ?: 'unset').(!empty($diag['allow_http']) ? ' (allow_http=true)' : ''),
                    'Read-only mode: '.(!empty($diag['read_only_mode']) ? 'true' : 'false'),
                    'Auto validation: '.(!empty($diag['auto_validation']) ? 'true' : 'false'),
                    'Lock backend: '.$lockBackend.' ('.$lockStatus.')',
                    'Active device locks: '.((int) ($diag['active_locks'] ?? 0)),
                    'Last rollout-tick: '.$tickLabel,
                    'Reports service configured: '.(!empty($diag['reports_configured']) ? 'yes' : 'no'),
                    'ServiceNow configured: '.(!empty($diag['servicenow_configured']) ? 'yes' : 'no'),
                    'Notifications webhook host: '.(!empty($diag['notifications_webhook_host']) ? (string) $diag['notifications_webhook_host'] : (!empty($diag['notifications_webhook_configured']) ? 'configured' : 'not set')),
                    'Notifications HMAC secret: '.(!empty($diag['notifications_secret_configured']) ? 'configured' : 'not set'),
                    'Notifications email: '.(!empty($diag['notifications_email_configured']) ? 'configured' : 'not set'),
                ]);
            @endphp
            <div class="sem-diag-grid">
                <div class="sem-diag-tile">
                    <div class="sem-diag-tile-label">Lock backend</div>
                    <div class="sem-diag-tile-val">{{ $lockBackend }} · {{ $lockStatus }}</div>
                </div>
                <div class="sem-diag-tile">
                    <div class="sem-diag-tile-label">Active locks</div>
                    <div class="sem-diag-tile-val">{{ (int) ($diag['active_locks'] ?? 0) }}</div>
                </div>
                <div class="sem-diag-tile">
                    <div class="sem-diag-tile-label">Last scheduler tick</div>
                    <div class="sem-diag-tile-val">@if(!empty($diag['tick_stale']))<span class="sem-badge sem-badge-warn">Warn</span> @endif{{ $tickLabel }}</div>
                </div>
                <div class="sem-diag-tile">
                    <div class="sem-diag-tile-label">Reports service</div>
                    <div class="sem-diag-tile-val">{{ !empty($diag['reports_configured']) ? 'Configured' : 'Off' }}</div>
                </div>
                <div class="sem-diag-tile">
                    <div class="sem-diag-tile-label">Notifications webhook</div>
                    <div class="sem-diag-tile-val">{{ !empty($diag['notifications_webhook_host']) ? (string) $diag['notifications_webhook_host'] : (!empty($diag['notifications_webhook_configured']) ? 'configured' : 'not set') }}</div>
                </div>
                <div class="sem-diag-tile">
                    <div class="sem-diag-tile-label">Notifications HMAC</div>
                    <div class="sem-diag-tile-val">{{ !empty($diag['notifications_secret_configured']) ? 'configured' : 'not set' }}</div>
                </div>
            </div>
            <pre class="sem-diag-pre" data-sem-diag-text>{{ $diagText }}</pre>
            @php
                $notifDeliveries = is_array($notificationDeliveries ?? null) ? $notificationDeliveries : [];
            @endphp
            <div style="margin-top:12px">
                <h5 style="margin:0 0 6px;font-size:12.5px;font-weight:650">Last 20 notification deliveries</h5>
                @if($notifDeliveries === [])
                    <div class="sem-set-sub">No notification deliveries recorded yet.</div>
                @else
                    <div class="sem-table-wrap">
                        <table class="sem-table" style="font-size:11.5px">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Event</th>
                                    <th>Channel</th>
                                    <th>Status</th>
                                    <th>Attempts</th>
                                    <th>HTTP</th>
                                    <th>Error</th>
                                    <th>Sent / Created</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($notifDeliveries as $nd)
                                    <tr>
                                        <td><code>#{{ (int) ($nd['id'] ?? 0) }}</code></td>
                                        <td><code>{{ (string) ($nd['event'] ?? '') }}</code></td>
                                        <td>{{ (string) ($nd['channel'] ?? '') }}</td>
                                        <td><span class="sem-badge {{ ($nd['status'] ?? '') === 'sent' ? 'sem-badge-ok' : (($nd['status'] ?? '') === 'failed' ? 'sem-badge-err' : 'sem-badge-warn') }}">{{ (string) ($nd['status'] ?? '') }}</span></td>
                                        <td>{{ (int) ($nd['attempts'] ?? 0) }}/{{ (int) ($nd['max_attempts'] ?? 4) }}</td>
                                        <td>{{ $nd['http_status'] !== null ? (int) $nd['http_status'] : '—' }}</td>
                                        <td>{{ ($nd['last_error'] ?? '') !== '' ? (string) $nd['last_error'] : '—' }}</td>
                                        <td class="text-nowrap">{{ ($nd['sent_at'] ?? '') !== '' ? (string) $nd['sent_at'] : (string) ($nd['created_at'] ?? '') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>

            </div>
        </div>
    </div>
</div>
<script src="{{ route('semaphore.asset', ['file' => 'ui-a11y.js']) }}"></script>
<script src="{{ route('semaphore.asset', ['file' => 'settings-nav.js']) }}"></script>
<script>
(function () {
    'use strict';
    const r = document.querySelector('[data-sem-settings-root]');
    if (!r) return;
    if (window.SemaphoreModules && window.SemaphoreModules.uiA11y) {
        window.SemaphoreModules.uiA11y.initTablists(r);
    }
    if (window.SemaphoreModules && window.SemaphoreModules.settingsNav) {
        window.SemaphoreModules.settingsNav.initSettingsNav(r);
    }
})();
</script>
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

    // Inline Edit / Cancel support for saved Template Policies (Section 6).
    const polForm = root.querySelector('[data-sem-pol-form]');
    const polSubmit = root.querySelector('[data-sem-pol-submit]');
    const polCancel = root.querySelector('[data-sem-pol-cancel]');
    const polTplSel = polForm ? polForm.querySelector('[data-sem-pol-template-select]') : null;
    const syncPolicyTemplateSelection = () => {
        if (!polForm || !polTplSel) return;
        const opt = polTplSel.options[polTplSel.selectedIndex] || null;
        const projEl = polForm.querySelector('[data-sem-pol-project-id]');
        const tplEl = polForm.querySelector('[name="template_id"]');
        if (projEl) projEl.value = (opt && opt.dataset.projectId) ? opt.dataset.projectId : '0';
        if (tplEl) tplEl.value = (opt && opt.dataset.templateId) ? opt.dataset.templateId : '';
    };
    if (polTplSel) {
        polTplSel.addEventListener('change', syncPolicyTemplateSelection);
    }
    const resetPolicyForm = () => {
        if (!polForm) return;
        polForm.reset();
        const projEl = polForm.querySelector('[data-sem-pol-project-id]');
        if (projEl) projEl.value = '0';
        const tplEl = polForm.querySelector('[name="template_id"]');
        if (tplEl) tplEl.readOnly = false;
        if (polTplSel) {
            polTplSel.disabled = false;
            polTplSel.selectedIndex = 0;
        }
        if (polSubmit) polSubmit.textContent = 'Save Template Policy';
        if (polCancel) polCancel.hidden = true;
    };
    root.addEventListener('click', (e) => {
        const editBtn = e.target && e.target.closest ? e.target.closest('[data-sem-pol-edit]') : null;
        if (!editBtn || !polForm) return;
        const setVal = (sel, val) => { const el = polForm.querySelector(sel); if (el) el.value = val; };
        const setChk = (sel, checked) => { const el = polForm.querySelector(sel); if (el) el.checked = checked; };
        const editProjectId = editBtn.dataset.projectId || '0';
        const editTemplateId = editBtn.dataset.templateId || '';
        setVal('[data-sem-pol-project-id]', editProjectId);
        setVal('[name="template_id"]', editTemplateId);
        if (polTplSel) {
            const targetValue = editProjectId + ':' + editTemplateId;
            const hasOption = Array.from(polTplSel.options).some(opt => opt.value === targetValue);
            if (!hasOption) {
                const missing = document.createElement('option');
                missing.value = targetValue;
                missing.dataset.projectId = editProjectId;
                missing.dataset.templateId = editTemplateId;
                missing.textContent = 'Project #' + editProjectId + ' · #' + editTemplateId + ' — (template metadata unavailable)';
                polTplSel.appendChild(missing);
            }
            polTplSel.value = targetValue;
            polTplSel.disabled = true;
        }
        const tplEl = polForm.querySelector('[name="template_id"]');
        if (tplEl) tplEl.readOnly = true;
        setVal('[name="risk_level"]', editBtn.dataset.riskLevel || 'low');
        setVal('[name="supported_os"]', editBtn.dataset.supportedOs || '');
        setVal('[name="supported_models"]', editBtn.dataset.supportedModels || '');
        setVal('[name="max_parallel_hosts"]', editBtn.dataset.maxParallel || '');
        setVal('[name="policy_spec"]', '');
        setChk('[name="require_maintenance"]', editBtn.dataset.reqMaintenance === '1');
        setChk('[name="require_backup"]', editBtn.dataset.reqBackup === '1');
        setChk('[name="require_approval"]', editBtn.dataset.reqApproval === '1');
        if (polSubmit) polSubmit.textContent = 'Update Template Policy #' + (editBtn.dataset.templateId || '');
        if (polCancel) polCancel.hidden = false;
        if (typeof polForm.scrollIntoView === 'function') {
            polForm.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    });
    if (polCancel) {
        polCancel.addEventListener('click', resetPolicyForm);
    }

    const notifTestBtn = root.querySelector('[data-sem-notif-test-btn]');
    const notifTestOut = root.querySelector('[data-sem-notif-test-out]');
    const notifTestUrl = root.dataset.semNotifTestUrl || '';
    if (notifTestBtn && notifTestUrl) {
        notifTestBtn.addEventListener('click', async () => {
            notifTestBtn.disabled = true;
            if (notifTestOut) {
                notifTestOut.hidden = false;
                notifTestOut.textContent = 'Queuing test notification…';
            }
            try {
                const res = await fetch(notifTestUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                });
                const data = await res.json().catch(() => ({}));
                if (notifTestOut) {
                    notifTestOut.textContent = res.ok
                        ? (data.message || 'Test notification queued.')
                        : (data.error || ('Failed (HTTP ' + res.status + ').'));
                }
            } catch (err) {
                if (notifTestOut) {
                    notifTestOut.textContent = 'Request error: ' + String(err);
                }
            } finally {
                notifTestBtn.disabled = false;
            }
        });
    }
})();
</script>
