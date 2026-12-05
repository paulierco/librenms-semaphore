#!/usr/bin/env python3
"""
Drop-in Ansible dynamic inventory script for Semaphore UI + librenms-semaphore.

Configure via environment variables in Semaphore UI:
  LIBRENMS_URL   = https://librenms.example.net
  LIBRENMS_TOKEN = <LibreNMS Sanctum API token>
  LIBRENMS_VERIFY_TLS = true   (set "false" only for self-signed lab certs)

Usage:
  chmod +x librenms_inventory.py
  ./librenms_inventory.py --list
"""
import json
import os
import ssl
import sys
import urllib.request


def fetch_inventory() -> dict:
    base = os.environ.get("LIBRENMS_URL", "").rstrip("/")
    token = os.environ.get("LIBRENMS_TOKEN", "").strip()
    if not base or not token:
        raise RuntimeError("LIBRENMS_URL and LIBRENMS_TOKEN environment variables are required.")

    url = f"{base}/plugin/semaphore/inventory"
    req = urllib.request.Request(
        url,
        headers={
            "Authorization": f"Bearer {token}",
            "Accept": "application/json",
            "User-Agent": "librenms-semaphore-inventory/0.1",
        },
    )
    verify = os.environ.get("LIBRENMS_VERIFY_TLS", "true").lower() not in ("0", "false", "no")
    ctx = None if verify else ssl._create_unverified_context()
    with urllib.request.urlopen(req, timeout=15, context=ctx) as resp:
        return json.loads(resp.read().decode("utf-8"))


def main() -> int:
    if "--host" in sys.argv:
        # All hostvars are already returned in _meta.hostvars by --list.
        print(json.dumps({}))
        return 0
    try:
        data = fetch_inventory()
    except Exception as exc:
        sys.stderr.write(f"librenms_inventory error: {exc}\n")
        return 1
    print(json.dumps(data, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
