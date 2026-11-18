#!/usr/bin/env bash
# Back up PerfWatch: Postgres (sites, users, settings) and ClickHouse (all
# performance data) into ./backups/<timestamp>/. Run from the project folder.
# Keeps the 7 most recent backups. Restore steps are in DEPLOY.md.
set -euo pipefail
cd "$(dirname "$0")/.."

compose=(docker compose -f docker-compose.yml -f docker-compose.prod.yml)

env_get() { grep -E "^$1=" .env | head -1 | cut -d= -f2-; }
dir="backups/$(date -u +%Y%m%d-%H%M%S)"
mkdir -p "$dir"

echo "Postgres..."
"${compose[@]}" exec -T postgres pg_dump -U "$(env_get DB_USERNAME)" -d "$(env_get DB_DATABASE)" --clean --if-exists | gzip > "$dir/postgres.sql.gz"

echo "ClickHouse..."
for table in pageviews lab_runs crux; do
  "${compose[@]}" exec -T clickhouse clickhouse-client \
    --user "$(env_get CLICKHOUSE_USER)" --password "$(env_get CLICKHOUSE_PASSWORD)" \
    --query "SELECT * FROM perf.$table FORMAT Native" | gzip > "$dir/clickhouse-$table.native.gz"
done

ls -lh "$dir"
ls -1dt backups/*/ 2>/dev/null | tail -n +8 | xargs -r rm -rf
echo "Backup saved in $dir"
