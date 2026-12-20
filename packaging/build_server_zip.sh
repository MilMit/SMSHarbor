#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="$ROOT/dist/SMSHarbor-Gateway-Server.zip"
rm -f "$OUT"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
mkdir -p "$STAGE/smsharbor-server"
cp -r "$ROOT/server" "$STAGE/smsharbor-server/"
cp -r "$ROOT/web-dashboard" "$STAGE/smsharbor-server/"
cp "$ROOT/LICENSE" "$ROOT/VERSION" "$ROOT/THIRD_PARTY_NOTICES.md" "$STAGE/smsharbor-server/"
rm -f "$STAGE/smsharbor-server/server/config/config.php" "$STAGE/smsharbor-server/server/storage/.installed.lock"
(cd "$STAGE" && zip -qr "$OUT" smsharbor-server)
echo "Built $OUT"
