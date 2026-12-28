# LibreNMS Semaphore

A LibreNMS 26.x plugin that integrates **Ansible** via **Semaphore UI** — letting you run switch upgrades, config backups, compliance playbooks, and full Semaphore project administration directly from LibreNMS, with live colored console streaming, RBAC, auto-maintenance windows, audit logging, and Ansible inventory sync.

## Features (up to `v1.1.1`)

> **Security Model & Limitations:** Read [docs/security-model.md](docs/security-model.md) before enabling this plugin in production (covers `--limit` trust boundaries, `--check` caveats, shared Semaphore token tradeoffs, approval/ServiceNow enforcement, and HTTP hardening).

### Permission & Authorization Matrix
| Action | Read-Only (`device.view`) | Engineer (`device.update`) | Approver (RBAC) | Admin (`plugin.admin`) |
| --- | --- | --- | --- | --- |
| View scoped tasks, logs, history & reports | ✓ (authorized devices) | ✓ (authorized devices) | ✓ (authorized devices) | ✓ (all) |
| View Oxidized diffs in diff / evidence endpoints | Requires `configBackupView` | Requires `configBackupView` | Requires `configBackupView` | ✓ (redacted) |
| Run playbooks / create rollouts | — | ✓ (authorized devices, RBAC/ticket/approval checks) | ✓ | ✓ |
| Approve / reject change requests & rollout waves | — | — | ✓ (no self-approval) | ✓ (no self-approval) |
| Manage Semaphore projects, users, tokens, backups | — | — | — | ✓ (`manage_project`/`manage_users` default `false`) |
| Read-only mode (`SEMAPHORE_READ_ONLY_MODE=true`) | Read-only | Read-only (`pause`/`abort` only) | Read-only (`pause`/`abort` only) | Read-only (`pause`/`abort` only) |

### Device `Automation` Tab
- **Policy-Aware Template Visibility:** Templates with explicit OS/model policies are filtered per device on the Automation tab, and the Template Policies table in Settings shows each template's name and playbook next to its Semaphore template ID.
- **KPI Summary Strip:** Displays **Recent runs**, **Success rate (%)**, **Failed**, **Running now**, and **Active schedules** at a glance.
- **Semaphore Views & Template Cards:** Category filter pills mirroring your Semaphore UI **Views**, live search, automatic vendor/OS matching badges (RouterOS, Cisco IOS/NX-OS, Arista EOS, Junos, Alcatel AOS, ArubaOS-CX, FortiOS, VyOS), last-run status badges, and one-click **Quick dry run** (`--check --diff`).
- **Per-Template Inspector & Run History:** Click **Inspect** on any Template Card to view its linked Repository, Inventory, Variable Group, Survey Variables, and recent runs for that template with one-click **View log**.
- **Dynamic Survey Variables (`survey_vars`):** Renders string, integer, enum dropdown, and secret inputs with strict server-side schema validation.
- **Full Ansible Run Controls:** Toggle **Dry run (`--check`)**, **Diff (`--diff`)**, **Verbose**, **Tags (`--tags`)**, **Skip tags (`--skip-tags`)**, and **Git branch override**.
- **Full Parameter Replay on Re-run:** Clicking **Re-run** on any past job restores the template plus its previous `dry_run`, `diff`, `debug`, `--tags`, `--skip-tags`, `git_branch`, and non-secret `survey_vars` (secret fields are never echoed).

### Live Console Viewer & Post-Run Actions
- **Colored ANSI Output:** Safe DOM-only ANSI renderer (green `ok`, yellow `changed`, red `failed`, cyan `skipping`) with **in-log search**, **Auto-scroll** toggle, live elapsed timer, **Copy log**, **Download `.log`**, and **Stop task**.
- **Ansible `PLAY RECAP` Summary Table:** Automatically parses `PLAY RECAP` above the console (`Host · ok · changed · unreachable · failed · skipped`); click any host to filter the console output to that switch.
- **Task Completion Tab-Title Badge & Desktop Notifications:** Updates the browser tab title while a job runs (`⏳ #105 running` → `✓ #105 success` / `✗ #105 failed`) with an optional **Notify when done** browser notification toggle.
- **One-Click Force LibreNMS Discovery:** Appears automatically when a device task finishes with `success` so LibreNMS refreshes OS/firmware details immediately after an upgrade.
- **Live Job History Auto-Refresh & Cleanup:** Automatically refreshes history tables when tasks complete, with status filter pills (**All**, **Running**, **Success**, **Failed**), text search, and task deletion (`×`).

### Device Group & Ad-Hoc Switch Runner (`Overview → Plugins → Semaphore Automation`)
- **LibreNMS Device Groups + Selective / Canary Host Picker:** Run playbooks across any authorized LibreNMS Device Group with per-switch checkboxes and **Select all / None / Pick 1 canary** controls.
- **Ad-Hoc Multi-Switch Picker:** Filter authorized switches by **OS**, **Location**, or hostname search and run playbooks on any ad-hoc selection without creating a Device Group first.
- **Multi-Project Switcher:** Configure a single project (`1`), multiple projects (`1,2,3`), or `auto` to switch Semaphore projects right from LibreNMS.

### Full Semaphore Project & Resource Management (CRUD)
Available to read-write/admin users (toggleable via `SEMAPHORE_MANAGE_PROJECT` / `SEMAPHORE_MANAGE_USERS`):
- **Task Templates (`Manage templates` tab):** Create, edit, **Clone**, and delete Semaphore Task Templates (with a dynamic **Survey Variables** builder and `allow_override_limit` enabled by default), plus an emergency **Stop all** button to halt all running tasks for a template.
- **Semaphore Views:** Create and delete Views directly from the Manage templates tab.
- **Repositories, Inventories & Variable Groups:** Create, edit in place, and delete Git repositories, static INI / static YAML / file inventories, and JSON-validated variable groups.
- **Key Store:** Write-only creation and deletion of `none`, `login_password`, and `ssh` keys (private keys and passwords are sent to Semaphore and never echoed back).
- **Webhook Integrations:** Create and delete integrations, plus click **Configure** to manage callable webhook URL **Aliases**, payload/header **Matchers**, and **Extracted Values** (ideal for LibreNMS Alert Transport → Semaphore auto-remediation).
- **Remote Runners & System Info:** View Semaphore/Ansible versions, pause/resume or delete remote project runners, and view read-only external **Secret Storages** (Vault/OpenBao).
- **Project Settings, Backup & Restore:** Edit project name, `max_parallel_tasks` (throttle concurrent upgrades), and alert settings; create new projects; download admin-only **Project Backup JSON** snapshots (`Cache-Control: no-store`); or **Restore a Project** from a backup JSON.
- **Project Team & Global Users / API Tokens:** View your API user's Semaphore role, add/remove project members (with a Semaphore user picker dropdown) and change roles inline (`owner`, `manager`, `task_runner`, `guest`), plus create/delete global Semaphore users and generate/revoke API tokens (shown once, uncached).

### Schedules & Activity
- **Cron Schedules:** Create (with friendly presets), pause/resume, and delete Semaphore cron schedules with **human-readable descriptions & next-run countdowns** (e.g. `Daily at 02:00 UTC · next in 4h 12m`).
- **Project Activity Feed:** Browse Semaphore project audit/activity events directly inside LibreNMS.

### In-UI Plugin Settings (`Overview → Plugins → Semaphore Settings`)
- Configure every `SEMAPHORE_*` setting right inside LibreNMS (also accessible via **Plugin Admin → Settings**) without editing `.env` or running `config:clear`.
- Saved in LibreNMS's native `plugins.settings` column with the **API Bearer Token encrypted at rest** (`Crypt::encryptString()`, never echoed back), automatic fallback to `.env`, and a one-click **Reset to `.env` defaults** button.
- Built-in **Test connection & list projects** button that verifies connectivity, shows Semaphore/Ansible versions, and displays clickable project chips to fill in `SEMAPHORE_PROJECT_ID`.

### LibreNMS-Native Integrations
- **Maintenance Prompt:** When a template requires maintenance and the target is not covered, the run form offers a yes/no prompt to create a LibreNMS maintenance window automatically and continue; choosing No stops without creating one.
- **LibreNMS Scheduled Maintenance Sync & Exclusion:**
  - Displays live **In LibreNMS Maintenance** badges on the device Automation tab and `[maint]` tags on switch chips in the Group/Ad-hoc Runner.
  - Supports **Exclude in-maintenance** (`SEMAPHORE_EXCLUDE_IN_MAINTENANCE`, plus per-run checkbox) to skip switches already under maintenance, **Require maintenance window** (`SEMAPHORE_REQUIRE_MAINTENANCE`) for disruptive/upgrade jobs, and default **Auto-Maintenance Mode** (`SEMAPHORE_AUTO_MAINTENANCE_MINUTES` — `15m / 30m / 60m / 2h`, skipping already-covered switches).
  - Includes a one-click **End maintenance now** button in the console viewer when a Semaphore-created maintenance job finishes so alerting resumes immediately.
- **Device Overview Status Card (Opt-in):** Enable `SEMAPHORE_OVERVIEW_PANEL=true` (or toggle in Settings) for a compact last-job status card on the device Overview page.
- **Alert Template Action Partial:** Include `@includeIf('semaphore::alerts.device-action', ['alert' => $alert, 'html' => true])` in LibreNMS alert templates to link directly into a device's Automation tab.

### Dynamic Ansible Inventory & One-Click Sync
- **One-Click "Sync from LibreNMS":** Push any authorized LibreNMS Device Group (or all devices) directly into Semaphore as a static INI inventory with `ansible_host`, `ansible_network_os`, `os_*`, and `group_*` groups — create new or overwrite existing inventories in one click.
- **Dynamic Inventory Endpoint (`/plugin/semaphore/inventory`):** Opt-in Sanctum-authenticated JSON feed exporting authorized LibreNMS devices, IPs, `ansible_network_os`, `os_*` groups, and `group_*` Device Groups, with drop-in [`scripts/librenms_inventory.py`](scripts/librenms_inventory.py).

### Security, RBAC & Audit Trail
- **LibreNMS RBAC & Per-Task Authorization:**
  - **Admins (`plugin.admin`)** can access **Semaphore Settings**, trigger emergency **Stop all** across a template, and manage any task or plugin-created maintenance window.
  - **Read-write** engineers (`update` permission) can trigger jobs on their authorized switches, stop/delete their own tasks, and end their own plugin-created maintenance windows (optional team-scoped control via `SEMAPHORE_ALLOW_TEAM_TASK_CONTROL=true`).
  - **Scoped / Read-only** users only see history and logs for tasks whose target devices they are authorized to `view` (backed by a persistent `semaphore_runs` mapping table).
- **Fail-Closed Maintenance, Locking & Run Persistence:** If creating a requested LibreNMS maintenance window, acquiring a shared device lock (`SEMAPHORE_LOCK_TTL_SECONDS`), or persisting the canonical `semaphore_runs` record fails, execution aborts immediately (HTTP `503`) before contacting Semaphore and cleans up any created maintenance window. If Semaphore definitively rejects a submission, the maintenance window is automatically rolled back; on ambiguous network timeouts, maintenance and locks are preserved for safe reconciliation.
- **Network-Aware Safety & Governance:**
  - **Pre-flight & Post-flight Health Validation:** Captures LibreNMS device snapshots before execution, optionally hard-blocks on failed/unavailable pre-flight checks (`SEMAPHORE_PREFLIGHT_ENFORCE=true`), and validates post-flight device health after completion.
  - **Topology-Aware Rolling Deployments:** Leaf-first canary waves with redundant-pair anti-affinity, atomic wave claiming, soak timers, explicit retry/skip/abort transitions, and asynchronous validated rollbacks.
  - **Offline Firmware Compliance Matrix:** Air-gap-ready JSON/CSV import of approved firmware versions and CVEs with vendor-aware version comparators (Alcatel-Lucent AOS `.R01`/`.R02`, Cisco IOS/IOS-XE/NX-OS, FortiOS, Aruba AOS-CX, MikroTik RouterOS) and deterministic model specificity matching.
  - **Granular RBAC, Change Approval & Safety Guardrails:** Optional template allowlist (`SEMAPHORE_ALLOWED_TEMPLATES`), Granular Automation RBAC (`SEMAPHORE_RBAC_ENABLED`), ServiceNow change-ticket enforcement (`SEMAPHORE_SERVICENOW_REQUIRE_TICKET`), emergency read-only mode (`SEMAPHORE_READ_ONLY_MODE`), typed confirmation prompt for disruptive/upgrade keywords (bypassed in Dry run **only** for templates explicitly listed in `SEMAPHORE_SAFE_DRY_RUN_TEMPLATES`), best-effort sensitive log redaction (`SEMAPHORE_REDACT_LOGS`, including stateful PEM key blocks and common vendor CLI secret syntax), CSRF protection, strict host/input validation, and no shell execution in PHP.
- **Audit Logging:** Every job trigger, stop, rediscovery, schedule change, resource CRUD action, and settings update is recorded in LibreNMS **Eventlog** and tagged in Semaphore task messages (`[LibreNMS:<username>]`).

## Quick Start: Install Semaphore UI (Docker)

If you don't have Semaphore UI yet, spin it up in ~2 minutes with Docker Compose:

```yaml
services:
  semaphore:
    image: semaphoreui/semaphore:latest
    restart: unless-stopped
    ports:
      - "3000:3000"
    environment:
      SEMAPHORE_DB_DIALECT: bolt
      SEMAPHORE_ADMIN: admin
      SEMAPHORE_ADMIN_NAME: Admin
      SEMAPHORE_ADMIN_EMAIL: admin@example.local
      SEMAPHORE_ADMIN_PASSWORD: change-me-now
      SEMAPHORE_ACCESS_KEY_ENCRYPTION: "replace-with-32-byte-base64-key"
    volumes:
      - semaphore_data:/var/lib/semaphore
volumes:
  semaphore_data:
```

Generate the encryption key with `head -c32 /dev/urandom | base64`, start Semaphore (`docker compose up -d`), create a Project + Task Templates, and generate an API token in **User Profile → API Tokens**.

> **Tip:** In each Semaphore Task Template that you want to run per-switch or per-group from LibreNMS, enable **Allow overriding `limit` in task** (or `Prompt` for Limit) in the template settings. Templates created from LibreNMS enable this automatically.

## Install the Plugin in LibreNMS

Run as the `librenms` user (never with `sudo` / `root`) from `/opt/librenms`:

```sh
composer config --global repositories.librenms-semaphore git https://github.com/paulierco/librenms-semaphore.git
./lnms plugin:add community/librenms-semaphore 1.1.1
php artisan view:clear
php artisan config:clear
php artisan route:clear
```

Enable **semaphore** in LibreNMS **Plugins → Plugin Admin**, then configure it directly in the UI at **Overview → Plugins → Semaphore Settings** (or via the **Settings** icon in Plugin Admin) — no `.env` editing required! API tokens saved in the UI are encrypted at rest in LibreNMS's `plugins.settings` column, and you can click **Test connection & list projects** right on the settings page.

Alternatively, you can still configure via `/opt/librenms/.env` (UI settings override `.env` when saved, and can be reset to `.env` defaults anytime):

```dotenv
SEMAPHORE_URL=https://semaphore.example.net
SEMAPHORE_TOKEN=your_semaphore_bearer_token
SEMAPHORE_PROJECT_ID=1
```

If LibreNMS caches config, run `php artisan config:clear`.

### Configuration Variables

| Variable | Default | Purpose |
| --- | --- | --- |
| `SEMAPHORE_URL` | Empty | Base URL of your Semaphore UI instance (HTTPS required unless `SEMAPHORE_ALLOW_HTTP=true`) |
| `SEMAPHORE_TOKEN` | Empty | Semaphore UI Bearer API token |
| `SEMAPHORE_PROJECT_ID` | `0` | Semaphore project ID (`1`), comma-separated list (`1,2,3`), or `auto` to list all accessible projects |
| `SEMAPHORE_ALLOW_HTTP` | `false` | Permit plain HTTP for a trusted lab Semaphore instance |
| `SEMAPHORE_TIMEOUT_SECONDS` | `10` | HTTP timeout in seconds for Semaphore API calls (clamped `2–30`) |
| `SEMAPHORE_TEMPLATE_CACHE_SECONDS` | `60` | Cache TTL for project templates (clamped `0–600`) |
| `SEMAPHORE_DEVICE_TAB` | `true` | Register the **Automation** device tab |
| `SEMAPHORE_OVERVIEW_PANEL` | `false` | Render an opt-in compact automation status card on the device Overview page |
| `SEMAPHORE_ALLOWED_TEMPLATES` | Empty | Optional comma-separated allowlist of Semaphore template IDs (e.g. `1,4,7`) |
| `SEMAPHORE_CONFIRM_KEYWORDS` | `upgrade,firmware,reboot,reload,reset,wipe,factory` | Template name keywords requiring typed hostname/group confirmation |
| `SEMAPHORE_MAX_GROUP_HOSTS` | `50` | Maximum hosts allowed in a single LibreNMS Device Group run (clamped `1–200`) |
| `SEMAPHORE_SHOW_LINK` | `true` | Show direct links to tasks in Semaphore UI |
| `SEMAPHORE_INVENTORY_ENABLED` | `false` | Enable the Sanctum-authenticated `/plugin/semaphore/inventory` dynamic inventory endpoint |
| `SEMAPHORE_TARGET_FIELD` | `hostname` | Map LibreNMS devices to Ansible `--limit` using `hostname` or `ip` |
| `SEMAPHORE_MANAGE_PROJECT` | `false` | Allow **plugin admins** (`plugin.admin`) to create, edit, and delete Semaphore templates, views, repos, inventories, variable groups, integrations, runners, and keys from LibreNMS |
| `SEMAPHORE_MANAGE_USERS` | `false` | Allow **plugin admins** (`plugin.admin`) to create/delete global Semaphore users and generate/revoke API tokens from LibreNMS |
| `SEMAPHORE_AUTO_MAINTENANCE_MINUTES` | `0` | Default Auto-Maintenance duration (`0`, `15`, `30`, `60`, `120` min) pre-selected on Run forms |
| `SEMAPHORE_REQUIRE_MAINTENANCE` | `false` | Require an active LibreNMS Scheduled Maintenance window (or Auto-Maintenance > 0) for disruptive/upgrade jobs |
| `SEMAPHORE_EXCLUDE_IN_MAINTENANCE` | `false` | Exclude switches already in an active LibreNMS maintenance window by default during Group/Ad-hoc runs |
| `SEMAPHORE_ALLOW_TEAM_TASK_CONTROL` | `false` | Allow non-admin engineers with `update` access on all target devices to stop/delete another engineer's task or end its maintenance window |
| `SEMAPHORE_SAFE_DRY_RUN_TEMPLATES` | Empty | Comma-separated template IDs explicitly reviewed as safe for read-only `--check` dry-run bypass of confirmation & maintenance guards |
| `SEMAPHORE_ALLOW_DISRUPTIVE_SCHEDULES` | `false` | Allow admins to create unattended Semaphore cron schedules for disruptive/upgrade templates (blocked by default) |
| `SEMAPHORE_SCHEDULE_TIMEZONE` | `UTC` | Timezone matching Semaphore's cron scheduler for next-run previews (e.g. `Europe/London`, `America/New_York`) |
| `SEMAPHORE_MAX_LOG_LINES` | `5000` | Maximum console output lines retained/returned per task poll (clamped `100–50000`) |
| `SEMAPHORE_REPORTS_URL` | Empty | Optional override for the runner Reports API base URL; when empty it inherits the scheme/host from `SEMAPHORE_URL` + `SEMAPHORE_REPORTS_PORT` (HTTPS enforced unless `SEMAPHORE_ALLOW_HTTP=true`) |
| `SEMAPHORE_REPORTS_TOKEN` | Empty | Shared token for the runner Reports API (sent as `X-Reports-Token`) |
| `SEMAPHORE_REPORTS_PORT` | `8767` | Port used when deriving the Reports API URL from the `SEMAPHORE_URL` hostname |
| `SEMAPHORE_REPORTS_TIMEOUT_SECONDS` | `10` | HTTP timeout in seconds for runner report requests (clamped `2–30`) |
| `SEMAPHORE_REPORTS_MAX_BYTES` | `5242880` | Maximum allowed byte size for runner report API responses (clamped `64 KiB–25 MiB`, default 5 MiB) |
| `SEMAPHORE_ALLOWED_GIT_REFS` | Empty | Optional comma-separated allowlist of permitted Git branch/tag patterns (e.g. `main,release/*,v*,sha` where `sha` allows 7–40 hex commit pinning; fails closed if malformed) |
| `SEMAPHORE_PREFLIGHT_ENFORCE` | `false` | Hard-block job execution when Pre-flight checks report blockers (`Deployment blocked — resolve failed checks first.`) |
| `SEMAPHORE_PREFLIGHT_SSH` | `false` | Include fast TCP port 22 SSH reachability probes in Pre-flight checks (batches up to 25 hosts) |
| `SEMAPHORE_PREFLIGHT_RULES` | Empty | Optional per-template Pre-flight rules (e.g. `2:snmp,ssh,storage,alerts,maintenance,jobs; 1:snmp,jobs`) |
| `SEMAPHORE_RBAC_ENABLED` | `false` | Enable Granular Automation RBAC roles (`NOC` / `Engineer` / `Senior` / `Admin`) |
| `SEMAPHORE_READ_ONLY_MODE` | `false` | Emergency read-only mode blocking all task triggers, schedules, rollouts, and mutations globally |
| `SEMAPHORE_REDACT_LOGS` | `true` | Automatically redact sensitive tokens, passwords, and private keys from console output and downloads |
| `SEMAPHORE_CA_BUNDLE` | Empty | Optional path to internal enterprise CA certificate bundle (PEM) for Semaphore HTTPS verification |
| `SEMAPHORE_SERVICENOW_REQUIRE_TICKET` | `false` | Require an approved Change Ticket number (e.g. `CHG0012345`) for high/critical templates |
| `SEMAPHORE_SERVICENOW_URL` | Empty | Optional ServiceNow instance URL for automatic change work-notes updates |
| `SEMAPHORE_SERVICENOW_TOKEN` | Empty | Optional ServiceNow API bearer token |
| `SEMAPHORE_SERVICENOW_TICKET_REGEX` | `/\ACHG[0-9]{6,10}\z/i` | Regular expression validating change ticket numbers |
| `SEMAPHORE_LOCK_TTL_SECONDS` | `1800` | Renewable device execution reservation lease TTL in seconds (clamped `60–7200`, default 30m) |
| `SEMAPHORE_APPROVAL_TTL_HOURS` | `24` | Expiration TTL in hours for single-execution change approvals (clamped `1–168`) |
| `SEMAPHORE_ROLLOUT_APPROVAL_TTL_HOURS` | `168` | Maximum duration TTL in hours for claimed multi-wave rollout approvals (clamped `1–720`, default 7 days) |
| `SEMAPHORE_OXIDIZED_URL` | Empty | Optional Oxidized REST API URL (falls back to LibreNMS's native `oxidized.url` when enabled) |
| `SEMAPHORE_OXIDIZED_AUTO_BACKUP` | `false` | Automatically trigger pre-change and post-change Oxidized backups for non-dry-run tasks |
| `SEMAPHORE_OXIDIZED_MAX_AGE_HOURS` | `24` | Maximum allowed Oxidized backup age in hours for Pre-flight backup freshness checks |
| `SEMAPHORE_PREFLIGHT_MAX_POLL_AGE_MINUTES` | `15` | Maximum allowed LibreNMS SNMP poll age in minutes for Pre-flight SNMP freshness checks |
| `SEMAPHORE_BACKGROUND_ROLLOUTS` | `true` | Enable persistent background rolling deployment progression via LibreNMS Laravel scheduler (`semaphore:rollout-tick`) |
| `SEMAPHORE_NAUTOBOT_URL` | Empty | Optional Nautobot base URL for intended configuration, role, and site enrichment |
| `SEMAPHORE_NAUTOBOT_TOKEN` | Empty | Optional Nautobot REST API token |
| `SEMAPHORE_PROFILE` | `custom` | Operational safety profile preset: `custom`, `development`, `read_only_diagnostics`, `standard_production`, `critical_infrastructure`, or `ot_production` |
| `SEMAPHORE_REDUNDANT_PAIRS` | Empty | Explicit administrator-defined redundant pairs for rollout anti-affinity (e.g. `core01:core02,fw-east:fw-west`) |
| `SEMAPHORE_EXPERIMENTAL_MODULES` | `false` | Gate non-core experimental modules (AI proposals, NAC campaigns, Nautobot enrichment, Prometheus metrics) |

## Dynamic Inventory Setup (Optional)

1. Enable **Dynamic Inventory** in **Overview → Plugins → Semaphore Settings** (or set `SEMAPHORE_INVENTORY_ENABLED=true` in `/opt/librenms/.env`).
2. Create a LibreNMS API token (Sanctum) for a read-only user that has access to the devices you want in Ansible.
3. Place [`scripts/librenms_inventory.py`](scripts/librenms_inventory.py) in your Ansible repo (`chmod +x`), configure a Semaphore **Inventory** of type *File* pointing to it, and set `LIBRENMS_URL` + `LIBRENMS_TOKEN` in the Semaphore Environment.

## Run Tests

```sh
composer install --no-interaction --prefer-dist
find src config routes database tests -name '*.php' -exec php -l {} +
for suite in tests/*.php; do
    php -d zend.assertions=1 -d assert.exception=1 "$suite" || exit 1
done
vendor/bin/phpunit --testdox
vendor/bin/phpstan analyse --configuration=phpstan.neon.dist
for mod in resources/js/*.js; do node --check "$mod" || exit 1; done
node tests/js-modules.js
node tests/task-script.js
```
