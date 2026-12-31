#!/usr/bin/env bash
# Disposable local WordPress sites for trying SiteChorus by hand and for the
# package and Plugin Check gates. Each lab lives in .lab/sites/<name>, uses its
# own database sitechorus_lab_<name>, and is served by PHP's built-in server
# on a local port chosen at random from 20000 to 29999 when it is made
# (--port chooses it), which it keeps.
#
#   tools/lab.sh create [name] [--wp VERSION] [--port PORT] [--plugin-zip FILE] [--seed plain|bilingual|formats|polylang|market] [--theme block|classic] [--seo tsf|yoast|rank-math] [--engine innodb|myisam] [--shape small|parity] [--fake-unspar[=connected]] [--fake-deepl] [--without-sitechorus] [--no-seed] [--no-server]
#   tools/lab.sh reset [name]       fresh database and content, same files and port
#   tools/lab.sh destroy [name]     stop the server, drop the database, delete the files
#   tools/lab.sh start [name] | stop [name] | info [name] | list
#   tools/lab.sh wp [name] -- <wp-cli arguments>
#
# The default name is "main". By default SiteChorus is symlinked from this
# repository, so changes show up immediately; --plugin-zip installs a built
# package instead. The plain seed is a single-language blog; the bilingual
# seed has English at the root, German at /de/ (with translated bases) and a
# hidden French language, on Twenty Twenty-Five (--theme block, the default)
# or the pinned Twenty Twenty-One with a menu and widgets (--theme classic);
# the formats seed adds a post in each content format (blocks, classic HTML,
# Markdown with the pinned Githuber MD, a LiveCanvas-style page), and backs
# WordPress AI with the tests' fake AI client (no key, no provider).
# The market seed builds a fictional German comparison site
# (tools/lab/market-site.php): German at the root (the site's language is
# German before SiteChorus is activated), German (Austria) live at /at/ with
# market details and market pages for pages, products and the archives of
# categories and the module's kinds of mills, with an adapted version of one
# page, pages only there and a review that is the equivalent of a German
# one, a hidden German (Switzerland) at /ch/, and the demo module
# tools/lab/market-module.php (offers per market, a product taxonomy and
# price comparison pages with a rewrite rule of their own) as a mu-plugin;
# it takes --theme like the bilingual seed.
# --seo adds one pinned SEO plugin (The SEO Framework, Yoast SEO or Rank
# Math) to the bilingual, formats or market seed, with SEO titles and
# descriptions, homepage texts and (bilingual and formats) a noindex post and
# tag, its remote features off and the fake AI client installed; without
# --wp the lab uses a WordPress the plugin supports.
# The polylang seed installs the pinned Polylang and builds a small bilingual
# Polylang site (tools/lab/polylang-site.php, the integration tests' fixture)
# through Polylang's own functions on Twenty Twenty-One, with Polylang left
# active, ready for an import. With --shape parity (the default for a lab
# named "parity") it builds instead a site shaped like the first real
# migration (tools/lab/polylang-parity-site.php): Polylang with The SEO
# Framework, Githuber MD, Classic Editor, Contact Form 7, Redirection, the
# fixture child theme written for Polylang and the snippet stand-ins
# (tools/lab/parity-snippets.php), on the SEO fallback WordPress when the
# chosen one is older than The SEO Framework needs, and SiteChorus linked
# but not activated, so only Polylang made the data. --engine myisam
# converts every table of the lab's database to MyISAM after seeding (and
# after each reset), as on sites that have no transactions. --fake-unspar
# installs tools/lab/fake-unspar.php (with SiteChorus linked): a fake UnSpar
# inside the lab with a consent page, so connecting UnSpar can be clicked
# through without any account; the seed manifest records it. It leaves
# UnSpar not connected; --fake-unspar=connected also connects the lab to the
# fake with a team key of the team Birkenhof (25 credits, 3,200 free words),
# as the administrator, so runs with UnSpar work at once. --fake-deepl
# installs tools/lab/fake-deepl.php (with SiteChorus linked): a fake DeepL
# inside the lab that takes the test key
# a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b3f9a:fx (DeepL API Free, 480,000 of 500,000
# characters left); the seed manifest records it. No key is saved; the
# option sitechorus_lab_fake_deepl_mode switches the fake to a small or
# used-up plan or to rate limits (see that file).
# --without-sitechorus links (or installs) SiteChorus but leaves it inactive,
# as the parity shape does, for a lab that runs another multilingual plugin
# or none (the comparison benchmark, tools/bench-compare.sh); it works with
# the plain and polylang seeds and --no-seed.
# Sign in at /wp-admin with admin / password.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

SITES_DIR="$SITECHORUS_LAB_DIR/sites"
export WP_CLI_CACHE_DIR="$SITECHORUS_CACHE_DIR/wp-cli"
export WP_CLI_DISABLE_AUTO_CHECK_UPDATE=1

usage() {
	sed -n '2,66p' "$0" | sed 's/^# \{0,1\}//'
	exit 1
}

lab_dir() {
	printf '%s/%s' "$SITES_DIR" "$1"
}

lab_wp_dir() {
	printf '%s/wordpress' "$(lab_dir "$1")"
}

validate_name() {
	[[ "$1" =~ ^[a-z][a-z0-9-]{0,30}$ ]] || die "Lab names use lowercase letters, digits and dashes, starting with a letter."
}

db_name_for() {
	printf 'sitechorus_lab_%s' "${1//-/_}"
}

load_lab() {
	local name=$1
	[ -f "$(lab_dir "$name")/lab.env" ] || die "There is no lab called '$name'. Create it with: tools/lab.sh create $name"
	LAB_THEME=block
	LAB_SEO=none
	LAB_ENGINE=innodb
	LAB_SHAPE=small
	LAB_FAKE_UNSPAR=0
	LAB_FAKE_DEEPL=0
	LAB_SITECHORUS=active
	# shellcheck disable=SC1090
	source "$(lab_dir "$name")/lab.env"
}

# Whether SiteChorus stays inactive in the lab: the parity shape and
# --without-sitechorus link or install it without activating it.
sitechorus_inactive() {
	[ "$LAB_SHAPE" = "parity" ] || [ "$LAB_SITECHORUS" = "inactive" ]
}

port_in_use() {
	ss -ltnH "( sport = :$1 )" 2>/dev/null | grep -q . && return 0
	return 1
}

port_taken_by_lab() {
	grep -lsx "LAB_PORT=$1" "$SITES_DIR"/*/lab.env >/dev/null 2>&1
}

choose_port() {
	local name=$1 requested=${2:-}
	if [ -n "$requested" ]; then
		port_in_use "$requested" && die "Port $requested is already in use."
		printf '%s' "$requested"
		return
	fi
	# A random free port from 20000 to 29999, below the ports Linux hands out
	# for outgoing connections (from 32768), for every lab, "main" included:
	# two checkouts that make labs at the same moment see neither each other's
	# labs nor a server that has not started yet, and with 10,000 ports they
	# pick the same one about once in 10,000 times. start_server() still stops
	# when another program took the port in the meantime.
	local port attempt
	for attempt in $(seq 1 200); do
		port=$((20000 + ((RANDOM << 15 | RANDOM) % 10000)))
		if ! port_in_use "$port" && ! port_taken_by_lab "$port"; then
			printf '%s' "$port"
			return
		fi
	done
	die "No free port between 20000 and 29999."
}

lab_wp() {
	local name=$1
	shift
	wp_cli --path="$(lab_wp_dir "$name")" "$@"
}

install_site() {
	local name=$1
	load_lab "$name"
	local wp_dir
	wp_dir="$(lab_wp_dir "$name")"

	drop_db "$LAB_DB_NAME"
	create_db "$LAB_DB_NAME"
	rm -f "$(lab_dir "$name")/debug.log" "$wp_dir/wp-content/sitechorus-lab-http.log"

	lab_wp "$name" core install --url="http://127.0.0.1:$LAB_PORT" --title="SiteChorus Lab ($name)" \
		--admin_user=admin --admin_password=password --admin_email=admin@lab.invalid --skip-email --quiet
	# A real name, as a site's administrator has: activity, intros and runs name people by it.
	lab_wp "$name" user update admin --first_name=Lena --last_name=Hartmann --display_name="Lena Hartmann" --quiet
	lab_wp "$name" rewrite structure '/%postname%/' --quiet
	if [ "$LAB_SEED" = "market" ]; then
		# A German site: SiteChorus makes its main language from the site's
		# language when it is activated. The lab has no German language pack
		# (outgoing HTTP is blocked), so the constant lets WordPress keep the
		# option.
		wp_cli config set WPLANG de_DE --path="$wp_dir" --quiet
		lab_wp "$name" option update WPLANG de_DE --quiet
	fi

	rm -rf "$wp_dir/wp-content/plugins/sitechorus"
	if [ "$LAB_PLUGIN" = "link" ]; then
		ln -s "$SITECHORUS_ROOT" "$wp_dir/wp-content/plugins/sitechorus"
		sitechorus_inactive || lab_wp "$name" plugin activate sitechorus
	elif sitechorus_inactive; then
		lab_wp "$name" plugin install "$LAB_PLUGIN"
	else
		lab_wp "$name" plugin install "$LAB_PLUGIN" --activate
	fi

	case "$LAB_SEED" in
		1 | plain) lab_wp "$name" eval-file "$SITECHORUS_ROOT/tools/lab/seed-plain.php" ;;
		bilingual) seed_bilingual "$name" "$LAB_THEME" ;;
		market) seed_market "$name" "$LAB_THEME" ;;
		polylang) seed_polylang "$name" ;;
		formats)
			seed_bilingual "$name" "$LAB_THEME"
			install_githuber "$wp_dir/wp-content/plugins"
			lab_wp "$name" plugin activate wp-githuber-md --quiet
			lab_wp "$name" eval-file "$SITECHORUS_ROOT/tools/lab/seed-formats.php"
			# WordPress AI backed by the tests' fake AI client: runs work without a key or provider.
			if [ "$LAB_PLUGIN" = "link" ]; then
				cp "$SITECHORUS_ROOT/tools/lab/fake-ai-client.php" "$wp_dir/wp-content/mu-plugins/sitechorus-lab-fake-ai-client.php"
			fi
			;;
	esac

	if [ "$LAB_SEO" != "none" ]; then
		seed_seo "$name" "$LAB_SEO"
	fi

	if [ "$LAB_ENGINE" = "myisam" ]; then
		convert_to_myisam "$name"
	fi

	if [ "$LAB_FAKE_UNSPAR" != "0" ]; then
		install_fake_unspar "$name"
	fi

	if [ "$LAB_FAKE_UNSPAR" = "connected" ]; then
		connect_fake_unspar "$name"
	fi

	if [ "$LAB_FAKE_DEEPL" != "0" ]; then
		install_fake_deepl "$name"
	fi
}

# The fake UnSpar inside the lab (tools/lab/fake-unspar.php), recorded in the
# seed manifest. It loads the tests' FakeUnSpar, so SiteChorus must be linked.
install_fake_unspar() {
	local name=$1 wp_dir
	wp_dir="$(lab_wp_dir "$name")"
	[ "$LAB_PLUGIN" = "link" ] || die "--fake-unspar needs SiteChorus linked from the repository (no --plugin-zip)."
	cp "$SITECHORUS_ROOT/tools/lab/fake-unspar.php" "$wp_dir/wp-content/mu-plugins/sitechorus-lab-fake-unspar.php"
	lab_wp "$name" eval '$f = WP_CONTENT_DIR . "/sitechorus-lab-seed.json"; $m = is_readable( $f ) ? json_decode( (string) file_get_contents( $f ), true ) : array(); $m = is_array( $m ) ? $m : array(); $m["fake_unspar"] = array( "url" => SITECHORUS_UNSPAR_URL ); file_put_contents( $f, wp_json_encode( $m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );'
}

# The fake DeepL inside the lab (tools/lab/fake-deepl.php), recorded in the
# seed manifest. It loads the tests' FakeDeepL, so SiteChorus must be linked.
install_fake_deepl() {
	local name=$1 wp_dir
	wp_dir="$(lab_wp_dir "$name")"
	[ "$LAB_PLUGIN" = "link" ] || die "--fake-deepl needs SiteChorus linked from the repository (no --plugin-zip)."
	cp "$SITECHORUS_ROOT/tools/lab/fake-deepl.php" "$wp_dir/wp-content/mu-plugins/sitechorus-lab-fake-deepl.php"
	lab_wp "$name" eval '$f = WP_CONTENT_DIR . "/sitechorus-lab-seed.json"; $m = is_readable( $f ) ? json_decode( (string) file_get_contents( $f ), true ) : array(); $m = is_array( $m ) ? $m : array(); $m["fake_deepl"] = array( "url" => SITECHORUS_DEEPL_URL, "test_key" => \SiteChorus\Tests\Support\FakeDeepL::FREE_KEY ); file_put_contents( $f, wp_json_encode( $m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );'
	say "DeepL answers from the lab's fake DeepL. Test key: a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b3f9a:fx"
}

# Connect the lab to its fake UnSpar with a new team key, as the
# administrator (the team Birkenhof with 25 credits).
connect_fake_unspar() {
	local name=$1
	lab_wp "$name" eval --user=admin '( new \SiteChorus\Sources\UnSpar\UnSparService() )->connect_with_key( \SiteChorus\Security\Actor::command_line(), sitechorus_lab_fake_unspar()->add_key(), false ); $f = WP_CONTENT_DIR . "/sitechorus-lab-seed.json"; $m = json_decode( (string) file_get_contents( $f ), true ); $m["fake_unspar"]["connected"] = true; file_put_contents( $f, wp_json_encode( $m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );'
	say "UnSpar is connected to the lab's fake UnSpar with a team key (team Birkenhof, 25 credits)."
}

# The small bilingual Polylang site, built through Polylang's own functions
# with the pinned Polylang, which stays active.
seed_polylang() {
	local name=$1 wp_dir
	wp_dir="$(lab_wp_dir "$name")"
	if [ "$LAB_SHAPE" = "parity" ]; then
		seed_polylang_parity "$name"
		return
	fi
	lab_wp "$name" post delete 1 2 --force --quiet
	install_classic_theme "$wp_dir/wp-content/themes"
	lab_wp "$name" theme activate twentytwentyone --quiet
	cp "$SITECHORUS_ROOT/tools/lab/product-type.php" "$wp_dir/wp-content/mu-plugins/sitechorus-lab-product-type.php"
	install_polylang "$wp_dir/wp-content/plugins"
	lab_wp "$name" plugin activate polylang --quiet
	lab_wp "$name" eval-file "$SITECHORUS_ROOT/tools/lab/seed-polylang.php"
	lab_wp "$name" rewrite flush --quiet
}

# The site shaped like the first real migration, built through Polylang's
# own functions while only Polylang and the site's other plugins are active
# (SiteChorus is linked but not activated). The SEO Framework's activation
# hook runs as WordPress would, as on the SEO labs.
seed_polylang_parity() {
	local name=$1 wp_dir plugin slug
	wp_dir="$(lab_wp_dir "$name")"
	lab_wp "$name" post delete 1 2 --force --quiet
	install_classic_theme "$wp_dir/wp-content/themes"
	rm -rf "$wp_dir/wp-content/themes/garden-notes-child"
	cp -R "$SITECHORUS_ROOT/tests/fixtures/polylang-theme" "$wp_dir/wp-content/themes/garden-notes-child"
	lab_wp "$name" theme activate garden-notes-child --quiet
	install_polylang "$wp_dir/wp-content/plugins"
	lab_wp "$name" plugin activate polylang --quiet
	install_githuber "$wp_dir/wp-content/plugins"
	lab_wp "$name" plugin activate wp-githuber-md --quiet
	slug="$(install_seo_plugin tsf "$wp_dir/wp-content/plugins")"
	lab_wp "$name" plugin activate "$slug" --quiet
	lab_wp "$name" eval "do_action( 'activate_$slug/$(seo_plugin_pin tsf | awk '{print $4}')', false );"
	for plugin in $SITECHORUS_PARITY_PLUGINS; do
		install_pinned_plugin "$wp_dir/wp-content/plugins" "$(parity_plugin_pin "$plugin")"
		lab_wp "$name" plugin activate "$plugin" --quiet
	done
	# Redirection makes its tables in its first admin visit; WP-CLI does it here.
	lab_wp "$name" redirection database install --quiet
	cp "$SITECHORUS_ROOT/tools/lab/parity-snippets.php" "$wp_dir/wp-content/mu-plugins/sitechorus-lab-parity-snippets.php"
	lab_wp "$name" eval-file "$SITECHORUS_ROOT/tools/lab/seed-polylang.php" parity
	lab_wp "$name" rewrite flush --quiet
}

# Every table of the lab's database on MyISAM, which ignores transactions.
convert_to_myisam() {
	local name=$1 table
	load_lab "$name"
	for table in $(mysql_client -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema = '$LAB_DB_NAME' AND engine <> 'MyISAM'"); do
		# Action Scheduler's tables keep zero dates as defaults, which strict modes refuse on ALTER.
		mysql_client "$LAB_DB_NAME" -e "SET SESSION sql_mode = ''; ALTER TABLE \`$table\` ENGINE = MyISAM"
	done
	say "Converted every table of $LAB_DB_NAME to MyISAM."
}

# Add a pinned SEO plugin to a seeded lab: remote features off before it is
# activated (Rank Math: no account connection, only its sitemap and schema
# modules), the fake AI client for runs, then tools/lab/seed-seo.php (on the
# market seed tools/lab/seed-market.php seo <plugin>).
seed_seo() {
	local name=$1 plugin=$2 wp_dir slug
	wp_dir="$(lab_wp_dir "$name")"
	slug="$(install_seo_plugin "$plugin" "$wp_dir/wp-content/plugins")"
	if [ "$plugin" = "rank-math" ]; then
		lab_wp "$name" option update rank_math_registration_skip 1 --quiet
		lab_wp "$name" option update rank_math_modules '["sitemap","rich-snippet"]' --format=json --quiet
	fi
	lab_wp "$name" plugin activate "$slug" --quiet
	# On the lab, WP-CLI's activation misses the plugin's activation hook (for
	# Rank Math its default settings); run it as WordPress would.
	lab_wp "$name" eval "do_action( 'activate_$slug/$(seo_plugin_pin "$plugin" | awk '{print $4}')', false );"
	if [ "$plugin" = "yoast" ]; then
		lab_wp "$name" eval '$o = (array) get_option( "wpseo", array() ); $o["tracking"] = false; update_option( "wpseo", $o );'
	fi
	if [ "$LAB_PLUGIN" = "link" ]; then
		cp "$SITECHORUS_ROOT/tools/lab/fake-ai-client.php" "$wp_dir/wp-content/mu-plugins/sitechorus-lab-fake-ai-client.php"
	fi
	if [ "$LAB_SEED" = "market" ]; then
		lab_wp "$name" eval-file "$SITECHORUS_ROOT/tools/lab/seed-market.php" seo "$plugin"
	else
		lab_wp "$name" eval-file "$SITECHORUS_ROOT/tools/lab/seed-seo.php" "$plugin"
	fi
	lab_wp "$name" rewrite flush --quiet
}

# Create a post or page with WP-CLI and print its ID.
lab_create_post() {
	local name=$1
	shift
	lab_wp "$name" post create --post_status=publish --porcelain "$@"
}

# Create a term with WP-CLI and print its ID.
lab_create_term() {
	local name=$1 taxonomy=$2 term=$3
	lab_wp "$name" term create "$taxonomy" "$term" --porcelain
}

# Paragraph blocks from text with paragraphs separated by "|".
lab_paragraphs() {
	local text=$1 out="" part
	IFS='|' read -ra parts <<<"$text"
	for part in "${parts[@]}"; do
		out+="<!-- wp:paragraph --><p>${part}</p><!-- /wp:paragraph -->"
	done
	printf '%s' "$out"
}

# The bilingual blog (tools/lab/bilingual-site.php): English at the root,
# German at /de/ with translated bases, hidden French at /fr/, pages with a
# hierarchy, shared slugs, a static front page and posts page, a product post
# type and enough posts for pagination. The block variant runs on the bundled
# Twenty Twenty-Five; the classic variant on the pinned Twenty Twenty-One with
# a primary menu and footer widgets. Writes wp-content/sitechorus-lab-seed.json
# for the crawl. Fictional content only.
seed_bilingual() {
	local name=$1 theme=${2:-block} wp_dir
	wp_dir="$(lab_wp_dir "$name")"
	lab_wp "$name" post delete 1 2 --force --quiet

	if [ "$theme" = "classic" ]; then
		install_classic_theme "$wp_dir/wp-content/themes"
		lab_wp "$name" theme activate twentytwentyone --quiet
	else
		lab_wp "$name" theme activate twentytwentyfive --quiet
	fi

	cp "$SITECHORUS_ROOT/tools/lab/product-type.php" "$wp_dir/wp-content/mu-plugins/sitechorus-lab-product-type.php"
	lab_wp "$name" eval-file "$SITECHORUS_ROOT/tools/lab/seed-bilingual.php" "$theme"
	lab_wp "$name" rewrite flush --quiet
}

# The market site (tools/lab/market-site.php): a fictional German comparison
# site about coffee grinders. German at the root (install_site sets the
# site's language first), German (Austria) live at /at/ with market details,
# market pages for pages, products and term archives, an adapted version,
# pages only there and an equivalent, hidden German (Switzerland) at /ch/;
# the lab's product type and the demo module (tools/lab/market-module.php,
# with a product taxonomy and price comparison pages) as mu-plugins. Twenty
# Twenty-Five or the pinned Twenty Twenty-One with a header and a footer
# menu. Writes wp-content/sitechorus-lab-seed.json for the crawl. Fictional
# content only.
seed_market() {
	local name=$1 theme=${2:-block} wp_dir
	wp_dir="$(lab_wp_dir "$name")"
	lab_wp "$name" post delete 1 2 --force --quiet

	if [ "$theme" = "classic" ]; then
		install_classic_theme "$wp_dir/wp-content/themes"
		lab_wp "$name" theme activate twentytwentyone --quiet
	else
		lab_wp "$name" theme activate twentytwentyfive --quiet
	fi

	cp "$SITECHORUS_ROOT/tools/lab/product-type.php" "$wp_dir/wp-content/mu-plugins/sitechorus-lab-product-type.php"
	cp "$SITECHORUS_ROOT/tools/lab/market-module.php" "$wp_dir/wp-content/mu-plugins/sitechorus-lab-market-module.php"
	lab_wp "$name" eval-file "$SITECHORUS_ROOT/tools/lab/seed-market.php" "$theme"
	lab_wp "$name" rewrite flush --quiet
}

server_running() {
	local pid_file
	pid_file="$(lab_dir "$1")/server.pid"
	[ -f "$pid_file" ] && kill -0 "$(cat "$pid_file")" 2>/dev/null
}

start_server() {
	local name=$1
	load_lab "$name"
	if server_running "$name"; then
		return
	fi
	port_in_use "$LAB_PORT" && die "Port $LAB_PORT is in use by another program."
	local dir
	dir="$(lab_dir "$name")"
	# Several workers, so a request the site makes to itself (Action
	# Scheduler's asynchronous queue runner, which waits five seconds after
	# each queue run, and WP-Cron) does not hold up the browser's requests.
	# SITECHORUS_LAB_WORKERS=1 serves one request at a time.
	PHP_CLI_SERVER_WORKERS="${SITECHORUS_LAB_WORKERS:-4}" nohup php -S "127.0.0.1:$LAB_PORT" -t "$(lab_wp_dir "$name")" "$SITECHORUS_ROOT/tools/lab/router.php" \
		>"$dir/server.log" 2>&1 &
	echo $! >"$dir/server.pid"
	local attempt
	for attempt in $(seq 1 50); do
		curl -fsS -o /dev/null "http://127.0.0.1:$LAB_PORT/wp-login.php" 2>/dev/null && return
		sleep 0.2
	done
	die "The lab server did not start; see $dir/server.log."
}

# The workers of a lab server (PHP_CLI_SERVER_WORKERS): the children of the
# process start_server() started that run the same command.
server_workers() {
	local parent=$1 command status child key value
	command="$(tr '\0' ' ' 2>/dev/null <"/proc/$parent/cmdline")" || return 0
	[ -n "$command" ] || return 0
	for status in /proc/[0-9]*/status; do
		child=${status#/proc/}
		child=${child%/status}
		while read -r key value; do
			if [ "$key" = "PPid:" ]; then
				if [ "$value" = "$parent" ] && [ "$(tr '\0' ' ' 2>/dev/null <"/proc/$child/cmdline")" = "$command" ]; then
					printf '%s\n' "$child"
				fi
				break
			fi
		done 2>/dev/null <"$status"
	done
}

# Whether a process still runs (a zombie its parent has not collected yet
# has stopped and holds no port).
process_runs() {
	local state
	state="$(sed -n 's/^State:[[:space:]]*\([A-Z]\).*/\1/p' "/proc/$1/status" 2>/dev/null)" || return 1
	[ -n "$state" ] && [ "$state" != "Z" ]
}

stop_server() {
	local name=$1 pid_file pids pid attempt
	pid_file="$(lab_dir "$name")/server.pid"
	if [ -f "$pid_file" ]; then
		# The workers are stopped too, because PHP 8.2 leaves them serving on
		# the port when only the first process stops, and the next start would
		# find the port taken. Then wait until all of them have stopped, which
		# takes a moment on a busy machine.
		pids="$(server_workers "$(cat "$pid_file")") $(cat "$pid_file")"
		# shellcheck disable=SC2086
		kill $pids 2>/dev/null || true
		for attempt in $(seq 1 100); do
			for pid in $pids; do
				process_runs "$pid" && break
				pid=""
			done
			[ -z "$pid" ] && break
			sleep 0.1
		done
		rm -f "$pid_file"
	fi
}

cmd_create() {
	local name=main wp_version="" port="" plugin=link seed=1 server=1 theme=block seo=none engine=innodb shape= fake_unspar=0 fake_deepl=0 sitechorus=active
	if [ $# -gt 0 ] && [[ "$1" != --* ]]; then
		name=$1
		shift
	fi
	while [ $# -gt 0 ]; do
		case "$1" in
			--wp) wp_version=$2; shift 2 ;;
			--port) port=$2; shift 2 ;;
			--plugin-zip) plugin="$(cd "$(dirname "$2")" && pwd)/$(basename "$2")"; shift 2 ;;
			--seed)
				case "$2" in
					plain) seed=1 ;;
					bilingual) seed=bilingual ;;
					formats) seed=formats ;;
					polylang) seed=polylang ;;
					market) seed=market ;;
					*) die "Unknown seed '$2'. Use plain, bilingual, formats, polylang or market." ;;
				esac
				shift 2
				;;
			--theme)
				case "$2" in
					block | classic) theme=$2 ;;
					*) die "Unknown theme '$2'. Use block or classic." ;;
				esac
				shift 2
				;;
			--seo)
				case "$2" in
					tsf | yoast | rank-math) seo=$2 ;;
					*) die "Unknown SEO plugin '$2'. Use tsf, yoast or rank-math." ;;
				esac
				shift 2
				;;
			--engine)
				case "$2" in
					innodb | myisam) engine=$2 ;;
					*) die "Unknown engine '$2'. Use innodb or myisam." ;;
				esac
				shift 2
				;;
			--shape)
				case "$2" in
					small | parity) shape=$2 ;;
					*) die "Unknown shape '$2'. Use small or parity." ;;
				esac
				shift 2
				;;
			--fake-unspar) fake_unspar=1; shift ;;
			--fake-unspar=connected) fake_unspar=connected; shift ;;
			--fake-deepl) fake_deepl=1; shift ;;
			--without-sitechorus) sitechorus=inactive; shift ;;
			--no-seed) seed=0; shift ;;
			--no-server) server=0; shift ;;
			*) usage ;;
		esac
	done
	validate_name "$name"
	require_vendor
	[ -e "$(lab_dir "$name")" ] && die "Lab '$name' already exists. Use reset, or destroy it first."
	[ "$plugin" = "link" ] || [ -f "$plugin" ] || die "Package not found: $plugin"
	if [ "$seo" != "none" ]; then
		case "$seed" in
			bilingual | formats | market) ;;
			*) die "--seo needs the bilingual, formats or market seed." ;;
		esac
	fi
	# The Polylang seed runs on the classic theme, whose primary menu it fills.
	[ "$seed" = "polylang" ] && theme=classic
	# The Polylang seed's parity shape is the default for a lab named "parity".
	if [ -z "$shape" ]; then
		shape=small
		[ "$seed" = "polylang" ] && [ "$name" = "parity" ] && shape=parity
	fi
	[ "$shape" = "small" ] || [ "$seed" = "polylang" ] || die "--shape needs the polylang seed."
	if [ "$sitechorus" = "inactive" ]; then
		# The other seeds and the fakes write through SiteChorus, which must be active.
		case "$seed" in
			0 | 1 | polylang) ;;
			*) die "--without-sitechorus works with the plain and polylang seeds and --no-seed only." ;;
		esac
		[ "$seo" = "none" ] && [ "$fake_unspar" = "0" ] && [ "$fake_deepl" = "0" ] || die "--seo, --fake-unspar and --fake-deepl need SiteChorus active; leave out --without-sitechorus."
	fi
	if [ -z "$wp_version" ]; then
		wp_version=$SITECHORUS_WP_VERSION
		[ "$seo" = "none" ] || wp_version="$(seo_wp_version "$seo" "$SITECHORUS_WP_VERSION")"
		# The parity shape runs The SEO Framework, which needs a newer WordPress than the lowest.
		[ "$shape" = "parity" ] && wp_version="$(seo_wp_version tsf "$SITECHORUS_WP_VERSION")"
	fi

	ensure_db
	port="$(choose_port "$name" "$port")"
	local dir wp_dir
	dir="$(lab_dir "$name")"
	wp_dir="$(lab_wp_dir "$name")"
	mkdir -p "$wp_dir"
	cat >"$dir/lab.env" <<ENV
LAB_PORT=$port
LAB_DB_NAME=$(db_name_for "$name")
LAB_WP_VERSION=$wp_version
LAB_PLUGIN=$plugin
LAB_SEED=$seed
LAB_THEME=$theme
LAB_SEO=$seo
LAB_ENGINE=$engine
LAB_SHAPE=$shape
LAB_FAKE_UNSPAR=$fake_unspar
LAB_FAKE_DEEPL=$fake_deepl
LAB_SITECHORUS=$sitechorus
ENV

	say "Creating lab '$name' with WordPress $wp_version on port $port."
	wp_cli core download --path="$wp_dir" --version="$wp_version" --locale=en_US --quiet
	wp_cli config create --path="$wp_dir" --dbname="$(db_name_for "$name")" --dbuser="$SITECHORUS_DB_USER" \
		--dbpass="$SITECHORUS_DB_PASSWORD" --dbhost="$SITECHORUS_DB_HOST" --skip-check --quiet
	wp_cli config set WP_DEBUG true --raw --path="$wp_dir" --quiet
	wp_cli config set WP_DEBUG_LOG "$dir/debug.log" --path="$wp_dir" --quiet
	wp_cli config set WP_DEBUG_DISPLAY false --raw --path="$wp_dir" --quiet
	wp_cli config set WP_ENVIRONMENT_TYPE local --path="$wp_dir" --quiet
	wp_cli config set WP_HTTP_BLOCK_EXTERNAL true --raw --path="$wp_dir" --quiet
	wp_cli config set AUTOMATIC_UPDATER_DISABLED true --raw --path="$wp_dir" --quiet
	mkdir -p "$wp_dir/wp-content/mu-plugins"
	cp "$SITECHORUS_ROOT/tools/lab/http-log.php" "$wp_dir/wp-content/mu-plugins/sitechorus-lab-http-log.php"

	install_site "$name"
	if [ "$server" = "1" ]; then
		start_server "$name"
	fi
	cmd_info "$name"
}

cmd_reset() {
	local name=${1:-main}
	validate_name "$name"
	load_lab "$name"
	ensure_db
	local was_running=0
	server_running "$name" && was_running=1
	stop_server "$name"
	install_site "$name"
	[ "$was_running" = "1" ] && start_server "$name"
	say "Lab '$name' reset."
}

cmd_destroy() {
	local name=${1:-main}
	validate_name "$name"
	local dir
	dir="$(lab_dir "$name")"
	[ -d "$dir" ] || { say "Lab '$name' does not exist."; return 0; }
	stop_server "$name"
	if [ -f "$dir/lab.env" ]; then
		load_lab "$name"
		ensure_db
		drop_db "$LAB_DB_NAME"
	fi
	rm -f "$dir/wordpress/wp-content/plugins/sitechorus" 2>/dev/null || true
	rm -rf "$dir"
	say "Lab '$name' destroyed."
}

cmd_info() {
	local name=${1:-main}
	load_lab "$name"
	local state=stopped
	server_running "$name" && state=running
	echo "Lab:       $name ($state)"
	echo "Address:   http://127.0.0.1:$LAB_PORT/  (admin: http://127.0.0.1:$LAB_PORT/wp-admin, admin / password)"
	echo "WordPress: $LAB_WP_VERSION in $(lab_wp_dir "$name")"
	echo "Database:  $LAB_DB_NAME on $SITECHORUS_DB_HOST"
	echo "Plugin:    $LAB_PLUGIN$(sitechorus_inactive && echo " (not active)")"
	echo "Theme:     $LAB_THEME (seed: $LAB_SEED)"
	[ "$LAB_SEO" = "none" ] || echo "SEO:       $LAB_SEO"
	[ "$LAB_ENGINE" = "innodb" ] || echo "Engine:    $LAB_ENGINE"
	[ "$LAB_SHAPE" = "small" ] || echo "Shape:     $LAB_SHAPE"
	[ "$LAB_FAKE_UNSPAR" = "0" ] || echo "UnSpar:    the lab's fake UnSpar (tools/lab/fake-unspar.php)$([ "$LAB_FAKE_UNSPAR" = "connected" ] && echo ", connected with a team key")"
	[ "$LAB_FAKE_DEEPL" = "0" ] || echo "DeepL:     the lab's fake DeepL (tools/lab/fake-deepl.php), test key a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b3f9a:fx"
	echo "Logs:      $(lab_dir "$name")/debug.log, wp-content/sitechorus-lab-http.log"
}

cmd_list() {
	local env
	for env in "$SITES_DIR"/*/lab.env; do
		[ -f "$env" ] || continue
		cmd_info "$(basename "$(dirname "$env")")"
		echo
	done
}

command=${1:-}
[ -n "$command" ] || usage
shift

case "$command" in
	create) cmd_create "$@" ;;
	reset) cmd_reset "$@" ;;
	destroy) cmd_destroy "$@" ;;
	start)
		name=${1:-main}
		start_server "$name"
		cmd_info "$name"
		;;
	stop)
		stop_server "${1:-main}"
		;;
	info) cmd_info "${1:-main}" ;;
	list) cmd_list ;;
	wp)
		name=main
		if [ $# -gt 0 ] && [ "$1" != "--" ]; then
			name=$1
			shift
		fi
		[ "${1:-}" = "--" ] && shift
		load_lab "$name"
		lab_wp "$name" "$@"
		;;
	*) usage ;;
esac
