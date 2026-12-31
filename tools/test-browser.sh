#!/usr/bin/env bash
# Browser tests (Playwright with axe, headless Chromium) of what visitors see
# and of the admin screens: the standalone language switcher in its three
# layouts, the classic menu item and the suggestion bar, in German (left to
# right) and Arabic (right to left), with the keyboard only where it matters
# and no cookies for anonymous visitors; and the admin's first run from
# activation to a live second language, with the keyboard only, with axe on
# every state and with JavaScript off; translating from Translations, a run
# in the background under Jobs and the retry of a failed item, with
# WordPress AI backed by the tests' fake AI client; SiteChorus in the block
# editor, the classic editor (tools/lab/classic-editor.php opens chosen
# posts in it) and the post lists; connecting UnSpar through the fake
# UnSpar inside the labs (tools/lab/fake-unspar.php, with its consent
# page); adding a DeepL key and translating with DeepL through the fake
# DeepL inside the labs (tools/lab/fake-deepl.php, with its test keys).
# Every admin state checked with axe is also checked for layout:
# SiteChorus's cards, columns and tables may not overlap or run past their
# card (expectNoLayoutOverflow() in tests/browser/support.js). Three
# disposable labs: browser-block
# and browser-classic are seeded with the bilingual seed plus
# tools/lab/seed-browser.php (Twenty Twenty-Five and Twenty Twenty-One);
# browser-plain is the plain seed plus tools/lab/seed-browser-plain.php (one
# language, SiteChorus not activated yet); browser-polylang is the polylang
# seed (a small bilingual Polylang site, Polylang active) for the import
# from Polylang. After the browser tests, tools/lab/import-scenario.sh runs
# the import on import-myisam, the polylang seed with every table on
# MyISAM. They are destroyed again afterwards, also on failure (KEEP_LAB=1
# keeps them).
# SITECHORUS_BROWSER_SCREENSHOTS=<dir> saves screenshots at 390, 768 and
# 1440 px into that directory (composer run ux:screens). No request leaves
# the labs.
#
#   tools/test-browser.sh [playwright test arguments]
set -euo pipefail
source "$(dirname "$0")/lib.sh"

# The version matrix runs the browser tests on its lowest and highest cell only.
if [ "${SITECHORUS_BROWSER:-1}" = "0" ]; then
	say "The browser tests run on the lowest and highest matrix cells only; skipped here."
	exit 0
fi

require_vendor
command -v node >/dev/null 2>&1 || die "Node is needed for the browser tests. Install the version in .nvmrc ($(cat "$SITECHORUS_ROOT/.nvmrc")), for example with nvm use."
command -v npm >/dev/null 2>&1 || die "npm is needed for the browser tests. It comes with Node; install the version in .nvmrc."

cd "$SITECHORUS_ROOT"

if [ "$(node --version)" != "v$(cat .nvmrc)" ]; then
	say "Note: Node $(node --version) is running; the project uses $(cat .nvmrc) from .nvmrc."
fi

require_node_modules

# Playwright's own Chromium (never a personal browser profile). The matrix
# image has it in PLAYWRIGHT_BROWSERS_PATH already, with its libraries.
if ! node -e 'process.exit(require("fs").existsSync(require("playwright-core").chromium.executablePath()) ? 0 : 1)'; then
	say "Installing Playwright's Chromium."
	npx playwright install chromium
fi

labs=(browser-block browser-classic browser-plain browser-polylang import-myisam)
data_dir="$SITECHORUS_LAB_DIR/browser"
mkdir -p "$data_dir"

cleanup() {
	if [ "${KEEP_LAB:-0}" != "1" ]; then
		local lab
		for lab in "${labs[@]}"; do
			bash "$SITECHORUS_ROOT/tools/lab.sh" destroy "$lab" >/dev/null 2>&1 || true
		done
	fi
}
trap cleanup EXIT

for lab in "${labs[@]}"; do
	theme=${lab#browser-}
	bash "$SITECHORUS_ROOT/tools/lab.sh" destroy "$lab" >/dev/null 2>&1 || true
	say "Seeding the $theme lab."
	if [ "$lab" = "import-myisam" ]; then
		bash "$SITECHORUS_ROOT/tools/lab.sh" create "$lab" --seed polylang --engine myisam --no-server >/dev/null
		continue
	elif [ "$theme" = "polylang" ]; then
		bash "$SITECHORUS_ROOT/tools/lab.sh" create "$lab" --seed polylang >/dev/null
		bash "$SITECHORUS_ROOT/tools/lab.sh" wp "$lab" -- eval-file "$SITECHORUS_ROOT/tools/lab/seed-browser-polylang.php" >"$data_dir/$lab.json"
		continue
	elif [ "$theme" = "plain" ]; then
		bash "$SITECHORUS_ROOT/tools/lab.sh" create "$lab" --seed plain >/dev/null
		bash "$SITECHORUS_ROOT/tools/lab.sh" wp "$lab" -- eval-file "$SITECHORUS_ROOT/tools/lab/seed-browser-plain.php" >"$data_dir/$lab.json"
	else
		bash "$SITECHORUS_ROOT/tools/lab.sh" create "$lab" --seed bilingual --theme "$theme" >/dev/null
		bash "$SITECHORUS_ROOT/tools/lab.sh" wp "$lab" -- eval-file "$SITECHORUS_ROOT/tools/lab/seed-browser.php" >"$data_dir/$lab.json"
	fi
	# WordPress AI backed by the tests' fake AI client, for the Translate dialog and runs.
	mkdir -p "$SITECHORUS_LAB_DIR/sites/$lab/wordpress/wp-content/mu-plugins"
	cp "$SITECHORUS_ROOT/tools/lab/fake-ai-client.php" "$SITECHORUS_LAB_DIR/sites/$lab/wordpress/wp-content/mu-plugins/sitechorus-lab-fake-ai-client.php"
	# The classic editor for the posts a test marks (tools/lab/editor-scenario.php classic).
	cp "$SITECHORUS_ROOT/tools/lab/classic-editor.php" "$SITECHORUS_LAB_DIR/sites/$lab/wordpress/wp-content/mu-plugins/sitechorus-lab-classic-editor.php"
	# A fake UnSpar inside the lab, with its consent page, for connecting UnSpar.
	cp "$SITECHORUS_ROOT/tools/lab/fake-unspar.php" "$SITECHORUS_LAB_DIR/sites/$lab/wordpress/wp-content/mu-plugins/sitechorus-lab-fake-unspar.php"
	# A fake DeepL inside the lab, with its test keys, for adding a key and DeepL runs.
	cp "$SITECHORUS_ROOT/tools/lab/fake-deepl.php" "$SITECHORUS_LAB_DIR/sites/$lab/wordpress/wp-content/mu-plugins/sitechorus-lab-fake-deepl.php"
done

lab_url() {
	# shellcheck disable=SC1090
	source "$SITECHORUS_LAB_DIR/sites/$1/lab.env"
	printf 'http://127.0.0.1:%s' "$LAB_PORT"
}

export SITECHORUS_BROWSER_BLOCK_URL SITECHORUS_BROWSER_CLASSIC_URL SITECHORUS_BROWSER_PLAIN_URL SITECHORUS_BROWSER_POLYLANG_URL
SITECHORUS_BROWSER_BLOCK_URL="$(lab_url browser-block)"
SITECHORUS_BROWSER_CLASSIC_URL="$(lab_url browser-classic)"
SITECHORUS_BROWSER_PLAIN_URL="$(lab_url browser-plain)"
SITECHORUS_BROWSER_POLYLANG_URL="$(lab_url browser-polylang)"
# What the seed scripts printed, and the labs' names for WP-CLI.
export SITECHORUS_BROWSER_BLOCK_SEED="$data_dir/browser-block.json"
export SITECHORUS_BROWSER_CLASSIC_SEED="$data_dir/browser-classic.json"
export SITECHORUS_BROWSER_PLAIN_SEED="$data_dir/browser-plain.json"
export SITECHORUS_BROWSER_POLYLANG_SEED="$data_dir/browser-polylang.json"
export SITECHORUS_BROWSER_BLOCK_LAB=browser-block
export SITECHORUS_BROWSER_CLASSIC_LAB=browser-classic
export SITECHORUS_BROWSER_PLAIN_LAB=browser-plain
export SITECHORUS_BROWSER_POLYLANG_LAB=browser-polylang
export SITECHORUS_LAB_DIR SITECHORUS_CACHE_DIR

if [ -n "${SITECHORUS_BROWSER_SCREENSHOTS:-}" ]; then
	mkdir -p "$SITECHORUS_BROWSER_SCREENSHOTS"
	SITECHORUS_BROWSER_SCREENSHOTS="$(cd "$SITECHORUS_BROWSER_SCREENSHOTS" && pwd)"
	export SITECHORUS_BROWSER_SCREENSHOTS
	say "Screenshots go to $SITECHORUS_BROWSER_SCREENSHOTS."
fi

say "Running the browser tests against $SITECHORUS_BROWSER_BLOCK_URL (block), $SITECHORUS_BROWSER_CLASSIC_URL (classic) and $SITECHORUS_BROWSER_PLAIN_URL (plain)."
npx playwright test "$@"

# The import from Polylang on a lab without transactions (MyISAM).
bash "$SITECHORUS_ROOT/tools/lab/import-scenario.sh" import-myisam

# SiteChorus never makes a request outside the labs.
for lab in "${labs[@]}"; do
	log="$SITECHORUS_LAB_DIR/sites/$lab/wordpress/wp-content/sitechorus-lab-http.log"
	if [ -s "$log" ] && grep '"from_sitechorus":true' "$log" | grep -q '"loopback":false'; then
		die "SiteChorus made a request outside the $lab lab: $(grep '"from_sitechorus":true' "$log" | grep '"loopback":false' | head -n 1)"
	fi
done
say "The browser tests passed."
