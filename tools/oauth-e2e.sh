#!/usr/bin/env bash
# End-to-end check of the OAuth server over real HTTP on a disposable lab
# site: device flow approved on the screen, API calls with the token,
# refresh, disconnect from the profile page, refresh-token reuse after the
# grace window, the code flow with PKCE and a loopback redirect, and a
# personal access token for a scripted call. Takes about a minute (it waits
# for the poll interval and the 30-second grace window).
# Set KEEP_LAB=1 to keep the lab site for inspection.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

lab=oauth-e2e
lab_sh="$SITECHORUS_ROOT/tools/lab.sh"

bash "$lab_sh" destroy "$lab" >/dev/null 2>&1 || true
cleanup() {
	if [ "${KEEP_LAB:-0}" != "1" ]; then
		bash "$lab_sh" destroy "$lab" >/dev/null 2>&1 || true
	fi
}
trap cleanup EXIT

bash "$lab_sh" create "$lab" >/dev/null
# shellcheck disable=SC1091
source "$SITECHORUS_LAB_DIR/sites/$lab/lab.env"
site="http://127.0.0.1:$LAB_PORT"
debug_log="$SITECHORUS_LAB_DIR/sites/$lab/debug.log"
http_log="$SITECHORUS_LAB_DIR/sites/$lab/wordpress/wp-content/sitechorus-lab-http.log"
secrets_file="$(mktemp)"
trap 'rm -f "$secrets_file"; cleanup' EXIT

php "$SITECHORUS_ROOT/tools/lab/oauth-client.php" "$site" "$secrets_file"

# Tokens never reach the logs.
for log in "$debug_log" "$http_log" "$SITECHORUS_LAB_DIR/sites/$lab/server.log"; do
	if [ -s "$log" ] && [ -s "$secrets_file" ] && grep -Fq -f "$secrets_file" "$log"; then
		die "A token appeared in $(basename "$log")."
	fi
done

if [ -s "$debug_log" ] && grep -q 'plugins/sitechorus/' "$debug_log"; then
	grep 'plugins/sitechorus/' "$debug_log" >&2
	die "SiteChorus caused PHP notices, warnings or errors."
fi

say "OAuth end-to-end check passed on WordPress $LAB_WP_VERSION with PHP $(php -r 'echo PHP_VERSION;')."
