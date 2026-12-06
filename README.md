# LibreNMS Semaphore

A LibreNMS plugin that integrates **Ansible** via **Semaphore UI**—letting you run switch upgrades, config backups, and maintenance playbooks directly from a device's **Automation** tab or across **LibreNMS Device Groups**, with live console log streaming, RBAC, audit logging, and an opt-in Ansible dynamic inventory feed.

## Features

- **Device `Automation` tab:** KPI summary strip (**Recent runs**, **Success rate**, **Failed**, **Running now**, **Active schedules**), **Semaphore Views** filter pills, Semaphore-style template cards with live search, OS matching, **Template Inspector** (linked repo/inventory/env + per-template history), dynamic **Survey Variables (`survey_vars`)**, **Dry run (`--check`)**, **Diff (`--diff`)**, **Tags / Skip tags**, **Git branch override**, colored ANSI live console logs with **Ansible `PLAY RECAP` per-host summary table**, search & `.log` download, one-click **Force LibreNMS discovery** after successful upgrades, **Full Parameter Replay** on Re-run, **Activity** audit events tab, and **Schedules** management with human-readable cron & next-run countdowns.
- **Multi-project support:** Configure a single project (`SEMAPHORE_PROJECT_ID=1`), multiple projects (`1,2,3`), or `auto` to switch projects right from LibreNMS.
- **Auto-Maintenance Mode (Silence Alerts):** Pick `15m`, `30m`, `60m`, or `2h` right on the Run form to automatically schedule a native LibreNMS Maintenance Window (`alert_schedule`) for the targeted switch or group before launching an upgrade or reboot.
- **LibreNMS Device Group & Ad-Hoc Switch Runner (`Plugins → Semaphore Automation`):** Pick any authorized LibreNMS Device Group with the **Selective / Canary Host Picker** (*Select all / None / Pick 1 canary*), or switch to **Ad-hoc Switches** to filter switches by **OS**, **Location**, or search and run a playbook on any ad-hoc selection.
- **Full Semaphore Project & Template Management (CRUD):** Create, edit, clone, and delete **Task Templates** (with Survey Variables builder, auto-enabled `--limit` override, and emergency **Stop all running tasks**), **Views**, **Repositories**, **Inventories** (including one-click **Sync from LibreNMS** to push any Device Group as a static INI inventory), **Variable Groups**, **Webhook Integrations** (including webhook URL **Aliases**, **Matchers**, and **Extracted Values**), **Remote Runners** (pause/resume/delete), write-only **Key Store** entries, **Project Team / Roles** (with Semaphore user picker), **Project Settings** (`max_parallel_tasks` & alerts), **Create / Restore Project from Backup JSON**, **Global Semaphore Users & API Tokens**, and **Task Delete** directly inside LibreNMS (read-write/admin only, logged to LibreNMS Eventlog, can be locked down via `SEMAPHORE_MANAGE_PROJECT=false` / `SEMAPHORE_MANAGE_USERS=false`).
- **Schedules, Activity & Project Info:** Create, pause/resume, and delete Semaphore cron schedules with human-readable next-run previews, browse project **Activity** audit events, inspect repositories/inventories/variable group names/key store types/webhook integrations/Semaphore version & runner health (never secrets), download admin-only **Project Backup JSON** snapshots, and auto-refresh job history when tasks finish.
- **Opt-in Overview Card & Alert Template Link:** Enable `SEMAPHORE_OVERVIEW_PANEL=true` for a compact last-job status card on the device Overview page, or include `@includeIf('semaphore::alerts.device-action', ['alert' => $alert, 'html' => true])` in LibreNMS alert templates.
- **Role-based access control (RBAC):**
  - **Read-write / admin** users (`update` permission on the device/group) can trigger and stop Ansible jobs.
  - **Read-only** users can view job history and console logs, but cannot execute or stop tasks.
- **Safety guardrails:**
  - Optional template ID allowlist (`SEMAPHORE_ALLOWED_TEMPLATES`).
  - Typed confirmation prompt (type the hostname or group name) for templates matching disruptive keywords like `upgrade`, `firmware`, `reboot`, `reload` (bypassed automatically in Dry run mode).
  - CSRF protection, strict Ansible target host validation, and zero shell execution in PHP.
  - Every triggered or stopped task is logged in LibreNMS **Eventlog** and tagged in Semaphore's task message (`[LibreNMS:<username>]`).
- **Dynamic Ansible Inventory endpoint (`/plugin/semaphore/inventory`):** Opt-in Sanctum-authenticated JSON feed that exports authorized LibreNMS devices, management IPs (`ansible_host`), `ansible_network_os` (`routeros`, `aos`, `ios`, `eos`, `junos`, etc.), `os_*` groups, and LibreNMS Device Groups (`group_*`). Includes a drop-in [`scripts/librenms_inventory.py`](scripts/librenms_inventory.py) script.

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

> **Tip:** In each Semaphore Task Template that you want to run per-switch or per-group from LibreNMS, enable **Allow overriding `limit` in task** (or `Prompt` for Limit) in the template settings.

## Install the Plugin in LibreNMS

Run as the `librenms` user (never with `sudo` / `root`) from `/opt/librenms`:

```sh
composer config --global repositories.librenms-semaphore vcs https://github.com/paulierco/librenms-semaphore.git
./lnms plugin:add community/librenms-semaphore 0.10.0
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
| `SEMAPHORE_MANAGE_PROJECT` | `true` | Allow read-write/admin users to create, edit, and delete Semaphore templates, views, repos, inventories, variable groups, integrations, runners, and keys from LibreNMS |
| `SEMAPHORE_MANAGE_USERS` | `true` | Allow read-write/admin users to create/delete global Semaphore users and generate/revoke API tokens from LibreNMS |

## Dynamic Inventory Setup (Optional)

1. Set `SEMAPHORE_INVENTORY_ENABLED=true` in `/opt/librenms/.env` and run `php artisan config:clear`.
2. Create a LibreNMS API token (Sanctum) for a read-only user that has access to the devices you want in Ansible.
3. Place [`scripts/librenms_inventory.py`](scripts/librenms_inventory.py) in your Ansible repo (`chmod +x`), configure a Semaphore **Inventory** of type *File* pointing to it, and set `LIBRENMS_URL` + `LIBRENMS_TOKEN` in the Semaphore Environment.

## Run Tests

```sh
find src config routes tests -name '*.php' -exec php -l {} +
for suite in tests/*.php; do
    php -d zend.assertions=1 -d assert.exception=1 "$suite" || exit 1
done
node tests/task-script.js
```
