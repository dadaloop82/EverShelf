# AGENTS.md — EverShelf working guide

> Purpose: let an AI agent (or a new dev) be productive **without** loading the two giant
> files (`api/index.php`, `assets/js/app.js`) in full. Use the generated indexes.

This is the short entry point. The complete historical guides are archived — **search them,
don't load them** (`rg -n "<keyword>" docs/archivio/`):
- `docs/archivio/AGENTS_STORICO_fino_2026-12-23.md` — the former full working guide
- `docs/archivio/CLINERULES_STORICO_fino_2026-12-23.md` — per-feature contracts (one bullet each)

## What this project is

Self-hosted **pantry manager** (PHP 8 + SQLite + vanilla-JS PWA). No framework,
no build step required at runtime (minify is optional). Everything is served from
the repo root: `index.html` (SPA) talks to `api/index.php` (single router).
Git remote: `dadaloop82/EverShelf`.

## The 30-second mental model

```
Browser (index.html + assets/js/app.js)
        │  fetch  api/index.php?action=<name>   (JSON, POST/GET)
        ▼
api/index.php   → switch($action) → handler fn → SQLite (data/evershelf.db)
        ▲                                         ▲
        │                                          │
  api/lib/*.php (env, security, ai, health, weather, seasonal…)
  api/cron_smart_shopping.php (CLI cron) ──────────┘
```

- **All** HTTP actions are dispatched by one `switch ($action)` in `api/index.php`
  (`grep -n 'switch ($action)' api/index.php`, ~line 1038). Action → handler:
  `docs/INDEX-actions.md`.
- Frontend is `assets/js/app.js` (~46k lines, ~1.7k top-level functions) plus a few focused
  modules that own their own screen: `assets/js/audit.js` (the stocktake),
  `assets/js/screensaver.js` (the idle screen), `assets/js/settings_search.js`,
  `assets/js/receipt.js`. Function → line: `docs/INDEX-app-js.md`.
- Backend is `api/index.php` (~25k lines, ~520 functions) over `api/lib/*.php`.
  Function → line: `docs/INDEX-api-index.md`.

## Golden rules (conventions already in the codebase)

- **Language**: code, comments and docs are **English**. UI strings live in
  `translations/*.json` (IT/EN/DE/FR/ES/ZH) and are used via `t('key')` in JS /
  `data-i18n="key"` in HTML. Never hardcode a user-facing string.
- **Server prompts and labels are data**: `api/prompts/<lang>.json` (one per locale: it, en, de, fr, es, zh, pt) read
  through `api/lib/prompt_pack.php`; vocabulary in `api/vocab/<lang>.json` +
  `assets/js/core/vocab.js`. PHP answers with keys (`hint_key`, `tip_key`, `reasons[]`).
- **The server speaks the household's language**: `evershelfEffectiveLang()`
  (`api/lib/env.php`): `APP_LANG` → `X-EverShelf-Lang` / `?lang=` / `Accept-Language` →
  English; any cache key that stores text includes the language.
- **The state of the HOUSE lives on the SERVER, never in `localStorage`** (which is only an
  offline mirror / device preference). A phone, a tablet in the kitchen and a kiosk on the
  wall are ONE household: new shared state → an action + a row in `app_settings`.
- **Router**: a new action is one `case` in `switch ($action)` + a handler function below, and
  it must be added to the right allow-list in `api/lib/security.php` (auth / CORS / demo).
- **`const` is a statement, not hoisted**: constants live at the TOP of `api/index.php`; a
  `const` next to its handler (below the router) does not exist when the handler runs.
- **Errors**: never emit HTML before JSON. `api/bootstrap.php` disables `display_errors`.
  Return `{"success":false,"error":"..."}` and log through `EverLog`
  (`api/logger.php`).
- **Frontend**: plain JS, `escapeHtml()` before any `innerHTML`; no inline `onclick` with
  un-escaped data.
- **DB**: schema and migrations live in `api/database.php` (`initializeDB`, `migrateDB`).
  Before merging a long-lived branch: `php scripts/check-upgrade-migration.php`.
- **Style**: follow the surrounding code, 4-space indent, docblock + comment.

## Validate before saying "done"

```bash
# PHP syntax check (same as CI)
find api -name '*.php' -exec php -l {} \;

# JS syntax check (CI runs `node -c` on app.js; mcp-server is ESM → --check)
node -c assets/js/app.js && node -c sw.js
for f in mcp-server/src/*.js; do node --check "$f"; done

# Contract checks for the area you touched (all of them: ls scripts/check-*)
node scripts/check-scan-cancel.mjs ; node scripts/check-audit-scan.mjs ; node scripts/check-audit-opened.mjs
php scripts/check-shopping-family-sync.php

# The only npm tree: 0 known vulnerabilities, lockfile still installs
(cd mcp-server && npm audit --audit-level=low && npm ci --dry-run --no-audit --no-fund)

# Translations: valid JSON, keys used in code exist in every locale, settings coverage
python3 -c "import json,glob; [json.load(open(f)) for f in glob.glob('translations/*.json')]"
python3 scripts/i18n-audit.py
php scripts/gen-settings-schema.php --check && php scripts/check-settings-coverage.php

# Upgrade safety (before merging into main): old DB → new code, row by row
php scripts/check-upgrade-migration.php

# Version bump in the 5 touchpoints + cache-busting stamp
scripts/bump-version.sh 2.3.14

# Regenerate the cheap code indexes (after big edits)
bash scripts/gen-code-index.sh

# Run locally without Docker (needs the php extensions from the Dockerfile)
php -S 127.0.0.1:8080            # http://127.0.0.1:8080

# Optional minify (not required at runtime)
npm run build
```

## Where things live (quick map)

| Want to… | Go to |
|---|---|
| Add/change an HTTP endpoint | `api/index.php` `switch ($action)` + a handler below; allow-lists in `api/lib/security.php` |
| Server prompts / localized labels | `api/prompts/<lang>.json` via `api/lib/prompt_pack.php`; vocabulary `api/vocab/<lang>.json` + `assets/js/core/vocab.js` |
| Frontend strings | `translations/<lang>.json` + `t('key')` / `data-i18n` |
| Auth / CORS / demo mode | `api/lib/security.php`, `api/lib/demo.php` |
| Database schema / migrations | `api/database.php` (`initializeDB`, `migrateDB`) |
| Logging | `api/logger.php` (`EverLog`), client logs in `data/logs/` |
| Version / asset stamp | `scripts/bump-version.sh`, `sw.js` CACHE, `?v=` in `index.html` |
| Code navigation | `docs/INDEX-app-js.md`, `docs/INDEX-api-index.md`, `docs/INDEX-actions.md`, `docs/CODEBASE-MAP.md` |

## Anti-patterns to avoid

- Reading whole giant files to find one function — use the indexes / `grep -n`.
- Building HTML with string concatenation + `innerHTML` and inline `onclick` with
  un-escaped data. Prefer the existing `escapeHtml`.
- One undefined element in a `showPage()` helper stops the page (e.g. `_setScanMode()` runs
  before `initScanner()`; keep the body inside `_setScanModeInner()`).
- A missing `}` does not fail — it nests. After JS edits, run the syntax + contract checks.
- Writing to `.env` without escaping values (comment/quote/newline safe).

## See also

- `docs/CODEBASE-MAP.md` — deep architecture, DB schema, data files, action catalog.
- `docs/ROADMAP.md` — the product-facing roadmap and the issues open for grabs (#290).
- `docs/OPTIMIZATION-BACKLOG.md` — prioritized bugs, perf, CI, technical debt.
- `docs/ARCHITECTURE.md`, `docs/CORPORATE-UI.md`, `docs/wiki/`, `SECURITY.md`, `CONTRIBUTING.md`.
- `.clinerules` — the working rules loaded by Cline (dev→prod workflow, git, token discipline).
- `.clineignore` — documents what an agent should not read (not enforced by Cline 4.1.30).

> Audit / review notes are **internal working documents**: they live in the git-ignored
> `todo/` folder and are never pushed — this repository is public and everything
> committed must be in English.
