#!/usr/bin/env bash
# Run the integration tests against the WordPress core test suite, once as a
# single site and once as a network, then the tests that need the pinned
# Githuber MD active (with each of its two versions), those that need the
# pinned Polylang, then those that need each pinned SEO plugin active.
# Uses a throwaway database named sitechorus_tests* that the test suite
# empties on every run.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

require_vendor
assert_disposable_db_name "$SITECHORUS_TESTS_DB_NAME"
ensure_db
create_db "$SITECHORUS_TESTS_DB_NAME"

eval "$(bash "$SITECHORUS_ROOT/tools/install-wp-tests.sh" "$SITECHORUS_WP_VERSION")"
export SITECHORUS_WP_CORE_DIR WP_TESTS_DIR
# The test of a classic theme written for Polylang needs the pinned Twenty
# Twenty-One, which WordPress no longer ships.
install_classic_theme "$SITECHORUS_WP_CORE_DIR/wp-content/themes"

cd "$SITECHORUS_ROOT"
php vendor/bin/phpunit --configuration phpunit.integration.xml.dist "$@"
php vendor/bin/phpunit --configuration phpunit.multisite.xml.dist "$@"
# Tests that need Githuber MD active run on their own, so it never affects
# the others, with version 1 and with version 2.
for version in 1 2; do
	SITECHORUS_TEST_GITHUBER=$version php vendor/bin/phpunit --configuration phpunit.integration.xml.dist --group githuber "$@"
done
# Tests that need the pinned Polylang loaded (its fixture site is built with
# Polylang's own functions, then Polylang is switched off) run on their own.
SITECHORUS_TEST_POLYLANG=1 php vendor/bin/phpunit --configuration phpunit.integration.xml.dist --group polylang "$@"

# Tests that need an SEO plugin active run in one pass per plugin, so the
# plugins never affect each other or the other tests. A plugin that needs a
# newer WordPress than the one in use runs on the pinned fallback version.
for plugin in $SITECHORUS_SEO_PLUGINS; do
	version="$(seo_wp_version "$plugin" "$SITECHORUS_WP_VERSION")"
	if [ "$version" != "$SITECHORUS_WP_VERSION" ]; then
		say "The $plugin tests run on WordPress $version: the pinned plugin needs a newer WordPress than $SITECHORUS_WP_VERSION."
	fi
	(
		eval "$(bash "$SITECHORUS_ROOT/tools/install-wp-tests.sh" "$version")"
		export SITECHORUS_WP_CORE_DIR WP_TESTS_DIR
		SITECHORUS_TEST_SEO="$plugin" php vendor/bin/phpunit --configuration phpunit.integration.xml.dist --group "$plugin" "$@"
	)
done
