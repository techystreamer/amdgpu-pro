#!/usr/bin/env bash
set -euo pipefail

VERSION=""
BRANCH="main"

while [[ $# -gt 0 ]]; do
  case "$1" in
    --version) VERSION="$2"; shift 2 ;;
    --branch)  BRANCH="$2"; shift 2 ;;
    *) echo "Unknown arg: $1" >&2; exit 1 ;;
  esac
done

if [[ -z "$VERSION" ]]; then
  VERSION="$(date +'%Y.%m.%d')"
fi

PKG_NAME="amdgpu.pro-${VERSION}-x86_64-1.txz"
SRC_DIR="source/amdgpu.pro"
DIST_DIR="dist"
STAGE_DIR="$(mktemp -d)"
trap 'rm -rf "$STAGE_DIR"' EXIT

mkdir -p "$DIST_DIR"
cp -R "${SRC_DIR}/." "$STAGE_DIR/"

# Normalize permissions cleanly for Slackware / Unraid
find "$STAGE_DIR" -type d -exec chmod 0755 {} +
find "$STAGE_DIR" -type f -exec chmod 0644 {} +
chmod 0755 "$STAGE_DIR/usr/local/emhttp/plugins/amdgpu.pro/event/started"
chmod 0755 "$STAGE_DIR/usr/local/emhttp/plugins/amdgpu.pro/scripts/apply_settings.php"

# Build deterministic Slackware-compatible .txz archive (works on both macOS and Linux)
if tar --version 2>/dev/null | grep -qi gnu; then
  (cd "$STAGE_DIR" && tar --owner=0 --group=0 -cJf "${OLDPWD}/${DIST_DIR}/${PKG_NAME}" .)
else
  (cd "$STAGE_DIR" && COPYFILE_DISABLE=1 tar --uid 0 --gid 0 -cf - . | xz -z -9 > "${OLDPWD}/${DIST_DIR}/${PKG_NAME}")
fi

if command -v md5sum >/dev/null 2>&1; then
  MD5="$(md5sum "${DIST_DIR}/${PKG_NAME}" | awk '{print $1}')"
else
  MD5="$(md5 -q "${DIST_DIR}/${PKG_NAME}")"
fi

# Update version and MD5 inside amdgpu.pro.plg
python3 - "$VERSION" "$MD5" << 'PY'
import re, sys
version, md5 = sys.argv[1], sys.argv[2]
with open("amdgpu.pro.plg", "r", encoding="utf-8") as f:
    txt = f.read()
txt = re.sub(r'<!ENTITY version "[^"]+">', f'<!ENTITY version "{version}">', txt)
txt = re.sub(r'<!ENTITY md5 "[^"]+">', f'<!ENTITY md5 "{md5}">', txt)
with open("amdgpu.pro.plg", "w", encoding="utf-8") as f:
    f.write(txt)
PY

echo "Built ${DIST_DIR}/${PKG_NAME}"
echo "Version: ${VERSION}"
echo "MD5:     ${MD5}"
