#!/usr/bin/env bash
# Crawl the lab sites over HTTP and run the checks in
# tools/lab/crawl/checks/. For each of Twenty Twenty-Five (block), the pinned
# Twenty Twenty-One (classic) and one lab per pinned SEO plugin (tsf, yoast,
# rank-math; on the block theme), a disposable lab is seeded with the
# bilingual seed; the market labs (market and market-classic, and
# market-tsf, market-yoast and market-rank-math on the block theme) are
# seeded with the market seed. Each is served by PHP's built-in server,
# crawled from its home pages, sitemaps and fixture addresses, and destroyed
# again (KEEP_LAB=1 keeps it). On the bilingual SEO plugin labs two scenarios
# run too: tools/lab/seo-scenario.php (a translation run, an edit of the
# English SEO description in the plugin's editor, an update run and an
# agent's parts) and tools/lab/seo-check-scenario.php (the SEO check finds
# problems planted on German pages, each with a next step, and finds them
# gone once removed). On market-tsf the SEO check scenario runs its market
# step: the export validated against docs/export-schema.json, a canonical
# address and a redirect on German pages German (Austria) shows, and a
# market gap. The other market labs skip both. Reports are written to
# .lab/crawl/<lab>.json. Fails when a check finds a problem.
# SITECHORUS_CRAWL_PREFIX names the labs (<prefix>-<lab>, default crawl) and
# prefixes the reports, so two crawls can run side by side.
#
#   tools/crawl.sh [block|classic|tsf|yoast|rank-math|market|market-classic|market-tsf|market-yoast|market-rank-math ...]
set -euo pipefail
source "$(dirname "$0")/lib.sh"

require_vendor

# The version matrix runs the crawl on its lowest and highest cell only.
if [ "${SITECHORUS_CRAWL:-1}" = "0" ]; then
	say "The crawl runs on the lowest and highest matrix cells only; skipped here."
	exit 0
fi

themes=("$@")
[ ${#themes[@]} -gt 0 ] || themes=(block classic tsf yoast rank-math market market-classic market-tsf market-yoast market-rank-math)

report_dir="$SITECHORUS_LAB_DIR/crawl"
mkdir -p "$report_dir"
failed=0
reports="$report_dir/${SITECHORUS_CRAWL_PREFIX:+$SITECHORUS_CRAWL_PREFIX-}"

for theme in "${themes[@]}"; do
	seed=bilingual lab_theme=block plugin=""
	case "$theme" in
		block | classic) lab_theme=$theme ;;
		tsf | yoast | rank-math) plugin=$theme ;;
		market) seed=market ;;
		market-classic) seed=market lab_theme=classic ;;
		market-tsf | market-yoast | market-rank-math) seed=market plugin=${theme#market-} ;;
		*) die "Unknown lab '$theme'. Use block, classic, tsf, yoast, rank-math, market, market-classic, market-tsf, market-yoast or market-rank-math." ;;
	esac

	lab="${SITECHORUS_CRAWL_PREFIX:-crawl}-$theme"
	bash "$SITECHORUS_ROOT/tools/lab.sh" destroy "$lab" >/dev/null 2>&1 || true
	say "Seeding the $theme lab."
	if [ -n "$plugin" ]; then
		bash "$SITECHORUS_ROOT/tools/lab.sh" create "$lab" --seed "$seed" --theme "$lab_theme" --seo "$plugin" >/dev/null
	else
		bash "$SITECHORUS_ROOT/tools/lab.sh" create "$lab" --seed "$seed" --theme "$lab_theme" >/dev/null
	fi

	# shellcheck disable=SC1090
	source "$SITECHORUS_LAB_DIR/sites/$lab/lab.env"
	manifest="$SITECHORUS_LAB_DIR/sites/$lab/wordpress/wp-content/sitechorus-lab-seed.json"

	say "Crawling http://127.0.0.1:$LAB_PORT ($theme lab):"
	# The search engine checks ask the lab's WP-CLI what the API reports for each page.
	if ! SITECHORUS_CRAWL_WP="bash $SITECHORUS_ROOT/tools/lab.sh wp $lab --" php "$SITECHORUS_ROOT/tools/lab/crawl/crawl.php" "http://127.0.0.1:$LAB_PORT" "$manifest" "$reports$theme.json"; then
		failed=1
	fi

	# The SEO plugin scenario is built for the bilingual lab.
	if [ -n "$plugin" ] && [ "$seed" = "bilingual" ]; then
		say "The $theme scenario: a run, an edit in the plugin's editor, an update run and an agent's parts:"
		if ! bash "$SITECHORUS_ROOT/tools/lab.sh" wp "$lab" -- eval-file "$SITECHORUS_ROOT/tools/lab/seo-scenario.php" "$theme" >"$reports$theme-scenario.json"; then
			failed=1
		fi
		cat "$reports$theme-scenario.json" >&2

		say "The $theme SEO check: problems planted on German pages, found and gone again:"
		if ! bash "$SITECHORUS_ROOT/tools/lab.sh" wp "$lab" -- eval-file "$SITECHORUS_ROOT/tools/lab/seo-check-scenario.php" "$theme" >"$reports$theme-seo-check.json"; then
			failed=1
		fi
		cat "$reports$theme-seo-check.json" >&2
	fi

	# Where markets meet a real SEO plugin: the export, and problems on pages a market language shows.
	if [ "$theme" = "market-tsf" ]; then
		say "The $theme SEO check: the export, a canonical address and a redirect on German pages German (Austria) shows, and a market gap:"
		if ! bash "$SITECHORUS_ROOT/tools/lab.sh" wp "$lab" -- eval-file "$SITECHORUS_ROOT/tools/lab/seo-check-scenario.php" "$plugin" market >"$reports$theme-seo-check.json"; then
			failed=1
		fi
		cat "$reports$theme-seo-check.json" >&2
	fi

	if [ "${KEEP_LAB:-0}" != "1" ]; then
		bash "$SITECHORUS_ROOT/tools/lab.sh" destroy "$lab" >/dev/null
	fi
done

[ "$failed" = "0" ] || die "The crawl found problems; see $report_dir."
say "The crawl found no problems."
