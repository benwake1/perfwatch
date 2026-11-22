# Follow-ups after the November 2026 features

Status: approved by Ben on 22 Nov 2026 ("ship, and then deep dive and implement"), built (not shipped yet). Shipped first: e7479ec.

## 1. Alert sites follow site access
**Gap:** Account → Alerts accepts any site id. Alerts already check `canSee`, so nothing leaks, but the form shouldn't accept sites the person can't see.
**Change:** `updateAlerts` rejects ids outside `User::siteIds()` with a 422 (same message as an unknown site).
**Test:** a limited viewer can pick their site, not another.

## 2. Readable navigation types, picked pages on Lab
- Navigation values get names everywhere they're shown (filter bar, filter chips, "By navigation" tables): "Normal page load", "Reload", "Back/forward", "Back/forward cache", "Prerendered", "Restored tab", "Single-page navigation". The URL keeps the raw value. Frontend only (`valueName` in `lib/fmt.ts`).
- Lab tests marks pages that were picked from traffic: "Picked from traffic: Product page, 4,210 views last week". The Lab controller passes `labPicks` keyed by URL.

## 3. Certificate expiry warnings
**Why:** an expired certificate takes a site down for every visitor, and it's always avoidable.
**Design**
- Part of uptime checks: for an https site with uptime on, `perf:uptime` reads the certificate at most every 6 hours (TLS connection with SNI, peer certificate captured, verification off so an already broken certificate can still be read). Stored on the site: `cert_expires_at`, `cert_issuer`, `cert_checked_at`, `cert_alerted` (the last warning sent: 14, 3 or 0 days).
- Warns at 14 days, 3 days and on expiry, once each, through the same alert path as down/up (email to people with alerts who can see the site, and the webhook). A renewed certificate (more than 14 days left) resets it.
- Uptime page: a "Certificate" card with the expiry date, days left and issuer; amber within 14 days, red within 3.
**Tests:** warns once at 14 and again at 3 days; no repeat; resets after renewal; not checked for http or within 6 hours.

## 4. Uptime for assistants and in the client report
- MCP tool `uptime` (read-only): current state, availability for 24h/7d/30d, median response, certificate expiry and the last 10 outages, with the dashboard link. Respects site access through `PerfWatchTool::site()`.
- Client report: when the site had uptime checks that month, an "Availability" line in the summary (e.g. 99.95%, 2 outages, 14 minutes down in all).
**Tests:** MCP tool answers with the numbers and refuses a hidden site; the report shows availability only when there were checks.

## 5. Scheduled client reports
**Why:** the PDF report is made by hand each month. Clients now have logins; the report should just arrive.
**Design**
- Per site (admins, Site settings → Sharing): "Email the monthly report to" a list of up to 10 addresses. Empty means off.
- `perf:send-reports` runs every 5 minutes. On the 1st of the month, after 07:00 UTC, for each site with recipients whose `report_sent_month` isn't last month yet: queue the PDF with the lab worker (the same queue as the button) and remember it in Redis. Once the PDF is ready, email it as an attachment with a short summary and mark `report_sent_month`. If the PDF fails, try again on the next run, up to 3 times, then keep the reason in Redis for 30 days, show it in Site settings under Monthly report by email, and stop for that month. A failed email counts as a failed try. The first email after setting recipients is the following month's (setting them marks last month as sent).
- Needs email set up; without it nothing is queued, Site settings says so and System status already flags email.
- "Send it now" button in settings, to check it works (sends last month's report to the list).
**Tests:** queues once on the 1st, not before 07:00, not twice; emails the attachment when ready; retries then gives up; validation of the address list.

## 6. Webhooks only to public addresses
**Gap (from the hardening review):** an admin can point the chat webhook at an internal https address and read 200 characters of the answer from the error.
**Change:** before posting, resolve the webhook's host; refuse if any address is private, loopback, link-local or reserved, and pin the connection to the checked address (so DNS can't change between check and post). `WEBHOOK_ALLOW_PRIVATE=true` in `.env` allows internal chat servers.
**Tests:** a private or loopback address is refused when saving and when sending; the setting allows it.

## Order and checks
1 → 6, tests for each, then README/Help, full suite and type check, check in the local app, then ask before shipping.
