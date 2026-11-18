#!/usr/bin/env bash
# One-command setup: creates .env with generated secrets, builds the images,
# starts everything and prints how to log in.
set -euo pipefail
cd "$(dirname "$0")"

command -v docker >/dev/null || { echo "Docker is required: https://docs.docker.com/get-docker/" >&2; exit 1; }
docker compose version >/dev/null 2>&1 || { echo "Docker Compose v2 is required (docker compose ...)." >&2; exit 1; }

rand_hex() { openssl rand -hex 16 2>/dev/null || LC_ALL=C tr -dc 'a-f0-9' </dev/urandom | head -c 32; }
rand_b64() { openssl rand -base64 32 2>/dev/null || head -c 32 /dev/urandom | base64; }
set_env() { sed -i.bak "s|^$1=.*|$1=$2|" .env && rm -f .env.bak; }
get_env() { grep -E "^$1=" .env | head -1 | cut -d= -f2-; }

if [ ! -f .env ]; then
  cp .env.example .env
  set_env APP_KEY "base64:$(rand_b64)"
  set_env DB_PASSWORD "$(rand_hex)"
  set_env CLICKHOUSE_PASSWORD "$(rand_hex)"
  # Use the first free port from 8080 up (another app or container may hold 8080).
  port=8080
  while (lsof -nP -iTCP:"$port" -sTCP:LISTEN >/dev/null 2>&1) || (docker ps --format '{{.Ports}}' | grep -q ":$port->"); do
    port=$((port + 1))
  done
  set_env APP_PORT "$port"
  set_env APP_URL "http://localhost:$port"
  echo "Created .env with generated secrets (port $port)."
fi

echo "Building and starting PerfWatch (first build takes a few minutes)..."
docker compose up -d --build

port="$(get_env APP_PORT)"; port="${port:-8080}"
printf "Waiting for the app"
for _ in $(seq 1 60); do
  if curl -fsS "http://localhost:${port}/up" >/dev/null 2>&1; then echo " ready."; break; fi
  printf "."; sleep 3
done

if [ "${1:-}" = "--demo" ]; then
  docker compose exec -T app php artisan perf:demo
fi

cat <<EOF

PerfWatch is running.

  Dashboard:  http://localhost:${port}

Next steps: open the dashboard and create your admin account, then click
"Add site" and paste the snippet it gives you into your site.

  Try demo data:   docker compose exec app php artisan perf:demo
  CrUX data:       add a Google CrUX API key under Settings in the dashboard

EOF
