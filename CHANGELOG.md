# Changelog

## v1.3.0

Safer runs, approvals that work end to end in the UI, a redesigned overview and settings, and new features: playbook viewer, saved presets, device timeline and notifications.

### Upgrade notes
- **Three new migrations** (`2027_01_01_000021`–`000023`). Run `php artisan migrate --force` after updating.
- **Policy checks now apply to every run path**, including retries, rollouts, rollbacks and port actions. A dry run skips typed confirmation and the maintenance requirement only when the template has *safe dry run* enabled **and** its ID is listed in `SEMAPHORE_SAFE_DRY_RUN_TEMPLATES`.
- **Retry failed** replays the original survey values, tags, skip-tags, diff flag and Git branch. It refuses runs created before this version (their parameters were not recorded) and runs that used a secret survey field.
- **Read-only mode** now blocks every state-changing route. A short, documented allow-list remains: saving settings, stopping tasks, pausing/aborting rollouts, rejecting approvals, and read-only checks.
- **Playbook viewer** is off by default (`SEMAPHORE_PLAYBOOK_VIEWER`) and needs two endpoints on your runner reports service. See `docs/reports-service-playbooks.md`.
- **Notifications** are off until a webhook URL or email recipients are configured in Settings → Notifications.

### Centralised policy guard (Finding A1)
- Added `PolicyGuard`, called from `ExecutionOrchestrator` before any device lock, so OS/model compatibility, `max_parallel_hosts`, the maintenance requirement and typed confirmation are enforced identically for device, group and ad-hoc runs, retries, rollout waves, rollbacks and port actions.
- The orchestrator refuses to run (HTTP 503, `device_metadata_unavailable`) when target device metadata cannot be loaded completely.
- Rollouts: survey values are validated at creation and passed to every wave; the largest wave is checked against `max_parallel_hosts`; the maintenance requirement is re-checked at each wave launch (the rollout pauses if the policy became stricter); the rollback template is checked for compatibility at creation and at rollback time; typed confirmation is captured once at creation (`confirmed_by` / `confirmed_at`) and can no longer be supplied by the client.
- Runs now record `survey` (secret fields are never stored), `tags`, `skip_tags` and `diff` so retries replay them exactly.

### Read-only mode everywhere (Finding A4)
- New `EnsureNotReadOnly` middleware on the whole plugin route group, with an explicit, commented allow-list and a test that fails if any state-changing route is not covered.
- Optional `SEMAPHORE_READ_ONLY_PAUSE_SCHEDULES`: pause active Semaphore schedules when read-only is switched on in the UI and restore exactly those when it is switched off.

### Saved run presets (Finding B2)
- Save a template, targets, survey values, tags and options as a named preset, personal or shared with the team (sharing needs admin). Presets appear in **Quick run** and on the template's **Presets** tab, and always go through the normal Review step, so every check runs again. A preset is never an approval.
- New table `semaphore_run_presets` (migration `2027_01_01_000022`).

### Dark-mode contrast
- Raised the dark-mode muted text colour so secondary labels reach at least 4.5:1 contrast on cards, stripes and empty states.


### Outbound Notifications (Option B — Finding B3)
- Added queued webhook & email notifications stored in the new `semaphore_notifications` table (migration `2027_01_01_000023`, with `down()`) and delivered asynchronously by `semaphore:rollout-tick` (5 s timeout, `allow_redirects: false`, 3 retries with `30s / 120s / 300s` backoff, then `failed`).
- Treated webhook URLs as credentials: encrypted at rest in DB, never echoed back in the Settings form (masked preview + clear checkbox), kept when left blank, and Diagnostics displays only the host.
- Added replay protection: sends `X-Semaphore-Timestamp` (unix seconds) and signs `"<timestamp>.<body>"` in `X-Semaphore-Signature: sha256=…` (receivers should reject timestamps older than 5 minutes).
- Added delivery log retention (`SEMAPHORE_NOTIFICATIONS_RETENTION_DAYS`, default `30`): `semaphore:rollout-tick` deletes `sent`/`failed` rows older than the retention window while preserving `pending` rows.
- Excluded manually stopped runs (`status = 'stopped'`) from `run_failed` notifications (only `error`/`failed` emit `run_failed`).
- Added **Settings → Notifications** supporting payload presets (`generic`, `slack`, `teams`), email recipients via LibreNMS mail settings, per-event checkboxes (`approval_requested`, `approval_decided`, `run_failed`, `change_impact_failed`, `rollout_paused`, `rollout_completed`, `run_lost`), and a **Send test notification** button (blocked in read-only mode).
- Strict payload allow-list & redaction: only `event`, `time`, `template`, `targets`, `actor`, `status`, `url`, and `detail` (redacted, capped at 200 chars) are emitted — never survey values, tokens, secrets, or task output.
- Added the last 20 notification deliveries and secret configured status (`configured` / `not set`) to **Settings → Diagnostics**.

### Device Automation Timeline (Finding B4)
- Added read-only `DeviceTimelineService` and `GET /plugin/semaphore/device/{device}/timeline` (`SemaphoreTimelineController`) aggregating runs (with Change impact status), maintenance windows, approvals, rollout waves, and active locks with type filtering (`?type=run|approval|rollout|maintenance|lock|all`). Reads existing tables only; no new migrations or writes.

### Template Detail Page & Read-Only Playbook Viewer (Findings B1, C4)
- **Playbook viewer (`SEMAPHORE_PLAYBOOK_VIEWER`, default `false`):** Added `PlaybookViewerService` extending the hardened runner Reports service contract (`GET /playbooks/tree?repo=<id>` and `GET /playbooks/file?repo=<id>&path=<relpath>`). Enforces path traversal blocking, extension allowlist (`.yml`, `.yaml`, `.j2`, `.cfg`, `.ini`, `.md`, `.txt`), secret deny-list (`*vault*`, `*.key`, `*.pem`, `id_*`, `.env`, `*secret*`), `$ANSIBLE_VAULT;` content blocking, 256 KB cap, and hint-only operation detection.
- **Template detail page (`/plugin/semaphore/templates/{template}`):** Added `SemaphorePlaybookController` and `resources/views/templates/show.blade.php` with **Overview**, **Playbook**, **Run history**, and **Presets** tabs.
- **Safe YAML highlighter (`resources/js/yaml-highlight.js`):** Pure DOM tokenizer with line numbers and zero `innerHTML`.
- **Server contract docs:** Added `docs/reports-service-playbooks.md` specifying the authoritative server-side contract for `GET /playbooks/tree` and `GET /playbooks/file` (noting plugin checks are defence-in-depth only).

### UI v2: Overview, Sectioned Settings & Accessibility (Findings C1, C3, C5)
- **Global Overview (C1):** Added Semaphore version display in the connection pill, a responsive two-column layout (`.sem-overview-grid`) with a **Needs attention** card (change impact failures, approvals waiting for you, paused rollouts, `lost` runs) and a **Quick run** card placeholder for saved presets. Below `1500px` viewport width, **Needs attention** and **Quick run** move above the jobs table at full width so the table is not squeezed.
- **Sectioned Settings (C3):** Split `settings-panel.blade.php` into left-navigation sections (**Connection**, **Safety & UI**, **Maintenance & inventory**, **Template policies**, **Roles & access**, **Diagnostics**) via `resources/js/settings-nav.js` with URL-hash sync, **Unsaved changes** badge + `beforeunload` warning, searchable Template policies table, LibreNMS user dropdown picker for RBAC roles, and a redacted **Diagnostics** panel with plain-HTTP-safe **Copy diagnostics** and scheduler heartbeat (`semaphore.last_rollout_tick_at`). The Settings nav approvals badge now reuses `ChangeApprovalService::waitingCountForApprover()` so it excludes self-requested, expired, already-voted, and ineligible requests.
- **Accessibility & polish (C5):** Added `resources/js/ui-a11y.js` (`ArrowLeft`/`ArrowRight`/`Home`/`End` keyboard navigation on `[role=tablist]` and plain-HTTP clipboard copy fallback), `.sem-icon-btn` 44px touch targets, `overflow-x:auto` table wrappers, and visible dark-mode focus rings.

### Approval Request UI & Review Step (Findings A2, C2)
- **Review step before execution:** Added read-only `POST /plugin/semaphore/evaluate` and modular `resources/js/review-step.js` displaying a **Template → Targets → Options → Review** stepper, plain-language summary sentence (using survey labels), and a two-column checklist (**Compatible**, **Pre-flight**, **Device free**, **Maintenance**, **Approval**, **Change impact**). Offers **Back**, **Dry run first**, **Request approval**, and **Run**.
- **In-UI approval requests & execution:** Templates requiring approval now show an inline **Request approval** form (required reason, optional/required change ticket, read-only parameter snapshot). The Approvals tab (`resources/js/approvals.js`) adds an expandable **What will run** summary and a **Run approved change** button bound to the exact approved parameters (including an inline typed-confirmation input when the template also has `requires_confirm`, still enforced server-side by `PolicyGuard`), plus an **Approvals waiting for you: N** banner on the overview (counting only non-expired requests where the user is an eligible approver). `POST /plugin/semaphore/evaluate` now matches `PolicyGuard`'s exact dry-run bypass rule and `AutomationRbacService` run check.
- **Read-only lock peek:** Added `DeviceLockService::activeLocksFor()` strictly for the Review-step preview (acquisition remains fail-closed), and allow-listed `semaphore.evaluate` in `EnsureNotReadOnly::ALLOW_LIST`.
- **Expired run ordering:** `RunRecordStore::findExpiredOpenNonRolloutRuns()` now orders by `last_checked_at ASC` (NULLs first) instead of `created_at DESC` so runs checked longest ago are picked first.

### Performance & Data Integrity
- **Read-only task results endpoint:** `GET /plugin/semaphore/tasks/{task}/results` no longer writes `device_results` on read; explicit persistence now uses `POST /plugin/semaphore/tasks/{task}/results/persist`.
- **Cached plugin settings:** `SettingsService::loadRawDbSettings()` now caches raw DB overrides under `semaphore.settings` for 300s and clears the cache on `save()` and `resetToEnv()`.
- **Batched list visibility checks:** Added `TaskAuthorizationService::visibleDeviceIdMap()` / `canViewFromVisibleMap()` and switched `changeReport`, `approvals.index`, `rollouts.index`, and `plans.index` away from per-row device permission queries (eliminating N+1 queries).
- **Atomic firmware import:** Wrapped `SemaphoreFirmwareController::import()` in `DB::transaction()` so a failing row rolls back the entire import.
- **Abandoned open runs marked `lost` (verified with Semaphore first, hourly re-check):** Before marking an open run older than 24 hours as `lost`, `semaphore:rollout-tick` queries Semaphore (`404` → `lost` + release locks; terminal → normal `finalizeTerminalRun()`; still `running`/`waiting` → leave run & locks untouched, log warning once, and re-check at most once per hour including legacy-touched runs; unreachable/error → change nothing this tick).
- **Already-down devices in Change impact:** Devices that were already unreachable before a run time out as `inconclusive` (*Device was already unreachable before the change*) instead of `failed`.

### Resilient Live Console Polling (Finding A3)
- Extracted console polling into `resources/js/task-poller.js` (served via `semaphore.asset`) with Node unit tests.
- Added generation/`activeTaskId` guards after every `await` so stale responses from a previously opened task cannot overwrite the active console, plus an in-flight guard so `retryNow()` and `pollIfVisible()` never overlap a pending request.
- Transient network/5xx errors keep existing console text, show a compact inline retry banner with a **Retry now** button, and retry with exponential backoff (`2 s`, `4 s`, `8 s`, `16 s`, capped at `30 s` + jitter; reset on success).
- Session expiry (`401`/`419`, redirect, or non-JSON/HTML response) stops polling and displays a clear reload notice.

### Read-only mode follow-ups
- Updated `SEMAPHORE_READ_ONLY_PAUSE_SCHEDULES` docs to state it pauses all active Semaphore schedules in configured projects (including ones created directly in Semaphore) and only triggers when read-only is enabled via the UI (not `.env`).
- Pause/restore now retains unprocessed/failed schedule IDs across errors and displays warnings on the Settings page (`semaphore_settings_warn`).

### Public release preparation
- **README:** rewritten for a public audience, with screenshots (device tab, Change impact, group runner, dark mode), a "how it works" diagram, upgrade steps and a Change impact section.
- **License:** `LICENSE` now contains the full GPL-3.0 text, so GitHub and Packagist detect it correctly.
- **GitHub templates:** bug report and feature request forms, plus a pull request checklist.
- **Removed dead code:** the unused `public/js/semaphore-core.js`, `src/DTO/ExecutionResult.php` and the `SEMAPHORE_EXPERIMENTAL_MODULES` setting (it was never read), with the test that only covered them.
- **Install docs fixed after a clean install test** (LibreNMS 26.12.0, PHP 8.5, Semaphore v2.20.26): the Docker example uses `sqlite` (current Semaphore rejects `bolt`) and a pinned image, notes the container's UID 1001 for host folders, explains self-signed certificates, uses LibreNMS's `./scripts/composer_wrapper.php` instead of a global Composer, and adds a troubleshooting row for the harmless `validate.php` "extra migrations" warning.
- **CI:** also runs on PHP 8.5.
- **Docs:** the validation timeout description now matches the behaviour (unreachable devices fail, stale ones are inconclusive), and the runner reports file names are documented.

## v1.2.0

### Automatic Change Impact Summary (PR #39)

Every real (non-dry-run) single-device, group, or ad-hoc job now automatically compares each switch's LibreNMS health before and after the run and displays a **Change impact** card in the console and a small **Impact** badge (`passed`, `warnings`, `failed`, `pending`, or `inconclusive`) in job history.

**What you will see:**
- After a real job finishes, the run starts as `pending` while LibreNMS completes a fresh poll after the task's end time, even if you close the browser mid-run (checked every minute by the LibreNMS scheduler). Dry runs are never validated.
- Each switch gets a compact card showing firmware before → after, ports up before → after with exact names of any ports that went down (e.g. `Ports down after change: 1/1/12, 1/1/31`), new critical alerts, lost LLDP neighbours, LACP members up/down, PSU/stack changes, and (when Oxidized auto-backup is configured) an expandable inline config diff.
- Switches that are rebooting (`status = 0`) stay `pending` until they recover and poll; if a switch is still unreachable when the timeout expires (default 30 min), validation marks it **failed** (*Unreachable after change*). Switches that stay up without a fresh poll are marked **inconclusive**. You can always click **Re-validate now** in the console to run an immediate check.
- **Disabling / tuning:** Set `SEMAPHORE_AUTO_VALIDATION=false` in `/opt/librenms/.env` to turn off automatic background checks without rolling back, or adjust `SEMAPHORE_VALIDATION_TIMEOUT_MINUTES` (default `30`, range `5–180`).
- **Upgrade note:** Includes two new database migrations (`2026_12_30_000019`, `2026_12_30_000020`); run `php artisan migrate --force` when upgrading.

**Technical details:**
- Added `PostRunValidationService` with a shared `finalizeTerminalRun()` path reused by `SemaphoreTaskController` (`show` / `stop`) and `semaphore:rollout-tick` (bounded to 20 runs and 10 Semaphore API calls per tick, round-robined via `last_checked_at`, stopping and logging once after 24h, never overwriting `limit_violation`, `ambiguous_timeout`, or `failed_trigger` while still releasing their locks on terminal/stop).
- Extended `DeviceStateSnapshotService` with batched up-port `ifName` lists (`ports_down` capped at 50 per device with total count), real `lacp_down` measurement, `psu_failed`/`psu_total` checks, `devices.status`/`last_ping` reachability checks, and an amber `warn` / `validation_warnings` tier.
- Added modular `resources/js/change-impact.js` (strict `textContent` rendering, dark-mode tokens in `resources/views/hooks/styles.blade.php`), scoped job-history row stripes to the Status cell, and added `tests/Unit/PostRunValidationFlowTest.php` plus Node tests in `tests/js-modules.js` and `tests/task-script.js`.
- Refreshed README and moved the full settings reference to `docs/configuration.md` (PR #38).

## v1.1.1

### UI Refresh & Shared Stylesheet Consolidation (PR #37)
- **Unified Shared Stylesheet:** Replaced duplicated inline `<style>` blocks across `device/tabs/semaphore.blade.php`, `global/index.blade.php`, `settings-panel.blade.php`, and the unused `shared-styles.blade.php` with a single design-token stylesheet partial (`resources/views/hooks/styles.blade.php`).
- **Refreshed Components:** Updated the device Automation tab, global Automation page, and `kpi-strip.blade.php` to use the unified design tokens and refreshed UI components.
- **Tests:** Updated `tests/p3-hardening.php` to assert styles against `resources/views/hooks/styles.blade.php`.

## v1.1.0

### Security Hardening, Rollout-Bound Approvals, Hardened Reports Client, Real SQLite E2E Tests, CI PHPUnit/PHPStan & Modular Frontend JS
- **Authoritative Approval Risk & Validation:** `SemaphoreApprovalController::store()` and `SemaphoreEcosystemController::createAiProposal()` now derive `risk_level` and `required_approvals` exclusively from `TemplatePolicyService::resolveEffectivePolicy()` (ignoring client-supplied `risk_level`). `ChangeApprovalService::resolveRequestMetadata()` returns HTTP 422 listing any unauthorized device IDs instead of silently dropping them, validates `change_ticket` format, and `createRequest()` rejects invalid risk strings and enforces minimum 2 approvals for `critical` policies.
- **Rollout-Bound Approvals (`plan_hash` + Single Atomic Claim `in_use`):** Added migration `2026_12_08_000018_add_rollout_binding_to_semaphore_approvals.php` (`approval_type`, `plan_hash`, `rollout_id`). `SemaphoreRolloutController::preview()` exposes canonical `plan_hash`, and `store()` reads `approval_id` and `change_ticket`. `RolloutService::create()` validates and atomically claims `approval_type='rollout'` approvals once (`approved` → `in_use` linked to `rollout_id`, refreshing TTL to `SEMAPHORE_ROLLOUT_APPROVAL_TTL_HOURS`). Waves verify `validateClaimedRolloutApproval()` against `rollout_id` + `plan_hash` + device subset (blocking cross-mode & multi-rollout replay), rollbacks re-verify owner permissions, and completion/abort closes the approval (`executed` / `cancelled`).
- **Hardened Reports API Integration (`ReportService`):** Extracted `src/Services/ReportService.php` enforcing HTTPS via `SemaphoreClient::validatedBaseUrl()` (inheriting scheme from `SEMAPHORE_URL`), `allow_redirects => false` + 3xx rejection, fail-closed `SEMAPHORE_CA_BUNDLE`, response byte-size cap (`SEMAPHORE_REPORTS_MAX_BYTES`, default 5 MiB), strict host-scoped filename allowlist, per-device view scoping in `SemaphoreReportController`, and secret redaction on `.txt`/`.log` reports.
- **Real In-Memory SQLite E2E Suite, PHPUnit & PHPStan in CI:** Added `tests/Unit/ApprovalAndRolloutFlowTest.php` (runs all 18 migrations on SQLite `:memory:` and exercises real approval override, 2-approver critical execution/replay/tamper, 3-wave rollout with `plan_hash` claim & completion, IP-mode binary `devices.ip` authz, and `LimitMismatchException` lock/status retention) and `tests/Unit/ReportServiceTest.php` (fake HTTP security suite). Enabled `vendor/bin/phpunit` and `vendor/bin/phpstan` (level 5 across all of `src/` with baseline) in `.github/workflows/tests.yml`. Renamed `tests/round3-e2e.php` to `tests/approval-hash-contract.php`.
- **Modular Frontend JS Assets:** Extracted `console-controls.js` (also eliminating `innerHTML` on fullscreen toggle), `console-highlight.js`, `adhoc-table.js`, and `report-viewer.js` into `resources/js/` (`-335` lines from `task-script.blade.php`), served via allowlisted cacheable `SemaphoreAssetController` (`GET /plugin/semaphore/assets/{file}`), with dedicated Node unit tests in `tests/js-modules.js`.

## v1.0.6

### UI Enhancement: Inline Edit for Saved Template Policies
- Added an **Edit** button next to **Remove** on every row in **Section 6. Explicit Template Risk & OS/Model Compatibility Policies** (`resources/views/hooks/settings-panel.blade.php`), wired via event delegation in a flex toolbar.
- Clicking **Edit** pre-fills the policy form (including `project_id`, `template_id`, `risk_level`, `supported_os`, `supported_models`, `max_parallel_hosts`, and requirement checkboxes), updates the button to **Update Template Policy #N**, and provides a **Cancel edit** button.

## v1.0.5

### UI Cleanup: Remove Per-Device Plain HTTP Banner & Refine Label
- Removed the `Plain HTTP — token unencrypted` warning badge from the device Automation tab and global Automation page headers (the option remains documented in Plugin Settings).
- Updated the `SEMAPHORE_ALLOW_HTTP` checkbox label in Settings from `lab/internal only` to `internal only`.

## v1.0.4

### UX Polish: Security Warning Badges, Actionable Empty States, Muted Env Labels & Cleaner Navigation
- **Security Warning Badges:** Added amber header badges for `Plain HTTP — token unencrypted` and `Read-Only Mode` on both the global Automation page and device Automation tab.
- **Actionable Empty State:** Replaced `"No allowlisted Semaphore templates were found"` with clear guidance mentioning `SEMAPHORE_ALLOWED_TEMPLATES` and Semaphore's **Allow override limit** setting (plus an Settings link for admins).
- **Honest Empty/Unconfigured States:** Device tab collapses 5 zero-value KPI tiles into one line when there are no runs yet; `"Firmware compliance (0%)"` shows `(not configured)` when no policies exist; `"Active schedules 0 / 0"` now reads `"0 active of 0"`.
- **Settings Page Polish:** Styled env var names in labels as muted grey monospace instead of red, removed internal spec numbers (`(3.9 & 3.10)`, `(3.7)`), and switched checkbox lists to a clean single-column layout.
- **Header & Filter Cleanup:** Renamed `"Device Group Runner"` to `"Automation"`, hid the dynamic inventory URL from non-admins, and shortened the cut-off filter placeholder to `"Filter jobs…"`.

## v1.0.3

### Round-3 Final Fixes: Canonical Approval Hash Parity, Non-AI Approval Endpoint, Raw Binary IP Key & `limit_violation` Ordering
- **Approval Hash Parity (`createRequest` == `ExecutionOrchestrator`):** Removed `targets` (hostnames) from `ChangeApprovalService::computeCanonicalParamsHash()` so hashes bind immutable sorted `device_ids`, and normalized `survey` values (trim strings, cast scalars to canonical string, drop empty/null optional entries) identically on both creation and execution.
- **Standard Approval Request Endpoint:** Added `POST /plugin/semaphore/approvals` (`SemaphoreApprovalController::store()`) with `read_only_mode`, `device.update`, and `validateSurveyVars()` checks so engineers can request approvals without using `/ai/proposals`.
- **Binary IP Map Key Fix:** `TaskAuthorizationService::userAllowsLimitTokens()` now keys the device lookup map with `$dev->getRawOriginal('ip')` (falling back to `@inet_pton((string) $dev->ip)`), matching packed binary `inet_pton()` lookup keys even when LibreNMS's `getIpAttribute()` accessor converts IPs to text.
- **Preserve `limit_violation` Status:** In `ExecutionOrchestrator`, `markSubmitted()` is now called *before* `markAmbiguousTimeout($recordId)` when handling `LimitMismatchException`, and violations are logged via `AuditLogger::recordResourceChange()` instead of `recordMaintenanceCleanup()`.

## v1.0.2

### UI Fix: Settings Page Checkbox Label Wrapping & Grid Alignment
- Fixed `.sem-set-check` in `resources/views/hooks/settings-panel.blade.php` from `display: flex` (which broke inline `<code>`/`<strong>` tags into vertical columns) to block-level layout with hanging checkbox alignment.
- Placed checkbox groups in full-width responsive `.sem-set-checks-grid` rows with `align-items: start` on `.sem-set-grid` for clean alignment across Sections 1–5.

## v1.0.1

### Round-2 Security Review Fixes: Canonical Approval Binding & Expiry, Fail-Closed `--limit`, Multi-Wave Rollout Approvals & Binary IP Lookup
- **Real Approval Binding & Expiry:** Added migration `2026_12_08_000017_add_params_hash_expiry_to_semaphore_approvals.php` (`params_hash`, `expires_at`). `ChangeApprovalService::computeCanonicalParamsHash()` sorts `device_ids`, `targets`, and `survey` keys; `createRequest()` persists both fields; `validateApprovedRecord()` and `claimApproved()` now fail closed when either is missing, expired, or mismatched.
- **Fail-Closed `--limit` & `LimitMismatchException`:** Missing `task_params` is now **denied** (`allowLimit` requires explicit `allow_override_limit: true`). Empty returned `limit` triggers a task re-fetch and throws `LimitMismatchException` if still missing or mismatched. `ExecutionOrchestrator` catches `LimitMismatchException`, keeps device locks and maintenance windows active, records the task ID, marks `ambiguous_timeout`, and reports whether the stop request succeeded.
- **Rollout Approvals & Tickets End-to-End:** `RolloutStore` persists and hydrates `approval_id`, `change_ticket`, and `plan_hash` columns. `RolloutService` computes `plan_hash`, reads those columns directly, and passes `consumeApproval: false` on `ExecutionRequest` so a single rollout approval covers all waves without breaking wave 2+.
- **Binary IP Target Lookup:** `TaskAuthorizationService::userAllowsLimitTokens()` now uses `inet_pton()` when `SEMAPHORE_TARGET_FIELD=ip` and queries only the configured field (no mixed `orWhereIn`).
- **Pre-release Note:** Marked GitHub `v1.0.0` release as pre-release until these round-2 fixes landed.

## v1.0.0

### Phase 5: Shared Styles, Modular JS Core & Production Readiness
- **Shared Light/Dark CSS Partial:** Added `resources/views/hooks/shared-styles.blade.php` unifying CSS variables, status badges, `.dark .sem-pill-err`, and `.sem-members-box`.
- **Reusable Frontend Core Asset:** Added `public/js/semaphore-core.js` (`window.SemaphoreCore`) providing `copyText()` (plain-HTTP fallback), `fetchJson()` (419/HTML aware), and `confirm()` with zero `innerHTML`.
- **Production Hardening Milestone Complete:** Consolidates P0–P3 security fixes (`v0.32.0`–`v0.35.0`), `--limit`/approval/ServiceNow/SSRF hardening (`v0.36.0`), rollout approvals & live owner re-checks (`v0.37.0`), zero runtime DDL (`v0.38.0`), PHPUnit/PHPStan scaffolding (`v0.39.0`), and `ExecutionResult` DTO + `experimental_modules` flag (`v0.40.0`).

## v0.40.0

### Phase 4: Typed `ExecutionResult` DTO & Experimental Modules Feature Flag
- **Typed `ExecutionResult` DTO:** Added `src/DTO/ExecutionResult.php` (`success()` / `failure()` / `toArray()`) as the typed contract for `ExecutionOrchestrator` callers (replacing ad-hoc `JsonResponse` inspection).
- **Experimental Modules Flag:** Added `SEMAPHORE_EXPERIMENTAL_MODULES` (default `false`) in `config/semaphore.php` to gate non-core experimental subsystems (AI proposals, NAC campaigns, Nautobot enrichment, Prometheus metrics).

## v0.39.0

### Phase 3: PHPUnit, PHPStan & Composer Metadata
- **PHPUnit & PHPStan Scaffolding:** Added `phpunit.xml`, `phpstan.neon.dist` (level 5 starting baseline), `tests/bootstrap.php`, and behavioral unit tests under `tests/Unit/SecurityModelTest.php`.
- **Composer Metadata:** Added `ext-json`, `require-dev` (`phpunit/phpunit`, `phpstan/phpstan`), `autoload-dev`, `scripts` (`test`, `analyse`, `lint`), and `support` links to `composer.json`.

## v0.38.0

### Phase 2: Migrations as Sole Schema Source of Truth
- **Removed Runtime DDL From All 10 Services:** Eliminated every `Schema::create()` and `Schema::table()` call from `ChangeApprovalService`, `RunRecordStore`, `RolloutStore`, `DeviceLockService`, `FirmwarePolicyStore`, `TemplatePolicyStore`, `SiteCalendarService`, `ImmutablePlanService`, `AutomationRbacService`, and `ConfigComplianceService`.
- **Read-Only Table Checks:** `ensureTable()` now performs only a cached `Schema::hasTable()` check and logs a clear `"table missing — run php artisan migrate"` warning when a table is absent, preserving fail-closed behavior for locks, approvals, rollouts, and run records.

## v0.37.0

### Phase 1: Rollout Approvals, Change Tickets & Live Owner Permission Re-Checks
- **Rollout Approval & Ticket Columns:** Added migration `2026_12_08_000016_add_approval_ticket_to_semaphore_rollouts.php` adding nullable `approval_id`, `change_ticket`, and `plan_hash` columns.
- **Propagate Tickets & Approvals to Waves:** `RolloutService::launchWave()` and `triggerRollback()` now pass `change_ticket` and `approval_id` from rollout configuration into `ExecutionRequest`.
- **Live Owner Permission Re-Check:** Before launching each wave, `RolloutService::launchWave()` verifies the owner account still exists, is enabled, and retains `device.update` on every device in the wave (failing closed and pausing the rollout if revoked or unavailable).

## v0.36.0

### Security Model Hardening: `--limit` Enforcement, Bound Approvals, `testConnection` SSRF Fix, Live ServiceNow Gate & HTTP Client Hardening
- **Enforce `allow_override_limit` & Post-Submit Limit Verification:** `TaskService::templates()` exposes `allowLimit` from `task_params.allow_override_limit`. `TaskService::trigger()` refuses templates where `allow_override_limit` is `false`, and stops the task immediately if Semaphore returns a different non-empty `limit` than requested.
- **Hardened Change Approvals:** `ChangeApprovalService::validateApprovedRecord()` now fails closed on empty `device_ids`, rejects expired `expires_at` approvals, binds consumption to the requester (`requester_user_id`), and verifies the canonical `params_hash` computed by `ExecutionOrchestrator`.
- **Prevent Saved Token Exfiltration in `testConnection()`:** `SettingsService::testConnection()` only reuses the stored Semaphore API token when the tested URL exactly matches the saved URL, applies `SEMAPHORE_CA_BUNDLE` (failing loudly if unreadable), and disables redirects.
- **Live ServiceNow Verification & Query Injection Defense:** When `SEMAPHORE_SERVICENOW_URL` and `SEMAPHORE_SERVICENOW_TOKEN` are configured, `ExecutionOrchestrator` runs live `verifyServiceNowTicket()` and fails closed. Ticket strings are validated against strict `/\A[A-Z0-9-]{3,40}\z/` regardless of admin regex, HTTPS is enforced via `SemaphoreClient::validatedBaseUrl()`, and redirects are disabled.
- **HTTP Client Hardening:** `SemaphoreClient` disables automatic redirects (`allow_redirects: false`) and throws loudly when `SEMAPHORE_CA_BUNDLE` is configured but missing or unreadable.
- **Settings & AuthZ Fixes:** Fixed `viewData()` to stop calling `env('SEMAPHORE_TOKEN')` at runtime (safe under `config:cache`) and defaulted `manage_project`/`manage_users` fallbacks to `false`. Enforced `read_only_mode` on `createAiProposal` and `ingestAuditTask`; required `canManageTask()` (`device.update`) on `ingestAuditTask`. Batched `userAllowsLimitTokens()` with `whereIn` and added `SEMAPHORE_TARGET_FIELD=ip` support.
- **Documentation:** Added `docs/security-model.md` covering `--limit` limitations, `--check` dry-run caveats, shared Semaphore token tradeoffs, approval/ServiceNow behavior, HTTP hardening, and protected-port UX boundaries.

## v0.35.0

### P3 Performance, Device Tab Focus, Accessibility, Dark Mode & Governance Docs (Resolves #21, #26, #27, #28, #29, #31, #32)
- **Live Log Cache Bounding (#21):** `TaskService::taskWithOutput()` caps cached output arrays (`max($cap * 2, 10000)` lines) and coalesces active task polls for 2s to prevent Redis/DB bloat on large Ansible runs.
- **Shared Device-Tab Styling & Dark Mode (#26):** Added `.dark .sem-pill-err` and `.sem-members-box` styles to `device/tabs/semaphore.blade.php` so pre-flight reports and error pills render cleanly in light and dark modes.
- **Focused Device Automation Tab (#27):** Moved the `Project info` sub-tab behind `@if($canManage)` so non-admin engineers see a focused device automation view without project-wide administration clutter.
- **Accessibility Improvements (#28):** Added `aria-label` and `aria-controls` on the device tablist, moved the refresh icon button out of `role="tablist"` with `aria-label`, added `aria-label` on the history search input, and linked generated survey `<label for>` to `<input id>` elements.
- **Governance & Permission Documentation (#32):** Added `SECURITY.md`, `CONTRIBUTING.md`, and a Permission Matrix table in `README.md`.
- **Tracking & Roadmap Notes (#29, #31):** Documented follow-up testing/PHPUnit roadmap and confirmed all P0–P3 hardening milestones are released and covered by regression suites.

## v0.34.0

### P2 Device Scoping, Injection Defense, Lock/Calendar Fail-Closed, Migrations, UX & CI Hardening (Resolves #9, #10, #16, #17, #18, #20, #23, #24, #25, #30)
- **Jinja Injection Defense (#9):** `SemaphorePolicy` now rejects `{{`, `{%`, and `{#` template delimiters in non-secret string survey variable values.
- **Device Scoping & Oxidized Diff Redaction (#10):** Added `TaskAuthorizationService::canViewDeviceIds()` and enforced it on `plans`, `approvals`, `rollouts`, and `changeReport` listings. `oxidizedDiff` and `evidenceReport` now enforce `configBackupView` and redact diffs via `SemaphorePolicy::redactSensitiveOutput()`.
- **Ambiguous Submission Handling (#16):** `ExecutionOrchestrator` treats HTTP `502`/`503`/`504` and missing/`0` task IDs after 2xx POST as ambiguous (`ambiguous_timeout`, HTTP `504`), keeping device locks and maintenance windows active for safe reconciliation.
- **Lock Backend Health (#17):** `DeviceLockService::health()` now flags non-shared cache drivers (`file`, `array`, `null`, `none`) as `degraded`.
- **Site Calendar Fail-Closed (#18):** Moved `checkWaveSiteCalendars()` into `RolloutService::launchWave()` so `approveNextWave()` and `retryFailedWave()` enforce site calendars too, and changed exception handling to fail closed.
- **Migration Index & Unique Idempotency Key (#20):** Added idempotent migration `2026_12_08_000015_ensure_semaphore_runs_indexes.php` creating missing columns, `semaphore_runs_run_uuid_idx`, and unique `semaphore_runs_idemp_uniq`.
- **Confirmations, Safe Fetch & Plain-HTTP Clipboard (#23, #24, #25):** Added confirmations on rollout (`approve`/`skip`/`rollback`/`abort`), approval (`approve`/`reject`), and firmware campaign launches (showing targets, canary, wave sizes, soak, maintenance). Added `semFetchJson()` (handles 419/HTML responses without `SyntaxError`), global `runInFlight` guard against duplicate runs, and `semCopyText()` with `<textarea>` + `execCommand('copy')` fallback plus a Copy button on the new API token box.
- **CI Least-Privilege Permissions (#30):** Added `permissions: contents: read` to `.github/workflows/tests.yml` and `.github/workflows/release-check.yml`.

## v0.33.0

### P1 Core Correctness, Secret Redaction, Read-Only Mode & Rollout/Lock Reliability (Resolves #8, #11, #12, #13, #14, #15, #19, #22)
- **Fix Empty Task Output Across All Consumers (#19):** `TaskService::taskWithOutput()` now returns the joined plain-text `'output'` key alongside `'lines'`, fixing structured results, retry-failed, compliance audit ingest, incident evidence bundles, and HTML/PDF evidence reports.
- **Stateful PEM & Vendor CLI Secret Redaction (#11):** Added `SemaphorePolicy::redactSensitiveLine()` to redact multi-line PEM private key blocks across streamed lines and extended `redactSensitiveOutput()` with Cisco/Arista/Junos/FortiOS/RouterOS CLI patterns (`enable secret`, `snmp-server community`, `username ... secret`, `encrypted-password`, `set password`). Removed the overbroad "zero secret exposure" claim from `README.md`.
- **Centralized Emergency Read-Only Mode (#8):** Added `read_only_mode` guard to `ExecutionOrchestrator::execute()`, `SemaphoreManageController`, and `SemaphoreRolloutController` (permitting only `pause` and `abort` during an incident freeze).
- **Approval Voting Race & AI Proposal Key Mismatch (#12):** Wrapped `ChangeApprovalService::approve()` and `reject()` in `DB::transaction()` + `lockForUpdate()` with conditional `WHERE status='pending'`, and fixed `SemaphoreEcosystemController` to pass `requester_user_id`, `requester_username`, `risk_level`, `target_summary`, and `payload`.
- **Rollout Lock Release & Scheduler Concurrency (#13, #14):** `RolloutService::advance()` now marks wave/rollback runs terminal and releases `DeviceLockService` leases immediately upon completion. `RolloutStore::claimWaveTransition()` refuses to overwrite `paused`/`aborted`/`completed` rollouts, added `updateIfActive()`, increased orphan `submitting` timeout to 300s, and added `->onOneServer()` to `semaphore:rollout-tick`.
- **Fresh-Poll Rollout Validation (#15):** `RolloutService::runWavePostflight()` now selects `last_polled`, and `DeviceStateSnapshotService::compareSnapshots()` fails closed when a device from the before-snapshot is missing from the after-snapshot.
- **Template Editor Data-Loss Fixes (#22):** `task-script.blade.php` now resets the form before editing, reads `tpl.allowBranch`, tracks override flags, and preserves `enum` survey variables with `description` and `values`.

## v0.32.0

### P0 Security & Authorization Hardening (Resolves #1 – #7)
- **Admin-Only Semaphore Management (#1, #5):** Gated all project/resource/user/token CRUD endpoints in `SemaphoreManageController` and `SemaphoreTaskController::projectBackup()` behind `plugin.admin` instead of `device.update`. Changed `SEMAPHORE_MANAGE_PROJECT` and `SEMAPHORE_MANAGE_USERS` defaults to `false`.
- **Stop Token & Global User Leaks on Device Page (#2):** `TaskService::projectInfo()` now omits `secretStorages`, `allUsers`, and `apiTokens` unless explicitly requested by a `plugin.admin` with `manage_users=true`. Device tab Blade now serializes only minimal `safeProjectInfo` (repository/inventory/environment names & IDs).
- **Enforce Server-Side Change Approvals (#3):** `SemaphoreTaskController` no longer trusts client-supplied `approval_id` or sets `approval_state='approved'`. Added `ChangeApprovalService::validateApprovedRecord()`, `claimApproved()`, and `releaseClaim()`. `ExecutionOrchestrator` now verifies approval status, project, template, and device scope server-side, atomically claims approvals to prevent replay, and marks them `executed` upon submission.
- **Enforce Granular RBAC & ServiceNow Ticket Rules (#4):** Wired `SEMAPHORE_RBAC_ENABLED` (`AutomationRbacService::evaluate()` + `actionForRiskLevel()`) and `SEMAPHORE_SERVICENOW_REQUIRE_TICKET` (`ChangeApprovalService::validateTicketFormat()`) directly into `ExecutionOrchestrator::execute()`.
- **Harden Per-Port Automation (#6):** `SemaphoreComplianceController::runPortAction()` now resolves template safety policy, enforces OS/model compatibility, blocks non-`read_only` templates disguised under read-only port actions on protected ports, enforces typed confirmation, and enforces LibreNMS maintenance checks.
- **Harden Rollout Actions (#7):** `SemaphoreRolloutController::runAction()` now verifies `update` permission on every device in the rollout (`TaskAuthorizationService::userAllowsAllDeviceIds()`). `RolloutService::approveNextWave()` enforces separation of duties (creator cannot self-approve) and RBAC `approve_changes`, and `launchWave()` attributes runs to the acting user.

## v0.31.0

### NAC Rollout Campaigns, Campaign Auto-Pause Guards, Change Evidence Reports, Failure Classification & Delegated Operations
- **NAC Rollout Campaigns (2.2 #8):** Added `NacCampaignService` (`GET /plugin/semaphore/nac/campaign`) classifying fleet ports into `eligible_access_ports`, `already_compliant`, `pending_configuration`, `excluded_vlans`, `lag_members`, `infrastructure_links`, and `manual_review`, plus `evaluatePostNacHealth()` monitoring authentication success rate, MAB fallback, RADIUS failures, unexpected VLANs, and disappeared endpoints.
- **Automatic Campaign Pause Conditions (2.2 #9):** Added `CampaignGuardService` evaluating configurable campaign thresholds (>5% failure rate, multiple failures at the same site, auth failure spike, lost redundant link, critical site alert, or unavailable monitoring data).
- **Standardized Change Evidence Report (2.2 #10):** Added `GET /plugin/semaphore/tasks/{task}/evidence-report` rendering a printable HTML/PDF audit report with change reference, engineer/approval, before/after state, Oxidized config diffs, failure classification summary, timeline, and recovery actions.
- **Automatic Failure Classification (2.2 #11):** Added `FailureClassifierService` grouping recurring failures across 8 actionable categories (`device_unavailable`, `authentication_failure`, `unsupported_version`, `insufficient_storage`, `unexpected_configuration`, `timeout`, `post_validation_failure`, `dependency_unavailable`).
- **Delegated Operations Interface (2.2 #12):** Added a 3-mode workspace switcher in `resources/views/global/index.blade.php` cleanly separating **Run automation**, **Deployment campaigns**, and **Administration**.

## v0.30.0

### Immutable Execution Plans & Firmware Campaign Management
- **Immutable Execution Plan Snapshots & Drift Detection (2.2 #6):** Added `semaphore_execution_plans` migration, `ImmutablePlanService`, and `SemaphorePlanController` (`GET /plugin/semaphore/plans`, `POST /plugin/semaphore/plans`, `POST /plugin/semaphore/plans/{plan}/verify`) freezing a versioned SHA-256 snapshot of all 9 material change elements (selected devices, inventory, playbook version, git commit, template config, non-secret variables, deployment waves, approval info, maintenance window). Any post-approval drift triggers `HTTP 409 Conflict` with `reapproval_required: true` and exact `changed_fields`.
- **Firmware Campaign Management (2.2 #7):** Added `FirmwareCampaignService` (`GET /plugin/semaphore/firmware/campaigns`) aggregating per-platform firmware campaigns (Total / Completed / Failed / Pending / % Complete) with target release, hardware compatibility patterns, required intermediate upgrades, storage & checksum readiness, maintenance window policy, failure categories, estimated completion time, remaining site count, and rollback readiness.

## v0.29.0

### Explicit Network Outcome States & Deployment Simulation / Impact Preview
- **Task Success vs. Network Success (5-State Outcome Model):** Extended `DeviceStateSnapshotService` with interface error-delta checks (`ifInErrors + ifOutErrors`), authentication service checks, and explicit 5-state outcome classification (`execution_successful`, `validation_pending` when awaiting a fresh post-reboot LibreNMS poll, `validation_successful`, `validation_failed`, and `manual_investigation_required`). Persisted to `semaphore_runs.validation_state`.
- **Deployment Simulation & Impact Preview:** Added `TopologyPlannerService::buildImpactSummary()` wired into `POST /plugin/semaphore/rollouts/preview` and `rollouts-pane.blade.php` — displaying selected devices, locations, core/distribution/access counts, redundant pairs, single-uplink devices, potentially affected endpoints (`ports_fdb` / active ports), estimated duration, missing recent Oxidized backups, and expandable per-wave operational impact panels.

## v0.28.0

### Rollout Completeness Invariant, Redundancy Hierarchy & Operational Safety Profiles
- **Mandatory Rollout Plan Completeness Invariant (Bug Fix):** Removed the silent `waveIdx > 200` break in `TopologyPlannerService::buildPlan()` that could omit devices on large wave-size-1 rollouts. Plans now scale up to `max_waves` (default `2000`), throw an explicit `InvalidArgumentException` if `max_waves` is exceeded with unplanned devices, return full `accounting` (`requested_device_ids`, `planned_device_ids`, `excluded_device_ids`, `unplanned_device_ids`, `duplicate_device_ids`, `exclusion_reasons`), and are double-checked by `RolloutService::create()`.
- **Redundancy Relationship Hierarchy with Source & Confidence:** Upgraded `TopologyPlannerService` to classify redundant pairs across 4 tiers (`admin_defined` [high] via `SEMAPHORE_REDUNDANT_PAIRS` / `explicit_pairs` > `nautobot` [high] virtual chassis & redundancy groups > `discovered_network` [medium] LLDP/CDP peers & shared dual-homed children > `hostname_inference` [low] supporting `-a/-b`, `01/02`, `primary/secondary`, `active/standby`) and surface source + confidence in the rollout preview UI.
- **Selectable Operational Safety Profiles:** Added `OperationalProfileService` (`SEMAPHORE_PROFILE`) with 5 standardized presets (`development`, `read_only_diagnostics`, `standard_production`, `critical_infrastructure`, `ot_production`) plus `custom`, applied automatically in `SettingsService::hydrateConfig()`.

## v0.27.0

### Configuration Compliance, Per-Port Automation, Live ServiceNow Verification, Prometheus Metrics & Change Reports
- **Network Configuration Compliance Engine (4.1):** Added `semaphore_config_compliance` migration, `ConfigComplianceService`, and `SemaphoreComplianceController` (`GET /plugin/semaphore/compliance/report`, `POST /plugin/semaphore/compliance/ingest/{task}`) tracking fleet & per-rule compliance across NTP, Syslog, RADIUS, TACACS+, SNMPv3, 802.1X, MAC auth, LLDP, Loop protection, Management ACLs, VLAN trunks, and STP.
- **Per-Port Automation with Infrastructure Protection (4.2):** Added `PortAutomationService` (`POST /plugin/semaphore/device/{device}/port/{port}/run`) supporting diagnostics, transceiver/cable tests, 802.1X, auth reset, PoE reset, VLAN change, and port toggle while strictly protecting uplinks, trunks, LACP/Port-Channel members, LLDP neighbor links, and management interfaces from unsafe modifications.
- **Live ServiceNow Approval Verification:** Added `ChangeApprovalService::verifyServiceNowTicket()` (`POST /plugin/semaphore/servicenow/verify`) explicitly distinguishing regex format validation from live ServiceNow verification (approval state, Scheduled/Implement lifecycle, active change window `[start_date, end_date]`, and target CI authorization).
- **Prometheus Metrics Endpoint:** Added `GET /plugin/semaphore/metrics` exposing `librenms_semaphore_runs_total`, `librenms_semaphore_rollouts_total`, `librenms_semaphore_device_locks_active`, and `librenms_semaphore_firmware_policies_total` in Prometheus text exposition format.
- **CSV & Printable HTML/PDF Change Audit Reports:** Added `GET /plugin/semaphore/reports/changes?format=csv|html|json` with spreadsheet formula-injection protection and print-to-PDF styling.

## v0.26.0

### Cross-Plugin Ecosystem Integration & Human-in-the-Loop AI Proposals (Section 5)
- **Sibling LibreNMS Plugin Links & Nautobot Enrichment:** Added `PluginEcosystemService` and `SemaphoreEcosystemController` (`GET /plugin/semaphore/ecosystem/device/{device}`) generating contextual verification & recovery links for `librenms-graylog` (post-change error window), `librenms-akvorado` (traffic recovery), `librenms-nautobot` (intended config + optional REST role/site/config_context lookup via `SEMAPHORE_NAUTOBOT_URL` / `SEMAPHORE_NAUTOBOT_TOKEN`), `librenms-webssh` (emergency CLI recovery), `librenms-mtr` (post-change connectivity trace), and `librenms-ai`.
- **Human-in-the-Loop AI Remediation Proposals:** Added `POST /plugin/semaphore/ai/proposals` allowing `librenms-ai` to recommend a predefined, allowlisted Semaphore template and prepare its parameters + incident rationale, while strictly forbidding autonomous execution — every proposal creates a pending human approval request in `ChangeApprovalService`.
- **Unified Incident Evidence Bundle:** Added `GET /plugin/semaphore/tasks/{task}/evidence` combining canonical run metadata (`run_uuid`, `git_ref`, `change_ticket`, `approval_state`), structured per-device Ansible results, pre/post-flight validation diffs, Oxidized baseline/post-change revisions, and contextual cross-plugin verification links.

## v0.25.0

### Multi-Stage Upgrades, Site-Level Change Calendars & Persistent Background Controller (4.8 – 4.10)
- **Multi-Stage Firmware Upgrade Paths (4.8):** Added `FirmwareComplianceService::buildMultiStagePlan()` (`GET /plugin/semaphore/firmware/plan/{device}`) generating explicit 3- or 4-stage firmware upgrade plans (Hardware & Bootloader check → Intermediate approved release when required → Target approved release → Final compliance verification) with independent success criteria and recovery actions per stage.
- **Site-Level Change Calendars (4.9):** Added `semaphore_site_calendars` migration, `SiteCalendarService`, and `SemaphoreCalendarController` (`/plugin/semaphore/calendars`) supporting site-local IANA timezones, allowed maintenance days & overnight hours, blackout periods / regional holidays, per-site & global concurrency caps, critical infrastructure restrictions, and audited emergency change overrides. Enforced automatically before launching rollout waves.
- **Persistent Background Deployment Controller (4.10):** Added `SemaphoreRolloutTickCommand` (`php artisan semaphore:rollout-tick`) auto-scheduled every minute via `SemaphoreServiceProvider` (`SEMAPHORE_BACKGROUND_ROLLOUTS=true`, `withoutOverlapping(5)`). Rolling deployments now advance, soak, validate, and reconcile interrupted `submitting` waves automatically even when no browser is open or after a web server restart.

## v0.24.0

### Network Intelligence, Oxidized Integration, Structured Results & Firmware Lifecycle (4.3 – 4.7)
- **Structured Ansible Per-Device Results & Retry-Failed-Only (4.3):** Added `StructuredResultService` (`GET /plugin/semaphore/tasks/{task}/results`) parsing `LIBRENMS_SEMAPHORE_RESULT: {...}` JSON markers with automatic Ansible `PLAY RECAP` fallback, enriched with LibreNMS before/after firmware versions and post-flight validation verdicts (persisted to `semaphore_runs.device_results`). Added `POST /plugin/semaphore/tasks/{task}/retry-failed` to re-run only failed/unreachable devices.
- **Advanced Network-Specific Pre-Flight Validation (4.4):** Extended `DeviceStateSnapshotService` and `PreflightService` with SNMP poll freshness (`last_polled` age), CPU & memory headroom (`mempools`), power supply redundancy (`sensors`), Cisco stack / Alcatel-Lucent Virtual Chassis member counts (`entPhysical`), and Oxidized configuration backup freshness.
- **Improved Fresh-Poll Post-Flight Validation (4.5):** `DeviceStateSnapshotService::compareSnapshots()` now detects stale pre-reboot LibreNMS polls (`fresh_poll` check), verifies optional `expected_firmware` targets, checks memory utilization, and validates stack/VC member recovery.
- **Oxidized Integration (4.6):** Added `OxidizedService` reusing LibreNMS's native Oxidized deployment (`SEMAPHORE_OXIDIZED_URL` or LibreNMS `oxidized.url`) for backup freshness checks, optional pre/post-change backup triggers (`SEMAPHORE_OXIDIZED_AUTO_BACKUP`), baseline/post-change revision tracking (`semaphore_runs.oxidized_revisions`), and one-click configuration diffs (`GET /plugin/semaphore/tasks/{task}/oxidized-diff`).
- **Firmware Lifecycle Tracking (4.7):** Extended `semaphore_firmware_policies` (`2026_12_08_000011_add_lifecycle_to_semaphore_firmware_policies_table.php`), `FirmwarePolicyStore`, and `FirmwareComplianceService` with `end_of_sale_date`, `end_of_support_date`, `end_of_security_date`, `approved_branches`, `prohibited_versions`, `cve_severity`, `required_intermediate_version` (multi-hop upgrade paths), `min_bootloader_version`, `local_image_location`, and `checksum_verified`.

## v0.23.0

### Rollout State Machine, Firmware Specificity & Persistence Hardening (2.9 – 2.15)
- **Explicit Rollout State Transitions (2.9 — High):** `RolloutService::advance()` now transitions cleanly to the next wave (or completion) when a wave fails within `max_failures` instead of stalling in `running`. Added `skipFailedWave()` (`POST /plugin/semaphore/rollouts/{rollout}/skip`), `abort()` (`POST /plugin/semaphore/rollouts/{rollout}/abort`), UI controls in `rollouts-pane.blade.php`, and explicit `resume()` guards for waves requiring operator intervention.
- **Asynchronous Validated Rollbacks (2.10 — High):** `RolloutService::triggerRollback()` now transitions waves to `rollback_pending → rollback_running` instead of prematurely marking `rolled_back`. `advance()` polls the rollback task in Semaphore and runs post-flight LibreNMS health validation, marking `rolled_back` only when both execution and validation succeed (and `rollback_failed` otherwise).
- **Fail-Closed Missing Post-Flight Validation (2.11 — High):** On non-dry-run waves, a `null` post-flight validation result (missing before-snapshot or capture failure) is now classified as `validation_unavailable` and automatically pauses the rollout instead of silently proceeding.
- **Fail-Closed Run Record Persistence (2.12 — High):** In `ExecutionOrchestrator::execute()`, if `RunRecordStore::createPending()` returns `null` (database unavailable), any newly created maintenance window is immediately cancelled via compensating cleanup, device locks are released, and execution aborts with HTTP `503` before contacting Semaphore.
- **Deterministic Firmware Policy Specificity (2.13 — Medium):** `FirmwareComplianceService::matchPolicy()` now scores every matching policy deterministically regardless of input ordering: exact hardware model match > most specific wildcard/prefix pattern (most literal non-wildcard characters) > OS `*` wildcard fallback.
- **Deduplicated Rollout Device Counters (2.14 — Medium):** Added `RolloutService::computeDeviceCounters()` to compute `completed_devices` and `failed_devices` from deduplicated per-device sets across waves so retrying a failed wave never double-counts devices, and a successful retry clears recovered devices from the failed count.
- **Documentation Sync (2.15 — Medium):** Updated `README.md` to `v0.23.0`, clarified `SEMAPHORE_SAFE_DRY_RUN_TEMPLATES` dry-run bypass rules, and added all `SEMAPHORE_*` configuration variables.

## v0.22.0

### Critical & High Reliability Fixes (2.3 – 2.8)
- **Fail-Closed Pre-flight Enforcement (2.3 — Critical):** Split snapshot capture from enforced pre-flight evaluation in `ExecutionOrchestrator`. When `SEMAPHORE_PREFLIGHT_ENFORCE=true`, exceptions or incomplete target evaluations never bypass enforcement — execution aborts cleanly with HTTP `503`.
- **Ambiguous Timeout Idempotency & Parameter Binding (2.4 — Critical):** `RunRecordStore::findByIdempotencyKey()` now includes `ambiguous_timeout` records, and `ExecutionOrchestrator` binds each idempotency key to a SHA-256 `params_hash` (`2026_12_08_000009_add_idempotency_hash_to_semaphore_runs_table.php`). Retrying after an ambiguous timeout returns HTTP `409 Conflict` with the existing `run_uuid` for reconciliation instead of launching a duplicate task.
- **Unified Rollout Execution via `ExecutionOrchestrator` (2.5 — Critical):** `RolloutService::launchWave()` and `triggerRollback()` now route through `ExecutionOrchestrator::execute(new ExecutionRequest(...))` instead of calling `TaskService::trigger()` directly, ensuring every rolling deployment wave inherits device locks, idempotency, enforced pre-flight, maintenance rollback, and timeout handling.
- **Atomic Rollout Wave Claiming (2.6 — High):** Added `RolloutStore::claimWaveTransition()` using `DB::transaction()` + `lockForUpdate()` for atomic `pending → submitting → running` transitions so concurrent poll/advance requests can never launch duplicate waves.
- **Strict Approved Firmware Lists (2.7 — High):** `FirmwareComplianceService::classifyVersion()` no longer auto-approves versions newer than `approved_version`. Supports explicit comma-separated approved lists and prohibited versions, classifying newer unapproved releases as `unapproved`.
- **Vendor-Aware Firmware Version Comparators (2.8 — High):** Added `FirmwareComplianceService::parseVendorVersion()` and `compareVendorVersions()` preserving Alcatel-Lucent AOS6/AOS7/AOS8 `.R01`/`.R02`/`.R03` revisions (`8.10.93.R01 < 8.10.93.R02`, `6.4.6.440.R01 < 6.4.6.440.R02`), Cisco IOS/IOS-XE/NX-OS builds & maintenance letters, FortiOS, Aruba AOS-CX, and MikroTik RouterOS.

## v0.21.2

### Critical Execution Reservation Fix (2.2)
- **Hold Device Locks Across Full Execution Lifecycle:** Fixed `ExecutionOrchestrator` so device locks are no longer released immediately after Semaphore accepts a task. Locks are now acquired with a renewable execution lease (`SEMAPHORE_LOCK_TTL_SECONDS`, default `1800s` = 30 min) and retained across both active execution and ambiguous timeouts (released immediately only if pre-flight/maintenance fails or Semaphore definitively rejects submission).
- **Lease Renewal & Automatic Terminal Release:** Added `DeviceLockService::renew()` and `RunRecordStore::markTerminalStatus()`. `SemaphoreTaskController::show()` renews the lease on every active poll and automatically releases the lock once Semaphore reports a terminal task state (`success` / `error` / `stopped`), as does `stop()`.

## v0.21.1

### Critical Concurrency Fix (2.1)
- **Fail-Closed Device Concurrency Locking:** Fixed `DeviceLockService` so cache/Redis failures never fail open (`return true`). When the shared cache backend throws, `DeviceLockService` now falls back to a shared `semaphore_device_locks` database table (`2026_12_08_000008_create_semaphore_device_locks_table.php`) and throws `DeviceLockUnavailableException` if neither shared backend is available, rolling back any partial locks.
- **HTTP `503` on Lock Outage & Health Pill:** `ExecutionOrchestrator` now catches `DeviceLockUnavailableException` and aborts execution with HTTP `503 Service Unavailable`. Added `DeviceLockService::health()` and a live **Locks** backend status badge to the Group Runner header.

## v0.21.0

### Offline-Importable Firmware Management & Compliance Module (Section 7)
- **Approved Firmware & Vulnerability Matrix:** Added `semaphore_firmware_policies` migration, `FirmwarePolicyStore`, `FirmwareComplianceService`, and `SemaphoreFirmwareController` supporting per-OS and per-hardware-model approved versions, minimum supported versions, image filename + SHA-256 checksums, and CVE/advisory notes.
- **Offline JSON/CSV Import & Export:** Designed for air-gapped / restricted-internet LibreNMS environments — import approved firmware & vulnerability catalogs by pasting JSON or CSV (`POST /plugin/semaphore/firmware/import`) and export the active matrix as JSON (`GET /plugin/semaphore/firmware/export`).
- **Firmware Compliance Dashboard & One-Click Rolling Upgrade Campaign:** Added a **Firmware compliance** tab to the Group Runner displaying overall fleet compliance %, Approved / Upgrade Recommended / Unsupported / Unknown counts, per-platform progress bars, a non-compliant/vulnerable device table, and a one-click **Launch Rolling Upgrade Campaign** button wired directly into the Topology-Aware Rolling Deployment engine (`v0.18.0`).

## v0.20.1

### Testing & CI Hardening (Section 10)
- **Inventory Collision Detection:** Added `InventoryBuilder::detectCollisions()` to surface duplicate case-insensitive Ansible host identifiers across LibreNMS devices.
- **Comprehensive P0/P1/P2 Test Matrix:** Added `tests/comprehensive-matrix.php` covering cross-user and cross-project authorization, end-to-end log secret redaction, schedule admin-only enforcement, expired maintenance blocking, mixed-vendor compatibility blocking, inventory collisions, cron edge cases, 15,000-line console output capping, and a 10,000-device inventory scale benchmark.
- **CI & Static Analysis:** Updated `.github/workflows/tests.yml` to lint `database/` migrations alongside `src/`, `config/`, `routes/`, and `tests/`, and added `.github/workflows/codeql.yml` for GitHub CodeQL JavaScript analysis.

## v0.20.0

### Canonical Run Model, Execution Orchestrator & Device Locking (Section 9)
- **Canonical Persistent Automation Run Model:** Expanded `semaphore_runs` (`2026_12_08_000006_expand_semaphore_runs_model_table.php` + auto-upgrade in `RunRecordStore`) with `run_uuid` (UUID v4), `instance_id`, `git_ref`, `change_ticket`, `approval_id`, `approval_state`, `validation_state`, `idempotency_key`, and `duration_seconds`.
- **Typed `ExecutionRequest` DTO & `ExecutionOrchestrator`:** Extracted duplicated execution lifecycle logic out of `SemaphoreTaskController` into `ExecutionOrchestrator` accepting an immutable `ExecutionRequest` DTO, supporting execution idempotency (`X-Idempotency-Key` / `idempotency_key`), pre-execution snapshots, optional pre-flight enforcement, fail-closed maintenance scheduling, and compensating rollback.
- **Per-Device Execution Locking (`DeviceLockService`):** Prevents concurrent conflicting automation submissions against the same switch (returning HTTP `409 Conflict` with busy device IDs) and guarantees atomic rollback of partial locks on conflict.
- **Cache Invalidation Helper:** Added `TaskService::invalidateProjectCaches()` to clear project and template caches after mutations.

## v0.19.0

### Granular Automation RBAC (3.7), Change Approval Workflow (3.8) & Security Guardrails
- **Granular Automation RBAC (3.7):** Added `semaphore_rbac_roles` migration, `AutomationRbacService`, and RBAC role assignment UI in **Semaphore Settings** supporting `noc`, `engineer`, `senior`, and `admin` roles with action-level permissions (`view_jobs`, `run_diagnostics`, `modify_config`, `upgrade_firmware`, `reboot_core`, `edit_templates`, `approve_changes`, `manage_credentials`, `manage_users`) and optional project, OS, site, and max-risk scope restrictions (`SEMAPHORE_RBAC_ENABLED`).
- **Change Approval Queue & ServiceNow Integration (3.8):** Added `semaphore_approvals` migration, `ChangeApprovalService`, `SemaphoreApprovalController`, and an **Approvals** tab in the Group Runner supporting single-approver (`high`) and multi-approver (`critical`) change workflows with separation of duties (requesters cannot self-approve), ServiceNow change-ticket format validation (`CHG0012345`, `SEMAPHORE_SERVICENOW_REQUIRE_TICKET`), and optional ServiceNow work-notes updates (`SEMAPHORE_SERVICENOW_URL`).
- **Section 8 Security Guardrails:** Added emergency **Read-Only Mode** (`SEMAPHORE_READ_ONLY_MODE=true` returns HTTP `423` on all triggers), automatic **Sensitive Log Redaction** (`SEMAPHORE_REDACT_LOGS=true` masks bearer tokens, passwords, API keys, and PEM private keys), and **Internal CA Certificate Bundle** support (`SEMAPHORE_CA_BUNDLE`) in `SemaphoreClient`.

## v0.18.0

### Topology-Aware Automated Rolling Deployments (3.1 & 3.2)
- **Topology-Aware Wave Planner (3.2):** Added `TopologyPlannerService` using LibreNMS LLDP/CDP `links` and `device_relationships` tables to build safe progressive waves with leaf-first ordering (`access` → `distribution` → `core`), anti-affinity protection so redundant core/distribution pairs never run in the same wave, per-site (`location_id`) concurrency caps (`max_per_site`), single-uplink warnings, and automatic extra-approval flags on distribution/core waves.
- **Automated Rolling Deployment Engine (3.1):** Added `semaphore_rollouts` migration, `RolloutStore`, `RolloutService`, and `SemaphoreRolloutController` supporting Canary → Validation Soak → Progressive Waves → Final LibreNMS Rediscovery, automatic pause on failure-threshold or post-flight LibreNMS health validation failure, manual wave approval gates, pause/resume, retry failed wave, and one-click rollback template execution.
- **Rolling Deployments UI Tab:** Added a **Rolling deployments** tab to the Group Runner with live topology wave preview, progress bars, per-wave status badges, and full lifecycle controls.

## v0.17.0

### Explicit Template Risk Classification & Strict OS/Model Compatibility (3.9 & 3.10)
- **Explicit Template Risk Levels (3.9):** Added `semaphore_template_policies` table (`TemplatePolicyStore` + `TemplatePolicyService`) allowing admins to classify each Semaphore template explicitly as `read_only`, `low`, `medium`, `high`, or `critical` with per-template requirements (`require_maintenance`, `require_backup`, `require_approval`, `max_parallel_hosts`) instead of relying solely on template-name keyword heuristics.
- **Strict Device Compatibility Enforcement (3.10):** Admins can define `supported_os` (e.g. `aos7, aos8`) and `supported_models` (e.g. `OS6860, OS6860N, OS6900`) per template via the **Semaphore Settings** form or by pasting a YAML/JSON policy spec. `runDevice()`, `runGroup()`, and `runAdhoc()` block incompatible target devices (e.g. preventing an AOS8 playbook from running on an AOS6 switch) and enforce `max_parallel_hosts` with HTTP `422`.
- **UI Risk & Compatibility Badges:** Template cards and selection metadata now display color-coded risk badges (`Read-only`, `Low`, `Medium`, `High`, `Critical`) alongside supported OS/model tags.

## v0.16.0

### Pre-flight Checks & Automatic Post-flight Validation (3.3 & 3.4)
- **Pre-flight Readiness Report (3.3):** Added `PreflightService` and `POST /plugin/semaphore/preflight` with a **Pre-flight check** button on both the Device Automation tab and Group/Ad-hoc Runner. Evaluates SNMP reachability, optional SSH port 22 probe (`SEMAPHORE_PREFLIGHT_SSH`), available storage (`>= 10%` free), active critical LibreNMS alerts, maintenance window coverage, and existing running Semaphore jobs on the same targets.
- **Per-Template Pre-flight Rules & Optional Enforcement:** Configure per-template required checks via `SEMAPHORE_PREFLIGHT_RULES` (e.g. `2:snmp,ssh,storage,alerts,maintenance,jobs; 1:snmp,jobs`) and optionally hard-block job execution on blockers via `SEMAPHORE_PREFLIGHT_ENFORCE=true`.
- **Automatic Post-flight Validation (3.4):** Added `DeviceStateSnapshotService`, `semaphore_runs` snapshot columns (`before_snapshot`, `after_snapshot`, `validation_result`), and `POST /plugin/semaphore/tasks/{task}/validate`. Automatically captures a pre-execution LibreNMS health snapshot before triggering Semaphore and lets engineers run **Validate after-state** in the console viewer to compare Before vs After metrics (SNMP reachability, firmware version, active up interfaces, LLDP neighbors, LACP members, CPU utilization, and active critical alerts) with Pass/Fail verdicts.

## v0.15.0

### Reliability, Performance & Policy Hardening (2.15 – 2.18)
- **Standards-Compliant Cron Validation, OR Semantics & Timezone (2.15):** `SemaphorePolicy::validateCron()` now enforces strict numeric bounds on all 5-field and 6-field (seconds-prefixed) expressions and validates via `dragonmantank/cron-expression` when installed. `describeCron()` now previews 6-field expressions, uses standard cron DOM/DOW `OR` semantics when both fields are restricted, searches up to 4 years (including Feb 29 leap days), and evaluates next-run times in Semaphore's configured timezone (`SEMAPHORE_SCHEDULE_TIMEZONE`, default `UTC`).
- **Incremental Cursor-Based Console Output & Polling Backoff (2.16):** `TaskService::taskWithOutput()` and `GET /plugin/semaphore/tasks/{task}?after=<line>` now support cursor-based incremental delta retrieval, server-side Laravel Cache buffering (120s for terminal tasks, 1s burst coalescing for running tasks), and configurable line caps (`SEMAPHORE_MAX_LOG_LINES`, default `5000`). The browser console viewer appends incremental lines without rebuilding the full DOM and automatically backs off polling from `2.5s` to `15s` when the tab is hidden (`visibilitychange` resumes immediately).
- **Explicit Degraded-Service Status (2.17):** `TaskService` now tracks sanitized API/permission/connectivity warnings (`warnings()`) across `projects()`, `schedules()`, `views()`, `events()`, and `projectInfo()` instead of silently returning indistinguishable empty arrays. Both the device **Automation** tab and **Group Runner** display an explicit degraded-service warning banner listing any failed API sections (e.g. HTTP 401/403/5xx/unreachable).
- **Git Branch Override & Ref Allowlist Enforcement (2.18):** `TaskService::trigger()` now enforces the template's `allow_override_branch_in_task` flag before forwarding `git_branch`, validates ref syntax against `git-check-ref-format` rules, and supports an optional `SEMAPHORE_ALLOWED_GIT_REFS` allowlist (exact branches, glob patterns like `release/*` or `v*`, and `sha` for 7–40 hex commit pinning; fail-closed on malformed policy). The run form also disables the Git branch input when the selected template does not allow overrides.

## v0.14.0

### Security & Execution Safety Hardening (2.11 – 2.14)
- **Fail-Closed Template Allowlist (2.11 — P0):** `SemaphorePolicy::parseTemplateAllowlist()` now distinguishes between `unrestricted` (empty), `allowlist` (all valid positive IDs), and `invalid` (any malformed token). Misconfigured allowlists now fail closed and deny every template instead of silently permitting all templates.
- **Hardened Ansible Target Validation (2.12 — P0):** `SemaphorePolicy::validateTargetHost()` now rejects reserved Ansible inventory identifiers (`all`, `ungrouped`, `localhost`, loopback/unspecified IPs) and forbids colons `:` in hostnames so Ansible host-pattern syntax (`web:db`, `all[0:5]`) cannot expand targets, while validating and canonicalizing legitimate IPv6 addresses separately.
- **Exact Device-ID Job History Matching (2.13 — P1):** Removed substring matching against task messages in `TaskService::tasksForDevice()` (which previously caused `switch-01` to match `switch-010` / `switch-011`). Now matches by exact `device_id` in persistent `semaphore_runs` records, falling back only to exact `--limit` token equality for external Semaphore runs.
- **Schedule Safety Guards (2.14 — P1):** Restricted Semaphore schedule creation/toggling/deletion to LibreNMS global admins (`plugin.admin`), and blocked unattended cron schedules for disruptive/upgrade templates by default (`SEMAPHORE_ALLOW_DISRUPTIVE_SCHEDULES=false`, and always blocked when `SEMAPHORE_REQUIRE_MAINTENANCE=true`).

## v0.13.0

### Security & Reliability Hardening (2.7 – 2.10)
- **Reviewed Safe Dry-Run Allowlist (2.7):** Dry run (`--check`) no longer automatically bypasses disruptive confirmation or maintenance window requirements, since Ansible playbooks can override check mode. Only templates explicitly listed in `SEMAPHORE_SAFE_DRY_RUN_TEMPLATES` (configurable in **Semaphore Settings**) may bypass those guards during a dry run.
- **Three-State Maintenance Detection (2.8):** `MaintenanceService::deviceMaintenanceState()` now returns `active`, `inactive`, or `unknown` instead of silently collapsing lookup failures into `false`. Disruptive runs (and runs with maintenance exclusion/requirement policies enabled) fail closed with HTTP `503` whenever any target's maintenance state is `unknown`.
- **Strict `selected_device_ids` Validation (2.9):** Malformed scalar, empty, or non-integer `selected_device_ids` payloads in `runGroup()` / `runAdhoc()` now return HTTP `422` via `SemaphorePolicy::parseSelectedDeviceIds()` instead of silently widening a group run to all hosts.
- **Sanitized Error Responses with Correlation IDs (2.10):** Added `ErrorSanitizer` across all controllers, `SemaphoreTab`, and `SemaphoreGlobalController` so internal/upstream/DB exceptions are logged server-side with a `sem-xxxxxxxx` correlation ID while browsers receive sanitized error messages + `correlation_id`.

## v0.12.0

### Security & Reliability Hardening
- **Fail-Closed Maintenance Scheduling (P0):** `MaintenanceService::scheduleForDevices()` now throws on failure instead of silently returning `null`; `SemaphoreTaskController` aborts execution before calling Semaphore, returns HTTP `503`, and logs the aborted attempt to LibreNMS **Eventlog**.
- **Eliminate Orphaned Maintenance Windows (P1):** Distinguishes definitive Semaphore rejections (`SemaphoreHttpException` / `InvalidArgumentException`) from ambiguous network/timeout errors (`SemaphoreTransportException`). On definitive rejection, the newly created LibreNMS `AlertSchedule` is immediately removed via compensating cleanup; on ambiguous timeout, maintenance is preserved and its schedule ID is returned for operator reconciliation.
- **Persistent Run Records (`semaphore_runs`) & Per-Task View/Log Authorization (P0):** Adds a persistent mapping (`semaphore_runs` migration + auto-created table) linking each Semaphore task to its project, requester (`user_id`), target `device_ids`, and maintenance schedule ID. `history()`, `show()`, `download()`, `templateTasks()`, `SemaphoreTab`, and `SemaphoreGlobalController` now filter and authorize every task against the requesting user's per-device `view` permissions.
- **Scoped Task Stop / Delete & Admin-Only Emergency Stop All (P1):** `stop()` and `destroyTask()` now enforce per-task ownership + target device `update` authorization (with optional team-scoped override via `SEMAPHORE_ALLOW_TEAM_TASK_CONTROL=true`, default `false`), and project-wide `stopTemplateTasks()` is restricted strictly to LibreNMS global admins (`plugin.admin`).
- **Ownership & Device-Scope Verification for Ending Maintenance Early (P1):** Replaces the `Semaphore: ` title-prefix check with persistent `semaphore_runs` schedule ownership lookup and per-device `update` verification across every device attached to the `AlertSchedule`.

## v0.11.0

- Add **Live LibreNMS Scheduled Maintenance Status Badges** (`Device::isUnderMaintenance()`) on the device **Automation** tab (`In LibreNMS Maintenance`) and on switch chips (`[maint]`) in the Group and Ad-hoc Runners.
- Add **Maintenance Window Exclusion & Requirement Policies** (configurable in **Overview → Plugins → Semaphore Settings** and per-run):
  - `SEMAPHORE_EXCLUDE_IN_MAINTENANCE`: exclude switches already in an active LibreNMS maintenance window during Group/Ad-hoc runs (also toggleable per-run via **Exclude in-maintenance**).
  - `SEMAPHORE_REQUIRE_MAINTENANCE`: require an active LibreNMS Scheduled Maintenance window (or Auto-Maintenance > 0) before running disruptive/upgrade playbooks (bypassed in Dry run).
  - `SEMAPHORE_AUTO_MAINTENANCE_MINUTES`: set a default Auto-Maintenance duration (`0 / 15 / 30 / 60 / 120m`) pre-selected on Run forms; only schedules new windows for switches not already covered by an active LibreNMS maintenance window.
- Add one-click **End maintenance now** (`POST /plugin/semaphore/maintenance/{schedule}/end`) in the console viewer header when a job that auto-created a LibreNMS maintenance window finishes, so alerting resumes immediately.

## v0.10.1

- Fix **Overview → Plugins → Semaphore Settings** (and **Plugin Admin → Settings**) hook visibility: `PluginManager::call(MenuEntryHook::class)` injects a container-instantiated empty `User` into `authorize(User $user)` instead of the authenticated user, so `Gate::forUser($user)` always evaluated `false`. Now uses `Gate::allows('plugin.admin')` when `$user` is not a persisted user instance.

## v0.10.0

- Add **In-UI Semaphore Settings Page** directly under **Overview → Plugins → Semaphore Settings** (and also via the native **Plugin Admin → Settings** gear icon): configure every `SEMAPHORE_*` option in LibreNMS without editing `.env` or running `config:clear`.
- Store saved settings in LibreNMS's native `plugins.settings` JSON column with the **API Bearer Token encrypted at rest** (`Crypt::encryptString()`, never echoed back in forms) and transparent fallback to `.env` for any unset key.
- Add a live **Test Connection & List Projects** button on the Settings page that checks Semaphore API reachability, shows Semaphore/Ansible versions, and lists clickable project chips to fill in `SEMAPHORE_PROJECT_ID`.
- Add a **Reset to `.env` defaults** action and restrict all settings routes strictly to LibreNMS admins (`plugin.admin`), with Eventlog audit entries on changes.

## v0.9.0

- Add **Webhook Integration Details — Aliases, Matchers & Extracted Values** (`GET/POST/DELETE /api/project/{id}/integrations/{id}/aliases`, `/matchers`, `/values`): click **Configure** on any integration in **Project info** to generate callable webhook URLs (`<SEMAPHORE_URL>/api/integrations/<alias>`), add payload/header matchers, and extract webhook JSON fields into Ansible variables (ideal for LibreNMS Alert Transport → Semaphore auto-remediation).
- Add **Project Runner Pause / Resume & Delete** (`PUT /api/project/{id}/runners/{id}/active`, `DELETE /api/project/{id}/runners/{id}`) right inside **Project info**.
- Add **Global Semaphore User & API Token Management** (`POST/DELETE /api/users`, `GET/POST/DELETE /api/user/tokens`) inside **Project info** (write-only user passwords, one-time `Cache-Control: no-store` token display, Eventlog audit logging, gated by `SEMAPHORE_MANAGE_USERS`, default `true`).

## v0.8.0

- Add **One-Click "Sync LibreNMS → Semaphore Inventory"** (`POST /plugin/semaphore/inventories/sync-group`): push any authorized LibreNMS Device Group (or all devices) directly into Semaphore as a ready-to-run static INI inventory with `ansible_host`, `ansible_network_os`, `os_*`, and `group_*` groups — create new or overwrite existing inventories in one click.
- Add **Semaphore User Picker** (`GET /api/users`) in **Project Team → + Add Team Member** showing a dropdown of available Semaphore users (`name (username)`), falling back gracefully to numeric User ID if the API token isn't a Semaphore global admin.
- Add **One-Click Template Clone** in **Manage templates** to duplicate an existing Task Template (playbook, repository, inventory, variable group, view, flags, and survey variables) into the Create Template form.
- Add **Task Completion Tab-Title Badge & Optional Browser Notification** (`⏳ #105 running` → `✓ #105 success` / `✗ #105 failed`, plus a *Notify when done* checkbox in the console viewer).

## v0.7.0

- Add **Project Settings, Create & Restore** (`PUT /api/project/{id}`, `POST /api/projects`, `POST /api/projects/restore`) inside **Project info** — edit project name, `max_parallel_tasks` (throttle concurrent switch upgrades), and alert settings, create new projects, or restore a project from a Backup JSON snapshot.
- Add **Project Team / Members & Roles** (`GET/POST/PUT/DELETE /api/project/{id}/users`, `GET /api/project/{id}/role`) — view the current API user's Semaphore role, add/remove project members, and switch roles (`owner`, `manager`, `task_runner`, `guest`) inline.
- Add **Webhook Integrations CRUD** (`POST/DELETE /api/project/{id}/integrations`) inside **Project info**.
- Add **Task Delete & Emergency "Stop All Tasks"** (`DELETE /api/project/{id}/tasks/{id}`, `POST /api/project/{id}/templates/{id}/stop_all_tasks`) — clean up old runs from history or halt all running tasks for a template with one click.
- Add **In-Place Edit** for **Repositories, Inventories & Variable Groups** (`PUT /api/project/{id}/repositories/{id}`, `/inventory/{id}`, `/environment/{id}`).
- Add read-only **External Secret Storages** summary (`/api/project/{id}/secret_storages`) in **Project info** (names & types only, zero secrets).

## v0.6.0

- Add **Full Task Template CRUD** directly inside LibreNMS (**Manage templates** tab on both the device Automation tab and the Global page): create, edit, and delete Semaphore Task Templates (name, playbook path, Repository, Inventory, Variable Group, View, Type, `--limit`/`--tags`/`--skip-tags`/`git_branch` override flags, and a dynamic **Survey Variables** builder) with `allow_override_limit` enabled by default.
- Add **Semaphore Views CRUD** (create and delete Views directly from the Manage templates tab).
- Add **Project Resource CRUD** inside **Project info** for read-write/admin users: create and delete **Repositories**, **Inventories** (static INI, static YAML, or file/dynamic script), **Variable Groups** (with JSON validation), and **Key Store** entries (`none`, `login_password`, `ssh` — strictly write-only, private keys and passwords are never echoed back).
- Add `SEMAPHORE_MANAGE_PROJECT` config flag (default `true`; set `false` to lock down management endpoints to run-only mode) and LibreNMS **Eventlog** audit logging for every created, updated, or deleted Semaphore resource.

## v0.5.0

- Add **Ansible `PLAY RECAP` Per-Host Summary Table** above the live console viewer (`Host · ok · changed · unreachable · failed · skipped`); clicking any host filters the console output to that switch.
- Upgrade **Re-run** to perform **Full Parameter Replay** — prefilling `dry_run`, `diff`, `debug`, `--tags`, `--skip-tags`, `git_branch`, and non-secret `survey_vars` back into the runner form (secret survey fields are never echoed).
- Add **Human-Readable Cron & Next-Run Countdown** in the Schedules tab (e.g. `Daily at 02:00 UTC · next in 4h 12m`).
- Add **Ad-Hoc Multi-Switch Picker** (`POST /plugin/semaphore/adhoc/run`) to the Global Runner so you can filter authorized switches by **OS**, **Location**, or search and run playbooks on an ad-hoc selection without creating a LibreNMS Device Group first.
- Add **Semaphore System Info & Runners Health** (`/api/info`, `/api/project/{id}/runners`) to **Project Info** showing Semaphore/Ansible versions and runner online/offline status (without exposing runner tokens).
- Add one-click **Force LibreNMS Discovery** (`POST /plugin/semaphore/device/{device}/rediscover`) right on completed successful device tasks so LibreNMS refreshes OS/firmware details immediately after an upgrade.

## v0.4.0

- Add **Semaphore Views as Template Filter Tabs** (`/api/project/{id}/views`) above the Template Cards so you can filter templates by your Semaphore UI Views alongside search and OS match.
- Add **KPI Summary Strip** at the top of both the device Automation tab and the Group Runner showing **Recent runs**, **Success rate (%)**, **Failed**, **Running now**, and **Active schedules**.
- Add **Per-Template Inspector & Run History** (`GET /plugin/semaphore/templates/{template}/tasks`): click **Inspect** on any Template Card to view its linked Repository, Inventory, Variable Group, Survey Variables, and recent runs for that template with one-click **View log**.
- Add **Project Activity / Audit Events Tab** (`/api/project/{id}/events`) mirroring Semaphore's project Activity feed inside LibreNMS.
- Expand **Project Info** with read-only **Key Store** (names & types only — never private keys or passwords), **Integrations** (webhook names & linked templates), and an admin-only **Download Project Backup (JSON)** button (`GET /plugin/semaphore/backup`, `Cache-Control: no-store`).

## v0.3.0

- Add **Auto-Maintenance Mode** (`Silence alerts: 15m / 30m / 60m / 2h`) on both the device Automation tab and the Group Runner — automatically schedules native LibreNMS Maintenance Windows (`alert_schedule`) for the targeted switch(es) right before running Semaphore upgrades or reboots.
- Add **Selective / Canary Host Picker** in the Group Runner (per-switch checkboxes with *Select all*, *None*, and *Pick 1 canary* buttons) so you can test an upgrade on one switch before rolling out to the full group.
- Add **Live Job History Auto-Refresh** (`GET /plugin/semaphore/history`) that automatically updates the Job History table when a running job completes, plus a live running-jobs banner and manual refresh button.
- Add **Create & Delete Schedules** in the Schedules tab (with friendly cron presets and LibreNMS Eventlog audit logging).
- Add a read-only **Project Info** tab displaying Semaphore repositories (Git URL/branch), inventories, and variable group names (never secrets).
- Add an opt-in **Device Overview** status card (`SEMAPHORE_OVERVIEW_PANEL=true`) and an alert-template partial (`@includeIf('semaphore::alerts.device-action')`) to jump straight from LibreNMS alerts into a device's Automation tab.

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
