# PerfWatch

An internal web-performance tool that combines real-user monitoring (RUM), scheduled Lighthouse lab tests and Google CrUX data in one dashboard. It is built for frontend teams: one script tag per site, results broken down by page template and owning team.

## Quick start

Requirements: Docker with Compose v2.

```bash
./install.sh          # or: ./install.sh --demo   to load a demo site with synthetic data
```

This creates `.env` with generated secrets, picks a free port, builds the images, starts everything and prints the dashboard URL. The first build takes a few minutes, because it installs Laravel and Chromium.

On your first visit, PerfWatch asks you to create the admin account.

## Deploying to a server

See [DEPLOY.md](DEPLOY.md). In short, copy the folder to a Linux server with Docker and run `./deploy/setup-server.sh perf.yourcompany.com`. You get HTTPS automatically, plus backups with `./deploy/backup.sh`.

## Users and sign-in

- **Admins** add sites, change settings and manage users. **Viewers** see dashboards and can run lab tests. Each viewer sees every site, or only the sites ticked for them on the **Users** page (useful for client logins).
- Add people on the **Users** page. Each new person gets a temporary password, shown once, and can change it on their account page.
- **Google or GitHub sign-in (optional):** set `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` (or the `GITHUB_` pair) in `.env`. Use `APP_URL/auth/google/callback` as the redirect URL. Set `SSO_ALLOWED_DOMAINS=yourcompany.com` to give anyone with that email domain a viewer account on their first sign-in. Then run `docker compose up -d`.
- If you're locked out, run `docker compose exec app php artisan perf:user you@example.com --admin`. It creates the user, or resets their password, and prints a temporary one.

## Add a site

Open the dashboard, click **Add site**, and enter the site's name and address. The Install page then gives you one line to add to every page, with step-by-step guides for plain HTML, Google Tag Manager, WordPress, Shopify, Magento and Next.js. It also shows a live "receiving data" status:

```html
<script async src="https://perf.yourcompany.com/rum.js?key=..."></script>
```

Page types work without setup: URLs are grouped automatically (`/products/*`), or a page can name itself with `<meta name="page-type" content="Product page">`. On Shopify, `{{ template.name }}` does this for every template.

In the site's **Settings** you can also:

- Add page templates and owning teams, such as `/products/*` for "Product page". `*` matches one path segment and `**` matches any depth. A pattern starting with `~` is a regex.
- Choose which pages to lab-test and how often.
- List competitors to benchmark in CrUX.
- Lower the share of page views collected on very busy sites.
- Copy the deploy-marker command for your CI pipeline.

For CrUX field data, add a free Google CrUX API key under **Settings**. It's the default for every site. To keep a client's CrUX usage in their own Google Cloud project, give that site its own key in its settings. Keys are checked with Google before they're saved and stored encrypted. CrUX then updates daily, or straight away with **Pull now**. (`CRUX_API_KEY` in `.env` still works as a fallback.)

Each site makes `(1 + lab-test URLs + competitors) × 2` CrUX requests a day: the origin, each lab URL and each competitor, on mobile and desktop. The API is free, with a per-project rate limit. CrUX data only feeds the Google CrUX page. The rest of the dashboard uses your own real-user data from `rum.js`.

Everything is also available from the command line (`perf:site`, `perf:template`) if you'd rather script it.

## What you get

Each site has its own sidebar, and a filter bar runs across every page: date range, device, page type, browser, country, connection, navigation type, release and a single page.

| Page | What it shows |
| --- | --- |
| Overview | Core Web Vitals pass or fail, a card per metric with p75, its good/needs-improvement/poor split and the change since the previous period, experiences over time with release markers, "what needs attention", and page types |
| LCP / INP / CLS / TTFB / FCP | Trend, distribution, and splits by page type, device, browser, country, connection and navigation. LCP adds its four sub-parts, the LCP elements and resources. INP adds its phases, the slow elements and the scripts behind them. CLS adds the elements that shift |
| Pages | Every URL with its metrics. Click one to filter the whole dashboard to it |
| Scripts & third parties | Which script hosts run during interactions, and how much of that time is third-party |
| Lab tests | Lighthouse (median of 3 runs) next to field data for the same page, with top opportunities. Optionally also the busiest page of the top page types from real traffic |
| Uptime | Optional checks every 1, 5 or 15 minutes: availability, response time and outages, with alerts. HTTPS certificate expiry, with warnings 14 and 3 days ahead |
| Google CrUX | Your origin, test pages and competitors, with history |
| Install & status | The snippet, platform guides, page types, releases and live data status |

Pages and Lab tests download as CSV with the current filters. Single-page-app route changes (soft navigations, Chrome 151+) can be tracked per site. For CI, `integrations/github-action` marks releases or runs a staging check and fails the job when it fails. The monthly client report can be emailed as a PDF on the 1st of each month (Site settings → Monthly report by email). Alert webhooks may only post to public addresses unless `WEBHOOK_ALLOW_PRIVATE=true`.

## How it fits together

```
site pages ── rum.js ──► app /api/beacon ──► Redis list ──(every 10 s)──► ClickHouse perf.pageviews
CI ──► app /api/deploys ──► Postgres
scheduler ──► perf:crux (daily) ──► CrUX History API ──► ClickHouse perf.crux
scheduler ──► perf:lab (per site interval) ──► Redis ──► lab-worker (Lighthouse + Chromium) ──► ClickHouse perf.lab_runs
dashboard (Laravel + Blade + Chart.js) ◄── Postgres (sites, templates, deploys) + ClickHouse (events)
```

| Container | Role |
| --- | --- |
| `app` | Laravel 12 on FrankenPHP: dashboard, beacon ingest, deploy webhook, serves `rum.js`, runs migrations |
| `scheduler` | Same image, runs `schedule:work`: beacon flush, CrUX pull, lab queue |
| `lab-worker` | Node 22, Lighthouse 13 and Chromium |
| `postgres` | App data: sites, templates, deploys |
| `redis` | Beacon buffer, lab job queue, cache, sessions |
| `clickhouse` | Page views, lab runs, CrUX history (schema in `docker/clickhouse/init.sql`) |

## Repository layout

```
docker-compose.yml, install.sh, Makefile, .env.example
docker/app/          Dockerfile (Laravel skeleton + our code overlaid) and entrypoint
docker/clickhouse/   ClickHouse schema
src/                 Laravel code copied over a fresh laravel/laravel 12 skeleton at build time
rum/                 rum.js source (web-vitals 6 attribution build + LoAF), bundled with esbuild
lab-worker/          Lighthouse worker
```

## Useful commands

```bash
make logs                                   # follow all logs
make lab                                    # queue lab tests for every site now
make flush                                  # move buffered beacons into ClickHouse now
make artisan cmd="perf:crux 1 --periods=40" # any artisan command
docker compose exec app php artisan perf:demo   # add a demo site with synthetic data
```

## Notes

- Long Animation Frames script attribution is Chromium-only, and browser support for INP, LCP and CLS varies. Other browsers report whichever metrics they support, so expect Chromium to dominate the INP views.
- `APP_URL` must be the public URL that sites load `rum.js` from. Put the app behind your usual TLS proxy or load balancer in production.
- Lab tests use Lighthouse's simulated throttling unless an admin picks **Applied** under **Settings → Lab test throttling**. Applied (devtools) throttling really slows the browser down: tests take longer and scores are usually lower, but closer to DebugBear's numbers. `LAB_THROTTLING` in `.env` (`simulate` or `devtools`) is only the default until a choice is saved. Each run records its method; lab alerts, staging checks and the score history compare like with like, and the chart marks where the method changed. Review lab budgets after switching.
- Page views are kept for 13 months (a ClickHouse TTL).

## Magento

For Magento stores, the companion module in the `benwake1/magento2-perfwatch-meta` repository adds the `page-type` meta tag on every page, plus a `page-cacheable` tag showing whether any layout block sets `cacheable="false"`.

## Licence

Copyright (c) 2026 Ben Wake. Free to use and modify for your own internal purposes under the [PolyForm Internal Use License 1.0.0](LICENSE.md): you can't redistribute or sell it, and the copyright notice must be kept. This is not an open-source licence.

