#!/usr/bin/env bash
# Build a directory-ready zip (mediasmith/...) that leaves out everything in .distignore.
# Usage: bin/build-zip.sh [output-dir]   (default: dist/)
# Needs bash, tar, and either zip or python3.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="${1:-$ROOT/dist}"
SLUG="mediasmith"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

mkdir -p "$STAGE/$SLUG" "$OUT"
OUT="$(cd "$OUT" && pwd)"
EXCLUDES=( "--exclude=./dist" "--exclude=*.zip" )
while IFS= read -r line || [ -n "$line" ]; do
	line="${line%%#*}"
	line="${line//[[:space:]]/}"
	[ -z "$line" ] && continue
	EXCLUDES+=( "--exclude=.${line}" )
done < "$ROOT/.distignore"

( cd "$ROOT" && tar -cf - "${EXCLUDES[@]}" . ) | ( cd "$STAGE/$SLUG" && tar -xf - )

VERSION="$(grep -m1 -E '^[[:space:]]*\*[[:space:]]*Version:' "$ROOT/$SLUG.php" | awk '{print $NF}')"
ZIP="$OUT/$SLUG-$VERSION.zip"
rm -f "$ZIP"
if command -v zip >/dev/null 2>&1; then
	( cd "$STAGE" && zip -qr "$ZIP" "$SLUG" )
else
	( cd "$STAGE" && python3 - "$ZIP" "$SLUG" <<'PY'
import os, sys, zipfile
zip_path, slug = sys.argv[1], sys.argv[2]
with zipfile.ZipFile(zip_path, 'w', zipfile.ZIP_DEFLATED) as z:
    for base, dirs, files in os.walk(slug):
        dirs.sort()
        for name in sorted(files):
            z.write(os.path.join(base, name))
PY
	)
fi
echo "$ZIP"
