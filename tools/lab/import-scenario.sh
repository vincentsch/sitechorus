#!/usr/bin/env bash
# The import from Polylang on a lab without transactions: a lab created with
# `tools/lab.sh create <name> --seed polylang --engine myisam` (every table
# MyISAM, Polylang active). Steps:
#
# 1. the dry run (`wp sitechorus import polylang --dry-run`): nothing blocks;
# 2. an interrupted import: started through `POST /imports/polylang` over
#    HTTP with an application password, one batch run with
#    `wp action-scheduler run --hooks=sitechorus_import_polylang --batch-size=1 --batches=1`
#    (a lab mu-plugin makes batches 5 objects and stops WP-Cron meanwhile),
#    the import still running, then the rest run;
# 3. verification passed, Polylang switched off, every table still MyISAM;
# 4. a second import that changes nothing.
#
# Writes .lab/scenario/<name>-import.json and fails on the first mismatch.
#
#   tools/lab/import-scenario.sh [lab name]
set -euo pipefail
source "$(dirname "$0")/../lib.sh"

name=${1:-import-myisam}
lab() { bash "$SITECHORUS_ROOT/tools/lab.sh" wp "$name" -- "$@"; }
env_file="$SITECHORUS_LAB_DIR/sites/$name/lab.env"
[ -f "$env_file" ] || die "There is no lab called '$name'. Create it with: tools/lab.sh create $name --seed polylang --engine myisam"
# shellcheck disable=SC1090
source "$env_file"
[ "${LAB_SEED:-}" = "polylang" ] || die "The lab '$name' does not have the polylang seed."

wp_dir="$SITECHORUS_LAB_DIR/sites/$name/wordpress"
mu="$wp_dir/wp-content/mu-plugins/sitechorus-lab-import-scenario.php"
out_dir="$SITECHORUS_LAB_DIR/scenario"
mkdir -p "$out_dir"

cat >"$mu" <<'PHP'
<?php
/**
 * Lab only: small import batches, and no WP-Cron, so the scenario decides
 * when a batch runs.
 *
 * @package SiteChorus\Tools
 */

if ( ! defined( 'DISABLE_WP_CRON' ) ) {
	define( 'DISABLE_WP_CRON', true );
}

add_filter( 'sitechorus_import_batch_size', static fn (): int => 5 );
PHP
trap 'rm -f "$mu"' EXIT

bash "$SITECHORUS_ROOT/tools/lab.sh" start "$name" >/dev/null
base="http://127.0.0.1:$LAB_PORT/wp-json/sitechorus/v1"
password="$(lab user application-password create admin "import scenario $(date +%s)" --porcelain)"
api() {
	local method=$1 path=$2 body=${3:-}
	curl -fsS -u "admin:$password" -X "$method" -H 'Content-Type: application/json' ${body:+--data "$body"} "$base$path"
}
field() {
	php -r '$d = json_decode( stream_get_contents( STDIN ), true ); $v = $d; foreach ( explode( ".", $argv[1] ) as $k ) { $v = is_array( $v ) ? ( $v[ $k ] ?? null ) : null; } echo is_bool( $v ) ? ( $v ? "true" : "false" ) : ( is_array( $v ) ? json_encode( $v ) : (string) $v );' "$1"
}
expect() {
	[ "$2" = "$3" ] || die "$1: expected '$3', got '$2'."
	say "ok: $1 ($2)"
}

# 1. The dry run.
preview="$(lab sitechorus import polylang --dry-run)"
expect "nothing blocks the import" "$(printf '%s' "$preview" | field report.blocking)" "[]"
expect "Polylang is active before the import" "$(printf '%s' "$preview" | field report.polylang_active)" "true"
expect "every table is MyISAM" "$(mysql_client -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$LAB_DB_NAME' AND engine <> 'MyISAM'")" "0"

# 2. An interrupted import.
started="$(api POST /imports/polylang '{"dry_run": false}')"
id="$(printf '%s' "$started" | field id)"
expect "the import is queued" "$(printf '%s' "$started" | field status)" "queued"
# One action only: --batches=1 stops Action Scheduler after the first batch of one action.
lab action-scheduler run --hooks=sitechorus_import_polylang --batch-size=1 --batches=1 --quiet >/dev/null
after_one="$(api GET "/imports/$id")"
expect "after one batch the import still runs" "$(printf '%s' "$after_one" | field status)" "running"
done_now="$(printf '%s' "$after_one" | field progress.done)"
total="$(printf '%s' "$after_one" | field progress.total)"
[ "$done_now" -gt 0 ] && [ "$done_now" -lt "$total" ] || die "After one batch $done_now of $total objects were done."
say "ok: one batch did $done_now of $total objects"

for attempt in $(seq 1 30); do
	status="$(api GET "/imports/$id" | field status)"
	case "$status" in
		queued | running | verifying) lab action-scheduler run --hooks=sitechorus_import_polylang --batch-size=1 --quiet >/dev/null ;;
		*) break ;;
	esac
done

# 3. Verification.
final="$(api GET "/imports/$id")"
expect "the import is done" "$(printf '%s' "$final" | field status)" "done"
expect "verification passed" "$(printf '%s' "$final" | field verification.passed)" "true"
expect "Polylang is switched off" "$(lab plugin is-active polylang >/dev/null 2>&1 && echo active || echo inactive)" "inactive"
expect "every table is still MyISAM" "$(mysql_client -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$LAB_DB_NAME' AND engine <> 'MyISAM'")" "0"
expect "German is live at /de/" "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$LAB_PORT/de/")" "200"

# 4. A second import changes nothing.
again="$(api POST /imports/polylang '{"dry_run": true}')"
expect "nothing is left to import" "$(printf '%s' "$again" | field report.nothing_to_import)" "true"
second="$(api POST /imports/polylang '{"dry_run": false}')"
second_id="$(printf '%s' "$second" | field id)"
for attempt in $(seq 1 30); do
	status="$(api GET "/imports/$second_id" | field status)"
	case "$status" in
		queued | running | verifying) lab action-scheduler run --hooks=sitechorus_import_polylang --batch-size=1 --quiet >/dev/null ;;
		*) break ;;
	esac
done
second_final="$(api GET "/imports/$second_id")"
expect "the second import is done" "$(printf '%s' "$second_final" | field status)" "done"
expect "the second import linked nothing" "$(printf '%s' "$second_final" | field counts.groups_linked)" "0"
expect "the second import placed nothing" "$(printf '%s' "$second_final" | field counts.objects_assigned)" "0"

printf '%s\n' "$final" >"$out_dir/$name-import.json"
say "The import scenario passed on $name (MyISAM): $out_dir/$name-import.json"
