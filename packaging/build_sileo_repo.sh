#!/usr/bin/env bash
set -euo pipefail
REPO_DIR="${1:-$(cd "$(dirname "$0")/.." && pwd)/dist/apt}"
mkdir -p "$REPO_DIR/debs"
if ! command -v dpkg-scanpackages >/dev/null 2>&1; then
  echo "dpkg-scanpackages not installed; install dpkg-dev to generate Sileo APT Packages index." >&2
  exit 1
fi
cd "$REPO_DIR"
dpkg-scanpackages -m debs /dev/null > Packages
gzip -9c Packages > Packages.gz
cat > Release <<EOF
Origin: SMSHarbor
Label: SMSHarbor
Suite: stable
Version: 0.9.0-pre
Codename: smsharbor
Architectures: iphoneos-arm iphoneos-arm64
Components: main
Description: SMSHarbor Jailbroken iOS Gateway APT Repository
EOF
echo "Generated Sileo APT metadata in $REPO_DIR"
