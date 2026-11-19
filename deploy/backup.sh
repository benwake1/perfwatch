#!/usr/bin/env bash
# Back up PerfWatch now: Postgres (sites, users, settings) and ClickHouse (all
# performance data) into ./backups/<timestamp>/, then copy it off the server
# if that's set up under Settings → Backups. Run from the project folder.
#
# You don't need cron for this: the scheduler container makes a backup every
# night by itself. An existing cron line calling this script is harmless; the
# scheduler skips its run when there's already a fresh backup.
set -euo pipefail
cd "$(dirname "$0")/.."

source deploy/compose.sh
mkdir -p backups
"${compose[@]}" exec -T app php artisan perf:backup "$@"
