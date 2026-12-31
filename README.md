# LibreNMS Semaphore

[![Tests](https://github.com/paulierco/librenms-semaphore/actions/workflows/tests.yml/badge.svg)](https://github.com/paulierco/librenms-semaphore/actions/workflows/tests.yml)
[![Latest release](https://img.shields.io/github/v/release/paulierco/librenms-semaphore)](https://github.com/paulierco/librenms-semaphore/releases)
[![License: GPL-3.0-or-later](https://img.shields.io/badge/license-GPL--3.0--or--later-blue)](LICENSE)

**Run Ansible playbooks on your network devices from inside LibreNMS, and see what changed afterwards.**

This plugin connects [LibreNMS](https://www.librenms.org) to [Semaphore UI](https://semaphoreui.com), a web front end for Ansible. Engineers open a device (or a device group) in LibreNMS, pick a template like *Backup config* or *Firmware upgrade*, and watch it run live. Your existing LibreNMS permissions decide who can run what, on which devices. When the job finishes, the plugin compares the device's state before and after the change, using the monitoring data LibreNMS already collects.

![The Automation tab on a LibreNMS device page](docs/images/device-tab.png)

---

## Why

- **Automation where your devices already are.** No second inventory to keep in sync and no separate tool to log in to. The device page in LibreNMS becomes the place to act on the device.
- **LibreNMS permissions, not a parallel user system.** If a user can edit a device in LibreNMS, they can run automation on it; if not, they can't.
- **Know whether the change worked.** After every real run, a *Change impact* card shows firmware before → after, ports that went down, new alerts, lost LLDP neighbours, LACP and PSU changes, and the config diff from Oxidized.
- **Guard rails for real networks.** Typed confirmation, maintenance windows, device locks, pre-flight checks and optional change approvals.

> Developed and used in production by a network operations team, mainly with Alcatel-Lucent OmniSwitch (AOS6/AOS7). It works with any device Ansible can manage. Read the [security model](docs/security-model.md) before pointing it at production equipment.

## Screenshots

**Change impact after a run**, next to the live console:

![Change impact card and live console](docs/images/change-impact.png)

**Group runner**: run a template on a LibreNMS Device Group, or on a canary first:

![Group runner](docs/images/group-runner.png)

Dark mode follows the LibreNMS theme ([screenshot](docs/images/dark-mode.png)).

## How it works

```mermaid
flowchart LR
    U[Engineer] -->|Device page / group runner| L[LibreNMS + this plugin]
    L -->|Checks LibreNMS permissions,<br/>locks, maintenance, approvals| L
    L -->|Starts template with --limit| S[Semaphore UI]
    S -->|ansible-playbook| D[(Network devices)]
    S -->|Live log| L
    L -.->|Optional: dynamic inventory| S
    D -->|SNMP polling| L
    L -->|Before/after snapshot<br/>= Change impact| U
```

1. The plugin checks permissions and safety rules, takes a snapshot of each device's state from LibreNMS, and starts the Semaphore template, limited to the selected devices.
2. Semaphore runs Ansible; the plugin streams the output into the LibreNMS page.
3. When the job ends and LibreNMS has polled the devices again, the plugin compares the new state with the snapshot and shows the result.

Nothing is installed on your network devices, and Semaphore stays the place where playbooks, inventories and credentials live.

---

## Contents

1. [Features](#features)
2. [Requirements](#requirements)
3. [Installation](#installation)
4. [Preparing Semaphore templates](#preparing-semaphore-templates)
5. [Using the plugin](#using-the-plugin)
6. [Who can do what](#who-can-do-what)
7. [Safety features](#safety-features)
8. [Optional integrations](#optional-integrations)
9. [Troubleshooting](#troubleshooting)
10. [Contributing](#contributing)

Full settings reference: **[docs/configuration.md](docs/configuration.md)**

## Features

- **Automation tab on every device.** The templates that fit that device, run with one click, live output.
- **Group runner.** Run a template across a LibreNMS Device Group (all members, a selection, or a single canary first) or a filtered list of devices.
- **Live console.** Colours, search, `PLAY RECAP` summary, full screen, copy/download, stop.
- **Change impact.** Automatic before/after comparison from LibreNMS data after every real run, with an Impact badge in job history.
- **Job history** per device and per project, with re-run using the same parameters.
- **Guard rails:** typed confirmation, maintenance windows, device locks, pre-flight checks, optional change approvals and change tickets.
- **Settings in the LibreNMS UI.** No `.env` editing needed; the API token is stored encrypted.
- **Optional extras:** rolling deployments in waves, firmware compliance, Semaphore project management, a dynamic Ansible inventory fed from LibreNMS, and Oxidized / ServiceNow / Nautobot integration.

## Requirements

| Component | Version |
|---|---|
| LibreNMS | 26.x (tested on 26.12.0) |
| PHP | 8.2 or newer (tested up to 8.5) |
| Semaphore UI | A running instance with an API token |

## Installation

### 1. Semaphore UI

Skip this if you already have Semaphore. For a quick lab setup with Docker Compose (tested with Semaphore v2.20):

```yaml
services:
  semaphore:
    image: semaphoreui/semaphore:v2.20.26   # pin the version you test with
    restart: unless-stopped
    ports:
      - "3000:3000"
    environment:
      SEMAPHORE_DB_DIALECT: sqlite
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

Start it with `docker compose up -d`. If you use a host folder instead of a named volume, give it to the container's user first: `chown -R 1001:0 <folder>`. Then, in Semaphore, create a project and your templates, and create an API token under **User profile → API tokens**.

This example serves plain HTTP. The plugin requires HTTPS unless you enable **Allow plain HTTP**, so either put Semaphore behind a TLS reverse proxy (e.g. Nginx) or enable that setting for a lab. With a **self-signed or internal-CA certificate**, set **Internal CA certificate bundle** in the plugin settings to the certificate file (e.g. `/etc/ssl/semaphore/semaphore.crt`); its SANs must include the host name or IP you put in the base URL.

### 2. The plugin

Run these as the `librenms` user (not root) from `/opt/librenms`:

```sh
./scripts/composer_wrapper.php config --global repositories.librenms-semaphore git https://github.com/paulierco/librenms-semaphore.git
./lnms plugin:add community/librenms-semaphore 1.2.0
php artisan migrate --force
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

### 4. Background tasks

Rolling deployments and the automatic Change impact check run in the background through the LibreNMS scheduler (`semaphore:rollout-tick`, every minute). The standard LibreNMS cron already runs the scheduler, so nothing extra is needed unless you've disabled it.

### Upgrading

```sh
./lnms plugin:add community/librenms-semaphore <new-version>
php artisan migrate --force
php artisan view:clear && php artisan config:clear && php artisan route:clear
```

See [CHANGELOG.md](CHANGELOG.md) for what changed in each release.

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
- **Ad-hoc devices**, filtered by OS, location or name.

The same page holds recent jobs, schedules, activity, rolling deployments, firmware compliance and approvals.

### The console

Colour output, search, auto-scroll, font size, resizable or full-screen view, copy and download the log, stop the task, and a `PLAY RECAP` table where clicking a host filters its output. After a successful run you can trigger a LibreNMS rediscovery of the device. If the plugin created a maintenance window, you can end it from here.

### Change impact

After every real (non-dry-run) job, the plugin waits until LibreNMS has polled the devices again, then compares their state with a snapshot taken just before the job:

| Check | Example |
|---|---|
| Firmware | `8.10.94.R04 → 8.10.107.R01` |
| Ports up, with the names of ports that went down | `46 → 45`, *Ports down after change: 1/1/31* |
| Critical alerts, LLDP neighbours, LACP members, PSUs, stack members | new alerts, lost neighbours, members down |
| Config (with Oxidized) | *Config changed: 6 lines — view diff* |

The result shows as a card in the console and as an **Impact** badge (passed, warnings, failed, pending, inconclusive) in job history. A device that is still unreachable when the wait time runs out (default 30 minutes) is marked **failed**. It also works if nobody keeps the page open. Dry runs are never checked. **Re-validate now** runs the comparison again on demand. Settings: `SEMAPHORE_AUTO_VALIDATION` and `SEMAPHORE_VALIDATION_TIMEOUT_MINUTES`.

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
| Oxidized | Config backups before/after changes, config diff in Change impact, backup-age pre-flight check | [configuration → integrations](docs/configuration.md#integrations) |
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
| `validate.php` warns about "extra migrations" | Expected: these are the plugin's own database tables (`2026_12_*` migrations). Safe to ignore. |
| Change impact stays "pending" | LibreNMS hasn't polled the device since the job ended, or the scheduler isn't running (check the LibreNMS cron). |

## Contributing

Bug reports, ideas and pull requests are welcome. Please read [CONTRIBUTING.md](CONTRIBUTING.md) first.

```sh
composer install --no-interaction --prefer-dist
for suite in tests/*.php; do php -d zend.assertions=1 -d assert.exception=1 "$suite" || exit 1; done
vendor/bin/phpunit --testdox
vendor/bin/phpstan analyse --configuration=phpstan.neon.dist
node tests/js-modules.js && node tests/task-script.js
```

CI runs the same checks on PHP 8.2, 8.3, 8.4 and 8.5. Security issues: please report them privately as described in [SECURITY.md](SECURITY.md), not as public issues.

## License

GPL-3.0-or-later, the same license as LibreNMS. See [LICENSE](LICENSE).
