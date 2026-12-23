#!/usr/bin/env bash
#
# build-plugin-zip.sh
#
# Packages WP Backup & Restore into a standalone plugin ZIP that can be
# uploaded via Plugins > Add New > Upload Plugin in WordPress.
#
# The repository root IS the plugin (it contains wp-backup-restore.php
# directly). This script stages the plugin files into a single top-level
# folder named "wp-backup-restore/" — the layout WordPress expects for
# plugin uploads — and excludes VCS metadata, CI config, and build output.
#
# Usage:
#   bash bin/build-plugin-zip.sh
#   bash bin/build-plugin-zip.sh /path/to/output.zip
#
# Requires: bash, tar, zip
set -euo pipefail

# Resolve repository root (parent of bin/).
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
BUILD_DIR="${ROOT_DIR}/build"
PLUGIN_SLUG="wp-backup-restore"
OUT_ZIP="${1:-${BUILD_DIR}/${PLUGIN_SLUG}.zip}"

# Files/dirs to exclude from the package.
EXCLUDES=(
    "./.git"
    "./.github"
    "./build"
    "./bin"
    "./node_modules"
    "./.cache"
)

if ! command -v zip >/dev/null 2>&1; then
    echo "Error: 'zip' command not found. Install zip (e.g. apt-get install zip) and retry." >&2
    exit 1
fi
if ! command -v tar >/dev/null 2>&1; then
    echo "Error: 'tar' command not found." >&2
    exit 1
fi

mkdir -p "${BUILD_DIR}"

# Stage the plugin into a single top-level "${PLUGIN_SLUG}/" folder using tar
# (handles excludes cleanly without copying VCS/CI/build artifacts).
STAGING="$(mktemp -d)"
trap 'rm -rf "${STAGING}"' EXIT

TARGET="${STAGING}/${PLUGIN_SLUG}"
mkdir -p "${TARGET}"

TAR_EXCLUDES=()
for e in "${EXCLUDES[@]}"; do
    TAR_EXCLUDES+=( "--exclude=${e}" )
done

# Copy repo contents (minus excludes) into the staging folder.
tar -C "${ROOT_DIR}" -cf - "${TAR_EXCLUDES[@]}" -- . \
    | tar -C "${TARGET}" -xf -

# Safety: the staged folder must contain the main plugin file.
if [ ! -f "${TARGET}/wp-backup-restore.php" ]; then
    echo "Error: staged package is missing wp-backup-restore.php — aborting." >&2
    exit 1
fi

# Build the ZIP fresh from the staging folder.
rm -f "${OUT_ZIP}"
( cd "${STAGING}" && zip -r -q -9 "${OUT_ZIP}" "${PLUGIN_SLUG}" >/dev/null )

if [ ! -s "${OUT_ZIP}" ]; then
    echo "Error: failed to create ${OUT_ZIP}" >&2
    exit 1
fi

echo "Created: ${OUT_ZIP}"
echo "Size:    $(du -h "${OUT_ZIP}" | cut -f1)"
echo
echo "Upload it in WordPress via: Plugins > Add New > Upload Plugin > Choose File"
