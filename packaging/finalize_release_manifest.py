#!/usr/bin/env python3
import hashlib
import json
import os
from datetime import datetime, timezone

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
DIST = os.path.join(ROOT, "dist")

artifacts = []
sha_lines = []

for fname in sorted(os.listdir(DIST)):
    if fname in ("SHA256SUMS.txt", "sbom.cdx.json", "release-manifest.json", ".gitkeep"):
        continue
    fpath = os.path.join(DIST, fname)
    if not os.path.isfile(fpath):
        continue
    h = hashlib.sha256()
    with open(fpath, "rb") as f:
        for chunk in iter(lambda: f.read(65536), b""):
            h.update(chunk)
    digest = h.hexdigest()
    size = os.path.getsize(fpath)
    sha_lines.append(f"{digest}  {fname}")
    artifacts.append({"name": fname, "sha256": digest, "size_bytes": size})

with open(os.path.join(DIST, "SHA256SUMS.txt"), "w", encoding="utf-8") as f:
    f.write("\n".join(sha_lines) + ("\n" if sha_lines else ""))

sbom = {
    "bomFormat": "CycloneDX",
    "specVersion": "1.5",
    "version": 1,
    "metadata": {
        "timestamp": datetime.now(timezone.utc).isoformat(),
        "component": {
            "type": "application",
            "name": "SMSHarbor",
            "version": "0.9.0-pre",
            "licenses": [{"license": {"id": "Apache-2.0"}}],
        },
    },
    "components": [
        {"type": "application", "name": "smsharbor-server", "version": "0.9.0-pre", "licenses": [{"license": {"id": "Apache-2.0"}}]},
        {"type": "application", "name": "smsharbor-android-gateway", "version": "0.9.0-pre", "licenses": [{"license": {"id": "Apache-2.0"}}]},
        {"type": "application", "name": "smsharbor-wordpress", "version": "0.9.0-pre", "licenses": [{"license": {"id": "GPL-2.0-or-later"}}]},
    ],
}
with open(os.path.join(DIST, "sbom.cdx.json"), "w", encoding="utf-8") as f:
    json.dump(sbom, f, indent=2)

manifest = {
    "product": "SMSHarbor",
    "version": "0.9.0-pre",
    "target_version": "1.0.0",
    "release_ready": False,
    "generated_at_utc": datetime.now(timezone.utc).isoformat(),
    "artifacts": artifacts,
}
with open(os.path.join(DIST, "release-manifest.json"), "w", encoding="utf-8") as f:
    json.dump(manifest, f, indent=2)

print(f"Generated SHA256SUMS.txt, sbom.cdx.json, and release-manifest.json for {len(artifacts)} artifacts")
