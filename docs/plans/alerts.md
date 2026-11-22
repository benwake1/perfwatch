# Alerts: per-site webhook, and budget/target alerts

## What was built

### 1. Per-site Slack/Teams/Discord webhook
- Two columns on `sites` (migration `2026_11_29_000004_add_site_webhook_and_alert_states`): `alert_webhook` (encrypted cast, hidden from serialisation) and `alert_webhook_mode` (`also` | `instead`, default `also`).
- `AlertWebhook::urlsFor(?Site)` decides where an alert goes:
  - no site webhook: the install-wide one (as before);
  - `also`: the site's and the install-wide one (deduplicated if identical);
  - `instead`: the site's only.
- `AlertWebhook::notify(?Site, $title, $text)` posts to each and returns what happened. The SSRF/private-address pinning in `send()` applies to site URLs too.
- Used by: `Uptime::tell` (so outages, recovery, certificate warnings and the new budget/target alerts) and `perf:regressions` (RUM and lab slowdowns). `HealthAlert` (PerfWatch's own health) stays install-wide. `perf:regressions` no longer returns early when only some sites have their own webhook.
- Site settings has a "Slack or Teams for this site" section: address, mode, Save (posts a hello first and validates `https` like the global one), Send a test message, Remove. `SiteController::updateWebhook` / `testWebhook`, routes `site.webhook` and `site.webhook.test` (admin only, throttled). The URL is never sent back to the page, only the kind and a masked tail. Saving with a blank address changes the mode only.

### 2. Budget and target alerts
- New table `alert_states` (same migration): one row per currently-missed lab budget or field target that has been alerted about (`site_id, kind, key, title, missed_at`). Notices were not reused because dismissing a notice shouldn't silence the recovery message, and targets have no notices.
- `MissAlerts::run()` (called from the hourly `perf:notices`, no new schedule entry): rows new in `missed` alert once; rows that are neither missed nor "unknown" are deleted and send a recovery. Everything new (or recovered) for a site in one run is **one** message.
  - Lab budgets: the `LabBudgets::find()` result already computed for notices (no extra query).
  - Field targets: `MissAlerts::targets()` runs `Metrics::targetStatus` (7 days, one query per site that has targets). Missed needs at least 30 page views (same bar as "needs attention"); fewer views leaves the state alone.
- Delivery: `Uptime::tell` — email to users with alerts on who can see the site (honouring `alert_sites`), plus the site/global webhooks. No new preference was needed.

## Behaviour to know
- Right after deploy, budgets/targets already missed alert once (one message per site per kind).
- A budget counts as "met again" when it's absent from the latest results: passed, no lab test in the last 2 days, or the budget was removed. Recovery text says "met again, or no longer tested or set".
- Alerts are recorded even if mail/webhook delivery fails (no retry), like the other alerts.

## Suggested README / Help wording
> **Slack or Teams per site.** Site settings can have its own webhook, used as well as, or instead of, the one in Settings. It gets every alert for that site: slowdowns, outages, certificate warnings and missed budgets or targets.
>
> **Budget and target alerts.** When a lab budget or a field target goes from met to missed, people with alerts on for the site get one email, and the site's webhook(s) get one message. You get another when it's met again. Checked hourly with the notices.

## Tests
`src/tests/Feature/MissAlertsTest.php` (10 tests): routing both modes, global-only/own-only, regression alerts via the site webhook, saving/validation/masking/test/remove, private-address refusal, budget miss dedupe + recovery + re-alert, grouping and `alert_sites`, target miss dedupe + recovery + too-little-data, removed target clears state.
