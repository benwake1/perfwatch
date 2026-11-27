#!/usr/bin/env bash
# One-command setup: creates .env with generated secrets, builds the images,
# starts everything and prints how to log in.
#
#   ./install.sh                                  # on your own computer: http://localhost:8080
#   ./install.sh --demo                           # the same, plus a demo site with synthetic data
#   ./install.sh --url https://perf.example.com   # on a server behind your own proxy (docs/self-hosting.md)
#
# With --url the app listens on 127.0.0.1 only, for your proxy to forward to.
set -euo pipefail
cd "$(dirname "$0")"

demo=0
url=""
while [ $# -gt 0 ]; do
  case "$1" in
    --demo) demo=1 ;;
    --url) url="${2:-}"; shift ;;
    --url=*) url="${1#--url=}" ;;
    *) echo "Unknown option: $1 (use --demo or --url https://your-domain)" >&2; exit 1 ;;
  esac
  shift
done
if [ -n "$url" ] && ! [[ "$url" =~ ^https?://[^/]+$ ]]; then
  echo "--url needs a full address with no path, like https://perf.example.com" >&2; exit 1
fi

command -v docker >/dev/null || { echo "Docker is required: https://docs.docker.com/get-docker/" >&2; exit 1; }
docker compose version >/dev/null 2>&1 || { echo "Docker Compose v2 is required (docker compose ...)." >&2; exit 1; }

rand_hex() { openssl rand -hex 16 2>/dev/null || LC_ALL=C tr -dc 'a-f0-9' </dev/urandom | head -c 32; }
rand_b64() { openssl rand -base64 32 2>/dev/null || head -c 32 /dev/urandom | base64; }
set_env() { sed -i.bak "s|^$1=.*|$1=$2|" .env && rm -f .env.bak; }
get_env() { grep -E "^$1=" .env | head -1 | cut -d= -f2-; }
port_taken() {
  (lsof -nP -iTCP:"$1" -sTCP:LISTEN >/dev/null 2>&1) \
    || ( (ss -ltn 2>/dev/null || true) | awk '{print $4}' | grep -qE "[:.]$1\$") \
    || (docker ps --format '{{.Ports}}' | grep -q ":$1->")
}

if [ ! -f .env ]; then
  cp .env.example .env
  set_env APP_KEY "base64:$(rand_b64)"
  set_env DB_PASSWORD "$(rand_hex)"
  set_env CLICKHOUSE_PASSWORD "$(rand_hex)"
  # Use the first free port from 8080 up (another app or container may hold 8080).
  port=8080
  while port_taken "$port"; do port=$((port + 1)); done
  if [ -n "$url" ]; then
    set_env APP_PORT "127.0.0.1:$port"
  else
    set_env APP_PORT "$port"
    set_env APP_URL "http://localhost:$port"
  fi
  echo "Created .env with generated secrets (port $port)."
elif [ -n "$url" ] && ! [[ "$(get_env APP_PORT)" =~ ^127\.0\.0\.1: ]]; then
  echo "Note: .env already exists and APP_PORT isn't bound to 127.0.0.1, so the port is open to the network." >&2
  echo "      Set APP_PORT=127.0.0.1:<port> in .env if a proxy on this machine fronts PerfWatch." >&2
fi
if [ -n "$url" ]; then
  set_env APP_URL "$url"
  case "$url" in https://*) set_env SESSION_SECURE_COOKIE true ;; *) set_env SESSION_SECURE_COOKIE false ;; esac
fi

echo "Building and starting PerfWatch (first build takes a few minutes)..."
docker compose up -d --build

bind="$(get_env APP_PORT)"; bind="${bind:-8080}"
port="${bind##*:}"   # APP_PORT may be "8080" or "127.0.0.1:8080"
printf "Waiting for the app"
ready=0
for _ in $(seq 1 60); do
  if curl -fsS "http://127.0.0.1:${port}/up" >/dev/null 2>&1; then echo " ready."; ready=1; break; fi
  printf "."; sleep 3
done
if [ "$ready" = 0 ]; then
  echo
  echo "The app didn't answer within 3 minutes. Check: docker compose logs app" >&2
  exit 1
fi

if [ "$demo" = 1 ]; then
  docker compose exec -T app php artisan perf:demo
fi

if [ -n "$url" ]; then
  cat <<EOF

PerfWatch is running on 127.0.0.1:${port}.

Point your reverse proxy at http://127.0.0.1:${port} for $(get_env APP_URL)
(examples for nginx, Caddy and Traefik are in docs/self-hosting.md), then open
$(get_env APP_URL) and create your admin account.

EOF
else
  cat <<EOF

PerfWatch is running.

  Dashboard:  http://localhost:${port}

Next steps: open the dashboard and create your admin account, then click
"Add site" and paste the snippet it gives you into your site.

  Try demo data:   docker compose exec app php artisan perf:demo
  CrUX data:       add a Google CrUX API key under Settings in the dashboard

EOF
fi
