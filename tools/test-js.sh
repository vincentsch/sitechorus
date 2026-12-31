#!/usr/bin/env bash
# Run the JavaScript unit tests (Jest, with the size budget of the suggestion
# bar), then rebuild assets/build and fail when the committed built files
# differ from what the sources produce.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

# The version matrix runs the JavaScript tests once, in its lowest cell: they
# depend on Node only, not on the PHP, WordPress or database version.
if [ "${SITECHORUS_JS:-1}" = "0" ]; then
	say "The JavaScript tests run in the lowest matrix cell only; skipped here."
	exit 0
fi

command -v node >/dev/null 2>&1 || die "Node is needed for the JavaScript build. Install the version in .nvmrc ($(cat "$SITECHORUS_ROOT/.nvmrc")), for example with nvm use."
command -v npm >/dev/null 2>&1 || die "npm is needed for the JavaScript build. It comes with Node; install the version in .nvmrc."

cd "$SITECHORUS_ROOT"

if [ "$(node --version)" != "v$(cat .nvmrc)" ]; then
	say "Note: Node $(node --version) is running; the project uses $(cat .nvmrc) from .nvmrc."
fi

require_node_modules

npm run --silent test:js
npm run --silent build >/dev/null

# Compare only once the built files are tracked, so the first build passes.
if git rev-parse --is-inside-work-tree >/dev/null 2>&1 && [ -n "$(git ls-files assets/build)" ]; then
	if ! git diff --quiet -- assets/build || [ -n "$(git ls-files --others --exclude-standard assets/build)" ]; then
		git status --short -- assets/build >&2
		die "The built files in assets/build are out of date. Run npm run build and commit them."
	fi
fi

say "JavaScript tests passed and assets/build is up to date."
