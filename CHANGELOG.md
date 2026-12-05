# Changelog

## v0.1.0

- Initial release of `community/librenms-semaphore` for LibreNMS 26.x.
- Add **Automation** device tab with allowlisted Semaphore template execution (`--limit`), Dry run (`--check`) toggle, Verbose option, typed safety confirmation for upgrade/disruptive templates, live console log polling, task stop, and per-device / project job history.
- Add **Plugins → Semaphore Automation** global page for running playbooks against **LibreNMS Device Groups** with member preview and live log viewer.
- Enforce LibreNMS RBAC: read-write/admin users (`update`) can trigger and stop jobs; read-only users can only inspect history and logs.
- Record all triggered and stopped tasks in LibreNMS **Eventlog** and Semaphore task messages.
- Add opt-in Sanctum-authenticated dynamic Ansible inventory endpoint (`/plugin/semaphore/inventory`) and drop-in `scripts/librenms_inventory.py`.
