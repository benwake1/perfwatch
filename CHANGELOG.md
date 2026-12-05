# Changelog

What changed in each PerfWatch release, newest first. Written by `deploy/changelog.sh` from the git history.

## [1.1.0](https://github.com/benwake1/perfwatch/releases/tag/v1.1.0) - 2026-12-05

- A release scan takes its pages in the order the previous scan queued them, which that scan now saves on its task.
- The release-scan tier test pins its scan rows to one second, so they're always in URL order.
- The production override also serves plain HTTP on port 8080 inside Docker, through the image's own Caddyfile, so update.sh's health check and the lab worker's PDF reports (app:8080) work on setup-server.sh installs.
- The one-command installers run the prebuilt public images instead of building on the server: setup-server.sh pulls docker-compose.images.yml with the production override and install.sh pulls docker-compose.images.yml, both keep building from source behind --build, honour and save PERFWATCH_VERSION, write COMPOSE_FILE and BACKUP_PATH=./backups to .env so plain docker compose commands and backups match, and remove PerfWatch images nothing uses after an update.
- README has suggested server specs and a step-by-step installation guide for people new to servers: get a server, point a domain at it, install Docker, clone, run setup-server.sh, create the admin account, rename it with APP_NAME or the dashboard branding, add a site, day-one settings, updating, and trying it locally first.
- Example site names in code comments and tests are a generic Acme demo instead of a real store's name: /sites/8-acme-demo/..., demo.acme.example
- The prebuilt images are public: Portainer no longer needs a ghcr.io registry and token first, and the Images workflow's comment says anyone can pull them
- Design notes in docs/plans stay local: they're no longer tracked, .gitignore keeps them out, and the README's folder list drops them

## [1.0.0](https://github.com/benwake1/perfwatch/releases/tag/v1.0.0) - 2026-12-01

- First release.
