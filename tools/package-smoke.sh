#!/usr/bin/env bash
# Build the zip, install and activate it on a disposable lab site, load the
# front end and the admin, and fail on any PHP notice, warning or error from
# SiteChorus and on any HTTP request SiteChorus makes to another address.
# Set KEEP_LAB=1 to keep the lab site for inspection.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

lab=package-smoke
lab_sh="$SITECHORUS_ROOT/tools/lab.sh"
zip_file="$(bash "$SITECHORUS_ROOT/tools/build-package.sh")"

markdown="$(unzip -Z1 "$zip_file" | grep -i '\.md$' || true)"
[ -z "$markdown" ] || die "The package contains markdown files: $markdown"

bash "$lab_sh" destroy "$lab" >/dev/null 2>&1 || true
cleanup() {
	if [ "${KEEP_LAB:-0}" != "1" ]; then
		bash "$lab_sh" destroy "$lab" >/dev/null 2>&1 || true
	fi
}
trap cleanup EXIT

bash "$lab_sh" create "$lab" --plugin-zip "$zip_file" >/dev/null
# shellcheck disable=SC1091
source "$SITECHORUS_LAB_DIR/sites/$lab/lab.env"
site="http://127.0.0.1:$LAB_PORT"
wp_dir="$SITECHORUS_LAB_DIR/sites/$lab/wordpress"
debug_log="$SITECHORUS_LAB_DIR/sites/$lab/debug.log"
http_log="$wp_dir/wp-content/sitechorus-lab-http.log"

bash "$lab_sh" wp "$lab" -- eval-file "$SITECHORUS_ROOT/tools/lab/package-checks.php"

expect_status() {
	local url=$1 expected=$2 cookies=${3:-}
	local status
	status="$(curl -sS -o /dev/null -w '%{http_code}' ${cookies:+-b "$cookies"} "$url")"
	[ "$status" = "$expected" ] || die "$url answered $status, expected $expected."
}

expect_status "$site/" 200
post_url="$(bash "$lab_sh" wp "$lab" -- post list --post_type=post --posts_per_page=1 --field=url)"
expect_status "$post_url" 200

# Sign in and load admin screens.
cookies="$(mktemp)"
curl -sS -o /dev/null -c "$cookies" -b "wordpress_test_cookie=WP%20Cookie%20check" \
	--data-urlencode log=admin --data-urlencode pwd=password --data-urlencode testcookie=1 \
	--data-urlencode redirect_to="$site/wp-admin/" "$site/wp-login.php"
for screen in "" plugins.php edit.php options-general.php; do
	page="$(curl -sS -b "$cookies" "$site/wp-admin/$screen")"
	grep -q 'id="wpadminbar"' <<<"$page" || die "Could not load wp-admin/$screen as an administrator."
	if grep -q 'SiteChorus needs\|SiteChorus is missing\|SiteChorus could not' <<<"$page"; then
		die "wp-admin/$screen shows a SiteChorus problem notice."
	fi
done
rm -f "$cookies"

if [ -s "$debug_log" ] && grep -q 'plugins/sitechorus/' "$debug_log"; then
	grep 'plugins/sitechorus/' "$debug_log" >&2
	die "SiteChorus caused PHP notices, warnings or errors."
fi
if [ -s "$debug_log" ]; then
	say "Note: WordPress logged messages unrelated to SiteChorus:"
	sed 's/^/  /' "$debug_log" >&2
fi

# Requests to the site itself (the bundled Action Scheduler's queue runner) stay
# on the site; any SiteChorus request to another address fails the check.
if [ -s "$http_log" ] && grep '"from_sitechorus":true' "$http_log" | grep -q '"loopback":false'; then
	grep '"from_sitechorus":true' "$http_log" | grep '"loopback":false' >&2
	die "SiteChorus made outgoing HTTP requests."
fi
if [ -s "$http_log" ] && grep '"from_sitechorus":true' "$http_log" | grep -q '"loopback":true'; then
	say "Note: requests to the site itself (background queue runner):"
	grep '"from_sitechorus":true' "$http_log" | grep '"loopback":true' | sed 's/^/  /' >&2
fi

say "Package smoke passed: $zip_file installs, activates and runs cleanly on WordPress $LAB_WP_VERSION with PHP $(php -r 'echo PHP_VERSION;')."
