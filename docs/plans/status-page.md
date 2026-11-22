# Public status page

An opt-in, per-site public page built from the existing uptime checks.

## Using it
Site settings → **Public status page** (admins only): on/off switch, optional title (defaults to the site name), "Show response times", "Let search engines list the page". Turning it on creates an unguessable 24-character slug. **New address** replaces the slug and the old address 404s at once.

- Page: `/s/{slug}` (not under `/status`, which is the admin system status).
- JSON: `/s/{slug}.json`, with `Access-Control-Allow-Origin: *` for embedding.
- Both are unauthenticated, throttled at 60 requests a minute per IP, and cached for 60 seconds (`Cache::remember`, also forgotten on save or regenerate).
- A site with the page off, or a wrong slug, gets 404. The page and JSON send `X-Robots-Tag: noindex, nofollow` unless indexing was allowed. The JSON is always `noindex`.

## What it shows
State: **up** (All systems operational), **degraded** (up, but a check failed since the last good one), **down** (two failed checks in a row, the same rule as alerts), or **unknown** (uptime checks off, none yet, or none for longer than max(15 min, 3x interval)). Also last check time, uptime for 24h/7d/30d/90d, a 90-day daily strip, a 24-hour strip in 15-minute blocks, and incidents from the last 90 days (up to 25). Incidents are runs of two or more failed checks, via `Uptime::outages()`. Error text is deliberately not shown. Hover tooltips use `title`.

Block colours: grey = no checks, green = all passed, amber = some failed but the period was at least 99% up, red = below 99%.

## Design notes
- A standalone Blade view (`resources/views/status-page.blade.php`) with inline CSS rather than an Inertia page: no app shell or JS, light and dark through `prefers-color-scheme`, and a cacheable plain response. I did not reuse the React `StatusStrip` for that reason.
- Data comes from `App\Support\StatusPage` (also unit-tested through the JSON). The JSON carries only `title, state, label, checked_at, generated_at, uptime, median_ms, show_response_times, days[], hours[], incidents[], indexable`. It has no site id, origin, URL or error strings.
- Migration `2026_11_29_000006_add_site_status_page`: `status_page_enabled`, `status_page_slug` (unique), `status_page_title`, `status_page_response_times`, `status_page_indexable`.
- Routes: `statuspage`, `statuspage.json`, `statuspage.update`, `statuspage.regenerate`. Tests: `tests/Feature/StatusPageTest.php`.
- Docker note for parallel sessions: the compose `test` service uses the shared tag `perfwatch-test:latest`, so another session's build can replace your image mid-run (my first runs silently ran another branch's tests). I used a compose override with a different image tag.

## Suggested README / Help wording
> **Public status page.** In a site's settings you can turn on a public status page at `/s/<secret>`. It shows whether the site is up, uptime for 24 hours to 90 days, daily and 15-minute strips and recent incidents, using the uptime checks (so turn those on). It shows nothing about your other sites, and asks search engines not to list it unless you allow that. "New address" makes a new secret and the old link stops working. `/s/<secret>.json` returns the same data for embedding. Pages are cached for a minute.
