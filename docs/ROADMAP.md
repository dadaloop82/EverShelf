# 🗺️ EverShelf roadmap

Where the project is going, what is already done, and — most importantly — **what you
can pick up today**. Every item links to its issue: the issue is where the design is
discussed, this page only keeps the overview honest.

> This is engineering judgement, not a promise schedule. Priorities move when a
> contributor shows up, or when a user reports something that hurts more than the
> next feature.

**How to take a task**

1. Comment on the issue (“I'd like to work on this”) so nobody duplicates the work.
2. Fork, branch from `develop` (`git checkout -b feature/whatever`), see
   [CONTRIBUTING.md](../CONTRIBUTING.md) and the
   [Contributing wiki page](wiki/Contributing.md).
3. Open a PR against `develop`. Partial work is fine — say what is missing, we finish
   it together.

👉 The standing invitation (and the short list of what needs no code at all) is pinned in
[#290 — Contributing to EverShelf](https://github.com/dadaloop82/EverShelf/issues/290).
📋 The same items, with their **status / priority / type**, live on the
[roadmap board](https://github.com/users/dadaloop82/projects/2) — useful to see what is
already claimed before you start.

Labels you will see: `good first issue` (small, self-contained, guided),
`help wanted` (we want it and have no bandwidth), `roadmap` (agreed direction, maybe
far), `feature` / `enhancement` / `bug` / `i18n` / `docs`.

---

## ✅ Shipped (so we stop re-planning it)

| Feature | Issue | Since |
|---|---|---|
| Macronutrient panel (carbs / protein / fat / kcal from Open Food Facts) | [#118](https://github.com/dadaloop82/EverShelf/issues/118) | 1.10.0 (`_renderMacrosSection`) |
| Financial waste report (€ lost this month, `wasted_value_eur`) | [#117](https://github.com/dadaloop82/EverShelf/issues/117) | 1.10.0 (`monthly_stats`) |
| Recipe favourites + portion rescaler | #123, #124 | 1.10.0 |
| Telegram bot (`/lista`, `/scadenze`) | [#102](https://github.com/dadaloop82/EverShelf/issues/102) | 1.11.3 (rest of the issue is still open) |
| AI-identified product could not reach the pantry (“Product ID required”) | [#282](https://github.com/dadaloop82/EverShelf/issues/282) | 1.11.14 |
| A scanned tomato is never the pantry's jar of passata (duplicates, AI name→category, AI unit/quantity, pantry floor) | — | 1.13.0 |
| The vocabulary is **data** (`api/vocab/<lang>.json`) — genres, brands, plurals; no product names in the code | — | 1.13.0 |
| Optional support layer — **donations only**, no advertising | — | 1.12.0 |
| SHELFY acts on the page you are on (floating 10 s confirmation, compact sheet, avatar) + “…alla spesa” intent | — | 1.29.5 |
| Editable PAO — the opening window («consigliato entro 3-6 gg») is corrected in the edit sheet and the app keeps the **average** per family + place | — | branch (`pao_overrides`, `pao_save`) |
| Quick stocktake — one article at a time on the shelf, resumable from any device | [#285](https://github.com/dadaloop82/EverShelf/issues/285) | 2.0.0 (`assets/js/audit.js`, `app_settings.audit_state`) |
| Stocktake card shows and updates the «Aperto» flag (`opened_at`) in all three ways, with the product sheet's own write | — | 2.2.46 (`_inventorySetOpened`, `_auditToggleOpened`) |
| One switch for the «no expiry» notice, instead of tapping «non serve la scadenza» on every spice | [#316](https://github.com/dadaloop82/EverShelf/issues/316) | 2.1.5 (`NO_EXPIRY_BANNER_ENABLED`) |
| Expiry alerts reach ntfy / webhook without Home Assistant enabled | [#321](https://github.com/dadaloop82/EverShelf/issues/321) | 2.1.5 (`EXPIRY_ALERT_HOUR`) |
| Freezer lifecycle — freeze / thaw with a per-category shelf life and the 48 h window | [#286](https://github.com/dadaloop82/EverShelf/issues/286) | 2.2.0 (`inventory_freeze`, `data/frozen_shelf_life.json`) |
| Actionable push — ✓ Usato / 🔥 Buttato straight from the notification | [#122](https://github.com/dadaloop82/EverShelf/issues/122) | 2.2.0 (`notification_action`, `api/lib/push_actions.php`) |
| Monthly PDF report — snapshot, consumption, waste and recorded spend | [#103](https://github.com/dadaloop82/EverShelf/issues/103) | 2.2.0 (`export_monthly_report`) |
| Health Bridge 2.0 — five tabs (Today / Diary / Charts / Control / Info), the full Health Connect biometric set, a local queue that uploads **only when EverShelf answers**, LAN-first OTA, crash + sync reports into the GitHub pipeline | — | 2.2.9 (APK 2.0.0, `evershelf-health-bridge/`) |
| Health Bridge 2.1 — **«Oggi a tavola»** on Today (eaten / daily goal / left, READ from the server through `health_bridge_summary`) and an immediate local re-read on open, so the screen never shows the previous pass's numbers | — | branch (APK 2.1.0, `health_bridge_summary`) |
| Barcode verify/update from the product sheet — «is this the right code?», and the device remembers the new one | — | 2.2.24 (`_barcodeVerifyStart`, `product_barcode_set`) |
| Built-in **Pets** category (🐾), selected by default for Open Pet Food Facts barcodes | [#349](https://github.com/dadaloop82/EverShelf/issues/349) | 2.2.41 (`animali`, `CATEGORY_ICONS`, `SHOPPING_SECTIONS`) |
| The AI identification asks for the pack's barcode and links it to the article it creates | — | 2.2.27 (`_aiBarcodeAskHtml`, `_aiBarcodeAttach`) |
| A recipe moved from the chat to the ricette keeps the chat's own ingredient list; the chat has no «Usa» strip | — | 2.2.24 (`recipeParseChatIngredients`, `verbatim`) |
| Weekly visual meal planner — 7-day lunch/dinner grid, per-cell pantry verdict, one-tap missing → shopping, Mealie + Tandoor read-only import | [#283](https://github.com/dadaloop82/EverShelf/issues/283) | 2.3.0 (`planner_week`, `planner_save`, `planner_add_missing`, `api/lib/meal_planner.php`) |
| Household nutrition profiles for the AI chef — members, allergies/diets/kcal targets, tonight's diners, prompt + hard validator, recipe provenance | [#287](https://github.com/dadaloop82/EverShelf/issues/287) | 2.3.0 (`household_members_save`, `api/lib/household.php`) |
| Scale quantity cues — soft approaching / reached / exceeded notes while weighing a recipe ingredient, with a persistent on/off switch | [#369](https://github.com/dadaloop82/EverShelf/issues/369) | 2.3.7 (`SCALE_CUES_ENABLED`, `_scaleCueUpdate`, `scripts/check-scale-cues.mjs`) |
| OpenCode AI provider — OpenCode Go subscription pool or Console, OpenAI-compatible gateway with client session header | [#373](https://github.com/dadaloop82/EverShelf/issues/373) | 2.3.13 (`AI_PROVIDER=opencode`, `OPENCODE_API_KEY`) |

## 🔜 Next (agreed, waiting for hands)

> 🧪 **Under evaluation:** a standalone Android app (no self-hosted server, local SQLite DB,
> full EverShelf parity, built and updated automatically from this repository). Analysis and
> work plan: [ANDROID-STANDALONE-APP.md](ANDROID-STANDALONE-APP.md). Join the discussion in
> [#365](https://github.com/dadaloop82/EverShelf/discussions/365).

Ordered by value ÷ effort as we see it today; the effort tag is a rough guess for
someone who already knows this codebase (S ≤ a weekend, M ≤ a few evenings, L = a
small project).

### 1. Receipt ingestion — one photo instead of 20 scans · **M–L**
Issue: [#114](https://github.com/dadaloop82/EverShelf/issues/114) (extended design in the
comments — prices, review table, no auto-write).

Grocy makes you scan item by item on the way home; a receipt has 15–30 lines. Point
the camera at the receipt, get an editable review list, confirm once.

* Reuses what exists: Gemini/OpenAI vision, the scan screen's frame capture,
  `inventory_add`, the internal shopping list.
* The new part: a `/parse_receipt` prompt returning `[{name, qty, unit, price}]`, a
  review table (remove / fix rows), and price capture into the existing price cache.
* **Never** write straight to the pantry: the review step is the feature, not a
  detail. Unreadable lines are dropped, not invented.

### 2. Weekly visual meal planner (+ external recipe books) · **M**
Issue: [#283](https://github.com/dadaloop82/EverShelf/issues/283) — ✅ **shipped in 2.3.0**
(see the Shipped table above: `planner_week` / `planner_add_missing`, local + Mealie + read-only
Tandoor picker).

### 3. Parent / child products (umbrella + aliases) · **M**
Issue: [#284](https://github.com/dadaloop82/EverShelf/issues/284)
Buying a different brand should not fragment the pantry: “Spaghetti” is the parent,
Barilla / Rummo / De Cecco are children with their own barcode.

* New `parent_product_id` (or an alias table) + a second barcode slot.
* Stock, use and shopping then roll up to the parent, while the title keeps the
  brand the household actually bought.
* Migration + one merge helper; must not break `normalizeProductName()` duplicate
  detection or the `kind` / `shopping_name` split.

### 4. Household nutrition profiles for the AI chef · **M**
Issue: [#287](https://github.com/dadaloop82/EverShelf/issues/287) — ✅ **shipped in 2.3.0**
(see the Shipped table above: `api/lib/household.php`, enforced twice — prompt and answer).

### 5. Thermal label printing (ESC/POS + Brother) · **M** (ESC/POS **S**)
Issue: [#288](https://github.com/dadaloop82/EverShelf/issues/288)
For meal prep and portions pulled out of the freezer: one tap on the kiosk prints a
sticker with the name, the date and a QR code that later deducts that portion.

* The QR encoder already ships in `api/lib/qr.php` (ISO/IEC 18004), so no new
  dependency; the label is composed server-side and sent to the printer.
* ESC/POS over TCP 9100 is the easy half; Brother QL needs raster commands and is the
  long half — the two can ship separately.
* Scanning the printed QR resolves the product + portion and calls the existing use
  action.

### 6. Multi-store and inflation tracking · **M–L**
Issue: [#289](https://github.com/dadaloop82/EverShelf/issues/289)
Instead of only estimating a replacement cost: know what *you* paid, where.

* Add a store dimension to purchases (name, optional location) and keep a price
  history per product × store.
* Then two answers become possible: “this basket costs less at X”, and “this product
  went up 18 % since March”.
* Builds on `shopping_price_cache.json`, `PRICE_SOURCE` and the monthly stats, so the
  UI work is mostly charts we already know how to draw.

### 7. QR and 2D code reading in the scanner · **S–M**
Issue: [#323](https://github.com/dadaloop82/EverShelf/issues/323)
The scanner reads 1D product barcodes today (EAN/UPC, Code 39/128). QR and 2D DataMatrix
would cover what a 1D code cannot: your own printed labels (the #288 stickers), shop labels
on bulk goods, and the EU FMD DataMatrix on a medicine box — whose GS1 string the medicine
module already parses, it just never receives one, so it falls back to OCR.

* Decoding is the small half: `_SCAN_FORMATS` (the one list the native `BarcodeDetector` and
  the ZBar polyfill are built from) gains `qr_code` and, where the browser exposes it,
  `data_matrix` — ZBar reads QR, the native detector on Android reads DataMatrix too.
* The real work is the payload rule: **a QR is not a product code by default**. Pure digits →
  the normal catalogue lookup; one of our own labels → the product + portion; a URL or anything
  else → refused out loud, never digit-stripped into a bogus barcode.
* Shares its printing half with #288 (`api/lib/qr.php` already ships the encoder).

## 🧊 Parked (feature built, deliberately switched off)

* **Ad banner slot** (the dashboard one; the idle screen has no slot since its 2.0.0
  redesign) and the *keep the banners* / *both* answers. The code is in the tree, commented, with a re-enabling checklist in the
  wiki: [Support and ads](wiki/Support-and-ads.md#banner-slots-parked). EverShelf
  ships without advertising; the support dialog offers a donation or nothing.

## 💡 Wanted, needs an owner

Open issues we would happily hand over — say the word in the issue:

| Idea | Issue | Why it is a good first step |
|---|---|---|
| Public REST API v1 + outbound webhooks | [#106](https://github.com/dadaloop82/EverShelf/issues/106) | integration-facing; the outbound webhooks (HA, ntfy, generic) and the token-authenticated action API already ship, the versioned surface is what is missing |
| Geofencing: remind me near the supermarket | [#121](https://github.com/dadaloop82/EverShelf/issues/121) | client-side only, GPS never leaves the device |
| Video walkthrough for the README | [#69](https://github.com/dadaloop82/EverShelf/issues/69) | no code at all |
| A new language (translation) | [#93](https://github.com/dadaloop82/EverShelf/issues/93) | one JSON file, no setup |

## 🔭 Longer term

Collected ideas that are bigger than a feature branch (see
[OPTIMIZATION-BACKLOG.md](OPTIMIZATION-BACKLOG.md) for the technical debt side):

* real-money ledger (spend per month, per store), multi-user roles and permissions,
  multi-list UX, deeper recipe ↔ pantry matching, offline conflict resolution.
* Heavy items kept deliberately out of the near term: AGP 9 / SDK 37 migration for the
  Android apps.

---

*Something missing from this page? Open an issue with the `enhancement` label — a
well-argued idea is a contribution too.*
