# Security Policy

## Supported Versions

Only the latest tagged release on `main` receives security fixes.

## Reporting a Vulnerability

Please report suspected security vulnerabilities privately using GitHub Security Advisories:

- Go to the repository's **Security** tab and click **Report a vulnerability**.
- Do **not** open a public issue containing exploit details, credentials, or internal hostnames.

Please include:
- Affected version or commit hash
- Steps to reproduce or proof of concept
- Impact assessment (e.g., unauthorized execution, secret exposure, privilege escalation)

We aim to acknowledge reports within 48 hours and publish a fix as soon as practical.

## Security Model Summary

- **Semaphore Administration (`SemaphoreManageController`, `projectBackup`):** Restricted to LibreNMS `plugin.admin` users. `manage_project` and `manage_users` default to `false`.
- **Execution & Rollouts:** Require `device.update` on every target device, respect `read_only_mode`, validate change approvals server-side, enforce `SEMAPHORE_RBAC_ENABLED` and `SEMAPHORE_SERVICENOW_REQUIRE_TICKET` when configured, and fail closed when device locking or site change calendar checks are unavailable.
- **Configuration Diffs (`oxidizedDiff`, `evidenceReport`):** Require `configBackupView` permission on the target device and redact sensitive lines before returning output.
- **Token Handling:** Semaphore API tokens are stored encrypted at rest via Laravel's `Crypt` facade and are never serialized to non-admin device pages.
