<?php

declare(strict_types=1);

return [
    // Server-side Semaphore UI base URL (e.g. https://semaphore.example.net).
    'url' => rtrim((string) env('SEMAPHORE_URL', ''), '/'),
    // Semaphore API bearer token (generated in Semaphore UI -> User Profile -> API Tokens).
    'token' => (string) env('SEMAPHORE_TOKEN', ''),
    // Default Semaphore project ID (single ID like "1", comma-separated "1,2,3", or "auto").
    'project_id' => (string) env('SEMAPHORE_PROJECT_ID', '0'),
    // Plain HTTP is allowed ONLY when explicitly opted in for a trusted lab.
    'allow_http' => (bool) env('SEMAPHORE_ALLOW_HTTP', false),
    // Per-request timeout for Semaphore API calls (clamped 2-30s).
    'timeout_seconds' => (int) env('SEMAPHORE_TIMEOUT_SECONDS', 10),
    // Cache duration for template list metadata (clamped 0-600s).
    'template_cache_seconds' => (int) env('SEMAPHORE_TEMPLATE_CACHE_SECONDS', 60),
    // Register the Automation device tab in LibreNMS 26.x.
    'device_tab' => (bool) env('SEMAPHORE_DEVICE_TAB', true),
    // Optional compact automation status card on the device Overview page.
    'overview_panel' => (bool) env('SEMAPHORE_OVERVIEW_PANEL', false),
    // Optional comma-separated list of allowed Semaphore template IDs (empty = all templates in project).
    'allowed_templates' => (string) env('SEMAPHORE_ALLOWED_TEMPLATES', ''),
    // Template name keywords (comma-separated) that require typing the target name to confirm.
    'confirm_keywords' => (string) env('SEMAPHORE_CONFIRM_KEYWORDS', 'upgrade,firmware,reboot,reload,reset,wipe,factory'),
    // Maximum number of hosts allowed in a single LibreNMS Device Group batch run (clamped 1-200).
    'max_group_hosts' => (int) env('SEMAPHORE_MAX_GROUP_HOSTS', 50),
    // Read-only runner reports API (serves per-switch report/log/baseline files to the task console).
    // SEMAPHORE_REPORTS_URL is optional; when empty the URL is derived from SEMAPHORE_URL host + SEMAPHORE_REPORTS_PORT.
    'reports_api_url' => rtrim((string) env('SEMAPHORE_REPORTS_URL', ''), '/'),
    'reports_api_token' => (string) env('SEMAPHORE_REPORTS_TOKEN', ''),
    'reports_api_port' => (int) env('SEMAPHORE_REPORTS_PORT', 8767),
    'reports_api_timeout_seconds' => (int) env('SEMAPHORE_REPORTS_TIMEOUT_SECONDS', 10),
    'reports_api_max_bytes' => (int) env('SEMAPHORE_REPORTS_MAX_BYTES', 5242880),
    // Read-only playbook viewer backed by the runner reports service (GET /playbooks/tree & /playbooks/file).
    'playbook_viewer' => (bool) env('SEMAPHORE_PLAYBOOK_VIEWER', false),
    // Optional direct link to Semaphore UI in task rows (requires browser reachability).
    'show_direct_link' => (bool) env('SEMAPHORE_SHOW_LINK', true),
    // Opt-in Sanctum-authenticated dynamic Ansible inventory endpoint (/plugin/semaphore/inventory).
    'inventory_enabled' => (bool) env('SEMAPHORE_INVENTORY_ENABLED', false),
    // How LibreNMS device hostnames map to Ansible inventory hostnames: 'hostname' or 'ip'.
    'target_field' => (string) env('SEMAPHORE_TARGET_FIELD', 'hostname'),
    // Allow plugin admins to create, edit, and delete Semaphore templates and project resources from LibreNMS (default false for safety).
    'manage_project' => (bool) env('SEMAPHORE_MANAGE_PROJECT', false),
    // Allow plugin admins to manage global Semaphore users and API tokens from LibreNMS (default false for safety).
    'manage_users' => (bool) env('SEMAPHORE_MANAGE_USERS', false),
    // Default Auto-Maintenance duration in minutes (0, 15, 30, 60, 120) pre-selected on non-dry-run jobs.
    'auto_maintenance_minutes' => (int) env('SEMAPHORE_AUTO_MAINTENANCE_MINUTES', 0),
    // Require an active LibreNMS Scheduled Maintenance window (or Auto-Maintenance > 0) for disruptive/upgrade jobs.
    'require_maintenance' => (bool) env('SEMAPHORE_REQUIRE_MAINTENANCE', false),
    // By default, exclude switches already in an active LibreNMS maintenance window during Group/Ad-hoc runs.
    'exclude_in_maintenance' => (bool) env('SEMAPHORE_EXCLUDE_IN_MAINTENANCE', false),
    // Allow non-admin engineers with update permission on ALL targets of a task to stop/delete another engineer's job or end its maintenance window.
    'allow_team_task_control' => (bool) env('SEMAPHORE_ALLOW_TEAM_TASK_CONTROL', false),
    // Comma-separated template IDs explicitly reviewed as safe for read-only dry-run (--check) bypass of confirmation & maintenance guards.
    'safe_dry_run_templates' => (string) env('SEMAPHORE_SAFE_DRY_RUN_TEMPLATES', ''),
    // Allow creating unattended Semaphore cron schedules for disruptive/upgrade templates (blocked by default).
    'allow_disruptive_schedules' => (bool) env('SEMAPHORE_ALLOW_DISRUPTIVE_SCHEDULES', false),
    // Timezone used by Semaphore for cron schedule evaluation (e.g. UTC, Europe/London, America/New_York).
    'schedule_timezone' => (string) env('SEMAPHORE_SCHEDULE_TIMEZONE', 'UTC'),
    // Maximum console output lines retained/returned per task poll (clamped 100-50000).
    'max_log_lines' => (int) env('SEMAPHORE_MAX_LOG_LINES', 5000),
    // Optional comma-separated allowlist of permitted Git branch/tag patterns (e.g. "main,release/*,v*,sha").
    'allowed_git_refs' => (string) env('SEMAPHORE_ALLOWED_GIT_REFS', ''),
    // Hard-block execution when Pre-flight checks report blockers (default false = advisory interactive check).
    'preflight_enforce' => (bool) env('SEMAPHORE_PREFLIGHT_ENFORCE', false),
    // Include TCP port 22 SSH reachability probe in Pre-flight checks (for batches <= 25 hosts).
    'preflight_ssh' => (bool) env('SEMAPHORE_PREFLIGHT_SSH', false),
    // Optional per-template Pre-flight rules (e.g. "2:snmp,ssh,storage,alerts,maintenance,jobs; 1:snmp,jobs").
    'preflight_rules' => (string) env('SEMAPHORE_PREFLIGHT_RULES', ''),
    // Enable Granular Automation RBAC roles (NOC / Engineer / Senior / Admin) instead of only LibreNMS device permissions.
    'rbac_enabled' => (bool) env('SEMAPHORE_RBAC_ENABLED', false),
    // Emergency Read-only plugin mode: blocks all task triggers, schedules, rollouts, and mutations globally.
    'read_only_mode' => (bool) env('SEMAPHORE_READ_ONLY_MODE', false),
    // When read-only mode is turned on, pause plugin-managed Semaphore cron schedules and restore them when turned off.
    'read_only_pause_schedules' => (bool) env('SEMAPHORE_READ_ONLY_PAUSE_SCHEDULES', false),
    // Automatically redact sensitive tokens, passwords, and private keys from console output and downloads.
    'redact_logs' => (bool) env('SEMAPHORE_REDACT_LOGS', true),
    // Optional path to internal enterprise CA certificate bundle (PEM) for Semaphore HTTPS verification.
    'ca_bundle' => (string) env('SEMAPHORE_CA_BUNDLE', ''),
    // Require an approved Change Ticket number (e.g. CHG0012345) for high/critical templates.
    'servicenow_require_ticket' => (bool) env('SEMAPHORE_SERVICENOW_REQUIRE_TICKET', false),
    // Optional ServiceNow instance URL + API bearer token for automatic change work-notes updates.
    'servicenow_url' => rtrim((string) env('SEMAPHORE_SERVICENOW_URL', ''), '/'),
    'servicenow_token' => (string) env('SEMAPHORE_SERVICENOW_TOKEN', ''),
    'servicenow_ticket_regex' => (string) env('SEMAPHORE_SERVICENOW_TICKET_REGEX', '/\\ACHG[0-9]{6,10}\\z/i'),
    // Renewable device execution reservation lease TTL in seconds (clamped 60-7200, default 1800 = 30m).
    'lock_ttl_seconds' => (int) env('SEMAPHORE_LOCK_TTL_SECONDS', 1800),
    // Approval expiration TTL in hours for single-execution approvals (default 24h) and multi-wave rollouts (default 168h / 7d).
    'approval_ttl_hours' => (int) env('SEMAPHORE_APPROVAL_TTL_HOURS', 24),
    'rollout_approval_ttl_hours' => (int) env('SEMAPHORE_ROLLOUT_APPROVAL_TTL_HOURS', 168),
    // Optional Oxidized REST API URL (defaults to LibreNMS's native oxidized.url when enabled).
    'oxidized_url' => rtrim((string) env('SEMAPHORE_OXIDIZED_URL', ''), '/'),
    // Automatically trigger Oxidized backup before and after non-dry-run Semaphore tasks.
    'oxidized_auto_backup' => (bool) env('SEMAPHORE_OXIDIZED_AUTO_BACKUP', false),
    // Maximum allowed Oxidized backup age in hours for Pre-flight backup freshness check.
    'oxidized_max_age_hours' => (int) env('SEMAPHORE_OXIDIZED_MAX_AGE_HOURS', 24),
    // Maximum allowed LibreNMS SNMP poll age in minutes for Pre-flight SNMP freshness check.
    'preflight_max_poll_age_minutes' => (int) env('SEMAPHORE_PREFLIGHT_MAX_POLL_AGE_MINUTES', 15),
    // Automatically schedule post-run LibreNMS before/after validation for completed non-dry-run jobs.
    'auto_validation' => (bool) env('SEMAPHORE_AUTO_VALIDATION', true),
    // Minutes to wait after a real job finishes for every target device to get a fresh LibreNMS poll before marking validation inconclusive (clamped 5-180, default 30).
    'validation_timeout_minutes' => (int) env('SEMAPHORE_VALIDATION_TIMEOUT_MINUTES', 30),
    // Enable persistent background rolling deployment progression via Laravel scheduler (`semaphore:rollout-tick`).
    'background_rollouts' => (bool) env('SEMAPHORE_BACKGROUND_ROLLOUTS', true),
    // Optional Nautobot REST API URL & token for intended configuration & device role enrichment (Section 5).
    'nautobot_url' => rtrim((string) env('SEMAPHORE_NAUTOBOT_URL', ''), '/'),
    'nautobot_token' => (string) env('SEMAPHORE_NAUTOBOT_TOKEN', ''),
    // Operational safety profile: custom, development, read_only_diagnostics, standard_production, critical_infrastructure, ot_production.
    'profile' => (string) env('SEMAPHORE_PROFILE', 'custom'),
    // Explicit administrator-defined redundant pairs for rollout anti-affinity (e.g. "core01:core02,fw-east:fw-west").
    'redundant_pairs' => (string) env('SEMAPHORE_REDUNDANT_PAIRS', ''),
    // Outbound webhook & email notification settings (Option B: queued & delivered via `semaphore:rollout-tick`).
    'notifications_webhook_url' => rtrim((string) env('SEMAPHORE_NOTIFICATIONS_WEBHOOK_URL', ''), '/'),
    'notifications_webhook_secret' => (string) env('SEMAPHORE_NOTIFICATIONS_WEBHOOK_SECRET', ''),
    'notifications_format' => (string) env('SEMAPHORE_NOTIFICATIONS_FORMAT', 'generic'),
    'notifications_email_recipients' => (string) env('SEMAPHORE_NOTIFICATIONS_EMAIL_RECIPIENTS', ''),
    'notifications_events' => (string) env('SEMAPHORE_NOTIFICATIONS_EVENTS', ''),
    // Days to retain sent/failed notification delivery logs before pruning in `semaphore:rollout-tick` (clamped 1-365).
    'notifications_retention_days' => (int) env('SEMAPHORE_NOTIFICATIONS_RETENTION_DAYS', 30),
];
