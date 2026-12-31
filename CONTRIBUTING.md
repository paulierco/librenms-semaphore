# Contributing to LibreNMS Semaphore

Thank you for contributing!

## Development Setup

- PHP 8.2, 8.3, 8.4 or 8.5 (CLI)
- Node.js 22+ (for frontend JS tests)
- Do **not** commit real customer/site names, internal credentials, or secrets.

## Running Checks Locally

Before opening a pull request, run:

```bash
# PHP syntax lint
find src config routes database tests -name '*.php' -exec php -l {} +

# All PHP test suites
for suite in tests/*.php; do
  echo "=== $suite ==="
  php -d zend.assertions=1 -d assert.exception=1 "$suite" || exit 1
done

# Frontend JavaScript tests
node tests/task-script.js

# Release metadata consistency check
php scripts/verify-release.php
```

## Coding & Security Guidelines

- Fail closed on lock, approval, pre-flight, and calendar checks.
- Scope all device-level queries and actions through `Gate` and `TaskAuthorizationService`.
- Avoid `innerHTML` in Blade JavaScript — build DOM nodes with `document.createElement` and `textContent`.
- Pair `navigator.clipboard.writeText()` with a hidden `<textarea>` + `document.execCommand('copy')` fallback for plain-HTTP LibreNMS URLs.
- Use migrations as the source of truth for schema changes; keep changes idempotent.
- Update `CHANGELOG.md` and `README.md` with any user-visible changes.
