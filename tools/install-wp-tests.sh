#!/usr/bin/env bash
# Install WordPress and the WordPress core test suite for one version into the
# project cache. Prints the two paths the integration tests need.
#
#   tools/install-wp-tests.sh [wordpress-version]
set -euo pipefail
source "$(dirname "$0")/lib.sh"

version="${1:-$SITECHORUS_WP_VERSION}"
core_dir="$SITECHORUS_CACHE_DIR/wordpress-$version"
tests_dir="$SITECHORUS_CACHE_DIR/wordpress-tests-lib-$version"

if [ ! -f "$core_dir/wp-settings.php" ]; then
	say "Downloading WordPress $version."
	archive="$SITECHORUS_CACHE_DIR/downloads/wordpress-$version.zip"
	cached_download "https://wordpress.org/wordpress-$version.zip" "$archive"
	staging="$(mktemp -d "$SITECHORUS_CACHE_DIR/.core-XXXXXX")"
	unzip -q "$archive" -d "$staging"
	rm -rf "$core_dir"
	mv "$staging/wordpress" "$core_dir"
	rm -rf "$staging"
fi

if [ ! -f "$tests_dir/includes/bootstrap.php" ]; then
	say "Downloading the WordPress $version test suite."
	archive="$SITECHORUS_CACHE_DIR/downloads/wordpress-develop-$version.zip"
	cached_download "https://github.com/WordPress/wordpress-develop/archive/refs/tags/$version.zip" "$archive"
	staging="$(mktemp -d "$SITECHORUS_CACHE_DIR/.tests-XXXXXX")"
	unzip -q "$archive" "wordpress-develop-$version/tests/phpunit/includes/*" "wordpress-develop-$version/tests/phpunit/data/*" -d "$staging"
	rm -rf "$tests_dir"
	mkdir -p "$tests_dir"
	mv "$staging/wordpress-develop-$version/tests/phpunit/includes" "$tests_dir/includes"
	mv "$staging/wordpress-develop-$version/tests/phpunit/data" "$tests_dir/data"
	rm -rf "$staging"
fi

install_githuber "$core_dir/wp-content/plugins"
install_githuber "$core_dir/wp-content/plugins" 1
install_polylang "$core_dir/wp-content/plugins"

for plugin in $SITECHORUS_SEO_PLUGINS; do
	install_seo_plugin "$plugin" "$core_dir/wp-content/plugins" >/dev/null
done

echo "SITECHORUS_WP_CORE_DIR=$core_dir"
echo "WP_TESTS_DIR=$tests_dir"
