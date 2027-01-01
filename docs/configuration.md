# Configuration reference

Every setting can go in `/opt/librenms/.env`. The ones marked **UI** can also be changed under **Overview → Plugins → Semaphore Settings**.

**Which value wins:**
1. A value saved in the settings page.
2. Otherwise, the `.env` value.
3. Otherwise, the operational profile (if `SEMAPHORE_PROFILE` is set), then the built-in default.

After editing `.env`, run `php artisan config:clear` if your config is cached. **Reset to .env defaults** on the settings page clears everything saved in the UI. The API token saved in the UI is stored encrypted and never shown again.

Back to the [README](../README.md).

---

## Contents

- [Connection](#connection)
- [Display](#display)
- [Templates and runs](#templates-and-runs)
- [Safety](#safety)
- [Maintenance windows](#maintenance-windows)
- [Pre-flight checks](#pre-flight-checks)
- [Post-run validation](#post-run-validation)
- [Approvals and change tickets](#approvals-and-change-tickets)
- [Rolling deployments](#rolling-deployments)
- [Ansible targeting and dynamic inventory](#dynamic-inventory)
- [Managing Semaphore from LibreNMS](#managing-semaphore-from-librenms)
- [Integrations](#integrations)
- [Notifications](#notifications)
- [Operational profiles](#operational-profiles)

---

## Connection

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_URL` | *(empty)* | ✓ | Semaphore base URL, e.g. `https://semaphore.example.net`. Must be HTTPS unless plain HTTP is allowed. |
| `SEMAPHORE_TOKEN` | *(empty)* | ✓ | Semaphore API bearer token. |
| `SEMAPHORE_PROJECT_ID` | `0` | ✓ | One project (`1`), several (`1,2,3`) with a switcher in the UI, or `auto` for every project the token can see. |
| `SEMAPHORE_ALLOW_HTTP` | `false` | ✓ | Allow plain HTTP. The token is then sent unencrypted, so use this only on a trusted network. |
| `SEMAPHORE_CA_BUNDLE` | *(empty)* | ✓ | Path to a PEM file with your internal CA, if Semaphore's certificate is signed by it. |
| `SEMAPHORE_TIMEOUT_SECONDS` | `10` | ✓ | API timeout (2–30). |
| `SEMAPHORE_TEMPLATE_CACHE_SECONDS` | `60` | ✓ | How long the template list is cached (0–600). |

## Display

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_DEVICE_TAB` | `true` | ✓ | Show the **Automation** tab on device pages. |
| `SEMAPHORE_OVERVIEW_PANEL` | `false` | ✓ | Show a small last-job card on the device Overview page. |
| `SEMAPHORE_SHOW_LINK` | `true` | ✓ | Show links that open a task in Semaphore. |
| `SEMAPHORE_MAX_LOG_LINES` | `5000` | ✓ | Console lines kept per task (100–50000). |
| `SEMAPHORE_SCHEDULE_TIMEZONE` | `UTC` | ✓ | Timezone of Semaphore's scheduler, used for "next run" times. |

## Templates and runs

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_ALLOWED_TEMPLATES` | *(empty = all)* | ✓ | Comma-separated template IDs that LibreNMS may show and run. |
| `SEMAPHORE_MAX_GROUP_HOSTS` | `50` | ✓ | Maximum devices in one group run (1–200). |
| `SEMAPHORE_ALLOWED_GIT_REFS` | *(empty = any)* | ✓ | Branches or tags users may pick, e.g. `main,release/*,v*`. Add `sha` to allow commit hashes. |
| `SEMAPHORE_ALLOW_DISRUPTIVE_SCHEDULES` | `false` | ✓ | Allow cron schedules for templates that need typed confirmation (upgrades, reboots…). |

Template **policies** (risk level, supported OS/models, maximum parallel hosts, and required maintenance, backup or approval) are set per template on the settings page under *Template risk & compatibility policies*.

## Safety

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_CONFIRM_KEYWORDS` | `upgrade,firmware,reboot,reload,reset,wipe,factory` | ✓ | Templates whose name contains one of these words need the hostname (or group name) typed before they run. |
| `SEMAPHORE_SAFE_DRY_RUN_TEMPLATES` | *(empty)* | ✓ | Template IDs you have reviewed as safe in `--check` mode. Only these skip the confirmation and maintenance guards during a dry run. |
| `SEMAPHORE_READ_ONLY_MODE` | `false` | ✓ | Emergency switch enforced by the `EnsureNotReadOnly` middleware on every state-changing route (POST/PUT/PATCH/DELETE), including schedules, rediscover, policies, calendars, firmware, plans, and approving change requests. Viewing stays open, and a small explicit allow-list remains available: saving settings (so admins can turn read-only off), stopping tasks/templates, pausing/aborting rollouts, rejecting pending approvals, and read-only POST checks (`preflight`, `rollouts.preview`, `settings.test`, `servicenow.verify`). |
| `SEMAPHORE_READ_ONLY_PAUSE_SCHEDULES` | `false` | ✓ | When `SEMAPHORE_READ_ONLY_MODE` is turned on **via the Settings UI** (not via `.env`), pauses **ALL active Semaphore cron schedules in configured project(s) — including schedules created directly in Semaphore** — and remembers their IDs so turning read-only off re-enables only those schedules. If pausing or restoring any schedule fails, unprocessed/failed IDs are retained and a warning is shown on the Settings page. Schedules in unconfigured projects are not touched. |
| `SEMAPHORE_REDACT_LOGS` | `true` | ✓ | Remove passwords, tokens and private keys from console output, downloads and report files. Best effort. |
| `SEMAPHORE_RBAC_ENABLED` | `false` | ✓ | Turn on the automation roles (NOC / Engineer / Senior / Admin), assigned per user on the settings page. |
| `SEMAPHORE_ALLOW_TEAM_TASK_CONTROL` | `false` | ✓ | Let an engineer stop or delete another engineer's job, if they have `update` on all of its devices. |
| `SEMAPHORE_LOCK_TTL_SECONDS` | `1800` | | How long a device lock lasts before it must be renewed (60–7200). It's renewed while a job runs. |

## Maintenance windows

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_AUTO_MAINTENANCE_MINUTES` | `0` | ✓ | Maintenance length pre-selected on run forms: `0` (off), `15`, `30`, `60` or `120`. |
| `SEMAPHORE_REQUIRE_MAINTENANCE` | `false` | ✓ | Disruptive jobs need an active LibreNMS maintenance window (or one created for the run). If missing, the run form offers to create one. |
| `SEMAPHORE_EXCLUDE_IN_MAINTENANCE` | `false` | ✓ | In group runs, skip devices already in maintenance by default. |

## Pre-flight checks

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_PREFLIGHT_ENFORCE` | `false` | ✓ | Block the run when a pre-flight check fails. When off, failures are only shown. |
| `SEMAPHORE_PREFLIGHT_SSH` | `false` | ✓ | Add a TCP 22 reachability check. |
| `SEMAPHORE_PREFLIGHT_RULES` | *(empty = smart defaults)* | ✓ | Checks per template, e.g. `2:snmp,ssh,storage,alerts,maintenance,jobs; 5:snmp,jobs`. |
| `SEMAPHORE_PREFLIGHT_MAX_POLL_AGE_MINUTES` | `15` | | The SNMP check fails if LibreNMS last polled the device longer ago than this. |
| `SEMAPHORE_OXIDIZED_MAX_AGE_HOURS` | `24` | | The backup check fails if the last Oxidized backup is older than this. |

## Post-run validation

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_AUTO_VALIDATION` | `true` | | Automatically capture an after-state LibreNMS snapshot and compute the Change impact summary for every completed non-dry-run job via the LibreNMS scheduler (`semaphore:rollout-tick`). Open runs still in `submitted`/`running` after 24 hours are marked terminal `lost` and their device locks are released. |
| `SEMAPHORE_VALIDATION_TIMEOUT_MINUTES` | `30` | | Minutes to wait after a job finishes for every device to be polled again by LibreNMS (5–180). When time runs out, devices that became unreachable during the change are marked **failed** (*unreachable after change*); devices that were already unreachable before the change or stayed up without a fresh poll are marked **inconclusive**. |

## Approvals and change tickets

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_APPROVAL_TTL_HOURS` | `24` | | How long an approved request stays usable (1–168). Each approval is used once and is tied to the exact template, devices and options. |
| `SEMAPHORE_ROLLOUT_APPROVAL_TTL_HOURS` | `168` | | Maximum lifetime of an approval claimed by a rolling deployment (1–720). |
| `SEMAPHORE_SERVICENOW_REQUIRE_TICKET` | `false` | ✓ | High and critical templates need a change ticket number. If ServiceNow is configured, the ticket is also checked live; otherwise only its format is checked. |
| `SEMAPHORE_SERVICENOW_TICKET_REGEX` | `/\ACHG[0-9]{6,10}\z/i` | | Format of a valid ticket number. |

Which templates need approval, and how many approvers, is set by the template policy's risk level. Nobody can approve their own request.

## Rolling deployments

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_BACKGROUND_ROLLOUTS` | `true` | | Advance rollouts in the background through the LibreNMS scheduler (`semaphore:rollout-tick`). |
| `SEMAPHORE_REDUNDANT_PAIRS` | *(empty)* | | Device pairs that must never be in the same wave, e.g. `core01:core02,fw-east:fw-west`. |

<a id="dynamic-inventory"></a>
## Ansible targeting and dynamic inventory

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_TARGET_FIELD` | `hostname` | ✓ | What the plugin passes to `--limit`: the device `hostname` or its `ip`. Must match the names in your Ansible inventory. |
| `SEMAPHORE_INVENTORY_ENABLED` | `false` | ✓ | Enable the JSON inventory endpoint at `/plugin/semaphore/inventory`. |

**Using the dynamic inventory**

1. Enable it (setting above).
2. Create a LibreNMS API token for a read-only user who can see the devices you want in Ansible.
3. Copy [`scripts/librenms_inventory.py`](../scripts/librenms_inventory.py) into your Ansible repository and make it executable.
4. In Semaphore, add an inventory of type **File** pointing to the script, and set `LIBRENMS_URL` and `LIBRENMS_TOKEN` in the template's environment.

Hosts get `ansible_host` and `ansible_network_os`, and are grouped as `os_<os>` and `group_<device group>`.

If you'd rather not run a script, **Project info → Sync from LibreNMS** writes the same data into a static Semaphore inventory.

## Managing Semaphore from LibreNMS

Both settings are off by default and only affect admins (`plugin.admin`).

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_MANAGE_PROJECT` | `false` | ✓ | Create, edit and delete templates, views, repositories, inventories, variable groups, keys, integrations and runners. Also project backup and restore. |
| `SEMAPHORE_MANAGE_USERS` | `false` | ✓ | Create and delete Semaphore users and API tokens. This makes LibreNMS admins Semaphore admins; leave it off unless you need it. |

## Integrations

### Oxidized

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_OXIDIZED_URL` | *(empty)* | | Oxidized REST URL. If empty, LibreNMS's own `oxidized.url` is used when Oxidized is enabled there. |
| `SEMAPHORE_OXIDIZED_AUTO_BACKUP` | `false` | | Request an Oxidized backup before and after every real (non-dry-run) job. |

### ServiceNow

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_SERVICENOW_URL` | *(empty)* | ✓ | Instance URL. Enables live ticket checks and work notes. |
| `SEMAPHORE_SERVICENOW_TOKEN` | *(empty)* | | API bearer token. |

Ticket enforcement itself is under [Approvals and change tickets](#approvals-and-change-tickets).

### Nautobot

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_NAUTOBOT_URL` | *(empty)* | | Nautobot base URL, for role, site and intended-config details. |
| `SEMAPHORE_NAUTOBOT_TOKEN` | *(empty)* | | API token. |

### Runner reports

Shows per-switch report and log files in the console. This needs a separate read-only reports service running on the Semaphore runner. That service is **not part of this repository**.

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_REPORTS_TOKEN` | *(empty)* | | Shared token for the reports service. The feature is off while this is empty. |
| `SEMAPHORE_REPORTS_URL` | *(empty)* | | Reports service URL. If empty, it uses the scheme and host of `SEMAPHORE_URL` with the port below. |
| `SEMAPHORE_REPORTS_PORT` | `8767` | | Port used when the URL is derived. |
| `SEMAPHORE_REPORTS_TIMEOUT_SECONDS` | `10` | | Timeout (2–30). |
| `SEMAPHORE_REPORTS_MAX_BYTES` | `5242880` | | Largest file the plugin will fetch (64 KiB – 25 MiB). |
| `SEMAPHORE_PLAYBOOK_VIEWER` | `false` | | Enable the read-only Playbook viewer tab on template detail pages (uses the reports service's `/playbooks/tree` and `/playbooks/file` endpoints; enforces extension allowlist, secret deny-list, `$ANSIBLE_VAULT;` blocking, and 256 KB size cap). |

The service must serve files named per device hostname, in one folder: `<host>.txt` (summary report), `<host>_upgrade_progress.log`, `<host>_aos6_upgrade_progress.log`, `<host>_aos6_transcript.log`, and `.pre_<host>.json` or `.pre_aos6_<host>.json` (pre-change baseline). Only these names are fetched; report text is redacted before display.

### Alert templates

To link LibreNMS alert notifications to the device's Automation tab, add this to an alert template:

```blade
@includeIf('semaphore::alerts.device-action', ['alert' => $alert, 'html' => true])
```

## Notifications

Notifications are queued asynchronously in the `semaphore_notifications` database table and delivered by `semaphore:rollout-tick` (5 s timeout, 3 retries with backoff `30s / 120s / 300s`, then marked `failed`). Notifications are never sent inside a web request and never block a run.

| Setting | Default | UI | Description |
|---|---|:-:|---|
| `SEMAPHORE_NOTIFICATIONS_WEBHOOK_URL` | *(empty)* | ✓ | Outbound webhook endpoint (treated as a credential — encrypted at rest in DB, never echoed back in the UI, shown masked e.g. `https://hooks.slack.com/…/••••`). Diagnostics shows only the host. HTTPS is required unless `SEMAPHORE_ALLOW_HTTP=true`. Redirects are refused. |
| `SEMAPHORE_NOTIFICATIONS_WEBHOOK_SECRET` | *(empty)* | ✓ | Optional HMAC-SHA256 signing secret (encrypted at rest in DB, never echoed back). Each webhook includes `X-Semaphore-Timestamp` (unix seconds) and `X-Semaphore-Signature: sha256=<hex>` signing `"<timestamp>.<body>"`. Receivers should reject timestamps older than **5 minutes (300 s)** to prevent replay attacks. Diagnostics shows only `configured` / `not set`. |
| `SEMAPHORE_NOTIFICATIONS_FORMAT` | `generic` | ✓ | Payload format preset: `generic` (JSON), `slack`, or `teams` (MessageCard). |
| `SEMAPHORE_NOTIFICATIONS_EMAIL_RECIPIENTS` | *(empty)* | ✓ | Comma-separated email recipients delivered using LibreNMS mail settings (`LibreNMS\Util\Mail::send()`). |
| `SEMAPHORE_NOTIFICATIONS_EVENTS` | *(empty)* | ✓ | Comma-separated enabled events: `approval_requested`, `approval_decided`, `run_failed` (error/failed only — manually stopped runs are excluded), `change_impact_failed`, `rollout_paused`, `rollout_completed`, `run_lost`. |
| `SEMAPHORE_NOTIFICATIONS_RETENTION_DAYS` | `30` | | Days to keep `sent` and `failed` delivery records before `semaphore:rollout-tick` prunes them (1–365). `pending` rows are never pruned. |

- **Payload contract:** Contains only `event`, `time`, `template`, `targets` (hostnames), `actor`, `status`, `url` (deep link), and `detail` (redacted, max 200 chars). Survey values, tokens, secrets, and task output are never included.
- **Replay protection:** Verify `X-Semaphore-Signature` as `sha256=HMAC-SHA256(secret, "<X-Semaphore-Timestamp>.<raw-body>")` and reject requests whose `X-Semaphore-Timestamp` differs from the receiver clock by more than **5 minutes (300 s)**.
- **Read-only mode:** The `POST /plugin/semaphore/settings/notifications/test` ("Send test notification") route is intentionally **blocked** (HTTP `423`) when `SEMAPHORE_READ_ONLY_MODE=true`.
- **Diagnostics:** **Settings → Diagnostics** displays the last 20 delivery records, the webhook host only (never path/query), and whether the HMAC secret and email channel are configured.

## Operational profiles

`SEMAPHORE_PROFILE` applies a preset of safety settings. Values saved on the settings page still override it.

| Profile | In short |
|---|---|
| `custom` *(default)* | No preset; plain defaults. |
| `development` | Guards off, redaction on. |
| `read_only_diagnostics` | Read-only mode on; project and user management off. |
| `standard_production` | Pre-flight enforced, maintenance required, Oxidized backups, background rollouts. |
| `critical_infrastructure` | As standard, plus SSH pre-flight, RBAC, ServiceNow tickets, no team task control. |
| `ot_production` | As critical, plus skip devices in maintenance, 30-minute auto-maintenance, stricter freshness limits, max 25 hosts per group run. |
