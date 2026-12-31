#!/usr/bin/env bash
# The parity proof: a Polylang site shaped like the first real migration is
# moved to SiteChorus on a disposable lab, and every item of the parity list
# is checked automatically.
#
# 1. Builds the lab "parity" (tools/lab.sh create parity --seed polylang:
#    the parity shape, Polylang active, SiteChorus not active).
# 2. Records it over HTTP ("before", tools/lab/parity/record.php).
# 3. Activates SiteChorus, gives the English services page a second
#    language term as two requests at the same moment could, runs the
#    importer's dry run through WP-CLI and checks its counts against the
#    seed's manifest.
# 4. Imports with --yes (Polylang is switched off) and checks the
#    verification, and that no post or term is left with two languages.
# 5. Records it again ("after").
# 6. Compares the two recordings with the checks in tools/lab/parity/checks/.
# 7. Goes back: SiteChorus off, Polylang on, records, and requires the
#    recording to equal "before"; then Polylang off, SiteChorus on, and the
#    imported data is still there without a second import.
# 8. Runs the checks a crawl cannot make (tools/lab/parity/lab-checks.php):
#    the read-only ones first, then those that write.
# 9. Writes .lab/parity/report.json and .lab/parity/report.md.
#
# KEEP_LAB=1 keeps the lab; SITECHORUS_PARITY=0 skips the whole proof (the
# version matrix runs it on its lowest and highest cells only). Labs block
# outgoing HTTP; nothing here touches a real site.
#
#   tools/parity.sh
set -euo pipefail
source "$(dirname "$0")/lib.sh"

require_vendor

if [ "${SITECHORUS_PARITY:-1}" = "0" ]; then
	say "The parity proof runs on the lowest and highest matrix cells only; skipped here."
	exit 0
fi

lab=parity
out="$SITECHORUS_LAB_DIR/parity"
results="$out/results"
lab_tool() { bash "$SITECHORUS_ROOT/tools/lab.sh" "$@"; }
lab_wp() { bash "$SITECHORUS_ROOT/tools/lab.sh" wp "$lab" -- "$@"; }
wp_command="bash $SITECHORUS_ROOT/tools/lab.sh wp $lab --"
failed=0

rm -rf "$out"
mkdir -p "$results"

lab_tool destroy "$lab" >/dev/null 2>&1 || true
say "1. Building the parity lab with Polylang."
lab_tool create "$lab" --seed polylang --shape parity >"$out/create.log" 2>&1 || { cat "$out/create.log" >&2; die "The parity lab could not be built."; }

# shellcheck disable=SC1090
source "$SITECHORUS_LAB_DIR/sites/$lab/lab.env"
site="http://127.0.0.1:$LAB_PORT"
manifest="$SITECHORUS_LAB_DIR/sites/$lab/wordpress/wp-content/sitechorus-lab-seed.json"
cp "$manifest" "$out/manifest.json"
start="$(php -r '$m = json_decode( file_get_contents( $argv[1] ), true ); echo implode( ",", $m["start"] ?? array() );' "$manifest")"
record() { php "$SITECHORUS_ROOT/tools/lab/parity/record.php" "$site" "$out/$1.json" --start="$start"; }
check() {
	local step=$1
	shift
	php "$SITECHORUS_ROOT/tools/lab/parity/lab-checks.php" "$step" "$site" "$manifest" "$results/$step.json" --wp="$wp_command" "$@" || failed=1
}

say "2. Recording the site on Polylang:"
record before

say "3. SiteChorus on, the importer's dry run:"
lab_wp plugin activate sitechorus --quiet
# English and German on the English services page: the import leaves it English, its language in Polylang.
services="$(php -r '$m = json_decode( file_get_contents( $argv[1] ), true ); echo (int) $m["posts"]["services_en"];' "$manifest")"
lab_wp eval "wp_set_object_terms( $services, array( 'de', 'en' ), \\SiteChorus\\Content\\EditionTerms::POST_TAXONOMY, false );"
lab_wp sitechorus import polylang --dry-run >"$out/dry-run.json"
check dry-run --file="$out/dry-run.json"

say "4. The import:"
lab_wp sitechorus import polylang --yes >"$out/import.json" 2>"$out/import.log" || failed=1
check import --file="$out/import.json"

say "5. Recording the site on SiteChorus:"
record after

say "6. Comparing the recordings:"
php "$SITECHORUS_ROOT/tools/lab/parity/compare.php" "$out/before.json" "$out/after.json" "$results/compare.json" --manifest="$manifest" || failed=1

say "7. Going back to Polylang:"
lab_wp plugin deactivate sitechorus --quiet
lab_wp plugin activate polylang --quiet
lab_wp rewrite flush --quiet
record back
php "$SITECHORUS_ROOT/tools/lab/parity/compare.php" "$out/before.json" "$out/back.json" "$results/going-back.json" --strict || failed=1
say "   And to SiteChorus again, without a second import:"
lab_wp plugin deactivate polylang --quiet
lab_wp plugin activate sitechorus --quiet
lab_wp rewrite flush --quiet
check switch-back

say "8. The checks a crawl cannot make:"
check site

say "9. The report:"
php "$SITECHORUS_ROOT/tools/lab/parity/report.php" "$out" "$results/dry-run.json" "$results/import.json" "$results/compare.json" "$results/going-back.json" "$results/switch-back.json" "$results/site.json" || failed=1

# The lab blocks outgoing HTTP; SiteChorus must not even try it.
http_log="$SITECHORUS_LAB_DIR/sites/$lab/wordpress/wp-content/sitechorus-lab-http.log"
if grep -q '"from_sitechorus":true,"loopback":false' "$http_log" 2>/dev/null; then
	say "SiteChorus tried to reach another address:"
	grep '"from_sitechorus":true,"loopback":false' "$http_log" >&2
	failed=1
fi

if [ "${KEEP_LAB:-0}" != "1" ]; then
	lab_tool destroy "$lab" >/dev/null
fi

[ "$failed" = "0" ] || die "The parity proof found problems; see $out/report.md."
say "Every parity item holds: $out/report.md"
