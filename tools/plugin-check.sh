#!/usr/bin/env bash
# Run the pinned Plugin Check on the built package in a disposable lab site.
# Fails on any error or warning that tools/plugin-check-allowlist.php does not
# explain. The full result is kept in .lab/plugin-check/result.json.
# Set KEEP_LAB=1 to keep the lab site for inspection.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

PLUGIN_CHECK_SHA256="c9d26a644c4be2f7eb6223e837b2b38a9780a7873e7db30f49507412d541243b"

lab=plugin-check
lab_sh="$SITECHORUS_ROOT/tools/lab.sh"
result_dir="$SITECHORUS_LAB_DIR/plugin-check"
zip_file="$(bash "$SITECHORUS_ROOT/tools/build-package.sh")"
checker_zip="$SITECHORUS_CACHE_DIR/downloads/plugin-check.$SITECHORUS_PLUGIN_CHECK_VERSION.zip"

cached_download "https://downloads.wordpress.org/plugin/plugin-check.$SITECHORUS_PLUGIN_CHECK_VERSION.zip" "$checker_zip" "$PLUGIN_CHECK_SHA256"

bash "$lab_sh" destroy "$lab" >/dev/null 2>&1 || true
cleanup() {
	if [ "${KEEP_LAB:-0}" != "1" ]; then
		bash "$lab_sh" destroy "$lab" >/dev/null 2>&1 || true
	fi
}
trap cleanup EXIT

bash "$lab_sh" create "$lab" --plugin-zip "$zip_file" --no-seed --no-server >/dev/null
bash "$lab_sh" wp "$lab" -- plugin install "$checker_zip" --activate --quiet

wp_dir="$SITECHORUS_LAB_DIR/sites/$lab/wordpress"
mkdir -p "$result_dir"
# Plugin Check exits non-zero when it finds anything; the report below decides.
(cd "$wp_dir" && bash "$lab_sh" wp "$lab" -- plugin check sitechorus --format=strict-json \
	--require=./wp-content/plugins/plugin-check/cli.php) >"$result_dir/result.json" || true

php "$SITECHORUS_ROOT/tools/plugin-check-report.php" "$result_dir/result.json" "$SITECHORUS_ROOT/tools/plugin-check-allowlist.php"
