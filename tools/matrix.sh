#!/usr/bin/env bash
# Run the compatibility matrix locally in Docker, the same matrix as
# .github/workflows/ci.yml: every PHP and WordPress version against MySQL 8,
# MariaDB 10.11 at the lowest and highest versions, and the unsupported-PHP
# guard check. Each cell runs `composer run ci` on a fresh copy of the
# repository with its own database container; the crawl (test:crawl), the
# parity proof (test:parity) and the browser tests (test:browser) run on
# the lowest and highest PHP and WordPress pair on MySQL only, the JavaScript tests (test:js) once, in the
# lowest cell (PHP 8.2, WordPress 6.9.11, MySQL). Composer and npm install
# the locked packages inside each cell; vendor/ and node_modules/ never come
# from the host.
#
#   tools/matrix.sh [--php 8.2,8.3] [--wp 6.9.11] [--db mysql|mariadb] [--keep-going] [--dry-run]
#   tools/matrix.sh --unsupported-php     only the PHP 8.1 and 7.4 guard check
#
# Containers and images are named sitechorus-matrix-*; the script removes
# only the containers it started. Results: .lab/matrix/results/*.json
set -euo pipefail
source "$(dirname "$0")/lib.sh"

declare -A PHP_IMAGES=(
	[8.2]=php:8.2.35-cli-bookworm
	[8.3]=php:8.3.36-cli-bookworm
	[8.4]=php:8.4.27-cli-bookworm
	[8.5]=php:8.5.12-cli-bookworm
)
declare -A DB_IMAGES=(
	[mysql]=mysql:8.0.46
	[mariadb]=mariadb:10.11.19
)
ALL_PHP="8.2,8.3,8.4,8.5"
ALL_WP="$SITECHORUS_WP_LOWEST,$SITECHORUS_WP_NEWEST"
OLD_PHP_IMAGE=php:8.1.34-cli
OLDEST_PARSE_IMAGE=php:7.4.33-cli

php_filter="" wp_filter="" db_filter="" keep_going=0 dry_run=0 unsupported_only=0
while [ $# -gt 0 ]; do
	case "$1" in
		--php) php_filter=$2; shift 2 ;;
		--wp) wp_filter=$2; shift 2 ;;
		--db) db_filter=$2; shift 2 ;;
		--keep-going) keep_going=1; shift ;;
		--dry-run) dry_run=1; shift ;;
		--unsupported-php) unsupported_only=1; shift ;;
		*) sed -n '2,17p' "$0" | sed 's/^# \{0,1\}//'; exit 1 ;;
	esac
done

matrix_dir="$SITECHORUS_LAB_DIR/matrix"
results_dir="$matrix_dir/results"
mkdir -p "$results_dir" "$SITECHORUS_CACHE_DIR/composer" "$SITECHORUS_CACHE_DIR/npm"

# The image gets the Chromium of the locked Playwright version.
playwright_version="$(sed -n 's/^[[:space:]]*"@playwright\/test": "\([0-9][0-9.]*\)".*/\1/p' "$SITECHORUS_ROOT/package.json")"
[ -n "$playwright_version" ] || die "No pinned @playwright/test version in package.json."

# The cells: "php wordpress database".
cells=()
IFS=, read -r -a php_versions <<<"$ALL_PHP"
IFS=, read -r -a wp_versions <<<"$ALL_WP"
for php in "${php_versions[@]}"; do
	for wp in "${wp_versions[@]}"; do
		cells+=("$php $wp mysql")
	done
done
cells+=("${php_versions[0]} ${wp_versions[0]} mariadb")
cells+=("${php_versions[-1]} ${wp_versions[-1]} mariadb")

matches() {
	local filter=$1 value=$2
	[ -z "$filter" ] || [[ ",$filter," == *",$value,"* ]]
}

run() {
	say "+ $*"
	[ "$dry_run" = "1" ] || "$@"
}

record() {
	local label=$1 status=$2 seconds=$3
	[ "$dry_run" = "1" ] && return
	printf '{"cell":"%s","status":"%s","seconds":%s,"finished_at":"%s"}\n' \
		"$label" "$status" "$seconds" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" >"$results_dir/$label.json"
}

current_db=""
cleanup_cell() {
	[ -n "$current_db" ] && docker rm --force "$current_db" >/dev/null 2>&1 || true
	current_db=""
}
trap cleanup_cell EXIT

run_cell() {
	local php=$1 wp=$2 db=$3
	local label="php${php}-wp${wp}-${db}"
	local name="sitechorus-matrix-${label//./-}"
	local image="sitechorus-matrix-php:$php"
	local stage="$matrix_dir/work/$label"

	say ""
	say "=== PHP $php, WordPress $wp, ${DB_IMAGES[$db]} ==="
	if ! run docker build --quiet --file "$SITECHORUS_ROOT/tools/matrix.Dockerfile" \
		--build-arg PHP_IMAGE="${PHP_IMAGES[$php]}" --build-arg PLAYWRIGHT_VERSION="$playwright_version" \
		--tag "$image" "$SITECHORUS_ROOT/tools" >/dev/null; then
		record "$label" failed 0
		return 1
	fi

	if [ "$dry_run" != "1" ]; then
		rm -rf "$stage"
		mkdir -p "$stage"
		rsync -a --exclude=/.lab --exclude=/.vroni --exclude=/vendor --exclude=/node_modules --exclude=/.git "$SITECHORUS_ROOT/" "$stage/"
	fi

	# The cell joins its database container's network namespace and reaches the
	# database on 127.0.0.1, so no Docker network has to be created. Cleanup
	# owns the container only once this run has created it, by its ID, so a
	# name clash with another run never removes that run's container.
	local started=$SECONDS status=passed db_id="" crawl=0 js=0
	# The crawl, the parity proof and the browser tests seed and serve lab
	# sites over HTTP, so they run on the lowest and the highest PHP and
	# WordPress pair on MySQL only (SITECHORUS_CRAWL, SITECHORUS_PARITY and
	# SITECHORUS_BROWSER).
	if [ "$db" = "mysql" ] && { [ "$php $wp" = "${php_versions[0]} ${wp_versions[0]}" ] || [ "$php $wp" = "${php_versions[-1]} ${wp_versions[-1]}" ]; }; then
		crawl=1
	fi
	# The JavaScript tests depend on Node only: once, in the lowest cell (SITECHORUS_JS).
	if [ "$db" = "mysql" ] && [ "$php $wp" = "${php_versions[0]} ${wp_versions[0]}" ]; then
		js=1
	fi
	say "+ docker run --detach --name $name-db ${DB_IMAGES[$db]}"
	if [ "$dry_run" = "1" ]; then
		db_id="dry-run"
	elif db_id="$(docker run --detach --name "$name-db" --label sitechorus.role=matrix \
		--tmpfs /var/lib/mysql:rw,size=1g \
		--env MYSQL_ROOT_PASSWORD=sitechorus --env MARIADB_ROOT_PASSWORD=sitechorus \
		"${DB_IMAGES[$db]}")" && [ -n "$db_id" ]; then
		current_db="$db_id"
	else
		db_id=""
	fi

	if [ -z "$db_id" ]; then
		status=failed
	elif ! run docker run --rm --name "$name" --network "container:$db_id" --label sitechorus.role=matrix \
		--user "$(id -u):$(id -g)" --shm-size=512m \
		--volume "$stage:/workspace" \
		--volume "$SITECHORUS_CACHE_DIR:/cache" \
		--env HOME=/tmp --env COMPOSER_HOME=/tmp/composer --env COMPOSER_CACHE_DIR=/cache/composer \
		--env npm_config_cache=/cache/npm --env npm_config_update_notifier=false \
		--env SITECHORUS_CACHE_DIR=/cache \
		--env SITECHORUS_DB_HOST=127.0.0.1:3306 --env SITECHORUS_DB_PASSWORD=sitechorus \
		--env SITECHORUS_WP_VERSION="$wp" --env SITECHORUS_CRAWL="$crawl" \
		--env SITECHORUS_BROWSER="$crawl" --env SITECHORUS_PARITY="$crawl" --env SITECHORUS_JS="$js" \
		"$image" bash -c 'composer install --no-interaction --no-progress --quiet \
			&& { [ "$SITECHORUS_JS$SITECHORUS_BROWSER" = 00 ] || npm ci --no-audit --no-fund --loglevel=error; } \
			&& composer run ci'; then
		status=failed
	fi

	cleanup_cell
	record "$label" "$status" $((SECONDS - started))
	say "=== $label: $status ==="
	[ "$status" = "passed" ]
}

run_unsupported_php_cell() {
	local label="unsupported-php" started=$SECONDS status=passed
	say ""
	say "=== Unsupported PHP: one notice, plugin stays inert; main file parses on PHP 7.4 ==="
	if ! run docker run --rm --name sitechorus-matrix-old-php --label sitechorus.role=matrix \
		--user "$(id -u):$(id -g)" --volume "$SITECHORUS_ROOT:/workspace:ro" --workdir /workspace \
		"$OLD_PHP_IMAGE" php tools/runtime-guard-smoke.php php; then
		status=failed
	fi
	if ! run docker run --rm --name sitechorus-matrix-oldest-php --label sitechorus.role=matrix \
		--user "$(id -u):$(id -g)" --volume "$SITECHORUS_ROOT:/workspace:ro" --workdir /workspace \
		"$OLDEST_PARSE_IMAGE" sh -c 'php -l sitechorus.php && php -l uninstall.php && php tools/runtime-guard-smoke.php php'; then
		status=failed
	fi
	record "$label" "$status" $((SECONDS - started))
	say "=== $label: $status ==="
	[ "$status" = "passed" ]
}

require_docker
failed=()

if [ "$unsupported_only" = "1" ]; then
	run_unsupported_php_cell || die "Unsupported PHP check failed."
	say "Unsupported PHP check passed."
	exit 0
fi

for cell in "${cells[@]}"; do
	read -r php wp db <<<"$cell"
	matches "$php_filter" "$php" && matches "$wp_filter" "$wp" && matches "$db_filter" "$db" || continue
	if ! run_cell "$php" "$wp" "$db"; then
		failed+=("php$php-wp$wp-$db")
		[ "$keep_going" = "1" ] || break
	fi
done

if [ -z "$php_filter$wp_filter$db_filter" ] && { [ ${#failed[@]} -eq 0 ] || [ "$keep_going" = "1" ]; }; then
	run_unsupported_php_cell || failed+=("unsupported-php")
fi

say ""
if [ ${#failed[@]} -gt 0 ]; then
	die "Matrix failed: ${failed[*]}"
fi
say "Matrix passed."
