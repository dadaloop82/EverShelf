# EverShelf — Cline working rules

Self-hosted **pantry manager**: PHP 8 + SQLite backend, vanilla-JS SPA/PWA.
No framework, no runtime build step. Repo root = `/var/www/html/dispensa`.

**Read `AGENTS.md` first** — it is the full working guide. This file is the short
digest that always applies. Deep architecture: `docs/CODEBASE-MAP.md`.

**Roadmap & community**: `docs/ROADMAP.md` is the product-facing plan (what is next, the
effort involved, which issues are up for grabs; the pinned issue #290 is the community
entry point). New feature work: a roadmap entry + an issue, never a code-only change.
**Advertising is parked**: the banner slots are commented out and must stay that way —
read `docs/wiki/Support-and-ads.md` before touching `SUPPORT_*` / `ADS_*`.

## 1. Never read the giant files in full

| File | Size | How to navigate |
|---|---|---|
| `assets/js/app.js` | ~46 000 lines | `docs/INDEX-app-js.md` (function → line), then a ranged read |
| `api/index.php` | ~25 100 lines | `docs/INDEX-api-index.md` |
| `index.html` | ~2 770 lines | `grep -n` for the id you need |
| `CHANGELOG.md` | ~2 280 lines | never read whole; `head` it or anchor an edit on the top heading |
| `translations/*.json` | ~130 KB each | `python3 -c` + `grep` on the key, not the whole file |

Always locate with `grep -n "functionName" file` or the indexes, then read only
that range (`start_line`/`end_line`). `.clineignore` hides generated/vendor/
runtime/binary files — if a task truly needs one, ask first.

## 2. Conventions

- **Server prompts + labels are data:** `api/prompts/<lang>.json` (six locales), read through `api/lib/prompt_pack.php` (`evershelfPromptPack/Get/Text/Fill`). Recipe/health/weather/shopping/OCR/timer strings belong there or in `api/vocab/<lang>.json` (with `assets/js/core/vocab.js` readers); never leave an Italian sentence or a single-language list in PHP/JS.

- **Language**: code, comments and docs in **English**. UI strings must never be
  hardcoded: `t('key')` in JS / `data-i18n="key"` in HTML, and the key must be
  added to **all six** locales (it, en, de, fr, es, zh). Optional UI text coming
  from PHP returns a `hint_key` (+ `hint_args`) / `tip_key` / `reasons[]`, never a
  literal string.
- **The server speaks the household's language, not a hardcoded Italian.** `evershelfEffectiveLang()`
  (`api/lib/env.php`) resolves `APP_LANG` → the request's `X-EverShelf-Lang` (sent by the PWA on
  every call) / `?lang=` / `Accept-Language` → English; `evershelfVocab()` no longer falls back to
  `it`. Every AI prompt and catalogue lookup that produces a product title or shopping name must
  resolve its language through it and include the language in any cache key: `_geminiClassifyProduct()`
  used a fixed Italian prompt and `md5(name|brand)` cache, and `barcodeResolveExternal()` asked
  `it.openfoodfacts.org?lc=it` and preferred `product_name_it`, which put Italian genres and names
  on an English household's scans (issue #346). OFF now requests the localized fields for the
  requested locale (`product_name_<lang>`, …), and `barcode_cache` / `barcode_catalog` payloads
  carry `_lang` so an old translation is not replayed after a language switch. The optional AI
  barcode fallback follows the same language.
- **The state of the HOUSE lives on the SERVER, never in `localStorage`.** A phone, a
  tablet in the kitchen and a kiosk on the wall are one household: the stocktake you left
  half-done at the fridge, the setup ledger (`setup_done` / `setup_seen`), the deleted
  places (`app_settings.deleted_locations`), a dismissed shopping row — all of it is read
  from the server, or the second device starts from scratch and the user is asked to do
  again what he already did (`evershelf_audit_resume` was the last one: a run of 195 rows
  began on the phone and a fresh browser answered «Riprendi l'inventario (195 rimasti)»
  only after the blob moved into `app_settings.audit_state`, with `GET audit_state` /
  `POST audit_state_save` / `audit_state_clear` and the TTL owned by the server).
  `localStorage` is allowed as an **offline mirror** (and for what is genuinely of that
  device: the chosen mode, a UI preference) — never as the truth.
- **The Android Health Bridge (`evershelf-health-bridge/`) uploads only when EverShelf
  ANSWERS.** Each day is stored in a local SQLite queue first, then every pass asks
  `health_bridge_hello`: a phone in the street has internet and no route to the LAN server,
  so an unreachable server is a **successful deferral** (the day waits on the phone), never a
  retry storm. Its `report_error` travels with `source=health_bridge` → its own river
  `data/logs/health-YYYY-MM-DD.log`, and with `version_guard_bypass=true` (that guard compares
  against the webapp tag while the bridge has its own version line). OTA asks the LAN server
  first (`health_bridge_update` + `releases/evershelf-health-bridge.apk`), GitHub second, and
  installs only an APK with the **same signature** and a higher `versionCode` — the workflow
  refuses to publish anything else (`Guard — the APK must update the published app in place`
  compares `releases/health-bridge-version.json` and the published APK's v2 certificate), so an
  update never asks for an uninstall. It ships the **same six locales as the webapp**
  (`values/` + `values-it|de|fr|es|zh`, 260 strings each). Its keep-alive
  foreground service is started **only from a visible screen** — Android 15 refuses a
  `dataSync` FGS from `BOOT_COMPLETED`, which is what made the old APK "close by itself".
  **And it may not live for ever**: a `dataSync` FGS has a **six-hour budget per 24 h**, and
  when it is spent Android throws `ForegroundServiceDidNotStopInTimeException` into the app and
  kills the process — mid-pass, taking the scheduled sync with it (the field install uploaded
  every 30 min until 05:21 and then stopped for eleven hours until somebody pressed
  «Sincronizza»). The service stops itself after three hours, implements `onTimeout()` and
  returns `START_NOT_STICKY`; the schedule belongs to WorkManager. **A periodic work that ends
  badly is never repeated**, so `SyncEngine.syncNow()` answers instead of throwing (the worker
  can never return `failure`), `HealthSyncWorker` always answers `success`/`retry`, and
  `SyncEngine.ensurePeriodic()` reads the real state of the unique work on every start and
  re-enqueues it when it is finished (`sync_schedule_revived`). A pass also re-reads the last
  three days the diary never got (`CATCHUP_DAYS`) and queues them, so a hole left by a dead
  process is published by the next pass. **And it also READS what only the server knows**: a
  paired phone calls `health_bridge_summary` with its own `X-Health-Token` and Today draws
  «Oggi a tavola» (eaten / daily goal / left) from the day `computeMealBudget()` gives the recipe
  generator — while `SyncEngine.readTodayLocal()` re-reads the phone on open (one Health Connect
  query, no upload) so the screen never shows the previous pass's numbers. The card hides itself
  when the server answers `enabled: false`, and a failed request keeps the last answer on screen.
- **A demo answers by DATA, and never asks.** `DEMO_MODE=true`, `?demo=1` or a `/demo`
  mount (`api/lib/demo.php`) serve `data/demo/evershelf-demo-<lang>.db`, seeded from
  `api/lib/demo_seed.json` and rebuilt once a day; `data/evershelf.db` is never opened.
  The demo's `app_settings` carry every answer the first run would ask for
  (`setup_done`, `setup_seen` at the current `askVersion` of each assistant question,
  `med_setup_done`), because a showcase interrupted by the wizard or by «💊 Farmaci in
  casa?» is a broken showcase; outside the demo the assistant keeps asking the
  undecided options at startup. `get_settings` **blanks** what the host `.env` would
  reveal (rooms, coordinates, e-mail, TTS/AI endpoints, HA, Mealie, personal prefs),
  the spend ledger is `data/demo/shopping_spend-<lang>.json`, shopping is always the
  internal list (`isShoppingBringMode()` refuses Bring!) and every GET the screens
  call must be in `evershelfDemoReadOnlyActions()`, or the demo answers it with the
  write no-op and the screen goes blank (that is how `med_status` broke the medicine
  switch).
- **Backend**: every HTTP action is one `case` in `switch ($action)` in
  `api/index.php` (+ its handler function below). Errors → `{"success":false,
  "error":"..."}` inside the existing global try/catch; never print HTML before
  JSON. Log with `EverLog::info/warn/error/debug/exception` and a
  `['event' => 'snake_case_key']` context — never `error_log`/`var_dump`.
  **Client lines: three levels, two rivers.** `remoteLog()/scanLog()/_kioskTrace()` →
  `[ts] [INFO |WARN |ERROR] [device] tag text` in `data/logs/<source>-YYYY-MM-DD.log`,
  the source declared by the client (`app` | `kiosk`, WebView lines **and** native reports
  together), because an Android WebView claims to be a phone in its User-Agent.
  `LOG_LEVEL` filters, `EVERSHELF_LOG_KEEP_DAYS` (14) rotates, `?log=debug` raises one device.
  **A `const` is a STATEMENT, not a declaration**: it is executed where it stands, so a `const`
  written next to the function that reads it but BELOW the router (`switch ($action)`, line ~900)
  does not exist yet when the handler runs — `generate_recipe_stream` answered «Errore interno del
  server · Undefined constant "RECIPE_MIN_PANTRY_INGREDIENTS" (index.php:15914)» and the household's
  recipe generation stopped working. Constants live at the TOP of the file with the others
  (`RECIPE_PANTRY_MIN_MATCH_SCORE`, `EVERSHELF_STAPLE_SHELF_DAYS`…); functions are hoisted, constants
  are not.
- **A translation that carries markup is written raw, with its VALUES escaped.** Some strings are
  HTML by design — `use.disambiguation_one_conf` («Finita `<strong>1 confezione</strong>` ({qty})»),
  `scanner.camera_error_hint` («…fotocamera.`<br>`Puoi inserire…») — so they go into `innerHTML`
  (or a template literal that lands there) and only the interpolated value is passed through
  `escapeHtml()`. Wrapping the whole translation (`escapeHtml(t('…'))`) or assigning it to
  `textContent` prints the tags to the household: the «usa / finito tutto» chooser literally read
  `<strong>1 confezione</strong>`. `scripts/i18n-audit.py` section **[5]** now fails on that pattern
  (it ignores a bare `<` such as «Peso < 10 g», and a translation whose markup is written properly).
- **Security**: new action → add it to the right allow-list in
  `api/lib/security.php` only when intended. Never trust client headers
  (`Origin`, `Referer`, `Sec-Fetch-Site`).
  **A public action authenticates itself, or it does not exist.** `gemini_usage` answered
  before the router and forgot the token (`evershelfRequireAuthForSensitive`) — check a
  pre-router branch the moment you add one. The Telegram webhook verifies the
  `X-Telegram-Bot-Api-Secret-Token` Telegram echoes back (`TELEGRAM_WEBHOOK_SECRET`) and
  **refuses to answer with no secret and no allowlist**; the Drive callback requires the
  OAuth `state` we issued (`api/lib/gdrive_state.php`: 32 random bytes, only the SHA-256 on
  disk, 10 min, single use, one flow at a time) *before* it talks to Google; `ALLOWED_HOSTS`
  is the DNS-rebinding guard (opt-in) and an install with no `API_TOKEN` now *mints* one on
  its first request (`evershelfEnsureApiToken`, `ALLOW_OPEN_LAN=true` opts out) — never let
  a token point at a URL matched by prefix (`evershelfSameOrigin`), and never hand one to a
  third party (the pairing QR is drawn by `api/lib/qr.php`, not by a public service).
- **Frontend**: plain JS, `escapeHtml()` before any `innerHTML`; no inline
  `onclick` with unescaped data; use the `api(action, payload)` wrapper (app.js
  ~line 5384).
- **UI grammar**: one emerald (`--brand-primary`) per action strip for the action
  that writes the outcome, neutral secondaries for the rest, no pastel per-button
  colours; every banner action stays inline (never behind a ⋮). A product row opens
  with `_productThumbHtml()` — whose 44×44 frame (category emoji under the picture, never
  a broken image, never an empty square) becomes the **left quarter of the card**: full
  height, clipped by the card (so the card's corners are the photo's), the picture scaled
  150% and pulled 50% left so its **centre** lands in the opaque zone (`margin-left = width
  − 100%`) and a long `mask-image` dissolving it before the first letter. The strip and the
  text gutter read **one** custom property (`--row-photo-w`), so they can never drift: shrinking
  only the padding is how the first letter ended up printed 62 px INSIDE the picture on a phone.
  Every text line reads that same gutter (`calc(--row-photo-w + 1%)`), the strip walks a
  **ladder** as the card narrows (18% → 14% → 10% → **5%**, its floor) and the kiosk band's
  40 px tile is the same variable — the sheet keeps its own 74 px (its 64 px photo is the
  lightbox target); **no photo → the category emoji takes the same strip**, same size and
  dissolve, so a list never changes shape; all cards
  are the same height (name clamped to two lines, meta to one, 62 px floor on the top
  block — skipped on the touch-tablet/kiosk band, where the action strip stays on the right
  at full width **as long as the card has room**: the band's text block carries a floor
  (`.inv-card-top` 15rem, `.alert-item-info` 11rem) and both containers `flex-wrap: wrap`, so a
  narrow card drops the strip to a second line instead of squeezing the name into «A u r e .»
  one letter per line — and below 640 px a touch window is a PHONE, not a tablet: `mobile.css`
  stacks the row like the phone card. Never a row whose article name is unreadable). The rules
  live in `assets/css/surfaces.css` next to `.product-thumb`, and
  Home and pantry share **one list grammar**: `.urgency-hub` / `.alert-section` are plain
  sections, every `.alert-item` is a card with the pantry's chrome — and the chrome is
  **tokens**: `--es-radius-card` / `--es-shadow-card` (18 px, what `elegant.css` gives
  `.inventory-item`), never `--radius` / `--shadow` (24 px); title `0.95rem` and meta
  `0.84rem` in both, and **the two facts a row is read for are the biggest things in it**:
  the stock chip `0.95rem/800` (mint pill), the date `0.9rem/800`, the same in the Home's
  badges — a 34 px action line absorbs both, so every row stays 132 px (measured 320 → 1200);
  `.alert-item-badges` has a **34 px floor**; `.alert-item + .alert-item`
  must not zero `border-top` (1 px shorter every row); the brand lives **inside** the name
  (`_alertItemHead()`), never as a flex sibling (a third line, +18 px). Every one of these
  was wrong once: the Home lists measured 149.86 / 131 / 132.86 / 120.8 / 190.8 px against
  the pantry's 132, now 132.00 × 5. **When the card is too narrow it sheds, never wraps**:
  the long labels are compact **by construction** (not by a media query) — "🕓 4gg" for the
  opened age, "⏰ Scade fra 12gg" / "⚠️ 12 gg fa" / "📅 ~3 mesi" / "✅ Stabile" for the expiry
  (the full sentence in the `title`, the exact date in the tooltip) and "📦 2 pz" for the
  stock, unit abbreviated per language
  (`dashboard.days_short`, `expiry.badge_expiring_short`) — the strip walks its ladder and
  only below 480 px does the brand go: the product name is never sacrificed. That is a
  **media query** on purpose: `container-type: inline-size` on the row collapsed the pantry rows
  in the touch-tablet band (296 px instead of 600) because that band sizes its columns by
  content.
  A **medicine** opens
  with its own drawn
  mark (`_medIconMarkup()`, `assets/img/icons/medicine.svg`), never a food emoji:
  same for the plain emoji slots (`_productCatIconHtml()`), the `badge-medical`
  badge and the place icons (`_locIconMarkup()`), where the cabinet is the pill.
- **A row opens on a tap, never on a scroll.** `_initInventoryRowSwipe()` is the one touch
  grammar of the pantry: 10 px of vertical travel means "scroll" (`INV_TAP_SLOP_Y`), a
  `pointercancel` is never a tap, and the gesture must not have moved `.inv-scroll`
  (`scrollTop`). `touch-action: pan-y` stays on the list. Only the **right** swipe exists and
  it opens the same product sheet the tap opens — no left swipe, no "Cosa vuoi fare?" chooser.
  **The tap that opens the sheet must never press a button inside it.** `pointerup` runs before
  the browser's synthetic `click`, and that click is hit-tested at the same coordinates — where
  the sheet now is: a row tapped over the sheet's «✓ Usa {qty}» primary registered a
  consumption of the default quantity all by itself («appena premo parte di default un uso di
  1 unità senza chiedermi nulla», measured: a tap at y=712 vs a primary at 689–734 → a 25 g
  `inventory_use`). Every gesture that opens a sheet arms `_guardTapClick()` (one shot, 450 ms),
  in `_initInventoryRowSwipe()` and in `_bindRowHoldOpen()`; a later tap is always the user's.
  **And a `✓ Usa` never leaves the sheet for the legacy page**: with the pantry not loaded (the
  Home is the first page) `_inventoryIdFor()` answers 0 for every row, so `quickUse()` resolves
  the row from the server and opens the SAME sheet («mi va subito in usa» was that fallback).
- **In the shopping list two gestures, two meanings.** Left (`≤ −52 px`) is **comprato**
  (`_shopRowBought`, it writes the stock), right (`≥ 52 px`) is **non lo compro**
  (`removeBringItem`, the dated dismiss). No third zone: a long right swipe used to open the
  scanner, which is why the gesture felt doubled (`markShoppingItemBought` is gone).
- **A Home row is ONE card, whichever tab it is in.** «In scadenza», «Scaduti», «Aperti» e
  «Dimenticati» are tabs of the same block: `[photo] [name + brand / place · 📦 stock · extra]
  [state badge] [✓ Usa] [⋮]`, 132 px in every list (text block 62, action line 34 — measured at
  360 / 393 / 800 px). ONE builder for the pill — `_alertStateBadge(days, { date, vacuum, cls })`,
  the compact relative verdict of «In scadenza» with `today/expiring/expiring-soon/expiring-later/
  expired` and the exact date in the tooltip — and ONE for the actions, `_rowMenuButtons(item)`
  (it also accepts the `inventory_id` shape of the forgotten endpoint). A list's own extra fact
  goes in the TEXT line via `_alertItemMeta(item, extra, { qtyText, extraTitle })`, never as a
  fourth chip: «Aperti» shows `🕓 18gg` there, «Dimenticati» its unused age. **And «e altri N…» is a
  door, never a footnote**: the block holds what does not fit above the nav in `_esPending`, and the
  note is a real `<button class="alert-more-note">` that `_expandAlertList()` turns into those very
  rows (re-bound, tap/hold work) and then removes — a `<div>` with no handler was the report «scrivi
  "e altri x.." — se premo lì dovrebbe darmi gli altri x».
- **Each banner reason wears its own soft tint.** The notice strip at the top was neutral for every
  kind, so an open yoghurt, a loss check and a prediction were the same card with different words.
  Every reason sets ONE variable (`--banner-hue`) on the banner class — `banner-opened` +
  `is-warn`/`is-critical`/`is-cook`, `banner-expired-danger/-warning/-ok`, `banner-review`,
  `banner-prediction`, `banner-anomaly`, `banner-finished`, `banner-dup-loss`, `banner-no-expiry`,
  `is-medical` — and `surfaces.css` paints one soft wash of it (12 % → 4 % over `--surface-bg`,
  24 % → 8 % in dark). The theme still owns the paper and the left rail keeps the urgency. New
  reason → a class on `#alert-banner` + one hue line; never a gradient in the theme.
- **The Home lists wait with the SHELFY skeleton, like the shopping list.** `#stock-hub` starts
  `hidden` and `_syncStockHub()` sizes it from the rows it finds — zero while the request is in
  flight — so the skeleton used to animate inside a hidden panel. `_stockHubLoading()` shows the
  block and paints `_listSkeletonHtml()` into **all three** lists, ONE panel on screen, tab counts
  blank (a «0» is a lie); `_stockHubSettled('expiring'|'opened'|'stale')` gives it back to
  `_syncStockHub()` when the last list answers (empty → hidden, error → skeleton removed,
  `_stockHubSelect()` counts `.list-loading` as content). The boot's first-paint wait is bounded by
  `_SPLASH_DATA_WAIT_MS` (2.5 s), or a slow answer hides the animation behind the splash entirely.
- **A medicine's active ingredient wraps, it is never cut.** Asked for: «capita che il principio
  attivo va fuori dallo schermo in larghezza non va bene, mettilo accapo!». A medical row
  (`.inventory-item.is-medical-row`) wraps its meta line (`white-space: normal; overflow-wrap:
  anywhere`) instead of the pantry's single ellipsised line; the sheet's `.item-detail-med-facts`
  is a wrapping flex row whose pills wrap inside themselves (`mobile.css` used to make it one
  horizontally scrollable line with a hidden scrollbar). Food rows keep their one line.
- **A product category is ONE list in seven places, and the server decides.** The closed
  category set lives in `validProductCategories()` (api/index.php) and must match the form's
  `#pf-category` in `index.html`, `CATEGORY_ICONS` / `CATEGORY_LABELS` / `CATEGORY_LOCATION` /
  `_CATEGORY_DESCRIPTIONS` / `suggestCategoryUnitQty()` / `EXPIRY_DAYS` / `_NUTR_COLORS` in
  app.js, the `SHOPPING_SECTIONS` shelf, the AI category prompt lists, `api/vocab/<lang>.json`
  `categories` (six locales), the six `translations/*.json` (`categories.<slug>` +
  `shopping_sections.<slug>`), and the data tables (`data/off_categories.json` → regenerate
  `assets/js/off_categories.generated.js`, `data/storage_actions.json`, `data/opened_shelf_life.json`,
  `api/database.php` expiry fallback, `api/lib/seasonal.php` non-food exclusion). Built-in
  **Pets** (`animali`, 🐾, «Pets»/«Animali») was added that way (issue #349), and
  `barcodeResolveExternal()` sets `category = 'animali'` on an `openpetfoodfacts` result so a
  pet-food scan preselects it.
- **The shopping list wears the SAME row as the Home.** `[photo strip] [name + brand / 📦 stock ·
  🛒 qty · 🍃 waste · 💶 price] [state] [✓] [✕]`, 132 px like the pantry: `_shopThumbHtml()` →
  `_productThumbHtml()` (same `--row-photo-w` ladder, same dissolve), `_shopRowMetaHtml()` for the
  text line (the qty stays a tap target for `_shopQtyPopover`, the price for `showPriceDetail`),
  `_shopRowStateBadge()` for the ONE pill (`.alert-item-badge` metrics, every row has one) and the
  Home's `✓` + `✕`. No coloured rail: the pill is the urgency. The padding lives on
  `.shop-row-main`, so the strip fills the card's corner. Swipe untouched (left = bought, right =
  not buying it); `_initShopRowActions` listens for `[data-act]`.
- **A medicine in the shopping list is not a tomato.** It has its own shelf (`SHOPPING_SECTIONS`
  → **💊 Medicinali**, before «Altro», chosen by `getItemSection()` through `_shopRowIsMedical()`)
  and the notice strip's indigo tint (`.shop-row.is-medical` / `.smart-item.is-medical`, gradient
  ONLY: `.shop-row` is `--bg-card`, `.smart-item` is `--es-surface-tint`, the theme owns the paper),
  while the urgency rail stays the authority on HOW urgent it is. `smartShopping()` returns
  `is_medical` and `smartShoppingCached()` refuses a payload without the `medical_sections` marker;
  a row typed by hand is matched against the pantry («Tachipirina» → «Tachipirina 1000 mg
  compresse»), never on a two-letter stub.
- **A peripheral that cannot work says why, in small red.** `_techReason()` puts the engine's own
  words (`diag.*`, six locales + the raw detail the log carries) under the sentence that already
  exists: `#capture-tech` (mic), `#scan-nocamera-tech` (camera, from `_cameraDiag` via
  `_syncScanNoCameraChrome()`) and the cooking voice card (`diag.speaker_tts`). The reasons are
  real — `SpeechRecognition` absent, kiosk WebView, permission denied, **`audio-capture`** (no
  microphone: `capture.mic_missing`), missing `getUserMedia` with `secure_context=no` (the plain-HTTP
  LAN install), no device, driver error — and `_captureSyncMicAvailability()` logs the mic state
  once per change (`[SHELFY] mic unavailable: …`), so «il tablet dice che non ha il microfono» has
  an answer in the log.
- **No camera, medicine panel: the typed AIC is the door.** `_setScanModeInner()` opens the hand
  entry at once (`medical.code_no_camera` replaces «inquadra l'etichetta») and the medicine action
  bar keeps its place, because the rescue card needs a stream that is not there. The lookup is the
  scan's own (`_medSubmitCode` → `_medConfirmRead`): same catalogue verification, same near-match
  picker, same name fallback.
- **A purchase is always dated, and its quantity must not be waste.** Every write into
  `inventory` infers the best-before date when none was typed (`inventoryInferExpiryDate()`,
  stored as an estimate, `expiry_user_set = 0`; never for a medicine) — `migrateDB` dated the
  rows already stored without one. And when the suggested quantity would outlive the food,
  `smartShopping()` attaches `waste` and the row prints the smaller amount beside it
  (`🍃 (2 pz)` + `shopping.waste_hint`), emerald and never red: nothing is lost yet.
- **The generic association is ONE family, and a purchase satisfies the row.** `products.shopping_name`
  is the family every comparison reads, and it must come from the SAME dictionary in every process:
  `evershelfEffectiveLang()` falls back to `app_settings.household_lang` (written by
  `evershelfRememberRequestLang()` from the PWA's `X-EverShelf-Lang`), because an empty `APP_LANG`
  left the cron on the English pack (no dictionary) and it derived families from the first word
  (`Fette`, `Sugo`, `Limone di siracusa`). `vocabIsPreparedSalad()` no longer reads brands (a Star
  sugo, Ponti vinegar, Rio Mare tuna were all «Insalate di riso»); `computeShoppingName()` uses
  `productKindShoppingGeneric()` also when the dictionary has no genre (`Frutta fresca Nettarine…`
  → `Nettarine`), a container answer never becomes the specific (`Pesce surgelato merluzzo…` stays
  `Pesce`), and `packaging_heads` (data) keeps the packaging word out of the family (`Tavoletta di
  cioccolato` → `Cioccolato`). `migration_shopping_family_generic_v1` repairs what the LEAD word
  proves (8 rows on the field install) and leaves a mid-title keyword alone. The list moves with
  the purchases: `internalShoppingAutoAddCritical()` asks `evershelfShoppingRowStillNeeded()` (the
  prune's predicate, so it cannot re-add what was just removed), rows carry their ask
  (`need_qty`/`need_unit`), and `shoppingHandleRestockAfterAdd()` removes a row when the purchase
  covers that ask (`shopping_list_ask_fulfilled`) even if the 30-day plan wants more.
  `internalShoppingRetitleFamilies()`/`internalShoppingNormalizeNames()` align a row to the SMART
  CACHE's family (no cache → no rename), never to a fresh `computeShoppingName($raw)` the index
  cannot find. Guard: `scripts/check-shopping-family-sync.php`.
- **A TYPED shopping name is kept whole, and the household's edit beats a catalogue merge.**
  `computeShoppingName()` is the family rule for a PRODUCT TITLE (the genre leads; last resort
  = the first significant token); `shoppingAddItemsCore()` used it for names the household
  TYPED, so «hydrogen peroxide» became «Hydrogen», «Toilet Paper» «Toilet», «Dish Soap»
  «Dish» (issue #368; in Italian «Carta igienica» → «Carta»). `shoppingTypedListName()` uses
  the vocabulary's curated phrase/keyword (or the pantry product's `shopping_name`) when there
  is one and stores the typed name whole otherwise; product titles keep the family rule.
  `mergeIncomingProductFields()` keeps the longer brand/category/notes (`pickBetterBrand`), so
  a shorter edit («Mulino Bianco» → «Barilla») was silently dropped (issue #366): the edit
  sheet and product form send `brand_user_set` / `category_user_set` / `notes_user_set` only
  when the value changed and the merge honours them. Guards:
  `scripts/check-shopping-typed-name.php`, `scripts/check-product-user-edit.php`.
- **SHELFY's handover opens a NEW chat.** `_shelfyHandOverToChat()` defaults to fresh
  (`opts.fresh !== false` → `_chatStartFresh()` + `chat_clear`): «Continua nella Chat» and the
  cooking voice used to reopen yesterday's thread. `{ fresh: false }` is the only opt-out.
  Guard: `scripts/check-shelfy-chat-fresh.mjs`.
- **The scale cues sound only forward, and the switch is a server answer.** When a recipe ingredient is
  weighed toward its amount, `_updateRecipeUseScaleCompare()` maps the reading to `far`/`near`/`ok`/`over`
  and `_scaleCueUpdate()` plays a soft WebAudio note on far→near / →ok / →over only (taking food off is
  silent, a band that sounded does not repeat until the plate is cleared, 500 ms debounce, the first
  reading is the baseline). `_recipeScaleBands()` is the ONE rule for pill colour, cue and the stability
  bar pace: `_scaleStabilityWaitMs()` → 5 s when `near`/`ok`, twice as long when `far`/`over`
  (`_startScaleStabilityWait(onStable, durationMs)`; use/add pages stay at 5 s). On/off: Settings → Bilancia → `SCALE_CUES_ENABLED` (default ON, server
  setting, six locales) — off stays off after a reload. `loadSettingsUI()` must declare
  `scaleEnabledUiEl`/`scaleUrlUiEl` BEFORE its `try`: a `const` declared after it is in TDZ and the
  swallowed ReferenceError skipped the server-merge repopulation. Guard: `scripts/check-scale-cues.mjs`.
- **The shopping family comes from the genre that LEADS the title, and a row keeps it.** «Yougurth
  fior di latte» (a spelling the vocabulary had never been taught) was filed as «Latte», because a
  genre found in the MIDDLE of a title used to win over an unknown first word: the yogurt joined
  the milk family and the list read «Latte · Esaurito» next to a fridge full of milk («mi dice che
  ho esaurito cose che ho ancora»). Three parts, one rule: the misspellings are DATA
  (`api/vocab/it.json` → `keyword_map`: `yougurth`, `yoghurt`, `yoghurth`, `merendine`, `merenda`),
  `productKindFromDictionary()` refuses a middle-of-title genre when the lead is food the
  vocabulary can place (`vocabCategoryOfName($lead) !== 'altro'`), and
  `internalShoppingRetitleFamilies()` (on every `shopping_list` READ, before the prune) renames an
  app-owned row to the family its `raw_name` belongs to now — or drops it when that family already
  has a row. Rows the household typed (no spec) are never touched. `migration_shopping_family_leading_genre_v1`
  heals the products already stored (9 rows on the field install: 2 wrong, 7 compound families such
  as «Pangrattato» left alone because `computeShoppingName()` is the judge), and
  `invalidateSmartShoppingCache()` drops the index built on the old families.
- **The shopping list must not fight itself.** Three things add or drop a row —
  `internalShoppingAutoAddCritical()` (cron), `internalShoppingPruneCovered()` (every
  `shopping_list` READ) and `bringQuickSyncProduct()` (every inventory WRITE) — and they must
  answer with ONE predicate, `evershelfShoppingRowStillNeeded()` (+ the family stock), never with
  a second copy. **No cache = no knowledge**: `shopping_remove` unlinks
  `data/smart_shopping_cache.json`, and while it was gone the read-path prune and the quick sync
  read "no cache" as "nothing is needed", deleted every app-managed row whose family was stocked
  and let the next cron put them back — «mette e toglie», 14 → 2 rows while the cron logged
  `added: 8` twice. Both now return early on an empty smart index (test the ITEMS:
  `evershelfSmartItemsIndex([])` is `['exact'=>[], 'token'=>[]]`, never `[]`), and the two events
  log `shopping_prune_covered` / `shopping_quick_sync_no_cache`. **A pack row counts PACKS**:
  `shoppingUnitIsPack()` (`conf`, `pz`, `busta`, `pacco`, `barattolo`, `confezione`, `pezzo`) is the
  one vocabulary for the daily-rate guard, the coverage rule and `SMART_PACK_REF_QTY_MAX` — without
  the `conf` branch a gram log written as `conf` (597 consumed, 86 per purchase) made «Panna da
  cucina» read `near_empty:6 · ends_in:0` with SIX packs on the shelf.
- **The plan says HOW MUCH, the trip says WHEN.** `plan_days` (`shopping_plan_days`, the
  «quantità calcolate per 30 giorni» number) is a QUANTITY horizon. It was also used as the
  urgency window, so a pantry planned for a month was told «🟠 Presto» about everything that
  would be finished within a month: 5 apples, 6 tomatoes, 6 packs of cornstarch, 500 g of
  honey, a 30-day muesli. `smartShopping()` now flags at `$signalDays` — the household's own
  trip cycle (`smartDefaultPlanDays()`, the inferred spesa rhythm), floored at 7, capped by
  the plan, 14 with no evidence — in the high-use rule, the predictive block, the buy-cycle
  block and (now one block instead of the 28/21-day staple radar) the "on the radar" one.
  A row also answers for the ARTICLE: `days_left` is `familyUsableQty / dailyRate` when the
  family holds more than the row (two tomato rows are six tomatoes, not «ends_in:5»), while
  what EXPIRES keeps the row's own number (`$daysLeftOwn`). Measured on a real pantry:
  31 → 18 suggested rows, and the six reported (avocado, tomatoes, apples, cornstarch,
  honey, muesli) are gone.
- **A family is measured AND counted.** `evershelfFamilyUsableStockQty()` (and the
  `smartShopping()` map it reads) answers twice and keeps the larger: MEASURED (packages
  expanded with `evershelfBaseQty()`: 4.5 avocados × 160 g = 720 g) and COUNTED
  (`shoppingUnitIsPack()`: packs and pieces as such). `default_quantity` on a `pz` row is
  often what ONE piece weighs, so the expanded grams left «Avocado Hass» at 0 of every unit
  while 4.5 avocados sat in the fridge, and 2 mozzarellas could not cover a 1 kg pack. The
  family is still the stored `shopping_name` and nothing wider — a title word is not proof
  (a «Muesli … e miele» box must not answer for the honey), and `productMatchesShoppingFamily()`
  accepts a generic and its own truncation («Pan» / «Pane»), because an exact comparison
  threw 23 slices of bread out of the «Pane» family.
- **«🛒 Esaurito» is a decision, and a refilled shelf ends it.** `bringAddDepletedProduct()`
  always adds when the household says "I finished it", and `evershelfSpecIsDeliberate()`
  keeps that row from every prediction. It was kept even after the same article came BACK
  into the pantry, so «Banane · 🛒 Esaurito» sat next to three bananas and «Burro · 🛒 Esaurito»
  next to a pack of butter. Both prune paths (`internalShoppingPruneCovered()` on every read,
  `internalShoppingCleanupObsolete()` in the cron) now ask `evershelfFamilyBackInStock()` —
  the family's own scale, one whole pack (or half a package for g/ml), fresh and above the
  trace threshold — and clear the row on that evidence, logging
  `shopping_finished_row_cleared`. A prediction never removes it; a shelf does.
- **«Spesa stimata» is the price of a TRIP, not of the plan.** The list's quantity is a QUANTITY
  horizon (`plan_days`, 30 days on the field pantry), and the € estimate priced it as-is — three
  retail packs or 200 g/day × 7 per line — so an 83-row list read **«ca. €344»** on the screensaver
  with 1,4 kg of coffee, 1 kg of cheese and five jars of jam inside one figure. `shoppingCapPriceQty()`
  (`api/lib/shopping_guards.php`) is the ONE cap the figure obeys: **one pack per line** (the
  product's own size when the pantry row says it, else 500 g / 1 l), one `conf`, a bag of `pz` (6) —
  and `_capPricePayloadQty()` (app.js) must mirror those exact numbers, or the Spesa page, the
  dashboard and the screensaver disagree. Measured on the field list: €201,77 → €161,13.
  **A stored figure dies with the list it was made on**: `_loadCanonicalTotalFromSession()` restores
  `_canonicalShoppingTotal` from `sessionStorage` only as a paint shortcut and drops it when the
  stored row count no longer matches the list in memory (or it is older than 30 minutes with no list
  loaded), because a stale «ca. €344» painted over a 60-row list is a lie the household cannot check.
- **A finished row is on the list, but «Urgente» is a HABIT, not a single purchase.**
  `shoppingRecalibrateUrgency()` calms the scale (red only for an *essential* at zero) so
  low-stock predictions do not read 75 × ⚡ — but it must **skip a row whose reasons carry
  `out_of_stock`**: it calmed the finished ones down to «Presto» / «A breve», and the list's
  «Urgente» pill (the household's one control for "what must I rebuy NOW") showed 4 rows out
  of 47 empty ones. A finished row is then graded in `smartShopping()` by the household's OWN
  habit: a staple (≥ 3–4 uses a month) is `critical`, something used at least monthly or
  bought twice is `high`, a one-off (bought once, used a few times) is `medium` («Pianifica»)
  — promoting every empty row shouted «⚡ Urgente» on «prodotti che ho preso una volta sola
  oppure che uso molto raramente», and a red badge that means everything means nothing. A row
  stamped `🛒 Esaurito` follows the same graded scale (`resolveShoppingListItemUrgency()`,
  never `null`, never the calmest badge), and a product never bought nor used stays in the
  suggestions. The screensaver's shopping sentence **ranks by urgency before naming** the two
  «più urgenti»: the list is ordered by when a row was added, so it used to name a forgotten
  «Previsione» (report: «prodotti che non uso nemmeno così tanto»).
- **A use is measured on the PLACE, and the write honours it.** One article can stand in
  several rows of the same place (a pack per purchase, an opened one, a leftover):
  `inventoryUseRowPlan()` splits the request across them (the resolver's pick first, then the
  rest) and `inventoryApplyUsePlan()` writes one row per pack, returning ONE merged answer —
  before it, `inventory_use` capped the request at the single row it resolved, so the recipe
  sheet said «hai 608 g» and the ledger recorded 108 g («le quantità sono diverse da quelle
  realmente disponibili»). `use_all` clears the whole place (`__all__` keeps its own branch),
  a one-row place takes the path it always took, and the recipe sheet reads the shelf the
  ingredient line was measured on (`inventory_list?include_depleted=1&for_recipe=1`).
  **The pack on the SCREEN is pinned.** The sheet the household answered sends `inventory_id`
  and `useFromInventory()` hands it to `inventoryUseRowPlan(..., $onlyRowId)` /
  `useFromInventoryCore(..., $onlyRowId)`: `resolveInventoryUseTarget()`'s "opened pack
  ANYWHERE" precedence is a default for callers that do not choose (the legacy USE page, the
  recipes, an older client) and must never overrule a choice — a use recorded from the sealed
  bag on screen was written on another room's opened pack (`location_fallback` nobody asked
  for). A pin whose pack was emptied meanwhile is dropped (`api_inventory_use_pin_stale`) and
  the precedence decides; a pin of another product is refused.
- **The safety verdict is the pill, never the door.** `getExpiredSafety()` answers "is it still
  edible" (low-risk flour/pasta/crackers: «Va bene» up to 30 days past the best-before), and
  `shouldShowExpiredBanner()` used that answer to decide whether to MENTION the row: the strip
  never drew it, `evershelfExpiryNeedsAttention()` dropped it from the HA sensor and from the
  daily digest, and the household was never told («la farina integrale bio è scaduta il 13/11 e
  non me l'hai mai detto»). Visibility = past the date (the calm `banner-expired-ok` layout
  exists for it); only a freezer inside its bonus and a vacuum pack inside
  `VACUUM_EXPIRY_EXTENSION_DAYS` are genuinely not expired. The digest also needs a door: Web
  Push is its own switch (`WEB_PUSH_ENABLED`, Settings → «Notifiche push»),
  `evershelfNotifySend()` lets it through without `NOTIFY_ENABLED`, and the cron counts it with
  `evershelfWebPushHasSubscriptions()` — a subscribed device used to receive nothing.
- **A write that dies in flight is queued, never dropped.** `api()` hands a failed write to the
  offline queue (`_queueWriteAfterNetworkFail`), so a purchase marked while the phone was
  offline survives; `_syncOfflineQueue()` replays it at boot, on `online` and when offline
  mode is left. One list (`_OFFLINE_QUEUEABLE_ACTIONS`) for both paths.
- **A write that changes an article syncs the WHOLE app, and nobody has to remember it.** `api()`
  hands every successful POST to `_afterPantryWrite()`, whose `_PANTRY_WRITE_ACTIONS` lists the
  writes that touch stock/catalogue/place/PAO; one debounced `_runAppWideSync()` (150 ms, single
  flight) then drops the read/local caches, re-reads `inventory_list` once into
  `currentInventory` + `_allInventoryCache` (what the product sheet's «Anche in», the stocktake,
  SHELFY and the shopping hint read) and repaints the list it was made in, the banner, the Home
  blocks, the active page and the Spesa badge. The 21 explicit `refreshAppDataAfterMutation()`
  calls stay as the same door (now `_scheduleAppWideSync(0)`); a refused, queued, duplicate or
  non-pantry write schedules nothing, and off the shopping page the recommendation engine never
  runs (it is the heavy pass of the page that shows it).
- **A strip that says «Sincronizzato!» carries no «Riprova».** `_paintOfflineStrip()` paints
  the orange «sei offline» state and the green «sincronizzato» one; the retry button asks the
  server again, so it belongs to the ORANGE strip only. It used to come back exactly on the
  green one: `_exitOfflineMode()` removes `body.offline-mode` (whose CSS was the only thing
  hiding it) *before* the green state is painted. `_paintOfflineStrip()` now sets
  `hidden` on `.offline-banner-retry` for `synced` (and `_renderOfflineBanner()` restores it
  for `down`), with `.offline-banner.is-synced .offline-banner-retry` as the CSS twin.
- **The stocktake answers once per LOT, never per article.** 17 groups of the same article exist in a real pantry (Amido ×3, Limone ×3, il tonno, i dadi…) and each pack has its own quantity and date, so it is its own question: «✓ C'è», «Salta», «Finito» and «Andato a male» all apply to the row the card shows (`entry.siblings` stays empty; a destructive answer writes one row). Stamping the siblings made one answer cover every batch («se segno finito un lotto e ci sono altri lotti mi segna finiti anche quelli», «confermo un lotto e mi conferma tutti quelli dello stesso tipo»): the other lots keep their stock and get their own card, and «Salta» is the one tap that leaves a lot alone. Never queue one write per pack (`inventory_use` empties one row per call); `_auditUndo()` reverts whatever the answer wrote; another SHELF stays another question.
- **The stocktake card states «Aperto» and updates it.** A food pack's `opened_at` is a fact the household knows at the shelf, so the card prints `📂 Aperto dal {date}` / `📦 Non aperto` beside the stock and the date (bold when open) and carries a switch (`_auditToggleOpened` → `_inventorySetOpened` in app.js, the SAME write the product sheet's `itemDetailToggleOpened` uses: `opened_at` + the opened estimate only while `expiry_user_set` is 0, or `opened_at_clear` + the sealed estimate). A medicine keeps `med_open` (`_auditMedOpen` asks since when: the PAO is a clock, not a flag). The «Anche in» lines and the search/assign hit facts mark an open pack (`inventory.pick_pack_opened`). `scripts/check-audit-opened.mjs` locks it.
- **A card of a row already answered says so, and is not a question.** A barcode read twice, a pack line of «Anche in» (`_auditOpenPack`) or a name picked again (`_auditSearchPick`) opens the card of a row that IS in the ledger; it used to look identical to an open one — emerald «Confermo …» and all — and pressing it counted nothing and closed the sheet, which the household reads as "the app ignored my tap". `_auditRender()` now paints `_auditAnsweredHtml(kind, at)` (mint line: the ANSWER KIND + the hour from `entry.at`) and gives the card two doors only: «↩ Cambia risposta» → `_auditReopen(id)` (reverts that answer through `_auditRevertEntry()` — shared with `_auditUndo()`, so queued/sent writes, siblings, ledger and tally are undone the same way — then puts the question back) and «Avanti →» → `_auditNext()` (the step a real answer takes, counting nothing). «Salta» and «Indietro» are hidden there: they would duplicate the forward door or undo a DIFFERENT row. `_auditOtherPacksHtml()` marks the answered packs with a mint ✓, because «Amido di mais ×3» opens three cards.
- **A barcode points at an ARTICLE, not at a package.** A product standing in several packs must never show only the one on screen: the product sheet's «Anche in» block (`_itemDetailOtherPlacesHtml`) reads the WHOLE pantry (`_allInventoryCache`, never the place the list is filtered to), one line per ROW with place, stock and expiry, the line itself opens that pack's sheet (`_itemDetailSwitchPack`) and the ✏️ edits that row; the head adds the total across the packs (`_itemDetailTotalPacksHtml`). The stocktake card lists them too (`_auditOtherPacksHtml` → `_auditOpenPack`, mode `pack`) and `_auditFinish` returns to the run instead of closing it. «6 pz» on a shelf that also holds a 30-pack is half the answer (report: i dadi di brodo).
- **A miss never sticks, and a hand-saved code is learned.** `_resolveBarcodeLookup()` used to
  store `{found:false}` in `_barcodeSessionCache` too, so a barcode that scanned as unknown kept
  answering «not found» for the whole session even after the household added the product with
  that code by hand (issue #348); only a HIT is remembered now (the server keeps its own
  30-minute negative cache in `barcode_cache`). `submitProduct()` teaches the same resolve table
  after a successful save (`_barcodeRememberProduct`), forgets the previous code when it changed
  or was cleared (`_barcodeForgetCode`), and remembers the owner on `barcode_already_used`.
- **The stocktake's barcode camera reads through the SAME resolver, without the scan page's
  cancellable slot.** `_auditScanHit()` calls `_resolveBarcodeLookup(code)` with no `op`; the
  resolver must accept a missing `op` (no `op.controller`, no `_scanLookup !== op` guard) and
  still cache the hit — treating `op` as mandatory made the stocktake answer «codice non
  riconosciuto» for every fresh code while the home scanner (which passes an `op`) read it fine.
  A remembered resolve is a PRODUCT (`_auditAssignPick` passes `{ id: productId, … }`;
  `_barcodeRememberProduct` normalises an inventory row's `product_id`), never the inventory row,
  and the persisted key (`evershelf_barcode_resolve_v2`) drops rows written by the old path.
  `scripts/check-audit-scan.mjs` locks it next to `scripts/check-scan-cancel.mjs`.
- **A barcode is provable from the sheet, and the answer is remembered.** The product sheet states
  `products.barcode` beside a neutral «📷 Verifica» (`_itemDetailBarcodeHtml` →
  `_barcodeVerifyStart`): the scanner reopens on that ONE article (`#page-scan.is-barcode-verify`,
  a notice with the name and the stored code, the ordinary action bar hidden) and
  `onBarcodeDetected()` hands the read to `_barcodeVerifyHandle()`. The comparison uses the same
  GTIN variants as the server (`_barcodeCandidates()` ↔ `barcodeLookupCandidates()`): same code →
  «✓ Il barcode è corretto» and no write; different → `product_barcode_set` (that one field, never
  `product_save`) and this device remembers it (`_barcodeApplyNewCode`: pantry caches patched, the
  OLD code forgotten, the new one in the resolve table) so the next scan of that pack opens this
  article; a code another article owns is refused (`barcode_already_used`) and named instead of
  merging two articles. Leaving the scan page ends the job (`showPage`), and an answer arriving
  afterwards never reopens the sheet. A medicine has no door — its number is the AIC the catalogue
  verified — and the demo hides it, because the demo refuses writes.
  **And an AI identification ASKS for the code**: the card that shows what the model recognised
  carries one quiet question («Questo prodotto ha un codice a barre?», `_aiBarcodeAskHtml`) because
  an AI reading knows the pack, not its number — the article used to arrive with no barcode at all.
  «📷 Sì, scansionalo» parks the card (`_aiMatchPanelPause()` keeps the draft and the candidates:
  the read IS the answer) and arms the SAME one-code box (`_syncBarcodeVerifyUi()` paints
  `_barcodeVerifyTarget` and `_aiBarcodeWaiting()` alike), the read returns into the card
  (`_aiBarcodeAccept`), and `_aiBarcodeAttach()` writes it on the article the moment it EXISTS —
  called by `_openAiSavedProduct()` and `_selectAiProductCandidate()`, always through
  `product_barcode_set` (never `product_save`, the merge point), refusing a code another article
  owns, keeping a DIFFERENT code the article already states (that is «Verifica barcode»'s job) and
  teaching this device's resolve table, so the next scan of that pack opens it. `No` keeps the card
  quiet, the typed code is the door of a device without a camera, and leaving the scan page ends the
  identification.
  **A notice never kills the decode loop**: `onBarcodeDetected()` either navigates or calls
  `resumeScanner()`, because the read that reaches it has ALREADY stopped the loop that confirmed
  it. The food panel's medicine cross-hint («Questo è un codice farmaco…») returned with the loop
  dead, so after ONE such notice nothing was read again — a normal pack included — until the page
  was left and re-entered («non mi riconosce più i prodotti normali»); and it asked the schema
  whether the read was PACKAGING, where Italy's Laetus rule (`^[0-9A-Z]{4,8}$`) matches every
  **EAN-8**, so a small pack's own barcode was announced as a drug. It resumes the scanner, asks
  only for a real DRUG number (`_medNationalCode`), checks `_localRowForBarcode()` first (a held
  code is a PRODUCT) and hides itself on the first food barcode.
  **«Prodotto non trovato» is ONE answer**: a code no catalogue knows stays in frame, so it was
  re-confirmed on every frame — a vibration and the same toast many times a second («mi continua a
  vibrare e dire che non trova»). `_scanReportNotFound()` stamps it (`SCAN_NOT_FOUND_COOLDOWN_MS`
  3 s), `_scheduleScanResume()` brings the decoder back ONCE through a timer (never by restarting
  the loop on the same frame, which reads it again in milliseconds), a read inside the window is
  dropped in silence, and the toast carries **🔄 Riprova** (`t('btn.retry')`, 6 s) which clears the
  stamp and asks again at once. The timer never restarts a camera a sheet, the AI card, the
  one-code box or a shopping modal owns (`_spesaScanUiBlocked()` included).
  **And the camera never stays under a sheet**: `_finishBarcodeResolved()` calls `_scanStepAside()`
  before it paints the product sheet (or the «Quale confezione?» chooser) — the `scan` entries are
  dropped from `_pageHistory` and the page that opened the scanner comes back, so the household
  never sees a stopped, black viewport above the sheet («il popup della fotocamera sotto si deve
  chiudere»). A spesa / shopping trip (`fastPath`) keeps its camera: there the camera IS the page.
  **A scan opens the OPENED pack first, and asks when it cannot tell.** A barcode scanned on an
  article held in two rooms used to open the sheet on the row the list returned first — often the
  sealed bag in the pantry while the opened one sat in the fridge — and «✓ Usa» could land on a
  third row. `_packPickOrder()` / `_inventoryRowsForProduct()` (app.js) order every pack the way a
  shelf is read (opened first, oldest open first, then the place the pantry has open, then the
  nearest date) and `_inventoryRowForProduct()` / `_inventoryIdFor()` both use it; when the choice
  is genuinely ambiguous — several rooms with none opened, two opened packs — `_scanPackNeedsChoice()`
  asks «Quale confezione?» (`_showScanPackChoice()`: place, opened mark, date, stock, one line per
  pack, the line opens that pack's sheet), while one pack / one opened pack / one shelf stays a
  single tap. The sheet then pins its row (`inventory_use` with `inventory_id`) — see «A use is
  measured on the PLACE».
- **One discard sheet.** `openWasteSheet()` → `_showWasteRecordModal()` (quantity + the four
  reasons) is every "Butta": row, banner, swipe, action page. A medicine keeps its short
  confirm. Never re-add `showThrowForm()` / `throwAll` / `throwPartial`.
- **A notification button is a door, and it writes like the app.** `notification_action` is a
  public action (a service worker has no page and no API token) that authenticates itself with
  the HMAC token the notification carries (`api/lib/push_actions.php`: one row, one action, 12 h)
  and writes through `useFromInventoryCore()` — never a second ledger path. The inbox the worker
  reads (`webpush_inbox`) is public too and authenticates with a per-device token minted at
  subscription (`webpush_subscriptions.inbox_hash`, SHA-256 only). One to three rows → one
  notification each with ✓ Usato / 🔥 Buttato; more → the aggregate line. Since the worker is
  killed between events, the token lives in the Cache API (the page posts it after subscribe).
- **The month has ONE set of numbers.** `monthlyStatsData()` feeds both `monthly_stats` and the
  printable report (`export_monthly_report` → `api/lib/monthly_report.php`); never recompute
  consumption/waste/€ for the PDF, or the two screens will disagree. The report is print-first
  HTML (no PDF library), the `<title>` names the file, and every word comes from
  `translations/*.json` through `evershelfTr()`.
- **Freezing changes the DATE, not a reader's mind.** `inventory_freeze` writes the frozen
  best-before into `expiry_date` (today + the category's days from
  `data/frozen_shelf_life.json`) and keeps the old one in `pre_frozen_expiry`; `inventory_thaw`
  gives back the sooner of now+48 h (`EVERSHELF_THAW_DAYS`) and a still-future original. Because
  the date lives in the column everyone already reads, dashboard, ICS feed and cron cannot drift
  — and a genre whose category table says `freeze: false` never shows the button. A medicine is
  refused server-side.
- **The shelf wins over the guess.** The anomaly banner's primary is `confirmBannerAnomaly`
  (`✓ Confermo {inv_qty}`: it writes nothing, the ledger figure is a guess), and dry staples
  (`evershelfIsDurableStaple`, ≥ 180 days sealed) raise no predictive notice at all.
- **A drink past its drinking window is an ingredient.** When the PAO table declares
  `cook_after` (the wine family, 10 days) the summary carries `cook_only` + `cook_hint_key`:
  the opened strip leads with the emerald **🍳 Usa per cucinare**, **🗑️ Butta** stays inline
  as a neutral secondary, the drinking window is not printed and the row drops below a really
  spoiled one (`_bannerPriority` 1400+). Recommending the bin on 126 ml of white wine is the
  opposite of what a pantry is for. The same table carries each family's `icon` (🍷/🍺/🥃) →
  `pao.icon` / the pantry's `family_icon` / `_productFamilyIcon()`: a wine is never 🥤.
- **A medicine may stand in the alert strip, and it is never a food surface.** Its clock is the
  PAO printed on the pack (`med_pao_days`, which `_openedPao()` asks FIRST — the food table
  would lend a vial 20-45 days; `0` on tablets raises no clock at all), the card wears
  `is-medical` (an indigo tint over `var(--surface-bg)`, light + dark) while the rail and the
  title keep saying how urgent it is, the limit is ONE number (`medical.banner_opened_limit`,
  «da usare entro 1 gg dall'apertura», never the «1-1 gg» of a monodose vial), and the strip has
  no 🍳 and the ⋮ no «✓ Segna come ancora buono»: you do not cook a drug, and how long an open
  pack stays usable is printed on the box. **A single-dose form has no period after opening**
  (`data/medical_pao.json` → 0 for `fiala` / `monodose` / `flaconcino` / `siringa preriempita`):
  the container is used in one go and the pantry's row is the BOX, so a 6-dose pack of glycerol
  («6 CONTENITORI MONODOSE», 4 pz left, printed date 2028) read «da usare entro 1 gg
  dall'apertura» and a sealed box was declared expired; `migration_med_pao_single_dose_v1`
  re-derives the stored `1` (only that exact value, and only where the form now says 0).
- **A genre is never a CLASS.** The title prefix comes from the dictionary and, only when that
  misses, from one AI word — and an AI word must be a genre: «Integratore alimentare»,
  «Parafarmaco», «Dispositivo medico» are **classes** and live in the vocab's
  `umbrella_labels` (data), which `productKindIsPlausibleGenre()` refuses (exact and as the head
  of a longer phrase) and `productKindStripUmbrellaCategoryPrefix()` strips. The AI's answer is
  validated **before** it is cached: it used to be stored, so the signature cache replayed
  «Integratore alimentare» for every supplement and titled a box of glycerol «Integratore
  alimentare glicerolo CARLO ERBA» (`products.kind` = the class).
  `migration_strip_kind_class_prefix_v1` healed the titles already written (3 on the field
  install), and `data/product_kind_cache.json` had the poisoned entries removed.
- **A recipe nobody can cook is not a recipe.** The generator asks WHICH engine the household
  wants («✨ Genera con l'AI» / «📚 Prendi dal ricettario», `#recipe-engine-choice`), and the
  choice travels as `recipe_source` in the payload (`recipeRequestedSource()` in
  `api/lib/mealie.php`): with `RECIPE_SOURCE=auto` the ricettario answered every request before
  the AI, so a household with Mealie configured stopped getting generated recipes altogether.
  The ricettario may only propose a dish the shelves carry — `mealieRecipePantryCoverage()`
  counts the ingredients that are not free staples (water/salt/pepper/oil) and
  `mealiePickRecipe()` refuses one that leaves more than `MEALIE_RECIPE_MAX_MISSING` (default
  **0**) in the shop, logging `mealie_pick` / `mealie_pick_no_match` with the names it lacked
  (measured on the field pantry: 2 of 27 recipes cookable, 25 refused — «mi propone ricette senza
  senso con ingredienti che non ho»). The AI side is scrubbed by `recipeEnforcePantryOnly()` anyway,
  and a result that loses its ingredients — fewer than `RECIPE_MIN_PANTRY_INGREDIENTS` (2) left —
  is refused with `error_not_cookable` instead of rendered. The sheet says where the dish came
  from (`recipes.source_ai` / `recipes.source_mealie`) and, for the ricettario, that every
  ingredient is on a shelf (`recipes.coverage_all`). Never a silent engine switch: no match in the
  book comes back with the question again, not with an AI recipe.
- **The Mealie recipe book is translated and opens on the whole library.** `assets/js/recipes/catalog.js`
  and `detail.js` call `root.t('key')` with **literal keys** (no `tr(key, fallback)` helper: the
  i18n audit could not see those keys, 25 of 30 were missing and the screen spoke English). The
  catalogue opens on `coverage: 'all'` sorted by best match, not on `cookable` (an empty list
  whenever the pantry could not cover a dish); the chips read «Hai tutto / Con alternative / Manca
  1 ingrediente / Mancano 2 ingredienti / Tutte». Mealie's default «new recipe» stub (placeholder step + «1 Cup Flour») is flagged (`recipeCatalogStepsLookPlaceholder`), badged «⚠️ Senza contenuto» and sorted last; the index syncs hourly (cron) and on stale `synced_at`; `pantry_food_matches` needs ONE row per `food_norm` (two spellings of a name crashed the refresh with UNIQUE). One emoji per label: never an emoji literal before a `t('key')` whose translation starts with one. Guards: `scripts/check-mealie-catalog-i18n.mjs`, `scripts/check-double-emoji.mjs`.
- **A Mealie ingredient is its parsed FOOD, and free staples are multilingual data.**
  `mealieNormalizeRecipe()` read `title` (a section heading) / `display` (the whole line, «2
  tablespoons curry powder») because Mealie has no `name` key on an ingredient, so the pantry
  matcher demanded words like «tablespoons» and almost no recipe linked: 2.5 % of 17,000 lines on
  the field install against ~15 % with `food.name` (issue #335). It now prefers
  `mealieLinkedName($ing['food'])` for `name` and keeps `display` as `raw` (fallback: display/note
  for unparsed ingredients); `mealieRecipeFromCacheEntry()` re-normalizes cached recipes from their
  stored raw payload so existing caches heal without a sync. `recipeIsFreeStaple()` was an
  Italian-only regex: the words live in `api/vocab/<lang>.json` → `recipe_free_staples` (six
  locales) and `evershelfVocabAllTerms()` reads every shipped vocabulary, because a recipe can be
  English while the UI is Italian. It is anchored to the first token and allows up to two trailing
  qualifiers («sale grosso», «olive oil»), so «salt» is skipped while «Salt free seafood seasoning»
  is not; `recipeIsWeakFoodToken()` reads the same all-language list.
- **A line Mealie never parsed is cleaned to its FOOD word, or the pantry says «Manca» about food it has.**
  `food` is null whenever Mealie's own parser could not read the line (244 in the field library:
  «200 ml Latte di Montagna (Mila)», «1 cucchiaino Olio extra vergine di oliva dalla quercia»,
  «10 g Burro: (fuso) + q.b. …»), and the whole line became the ingredient name, so
  `recipeScorePantryMatch()` scored 0 against the shelf that HELD the product.
  `mealieIngredientLineName()` (api/lib/mealie.php) takes the measure out with
  `recipeChatParseIngredientLine()` and the notes with `recipeIngredientCleanName()`; the
  normalizer AND `mealieIndexExtractFoodName()` use it (names 244 → 10, cookable 0 → 1,
  one-away 43 → 44, every remaining miss real). Lock: `scripts/check-mealie-catalog.php`.
  And the recipe sheet takes/picks a photo: «📷 Scatta o carica una foto» → hidden
  `<input type="file" accept="image/*">` (NO `capture`: camera or gallery) →
  `uploadRecipeImage()` POSTs multipart to `mealie_recipe_image` (slug + image, CSRF +
  `apiAuthHeaders()`) → `mealieUpdateRecipeImage()` PUTs Mealie `/api/recipes/{slug}/image`
  (`image` + `extension`) and the router re-upserts the indexed row with the new token.
  Lock: `scripts/check-mealie-recipe-photo.mjs`.
- **An ingredient's NAME never carries the reply's commentary.** A recipe transferred from the
  chat stores the reply's OWN list (`chat_to_recipe`, `verbatim: true`), and the parser used to
  keep its remarks inside the name — `"Riso Ribes (o Basmati"`, `"Spinaci surgelati: (circa 3-4
  cubetti"`, `"uova fresche: 2 uova *(scadono tra 3 giorni!"` — so the pantry matcher could link
  none of them and the sheet answered «non in dispensa» about food on the shelf («mi crea ricette
  sì con prodotti che ho ma poi non li posso usare»; measured: 7 of 9 rows). The LABEL before the
  colon is the name (`recipeIngredientSplitLabel()` / `recipeIngredientCleanName()` in
  `api/lib/recipe_ingredient_name.php`, shared with `migration_recipe_ingredient_names_v1`), the
  servings/cupboard lines («per 2 persone», «Da casa: olio, sale e pepe») are not products, and
  the matcher compares TOKENS through the vocabulary's number forms (`recipeTokensMatch()` in PHP,
  `_recipeIngredientMatchScore()` in the browser over `core/vocab.js`): «Spinaci» finds «Spinacio
  in cubetti surgelati», «Aglio» finds «Aglio rosso», while «10 uova fresche» no longer scores on
  «Lievito fresco» for sharing «fresco».
- **A medicine is not a second app.** Its edit sheet wears the food sheet's shell
  (`edit-inventory-modal`: same header with the photo, `.edit-section-label` sections, the
  stepper + unit select, `.edit-form-actions` Annulla/Salva) — the `is-medical-edit` compaction
  went with the old markup — and its stocktake card («uno alla volta») carries the **bold AIC
  and then the CATEGORY** (`_auditMedCategoryOrIngredientHtml`: «🔖 A002039055 · Primo
  soccorso»), never the AIFA active ingredient («CLORTETRACICLINA CLORIDRATO»): at the shelf the
  household reads what the box is FOR, and a hand-added box with no category falls back to the
  ingredient. **The unit is editable** (pz / g / ml; `conf` is not offered — the pack is
  `#edit-med-pack`) and sits right under «Confezione», beside the stepper; g and ml carry the
  same **`~`** the row badge shows («~g» / «~ml»), because a medicine is not weighed to the
  gram. **The PAO table is multilingual by DATA** (`data/medical_pao.json` v3): every rule's
  `match` is a `lang => [words]` map and `medicalPaoRules()` flattens **all six languages
  together**, because the NAME comes from the catalogue (AIFA is Italian, openFDA is English)
  while the UI language may be another one; matching is **whole-word and accent-folded**
  (`medicalPaoWordMatches()` / `medicalPaoFoldText()`: «comprime» finds «comprimé», «gel» no
  longer fires on «Angelini») and a `*` marks a compound (`*saft` → «Hustensaft», `*salbe`,
  `*tabletten`), which is how German writes its forms. **«Aperta da» answers
  with what was chosen**: `medical.opened_expiry_days` / `opened_no_pao_days` («Aperto da 14 gg:
  scade il …»), because the toast said «Aperto oggi» whatever the answer was.
- **A medicine row gives up its images and symbols before its name.** Below 768 px the cabinet's
  rows drop the drawn form mark (the row's «image»), the badge glyphs (🕓/🛡️/⚠️ — the words stay:
  «8gg», «Scade fra 12gg») and the *empty* ☆, and `--row-photo-w: 0` hands the strip's width back
  to the text: the name goes from 260 to 311 px at 393 (measured), the actions (✓ Usa, ⋮) stay,
  and a favourite medicine keeps its ★ (state, not decoration). The favourite control then lives
  in the medicine edit sheet's header (`_medToggleFavFromSheet`), so a phone never loses it.
  Food rows are untouched: it is `@media (max-width: 767px)` + `.is-medical-row`, in
  `mobile.css`.
  Food keeps its two thresholds, printed once when a
  table declares the same day twice (`dashboard.banner_opened_limit_flat`).
- **The opening window is editable, and it learns from the household.** The pantry edit sheet
  carries «consigliato entro \_[warn] → [critical] gg\_» (`pao_get` / `pao_save` / `pao_reset`,
  `api/lib/pao_overrides.php`, table `pao_observations`): one row per product × family × place,
  and the value the pantry then uses is the **AVERAGE** of the corrections for that family in
  that place (`paoAverageMap()` → `openedShelfLifeThresholds()`), never the last tap — a single
  correction nudges the category instead of rewriting it. No observation → the data table
  (`data/opened_shelf_life.json`) answers exactly as before; «↺ Riporta ai valori consigliati»
  clears the family. The hint says where the number came from («suggerito dall'app» vs «media
  delle tue N correzioni»), because a value nobody can explain is a value nobody trusts.
- **A `conf` row has two units.** A pack sold in g/ml (`_packMeasure()` from
  `default_quantity` + `package_unit`) is consumed by the pack **and** by its own
  measure: the product sheet carries the `Confezioni | ml` switch
  (`_itemDetailPackSwitchHtml` / `_itemDetailSetEntryUnit`), the scale applies to it
  (`_scaleApplyToItemDetail` writes the fraction of the pack), and a number typed in
  the wrong unit is understood, never clamped (`250` in a 1 l "Confezioni" field is
  250 ml, not "ho finito tutte e 12"). `_captureQtyFor` converts a dictated amount
  through the same pack.
- **An opened pack has a place.** A partial use creates a pack of its own, so the sheet (and
  the legacy USE page, and the recipe flow) **always asks** where it went (`_showMovePrompt`):
  the presumed answer is the product's habit and then its **genre**
  (`_preferredMoveChoice`, product key `id|from`, genre key `kind:cat|from`), and the control
  carrying it drains with the seconds printed — **the clock IS the confidence**
  (`_moveHistoryConfidence` from the last five choices × the source: the product's own habit, the
  genre at 0.55, nothing at 0 → `_movePromptSeconds` maps it linearly to **6…20 s**: 4× the same
  place = 6 s, one sample ≈ 9 s, a genre ≈ 10-13 s, no history = 20 s and the pack stays where it
  was) — and any touch cancels the clock. The floor was 2 s, and that is not a question but a
  flash: with the habits the app had taught itself almost every product sat on it and the
  household reported «non mi chiede più dove metto il resto». **A clock that runs out is not an
  answer either**: `fromClock` keeps `_recordMoveLocChoice()` silent, or the app's own presumption
  became the "habit" that shortens the next question (361 learned places on the field install).
  Never apply a move in silence: `showMoveAfterUseModal(..., { stayPut: true })` from the product
  sheet keeps the household on the pantry instead of jumping to the dashboard.
  **"Se è finito è finito":** the question belongs to a portion that really stays on the
  shelf, so `_movePromptHasPortion(remaining, unit)` refuses it when nothing is left (`0`),
  when the leftover is a trace the pantry itself already calls finished
  (`isInventoryDepleted`), and when a `pz` row still holds whole pieces — no pack was opened,
  and "la confezione aperta" about three eggs is a lie (a half piece still asks). A skipped
  question never strands the caller: `landing` is honoured and both move contexts are cleared.
- **A `pz` row is judged by the FRACTION of a piece, never by `default_quantity`**: on a `pz` row
  that number is often the pack's WEIGHT (Pan Bauletto `pz` with 400 made **20 pieces** read as
  «0.05 of a pack → opened» and **5 pieces** as «sealed», the two answers the wrong way round).
  «Opened» is `opened_at`, or half a piece / half a package; only `g`/`kg`/`ml`/`l` compare
  against `default_quantity`. And using PART of a perishable `pz` row stamps `opened_at` in
  `useFromInventoryCore` (the bag of sliced bread really is open) — the 9999 sentinel (salt,
  sugar, a detergent) never is, and **loose produce never is either**: `frutta`/`verdura` sold
  by the piece are not a package (an apple is not «aperta», «che non sia ovviamente frutta e
  verdura»), while a bag sold by weight and a `conf` bag of salad still open.
  `migrateOpenPartialUseV1()` (api/database.php) applied the same rule to the rows already
  stored: it clears the guessed `opened_at` of loose produce and stamps the packs that can only
  exist after a partial use (`conf`/piece fraction, weight that is not a multiple of its own
  package), dated at the FIRST real consumption of the row's life — never «now», and it never
  touches `expiry_date`.
- **The product sheet leads with the package.** Its head is a 64×64 thumbnail (12 px radius)
  that opens the photo **full screen** (`openProductImageLightbox` → `#image-lightbox`, Esc or a
  tap outside closes it), then the title, then the **brand on its own line** (`.item-detail-brand`)
  — never `Pan Bauletto (Mulino Bianco)` flattened into one grey sentence. The edit sheet shares
  the grammar: `.modal-content` body at `85vh` that scrolls, 20 px padding, 14 px between groups
  and 6 px under a label.
- **A voice turn has a clock.** `CAPTURE_TIMEOUT_MS` (15 s) with a status line that says what it
  is doing (`capture.thinking_step_2` / `_3`), then the fallback card: the transcript quoted back,
  the emerald **💬 Continua nella Chat** (`_shelfyHandOverToChat()` writes it into `#chat-input`
  and sends it) and a neutral **🔄 Riprova a voce**. A late answer is dropped by `_captureTurnId`,
  so no sheet ever opens behind the card, and "non ho capito" shows the same two ways forward.
- **A sentence SHELFY did not map is not one it "understood".** The card used to open with
  «Ho capito: «{text}» — ma il comando non è andato a buon fine» over a message saying it did
  not: it now asks the ONE question that is true — `capture.fallback_ai` («Non riesco a capire
  la richiesta: posso passare il tuo messaggio a un agente AI?») with the emerald chat door, or,
  with no provider (`_chatAgentAvailable()`: `_geminiAvailable` and not a demo),
  `capture.fallback_no_ai` («Mi dispiace, ma non riesco a capire la tua richiesta») and **no chat
  button**. A command it DID understand but could not complete (`capture.no_product`) keeps the
  quote (`capture.fallback_lead`): `_captureNotUnderstood()` passes its reason and the card tests
  it. **A door nobody can open is hidden** — the retry appears only where
  `_captureRecognizerCtor()` answers (no kiosk `display: none` any more: the wall has a native
  recogniser since kiosk 1.7.39), and `.capture-fallback-actions button[hidden]` keeps it.
- **In cooking mode the microphone starts OFF.** `startCookingMode()` never arms the recogniser
  (`_cookingVoiceAuto = false`): the 5 s auto-start was a chime over the recipe for a mic nobody
  asked for. A card on the 🎤 says, at every open, what it does and that it is off, and it fades
  after **5 s**; only the tap turns listening on (`_cookingVoiceCommand`, `aria-pressed`), a
  second tap mutes, and closing the recipe resets it. After a command it re-arms once the step's
  TTS is done.
- **The pantry filter has ONE place control.** The macro pills (Food | pharmacy) + the room menu
  (`_locFoodMenuToggle`) — a **fixed** layer placed by `_locFoodMenuPlace()`: inside the
  horizontally scrolling `.location-tabs` an absolute panel is clipped and the tap reads as "il
  dropdown non si apre". No second row of place chips. Grouping is a separate, quiet switch
  (`Categoria | Posizione`, `_inventoryGroupBy` → `renderGroupedByLocation()`): it **reorders** the
  rows, it never filters, and it hides itself while one place is open.
- **No swipe in the Home.** The dashboard rows open on tap/hold (`_bindRowHoldOpen`); the
  horizontal swipe lives only in the pantry list (`_initInventoryRowSwipe`), where nothing scrolls
  sideways. A card that already carries `✓ Usa` does not need a gesture.
- **The settings page is a control panel, and it has NO Save button.** Six sections
  (`SETTINGS_GROUPS`: general, cooking, ai, medical, alerts, system) in a rail — a sticky 212 px
  sidebar on a monitor, a swipeable pill strip on a phone — with the open section's topics as
  chips; `_syncSettingsTabsVisibility(group)` is the ONE visibility rule (the section switch and
  `_syncSettingsGroupForTab()` both call it: skipping it on a fresh boot is what left all 18
  chips of 18 tabs on screen). Above the rail, never behind a tab, the **four essentials**
  (`_renderSettingsEssentials()`: masked token + reveal/copy, pairing code, last backup +
  «Backup adesso», version). **Every control writes itself**: `_initSettingsAutosave()` is a
  delegated listener on `#page-settings` (checkbox/select at once, a field 700 ms after the last
  keystroke) and the saver is the nearest `data-autosave="fn"` on the card or panel
  (`saveNotifySettings`, `saveHaSettings`, `saveCalendarSettings`, `saveTelegramSettings`,
  `saveWebPushSettings`, `saveHealthProfileFromSettings`), `data-autosave="none"` for a module
  that already persists itself (EverShelf Med), else `saveSettings()` — which is ONE write at a
  time and returns whether the server accepted it. `#settings-savebar` is the receipt
  (pending/saving/saved/error), never a button, and it must never say «Salvato» on a refusal.
  Long guides belong in a dialog (`#ca-help-overlay`), not in a panel; the search registry is
  generated by `scripts/gen-settings-schema.php`, so every panel keeps `class="settings-panel"`
  + `id="tab-…"`.
- **A procedure is not a setting.** The quick stocktake has no global switch: the banner sits in
  the pantry on the place you opened (`_auditStartFromBanner()` starts the wizard on those rows)
  and Settings keep only its pace (`AUDIT_MODE_BATCH_SIZE`). A settings row with a stepper is ONE
  line — label + hint left, `[−] N [+]` right (`.settings-stepper-row`), never a control alone on
  a half-empty row. In the whole-house view the stocktake button does not exist: there is no shelf.
  Its card is ONE primary — the whole question: `Confermi {qty} in {place} che scade il {date}?`
  (`_auditFitConfirm()` measures it and falls back to `Confermi {qty}?`) — + a neutral 2×2 +
  «Salta», and the progress
  bar fills on the card you are LOOKING at: no sentence repeated, no purple, no alarm colours —
  the ONE red is the confirm of «Finito»/«Andato a male», which empty the shelf and therefore ASK
  FIRST (`_auditPendingAnswer`): the question replaces the answers in place (red «Sì…» + neutral
  «Annulla»), because `_showDestructiveConfirm` would sit BEHIND this sheet and auto-confirms after
  5 s — the opposite of asking («se premo su Finito non mi chiede nessuna conferma»). The pending
  answer carries the row id, so another card can never confirm it.
  **Three ways, one card, one ledger.** `_auditMode` (persisted under `evershelf_audit_mode`) switches
  between «Uno alla volta» (the app proposes, `_auditScopesBodyHtml` + `_auditBegin`), «Ti dico io»
  (`_auditSearchBodyHtml`: a name in, `_auditSearchMatches` over the pantry ROWS — `here` first,
  `elsewhere` after) and «Scansiona» (`_auditScanStart` opens the stocktake's OWN camera INSIDE the panel
  (`_auditScanLiveHtml`, a framed box in the sheet's body — never a full-screen takeover: the tabs
  and the tally stay on screen, the ✕ on the picture turns the camera off, and the 🔄 on the other
  corner flips front ↔ rear via `_auditScanFlip()` → `_auditScanStreamStart()`: it writes the
  shared `camera_facing` setting and re-asks only the stream — `flipCamera()` restarts the
  shopping scanner and `_auditScanStart()` would drop the proposed run), independent of the
  shopping scanner, sharing only the decoder and the catalogue lookup). **The three ways are TABS, drawn in EVERY view** (`_auditModeSwitchHtml`: the sheets, the card of the run, a card opened by name or by barcode, the picker of an unreadable code), labelled «Uno per uno» / «Ti dico io» / «Codice a barre». **On a narrow phone the tabs are three ICONS**: below 480 px
  the CSS drops `.audit-mode-label`, the glyph grows to 25.6 px inside a 52 px tap target and the
  three labels survive in `title`/`aria-label` — «Uno alla volta» / «Ti dico io» / «Scansiona»
  (and the longer German) cannot share one line three ways, and a switch whose words wrap pushes
  the card down. **ONE progress bar, and it never comes and goes** (`_auditProgress` →
  `_auditProgressHtml`): `total` is the rows the run is ABOUT and `done` the ones the session
  answered (the same ledger the scope list counts), and it is painted by the three mode sheets, by
  EVERY card — a card opened by name or by barcode is a run of ONE for the wizard, and its own
  counter read «1 di 1» on every box and never moved — by the panel of an unreadable code and by
  the camera (`#audit-scan-progress`), with the breakdown beside the count («40 di 206 · ✓ 33»).
  The scope is **pinned** (`_auditScopePinned`, released by `_auditStop`): reading the pantry's own
  filter mid-run moved the ledger to another shelf and a session for a new scope starts at zero
  («✓ 4» became «✓ 1» and never moved again), and `_auditAdoptRunCounts` never replaces a session
  that has answers. The three answer the SAME question about the same shelf, so they
  share `_auditSession` (counts + answered + the propose run's `order`/`index`): a card opened by
  name (`_auditSearchPick`) or by barcode (`_auditScanCard`) counts in the same tally, «Riepilogo»
  (`_auditShowSummary` → `_auditRenderSummary`) reads that ledger from any sheet, «↩ Torna alla card»
  (`_auditResumeCard` → `_auditSessionView`) resumes the run exactly where it stopped, and «Fatto»
  ends it (`_auditEndSession`). `_auditFinish` returns to the sheet of the way the answer came in.
  The camera hands over through `_auditScanHit(code)` → `_resolveBarcodeLookup()` and it takes ONLY
  a product with usable stock (that row is the stocktake's question, preferring the row of the place
  being inventoried, `_auditScanCard`) — looked up by `product_id` and then by the article's NAME
  (`_auditRowForProduct`), because one article can live in two `products` rows and the scan of a tin
  standing in the pantry answered «Tonno ai semi di girasole non c'è nell'inventario». Anything the
  app cannot place — an unknown code OR a known one with no stock — does NOT stop on a toast: the
  camera closes and the picker of «Ti dico io» opens (`_auditAssignView`, the name already in the
  field when it is known), and a pick whose `product_barcode_set` is refused
  (`barcode_already_used`) still opens the card of the row that was picked. The ✕ or Esc close it and
  `visibilitychange` releases the stream, so it never outlives the sheet. The second mode is
  about what is really on a
  shelf: a depleted row and a product the app knows with no stock anywhere are **never listed**,
  and the place the stocktake is about (`_auditScopeKey`: the run's scope → the pantry's open place
  → the last one, kept in `evershelf_audit_scope`) comes FIRST under its own heading. Each hit
  opens with the place mark — ✓ `audit.mark_here` / ✕ `audit.mark_elsewhere` — carries the CARD's
  own two facts on two lines (`_auditHitFactsHtml`, the same helper the barcode picker uses: the
  place + the stock, then the date with its own mark, both bold at `0.95rem/800` against the
  `0.82rem` of the line around them, expired in red) and the action on
  the right answers the same question: the emerald **✓ C'è** (`_auditSearchQuickThere`, the "there"
  answer with no card) for a row that belongs here, a neutral **Sposta qui**
  (`_auditSearchMoveHere` → `inventory_update { location }`, then the live caches + `loadInventory`)
  for one that does not. **Below 520 px the action is one icon** («✓ C'è», «↪ Sposta qui»,
  «🔗 È questo», the words in `title` + `aria-label`, a 44 px tap target): with the label the pill
  ate ~110 px and the text column fell to 123 px on a 393 px phone, where the place printed UNDER
  the pill. The place and the stock are two nowrap groups (`.audit-hit-seg`, ellipsis) that may
  wrap between each other, so a long place name never slides under the action. **A scan never walks
  into another shelf**: a row the ledger puts in ANOTHER place is a QUESTION (`_auditElsewhereView`
  — «Sposta qui» / «No, lascia dov'è», eyebrow = the place being inventoried, the session/pin
  untouched), never a silent jump to that shelf's card; the same guard covers the ✕ rows of the
  search list (`_auditSearchPick`), and only an explicit pick on a line that prints its place (the
  barcode picker) opens that row's card. The BRAND sits on
  the line under the product name (`_auditHitTitleHtml`, one line, tail ellipsised; a product with
  no brand omits it). An unknown name
  still offers `audit.search_create`
  (`_auditSearchCreate`). A one-question card is never a resumable run of its own — its answer
  lands in the session, and what resumes is the propose run it belongs to — and the three TABS at the top of
  every view are the only switch (they keep the run), so the card carries no duplicate way in.
- **A place is deletable only when empty — and the server decides.** `POST location_delete`
  (`locationDeleteAction`) removes a built-in too (`app_settings.deleted_locations`, subtracted by
  `validInventoryLocations()`), refuses a place with usable stock (`in_use`) and refuses to leave
  zero places (`last_place`). Never trust the client's cache here.
  `mergeIncomingProductFields()` in `api/index.php` + `api/lib/product_kind.php`.
  Never add a second dictionary or write a title elsewhere.
- **A title carries no HTML entities.** `productTitleDecodeEntities()` (inside
  `productTitleCapitalize()`, the one title choke point) decodes *repeatedly*
  (`&amp;quot;` → `&quot;` → `"`), the client's `decodeHtmlEntities()` does the same,
  and `migrateDB` repairs rows already stored escaped
  (`migration_decode_title_entities_v1`) — so neither the pantry, the history nor a
  toast can print `&quot;`.
- **Red is only for losing stock.** `_showDestructiveConfirm(title, msg, fn, label,
  { tone: 'positive' })` paints an emerald confirm and **no countdown** when the
  action puts stock back (undoing a consumption); red + countdown stays for
  throw / finish / take-stock-away.
- **SHELFY acts where the user stands.** A captured sentence never navigates to the
  legacy `#page-use`: `_shelfyRunConsume()` closes the sheet and shows the floating
  `.shelfy-confirm` card (avatar, “Registro {qty} di {name}”, a 10 s emerald bar
  draining right→left, Modifica / ✕ Annulla). The empty bar writes `inventory_use`;
  Modifica opens the compact product sheet (`showItemDetail(invId, productId, qty)`);
  “ho finito …” opens that same sheet with its slide-to-confirm. `_shelfyArmButton()`
  prints the remaining seconds in `.shelfy-arm-count`, so every countdown is visible.
  One voice turn is a visible state machine (`_capturePhase()`): listening (levels + bars)
  → «Sto elaborando…» with the ring turned into a spinner the instant the sentence closes
  (silence deadline 1,4 s, so the screen is never still for seconds), and the `[Esegui]`
  field lives behind a neutral «Preferisco scrivere» link, never in the voice view.
- **The chat has no «Usa» buttons, and a recipe transferred from it keeps ITS OWN ingredients.**
  The strip was removed on request («togli "usa" dalla chat toglilo proprio»): a reply is READ, not
  operated. `formatChatReply()` only formats markup and the one door a recipe reply keeps is
  «📥 Trasferisci alle ricette» (`chatTransferToRecipes`). The transfer used to hand the whole reply
  to the model and ask it to rebuild the recipe, so the ingredient list was a SECOND interpretation
  of text that already had one — products the reply never named (the prompt asked for "that exact
  pantry name", so «zucchine» became «Zucchine grigliate surgelate»), lines dropped, quantities
  clamped to the stock. `recipeParseChatIngredients()` (api/index.php) now reads the «Ingredienti»
  section deterministically (bullets/numbering/bold, `Nome: 200 g`, `200 g di nome`, `2 uova`, `½`,
  `1/2`, `80-90 g`, `q.b.`, group headings skipped, six languages, the inline `Ingredienti: a, b, c`)
  and that list REPLACES the model's, which only shapes title/servings/times/steps around it.
  `recipePostProcessGenerated(..., ['keep_unlinked' => true, 'preserve_names' => true,
  'clamp_qty' => false])` links it to the shelves without renaming, deleting or shrinking anything,
  and `recipeChatRestoreQtyText()` puts the chat's own wording back (`qty_number` stays in the
  pantry unit, which is what «Usa» needs). Every row is marked `verbatim`, and the BROWSER honours
  it too: `enrichRecipeIngredientsStock()` links without renaming and never applies the per-serving
  cap, `_normalizeRecipeIngQtyNumber()` / `_computeRecipeIngStockHint()` leave `qty` alone, and
  `renderRecipe()` PRINTS an unlinked row (plain, «non in dispensa») — hiding it was the other half
  of «mancano». `chat_to_recipe_ok` logs `from_text` / `from_ai` / `kept`, so «gli ingredienti sono
  sbagliati» can be checked instead of guessed.
- **Two versions in the header, one rule for space.** `.header-version` stays a **bare semver**
  (`reportError()` reads it as the app version); the kiosk APK version lives in
  `#header-kiosk-version` ("kiosk 1.7.26"), from `_kioskBridge.getAppVersion()`. `_paintKioskVersion()`
  shows both only when the row fits, then drops the kiosk label, then `#header-branch` (a work-in-progress
  build only: `bump-version.sh` fills it on a feature branch and clears it on `main`/`develop`, and
  `:empty` hides it), then **the
  name ENTIRELY** (`is-name-hidden`: logo + app version — never a clipped "E…", which is what a
  phone showed while `.header-title` could not shrink for want of `min-width: 0`). At least the app
  version is always readable. Re-measured on resize and after the translations; never append anything
  to `.header-version`.
- **A reload names its author.** Self-reloads go through `_reloadPage('why')` (logs `[RELOAD] …`
  first); a `pagehide` handler posts `[PAGEHIDE] reload:<why>` or `[PAGEHIDE] unload` with
  `fetch(…, {keepalive:true})`. `unload` with no `reload:` line means something OUTSIDE the page
  reloaded it (kiosk ↻, watchdog, new Activity).
- **The camera stream shows only the barcode box.** `#scanner-viewport` carries **one** overlay,
  `.scan-lock-box`, placed where a code was really read and holding still; the moving line, the
  particle cloud (its 180 ms pixel scout is a no-op now), the pulse, the dots, the lookup
  spinner, the live digits, the ✓ flash, the corner brackets and the `2×` badge are gone. The
  status text and the torch/flip/shopping controls live **under** the picture
  (`.scan-below-bar`), never on top of the feed.
- **An AI identification is never interrupted.** A barcode read during a turn used to call
  `onBarcodeDetected()` → `_resetAiFallbackForNewScan()`, bump `_aiVisualGen` and make the answer
  "stale". Now both AI paths `pauseScanner()` for the whole turn, `onBarcodeDetected()` drops a
  read while `_numOcrRunning || _aiBarcodeVisualRunning`, and the scanner resumes when the turn
  ends without opening anything.
- **A kiosk update is downloaded by the APP, never by `DownloadManager`.** `DownloadManager`
  validates HTTPS against the **system** trust store (a LAN install is self-signed) and waits for a
  network Android calls "internet" — a LAN-only tablet has none: the request sat `PENDING` and the
  banner said «scaricamento in corso» forever, with not one byte in the server log. `triggerApkDownload()`
  now uses `openTrustedConnection()`, writes into the app's own folder, puts the progress on the
  same banner and reports a failure (`install_download_failed`) instead of hanging.
- **On a kiosk the microphone comes from the APP, never from the WebView.** `_isKioskDevice()`
  (`_kioskBridge` or `html.is-kiosk`) used to disable SHELFY's voice there, because Android's
  `webkitSpeechRecognition` opens the microphone through the WebChromeClient and needs a
  permission surface — and a pinned (lock-task) Activity cannot bring one to the front: Android
  recreated the Activity and the wall read it as "tapping SHELFY restarts the app" (v1.31.1). The
  APK now carries a native `SpeechRecognizer` (kiosk 1.7.39, `startVoice`/`stopVoice`/
  `cancelVoice`/`speechSupported` on the bridge → `window._kioskVoiceEvent`), and
  `_captureRecognizerCtor()` returns a Web-Speech-shaped shim over it, so the turn is the same
  code on a phone and on the wall; an APK without those methods keeps
  `capture.kiosk_no_voice`. The **keyboard** stays closed on a kiosk: focusing a field opens the
  soft keyboard, which relayouts an immersive page and ends in a recreated Activity —
  `_captureShowType()` refuses, hides «Preferisco scrivere», `_openCaptureSheetInner()` never
  focuses, and the example phrases stay one tap away. The kiosk manifest declares **every**
  `configChanges` and `KioskActivity.onConfigurationChanged()` re-applies immersive mode, so
  nothing can recreate it.
- **SHELFY has a face**: `assets/img/shelfy/shelfy-avatar{,-192,-96}.png` (transparent
  PNG, in the `sw.js` shell) — the centre of the bottom nav, the capture sheet head,
  the intro hero, the confirm card and the foot of the splash (under the open-data
  line). Never swap it for a food emoji.
- **The sheet is cheap to paint, and opening it can never take the app down.** The sonar
  ring is a `transform`/`opacity` animation on `.capture-mic-wrap::before/::after` — never an
  animated `box-shadow` (that repaints a blurred shadow every frame and is what a low-end
  kiosk WebView kills, which reads as "the app restarted"). The level loop
  (`_captureMeterPulseStart`) stops when the sheet is off screen or the page is hidden, and
  `_openCaptureSheet()` is a guard around `_openCaptureSheetInner()`: a throw closes the sheet,
  logs `shelfy-open-failed` and says `capture.open_failed` instead of leaving a half-built
  overlay. A kiosk never auto-focuses the typing field (no system keyboard over a wall tablet).
- **The idle clocks bring the Home back, and a search never outlives the moment.** `_resetAutoHomeTimer()`
  is armed by the same `pointerdown`/`pointermove`/`keydown`/`scroll`/`touchstart` listener as the
  screensaver and returns to the dashboard after `AUTO_HOME_MS` (2 min) — except that while the pantry
  is narrowed by a word it is `AUTO_HOME_SEARCH_MS` (**1 min**), and `_triggerAutoHome()` drops that
  search first (`_clearInventorySearchSilently()`, no focus: a kiosk must never open a keyboard). A
  word nobody remembers is a dead end — the shelf looks empty or wrong on the next visit — which is
  why «quando cerco un prodotto e non faccio nulla per un minuto» must end on the Home with the whole
  pantry. Never skip the guards: shopping, the in-store scan/add flows, cooking mode, the idle screen
  and any open overlay (`_visibleOverlays()`) are the household USING the app, and `_noteVoiceActivity()`
  re-arms the clock because talking never touches the screen.
- **The idle screen is a dashboard, not a clock with a fact.** Its views live in
  `assets/js/screensaver.js` (`meal`/`alerts`/`nutrition`/`fact`), each read from the
  household's data and each returning `null` when it has nothing to say — a card is never
  painted empty, the rotation walks to the next. A **tap flips the card** (it must not close
  the screen: a brush on the wall would take the clock away), swipe left/right does the same,
  a **swipe up** or **«Sblocca»** unlocks, and `initInactivityWatcher` **returns early** while
  the screen is up instead of dismissing it. **It starts ALWAYS after the timeout, on any page and with any sheet open — the ONE exception is cooking mode** (`_screensaverBlockedPage`), which clears the pending clock on entry and re-arms it when the recipe closes; the cameras are stopped while it is up. Settings under Aspetto: `SCREENSAVER_VIEWS` +
  `SCREENSAVER_INTERVAL`. `_ssNextFrame()` keeps a `setTimeout` fallback: a hidden wall never
  calls `requestAnimationFrame`, and a card stuck at opacity 0 is a blank screen.
  **Portrait has its own scale** (`@media (orientation: portrait)` in `style.css`): the sizes are tuned on the
  width of a landscape screen, so upright the clock, the type, the rows and the rings step up and the card
  becomes a full-width panel with a `min-height` — never a slip of paper in a black field.
  **A phone is not a small tablet** (below 460 px): one scale smaller and `justify-content: flex-start` on the card — a
  flex column centred on content TALLER than its box pushes the first block above the top edge, where no scroll reaches it.
  The meal card proposes a recipe the household ALREADY cooked («fatta N giorni fa · ti era piaciuta?», thumbs →
  `recipes_rate`), never the slot of the day.
- **«Hai tutti gli ingredienti» is a CLAIM, and it is printed only when it was verified.** The
  archive is judged against a shelf snapshot (`_recipeLiveProductIds`, dropped by
  `refreshAppDataAfterMutation()`), and `_recipeArchiveMissingInfo()` answers THREE things:
  `missing` (linked ingredients whose row is gone), `unknown` (no link and not a free
  staple — water/salt/pepper/oil) and `checked` (was there a snapshot at all). The screensaver's
  meal card prints ✅ only on `allInPantry` (`checked && pantry > 0 && missing === 0 &&
  unknown.length === 0`) and **`_ssPickRecipe()` refuses anything that is not `allInPantry`**: a
  dish with one gone ingredient used to stay on the wall with a ⚠️ beside it, which the household
  reads as «mi parla ancora di ricette con ingredienti che non ho» (a «pizza margherita con pizza
  alta regina» whose pizza is finished). No fully-cookable recipe → the rotation walks to the next
  view, it does not apologise over a dish. The old check required a NUMERIC `qty_number` as well as
  the link, so every «q.b.» or «80-90 g» ingredient was skipped in silence: with the sugar finished,
  «Maxi-Pancake al Forno» still read «✅ Hai tutti gli ingredienti» (measured: old rule
  `missing 0`, new `missing 1`).
- **A recipe that lost an ingredient REMEMBERS it.** `recipeEnforcePantryOnly()` deletes every
  ingredient the pantry cannot link, and `recipeAttachShoppingSuggestions()` records that list
  **always** (a fact about the dish, not a shopping preference). `_recipeArchiveMissingInfo()`
  counts those rows as missing (`scrubbed`), so `allInPantry` is false and the screensaver refuses
  the dish — it used to propose a «pizza margherita» whose pizza had been deleted, and opening it
  showed nothing missing. A suggestion bought since stops counting (`_recipePantryHasName()`: every
  token on ONE live product name, so «Pizza alta regina» never covers «Pizza margherita»), the live
  shelf uses `isInventoryDepleted()` (a trace is not stock), `mealieRecipePantryCoverage()` uses
  `recipeScorePantryMatch()` — the matcher that actually links the ingredients — and the sheet
  prints `recipes.missing_scrubbed`.
- **Tablet/kiosk CSS is opt-in**: `assets/css/tablet.css` activates on `html.is-kiosk`
  / `html.is-touch-tablet` (set by `_markDeviceChrome()`), never on `min-width` alone —
  a desktop monitor keeps the base styles.
- **DB schema/migrations**: `api/database.php` (`initializeDB`, `migrateDB`).
- **Style**: follow the surrounding code, 4-space indent, docblock + comment
  style already in use; keep comments explanatory, not decorative.

## 3. Version / asset / i18n hygiene

- Version lives in **5 places** → always run `scripts/bump-version.sh X.Y.Z`
  (`index.html` badges, `manifest.json`, `sw.js` CACHE, `app.js` i18n token,
  `README.md` version badge), add a top `CHANGELOG.md` entry and prepend the
  release to the README “What’s new” line.
- Edited `app.js` / `style.css` → bump the `?v=` stamp in `index.html` and the
  `sw.js` CACHE name (the script above does it; the CACHE carries version + stamp
  letter and the stamp auto-increments within the same day).
- Entries with `t('key')` must be a literal, bare `t('…')` call — a helper or a
  PHP-only string is invisible to `scripts/i18n-audit.py`.

## 4. Validate before saying "done"

```bash
# syntax
find api -name '*.php' -exec php -l {} \;
node -c assets/js/app.js && node -c sw.js
for f in mcp-server/src/*.js; do node --check "$f"; done
# the only npm tree: 0 known vulnerabilities, lockfile still installable (floors in overrides)
(cd mcp-server && npm audit --audit-level=low && npm ci --dry-run --no-audit --no-fund)

# upgrade safety (before merging into main): old DB → new code, row by row
php scripts/check-upgrade-migration.php

# shopping family / purchase sync: one generic per article, retitle from the smart cache,
# auto-add + prune agree, a purchase satisfying the row's ask removes it, the migration
php scripts/check-shopping-family-sync.php

# i18n
python3 -c "import json,glob; [json.load(open(f)) for f in glob.glob('translations/*.json')]"
python3 scripts/i18n-audit.py

# settings coverage: every writable key has a control, or a documented reason
php scripts/gen-settings-schema.php --check
php scripts/check-settings-coverage.php

# after big edits, regenerate the navigation indexes
bash scripts/gen-code-index.sh
```

Run locally: `php -S 127.0.0.1:8080` → http://127.0.0.1:8080

## 5. Git

- Work on **`develop`**; CI auto-merges `develop → main` and tags the release.
- Commit prefixes used in history: `feat:`, `fix:`, `release:`, `merge:`.
- Never commit `/todo/` (internal notes), `.env`, keystores or APKs.
- Don't touch `.github/workflows/*` pushes blindly: pushing workflow files needs
  a `workflow`-scoped PAT (see `todo/0001-ci-*.patch`).

## 6. Response style for this project

- Be concise: diff-first, no restating the whole file.
- State assumptions and any file you intentionally left out of scope.
- Report the exact commands you ran and their result.
