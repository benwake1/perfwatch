# Sign-in hardening

Three things: forgot password, two-factor (TOTP) and assistant-token expiry. Nothing here adds a dependency.

## What was built

### Forgot password
- `GET/POST /forgot-password`, `GET /reset-password/{token}`, `POST /reset-password` (guest routes; 5 requests/min to ask for a link, 10/min to reset). Laravel's password broker, `password_reset_tokens` table, links last 60 minutes and work once.
- "Forgot password?" appears on the sign-in page only when outgoing email is set up (`Digest::mailReady()`). With no email, the forgot-password routes are 404.
- The answer to "send me a link" is always the same sentence, whether or not the address has an account. The broker work runs after the response is sent, so the timing doesn't give it away either.
- Email: `App\Mail\ResetPassword` with `perf/mail/reset.blade.php`, same plain style as the weekly digest.
- A reset **does not sign anyone in** and does not skip two-factor. It signs other browsers out (the password hash changes) and rotates the remember-me token.
- **SSO-only people can set a password this way: yes, deliberately.** It only proves they own the email address, which is the same thing SSO sign-in matches accounts on. It gives them a second way in, and it's what lets an SSO user of an install that later loses its SSO config still get in. If you'd rather not, guard `PasswordResetController::sendLink` with `$user->last_login_via !== 'sso'`.

### Two-factor (TOTP)
- `App\Support\Totp`: RFC 6238 (SHA1, 6 digits, 30 s, ±1 step), checked against the RFC test vectors. `App\Support\TwoFactor`: one person's setup, codes and the admin setting.
- Stored on `users`: `two_factor_secret` (encrypted with APP_KEY), `two_factor_recovery_codes` (10 codes, only keyed SHA-256 hashes kept; the codes are random so no slow hash is needed), `two_factor_confirmed_at`, `two_factor_last_step` (stops a code being used twice), and `last_login_via` ('password' or 'sso').
- Account page → "Two-factor sign-in": set up (secret and an `otpauth://` link, no QR code, to avoid a dependency), confirm with a code, recovery codes shown once, new recovery codes and turn off (each needs the password or a code).
- Sign-in: right password + two-factor on → the person is **not signed in**; only their id is held in the session. `/two-factor` asks for an app code or a recovery code. The pending sign-in lasts 10 minutes, a route throttle of 10/min applies, and 5 wrong codes per person in 15 minutes ends the attempt. A used app code or recovery code can't be used again. Then the existing `finishSignIn()` runs.
- SSO sign-ins skip it: the identity provider does its own. AI assistant tokens are unaffected.
- Settings → "Sign-in security" → "Require two-factor for password sign-ins" (`require_two_factor` setting). When on, `RequireTwoFactor` middleware sends a password user without two-factor to the account page (which, with logout and the setup actions, is all they can reach). "Password user" means `last_login_via` is not 'sso'; accounts that haven't signed in since this shipped count as password users. A remember-me cookie sign-in keeps the way they last signed in.
- Users page: "2FA" tag and "Reset 2FA" for admins (not for yourself).
- Lockout recovery: use a recovery code, or an admin resets it. There's no email-based bypass, on purpose.

### Token expiry
- New assistant tokens: 30 days, 90 days (default), 1 year or never. Passed to `createToken(name, abilities, expiresAt)`; Sanctum rejects expired tokens (tested against `/mcp`).
- The Account token list shows the expiry date, and tags tokens that are expired or expire within 7 days. Existing tokens keep no expiry.

### Hooking audit logging in later
Sign-in events all pass through a few places: `AuthController::login` (password ok / failed), `TwoFactorController::verify` (code ok / failed), `AuthController::signedIn` (every sign-in, with `$via`), `PasswordResetController` (link requested, password reset), `AccountTwoFactorController` (on, off, new codes) and `UserController::resetTwoFactor`. No audit calls were added.

## Files
Migrations `2026_11_29_000001..03`; `app/Support/Totp.php`, `TwoFactor.php`; `app/Mail/ResetPassword.php`; controllers `PasswordResetController`, `TwoFactorController`, `AccountTwoFactorController`, plus edits to `AuthController`, `UserController`, `SettingsController`; `app/Http/Middleware/RequireTwoFactor.php` (added to the web group in `bootstrap/app.php`); `routes/web.php`; `app/Models/User.php`; frontend pages `ForgotPassword`, `ResetPassword`, `TwoFactorChallenge` (new), `Login`, `Account`, `Users`, `Settings`; tests in `tests/Feature/SignInTest.php`.

## Suggested wording

**README (features / security):**
> Sign in with email and password, Google or GitHub. Password sign-ins can use two-factor (an authenticator app, with recovery codes), and an admin can require it in Settings. "Forgot password" emails a reset link once outgoing email is set up. AI assistant tokens expire after 90 days unless you choose otherwise.

**Help page (Account):**
> **Two-factor sign-in.** On your account page, choose Set up two-factor, add the secret to an authenticator app, and enter the 6-digit code. Save the recovery codes: each works once if you lose your phone. If you're locked out with no codes, ask an admin to reset it on the Users page. Signing in with Google or GitHub doesn't ask for a code; those providers have their own.
> **Forgot your password?** Use the link on the sign-in page (shown when email is set up). It works for 60 minutes and once.
> **Token expiry.** Choose how long an assistant token lasts when you create it. Expired tokens stay in the list, marked, until you revoke them.

**DEPLOY (email):**
> Forgot-password needs outgoing email (Settings → Email, or MAIL_* in .env). Without it the link isn't shown. If you lock yourself out of the only admin account with two-factor on and no recovery codes, clear it in Postgres: `UPDATE users SET two_factor_secret=NULL, two_factor_recovery_codes=NULL, two_factor_confirmed_at=NULL WHERE email='you@example.com';`

## Not done / notes
- No QR code (needs a verified dependency); the secret and a link are shown.
- The reset email is sent synchronously after the response; if you move mail to a queue it just works.
- "Reset 2FA" and the recovery-code regeneration don't sign out other sessions of that account.
