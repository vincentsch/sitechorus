#!/usr/bin/env bash
# Shared settings and helpers for the SiteChorus developer scripts.
# Source this file; do not run it.

SITECHORUS_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SITECHORUS_LAB_DIR="${SITECHORUS_LAB_DIR:-$SITECHORUS_ROOT/.lab}"
SITECHORUS_CACHE_DIR="${SITECHORUS_CACHE_DIR:-$SITECHORUS_LAB_DIR/cache}"
# The lowest WordPress SiteChorus supports, the default of every script, and
# the newest one the labs and the version matrix support.
SITECHORUS_WP_LOWEST="6.9.11"
SITECHORUS_WP_NEWEST="7.1.4"
SITECHORUS_WP_VERSION="${SITECHORUS_WP_VERSION:-$SITECHORUS_WP_LOWEST}"
SITECHORUS_PLUGIN_CHECK_VERSION="2.2.0"
# Githuber MD, the Markdown plugin whose posts SiteChorus segments: the
# current WordPress.org release, pinned for the integration tests and the
# labs, and a release of version 1, which has other classes, for the
# integration tests.
SITECHORUS_GITHUBER_VERSION="2.0.2"
SITECHORUS_GITHUBER_SHA256="aa895a9b394881c687fdbad3f6a5a8383d708ae07125a2f075c7f3cbfdb9faed"
SITECHORUS_GITHUBER_1_VERSION="1.16.3"
SITECHORUS_GITHUBER_1_SHA256="95194ca4272a1a6e8cf4110ed72c2d05bc8a43dd508a1e3a5b54e37ad172bcf5"
# Polylang, the multilingual plugin SiteChorus imports from: the current
# WordPress.org release, pinned for the integration tests (group polylang)
# and the polylang lab seed.
SITECHORUS_POLYLANG_VERSION="3.9.2"
SITECHORUS_POLYLANG_SHA256="90d695711f642efd942d9b7ce25698827b7332a7b26222dfd21719c300e5f9cb"
# TranslatePress (the free translatepress-multilingual), which the comparison
# benchmark (tools/bench-compare.sh) measures next to SiteChorus and
# Polylang: the current WordPress.org release, pinned by version and SHA-256.
# Its main file is index.php.
SITECHORUS_TRANSLATEPRESS_VERSION="3.4.3"
SITECHORUS_TRANSLATEPRESS_SHA256="c2cfa1ea8091e386e64f0b4af120f79f9102ec62ffc2ca4a4d68fd24219b9323"
# Plugins the Polylang parity lab runs next to Polylang and SiteChorus, as
# the site it is shaped after does: the current WordPress.org releases that
# still run on the lowest supported PHP (Contact Form 7 6.2 needs PHP 8.3).
# Each entry: the WordPress.org slug, version, SHA-256 of the zip and the
# plugin's main file.
SITECHORUS_PARITY_PLUGINS="classic-editor contact-form-7 redirection"
SITECHORUS_PIN_CLASSIC_EDITOR="classic-editor 1.7.0 7cc7799b0b7d820fbb7528dbff8027c736e52513992416cb37279f44d3d9dd77 classic-editor.php"
SITECHORUS_PIN_CONTACT_FORM_7="contact-form-7 6.1.7 aedc5cc878e1e62187882286e0711168491d744be547addc063311999ef1468d wp-contact-form-7.php"
SITECHORUS_PIN_REDIRECTION="redirection 5.10.1 f68a4be447ecba00c64e8a39d7517807ed49cc18e77b7a364c20cb31848235b7 redirection.php"
# The SEO plugins SiteChorus works with, pinned for the integration tests
# (groups tsf, yoast, rank-math) and the SEO labs (--seo). Each entry: the
# WordPress.org slug, version, SHA-256 of the zip, the plugin's main file
# and the lowest WordPress version it supports.
SITECHORUS_SEO_PLUGINS="tsf yoast rank-math"
SITECHORUS_SEO_TSF="autodescription 5.2.0 36292cd74e727453441670ec153b93c20392dbb2443789683d8bca863f89fb4f autodescription.php 7.0"
SITECHORUS_SEO_YOAST="wordpress-seo 28.8 27cc01cb149db7186ef750552a5cc2ae5028933473886e419918af273b075105 wp-seo.php 7.0"
SITECHORUS_SEO_RANK_MATH="seo-by-rank-math 1.0.281 d3d464bb2b3b619e46cd93c16a8d21073c473bd411867c1c8d73110debd0ba29 rank-math.php 6.7"
# The pinned WordPress the SEO tests and labs use when the version in use is
# older than a plugin supports (The SEO Framework and Yoast SEO need 7.0).
SITECHORUS_SEO_WP_FALLBACK="7.1.4"
# Twenty Twenty-One, the classic theme of the bilingual lab seed and the bench
# (accessible submenus, a primary menu location and a footer widget area).
SITECHORUS_CLASSIC_THEME_VERSION="2.9"
SITECHORUS_CLASSIC_THEME_SHA256="51d4ac1dcaef18b0e35a1a313bce8115d3aa4ff315bb1143f95c223c38817d8b"
# WordPress's MCP adapter, which offers the site's abilities to AI tools over
# MCP: its GitHub release zip, pinned for the abilities end-to-end check.
SITECHORUS_MCP_ADAPTER_VERSION="0.7.3"
SITECHORUS_MCP_ADAPTER_SHA256="425fe58a58a4ab938d8135556c8baf272f11cd2622b49b3ddfed43cdebff942d"

# The project's own database container. It is used unless SITECHORUS_DB_HOST
# points somewhere else (a local MySQL server, or the matrix's database).
SITECHORUS_DB_CONTAINER="sitechorus-db"
SITECHORUS_DB_VOLUME="sitechorus-db-data"
SITECHORUS_DB_IMAGE="${SITECHORUS_DB_IMAGE:-mysql:8.0.46}"
SITECHORUS_DB_PORT="${SITECHORUS_DB_PORT:-33460}"

if [ -z "${SITECHORUS_DB_HOST:-}" ]; then
	SITECHORUS_DB_MANAGED=1
	SITECHORUS_DB_HOST="127.0.0.1:$SITECHORUS_DB_PORT"
	SITECHORUS_DB_USER="${SITECHORUS_DB_USER:-root}"
	SITECHORUS_DB_PASSWORD="${SITECHORUS_DB_PASSWORD-sitechorus}"
else
	SITECHORUS_DB_MANAGED=0
	SITECHORUS_DB_USER="${SITECHORUS_DB_USER:-root}"
	SITECHORUS_DB_PASSWORD="${SITECHORUS_DB_PASSWORD-}"
fi

SITECHORUS_TESTS_DB_NAME="${SITECHORUS_TESTS_DB_NAME:-sitechorus_tests}"
WP_CLI="$SITECHORUS_ROOT/vendor/wp-cli/wp-cli/php/boot-fs.php"

export SITECHORUS_DB_HOST SITECHORUS_DB_USER SITECHORUS_DB_PASSWORD SITECHORUS_TESTS_DB_NAME

say() {
	printf '%s\n' "$*" >&2
}

die() {
	printf 'Error: %s\n' "$*" >&2
	exit 1
}

# Refuse any database that is not clearly a throwaway SiteChorus database.
assert_disposable_db_name() {
	case "$1" in
		sitechorus_tests | sitechorus_tests_* | sitechorus_lab_*) ;;
		*) die "Refusing to use database '$1'. Test and lab databases must be named sitechorus_tests* or sitechorus_lab_*." ;;
	esac
}

db_host_name() {
	printf '%s' "${SITECHORUS_DB_HOST%%:*}"
}

db_port() {
	case "$SITECHORUS_DB_HOST" in
		*:*) printf '%s' "${SITECHORUS_DB_HOST##*:}" ;;
		*) printf '3306' ;;
	esac
}

mysql_client() {
	MYSQL_PWD="$SITECHORUS_DB_PASSWORD" mysql --protocol=TCP -h "$(db_host_name)" -P "$(db_port)" -u "$SITECHORUS_DB_USER" "$@"
}

require_docker() {
	command -v docker >/dev/null 2>&1 || die "Docker is needed for the project database. Install Docker, or set SITECHORUS_DB_HOST to a MySQL server you can use for throwaway databases."
}

# Start the project's database container when it is in use and not running.
ensure_db() {
	if [ "$SITECHORUS_DB_MANAGED" = "1" ]; then
		require_docker
		local state
		state="$(docker inspect -f '{{.State.Running}}' "$SITECHORUS_DB_CONTAINER" 2>/dev/null || true)"
		if [ "$state" = "false" ]; then
			docker start "$SITECHORUS_DB_CONTAINER" >/dev/null
		elif [ -z "$state" ]; then
			say "Starting the SiteChorus database container ($SITECHORUS_DB_CONTAINER on $SITECHORUS_DB_HOST)."
			docker run --detach --name "$SITECHORUS_DB_CONTAINER" \
				--label sitechorus.role=database \
				--publish "127.0.0.1:$SITECHORUS_DB_PORT:3306" \
				--volume "$SITECHORUS_DB_VOLUME:/var/lib/mysql" \
				--env MYSQL_ROOT_PASSWORD="$SITECHORUS_DB_PASSWORD" \
				"$SITECHORUS_DB_IMAGE" >/dev/null
		fi
	fi

	local attempt
	for attempt in $(seq 1 90); do
		if mysql_client -e 'SELECT 1' >/dev/null 2>&1; then
			return 0
		fi
		sleep 1
	done
	die "The database at $SITECHORUS_DB_HOST did not answer."
}

create_db() {
	assert_disposable_db_name "$1"
	mysql_client -e "CREATE DATABASE IF NOT EXISTS \`$1\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
}

drop_db() {
	assert_disposable_db_name "$1"
	mysql_client -e "DROP DATABASE IF EXISTS \`$1\`"
}

require_vendor() {
	[ -f "$WP_CLI" ] || die "Development dependencies are missing. Run composer install first."
}

# Install the locked JavaScript packages when they are missing or older than
# the lock file. A node_modules that is a link belongs to another checkout, and
# `npm ci` would empty that one, so a linked folder is used as it is.
require_node_modules() {
	if [ -L node_modules ] && [ -d node_modules ]; then
		say "Note: node_modules is a link to $(readlink -f node_modules); its packages are used as they are."
		return 0
	fi
	if [ ! -d node_modules ] || [ package-lock.json -nt node_modules ]; then
		say "Installing the JavaScript packages from package-lock.json."
		npm ci --no-audit --no-fund
		touch node_modules
	fi
}

wp_cli() {
	php -d memory_limit=512M "$WP_CLI" "$@"
}

# Download a file once into the cache and check its SHA-256 when one is given.
cached_download() {
	local url=$1 destination=$2 sha256=${3:-}
	if [ ! -s "$destination" ]; then
		mkdir -p "$(dirname "$destination")"
		curl -fsSL --retry 3 "$url" -o "$destination.part"
		mv "$destination.part" "$destination"
	fi
	if [ -n "$sha256" ]; then
		echo "$sha256  $destination" | sha256sum --check --quiet - || die "Checksum mismatch for $destination."
	fi
}

# Put the pinned Githuber MD into a WordPress plugins directory once: the
# current release as wp-githuber-md, or with a second argument of 1 the
# pinned version 1 as wp-githuber-md-1.
install_githuber() {
	local plugins_dir=$1 major=${2:-} folder=wp-githuber-md version=$SITECHORUS_GITHUBER_VERSION sha256=$SITECHORUS_GITHUBER_SHA256 archive staging
	if [ "$major" = 1 ]; then
		folder=wp-githuber-md-1 version=$SITECHORUS_GITHUBER_1_VERSION sha256=$SITECHORUS_GITHUBER_1_SHA256
	fi
	if grep -qE "Version: +${version//./\\.}\$" "$plugins_dir/$folder/githuber-md.php" 2>/dev/null; then
		return
	fi
	archive="$SITECHORUS_CACHE_DIR/downloads/wp-githuber-md.$version.zip"
	cached_download "https://downloads.wordpress.org/plugin/wp-githuber-md.$version.zip" "$archive" "$sha256"
	mkdir -p "$plugins_dir"
	staging="$(mktemp -d "$plugins_dir/.githuber-XXXXXX")"
	unzip -q "$archive" -d "$staging"
	rm -rf "${plugins_dir:?}/$folder"
	mv "$staging/wp-githuber-md" "$plugins_dir/$folder"
	rm -rf "$staging"
}

# Put the pinned Polylang into a WordPress plugins directory once.
install_polylang() {
	local plugins_dir=$1 archive
	if [ -f "$plugins_dir/polylang/.sitechorus-$SITECHORUS_POLYLANG_VERSION" ]; then
		return
	fi
	archive="$SITECHORUS_CACHE_DIR/downloads/polylang.$SITECHORUS_POLYLANG_VERSION.zip"
	cached_download "https://downloads.wordpress.org/plugin/polylang.$SITECHORUS_POLYLANG_VERSION.zip" "$archive" "$SITECHORUS_POLYLANG_SHA256"
	rm -rf "${plugins_dir:?}/polylang"
	mkdir -p "$plugins_dir"
	unzip -q "$archive" -d "$plugins_dir"
	[ -f "$plugins_dir/polylang/polylang.php" ] || die "The Polylang $SITECHORUS_POLYLANG_VERSION zip has no polylang.php."
	touch "$plugins_dir/polylang/.sitechorus-$SITECHORUS_POLYLANG_VERSION"
}

# Put the pinned classic theme into a WordPress themes directory once.
install_classic_theme() {
	local themes_dir=$1 archive
	if [ -f "$themes_dir/twentytwentyone/style.css" ] && grep -q "^Version: $SITECHORUS_CLASSIC_THEME_VERSION\$" "$themes_dir/twentytwentyone/style.css"; then
		return
	fi
	archive="$SITECHORUS_CACHE_DIR/downloads/twentytwentyone.$SITECHORUS_CLASSIC_THEME_VERSION.zip"
	cached_download "https://downloads.wordpress.org/theme/twentytwentyone.$SITECHORUS_CLASSIC_THEME_VERSION.zip" "$archive" "$SITECHORUS_CLASSIC_THEME_SHA256"
	rm -rf "$themes_dir/twentytwentyone"
	mkdir -p "$themes_dir"
	unzip -q "$archive" -d "$themes_dir"
}

# The pin of an SEO plugin (tsf, yoast or rank-math): slug, version,
# SHA-256, main file and lowest WordPress version, separated by spaces.
seo_plugin_pin() {
	case "$1" in
		tsf) printf '%s' "$SITECHORUS_SEO_TSF" ;;
		yoast) printf '%s' "$SITECHORUS_SEO_YOAST" ;;
		rank-math) printf '%s' "$SITECHORUS_SEO_RANK_MATH" ;;
		*) die "Unknown SEO plugin '$1'. Use tsf, yoast or rank-math." ;;
	esac
}

# The WordPress version to test an SEO plugin on: the version in use, or the
# pinned fallback when the plugin needs a newer one.
seo_wp_version() {
	local plugin=$1 base=$2 needs
	needs="$(seo_plugin_pin "$plugin" | awk '{print $5}')"
	if [ "$(printf '%s\n%s\n' "$needs" "$base" | sort -V | head -n1)" = "$needs" ]; then
		printf '%s' "$base"
	else
		printf '%s' "$SITECHORUS_SEO_WP_FALLBACK"
	fi
}

# Put a pinned SEO plugin into a WordPress plugins directory once. Prints its
# folder name.
install_seo_plugin() {
	local plugin=$1 plugins_dir=$2 slug version sha main archive
	read -r slug version sha main _ <<<"$(seo_plugin_pin "$plugin")"
	if [ ! -f "$plugins_dir/$slug/.sitechorus-$version" ]; then
		archive="$SITECHORUS_CACHE_DIR/downloads/$slug.$version.zip"
		cached_download "https://downloads.wordpress.org/plugin/$slug.$version.zip" "$archive" "$sha"
		rm -rf "${plugins_dir:?}/$slug"
		mkdir -p "$plugins_dir"
		unzip -q "$archive" -d "$plugins_dir"
		[ -f "$plugins_dir/$slug/$main" ] || die "The $slug $version zip has no $main."
		touch "$plugins_dir/$slug/.sitechorus-$version"
	fi
	printf '%s' "$slug"
}

# The pin of a plugin the parity lab runs (classic-editor, contact-form-7 or
# redirection): slug, version, SHA-256 and main file, separated by spaces.
parity_plugin_pin() {
	case "$1" in
		classic-editor) printf '%s' "$SITECHORUS_PIN_CLASSIC_EDITOR" ;;
		contact-form-7) printf '%s' "$SITECHORUS_PIN_CONTACT_FORM_7" ;;
		redirection) printf '%s' "$SITECHORUS_PIN_REDIRECTION" ;;
		*) die "Unknown parity lab plugin '$1'." ;;
	esac
}

# Put a pinned WordPress.org plugin into a plugins directory once, from its
# pin (slug, version, SHA-256, main file).
install_pinned_plugin() {
	local plugins_dir=$1 slug version sha main archive
	read -r slug version sha main <<<"$2"
	if [ -f "$plugins_dir/$slug/.sitechorus-$version" ]; then
		return
	fi
	archive="$SITECHORUS_CACHE_DIR/downloads/$slug.$version.zip"
	cached_download "https://downloads.wordpress.org/plugin/$slug.$version.zip" "$archive" "$sha"
	rm -rf "${plugins_dir:?}/$slug"
	mkdir -p "$plugins_dir"
	unzip -q "$archive" -d "$plugins_dir"
	[ -f "$plugins_dir/$slug/$main" ] || die "The $slug $version zip has no $main."
	touch "$plugins_dir/$slug/.sitechorus-$version"
}
