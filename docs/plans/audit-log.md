# Audit log

Admins can see who changed what, at **Audit log** in the sidebar (`/audit`).

## What was built
- Table `audit_logs` (migration `2026_11_29_000007_create_audit_logs`): user_id, action, subject_type/id/label, site_id, `changes` json, ip, user_agent (255), created_at. No foreign keys, so entries outlive deleted users and sites. Indexed on time, user, site, action and subject.
- `App\Support\Audit::record($action, $subject = null, array $changes = [], ?string $label = null)` captures the signed-in user, the IP (`ClientIp::of`) and the user agent. It never throws: a failure is reported and the change still goes through.
- Helpers: `Audit::dirty($model)` (call after `fill`, before `save`; gives `field => {from, to}`), `Audit::diff($before, $after)`, `Audit::change($from, $to)`.
- **Secrets**: `Audit::redact` runs on every entry. Any field named like password, secret, token, key, auth, webhook, `url` or logo is stored as `"changed"`. Covered by `AuditLogTest`.
- Recorded from the controllers: sites (created, updated with changed fields only, deleted; this includes lab pages), templates, targets, budgets, staging, flows, share links, report schedule and brand, users (created, role, site access, deleted), API tokens, each Settings section (CrUX, backup, mail, webhook, lab), backup run, status flush and clear locks, deploy markers deleted, releases reviewed and reopened.
- Page: `AuditController` + `frontend/src/pages/Audit.tsx`. 50 per page, filters for person, site and action (a whole group such as `site`, or one action). Changes show as old → new.
- Retention: `perf:prune-audit`, scheduled daily at 03:11. Days come from `AUDIT_RETENTION_DAYS` (default 365, `config('perf.audit_retention_days')`).

## Sign-in events (not done: another session owns AuthController/SsoController)
Add these one-liners. `Audit::record` uses `auth()->id()`, so call it after `Auth::login`/`attempt`; for a failed sign-in there is no user, so put the email in `changes`.
```php
// AuthController::login, after a successful attempt (and after 2FA passes, if that is a separate step)
Audit::record('auth.login', $request->user());
// AuthController::login, when the attempt fails (don't log the password)
Audit::record('auth.login_failed', null, ['email' => $request->input('email')]);
// AuthController::logout, before the session is invalidated
Audit::record('auth.logout', $request->user());
// AuthController::setup, after the first admin is created
Audit::record('auth.setup', $user);
// SsoController::callback, after sign-in
Audit::record('auth.sso_login', $user, ['provider' => $provider]);
// 2FA (names to match whatever the sign-in session builds)
Audit::record('auth.2fa_enabled', $user);   Audit::record('auth.2fa_disabled', $user);
Audit::record('auth.2fa_failed', $user);    Audit::record('auth.2fa_recovery_used', $user);
// UserController::updatePassword (not added here to keep the diff small)
Audit::record('auth.password_changed', $request->user());
```
Add `use App\Support\Audit;`. The redactor stores `email` as is; it only hides secret-looking names.

## Merge notes
Edits to shared files are one-liners: `SiteController`, `UserController`, `SettingsController`, `ShareController`, `LabTaskController`, `ReportController`, `ReleaseController`, `StatusController`; nav entry in `PlainShell.tsx`, `AppShell.tsx`, `types.ts` (`nav.audit`) and `HandleInertiaRequests`. `routes/web.php` gets `/audit` in the `can:admin` group. `SettingsController::updateBackup` now reads `Backup::settings()` before saving, to diff. Other sessions' new admin actions (alerts, status page, custom RUM, competitor lab) should add their own `Audit::record` call the same way.

## Suggested README / Help wording
> **Audit log.** Admins see every change to sites, users, settings, share links, API tokens and releases under *Audit log*: who, when, from which IP, and what changed (old → new). Passwords, keys, tokens and webhook addresses are never stored, only "changed". Entries are kept for 365 days; set `AUDIT_RETENTION_DAYS` in `.env` to change that.

## Tests
`src/tests/Feature/AuditLogTest.php`: site update records only changed fields; users, tokens, shares, targets and releases; settings sections with secret redaction (backup, mail, webhook, staging); redaction at any depth; admin-only page and filters; pruning and configurable retention. Full suite: 184 tests pass; `tsc --noEmit` clean.
