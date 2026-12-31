#!/usr/bin/env bash
# Screenshots of every SiteChorus admin screen and view= state for a review
# round, at 390, 768 and 1440 px, in the default and the Midnight colour
# scheme, plus the visitor screenshots of the switcher and the suggestion
# bar, and the footer link named by title (light and dark). Runs
# tools/test-browser.sh (the same disposable labs, no request outside them)
# with SITECHORUS_BROWSER_SCREENSHOTS set and only the screenshot specs, or
# the specs named after the directory. The manifest of admin screens is
# tests/browser/admin-screens.spec.js; the automatic-update states (the
# editor row of a queued update, the run's Activity lines, the source cards
# with automatic updates on) come from tests/browser/auto-updates.spec.js,
# the automatic translation of new pages and posts (the card on a
# language's page off, on without a cap and on, the Translate dialog's
# "Then" section with its checkbox and with the language's line, and both
# "Needs attention" rows) from tests/browser/auto-translations.spec.js,
# UnSpar's states (every state of the Translate dialog with UnSpar, also at
# 1366x768 and 1440x900, the source card and the purchase return) from
# tests/browser/translate-unspar.spec.js and tests/browser/admin-unspar.spec.js,
# the estimate that uses texts of an earlier run and the paused run (in the
# dialog, on Jobs, on its screen and on the Overview) from
# tests/browser/translate-unspar.spec.js,
# DeepL's states (every state of its source card, and the Translate dialog
# with DeepL: the estimate, the amber warning, the finished run, no key and
# a translator who may not manage) from tests/browser/admin-deepl.spec.js,
# the move from Polylang (the Plugins notice, the waiting Overview, the
# preview, the import running and finished) from
# tests/browser/screenshots.spec.js, and the import's card, confirm dialog,
# result and the Overview after the import from
# tests/browser/admin-polylang.spec.js, and a language's Market group open
# and filled, Settings → Content's "Market pages" card, Translations in a
# language that shows market pages, the block editor panel's market rows
# and the go-live dialog of a hidden market language from
# tests/browser/markets.spec.js, and the Adapt dialog, an adapted version
# in the panel and on What changed, the roles on Translations, a page kept
# only in its language and the panel's equivalents from
# tests/browser/market-versions.spec.js. Before every admin shot the layout
# check (expectNoLayoutOverflow() in tests/browser/support.js) fails the run
# when SiteChorus's cards, columns or tables overlap or run past their card
# at that width, naming the file it was about to write.
#
#   tools/ux-screens.sh [--wp-version=<version>] [--states=<states>] [directory] [spec ...]
#
# Without --wp-version: the full set on the newest WordPress the labs support
# ($SITECHORUS_WP_NEWEST) into the directory, then the states that look
# different on the lowest supported one ($SITECHORUS_WP_LOWEST) into
# <directory>/wordpress-<lowest>/. With --wp-version: one pass on that
# version, into the directory.
#
# --states names what to shoot:
#   all                  every screenshot spec (the default)
#   version-differences  the states that differ between WordPress versions:
#                        the block editor panel and its pre-publish check,
#                        the classic editor box, the front-end admin bar
#                        node, and the Translation sources cards that depend
#                        on WordPress 7.0 (WordPress AI)
#   <regular expression> admin-screens.spec.js entries whose name matches,
#                        such as 'strings-|settings-general'
#
# The directory defaults to .lab/screens/<date>/. Each pass adds to
# <directory>/wordpress-versions.tsv the files it took and the WordPress
# version it took them on. The script writes nowhere else.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

# The admin-screens entries that look different from one WordPress version to the next.
VERSION_DIFFERENCES='^(editor-panel-|editor-pre-publish|classic-editor-box|admin-bar-languages|settings-sources)'
ALL_SPECS=(tests/browser/admin-screens.spec.js tests/browser/auto-updates.spec.js tests/browser/auto-translations.spec.js tests/browser/translate-unspar.spec.js tests/browser/admin-unspar.spec.js tests/browser/admin-deepl.spec.js tests/browser/screenshots.spec.js tests/browser/admin-polylang.spec.js tests/browser/title-switcher.spec.js tests/browser/markets.spec.js tests/browser/market-versions.spec.js)

version=""
states="all"
positional=()

for argument in "$@"; do
	case "$argument" in
		--wp-version=*) version="${argument#*=}" ;;
		--states=*) states="${argument#*=}" ;;
		--help | -h)
			sed -n '2,62p' "$0" | sed 's/^# \{0,1\}//'
			exit 0
			;;
		--*) die "Unknown option $argument. See tools/ux-screens.sh --help." ;;
		*) positional+=("$argument") ;;
	esac
done

[ -n "$states" ] || die "--states needs a value: all, version-differences or a regular expression of screen names."

dir="${positional[0]:-${SITECHORUS_BROWSER_SCREENSHOTS:-$SITECHORUS_LAB_DIR/screens/$(date +%Y-%m-%d)}}"
specs=("${positional[@]:1}")
mkdir -p "$dir"
dir="$(cd "$dir" && pwd)"

# One pass: the states on one WordPress version into one directory, and the
# record of which version each new file was taken on.
shoot() {
	local wp="$1" target="$2" chosen="$3" marker status file
	local run_specs=("${specs[@]}")
	local only=""

	mkdir -p "$target"

	if [ "$chosen" = "version-differences" ]; then
		only="$VERSION_DIFFERENCES"
		[ ${#run_specs[@]} -gt 0 ] || run_specs=(tests/browser/admin-screens.spec.js)
	elif [ "$chosen" != "all" ]; then
		only="$chosen"
		[ ${#run_specs[@]} -gt 0 ] || run_specs=(tests/browser/admin-screens.spec.js)
	fi

	[ ${#run_specs[@]} -gt 0 ] || run_specs=("${ALL_SPECS[@]}")

	marker="$(mktemp)"
	say "Shooting $chosen on WordPress $wp into $target."
	set +e
	SITECHORUS_WP_VERSION="$wp" SITECHORUS_SCREENS_ONLY="$only" SITECHORUS_BROWSER_SCREENSHOTS="$target" \
		bash "$SITECHORUS_ROOT/tools/test-browser.sh" "${run_specs[@]}"
	status=$?
	set -e

	# Recorded also when a spec failed, so a partial set still says where it came from.
	while IFS= read -r file; do
		printf '%s\tWordPress %s\t%s\n' "${file#"$dir"/}" "$wp" "$chosen" >>"$dir/wordpress-versions.tsv"
	done < <(find "$target" -maxdepth 1 -name '*.png' -newer "$marker" | sort)
	rm -f "$marker"

	return "$status"
}

if [ ! -s "$dir/wordpress-versions.tsv" ]; then
	printf 'file\ttaken on\tstates\n' >"$dir/wordpress-versions.tsv"
fi

failed=0

if [ -n "$version" ]; then
	shoot "$version" "$dir" "$states" || failed=1
else
	shoot "$SITECHORUS_WP_NEWEST" "$dir" "$states" || failed=1
	if [ "$states" = "all" ] || [ "$states" = "version-differences" ]; then
		shoot "$SITECHORUS_WP_LOWEST" "$dir/wordpress-$SITECHORUS_WP_LOWEST" version-differences || failed=1
	fi
fi

say "Screenshots are in $dir; wordpress-versions.tsv says which WordPress version each was taken on."
[ "$failed" = "0" ] || die "A screenshot spec failed; the set above is incomplete."
