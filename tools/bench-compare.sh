#!/usr/bin/env bash
# Compare SiteChorus with Polylang and TranslatePress (and WPML when a local
# copy exists) on the same two-language site, with plain WordPress in the
# main language as the reference, and write the method and the results to
# docs/benchmark.md.
#
#   tools/bench-compare.sh [--only=sitechorus,polylang,translatepress,wpml] [--rounds=<n>] [--samples=<cold>,<warm>] [--keep]
#
# One disposable lab per plugin and one with plain WordPress (bench-<plugin>,
# made with tools/lab.sh): the newest WordPress the labs support, the pinned
# Twenty Twenty-One, the labs' PHP server workers and the clone's database
# server; SiteChorus linked from this clone (and left inactive outside its
# own lab), the pinned Polylang and TranslatePress, WPML only from the local
# copy in SITECHORUS_WPML_DIR (never downloaded). Every lab runs with
# WP_DEBUG and WP-Cron off. The site (tools/bench-compare/content.php) is
# written with WordPress's own functions, and each plugin makes the German
# version its own way (tools/bench-compare/seed-<plugin>.php). After a check
# of every lab (tools/bench-compare/measure.php check), the front page, one
# article, one category archive and the posts sitemap in English and German
# and the admin post list are requested over HTTP, one at a time: per page
# and language and round, cold samples (each after the transients are
# deleted), two warm-up requests and warm samples, in rounds that go through
# the labs in turn. A lab-only mu-plugin (tools/bench-compare/measurement.php)
# logs each request's queries and server time after the last output buffer.
#
# Defaults: every available plugin, 3 rounds, 5 cold and 20 warm samples.
# The raw results go to .lab/bench/compare-<date>.json and the tables to the
# terminal. docs/benchmark.md is written from tools/bench-compare/template.md
# only by a run of every available plugin (no --only), so it always shows
# one run. The labs are destroyed at the end unless --keep.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

usage() {
	sed -n '2,30p' "$0" | sed 's/^# \{0,1\}//'
	exit 1
}

rounds=3
samples=5,20
keep=0
only=""

for argument in "$@"; do
	case "$argument" in
		--only=*) only=${argument#--only=} ;;
		--rounds=*) rounds=${argument#--rounds=} ;;
		--samples=*) samples=${argument#--samples=} ;;
		--keep) keep=1 ;;
		*) usage ;;
	esac
done

[[ "$rounds" =~ ^[1-9][0-9]*$ ]] || die "--rounds takes a whole number of at least 1."
[[ "$samples" =~ ^([1-9][0-9]*),([1-9][0-9]*)$ ]] || die "--samples takes two whole numbers of at least 1: <cold>,<warm>."
cold=${BASH_REMATCH[1]}
warm=${BASH_REMATCH[2]}

wpml_dir="${SITECHORUS_WPML_DIR:-}"
plugins=()
if [ -n "$only" ]; then
	IFS=',' read -ra requested <<<"$only"
	for plugin in "${requested[@]}"; do
		case "$plugin" in
			sitechorus | polylang | translatepress | wpml) ;;
			*) die "Unknown plugin '$plugin'. Use sitechorus, polylang, translatepress or wpml." ;;
		esac
		[[ " ${plugins[*]} " == *" $plugin "* ]] || plugins+=("$plugin")
	done
else
	plugins=(sitechorus polylang translatepress wpml)
fi

wpml_skipped=0
if [[ " ${plugins[*]} " == *" wpml "* ]] && { [ -z "$wpml_dir" ] || [ ! -f "$wpml_dir/sitepress.php" ]; }; then
	if [ -n "$wpml_dir" ]; then
		say "WPML: skipped, $wpml_dir has no sitepress.php."
	else
		say "WPML: skipped, no local copy (set SITECHORUS_WPML_DIR)."
	fi
	wpml_skipped=1
	kept=()
	for plugin in "${plugins[@]}"; do
		[ "$plugin" = "wpml" ] || kept+=("$plugin")
	done
	plugins=("${kept[@]+"${kept[@]}"}")
fi

require_vendor
ensure_db

wp_version="$SITECHORUS_WP_NEWEST"
workdir="$SITECHORUS_LAB_DIR/bench/compare"
lab_tool="$SITECHORUS_ROOT/tools/lab.sh"
scripts="$SITECHORUS_ROOT/tools/bench-compare"
mkdir -p "$workdir"
: >"$workdir/plan.json"
: >"$workdir/observed.json"

labs=(plain "${plugins[@]+"${plugins[@]}"}")

destroy_labs() {
	local plugin
	for plugin in "${labs[@]}"; do
		bash "$lab_tool" destroy "bench-$plugin" >/dev/null 2>&1 || true
	done
}

finish() {
	if [ "$keep" = "1" ]; then
		say "The labs stay for a look (--keep): $(printf 'bench-%s ' "${labs[@]}")(tools/lab.sh info <lab>, tools/lab.sh destroy <lab>)."
	else
		destroy_labs
	fi
}

lab_wp() {
	bash "$lab_tool" wp "$1" -- "${@:2}"
}

# Install and activate a lab's plugin, and give it the site.
seed_lab() {
	local plugin=$1 lab=$2 wp_dir
	wp_dir="$SITECHORUS_LAB_DIR/sites/$lab/wordpress"

	# As on a live site: no debug mode, and scheduled tasks never run inside
	# a request. Set first, so that every request the lab serves from here
	# on sees it (its PHP server looks at a changed wp-config.php only every
	# few seconds).
	lab_wp "$lab" config set WP_DEBUG false --raw --quiet
	lab_wp "$lab" config set DISABLE_WP_CRON true --raw --quiet

	install_classic_theme "$wp_dir/wp-content/themes"
	lab_wp "$lab" theme activate twentytwentyone --quiet
	cp "$scripts/measurement.php" "$wp_dir/wp-content/mu-plugins/sitechorus-lab-bench.php"

	case "$plugin" in
		polylang)
			install_polylang "$wp_dir/wp-content/plugins"
			lab_wp "$lab" plugin activate polylang --quiet
			;;
		translatepress)
			install_pinned_plugin "$wp_dir/wp-content/plugins" "translatepress-multilingual $SITECHORUS_TRANSLATEPRESS_VERSION $SITECHORUS_TRANSLATEPRESS_SHA256 index.php"
			# TranslatePress ends its activation with a redirect to its setup screen, which ends WP-CLI too.
			lab_wp "$lab" plugin activate translatepress-multilingual --quiet >/dev/null 2>&1 || true
			lab_wp "$lab" plugin is-active translatepress-multilingual || die "TranslatePress did not activate in the $lab lab."
			;;
		wpml)
			cp -R "$wpml_dir" "$wp_dir/wp-content/plugins/sitepress-multilingual-cms"
			lab_wp "$lab" plugin activate sitepress-multilingual-cms --quiet
			;;
	esac

	lab_wp "$lab" eval-file "$scripts/seed.php" "$plugin"
	lab_wp "$lab" rewrite flush --quiet

	if [ "$plugin" = "sitechorus" ]; then
		finish_sitechorus_queue "$lab"
	fi

	if [ "$plugin" = "translatepress" ]; then
		render_translatepress "$lab"
	fi

	lab_wp "$lab" eval-file "$scripts/lab-facts.php" >"$workdir/$plugin.facts.json"
}

# The background work the seed queued, done as a site's queue would do it.
# Action Scheduler, which SiteChorus bundles, moves to its own tables once
# on a new site, through an action a live site's queue runs a minute after
# activation; until then every request checks that it is scheduled, and the
# runner cannot pick actions by group. Its migrate command does that now.
# Then the queue runs until no action is due or running: --force, because a
# request the seed made may have started it already, and the claims keep
# two runners apart.
finish_sitechorus_queue() {
	local lab=$1 deadline due running failed
	if [ "$(lab_wp "$lab" option get action_scheduler_migration_status 2>/dev/null || true)" != "complete" ]; then
		lab_wp "$lab" action-scheduler migrate --quiet
	fi
	[ "$(lab_wp "$lab" option get action_scheduler_migration_status 2>/dev/null || true)" = "complete" ] || die "SiteChorus: Action Scheduler did not move to its own tables in the $lab lab."

	deadline=$((SECONDS + 120))
	while :; do
		lab_wp "$lab" action-scheduler run --force --quiet >/dev/null 2>&1 || true
		due="$(lab_wp "$lab" action-scheduler action list --status=pending --date=now --date_compare='<=' --per_page=1 --format=count)"
		running="$(lab_wp "$lab" action-scheduler action list --status=in-progress --per_page=1 --format=count)"
		[ "$due" = "0" ] && [ "$running" = "0" ] && break
		[ "$SECONDS" -lt "$deadline" ] || die "SiteChorus: the background work after the seed did not finish within two minutes in the $lab lab (tools/lab.sh wp $lab -- action-scheduler action list --status=pending)."
		sleep 2
	done

	failed="$(lab_wp "$lab" action-scheduler action list --status=failed --per_page=1 --format=count)"
	[ "$failed" = "0" ] || die "SiteChorus: background work after the seed failed in the $lab lab (tools/lab.sh wp $lab -- action-scheduler action list --status=failed)."
}

# TranslatePress registers a page's texts when the page is first served in
# German: serve every German page once, then fill in the German texts.
render_translatepress() {
	local lab=$1 port path status
	port="$(sed -n 's/^LAB_PORT=//p' "$SITECHORUS_LAB_DIR/sites/$lab/lab.env")"
	say "Serving every German page of the TranslatePress lab once, so TranslatePress registers its texts."
	while IFS= read -r path; do
		status="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port$path")"
		[ "$status" = "200" ] || die "TranslatePress: $path answered $status while its texts were registered."
	done < <(php -r 'foreach (json_decode(file_get_contents($argv[1]), true)["render"] as $p) { echo $p, "\n"; }' "$SITECHORUS_LAB_DIR/sites/$lab/wordpress/wp-content/sitechorus-bench-seed.json")
	lab_wp "$lab" eval-file "$scripts/translatepress-strings.php" >"$workdir/translatepress.extra.json"
	php -r '$d = json_decode(file_get_contents($argv[1]), true); fprintf(STDERR, "TranslatePress registered %d texts: %d got their German text, %d from WordPress and the theme keep their English text.\n", $d["registered"], $d["translated"], count($d["kept"]));' "$workdir/translatepress.extra.json"
}

trap finish EXIT

for plugin in "${labs[@]}"; do
	lab="bench-$plugin"
	bash "$lab_tool" destroy "$lab" >/dev/null 2>&1 || true
	say "Creating the $plugin lab ($lab) with WordPress $wp_version."
	if [ "$plugin" = "sitechorus" ]; then
		bash "$lab_tool" create "$lab" --wp "$wp_version" --no-seed >/dev/null
	else
		bash "$lab_tool" create "$lab" --wp "$wp_version" --no-seed --without-sitechorus >/dev/null
	fi
	seed_lab "$plugin" "$lab"
done

pairs=()
for plugin in "${labs[@]}"; do
	pairs+=("$plugin:bench-$plugin")
done

php "$scripts/measure.php" check "$workdir" "${pairs[@]}"

output="$SITECHORUS_LAB_DIR/bench/compare-$(date +%Y-%m-%d-%H%M%S).json"
say "Measuring: $rounds rounds of $cold cold and $warm warm samples per page and language."
php "$scripts/measure.php" run "$workdir" "$output" "$rounds" "$cold" "$warm" "${pairs[@]}"

# Which code ran SiteChorus's queries, with WordPress's query log on: after
# the measured rounds, so it slows no measured request.
if [[ " ${labs[*]} " == *" sitechorus "* ]]; then
	for lab in bench-plain bench-sitechorus; do
		lab_wp "$lab" config set SAVEQUERIES true --raw --quiet
	done
	php "$scripts/measure.php" explain "$workdir" "$output" plain:bench-plain sitechorus:bench-sitechorus
	for lab in bench-plain bench-sitechorus; do
		lab_wp "$lab" config delete SAVEQUERIES --quiet
	done
fi
say "Raw results: $output"

report=(php "$scripts/report.php" "$output" --wpml-skipped="$wpml_skipped")
if [ -z "$only" ]; then
	report+=(--write="$SITECHORUS_ROOT/docs/benchmark.md")
fi
"${report[@]}"
