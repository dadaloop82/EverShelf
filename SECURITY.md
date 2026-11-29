# Security Policy

## Supported Versions

Only the latest released version of EverShelf receives security fixes.

| Version | Supported |
|---------|-----------|
| Latest (1.7.x) | ✅ |
| Older releases | ❌ |

## Reporting a Vulnerability

**Please do NOT open a public GitHub issue for security vulnerabilities.**

Report security issues privately via email:

**📧 evershelfproject@gmail.com**

Include:
- A description of the vulnerability
- Steps to reproduce
- Potential impact
- Your GitHub username (optional — for credit)

I aim to acknowledge reports within **48 hours** and release a fix within **7 days** for critical issues.

## Scope

EverShelf is a **self-hosted** application. The security model assumes:

- It runs on a trusted private network (home LAN)
- Access from the internet requires the user to set up their own authentication layer (e.g. reverse proxy with Authelia, Nginx `auth_basic`)

Out-of-scope issues:
- Vulnerabilities that require physical access to the server
- Issues only affecting users who have not followed the security recommendations in the README
- Denial-of-service attacks on the demo server

## Security Features

- API keys stored server-side in `.env`, never sent to the browser
- `get_settings` returns only boolean flags (`gemini_key_set`), never raw key values
- Optional `API_TOKEN` (legacy alias `SETTINGS_TOKEN`) protects every data read and
  write (`hash_equals` to prevent timing attacks). `DEMO_MODE=true` blocks all write
  operations at the router level. **Leaving it empty is no longer authentication, it is
  the absence of authentication** — so EverShelf *mints* a token for you the first time
  it answers a request with none configured (`evershelfEnsureApiToken()`): it is written
  to `.env` (or to the `app_settings.env_overrides` fallback when that file is read-only),
  enforced from that same request on, and the one-time pairing code that lets a phone in
  is printed in the log right after it. `ALLOW_OPEN_LAN=true` keeps the old open-LAN
  behaviour on purpose (a fully trusted network, or a reverse proxy that authenticates
  for you). The `data/api_token_autogen.json` marker makes sure this never mints a
  *second* token: a rotating token would lock every device out, so once it exists the
  operator's `.env` is the only source of truth.
- **DNS rebinding is refused by name.** `ALLOWED_HOSTS` (comma list, `*.example.lan`
  allowed) rejects any request whose `Host` is not one of the names this installation
  answers to. Empty = off, because the set of names a household uses is not knowable from
  the code (a bare IP, `.local`, a proxy's domain, a tunnel). A browser cannot protect you
  here: a page on `evil.example` can point its own DNS at your LAN address, and CORS /
  `Sec-Fetch-Site` are then satisfied because the request really *is* on `evil.example`.
- **Token bootstrap requires pairing.** `app_bootstrap` never returns `API_TOKEN` to
  an anonymous request: the UI shows a dialog and the user types the one-time code.
  The code is shown on an already-paired device under **Settings → System → Security**
  (and Info), and is also printed in the server log
  (`grep -i "pairing code" logs/evershelf_*.log` or
  `docker logs evershelf 2>&1 | grep -i "pairing code"`, 30 min TTL, brute-force
  limited). The authenticated `pairing_code` action never returns the code to
  anonymous clients. If the `grep` returns nothing, the web user cannot write the
  log file — a log created by a root `cron` run is root-owned and silently rejects
  Apache's writes; run `scripts/fix-permissions.sh`. `API_BOOTSTRAP_OPEN=true`
  restores the old "trust any same-origin-looking request" behaviour and should
  only be used on a fully trusted LAN — the headers it relies on are client-controlled.
- The calendar feed's credential is **read-only and lives in the URL, by design.**
  A calendar client can only GET a URL — it cannot send `X-API-Token`, and it will
  keep calling that URL for years — so `calendar_ics` is a public action guarded by
  its own `ICS_TOKEN` (`?token=…`, `hash_equals`, never logged) instead of the API
  token. A leaked subscription can therefore read the expiry list but cannot add,
  edit or delete anything, and *Rotate link* in Settings revokes it immediately.
  Rotation is also what makes the trade-off acceptable: the URL is a bearer
  credential, so it must be treated like a password (HTTPS, no screenshots, no
  third-party QR services — the pairing code is short-lived, this one is not).
  Rejected requests log only `ics_feed_unauthorized`, never the token itself.
- **No authorisation decision is made from client-controlled headers.** Actions that
  run `docker` or rewrite `.env` (`mealie_install`, `mealie_configure`, …) and the
  scale gateway endpoints require the API token; the previous `Sec-Fetch-Site` /
  `Origin` bypass was removed.
- **Every POST is checked, and the check no longer accepts a header a form can
  set.** The CSRF guard ran against a hand-written list of 25 actions out of 134
  and treated `Content-Type: application/json` as proof of good faith, so a
  cross-site `<form enctype="text/plain">` — which sends that content type with
  an attacker-chosen body — could reach any action that was not on the list
  (`chat_save`, `tts_proxy`, `generate_recipe_stream`, the `health_*` writes, …).
  Now `X-EverShelf-Request: 1` is required on every POST and the content type
  fallback is limited to the five actions listed in
  `evershelfCsrfExemptPostActions()`, which belong to native clients with no
  browser session to forge (kiosk APK, Health Bridge, Home Assistant). The
  webapp, the MCP server and the kiosk send the header; anyone calling the API
  from a script has to add it.
- Baseline security headers are sent for every response
  (`X-Content-Type-Options`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy:
  same-origin`, `Permissions-Policy`, `Cross-Origin-Opener-Policy`, and HSTS over TLS).
  A full Content-Security-Policy still needs the inline event handlers to be
  converted to delegated listeners.
- **The two public endpoints that cannot present a token authenticate themselves.**
  Telegram calls the webhook without our headers, so the webhook checks the value Telegram
  echoes back: `setWebhook(..., secret_token: …)` → `X-Telegram-Bot-Api-Secret-Token`,
  compared with `hash_equals` against `TELEGRAM_WEBHOOK_SECRET`. With no secret the only
  gate is `TELEGRAM_ALLOWED_CHAT_IDS` — and with an **empty** allowlist the webhook refuses
  to answer at all (it used to accept any chat id, i.e. anyone who could reach the URL
  could have the bot send the shopping or the expiry list to them). The Google Drive
  callback is public too and it overwrites `GDRIVE_REFRESH_TOKEN`, so it requires the
  OAuth `state` this server issued: 32 random bytes, only their SHA-256 on disk
  (`data/gdrive_oauth_state.json`, 0600), ten minutes, single use, one outstanding flow at
  a time (`api/lib/gdrive_state.php`). A code that arrives without it is refused before
  Google is ever contacted — otherwise a third party's authorization code would point the
  nightly backup at *their* Drive.
- **A token is never sent to a third party.** The Health Bridge pairing QR is drawn by this
  server (`action health_bridge_qr` → `api/lib/qr.php`, authenticated) instead of by a
  public QR service, and the TTS/Home-Assistant proxy attaches `HA_TOKEN` / `TTS_TOKEN`
  only when the target is the **same origin** as `HA_URL` / `TTS_URL`
  (`evershelfSameOrigin()`): a prefix comparison also accepted `http://ha.local.evil.example`,
  which would have handed the household's bearer token to any host whose name merely starts
  the same way.
- `test_*.php` scripts are CLI-only (`PHP_SAPI !== 'cli'` → 404) and are excluded from the
  Docker image (`.dockerignore`): they answer from the command line, and one of them printed
  part of `GEMINI_API_KEY` to whoever fetched it.
- Rate limiting honours `X-Forwarded-For` only from hosts listed in `TRUSTED_PROXIES`,
  so behind a reverse proxy each client keeps its own bucket and cannot spoof one.
  Public actions that create GitHub issues (`report_bug`) have a dedicated,
  much tighter bucket.
- Error and bug reports are **redacted and capped before they leave the instance**.
  `api/lib/security.php` strips credentials (`api_token=…`, `Authorization: …`,
  `"password": "…"`, `ghp_…`, `AIza…`, `sk-…`, `user:pass@` in URLs) from the
  message, stack trace, URL, user-agent and every nested context value, and caps
  the context at 4 KB (strings ≤ 1 KB, 50 keys per level, 5 levels deep) — the
  documented auth accepts `?api_token=` in the URL, which is exactly the
  `location.href` the PWA attaches to every error. `data/error_reports.log` gets
  the same redacted text, and so does the public `client_log` sink
  (`data/client_debug.log`, 1 KB per line, 100 lines per request).
- Publishing to GitHub is a **separate, explicit opt-in**: `REPORT_ENABLED=true` on
  top of `GH_ISSUE_TOKEN`, because the issues are public. With publishing off the
  local log is still written, so diagnostics are never lost.
- Parameterized SQL queries (PDO prepared statements) throughout
- Input validation and length limits on all user-supplied fields
- `.env` and `data/` directories denied via web server config (see README)
- `tts_proxy` is restricted to an allowlist of hosts (`HA_URL`, `TTS_URL`,
  `TTS_ALLOWED_HOSTS` + the server's own LAN) and always requires authentication
  or a same-origin browser session — it can never be used as an open relay.
  TLS verification is on by default; `TTS_INSECURE_SSL=true` opts in to
  self-signed LAN certificates.
- `.env` writes (`save_settings`, Google Drive OAuth callback, Mealie setup) go
  through a single writer that validates key names, strips CR/LF/NUL so a crafted
  value cannot inject new keys or comment out existing lines, and preserves
  comments/order.
- Cache files are written with `LOCK_EX` so a web request and the cron cannot
  interleave and leave truncated JSON behind.
- **The dependency surface is small on purpose, and what exists is pinned.** The webapp has no
  Composer tree and no npm runtime dependencies (the browser code is plain JS, the vendor bundles
  are committed), so the only npm tree in the repository is `mcp-server/`. Its `overrides` pin the
  patched floors of the transitive set it cannot choose itself — `hono`, `@hono/node-server`, `qs`,
  `ip-address`, `body-parser`, `fast-uri` — and `npm audit` inside it answers **0
  vulnerabilities**. Dependabot watches `mcp-server` (npm, weekly), the Docker base image and both
  Gradle projects; Trivy scans the built image on every push that touches it. v2.2.28 exists because
  that watch worked: 11 open alerts (1 high + 9 moderate + 1 low) were patched in one release.

## Repository & release secrets

Real signing material must **never** be committed. If a keystore or password was
ever committed, treat it as compromised and rotate it:

```bash
# 1. Create a fresh keystore (do this locally, keep the file OFF git)
keytool -genkeypair -v -keystore evershelf.jks -alias evershelf \
        -keyalg RSA -keysize 2048 -validity 10000
# 2. Point the build at it via evershelf-kiosk/keystore.properties (gitignored)
#    storeFile=evershelf.jks
#    storePassword=<new password>
#    keyAlias=evershelf
#    keyPassword=<new password>
```

CI builds the APKs from GitHub Secrets (repository → Settings → Secrets):

| Secret | Used by | Notes |
|--------|---------|-------|
| `KIOSK_KEYSTORE_BASE64` | `build-kiosk.yml` | `base64 -w0 evershelf.jks` |
| `KIOSK_STORE_PASSWORD` / `KIOSK_KEY_ALIAS` / `KIOSK_KEY_PASSWORD` | `build-kiosk.yml` | |
| `HEALTH_KEYSTORE_BASE64` | `build-health-bridge.yml` | |
| `HEALTH_STORE_PASSWORD` / `HEALTH_KEY_ALIAS` / `HEALTH_KEY_PASSWORD` | `build-health-bridge.yml` | |

`build-kiosk.yml` **refuses to publish** if the `KIOSK_KEYSTORE_*` secrets are
missing (a debug-signed APK would break OTA: Android rejects a different
signature and forces uninstall). Health Bridge still warns and falls back to
debug when its secrets are absent. If a key was already distributed and you
rotate it, notify users to reinstall once.
