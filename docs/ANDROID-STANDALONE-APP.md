# EverShelf — Standalone Android App (evaluation & proposal)

**Status:** 🧪 under evaluation — not committed, no code written yet  
**Discussion:** https://github.com/dadaloop82/EverShelf/discussions/365  
**Date:** 2026-12-16  
**Author:** EverShelf maintainers (draft for community review)

---

## 1. What is being proposed

A **fully standalone Android app** that runs EverShelf entirely on the phone/tablet:

- **No self-hosted server**, no LAN server, no PHP container.
- **Local database** inside the Android app sandbox (`filesDir`), 100 % private to the device.
- **Feature parity** with today's EverShelf: pantry, stocktake, medicines, PAO, recipes,
  SHELFY chat, shopping list, price/spend, monthly report, import/export, health/Fuel mode,
  settings, six locales, demo mode, etc.
- **Automatic updates whenever EverShelf changes**: a CI pipeline rebuilds the Android app from
  the current EverShelf source, so a change merged into EverShelf does not need a second
  implementation.
- Still usable **offline** for everything that does not call the internet; AI/Mealie/Tandoor/
  Bring!/Telegram/webhooks remain optional online features configured by the user.

This document evaluates the possible architectures, recommends one, lists the work plan, the
risks, the limits and the decisions the community should make before any code is written.

---

## 2. Executive summary (recommendation)

**Recommended approach: bundle the existing PHP 8 API + SQLite + vanilla-JS PWA verbatim
inside the APK, on a private loopback server, displayed in a hardened Android WebView.**

1. Ship the existing web/PHP source as a versioned `payload.zip` in the APK assets.
2. On first start (and after an app update) extract the code to `filesDir/runtime/<version>/`
   and point `data/` to the persistent `filesDir/data/` folder (SQLite DB, backups, logs,
   settings overrides). All existing relative paths (`api/`, `assets/`, `data/`) keep working,
   which is what makes “full EverShelf parity” automatic.
3. Run an **embedded PHP 8 CLI binary** (cross-compiled for Android, with `pdo_sqlite`, `curl`,
   `mbstring`, `gd`, `zip`, `intl`, `openssl`) as a local HTTP server bound to `127.0.0.1` on a
   port from a fixed range (47800-47899). The WebView loads `http://127.0.0.1:<port>/`.
   **No API token** (v2.7.0): the loopback is the boundary.
4. A thin Kotlin shell owns the Android-specific parts: app lifecycle, permissions, local
   notifications and WorkManager (replacing cron/Web Push), file picker/backup/share/print,
   in-app APK updater, and optional native bridges for camera/voice/barcode/Health Connect.
5. A GitHub Actions workflow triggered by EverShelf pushes/tags rebuilds the APK from the same
   commit (source + assets + PHP runtime), signs it and publishes it to GitHub Releases with a
   version manifest; the app checks the manifest and installs the new APK in place (signature
   and `versionCode` checked, user data preserved).

**Why not a native Kotlin rewrite?** It would be a second product with a second database schema
and a second AI/shopping/medicine logic. Keeping parity with every EverShelf change — the hard
requirement in this request — would be impossible without a huge team. The embedded-runtime
approach reuses 100 % of the existing PHP/JS code and tests, and the CI build produces a new
standalone app on every upstream change.

**Main trade-offs to accept (details in §8):** an embedded PHP runtime (~15–30 MB per ABI)
needs maintenance/security rebuilds; single-device DB (no multi-device sync unless added);
inbound webhooks (Telegram/Home Assistant) cannot reach a phone without a relay; Web Push is
replaced by local notifications; app distribution/update must respect Play/F-Droid rules;
uninstalling the app deletes the DB unless the user exports a backup.

**Rough effort:** 12–18 weeks for one experienced Android/PHP developer (≈ 6–9 weeks for two
people), spread over 6 phases in §7. Effort size **L**.

---

## 3. Goals and non-goals

### Goals
- One installable Android app that works with **zero server setup** and **no network** for core
  features.
- **Same data model and features** as EverShelf, updated automatically from the EverShelf repo.
- **Data stays on the device** (health/medicines/family profiles are sensitive).
- **Upgrade-safe**: installing a newer app keeps the local DB; schema migrations run as in the
  server app, with a backup before migration.
- **Same six locales**, same UI/UX, same accessibility and kiosk/tablet ergonomics already built
  into the web app.
- Clear, honest limits documented in the app (single device, optional online integrations).

### Non-goals (for the first version)
- Multi-device synchronisation / household server between phones (could be a later optional
  peer sync, but it is a separate product decision).
- Replacing Mealie/Tandoor/Bring! — they remain optional external services.
- A separate iOS app (out of scope for this evaluation).
- Running a server reachable from other devices (the mobile app is not a LAN server; the
  self-hosted server remains the multi-device option).
- Rewriting the UI in Jetpack Compose (the existing PWA is the UI).

---

## 4. Current EverShelf anatomy (what must run on the phone)

| Layer | Today | Standalone impact |
|---|---|---|
| API | `api/index.php` single router (~25k lines, ~520 handlers), `api/lib/*.php` | Bundled verbatim; only path/env handling and a few Android-only features need adapters |
| Database | SQLite `data/evershelf.db` + migrations in `api/database.php` | Same file in the app sandbox; migrations unchanged; backup before version upgrades |
| Frontend | `index.html`, `assets/js/app.js`, focused modules (`audit.js`, `screensaver.js`, recipes, med, kiosk shell), vanilla JS PWA | Same assets in the WebView; service worker is unnecessary inside WebView but harmless |
| Data/vocab | `api/vocab/*.json`, `api/prompts/*.json`, `data/*.json`, `translations/*.json` | Same files in the payload; nothing to port |
| Cron | `api/cron_smart_shopping.php` every 5 min in Docker (`docker/evershelf-cron`) | Replaced by WorkManager/periodic jobs calling the PHP CLI script; plus catch-up on app open |
| External HTTP | Gemini/OpenAI/Llama, Mealie, Tandoor, Bring!, Home Assistant, ntfy/webhooks, Telegram, Open Food Facts, weather, Google Drive | Work over the internet with the existing curl extension; inbound webhooks need a relay/disable |
| Native/browser APIs | Camera + barcode (ZBar/Tesseract WASM), microphone/Web Speech, TTS, notifications, sharing, printing | WebView permissions + native bridges (existing kiosk/Health Bridge patterns) |
| Android already in repo | `evershelf-kiosk/` (WebView kiosk, OTA updater, signing, Kotlin 2.4/AGP 8.5, SDK 35, minSdk 24) and `evershelf-health-bridge/` (Health Connect, WorkManager, OTA, signing) | Reusable code, conventions, CI workflows and signing/OTA patterns |
| Server extensions | PHP 8.6 image with `pdo_sqlite`, `curl`, `mbstring`, `gd`, `zip`, `intl`, `opcache`; Tesseract binary in Docker (not used by current PHP paths) | Cross-compile PHP CLI for Android with the needed extensions; bundle CA certs |
| Runtime files | Logs, rate limits, caches, backups, uploaded/export files under `data/` and `logs/` | Must live under the writable app sandbox; paths must be redirected or the code run from an extracted writable copy |

Key constraints to design around:
- `api/` and `data/` in Android APK assets are **read-only** — the app must extract the payload
  to a writable directory before running PHP.
- The existing app assumes it is served by Apache/PHP with normal `$_GET`/`$_POST`/`php://input`;
  the PHP built-in server (`php -S 127.0.0.1:<port>`) reproduces this well, including `.htaccess`-
  free routing (the app calls `api/index.php?action=…` directly).
- SQLite WAL mode and `PRAGMA busy_timeout` already exist in `api/database.php`, which helps
  concurrent app/cron access on the device.
- Android background execution is stricter than a Linux cron: WorkManager has a ~15 min minimum
  for periodic jobs, Doze can delay work, exact alarms/notifications need permissions and special
  cases.


---

## 5. Architecture options evaluated

| Option | How it works | Parity with every EverShelf change | Effort | APK/UX | Main risks | Verdict |
|---|---|---|---|---|---|---|
| **A. Embedded PHP runtime + loopback + WebView (recommended)** | Bundle existing PHP/JS/data payload; cross-compiled PHP CLI local HTTP server on `127.0.0.1`; harden Android WebView; thin Kotlin shell for native features | **Automatic** — same files from repo, CI rebuilds APK | M–L (runtime port + shell + CI) | Same UI; APK ~40–80 MB; offline core | PHP cross-compile/build pipeline maintenance, WebView/native bridges, Play policy | ✅ **Recommended** |
| B. Native Kotlin rewrite (Room + Compose) | Reimplement API logic, DB and UI natively | **None** — every change must be ported twice; drifts immediately | Very high (months, multiple devs) | Best native feel/performance | Duplicate domain logic (AI, shopping guards, medicine rules, 520 handlers), permanent divergence | ❌ Not realistic for parity |
| C. JS/Node/SQLite backend rewrite inside app | Port PHP to Node/Deno or JS + SQLite WASM | None — full port of every PHP file | Very high | Medium | Same duplication as B; model/GPU stack; hard to keep tests meaningful | ❌ |
| D. PHP compiled to WebAssembly in WebView | Run PHP-WASM with SQLite WASM, no native binary | High if PHP-WASM supports needed extensions, but likely not all (`curl`, `gd`, `zip`, `intl`, file paths) | High R&D | Uncertain | Immature runtime, performance/memory in WebView, extension gaps, debugging | ⚠️ Prototype only; not production |
| E. Termux/companion server on the same phone | User installs Termux + PHP stack + EverShelf server | High (literally the server) | Low | Poor (extra app, manual setup, background left to Termux) | Not a standalone app, user-hostile, breakage on Android updates | ❌ Fails “standalone app” requirement |
| F. PWA + local storage only | Current PWA without server, port API to client | None | High | Medium | Browser storage limits, no SQLite parity/migrations, fragile | ❌ |

### Why Option A wins for this specific requirement
- The repository has **one source of truth** for a very large amount of logic (routers, shopping
  guards, PAO/medicine rules, prompts/vocab data, 520 handlers, migrations). Moving it to another
  language is the only way to guarantee *not* matching every change; running the same code does the
  opposite: **every EverShelf commit is a standalone-app candidate**.
- The project already ships a WebView Android app (`evershelf-kiosk/`) and a Health Connect
  companion (`evershelf-health-bridge/`), so the Android shell, signing and in-app OTA patterns
  already exist.
- The server-free requirement is satisfied by the loopback-only server: nothing listens on the LAN
  interface, there is no LAN exposure and no external dependency.
- We can prototype Option A in a focused PoC (see §7 phase 0) before committing to the whole
  effort; if the PHP runtime port proves unworkable on the target devices, the fallback is to
  narrow platform targets/ABIs or re-evaluate a partial native rewrite — but not to rewrite
  everything upfront.

---

## 6. Recommended architecture in detail

### 6.1 Components
1. **Android shell app** (`evershelf-standalone/`, Kotlin, package `it.dadaloop.evershelf.standalone`,
   AGP 8.5.x / Kotlin 2.4.x like kiosk, `compileSdk` 35, `minSdk` 26 or 28 as decided in §9,
   target latest Play-required SDK).
   - `MainActivity` with a hardened `WebView` (JS enabled, DOM storage enabled, file access
     disabled, mixed content blocked, cleartext allowed only to `127.0.0.1` via
     `networkSecurityConfig`, WebView debugging off in release, `WebViewClient` restricted to the
     loopback origin + external links opened via Android intents, download/share handlers).
   - `LocalServer` manager: extracts payload if needed, allocates a free loopback port (no API
     token since v2.7.0), starts PHP server, waits for health, stops/restarts with app lifecycle.
   - `PayloadManager`: versioned extraction (`filesDir/runtime/<payloadVersion>/`), atomic swap,
     persistent `filesDir/data/` (database, backups, logs, settings), rollback to a previous
     payload if extraction/startup fails, `.env`/settings bridge using the existing
     `EVERSHELF_ENV_FILE` and settings overrides.
   - Native bridges (WebView JS interfaces or URL scheme actions): notifications/permission
     requests, barcode scanner acceleration, speech recognition/TTS fallback, file picker for
     backup/export/import (SAF), share/print, app update check/install, Health Connect read (for
     health/Fuel mode, replacing the separate Health Bridge), vibration/feedback.
   - `UpdateManager`: checks the release manifest, verifies version + SHA-256 + APK signature
     matches the installed app, downloads via the app's trusted connection (same lesson learned
     from kiosk `DownloadManager`/self-signed LAN), installs with `PackageInstaller` in place
     (data preserved).
2. **Payload** (`payload.zip`, built from the repo):
   - `index.html`, `assets/`, `api/`, `manifest.json`, `sw.js`, `translations/`, `LICENSE`,
     `README`/credits, required `data/` seed/vocab JSON files, optional offline model files
     (transformers MiniLM weights are ~23 MB — consider bundling or downloading on first use,
     user choice in settings; Tesseract WASM is loaded from web assets as today).
   - The writable `data/` directory is NOT inside the extracted code: `data` is either a symlink
     or a configurable path resolved by a small compatibility shim (`EVERSHELF_DATA_DIR`) so
     existing code keeps writing `data/evershelf.db`, `data/logs/`, `data/backups/`, caches and
     `data/*.json` into `filesDir/data/`.
   - `api/lib/env.php` already supports `EVERSHELF_ENV_FILE`; the standalone app points it to
     `filesDir/data/.env` (initialised from `.env.example`/onboarding answers) and keeps secrets
     in app-private storage.

3. **PHP runtime for Android**:
   - Cross-compiled PHP CLI (same major/minor as Docker, currently PHP 8.2+ compatibility in code,
     image uses 8.6; pin a supported stable PHP line for the standalone build) for
     `arm64-v8a` (mandatory), optionally `armeabi-v7a` and `x86_64` (emulator).
   - Extensions needed by current code: `pdo_sqlite`, `sqlite3`, `curl`, `openssl`, `mbstring`,
     `gd`, `zip`, `intl`, `fileinfo`, `json/ctype/filter/session`, `opcache` (optional). `curl`
     must use a bundled CA store (`cacert.pem`) or Android system trust; validate against Gemini,
     OpenAI, OFF, Mealie, Tandoor, Drive endpoints.
   - Launched as `php -S 127.0.0.1:<port> -t <webroot> <router>` or equivalent; enforce
     `memory_limit`, `max_execution_time`, `upload_tmp_dir`/`sys_temp_dir` inside `filesDir`.
     The app talks to `http://127.0.0.1:<port>/api/index.php?action=…`; the server binds only
     `127.0.0.1` and never `0.0.0.0`. It asks for **no** token (v2.7.0): `evershelfApiTokenRequired()`
     answers false on a standalone install, so there is no pairing, no secret in the WebView and
     nothing to lose when `.env` is rebuilt.
   - Build pipeline for PHP: reproducible build script/Dockerfile producing runtime tarballs
     per ABI, cached in CI artifacts and pinned by commit/hash; SBOM + license notices (PHP
     license + extension libraries) shipped in the app.
4. **Local runtime lifecycle**:
   - App foreground: server runs; on background: stop after a short grace period (e.g. 30–60 s)
     or keep only if an activity requires it; no long-running background server needed because
     the PWA only talks to it while the UI is open.
   - Scheduled tasks: WorkManager periodic work (15 min minimum) invokes PHP CLI directly
     (`php api/cron_smart_shopping.php` with env/working dir/data path) inside a bounded worker;
     each job records last-run state as today. Catch-up on app open: run pending cron passes
     (expiry digest, smart shopping cache, barcode sync, retention, backup) opportunistically
     when the app starts/resumes, because Android cannot guarantee 5-minute cron.
   - Notifications: replace server Web Push delivery with **local Android notifications** built
     from the same expiry/notification data/cron; atomic actions (✓ Usato / 🔥 Buttato) can be
     native notification actions calling the same local API or writing through the same PHP
     endpoint with a local token; deep links open the app on the product/list.
   - Exact timing limits: Android 12+ exact alarms need permission; prefer WorkManager and
     "next app open" catch-up, document that alerts may be delayed by Doze (same honesty as
     self-hosted cron being delayed by a sleeping server).

### 6.2 Feature-parity matrix

| EverShelf area | Standalone implementation | Notes / gaps |
|---|---|---|
| Pantry, products, inventory, stocktake, PAO, opened/freezer/vacuum, tags/families, history, product sheet, movements | Unchanged PHP+JS+SQLite | Full parity |
| Shopping list, smart shopping, price/spend, monthly report, import/export/CSV | Unchanged; export/share/print via Android file provider + print framework | Full parity; `export_monthly_report` can open print dialog/share PDF |
| Recipes, AI generation (Gemini/OpenAI/Llama), SHELFY chat, meal planner, Mealie/Tandoor read | Unchanged; outbound HTTPS only; keys in local settings | Needs internet + user keys; no server-side scheduling required |
| Medicines module / AIFA catalogue import / OCR label | Unchanged local catalogue + imports; scanning/OCR in WebView/native bridge | AIFA dataset import via file picker or bundled seed; country schema local |
| Household profiles (#287), health/Fuel mode, health profile | Unchanged local SQLite; Health Connect optionally read by native bridge instead of Health Bridge companion | Health Bridge push-to-server flow does not apply; direct read replaces it (optional phase) |
| Barcode scanner / expiry OCR / category classifier | Existing JS/WASM scanner works in WebView with camera permission; optional native ML Kit/ZBar replacement later for low-RAM devices | Validate WebView camera + WASM on real phones; native bridge fallback if needed |
| Voice (SHELFY, cooking mode), TTS | Web Speech/Web Speech synthesis where WebView supports; otherwise native SpeechRecognizer/TextToSpeech bridge (same pattern as kiosk 1.7.39) | Test per device/WebView; expose reason diagnostics as today |
| Demo mode | Local seeded demo DB payload | Works offline exactly as today |
| Settings, tokens, pairing, multi-device state | Single-device local settings; no pairing/QR needed (or local token only) | Multi-device sharing removed; export/import instead |
| Telegram bot / inbound Home Assistant webhook | Outbound notifications/webhooks still work; inbound hooks cannot reach a phone without public IP/relay | Document disabled/outbound-only; optional future relay not in scope |
| Web Push / service worker notifications | Replace with local notifications; `sw.js` optional | Distinct implementation path, same user outcome for expiry alerts |
| Google Drive backup / local backup | Google Drive OAuth still works via outbound HTTPS; local backup to `filesDir` + SAF export | OAuth redirect URI needs Android-compatible flow (custom scheme/loopback) — evaluate in phase 2 |
| Kiosk mode/screensaver | PWA screensaver works in WebView; kiosk Android app remains separate | Standalone app is a normal phone/tablet app; not a kiosk launcher |

### 6.2.1 What the phone does not have (the `EVERSHELF_STANDALONE` gate)

Implemented in v2.6.1. The shell writes `EVERSHELF_STANDALONE=1` into the device `.env`
(`standalone/env.template`), so the *same* payload can tell the two installs apart without a
second build. An `.env` rendered by an older shell gets the line appended on the next boot
(`PhpRuntime.repairEnv`, the file itself is first-boot-only by design — v2.6.3 widened the
repair to the language, the standalone flag and the donation link; the token is gone since
v2.7.0). Where the flag is on:

- **The router refuses the integrations** — `evershelfStandaloneBlocksAction()`
  (`api/lib/standalone.php`) covers `ha_*`, `mealie_*`, notifications (ntfy/webhook/web push/
  Telegram), the ICS calendar feed, `gdrive_*`, the Health Connect bridge, `bring_*`,
  `pairing_code`, `api_manifest`, the automation batch/event endpoints, the LAN discovery
  beacon and `check_update` (the shell updates itself, `UpdateChecker.kt`). They answer
  `{"success":true,"standalone":true,"ignored":true}` — the same honest no-op shape the demo
  gate uses — instead of hanging on a network timeout.
- **The interface hides them** — the elements carry `data-server-only` in `index.html` and one
  CSS rule (`html.is-standalone [data-server-only]`) removes them: the whole «Avvisi e
  integrazioni» group, the Security tab, the Mealie and Google Drive cards, the Bring!
  provider switch, the Health Bridge block and the pairing card in Info. The settings
  checklist, the setup wizard and the settings search drop the same rows
  (`_SERVER_ONLY_SETTINGS_TABS`, `serverOnly` on the Drive row).
- **The AI is untouched**: provider key, recipe generation, SHELFY chat, receipt OCR, product
  hints. A phone has internet; the model is the one online service the app still needs.
- Kept on purpose because none of them needs a server of ours: the built-in shopping list, the
  local backup/export, the expiry calendar inside the app, the weather lookup and the open
  barcode/price catalogues.
- The gate is guarded by `scripts/check-standalone-gate.php` (every blocked name is a real
  route, no AI action is listed, the hidden tabs match `index.html`) and exercised end to end
  by `scripts/check-standalone-loopback.sh` on the booted payload.

### 6.2.2 The first boot of a phone (v2.6.2)

What the first real-device run of 2.6.1 changed. The payload is the same; the language and the
boot surface are the shell's.

- **The language is asked, once.** `StandaloneActivity` shows a picker before the boot surface
  while the shell has no `app_lang` preference (a fresh install, and the one upgrade that
  introduced the question). The seven names are written in themselves; the current language —
  `APP_LANG` of the `.env`, else the device locale — is pre-selected. The answer is stored
  three ways on purpose: the shell's preference (`attachBaseContext` → the native screens), the
  `.env` (`APP_LANG` → `evershelfEffectiveLang()`), and through
  `StandaloneBridge.getAppLanguage()` the page.
- **The page asks the shell first.** `_shellAppLanguage()` in `assets/js/app.js` sits between
  `?lang=` and the `localStorage` mirror, so `navigator.language` is only the last resort; a
  phone in a language EverShelf does not ship no longer lands in English. `changeLanguage()`
  calls `setAppLanguage()` — the `.env` and the shell's copy follow the Settings picker.
- **`health_check` knows it is a phone.** `ext_zip`, `ext_intl` (not compiled into
  `libphp.so`) and `data_backups` (no cron; the shell backs the database up before every
  payload upgrade) are not reported standalone, and neither are the Bring!/TTS/scale checks.
  Those three were the «3 warnings found» of the boot rail.
- **Donation**: the QR block, the raw URL and the copy button carry `data-standalone-hide`
  (`html.is-standalone [data-standalone-hide]`); the image is not even requested. The one
  button left is «Donate now» (`support.donate_now`) and it leaves through
  `StandaloneBridge.openExternal()` → `Intent.ACTION_VIEW` — no `target="_blank"` inside the
  WebView (that navigation reloaded the payload from the boot surface) and no
  `FLAG_ACTIVITY_NEW_TASK` (that made the browser a task of its own).
- **Updates stay installable**: the keystore (`KIOSK_KEYSTORE_BASE64`) has signed every
  standalone release since 2.5.1 — certificate SHA-256 `36d84a43…`, v2 scheme — and
  `versionCode` is derived from the version (2.6.2 → `20602900`).

### 6.2.3 The upgrade that ate its own data (v2.6.3)

The first 2.6.2 installed over 2.6.1 on a real phone. Five reports — English instead of the
chosen language, «unauthorized» on every write, «⚠️ unauthorized» in the shopping list, the
products page stuck on its spinner, «Donate now» opening the wrong page, an empty pantry — and
one cause.

- **`File.deleteRecursively()` follows symbolic links.** Kotlin's walk uses
  `File.listFiles()` / `File.isDirectory`, and both follow a link; `runtime/<version>/data`
  **is** a link into `filesDir/data` (D9). `purgeOldPayloads()` therefore deleted the
  household's database, `.env`, logs and backups on the first payload upgrade: D11's
  "first boot only" `.env` was gone and so was the token marker. Replacement:
  `PhpRuntime.deleteTreeNoFollow()` — `Files.walkFileTree()` without `FOLLOW_LINKS`, used by
  the purge, the extraction and the D9 links.
- **The server rebuilt `.env` from `.env.example`**, which has neither `API_TOKEN` nor
  `APP_LANG` (it is commented out there). `evershelfEnsureApiToken()` then minted a token of
  its own, while the page still held the one the shell had read at boot → 401 on every
  authenticated action, and `.env` answered in English because `evershelfEffectiveLang()`
  found no `APP_LANG`.
- Three independent guards now: the shell fills/repairs the keys it owns on **every** boot
  (`PhpRuntime.repairEnv`: `API_TOKEN`, `APP_LANG`, `EVERSHELF_STANDALONE`,
  `SUPPORT_PAYPAL_URL`); the server never mints a token when `EVERSHELF_STANDALONE=1`; and
  `ensureApiToken()` lets the shell's token win over the copy in `localStorage` (the pairing
  prompt stands aside as soon as a token is stored, so a stale one was permanent).
- `getAppLanguage()` reads the shell's preference first, then `.env`, then the device locale:
  the picker's answer can no longer be outvoted by a file.
- `standalone/env.template` carries the project's PayPal page (`SUPPORT_PAYPAL_URL`,
  `SUPPORT_PAYPAL_CURRENCY`, `SUPPORT_PAYPAL_AMOUNTS`) and `support.js` refuses to draw the
  donation panel when no link is configured.
- **Guarded**: `check-standalone-gate.php` fails on any `deleteRecursively()` in the shell or
  on a donation link that drifts between template and shell; `check-standalone-loopback.sh`
  asserts the rendered `.env` carries `APP_LANG` and `SUPPORT_PAYPAL_URL` (and, since v2.7.0,
  that it carries **no** `API_TOKEN` — see §6.2.4).

### 6.2.4 No API token any more, and a first launch that explains itself (v2.7.0)

- **The standalone app asks for no API token.** One phone, one loopback: the token was a
  secret the household had to carry for nothing. `evershelfApiTokenRequired()`
  (api/lib/security.php) answers false when `EVERSHELF_STANDALONE=1`, so the router, the log
  viewer and `saveSettings()` — which used to read the raw value on its own and answer 403 —
  all agree. The shell no longer mints one (`PhpRuntime` first boot + `repairEnv`),
  `standalone/env.template` no longer renders `API_TOKEN=__API_TOKEN__`,
  `StandaloneBridge.getApiToken()` is gone and `ensureApiToken()`
  (assets/js/core/auth.js) resolves on the shell without a bootstrap fetch or a pairing
  overlay. `ALLOWED_HOSTS` and the loopback bind stay: the port is still not a door to the
  LAN. A token an older build wrote stays in `.env` and is ignored.
- **Settings**: the token and pairing tiles carry `data-server-only`, their loaders are
  skipped in the app, the panel's subtitle is hidden with `data-standalone-hide` and its
  heading becomes «Stato e versione» (`settings.essentials.title_standalone`).
- **First launch**: an empty pantry now opens on the welcome card (`#dashboard-welcome`,
  `_renderDashboardWelcome()`) — SHELFY, one emerald *scan your first product*, two quiet
  actions and three lines on what the app does — and SHELFY's failure card offers
  «➕ Aggiungi «{name}» alla dispensa» instead of dead-ending on «riprova con il nome
  esatto». The same welcome is drawn by the pantry and the catalogue pages.
- **Gates**: `check-standalone-gate.php` fails if the token gate stops standing down for the
  standalone install or if `saveSettings()` reads the raw token again;
  `check-standalone-loopback.sh` asks `get_settings` and `app_bootstrap` with **no** token
  header and fails when the rendered `.env` still carries `API_TOKEN`.

### 6.2.5 The phone runs the AI itself (v2.7.1)

The app could only ask Google: without a key there was no AI on the phone at all. v2.7.1 adds a
model the phone runs by itself.

- **`LocalAi.kt`** owns everything: capability (arm64-v8a, ≥ 3 GB RAM, ≥ 1.5 GB free storage —
  below that the option is not even offered), the download of **Gemma 3 1B IT int4**
  (`gemma3-1b-it-int4.task`, ~530 MB, `filesDir/models/`, resumed with `Range`, SHA-256
  verified, removable), and an **OpenAI-compatible endpoint** on `127.0.0.1`
  (`POST /v1/chat/completions`, `GET /v1/models`) backed by MediaPipe LLM Inference
  (`com.google.mediapipe:tasks-genai` — the app's only dependency). The model is **not** in the
  APK, and `abiFilters += "arm64-v8a"` keeps the other three ABIs of the AAR out of it
  (the only exception is the P0-T2 emulator probe, which stages an `x86_64` `libphp.so`
  and gets that ABI kept — see `standalone-poc.yml`).
- **No PHP line was touched to make it work**: `activate(true)` writes `AI_PROVIDER=llama`,
  `LLAMA_BASE_URL=http://127.0.0.1:<port>/v1` and `LLAMA_MODEL` into the phone's `.env` — the
  provider the payload already talks to, visible in Settings → AI. `syncEndpoint()` re-binds the
  ephemeral port at every boot (only when the URL is empty or already ours) and `stop()` unloads
  the model with the runtime. `activate(false)` writes `AI_PROVIDER=gemini` back.
- **The bridge** answers five methods: `localAiStatus()` (one JSON snapshot),
  `localAiDownload(url, token)`, `localAiCancel()`, `localAiRemove()`, `localAiActivate(on)`.
- **`assets/js/core/local_ai.js`** is the browser half and a no-op without the bridge: one dialog
  with six states (offer · downloading · installed · active · error · unsupported with the
  reason), the Settings card `#local-ai-card`, and `localAiOfferOnBoot()` — *asked once, only
  where it works, only when nothing else answers*. The size is on the button; the download
  starts only on a tap.
- **The wizard** (`_setupLocalAiBlock()`) leads its AI step with the phone's model and leaves
  the Google key underneath; `_getMissingSetupSteps()` accepts `ai_configured` (any provider) as
  an answered step.
- **CSS**: `[data-standalone-only]` is the mirror of `data-server-only` — hidden in a browser,
  shown in the app.

### 6.2.6 The update stops the boot, the AI question is asked by the shell (v2.7.2)

Two things live in the same moment — the seconds before the payload exists.

- **A newer APK ends the boot.** The shell downloads, verifies and hands its own update to
  `PackageInstaller`, and then went on: the PHP runtime unpacked, the WebView loaded the
  *old* payload, and the system dialog closed the app in the middle of it. Refusing it was
  worse — the phone booted the old payload and forgot the update. Now `runBootSequence()`
  **returns** after the update branch in every case: the install is the only way forward. The
  negative answer is `update_exit` («Chiudi l'app») → `exitApp()`, nothing of the payload
  starts and the next launch asks again; a download or verification failure and an install
  the system refuses land on the error surface (`installNow()`/`applyUpdate()` return the
  localized reason), and a successful hand-over to the installer shows `update_halted` until
  the system takes over.
- **`ApkInstaller.cached()`** re-verifies the APK a previous attempt left in
  `filesDir/updates/`, so «Riprova» or a round-trip through the install-permission page does
  not download 38 MB again (`verify()` deletes a file it refuses, so a bad leftover cannot
  survive the retry).
- **The AI question moved to the boot surface** (`splash_step_local_ai`, step 3b of the
  checklist, before the runtime): capability first — arm64, RAM, free storage, each with its
  own reason string — then one question, with the size on the button. The model downloads in
  parallel with the runtime unpack; an interrupted `.part` file asks again and resumes.
- **One question, not two**: `LocalAi.status()` carries `asked` (the shell remembered the
  answer in its preferences, `local_ai_asked`) and `partial`; `localAiOfferOnBoot()` stands
  down when `asked` is true. `askOnUiOrNull()` separates «nobody answered» (`null`, the
  120 s timeout or a finishing activity) from a real «non ora», so a dialog nobody saw is not
  recorded as an answer.

### 6.2.7 HTTPS worked again: the phone's PHP had no CA store (v2.7.3)

Two reports from the phone after 2.7.2.

- **A scanned barcode never found anything.** The scan read the code, the lookup answered
  «non trovato» — for every product that is not already in the local database. The cause was
  in the runtime, not in the lookup: `libphp.so` is cross-compiled with
  `--with-openssl=$PREFIX`, so OpenSSL's compiled-in `OPENSSLDIR` is
  `/home/runner/work/_temp/php-android/<abi>/prefix/etc/ssl` (a CI path that does not exist on
  a phone) and libcurl's fallback is a Debian path as well. `curl_multi_getcontent()` returned
  nothing, `barcodeResolveExternal()` answered `null`, and the sheet said «non trovato»:
  *every* HTTPS call the payload made failed certificate verification — Open Food Facts,
  Open Beauty/Products/PetFood Facts, UPCitemdb, the offline barcode catalogue sync, Gemini,
  the weather. The payload now ships `standalone/cacert.pem` → `cacert.pem` (Mozilla's roots,
  113 certificates, refreshed from <https://curl.se/ca/cacert.pem>), and `PhpRuntime.startServer()`
  points both libraries at it: `-d curl.cainfo=…`, `-d openssl.cafile=…` plus the environment
  `CURL_CA_BUNDLE` / `SSL_CERT_FILE`. `-n` loads no php.ini, so those `-d` lines are the only
  way in. `scripts/check-standalone-payload.sh` now requires the file and counts its roots
  (a truncated bundle is worse than none), and `scripts/build-standalone-payload.sh` refuses
  to build a payload without it.
- **Tapping SHELFY closed the app.** Two gaps in the shell, both of which the kiosk had
  already closed: `StandaloneActivity` had **no `onRenderProcessGone`** — Android kills the
  whole process when a WebView renderer dies and the app does not answer — and `grant()` /
  `deny()` on a `PermissionRequest` were called **without a guard** (an `IllegalStateException`
  on the main thread ends the process the instant SHELFY asks for the microphone). The
  Activity now handles `onRenderProcessGone` (logcat line, `recreate()` after 600 ms, 20 s if
  three restarts happen within ten minutes; `PhpRuntime.pickPort()` takes a fresh port if the
  old server is still bound) and answers requests through `grantSafely()` / `denySafely()`.
  The other half is the paint: the phone no longer blurs the backdrop of its full-screen
  overlays (`html.is-standalone`, the same rule `tablet.css` has for the wall) — a
  `backdrop-filter` over the dashboard is the heaviest frame in the app and the reason the
  renderer of a wall did not survive the SHELFY sheet.

### 6.2.8 The phone restarted on SHELFY, and a miss says why now (v2.7.4)

Two reports from the same phone right after 2.7.3.

- **Tapping SHELFY restarted the app.** `StandaloneActivity` declared five configuration changes
  — `orientation|screenSize|screenLayout|keyboardHidden|uiMode` — while the wall declares
  sixteen (see `evershelf-kiosk/…/AndroidManifest.xml`). A phone's WebView has **no Web Speech
  engine**, so `_captureSyncMicAvailability()` opens the sheet's text field and
  `_openCaptureSheetInner()` focuses it 80 ms later; the soft keyboard resizes the window and
  Android reports the undeclared change (`smallestScreenSize`, `keyboard`, `navigation`,
  `density`, `fontScale`, `locale`, …). An undeclared change **recreates the activity**, and
  `onDestroy()` stops the PHP server and destroys the WebView: the app came back from the boot
  surface with a fresh runtime — «l'app si riavvia». The manifest now carries the wall's full
  list plus `windowSoftInputMode="adjustResize"` (a keyboard is a layout change inside the same
  Activity, not a new Activity). The activity also logs its own lifecycle
  (`create saved=…`, `config-change …`, `destroy changingConfigurations=…`, `recreate: the
  WebView renderer is gone`) so `adb logcat -s EverShelfStandalone` tells a dead renderer from a
  shell restart; `_kioskTrace()` and `_logBootDiagnostics()` write to that log too through
  `StandaloneBridge.logEvent()`, and the «SHELFY was open» flag lives on disk
  (`evershelf_shelfy_open_disk`) because a recreated WebView starts with an empty
  `sessionStorage` and always answered «closed».
  The phone also inherits the wall's boot budget: `preloadBarcodeEngines()` and the Tesseract
  warm-up 400 ms after the camera starts skip any home-screen app (`_isWebViewShell()` =
  kiosk || standalone). ~20 MB of WASM parked in the renderer is what the wall lost its renderer
  to; the scanner loads the same engines when the camera starts, so scanning is unchanged.
- **A barcode miss could not be told from a broken network.** `barcodeHttpParallel()` swallowed
  every transport failure: an unreachable catalogue and an unknown code both became
  `{"found":false}` and «non trovato», and nothing was logged. It now keeps `errno` / `error` /
  `url` per failed transfer (`barcodeHttpOutcome()`), `barcodeResolveExternal()` logs
  `barcode_http_failed` with host and errno, and the miss carries `diag:{errno,host}` to the
  scan page, which prints it in small print under the sentence
  (`diag.barcode_tls` / `_dns` / `_timeout` / `_offline` in all seven locales, with
  `net_errno=77 world.openfoodfacts.org` after the dot). A catalogue that **answered** — even a
  404 — reports no `diag`: an unknown code is not a failure.
- **CI now asks the HTTPS question on a device.** `PhpProbe.probeHttps()` runs
  `libphp.so -n -d curl.cainfo=… -r '…'` twice, one flag apart: without the bundle as the
  control (TLS must fail — a device with no network fails both, which the two lines tell
  apart), with the payload's `cacert.pem` against Open Food Facts and `https://example.com/`.
  `scripts/standalone-poc-emulator.sh` asserts `EVPHPPROBE https:ok`, and
  `.github/workflows/standalone-poc.yml` builds the payload before the probe APK so the probe
  reads the real `cacert.pem` out of `assets/payload.zip`.

### 6.2.9 The phone says why it restarted (v2.7.5)

2.7.4 declared every configuration change and the report came back the same: on an Oppo with the
latest Android, tapping SHELFY still restarted the app, on the emulator it did not, and clearing
data or reinstalling changed nothing. That rules the configuration list out. The three causes
that remain — a WebView renderer the system killed, the whole process killed, an exception in
the shell — all end the process **without reaching `onDestroy()`**, so nothing was written
anywhere, and `adb logcat` is not something a household can be asked for.

- **The shell keeps the end of the last session.** `RestartLedger.kt` writes it into the shell's
  `SharedPreferences` (the one store that survives a process death) and `StandaloneActivity`
  feeds it from every place that knows: `onRenderProcessGone` → `renderer`; an
  uncaught-exception recorder installed in `onCreate` → `crash` with the exception's own line
  (`commit()`, not `apply()`: the process is dying); `onDestroy` → `config` when
  `isChangingConfigurations`, `closed` when `isFinishing`; and when nothing was written at all,
  a heartbeat every 30 s while the app is on screen (`foreground()`) plus the `onPause()`
  timestamp (`background()`) tell a kill in the foreground (`system`) from one right after a
  system dialog took the app out of the foreground. `closed` is an end we understand and is
  never reported — an app that starts after being closed has not «restarted».
- **The payload paints it.** `StandaloneBridge.lastRestart()` returns `{kind, detail, agoS}` (or
  `""`, spent once); `_standaloneRestartNotice()` logs `[RESTART] kind=…` and shows one
  dismissible amber strip under the header (`.restart-strip`), with `diag.restart_title` +
  `diag.restart_<kind>` in all seven locales and the raw detail after the dot. A restart older
  than ten minutes is history and is not shown.
- **A dead renderer no longer restarts the app.** `recreate()` was the wall's answer and on a
  phone it *is* the restart the household reported: `onDestroy()` stops the PHP server, the boot
  surface returns with its checklist and its two network checks. The Activity, the runtime, the
  payload and the URL all survive a dead renderer — only the WebView does not, and a WebView is a
  view: `rebuildWebViewAfterRendererDeath()` removes it, builds a new one in the same Activity,
  re-applies `hardenWebView()` and reloads `lastPageUrl`. Anything that throws falls back to
  `recreate()`.
- **No on-device speech probe on the phone.** `_captureProbeLocal()` skips every home-screen app
  (`_isWebViewShell()`), exactly as it already did on the wall:
  `SpeechRecognition.available({ processLocally: true })` is the newest call of the SHELFY path
  (Chrome 138+) and the one an Android WebView has no implementation for. It ran on every SHELFY
  open; the recogniser itself is unchanged, it just no longer claims to work offline.

### 6.2.10 The phone speaks, and it is the phone that tells you (v2.8.2)

Two things the shell did not have at all, both asked for on a real phone.

- **There was no `TextToSpeech` in the shell.** `KioskActivity` has one since 1.7.39, so the
  payload's `_nativeTtsBridge()` looked for `speak` / `stopSpeech` / `isTtsReady` and found
  nothing on a phone: SHELFY, the cooking steps and the new spoken short replies fell through to
  `window.speechSynthesis`, which the hardened WebView does not implement. `StandaloneActivity`
  now creates the engine in `onCreate` (before the payload paints — SHELFY greets and the timer
  speaks on first paint), answers the same three methods on `StandaloneBridge`, and reports back
  on the same two globals the kiosk uses (`window._kioskTtsDone` / `_kioskTtsError`), because the
  JS side is one file: `_nativeTtsBridge()` in `assets/js/app.js` now picks whichever shell is
  there instead of naming the kiosk. The locale is the **household's** (`savedLanguage()` →
  `ttsLocale()`), not the phone's — an Italian pantry on an English phone read the steps in
  English — with the system locale as the fallback when the engine has no data for that language.
  `pickFemaleVoice()` / `voiceScore()` prefer a female voice among the engine's own — Android does
  not publish a gender, a voice is *named* (`it-it-x-ita-local`), so the score reads the name
  (`female` / `femminile` / `woman`) and prefers an offline voice, because the pantry works
  without a network; a device that offers none keeps its default rather than failing. `onDestroy`
  shuts the engine down.
- **Notifications from the phone itself** (plan D17 / P3-T2). `sw.js` is blocked in the WebView
  and there is no push service for half of the payload's features, so the digest is posted locally:
  an **inexact** 12-hour `AlarmManager` repeat (`Schedule` survives the app being closed; the exact
  variant is deliberately refused — a pantry digest within the hour is still the right news, and
  `SCHEDULE_EXACT_ALARM` would be one more permission to grant) wakes `DigestReceiver`
  (`exported="false"`), which reads `filesDir/data/evershelf.db` **read-only** — the PHP runtime
  stops 60 s after the app goes to the background, so it cannot be asked — and counts the same
  rows the Home banner counts: expired, expiring within three days, shopping list.
  `AndroidManifest.xml` declares `POST_NOTIFICATIONS` (Android 13+); the shell asks once per
  session (`requestNotificationPermission()`, request code 4103, after the media branch of
  `onRequestPermissionsResult`) and calls `window._standaloneNotifyChanged()` when the answer
  arrives. The switch is `true` on a fresh install (`LocalNotifications.isEnabled()`, pref
  `notif_enabled`) and is configurable in Settings → Aspetto: `assets/js/core/local_notify.js`
  paints `#local-notify-card` (`status()` JSON → the switch, the three counters, «Prova», the
  permission button), and every shell method is a no-op in a browser, where Web Push still rules.
  The channel (`evershelf_local`, id 4201) and its six strings live in all seven locales;
  `scripts/check-standalone-notify.mjs` pins the manifest, the Kotlin invariants, the bridge ↔ JS
  cross-check and the card's behaviour against a fake bridge.

  > **v2.8.3 built the APK again.** `alarmIntent(flags)` answers `PendingIntent?` (it is asked with
  > `FLAG_NO_CREATE` by `cancelSchedule`, where null *is* the answer) and `schedule()` handed it
  > straight to `setInexactRepeating()`, so the `standalone alpha APK` job of both
  > `build-standalone.yml` and `standalone-poc.yml` failed on `Argument type mismatch: actual type
  > is 'PendingIntent?', but 'PendingIntent' was expected` — the phone got no 2.8.2 build at all.
  > The intent is now checked (`?: return`) before the alarm is armed, and
  > `scripts/check-standalone-notify.mjs` (§4b) refuses any `alarmIntent(...)` call site that does
  > not prove it is not null — a JS-only check cannot see a Kotlin type error, this one can.

### 6.3 Why not simply “ship the PWA as a TWA”
A Trusted Web Activity/WebView shortcut still needs a server or a local backend; it cannot run
the PHP/SQLite logic, AI server routes, cron, imports and file APIs. The standalone app needs
the PHP runtime locally; the WebView is just its display.


### 6.4 Automatic build and update pipeline (the “updates whenever EverShelf changes” requirement)

New GitHub Actions workflow `build-standalone-android.yml` in the EverShelf repo:

- **Triggers:** `push` to `develop` and `main`, tags `v*`, plus `workflow_dispatch`. Stable
  channel = tags/`main` (version from `index.html`, `versionName` = EverShelf version); beta
  channel = `develop` snapshots (prerelease, e.g. `v2.4.0-beta.<run>`).
- **Steps:**
  1. Run existing gates (PHP lint, JS lint, i18n audit, guard tests, `check-upgrade-migration.php`
     in a PHP container) — no Android payload is published from a red commit.
  2. Build `payload.zip` from the exact commit: web assets, `api/`, translations, required data
     seed/vocab files; exclude tests/screenshots/unused model weights (make model download an
     explicit first-run choice).
  3. Fetch/extract pinned PHP runtime artifacts per ABI (built by a separate reproducible
     `build-php-android` workflow, cached by hash).
  4. Gradle build signed APK (or AAB for Play) with monotonically increasing `versionCode`
     (derived from semver/CI run) and the EverShelf version as `versionName`.
  5. Emulator smoke test: install, launch, wait for loopback health, call `/api/index.php?action=health_check`
     and a couple of read actions, verify SQLite file created, run the upgrade check script against
     the generated DB.
  6. Publish GitHub Release assets: `evershelf-standalone.apk`,
     `evershelf-standalone-version.json` (version, versionCode, sha256, size, notes, channel),
     `evershelf-standalone-<version>.apk`; release body from `CHANGELOG.md` like other releases.
  7. Signing guard (same pattern as `build-health-bridge.yml`): a new APK must have a higher
     `versionCode` and the **same signing certificate** as the published app, so it installs in
     place and never asks for an uninstall. Keystore secrets (`STANDALONE_KEYSTORE_*`) live in
     GitHub Secrets, never in the repository.
- **App-side updater:** checks the version manifest from the release source (GitHub Releases by
  default; user can disable), shows a quiet update banner/prompt, downloads via the app's own
  trusted connection with progress (no `DownloadManager` for custom/self-signed sources), verifies
  SHA-256 + signature + versionCode, installs with `PackageInstaller` (Android asks user
  confirmation), then on next start the new payload is extracted, `data/` is preserved, and
  `initializeDB`/`migrateDB` run as on the server (with a pre-migration DB backup).
- **No dynamic code loading:** updates are full signed APK updates, not downloaded PHP/JS patches
  executed at runtime. This keeps the security model auditable and compatible with Play Store
  policies. The only executable code is the one inside the APK.
- **Rollback/recovery:** keep the previous payload directory until the next successful start; if
  the new payload fails its health check or migration, restore the pre-migration DB backup and
  start the previous payload (or show a recovery screen with export/restore). Old app versions
  can be reinstalled from GitHub Releases if needed.
- **Build cost/time:** payload ~10–20 MB, PHP runtimes cached; Gradle build ~2–4 min on GitHub
  runners (comparable to kiosk/health-bridge workflows). Publishing every `develop` push as a
  beta prerelease can be throttled to version bumps or a nightly tag if release noise is a
  concern — decide in §9.


---

## 7. Work plan (phased, with estimates)

Estimates assume one experienced Android + PHP developer who already knows the codebase; split
across two people where work is parallelisable. Weeks are calendar/part-time-aware estimates for
a side project, not fixed promises.

| Phase | Deliverable | Key tasks | Estimate | Exit criteria |
|---|---|---|---|---|
| **0. Feasibility PoC** | A debug APK proving the runtime | Cross-compile PHP CLI for arm64 (pdo_sqlite/curl/mbstring/gd/zip/intl/openssl); start `php -S 127.0.0.1` from a minimal Kotlin app; extract a minimal payload; WebView loads `index.html`; call `health_check` + `get_settings`; create DB in `filesDir`; measure APK size/RAM/cold start on 2 real phones | 1–2 weeks | App starts offline, shows UI, reads/writes SQLite via PHP loopback; decision gate on runtime viability/size |
| **1. Runtime & storage** | Stable PHP+payload runtime | `PayloadManager` versioned extraction, writable `data` bridge (`EVERSHELF_DATA_DIR`/symlink), env/settings bootstrap, per-install token, loopback lifecycle, CA bundle, path audit (logs/cache/backups/rate limits/images), payload build script | 2–3 weeks | Existing `initializeDB`/`migrateDB` and core API actions work from extracted payload; data survives app restart |
| **2. Android shell & bridges** | Installable alpha app | Kotlin shell (WebView hardening, permissions, network security config), foreground/server lifecycle, SAF file picker/export/import, share/print, local notifications skeleton, update checker/downloader/installer skeleton | 2–3 weeks | Core app usable on phone/tablet: pantry, shopping, recipes archive, settings, export/import |
| **3. Full parity & background jobs** | Feature-complete beta | Map every action/screen in the parity matrix; WorkManager cron runner + catch-up on open; local notifications replacing Web Push; camera/mic/TTS bridges as needed; Health Connect optional; disable/hide impossible inbound integrations; six-locale QA; migrate checks on real data | 3–4 weeks | Manual parity checklist passes on a seeded pantry + real device; no dead screens; known limits documented in app |
| **4. Build/update pipeline** | Automated releases | New `build-standalone-android.yml` on EverShelf pushes/tags; PHP runtime build job/cache; payload packaging; signed APK + version manifest + checksums; signature/versionCode guard; release notes from CHANGELOG; beta/stable channels; emulator smoke tests in CI | 2 weeks | Merging a change into EverShelf produces a new signed standalone APK automatically; in-app update installs in place preserving DB |
| **5. Hardening, QA & security** | Release candidate | Device matrix (Android 8–16, low RAM, arm64; emulator x86_64), battery/Doze, offline/online, migration from old DB, backup/restore, security review (loopback only, token, WebView, logs/secrets), privacy/health data, license/SBOM notices, crash handling/log export | 2–3 weeks | Security checklist + upgrade test (`check-upgrade-migration.php` on device DB) + battery/crash acceptance pass |
| **6. Beta & rollout** | Public beta APK | GitHub prerelease, README/wiki docs, feedback loop, bug triage, rollback drill, optional F-Droid/Play application if chosen | 1–2 weeks | Beta users install/update without data loss; documented support matrix and limitations |

**Total:** ≈ 12–18 developer-weeks (Option A). A focused MVP (core pantry/shopping/recipes with
online AI optional) could be beta-ready around the end of phase 4 (~9–12 weeks) with less
native-bridge polish; full parity including health/medicines/OCR/voice reaches the upper bound.

**Cross-cutting engineering standards**
- Every Android change keeps the existing repo tests green; new guard tests for payload/migration/
  update rules live in `scripts/` and CI.
- Keep `evershelf-standalone/` alongside `evershelf-kiosk/` and `evershelf-health-bridge/` with the
  same Gradle/AGP/Kotlin versions and signing conventions; add it to `android-deps-check.yml`.
- Document every Android-specific deviation in `docs/wiki/Android-Standalone.md` and the app's
  Settings → About (versions, limits, open-source notices).


---

## 8. Risks and mitigations

| # | Risk | Impact | Likelihood | Mitigation |
|---|---|---|---|---|
| R1 | **PHP cross-compilation fragility** (NDK/OpenSSL/SQLite/ICU/gd builds, ABI quirks, runtime crashes on some devices) | High | Medium | Prove with phase-0 PoC on real devices; pin toolchain + hashes; prebuilt per-ABI artifacts cached in CI; keep a documented fallback (narrow ABIs / revisit options) before building the shell |
| R2 | **PHP runtime security/EOL maintenance** — a bundled interpreter does not get distro patches | High | Medium | Rebuild PHP runtime on a schedule/security release via workflow; use supported PHP branch; dependency/SBOM scanning; keep runtime version visible in About; small attack surface (loopback only) |
| R3 | **WebView vs browser differences** (camera, `SpeechRecognition`, TTS, WASM memory, `BarcodeDetector`, file APIs) | Medium–High | High | Test matrix early; native bridges using existing kiosk/Health Bridge patterns; degrade with the same technical-reason messages the app already shows; keep the JS scanner as fallback |
| R4 | **Low-RAM/OOM on cheap devices** (Tesseract/ZBar WASM, 23 MB transformers model, large pantry lists) | High | Medium | Bundle models optionally/on-demand; reuse kiosk scanner guards (skip OCR on kiosk/low-memory, adaptive cadence); native ML Kit option; test on low-end device; memory limits in PHP |
| R5 | **Android background limits** (Doze, WorkManager 15 min floor, exact alarms, FGS restrictions) break cron-derived features | Medium | High | WorkManager + catch-up on open; local notifications with clear expectations; avoid long-running background server; document delayed alerts; run every scheduled pass on app start |
| R6 | **Data loss on uninstall/update/rollback** (Android wipes `filesDir` on uninstall; failed migration) | High | Medium | Pre-migration automatic backup; keep previous payload until success; export/backup reminder + SAF backup/restore; restore screen; document that uninstall deletes data unless exported |
| R7 | **Security of local server** (other apps on device hitting `127.0.0.1`, WebView debugging, cleartext) | High | Medium | Bind loopback only; random port + per-install token required on all routes; network security config allowing cleartext only to loopback; WebView debugging off; no file access; CSP in new payload if feasible; security review in phase 5 |
| R8 | **Secrets/health/medicine data privacy** (AI keys, family profiles, medicines, `data/` backups) | High | Medium | App-private storage; exclude secrets/health DB from Android cloud backup by default (or document/opt-in encrypted backup); never auto-sync to third parties; explicit permission prompts; privacy policy/data-safety form for store |
| R9 | **App size/distribution limits** (PHP runtime ~15–30 MB/ABI + assets + optional models) | Medium | Medium | ABI splits (APK/AAB), don't bundle huge models by default, compress payload; GitHub Releases first; Play size check if store chosen |
| R10 | **Store policy / F-Droid** (prebuilt binaries, Play policy on bundled interpreters/updates, data-safety, permissions) | Medium–High | Medium | Full-APK updates (no runtime code download); document licenses/SBOM; reproducible build effort for F-Droid may require building PHP in CI from source; Play submission is optional — GitHub Releases is the primary channel |

| R11 | **Single-device limitation** vs current multi-device household (server state, pairing, kiosk, Health Bridge) | Medium | High (by design) | Explicitly document; standalone DB is local; optional export/import; future peer sync separate; health read via direct Health Connect instead of bridge; kiosk remains separate app |
| R12 | **Inbound integrations impossible** (Telegram webhook, HA webhook to phone) | Medium | High | Outbound notifications/webhooks still work; hide/disable inbound setup in standalone; document relay as future optional |
| R13 | **Update signing/key management & in-place install** (wrong signature forces uninstall, losing data) | High | Low–Medium | Dedicated keystore in GitHub Secrets; CI guard comparing certificate + versionCode; same pattern proven on Health Bridge/kiosk; never rotate key without migration plan; document backup of keystore |
| R14 | **Migration/parity drift** (standalone payload vs server DB/API changes) | High | Medium | Same source + same tests; `check-upgrade-migration.php` runs against standalone DB in CI; parity smoke-test suite; release only from green commit; rollback previous payload |
| R15 | **Google Drive/OAuth flows** (redirect URI assumptions, browser vs WebView) | Medium | Medium | Evaluate custom-scheme/loopback OAuth in phase 2; keep local/SAF backup independent; Drive remains optional |
| R16 | **`shell_exec`/CLI differences** (cron uses `which avahi-daemon`, temp paths, `date_default_timezone`) | Low–Medium | Medium | Audit shell calls (only avahi detection + optional features); stub/disable on Android; set timezone/locale explicitly; test cron script via PHP CLI on device |
| R17 | **Performance/battery** of PHP+SQLite loopback on long lists/scans | Medium | Medium | Measure phase 0; keep server stopped in background; existing incremental list rendering; avoid repeated model loads; adaptive scanner (already in PR #357) |
| R18 | **Maintenance cost/scope creep** — community expects two products to stay aligned | Medium | Medium | Automate payload build/update; document single source of truth; keep Android code thin (no domain logic in Kotlin); regular CI matrix; roadmap entries for Android-specific work |
| R19 | **Licensing/compliance** (PHP license, OpenSSL, SQLite, Tesseract/ZBar WASM, fonts/icons, Android libs) | Medium | Low–Medium | Include third-party notices/SBOM in app and repo; verify each bundled binary license; F-Droid/Play compliance review before publishing |
| R20 | **User expectations** (“standalone” ≠ multi-device/always-on server features) | Medium | Medium | Clear README/wiki disclosure, in-app limits screen, honest release notes; collect feedback in discussion #365 |

**Risk review cadence:** evaluate R1/R5/R10 at the phase-0 gate; re-check R2/R7/R13/R14 before
each release; keep an incident/rollback runbook (how to restore DB backup, how to revert APK).


---

## 9. Open questions for the community (discussion #365)

These decisions shape the plan; please comment in
[Discussion #365](https://github.com/dadaloop82/EverShelf/discussions/365):

1. **Distribution channel:** GitHub Releases + in-app update only (fastest, no store policy),
   F-Droid (reproducible builds/licensing), Play Store (data-safety form, policy review), or
   GitHub first and store later?
2. **Android range:** `minSdk` 26 (Android 8) vs 28 (Android 9/Health Connect baseline)?
   Which ABIs (`arm64-v8a` only or also older 32-bit)?
3. **Single device vs sync:** accept a single-device DB first (explicit in app), or is
   multi-device sync a hard requirement for v1? (A server-to-server sync or peer sync would be
   a separate project.)
4. **Update cadence/channels:** stable releases on tags only, or beta APK on every `develop`
   push (prerelease)? Should the app check GitHub for updates by default or be user-triggered?
5. **Native feature scope in v1:** keep the existing WebView camera/WASM scanner and Web Speech
   bridges, or invest early in native ML Kit barcode/OCR and native speech/TTS for low-end
   devices?
6. **Health Bridge:** keep the separate Health Bridge companion optional, or replace it in
   standalone with direct Health Connect access (native permission flow)?
7. **Encryption/backup:** local DB unencrypted in app sandbox + manual export (like server) vs
   optional SQLCipher/encrypted backup; default exclude health/medicines/secrets from Android
   cloud auto-backup?
8. **AI/provider keys:** confirm the standalone app uses the household's own Gemini/OpenAI/
   Llama keys and stays fully offline without them (no EverShelf-hosted proxy).
9. **Who can help:** Android/Kotlin testers with low-end devices, PHP cross-compile help, beta
   testers with large pantries/medicines, translators for any new Android-only strings.

### Acceptance criteria for the standalone app (v1)
- Installs as a normal Android app (APK) with no server and no Termux/container.
- On first launch creates local DB, seeds/imports data, and runs the full EverShelf UI offline
  (core pantry/shopping/recipes archive/settings/history).
- All data stays inside the app sandbox; no request binds to a LAN interface; no unauthenticated
  localhost API.
- Installing an updated APK (built automatically from a newer EverShelf commit) preserves the
  DB, runs migrations with a backup, and shows the new version.
- Existing guard tests + a new standalone parity/upgrade test pass in CI for every published
  build; limitations (single device, outbound-only integrations, local notifications) are
  documented in app and wiki.
- Third-party licenses/SBOM and privacy/data-safety disclosures are included before any store
  submission.

---

## 10. References in this repository

- `evershelf-kiosk/` — existing Kotlin WebView shell, OTA updater, signing conventions, kiosk
  constraints.
- `evershelf-health-bridge/` — Health Connect API usage, WorkManager sync patterns, in-place
  APK update guard (`build-health-bridge.yml`).
- `Dockerfile`, `docker/evershelf-cron`, `api/cron_smart_shopping.php` — PHP extensions and
  scheduled jobs that the standalone runtime must reproduce.
- `api/lib/env.php` (`EVERSHELF_ENV_FILE`), `api/database.php` (`initializeDB`/`migrateDB`),
  `scripts/check-upgrade-migration.php` — env/paths and upgrade-safety tools reused as-is.
- `.github/workflows/ci.yml`, `build-kiosk.yml`, `build-health-bridge.yml` — CI patterns for
  signed Android builds, release publishing and signature/versionCode guards.
- `docs/ROADMAP.md`, `docs/ARCHITECTURE.md`, `SECURITY.md`, `CONTRIBUTING.md` — product context
  and contribution rules.

> **Status reminder:** this is a proposal for discussion (#365). No Android standalone module,
> workflow or code exists yet; the self-hosted server remains the supported product until a
> decision is made.

