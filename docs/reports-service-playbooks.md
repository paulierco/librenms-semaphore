# Reports Service Contract: Playbook Viewer Endpoints

This document specifies the server-side contract for the optional read-only endpoints consumed by `PlaybookViewerService` when `SEMAPHORE_PLAYBOOK_VIEWER=true`.

> **Security boundary:** All checks performed by `librenms-semaphore` (`PlaybookViewerService`) are **defence-in-depth only**. The runner reports service running on the Semaphore host is the **authoritative security boundary** and MUST enforce every requirement below independently.

## Authentication & Transport

- **HTTPS required** unless the operator explicitly opted into internal plain HTTP (`SEMAPHORE_ALLOW_HTTP=true`). Internal CAs are supported via `SEMAPHORE_CA_BUNDLE`.
- **No redirects:** Return direct `2xx` or `4xx`/`5xx` responses; the plugin rejects `3xx` redirects.
- **Bearer token:** Require header `Authorization: Bearer <SEMAPHORE_REPORTS_TOKEN>` on every request. Compare tokens in constant time (e.g. `hmac.compare_digest` / `hash_equals`). Missing or invalid token → HTTP `401`.
- **Read-only:** Implement `GET` only. Mount repository directories read-only in container deployments where possible.

## Repository ID Mapping

Never interpolate the `repo` query parameter directly into a filesystem path. Maintain an explicit server-side allow-list mapping Semaphore repository IDs to canonical directory roots, e.g.:

```json
{
  "4": "/srv/semaphore/repos/network-playbooks",
  "7": "/srv/semaphore/repos/compliance-audits"
}
```

- Unknown or non-integer `repo` IDs → HTTP `404` (`{"error": "Repository not found"}`).
- Resolve the configured root itself with `realpath()` at startup and refuse to serve a repo if its root is missing or unreadable.

## Mandatory Path & Content Security Rules

Enforce **all** of the following before opening/returning any file (and when filtering directory walks for `/playbooks/tree`):

1. **`realpath` containment (symlink escape protection):**
   - Reject null bytes (`\0`), backslashes (`\`), leading `/`, Windows drive prefixes, `.`, and `..` path segments.
   - Join `repo_root` + `relpath`, call `realpath()` on the candidate path, and verify the resolved path is strictly inside the resolved `repo_root` (i.e. `resolved.startswith(real_root + os.sep)`).
   - **Symlinks MUST be resolved** and refused with HTTP `403` if their target falls outside `real_root` or points to a blocked filename.
2. **Extension allow-list:** Only permit files ending (case-insensitive) in:
   `.yml`, `.yaml`, `.j2`, `.cfg`, `.ini`, `.md`, `.txt`
3. **Secret deny-list:** Block any path segment matching (case-insensitive):
   `*vault*`, `*secret*`, `*.key`, `*.pem`, `*.p12`, `*.pfx`, `id_*`, `.env`, `.env.*`
4. **Ansible Vault header refusal:** Read the start of the file (ignoring an optional UTF-8 BOM `\xEF\xBB\xBF`). If the first line starts with `$ANSIBLE_VAULT;`, refuse with HTTP `403` (`{"error": "Ansible Vault files are blocked"}`).
5. **Size cap:** Refuse any file larger than **256 KB (`262144` bytes)** with HTTP `413` (`{"error": "File exceeds 256 KB limit"}`). Enforce the cap before reading the full file into memory (check `stat.st_size` and bound the read to `262145` bytes).

## Endpoints & Response Shapes

### `GET /playbooks/tree?repo=<id>`

Lists permitted files under the mapped repository root (applying the `realpath`, extension allow-list, secret deny-list, and size rules above). Omit `.git/` and blocked files from the listing.

**Response (`200 OK`, `application/json`):**

```json
{
  "repo": 4,
  "commit": "abcdef123456",
  "files": [
    {
      "path": "playbooks/upgrade.yml",
      "size": 2410,
      "mtime": "2026-12-10T09:00:00Z"
    }
  ]
}
```

- `commit`: optional short git HEAD SHA (`git rev-parse --short=12 HEAD`) when the folder is a git checkout, otherwise `""`.
- `files[].path`: POSIX relative path using forward slashes only.
- `files[].size`: file size in bytes.
- `files[].mtime`: ISO-8601 UTC modification timestamp (or `""`).

### `GET /playbooks/file?repo=<id>&path=<relpath>`

Returns the content of one permitted file after running all 5 security checks above.

**Response (`200 OK`, `application/json`):**

```json
{
  "repo": 4,
  "path": "playbooks/upgrade.yml",
  "commit": "abcdef123456",
  "mtime": "2026-12-10T09:00:00Z",
  "content": "---\n- name: Upgrade switch\n  hosts: all\n"
}
```

### Error Responses

| Status | Meaning |
|---|---|
| `400` | Missing or malformed `repo` / `path` parameter |
| `401` | Missing or invalid bearer token |
| `403` | Path traversal, symlink escape, disallowed extension, secret deny-list match, or `$ANSIBLE_VAULT;` header |
| `404` | Unknown `repo` ID or file not found |
| `413` | File exceeds `262144` bytes (256 KB) |
