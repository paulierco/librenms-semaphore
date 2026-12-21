# Security Model & Limitations

This document describes how `librenms-semaphore` enforces authorization, what guarantees it provides, and the important boundaries operators must understand before running playbooks against production network infrastructure.

## 1. Per-Device Authorization & Ansible `--limit`

Per-device access control checks LibreNMS `Gate` permissions (`device.update` for runs, `device.view` for reads, `configBackupView` for Oxidized diffs) and sends `--limit host1,host2` to Semaphore.

**Important limitations:**
- The plugin **refuses to trigger** any Semaphore template where `task_params.allow_override_limit` is explicitly `false`.
- After `POST /tasks`, the plugin compares the returned task's `limit` against what it sent and requests an immediate stop if they differ.
- However, `--limit` is an Ansible host-selection filter — **not a security sandbox**. Playbooks using `hosts: all`, `delegate_to`, `run_once`, or extra CLI flags can still touch other hosts. Always review templates and playbooks in Semaphore before exposing them to scoped engineers.
- Hostname tokens that match an Ansible inventory *group* name (e.g. `os_*`, `group_*`) could expand to that group in Ansible. Avoid naming LibreNMS devices after inventory groups.

## 2. Dry Run (`--check`) Is Not Guaranteed Safe

Passing `dry_run: true` sets Ansible `--check`. Tasks with `check_mode: false`, `raw`, `command`, or `shell` modules may still execute changes. Only allow dry-run bypass on templates you have reviewed.

## 3. Shared Semaphore Token & RBAC Coupling

- All API calls currently share a single Semaphore bearer token (`SEMAPHORE_TOKEN`). Semaphore's own audit log shows that token's user; the LibreNMS acting user is recorded in the task `message` (`[LibreNMS:<username>]`) and in `semaphore_runs`.
- Use a dedicated, **project-scoped** Semaphore `task_runner` account for normal operation.
- `SEMAPHORE_MANAGE_PROJECT` and `SEMAPHORE_MANAGE_USERS` default to `false`. Enabling `SEMAPHORE_MANAGE_USERS=true` effectively grants LibreNMS `plugin.admin` users Semaphore admin capabilities.

## 4. Change Approvals & ServiceNow Verification

- Change approvals are **fail-closed**: empty `device_ids` are rejected, expired approvals (`expires_at`) are rejected, approvals are bound to the requesting user, and when `params_hash` is recorded it must match the exact execution request.
- When `SEMAPHORE_SERVICENOW_REQUIRE_TICKET=true`, format validation always runs. When `SEMAPHORE_SERVICENOW_URL` and `SEMAPHORE_SERVICENOW_TOKEN` are also configured, `ExecutionOrchestrator` performs **live ServiceNow verification** and fails closed if the ticket is not approved, out of window, or unavailable. Without URL/token, only ticket **format** is validated.

## 5. HTTP Client Hardening

- Authenticated HTTP clients (`SemaphoreClient`, `SettingsService::testConnection()`, ServiceNow verification) disable automatic redirects (`allow_redirects: false`).
- `SettingsService::testConnection()` only reuses the saved Semaphore token when the tested URL exactly matches the saved URL (preventing token exfiltration/SSRF).
- If `SEMAPHORE_CA_BUNDLE` is configured but missing or unreadable, requests fail loudly instead of silently falling back to system CAs.
- Note: Docker Quick Start examples using `http://` are for local lab use only and require `SEMAPHORE_ALLOW_HTTP=true`. Pin a tested Semaphore image version rather than `:latest`.

## 6. Port Actions & Protected Ports

Protected-port detection inspects `ifAlias`/`ifDescr` keywords, which can be modified by anyone with device CLI access. Treat it as a **UX guardrail**, not a hard security boundary.

## 7. Secret Handling & Log Redaction

- Semaphore API tokens are stored encrypted at rest via Laravel `Crypt` and never serialized to non-admin device pages.
- Streamed and exported logs pass through stateful PEM and vendor CLI secret redaction, but regex-based redaction is best-effort — avoid printing raw secrets in playbooks (`no_log: true`).
