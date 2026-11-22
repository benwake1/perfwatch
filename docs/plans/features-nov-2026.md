# Five features from the November 2026 comparison

Status: approved by Ben on 22 Nov 2026 ("do them all"), being built.

Background: DebugBear, Calibre and SpeedCurve changelogs (Nov 2026) against what PerfWatch has. The five gaps worth closing, in build order. Each section says what it is, how it works, what changes, and how it's tested.

## 1. Per-client site access

**Why:** viewers see every site. An agency, or anyone running PerfWatch for several clients, needs a client's login to show only that client's sites. Needed before PerfWatch is public.

**Design**
- `users.all_sites` (boolean, default true, so nothing changes for existing people) and a `site_user` pivot table.
- Admins always see every site. Anyone else sees every site when `all_sites` is on, or only the sites ticked for them.
- `User::canSee($site)` and `Site::visibleTo($user)` are the only two checks; everything else calls them.
- One middleware, `SiteAccess`, on every web route with a `{site}` parameter: a signed-in person who can't see the site gets a 404 (not 403, so site ids can't be probed). It runs before route-model binding, like `AuthOrShareLink`.
- Everywhere sites are listed filters by `visibleTo`: the sites list, the site switcher, the Account page's alert sites, the digest (each person gets only their sites), regression alerts (only sent to people who can see the site), MCP `list-sites`, and MCP tools taking a site id.
- Users page: per person, "All sites" or a list of ticks. Adding a person takes the same choice.

**Tests:** a limited viewer sees only their sites on the list, switcher and MCP, gets 404s on others (dashboard, lab run, report PDF, MCP tool), and gets alerts and digest only for their sites; an all-sites viewer is unchanged; admins see all.

## 2. Single-page-app navigations (soft navigations)

**Why:** Chrome 151 shipped the Soft Navigations API and CrUX now reports experimental soft-navigation metrics. Calibre already tracks them. Hyvä checkout, PWA Studio and Next.js storefronts change pages without a reload, so today those route changes are invisible.

**Design**
- Opt-in per site ("Track single-page-app navigations"), because it changes how the first page's CLS and INP are finalised (at the first route change). The snippet gains `&spa=1`, like `&conv=1`.
- `rum.js` passes `reportSoftNavs: true` to web-vitals (6.2.3 supports it; no new dependency). Metrics carry a `navigationId`; a soft navigation with a new id becomes its own page view: new `pv` id, its own URL, `nav = soft-navigation`, its own errors, no TTFB (web-vitals reports 0, which would drag TTFB down). When a route change starts, the previous record is sent straight away, since its metrics are final. Back/forward-cache restores keep their existing handling (web-vitals keeps the original navigation id for them).
- Server: nothing new to store: `nav_type` already exists. The Navigation filter shows "Single-page navigation", so they can be split out or excluded.
- Soft navigations count as page views in every view. Help explains that CrUX's headline numbers leave them out, so filter Navigation to compare like with like.

**Tests:** a beacon with `nav=soft-navigation` is stored with that type and no TTFB; the snippet carries `spa=1` when on. The rum.js change is checked in a browser.

## 3. Uptime checks

**Why:** DebugBear added uptime monitoring this year. A site being down is the most basic performance problem, and PerfWatch already has alerts, email and webhooks.

**Design**
- Per site: on/off, a path on the site's own address (default `/`, so it can't be pointed at other hosts), and how often (1, 5 or 15 minutes; default 5).
- `perf:uptime` runs every minute from the scheduler and checks the sites that are due, in parallel (`Http::pool`), with a 15-second timeout and up to 5 redirects. Down means a connection error, a timeout, or a 5xx/4xx status.
- Results go into a new ClickHouse table `uptime_checks` (site, time, ok, status, ms, error), kept 13 months.
- State on the site (`uptime_state`, `uptime_changed_at`, `uptime_fails`): two failures in a row mark it down and alert; the first success after that marks it up and sends a recovery. Alerts go to the people with alerts on who can see the site (email) and to the chat webhook.
- An "Uptime" page per site: availability for 24 hours, 7 and 30 days, response time over time, and the outages (start, end, length, the error).

**Tests:** checks are recorded; two failures alert once; recovery alerts once; a site not due isn't checked; the page shows availability and outages.

## 4. Lab pages picked from real traffic

**Why:** Calibre crawls sites to find pages to test. PerfWatch already knows which pages visitors actually use.

**Design**
- Per site: "Also lab-test the busiest page of the top N page types" (off, 3, 5 or 10).
- Daily (`perf:lab-pages`), and when the setting is saved, PerfWatch picks the most-viewed URL of each of the N busiest page types over the last 7 days and stores them in `lab_auto_urls`. The daily refresh keeps the picks stable so lab trends stay comparable.
- The scheduled lab run tests the manual pages plus the picked pages (no duplicates). Site settings and the Lab page show which pages were picked and from which page type.

**Tests:** picks one URL per busiest type, skips ones already listed, respects N, and the queue includes them.

## 5. GitHub Action and CSV export

**GitHub Action:** a composite action in `integrations/github-action/` that marks a release, or runs a staging check and fails the job when the check fails. It's just `curl` calls to the existing API, so it can also be copied into any repository. Site settings shows a ready-made workflow next to the deploy command.

**CSV export:** a "Download CSV" button on Pages and Lab tests, with the current filters: one row per page (views, p75 of each metric, % good), and one row per lab page and device (latest score and metrics). Share-link visitors can download too, since they can already see the same numbers.

**Tests:** each CSV has the expected header and rows and respects filters; it's refused for a site the person can't see.

## Order and checks

Build 1 to 5 in order, with tests for each, then update the README, Help and the MCP article, run the full test suite and the type check, and check every feature in the local app.
