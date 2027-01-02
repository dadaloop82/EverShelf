# 🏠 EverShelf

> Self-hosted pantry manager — inventory, barcode scan, AI recipes, less waste.

<div align="center">

**[Website](https://evershelf.site/)** · **[Demo](https://evershelf.site/demo)** · **[Wiki](https://github.com/dadaloop82/EverShelf/wiki)** · **[Changelog](CHANGELOG.md)**

[![MIT](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE) [![PHP 8+](https://img.shields.io/badge/PHP-8.2+-blue.svg)](https://www.php.net/) [![Version](https://img.shields.io/badge/version-2.8.4-brightgreen.svg)](CHANGELOG.md) [![CI](https://github.com/dadaloop82/EverShelf/actions/workflows/ci.yml/badge.svg)](https://github.com/dadaloop82/EverShelf/actions/workflows/ci.yml)

</div>

```bash
git clone https://github.com/dadaloop82/EverShelf.git && cd EverShelf
cp .env.example .env && docker compose up -d    # → http://localhost:8080
```

No framework, no runtime build step: a PHP 8 router, one SQLite file and a vanilla-JS PWA.
Everything runs on your own hardware, and nothing about your pantry leaves it.

> 🧪 **Under evaluation — standalone Android app.** We are evaluating a fully autonomous Android
> app (no self-hosted server, local SQLite database, full EverShelf parity, built and updated
> automatically from this repository on every EverShelf change). It is **not shipped yet**:
> read the detailed analysis and plan in
> [docs/ANDROID-STANDALONE-APP.md](docs/ANDROID-STANDALONE-APP.md) and join the conversation in
> [Discussion #365](https://github.com/dadaloop82/EverShelf/discussions/365) — feedback and
> testers are welcome.

---

## 🎉 EverShelf 2.x — the biggest update this project has ever had

This is not a patch release. EverShelf 2.x is the release where the app the household
actually touches was rebuilt from the inside: **every screen, every list, the settings
page, the idle screen, the medicine cabinet, the stocktake, the API and the upgrade
path** — and a demo with a real pantry in it, so you can see all of it before you
install anything.

The pantry you already have is safe: the database repairs and verifies itself on the
first request, and a second boot changes nothing. Everything you *look at* is new.

<p align="center">
  <img src="screenshots/hero-v2.gif" alt="EverShelf 2.x — Home, Pantry, Opened items, Shopping list and the product sheet" width="320">
</p>

> **Before:** eighteen settings tabs and a Save button, a clock with a canned sentence on
the wall, three different list layouts, and a demo that answered with an empty pantry.
>
> **After:** six settings sections that save themselves, a dashboard that reads your own
> data, one 132 px row in every list, a medicine cabinet that reads the pack instead of
> guessing — and a demo that opens on a real, seeded household.

| | EverShelf 1.x | EverShelf 2.x |
|---|---|---|
| **Settings** | 18 tabs in two strips, one *Save* | six sections, four essentials always visible, **no Save button** — every control writes itself |
| **Idle screen** | a big clock + a sentence from a list | four cards from your own data (a recipe you already cooked, what to eat first, charts, an idea of the day) |
| **Lists** | three different row designs | **one** 132 px row: photo strip, name + brand, stock, date, one pill, two actions |
| **Medicines** | — | opt-in cabinet, national catalogues imported locally, PAO on the pack, **no model in the loop** |
| **Stocktake** | one row at a time, one device | three ways, **one ledger**, resumable from any device |
| **AI** | Gemini only | Gemini · OpenAI · Llama · OpenCode, one provider switch |
| **Demo** | a “mock pantry” that did not exist | its own seeded database, English first, seven languages, embeddable in a page |
| **Security** | token optional | token **minted on first boot**, pairing code, single-use OAuth state, webhook secret |

---

## 📸 A look at it

| | |
|---|---|
| <img src="screenshots/dashboard-v3.webp" width="460" alt="Home dashboard"> | <img src="screenshots/pantry-v3.webp" width="460" alt="Pantry list"> |
| **Home** — what to eat first, what is opened, one strip for the month | **Pantry** — one row grammar, photo strip, state pill, stock and date |
| <img src="screenshots/opened-items-v3.webp" width="460" alt="Opened items"> | <img src="screenshots/shopping-list-v3.webp" width="460" alt="Shopping list"> |
| **Opened** — the PAO clock, with *Use it in a recipe* inline | **Shopping list** — anti-waste quantities, swipe left to buy, right to skip |
| <img src="screenshots/product-sheet-v3.webp" width="460" alt="Product sheet"> | <img src="screenshots/use-item-v3.webp" width="460" alt="Use an item"> |
| **Product sheet** — photo, brand, packs, places, opened clock | **Use** — fractions, packs and *where it goes* after opening |
| <img src="screenshots/recipes-v3.webp" width="460" alt="Recipes"> | <img src="screenshots/recipe-detail-v3.webp" width="460" alt="Recipe detail"> |
| **Recipes** — generated from what is really in the pantry | **Recipe** — ingredients checked against the shelves |
| <img src="screenshots/cooking-mode-v3.webp" width="460" alt="Cooking mode"> | <img src="screenshots/scanning-v3.webp" width="460" alt="Barcode scanner"> |
| **Cooking mode** — steps, TTS, timers, hands-free (mic off until you ask) | **Scanner** — one lock box, the controls under the picture |
| <img src="screenshots/shelfy-chat-v3.webp" width="460" alt="SHELFY assistant"> | |
| **SHELFY** — voice or text, and it acts where you stand | |

---

## 🔄 Before → After, on the same screens

<details open>
<summary><b>Home / Dashboard</b> — counters and a list became a dashboard that tells you what to do</summary>

<img src="screenshots/compare-dashboard-v3.webp" alt="Dashboard: before (1.x) and after (2.x)" width="980">

</details>

<details>
<summary><b>Pantry list</b> — 88 tiles in a grid became one readable row grammar</summary>

<img src="screenshots/compare-pantry-v3.webp" alt="Pantry list: before (1.x) and after (2.x)" width="980">

</details>

<details>
<summary><b>Shopping list</b> — its own design became the same row as the Home</summary>

<img src="screenshots/compare-shopping-list-v3.webp" alt="Shopping list: before (1.x) and after (2.x)" width="980">

</details>

<details>
<summary><b>Product sheet and editing</b> — one hierarchy, photo and brand in the head, no wall of fields</summary>

<img src="screenshots/compare-product-sheet-v3.webp" alt="Product sheet: before (1.x) and after (2.x)" width="980">

</details>

<details>
<summary><b>Use an item</b> — fractions, packs and the place the rest went</summary>

<img src="screenshots/compare-use-item-v3.webp" alt="Use an item: before (1.x) and after (2.x)" width="980">

</details>

<details>
<summary><b>Opened items</b> — a yellow card became the PAO clock with the two actions inline</summary>

<img src="screenshots/compare-opened-items-v3.webp" alt="Opened items: before (1.x) and after (2.x)" width="980">

</details>

<details>
<summary><b>Recipes and recipe detail</b> — generated from the shelves, with the pantry checked</summary>

<img src="screenshots/compare-recipes-v3.webp" alt="Recipes: before (1.x) and after (2.x)" width="980">

<img src="screenshots/compare-recipe-detail-v3.webp" alt="Recipe detail: before (1.x) and after (2.x)" width="980">

</details>

<details>
<summary><b>Cooking mode, scanner and SHELFY</b> — the kitchen surfaces</summary>

<img src="screenshots/compare-cooking-mode-v3.webp" alt="Cooking mode: before (1.x) and after (2.x)" width="980">

<img src="screenshots/compare-scanning-v3.webp" alt="Scanner: before (1.x) and after (2.x)" width="980">

<img src="screenshots/compare-shelfy-chat-v3.webp" alt="SHELFY: before (1.x) and after (2.x)" width="980">

</details>

---

<details>
<summary><b>📖 The full story — the eight changes behind 2.x</b> (click)</summary>

### 1. Settings is a control panel, not a wall of fields

Eighteen tabs in two strips became **six sections** (🏠 General · 🍳 Cooking · 🤖 AI & voice ·
💊 Medicines · 🔔 Alerts & integrations · 🔒 System) in a sticky rail on a monitor and a
swipeable strip of pills on a phone. Above the rail, always visible, the **four essentials**:
the access token (masked, reveal/copy), the pairing code, the last backup with «Backup now»,
and the version. **There is no Save button any more** — every control writes itself
(checkboxes and selects at once, text 700 ms after the last keystroke) and the sticky bar at
the bottom is a receipt: *pending → saving → saved*, or the server's refusal, which it never
dresses up as «saved». Guides that need more than a paragraph live in a dialog.

### 2. The idle screen is an ambient kitchen dashboard

The kiosk used to show a big clock and a sentence picked from a static list. It is now **one
card at a time, read from your own data**: 🍽️ the meal of the day with a real recipe from your
archive the pantry can cook *now* (expiring ingredients weigh more), ⚠️ up to three things to
eat first (opened past its window, expired, expiring — each row opens the product), 📊 the
category pie with health / variety / freshness rings and one insight from the weakest number,
💡 a dynamic idea (shopping list, saved vs wasted, weather + what expires first, medicine
cabinet, shape of the pantry). A card with nothing to say is skipped, never painted empty.
Pure black for OLED walls, a few pixels of drift every 2.5 minutes against burn-in, and a tap
flips the card — **a tap never closes it** (a brush on a wall must not take the clock away):
«Unlock», a swipe up or Esc do. It starts **always** after the timeout you set, on any page
with any sheet open; **cooking mode is the only exception** (the recipe is the session).
Portrait tablets get their own scale, not a squeezed landscape.

### 3. One row grammar for pantry, Home and shopping

`[photo strip] [name + brand / stock · qty · price] [state] [✓] [⋮]`, 132 px in every list —
the pantry, «Expiring», «Expired», «Opened», «Forgotten» and the shopping list. One builder
for the state pill, one for the actions, and the two facts a row is read for (stock and date)
are the biggest things in it. A medicine is never a food surface: it has its own drawn mark,
its own shelf in the shopping list, its own tint — and its active ingredient wraps instead of
running off the screen.

### 4. EverShelf Med — an opt-in medicine cabinet that reads, never guesses

Off by default, with its own dedicated place and a closed set of categories. A box is
identified by a printed code (Italian AIC, German PZN, US NDC…) verified against a **local
catalogue** imported from the national open data — the reader **never calls a model**, and a
code the catalogue does not know is treated as a misread, never as a new medicine. Every
country rule lives in data, so adding a country means adding a file
([docs/wiki/Medicines-Country-Schemas.md](docs/wiki/Medicines-Country-Schemas.md)).

### 5. The quick stocktake: three ways, one ledger

«One at a time» (the app proposes), «I'll tell you» (you type a name) and «Barcode» (its own
camera inside the sheet) all count in the same session, and a run started at the fridge resumes
on any device — the state lives on the server, never in one browser. One answer covers every
pack of that article in that place, so the same name is never asked twice.

### 6. Text and vocabulary are data — seven locales, enforced

Every user-facing string is a translation key in `translations/*.json` (IT · EN · DE · FR ·
ES · ZH · PT-BR) and every product word lives in `api/vocab/<lang>.json`. CI fails on a key that is
used but missing, on a generated file that no longer matches its JSON, and on vocabulary words
creeping back into the logic files.

### 7. Security and operations hardened

Every action authenticates (token + CSRF, and a *pairing code* hands the token to a new
device); an install with no token **mints one** on its first request instead of running open;
the Google Drive callback consumes a single-use `state`; the Telegram webhook compares the
secret Telegram echoes back and refuses to answer without one; `ALLOWED_HOSTS` guards against
DNS rebinding. Logs carry levels and two rivers (`app`, `kiosk`), rotate daily, and a reload
always names its author. Backups are `VACUUM INTO` files that a restore proves before
promoting them, scheduled by the container's cron.

### 8. Upgrade safety is a test, not a promise

`php scripts/check-upgrade-migration.php` builds a database with the **old** code, fills it
with realistic content and opens it with the **new** one: 48 checks prove that nothing is
lost, that the repairs are the intended ones, and that a second boot changes nothing. It is
the gate this release was developed against.

</details>

---

## 📰 What's new

<details open>
<summary><b>Recent releases</b></summary>

**v2.8.4 — SHELFY answers where you asked, and an empty shelf says it is empty.** Speaking a
question into SHELFY closed the sheet and only then read the reply aloud, so the household heard
a sentence it could not read and could not ask a second one: the answer now appears in SHELFY's
own sheet, under the question, the voice reads it, and the sheet goes back to listening — the
chat takes over only for a confirm card or a recipe. «Gratis» is no longer a budget: with the
on-device model the cost pill is hidden instead of showing a zero. And an empty pantry no longer
answers with invented products («hai i bucatini» on nothing): `chatIsPantryAsk()` refuses the
question about the shelves before the 1 B model gets a turn.

**v2.8.3 — the offline boot answers again, the APK builds again, every contract check runs on
CI.** The offline shell is precached without the `?v=` stamp while the page asks for it with one,
so an exact cache lookup missed **every** file: after a release an offline boot painted a cached
`index.html` and a blank frame behind it. `matchOffline()` now resolves the same path with the
query stripped, the two `core/` modules loaded before `app.js` (`local_ai.js`, `local_notify.js`)
and the two splash logos finally joined the shell, and `scripts/check-sw-shell.mjs` checks the
list against `index.html`, against the disk, and by running the real `sw.js` offline. The 2.8.2
APK never built: `alarmIntent()` answers `PendingIntent?` and `schedule()` handed it to
`setInexactRepeating()` — one `?: return` and a rule in `check-standalone-notify.mjs` that catches
the next one. CI gains a `contract-checks` job that runs *all* of `scripts/check-*.{mjs,php}` on
every push.

**v2.8.2 — the phone speaks, the books say zero, and the digest arrives on its own.** Five things
the household asked for on the phone. The on-device model is no longer billed with Google's price
list — the cost pill says «locale, gratis» in all seven locales. A reply shorter than six words is
read aloud and the chat sheet never opens. The standalone shell finally has a voice
(`speak`/`stopSpeech`/`isTtsReady`, the household's language, a female voice when the engine has
one), and it now drives SHELFY's tool loop itself: a worked tool call in the prompt, a parser that
reads a call written without JSON, and `chatIsRecipeAsk()` deciding from the words instead of a
flag. And the phone posts its own digest: `POST_NOTIFICATIONS` declared, an inexact 12-hour alarm
over the same rows the Home banner counts, on by default and switchable in Settings → Aspetto.

**v2.8.1 — the update is not a restart, and a sentence is not a command.** Two reports from the
phone the day after 2.8.0. Installing the update made the app say «il sistema ha chiuso l'app
(memoria o permessi)»: `PackageInstaller` replaces the app and kills the process with no
callback, and the restart ledger read that silence as a kill — it now knows the `update` end
(and `PackageManager.lastUpdateTime` silences the silent kinds after any install, while a crash
is still reported). And «Ciao come stai» was answered as a failed pantry command, with a button
offering to add «Ciao come stai» to the pantry: when a sentence carries no command word and
matches nothing on the shelves it now goes to SHELFY's chat — the phone's own model when that is
the provider — instead of the error card.

**v2.8.0 — SHELFY stops inventing products: it reads the house through tools.** On the phone the
kitchen prompt was cut in the middle (the local 1B keeps head 900 + tail 1400 characters), and
what fell into the cut was the pantry — so the answers came from memory and the household read
«mi inventa prodotti». Now the model asks for what it needs (`TOOL: {"name":"pantry_list"}`),
the server reads SQLite and hands back the shelves, and a change to the house — use from the
pantry, add a product, add to the shopping list — arrives as a **card to confirm**, never as a
done deal. An empty pantry answers «la dispensa è vuota» instead of a recipe.

**v2.7.5 — the phone says why it restarted, and a dead renderer no longer reboots it.** 2.7.4
fixed the configuration list and the report came back unchanged on an Oppo with the latest
Android: tapping SHELFY still restarted the app while the emulator was fine, and reinstalling
changed nothing. What is left — a WebView renderer the system killed, the process killed, an
exception in the shell — leaves no trace, so the shell now keeps the end of the last session in
its own preferences and the app prints it as one amber strip: «EverShelf si è riavviata: il
motore della pagina è stato chiuso dal sistema (memoria)». And a dead renderer no longer
restarts anything: the WebView is rebuilt inside the same Activity, with the PHP server, the
payload and the URL still there. SHELFY also stops probing the on-device speech API on the
phone, the newest call of its path and the one a WebView has no implementation for.

**v2.7.4 — the phone stops restarting on SHELFY, and says why a barcode found nothing.** Two
reports from the phone right after 2.7.3. Tapping SHELFY made the app restart: the standalone
shell declared only half of Android's configuration changes, so the soft keyboard that opens
over SHELFY's text field **recreated the activity** — and `onDestroy()` stops the PHP server
and destroys the WebView, i.e. a full restart from the boot screen. The list is now the wall's
(it declares every change) plus `adjustResize`. And a scanned barcode that found nothing now
prints the reason in small print under «non trovato» (`net_errno=77
world.openfoodfacts.org`) instead of the same sentence a genuinely unknown code gives: the
payload reports the transport failure and logs it, the app shows it.

**v2.7.3 — the phone can look a barcode up again, SHELFY no longer takes the app down.** The
cross-compiled PHP inside the standalone app had **no CA store**, so every HTTPS call it made
failed certificate verification: a scanned barcode answered «non trovato» for every product
that was not already in the pantry (Open Food Facts, UPCitemdb), and Gemini/weather had no
network. The payload now ships Mozilla's root bundle and the shell points curl and OpenSSL at
it. Tapping SHELFY no longer closes the app either: the shell handles a dead WebView renderer
(`onRenderProcessGone`) and stops calling `grant()` on a permission request the page has left,
and the phone's sheets no longer blur the whole dashboard behind them.

**v2.7.2 — the update stops the boot, the AI question gets asked.** In the standalone app a
newer APK now **halts** the launch instead of booting the old payload while the installer is
about to replace it (the negative answer closes the app and asks again next time), and the
question about the phone's own recipe model moved onto the shell's boot screen: capability
first, then one question, once — the payload no longer repeats it. A retry no longer
re-downloads the 38 MB update.

**v2.7.1 — the phone runs the AI itself.** In the standalone app the phone can now run a
recipe model **on its own** (Gemma 3 1B IT int4, ~530 MB, downloaded once on consent): receipts
and SHELFY then work with no internet, no API key and nothing leaving the device, and Google
Gemini stays one tap away in Settings → AI. A new number rather than 2.7.0 because the app
updates itself by `version_code`: the work landed after 2.7.0 was already published, and an APK
numbered 2.7.0 again would never have offered itself.

**v2.7.0 — the first launch explains itself, SHELFY stops
dead-ending, the settings read on a phone.** An empty pantry used to draw an empty Home: now SHELFY welcomes you with one emerald
button («scan your first product»), and the pantry and catalogue pages say «la tua dispensa è
ancora vuota» instead of «nessun prodotto nel database». SHELFY answers a command it cannot
complete with the door that makes sense — «➕ Aggiungi «mela» alla dispensa», the article form
already filled in — and «Aggiungi il latte» on a pantry that never had it offers «crea nuovo
«latte»» instead of «non è andato a buon fine». The settings page on a phone is a list, not a
card inside a card: one flat surface for the four facts, all six sections on screen, 40 px
actions. The standalone app needs **no API token** at all: the payload answers on the phone's
own loopback, the shell no longer mints one and the pair/token rows are gone from Settings.

**v2.6.3 — the standalone app stops losing its own data on update.** Purging the previous
payload walked the `data` symlink into the household's own directory, so the 2.6.1 → 2.6.2
update deleted the database and the `.env` with it: the pantry came back empty, the server
minted a new token (every write answered «unauthorized») and `.env` was rebuilt without
`APP_LANG`, so the app spoke English. The old tree is now deleted without following links
(`Files.walkFileTree`), the shell repairs the keys it owns at every boot (token, language,
donation link), the server never mints a token on a phone, the page trusts the shell's token
over a stale `localStorage` copy, and «Dona ora» opens the PayPal donation page.

**v2.6.2 — the standalone app speaks the phone's language and boots clean.** The first question
of a new install is the language (the seven EverShelf speaks, the current one pre-selected):
the shell applies it to its own screens and writes `APP_LANG` for the server, and the payload
asks the shell before its first string instead of trusting `navigator.language`. The boot no
longer opens on «3 warnings found» — `zip`, `intl` and the cron backups are server facts, not
phone ones. The donation is one «Donate now» button that opens PayPal in the browser (no QR to
scan on the phone showing it), and the app installs in place: same signing certificate, higher
`versionCode`.

**v2.6.1 — the standalone app drops the integrations that need a server.** A phone has no LAN
server to talk to: Home Assistant, notifications (ntfy, web push, Telegram), the ICS calendar, the
smart scale gateway, Mealie, the Google Drive backup, the Health Connect bridge, the Bring! mirror
and the pairing card are hidden in the interface and answered with a no-op by the router
(`EVERSHELF_STANDALONE=1`). The AI stays: provider key, recipe generation, SHELFY chat, receipt
OCR, product hints.

**v2.6.0 — the standalone app opens on an emerald splash.** No more white screen with
«Starting EverShelf…»: the boot is a branded surface with the launcher icon, the version, the
build date and the commit, the project link and five steps that fill in as it goes — start-up
requirements of the device, app update, EverShelf update, PHP engine, interface. A missing
requirement now says which one it is and offers Retry / Details instead of dying; a newer APK
is found on GitHub, its changelog shown, and the download verified (SHA-256, package name,
versionCode, signing certificate) before Android's own installer asks. The window carries the
same emerald, so even the first frame before the app exists is no longer white.

**v2.5.3 — the standalone app starts again on Android 11+.** 2.5.2 fixed the fresh-install
crash and died one step earlier: the edge-to-edge call asked the window for its insets
controller before any content view existed, which is a null pointer on API 30+ (every Android
11…15 device). Also fixed: the camera permission dialog that still opened with Settings (the
WebView rejects the permission query the guard relied on), the room filter that covered the
«Pharmacy» tab on the List page, the «already on» badge of the donation dialog, and 33
`curl_close()` deprecation notices on PHP 8.6.

**v2.5.2 — the standalone app boots, and you can leave it.** The first APK that reached a real
phone could not start at all on a fresh install (it read its port file before writing it) and,
once past that, there was no way out: the back button did nothing. Fixed, with the «Starting
EverShelf…» that stayed on top of the loaded app, an Android 15 layout that put the header under
the clock and the tab bar under the gesture bar, the missing launcher icon, the microphone
refused to SHELFY, the camera prompt that opened with Settings, OPcache really on for the
embedded PHP server, and a boot ping that could burn the rate-limit bucket the app's own
startup check needs.

**v2.5.1 — the Finish & Deduct check is green again.** The harness behind the recipe «Finish &
Deduct» screen (`scripts/check-recipe-deduct.mjs`) had stopped running after the screen was
localized: it now resolves its strings from the real English pack, the same way the app does,
so a renamed key or a dropped placeholder breaks the check instead of passing quietly. Also a
local `npm run build` no longer dirties `git status`: the minified files are dev-only.

**v2.5.0 — a product can carry your own photo.** The picture came from Open Food Facts only, so
a home-made jar or a market vegetable had none and a wrong catalogue picture could not be
changed. The product form now has **Photo**: take one or choose one, change it, remove it —
scaled down on the device to 800 px, stored in the database so the existing backups carry it.
Your photo wins: a later scan or import never replaces it, merging two rows keeps it, and
removing it brings the catalogue picture back. Contributed by [@Aeriss99](https://github.com/Aeriss99).

**v2.4.1 — the weighing cues beep like a parking sensor.** No more three fixed notes: soft low
beeps that come FASTER as the dose gets closer (every 0.9 s at the edge of the approach band,
every 0.2 s just before the target), a steady low tone while the reading is on target, a low
double thump when you go over. They follow the pour and stop by themselves when you stop — take
food back off and they simply slow down again. Settings → Bilancia → «🔔 Prova i suoni» plays the
same pattern from a real tap. Same release also closes a demo leak: `get_ics_settings` no longer
answers with the hosting instance's ICS token.

**v2.4.0 — EverShelf says hello when it opens.** Three soft rising notes (C5 → E5 → G5) when
the app opens, right as the splash lifts — no audio file: the same WebAudio notes as the cooking
timer. If the browser asks for a tap first, the chime waits up to 15 s for it. Settings → Aspetto
→ «🔊 Suono all'avvio» switches it off (or on) for the whole household, and «🔊 Prova il suono»
plays it from a real tap, so silence means the device, not the app.

**v2.3.19 — the weighing cues are heard, and you can try them.** The three quantity notes
(approaching, reached, over) were played at 0.05 gain for 80 ms — inaudible over a running tap,
and they only ever came on a settled reading. They are now twice as loud, hold longer, and
follow every reading while you pour (the X / Y box does too). Settings → Bilancia → «🔔 Prova i
suoni» plays the three notes from a real tap, so silence means the device (volume, iPhone side
switch), not the app.

**v2.3.18 — the scan says what it is doing.** No more one-word «Identificazione…»: the scan
status names the step you are waiting on — «Cerco nel catalogo locale…», «Cerco nei database
online…», «Chiedo all'AI di riconoscere il prodotto…» — and saving a barcode onto a product says
«Salvo il codice…». All seven locales.

**v2.3.17 — «where do I put it?» is asked again.** Adding a product with no place selected no
longer ends in «Quel posto non esiste più»: the picker's row pulses, a toast says you have to
choose a place, and the AI/history suggestion now resolves to a place your household really has
(a pantry renamed «Dispensa cucina» no longer comes back as an invented slug).

**v2.3.16 — spices under 20 g.** The add form no longer refuses a weight below 20 g: the
minimum for a new stock row is 1 g/ml (1 piece, ¼ pack), and the trace that counts as finished
dropped to 0.5 g/ml, so a spice jar weighed as 1 g stays in the pantry instead of vanishing.

**v2.3.15 — recipes for the number of diners you set.** `Persone predefinite = 1` is now
honoured everywhere: the SHELFY chat writes (and states) portions for one, «salva ricetta» and
«ricetta da un ingrediente» store the servings the house cooks for, and the meal planner no
longer schedules a recipe «for 2» with doubled missing ingredients.

**v2.3.14 — EverShelf speaks Brazilian Portuguese.** A seventh locale (`pt`), contributed by
@jpocabral: interface, recipe and pantry vocabulary, AI prompts, the Brazilian seasonal produce
calendar, demo data and food facts — plus Portuguese entries in the medicine charts (symptom
search, PAO per pack form) and one single table of language names on the server, so no prompt
falls back to «Italian» again.

**v2.3.13 — OpenCode as an AI provider (and PHP 8.6 barcode fix).** You can now run EverShelf's
AI on an **OpenCode Go** subscription — the same model pool as the OpenCode client — or on the
OpenCode Console, with its own Base URL / model / API key under Settings → API Keys; and a
non-food barcode no longer returns HTTP 500 on PHP 8.6.

**v2.3.12 — the shopping list follows the purchases.** One generic family per article
(`Limones` → `Limoni`, `Alcolici` → `Liquori`, `Tavolette di cioccolato` → `Cioccolato`), cron
and migrations read the household's language (not the empty English vocabulary), a brand no
longer turns a sauce into a «rice salad», and buying what a row asks takes the row off the list
even if the 30-day plan would buy more — no more rows that come and go.

**v2.3.11 — Mealie: ingredients found, recipes with a photo.** Lines Mealie never parsed are
cleaned to their food word, so «Manca» no longer appears about food standing on a shelf (244
unparsed names → 10, all real misses left); the recipe sheet takes or picks a photo and saves it
straight to Mealie.

**v2.3.10 — Mealie polish.** No more double emoji anywhere, empty Mealie stubs are labelled
«Senza contenuto» instead of pretending to be a dish, and the recipe catalogue index now stays in
sync with Mealie (89 of your recipes, not 64) with the pantry matching fixed.

**v2.3.9 — the Mealie recipe book in your language, with all your recipes.** The Mealie catalogue
and recipe sheet are fully translated (six locales), open on the whole library instead of an empty
«cookable» list, and say plainly what each filter means («Manca 1 ingrediente», not «1 Away»).

**v2.3.8 — the stability bar slows down when you are off target.** In the recipe ingredient sheet
the 5 s stability wait before auto-fill now takes twice as long when the weight is still far below
or already over the amount — it hurries when you are close, it waits when there is nothing to
confirm yet.

**v2.3.7 — soft quantity cues on the scale.** While weighing a recipe ingredient the scale now
plays a soft note as you approach the amount, a rising chime when you reach it and a lower one
when you go over — switchable in Settings → Bilancia, and a switch turned off stays off.

**v2.3.6 — a typed shopping item keeps its own words, and your brand edit is saved.** Adding
«hydrogen peroxide» (or «Carta igienica») to the shopping list no longer cuts it to its first
word; a changed brand/category/note from the edit sheet is saved even when it is shorter than
the old one; and SHELFY's «Continua nella Chat» starts a new, empty conversation.

**v2.3.5 — «Pomodori» is not the jar, and the stocktake keeps each lot.** Adding a product
whose name matches an existing article now asks whether to use that product or create a new
one (a jar wrongly called «Pomodori» no longer swallows fresh tomatoes); in the stocktake,
marking one lot as finished or spoiled no longer deletes the other lots of the same shelf.

**v2.3.4 — opened-too-long banner: extend expiry.** The banner for packages open too long now
offers **📅 Estendi scadenza** beside **🗑️ Butta**: pick 15, 30, 50 or 90 days, the date is
updated and the last choice is remembered on every device.

**v2.3.3 — version alignment.** Release metadata aligned after the standalone Android app
evaluation docs (no functional changes).

**v2.3.2 — standalone Android app evaluation.** We opened the public evaluation for a fully
autonomous Android app (local SQLite DB, no server, full parity, automatic builds from EverShelf
changes): the detailed plan and risk analysis is in
[docs/ANDROID-STANDALONE-APP.md](docs/ANDROID-STANDALONE-APP.md), feedback in
[Discussion #365](https://github.com/dadaloop82/EverShelf/discussions/365).

**v2.3.1 — product movements with targeted undo.** The product sheet now has a discreet
«🕘 Movimenti recenti» toggle: it lists that article's ledger rows (all packs) and lets you undo
a single movement or **from a chosen row onward** («↩ Annulla da qui in poi»), with the same 24 h
rule as the History page.

**v2.3.0 — weekly meal planner, household profiles and safer AI recipes.** The chat chef now
validates every recipe against the live pantry (one rewrite, then an honest refusal) and both the
recipe generator and the chat respect **household nutrition profiles** — members, allergies,
diets, disliked ingredients and kcal targets, hard-validated on the answer, with the profile
named on the recipe card. A **7-day meal planner** (lunch / dinner) shows a pantry verdict per
cell, moves/edits recipes and pushes the whole week's missing ingredients to the shopping list in
one tap, reading the local archive, Mealie and (read-only) Tandoor. Merged contributor PRs #356–#364
(scanner/category performance, native back, AI APIs, automation APIs, Public REST API v1) plus
OpenAI reasoning-model compatibility and pantry expiry-window filters from community forks.

**v2.2.46 — stocktake «Aperto» flag.** The stocktake card now says whether a pack is already
open — «Aperto dal …» / «Non aperto» — and carries a switch to update it at the shelf, using the
product sheet's own write (an estimated expiry follows the opened clock; a typed date is never
touched). Open packs are marked in the «Anche in» lines and search hits too.

**v2.2.45 — stocktake barcode scan fixed.** The inventory stocktake now resolves a freshly
scanned barcode on its own (regression from the cancellable-lookup change: the audit camera
called the shared resolver without the scan page's lookup slot, so only codes already cached by
the home scanner worked), and a code associated from the picker remembers the article instead of
the pantry row.

**v2.2.44 — Mealie catalog, cooking view and smart substitutions.** A rebuildable Mealie sidecar
catalog with full-text search, coverage tabs and authenticated thumbnails; modular catalog/cooking
UI with Finish & Deduct; multilingual tiered ingredient substitutions and a culinary unit
translator (tbsp/tsp/cup/oz/lb → pantry units). Health Bridge APK 2.1.1 published and release
workflows no longer fail on workflow-only edits.

**v2.2.43 — contributor fixes and dependency updates.** Language-aware recipe matching in all six
locales, a modular metric/imperial quantity parser, scanner back/cancel/engine-fallback hardening,
product barcode and inventory ownership guards, submitted package-size conversion, place-menu
scrolling fix and additive plural matching — plus Dependabot bumps (PHP 8.6 image, CodeQL,
Gradle wrapper, RecyclerView, fragment-ktx, cross-spawn, setup-java). Closed #332 (needs AGP 8.6)
and #352 (asked to rebase/split) with comments.

**v2.2.42 — prompts and labels live in six JSON packs.** Every server prompt, recipe status and
label, health/weather guide, shopping suggestion and appliance/cooking-timer string now comes from
`api/prompts/<lang>.json` (it, en, de, fr, es, zh) or `api/vocab/<lang>.json`, with the browser
reading regenerated vocabulary data instead of hardcoded Italian. The product datalist and timer
actions are translated in all six locales, and the old Italian-only fallbacks are gone.

**v2.2.41 — built-in Pets category (🐾).** Pet food, treats and litter finally have their own
category instead of «Other»; products resolved from Open Pet Food Facts are selected as Pets by
default and the shopping list gives them their own 🐾 section.

**v2.2.40 — Mealie recipes match the pantry again.** Mealie's parsed food name («Curry powder»)
is used instead of the whole ingredient line («2 tablespoons curry powder»), and existing cached
recipes are healed from their stored raw payload. Salt, pepper, water and oil are free staples in
all six languages, not just Italian.

**v2.2.39 — newly scanned products follow your language.** An English household no longer gets
Italian type words or shopping names: the classification prompt is localized with a language-aware
cache key, Open Food Facts is queried in the requested language (and cached rows remember it), and
an empty `APP_LANG` resolves to the client's language instead of Italian.

**v2.2.38 — a barcode saved by hand resolves immediately.** Scanning an unknown code, adding the
product manually and scanning it again no longer answers «not found» for the rest of the session:
only hits are cached in the resolve table, and the add/edit form teaches the device the code it
just saved (forgetting an old one when changed).

**v2.2.37 — shopping list respects family stock again.** False «Esaurito» rows (Affettati,
Formaggi, Latte, Pane…) drop when the shelf still holds the family; prune no longer matches
«Latte» to a merendina or one empty pack while siblings are full; `pan` → Pane in the vocab.

**v2.2.36 — pantry list speed, voice search, tablet photos, safer perishable adds.** The list
paints a dozen rows then infinite-scrolls; search is debounced and indexed; a 🎤 voice search
sits on the pantry bar. Tablet/kiosk rows use a 96×96 package tile (no dissolve strip) and stay
one column in portrait. Adding a perishable that is already on that shelf asks confirm first.

**v2.2.35 — dialog ✕ no longer covers share / edit actions.** Recipe re-roll and share sit clear
of the close button; the same corner clearance applies to CA help, support, cooking tips and
product preview edit.

**v2.2.34 — full-app audit: one pack, offline mirrors, scanner, produce merge.** Product-sheet
«Finito» and «1 confezione» pin the right pack; offline shopping/use mirrors stop leaving ghost
rows; loose produce can no longer be merged into a tin; the scanner resumes after a blocked
not-found window; Austrian PZN-in-EAN hands off to medicines.

**v2.2.33 — recipe Usa prefers opened packs; «Pack finished» finishes one pack.** The Use sheet
lists each pack (opened first) so you can pick opened vs sealed. «Confezione terminata» pins that
pack only — sealed twins stay. Confirm no longer wipes the form on cancel; the ♻️ nudge and bulk
«I cooked this» stop emptying the whole shelf for a scrap left on the opened bag.

**v2.2.32 — SHELFY recipe asks open a fresh chat; no invented pantry ingredients.** A spoken
«fammi una ricetta» (or Ricetta veloce) clears the old thread before answering, so yesterday's
pizza talk cannot leak into the new dish. Chat recipes transferred to the archive scrub anything
the shelves cannot cook and refuse a card that would not be cookable.

**v2.2.31 — «non in dispensa» about food that IS in the pantry.** Reported: «mi crea ricette sì con
prodotti che ho ma poi non li posso usare perché non vengono "agganciati" correttamente e mi dice
"non in dispensa"». Reproduced on the archive of this install: a recipe transferred from the chat
stores the reply's own ingredient list, and the line parser kept the reply's commentary INSIDE the
product name — «Riso Ribes (o Basmati», «Spinaci surgelati: (circa 3-4 cubetti», «uova fresche: 2
uova *(scadono tra 3 giorni!» — so 7 rows out of 9 could not be linked to a shelf that had them all.
The label before the colon is the name again (`api/lib/recipe_ingredient_name.php`, shared with the
one-off repair of the archive already stored), the servings/cupboard lines («per 2 persone», «Da
casa: olio, sale e pepe») are no longer printed as products, and the pantry matcher compares tokens
through the vocabulary's number forms («Spinaci» ↔ «Spinacio», «Uova» ↔ «Uovo», «Ribes» ↔ «ribe»)
instead of demanding an identical string.

**v2.2.30 — «Oggi a tavola»: the bridge finally knows what you ate.** Asked for: «tu sai
esattamente quante kcal assumo ogni giorno? … puoi riportarle anche nell'app evershelf bridge?».
Half of that number never left the server: the phone measures what is BURNED, while what is eaten
lives in `health_meals` (a recipe logged once per title/day when one of its ingredients is used,
every pantry use estimated from Open Food Facts or the category average), the daily target is
Mifflin–St Jeor × activity or your own override, and a Fuel Mode recipe already obeys that budget
(±15% kcal, mandatory `fuel_why`). The bridge showed only burned kcal against a LOCAL 700 kcal
goal, because it had never read anything from the server: `GET health_bridge_summary`
(X-Health-Token) now answers `tdee` / `eaten_today` / `remaining_kcal` / meals covered, Today draws
«Oggi a tavola» with eaten, goal and left in all six locales, and the card hides itself while the
server has Fuel Mode off instead of printing «0 kcal». Opening the app also re-reads today at once
(one Health Connect query, no upload) and repaints, so the screen never shows the previous pass's
numbers — the upload stays on the pass. Health Bridge **2.1.1** (`versionCode 25`).

**v2.2.29 — «e altri N…» opens the rows it counts.** Asked for: «nella prima schermata scrivi "e
altri x.." — se premo lì dovrebbe darmi gli altri x». It could not: the note was a `<div>` with no
handler, so the line that says there are more rows was the one line that could not show them — the
rows were already on the client, waiting in the block's own budget. The note is a real `<button>`
now (keyboard and screen reader reach it, 36 px tap target, drawn as the quiet underlined line it
always was) and a tap appends every row it names, re-binds them like the others and removes the
note; the stock-hub tab's badge and the «Scaduti» subtitle follow the list. One delegated listener
per list, so it survives every repaint. Verified in headless Chromium with the real functions
extracted into a harness (14 checks) plus a CSS measurement.

**v2.2.28 — security: the MCP server's dependencies are patched.** GitHub reported 11 open
Dependabot alerts (1 high, 9 moderate, 1 low), all in `mcp-server/` — the only npm tree in the
repository. The `overrides` now pin the patched floors (`hono ≥ 4.13.16`, `@hono/node-server ≥
2.1.6`, `qs ≥ 6.16.1`, `ip-address ≥ 10.7.4`, `body-parser ≥ 2.4.0`), the lockfile resolves to
4.13.23 / 2.1.11 / 6.17.1 / 10.7.7 / 2.4.0, and `npm audit` there answers **0**. The bump is
smoke-tested on the path it touches (a real MCP `initialize` handshake and `/health` over the
hono-based transport).

**v2.2.27 — the AI asks for the barcode, and the scanner stops repeating itself.** Asked
for: «quando faccio l'identificazione di un prodotto tramite AI chiedimi se il prodotto ha un codice a
barre… così poi te lo ricordi e lo associ a quel prodotto». An AI identification reads the pack, not
its code, so the article arrived with no barcode at all: the card that shows the identified product
now asks the question with «📷 Sì, scansionalo» / «No, senza codice», the read comes back into the
card, and the code is written on the article the moment it exists (`product_barcode_set`, one field,
refused when another article owns it) — so the very next scan of that pack opens it. And reported:
«una scansione che mi dice che il prodotto potrebbe essere un medicinale (ma non è) — non mi
riconosce più i prodotti normali, uscire e rientrare non va bene»: the cross-hint returned with the
decode loop dead, and the read that reached it had already stopped that loop. It now resumes the
scanner and disappears on the first food barcode. And a code no catalogue knows is ONE answer now:
it was re-confirmed on every frame, so the phone buzzed «Prodotto non trovato» many times a second —
the decoder stands still for 3 seconds (then looks again by itself) and the toast carries
«🔄 Riprova».

**v2.2.26 — «Spesa stimata» is the price of a trip, not of the whole plan.** The list's quantity is
a quantity horizon (30 days), and the € estimate priced it as-is: up to three packs or 1,4 kg per
line, so an 83-row list summed €344 with 1 kg of cheese, 1 kg of Trentingrana and six packs of
coffee — the cost of a month's restock shown as the price of the shopping list. Each line is now
priced at ONE pack (its own size when the pantry row says it, else 500 g / 1 l; one `conf`; a bag of
pieces): on the field list €201,77 → €161,13. And a total stored in the session dies as soon as the
list it was made on changes (or after 30 minutes with no list loaded), so an old figure can never sit
on the screensaver again.

**v2.2.25 — the camera closes when a scanned product opens its sheet.** Scanning the barcode of an
article the pantry already holds opened the product sheet so the household could use it, but the
scan page stayed underneath with a stopped, black viewport peeking above it («il popup della
fotocamera sotto si deve chiudere»). The sheet now steps the scanner page aside first
(`_scanStepAside()`: back to the Home or the pantry you came from, the `scan` entry dropped from
the history), so closing the sheet lands on a real page; a shopping trip keeps its continuous
camera untouched.

**v2.2.24 — the product sheet proves its barcode, and a chat recipe keeps its own ingredients.**
Two reports, one release. A pantry row points at an article through `products.barcode`, and a code
written once by an import or a wrong catalogue match kept every later scan of that box pointing at
the wrong product with nothing to prove it: the sheet now states the stored code beside «📷
Verifica», the scanner reopens on that article alone and the read is compared with the stored one
using the same GTIN variants the server tries — same code says «✓ Il barcode è corretto» and
writes nothing, a different one writes that one field and says «✓ Barcode aggiornato», a code
another article owns is refused and named. The device remembers the new code immediately (the next
scan opens this article), the typed field covers devices without a camera, and a medicine keeps its
own rule (its number is the AIC the catalogue verified). And moving a recipe from the chat to the
ricette no longer re-interprets it: the reply's «Ingredienti» section is parsed deterministically
(bullets, `Nome: 200 g`, `200 g di nome`, `2 uova`, `½`, `1/2`, `80-90 g`, `q.b.`, group headings,
six languages) and that list replaces the model's, which only shapes title, servings, times and
steps; the pantry pass may link it but never rename, delete or clamp it, the sheet prints the rows
the shelves cannot link («non in dispensa»), and the two lists are logged. The «Usa» strip under a
chat reply is gone for good: the one door is «📥 Trasferisci alle ricette».

**v2.2.23 — the Android bridge stops dying at 05:21 (Health Bridge 2.0.3).** The gateway stopped
publishing on its own although automatic sync was on: an upload every 30 minutes until 05:21,
then nothing for eleven hours — because Android 15 gives a `dataSync` foreground service six
hours per 24 h and kills the app when the budget is spent
(`ForegroundServiceDidNotStopInTimeException`), taking the running pass with it. The keep-alive
now stops itself after three hours, handles the platform timeout and never asks to be restarted,
`SyncEngine.syncNow()` answers instead of throwing (a periodic work marked FAILED is never
repeated), `ensurePeriodic()` re-enqueues a schedule that died, and every pass re-reads the last
three days the diary never got and queues them. App **2.0.3** (`versionCode 23`), installs in
place.

**v2.2.22 — the scan proposes the pack that is OPEN, and asks when it cannot tell.** An article
held in two places opened the sheet on whichever row the list returned first — usually the
sealed bag in the pantry while the opened one sat in the fridge — and «✓ Usa» could write on a
third row, because the ledger preferred any opened pack. The packs are now ordered the way a
shelf is read (the opened one first, oldest open first, then the room you have open, then the
nearest date), and when only the household can tell — two rooms with none opened, two opened
packs — the app asks «Quale confezione?» with one line per pack (place, open mark, date, stock)
that opens that pack's sheet. The sheet also pins the row it shows (`inventory_id`), so the use
lands on the pack you chose and never on another room's, while a pack emptied in the meantime
falls back to the usual rule.

**v2.2.21 — «Urgente» is a habit, not a single purchase.** v2.2.20 made every finished
article urgent so the list's «Urgente» pill would finally hold what is out of stock — and
overshot: a beer, a cake roll, a tin of sardines bought once and used once read «⚡ Urgente».
A finished row is now graded by the household's own habit (a staple of ≥ 3–4 uses a month is
«Urgente», something used at least monthly or bought twice is «Presto», a one-off is
«Pianifica» and stays on the list), and the deliberate `🛒 Esaurito` marker follows the same
scale.

**v2.2.20 — finished products are «Urgente», and a passed date is never silent.** The
shopping list's «Urgente» filter now holds what is really out of stock *and* really used
(rows stamped `🛒 Esaurito` included, a once-bought item graded «Presto» / «Pianifica»), the
screensaver ranks by urgency before calling two rows «i più
urgenti», a recipe «Usa» can take the whole place even when the article stands in several
rows, and a best-before date that has passed — flour included — reaches the notice strip and
the daily digest instead of being hidden for 30 days by its own safety verdict. The stocktake's
own camera can now flip front ↔ rear too, fruit & veg are never marked «aperte» by a partial
use, and the half-used packs already stored are repaired. In the stocktake, «Finito» and «Andato a
male» now ask for confirmation before emptying a shelf position, and every stocktake answer —
«✓ C'è» included — applies only to the lot on the card (the other batches keep their stock and get
their own question). Every change of an article now also refreshes
every screen — the list you are working in included.

**v2.2.19 — finished products stop inventing a phantom purchase.** After use-all the
ledger no longer writes an `IN` on an empty shelf, and swiping «bought» on a `🛒 Esaurito`
row clears the list without restocking from a guess.

**v2.2.18 — scanner reads QR / DataMatrix with a payload rule (#323).** 2D codes are
decoded when the engine supports them; URLs are refused, own labels record a portion, and
digits still look up the catalogue.

**v2.2.17 — Telegram /add, confirmed /use, /help, and a notify channel (#102).** The bot
writes the pantry through the same paths as the app, asks before a use, and can receive
the daily expiry digest.

**v2.2.16 — recipe Use qty fixed; Genera probes Mealie before asking.** Conf needs in
g/ml no longer get clamped to pack counts; the create flow searches the ricettario first
and only then offers Mealie vs AI.

**v2.2.15 — shopping families stop calling a ragù «Salsicce».** Vocabulary for sugo/ragù,
Monte Veronese, erbe aromatiche; mid-title «frutta secca» no longer renames muesli.

**v2.2.13 — tablet Home keeps expiry + «Usa» mid-right; screensaver unlocks on tap.** On a
kiosk the alert rows used to drop the red pill and «✓ Usa» under the text on the left when
the name wrapped, while the next card kept them on the right — it looked like photo vs emoji
was moving them. The band now stays one line and anchors the strip on the right every time.
The idle screen’s «Sblocca» is bigger, and a tap anywhere unlocks (swipe left/right still
flips the view).

**v2.2.12 — Synology bind mounts can write the database again.** A compose that maps
`/volume1/docker/…/data` onto `/var/www/html/data` used to fail the splash (Data directory /
Disk write / Database connection): the image `chown` was shadowed by the host folder, and
Apache (UID 33) could not create `evershelf.db`. The container entrypoint now repairs ownership
on every start (with a last-resort mode fix and a clear log line), the splash names the
`chown -R 33:33` host fix, and the wiki has a Synology page.

**v2.2.11 — «2 pezzi» are not «2 g», and one answer lost is not two purchases.** Two packs of
tomini added as «2 pezzi» were on the shelf and in the database, and the pantry showed nothing:
`inventory` has no unit column, so a row's number means `products.unit`, and the first save that
carried the article's own unit (`g`, from the pack's «180 g») turned those two packs into **2 g** —
a trace the list hides as finished. Now an amount typed in another scale is translated before it
lands (`2 pz × 180 g = 360 g`, `0,5 kg = 500 g`) through the pack the article declares, the unit of
an article that still has stock never moves (`product_unit_kept_stock`, `unit_kept: true`), an add
that cannot be translated is refused with «già contato in g sullo scaffale» instead of
reinterpreting the shelf, and the minimum (20 g) is checked **after** the conversion. And a write
whose answer was lost is no longer written twice: it carries a `client_op_id` the server remembers
for an hour, so the offline replay is answered with the state it already produced (the pantry read
«8 mozzarelle» where two were in the fridge). Both reported shelves were repaired to what they
really held: 1 pack of 180 g, 2 mozzarelle — and so were the other two products that burst doubled
(onions 4,5 pz, piadina 1 pz); the same guard now covers a replayed use and a replayed spend, so
the app can neither add nor remove the same thing twice.

**v2.2.10 — a recipe that lost an ingredient remembers it.** The screensaver kept proposing a
«pizza margherita» whose pizza was finished, and opening it showed nothing missing: the pantry
filter had *deleted* that row (it was not on a shelf) and only recorded the deletion when the
shopping mode was on. Now what the pantry could not give is always recorded, the archive and the
idle screen count it as missing (so the dish is not proposed), the recipe sheet says «La dispensa
non aveva: …» instead of a list that silently lost a line, Mealie coverage uses the same matcher
that actually links the ingredients (so «Pizza alta regina» no longer covers «Pizza margherita»),
and a trace — 0.4 g of flour — is no longer stock.

**v2.2.9 — the Health Bridge, rebuilt from zero.** The Android companion is now *EverShelf
Health Bridge*: five tabs (Today / Diary / Charts / Control / Info), every biometric Health
Connect exposes, 7/30/90-day charts drawn without a chart library, a diary that keeps the
household's notes — in the **same six languages as EverShelf** (it/en/de/fr/es/zh), an eight-step setup wizard that asks the language first and then every parameter, and a rule
that is now enforced by code: **data leaves the phone only when EverShelf ANSWERS**, so a day
spent outside the house waits in a local queue instead of being lost or retried in a storm. It
updates itself over the LAN first (the workflow now publishes the APK in `releases/`) and GitHub
second, and installs only an APK with the same signature and a higher `versionCode` — the
build refuses to publish anything that Android would make you uninstall first. Crashes and sync
failures are reported through `report_error` into their own river (`data/logs/health-*.log`)
and, when the instance is configured for it, into a GitHub issue like the rest of EverShelf.

**v2.2.8 — a translation that carries markup was printed as text.** In the «usa / finito tutto»
chooser the line «Finita **1 confezione** ({qty})» carries a `<strong>` by design, and it was wrapped
in `escapeHtml(...)`: the household read the tag instead of bold text. The scanner's no-camera notice
had the same defect with a `<br>`. Both are written raw now, with only the interpolated value
escaped — and `scripts/i18n-audit.py` grew a section **[5]** that fails on the pattern (a bare
«Peso &lt; 10 g» is not flagged).

**v2.2.7 — the AI generator, and a card that still proposed what the house cannot cook.** My own
regression: the guard added in 2.2.2 used a `const` written at the bottom of `api/index.php`, and a
`const` is a statement — the router dispatches the handler long before that line runs, so the
generator died with «Undefined constant "RECIPE_MIN_PANTRY_INGREDIENTS"» and produced no recipe at
all. The constant now lives at the top with the others, and the same request streams «✅ Ricetta
pronta!». And the idle screen no longer proposes a dish that is missing even ONE ingredient (a pizza
margherita whose «pizza alta regina» is finished): only a fully cookable recipe is a proposal, 9 of
the 26 archived ones on a real pantry; otherwise the rotation moves to the next view.

**v2.2.6 — «la lista dice esaurito cose che ho».** The row named «Latte» was a **yogurt**: its
`raw_name` was «Yougurth fior di latte», and because `yougurth` was a spelling the vocabulary had
never been taught, the genre in the middle of the title («fior di **latte**») decided the family — so
a yogurt joined the milk family and the list read «Latte · Esaurito» next to 6.6 packs of milk. The
family now comes from the genre that LEADS the title (the misspellings are data, a middle-of-title
genre can no longer overrule a known lead), an app-owned row is renamed to the family its article
belongs to today, and a migration heals the products already stored (2 of 9 disagreeing rows were
wrong; the compound families like «Pangrattato» were left alone).

**v2.2.5 — «hai tutti gli ingredienti» was not a fact.** The idle screen proposed recipes whose
ingredients were finished and printed «✅ Hai tutti gli ingredienti» over them: that chip came from
`missing === 0`, and zero meant both "everything is on a shelf" and "nothing was checked". The check
also **skipped** every ingredient whose quantity is not a number («q.b.», «80-90 g» — the sugar of
the Maxi-Pancake, the lemon of the Piadina), so with the sugar gone it still answered `missing 0`.
The answer is now three-valued — missing / unverifiable / verified — the ✅ is printed only when
*every* ingredient was found on a shelf, otherwise «⚠️ Manca: …» or «❔ Da verificare: …», and any
write into the pantry drops the shelf snapshot, so a product finished a second ago can no longer
read as present.

**v2.2.4 — a search does not outlive the moment.** While a word narrows the pantry the idle return to
the Home comes after **1 minute** instead of 2 and **clears the search**: the shelf comes back whole
and the next visit no longer finds an empty or wrong list (the search survives navigation on
purpose). Measured in a browser: «latte» → 4 rows and a 60 s clock → after 60 s the Home with an
empty field, then 150 rows again with the clock back at 2 minutes.

Older releases live in [CHANGELOG.md](CHANGELOG.md).

</details>


---

## ✨ Features

| | |
|---|---|
| **Inventory** | Scan 1D product barcodes (EAN-13/8, UPC-A/E, Code 39, Code 128), places, expiry estimates, opened packs, favourites, CSV import/export |
| **AI** | Gemini · OpenAI · Llama · OpenCode — identify a product, read an expiry, propose recipes, chat with SHELFY (voice or text) |
| **Shopping** | Smart list with anti-waste quantities, recipe → list with pantry deduction, optional [Bring!](https://www.getbring.com/) |
| **Cooking** | Step-by-step mode, TTS, timers, zero-waste tips, hands-free commands |
| **Calendar** | Subscribe to your expiries — an ICS/WebCal feed for Google/Apple Calendar |
| **Alerts** | Expiry push without Home Assistant: [ntfy](https://ntfy.sh), a JSON webhook or HA, with a test button |
| **Medicines** | Optional cabinet, national catalogues imported locally, PAO on the pack, no model in the loop |
| **PWA** | Installable, offline queue for writes, one household across phone / tablet / kiosk |

**Integrations:** [Home Assistant](https://github.com/dadaloop82/ha-evershelf) ·
[MCP server](mcp-server/README.md) · [Health Bridge](evershelf-health-bridge/README.md) ·
[Android kiosk](evershelf-kiosk/README.md)

**Languages:** Italiano · English · Deutsch · Français · Español · 中文 · Português (Brasil) — the
interface is translated entirely, including the idle screen and every server message.

---

## 🧱 The repository in ten lines

```
index.html            the single page: every screen and dialog
assets/js/app.js      the frontend (one file, indexed by docs/INDEX-app-js.md)
assets/js/*.js        focused modules: audit (stocktake), screensaver, settings search, receipt
assets/css/           style.css + themes, surfaces, mobile (phone geometry), tablet (kiosk)
api/index.php         the backend: one switch(action) and its handlers
api/lib/*.php         domain libraries (AI, health, seasonal, medicines, security, support…)
api/database.php      schema + migrations, applied on the first request
data/                 SQLite database, caches and logs — never served over HTTP
translations/*.json   seven locales; api/vocab/*.json holds the product vocabulary
```

The two monoliths are navigated with generated indexes (`docs/INDEX-app-js.md`,
`docs/INDEX-api-index.md`, `docs/INDEX-actions.md`) and described in
[docs/CODEBASE-MAP.md](docs/CODEBASE-MAP.md). Working on the code? Start from
[AGENTS.md](AGENTS.md) and [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

---

## 📦 Install

| | |
|---|---|
| **Docker** (recommended) | `cp .env.example .env && docker compose up -d` — data lives in `./data` |
| **Unraid** | [unraid/evershelf.xml](unraid/evershelf.xml) CA template · [docs/wiki/Unraid.md](docs/wiki/Unraid.md) |
| **Manual** | PHP 8.2 with `pdo_sqlite`, `curl`, `mbstring` → `php -S 0.0.0.0:8080` |
| **Kiosk** | Android wall tablet APK, self-updating over your LAN → [docs/wiki/Android-Kiosk.md](docs/wiki/Android-Kiosk.md) |
| **Health Bridge** | A phone or HA as a step source → [evershelf-health-bridge/README.md](evershelf-health-bridge/README.md) |

Configuration is one `.env` file (and the settings page, which writes it for you). The
complete reference is [docs/wiki/Configuration.md](docs/wiki/Configuration.md); the step-by-step
guides live in [docs/wiki/Installation.md](docs/wiki/Installation.md).

## 🔐 Privacy

Self-hosted: the database, the photos you take and the logs stay in `data/` on your machine.
The only network calls are the ones you enable — the AI provider you configure, Open Food
Facts for a barcode, your weather provider, your notification channel. Keys stay in `.env` and
are never sent to the browser: the app receives a masked hint, never the secret.

## 🤝 Contributing

Bugs and ideas are welcome — [docs/ROADMAP.md](docs/ROADMAP.md) says what is next and which
issues are up for grabs. Before opening a PR read [CONTRIBUTING.md](CONTRIBUTING.md) and
[SECURITY.md](SECURITY.md); CI runs the PHP/JS syntax checks, the generated-file guards and
the translation audit on every push.

## 📄 License & credits

MIT — see [LICENSE](LICENSE). Product data from
[Open Food Facts](https://world.openfoodfacts.org/) and other open data — the splash and
*Settings → Credits* name every source. EverShelf shows **no advertising**.

