# Plan: OAuth sign-in for the MCP server

Status: parked by Ben on 22 Nov 2026, not started. Builds on the MCP server shipped in `e535bec`, `79fbeaf` and `bdf24c1`.

## Why

Today an assistant connects to `/mcp` with a personal token (`pw_…`) copied from the Account page. That works for Claude (with "No sign-in" and a header), Claude Code, Cursor and VS Code, but:

- **Some clients only do OAuth.** ChatGPT's connectors expect OAuth (CIMD, DCR or a pre-registered client), and the Claude app's dialog defaults to OAuth.
- **PerfWatch may become a public project.** Other people will connect their own assistants to their own installs. "Paste the URL, click Sign in, approve" is the setup they expect. Copying tokens and choosing the right options in a dialog is where people get stuck: it took us three fixes.
- **Safer credentials.** OAuth gives each assistant short-lived access that refreshes itself and can be disconnected on its own, with a consent screen that shows what it's asking for.

Personal tokens stay: they're the simplest option for CI, scripts and clients without OAuth.

## What the clients and the spec need

From the [MCP authorization spec (2026-07-28)](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization), [Claude's connector auth docs](https://claude.com/docs/connectors/building/authentication) and [OpenAI's auth docs](https://developers.openai.com/apps-sdk/build/auth):

| Requirement | Who asks | Covered by |
|---|---|---|
| Protected resource metadata (RFC 9728), `resource` equal to the URL the user enters (`https://host/mcp`) | Spec (MUST), Claude | `laravel/mcp` `Mcp::oauthRoutes()` (nested `/.well-known/oauth-protected-resource/mcp`) |
| 401 with `WWW-Authenticate: Bearer resource_metadata="…"` when no credentials are sent | Claude (otherwise "Couldn't reach the MCP server"), spec | Us: replaces the bare 401 from `bdf24c1` |
| Authorisation server metadata (RFC 8414) with `code_challenge_methods_supported: ["S256"]` | Spec (MUST) | `laravel/mcp` |
| OAuth 2.1 authorisation code + PKCE S256 | Spec (MUST) | Passport (league/oauth2-server 9) |
| Client registration: CIMD preferred, DCR as a deprecated fallback | Spec 2026-07-28, Claude, ChatGPT | DCR: `laravel/mcp` (`POST /oauth/register`). CIMD: phase 2 |
| Redirect URIs: `https://claude.ai/api/mcp/auth_callback`; Claude Code on a loopback port that changes every session; ChatGPT's callback | Claude, OpenAI | DCR registers each client's exact URIs, so exact matching works |
| Refresh tokens rotated for public clients; `invalid_grant` when a refresh token is dead | Spec (MUST), Claude | Passport's default, to confirm in tests |
| Token endpoint accepts form-urlencoded; register accepts JSON; replies within 10 s | Claude | Passport and `laravel/mcp` |
| Consent screen shows the redirect URI's hostname, with an extra warning when every redirect is loopback | Spec (MUST) | Us |
| `iss` in authorisation responses (RFC 9207) | Spec (SHOULD, expected to become MUST) | Us: Passport doesn't add it |
| Tokens only for this server (audience) | Spec (MUST) | PerfWatch is the only resource its own authorisation server issues tokens for. We also reject a `resource` that isn't our `/mcp` URL |
| HTTPS everywhere; redirect URIs are https or loopback http | Spec (MUST) | Us: `laravel/mcp`'s DCR accepts any http(s) URL by default |

Known client quirk: Claude Code has ignored a configured `Authorization` header when the server advertises OAuth ([anthropics/claude-code#59467](https://github.com/anthropics/claude-code/issues/59467), [#82534](https://github.com/anthropics/claude-code/issues/82534)). With OAuth on, Claude Code users sign in through the browser instead, which is simpler anyway. Header tokens keep working for the Claude app ("No sign-in"), Cursor, VS Code and CI.

## Findings that shape the design

1. **`laravel/mcp` (1.2.1) has OAuth built in, on top of Passport.** `Mcp::oauthRoutes()` adds both discovery documents and `POST /oauth/register` (DCR: public clients, `token_endpoint_auth_method: none`). It has one scope, `mcp:use`. It doesn't serve CIMD (its CIMD code is client-side only).
2. **Passport 13.12.0 (12 Nov 2026)** requires PHP ^8.2, Laravel ^12|^13 and league/oauth2-server ^9.2, so it fits our stack. Passport's default access-token lifetime is long and must be shortened.
3. **Passport and Sanctum can't share the User model.** Both `HasApiTokens` traits define `tokens()`, `tokenCan()`, `createToken()`, `currentAccessToken()` and `withAccessToken()` with different types (Passport's `tokens()` is `HasMany` of OAuth tokens; Sanctum's is `MorphMany`). Passport 13 also requires `User implements OAuthenticatable`.
4. **Redirect matching:** league ignores the port for `127.0.0.1` and `[::1]` but not for `localhost`. That's fine with DCR, because the exact URI is registered. CIMD (Claude Code's document declares `http://localhost/callback` without a port) needs our own port-agnostic match for `localhost`.
5. **Passport's consent step can render our own Inertia page** (`Passport::authorizationView(fn ($params) => …)`). It reuses the session login, and it skips consent when the user has already approved the same client and scopes. Password and SSO sign-in both end in `redirect()->intended()`, so sign-in mid-flow returns to the consent screen.
6. **Keys:** Passport signs tokens with an RSA key pair. `.env` is passed with `env_file` and the app's storage isn't a volume, so the keys go in `.env` (`PASSPORT_PRIVATE_KEY` / `PASSPORT_PUBLIC_KEY`), created on the host. Losing them only signs everyone out.

## Design

### Credentials and guards

- `User` uses Passport's `HasApiTokens` and implements `OAuthenticatable`. Sanctum's trait comes off.
- Personal tokens move to a small guard of our own (`Auth::viaRequest('mcp-token', …)`) over the **existing** `personal_access_tokens` table, with the same format (`pw_` + 40 random characters + CRC32 checksum, stored as SHA-256). Existing tokens keep working. A small `App\Models\AccessToken` replaces Sanctum's model, and `laravel/sanctum` is removed, so a public project has one fewer auth package. The `pw_` prefix stays, so GitHub secret scanning can be set up later.
- `/mcp` uses `auth:mcp-token,api`: a `pw_` token goes to our guard, anything else to Passport's `api` guard.
- **One permission check** (`App\Mcp\Access`): read = a token with `mcp:read`, or an OAuth token with `mcp:use`; run = `canRunLab()` and either a token with `mcp:run` or an OAuth connection with "run lab tests" on. `ActionTool::canRun` and the throttle key use it.

### Scopes and "run lab tests"

- Advertise only `mcp:use` (the `laravel/mcp` default). Clients request what `scopes_supported` lists, and there's no reliable way to let a user narrow scopes on the consent screen.
- "Run lab tests" is a per-connection setting: a new table `mcp_connections` (user_id, client_id, can_run, last_used_at, timestamps). The consent screen sets it (a checkbox, off by default, shown only to users who can run lab tests), and the Account page can change it later without reconnecting.

### Endpoints

- `Mcp::oauthRoutes('oauth', registration: false)` plus our own `POST /oauth/register`, which extends `laravel/mcp`'s controller with:
  - redirect URIs must be `https://…`, or `http://` on `localhost`, `127.0.0.1` or `[::1]`;
  - `throttle` of 10 an hour per IP;
  - a ceiling of 1,000 registered clients (503 with a clear error beyond that);
  - unused clients (no tokens within 24 hours of registering) pruned daily.
- Passport routes under `/oauth` (`authorize`, `token`, approve, deny). The password grant stays off, and so does the client-credentials grant.
- Middleware on `/oauth/authorize` and `/oauth/token`: reject a `resource` that isn't our canonical `/mcp` URL (RFC 8707 `invalid_target`), and add `iss` to every redirect back to the client (approve, deny, errors, auto-approve).
- The 401 from `/mcp` (in `McpAccess`):
  - no credentials: `Bearer resource_metadata="https://host/.well-known/oauth-protected-resource/mcp", scope="mcp:use"`;
  - a `pw_` token that doesn't work: a plain 401 with no challenge, so a header client isn't sent into OAuth.
- Lifetimes: access tokens 1 hour, refresh tokens 30 days (rotated on every use), `passport:purge` daily.
- When the Passport keys are missing, OAuth stays off: no discovery routes and no challenge, and personal tokens still work. Self-hosted installs that update without adding keys keep working.

### Screens

- **Consent page** (`frontend/src/pages/OAuthConsent.tsx`, in the app's style, outside the sidebar layout):
  - the app's name, shown as what it calls itself ("Claude (claude.ai)");
  - the redirect hostname, prominent;
  - a warning when every redirect is loopback ("an app on your computer");
  - what it can see: every site you can, as you;
  - the "Also let it run lab tests" checkbox;
  - Approve and Deny buttons.
- **Account page:**
  - "Connected apps": name, redirect host, connected date, last used, a "Run lab tests" toggle and a Disconnect button. Disconnect revokes the access and refresh tokens and deletes the connection.
  - "Personal tokens": the current section, renamed. Its connect instructions lead with sign-in: "Claude app: add the URL and sign in. Claude Code: `claude mcp add --transport http perfwatch URL`, then `/mcp` to sign in. Other tools without OAuth: use a token."
- **Help:** update the MCP article. Add glossary entries for "Connected app" and "Personal token".
- **Deleting a user** also revokes their OAuth tokens and connections (it already deletes personal tokens).

### Self-hosting

- `install.sh` and `deploy/setup-server.sh` generate the key pair with `openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:4096` and write both PEMs to `.env`, quoted.
- Existing installs: a new host-side script, `deploy/oauth-keys.sh`, adds the keys to `.env` if they're missing and restarts the app. `deploy/update.sh` prints a one-line hint when they're missing. It never edits `.env` itself.
- DEPLOY.md:
  - what the keys are;
  - that they live in `.env` (not in backups: losing them only signs assistants out);
  - that `APP_URL` must be the public https address;
  - that proxies or WAFs (Cloudflare "Block AI bots", Bot Fight Mode) must let `/mcp`, `/.well-known/oauth-*` and `/oauth/*` through.

## Build order

1. **Credentials swap** (no behaviour change): our token guard and model, Passport's trait on `User`, the `Access` helper, Sanctum removed. Existing tests pass unchanged, and a `pw_` token still works over HTTP.
2. **Passport and discovery:** install `laravel/passport:^13.12`, migrations, keys from env, lifetimes, `oauthRoutes`, our register controller, the 401 challenge, the OAuth-off switch when there are no keys.
3. **Consent and connections:** the consent page, the `mcp_connections` table and its checkbox, the `resource` check and `iss`.
4. **Account page, Help, docs and scripts:** connected apps, connect instructions, DEPLOY.md and README, `install.sh`, `setup-server.sh`, `oauth-keys.sh`, scheduler pruning.
5. **Tests** (`OAuthTest.php`):
   - metadata documents;
   - DCR validation, limits and pruning;
   - the full code + PKCE flow over HTTP into an `/mcp` tool call;
   - refresh rotation (an old refresh token gets `invalid_grant`);
   - deny, disconnect and user deletion;
   - `can_run` on and off;
   - `resource` mismatch and `iss` present;
   - a guest sent to login and back;
   - personal tokens unaffected;
   - no challenge for a bad `pw_` token;
   - OAuth off without keys.
6. **Real clients, locally then live:**
   - MCP Inspector against localhost;
   - after deploy, the Claude app with "Sign in now" (DCR);
   - Claude Code (`claude mcp add` then `/mcp`; it needs `claude auth login` first);
   - the existing header connector (must keep working);
   - ChatGPT developer mode if Ben's plan has it;
   - Cursor.
7. **Deploy:** generate the server's keys with `deploy/oauth-keys.sh`, after asking, since it edits `/opt/perfwatch/.env`. Then deploy and verify.

Estimate: about a day for steps 1–5, plus half a day to test real clients and deploy.

## Phase 2: Client ID Metadata Documents

The 2026-07-28 spec makes CIMD the preferred registration method and deprecates DCR. Claude uses CIMD when the metadata lists `client_id_metadata_document_supported: true` and `none` in `token_endpoint_auth_methods_supported`, and so does ChatGPT. With CIMD, no client rows pile up.

It needs a spike first. Passport keys clients by UUID, and its token tables reference that id, while a CIMD `client_id` is an https URL. The likely shape:
- A league `ClientRepository` that recognises a URL `client_id`.
- It fetches the document with SSRF protection: https only, no private or loopback IPs, 5 s timeout, 5 KB limit, no redirects.
- It caches the document for 24 hours and checks that `client_id` matches the URL exactly.
- It upserts a Passport client row with a `metadata_url` column, and hands league the row's UUID.
- Redirect URIs are matched against the document, with the port ignored for `localhost` as well.

DCR stays as the fallback.

## Not doing

- OpenID Connect (`openid` scope, ID tokens): MCP doesn't need them.
- The device flow, client-credentials grant and password grant.
- Per-site permissions: every user sees every site today, and OAuth doesn't change that.
- Expiry for personal tokens: a separate small change if wanted.

## Open questions for Ben

1. Remove `laravel/sanctum` (recommended), or keep it for its token model only?
2. Is CIMD in the first build, or phase 2 as above?
3. Should "run lab tests" over OAuth be off by default on the consent screen (recommended), or follow the user's role?
