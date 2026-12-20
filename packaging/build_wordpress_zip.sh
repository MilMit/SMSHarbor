#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="$ROOT/dist/SMSHarbor-Gateway-WordPress.zip"
rm -f "$OUT"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
mkdir -p "$STAGE/smsharbor"
cp -r "$ROOT/integrations/wordpress/"* "$STAGE/smsharbor/"
(cd "$STAGE" && zip -qr "$OUT" smsharbor)
echo "Built $OUT"
