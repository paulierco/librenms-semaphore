# Changelog

## v0.2.0

- Add Semaphore-style **Template Cards** on the device Automation tab with live search, vendor/OS matching badges, last-run status badges, and one-click **Quick dry run** (`--check --diff`).
- Add dynamic **Survey Variables (`survey_vars`)** rendering (string, integer, enum dropdown, secret) with strict server-side validation against each template's schema.
- Add **Advanced run options** (`--diff`, `--tags`, `--skip-tags`, and `git_branch` override) to both device and group runners.
- Upgrade the live console viewer with safe **colored ANSI** output (green `ok`, yellow `changed`, red `failed`, cyan `skipping`), **in-log search**, **Auto-scroll** toggle, live elapsed timer, and **Download `.log`** endpoint.
- Add one-click **Re-run** buttons, live status filter pills (**All**, **Running**, **Success**, **Failed**), and text search on job history tables.
- Add a **Schedules** tab showing Semaphore cron schedules with read-write **Pause / Resume** toggles and LibreNMS Eventlog audit entries.
- Add **Multi-Project** support (`SEMAPHORE_PROJECT_ID=1,2,3` or `auto`) with a project switcher dropdown on both device and global pages.

## v0.1.0

- Initial release of `community/librenms-semaphore` for LibreNMS 26.x.
- Add **Automation** device tab with allowlisted Semaphore template execution (`--limit`), Dry run (`--check`) toggle, Verbose option, typed safety confirmation for upgrade/disruptive templates, live console log polling, task stop, and per-device / project job history.
- Add **Plugins → Semaphore Automation** global page for running playbooks against **LibreNMS Device Groups** with member preview and live log viewer.
- Enforce LibreNMS RBAC: read-write/admin users (`update`) can trigger and stop jobs; read-only users can only inspect history and logs.
- Record all triggered and stopped tasks in LibreNMS **Eventlog** and Semaphore task messages.
- Add opt-in Sanctum-authenticated dynamic Ansible inventory endpoint (`/plugin/semaphore/inventory`) and drop-in `scripts/librenms_inventory.py`.
