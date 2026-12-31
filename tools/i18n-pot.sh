#!/usr/bin/env bash
# The translation template, languages/sitechorus.pot.
#   i18n-pot.sh write   writes it from the code (composer run i18n:pot)
#   i18n-pot.sh check   fails when it differs from what write would write
#                       (composer run i18n:check)
# The check leaves out the header's creation date and the year of its
# copyright line, which make-pot sets to the day and the year it runs, so it
# fails neither on the next day nor on 1 January. The file and line
# references count: run write after changing any file with strings.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

require_vendor
cd "$SITECHORUS_ROOT"

pot=languages/sitechorus.pot

# make-pot into a file, with its warnings about translator comments kept
# apart unless it fails.
make_pot() {
	local into=$1 log
	log="$(mktemp)"
	if ! php vendor/wp-cli/wp-cli/php/boot-fs.php i18n make-pot . "$into" --slug=sitechorus --domain=sitechorus --exclude=.lab,.vroni,vendor,tests,tools >"$log" 2>&1; then
		cat "$log" >&2
		rm -f "$log"
		die "make-pot failed."
	fi
	rm -f "$log"
}

# The template without the lines that change with the day and the year.
comparable() {
	sed -E -e '/^"POT-Creation-Date: .*\\n"$/d' -e 's/^# Copyright \(C\) [0-9]{4} /# Copyright (C) YEAR /' "$1"
}

case "${1:-write}" in
	write)
		make_pot "$pot"
		say "Wrote $pot."
		;;
	check)
		fresh="$(mktemp -d)"
		trap 'rm -rf "$fresh"' EXIT
		make_pot "$fresh/sitechorus.pot"
		if ! diff -u <(comparable "$pot") <(comparable "$fresh/sitechorus.pot") >"$fresh/diff"; then
			head -n 40 "$fresh/diff" >&2
			die "$pot is out of date. Run: composer run i18n:pot"
		fi
		say "$pot is current."
		;;
	*)
		die "Use write or check."
		;;
esac
