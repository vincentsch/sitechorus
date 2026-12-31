#!/usr/bin/env bash
# Manage the project's local database container (sitechorus-db).
#
#   tools/db.sh up       start it (created on first use)
#   tools/db.sh status   show whether it runs and where
#   tools/db.sh down     stop it, keeping lab databases
#   tools/db.sh destroy  remove the container and its volume
#
# This script only ever touches the container and volume it creates.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

[ "$SITECHORUS_DB_MANAGED" = "1" ] || die "SITECHORUS_DB_HOST is set, so the project database container is not used."
require_docker

case "${1:-status}" in
	up)
		ensure_db
		say "Database ready at $SITECHORUS_DB_HOST (user $SITECHORUS_DB_USER)."
		;;
	status)
		docker ps --all --filter "name=^${SITECHORUS_DB_CONTAINER}\$" --format '{{.Names}}: {{.Status}} {{.Ports}}'
		;;
	down)
		docker stop "$SITECHORUS_DB_CONTAINER" >/dev/null 2>&1 || true
		say "Stopped $SITECHORUS_DB_CONTAINER."
		;;
	destroy)
		docker rm --force "$SITECHORUS_DB_CONTAINER" >/dev/null 2>&1 || true
		docker volume rm "$SITECHORUS_DB_VOLUME" >/dev/null 2>&1 || true
		say "Removed $SITECHORUS_DB_CONTAINER and its volume."
		;;
	*)
		die "Usage: tools/db.sh up|status|down|destroy"
		;;
esac
