# LibreNMS Semaphore

Run Ansible playbooks on your network devices from inside LibreNMS.

This plugin connects LibreNMS to [Semaphore UI](https://semaphoreui.com), a web front end for Ansible. Engineers pick a device (or a group of devices) in LibreNMS, choose a Semaphore template such as "Backup config" or "Firmware upgrade", and watch the job run live. LibreNMS permissions decide who can run what, on which devices.

> **Status:** built for and used by a small internal network team. Read the [security model](docs/security-model.md) before pointing it at production equipment.

---

## Contents

1. [What you get](#what-you-get)
2. [Requirements](#requirements)
3. [Installation](#installation)
4. [Preparing Semaphore templates](#preparing-semaphore-templates)
5. [Using the plugin](#using-the-plugin)
6. [Who can do what](#who-can-do-what)
7. [Safety features](#safety-features)
8. [Optional integrations](#optional-integrations)
9. [Troubleshooting](#troubleshooting)
10. [Development](#development)

Full settings reference: **[docs/configuration.md](docs/configuration.md)**

---

## What you get

- **An Automation tab on every device.** See the templates that fit that device, run one, and follow the output live.
- **A group runner.** Run a template across a LibreNMS Device Group or a hand-picked list of switches.
- **A live console** with colours, search, a `PLAY RECAP` summary, full-screen view, copy/download and stop.
- **Job history** per device and per project, with re-run (same parameters) and log viewing.
- **Guard rails:** typed confirmation for risky templates, LibreNMS maintenance windows, device locks, pre-flight checks, optional change approvals.
- **Settings in the LibreNMS UI.** No `.env` editing needed; the API token is stored encrypted.
- **Optional extras:** rolling deployments in waves, firmware compliance, Semaphore project management, a dynamic Ansible inventory fed from LibreNMS, and Oxidized / ServiceNow / Nautobot integration.

## Requirements

| Component | Version |
|---|---|
| LibreNMS | 26.x |
| PHP | 8.2 or newer |
| Semaphore UI | A running instance with an API token |

## Installation

### 1. Semaphore UI

Skip this if you already have Semaphore. For a quick lab setup with Docker Compose:

```yaml
services:
  semaphore:
    image: semaphoreui/semaphore:latest   # pin a version for production
    restart: unless-stopped
    ports:
      - "3000:3000"
    environment:
      SEMAPHORE_DB_DIALECT: bolt
      SEMAPHORE_ADMIN: admin
      SEMAPHORE_ADMIN_NAME: Admin
      SEMAPHORE_ADMIN_EMAIL: admin@example.local
      SEMAPHORE_ADMIN_PASSWORD: change-me-now
      SEMAPHORE_ACCESS_KEY_ENCRYPTION: "replace-me"   # generate with: head -c32 /dev/urandom | base64
    volumes:
      - semaphore_data:/var/lib/semaphore
volumes:
  semaphore_data:
```

Start it with `docker compose up -d`. Then, in Semaphore, create a project and your templates, and create an API token under **User profile → API tokens**.

This example serves plain HTTP. The plugin requires HTTPS unless you enable **Allow plain HTTP**, so either put Semaphore behind a TLS reverse proxy or enable that setting for a lab.

### 2. The plugin

Run these as the `librenms` user (not root) from `/opt/librenms`:

```sh
composer config --global repositories.librenms-semaphore git https://github.com/paulierco/librenms-semaphore.git
./lnms plugin:add community/librenms-semaphore 1.2.0
php artisan view:clear
php artisan config:clear
php artisan route:clear
```

Then enable **semaphore** under **Plugins → Plugin Admin**.

### 3. Connect it to Semaphore

Open **Overview → Plugins → Semaphore Settings** and fill in:

| Field | Example |
|---|---|
| Semaphore base URL | `https://semaphore.example.net` |
| API bearer token | the token from step 1 |
| Project ID(s) | `1`, or `1,2`, or `auto` |

Click **Test connection & list projects** to check it, then save.

Prefer `.env`? The same three values work there (`SEMAPHORE_URL`, `SEMAPHORE_TOKEN`, `SEMAPHORE_PROJECT_ID`). Values saved in the UI take priority over `.env`, and **Reset to .env defaults** clears them.

### 4. Optional: background rollouts

Rolling deployments advance in the background through the LibreNMS scheduler (`semaphore:rollout-tick`). The standard LibreNMS cron already runs the scheduler; nothing extra is needed unless you've disabled it.

## Preparing Semaphore templates

The plugin limits each run to the selected devices with Ansible's `--limit`. For that to work, **each template must allow overriding the limit**:

> In Semaphore, edit the template and enable **Allow override limit** (the *Limit* prompt).

Templates without it still appear, but the plugin refuses to run them (*"does not allow overriding --limit"*). Without it, a run could hit every host in the inventory instead of the selected ones. Templates you create from inside the plugin have it enabled automatically.

Devices are matched to your Ansible inventory by **hostname** (or by **IP** if you set *Ansible target field* to `ip`). Make sure your inventory uses the same names as LibreNMS. The **Sync from LibreNMS** button (under *Project info*) can build that inventory for you.

## Using the plugin

### On a device: the Automation tab

1. Open a device and go to the **Automation** tab.
2. Pick a template card. Cards show the risk level (coloured stripe), supported OS, and the last result on this device.
3. Fill in any survey fields and options (dry run, diff, tags, Git branch, maintenance).
4. Click **Run**. The console opens and streams the output.

**Quick dry run** runs the template with `--check --diff`. **Inspect** shows the template's details and its recent runs.

### On many devices: the group runner

Open **Overview → Plugins → Semaphore Automation**, then choose either:

- **LibreNMS Device Group**, optionally ticking only some members or a single canary, or
- **Ad-hoc switches**, filtered by OS, location or name.

The same page holds recent jobs, schedules, activity, rolling deployments, firmware compliance and approvals.

### The console

Colour output, search, auto-scroll, font size, resizable or full-screen view, copy and download the log, stop the task, and a `PLAY RECAP` table where clicking a host filters its output. After a successful run you can trigger a LibreNMS rediscovery of the device. If the plugin created a maintenance window, you can end it from here.

## Who can do what

The plugin uses your existing LibreNMS permissions.

| | Read-only user | Engineer (`update` on the device) | Admin (`plugin.admin`) |
|---|---|---|---|
| See jobs and logs for devices they can view | ✓ | ✓ | ✓ (all) |
| Run templates on their devices | | ✓ | ✓ |
| Stop / delete their own jobs | | ✓ | ✓ (any job) |
| Approve change requests (if enabled) | | Approver role, not their own requests | ✓, not their own requests |
| Create and delete schedules | | | ✓ |
| Change plugin settings | | | ✓ |
| Manage Semaphore projects, users, tokens | | | ✓, only if enabled in settings |

Optional extras:

- **Granular roles** (NOC / Engineer / Senior / Admin) with per-OS, per-site and maximum-risk limits. Enable *Granular Automation RBAC* in settings.
- **Team task control** lets engineers stop each other's jobs on devices they all manage.
- **Read-only mode** is an emergency switch that blocks every run and change for everyone.

## Safety features

All of these are optional unless noted. See [configuration](docs/configuration.md#safety) for the settings.

| Feature | What it does |
|---|---|
| Template allowlist | Only listed template IDs are visible. |
| Template policies | Per template: risk level, supported OS/models, required maintenance, backup or approval. |
| Typed confirmation | Always on. Templates whose name contains words like *upgrade* or *reboot* need the hostname typed before they run. |
| Maintenance windows | Require one for disruptive jobs, create one automatically, or skip devices already in one. |
| Device locks | Always on. Two jobs can't run on the same device at once. |
| Pre-flight checks | SNMP, SSH, storage, alerts and job checks before a run; can block the run on failure. |
| Change approvals | Templates can require approval. Approvals are bound to the exact parameters, can't be self-approved, and expire. |
| Change tickets | Require a ServiceNow change number for high-risk runs; verified live if ServiceNow is configured. |
| Git ref allowlist | Restrict which branches or tags can be chosen at run time. |
| Log redaction | On by default. Removes passwords, tokens and private keys from console output and downloads. |
| Audit trail | Always on. Every run, stop and change is written to the LibreNMS event log and tagged `[LibreNMS:<user>]` in Semaphore. |

**Important:** `--limit` filters the inventory; it doesn't sandbox a playbook. A playbook that targets other hosts (`delegate_to`, `hosts:` patterns) can still reach them. Review your playbooks. The [security model](docs/security-model.md) explains this and other limits.

## Optional integrations

| Integration | What it adds | Where to read more |
|---|---|---|
| Dynamic inventory | A JSON inventory endpoint fed from LibreNMS, plus [`scripts/librenms_inventory.py`](scripts/librenms_inventory.py) for Semaphore | [configuration → inventory](docs/configuration.md#dynamic-inventory) |
| Oxidized | Config backups before/after changes; backup-age pre-flight check | [configuration → integrations](docs/configuration.md#integrations) |
| ServiceNow | Change-ticket checks and work notes | [configuration → integrations](docs/configuration.md#integrations) |
| Nautobot | Role, site and intended-config details | [configuration → integrations](docs/configuration.md#integrations) |
| Runner reports | Per-switch report files in the console (needs a separate reports service on the Semaphore runner, not included here) | [configuration → integrations](docs/configuration.md#integrations) |
| Alert templates | A link from LibreNMS alerts to the device's Automation tab | [configuration → integrations](docs/configuration.md#integrations) |

## Troubleshooting

| Problem | What to check |
|---|---|
| "No usable Semaphore templates" | The template is in the selected project, and in `SEMAPHORE_ALLOWED_TEMPLATES` if you use one. |
| Run refused: "does not allow overriding --limit" | Enable **Allow override limit** on that template in Semaphore. |
| "No compatible templates for this device" | The template policy's OS/model list doesn't match this device. Check **Settings → Template policies**. |
| Connection test fails | URL and token; HTTPS vs **Allow plain HTTP**; internal CA → set **Internal CA certificate bundle**. |
| Settings changes don't apply | You edited `.env` while UI settings are saved (the UI wins), or config is cached: run `php artisan config:clear`. |
| Job runs on the wrong hosts or none | Inventory host names must match the LibreNMS hostname (or IP, if that's your target field). |

## Development

```sh
composer install --no-interaction --prefer-dist
for suite in tests/*.php; do php -d zend.assertions=1 -d assert.exception=1 "$suite" || exit 1; done
vendor/bin/phpunit --testdox
vendor/bin/phpstan analyse --configuration=phpstan.neon.dist
node tests/js-modules.js && node tests/task-script.js
```

CI runs the same checks. Changes are listed in [CHANGELOG.md](CHANGELOG.md).

## License

GPL-3.0-or-later. See [LICENSE](LICENSE).
