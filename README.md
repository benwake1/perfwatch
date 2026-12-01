# PerfWatch

A self-hosted web-performance tool that combines real-user monitoring (RUM), scheduled Lighthouse lab tests and Google CrUX data in one dashboard. It is built for frontend teams: one script tag per site, results broken down by page template and owning team.

## Quick start

Requirements: Docker with Compose v2.

```bash
./install.sh          # or: ./install.sh --demo   to load a demo site with synthetic data
```

This creates `.env` with generated secrets, picks a free port, builds the images, starts everything and prints the dashboard URL. The first build takes a few minutes, because it installs Laravel and Chromium.

On your first visit, PerfWatch asks you to create the admin account.

## Deploying to a server

See [DEPLOY.md](DEPLOY.md). In short, copy the folder to a Linux server with Docker and run `./deploy/setup-server.sh perf.yourcompany.com`. You get HTTPS automatically, plus backups with `./deploy/backup.sh`.

Already running Docker with nginx, Caddy or Traefik in front? See [docs/self-hosting.md](docs/self-hosting.md): `./install.sh --url https://perf.yourcompany.com`, then point your proxy at the port it prints. On Portainer or Coolify, the same guide has a [section for each](docs/self-hosting.md#portainer-coolify-and-other-platforms).

## Users and sign-in

- **Admins** add sites, change settings and manage users. **Viewers** see dashboards and can run lab tests, staging checks, experiments and user flows. Each viewer sees every site, or only the sites ticked for them on the **Users** page (useful for client logins).
- Add people on the **Users** page. Each new person gets a temporary password, shown once, and can change it on their account page.
- **Google or GitHub sign-in (optional):** set `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` (or the `GITHUB_` pair) in `.env`. Use `APP_URL/auth/google/callback` as the redirect URL. Set `SSO_ALLOWED_DOMAINS=yourcompany.com` to give anyone with that email domain a viewer account on their first sign-in. Then run `docker compose up -d`.
- **Two-factor:** password sign-ins can add an authenticator app (with one-time recovery codes) on the Account page, and an admin can require it under **Settings**. Google and GitHub sign-ins don't ask for a code; those providers have their own. An admin can reset someone's two-factor on the Users page.
- **Forgot password:** the sign-in page offers a reset link by email once outgoing email is set up. The link works once, for 60 minutes.
- If you're locked out, run `docker compose exec app php artisan perf:user you@example.com --admin`. It creates the user, or resets their password (and turns off their two-factor), and prints a temporary one.

## Add a site

Open the dashboard, click **Add site**, and enter the site's name and address. The Install page then gives you one line to add to every page, with step-by-step guides for plain HTML, Google Tag Manager, WordPress, Shopify, Magento and Next.js. It also shows a live "receiving data" status:

```html
<script async src="https://perf.yourcompany.com/rum.js?key=..."></script>
```

Page types work without setup: URLs are grouped automatically (`/products/*`), or a page can name itself with `<meta name="page-type" content="Product page">`. On Shopify, `{{ template.name }}` does this for every template.

In the site's **Settings** you can also:

- Add page templates and owning teams, such as `/products/*` for "Product page". `*` matches one path segment and `**` matches any depth. A pattern starting with `~` is a regex.
- Set performance targets (your own p75 goals) and lab budgets (limits like "JavaScript under 500 KB").
- Choose which pages to lab-test, on which devices and how often, or let PerfWatch add the busiest page of each top page type from real traffic.
- Turn on uptime checks (every 1, 5 or 15 minutes) and HTTPS certificate warnings.
- Track single-page-app route changes, and leave out traffic by IP range or user agent.
- List competitors to benchmark in CrUX.
- Lower the share of page views collected on very busy sites.
- Email the monthly client report on the 1st, and create read-only share links.
- Copy the deploy-marker command for your CI pipeline.

For CrUX field data, add a free Google CrUX API key under **Settings**. It's the default for every site. To keep a client's CrUX usage in their own Google Cloud project, give that site its own key in its settings. Keys are checked with Google before they're saved and stored encrypted. CrUX then updates daily, or straight away with **Pull now**. (`CRUX_API_KEY` in `.env` still works as a fallback.)

Each site makes `(1 + lab-test URLs + competitors) × 2` CrUX requests a day: the origin, each lab URL and each competitor, on mobile and desktop. The API is free, with a per-project rate limit. CrUX data only feeds the Google CrUX page. The rest of the dashboard uses your own real-user data from `rum.js`.

Everything is also available from the command line (`perf:site`, `perf:template`) if you'd rather script it.

## What you get

Each site has its own sidebar, and a filter bar runs across every page: date range, device, page type, browser, country, connection, navigation type, release and a single page. Countries come from Cloudflare's header or, without Cloudflare, [IP geolocation by DB-IP](https://db-ip.com) (CC BY 4.0); only the country is stored, never the IP address.

| Page | What it shows |
| --- | --- |
| Overview | Core Web Vitals pass or fail, a card per metric with p75, its good/needs-improvement/poor split and the change since the previous period, experiences over time with release markers, "what needs attention", and page types |
| LCP / INP / CLS / TTFB / FCP | Trend, distribution, and splits by page type, device, browser, country, connection and navigation. LCP adds its four sub-parts, the LCP elements and resources. INP adds its phases, the slow elements and the scripts behind them. CLS adds the elements that shift |
| Pages | Every URL with its metrics. Click one to filter the whole dashboard to it |
| Scripts & third parties | Which script hosts run during interactions, and how much of that time is third-party |
| Cache | CDN or server cache hit rate (from a `Server-Timing` header) and how much slower misses were, with pages that should have been cached |
| Conversions | Conversion rate by how fast the first page was, for sites that mark the page that converts |
| Errors & console | JavaScript errors and failed requests from real visitors, new ones since a release, and when web fonts arrived |
| Releases & review | Each release and note, with a before/after verdict from real visitors and a sign-off |
| Lab tests | Lighthouse (median of 3 runs) next to field data for the same page, with top opportunities, budgets, a filmstrip, waterfall and console for each run, and score history with release markers. Optionally also the busiest page of the top page types from real traffic, and a daily comparison with competitors' homepages |
| User flows | Scripted journeys (click, type, wait) measured step by step, such as search → product → basket |
| Experiments | Try a change in the lab (block requests, add to `<head>`, find and replace in the HTML) and compare before and after, without touching the site |
| Staging checks | Test the lab pages on a staging host (with an optional basic-auth login) and compare them with production, from the dashboard or CI |
| Custom timings | Your own numbers: durations your pages send (`PerfWatch.timing()` or `performance.measure('pw:…')`), with p75, median, trend and a split by any custom dimension |
| Google CrUX | Your origin, test pages and competitors, with history |
| Uptime | Optional checks every 1, 5 or 15 minutes: availability, response time, a status strip and outages, with alerts. HTTPS certificate expiry, with warnings 14 and 3 days ahead. An optional public status page at `/s/<secret>` (and `.json`) |
| Client report | A branded month summary to preview, download as a PDF, or email on the 1st |
| Install & status | The snippet, platform guides, page types, releases and live data status |
| Help & glossary | What every page and term means, searchable |

Install-wide pages for admins: **Users**, **Settings** (CrUX key, email, Slack/Teams webhook, off-server backups, lab test throttling, required two-factor), **Audit log** (every change to sites, users, settings, share links, tokens and releases, plus sign-ins; secrets are only ever shown as "changed"; kept 365 days, `AUDIT_RETENTION_DAYS`) and **System status** (ingest, lab worker, scheduled jobs, databases, disk, backups and email).

Alerts: a weekly summary email and regression alerts per person (Account page), plus a Slack, Teams, Discord or other webhook for the whole install, and optionally one per site (Site settings) used as well as or instead of it. Alerts cover real-visitor slowdowns, lab regressions, outages, expiring certificates, and lab budgets or field targets that go from met to missed (once, then again when they're met). Missed targets and budgets also show as notices on the Overview, and missed targets in the weekly email.

Pages and Lab tests download as CSV with the current filters. Single-page-app route changes (soft navigations, Chrome 151+) can be tracked per site. For CI, `integrations/github-action` marks releases or runs a staging check and fails the job when it fails. The monthly client report can be emailed as a PDF on the 1st of each month (Site settings → Monthly report by email). Alert webhooks may only post to public addresses unless `WEBHOOK_ALLOW_PRIVATE=true`. Likewise the lab refuses private and internal addresses (localhost, 10.x, 192.168.x, cloud metadata, Docker services, and names that resolve to them) for every page and file it loads; list a staging host on a private network in `LAB_ALLOW_PRIVATE_HOSTS`.

Custom dimensions label page views (`PerfWatch.dimension('plan', 'pro')` or `<meta name="perfwatch:dim:plan" content="pro">`, up to 5) and work as a filter on every dashboard. Keep personal data out of them. The Install page has the snippets.

## AI assistants (MCP)

PerfWatch is an MCP server at `APP_URL/mcp`, so Claude and other assistants can answer questions like "why is checkout slow on mobile?" or write up a month for a client. Create a personal token on the **Account** page (it expires after 90 days unless you pick 30, 365 or never) and add it to the assistant as an `Authorization` header (the Help page has the steps for the Claude app and Claude Code). Tokens only read by default. Tick **Can run lab tests** to also let the assistant start lab tests, staging checks and experiments, up to 20 an hour. An assistant sees only the sites its user can see, and never changes settings, sites or users.

Tools: `list-sites`, `site-overview`, `metric-breakdown`, `diagnose-metric`, `releases`, `release-review`, `lab-results`, `crux`, `uptime`, `monthly-report`, and for tokens allowed to run lab work `run-lab-test`, `start-staging-check`, `start-experiment` and `get-task-result`.

## How it fits together

```
site pages ── rum.js ──► app /api/beacon ──► Redis list ──(every 10 s)──► ClickHouse perf.pageviews
CI ──► app /api/deploys ──► Postgres
scheduler ──► perf:crux (daily) ──► CrUX History API ──► ClickHouse perf.crux
scheduler ──► perf:lab (per site interval) ──► Redis ──► lab-worker (Lighthouse + Chromium) ──► ClickHouse perf.lab_runs
staging checks, experiments, flows, report PDFs ──► Redis ──► lab-worker ──► ClickHouse perf.lab_task_runs / Redis
scheduler ──► uptime checks, regression alerts, weekly and monthly emails, backups
dashboard (Laravel + Inertia React) ◄── Postgres (sites, users, settings, deploys) + ClickHouse (events)
assistants ──► app /mcp (personal tokens)
```

| Container | Role |
| --- | --- |
| `app` | Laravel 12 on FrankenPHP: dashboard (Inertia + React), beacon ingest, deploy and check API, MCP server, serves `rum.js`, runs migrations |
| `scheduler` | Same image, runs `schedule:work`: beacon flush, CrUX pull, lab queue, uptime checks, alerts, emails and backups |
| `lab-worker` | Node 22, Lighthouse 13 and Chromium: lab tests, staging checks, experiments, user flows and report PDFs |
| `postgres` | App data: sites, users, settings, templates, deploys, checks |
| `redis` | Beacon buffer, lab job queue, cache, sessions |
| `clickhouse` | Page views, errors, lab runs, staging check and experiment runs, uptime checks, CrUX history (schema in `docker/clickhouse/init.sql`) |

## Repository layout

```
docker-compose.yml, install.sh, Makefile, .env.example
docker/app/          Dockerfile (Laravel skeleton + our code overlaid) and entrypoint
docker/clickhouse/   ClickHouse schema
src/                 Laravel code copied over a fresh laravel/laravel 12 skeleton at build time
frontend/            Dashboard pages (React, Inertia, shadcn/ui, Recharts)
rum/                 rum.js source (web-vitals 6 attribution build + LoAF), bundled with esbuild
lab-worker/          Lighthouse worker
deploy/              Server setup, update and backup scripts
integrations/        GitHub Action for release markers and staging checks
docs/plans/          Design notes for larger features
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

For Magento stores, install the companion module, [PerfWatch_Meta](https://github.com/benwake1/magento2-perfwatch-meta), from the Magento root:

```bash
composer require perfwatch/module-meta
bin/magento module:enable PerfWatch_Meta && bin/magento setup:upgrade && bin/magento cache:flush
```

It can add the snippet from the admin (Stores > Configuration > PerfWatch > Tracking, with a switch per store view) and lets PerfWatch through the Content Security Policy that Magento 2.4.7+ enforces on checkout. It also adds the `page-type`, `page-cacheable` and `perfwatch-currency` meta tags on every page, and a `perfwatch-conversion` tag on the order success page. With Magento's built-in full-page cache it adds `Server-Timing: fpc;desc=HIT|MISS`, `bin/magento perfwatch:release` marks a deploy, and the admin shows whether page views are arriving (from `GET /api/rum-status?key=`, which answers only yes or no and the minute of the last page view).

The snippet is just the site key. Sample rate, conversions, console capture and single-page app tracking come with `rum.js` itself (served by the app, cached for five minutes), so changing them in Site settings never means updating the snippet.

## Licence

Copyright (c) 2026 Ben Wake. Open source under the [MIT licence](LICENSE.md): use, change, share or sell it, as long as the copyright notice comes with it.

Parts that come with their own licences:

- [axe-core](https://github.com/dequelabs/axe-core) (MPL-2.0), used unchanged by the accessibility scanner.
- [Lighthouse](https://github.com/GoogleChrome/lighthouse) and [web-vitals](https://github.com/GoogleChrome/web-vitals) (Apache-2.0).
- The IP-to-country data from [DB-IP](https://db-ip.com) (CC BY 4.0), which needs the credit the dashboard already shows.

