#!/usr/bin/env bash
# End-to-end check of the WordPress abilities through WordPress's MCP adapter
# on a disposable lab site: the lab's WP-CLI serves the adapter's default
# server over STDIO as the lab's administrator, and an MCP client
# (tools/lab/mcp-client.php) lists the SiteChorus abilities, reads the site's
# status and coverage, gets an estimate from WordPress AI (the lab's fake AI
# client), is refused with the next step when it starts that paid run
# without the estimate's ID, and adds a language only in a dry run. When the
# pinned adapter can neither be downloaded nor found in the cache, the check
# says so in one line and passes as skipped.
# Set KEEP_LAB=1 to keep the lab site for inspection.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

lab=abilities-e2e
lab_sh="$SITECHORUS_ROOT/tools/lab.sh"
adapter_url="https://github.com/WordPress/mcp-adapter/releases/download/v$SITECHORUS_MCP_ADAPTER_VERSION/mcp-adapter.zip"
adapter_zip="$SITECHORUS_CACHE_DIR/downloads/mcp-adapter.$SITECHORUS_MCP_ADAPTER_VERSION.zip"

require_vendor

if [ ! -s "$adapter_zip" ]; then
	mkdir -p "$(dirname "$adapter_zip")"
	if ! curl -fsSL --retry 3 "$adapter_url" -o "$adapter_zip.part" 2>/dev/null; then
		say "Skipped the abilities end-to-end check: the MCP adapter $SITECHORUS_MCP_ADAPTER_VERSION could not be downloaded and is not in $SITECHORUS_CACHE_DIR/downloads."
		exit 0
	fi
	mv "$adapter_zip.part" "$adapter_zip"
fi
# Checks the SHA-256 of the cached copy and stops on a mismatch.
cached_download "$adapter_url" "$adapter_zip" "$SITECHORUS_MCP_ADAPTER_SHA256"

bash "$lab_sh" destroy "$lab" >/dev/null 2>&1 || true
cleanup() {
	if [ "${KEEP_LAB:-0}" != "1" ]; then
		bash "$lab_sh" destroy "$lab" >/dev/null 2>&1 || true
	fi
}
trap cleanup EXIT

# The formats seed: English and German, posts of every format, and WordPress
# AI backed by the fake AI client. The check needs no web server.
bash "$lab_sh" create "$lab" --seed formats --no-server >/dev/null
# shellcheck disable=SC1091
source "$SITECHORUS_LAB_DIR/sites/$lab/lab.env"
wp_dir="$SITECHORUS_LAB_DIR/sites/$lab/wordpress"
debug_log="$SITECHORUS_LAB_DIR/sites/$lab/debug.log"
server_log="$SITECHORUS_LAB_DIR/sites/$lab/mcp-server.log"

unzip -q "$adapter_zip" -d "$wp_dir/wp-content/plugins"
bash "$lab_sh" wp "$lab" -- plugin activate mcp-adapter --quiet

export WP_CLI_CACHE_DIR="$SITECHORUS_CACHE_DIR/wp-cli"
export WP_CLI_DISABLE_AUTO_CHECK_UPDATE=1
# The server writes its diagnostics to standard error; they are shown when the check fails.
if ! php "$SITECHORUS_ROOT/tools/lab/mcp-client.php" \
	php -d memory_limit=512M "$WP_CLI" --path="$wp_dir" mcp-adapter serve --server=mcp-adapter-default-server --user=admin \
	2>"$server_log"; then
	sed 's/^/  /' "$server_log" >&2
	die "The abilities end-to-end check failed."
fi

# The adapter's default server gives the agent an error's message only, so
# the code of the refusal is checked on the same ability through WP-CLI.
code="$(bash "$lab_sh" wp "$lab" -- eval --user=admin '
	$result = wp_get_ability( "sitechorus/create-job" )->execute(
		array( "selection" => array( "all" => true ), "editions" => array( "de" ), "source" => "wordpress-ai" )
	);
	echo is_wp_error( $result ) ? $result->get_error_code() : "started";
')"
[ "$code" = "sitechorus_estimate_required" ] || die "sitechorus/create-job without confirm_estimate answered '$code' instead of sitechorus_estimate_required."

# Notices about SiteChorus's own files: the plugin, which the lab links in
# from the checkout, so PHP names the checkout's paths, and the lab's helpers
# in mu-plugins. The lab's WordPress and other plugins sit in the lab folder,
# inside the checkout by default, and do not count: PHP 8.4 and later report
# the Parsedown that Githuber MD bundles.
own_notices() {
	awk -v root="$SITECHORUS_ROOT/" -v labs="$SITECHORUS_LAB_DIR/" \
		'index($0, "plugins/sitechorus/") || index($0, "/mu-plugins/sitechorus-lab-") || (index($0, root) && !index($0, labs))' "$debug_log"
}
if [ -s "$debug_log" ] && [ -n "$(own_notices)" ]; then
	own_notices >&2
	die "SiteChorus caused PHP notices, warnings or errors."
fi

say "Abilities end-to-end check passed through MCP adapter $SITECHORUS_MCP_ADAPTER_VERSION on WordPress $LAB_WP_VERSION with PHP $(php -r 'echo PHP_VERSION;')."
