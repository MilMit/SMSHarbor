#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="$ROOT/dist/SMSHarbor-Gateway-SDKs.zip"
rm -f "$OUT"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
mkdir -p "$STAGE/smsharbor-sdks"
cp -r "$ROOT/sdk" "$STAGE/smsharbor-sdks/"
cp -r "$ROOT/cli" "$STAGE/smsharbor-sdks/"
cp "$ROOT/LICENSE" "$ROOT/VERSION" "$STAGE/smsharbor-sdks/"
(cd "$STAGE" && zip -qr "$OUT" smsharbor-sdks)
echo "Built $OUT"
