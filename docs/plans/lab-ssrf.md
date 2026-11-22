# Lab SSRF guard

Lab runs no longer reach private or internal addresses. Staging checks, experiments, flows **and** scheduled lab tests all go through the guard.

## What was built

- `lab-worker/ipguard.js`: the shared helper.
  - `isBlockedIp(ip)` covers IPv4 loopback, 0/8, RFC1918, 169.254/16 (cloud metadata), CGNAT 100.64/10, benchmark, documentation, reserved, multicast and broadcast. It covers IPv6 `::`, `::1`, fc00::/7, fe80::/10, fec0::/10, multicast, Teredo and documentation. IPv4-mapped (`::ffff:a.b.c.d`), NAT64 (`64:ff9b::/96`) and 6to4 (`2002::/16`) are judged by the IPv4 address inside; `64:ff9b:1::/48` is blocked outright. An unparseable address counts as blocked.
  - `createGuard({allow, resolve})` returns `decide(url, type)`. Literal IPs are checked directly (Chrome writes `2130706433` or `0x7f.1` as `127.0.0.1`, so the URL's hostname is already canonical). A name is resolved in Node, and **any** blocked address blocks it. Lookups are cached for the run. `localhost` and `*.localhost` are always blocked; `file:` and `ftp:` too; `data:`, `blob:` and `about:` pass.
  - `LAB_ALLOW_PRIVATE_HOSTS` (comma-separated host names, exact match) skips the check for those hosts.
- `lab-worker/tasks.js`: CDP `Fetch` interception on the page for **every** request at the request stage, so redirects (each hop is a new paused request) and subresources are covered. A blocked request is failed with `BlockedByClient`. `intercept()` merges the guard with the existing auth and HTML-rewrite handling on one session. `guardOtherTargets()` adds the same check on cross-origin iframes, workers and popups, held at start until the guard is on.
- `renderPdf` is untouched and uses no guard: it loads the app's own internal address on purpose.
- `lab-worker/worker.js`: `runOnce` now always runs through `runOnPage` (Puppeteer page), so scheduled tests get the guard and the plain-Lighthouse path no longer exists. I picked this over adding interception to Lighthouse's own Chrome port: one launch path, one place to enforce.
- Errors: a blocked page document (including a redirect to one) fails the run with `Blocked: private address (host). The lab only tests public addresses; an admin can list a private staging host in LAB_ALLOW_PRIVATE_HOSTS.` In a flow, the step is named in the message. Blocked subresources do not fail the run (the page just loses them); they do count if the page itself was refused.
- Server side (defence in depth): `LabTasks::privateHost()` / `assertPublic()` refuse `localhost`, `*.localhost`, IP literals in blocked ranges, and numeric forms like `2130706433`. Applied to staging hosts (settings), check base URL (dashboard, MCP and `/api/checks`), experiment URLs and flow visit steps. Honours the same `LAB_ALLOW_PRIVATE_HOSTS`.
- `docker-compose.yml`: `LAB_ALLOW_PRIVATE_HOSTS: "${LAB_ALLOW_PRIVATE_HOSTS:-}"` on the worker. `.env.example` documents it; the app reads it from `.env` too (`config('perf.lab_allow_private_hosts')`).
- `Dockerfile`: copies `ipguard.js`.

## Scheduled tests: guarded, and why

Admins set a site's lab URLs, so the risk is lower, but a site's own page can redirect or embed anything, and a compromised site would turn the lab into an internal scanner. One rule for every path is easier to reason about and to document. Cost: scheduled runs now go through a Puppeteer page with request interception, so a site's lab trend may step slightly at the deploy (simulated throttling reads from a trace, so the effect should be small). A site whose own host is private needs the allow list.

## Not covered / caveats

- **DNS rebinding.** The name is resolved in Node, then Chrome resolves it again. A hostile DNS server can answer public the first time and private the second (the time-of-check gap). A real fix needs Chrome to connect to the checked IP (a proxy that pins the IP), or network rules. Best defence in production: also drop the worker container's access to internal services (a separate Docker network with no route to postgres, redis, clickhouse, or the metadata IP).
- Cached lookups are per run, so a name that changes mid-run isn't rechecked.
- Cross-origin iframe and worker interception is best effort (attached on start via auto-attach). Pages that Chrome opens in other processes are covered only if auto-attach succeeds.
- Only HTTP(S)/WS(S) requests are checked by host; `data:`/`blob:` carry no address.
- The worker still talks to Redis and ClickHouse itself; this only limits what Chrome loads.

## Suggested docs wording

> **Private addresses.** The lab refuses to load private or internal addresses: localhost, `10.x`, `172.16–31.x`, `192.168.x`, `169.254.x` (cloud metadata), IPv6 local ranges, and any host name that resolves to one. This applies to staging checks, experiments, user flows and scheduled tests, including every redirect and every file a page asks for. If your staging server really is on a private network, add its host name to `LAB_ALLOW_PRIVATE_HOSTS` in `.env` (comma separated) and restart the worker (`docker compose up -d lab-worker app scheduler`). A blocked page shows "Blocked: private address".
