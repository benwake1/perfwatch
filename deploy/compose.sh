# Sourced by the deploy scripts. Sets the "compose" array to the docker compose
# command this install runs with: the same -f files as the running app
# container, so a server behind its own nginx (plain docker-compose.yml) and
# one using the production override (with Caddy) are both handled.
compose_files=$(docker ps --filter label=com.docker.compose.project=perfwatch --filter label=com.docker.compose.service=app \
  --format '{{.Label "com.docker.compose.project.config_files"}}' 2>/dev/null | head -1 || true)
compose=(docker compose)
if [ -n "$compose_files" ]; then
  IFS=',' read -r -a _files <<< "$compose_files"
  for _f in "${_files[@]}"; do compose+=(-f "$_f"); done
elif grep -qE '^APP_PORT=127\.0\.0\.1:' .env 2>/dev/null; then
  compose+=(-f docker-compose.yml)  # behind your own proxy (docs/self-hosting.md)
  # A plain "docker compose" also reads the override file (Traefik labels, a shared network), so keep it.
  if [ -f docker-compose.override.yml ]; then compose+=(-f docker-compose.override.yml); fi
else
  compose+=(-f docker-compose.yml -f docker-compose.prod.yml)
fi
