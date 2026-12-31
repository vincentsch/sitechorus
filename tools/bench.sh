#!/usr/bin/env bash
# Measure the front-end performance budget (architecture.md, Performance
# budget) in the WordPress test suite on the bilingual lab fixtures, with
# the block theme (Twenty Twenty-Five) and the pinned classic theme (Twenty
# Twenty-One), and on the market lab fixtures (German (Austria)'s market
# pages against German at the root, block theme). Prints a table, writes
# .lab/bench/latest.json, and fails when a request breaks the budget. Uses
# the throwaway database sitechorus_tests*.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

require_vendor
assert_disposable_db_name "$SITECHORUS_TESTS_DB_NAME"
ensure_db
create_db "$SITECHORUS_TESTS_DB_NAME"

eval "$(bash "$SITECHORUS_ROOT/tools/install-wp-tests.sh" "$SITECHORUS_WP_VERSION")"
export SITECHORUS_WP_CORE_DIR WP_TESTS_DIR
install_classic_theme "$SITECHORUS_WP_CORE_DIR/wp-content/themes"

cd "$SITECHORUS_ROOT"
php vendor/bin/phpunit --configuration phpunit.bench.xml.dist "$@"
