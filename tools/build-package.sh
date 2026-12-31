#!/usr/bin/env bash
# Build the installable zip: .lab/build/sitechorus.zip, rooted at sitechorus/,
# with production-only Composer autoloading and without anything listed in
# .distignore. Prints the zip path.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

build_dir="$SITECHORUS_LAB_DIR/build"
stage="$build_dir/package/sitechorus"
zip_file="$build_dir/sitechorus.zip"

rm -rf "$build_dir/package" "$zip_file"
mkdir -p "$stage"

# .distignore entries name paths at the repository root.
excludes="$(mktemp)"
trap 'rm -f "$excludes"' EXIT
sed -e '/^\s*$/d' -e '/^#/d' -e 's|^/*|/|' "$SITECHORUS_ROOT/.distignore" >"$excludes"
echo "/vendor" >>"$excludes"

# composer.json and composer.lock ship so reviewers can see the bundled dependencies.
rsync -a --exclude-from="$excludes" "$SITECHORUS_ROOT/" "$stage/"
# Plugin Check expects no extra markdown files in a plugin, so the notices ship as text.
cp "$SITECHORUS_ROOT/THIRD_PARTY_NOTICES.md" "$stage/THIRD_PARTY_NOTICES.txt"

# Composer names the autoloader after the lock file's hash unless told
# otherwise, which would clash with any other autoloader built from the same
# lock (such as the development vendor/ that runs WP-CLI).
export COMPOSER_ROOT_VERSION
COMPOSER_ROOT_VERSION="$(sed -n "s/^ \* Version: *//p" "$SITECHORUS_ROOT/sitechorus.php")"
composer config --working-dir="$stage" autoloader-suffix SiteChorusPlugin
composer install --working-dir="$stage" --no-dev --no-interaction --no-progress --prefer-dist \
	--optimize-autoloader --classmap-authoritative --quiet
cp "$SITECHORUS_ROOT/composer.json" "$stage/composer.json"

# The libraries' notes for their own developers stay out; their licences ship.
(cd "$build_dir/package" && zip -qr -X "$zip_file" sitechorus \
	-x 'sitechorus/vendor/*/AGENTS.md' 'sitechorus/vendor/*/CLAUDE.md' 'sitechorus/vendor/*/README.md')
sha256sum "$zip_file" | awk '{print $1}' >"$zip_file.sha256"

say "Built $zip_file ($(du -h "$zip_file" | cut -f1), sha256 $(cat "$zip_file.sha256"))."
echo "$zip_file"
