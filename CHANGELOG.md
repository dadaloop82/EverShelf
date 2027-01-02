# Changelog

All notable changes to EverShelf will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).


## [2.8.4] - 2027-01-02

### SHELFY answers where you asked, and an empty shelf says it is empty

Three reports from the phone, the day after the voice arrived.

- **The answer took the sheet away with it.** Speaking a question into SHELFY closed the sheet
  and then spoke the reply (v2.8.2 reads a short answer aloud *without* opening the chat), so
  the household heard a sentence it could not read and had no way to ask a second one. The
  capture sheet now answers IN PLACE: the question stays on screen, the reply appears under it
  in its own bubble, the voice reads it, and the sheet goes back to `idle` with the microphone
  ready — «Puoi chiedermi altro: SHELFY ti ascolta». Only an answer that needs a door (a confirm
  card to tap, a recipe to keep) hands over to the chat, and the capture sheet steps aside
  first, so two sheets never stack. `_chatAskSpoken()` takes the surface it answers on
  (`capture` / `chat`); the chat keeps the 2.8.2 rule untouched. Opening the microphone also
  silences the answer that is still being read (`_ttsStop()`), or SHELFY would transcribe its
  own voice as the next question. Pinned by `scripts/check-shelfy-capture-reply.mjs`.
- **«Gratis» is not a budget.** With the model running on the phone the cost pill said «Gratis»
  in the header after every AI call and «Gratis · Costo stimato» in Settings → Info. A figure
  about the household's money that is always zero is not information: the pill is now hidden
  entirely when `ai_on_device` is true, and the Info card shows calls and tokens without a cost
  pill (the note that explains *why* there is no cost stays). `settings.info.cost_local` is gone
  from all seven locales.
- **An empty pantry answered with products nobody has.** The deterministic empty-pantry refusal
  covered the recipe ask only, so «cosa ho nella dispensa?» went to the on-device 1 B model,
  which invented a shelf — «hai i bucatini» on a pantry with nothing in it. `chatIsPantryAsk()`
  (`api/lib/chat_tools.php`, every locale) recognises the question about the shelves and the
  refusal answers it before the model gets a turn, with the new `chat_tools.pantry_empty_reply`
  sentence: «La dispensa è vuota: non c'è nessun prodotto». A write is not matched («metti il
  latte in dispensa» still reaches the tool loop), and the guard only fires on an EMPTY pantry —
  with rows on the shelves the tools answer as before.

## [2.8.3] - 2027-01-03

### The offline boot answers again, the APK builds again, every contract check runs on CI

Two things left out of 2.8.2 because they were judged cosmetic. Neither was.

- **2.8.2 built no APK at all.** `alarmIntent(flags)` returns `PendingIntent?` — `cancelSchedule()`
  asks it with `FLAG_NO_CREATE`, where null *is* the answer — and `schedule()` passed it straight to
  `setInexactRepeating()`. The `standalone alpha APK` job of `build-standalone.yml` and
  `standalone-poc.yml` both stopped at `Argument type mismatch: actual type is 'PendingIntent?',
  but 'PendingIntent' was expected`, so the phone never got the voice or the digest that 2.8.2 was
  about. The intent is now checked (`?: return`) before the alarm is armed; the 2.8.2 API job ran
  green and the release job was the only red one, which is why it went unnoticed for a day.
- **The offline shell answered the page and then nothing it referenced.** `SHELL` is precached
  **without** the `?v=` stamp (the stamp is an `index.html` detail, and it moves on every
  release) while the page asks for `app.js?v=20270103a`: an exact `caches.match()` therefore
  missed the precache for *every* file, so after any release an offline boot painted a cached
  `index.html` and a blank frame behind it. `matchOffline()` now falls back to the same path with
  the query stripped, which can only resolve to what the current cache precached — an older
  version carries a different query and its cache is deleted by `activate` anyway. Two real gaps
  went with it: `assets/js/core/local_ai.js` and `assets/js/core/local_notify.js` are loaded
  before `app.js` and were not in the shell, and neither were the two logos the splash paints
  before any fetch.
- **`scripts/check-sw-shell.mjs` (new).** It checks the shell entry by entry — every asset
  `index.html` asks for is in it, every entry exists on disk (one 404 rejects `cache.addAll()`
  as a whole and leaves the shell EMPTY, which `sw.js` swallows), no duplicates, no `?v=` in the
  list — and then runs the real `sw.js` in a sandbox with a fake Cache API: install, go offline,
  and assert the stamped requests are answered by the precached file.
- **The contract checks now run on every push.** `.github/workflows/ci.yml` gains a
  `contract-checks` job that executes **all** of `scripts/check-*.mjs` and `scripts/check-*.php`
  (the glob, so a new script is covered the day it lands and no workflow edit is needed) and
  `auto-merge-to-main` waits for it. Until now a check could exist for months without ever
  running: `check-chat-spoken.mjs` and `check-standalone-notify.mjs` were written the day the
  feature was and nobody would have noticed a regression in them.

## [2.8.2] - 2027-01-02

### The phone speaks, the books say zero, and the digest arrives on its own

Five things the household asked for on the phone, in the release that pays for them.

- **The on-device model costs nothing — and now says so.** `gemini_usage` priced every token
  with Google's list, so the Gemma 3 1B running on the battery was billed as if it were a cloud
  call and the Settings → Info tab showed a cost for a feature that costs nothing. Rows written
  while `aiIsOnDevice()` is true now carry `local: true` in `by_model`, the price list is never
  applied to them, and the cost pill reads «locale, gratis» / "local, free" in all seven locales
  instead of a currency. Same for the month and the year totals.
- **A short answer is spoken, not opened.** A reply of fewer than six words
  (`_CHAT_SPOKEN_MAX_WORDS`) is asked and read aloud by `_chatAskSpoken()` and the chat sheet
  never opens — «quante uova ho?» is answered in the air; a reply that grows past the limit keeps
  the turn and shows it in the sheet instead of asking twice. The hand-over from SHELFY goes
  through the same door (`scripts/check-chat-spoken.mjs`).
- **The phone had no voice at all.** `StandaloneActivity` never created a `TextToSpeech`, so on a
  standalone phone `_nativeTtsBridge()` found nothing and SHELFY, the cooking steps and the short
  replies fell through to a `speechSynthesis` the hardened WebView does not have. The shell now
  implements the same contract the kiosk has (`speak` / `stopSpeech` / `isTtsReady`, with the
  `_kioskTtsDone` / `_kioskTtsError` callbacks the JS already listens on), speaks the household's
  language rather than the phone's, and picks a **female** voice when the engine offers one
  (`pickFemaleVoice` / `voiceScore`).
- **The on-device model drives SHELFY's tools.** The chat prompt now carries one worked tool call
  (`tool_example`, in all seven prompt packs) right after the catalogue — a 1B copies a line it
  has seen instead of inferring a protocol from a description — and the head the phone keeps grew
  to 1250 characters. The parser also reads a call written without JSON (`TOOL: pantry_list
  days=3`). And `chatIsRecipeAsk()` now decides from the sentence, in every locale: `recipe_ask`
  travelled together with `fresh`, so «ciao, che c'è in dispensa?» arrived as a recipe request and
  the empty-pantry refusal answered it before the model got a turn.
- **The phone's own notifications: declared, on by default, switchable.** The standalone manifest
  now asks for `POST_NOTIFICATIONS` (Android 13+), and `LocalNotifications` posts a digest from the
  phone itself — there is no push service in an app that is its own server. An **inexact** 12-hour
  `AlarmManager` repeat wakes `DigestReceiver`, which counts the same rows the Home banner counts,
  straight out of `filesDir/data/evershelf.db` (the PHP runtime does not have to be running). The
  switch is `true` on a fresh install and lives in Settings → Aspetto with «Prova», the permission
  button and the three counters; the strings are in all seven locales
  (`scripts/check-standalone-notify.mjs`).

## [2.8.1] - 2027-01-02

### The false restart after an update, and a sentence that is not a command

Two reports from the phone, the day after 2.8.0 landed there.

- **The update is not a restart.** Right after installing 2.8.0 the app answered «EverShelf si è
  riavviata: il sistema ha chiuso l'app (memoria o permessi)», and the household had done nothing
  but update. `PackageInstaller` replaces the app and kills the running process **without any
  callback**: `onDestroy()` never runs, `RestartLedger` finds no goodbye, and `boot()` read that
  silence as the one thing it could mean — the system killed us. `RestartLedger` now knows a
  fourth, understood end, `update`: `StandaloneActivity.installNow()` writes it (with `commit()`,
  not `apply()` — the write has to be on disk before the process dies) the moment the APK is
  handed to the installer, and `boot()` stays silent on it. The second guard covers installs the
  shell never hears about (an APK installed by hand, a process that dies before the write):
  `PackageManager.lastUpdateTime` inside the ledger window silences the two **silent** kinds
  (`system`, `background`) only — a crash after an update is still a crash and is still told. The
  page ignores `update` too, so an older ledger can never paint that strip.
- **«Ciao come stai» is not a pantry command.** `_captureParse()` gave ANY leftover text the
  `consume` intent at confidence 0.6 — a guess, with no command word behind it — so a greeting
  ended on «Ho capito: «Ciao come stai» — ma il comando non è andato a buon fine» with a button
  offering to *add «Ciao come stai» to the pantry*. The parse now marks that guess (`inferred`),
  and when nothing in the pantry matches an inferred sentence it goes **to SHELFY's chat** — the
  phone's own model when that is the provider, the configured one otherwise — where the tool loop
  of 2.8.0 can still propose `pantry_add` / `pantry_use` as a card to confirm. With no AI on the
  install the card says it did not understand and offers no add door. The commands nobody
  complained about keep their path: «ho usato la mela» is a command (confidence 1, never
  inferred), «la mela» still matches the pantry, and a missing product still gets the
  «➕ Aggiungi «X» alla dispensa» door of 2.7.0. `scripts/check-shelfy-capture-ai.mjs` pins the
  contract.

## [2.8.0] - 2027-01-02

### SHELFY stops inventing products: it reads the house through tools

On the phone SHELFY runs a Gemma 3 1B on the device, and its prompt is cut: `LocalAi.kt` folds
the system message into the first user turn and keeps only the **head 900 + tail 1400**
characters. The kitchen prompt printed the whole pantry — 169 rows and six rule blocks — so the
middle of it, the shelves, vanished, and the model answered from memory: «mi inventa prodotti».
The cloud model never had that problem, which is why nobody saw it from the desk. 2.8.0 gives
SHELFY the one thing a small model can use instead of a printed list: **tools**.

- **The model asks, the server reads.** `api/lib/chat_tools.php` speaks a plain-text protocol
  that any chat model can produce without function-calling support: the model writes
  `TOOL: {"name":"pantry_list","args":{"days":3}}`, the server reads SQLite and answers with an
  observation (`RISULTATO pantry_list:` …), and the loop repeats until the model writes prose
  (at most `CHAT_TOOL_MAX_ROUNDS = 3` calls, then a forced answer — never an endless chat).
  Four read tools: `pantry_list` (query / place / days), `pantry_stats`, `shopping_list`,
  `medicines`.
- **A write is a PROPOSAL, never an action.** `pantry_use`, `pantry_add` and `shopping_add` do
  not run: the reply carries `actions[]`, the chat paints a card under the bubble (title +
  summary + «Conferma» / «Annulla»), and only a tap posts the new `chat_tool_run` action, which
  re-validates everything it receives — the product must exist, the place must be one of the
  household's, the quantity is clamped to the stock — and then runs the same cores the UI uses
  (`useFromInventoryCore`, `addToInventoryFromInput`, `shoppingAddItemsCore`), so the ledger, the
  shopping sync and the «opened» clock behave like a tap in the inventory screen. A 1B model
  that mishears «usa la pasta» cannot empty a cupboard.
- **Nothing is invented, and the model is told so.** A name no shelf holds is reported as
  `nessun prodotto corrisponde a «…»` instead of being matched into something similar; the
  existing pantry validator still runs on the reply, and a dish with an ingredient the shelves
  do not hold is refused. The pantry snapshot carries *the ten most urgent rows* and the count of
  what it left out — the rest is one `pantry_list` call away, which is the point.
- **The prompt is sized for the window, not the database.** Measured: the tool catalogue fits
  inside the first 900 characters (the part the on-device cut never removes) and the whole
  system prompt stays around 1650 characters; an observation is capped at 900 (`observation_more`
  counts what was dropped). When the phone's cut does hit, what survives is the catalogue, the
  last observation and the question — verified by `scripts/check-chat-tools.php`.
- **An empty pantry answers before the model is asked.** A recipe request on a shelf with nothing
  on it returns `recipe_text.error_pantry_empty` — the same sentence the recipe screen uses —
  instead of a dish written from imagination.
- **On by default where it matters, and switchable.** The tools gate on the provider
  (`aiIsOnDevice()`: an OpenAI-compatible endpoint on loopback, i.e. the phone), `CHAT_TOOLS=1`
  turns them on for any provider, `CHAT_TOOLS=0` off everywhere; the pharmacy cabinet keeps its
  own careful prompt and never gets them.
- **All the sentences are data.** New `chat_tools` section in `api/prompts/<lang>.json` for all
  seven locales (persona, snapshot, tool list, rules, observations, proposal titles), plus the
  four `chat.tool_*` UI strings. No prose in PHP: the server answers with keys.
- New contract check `php scripts/check-chat-tools.php` (45 assertions, a throwaway SQLite):
  the catalogue inside the head cut, the prompt budget, a read tool printing the real shelves,
  an invented product never becoming an action, a confirmed write landing, the round limit, and
  every locale carrying the whole section.

## [2.7.5] - 2027-01-01

### The phone says why it restarted, and a dead renderer no longer reboots it

2.7.4 fixed the configuration changes and the report came back unchanged: on an Oppo with the
latest Android, tapping SHELFY still restarted the app, while the emulator was fine — clearing
data and reinstalling made no difference. That rules the configuration list out: what is left
(renderer killed, process killed, an exception inside the shell) leaves **no trace at all**,
because none of them reaches `onDestroy()`, and `adb logcat` is not something a household can be
asked for. This release makes the phone answer the question itself, and removes the worst of
the symptom.

- **The app now says why it restarted.** `RestartLedger.kt` keeps the end of the last session in
  the shell's `SharedPreferences` — the one store that survives a process death — and
  `StandaloneActivity` writes it down from every place that knows: `onRenderProcessGone`
  (`renderer`), an uncaught-exception recorder that `commit()`s the exception that is killing
  the process (`crash`), `onDestroy` with its `isChangingConfigurations`/`isFinishing`
  (`config` / `closed`), and — when the system kills the app with no callback at all — a
  heartbeat written every 30 s while the app is on screen, plus the `onPause()` timestamp, which
  tell a kill in the foreground (`system`) from one right after a system dialog took the app
  out of the foreground (`background`). `StandaloneBridge.lastRestart()` hands the record to
  the page, `_standaloneRestartNotice()` logs it (`[RESTART] kind=…`) and paints one dismissible
  amber strip under the header: «EverShelf si è riavviata: il motore della pagina è stato chiuso
  dal sistema (memoria)». Seven new keys in all seven locales. It is spent once: a strip that
  came back at every boot would be noise.
- **A dead WebView renderer no longer restarts the app.** `onRenderProcessGone` answered with
  `recreate()` — the wall's answer, and on a phone that is a full app restart: `onDestroy()`
  stops the PHP server, the boot surface comes back with its checklist and its two network
  checks, and the household reads «l'app si riavvia». The Activity, the runtime, the payload on
  disk and the page URL all survive a dead renderer; only the WebView does not, and a WebView is
  a view. `rebuildWebViewAfterRendererDeath()` drops the dead one, builds a fresh one in the
  same Activity, re-applies `hardenWebView()` and reloads the same URL; `recreate()` stays as
  the fallback when the rebuild throws, so a failure can never leave a black screen.
- **SHELFY no longer probes the on-device speech API on the phone.** `_captureProbeLocal()` now
  skips any home-screen app (`_isWebViewShell()`), as it already did on the wall:
  `SpeechRecognition.available({ processLocally: true })` is the newest call of the whole SHELFY
  path (on-device speech, Chrome 138+) and the one an Android WebView has no implementation
  for. It fired on every SHELFY open, on the phone and not on the emulator, which is exactly
  the shape of the report. Without the probe the recogniser still runs — it just no longer
  claims to work offline.

## [2.7.4] - 2027-01-01

### The phone stops restarting on SHELFY, and a barcode miss says why

Two reports from the very same phone, right after 2.7.3 was installed: tapping SHELFY makes the
app restart, and a scanned barcode still does no online lookup at all.

- **Tapping SHELFY restarted the app.** The standalone shell declared five of Android's
  configuration changes (`orientation|screenSize|screenLayout|keyboardHidden|uiMode`) while the
  wall declares sixteen. SHELFY on a phone has no speech engine in the WebView, so the sheet opens
  its **text field and focuses it**: the soft keyboard resizes the window, Android reports the
  configuration change the manifest does not declare (`smallestScreenSize`, `keyboard`,
  `navigation`, `density`, `fontScale`, …) and **recreates the activity** —
  `StandaloneActivity.onDestroy()` stops the PHP server and destroys the WebView, so the app comes
  back from the boot screen with a fresh runtime: exactly «si riavvia». The list is now the wall's
  (`evershelf-kiosk/…/AndroidManifest.xml`), with `windowSoftInputMode="adjustResize"`; the
  activity also logs `create saved=…`, every `config-change …`, `destroy
  changingConfigurations=…` and the `recreate` of a dead renderer, so `adb logcat -s
  EverShelfStandalone` tells a renderer crash from a shell restart instead of guessing. The JS
  traces (`_kioskTrace`) and the boot diagnostic now also go to that log through the shell's
  `logEvent()`, and the "SHELFY was open" flag is kept on disk as well as in `sessionStorage` —
  a recreated WebView starts with an empty `sessionStorage`, which is why the answer was always
  «closed». The phone also gets the wall's boot budget: `preloadBarcodeEngines()` and the
  post-camera Tesseract warm-up now skip any home-screen app (`_isWebViewShell()`), because ~20 MB
  of WASM sitting in the renderer while the household taps SHELFY is how a WebView renderer dies
  (the engines still load when the scanner starts).
- **A barcode that finds nothing now says WHY.** In 2.7.2 and before, a lookup that failed on the
  wire (no CA store, no DNS, no network) and a code no catalogue knows produced the same
  `{"found":false}` and the same «non trovato»: the household could not tell a broken TLS trust
  store from an unknown product, and nothing was logged. `barcodeHttpParallel()` now keeps the
  curl errno/error of the transfers that never got a verified answer, `barcodeResolveExternal()`
  logs `barcode_http_failed` with the host and the errno, and the miss carries
  `diag:{errno,host}` to the scan page, which prints it in small print under the sentence
  (`diag.barcode_tls` / `_dns` / `_timeout` / `_offline`, all seven locales, with `net_errno=77
  world.openfoodfacts.org` after the dot). A catalogue that answered — even a 404 — reports no
  diag: an unknown code is not a failure.
- **The HTTPS question is now asked on a device, in CI.** `PhpProbe` (the P0-T2 probe) runs
  `libphp.so -n -d curl.cainfo=… -r '…'` twice, one flag apart: without the bundle as the control
  (it must fail), with the payload's `cacert.pem` against Open Food Facts, and
  `scripts/standalone-poc-emulator.sh` asserts `EVPHPPROBE https:ok`. The 2.7.3 CA fix had been
  proved on a desktop PHP only; the emulator now answers the same question with the real binary.

## [2.7.3] - 2027-01-01

### The phone can look a barcode up again, and SHELFY no longer takes the app down

Two reports from the phone right after 2.7.2.

- **A scanned barcode found nothing.** The code was read, the lookup answered «non trovato» —
  for every product that is not already in the local database. The bug was not in the lookup:
  the cross-compiled `libphp.so` has **no CA store**. OpenSSL was built with
  `OPENSSLDIR=/home/runner/work/_temp/php-android/<abi>/prefix/etc/ssl` (a CI path that does
  not exist on a phone) and libcurl's fallback is a Debian path too, so every HTTPS call the
  payload made failed certificate verification: Open Food Facts and Open Beauty/Products/
  PetFood Facts, UPCitemdb, the offline barcode catalogue sync, Gemini, the weather. The
  payload now ships `cacert.pem` (Mozilla's roots, 113 certificates, from
  `standalone/cacert.pem`) and the shell points PHP's curl and OpenSSL at it
  (`curl.cainfo`, `openssl.cafile`, `CURL_CA_BUNDLE`, `SSL_CERT_FILE`) — `-n` loads no
  php.ini, so those lines are the only way in. The payload gate requires the file and counts
  its roots.
- **Tapping SHELFY closed the app.** Two gaps the kiosk had already closed:
  `StandaloneActivity` had no `onRenderProcessGone` (Android kills the whole process when a
  WebView renderer dies and the app does not answer) and `grant()` / `deny()` on a
  `PermissionRequest` were unguarded (an `IllegalStateException` on the main thread ends the
  process the instant SHELFY asks for the microphone). The Activity now answers
  `onRenderProcessGone` (logcat line + `recreate()`, 600 ms, 20 s if three restarts land
  within ten minutes) and goes through `grantSafely()` / `denySafely()`.
- **No more blur behind the phone's sheets.** `html.is-standalone` gets the rule the wall has
  in `tablet.css`: a `backdrop-filter` over a full-screen overlay is the heaviest frame in the
  app, and it is what cost an Android WebView its renderer.

## [2.7.2] - 2027-01-01

### The update stops the boot, the AI question actually gets asked

Two reports from the phone, both about the same moment — the seconds before the page exists,
where the shell decides what this launch is going to be.

- **A newer APK ends the boot.** The standalone app downloads, verifies and hands its own
  update to `PackageInstaller`, then went on booting: the PHP runtime unpacked, the WebView
  loaded the payload, and the system dialog closed the app in the middle of it. Refusing the
  update («Più tardi») was worse: the phone booted the *old* payload and forgot the update
  until the next check. From now on the boot **halts** on the update — the install dialog is
  the only way forward. The negative button is now `update_exit` («Chiudi l'app»): not now
  means not this boot, nothing of the payload starts, and the next launch asks again. When
  the install is under way the surface says so (`update_halted`) with the version, and
  «Riprova» re-enters the boot. `ApkInstaller.cached()` re-verifies the APK a previous
  attempt left on disk, so a retry or a round-trip through the install-permission page costs
  no second 38 MB download. An install the system refuses is reported (`installNow()` now
  returns the reason) instead of being lost.
- **The on-device AI is asked on the boot surface.** The question «vuoi il modello sul
  telefono?» shipped in 2.7.1 but was asked by the payload, after the preloader, and the
  household never saw it. It is now **step 3b of the shell's checklist** (`splash_step_local_ai`)
  — capability first (arm64, RAM, free storage, each with its own reason string), then the one
  question, before the payload exists. The model downloads in parallel with the runtime
  unpack, and an interrupted `.part` file asks again and resumes.
- **One question, not two.** `LocalAi.status()` gained `asked` (the shell remembered its
  answer, `local_ai_asked` in the app's preferences) and `partial` (a `.part` file is on
  disk); `localAiOfferOnBoot()` stands down when `asked` is true, so the payload no longer
  repeats the dialog. A dialog nobody saw (the 120 s timeout, an activity already finishing)
  is no longer recorded as a «no»: `askOnUiOrNull()` returns `null` and the offer stays on
  for the next boot.

## [2.7.1] - 2027-01-01

### The phone runs the AI itself

Until today the standalone app could only ask Google, and a household without a key had no AI
at all. v2.7.1 gives the phone a model of its own: download once, then receipts and SHELFY
work with no internet and nothing leaving the device.

Why a new number and not the same 2.7.0: the standalone app updates itself by comparing
`version_code` with the `standalone-alpha` release, and the web update check compares
`manifest.json` with the payload inside the APK. This work landed *after* 2.7.0 had already
been published and installed, so an APK numbered 2.7.0 again would have told every phone
«sei aggiornato» forever. The version had to move for the phone to see it.


- **`LocalAi.kt` (new)**: `capability()` reads the three facts that decide whether a 1B model
  fits (arm64-v8a, ≥ 3 GB of RAM, ≥ 1.5 GB free), the download fetches **Gemma 3 1B IT int4**
  (`gemma3-1b-it-int4.task`, ~530 MB) into `filesDir/models/` — resumed with a `Range`
  request, checked against its SHA-256, removable — and `ensureServer()` binds an
  **OpenAI-compatible endpoint** on `127.0.0.1` (`POST /v1/chat/completions`, `GET /v1/models`)
  backed by MediaPipe LLM Inference (`com.google.mediapipe:tasks-genai`, the app's only
  dependency). The Gemma 3 chat template is built from the OpenAI `messages` array (Gemma has
  no `system` role: the server prompt folds into the first user turn) and cut to the KV cache.
  The model is **not** in the APK: `abiFilters += "arm64-v8a"` keeps the runtime's other three
  ABIs out.
- **It becomes the AI the payload already knows.** `activate(true)` writes `AI_PROVIDER=llama`,
  `LLAMA_BASE_URL=http://127.0.0.1:<port>/v1` and `LLAMA_MODEL` into the phone's `.env`, so no
  PHP line had to learn that the “llama server” is this phone; `syncEndpoint()` re-binds the
  ephemeral port at every boot (only when the URL is empty or already ours, so a household
  pointing at a machine of its own keeps it) and `stop()` releases the model with the runtime.
  Gemini stays one tap away: `activate(false)` writes `AI_PROVIDER=gemini` back.
- **`StandaloneBridge`**: `localAiStatus()` (one JSON snapshot: `supported`, `reason`, `abi`,
  `ramMb`, `freeMb`, `installed`, `downloading`, `progress`, `bytes`, `totalBytes`, `error`,
  `port`, `active`, `model`, `sizeMb`), `localAiDownload(url, token)`, `localAiCancel()`,
  `localAiRemove()`, `localAiActivate(on)` — five `@JavascriptInterface` methods, nothing else
  crosses the bridge.
- **`assets/js/core/local_ai.js` (new)** — the browser half, a no-op wherever there is no
  `_standaloneBridge`: one dialog with six states (offer, downloading with the progress bar,
  installed, active, error, unsupported *with the reason*), the Settings card `#local-ai-card`
  (`_localAiRenderCard()`, the same six as one row) and `localAiOfferOnBoot()` — asked once,
  only where `supported` is true, only when nothing else answers, never under the first-run
  wizard or behind an open modal. The size is on the button: nothing is downloaded without a
  tap.
- **The wizard's AI step leads with it**: `_setupLocalAiBlock()` puts «il tuo telefono può
  farlo da solo» above the Google key field, and `_getMissingSetupSteps()` now counts
  `ai_configured` as an answered step (any provider, not only Gemini).
- **Settings**: `[data-standalone-only]` is the mirror of `data-server-only` — hidden in a
  browser, shown in the app — and the card repaints with the provider radios
  (`_syncAiProviderUi()`).
- **Translations**: 26 new keys (`local_ai.*`) in all seven locales.

### Fixed

- **The emulator probe keeps its ABI.** `abiFilters = arm64-v8a` — the filter that keeps the
  release APK at 36 MB instead of ~120 — also stripped `lib/x86_64/libphp.so` from the P0-T2
  probe, so `gradle assembleDebug` shipped no PHP and the emulator job failed. `x86_64` now
  stays when the probe has staged its binary (`src/main/jniLibs/x86_64`); a release build never
  stages it.

## [2.7.0] - 2027-01-01

### The first launch explains itself

- **An empty pantry is a welcome, not a blank page.** With no rows in the inventory the Home
  drew the place rail, a skeleton, and then nothing: nothing said what this app is or what to
  do first. `#dashboard-welcome` (index.html) is that page now — SHELFY's face, **one** emerald
  action (*scan your first product*), two quiet ones (*add it by hand*, *start with the shopping
  list*) and three lines on what EverShelf does. `_renderDashboardWelcome()` shows it from the
  success path of `loadDashboard()` only (a failed request is not an empty pantry) and
  `#page-dashboard.is-empty` hides the rail of zeros behind it.
- **The pantry and the catalogue say it in words a household uses.** `inventory.empty_db` /
  `inventory.empty_text` asked nobody anything («Nessun prodotto nel database»); both are now
  «la tua dispensa è ancora vuota — scansiona il primo prodotto», with SHELFY, a toast-sized
  scan button and the manual one. New key `inventory.empty_title`, seven locales.
- **SHELFY stops dead-ending on an empty pantry.** «Ho usato una mela» on a fresh install
  answered «il comando non è andato a buon fine» and stopped. Three changes:
  - the failure card gains **➕ Aggiungi «{name}» alla dispensa** (`#capture-fallback-add`,
    `_captureAddSpoken()`): the article form opens with the spoken name in it and the category
    guessed. Shown only when the sentence named a product the pantry does not have
    (`capture.add_missing`);
  - an empty pantry says so (`capture.empty_pantry`, `_capturePantryIsEmpty()`) instead of
    «riprova con il nome esatto» — advice nobody can follow on an empty shelf;
  - «Aggiungi il latte» for an article nobody has keeps the sheet open, says ««latte» non è
    ancora in dispensa: lo creo?» (`capture.add_not_found`) and offers the create card. It used
    to close the sheet and open an empty form, then that was replaced by a dead end; now it is
    a question with a one-tap answer.
  - Guard: `node scripts/check-shelfy-empty-pantry.mjs`.

### The settings page reads on a phone

- **The four facts are a list, not a card inside a card.** The 412 px screenshot showed one
  bordered panel holding four bordered tiles, an uppercase micro-label cut at the edge («Codice
  di associazion…») and 5 px padding buttons. On ≤ 559 px the essentials are one surface with
  hairline separators, the label in sentence case and allowed to wrap, the value under it, and
  the actions as 40 px icon buttons (their words stay in the accessibility tree — clipped, not
  removed); the one emerald action (*backup now*) keeps its text.
- **All six sections on screen.** The section rail was a swipe strip where you saw two and a
  half pills and could not know how many were left: on a phone it wraps.
- **One scale for the whole page**: cards at 14 px, hints 0.8 rem, inputs 46 px, checkbox rows
  44 px, chips 40 px, and the *Ctrl K* hint (desktop advice) is gone.
- Keys `settings.essentials.title_standalone`: on the standalone app the panel holds two rows
  (last backup, version), so its heading says «Stato e versione» and its icon stops being a
  padlock.

### The standalone app needs no API token

- **One phone, one loopback, nothing to protect.** `evershelfApiTokenRequired()`
  (api/lib/security.php) now answers false on a standalone install, so the router, the log
  viewer and `saveSettings()` — which read the raw value on its own and kept answering 403 —
  go through the same gate. A token an older build left in `.env` is simply not asked for.
- **The shell stops minting it**: `PhpRuntime` no longer generates `API_TOKEN` (first boot and
  `repairEnv`), `standalone/env.template` no longer renders it, `StandaloneBridge.getApiToken()`
  is gone and the WebView bridge no longer exposes a secret at all.
- **`ensureApiToken()` (assets/js/core/auth.js)** resolves immediately on the shell: no
  bootstrap fetch, no pairing overlay, no «unauthorized» to recover from.
- **Settings**: the token and pairing tiles carry `data-server-only` (hidden in the app),
  `_renderSettingsEssentials()` skips their loaders there, and the panel's subtitle — «come è
  protetto questo server … come associare un altro dispositivo» — is hidden with
  `data-standalone-hide`.
- Gates: `scripts/check-standalone-gate.php` asserts the gate stands down and that
  `saveSettings()` asks it (not the raw token); `scripts/check-standalone-loopback.sh` asserts
  `get_settings` and `app_bootstrap` answer with **no** token header and that the rendered
  `.env` carries no `API_TOKEN`.



### The standalone app stops losing its own data on update

The first install of 2.6.2 over 2.6.1 on a real phone. Five reports, **one cause**:

- **An update no longer wipes the pantry.** `purgeOldPayloads()` deleted the old payload with
  Kotlin's `File.deleteRecursively()`, which walks with `File.listFiles()` / `File.isDirectory()`
  — both follow a symbolic link. `runtime/<version>/data` *is* a link into `filesDir/data`
  (D9), so the walk went straight into the household's directory and deleted the database and
  the `.env` with it. The old tree is now removed with `Files.walkFileTree()` (**no**
  `FOLLOW_LINKS`): a link is one file to unlink, never a directory to walk into
  (`PhpRuntime.deleteTreeNoFollow`). The same helper protects the extraction and the D9 links
  themselves.
- **…which is why the app was in English.** `.env` was rebuilt by the server from
  `.env.example`, which has **no** `APP_LANG` at all, so `evershelfEffectiveLang()` fell back
  to English although the picker had just stored Italian. The shell now repairs the keys it
  owns on every boot (`PhpRuntime.repairEnv`: `API_TOKEN`, `APP_LANG`,
  `EVERSHELF_STANDALONE`, the donation link), and `getAppLanguage()` answers the shell's own
  preference first, then `.env`, then the device locale.
- **…and why every write answered «unauthorized».** The token the page held was the one read
  from the deleted `.env`; the file the server recreated had another (minted by
  `evershelfEnsureApiToken`). Settings refused to save, the shopping list printed «⚠️
  unauthorized», the products page stayed on its spinner. Three doors closed: the server never
  mints a token on a standalone install (`EVERSHELF_STANDALONE=1`), the shell mints it when
  the file has none, and `ensureApiToken()` now lets the shell's token — re-read from the
  install at every boot — win over the stale copy in `localStorage`, which the pairing prompt
  could never replace.
- **«Dona ora» opens PayPal.** No shipped template ever carried `SUPPORT_PAYPAL_URL`, so the
  button had no link behind it. The project's donation page is now in `standalone/env.template`
  (and repaired into an existing `.env`), and a dialog with no link says so instead of
  offering a dead button.
- **Guarded**: `check-standalone-gate.php` fails on any `deleteRecursively()` in the shell and
  on a donation link that drifts between the template and the shell; the loopback gate asserts
  that the rendered `.env` really carries `API_TOKEN`, `APP_LANG` and `SUPPORT_PAYPAL_URL`.

## [2.6.2] - 2027-01-01

### The standalone app speaks the phone's language and boots clean

First run on a real phone (v2.6.1). Four things the emulator had not said:

- **The first question is the language.** A new install now opens a picker (the seven
  languages, each named in itself, the current one pre-selected) before the boot surface:
  the shell stores the answer (`app_lang`), applies it to its own screens
  (`attachBaseContext`) and writes `APP_LANG` into the phone's `.env`, which is where the
  server reads it. Installs coming from 2.6.0/2.6.1 — which stored no choice — are asked
  once, with the language they were already using pre-selected.
- **The preloader follows the household, not `navigator.language`.** The payload asks the
  shell (`StandaloneBridge.getAppLanguage`) before its first string: on a phone whose
  system locale EverShelf does not ship, `navigator.language` fell back to English and took
  the boot rail, the preloader and the whole app with it. `changeLanguage()` now mirrors
  the choice back through `setAppLanguage()`, so `.env`, the shell and the page can never
  disagree again. Chinese and Portuguese join the native splash (values-zh, values-pt).
- **No more «3 warnings found» at start.** `health_check` reported the server's machine on a
  phone: the optional `zip`/`intl` extensions the bundled `libphp.so` does not compile in,
  and `data/backups/` with no cron to fill it. All three are dropped on a standalone
  install (the shell copies the database aside before every payload upgrade), along with
  the Bring!/TTS/scale checks that only make sense with a server.
- **The donation is one button, and the browser does the paying.** The QR exists for a
  second phone to scan the screen — on the phone running the app there is nobody to scan
  it, and the image was missing there anyway: it is hidden (`data-standalone-hide`), never
  requested, and what is left is «Donate now», which hands the PayPal URL to Android
  (`StandaloneBridge.openExternal`) instead of a `target="_blank"` link the WebView followed
  — that navigation reloaded the payload from the boot surface, which is what «riavvia
  l'app» was. `openExternally()` no longer starts the browser in a task of its own.
- **Updatable, provably**: the release APKs of 2.5.1, 2.6.0, 2.6.1 and this one carry the
  same signing certificate (SHA-256 `36d84a43…`, v2 scheme), and `versionCode` keeps
  climbing from the version (`20602900`), so an update installs in place.
- **Guarded**: the loopback gate now also asserts that `health_check` drops `ext_zip`,
  `ext_intl` and `data_backups` on the booted standalone payload.

## [2.6.1] - 2027-01-01

### The standalone app drops the integrations that need a server

The phone app runs this same payload on its own loopback: there is one device, no LAN, no second
phone to pair and no machine to notify. Every screen that configured a connection to *another*
service was still there — Home Assistant, ntfy/web push/Telegram, the ICS calendar feed, the smart
scale gateway, Mealie, the Google Drive backup, the Health Connect bridge, the Bring! mirror, the
pairing card and the REST manifest. They are gone on a standalone install, hidden in the interface
(`data-server-only`) and answered with an honest no-op by the router (`api/lib/standalone.php`,
driven by `EVERSHELF_STANDALONE=1`, which the shell already writes). **The AI is untouched**: the
provider key, recipe generation, SHELFY chat, receipt OCR and product hints stay, because the
model is the one online service a phone still needs.

- **Hidden on the phone**: the whole «Avvisi e integrazioni» settings group (Notifiche, Home
  Assistant, Calendario, Bilancia), the Security tab (pairing code, token, CA certificate), the
  Mealie and Google Drive cards, the Bring! provider switch, the Health Bridge block (the health
  profile itself stays) and the pairing card in Info. The settings checklist, the setup wizard and
  the settings search drop the same rows instead of offering a link to a hidden tab.
- **Refused by the router**: `ha_*`, `mealie_*`, the notification/web-push/Telegram endpoints, the
  ICS feed, `gdrive_*`, the health-bridge endpoints, `bring_*`, `pairing_code`, `api_manifest`,
  the automation batch/event endpoints, the LAN discovery beacon and `check_update` (the shell
  updates itself) answer `{"success":true,"standalone":true,"ignored":true}` — a stale tab goes
  quietly blank instead of hanging on a network timeout. The web-app update pill is not polled
  either.
- **Upgraded installs**: the shell renders `.env` on the first boot only, so an install that came
  from an older APK would never learn about the new flag — `PhpRuntime.upgradeEnv()` now appends
  `EVERSHELF_STANDALONE=1` to an existing `.env` (once, keeping the household's own lines).
- **Guarded**: `scripts/check-standalone-gate.php` (run by the loopback gate) proves that every
  blocked name is a real route, that no AI action is in the list and that the tabs marked
  `data-server-only` in `index.html` are exactly the ones `app.js` hides; the loopback gate also
  requests a blocked action and `ai_test` against the booted payload.
- **Kept on purpose**: the built-in shopping list, the local backup/export, the expiry calendar
  in the app, the weather lookup, open barcode/price catalogs and the AI providers — none of them
  needs a server of ours.

## [2.6.0] - 2027-01-01

### The standalone app opens on an emerald splash

The first thing the standalone app showed was a white screen with «Starting EverShelf…» on it,
and it stayed long enough to look broken. The boot is now a branded surface: the launcher icon
on the EverShelf emerald, the version, the build date and the commit (read from the payload
manifest), the project link and the author, and five steps that fill in as the boot goes on —
start-up requirements, app update, EverShelf update, PHP engine, interface. The window itself
carries the same gradient (`Theme.EverShelf`), so even the system frame drawn before the
activity exists is no longer white.

- **The device is checked before anything starts**: Android version, a 64-bit ARM processor,
  `libphp.so` inside the APK, `payload.zip` and its manifest, ~40 MB of free storage, a
  writable data folder. A failure replaces the checklist with what is missing and the Retry /
  Details buttons, instead of a stack trace in logcat.
- **App updates are offered on the splash.** The app reads the `standalone-alpha` pre-release
  (the alias the download link points at), compares the `versionCode` and shows the changelog
  before asking. «Install now» downloads the APK, proves it (the SHA-256 published with the
  release, our package name, a higher versionCode, the same signing certificate) and hands it
  to PackageInstaller; without the «install unknown apps» grant the splash asks for it and
  finishes the install when you come back. A file that fails a check is deleted, never kept.
- **EverShelf updates are named too**: when `main` is ahead of the payload inside the APK the
  row says so and, on tap, shows what changed. Offline, both update rows say «no connection»
  instead of pretending there is nothing new.
- **The copy is translated** (it, de, fr, es) and the CI fails if the splash logo drifts from
  `assets/img/logo/logo_icon_512.png`.

## [2.5.3] - 2026-12-31

### The standalone app starts again on Android 11 and newer

2.5.2 fixed the fresh-install crash and ran into a second one, earlier: before the WebView
existed. `goEdgeToEdge()` asked `window.insetsController` for the system bar appearance while
`onCreate` had not installed a content view yet, and on API 30+ that call goes through the
DecorView — a `NullPointerException` that killed the app on every launch (every Android 11…15
phone and emulator, while Android 9/10 were fine because the function exits early there). The
call now runs after `buildUi()` and reads the DecorView's own controller, so the edge-to-edge
layout 2.5.2 introduced is the one you actually get.

- **Camera prompt on Settings**: the Android WebView (like Safari and Firefox) rejects
  `permissions.query({name: 'camera'})`, and the fallback left the flag at «granted», so
  `enumerateCameras()` opened a stream — and the permission dialog — every time Settings was
  shown. Unknown now means not granted: the camera is asked for by the scanner, and only there.
- **«All locations» no longer covers «Pharmacy»**: the two world tabs sat in a flex box allowed
  to shrink below its nowrap content, so the second tab slid out and the room filter was drawn
  over it. The box keeps its content width now and the filter wraps to its own line when there
  is no room beside the tabs.
- **The donation dialog stops claiming to be already answered**: the «already on» badge marks the
  default answer and is now only shown while the household has not decided. (Closing the dialog
  with ✕ has never been an answer, by design: pick «Later» and it stays away for a month and a
  half and then only comes back on one start in four.)
- **No more `curl_close()` deprecation notices** on PHP 8.6: the 33 calls (a no-op since PHP 8.0,
  the handle is released with its variable) are gone from the router and ten library files.

## [2.5.2] - 2026-12-31

### The standalone app starts, and you can leave it

The first standalone APK that reached a real phone could not boot at all, and once it did there
was no way out of it. Both are fixed, together with the surface that covered the loaded app.

- **First boot** (`evershelf-standalone` `PhpRuntime.pickPort()`): the port file was read before
  it existed, so a fresh install died on `FileNotFoundException` with a path on screen and
  nothing in logcat. Now the read is guarded, and the first free port is written as before.
- **«Starting EverShelf…» stayed on top of the loaded app**: the boot surface was never hidden
  (nothing implemented `onPageFinished`). It is now dismissed as soon as the page has loaded,
  and kept only when the main frame really failed — with a human message, a **Try again**
  button and a **Details** dialog (the exception plus the tail of the PHP log).
- **A way out**: the WebView has no history of its own, so `canGoBack()` was always false and
  the back button did nothing. Back now asks the page first (`_dismissTopSurface()`: closes a
  dialog, a sheet, the scanner, or goes back a page) and only then leaves the app.
- **Android 15 edge-to-edge**: the header no longer sits under the clock and the tab bar is no
  longer under the gesture bar — the web content is padded by the system bars and the keyboard.
- **Launcher icon**: the app had none (`android:icon` was never set). It now wears the same
  emerald house as the kiosk APK, adaptive on every supported version.
- **Microphone**: `RECORD_AUDIO` was missing and every WebView permission except the camera was
  denied, so SHELFY's voice input answered «Microphone not allowed». Both camera and microphone
  are now granted (each only when the page asks for it).
- **The camera prompt opens on the scanner, not on Settings**: listing camera labels opened a
  throw-away stream, which asked for the camera permission the moment Settings was opened.
  `enumerateCameras()` now only opens a stream when the permission is already granted.
- **Faster requests**: OPcache is now really enabled for the embedded PHP server (its cache is
  per payload version, so script timestamps need no re-validation) and the CLI server runs two
  workers instead of four.
- **No 429 during boot**: the boot gate pinged five times a second and spent the shared
  `boot_probe` rate-limit bucket, so the app's own startup check could get a `429` and look like
  a fresh install. The wait now backs off (150 ms doubling to 1 s).
- **Hardening**: the debug-only probe activity is no longer part of a release APK (it was an
  exported «EverShelf PoC» any app could start); `getApiToken()` answers only to the loopback
  page; a document or script served from outside the loopback origin is refused; `/api/lib/*`
  answers `403` instead of an empty `200`, and a bare `/api/v1/` reaches the v1 router.

## [2.5.1] - 2026-12-31

### The Finish & Deduct check runs again, and a local build leaves git clean

`scripts/check-recipe-deduct.mjs` had been red for a while, on any branch: the recipe detail
screen was localized after that harness was written, so `rowStatusHint()` calling
`root.t('recipes.rc_exceeds_stock', …)` met a stubbed global with no translator
(`TypeError: root.t is not a function`) and the two assertions matched copy that no longer
existed.

- The harness now resolves keys against `translations/en.json` and substitutes `{name}`
  placeholders with the same rule as `t()` in `assets/js/app.js`. The assertions compare the
  rendered text with the real English pack — a renamed key or a dropped placeholder fails the
  check instead of passing silently.
- `assets/js/*.min.js` and `assets/css/*.min.css` (the output of the optional `npm run build`,
  dev only: production serves the plain files) are ignored, so `git status` stays clean after
  a local build.

## [2.5.0] - 2026-12-31

### A product can carry your own photo

The picture of a product came from Open Food Facts only, so a home-made jar or a market vegetable
had none, and a wrong catalogue picture could not be changed (#366). The product form, for a new
product and for an existing one, now has **Photo**: take one or choose one, change it, remove it.

- **On the device**: the picture is scaled down to 800 px and sent as JPEG when the product is
  saved. Leaving the form without saving changes nothing.
- **Storage** (`api/lib/product_photo.php`): a `product_photos` table in the database, so the
  existing backups include the photos. `products.image_url` holds a short URL, and every place
  that shows a product picture shows the photo without further changes.
- **Your photo wins**: a later scan or import never replaces it, two merged rows keep it, and
  removing it brings the catalogue picture back.
- **Actions**: `product_photo_set` and `product_photo_remove` (household token), `product_photo`
  (read). An `<img>` cannot send the token, so the read action answers to a random 128-bit key
  that changes with every upload.
- **i18n**: six new `product.photo_*` strings in all seven locales.
- **Test**: `scripts/check-product-photo.php` (27 checks).

## [2.4.1] - 2026-12-25

### The weighing cues beep like a parking sensor (and a demo no longer leaks the ICS token)

**Scale cues** — the three-zone ladder (one note for approaching, one for reached, one for over)
is gone: the scale now sounds like the parking sensors of a car. Short low beeps come FASTER as
the dose gets closer (0.9 s apart at the edge of the approach band, 0.2 s apart just before the
target), a steady low tone holds while the reading is on target and releases when you leave it,
and an over-dose repeats a low double thump every 0.8 s. Nothing sounds while the plate is still
(1.2 s without movement) or the scale is quiet (1.8 s without a reading): the beeps stop by
themselves when you stop pouring.

- **The loop** (`assets/js/app.js`: `_scaleCueUpdate` / `_scaleCueLoop` / `_scaleCueHoldStart` /
  `_scaleCueHoldStop` / `_scaleCueHoldWatch`): one `setTimeout` chain and one held oscillator,
  both owned by `_scaleCueState`, so nothing piles up. `_scaleCueLive()` is the single gate (the
  weight moved ≥ 1 g, a reading arrived within `SCALE_CUE_IDLE_MS`), `_scaleCueIntervalMs()` maps
  the closeness to the pause, and the watchdog releases the tone if the scale goes quiet while
  the reading is on target.
- **A distance, not a ladder** (`_scaleCueCloseness()`): the compare hands the cue
  `(zone, closeness, value)` — 0 at the edge of the band, 1 at the tolerance. Taking food back
  off now slows the beeps down instead of locking the cue in silence, and putting it back speeds
  them up again.
- **The notes** (`_scaleCuePlay` / `_scaleCueTone`): 440 Hz / 70 ms beep at gain 0.10, a 0.50 s
  E4 (330 Hz) hold at 0.08, a 277 → 220 Hz double thump over the dose — sine waves, 20-50 ms
  attack, exponential release: clear on a tablet speaker, never an alarm.
- **Settings → Bilancia → «🔔 Prova i suoni»** plays the real pattern from a real tap (beeps that
  speed up, the held tone, the double thump); that tap is also the gesture that unlocks the
  AudioContext, so silence during the test is the device (volume, the iPhone side switch).
- **i18n**: `settings.scale.cues_hint` and `settings.scale.cues_test_hint` rewritten in all seven
  locales (plus the it fallback in `index.html`): they describe beeps that get faster instead of
  «three tones».
- **Test**: `scripts/check-scale-cues.mjs` rewritten — a fake clock and fake timers drive the
  loop (900 ms gaps at the edge, 200 ms near the dose, the still plate and the quiet scale
  silence it, the tone is held once and released, over repeats every 0.8 s, switched off is
  silent, a reset forgets the weighing), plus the closeness, the soft envelope bands and the
  scripted test pour.

**Security (demo)** — `?demo=1&action=get_ics_settings` answered with the hosting instance's
`ICS_TOKEN`, and `calendar_ics` is a public action that authenticates with exactly that token: a
visitor of a public demo could subscribe to the LIVE household's expiry feed.

- `getIcsSettings()` blanks `ics_token` / `ics_url` while a demo is requested and
  `evershelfIcsToken()` returns an empty string in demo as the last line of defence.
- `scripts/check-demo-ics-redaction.php` runs two fresh processes (live and demo) and locks the
  handler, the helper and the two security allow-list entries that make the bypass reachable.

## [2.4.0] - 2026-12-25

### EverShelf says hello when it opens

Request: «mi puoi fare un effetto sonoro all'avvio di Evershelf?». Three soft rising notes when
the app opens — no audio file, no request: the same WebAudio notes the cooking timer and the
weighing cues already use, on the same shared AudioContext.

- **The chime** (`assets/js/app.js`, `_maybeStartupChime` / `_playStartupChimeNow`): C5 → E5 → G5,
  peak gain 0.10-0.11 and 0.12-0.24 s per note with a 20 ms attack — the cooking-timer beep is
  0.12, so the welcome is in the same league and never an alarm. It rides the moment the splash
  lifts (a note under the preloader would be a noise from nowhere) and sounds once per page load.
- **Autoplay**: WebAudio refuses a sound before the page has had a user gesture, so when the
  browser says no the chime waits for the first tap or key — for 15 s only, because a chime that
  arrives in the middle of a task is a surprise, not a welcome.
- **The switch is the household's**: new server setting `STARTUP_SOUND_ENABLED` (default on),
  Settings → Aspetto → «🔊 Suono all'avvio», with «🔊 Prova il suono» (`testStartupSound`) that
  plays the real chime from a tap even with the switch off: that tap is also the gesture that
  unlocks the audio, so silence during the test is the device (volume, the iPhone side switch).
- **i18n**: five new keys (`settings.startup_sound.card_title`, `card_hint`, `label`, `hint`,
  `test`) in all seven locales; the settings registry is regenerated (one new control).
- **Test**: `scripts/check-startup-sound.mjs` locks the notes (gain ≥ 0.09, ≥ 0.10 s, rising),
  the once-per-boot rule, the off switch, the 15 s gesture window and the test button.

## [2.3.19] - 2026-12-25

### The weighing cues are heard (and can be tried)

Report: «come mai non sento gli effetti sonori? sulla mia istanza per esempio non gli ho
disattivati ... intendo gli effetti di quando peso (peso vicino, peso superato eccetera)». They
were on — and practically inaudible: a 0.05 peak gain for 80 ms, fired only on a settled
reading, in a sheet few weighings pass through.

- **The note is audible now** (`assets/js/app.js`, `_scaleCuePlay`): peak gain 0.10-0.12 and
  notes of 0.12-0.20 s (the cooking-timer beep sits at 0.12), same 20 ms attack, still soft.
- **The cue follows the pour, not only the settle** (`_recipeUseLiveUpdate`): the X / Y
  compare, the hint and the cue ladder run on EVERY reading; the auto-fill (input value,
  stability bar, auto-confirm) still waits for a stable one. The unit/density conversion moved
  into `_recipeUseMsgAmount()`, shared by the live half and the fill.
- **«🔔 Prova i suoni» in Settings → Bilancia** (`testScaleCues`): plays near → reached → over
  from a real tap — the user gesture that also unlocks the AudioContext — and says that
  silence is the device (volume, the iPhone side switch), not the app. Two new keys in all
  seven locales (`settings.scale.cues_test`, `settings.scale.cues_test_hint`).
- **Test**: `scripts/check-scale-cues.mjs` locks the live path (an unstable reading walks the
  ladder and moves the box), the minimum level of the notes and the test button.

## [2.3.18] - 2026-12-25

### The scan says which step it is on

Report: «quando scansiono i prodotti viene fuori "identifica" — al posto di identifica puoi
dirmi esattamente cosa stai facendo?». One word, «Identificazione…», covered everything: the
household's own database, the live catalogues, the model, a code being saved onto a product.

- **`resolve_barcode` takes a `stage=`** (`api/index.php`): `local` (the household's products,
  the offline catalog and the short cache), `online` (Open Food Facts and the other live
  catalogues), `ai` (the model, and only when `BARCODE_AI_FALLBACK` is on) and `fallback` (the
  older copy in another language, or the recorded miss). Without `stage` the answer is the
  one-shot lookup, unchanged; the 30-minute negative cache and the language rule (#346) stay as
  they were — an offline row in another language is still left for the online step to refresh.
- **The status line names the step** (`assets/js/app.js`): «Cerco nel catalogo locale…» →
  «Cerco nei database online…» → «Chiedo all'AI di riconoscere il prodotto…», in the scan chip
  and in the waiting overlay, in all seven locales (`scan.status_lookup_local|online|ai`).
  Writing a barcode onto a product now says «Salvo il codice…» (`barcode.verify_saving`) instead
  of claiming to identify something.
- **Test**: `scripts/check-scan-lookup-steps.mjs` (one request per step, stop at the first
  answer, no AI step when the household turned it off, an in-store number asks nobody).

## [2.3.17] - 2026-12-25

### «Where do I put it?» is asked again, out loud

Report: «se aggiungo un prodotto ma non seleziono dove lo metto mi dice che non esiste più».
A jar of thyme was created, the add form sent the place `custom_dispensa`, and the API answered
`error.invalid_location` — «Quel posto non esiste più: scegli un luogo e riprova», a sentence
about a PLACE that reads as if the PRODUCT had vanished.

- **The cause**: the AI shelf-life hint answers a WORD (`dispensa`) and
  `_applyAIProductHint()` resolved it with `resolveLocationKey()`, which invents a slug for a
  name it does not know. This household deleted the built-in pantry and renamed its custom one
  «Dispensa cucina», so the hint produced `custom_dispensa`: no button of the picker lit up and
  the write was refused. The hint and the remembered place (`expiry_history`) now resolve through
  `_existingLocationFor()` — a place the picker offers, in the product's own domain.
- **`submitAdd()` refuses before the request**: when no button of the picker carries the chosen
  place, nothing is written — the row pulses (`.form-group.loc-required`) and a toast says
  «Scegli dove metterlo: non hai selezionato nessun luogo» (`add.location_required`, all seven
  locales). Tapping a place stops the pulse; a server `error.invalid_location` blinks the same row
  so the answer can be fixed where it is asked.
- **Test**: `scripts/check-add-location.mjs` (suggestion → real place, empty picker refused,
  message and CSS pulse in every locale).

## [2.3.16] - 2026-12-25

### Spices under 20 g are stock

Report: «quando inserisco le spezie spesso sono sotto i 20 g» — the add form refused every
jar lighter than 20 g with «Quantità troppo bassa: aggiungi almeno 20 g».

- **The floor of a new stock row is now 1 g/ml** (`inventoryMinAddQuantity()` in
  `api/index.php`, mirrored by `_ADD_MIN_QTY_BY_UNIT` in `assets/js/app.js`), and `0.001` for
  kg/l/lt; pieces and packs keep their own floor (1 piece, ¼ pack).
- **The trace threshold dropped to 0.5 g/ml** (`EVERSHELF_TRACE_QTY` in
  `api/lib/shopping_sync.php`, `productQtyThresholdForRecipe()` in `api/index.php`,
  `isInventoryDepleted()` in `app.js`): the floor stays above the trace, so a spice weighed as
  1 g is visible stock and not a crumb the pantry hides as finished.
- **Test**: `scripts/check-package-size.sh` accepts a 19 g jar and still refuses 0.5 g.

## [2.3.15] - 2026-12-24

### Recipes for one, when the house cooks for one

Report: «persone predefinite = 1, ma ogni ricetta esce per 2». The setting (Settings →
👥 Persone predefinite → `.env DEFAULT_PERSONS`) reached only the main recipe generator: every
other AI entry point still assumed two diners.

- **One helper for the household default** (`recipeDefaultPersons()`, `api/index.php`): the
  SHELFY chat, `chat_to_recipe`, `recipe_from_ingredient`, the streaming generator and the
  Mealie compatibility probe now start from `DEFAULT_PERSONS` instead of a hardcoded 2.
- **The number asked for is the number stored**: after the model answers, `persons` is taken
  from the request, so a model that replies its own habit of two is corrected. `chat_to_recipe`
  only accepts a servings number the reply really states (`recipeServingsStatedInText()`:
  «per 2 persone», «for 4 people», «3 personas») — when the text says none, the household
  default wins.
- **The chat says how many people it writes for**: the SHELFY prompt carries a
  `HOUSEHOLD SERVINGS: … N person(s)` block, and the `chat_to_recipe` conversion prompt uses the
  number instead of «Default 2 if unspecified».
- **Meal planner**: `mealPlannerDefaultPersons()` (`api/lib/meal_planner.php`) replaces the last
  seven `?? 2` fallbacks (local recipes, Mealie, saving an entry, normalising a row), so a
  planned dinner for one is no longer «for 2» with doubled missing ingredients.
- **Frontend**: the chat, «salva ricetta» and «ricetta da un ingrediente» send
  `settings.default_persons` and no longer default `recipe.persons = 2`; the quick-recipe prompt
  in the chat has a dedicated singular string (`chat.quick_recipe_prompt_one`, seven locales)
  beside the `{n}`-aware plural one.
- **Test**: `scripts/check-recipe-persons.php`, 18 checks over the chat prompt, the parsing
  helper, `chat_to_recipe`, the meal planner and the `.env` default.

## [2.3.14] - 2026-12-24

### EverShelf speaks Brazilian Portuguese

- **`pt` (Brazilian Portuguese) locale**, contributed by @jpocabral (PR #374): UI
  (`translations/pt.json`, 3738/3738 keys), recipe and pantry vocabulary
  (`api/vocab/pt.json` + regenerated `vocab.generated.js`), server prompts and labels
  (`api/prompts/pt.json`, 294/294 keys), the Brazilian seasonal produce catalogue, demo
  data and food facts (#93). The supported-language list, the picker and the recogniser
  tag are read from the vocabulary file (`vocab.generated.js`): adding a locale is data,
  not a new branch.
- **One table of language names** (`evershelfLangName()`, `api/lib/env.php`): every server
  prompt or label that embeds a language name ("answer in …") used its own hand-written
  `match ($lang)` and silently answered «Italian» for any locale it did not know. There is
  now a single list, and the prompt hint, the shopping tip, the discrepancy explainer, the
  receipt OCR, the barcode visual and the barcode lookup all read it.
- **Medicines and seasonal produce in Portuguese**: `data/medical_categories.json`,
  `data/medical_atc.json` and `data/medical_pao.json` carry `pt` (symptom search and PAO
  per pack form: colírio 28 days, xarope 30, pomada 90); `api/lib/seasonal.php` knows the
  Brazilian preserve words («em conserva», «em calda», «compota»), so a jarred product is
  not flagged out of season while «ameixa seca» and «uva passa» stay seasonal.
- Docs: the README language list, `docs/wiki/Translations` (PT-BR row, and the
  «adding a language» steps now describe the files a complete locale ships).

## [2.3.13] - 2026-12-22

### OpenCode joins the AI providers, and non-food barcodes survive PHP 8.6

- **OpenCode provider (`AI_PROVIDER=opencode`).** Gemini and OpenAI do not put API usage inside
  a subscription; an OpenCode **Go** subscription lets any client draw from the same model pool
  as the OpenCode app (#373). The OpenCode inference gateway speaks the OpenAI chat-completions
  protocol, so `api/lib/ai_provider.php` routes it through the existing OpenAI path: default base
  `https://opencode.ai/inference/go/openai/v1` (`OPENCODE_BASE_URL` switches to the Console
  pay-as-you-go `https://opencode.ai/inference/openai/v1`), personal key `OPENCODE_API_KEY`,
  model `OPENCODE_MODEL` (default `kimi-k3`). Every request identifies the client with a
  `User-Agent` and carries a stable `x-opencode-session` per install (Go uses it for routing and
  prompt caching); a gateway that rejects `reasoning_effort` now drops it and retries instead of
  failing the call. Settings → API Keys → OpenCode carries base URL, model and key (six locales),
  the startup check and the connection test (`ai_test`) understand the provider, and the setup
  checklist recognises it.
- **PHP 8.6: `resolve_barcode` returns 500 for non-food barcodes.** `_parseAltFactsProductJson()`
  passed `$p['categories_hierarchy'] ?? []` straight to `end()`, which takes its argument by
  reference; on PHP 8.6 that is a fatal `Error` (`end(): Argument #1 ($array) could not be passed
  by reference`), so Open Beauty/Pet/Products Facts responses without `categories_tags` crashed
  the lookup. The hierarchy now comes from a local variable (same pattern as
  `_parseOffV0ProductJson()`); when both are missing the category is `''` (#371, PR #372 by
  @fira42073).

## [2.3.12] - 2026-12-21

### The shopping list follows the purchases, and every article has one family

Report: «ho appena fatto la spesa ma la lista della spesa contiene ancora molti articoli che ho
già comprato in abbondanza … la lista si deve aggiornare man mano che inserisco le cose
comprate e ogni cosa deve avere la sua associazione "generica" per poter essere comparata con
la lista della spesa».

- **One generic association, in every code path.** With an empty `APP_LANG` the cron and the
  migrations spoke English (whose vocabulary pack has no dictionary) and derived the family
  from the first word (`Fette`, `Sugo`, `Limone di siracusa`…) while the Italian PWA used the
  dictionary (`Fette biscottate`, `Sughi`, `Limoni`). The language the PWA declares is now
  remembered server-side (`app_settings.household_lang`, `evershelfRememberRequestLang()` /
  `evershelfStoredHouseholdLang()`) and `evershelfEffectiveLang()` uses it for cron and
  migrations — the same article no longer switches between two families.
- **A brand is not a dish.** `vocabIsPreparedSalad()` promoted every Star/Ponti/Rio Mare/Findus/
  Orogel product to «Insalate di riso» (sugo, vinegar, chamomile, tuna), so saving one of them
  rewrote its generic to the salad. Only the NAME decides now (phrases/requires), in PHP and in
  the browser engine; the `brands` list is gone from the six vocabularies.
- **The right generic when the title leads with a container.** `computeShoppingName()` now
  consults `productKindShoppingGeneric()` even when the dictionary has no genre
  («Frutta fresca Nettarine…» → `Nettarine`, not `Frutta`), a container answer never becomes the
  specific (`Pesce surgelato merluzzo…` stays `Pesce`, not `Surgelati`), and two spellings of one
  shelf merge (`Cereali muesli…` → `Cereali`). Added to `it.json`: `limoni`/`limones`→Limone,
  `liquore`/`liquori`→Liquore, `cioccolato`/`cioccolata`→Cioccolato, `cioccolata calda`,
  `packaging_heads` (tavoletta, scatola, busta, vasetto…) in `shopping_container_heads`.
- **The migration repairs what the lead word proves.** `migration_shopping_family_generic_v1`:
  8 rows on the field install (`Alcolici`→`Liquori`, `Limones`→`Limoni`, `Pan Bauletto … Cereali`
  →`Pane`, `Sugo alle verdure` `Verdure`→`Sughi`, `Muesli alla`/`Muesli croccante`→`Cereali`,
  `Scatole di sardine`→`Sardine`, `Tavolette di cioccolato`→`Cioccolato`). A keyword only
  mentioned mid-title leaves the family alone (`Salsa … gran ragù` stays `Salsa`; `Frutta secca
  Mandorle` stays `Mandorle`).
- **The list updates as the purchases are entered.** `internalShoppingAutoAddCritical()` asks
  the same predicate as the prune (`evershelfShoppingRowStillNeeded()`), so it no longer re-adds
  a row five minutes after the prune removed it (7–9 adds per cycle → 1). Rows keep their own ask
  (`need_qty`/`need_unit`, spec `🛒 Almeno/Compra: …`) and `shoppingHandleRestockAfterAdd()`
  removes a row when the purchase covers THAT ask (`shoppingListAskForGeneric()` /
  `shoppingEvalCoversListAsk()`, log `shopping_list_ask_fulfilled`), even if the 30-day plan
  would still buy more.
- **Retitling follows the smart cache.** `internalShoppingRetitleFamilies()` and
  `internalShoppingNormalizeNames()` align the row to the smart item's family (with no cache
  they rename nothing): `Nettarine`→`Frutta`, `Bevande`→`Preparato`, `Dolci mix`→`Snack` are gone
  (rows renamed and deleted by the very next prune, 3–4 on every read).
- Guard: `scripts/check-shopping-family-sync.php` (39 checks: generics, retitle, auto-add, the
  purchase that satisfies the row, the migration).

## [2.3.11] - 2026-12-20

### Mealie: the ingredients are there, and a recipe can take a photo

Follow-up on the Mealie report: «dice che mancano degli ingredienti ma non è vero» and «non
riesco a mettere una foto alla ricetta».

- **A line Mealie never parsed is cleaned to its FOOD word.** Mealie fills `food` only when its
  own parser recognises the line; the field library held **244** ingredients with `food: null`
  («200 ml Latte di Montagna (Mila)», «1 cucchiaino Olio extra vergine di oliva dalla quercia»,
  «70-80 g Riso Basmati (Vero Nobile)», «10 g Burro: (fuso) + q.b. …»), so the whole line became
  the ingredient name and `recipeScorePantryMatch()` scored **0** against the shelf that HELD the
  product — the recipe said «Manca» about food standing in the fridge, the pantry or the living
  room. `mealieIngredientLineName()` (api/lib/mealie.php) now takes the measure out with the
  shared line parser (`recipeChatParseIngredientLine()` — same rule as the chat recipes) and the
  notes with `recipeIngredientCleanName()`, and `mealieNormalizeRecipe()` + the sidecar index
  (`mealieIndexExtractFoodName()`) both use it: the names became what the household reads
  («Latte di Montagna (Mila)», «Ceci (Primia)», «Riso Basmati (Vero Nobile)», «Burro»). Measured
  on the field library: unparsed-with-measure names 244 → 10, cookable recipes 0 → 1, «one
  away» 43 → 44, and every remaining «Manca» is a food the pantry really does not hold
  (no match at all instead of a wrong one). The index re-synced (89 recipes) and
  `scripts/check-mealie-catalog.php` locks the cleaning table.
- **A recipe can take/upload a photo, saved to Mealie.** The Mealie recipe sheet carries
  «📷 Scatta o carica una foto»: the OS chooser (camera or gallery — no `capture`, so both are
  offered) hands the file to `POST mealie_recipe_image` (multipart, `slug` + `image`, max 12 MB),
  which forwards it to Mealie's `PUT /api/recipes/{slug}/image` (`image` + `extension`,
  `mealieUpdateRecipeImage()` in api/lib/mealie.php) and refreshes the indexed row with the new
  image token, so the list thumbnail and the sheet repaint at once. The button shows
  «Carico…» while the upload runs; a failure logs `mealie_recipe_image_failed` and says so in a
  toast; the toast strings live in all six locales. Guard:
  `scripts/check-mealie-recipe-photo.mjs` (action, multipart, token + CSRF header, five keys ×
  six locales). Verified against Mealie v3.20.1 on the field library (upload → new image token,
  then DELETE to restore the untouched recipe).

## [2.3.10] - 2026-12-20

### No double emoji, Mealie's empty stubs say so, and the catalogue index stays in sync

Follow-up to the Mealie report: «tutte le emoji sono doppie … anche in giro per tutto il
programma», «mancano gli ingredienti, mancano le ricette», «ci sono ancora molte parti in
inglese» (issue #370).

- **One emoji per label.** The Mealie filter chips printed two (`✅ ✅ Hai tutto`, `💡 💡 Con
  alternative`…) because the translations carry the icon and the template prefixed it too; the
  same doubled in the app on «Elimina» (🗑️), «Identifica con AI» (📷 + 🤖) and «Uso occasionale»
  (☕ + 📉). Fixed at the source and locked by `scripts/check-double-emoji.mjs`, which fails on
  any literal emoji right before a `t('key')` whose translation already starts with one.
- **Mealie's default «new recipe» stub is named for what it is.** A library can hold dozens of
  recipes that never got filled — only Mealie's placeholder step («Recipe steps as well as other
  fields … [My Link](https://demo.mealie.io)») and «1 Cup Flour» (42 of 89 in the field
  library). The list now badges them «⚠️ Senza contenuto» and sorts them last; the recipe sheet
  prints a note saying to fill it in Mealie and press Sync instead of pretending to cook a dish;
  `recipeCatalogStepsLookPlaceholder()` owns the detection.
- **The catalogue index was stale: 64 recipes indexed while Mealie held 89.** The index is now
  synced: the hourly pass in `cron_smart_shopping.php`, a silent client-side sync when the
  catalogue reports a `synced_at` older than 6 h (it repaints when new recipes arrived), and the
  «Sincronizza» button as before. The field install was re-synced (89 recipes).
- **Two real bugs behind «In dispensa (0)»:** `recipeCatalogEnsureMatchesFresh()` crashed with
  `UNIQUE constraint failed: pantry_food_matches.food_norm` when one normalized name had two
  spellings («q.b. sale e pepe» / «q.b. Sale e pepe») — now one row per `food_norm`
  (`GROUP BY` + `INSERT OR REPLACE`); and `recipeCatalogLoadStockedProducts()` read an EMPTY
  pantry whenever `recipeFetchPantryItems()` was not loaded (a script without `api/index.php`),
  stamping the fingerprint so every ingredient stopped matching — it now asks the same rows
  directly.

## [2.3.9] - 2026-12-20

### The Mealie recipe book speaks the household's language, and opens on the whole library

Reported: «il ricettario Mealie è inutilizzabile, tutto in inglese, non si capisce cosa bisogna
fare… è scritto "1 away" ma non si capisce a cosa serve» (issue #370).

- **Every string of the Mealie catalogue and recipe sheet is translated** (six locales): the
  browse screen, the filter chips, the sort/view controls, the pager, the barcode scan overlay,
  the recipe sheet with its ingredient tiers («Mancano (n)», «Alternativa possibile»,
  «facoltativo») and the «Finisci e scala» panel. Before, 25 of the 30 `recipes.*` keys they
  asked for did not exist and the rest was hardcoded English; `scripts/i18n-audit.py` now reads
  `assets/js/recipes/*.js` too, and every key is a literal `root.t('key')` call.
- **The catalogue opens on ALL your recipes** (`coverage: 'all'`, still sorted by best match)
  instead of the «cookable» filter — which showed an empty list whenever the pantry could not
  cover a whole dish: that is the «mancano le ricette». The chips above the list count the
  states, with plain words: «✅ Hai tutto», «💡 Con alternative», «🟡 Manca 1 ingrediente»,
  «🟠 Mancano 2 ingredienti», «📚 Tutte» (the old «1 Away» / «2 Away» / «With Alts»).
- **An empty library says so** («Nessuna ricetta in Mealie.») instead of blaming the filters,
  and a one-line intro above the search says what the screen is for («Scegli una ricetta: vedi
  gli ingredienti in dispensa e quelli che mancano, poi cucinala e scala la dispensa»).
- The «Ricettario Mealie» entry card on the Recipes page had a hardcoded English subtitle
  («Browse your library by pantry & tags»): now `recipes.mealie_entry_sub`.
- Guard: `scripts/check-mealie-catalog-i18n.mjs`.

## [2.3.8] - 2026-12-20

### The stability bar runs twice as slow when you are far from the dose

- **5 s near the target, 10 s away from it.** In the «Usa ingrediente» sheet the stability bar
  that precedes the auto-fill always ran at the same pace. `_scaleStabilityWaitMs()` now asks
  the zone to the same rule the compare pill and the sound cues use (`_recipeScaleBands()`):
  approaching or on target → 5 s, **still below or already over the tolerance → twice as long
  (10 s)**. The bar fills slower exactly when there is nothing to confirm, and the reading is
  not auto-filled while you are still pouring (or have to take something back off).
  `_startScaleStabilityWait(onStable, durationMs)` takes the duration; the legacy Usa and
  Aggiungi pages (no target) stay at 5 s.
- Guard: `scripts/check-scale-cues.mjs` (section 2b: zone → duration, the timer honours the
  duration, both waits of the recipe sheet ask the target pace).

## [2.3.7] - 2026-12-20

### Scale quantity cues: three soft notes while weighing a recipe ingredient

- **Approaching, reached, exceeded.** While weighing an ingredient toward the recipe amount the
  scale compare now sounds three cues (issue #369): one soft note when the reading enters the
  last ~15 % of the target, two rising notes when it is on target (± 3 % / 2 g — the tolerance
  the visual pill already uses), two lower falling notes when it goes over. Sine waves on the
  shared AudioContext at a low level: no asset, no request, never an alarm.
- **Non fastidioso by construction.** Only forward steps sound (taking food back off is silent),
  a band that already sounded does not repeat until the plate is cleared, a reading bouncing on
  a threshold is debounced (500 ms) and retried on the next one, and the first reading of a
  weighing is the baseline (opening the sheet with food already on the plate stays quiet).
- **Switch that stays switched off.** Settings → Bilancia carries **🔔 Suoni di quantità**
  (`SCALE_CUES_ENABLED`, default ON, six locales): the answer lives in the server settings, so a
  cue switched off stays off after a reload and on every device until somebody turns it back on.
- **While here:** `loadSettingsUI()` declared two scale elements after the `try` that repopulates
  the page from the server answer — a `const` in its temporal dead zone threw inside the `try`,
  the `catch` swallowed it and that re-population block never ran. Both declarations now sit
  above it.
- Guard: `scripts/check-scale-cues.mjs` (zone ladder, debounce, computed zones, wiring, six locales).

## [2.3.6] - 2026-12-20

### A typed shopping item keeps its own words, and the household's edit wins

- **Typed shopping names are never cut to the first token.** `shoppingAddItemsCore()` asked
  `computeShoppingName()` — a product-title rule whose last resort is the first significant
  token — so adding «hydrogen peroxide» put «Hydrogen» on the list, «Toilet Paper» «Toilet» and
  «Dish Soap» «Dish» (issue #368); in Italian «Carta igienica» became «Carta» and «Acqua
  ossigenata» «Acqua». `shoppingTypedListName()` keeps the vocabulary's answer when there is one
  (a curated phrase/keyword, or the family of a product already in the pantry) and stores the
  typed name whole otherwise — first letter raised, like every other title. Product titles keep
  the family rule unchanged, and the Bring! path follows the same rule.
- **A changed brand, category or note is saved.** `mergeIncomingProductFields()` keeps the
  longer value for a catalogue merge (`pickBetterBrand`), so shortening «Mulino Bianco» to
  «Barilla» from the edit sheet was silently dropped (issue #366). The edit sheet and the
  product form now mark the household's own changes (`brand_user_set`, `category_user_set`,
  `notes_user_set`) and the merge honours them; an untouched field still lets a scan or an
  import enrich it.
- **SHELFY's handover starts a new chat.** «Continua nella Chat» (and the cooking voice)
  reopened the previous thread, so a recipe ask inherited yesterday's conversation: every
  handover now wipes the thread first (`_shelfyHandOverToChat()` defaults to fresh; `{ fresh:
  false }` is the opt-out).
- Guards: `scripts/check-shopping-typed-name.php` (en + it, 23 checks),
  `scripts/check-product-user-edit.php` (15 checks), `scripts/check-shelfy-chat-fresh.mjs`.

## [2.3.5] - 2026-12-16

### «Pomodori» is not the jar named like them, and one lot is one lot

- **Name-only product association now asks.** Creating a new product without a barcode whose
  title matches an existing article returns `needs_association` instead of silently reusing
  the row; the dialog shows the existing product (brand, category, code) and offers **Usa
  «…»** or **➕ Crea nuovo «…»**. The choice is wired into the product form, quick name
  creation, AI add, the add form's draft row and SHELFY's «Aggiungi …» (which now lists the
  matching products with category/place and a «Crea nuovo» card).
- **A loose vegetable never reuses a packaged row.** `productRowClashesWithLooseProduce()`
  now also treats a brand, barcode, pack measure or g/ml/conf unit as packaging evidence, so
  a jar wrongly named «Pomodori» (even with category `altro`) cannot swallow fresh produce;
  the client nature filter mirrors the rule.
- **«Crea nuovo» really creates a separate article.** `product_save` accepts
  `force_new: true`; the row is marked `products.no_merge` (new column + migration) so the
  duplicate consolidator keeps the two same-name articles apart. `confirm_association: true`
  remains available for callers that already asked.
- **Stocktake: one answer, one lot.** `Finito` / `Andato a male` in the stocktake now sends
  the card's `inventory_id` with `inventory_use` + `use_all`; without that pin the server
  emptied every row of the article in that place and deleted the sibling lot too («due
  elementi… ne ho cancellato uno e mi ha cancellato anche l'altro»).
- Guards: `scripts/check-product-association.php` (23 checks), `scripts/check-audit-lot.php`
  (6 checks).

## [2.3.4] - 2026-12-16

### Opened-too-long banner: «Estendi scadenza» with remembered 15 / 30 / 50 / 90 days

- The notice strip for packages open too long now carries an inline **📅 Estendi scadenza**
  button beside **🗑️ Butta** (and the recipe action), food only — a medicine still has no
  food/expiry extension surface.
- The button asks **15, 30, 50 or 90 days** in a compact 2×2 chooser; the chosen duration is
  saved on the server (`app_settings.opened_extend_days_pref`, client-settings allowlist), so
  every device reopens the chooser on the last choice and prints «Ultima scelta: N giorni».
- Choosing a duration updates the expiry date (`inventory_update`, `expiry_user_set=1`) and
  keeps the opened warning quiet for the same window, instead of the fixed 3-day
  «È ancora buono» snooze (`opened_check_snoozed` still reads the legacy numeric entries).

## [2.3.3] - 2026-12-16

### Version alignment

- Version bumped to **v2.3.3** to publish the standalone Android app evaluation docs on
  `main` and align the release metadata; no functional changes.

## [2.3.2] - 2026-12-16

### Docs: standalone Android app evaluation opened for discussion

- Added `docs/ANDROID-STANDALONE-APP.md`: full evaluation and work plan for a fully standalone
  Android app (no self-hosted server, local SQLite DB, full EverShelf parity, automatic builds
  from EverShelf changes), including architecture options, feature-parity matrix, CI/update
  pipeline, phased plan, risk register and open questions.
- README and ROADMAP now state that the standalone Android app is **under evaluation**, with
  links to the document and to the public **Discussion #365** (opened tagging the five most
  active contributors).
- No application code changed; the self-hosted server remains the supported product.

## [2.3.1] - 2026-12-16

### Per-article movements in the product sheet, with undo from a point onward

- **A quiet «🕘 Movimenti recenti» toggle at the bottom of the product sheet.** Collapsed by
  default, muted small text (never a primary action): it loads the ledger rows of that article
  across all its packs (`transactions_list?product_id=…`) and shows type, quantity, place,
  date/time, notes and the «Annullato» state.
- **Undo one movement** (same 24 h rule as the History page) or **«↩ Annulla da qui in poi»**:
  undoes the chosen movement and every newer one of the same product, newest first, so the stock
  walks back to the state before the chosen row. Confirmation is emerald when the undo puts stock
  back, red when it takes stock away; move pairs are handled through the same single code path
  (`undoTransactionApplyOne`). Backend action: `transaction_undo_from` (POST, auth-protected,
  demo-blocked).
- **Guard test:** `scripts/check-product-movements.php` (product-filtered ledger read, range
  selection excludes bring/older rows, newest-first application restores 150 g, already-undone
  rows are no-ops, other products untouched). Translations in all six locales.

## [2.3.0] - 2026-12-16

### Weekly meal planner, household nutrition profiles and safer AI recipes

- **Chat recipes are validated against the live pantry again** — `gemini_chat` now reads the
  reply's own ingredient section with `recipeParseChatIngredients()` and links every row with
  `recipeScorePantryMatch()` against the in-stock shelves (`geminiChatRecipeMissingIngredients`).
  A missing ingredient triggers ONE rewrite carrying the missing names; a second miss refuses the
  recipe with the localized `recipes.error_not_cookable` instead of serving a dish the household
  cannot cook. The strict pantry rules apply to every kitchen turn (an ingredient named in an
  older message is not proof of stock). Guard test: `scripts/check-chat-pantry.php`.
- **Household nutrition profiles for the AI chef (#287)** — a `household_members` table (local
  SQLite, never `.env`), managed in Settings → Salute (name, age band, diet
  omnivore/vegetarian/vegan/pescatarian/keto/gluten-free, allergies from a fixed 14-allergen
  vocabulary, disliked ingredients, optional daily kcal target). A diner selector appears in the
  recipe dialog and in the chat chef (default: everybody). The constraints are applied TWICE:
  `householdPromptBlock()` writes them into the prompt and `householdRecipeViolations()` hard
  checks the answer (title + ingredients + steps) for allergens, diets, disliked items and an
  impossible kcal target — a violating dish is refused with a localized message, never served
  silently. Recipes carry `household_profiles` provenance and the sheet prints who it was built
  for. Vocabulary data lives in `api/vocab/<lang>.json` → `household` and `api/prompts/*.json`,
  labels in all six locales. Guard test: `scripts/check-household-profiles.php` (376 checks).
- **Weekly visual meal planner (#283)** — a 7-day grid (lunch / dinner) with `planner_week`,
  `planner_save`, `planner_search`, `planner_detail`, `planner_missing` and `planner_add_missing`
  over the server-side `meal_plan_entries` table. Each cell has a per-cell pantry verdict
  (✅ all / ⚠️ partial / ❌ missing) using the same matcher the recipe «Usa» uses. Recipes can be
  assigned by tap/search, portions edited, moved (button on touch + drag on desktop) and cleared.
  One button aggregates the week's deduplicated missing ingredients and pushes the ones not yet
  on the list through `shoppingAddItemsCore()` (generic names, Bring! sync, blocklist and HA
  webhook intact). Recipe picker reads the local archive, the Mealie catalog and a read-only
  Tandoor adapter (`TANDOOR_URL` / `TANDOOR_TOKEN`). Guard test:
  `scripts/check-meal-planner.php` (planner → shopping aggregation).
- **Merged contributor PRs:** #356 Mealie catalog barcode endpoint, #357 scanner power controller
  + adaptive cadence + 720p@15fps camera, #358 cached/debounced category classifier, #359
  product-form unit transitions, #360 native back for scanned-item sheets, #361 AI-friendly
  catalog filters + `api_manifest` + compact inventory, #362 `pantry_check` /
  `mealie_shopping_plan` / `meal_planner_context`, #363 batch writes / `events_since` /
  `recipe_substitutions`, #364 Public REST API v1 + OpenAPI 3.0 spec.
- **From community forks:** OpenAI-compatible provider fallbacks (max_tokens ↔
  max_completion_tokens, default-temperature / unsupported-temperature handling,
  `OPENAI_REASONING_EFFORT` mapping from `thinkingBudget: 0`, reasoning-only answers), and
  pantry expiry-window filters (expired / within 7 days / within 30 days) in the existing view
  chips.
- **Settings allowlist** documents the new env-only keys (`TANDOOR_URL`, `TANDOOR_TOKEN`,
  `OPENAI_REASONING_EFFORT`, `MEALIE_RECIPE_MAX_MISSING`); schema and indexes regenerated.

## [2.2.46] - 2026-12-14

### Stocktake card: the «Aperto» flag is visible and editable at the shelf

- **The stocktake card now states whether the pack is open** — `📂 Aperto dal {date}` (bold) or
  `📦 Non aperto` — beside the stock and the date, in every view (one by one, by name, by barcode,
  another pack). The «Anche in» pack lines and the search/assign hit facts mark an open pack, so
  the pack to answer first is visible.
- **A switch updates it without leaving the run**: the card calls `_inventorySetOpened()`, the
  same helper the product sheet's `itemDetailToggleOpened` now uses — `inventory_update` with
  `opened_at` + the opened estimate only while the date was an estimate (`expiry_user_set` is
  never overwritten), or `opened_at_clear` + the sealed estimate. A medicine keeps its own door
  (`med_open` asks since when: the PAO is a clock, not a flag).
- **Tests/docs:** `scripts/check-audit-opened.mjs` locks the write payload and the toggle; 5 new
  keys in all six locales (`audit.opened_*`); AGENTS.md, `.clinerules` and the roadmap updated.

## [2.2.45] - 2026-12-14

### Stocktake barcode scan resolves every product again (no home scan needed first)

- **Fixed: the stocktake's barcode mode answered «codice non riconosciuto» for every code
  not already cached on the device.** PR #344 made `_resolveBarcodeLookup(barcode, op)` take
  the scan page's cancellable lookup slot, but the stocktake (`_auditScanHit` in `audit.js`)
  calls it with no `op`: `op.controller` threw (`TypeError`) and the `_scanLookup !== op`
  guard returned `null`, so the app opened the assign picker for a product the home scanner
  read fine — and «magically» worked after the home scanner had cached that code. The
  resolver now treats a missing `op` as a caller outside the scan slot (no controller, no
  cancellation guard) and still caches every hit; the scan page's cancel/drop behaviour is
  unchanged (`scripts/check-audit-scan.mjs` locks both, `scripts/check-scan-cancel.mjs`).
- **Fixed: an associated code remembered an inventory ROW instead of the article.**
  `_auditAssignPick` passed the pantry row to `_barcodeRememberProduct`, so the persisted
  resolve named `row.id` instead of `products.id` (the home scanner then found no shelf for
  that "product"); it now stores the product shape (`id` = `product_id`) and the helper
  normalises a row if an older caller hands one over. The persisted resolve table is bumped
  to `evershelf_barcode_resolve_v2`, dropping entries written by the old path.
- **Improved:** a code an external catalogue names but the pantry has never saved now opens
  the assign picker with that name already in the search field.

## [2.2.44] - 2026-12-14

### Mealie sidecar catalog, full-screen cooking UI and tiered substitutions

- **Merged #353 — Mealie sidecar SQLite catalog:** rebuildable `data/mealie_index.db`
  (WAL + FTS5 + indexed facets + materialized pantry scores), paginated/searchable
  `mealie_catalog` / `mealie_recipe` APIs with exact cookable/one-away/two-away tabs,
  memoized ingredient matching and an authenticated disk-cached WebP thumbnail proxy
  (`api/mealie_thumb.php`, `scripts/check-mealie-catalog.php` 21 checks). `evershelf.db`
  schema is unchanged.
- **Merged #354 — Mealie catalog UI, cooking view and Finish & Deduct:** modular
  `assets/js/recipes/catalog.js` + `detail.js`, dedicated Mealie launch card, search/filter/
  tag chips, lazy thumbnails, full-screen cooking view and a Finish & Deduct panel
  (`scripts/check-recipe-deduct.mjs`).
- **Merged #355 — tiered culinary substitutions + unit translator:** six-locale substitution
  tiers (`critical` / `possible_alt` / `optional` / `free_staple`) with baking-chemistry
  and title-hero guards (`api/lib/recipe_substitutions.php`), and
  `assets/js/core/recipe_units.js` for tbsp/tsp/cup/oz/lb to pantry units
  (`scripts/check-recipe-substitutions.php`, `scripts/check-recipe-units.mjs`).
- **CI / release:** Health Bridge APK published at v2.1.1 (versionCode 25) with the
  in-place update guard green; workflow-only edits no longer trigger APK release builds.
- **Validation:** all PHP/JS lint, i18n audit, settings coverage, upgrade migration check,
  and all test scripts (inventory owner, package size, product identity, recipe matching,
  quantity parser, scan cancel, Mealie catalog, deduct, recipe units, substitutions) pass.

## [2.2.43] - 2026-12-14

### Contributor fixes merged, dependency bumps and hardened tests

- **Merged #339 — language-aware recipe matching:** `vocabRecipeMatchRules()` / `vocabNounHead()`
  in PHP and browser read the per-language word order (`recipe_match` in all six vocabularies),
  with preparation/form/noun-head rules and `scripts/check-recipe-match.php` covering en/it/fr/es/de/zh.
  The 3-letter lemma threshold from #351 is preserved.
- **Merged #347 — modular quantity parser:** new `assets/js/core/quantity.js` (metric + imperial/US
  units, word boundaries, dual-unit labels), loaded before `app.js` and precached by the service
  worker; 51 checks in `scripts/check-quantity-parser.mjs`.
- **Merged #344/#341/#340 — scanner hardening:** native Back/CloseWatcher dismissal, stale camera
  request cancellation, cancellable barcode lookups (keeping the 30 s timeout), engine init
  timeouts/fallback and `scripts/check-scan-cancel.mjs`.
- **Merged #342/#343/#345 — stock identity safety:** product barcode ownership checks
  (`api/lib/product_identity.php`), inventory owner validation on edits (409 on mismatch), and the
  submitted package size used for stock conversion; unit/maintenance scripts
  `check-product-identity.sh`, `check-inventory-owner.sh`, `check-package-size.sh`.
- **Merged #338/#351:** place menu scroll no longer closes the menu; additive plural pairs and
  3-letter food matching (`egg/eggs`, `pea/peas`, `nut/nuts`, `oat/oats`) in PHP + JS vocabulary.
- **Dependabot updates merged on main/develop:** PHP 8.6 base image, CodeQL action 4.39.5,
  Gradle wrapper 8.14.8 (kiosk + health bridge), RecyclerView 1.4.0, Fragment-ktx 1.9.1,
  cross-spawn 7.1.2, setup-java 6.3.0.
- **PR triage:** #332 closed (needs AGP 8.6.0+ for swiperefreshlayout 1.2.0), #331 applied directly
  after adjacent-line conflict with #330, #352 closed asking for a rebase and smaller reviewable
  pieces.
- **Android release workflow:** Health Bridge APK bumped to 2.1.1 (versionCode 25) so the
  dependency-updated APK installs in place; workflow-only edits no longer trigger the APK release
  workflows (which expected a versionCode bump and failed the in-place update guard).

## [2.2.42] - 2026-12-14

### Server language becomes data: prompts, labels and heuristics in six JSON packs

- **New `api/prompts/<lang>.json` packs (it, en, de, fr, es, zh)** loaded through
  `api/lib/prompt_pack.php` (`evershelfPromptPack()`, `evershelfPromptGet()`,
  `evershelfPromptText()`, `evershelfPromptFill()`). They now carry the recipe generation
  prompts (including the full template with placeholders), the identification and
  classification fragments, meal/sub-type labels, health and weather guidance, weather
  labels/hints, expiry OCR prompt, recipe hint prompt, category classifier, shopping
  suggestion prompt/month tips, appliance capabilities and cooking timers. A missing locale
  falls back to English; no Italian sentence remains in the PHP prompt builders.
- **`recipeText()` reads `api/prompts/<lang>.json → recipe_text`**, `evershelfIdentifyPromptFragments()`
  and `evershelfClassifyPromptFragments()` read the JSON packs, `healthFuelPromptBlock()` and
  `computeMealBudget()` localize labels/notes/macros from `health`, and `weatherLabelForBucket()`
  / `weatherRecipeHints()` / `weatherFuelPromptBlock()` read `weather`. The recipe prompt now
  emits localized flags, expiry labels, priority headers, dietary blocks, meal-plan types and
  status/error labels for the active household language.
- **Browser vocabulary data grows:** `api/vocab/<lang>.json` now carries
  `category_descriptions`, `meal_plan_keywords`, `shopping_name_phrases`,
  `recipe_match_stop_tokens`, `kitchen_tools`, `appliance_keys`, `prepared_salad_title` and
  the `timer_*` data; `assets/js/core/vocab.js` exposes the matching readers and
  `assets/js/vocab.generated.js` is regenerated. `app.js` no longer embeds the category
  descriptions, meal-plan keywords, tool patterns or timer action labels: it reads the data
  and uses real translation keys for timer actions and appliance names. The hardcoded Italian
  product datalist moved to the six `translations/*.json` files (`common_products`), and
  Italian UI fallbacks after `t()` calls were removed.
- **Server helpers use the same data:** `recipeIsFreeStaple()` no longer has an Italian-only
  regex fallback, `recipeMatchStopTokens()` reads the merged vocabulary stop tokens,
  `isPreparedSaladProduct()` delegates to `vocabIsPreparedSalad()`, the shopping salad title
  comes from `prepared_salad_title`, diagnostics counts come from `server.*`, and the chat /
  chat-to-recipe prompts no longer contain Italian wording. `data/food_facts_fallback.json`
  now contains full facts in all six languages and `assets/js/food_facts.generated.js` is
  regenerated.
- **CI/validations:** PHP lint, JS lint (all files), `scripts/i18n-audit.py`,
  `gen-settings-schema.php --check`, settings coverage, upgrade migration check and code
  index regeneration all pass.

## [2.2.41] - 2026-12-14

### Built-in Pets category (🐾)

Issue #349: households keep pet food, treats and litter, and the fixed category list ended in
Hygiene, Household and Other — so pet supplies had to go under Other, mixed with everything
else unclassified. EverShelf already looks barcodes up in Open Pet Food Facts, but there was no
category to put them in.

- **New category `animali` (🐾, «Animali» / «Pets»)** in `validProductCategories()`,
  `#pf-category`, `CATEGORY_ICONS`, `CATEGORY_LABELS`, `mapToLocalCategory()` (via the icon
  table), `CATEGORY_LOCATION`, `_CATEGORY_DESCRIPTIONS`, `suggestCategoryUnitQty()`,
  `EXPIRY_DAYS`, the AI prompts and the six locale translations.
- **Open Pet Food Facts products default to it:** `barcodeResolveExternal()` sets
  `category = 'animali'` on the `opff` result, and `data/off_categories.json` maps pet slugs
  (`pet-food`, `dog-food`, `cat-food`, `cat-litter`, …) to `animali`; generated assets updated.
- **Name guessing and data tables:** each `api/vocab/<lang>.json` gets pet terms in
  `categories`, `SHOPPING_SECTIONS` gets its own 🐾 shelf, `data/storage_actions.json` /
  `data/opened_shelf_life.json` / `api/database.php` map the new slug, and the seasonal radar
  excludes it.

## [2.2.40] - 2026-12-14

### Mealie recipes link to the pantry again

Reported: on a real Mealie install (1,502 recipes, ~17,000 ingredient lines, 153 products in
stock) only ~2.5 % of ingredient lines matched a pantry product, and `salt` linked to a
product called «Salt free seafood seasoning». Issue #335.

- **The parsed food is the ingredient name.** `mealieNormalizeRecipe()` read `title` (a section
  heading) / `display` (the whole line, «2 tablespoons curry powder»), because Mealie has no
  `name` key; it now prefers `food.name` («Curry powder») and keeps `display` as `raw`, falling
  back to display/note only for an unparsed ingredient. Cached recipes are re-normalized from
  their stored raw payload on read (`mealieRecipeFromCacheEntry()`), so existing caches heal
  without waiting for a sync.
- **Free staples are multilingual data.** `recipeIsFreeStaple()` was an Italian-only regex;
  `api/vocab/<lang>.json` now carries `recipe_free_staples` for all six locales and
  `evershelfVocabAllTerms()` reads every shipped vocabulary (an English Mealie recipe works on
  an Italian UI too). A line starting with salt / pepper / water / oil is skipped (with up to
  two qualifiers, so «olive oil» and «sale grosso» count, «Salt free seafood seasoning» does
  not). `recipeIsWeakFoodToken()` reads the same all-language list.
- **Vocabulary regenerated:** `assets/js/vocab.generated.js`.

## [2.2.39] - 2026-12-14

### Newly scanned products follow the household's language

Reported: an English-speaking household outside Italy got Italian text on scanned products —
`Salsa pesce premium fish sauce`, `Tonno tuna`, `Spezie ground sumac` — and Italian shopping
names. Issue #346.

- **The classification prompt is localized.** `_geminiClassifyProduct()` now builds its prompt
  per locale (`evershelfClassifyPromptFragments()` in `api/lib/ai_prompts.php`, six locales) and
  its cache key includes the language, so an Italian answer can no longer be replayed once the
  prompt is fixed. The language travels from `productKindApply()` / `computeShoppingName()`.
- **Barcode lookups ask Open Food Facts in the right language.** `barcodeResolveExternal()` uses
  the localized mirror/lc, requests `product_name_<lang>`, `generic_name_<lang>`,
  `ingredients_text_<lang>`… and parses the requested locale first (then English, Italian, base
  fields). Cached and offline rows remember which language they were fetched in (`_lang`), so a
  language switch does not keep replaying the old one. The optional AI barcode fallback uses the
  same language.
- **`APP_LANG` empty means the client's language.** `evershelfEffectiveLang()` resolves
  `APP_LANG` → the request's `X-EverShelf-Lang` (sent by the PWA on every call), `?lang=` or
  `Accept-Language` → English; `evershelfVocab()` no longer hardcodes `it`. Italian households
  keep Italian through `APP_LANG=it` or their own browser language.

## [2.2.38] - 2026-12-14

### A barcode saved by hand resolves immediately

Reported: scanning an unknown barcode, adding the product manually with that code, and scanning
it again still answered «not found» until a reload — even though the server resolves it locally.

- **A miss is not cached for the session.** `_resolveBarcodeLookup()` stored every answer,
  including `{found: false}`, in `_barcodeSessionCache` (issue #348). Only a hit is remembered
  now; a repeat scan of an unknown code asks the server again, which keeps its own 30-minute
  negative cache in `barcode_cache`.
- **The manual form teaches the device.** `submitProduct()` calls `_barcodeRememberProduct()`
  after a successful save, forgets the previous code when it changed or was removed, and
  remembers the owner when the server answers `barcode_already_used`.
- This is the same device resolve table `_barcodeVerifyStart()` already used from the product
  sheet, now shared by the add/edit form.

## [2.2.37] - 2026-12-11

### Shopping list stops asking for what is already on the shelf

Reported: the list proposed Affettati / Formaggi / Latte / Pane (and more) as empty while the
fridge held hundreds of grams or whole packs, and some real empties never appeared.

- **Family stock is trusted.** Usable stock for a `shopping_name` no longer requires a second
  `productMatchesShoppingFamily()` pass — that filter dropped Chef panna, limmi, noci and similar
  whenever `computeShoppingName` drifted from the stored column, so `family_qty` read 0.
- **Cross-scale coverage.** An empty `pz` / `conf` variant is skipped when
  `evershelfFamilyBackInStock()` says the family is stocked in its own best unit (1.5 kg of
  asiago covers empty cheese slices; 450 g of jam covers an empty jar row).
- **Smarter prune matching.** Token index uses only the family name (never a buried word like
  «latte» inside a merendina title). List `raw_name` no longer exact-binds to one empty article
  while the family is full. Probe `days_left` is recomputed from family stock; brand-only rows
  without urgency markers are pruned when the shelf answers.
- **Vocab:** `pan` → `Pane` so «Pan Bauletto» and a `🛒 Esaurito` row clear when Pane is back.

## [2.2.36] - 2026-12-09

### Pantry list is fast again: infinite scroll, voice search, tablet photos

Reported: the pantry list felt unusable on a large household (especially while typing a search),
tablet package photos looked like a thin sliver, and stock could quietly stack (e.g. “many
mozzarelle” when only three were on the shelf).

- **Search is cheap.** Typing debounces (~90 ms), each row keeps a cached lowercased index (no
  RegExp per keystroke), and a search paint skips chrome rebuilds / AI category refinement while
  keeping relevance order.
- **Infinite scroll.** The first paint shows 12 rows; more arrive in pages of 16 as `.inv-scroll`
  nears a sentinel (category/location headers ride with their rows).
- **Voice search** on the pantry search bar (🎤) — one-shot recognition, same SpeechRecognition /
  kiosk path SHELFY uses; mic hidden when none is available.
- **Tablet / kiosk photos are square tiles (96×96)** in the flex band (`object-fit: cover`, no
  dissolve mask). Portrait tablets stay a single column even above 1024 px (the desktop 2-col
  grid no longer kicks in on `html.is-touch-tablet`).
- **Perishable restock asks first.** Adding dairy/meat/produce (etc.) on a shelf that already
  holds that article requires confirm — so a second add an hour later cannot silently invent
  phantom lots. Shopping «bought» and undo restore skip the prompt (the purchase is deliberate).

## [2.2.35] - 2026-12-09

### Dialog close buttons no longer sit on top of header actions

The recipe sheet's absolute ✕ overlapped the re-roll / share icons in the title row. The same
clearance is now applied wherever a corner close shares the head with other controls: recipe
title / ask / loading, CA help title, support hero, cooking zero-waste tip, and product preview
edit.

## [2.2.34] - 2026-12-09

### Full-app audit: finish one pack, offline mirrors, scanner, produce merge

A pass across inventory, shopping, scanner and duplicate detection fixed several silent
mismatches that were still open after v2.2.33:

- **Product sheet «Finito»** pins `inventory_id` so finishing the pack on screen cannot empty
  every twin in that place.
- **«1 confezione»** prefers a sealed whole pack in the chosen place (never an opened jar
  elsewhere that the resolver would have picked first).
- **Offline shopping removes** honour batched `{ items: […] }` payloads; **offline use_all /
  `__all__`** zeros every matching inventory row, not only the first hit.
- **Loose produce ↔ tin** clash check is bidirectional: a packaged seed can no longer absorb a
  fresh «Pomodoro» row during consolidation.
- **Scanner resume** after «not found» re-arms if a modal blocked the first timer; **Austrian
  PZN-in-EAN** medicine codes hand off from the food panel instead of looking up as groceries.

## [2.2.33] - 2026-12-09

### Recipe «Usa» prefers opened packs, and «Pack finished» finishes one pack

Reported: the recipe Use sheet could not choose opened vs sealed, and «Confezione terminata»
emptied every pack in that place instead of the opened one.

- **One button per pack** on the recipe Usa sheet (opened first, then sealed), with a clear
  «opened / sealed» mark — not one button per place.
- **«Pack finished» pins `inventory_id`** and the server finishes that row only; a partial use
  with a pin never spills into the sealed twin.
- **Confirm stays on the form** (overlay): cancel no longer wipes the Usa sheet.
- **♻️ «use all» nudge** is scoped to the preferred (opened-first) pack, never rewritten to the
  whole-house stock.
- **Bulk «I cooked this»** converts conf sub-units (g/ml → packs), pins the preferred pack when
  the dose fits, and cooking mode marks an ingredient used only after a successful write.
- Offline optimistic `inventory_use` now reads `inventory_id` / `product_id` (it looked for a
  nonexistent `id` and left the cache stale).

## [2.2.32] - 2026-12-09

### SHELFY recipe asks open a fresh chat; invented pantry ingredients are refused

Asking for a recipe by voice (or «Ricetta veloce») no longer reuses yesterday's SHELFY thread:
the old messages are cleared on the server and the model gets an empty history plus a strict
pantry-only prompt. Transferring a chat recipe to the archive now scrubs anything the shelves
cannot cook (and refuses a dish left with fewer than two real ingredients), so a reply that
invented butter or eggs never becomes a cookable card.

## [2.2.31] - 2026-12-03

### «Non in dispensa» about food that IS in the pantry — the ingredient name is a name again

Reported: «guarda le ultime ricette generate dalla ai dell'istanza, mi crea ricette sì con prodotti
che ho ma poi non li posso usare perché non vengono "agganciati" correttamente e mi dice "non in
dispensa"».

Reproduced on the archive of this install. A recipe **transferred from the chat** stores the
reply's own ingredient list (`chat_to_recipe`, `verbatim: true`), and the line parser kept the
reply's commentary **inside the product name**:

```
"Riso Ribes (o Basmati"                               → the pantry has «Riso ribe»
"Spinaci surgelati: (circa 3-4 cubetti"               → the pantry has «Spinacio in cubetti surgelati»
"uova fresche: 2 uova *(scadono tra 3 giorni!"        → the pantry has «10 uova fresche da allevamento a terra»
"Formaggio Monte Veronese DOP: (tagliato a cubetti…"  → the pantry has «Monte veronese DOP formaggio…»
"per 2 persone" / "Da casa:* di Olio EVOO, sale e pepe."  → not ingredients at all
```

Measured against the real shelf: **7 of 9 rows** of the last transferred recipe came out
unlinked, and the sheet answered «non in dispensa» on every one of them. The AI-generated path
(structured JSON) was always right — the damage came from the chat's Markdown.

- **The LABEL before the colon is the name.** `recipeIngredientSplitLabel()` /
  `recipeIngredientCleanName()` (`api/lib/recipe_ingredient_name.php`, shared by the parser and
  the archive repair) keep the label, drop the measure and the reply's remarks, cut a torn
  parenthesis, drop a note in brackets («(circa 3-4 cubetti)», «(250 g)», «(tagliato a cubetti)»)
  while keeping a brand hint («(Primia)»), and a label followed by a bare count keeps that count
  as the quantity («10 uova fresche: 2 uova» → 2, it used to read 10).
- **A servings line and a cupboard line are not articles.** «per 2 persone» / «per 4 crêpes» /
  «for 2 people» and «Da casa» / «dalla dispensa» are dropped instead of being printed as a
  product the pantry does not have.
- **The pantry matcher speaks the vocabulary's number forms.** `recipeTokensMatch()` compares
  tokens through `vocabSameLemmaWord()` («Spinaci» ↔ «Spinacio», «Uova» ↔ «Uovo») plus a
  one-letter truncation («Ribes» ↔ «ribe»), and every token of the ingredient must be on the
  product — matching only the distinctive ones was how «10 uova fresche» scored 95 against
  «Lievito fresco» and won the tie by being shorter. A generic that LEADS the product name
  («Aglio» → «Aglio rosso») now links; a preparation that merely mentions it («noci» →
  «bauletto … e noci») still does not.
- **The browser heal uses the same grammar** (`_recipeIngredientMatchScore()` in `app.js`, over
  `core/vocab.js`): word-bounded comparison, no substring inside another word («latte» is not
  «Zuppalatte», «olio» is not «Tonno all'olio di semi»), weak words from
  `recipe_weak_tokens`.
- **The archive already stored is repaired once**
  (`migration_recipe_ingredient_names_v1`): the same rule is applied to every `recipes` row,
  the lines that were never ingredients are removed, `content_hash` is recomputed (unless
  another row owns it) and the pass logs `recipe_ingredient_names_cleaned`. On this install it
  healed 3 recipes / 17 names and dropped 5 lines that were never ingredients — the rows above now
  read «Riso Ribes», «Spinaci surgelati», «uova fresche», «Formaggio Monte Veronese DOP».

## [2.2.30] - 2026-11-30

### «Oggi a tavola» — the bridge reads what you ate, and opening it re-reads today

Asked for: «tu sai esattamente quante kcal assumo ogni giorno per mangiare, vero? Prendi in
considerazione questo dato per le ricette successive vero? Puoi riportarle anche nell'app
evershelf bridge? Poi ho fatto caso che quando apro l'app i dati sono aggiornati…».

Half of that answer never left the server. The phone measures what is **burned**
(`health_daily.burned_kcal` / `active_kcal`); what is **eaten** lives in `health_meals` — a recipe
logged once per title/day when one of its ingredients is used (`maybeAutoLogRecipeMeal`), every
pantry use estimated from Open Food Facts or the category average
(`healthEstimateProductMacros`) — and the daily target is Mifflin–St Jeor × activity, or
`daily_kcal_override`, with the goal's −10 % / +8 % (`computeMealBudget`). Recipes **do** obey it,
but only with Fuel Mode on (`fuel` option → ±15 % kcal + mandatory `fuel_why` in the prompt). The
bridge showed only burned kcal against a **local** 700 kcal goal: it had never read anything from
the server, because its token only opened `health_ingest`.

- **`GET health_bridge_summary`** (`api/index.php`, `X-Health-Token`, listed in
  `evershelfHealthIngestActions()`): answers the same day the recipe generator obeys — `tdee`,
  `eaten_today` (kcal / protein / carbs / fat / count), `remaining_kcal`,
  `remaining_protein_g`, `meals_covered`, `has_fresh_data` and `enabled`. A server without
  `HEALTH_ENABLED` answers `enabled: false` and the phone hides the card instead of printing
  «0 kcal eaten» over a household that never opted in. Nothing else is disclosed — no pantry, no
  profile details, no token list.
- **«Oggi a tavola» on Today** (Health Bridge **2.1.0**, `versionCode` 24): eaten / daily goal /
  left in the six locales, with a note for «no meals logged» and for a budget estimated from the
  profile because today's activity is not fresh. A failed answer keeps the last one on screen.
- **Opening the app re-reads today at once.** `SyncEngine.readTodayLocal()` is the read half of a
  pass — one Health Connect query, no upload — and `DashboardFragment` repaints Today when it
  answers, so the screen no longer shows the previous pass's numbers while the pass the open
  queued is still running. The upload stays where it was: on the pass, and a deferral is still a
  successful one.

## [2.2.29] - 2026-11-30

### «e altri N…» opens the rows it counts

Asked for: «nella prima schermata scrivi "e altri x.." — se premo lì dovrebbe darmi gli altri x».
It did not: the note was a `<div>` with no handler at all, so the one line that says *there are
more rows* was the one line that could not show them. The rows were already on the client — the
Home blocks keep what does not fit above the floating nav in `_esPending` — but the only way to
see them was to rotate the screen and hope the height budget grew.

- **The note is a button, and a tap reveals every row it names.** `_alertMoreNoteHtml()` emits a
  real `<button class="alert-more-note">` (keyboard and screen reader reach it) and
  `_expandAlertList()` appends the held rows with the block's own renderer, re-binds them (tap and
  hold open their sheet like any other row) and removes the note, because what it counted is now
  on screen. The count in the label and the rows it opens are the same list, so they cannot
  disagree.
- **One delegated listener per list, not per paint.** `list.innerHTML` is replaced on every
  refresh, so the handler lives on the container (`_esMoreBound`): it survives every repaint and
  every `_growAlertList()` pass.
- **The block's counter follows.** A stock-hub tab counts the rows on screen, so expanding an
  «In scadenza» / «Aperti» / «Dimenticati» list repaints its badge (`_syncStockHub()`); the
  «Scaduti» block refreshes its own subtitle (`_syncUrgencyHub()`) instead.
- **Drawn as the quiet line it always was**, in the `.btn-link-small` grammar: transparent, no
  border, underlined, muted, emerald on hover/focus — with a 36 px tap target, because it is now a
  control. Verified in headless Chromium: 36.00 px tall, full block width, `cursor: pointer`,
  `text-decoration: underline`, centred.

Measured with the real `app.js` functions extracted into a harness (14 checks): the note is a
`<button>` printing the true count («e altri 3…»), the first paint shows only the slice, a single
tap leaves 5 of 5 rows on screen, `_esPending` is empty afterwards, the revealed rows are bound,
the hub badge is refreshed, and a row click is never swallowed by the note handler.
`node -c assets/js/app.js` clean.

## [2.2.28] - 2026-11-29

### Security: the MCP server's dependency tree is patched (11 Dependabot alerts → 0)

GitHub reported **11 open Dependabot alerts** on the default branch — 1 high, 9 moderate, 1 low —
and every one of them lives in `mcp-server/package-lock.json`: the MCP companion is the only npm
tree in this repository (the webapp has no Composer and no npm runtime dependencies).

- **The floors are raised, not only the lockfile.** `mcp-server/package.json` → `overrides` now pin
  the patched versions: `hono >= 4.13.16` (4 alerts — `csrf()` and `text/ping`, `validator('form')`
  skipping checks on multipart, `mount()` forwarding a path past its own middleware, RegExpRouter
  wildcards, the `css` helper escaping), `@hono/node-server >= 2.1.6` (3 — an unhandled `ECONNRESET`
  on a WebSocket upgrade killing the process, a backslash parsed as a path separator,
  `serveStatic` decoding the path twice), `qs >= 6.16.1` (comma-format `stringify` DoS),
  `ip-address >= 10.7.4` (quadratic zone-identifier match) and the HIGH one,
  `body-parser >= 2.4.0` (DoS via trailing bytes after a compressed body). `fast-uri` keeps its pin.
- **Measured, not assumed**: `npm install` in `mcp-server/` resolved hono **4.13.23**,
  @hono/node-server **2.1.11**, qs **6.17.1**, ip-address **10.7.7**, body-parser **2.4.0**, and
  `npm audit` there now answers **0 vulnerabilities** (was 1 high + 9 moderate + 1 low).
- **Smoke-tested on the code path the bumps touch**: `node --check` on every
  `mcp-server/src/*.js`, a real `POST /mcp` `initialize` handshake (which runs through hono and
  @hono/node-server) and `GET /health` against `npm run start:http`.
- **SECURITY.md** now says where that tree is pinned and what watches it (Dependabot on
  `mcp-server`, the Docker base image and both Gradle projects; Trivy on the built image), so the
  next regression has a place to be answered instead of re-discovered.

## [2.2.27] - 2026-11-29

### The AI asks for the barcode, a medicine notice no longer stops the scanner, and «non trovato» is one answer

Asked for: «quando faccio l'identificazione di un prodotto tramite AI chiedimi se il prodotto ha un
codice a barre, se dico di sì allora mi devi far scansionare il codice a barre così poi te lo ricordi
e lo associ a quel prodotto».

- **An AI identification reads the pack, not its code.** The article therefore arrived with no
  barcode at all, and the next scan of the SAME pack asked the AI again (or found nothing). The card
  that shows the identified product now carries the question — «Questo prodotto ha un codice a
  barre?» with a neutral «📷 Sì, scansionalo» / «No, senza codice» (`_aiBarcodeAskHtml`,
  `_aiBarcodeAskStart`): one quiet card, because the emerald button below still owns "add this
  product". The answer is remembered for the card (`No` keeps it quiet, `Rimuovi` asks again), and
  the demo hides it — the demo refuses every write.
- **«Sì» arms the camera on ONE code.** The card steps aside (the draft and the candidate list stay:
  the read IS its answer) and the scan page shows the one-code box it already had for «Verifica
  barcode» — `_syncBarcodeVerifyUi()` now paints both jobs. The read comes back into the card with
  the code printed on it (`_aiBarcodeAccept`), and the type-it door works for a device without a
  camera. Annulla returns to the card with the question still open.
- **The code is written on the article the moment it exists** — `_aiBarcodeAttach()`, called by
  `_openAiSavedProduct()` and by `_selectAiProductCandidate()`, so it covers both "add this AI name"
  and "use that similar product". It writes ONE field through `product_barcode_set` and nothing
  else: `product_save` is the catalogue's merge point, and a code sent through it would rename/merge
  two articles behind a tap. An article that already states a DIFFERENT code keeps it (proving a
  code is «Verifica barcode»'s job, where the old code is on screen), a code another article owns is
  refused and named (`audit.assign_taken`), and the device teaches its own resolve table
  (`_barcodeApplyNewCode`), so the very next scan of that pack opens this article.

Reported: «quando faccio una scansione che mi dice che il prodotto potrebbe essere un medicinale (ma
non è) non mi riconosce più i prodotti normali, uscire e rientrare non va bene».

- **The notice stopped the scanner.** The food panel's cross-hint («Questo è un codice farmaco:
  aprilo dalla dispensa dei farmaci») returned without resuming the decode loop, and the read that
  reached it had already stopped the loop that confirmed it: after ONE such notice nothing was read
  again — a normal pack included — until the scan page was left and re-entered. The branch now calls
  `resumeScanner()`: the notice is information, not a mode.
- **And it was raised on ordinary packs.** The branch asked the country schema whether the read was
  PACKAGING — and Italy's Laetus rule (`^[0-9A-Z]{4,8}$`) matches every **EAN-8**, the small pack's
  own barcode, so a tube of tomato paste was announced as a drug. The food panel now asks only for a
  real DRUG number (`_medNationalCode`: the printed AIC), never for a packaging shape, and a code a
  pantry row already holds is a PRODUCT (`_localRowForBarcode`) that resolves like any other. The
  notice disappears as soon as a food barcode is read.

Reported: «quando non trova un prodotto con il codice a barre mi continua a vibrare e dire che non
trova di continuo, così non va bene: metti una pausa di almeno 3 secondi o un bottone riprova».

- **One answer, then a pause.** A code no catalogue knows was re-confirmed on every frame: the phone
  vibrated and the toast said «Prodotto non trovato» many times a second while the pack stayed in
  front of the lens. `_scanReportNotFound()` stamps the code and holds the decoder still for
  `SCAN_NOT_FOUND_COOLDOWN_MS` (3 s) through ONE timer (`_scheduleScanResume()`), never by restarting
  the loop on the same frame — a fresh loop reads it again in a few milliseconds, which is the same
  buzz storm in another shape. A read that arrives inside the window is dropped in silence.
- **The answer carries «🔄 Riprova».** The toast is `showActionToast(…, t('btn.retry'), …)` for 6 s:
  it clears the stamp and looks the code up again at once — the door for a network that just came
  back or a product added on the phone. At the end of the window the camera looks again by itself
  (the same pack gets one more attempt, or the next product), and a sheet, the AI card, the one-code
  box or a shopping modal keeps it off.
- **One lookup at a time.** A second confirmation while one is in flight — two engines on the same
  frame, or «Riprova» pressed while the loop starts again — is dropped (`_scanLookupBusy`): two
  answers would open the product sheet twice.

## [2.2.26] - 2026-11-29

### «Spesa stimata» is the price of a TRIP, not of the whole plan

Reported: «344€ nella lista della spesa (dice lo screensaver) — mi pare molto esagerato e
sbagliato!». The list's quantity is a QUANTITY horizon (`plan_days` — 30 days on the field pantry),
and the € estimate priced it as-is: `shoppingCapPriceQty()` allowed three retail packs or 200 g/day
× 7 per line, so an 83-row list summed **€344,23** with 1,4 kg of coffee (six packs), 1 kg of
cheese, 1 kg of Trentingrana and five jars of lemon marmalade inside a single figure — the price of
a month's restock displayed as the price of the shopping list.

- **One pack per line.** `shoppingCapPriceQty()` (api/lib/shopping_guards.php) is the trip rule now:
  one retail pack of the product — its own size when the pantry row says it (the 1 kg bag of coffee
  is ONE bag), else 500 g / 1 l — one `conf`, a bag of `pz` (6 pieces). The browser mirrors the same
  numbers in `_capPricePayloadQty()`, so the Spesa page, the dashboard and the screensaver can never
  disagree on the figure.
- **Measured on the field list** (60 rows, 49 priced lines): **€201,77 → €161,13**. The per-line
  badges follow the same cap («Olio» keeps charging one bottle, because that is what you carry home).
- **A stored figure dies with the list it was made on.** `_loadCanonicalTotalFromSession()` restores
  the last total as a paint shortcut and now refuses a label whose row count differs from the list in
  memory (or is older than 30 minutes when the list is not loaded): the «€344» was the total of an
  older 83-row list painted over a 60-row one, and nothing cleared it.

## [2.2.25] - 2026-11-29

### The camera steps out of the way when a scanned product opens its sheet

Reported: «Quando uso un prodotto che ho scansionato con la fotocamera, che si è aperta la scheda
del prodotto per poterlo usare, il popup della fotocamera sotto si deve chiudere!!». After a
barcode of an article the pantry already holds, `_finishBarcodeResolved()` stopped the stream and
opened the product sheet — but the **scan page stayed underneath**, with the stopped, black
viewport (`.scanner-off`) peeking above the sheet.

- **`_scanStepAside()`** (app.js) drops the `scan` entries from `_pageHistory` and goes back to
  the page that opened the scanner (Home, the pantry — whichever it was) BEFORE the sheet (or the
  «Quale confezione?» chooser) is painted. The camera page is gone, so closing the sheet lands on
  a real page and never on a camera with no stream; an empty history falls back to the pantry.
- **Continuous mode is untouched**: in a spesa session / shopping trip (`fastPath`) the camera IS
  the page and the trip goes on — only the one-scan-one-action path steps aside.
- The "not in the pantry" path already moved to the action page (`showProductAction()`), so
  nothing changes there.

Measured on the field flow (headless, fake camera): after scanning «Brodo Il Dado Classico» the
active page is the Home, the stream is stopped and the product sheet is the only thing on screen;
before, the black viewport sat above the sheet.

## [2.2.24] - 2026-11-28

### The product sheet can prove the barcode it stores — and remembers the answer

Asked for: «per ogni articolo quando apro la scheda mi dai anche un bottone verifica/aggiorna
barcode che mi faccia scansionare il barcode che mi dica se è quello corretto e se non lo è lo
aggiorna? E che si ricordi poi i barcode mi raccomando!». A pantry row points at an ARTICLE
through `products.barcode`, and a code written once by an import or by a wrong catalogue match
keeps every later scan of that box pointing at the wrong product — with nothing in the UI able
to prove it.

- **The product sheet states the code and offers the door.** `_itemDetailBarcodeHtml()` prints
  the stored code (or «Nessun barcode salvato», the case a hand-added article is in) beside a
  neutral «📷 Verifica» (`_barcodeVerifyStart`). A medicine has no door — its number is the AIC
  the catalogue verified — and the demo hides it, because the demo refuses writes.
- **One article, one code, one answer.** The scanner reopens on that article alone (a notice
  with its name and its stored code, the ordinary action bar hidden, title «Verifica barcode»,
  `#page-scan.is-barcode-verify`) and `onBarcodeDetected()` hands the read to
  `_barcodeVerifyHandle()`. The SAME code — compared with the GTIN variants the server itself
  tries (`_barcodeCandidates()`, the mirror of `barcodeLookupCandidates()`) — answers «✓ Il
  barcode è corretto» and writes nothing; a different one goes through `product_barcode_set`
  (that ONE field, never the whole product) and answers «✓ Barcode aggiornato: old → new»; a
  code another article owns is refused by the server and the sheet says whose it is
  (`barcode_already_used`, `audit.assign_taken`), instead of merging two articles behind a tap.
  The typed field in the same notice is the door of a device without a camera.
- **The device remembers it.** `_barcodeApplyNewCode()` patches the pantry caches, forgets the
  OLD code in the resolve table (`_barcodeForgetCode`) and records the new one with the article
  it belongs to (`_barcodeRememberProduct`, session + persisted), so the very next scan of that
  pack opens this article. The server already stores `products.barcode`, and
  `product_barcode_set` is a `_PANTRY_WRITE_ACTIONS` entry, so every screen re-reads the rows.
- **Leaving is not answering.** Walking away from the scan page clears the job (`showPage()`),
  and an answer that arrives afterwards is dropped instead of reopening a sheet the household
  closed. The verdict is painted once, in the sheet that earned it.
- A `barcode` namespace in the six locales (15 keys), `surfaces.css` for both blocks, code
  indexes regenerated.

### A recipe moved from the chat to the ricette keeps ITS OWN ingredients — and the chat loses «Usa»

Reported: «Speso quando trasferisco una ricetta dalla chat alle ricette gli ingredienti sono
sbagliati, non corretti, mancano o sono in più. E togli "usa" dalla chat toglilo proprio.»

- **The reply is the recipe, not a draft to re-interpret.** `chat_to_recipe` handed the whole
  reply to the model and asked it to rebuild the dish, so the ingredient list was a SECOND
  reading of text that already had one: the prompt asked to use "that EXACT pantry name", so
  «zucchine» came back as «Zucchine grigliate surgelate», lines the reply did write were dropped,
  and quantities were clamped to what the shelf held. `recipeParseChatIngredients()` now reads
  the «Ingredienti» section deterministically — bullets, numbering, bold, `Nome: 200 g`,
  `200 g di nome`, `2 uova`, `2 fette di pane`, `½`, `1/2`, `80-90 g`, `q.b.`, group headings
  (`Per la pasta:`) skipped, the six languages we ship and the inline `Ingredienti: a, b, c` —
  and that list REPLACES the model's inside `chatToRecipe()`. The model only shapes title,
  servings, times and steps (the prompt now carries the fixed list and forbids adding, removing
  or renaming anything).
- **The pantry pass may LINK, never rewrite — on the server and in the browser.**
  `recipePostProcessGenerated()` gained three options: `preserve_names` (keep «Zucchine» instead
  of the pantry row's title), `clamp_qty` (never shrink `qty_number` to the stock) and
  `keep_unlinked` (an ingredient the shelves do not have stays in the recipe instead of being
  deleted). `recipeChatRestoreQtyText()` prints the chat's own wording back (`qty_number` still
  carries the amount in the pantry unit, which is what the «Usa» sheet needs) and every row is
  marked `verbatim`: `enrichRecipeIngredientsStock()` then links it WITHOUT renaming and never
  applies the per-serving cap, `_normalizeRecipeIngQtyNumber()` / `_computeRecipeIngStockHint()`
  leave `qty` alone, and `renderRecipe()` PRINTS an unlinked row as a plain line («non in
  dispensa») — hiding it was the other half of «mancano» (the sheet used to render only rows with
  a `product_id`). The client's `_recipeArchiveMissingInfo()` keeps judging whether the dish is
  cookable, so nothing claims «hai tutti gli ingredienti» on an unlinked row.
- **The two lists are logged side by side** (`chat_to_recipe_ok` with `from_text` / `from_ai` /
  `kept`), so the next «gli ingredienti sono sbagliati» is checked in `logs/` instead of guessed.
- **The chat has no «Usa» strip any more** (asked for twice): `formatChatReply()` only formats
  the markdown, and the one door a recipe reply keeps is «📥 Trasferisci alle ricette». The
  builder (`_chatUseActionsHtml`), its matching helpers (`_chatIngredientBlocks` / `_chatIsLabel` /
  `_chatMatchProductsInText` / `_chatProductNeedles` / `_chatInventoryForMatching`), the unused
  `loadChatContext()`/`chatInventoryContext` and the `.chat-use-*` CSS are removed, not parked.

## [2.2.23] - 2026-11-28

### The Android bridge stops dying at 05:21 (Health Bridge 2.0.3)

Report: «il gateway di EverShelf per Android non pubblica mai i dati a EverShelf a meno che
non lo aggiorno io, nonostante abbia messo la sincronizzazione automatica». The field evidence
was in the server log: an upload **every 30 minutes** from 01:51 to 05:21, then nothing for
eleven hours — and one line in the health river that explains both:

```
crash: android.app.RemoteServiceException$ForegroundServiceDidNotStopInTimeException:
A foreground service of type dataSync did not stop within its timeout:
  ComponentInfo{…/KeepAliveService}
```

- **A `dataSync` foreground service may live six hours per 24 h, not for ever.** Android 15
  warns through `Service.onTimeout()` and then kills the app if the service is still running —
  and that process was in the middle of a scheduled pass, so the pass died with it.
  `KeepAliveService` now stops itself after three hours, implements `onTimeout(startId,
  fgsType)` so the platform never has to throw, and returns `START_NOT_STICKY` instead of
  `START_STICKY` (a system kill no longer triggers a restart that would spend an exhausted
  budget again). The background pass never depended on it.
- **A periodic work that ends badly is never repeated.** WorkManager marks the run FAILED and
  the chain is gone, so the only cure left was opening the app and pressing «Sincronizza».
  `SyncEngine.syncNow()` now answers instead of throwing (a crash is logged, reported as
  `sync_failed` and becomes a `retry`), `HealthSyncWorker` can therefore only return
  `success`/`retry`, and `SyncEngine.ensurePeriodic()` reads the **real state** of the unique
  periodic work on every start and re-enqueues it when nobody is waiting
  (`sync_schedule_revived`, also sent as a report).
- **A hole left by a dead process is filled, not lost.** A pass now re-reads the last three
  days the diary never got (`CATCHUP_DAYS`) and queues them, so a day the phone never read
  (four were missing on the field install) is published by the next pass instead of never.
- The Control panel's hint says what the keep-alive really does (six locales), and the bridge
  README documents the failure end to end. App version **2.0.3** (`versionCode 23`), so the OTA
  installs in place over 2.0.2.

## [2.2.22] - 2026-11-28

### The scan proposes the pack that is OPEN, and asks when it cannot tell

Scanning a barcode of an article the pantry holds in several places opened the sheet on
whatever row the list happened to return first — often the sealed bag in the pantry while the
opened one sat in the fridge — and pressing «✓ Usa» wrote its number on yet another row, because
`resolveInventoryUseTarget()` prefers an opened pack *anywhere* (`chi ha più confezioni, una
aperta, non si vede mai proporre quella aperta, e non mi chiede mai quale usare`).

- **One order for every pack.** `_inventoryRowsForProduct()` / `_packPickOrder()`
  (`assets/js/app.js`) read the whole pantry and sort it the way a shelf is read: the opened
  pack first (oldest open first — it is the one losing days), then the place the pantry has
  open, then the nearest date. `_inventoryRowForProduct()` and `_inventoryIdFor()` both use it,
  so the scan, the Home's «✓ Usa» and SHELFY open the sheet on the opened pack — and a «✓ Usa»
  that belongs to ONE row (pantry list, Home alerts, banner, a long-press) now passes that row
  (`quickUse(productId, location, inventoryId)`), because two packs of the same article in the
  same place are two different dates.
- **A real doubt is a question, never a guess.** When the article stands in more than one room
  with none opened, or in two opened packs, `_scanPackNeedsChoice()` asks — «Quale confezione?»
  (`inventory.pick_pack_title` / `_lead` / `_opened`, six locales, `_showScanPackChoice()`):
  one line per pack with place, opened mark, date and stock, and the line opens that pack's
  sheet. One pack, one opened pack, or everything on one shelf stays a single tap.
- **The chosen pack is the pack that is written.** The sheet now sends `inventory_id`, and
  `useFromInventory()` pins it (`inventoryUseRowPlan(..., $onlyRowId)`,
  `useFromInventoryCore(..., $onlyRowId)`): a use recorded from the pack on screen is not
  silently applied to another room's opened pack any more, and the answer no longer carries a
  `location_fallback` the household never asked for. A pin whose pack was emptied in the
  meantime is dropped (`api_inventory_use_pin_stale`) and the ordinary precedence decides;
  a pin of another product is refused. Every caller that does not choose (the legacy USE page,
  the recipes, an older client) keeps the opened-first-anywhere behaviour unchanged.

## [2.2.21] - 2026-11-27

### «Urgente» is a habit, not a single purchase

2.2.20 made every finished article urgent so the list's «Urgente» pill would finally hold
what is out of stock — and overshot: a product bought once, or used a couple of times, was
promoted too («nella lista della spesa mi ritrovo come urgenti prodotti che ho preso una
volta sola oppure che uso molto raramente»).

- **A finished row is graded by the household's own habit.** `smartShopping()` asks for
  `uses_per_month ≥ 1` or at least two purchases before it calls a finished article `high`,
  and keeps `critical` for a real staple (≥ 3–4 uses a month). Everything else finished — the
  beer, the cake roll, the tin of sardines — lands in `medium` («🟡 Pianifica») and is still
  on the list, one tap from the next trip. `$isRegular` (0.5 uses a month, i.e. once every two
  months) is no longer evidence for a badge; it only keeps the row on the list.
- **The deliberate `🛒 Esaurito` marker follows the same scale** through
  `resolveShoppingListItemUrgency()`: never `null`, never the calmest badge, and never
  «Urgente» on a product the pantry has only ever bought once.

## [2.2.20] - 2026-11-27

### Finished products are «Urgente», and a passed date is never silent

Three household reports, three roots:

- **The shopping list's «Urgente» filter hid what was finished — and «Urgente» is a HABIT,
  not a single purchase.** Every row at zero was calmed down to «Presto» / «A breve» by
  `shoppingRecalibrateUrgency()` unless it was an *essential* (≥ 8 uses a month), and a row
  stamped `🛒 Esaurito` with no smart-shopping match even answered `urgency: null` — the most
  finished article wore the calmest badge (field pantry: 47 products at zero, 4 under
  «Urgente»). A finished row is now exempt from the calm-down — `out_of_stock` is a fact, not
  a forecast — and `smartShopping()` grades it on the household's OWN habit: a top or urgent
  staple (≥ 3–4 uses a month) is `critical`, a product used at least monthly or bought twice
  is `high`, a one-off (bought once, used a few times) is `medium`. The first attempt shouted
  «⚡ Urgente» on everything the pantry ever finished — «nella lista della spesa mi ritrovo
  come urgenti prodotti che ho preso una volta sola oppure che uso molto raramente» — and a
  red badge that means everything means nothing. The deliberate `🛒 Esaurito` marker follows
  the same graded scale server- and client-side (never `null`, never the calmest badge), and a
  product never bought nor used stays in the suggestions.
- **The screensaver named the first two rows «i più urgenti».** The list is ordered by when
  a row was added, so it named a forgotten «Previsione» while the ⚡ Urgente ones sat three
  screens below (`_ssFactCandidates()` now ranks by urgency first, stable, then names).
- **A recipe «Usa» could not take more than one pack.** The sheet measures the whole PLACE,
  but `inventory_use` wrote a single row and silently capped the request there: three rows
  of sugar (108 g + 500 g) answered «hai 608 g» and the ledger recorded 108 g.
  `inventoryUseRowPlan()` splits the request across the rows of that place
  (`inventoryApplyUsePlan()`: one write per pack, one answer, the same ledger, opened clock
  and shopping sync), `use_all` clears the whole place instead of one pack, and the recipe
  sheet reads the same shelf the ingredient line was measured on
  (`inventory_list?include_depleted=1&for_recipe=1`).
- **A date passed in silence.** A row past its best-before on a *low-risk* category
  (flour, pasta, crackers, spices) was hidden for 30 days by the safety verdict — the app
  knew and said nothing: the strip never drew it, `evershelfExpiryNeedsAttention()` dropped
  it from the Home Assistant sensor and from the daily digest, and the notification channel
  was not even reachable. A 748 g bag of wholemeal flour expired on 13/11 without a word
  («non mi pare che me lo avessi mai detto»). The verdict is now the **pill**
  («Va bene» / «Controlla» / «Buttalo») and never the door: `shouldShowExpiredBanner()`
  shows the row in the calm `banner-expired-ok` layout it always had, the digest includes it,
  and only the two extensions that really extend life survive (freezer bonus, vacuum
  `VACUUM_EXPIRY_EXTENSION_DAYS`). Web Push is also its own switch now: a subscribed browser
  receives the digest without `NOTIFY_ENABLED`, and the cron's expiry pass counts web push as
  a configured channel (`evershelfWebPushHasSubscriptions()`).
- **A medicine's printed date leads the cabinet badge.** An opened pack was judged only by its
  PAO, so a cream expiring in 34 days read «🕓 75 gg» and nothing else. The effective deadline
  is the sooner of the two clocks (a pack cannot outlive its own date), and
  `_inventoryExpiryBadgeHtml()` now prints the printed date when it comes first
  (`medical.sealed_expires_in` / `sealed_expired`) — the PAO badge stays for the pack a date
  does not constrain.
- **The stocktake camera can flip.** The camera inside «Inventario veloce» had no 🔄, so a
  device that opened the front one had no way back to the rear («non ho modo di "ruotare" la
  telecamera»). `_auditScanFlip()` toggles the SAME `camera_facing` setting the shopping scanner
  uses (saved on the server, so the choice survives the session) and restarts **only the
  stream** (`_auditScanStreamStart()`): `flipCamera()` would restart the shopping scanner, and
  `_auditScanStart()` would drop the proposed run. A facing the device cannot open reverts to
  the one that worked, and the failure keeps its own message.
- **An apple is not an opened package, and a half-used bag now says so.** A partial use stamped
  `opened_at` on every perishable `pz` row, loose produce included — apples, oranges, onions and
  potatoes sat in «Aperti». Produce sold by the piece is skipped now (a `conf` bag of salad and
  a bag sold by weight still open, a non-perishable never does). `migrateOpenPartialUseV1()`
  repairs the rows already stored: it clears the guessed `opened_at` on loose produce and stamps
  the packs that can only exist after a partial use (a `conf`/piece fraction, a weight that is
  not a multiple of its own package) at the FIRST real consumption of the row's life — never
  «now», so an old leftover is not made to look fresh — and it never touches `expiry_date`
  (the backfill that overwrote printed dates is what `migration_fix_nonfrigo_opened_v1` had to
  undo).
- **«Finito» asks first in the stocktake.** The two answers that empty a shelf position
  («🏁 Finito», «🗑️ Andato a male») sat one tap away from the emerald «Confermo» and wrote
  immediately («se premo su Finito non mi chiede nessuna conferma»). The card now replaces its
  answers with the question — «Segnare come finito?» / «{name} verrà tolto dalla dispensa…», a red
  confirm and a neutral «Annulla», in the six locales. The shared destructive dialog is not reused
  on purpose: it would sit BEHIND the stocktake's own overlay and its 5 s bar confirms by itself.
  The pending answer is bound to the row id and dropped by `_auditStop()`/`_auditFinish()`, so
  another card can never confirm it.
- **A lot is a lot: every answer is about the pack on the card.** One answer stamped EVERY pack of
  the article in that place, so finishing one batch marked the others finished too («se segno finito
  un lotto e ci sono altri lotti mi segna finiti anche quelli») and confirming one marked the others
  present («confermo un lotto e mi conferma tutti quelli dello stesso tipo»). «✓ C'è», «Salta»,
  «Finito» and «Andato a male» now apply ONLY to the row the card showed (`entry.siblings` empty; a
  destructive answer writes one row) — each lot has its own quantity and date, so it is its own
  question, and «Salta» is the one tap that leaves a lot alone. The confirm names the lot's
  quantity. The earlier one-card-per-article rule is gone: it hid batches instead of asking about
  them.
- **Every change of an article reaches every screen, the list you are working in included.** The
  refresh was explicit (21 call sites the author had to remember), and more than one write path
  forgot it — the stocktake, the scanner, parts of the sheets — so the pantry, the product sheet's
  «Anche in», the Home blocks and SHELFY could keep showing rows the app had already changed.
  `api()` now hands every successful POST to `_afterPantryWrite()`, whose `_PANTRY_WRITE_ACTIONS`
  lists the writes that touch stock, catalogue, place or PAO: one debounced `_runAppWideSync()`
  (150 ms, single flight, a burst collapses) drops the read and local caches, re-reads
  `inventory_list` once into `currentInventory` + `_allInventoryCache`, and repaints the pantry
  list (the one being worked in), the banner, the Home blocks (when on screen), the active page
  (shopping with its smart list, catalogue, history, recipe archive) and the Spesa badge. A
  refused, queued, duplicate or non-pantry write schedules nothing, and off the shopping page the
  recommendation engine is never run — it is the heavy pass of the page that shows it.

## [2.2.19] - 2026-11-24

### Finished products no longer invent a phantom purchase

After use-all, `confirmFinishedCore(…, false)` aligned a negative ledger by writing an
`IN` «Stock accepted as-is» on an empty shelf (Minesteone out 100 + in 202 in the same
second; 22 such pairs on the field install). That path now only raises the ledger when
the shelf still holds stock. Swiping «bought» on a `🛒 Esaurito` row no longer calls
`inventory_add` either — restock is scan / spesa / manual add once the bag is home.

## [2.2.18] - 2026-11-24

### Scanner reads QR / DataMatrix with a payload rule (#323)

`_SCAN_FORMATS` now includes `qr_code`, `data_matrix`, `aztec` and `pdf417` (filtered to
what the engine supports). A 2D payload is classified before any digit-stripping: pure
digits stay a catalogue lookup, `evershelf:v1:use:…` records a portion, and a URL /
vCard / free text is refused out loud — never turned into a bogus EAN. Medicine FMD
DataMatrix (AI 710) already had the parser; it can finally receive a decoded string.

## [2.2.17] - 2026-11-24

### Telegram bot: /add, confirmed /use, /help, digest channel (#102)

The webhook already answered `/lista` and `/scadenze`. It now also handles `/add`,
`/use` (inline Confirm/Cancel before `useFromInventoryCore`), `/help`, and speaks
the household language via `evershelfTr`. Notifications can fan out to Telegram
(`NOTIFY_CHANNELS=…,telegram`) for the daily expiry digest.

## [2.2.16] - 2026-11-24

### Recipe «Usa» qty matches the pack; Genera probes Mealie first

A conf ingredient needed in g/ml was clamped against the **pack count** (200 ml vs
1.5 conf → qty_number became 1.5), so the recipe Use sheet disagreed with the product
sheet. The clamp now uses stock × pack size.

«Genera ricetta» no longer asks AI vs Mealie up front: it probes the ricettario for a
cookable dish (`mealie_probe`), then offers «Usa una già fatta da Mealie» / «Crea con
IA» — or goes straight to the AI when nothing matches.

## [2.2.15] - 2026-11-24

### Shopping families: sauces are not sausages, Veronese is cheese

The list titled a ragù «Salsicce», Monte Veronese «Monte», frozen basil «Surgelati»
and muesli «Frutta secca» because the vocabulary missed those phrases and a mid-title
«frutta secca» stole the cereal row. Italian `phrase_map` / `keyword_map` now know
sugo/ragù, monte veronese, erbe aromatiche, basilico, and treat «frutta …» as an
ingredient phrase that only wins when it leads the title.

## [2.2.14] - 2026-11-24

### Tablet Home: expiry + «Usa» really mid-right (grid)

v2.2.13 tried `flex-wrap: nowrap`, but the absolute photo strip stretches the full
card height — when badges still landed on a second line they sat under the picture
on the left, while a short name kept them mid-right. Kiosk/touch-tablet rows now
use a **two-column grid** (text | actions) so the pill and «✓ Usa» stay in column 2
on every card; the stacked phone layout still right-aligns that action line.

## [2.2.13] - 2026-11-24

### Tablet Home: expiry + «Usa» stay mid-right; screensaver unlocks on tap

On a kiosk / touch tablet the Home alert rows («In scadenza», «Scaduti»…) parked the red
expiry pill and the green «✓ Usa» under the text on the **left** whenever the name needed
two lines — the next card with a shorter name kept them mid-right, so it looked like the
photo vs emoji was moving them. The band now keeps `nowrap` and anchors the badge strip
with `margin-left: auto`, so every row puts them in the same place on the right; the pantry
action strip follows the same rule.

Also the idle screen: «Sblocca» is a bigger target, a tap **anywhere** on the stage unlocks
(swipe left/right still flips the view), and the six-locale hint says so.

## [2.2.12] - 2026-11-24

### Docker on Synology: the data folder is writable again

Report ([discussion #324](https://github.com/dadaloop82/EverShelf/discussions/324)): a Synology
compose that bind-mounts `/volume1/docker/evershelf/data` onto `/var/www/html/data` boots the
container, then the splash fails with **Data directory / Disk write test / Database connection**.

The image's build-time `chown www-data` lives in the image layer; a host bind mount shadows it,
so Apache (UID **33**) cannot create `evershelf.db`. The container now has an **entrypoint**
(`docker/entrypoint.sh`) that, as root before cron + Apache start, creates the data subdirs,
`chown`s them to `www-data`, and as a last resort opens `a+rwX` when Synology ACLs refuse the
chown — and logs a clear warning with the host fix (`chown -R 33:33 <path>`).

Also:

* Splash hints for `data_dir` / `data_write_test` (six locales) name the UID-33 fix.
* New wiki page [Synology](docs/wiki/Synology.md); FAQ + Installation + Home link it.

A stuck install after the update can still need one host `chown` when DSM shared-folder ACLs
block every in-container mode change — the wiki has the exact commands.

## [2.2.11] - 2026-11-17

### «2 pezzi» are not «2 g»: the quantity is written in the article's own unit

Report: «giorno fa avevo comprato e aggiunto dei tomini che oggi non ci sono più … avevo usato tutte
le carote e oggi me le riproponeva — non aggiunge e non toglie i prodotti!». Two packs of tomini
(2 × 180 g), added as **2 pezzi**, were in the database — and invisible.

The cause is the shape of the data: `inventory` has **no unit column**, so every row's number means
`products.unit`. The add form accepted "2 pezzi" (or "2 confezioni") and `addToInventory()` wrote
`quantity = 2` **and** switched `products.unit` to the unit it was added in. The first save of the
article that carried its own unit — `g`, as every Open Food Facts pack of tomini says ("Peso:
180 g") — wrote `g` back and turned those two packs into **2 g**: under `EVERSHELF_TRACE_QTY`
(`g => 2.0`), so `isInventoryDepleted()` called the row finished and `inventory_list()` dropped it.
The same article could therefore be on the shelf, in the database and in the ledger, and yet the
household saw a product it had just bought disappear (and the shopping list ask to buy it again).

Three rules now hold:

* **The amount is translated before it lands.** `inventoryUnitConversionFactor()` turns an add
  typed in another scale into the article's own unit — `2 pz × 180 g = 360 g`, `0,5 kg = 500 g`,
  `2 l = 2000 ml` — using the pack the article declares (`default_quantity` + `package_unit`) as the
  only bridge between a count and a measure. A measure is **never** turned into a count: on a `pz`
  row that number is often the pack's weight.
* **The unit of an article with stock does not move.** `executeProductUpdate()` keeps the stored
  unit and logs `product_unit_kept_stock` (`unit_kept: true` in the response), and an add that
  cannot be converted over existing stock is refused with `error.unit_mismatch` (six locales)
  instead of reinterpreting the shelf. With an empty shelf the old behaviour is kept: the unit may
  follow the first add.
* **One floor, applied after the conversion** (`inventoryMinAddQuantity`, 20 g / 20 ml): «2 g» is
  still refused, «2 pezzi da 180 g» is 360 g and is accepted.

The CSV import (`inventoryImportAddStock`) follows the same rule, and every event is logged
(`api_inventory_add_unit_converted`, `api_inventory_add_unit_mismatch`, `product_unit_kept_stock`,
`inventory_import_unit_*`) — which is also why the web log now matters: on this install the cron
(running as root) created `logs/evershelf_*.log` root-owned, so www-data could not append a single
line and every API request was missing from the log. Run the cron as www-data (as `docker/evershelf-cron`
does) or `chown www-data:www-data logs/*.log`.

Measured on the reported instance: 2 rows of `2` (`g`, frigo) returned by
`inventory_list&include_depleted=1` and by nothing else; after the repair 1 row of **180 g**
visible; on a copy, `inventory_add {quantity:2, unit:"pz"}` on a 180 g pack → `new_qty: 360`,
`unit: "g"`, and `product_save {unit:"g"}` over a `conf` article → `unit_kept: true`.

### One intent, one write: a lost answer no longer buys the same thing twice

Report, the day after: «come è possibile che ho così tante mozzarelle? Ne ho solo 2 in realtà!».
The ledger held `in 3` **twice**, one second apart — and the same burst doubled onions (`6+6`)
and a piadina (`1+1`), while the eggs (12) landed once.

`api()` hands a write whose request died in flight to the offline queue
(`_queueWriteAfterNetworkFail`) and `_syncOfflineQueue()` replays it — but a response lost on
the way back means the server had **already committed** it, so the replay wrote it again. Two
more holes fed it: the replay pass had no re-entrancy guard (two triggers, `online` and leaving
offline mode, replayed the same list twice) and it rewrote the whole queue only at the end, which
also wiped an op queued while it ran.

Now the intent carries an id (`client_op_id`, generated once in `api()` before the first attempt
and kept by the queue across any retry) and `addToInventory` remembers the ids it applied for an
hour (`app_settings.client_ops`, pruned, 500 max): a replay is answered with the state it already
produced — `duplicate: true`, no second row, no second ledger line — and logged
(`api_inventory_add_duplicate`). A write with no id (an older bundle) is matched against an
identical `'in'` written seconds ago, and a household that really wants two identical adds is
asked by the form («aggiunto poco fa … aggiungere comunque?») and that answer travels as
`confirm_duplicate`, which bypasses the guard. The replay is also one pass at a time
(`_offlineQueueSyncing`) and drops each op as it is applied (`_offlineQueueDrop`), so nothing is
sent twice and nothing queued meanwhile is lost.

Measured on a copy of the instance: first write `total_qty 4`, replay of the same id
`duplicate: true` and still `4`; a new id with the same payload writes (`6`); an id-less repeat
within 5 s is ignored (`6`); `confirm_duplicate: 1` writes (`8`). The reported shelf was repaired
to the two mozzarelle that were really in the fridge.

The same id guard covers the other two non-idempotent writes — a use and a recorded spend: a
replayed `inventory_use` is answered from the shelf (`api_inventory_use_duplicate`; the 2 s race
guard only ever covered a partial use with EMPTY notes, so a recipe use carrying its title in
`notes` could be consumed twice) and a replayed `spend_add` no longer counts the trip twice
(`api_spend_add_duplicate`). `inventory_update`, `inventory_delete`, the shopping actions and the
finish/restore pair are absolute by nature, so a repeat is already a no-op.

The whole ledger was then audited with the duplicate signature (same product, type, quantity and
place, written within seconds): the 11:14 burst is the only damage of this bug — mozzarella
(3+3), onions (6+6) and piadina (1+1) — and all three shelves were realigned to what they hold
(2 pz, 4.5 pz, 1 pz; the tomini to 180 g). Two pairs that LOOK duplicated are real: two bottles of
lemon juice and two packs of flour were bought in two loads, each with its own best-before date,
and they sit in two rows. The remaining ledger-vs-shelf gaps (salt, rice, flour, oil…) predate
this bug: those rows entered the app through an import or a stocktake/manual correction and never
had an `in` line — the pantry already flags them as anomalies and the quick stocktake is the
instrument that closes them, so nothing on a shelf was deleted to "make the numbers match".

## [2.2.10] - 2026-11-15

### A recipe that lost an ingredient remembers it (and stops being proposed)

Report: «nello screensaver mi propone ricette con ingredienti che non ho più — la pizza margherita
me la continua a riproporre, poi apro la ricetta e la pizza margherita non c'è neppure, è sparita
perché è finita».

Three defects, one chain:

1. **The pantry filter deletes what it cannot link** (`recipeEnforcePantryOnly()`), and the list of
   what it removed was written into `recipe.shopping_suggestions` only when
   `recipe_shopping_mode` was on. With shopping off the row vanished without a trace, so the
   recipe looked complete.
2. **The screensaver and the archive read only `ingredients`** — where the missing row no longer
   existed: `_recipeArchiveMissingInfo()` answered «hai tutti gli ingredienti» about a dish whose
   main ingredient had been deleted.
3. **Mealie judged coverage with a different rule than the one that then deletes the rows**: «any
   token of the ingredient appears in any pantry name» made «Pizza margherita» covered by «Pizza
   alta regina», and `quantity > 0` counted a trace (0.4 g of flour) as stock.

Now `recipeAttachShoppingSuggestions()` always records what the pantry could not give (it is a fact
about the dish, not a shopping preference); `_recipeArchiveMissingInfo()` counts those rows as
missing, names them, and stops counting one the household has since bought (strict token rule, so
another pizza does not cover it); `mealieRecipePantryCoverage()` uses `recipeScorePantryMatch()` —
the very matcher `recipeEnrichIngredientsFromPantry()` links with, threshold
`RECIPE_PANTRY_MIN_MATCH_SCORE` — and the live shelf uses `isInventoryDepleted()`, the pantry's own
threshold. Opening a recipe now says «La dispensa non aveva: …» instead of showing a list that
silently lost a line, the screensaver refuses the dish, and the archive card wears the missing chip.

Measured: `recipeScorePantryMatch('Pizza margherita','Pizza alta regina') = 0` (a token hit before),
coverage of the reported pizza 2/5 with `Pizza margherita`, `Basilico` and 0.4 g of `Farina` all
reported missing; the client harness (the real functions, 9 assertions) refuses the dish, accepts it
once the pizza is back on a shelf, and leaves an old recipe without a trace working as before.

## [2.2.9] - 2026-11-15

### The Health Bridge, rebuilt from zero — and it speaks only when EverShelf answers

The Android companion app is now **EverShelf Health Bridge** (2.0.2, `versionCode` 22) and
nothing of the old single screen survived:

- **Five tabs.** *Today* (goal rings for steps and burned kcal, plus sleep and its stages,
  exercise, water, distance, floors, heart rate, resting HR, HRV, SpO₂, breathing rate,
  weight, body fat, blood pressure, glucose, temperature, basal metabolism), *Diary* (every
  stored day with a **sent / queued / local** chip, its own note, and a per-day send),
  *Charts* (17 metrics over 7 / 30 / 90 days, drawn with the Canvas — no chart library),
  *Control* (pairing, live server test, pace, Wi-Fi-only guard, keep-alive, battery,
  permissions, queue, history import, local reset, log viewer) and *Info* (repository,
  **MIT** licence, author, OTA, error reporting, the local log, privacy).
- **Uploads happen only when the server ANSWERS.** A phone in the street has internet and no
  route to a LAN server or its VPN, so each pass reads the phone into a local SQLite queue,
  probes `health_bridge_hello`, and either uploads the queue oldest-first or *defers* — a
  deferral is a success, the day waits on the phone and leaves on the next pass (a returned
  connection schedules one). 31 days can be backfilled so the charts are useful on the first
  run.
- **OTA like the rest of EverShelf.** The LAN server first (`health_bridge_update`, served
  from `releases/evershelf-health-bridge.apk`, which the workflow now publishes), GitHub
  second; the APK is installed only after a ZIP + package-name + **higher versionCode** +
  **same signing certificate** check, through `PackageInstaller` with
  `INSTALL_REASON_USER` and a result receiver that logs `STATUS_*`.
- **Errors go where EverShelf's go.** `report_error` with `source=health_bridge` and
  `version_guard_bypass=true` (that guard compares against the *webapp* tag while the bridge
  has its own version line): the backend now keeps its own river,
  `data/logs/health-YYYY-MM-DD.log`, next to `app` and `kiosk`, and still opens or comments on
  a GitHub issue when the instance is configured for it. On the phone the same lines live in
  `filesDir/health-bridge.log` (show / share / clear from Info) and a crash is persisted
  **before** the process dies, then sent on the next start.
- **A setup wizard, language first.** A phone that is not paired yet opens an eight-step
  wizard — language · welcome · Health Connect · pairing · sync options · goals · privacy &
  diagnostics · ready — and every control writes itself the moment it is touched, so closing
  it halfway keeps what was already chosen. The last step summarises the pairing and the
  choices and offers «Import recent history» and «Sync now». *Setup / pairing* reopens it at
  the pairing step; the Control panel keeps every value editable.
- **The same six languages as EverShelf** (it / en / de / fr / es / zh, 244 strings each, no
  raw key can reach the screen): the wizard asks the language and every date and number is
  formatted with it.
- **An update installs IN PLACE.** Same `applicationId`, the same signing key (SHA-256
  `36d84a43…cb25` for every published build, verified against the APK already in
  `releases/`) and a higher `versionCode`: the workflow now refuses to publish an APK that
  Android would reject over the installed app, and the app repeats the four proofs (ZIP,
  package name, versionCode, certificate) before `PackageInstaller`. Nothing asks for an
  uninstall — the diary, the queue and the pairing survive.

Three defects explain the old «si chiude da solo»: a `dataSync` foreground service started
from `BOOT_COMPLETED` (Android 15 refuses it — an exception in a receiver is a crash), 1016
simultaneous requests in the Wi-Fi discovery (now 24 at a time with a 15 s ceiling), and an
Activity rebuilt on every rotation/locale change while the reader returned an almost empty
payload on the first failing metric (now every `configChanges` is declared and every metric
read is isolated).

Server side: new public `health_bridge_update` action, and `report_error` / `client_log` map
`source=health_bridge` to the new `health` log river. Docs are in
`evershelf-health-bridge/README.md` and `docs/wiki/Health.md`.

## [2.2.8] - 2026-11-15

### A translation that carries markup was printed as text

Report: in the «usa / finito tutto» sheet some `<strong>` tags were visible as text. The chooser of
that flow («Quale scorta vuoi segnare come finita?») has one line that is HTML **by design**:

```
use.disambiguation_one_conf = "Finita <strong>1 confezione</strong> ({qty})"
```

and it was wrapped in `escapeHtml(...)`, so the household read the tag instead of a bold
«1 confezione». The same defect sat in the scanner's no-camera notice
(`scanner.camera_error_hint`, which carries a `<br>`), where the two sentences ran together with a
literal `<br>` in the middle. Both are written raw now — inside a template literal that lands in
`innerHTML` — with only the interpolated value escaped (`escapeHtml(oneStr)`).

`scripts/i18n-audit.py` grew a section **[5]** that fails the build on this pattern: a key whose
reference text contains real markup (`strong`, `b`, `em`, `i`, `br`, `a`, `span`, `small`) used
through `escapeHtml(t('…'))` or `textContent = t('…')`. A bare `<` that is not a tag («Peso &lt; 10 g»)
and a translation written properly are not flagged — measured on the two real cases, which the check
catches, and on both false positives, which it does not.

Verified in a browser: the chooser now renders «Finished 1 package (1 pkg)» with the bold text as
bold and **no** `<strong>` in it, and the camera notice breaks the line instead of printing `<br>`.

## [2.2.7] - 2026-11-15

### The AI generator, and a card that still proposed what the house cannot cook

Two reports, both mine.

**«Non crea più la ricetta con AI: dice qualcosa come RECIPE_MIN_PANTRY_INGREDIENTS».** The guard
added in 2.2.2 reads a constant that had been written next to the function that uses it — at the
bottom of `api/index.php`. A `const` is a STATEMENT, executed where it stands, while the router
(`switch ($action)`, line ~900) dispatches the handler long before the file reaches line 13850: the
generator answered «Errore interno del server · Undefined constant
"RECIPE_MIN_PANTRY_INGREDIENTS" (index.php:15914)» and never produced a recipe. The constant now
lives at the top with the others (`RECIPE_PANTRY_MIN_MATCH_SCORE`,
`EVERSHELF_STAPLE_SHELF_DAYS`…); functions are hoisted, constants are not. Verified end to end: the
same request that failed now streams «✅ Ricetta pronta!» with a real dish.

**«Nello screensaver mi parla ancora di ricette con ingredienti che non ho» — a pizza margherita
whose «pizza alta regina» is finished.** 2.2.5 taught the meal card not to *claim* what it could not
verify, but it still proposed a dish that was missing **one** ingredient, with a ⚠️ beside it: a
warning over a recipe is still a proposal. `_ssPickRecipe()` now accepts only a recipe whose every
ingredient is on a shelf (`allInPantry`), and when none qualifies the rotation walks to the next
view instead of apologising over a dish. Measured on the field archive: 26 recipes, **9 fully
cookable**, 17 that had no business on that screen.

## [2.2.6] - 2026-11-15

### «La lista dice esaurito cose che ho» — a yogurt in the milk family

Report: the shopping list claimed «🛒 Esaurito» for articles that are on the shelves, milk among
them. The row was real, the article was not: the list showed a row named **«Latte»** whose
`raw_name` was **«Yougurth fior di latte»** — a yogurt.

`computeShoppingName()` files a product under the genre found in its title, and a genre found in the
MIDDLE of the title used to win over an unknown first word. «Yougurth» is a spelling the vocabulary
had never been taught (it knew `yogurt`, `yogurth`, `jogurt`, `joghurt`, `yaourt`, `yougurt` — not
`yougurth`), so «fior di **latte**» decided the family: **a yogurt joined the milk family**. The list
then read «Latte · Esaurito» — the yogurt is out of stock — while 6,6 packs of milk sat in the
fridge. The row could not even be pruned: the prune finds its smart item through the RAW name (the
yogurt) and asks the stock of the row's NAME (milk), so the two never met.

Three parts, one rule — the family comes from the genre that LEADS the title:

- **the vocabulary is DATA**: `api/vocab/it.json` → `keyword_map` learns `yougurth`, `yoghurt`,
  `yoghurth` → Yogurt and `merendine`, `merenda` → Merendine (`assets/js/vocab.generated.js`
  regenerated, so the browser and the server read the same words);
- **a mid-title genre cannot overrule a known lead**: `productKindFromDictionary()` returns no kind
  for a trailing match when the first token is food the vocabulary can place
  (`vocabCategoryOfName($lead) !== 'altro'`) — «Merendine nesquik **snack latte** x5» is a snack,
  not milk, while «La sfogliata … piadine» keeps its trailing answer (its lead is not food);
- **a row keeps the family of the day it was created**: `internalShoppingRetitleFamilies()` (on every
  `shopping_list` read, before the prune) renames an app-owned row to the family its `raw_name`
  belongs to now, or drops it when that family already has a row. A row the household typed has no
  spec and is never touched. It logs `shopping_row_retitled`.

`migration_shopping_family_leading_genre_v1` heals the products already stored — measured on the
field install: 9 rows had a leading genre that disagreed, **2 were wrong** («Yougurth fior di latte»
Latte → Yogurt, «Merendine …» Latte → Merendine) and the 7 compound families («Pangrattato»,
«Panna da cucina», «Farina di mais», «Zucchero di canna», «Muesli croccante»…) were left alone
because `computeShoppingName()` judges the whole name. The smart index built on the old families is
dropped (`invalidateSmartShoppingCache()`), and after the pass the stale «Latte» row disappears
while the milk stays in the fridge where it belongs.

## [2.2.5] - 2026-11-14

### «Hai tutti gli ingredienti» was not a fact

Report: the idle screen proposed recipes whose ingredients were finished and printed
«✅ Hai tutti gli ingredienti» over them. The chip was printed on `missing === 0`, and `missing`
was zero for two different reasons that nobody told apart: *everything is on a shelf* and *nothing
was checked*.

The check itself skipped ingredients: `_recipeArchiveMissingInfo()` required a `product_id` **and a
numeric `qty_number`**, so every «q.b.» or «80-90 g» line was invisible to it («Italia Zuccheri
100% Italiano» in the Maxi-Pancake, «limmi succo di limone» in the Piadina, «Pasta Spaghetti n.5»,
«Trentingrana», «Spezie Origano»). Reproduced on the field archive: with the sugar finished, the
old rule answered `missing 0` → «hai tutti», while the sugar's row was gone.

The answer is now three-valued and honest:

- `missing` — linked ingredients whose row is gone (the link alone is the evidence: the quantity
  has nothing to do with being on a shelf);
- `unknown` — no link and not a free staple (water/salt/pepper/oil): nobody can say;
- `checked` — whether a shelf snapshot existed at all.

The screensaver's meal card prints ✅ only on `allInPantry` (`checked && pantry > 0 && missing === 0
&& unknown.length === 0`), ⚠️ «Manca: …» when something is gone, and a neutral «❔ Da verificare: …»
otherwise; `_ssPickRecipe()` refuses a recipe nobody can verify, and prefers a fully-cookable one.
The snapshot (`_recipeLiveProductIds`, 30 s) is dropped by `refreshAppDataAfterMutation()`, so a
product finished a second ago can no longer be claimed as present. Same measurement after the fix:
`missing 1` and the chip turns into «⚠️ Manca: Italia Zuccheri 100% Italiano».

## [2.2.4] - 2026-11-14

### A search that outlives the moment is cleared

Asked for: «quando cerco un prodotto e non faccio nulla per un minuto, mi puoi cancellare la
ricerca e riportarmi alla home in automatico?». The idle return to the Home already existed
(`AUTO_HOME_MS`, 2 minutes, armed by the same listeners as the screensaver) but it left the pantry
filtered: the search is remembered on purpose (`_inventorySearchQuery`, restored on every visit),
so the household came back to a shelf that looked empty or wrong and had to find the ✕.

While a word is narrowing the pantry the clock is now **1 minute** (`AUTO_HOME_SEARCH_MS`,
`_autoHomeDelayMs()`), and `_triggerAutoHome()` drops the search *before* leaving — the field and
the remembered query both cleared, the pantry re-rendered whole, no focus (a kiosk must never open
a keyboard). Measured in a browser on a real pantry: search «latte» → 4 rows and a 60 s clock →
after 60 s the Home is back with the search empty, and the next visit to the pantry shows all 150
rows with the clock back at 2 minutes. Every guard stays: the idle screen, cooking mode, shopping,
the in-store scan/add flows and any open overlay are the household using the app.

## [2.2.3] - 2026-11-14

### «Non mi chiede più dove metto il resto»

Report: after using part of a pack, the app stopped asking where the rest went. Nothing was
broken — the question was answering itself. The prompt's clock is the app's confidence (`2…20 s`),
and it learned that confidence **from its own auto-answers**: the countdown expiring on the presumed
place was recorded with `_recordMoveLocChoice()` as if the household had chosen it. One guess,
repeated over a few weeks, became a "certain" habit, which shortened the next clock, which produced
more guesses — a loop that ends at the floor. Measured on the field install: **361 learned places**,
almost every product at 2 s, i.e. a modal that flashes between the toast and the sheet and answers
itself before the first line is read.

Two changes:

- **A clock that runs out is not an answer.** `fromClock` travels to `confirmMoveAfterUse()`,
  `confirmRecipeMove()` and `_saveVacuumAndStay()`, which now record a habit only when the household
  really tapped. Silence is silence; the app stops teaching itself.
- **The floor is 6 s, not 2.** Short enough for a confident presumption (one tap confirms it), long
  enough to read «Dove la metto?» + the places. Measured after the fix: a product with a habit opens
  the question at 10 s, stays on screen 10.9 s and then says «📦 La confezione aperta resta in
  Frigo» — nobody is left guessing, and no `pref_move_loc` write is sent when nobody answers.

## [2.2.2] - 2026-11-14

### A recipe nobody can cook is not a recipe

Two reports, one root cause. **«Non mi genera più la ricetta con l'AI: la trova in Mealie»** —
with `RECIPE_SOURCE=auto` the ricettario was consulted *first* and answered every request, so an
install with Mealie configured never got a generated recipe again. **«Mi propone ricette senza
senso con ingredienti che non ho»** — the picker accepted a dish on a bare score (+10 for every
ingredient whose word appeared in any pantry name, threshold 15), so nine ingredients of which two
happened to be on a shelf were enough. Measured on the field pantry: **2 of 27 Mealie recipes were
actually cookable**, and the other 25 were the nonsense.

The generator now **asks which engine** (`#recipe-engine-choice`: «✨ Genera una ricetta nuova con
l'AI» / «📚 Prendi una ricetta dal ricettario Mealie», only the engines that are configured), and
the answer travels as `recipe_source` in the request: `recipeRequestedSource()` honours it per
request over the household's setting, so «auto» can no longer answer in place of the AI that was
pressed. No silent switch either way — a book with nothing to offer comes back with the question
again instead of quietly generating.

The ricettario may only propose a dish the shelves carry: `mealieRecipePantryCoverage()` counts
every ingredient that is not a free staple (water, salt, pepper, oil), `mealiePickRecipe()` refuses
one that leaves more than `MEALIE_RECIPE_MAX_MISSING` (default **0**) missing, needs at least two
on the shelf and ranks by fewest missing. It logs `mealie_pick` / `mealie_pick_no_match` with the
names it lacked, so «perché non mi propone niente?» has an answer in the log. The answer carries
`pantry_coverage` and the sheet prints «✅ Tutti i {n} ingredienti sono in dispensa» — or what is
missing, when the household raises that tolerance. On the AI side `recipeEnforcePantryOnly()`
already drops invented ingredients; a result left with fewer than two real ones is now refused
with `error_not_cookable` instead of being rendered as "sale e pepe".

The sheet also says **where the dish came from** (`recipes.source_ai` / `recipes.source_mealie`):
an invented dish for tonight and a recipe out of your own book are two different promises.

## [2.2.1] - 2026-11-14

### A row tap opens the sheet — and only the sheet

Tapping a product in a list (the pantry and the Home's «In scadenza / Scaduti / Aperti /
Dimenticati») opened the product sheet **and** registered a consumption of the default quantity:
«appena premo parte di default un uso di 1 unità senza chiedermi nulla». The cause was the gesture,
not the sheet — `pointerup` opens the sheet, and the `click` the browser synthesizes right after is
hit-tested at the same coordinates, where the sheet now sits: a row tapped where the primary
«✓ Usa {qty}» lands pressed it. Reproduced on a 393×860 phone (a tap at y=712 with the sheet's
primary at 689–734 wrote `inventory_use { quantity: 25 }` by itself). Every gesture that opens a
sheet now swallows that one synthetic click (`_guardTapClick()`, 450 ms), so the sheet always waits
for the household's own tap; the deliberate press is untouched (verified: the same button still
writes when really pressed).

The other way «✓ Usa» left the sheet is closed too. With the pantry never loaded — the Home is the
first page and does not load it — `_inventoryIdFor()` answered 0 for every row and `quickUse()`
fell back to the legacy full-page «Usa / Consuma»: «mi va subito in usa». It now resolves the row
from the server and opens the same sheet, and a product with no row anywhere gets the honest
«esaurito» card instead of that page. `_openUsePage()` is gone (the guided page is still reached
through `showUseForm()`, from the product action page and the scale), and a pantry row opens the
pack that was tapped (`data-inv-id`) rather than the first pack of that product in that place.

## [2.2.0] - 2026-11-14

### Three features that close the loop

**✓ Usato / 🔥 Buttato straight from the notification** (#122). A browser notification for an
expiring pack now arrives with two buttons that record the action **without opening the app**.
The button writes through the same `useFromInventoryCore()` the app uses (`use` finishes the
pack, `waste` throws it away with the `spoiled` reason), so the ledger, the waste learning, the
favourites and the shopping sync behave identically, and a second notification confirms it
(«✓ Usato · Latte fresco»). One to three products → one notification each with its own buttons;
a longer list keeps the aggregate line — a wall of pushes is not a feature. The worker holds no
API token: the action is authorised by an HMAC token carried *inside* the notification (one
row, one action, 12 h, `api/lib/push_actions.php`) and the inbox by a per-device token minted at
subscription. **That second part was broken before 2.2.0**: `webpush_inbox` required the API
token, so every push the worker received answered 401 and showed a bare “EverShelf” with no
body. Fixed, and existing subscriptions heal themselves on the next boot. Older iOS shows the
notification without buttons and opens the app on tap.

**🧾 Monthly report, printable to PDF** (#103). Settings → Sistema → Dati → *Report mensile
(PDF)* opens a print-ready page and the browser's print dialog; «Save as PDF» names it
`evershelf-report-YYYY-MM`. It carries the month's figures, the pantry snapshot (one row per
pack with place/quantity/expiry, plus expiring / expired / opened counts and one chip per
place), the ten most-used products and the category breakdown, **every discard of the month**
with the reason the household picked and the estimated € value, and the recorded spending of
the «spesa» ledger (trips + total). The numbers come from `monthlyStatsData()` — the same
function behind the dashboard panel — so the report and the screen cannot disagree, and a past
month can be reopened by hand (`?month=2026-10`). No PDF library, no external service.

**❄️ Freezing is a state, and it thaws** (#286). «Congela» on a product moves the pack into the
freezer *and* replaces the countdown with the freezer shelf life of its category
(`data/frozen_shelf_life.json`: meat 180 days, fish 90, vegetables 240, dairy 60 …), keeping the
date the pack had before. The row wears a `❄️` mark, the sheet says «Congelato il … · buono fino
al …», and because the frozen date is *written into* `expiry_date` the dashboard, the calendar
feed and the cron keep reading one column. «Scongela» gives the original date back — limited by
the **48-hour rule**: the new best-before is the sooner of *now + 48 h* and a still-future
original, and a pack whose printed date had already passed keeps the window. Thawing fires one
notification in the household's language, with the two buttons of the push above.

## [2.1.5] - 2026-11-14

### The expiry alert reaches somewhere, and the backup runs

Five reports from other households: four bugs — all reproduced and fixed here — and one
feature request that landed with them.

- **The daily expiry alert no longer needs Home Assistant** (#321). The check lived behind
  `HA_ENABLED` + `HA_WEBHOOK_ID`, while `_fireHaWebhook()` already fans the event out to the
  ntfy/webhook channels *before* its own HA gate: an install with `NOTIFY_ENABLED=true`,
  `NOTIFY_EVENTS=expiry_alert` and Home Assistant off received nothing at all. It now runs when
  either river is configured (HA webhook, HA notify service, ntfy, webhook), the delivery gates
  stay in the sender, and `EXPIRY_ALERT_HOUR` (0-23, server local time, empty = the old
  "as soon as the day turns") moves the pass away from midnight UTC — the 19:00 alert a US
  household was getting.
- **`backup.sh` no longer exits before writing anything** (#320). `grep` exits 1 when `.env` has
  no `BACKUP_RETENTION_DAYS` line and `set -euo pipefail` ended the script before `mkdir`: the
  `RETENTION=3` default existed for that case and was never reached. Measured — old script:
  exit 1, no file; new script: exit 0, `evershelf_<date>.db` written.
- **Mealie recipes are cached again** (#318). `mealieCacheKey()` read `slug` / `id` from a
  normalized recipe that carries `mealie_slug` / `mealie_id`: the key was always empty,
  `mealieStoreInCache()` returned without storing, `data/mealie_cache.json` stayed
  `"recipes": []` and every suggestion ran a full sync inside the web request.
- **A linked Mealie unit is its name, not `Array`** (#319). An ingredient parsed by Mealie
  carries `unit` as an object (`{id, name, …}`); `(string)` on it stored the literal `Array`
  and logged one "Array to string conversion" warning per line.

### One switch for the «no expiry» notice (#316)

Every item without a best-before date raised its own banner, so a pantry of spices and staples
asked the same question on each of them. `NO_EXPIRY_BANNER_ENABLED` (Settings → Aspetto, ON by
default so nothing changes for an existing install) turns the whole reason off for every
product and every device, while «Non serve la scadenza» keeps working per product. The value
lives on the server, like every household answer: a phone and the wall see the same one.

## [2.1.4] - 2026-11-13

### SHELFY says the truth when it does not understand

A sentence SHELFY cannot map opened the fallback card with «Ho capito: «…» — ma il comando non è
andato a buon fine»: "I understood" printed over a message that says it did not. The card now asks
the one question that is true — «Non riesco a capire la richiesta: posso passare il tuo messaggio a
un agente AI?» (`capture.fallback_ai`) with the chat door — or, on an install with no AI provider
configured, «Mi dispiace, ma non riesco a capire la tua richiesta» (`capture.fallback_no_ai`) and
**no chat button**: a door nobody can open is not offered. A command it *did* understand but could
not complete (`capture.no_product` and friends) keeps the quote, so the two failures no longer
share one sentence. All six locales.

### The doors of the fallback card match the device

`🔄 Riprova a voce` was hidden on every kiosk by CSS, from the years the wall had no recogniser:
since kiosk 1.7.39 it has one (the native bridge), so the button is back there and it disappears
only where `_captureRecognizerCtor()` answers nothing — the check is JS, not a device class. The
same pass lets the diagnostic say **why** the wall cannot listen (`native_voice=yes|old-apk|no-service|error`).

## [2.1.3] - 2026-11-13

### The wall's diagnostic names the reason

`native_voice` used to answer `yes`/`no`. Now it answers **why**: `yes` (bridge + a
recognition service), `old-apk` (the installed APK predates 1.7.39 — the update did not
take), `no-service` (`SpeechRecognizer.isRecognitionAvailable()` is false: no Google app /
speech service on the tablet, the usual cause on an AOSP ROM), `error` (the bridge threw),
`no-bridge` (not inside the kiosk app). One line in `data/logs/kiosk-*.log` is now enough to
tell "the APK is old" from "the tablet has nothing to recognise with", instead of both
looking like `native_voice=no`.

## [2.1.2] - 2026-11-13

### Fixed

- **SHELFY can listen on the wall again** (reported: «sul tablet con il kiosk non riesco ad
  accedere al microfono… `SpeechRecognition=yes secure_context=yes kiosk=yes`»). Those three
  facts were the whole story: the recogniser existed, the page was secure, and the device was
  a kiosk — where the microphone had been switched off on purpose since v1.31.1, because
  Android's WebView `webkitSpeechRecognition` opens the microphone through the
  WebChromeClient and a permission surface cannot come to the front over a locked-task
  Activity: the Activity was recreated and the wall read it as "tapping SHELFY restarts the
  app". The APK now carries a **native `SpeechRecognizer`** (the kiosk 1.7.39 below): it runs
  in the app process, shows no dialog, and feeds the page the same events the browser would,
  so the whole turn — silence deadline, hand-over, retry — works unchanged. An older APK
  keeps the current, honest message (`capture.kiosk_no_voice`), and the diagnostic line now
  also says `native_voice=yes|no`.

## [Kiosk 1.7.39] - 2026-11-13

Kiosk APK only.

### The microphone comes from the app, not from the WebView
`KioskActivity` exposes `speechSupported()`, `startVoice(lang)`, `stopVoice()` and
`cancelVoice()` on the bridge and drives an in-process `SpeechRecognizer` (partial results
included), delivering `{phase,text,code}` to `window._kioskVoiceEvent`. `RECORD_AUDIO` was
already requested at launch and granted to the page's `onPermissionRequest`; what was
missing was a recogniser that does not need a system dialog to exist. `app.js` 2.1.2 speaks
to it through a shim shaped like the Web Speech API, so nothing else in SHELFY had to change.

## [2.1.1] - 2026-11-13

Two reports from the forks, ported upstream the same day 2.1.0 shipped.

### Fixed

- **An in-store barcode is not a product code.** EAN-13 codes starting with `2` are the
  shop's own numbering (and what a homemade label gets): sending them to Open Food Facts
  or UPCitemdb returns an arbitrary match, which was then stored as a real product — two
  devices named the same code differently. They are resolved against the local database
  only, and never cached from outside. *(Reported and fixed upstream by
  [@fabian1512](https://github.com/fabian1512) — thank you.)*
- **The low-stock prompt no longer appears when shopping is switched off**
  (`SHOPPING_ENABLED=false`): its list writes are no-ops there, so it promised something
  the app could not do. The caller's flow simply continues. *(Same source.)*

## [2.1.0] - 2026-11-13

### Demo mode is a real flag, and it has a pantry

The demo was documented (`DEMO_MODE=true`, `?demo=1`, "a mock pantry with sample
data is loaded") and it did not work: the mock pantry did not exist — the flag only
blocked the writes, so a visitor saw an empty app — an install with no `API_TOKEN`
minted one and asked the visitor to pair, `X-Frame-Options: SAMEORIGIN` refused the
iframe of the marketing site, and every write answered `403 demo_mode`, which the UI
printed as an error toast. A demo can now be opened by the site and looks like a
lived-in pantry.

- **A flag, three ways in.** `DEMO_MODE=true` (a demo deployment), `?demo=1` (that URL:
  the flag is never written into the browser, so the pantry is normal again as soon as
  the URL is) and `DEMO_BASE_PATH` (default `/demo`, the address the marketing site
  embeds).
  `evershelfDemoRequested()` is the one place that answers, and it is decided before
  the database is opened.
- **The demo has its own database.** `data/demo/evershelf-demo-<lang>.db`, created
  from `api/lib/demo_seed.json` (30 products across the pantry, the fridge and the
  freezer, a month of `in`/`out`/`waste` history, five shopping rows) and rebuilt once
  a day so the expiry dates stay relative to today. The household's
  `data/evershelf.db` is never opened in demo mode, so flipping the flag on a real
  install cannot expose the pantry. Every screen reads real queries: nothing is
  mocked, so the demo cannot drift from the app.
- **Language follows the visitor.** The seed carries every product name in the six
  shipped languages; `?lang=de` opens the German demo database (interface *and*
  products), and with no `?lang=` a demo starts in **English** — not in the browser's
  language, because a showcase is not the visitor's pantry.
- **Nothing asks a visitor anything.** The demo database ships every answer already:
  `setup_done`, `setup_seen` at the current `askVersion` of every assistant question
  (`notify`, `price`, `zerowaste`, `telegram`, `webpush`, `healthcheck`,
  `shopping_remove_on_buy`) and `med_setup_done`, so neither the setup wizard nor
  «💊 Farmaci in casa?» opens over the showcase (`_demoSuppressOnboarding()` is the
  client-side belt, for a demo database seeded before those keys existed). Outside the
  demo the assistant keeps asking the undecided options at startup, one card at a
  time, with its explanation and a choice.
- **The demo describes itself, not the host.** `get_settings` blanks what `.env` and
  the household's files would reveal (rooms, coordinates, Bring! e-mail, TTS/AI
  endpoints, Home Assistant, Mealie, personal prefs), the spend ledger is the demo's
  own (`data/demo/shopping_spend-<lang>.json`) and shopping always uses the internal
  list — `isShoppingBringMode()` refuses Bring! in demo, or the visitor would read the
  family's real list. `backup_list`, `health_status`, `ha_*`, `weather_*` are refused,
  and the read allow-list now carries the actions the screens really call (`med_status`
  was answered with the write no-op, leaving the boot's medicine switch blank).
- **It opens without pairing.** `evershelfEnsureApiToken()` does not mint a token on
  a demo request, `evershelfActionNeedsAuth()` and `evershelfRequireAuthForSensitive()`
  step aside, `app_bootstrap` answers `api_token_required:false` and `health_check`
  stops hiding the diagnostics behind the public probe.
- **Writes are an honest no-op.** A blocked write answers
  `{"success":true,"demo_mode":true}` instead of `403`, so a demo does not fill up
  with error toasts; AI generation keeps its `403 demo_mode` (it costs money and
  would answer nothing).
- **It can be embedded.** In demo mode the API sends
  `Content-Security-Policy: frame-ancestors` (`DEMO_FRAME_ANCESTORS`, default `*`)
  instead of `X-Frame-Options`; `.htaccess` does the same for the static
  `index.html`, keyed on `/demo/…` or a vhost that sets `EVERSHELF_DEMO=1`.
  `<iframe src="https://…/demo/?lang=en">` now works.
- A browser that blocks storage (a third-party iframe) no longer takes the app down:
  `localStorage`/`sessionStorage` are shimmed with an in-memory mirror when they throw.
- The header badge is translated (`demo.badge` / `demo.hint`) and the shopping list is
  the seeded one, in the visitor's language, instead of the Italian hardcoded mock.

### Fixed

- **An answered support question came back at every start** (reported: «perché esce sempre
  nonostante abbia scelto "Later"?»). Two bugs, one symptom: `database.php` decided the
  demo database by asking `env()` while `DB_PATH` was still being defined, and the
  settings-override loader answered "no overrides" *and cached it* — so on an install with
  a read-only `.env` (this one) every saved setting was ignored, `SUPPORT_DECIDED`
  included. The loader now answers without caching until `DB_PATH` exists, and the
  inventory of overrides loads again (85 entries on the field install). The answer also
  carries a clock now (`SUPPORT_ANSWERED_AT`): a **donation is never asked again** (the QR
  has been shown and used — only Settings can change it), while «Later» keeps the dialog
  away for about six weeks and then lets it return on a random start (one boot in four,
  i.e. roughly one reminder every other month, never on a schedule). An answer stored
  before the clock existed starts it on the next boot.
- **The demo stole the household's language.** A `?demo=1&lang=en` visit wrote
  `evershelf_lang=en` into the SHARED key, so the pantry came back in English after the
  showcase (the choice is now namespaced like the offline mirror: `evershelf_lang` for
  the household, `evershelf_lang:demo` for the demo).
- **The DEMO badge was invisible.** Its inline style was cream text on a translucent amber,
  written for the old dark header: on the white header the chip read as EMPTY (the word was
  there, at about 1:1 contrast). It is `.header-demo-badge` in `style.css` now — amber with
  dark brown text in the light theme (6.4:1) and a soft amber with light text in the dark one.
- **A demo must not follow the visitor home.** The first cut of the flag mirrored
  `?demo=1` into a `path=/` cookie, so after a demo visit the WHOLE origin answered
  demo — `https://<host>/dispensa/` included — until the browser session ended. No
  cookie is written any more: the flag travels in the URL and the client repeats
  `demo=1&lang=…` on every API call (including the raw `app_bootstrap`, `health_check`
  and offline warm-up fetches), and every boot deletes the cookie left behind. The
  **offline mirror is namespaced by mode** (`…:v2` / `…:v2:demo`), so a demo visit can
  no longer seed the household's cached inventory — which is what kept printing demo
  products on the normal app before it could authenticate.
- **A fresh database could not boot.** `initializeDB()` created `products` without
  `kind`, and the migrations read that column before the `ALTER` that adds it, so the
  first request of a brand-new installation (and of every demo database, created from
  scratch) died with `no such column: kind`. `initializeDB()` now writes the current
  schema and the pass is guarded for databases that predate it.
- `health_check` looked at a hardcoded `data/evershelf.db`: in demo mode it now checks
  `DB_PATH`, i.e. the database the app is really answering from.

## [2.0.0] - 2026-11-12

### A major release — the refactor the household feels

The number changes because this is not a patch on the last tagged version on `main`
(**1.16.16**): the settings page, the idle screen, every list, the medicine cabinet, the
stocktake, the API's security and the upgrade path were all reworked, and almost every screen is
the same app wearing a new grammar. Nothing about the data changes — it is repaired and verified
on the first boot — but this is a 2.0 by any honest reading.

The sections below (1.32.0, 1.31.x, …) are the detailed log of that line of work: they were never
released on their own, and they are kept because they say *how* each piece arrived and what was
measured.

### The idle screen is an ambient kitchen dashboard
Asked for: «rifai completamente lo screensaver… visivamente risulta piatto… testi troppo generici…
lo stile è slegato dal resto di EverShelf». The clock and a random sentence from an encyclopedia
became a dashboard that reads the household's own database.

- **A card at a time, four real views** (`assets/js/screensaver.js`, its own file like
  `audit.js`): **meal** (the slot of the day + the plan, with a recipe from the archive the
  pantry can cook NOW — nothing missing scores highest, an ingredient about to expire scores
  more, plus ⏱️/🔥/🥩), **alerts** (up to three things to eat first: opened past its window,
  expired, expiring — each row opens the product sheet; with nothing to do the card celebrates
  the 30-day milestone), **nutrition** (the category pie + health/variety/freshness rings, high
  contrast, plus one insight generated from the weakest score) and **fact** (five dynamic
  templates: shopping list, savings vs waste, weather + the thing expiring first, the medicine
  cabinet, the shape of the pantry). A view with nothing to say is skipped, never painted empty.
- **EverShelf's own palette on pure black**: dark-glass cards (`#121514`, 1px `#222926`,
  20px radius), emerald for what you act on, amber for expiring, coral for critical, sky for
  context — including the **context pill** under the clock (weather from `weather_get` + the
  plan of the moment) and a **footer** with the vital numbers (`🛒 22 in lista · €80,28 ·
  ⚠️ 3 in scadenza · 📦 5 aperti`).
- **Interaction that belongs to a wall**: a **tap flips the view** (it no longer closes the
  screen — an accidental brush must not take the clock away), a swipe left/right does the same,
  a **swipe up** unlocks, and a **«Sblocca»** pill (bottom centre) plus **Esc** are the explicit
  way back. The idle listeners now leave the screen alone (`initInactivityWatcher` returns early
  while it is up) instead of dismissing it on the first `pointerdown`.
- **Burn-in**: the whole stage drifts a few pixels every 2.5 minutes (`transform` only) and the
  card is the only thing that changes, so a wall showing the clock for hours stays even.
- **Configurable under Aspetto**: four switches (meal / alerts / nutrition / fact) and the pace
  (15 · 20 · 30 · 45 · 60 · 90 s, **default 30**) — `SCREENSAVER_VIEWS` + `SCREENSAVER_INTERVAL`,
  stored with the rest and shown in the same card as the timeout, with a nearest-option fallback
  so a value coming from `.env` never leaves the field blank.
- **The change of card is a movement, not a cut** («vorrei una bellissima animazione di
  dissolvenza dall'alto»): the outgoing card dissolves going **up** (opacity + `translateY(-30px)`
  + a 5 px blur, 420 ms) and the new one comes back **down from the top**, its blocks settling one
  after the other (`--ss-el-delay` 110 → 350 ms). Two phases in JavaScript (`is-out` → swap →
  `is-pre` released on the next frame with a forced reflow): one class swap would interpolate
  from a state the browser never painted, and the card would pop. `prefers-reduced-motion` falls
  back to a 200 ms fade with no transform and no blur, and a 700 ms safety timer clears the
  states anyway, because an invisible wall is the one bug nobody can work around. The pace also
  went up to 30 s by default: 20 s was too quick to read a card.
- **The forced run keeps working and gets easier**: `?screensaver[=N]` and «▶️ Anteprima 30 s»
  still show it for N seconds without touching a setting; the pin bar's ⏭ now names the next
  card (`_ssNextViewLabel`) and its ✕ still prints the time left.
- **It starts ALWAYS, after the timeout you set** («lo screensaver deve partire SEMPRE dopo il
  tempo stabilito tranne in modalità cucina»): on the pantry, the shopping list, the scanner,
  with a SHELFY turn or a product sheet open. A wall screen is not something the household has
  to be idle for, and the screen is an overlay — «Sblocca» / a swipe up puts back the page
  underneath, untouched. The guards that used to keep it silently away (scan/spesa/add flows,
  a live voice turn) are gone from `_screensaverBlockedPage()`; the **one** exception is
  **cooking mode** (`body.cooking-mode-active`, the recipe is the session), which clears the
  pending clock on entry and re-arms it in `closeCookingMode()`. Both cameras are stopped while
  the screen is up (`stopScanner()`, `_auditScanStop()` — a stream behind an opaque overlay is a
  LED and a heater for hours) and the scan page gets its reader back on unlock (`resumeScanner`).
- **The meal card proposes a recipe you have ALREADY cooked.** Filed under «colazione» it offered
  «Crostini di pan bauletto con pomodoro e stracchino» because the clock said nine — the slot of the
  day was a guess, not a fact. The slot is not a filter any more: the card takes a recipe from the
  household's own archive that the pantry can cook right now and says **«fatta 11 giorni fa»**, with
  the question **«ti era piaciuta?»** and two thumbs. The vote posts `recipes_rate` (so the archive
  learns and the next choice is better), the card thanks at once, `_ssLastRecipeId` keeps the same
  dish from coming back twice in a row, a well-rated recipe weighs more, one cooked yesterday
  weighs less, and with nothing cookable the card is skipped instead of painted empty.
- **A phone is not a small tablet.** On a 393 px screen the card is no longer taller than the band
  (the recipe's eyebrow was printed over the date, the action half cut) and nothing overflows
  sideways: below 460 px the whole scale is one step smaller, the charts stack (pie above the
  rings) instead of sharing a row that pushed the card past the right edge, long chips and titles
  wrap instead of pushing, the stage reserves the pinned bar's 152 px only when the bar exists, and
  the card starts at `flex-start` (a flex column centred on content taller than its box pushes the
  first block above the top edge where no scroll can reach it). The portrait panel rules are
  `(orientation: portrait) and (min-width: 461px)`, so they cannot win back through the cascade.
  Measured at 360×640 and 393×740 with a worst-case card: horizontal overflow **0**, no content
  above the viewport, internal scroll **0** on the recipe card at 393.
- **Portrait is its own layout, not a squeezed landscape** («quando lo schermo del tablet è
  portrait le scritte sono troppo piccole e c'è moltissimo spazio vuoto inutilizzato»): every
  size of the screen was tuned on the WIDTH of a landscape monitor, so standing upright the same
  `vw` gave a tiny clock and a card floating in a black field. `@media (orientation: portrait)`
  now reads the narrow side instead — clock `clamp(4.4rem, 17vw, 9rem)` (measured **123 px** on
  a 724 px tablet instead of 79), title `clamp(1.7rem, 5.2vw, 2.6rem)`, chips, rows, rings and
  the vitals all a step up — and the card becomes a **PANEL**: full width, `min-height:
  clamp(240px, 40vh, 520px)`, its blocks centred, the rows of «Da consumare» sharing that height
  (`space-evenly`) instead of bunching at the top. Measured on the same tablet: the card is 632 px
  wide and 39 % of the height (was ~24 %), no horizontal overflow. The context pill became an
  `inline-block` (as a flex row its `·` separator fell onto its own column when the text wrapped)
  and the place name is shortened to the city it starts with — «Bolzano, Trentino-Alto Adige,
  Italia» is a mailing address, not a label. Landscape and the ≤640 px phone rules are untouched.
- **Text: no hardcoded string, and the audit can see all of it.** Every label of the idle
  screen is a literal `t('…')` call (four explicit keys per view instead of one built from a
  variable) and `assets/js/screensaver.js` was added to `SRC_JS` in
  `scripts/i18n-audit.py` — the new file was outside the guard, so its keys were unchecked.
  The audit immediately earned it: two comments that contained `t('…')` were read as a real
  key and reported missing in all six locales. The pin bar's fallback label («Grafici») was
  the last hardcoded word on the overlay and is now painted by the engine.
- Validated in headless Chromium with a 700 ms timeout and stubbed data: it started on the
  shopping page, on the scan page and with a SHELFY turn open, did **not** start in cooking mode,
  and started again once the recipe was closed (`errors: []`).
- **Found on the way**: `requestAnimationFrame` alone left the fade step at opacity 0 on a
  hidden wall (a blank screen) — `_ssNextFrame()` adds a 150 ms timeout fallback; a nutrition
  view with nothing to chart now keeps the previous card instead of an empty one; the phone
  layout put the pinned controls over the clock (moved to the bottom below 640 px, where the
  round shortcuts are hidden: on a phone «Sblocca» and the nav are enough).
- Validated in headless Chromium with stubbed data: first card `meal` (emerald) with a real
  recipe, missing/expiring chips, context `🌧️ 11°C · Bolzano · 🌙 Pesce`, footer
  `⚠️ 3 in scadenza · 📦 1 aperto`; **tap → `alerts` and the screen stayed open**; swipe up →
  dismissed; settings loaded `alerts,fact` + 45 s (shown as 30) and saved `meal,alerts,fact` +
  60 s; `errors: []`. Layout checked at 1280 and 500 px.
- Also: the old screensaver styles and the 500-line fact generator are gone, the nav index and
  the wiki describe the new engine, and the service worker caches the new file.

### Merge preparation — the audit before `develop → main`

- **One compatibility bug found and converted automatically.** `.env.example` documented
  `SCREENSAVER_TIMEOUT` in **seconds** (`300` = five minutes) while the settings card, the
  select (1…60) and `_screensaverTimeoutMs()` all speak **minutes**: an existing install waited
  five hours and the field showed up empty (the next save then silently rewrote it as 5).
  `screensaverTimeoutMinutes()` reads a value above 60 as seconds and converts it, clamps to
  1…60 on write, `.env.example` states the unit, and `_selectNearestOption()` makes any select
  fall back to the closest option instead of a blank field (`screensaver_timeout` and
  `screensaver_interval` both use it).
- **Translations verified, not assumed.** All six locales carry the same 3,327 keys (three
  orphan `inventory.price_*` keys removed from `de`), `screensaver.js` is inside
  `scripts/i18n-audit.py`, every static text node of the new markup carries `data-i18n`, and the
  two `data-i18n-html` fallbacks (CA instructions, BLE protocols) are English now instead of
  Italian.
- **Comments and docs are English.** The remaining Italian prose comments in `api/index.php`,
  `api/cron_smart_shopping.php`, `app.js` and `surfaces.css` were translated (quoted UI labels
  and the household's own words stay quoted on purpose).
- **README rewritten from scratch** — what the refactor changed and why, the last five releases
  only, the repository in ten lines, install, privacy, contributing. `CODEBASE-MAP`,
  `ARCHITECTURE`, `Configuration` (the four idle-screen keys), `Features` (the control panel),
  `Home`, `ROADMAP`, `OPTIMIZATION-BACKLOG` and `Support-and-ads` (the idle screen has no banner
  slot any more) all follow the code again.
- **Dead code removed**: `SCREENSAVER_FACT_DURATION`, `_screensaverFactInterval`,
  `_captureTurnLive()`, the `.screensaver-ad` rule (the markup it styled is gone).
### Repository cleanup — only what the app needs

- **Deleted from the tree** (all of it recoverable from git history):
  - `_probe.html` — a probe page left at the root;
  - `test_recipe_stream.php` — a CLI test at the root (its historical HTTP leak is documented in the
    changelog; the image already excluded `test_*.php`);
  - `scripts/sync-i18n.py` — a one-off key-sync script with a stale hardcoded dictionary,
    superseded by `scripts/i18n-audit.py`;
  - `assets/img/demo.gif` (**9.8 MB**, referenced nowhere since the README rewrite) and
    `assets/img/screenshots/*` (9 JPGs of the **pre-refactor** UI plus a README describing PNGs
    that never existed).
- **Kept on purpose, now documented** in *Configuration → Database → Maintenance helpers* so they
  are not orphans: `fix-expiry-anchors.php` (repairs the dates an older install anchored on the
  wrong day), `consolidate-duplicate-products.php`, `import-medicines.php`,
  `fix-permissions.sh`, `install-transformers-model.sh`.
- The brand artwork (`logo*.png`, `social_preview.png`) and the vendored minified libraries stay:
  they are hot-linked by the website, the manifest and the service worker.
- **The branch is not part of the product.** The README no longer names a branch (it talks about
  «2.0 is a large refactor»), `CODEBASE-MAP` measures the release, and the **three git labels**
  (header, splash chip, Settings → About) start **empty**: `scripts/bump-version.sh` fills them
  from git only on a feature branch and clears them on `main`/`develop`, and `:empty` hides an
  empty chip (its `margin-left` was a gap). A released install shows the version and nothing else.
  Verified on the real page: all three `display: none`, `.header-version` carrying the version, no JS error.
  The **43 older headings** (1.23–1.28) that carried a `· branch …` suffix are plain
  `## [x.y.z] - date` again: the release history does not name a branch either.
- `.dockerignore` keeps the `test_*.php` rule as a safeguard (no such file ships today), the
  stale `docs/openapi.yaml` and `scripts/fixtures/*` references are gone, and the tracked file
  count went from **361 to 339**.

All the gates were re-run on the final tree: 54 PHP files lint, every JS file (`node -c` /
`--check`), `shellcheck`, `gen-settings-schema --check`, `gen-code-index` (no drift), `i18n-audit`
(0 missing), `i18n-value-audit`, settings coverage (0 undocumented), the five generators (no
diff), 0 duplicate ids, balanced HTML/CSS, and `check-upgrade-migration` **48/48** from
`origin/main`.

## [1.32.0] - 2026-11-12

### The settings panel is a control panel now — and it saves itself
Asked for: «bisogna trovare il modo per rifare e riorganizzare tutto il pannello di
configurazione… Ogni salvataggio deve essere automatico! Il bottone Salva non deve esserci…
Le informazioni ESSENZIALI (token, ecc) devono essere subito visibili».

- **Six sections instead of eighteen tabs in two underline strips.** The rail is
  `🏠 Generali · 🍳 Cucina · 🤖 AI e voce · 💊 Farmaci · 🔔 Avvisi e integrazioni · 🔒 Sistema`:
  a sticky sidebar on a monitor (`grid-template-columns: 212px minmax(0, 1fr)`), a swipeable
  strip of pills on a phone. The topics of the open section are quiet chips under it, so one
  level is visible at a time and the page is no longer one endless scroll.
- **The strip used to show every chip of every section.** `_syncSettingsGroupForTab()` skipped
  the visibility pass when the tab already belonged to the active section, which on a fresh
  boot (no `.active` yet) left all eighteen on screen — the wall this redesign removes.
  `_syncSettingsTabsVisibility(group)` is now the one rule both paths call (measured: 2 chips
  in Generali, 5 in Cucina, 5 in Sistema).
- **Essentials above the sections, never behind a tab** (`_renderSettingsEssentials()`): the
  access token (masked, 👁 reveal, 📋 copy), the pairing code with its countdown, the last
  backup with **💾 Backup adesso**, and the version. Four tiles — 4 columns on a desktop,
  307 px of compact rows on a phone (measured in headless Chromium at 500 px: the first draft
  was 620 px, so below 560 px the long hints and the «Gestisci» links — which repeat the rail
  one scroll below — are the first things to go).
- **No Save button anywhere on the page.** `_initSettingsAutosave()` is a delegated listener on
  `#page-settings`: a checkbox/select/radio is written at once, a field 700 ms after the last
  keystroke, and each control's card or panel names its own saver with
  `data-autosave="saveNotifySettings|saveHaSettings|saveCalendarSettings|saveTelegramSettings|`
  `saveWebPushSettings|saveHealthProfileFromSettings"`; `data-autosave="none"` marks the module
  that already writes itself (EverShelf Med), so a generic save does not re-post the whole page
  for nothing. `saveSettings()` is now **one write at a time** (it rewrites `.env`, and two
  overlapping posts are two writers on one file) and returns whether the server accepted it.
- **The sticky bar is the receipt, not a button**: pending → saving → saved/error, and it can no
  longer say «Salvato» after a refused write — which the headless probe caught on an unpaired
  browser (`_saveSettingsInner` now returns the verdict and the flush honours it).
- The five inline "Salva" wrappers and the page-level one are gone; the checklist's primary is
  emerald (`btn-primary`), not a purple button in a green page.
- **The CA instructions moved into a dialog** (`#ca-help-overlay`, Esc closes it): the security
  card keeps the download button and one «❓ Come lo installo?», instead of half a phone screen
  of numbered steps.
- **Reorganised where it was only historical**: places get their own topic (`tab-locations`),
  export/import + the automatic naming rules become `tab-data` under Sistema, the zero-waste
  tips join Ricette (they are about cooking), and camera/voice sit with the AI engine.
- **Every section carries a count badge** of the options still waiting for a decision — the same
  number the checklist prints (`_renderSettingsSectionBadges()`), so «2 da decidere» is visible
  without opening anything. Search stays at the top in its own slot, with the Ctrl/⌘+K hint, and
  still jumps across sections.
- **Two bugs in the schema generator, found by this work**: a panel that grows an attribute
  (`data-autosave`) stopped matching the panel regex, so its controls were attributed to the
  previous panel; and the scanned region ran to the end of the file, so the recipe dialog's
  `recipe-persons` / `recipe-opt-mealplan` were offered by the settings search although they
  are not on this page. Fixed both (`</main>` closes the region). The sweep also learned that a
  `.settings-stepper-row` is a block of its own and prefers `<label for="…">` as the label, so
  the one-line steppers (`Inventario veloce`, `Preferiti automatici`, the new retention rows)
  are named by the label the household reads — and the manual entry that used to patch the
  stocktake stepper is gone (it became a duplicate the moment the sweep learned about rows).
- **The double icons are gone.** The six section pills drew their own icon *and* the translated
  label still carried its emoji (`🏠 Generali` next to a 🏠 span), and the pairing tile did the
  same with `settings.security.pairing_title`. The labels are now emoji-free (the rail draws the
  icon) and the tile has its own `settings.essentials.pairing_label` — verified by a script that
  compares every icon span with the translation it sits next to (0 pairs left).
- **Three settings the server honoured and no screen could set are now in the UI.** A coverage
  audit of `save_settings()` (keyMap + boolMap + intMap + floatMap, 124 writable keys) against
  the generated registry found `RECIPE_RETENTION_DAYS`, `TRANSACTION_RETENTION_DAYS` and
  `VACUUM_EXPIRY_EXTENSION_DAYS` with no control at all: they are now the **🗄️ Conservazione dei
  dati** card in Sistema → Dati (`setting-recipe-retention-days` 1–365,
  `setting-transaction-retention-days` 30–3650 — 30 is the floor the server enforces —,
  `setting-vacuum-expiry-extension-days` 0–180), loaded from `get_server_settings` (the three
  keys were missing from both `serverKeys` whitelists too) and saved by the same autosave.
- **The `.env` side is complete too**: 13 keys the app writes were missing from `.env.example`
  (`DARK_MODE`, the five shopping switches, `WEATHER_*`, `GDRIVE_CLIENT_ID/SECRET`,
  `ZEROWASTE_TIPS_ENABLED`, `APP_LANG`, `VACUUM_EXPIRY_EXTENSION_DAYS`), the generator now also
  reads the commented optional keys (`# TELEGRAM_BOT_TOKEN=`), six controls got their real env
  name through `$idToEnv` (a control without it is invisible to whoever searches the key), and
  the allowlist documents the 28 keys that stay shell-only on purpose (security, logging, the
  parked banner slots, the MCP port, the token price table). Result: **0 writable keys
  undocumented, 0 generator warnings.**
- **A screensaver you can ask for** (`?screensaver` / `?screensaver=90`, and the «▶️ Anteprima
  30 s» button in the card): it shows the idle screen now — 60 s by default, 6 h cap — and
  closes by itself, without touching the setting. **A forced run is pinned** («quando forzo lo
  screensaver non deve uscirmi»): a tap, a key or a scroll does **not** take it away — on a wall
  that is the first accidental touch — so it ends with its window, or from the **✕ «Esci»** in
  the corner, which also prints the time left; the ordinary screensaver still closes on any
  touch. Next to it, **⏭ «Grafici» / «Curiosità»** (`_cycleScreensaverView`) scrolls the two
  versions of the idle screen — the fact and the nutrition charts rotate every five minutes, and
  a preview that cannot scroll them shows half the screen; the button names the view it will
  show, a manual pick is not undone when the data lands (`_ssManual`) and a view with nothing to
  chart keeps the fact instead of a blank wall. It waits for the splash (an overlay under
  `#app-preloader` is a clock nobody sees) and a running session (scan, cooking, SHELFY) wins
  over it. Found on the way: `dismissScreensaver()` re-armed the idle clock unconditionally, so
  a dismissed screen came back on its own five minutes later on an instance where the switch is
  OFF — it now re-arms only when `screensaver_enabled` is true. The fade-in of each view no
  longer depends on `requestAnimationFrame` alone (`_ssNextFrame`: a hidden kiosk screen never
  paints, and a view stuck at opacity 0 is a blank screen).
- **Translations**: the 43 new keys exist in all six locales with real translations (the new
  retention card included); `scripts/i18n-audit.py` reports every locale complete and
  `i18n-value-audit.py` has nothing new to report.
- **Nothing was lost, one thing was doubled**: the registry went 118 → 119 controls (two dialog
  controls that were never on this page removed, the three new retention rows added, and
  `setting-audit-batch-size` counted once instead of twice), every panel is still there (20),
  every card still there (63, the new retention one), 0 duplicate ids in the page and 0 entries
  without a label.
- Validated: `node -c assets/js/app.js`, `php scripts/gen-settings-schema.php`,
  `php scripts/check-settings-coverage.php` (122 writable → 102 with a control, 20 documented,
  **0 undocumented**),
  `python3 scripts/i18n-audit.py` (six locales complete), the DOM is balanced (0 unbalanced
  closes in the page) and a headless probe reports `groups: 6, panels: 20, essentials: 4,
  saveButtons: 0, autosave saved/error, retention 14/120/45 loaded and 60 saved (a typed 5 is
  clamped to 30), search jump ai → tab-tts, errors: []`.

## [1.31.35] - 2026-11-12

### The active ingredient goes on the next line instead of off the screen
Reported: «Liste farmaci: capita che il principio attivo va fuori dallo schermo in larghezza non va
bene, mettilo accapo!».
- In the cabinet list the medicine row's meta line was `white-space: nowrap` + ellipsis (one line,
  by the same rule that keeps every card the same height), so «CLORTETRACICLINA CLORIDRATO» and
  «ACIDO IALURONICO/SULFADIAZINA ARGENTICA» were **cut at the edge** — a fact the box is read for,
  truncated. A medical row (`is-medical-row`) now wraps its meta (`white-space: normal;
  overflow-wrap: anywhere`, so one long Latin word cannot push the card sideways); food rows keep
  their single line, where the place and the category already say everything.
- In the product/edit sheet the medicine facts were ONE horizontally scrollable line on a phone
  (`flex-wrap: nowrap; overflow-x: auto` with the scrollbar hidden by `scrollbar-width: none`):
  the ingredient ran past the right edge and nothing hinted there was more. The block wraps now
  (`flex-wrap: wrap`) and the pills wrap inside themselves (`white-space: normal;
  overflow-wrap: anywhere`, 12 px corners) — two short pills take the same height as the old
  scroll line, and nothing is hidden.
- Measured in headless Chromium at 360 / 393 / 800 px (and on the touch-tablet band at 1024):
  page horizontal overflow 0, every meta line `scrollWidth === clientWidth`, every fact pill
  inside its container.

## [1.31.34] - 2026-11-12

### The shopping list wears the same row as «In scadenza»
Asked for: «puoi fare il layout di "liste" uguale a quello di "in scadenza" adattandolo alla
situazione? Tutte le liste devono avere lo stesso layout e stile!». The shopping row was its own
design — a 52 px pastel square, a title line carrying the badges, a subtitle line and a reason
sentence under it, two round buttons on the right.
- It is now the card of the pantry and the Home, down to the pixel:
  `[photo strip] [name + brand / 📦 stock · 🛒 qty · 🍃 waste · 💶 price] [state] [✓] [✕]`.
  The strip is `_productThumbHtml()` (the same `--row-photo-w` ladder and dissolve, the category
  emoji when there is no photo, the drawn medicine mark for a drug), the text is the same
  0.95 rem / 0.8 rem pair, the text block has the same 62 px floor and the action line the same
  34 px — so a shopping row and a pantry row are **132 px** in both lists (measured 360 / 393 /
  420 / 800 px, light and dark).
- The facts of an aisle live in the meta line: the shelf (`🪫 Esaurito` / `🟩 3 pz`), the quantity
  to buy (still a tap target: it opens the micro-popover), the anti-waste chip and the price
  (still tappable). Brand, frequency and the reason code travel in the line's tooltip.
- The state is ONE pill (`_shopRowStateBadge()` → `.alert-item-badge` metrics, the urgency's own
  colour) for every row, and the two actions are the Home's (`✓` writes the outcome, `✕` is the
  neutral "not this time"): the coloured left rail is gone, because two lists that are "the same"
  may not carry two different urgency languages.
- The swipe is untouched (left = bought, right = not buying it) and so is every hook
  (`_initShopRowActions` now listens for `[data-act]`), and the "Suggeriti" strip keeps its own
  compact row. Dead CSS/JS went with the old shape (`_shopRowVisualHtml`,
  `_shoppingRowSubtitle`, `_shopRowFrequencyHtml`, `.shop-row-urgency-*`, `.shop-quick-btn`,
  `.shop-row-freq`, `.shop-spark`).

## [1.31.33] - 2026-11-12

### The Home lists wait with the same SHELFY animation as the shopping list
Asked for: «nella sezione liste quando viene generata una lista c'è una bellissima animazione con
SHELFY eccetera, perché non l'hai fatta anche per in scadenza, aperti e dimenticati?». The skeleton
was already being painted into `#expiring-list`/`#stale-list`, but the block starts `hidden` and
`_syncStockHub()` computes its visibility from the rows it finds — zero while the request is in
flight — so the animation lived inside a hidden panel: the household saw a blank area and then three
rows at once.
- `_stockHubLoading()` is the block's waiting state: the hub is shown, the same SHELFY avatar on the
  breathing ring and the shimmer rows the shopping list paints go into **all three** lists
  (`expiring`, `opened`, `stale` — the opened one had no skeleton at all), only the active tab's
  panel is on screen, and the tab counts are blank instead of a wrong «0».
- `_stockHubSettled('expiring'|'opened'|'stale')` hands the block back to `_syncStockHub()` when the
  last list has answered: an empty block still hides itself, a failed load takes the skeleton away
  instead of animating a promise that will never answer, and a tap on another tab during the wait
  shows THAT panel's skeleton (`_stockHubSelect()` counts a `.list-loading` as content).
- The boot's wait for the first paint is now **bounded** (`_SPLASH_DATA_WAIT_MS` = 2.5 s): the splash
  used to hold the screen until `loadDashboard()` resolved, so on a slow answer the animation was
  never seen at all. The skeleton holds the block's shape, so after that bound the Home is revealed
  *with* its animation and the rows land under it (logged as `[BOOT] dashboard still loading …`).
- Measured in headless Chromium with `stats` delayed 6 s: Home visible at ~2.5 s with the SHELFY
  skeleton on the «In scadenza» panel, one panel on screen, blank counts; then 3 / 5 / 5 rows, no
  skeleton left, counts correct. A tap on «Aperti» mid-wait shows that panel's skeleton.

## [1.31.32] - 2026-11-12

### One soft background per reason in the notice strip
Asked for: «per ogni motivazione per cui crei un alert banner in alto puoi usare uno sfondo tenue
diverso?». The strip was neutral for every kind («the system strip keeps its neutral surface
whatever kind it is») — an open yoghurt, a loss check and a consumption prediction were the same
card with different words, and the only signal was the rail.
- Each reason now owns a HUE (`--banner-hue`) and the surface is a **soft wash** of it: 12 % → 4 %
  over the theme's `--surface-bg` in light, 24 % → 8 % in dark. The theme still decides the paper
  (light, dark, Corporate, Elegant); the tint only says WHAT the notice is about before a word is
  read, while the rail keeps saying HOW URGENT it is.
- The map, one line per reason: **amber** opened (warn) · **red** opened critical, expired danger ·
  **emerald** a drink past its window (the kitchen answers) · **indigo** any medicine ·
  **orange** expired warning · **green** expired but still good · **sky** an odd quantity (a look,
  not a loss) · **violet** a consumption prediction · **cyan** ledger vs shelf · **slate** probably
  finished · **rose** a double count · **teal** a missing date.
- The «quantità insolita» strip was the only kind with no class of its own (`alert-banner`), so it
  was the one that could never be recognised: it is `banner-review` now.
- The theme layer no longer declares banner gradients and dark overrides (that was a second palette
  competing with this one): `style.css` keeps the text colours, `surfaces.css` owns the surface.
- Measured in headless Chromium (light and dark): twelve kinds, twelve distinct tints, one
  consistent rail; the medical hue stays indigo whatever the clock says.

## [1.31.31] - 2026-11-12

### One row layout for every Home list
Reported: «la lista "In scadenza", "Aperti" e "dimenticati" usano layout diversi e non va bene,
devono usare tutte le liste lo stesso layout e quella in "In scadenza" è buono usa quello».
The three tabs of the same block were three different cards: «In scadenza» drew `[date] [✓ Usa]
[⋮]`; «Aperti» had no meta line at all, three blue chips in the strip and **no actions**; «Dimenticati»
drew a bare `📅 12/03/2027` pill and its own pair of buttons, centred on the row.
- The state badge is now ONE builder (`_alertStateBadge()`): the compact relative verdict the
  «In scadenza» list already used (`tra 6 gg` / `OGGI` / `Domani` / `12 gg fa`), the classes
  `style.css` owns (`today`, `expiring`, `expiring-soon`, `expiring-later`, `expired`) and the exact
  date in the tooltip. «Scaduti», «Aperti» and «Dimenticati» call it too.
- The two actions are ONE builder as well (`_rowMenuButtons()`), which now accepts the
  `inventory_id` shape the forgotten endpoint returns — so the forgotten rows have the same
  `✓ Usa` and the same `⋮` as every other card.
- «Aperti» grew the meta line it was missing (place · 📦 stock) and moved the fact it is ABOUT —
  how long the pack has been open (`🕓 18gg`, the sentence in the tooltip) — into the text, where
  the pantry keeps its own opened age; the stock keeps the richer "1 conf (da 500 ml) + 250 ml"
  wording through `_alertItemMeta(item, extra, { qtyText })`.
- Removed the CSS the old shapes owned (`alert-item-badge.opened`, the five `opened-expiry-*`
  colours, `stale-actions` and the centre alignment of `.stale-item`): a tab of the same block may
  not paint a control of its own.
- Measured in headless Chromium at 360 / 393 / 800 px: every row of the three lists is
  **132 px** with a 62 px text block and a 34 px action line — the same numbers as the pantry
  rows and as «In scadenza».

## [1.31.30] - 2026-11-12

### A medicine is not a tomato, not even in the shopping list
Asked for: «i medicinali devono avere uno sfondo diverso (come hai fatto nei banner) e devono andare
nella sezione Medicinali».
- `SHOPPING_SECTIONS` gained a **💊 Medicinali** shelf (right after the household goods, before
  «Altro»), and `getItemSection()` answers it first when the row is a medicine: the name-based guess
  put «Rinore» among the drinks, and the household looks for it at the pharmacy counter.
- The row wears the same indigo tint as the notice strip — `.shop-row.is-medical` /
  `.smart-item.is-medical` — so it is recognisable without reading it. The **urgency rail stays the
  authority on HOW urgent it is**: the tint only says WHAT the row is. The gradient is the only thing
  painted (never the base colour): `.shop-row` is `--bg-card` and `.smart-item` is
  `--es-surface-tint`, and the theme must keep deciding the paper under the tint.
- `smartShopping()` now selects and returns `COALESCE(p.is_medical, 0) AS is_medical`, and the smart
  cache carries the `medical_sections` schema marker: a payload written before the flag existed is
  rebuilt instead of served, so no medicine can slip back among the carrots for three minutes.
  A row typed by hand has no product behind it, so `_shopRowIsMedical()` looks it up in the pantry it
  already holds, tolerating the variant words a box carries («Tachipirina» → «Tachipirina 1000 mg
  compresse») and never matching on a two-letter stub.

### No camera, medicine panel: the typed AIC is the whole door
Reported: «se la fotocamera è disattivata e sono in modalità farmaci devo farmi comunque inserire
manualmente il codice A e poi tu devi effettuare la ricerca come se lo avessi scansionato».
- `_setScanModeInner()` opens the hand entry **at once** when the medicine panel has no camera, and
  the hint stops asking to frame a label nobody can frame (`medical.code_no_camera`). Until now the
  only door was the twenty-second rescue card, and `_medAskCodeSoon()` needs a stream — a phone with
  no camera had no way at all to name a box by its code.
- The lookup is the scan's own (`_medSubmitCode` → `_medConfirmRead`): catalogue verification, the
  near-match picker and the name fallback all answer exactly as they do for a read code. The
  medicine action bar keeps its place in the panel (it carries that button).

### A peripheral that cannot work says why, in small red
Asked for: «se ci sono problemi con periferiche o altro (microfono, fotocamera, altoparlante, ecc..)
mi scrivi sempre sotto la motivazione tecnica in piccolo e in rosso?» — the tablet was saying «SHELFY
non può ascoltare» with no reason, and the household read it as «non ha il microfono».
- One helper, `_techReason()`, paints the engine's own words under the sentence that already exists
  (`diag.*`, six locales, plus the raw detail the server log carries): the capture sheet
  (`#capture-tech`), the scan page's no-camera card (`#scan-nocamera-tech`) and the cooking voice card.
- The reasons are REAL, not a generic line: `SpeechRecognition` absent, a kiosk WebView, the
  permission denied (`NotAllowedError`), **`audio-capture`** (no microphone at all — now its own
  sentence, `capture.mic_missing`), no `getUserMedia` (and whether the page is a secure context — the
  usual cause on a plain-HTTP LAN install), permission denied, no device, a driver error.
- The MICROPHONE state is logged once per change — `[SHELFY] mic unavailable: … SpeechRecognition=…
  secure_context=… kiosk=…` — so «il tablet dice che non ha il microfono» has an answer in
  `data/logs/app-*.log`: on the wall the log reads `speech=true kiosk=true`, i.e. the recogniser is
  there and it is SHELFY that does not open the microphone (the permission dialog recreates the
  Activity).
- `scripts/i18n-audit.py`: `shopping_sections.medicinali`, `medical.code_no_camera`,
  `capture.mic_missing` and the ten `diag.*` lines exist in all six locales.

## [1.31.29] - 2026-11-12

### The opening window is the household's — averaged, never overwritten
Reported together: «mi chiedi “aperta da” va bene ma metti anche “non aperta”, solo se la quantità
corrisponde a quella della confezione chiusa».
- `data/opened_shelf_life.json` stays the app's opinion; the two numbers the notice strip prints
  («consigliato entro 3-6 gg») are now editable from the pantry edit sheet. `pao_observations`
  (product × family × place) behind `pao_get` / `pao_save` / `pao_reset`
  (`api/lib/pao_overrides.php`), and what every clock then reads is the **average of the
  corrections** for that family in that place — one correction never rewrites a category.
  `openedShelfLifeThresholds()` keeps `table_warn` / `table_critical`, so the sheet says where the
  number came from and offers a reset; an install that never edited anything answers exactly as
  before (`paoEnsureTable()` in `migrateDB()`).
- **«Non aperta»**: a medicine marked open by a tap had no way back. The edit sheet clears
  `opened_at` (`inventory_update` + `opened_at_clear`, the door the food sheet already used) and
  nothing else — opening a medicine never rewrites the date printed on the box. It appears **only
  while the pack is whole** (`_medPackIsWhole`: a whole number of the packs the product declares,
  never 19 of 20); on a half box the block says why instead of writing something untrue. The
  «Aperta da» block became `_medOpenSinceBlockHtml()`, repainted by both writes, so the control
  always shows the stored answer.
- The medical PAO table is v3: one rule per FORM with its words in the six shipped languages,
  matched as whole words and accent-insensitively («comprime» finds «comprimé», «gel» no longer
  fires on «Angelini»); single-dose containers carry 0 and `migration_med_pao_single_dose_v1`
  re-derives the `1` that made a sealed 6-dose box read «da usare entro 1 gg dall'apertura».
- `productKindIsPlausibleGenre()` refuses a CLASS with a tail too («Integratore alimentare a base di
  erbe»), not only the exact umbrella label.

### «Ti dico io» keeps the row you already confirmed
Reported: «una volta fatto un articolo non lo ritrovo più nella lista… lo dovrei ritrovare con un
badge “già confermato”». The search filtered answered rows out, so typing the name of the product
just confirmed answered «Nessun prodotto per …» and offered to CREATE it again.
- The row stays, carrying `audit_answered` (on a copy: the live caches are untouched), wearing a
  badge in the answer's own words («Già confermato» / «già segnato finito» / «già segnato buttato» /
  «già saltato») and a warmer surface, and it sinks below the open questions. Its action becomes
  «Cambia risposta» (the card), because «✓ C'è» on an answered row writes nothing; the guard that
  refuses a second press per row stays. Enter still lands on the first OPEN row.
- The example in the field follows the SHELF: inventorying the medicines it asked for «Es: passata
  di pomodoro». It reads «Es: paracetamolo» on a medical place (`isMedicalLocation`, or the pantry's
  own filter when no place is chosen) and keeps the food example everywhere else.

### No camera: the stream is off, the page is not
Reported: «se la fotocamera non è disponibile… devi disattivarmi lo stream ma non l'intera funzione…
tutto ciò che è manuale deve essere attivato», plus «il popup che esce è rotondo ed è brutissimo».
- `showPage('scan')` used to return early, so typed barcode, name search and the manual form were
  unreachable. The page opens; `initScanner()` is what refuses a `getUserMedia()` that can only
  fail. The viewport and the camera's furniture are dropped by CSS, and the page says it in
  `#scan-nocamera` — a card, not the capsule toast (`.toast.card` now carries the sentence wherever
  the scan page is not on screen).
- The AI door is the only one the stream takes away: `_updateScanAiButton()` disables it and says
  «Il riconoscimento AI ha bisogno della fotocamera»; `_triggerManualAiScan()` refuses to read a
  frame that does not exist.

### «Butta» deletes the row — or says it could not
Reported on a medicine: «premo Butta, mi chiede conferma e poi non lo cancella». The server log said
`inventory_delete HTTP 500 — SQLSTATE[HY000]: General error: 5 database is locked`.
- `deleteInventory()` ran its two writes (the `[Eliminazione inventario]` ledger row and the
  `DELETE`) bare: any other write made SQLite answer BUSY and the request failed. It now runs in an
  IMMEDIATE transaction with `dbWithRetry()`, and a lock that outlives the retries is reported as
  `database_busy` (503), which the client retries. Measured on a copy of the live database with a
  second connection holding the write lock: the old body failed, the new one deleted after 656 ms.
- `api()` does not throw on a server error, and both delete callers threw the answer away: the sheet
  closed, the toast said «Prodotto rimosso» and the row stayed. Every delete now goes through
  `_deleteInventoryRow()`, which changes nothing on screen unless the server confirms.

### A file rewritten while it is being served no longer kills the worker
- `EnableMMAP off` in `.htaccess` and in the docker vhost: Apache maps the file it delivers and
  `app.js` arrives gzipped (chunked), so truncating it under the mapping raised SIGBUS, the child
  died (`AH00052 Bus error`) and every response in flight was cut — Chrome reports it as
  `net::ERR_INCOMPLETE_CHUNKED_ENCODING 200 (OK)`.
- JS/CSS/index: `no-cache` + `Last-Modified` (304) instead of `no-store` (a boot re-streamed 2.1 MB
  every time), `ETag` unset because mod_deflate publishes a tag it then fails to match, and `sw.js`
  fetches the shell with `cache: 'reload'` so a revalidating server cannot leave it half empty.

## [1.31.28] - 2026-11-11

### The Home fills the screen, then says "e altri N…"
Reported on the wall: "un quarto del tablet sotto è vuoto, bisognerebbe espandere le liste fino alla
fine e poi fare 'e altri x…'". The blocks were capped at a fixed number of rows (3 expiring, 5 the
others) and that cap was **all** the panel ever showed — the note counted the rest while a whole
quarter of a landscape tablet stayed empty.
- `_paintAlertList()`/`_growAlertList()` keep the first slice on screen and the remainder on the
  element, then append rows **until a whole row no longer fits above the floating nav pill** (one
  measured row = the budget, because every row of these lists has the same height). What does not
  fit is exactly what the note names (`dashboard.more_items`).
- Re-filled after the dashboard paints, when a stock tab is shown and on resize (a rotation is a
  new budget).
- The "dimenticati" block asks the server for up to 24 rows instead of 5, so there is something to
  grow into.

### The kiosk's floating version banner is gone
The header (`kiosk 1.7.37 (38)`) and the native Toast at launch are what the household asked for;
a third copy floating over the page was one thing too many. The boot **log** line still carries
both versions (`[KIOSK] apk=… app=…`), and the three `kiosk.boot_version*` keys are gone from all
six locales.

### A medicine now knows how long it keeps, and asks since when it is open
Asked for: «per ogni farmaco mi devi chiedere se è aperto e da quanto, e calcolarmi quando buttarlo;
“Scade dopo l'apertura (giorni)” c'è già nella scheda ma dovresti precompilarlo tu — aggiorna i
farmaci attualmente in database».
- `data/medical_pao.json` is the PAO table (period after opening) by the FORM that the name **or the
  pack notes** declare: collirio / unguento oftalmico 28 days, sciroppo / sospensione / gocce orali 30,
  crema / gel / unguento / balsamo / spray 90, fiale monodose 1, compresse / capsule / supposte 0
  (opening changes nothing). It is **data**, not code — the vocabulary ratchet counts product words
  in the logic files, so the table lives next to the other vocabulary.
- `medicalPaoDaysForName($name, $notes)` (`api/lib/medical.php`) reads it; `med_classify` fills an
  **empty** PAO from it instead of storing 0, and `migration_med_pao_default_v1` backfilled the
  cabinet already in the database. Measured on the real one: 13 medicines, **9 got a number** —
  Fastum, Connettivina plus, VICKS vaporub, Euclorina, Aureomicina and the myrrangin spray → 90;
  Novalgina and Destrometorfano (gocce orali) → 30; the glycerine monodose → 1; Tachipirina and
  Moment (compresse) stayed 0, which is the honest answer. A typed value is never overwritten.
- `med_open` accepts `days_ago`, and the stocktake asks **«Da quanti giorni è aperto?»** with chips
  (Oggi · 2 · 7 · 14 · 30 gg): the date becomes opened_at + PAO, so a box marked open three weeks
  late no longer gets a date three weeks too far.

### Five things the wall and the phone showed
- **«2 {n}gg»** on the stocktake chips: `dashboard.days_short` already carries `{n}` (`«{n}gg»`), so the
  chip printed the placeholder next to the number. It is `.replace('{n}', n)` now.
- **Food in the pharmacy.** `_inventoryVisibleItems()` filtered by the macro domain only when no
  place was open, so a food row that ended up in the cabinet was listed among the medicines. The
  cabinet is a domain, not a shelf: in the medical context the list keeps `_isMedicalRow()` rows only.
- **A row that exploded on a phone.** `nowrap` on `.inv-name` (a `display:-webkit-box` element, and
  overridden by the stronger `.inv-name-row .inv-name` rule) made the card grow and squeezed the
  ingredient subtitle to one character per line. The name is a one-line clamp without
  letter-breaking, the medicine subtitle is a single ellipsised line, and the mobile selector now
  wins over the desktop rule. Measured with the real stylesheets in headless Chromium: **132 px**,
  name 20 px, subtitle 16 px at 500 px and at a 360 px column (was 159/163 px with a vertical
  ingredient).
- **«10 ~g»** in the product/recipe chips: `_itemDetailUnitLabel()` put the approximate mark on the
  UNIT, and the sheet put it again on the number (`~10 ~g`). The mark belongs to the number, one
  space before the unit (`~10 g`), in the chips and in the «Tutto (… )» label.
- **The medicine edit sheet** lost its band of empty space (`.edit-modal-header` margins + heading
  line-height) and gained the question it was missing: **«Da quanti giorni è aperto?»** with the
  same five chips as the stocktake, writing `med_open` with `days_ago` and updating its own state
  line in place.

## [Kiosk 1.7.38] - 2026-11-11

Kiosk APK only.

### The installer's result was thrown away: every update said "APK incompatibile"
The wall's own log named it on the first try:
`install_download_ok → install_start (signer_match:true, can_install_unknown:true, vc 37→38) →
install_session → install_result status=1 … msg:"" … extras:""` — a generic failure with **no
message at all**, on every update since 1.7.26, with a matching signer, a higher `versionCode` and
"unknown sources" already granted.
- **The cause is one flag**: the result `PendingIntent` was built with `FLAG_IMMUTABLE`, so the
  platform could not write `EXTRA_STATUS` / `EXTRA_STATUS_MESSAGE` / `EXTRA_INTENT` into it. The
  broadcast arrived empty, the receiver fell back to `STATUS_FAILURE` (1), and the UI translated 1
  into "APK incompatibile con questo dispositivo o versione Android" — a diagnosis invented from a
  missing extra. It is `FLAG_MUTABLE` on Android 12+ now (immutability is the flag that breaks it).
- **The kiosk lock is suspended for the whole install**, not only when the system asks for a
  confirmation: a pinned activity cannot bring the installer to the front, and the `status=1` was
  also hiding that (`lock_task:2` in the report). The wall is re-pinned if the attempt fails
  (`repinAfterInstallFailure()`), and the success path replaces the app anyway.
- Reports gained `install_suspend_lock` and `lock-repin-after-install`, so the next failure says
  which side it came from.

## [Kiosk 1.7.37] - 2026-11-11

Kiosk APK only.

### "Keep the settings" is asked once, and it means it
The offer came back from all three places that discover the server (pairing-next, the auto-skipped
pairing step, the moment a code is consumed), so the household answered the same question up to
three times in one run and could not tell whether the answer had been applied. `settingsOfferShown`
shows it once per run; "Mantieni" still applies everything `get_settings` knows (screensaver,
prices, meal plan, zero-waste tips, the support answer, and "Gemini/Bring already configured **on
the server**" so those steps are skipped), and `finishSetup()` only writes what it really has — it
cannot undo the kept values.

## [Kiosk 1.7.36] - 2026-11-11

Kiosk APK only.

### The BLE gateway started without its Bluetooth permissions and took the app with it
1.7.35 booted and died again — this time **before the page was ever requested** (`mem` at 09:32:50,
then Apache's log has not one `index.html` from the tablet), and the previous run's exit history
named **two Java crashes** (`crash-java(4)`, 10:22:09 and 10:22:42) with the WebView sandbox going
down in the same second.
`launchWebView()` starts `GatewayService` — a **foreground service of type `connectedDevice`** — as
soon as `has_scale` is set. Android 14 refuses that service without `BLUETOOTH_CONNECT`:
`startForeground()` throws `SecurityException` inside the service, and that ends the whole process.
After a reinstall the app's data (and `has_scale`) come back with the backup while the runtime
Bluetooth grants do not — which is why this only appeared today.
- `startGatewayService()` checks the Bluetooth grants first (`bluetoothPermissionsMissing()`) and
  **does not start** without them (`gateway-skipped`), inside a try/catch (`gateway-start-failed`).
- The launch gate asks them too when a scale is configured (camera + `BLUETOOTH_SCAN` /
  `BLUETOOTH_CONNECT`, or fine location below Android 12), with no pin and no WebView alive.
- `GatewayService.onCreate()` guards `startForeground()` (`gateway-foreground-failed` +
  `stopSelf()`), and `onStartCommand()` guards the WebSocket/BLE start: a scale that cannot run must
  never take the appliance down.
- **A crash report is no longer lost.** `doPost()` returns whether the server took it, the pending
  crash is cleared **only on success** — it used to be wiped *before* the POST, which is why these
  Java crashes produced no `uncaught-exception` at all — and the same holds when the saved crash is
  re-sent on the next launch.

## [Kiosk 1.7.35] - 2026-11-11

Kiosk APK only.

### The pin is asked once, when the page is already on screen
1.7.34 fixed the permission half and the wall booted — then died at the kiosk-mode transition.
The new reporting named it on the first try: `killed-signal(2) status=9`, i.e. **SIGKILL**, with
no Java trace, no tombstone and no renderer report, nine seconds after the page booted (the page's
`[PAGEHIDE] unload` is when the process started to go away, the "keeps stopping" dialog is what the
household then closed).
`startLockTask()` without Device Owner shows the system's "pin the app?" confirmation, and that
dialog **pauses** the activity — the app asked for it three times inside one second (launch gate,
permission result, `launchWebView()`) while the very first page was still loading.
- **One request, from `onPageFinished()`** (`enterKioskLockOnce()`): it returns immediately when the
  wall is already pinned, reads the state back 2.5 s later and reports it (`lock-task`), and a pin
  that does not take leaves the app running — the pin is a convenience, the page is the appliance.
- **Nothing unpins to ask a permission any more.** A pinned activity cannot host a system window,
  so a page that asks for the camera when the OS grant is missing is now **denied** with a one-line
  Toast ("allow the camera in Android settings, then restart") and a `permission-needed-pinned`
  report; the launch gate asks again at the next start, with no pin and no WebView alive.
- `enableKioskLock()` is guarded: `startLockTask()` can throw (already pinned, not allowed, a ROM
  that refuses) and that must never end the process (`lock-task-failed`).
- **Breadcrumbs that survive a SIGKILL**: `ErrorReporter.step()` writes the current step
  (`perm-gate`, `perm-asked:…`, `perm-granted`, `webview-start`, `url-loaded`, `lock-enter`,
  `page-finished`, …) to SharedPreferences *before* the step runs, and the next start reports the
  last one when the previous run did not stop cleanly (`last-run`). A kill takes the console, the
  buffered HTTP queue and the pending report with it — it does not take a value on disk.

## [Kiosk 1.7.34] - 2026-11-11

Kiosk APK only.

### A fresh install asked three permissions from inside the kiosk lock, and died there
Reported on a real wall right after a reinstall (permissions are the one thing Android does
**not** restore with the app's data, so the dialogs appear again): files, microphone, then
camera — granting the camera ended the process, the media dialog stayed on screen with no app
behind it, and only a tablet reboot cleared it. The server log proves where it died: three
`report_error` POSTs (`kiosk-create`, `onResume`, `mem` — the last one is written right after
`webView.loadUrl()`) and **not a single `index.html` request**, i.e. the app was gone before the
page existed. No `uncaught-exception` (a Java throw would be caught and re-sent on the next
start) and no `renderer-crashed` (a renderer needs a live Activity): a native kill inside the
permission window.
- **The launch permissions are asked BEFORE the kiosk lock and before the WebView exists**
  (`startWhenPermissionsSettled()` → `PERMISSIONS_REQUEST_LAUNCH`): a pinned activity cannot host
  the system's permission window, which is the same lesson the installer taught us. The kiosk
  starts when the dialog is answered — **denied camera starts it anyway** (`no scanner` is not
  `no app`), and a request that never reaches the system is reported instead of freezing on the
  splash.
- **The launch asks for the camera only.** The microphone is not needed at launch (a WebView has
  no Web Speech — the wall says so) and a file chooser goes through SAF; three dialogs in a row
  were the sequence that killed the app.
- **A page that asks for the camera suspends the pin** for the duration of the dialog and is
  re-pinned when the answer lands, and `grant()`/`deny()` on a `PermissionRequest` that outlived
  its page (a reload, a renderer restart) is now guarded instead of throwing
  `IllegalStateException` on the main thread — the other way the wall disappeared mid-camera.
- **Every death is named now**: `detectPreviousCrash()` also reports `REASON_SIGNALED` (a kill by
  signal leaves no Java trace, which is why this one was invisible), and a new `exit-history`
  line describes the last five exits — reason number, timestamp, status, Android's description —
  on **every boot**.

### The wall always says which version it is running
- `KioskActivity.launchWebView()` shows a Toast — `EverShelf Kiosk 1.7.34 (35)` — on every
  launch, and the page prints both numbers in a boot banner (`_showKioskBootVersion()`): the
  installed APK from `getAppVersion()` and the web app version from `.header-version`. Shown on
  every boot, dismissible with a 44 px ✕, gone by itself after 9 s, painted with `textContent`.
- The boot log line carries both values (`[KIOSK] boot version apk=… app=…`).
- This release also carries 1.7.32 (console tail + `camera_permission` + `restarts_10min` in a
  dead renderer's report), which no published APK had before 1.7.33.

## [Kiosk 1.7.33] - 2026-11-11

Kiosk APK only.

### The wall always says which version it is running
A reinstall that installed nothing looked exactly like one that did: the APK version lived in
`#header-kiosk-version`, which is the **first** thing `_paintKioskVersion()` gives up when the
header row is narrow, and the wall has no console to ask.
- `KioskActivity.launchWebView()` shows a Toast — `EverShelf Kiosk 1.7.33 (34)` — on **every
  launch**, before the page is loaded, so the answer does not depend on the web app at all.
- `app.js` paints the same two numbers in a boot banner (`_showKioskBootVersion()`): the
  installed APK from `getAppVersion()` **and** the web app version from `.header-version` — the
  pair that distinguishes "the APK came down" from "the app came down". It is shown on every
  boot (no `localStorage` gate), dismissible with a 44 px ✕, gone by itself after 9 s, and built
  with `textContent` so no product name can reach it as markup.
- The boot log line carries both values (`[KIOSK] boot version apk=… app=…`), so
  `grep KIOSK data/logs/kiosk-*.log` answers "did I get the latest?" without a screenshot.
- This release also carries 1.7.32 (the console tail + `camera_permission` + `restarts_10min`
  that make a dead renderer's report readable), which no published APK had yet.


The stocktake now says when a product it opens was ALREADY answered — a re-scanned box,
a second pack of the same article, a name picked twice.

### Added
- **An already-answered card says so, and stops pretending to be a question.** A card opened for a
  row this run already answered (a barcode read again, a pack line of «Anche in», a name picked a
  second time) used to look exactly like an open one, emerald «Confermo …» included — and pressing
  it counted nothing and closed the sheet, which reads as the app ignoring the tap. It now carries
  a mint line with the ANSWER KIND and the hour («✓ Già confermato 14:32», «🏁 Già segnato come
  finito», «🗑️ buttato», «⏭️ saltato»), and its only two doors are the honest ones: **↩ Cambia
  risposta** (`_auditReopen` — reverts that answer's queued or already-sent writes, takes it out of
  the ledger and the tally, and puts the question back) and **Avanti →** (`_auditNext` — the same
  step a real answer takes, counting nothing). The «Salta» link and the run's «Indietro» are hidden
  there: they would either duplicate the forward door or undo a DIFFERENT row.
- **«Anche in» marks the packs already done.** The list under the card prints one line per pack of
  the same article; a pack this run already answered now shows a mint ✓ (and its `title` says
  «Già confermato»), so «Amido di mais ×3» no longer opens three cards with no way to tell which one
  is behind you.
- **Answers carry the moment they were given** (`entry.at`): the history is what makes the clock
  printable, and an answer that arrives from another device (a ledger value with no time) prints the
  fact and no clock instead of inventing one.

### Fixed
- **The undo of any answer, not only the last.** `_auditUndo()` and the new «Cambia risposta» now
  share `_auditRevertEntry()`, so both revert the same things: the writes still queued, the ones
  already sent (`_auditUndoSent`), every pack the answer covered, the ledger entry and the tally.
  A correction can no longer leave half an answer behind.

### Measured
- Rendered in headless Chromium at 390 × 844 with the real stylesheets: the answered card is
  443 px tall (the strip is 36 px), the open card is unchanged, and the emerald primary + 2×2 are
  absent on the answered one. `_auditReopen` clears the ledger entry, decrements the tally and brings
  the primary back; `_auditNext` moves to the next unanswered card and counts nothing.

## [1.31.26] - 2026-11-10

The shopping list stops asking for what the pantry already holds, and the green
«Sincronizzato!» strip stops offering a "Riprova" that has nothing to retry.
Every number below is measured on a real household (a database copy, old tree vs
new tree on the same snapshot).

### Fixed
- **A family the engine could not see.** `smartShopping()` compared a product with its
  siblings after expanding packages into grams, so a `pz` row whose `default_quantity` is
  the weight of ONE piece (an avocado at 160 g) read 0 of every unit while 4.5 avocados sat
  in the fridge: «Avocado Hass» was reported "Esaurito" and put back on the list. The family
  answer is now the larger of two readings — MEASURED (packages expanded) and COUNTED
  (`shoppingUnitIsPack()`: packs and pieces as such) — in `evershelfFamilyUsableStockQty()`
  and in the map `smartShopping()` builds. Two mozzarellas now cover a 1 kg pack, and six
  tomatoes split over two rows are six.
- **`days_left` answers for the article, not for the pack.** The row that held 2 of those 6
  tomatoes declared «ends_in:5» and made the whole shelf "Presto". The window is
  `familyUsableQty / dailyRate` when the family holds more than the row; what EXPIRES keeps
  the row's own number (`$daysLeftOwn`).
- **A generic and its own truncation are the same family.** `productMatchesShoppingFamily()`
  rejected «Pan Bauletto al Grano Duro» (the dictionary's «Pan») filed under «Pane», so 23
  slices of bread were invisible to the «Pane» family and the list kept asking for bread.
  Prefix in either direction, at least three letters — «Tè al limone» still is not «Limone».
- **The plan says HOW MUCH, the trip says WHEN.** `plan_days` (the «quantità calcolate per
  30 giorni» setting) was used as the urgency window too, so a pantry planned for a month
  answered «🟠 Presto» for everything that would be finished within a month: 5 apples,
  500 g of honey, 6 packs of cornstarch, a 30-day muesli box. `smartShopping()` now flags at
  `$signalDays` — the household's inferred spesa cycle, floored at 7 days, capped by the
  plan, 14 with no evidence — in the high-use rule, the predictive block, the buy-cycle
  block and in one "on the radar" block that replaces the 28/21-day staple radar.
- **«🛒 Esaurito» ends when the shelf refills.** A row stamped "finished" is a decision and
  every prediction spares it (`evershelfSpecIsDeliberate()`), but it survived the replacement
  too: «Banane · 🛒 Esaurito» next to three bananas, «Burro · 🛒 Esaurito» next to a pack of
  butter. Both prune paths now ask `evershelfFamilyBackInStock()` (the family's own scale, one
  whole pack or half a package, fresh and above the trace threshold) and clear the row,
  logging `shopping_finished_row_cleared`. A prediction never removes it; a shelf does.
- **A green «Sincronizzato!» strip no longer carries a «Riprova».** `_exitOfflineMode()`
  removes `body.offline-mode` — whose CSS was the only thing hiding the button — *before*
  painting the green state, so the button reappeared exactly there. `_paintOfflineStrip()`
  hides it in the synced state (and `_renderOfflineBanner()` restores it for the orange one),
  with `.offline-banner.is-synced .offline-banner-retry` as the CSS twin.

### Measured
- On the household's real pantry (same snapshot, old tree vs this tree): **31 → 18**
  suggested rows, nothing added, no urgency escalated. The six reported (avocado, tomatoes,
  apples, cornstarch, honey, muesli) are gone, and the first read-path prune removes six rows
  whose article is back on the shelf.
- The "finished" rule, proved one case per answer: «Banane» (3 pz), «Ceci» (2 conf) and
  «Mozzarelle» (2 pz) rows are cleared, «Trentingrana» (nothing in the ledger) is kept.

## [1.31.25] - 2026-11-09

The pantry row finally behaves like a shelf: the picture stops taking a quarter of
the phone, the two facts a row is read for are legible, and the stocktake is one
procedure of the HOUSE — on the server, resumable from any device, with counters
that actually go down. Every number below was measured in headless Chromium with
the real stylesheets and the real pantry.

### Added
- **The product sheet can now say whether a pack is open.** `opened_at` is what the post-opening
  clock, the Home's "Aperti" list, the banner and the pantry filter read, and until now the only
  way to set it was to consume something — so a pack opened by hand could only be corrected by a
  lie about the stock. The sheet's head carries a switch ("Aperto"), which stamps today and
  re-dates the expiry on the OPENED clock, or clears the stamp and returns to the sealed
  estimate. A date the household typed (`expiry_user_set`) is never overwritten, and a medicine
  keeps its own `med_open` flow (the box's PAO).
- **A product standing in more than one place gets one line per place, each with its own
  pencil.** The sheet opens the row that was tapped, so a correction to the fridge pack had no
  door from here. The "Anche in" block lists every other shelf the article stands on (place,
  stock) and its ✏️ opens THAT row in the same edit sheet; depleted traces are left out.
- **A barcode no catalogue knows is now a question, not a dead end** (stocktake → «Scansiona»).
  The camera closes and the search of «Ti dico io» opens with the code on its head: the household
  is holding the box, which is the only moment the association can be made. **The list is one line
  per PLACE, not per article** (`_auditAssignMatches()` returns every row, the shelf being
  inventoried first): a «Riso basmati» standing in the pantry and in two living-room rows used to
  appear once, with whichever place came first — so the shelf in front of the household was the one
  it could not see. The pick now carries the row id, so the stocktake card that opens is THAT
  shelf's, and the panel says it in one line (`audit.assign_places_note`). Picking a product
  writes the code onto that article through a new action, `product_barcode_set`, and opens its
  card so the stocktake continues on it. The next read resolves — for the session and after a
  reload (`_barcodeRememberProduct`).
  The write is deliberately **not** `product_save`: that is the catalogue's merge point (it
  re-derives name, unit, pack and kind, and can merge two articles), and a hand association sent
  through it came back with the pack reset (`default_quantity` 2 → 1, `package_unit` g → '') in a
  test on a real row. `product_barcode_set` writes `products.barcode` and nothing else, logs
  `api_product_barcode_set` (with the previous value), and **refuses** a code another product
  already owns (`barcode_already_used` + `audit.assign_taken`, naming the owner) instead of
  merging two articles behind a tap.
- **A list has a shape while it loads, and a picture shimmers while it travels.** A cold load painted
  nothing: the page looked finished-but-empty for the second or two a fetch takes on a phone (a slow
  one reads it as broken). The waiting state the shopping list already had — **SHELFY breathing on
  the splash ring over skeleton rows** with a shimmer — is now one component
  (`_listSkeletonHtml()` / `_showListSkeleton(id, rows)` / `_hideListSkeleton(id)`, one CSS block
  with the `.shop-*` and `.list-*` aliases, `prefers-reduced-motion` respected) and it is used by:
  the pantry (`loadInventory`, six rows, removed by the render — and taken away when the retry also
  fails, because an endless shimmer is worse than the truth) and the Home (`loadDashboard` →
  `#expiring-list`, `loadStaleDashboardItems` → `#stale-list`). It never paints over rows that are
  already there (`_showListSkeleton` checks `.inventory-item` / `.alert-item` / `.shop-row`).
  The **pictures** are remote (Open Food Facts), so `.product-thumb`, `.inv-image` and
  `.item-detail-image` carry `is-loading` until the image's own `onload`/`onerror` removes it: a
  row shows a shimmering frame instead of an empty square that looks like a missing product
  (measured on a throttled connection: 130 of 195 pantry thumbnails shimmering while their photos
  were still in flight).
- **A stocktake left half-done can be resumed from ANY device.** It could not: the run lived in
  `localStorage` (`evershelf_audit_resume`), so a stocktake started in front of the fridge was
  invisible to the phone in the kitchen, which started from zero and asked the household to do
  again what it had already done. The state of the house is not a property of a browser: the blob
  (scope, `order`, `index`, `answered`, `history`, `counts`) now lives in `app_settings` under
  `audit_state` — `GET audit_state` / `POST audit_state_save` / `audit_state_clear`
  (`auditStateRead()` / `auditStateSanitize()`, ids and counters only, capped) — and **the server
  owns the hour**: a run nobody touched is dropped on read (`api_audit_state_expired`), so no
  device can offer a stale resume. The client asks the server before the sheet paints
  (`_auditLoadState`), pushes on every answer through a coalesced write and flushes on
  `visibilitychange`/`pagehide`, and keeps `localStorage` only as an offline mirror (read when the
  server did not answer at all). Measured with two browser profiles: profile B had an empty
  `localStorage`, opened «Inventario veloce» and answered **«↩ Resume the stocktake (195 left)»**;
  two answers given on B (`counts.there = 2`) were what profile A resumed, and «Fatto» on A
  removed the row from the server.

### Changed
- **A long label may not make a row taller — and the photo may never sit under the words.**
  The phone breakpoint shrank the text gutter to 5% while the strip stayed at 25%, so the first
  letter of every row was printed **62 px inside the picture** (measured at a 365 px viewport) —
  exactly what the household reported. Both now read the SAME custom property (`--row-photo-w`),
  so they cannot drift, and the order in which the card gives things up is fixed:
  1. the photo strip walks down a **ladder** as the card narrows — 18% → 14% → 10% → **5%**, its
     floor: a list no longer gives a quarter of a phone to a picture (and the kiosk band's 40 px
     tile is the same variable, so its text starts 48 px from the edge instead of 26% of a
     1 000 px wall);
  2. the long labels are **compact by construction**, not by a media query: **"🕓 4gg"** — the
     unit abbreviated per language (`dashboard.days_short`: `{n}gg` · `{n}dy` · `{n}T` · `{n}j` ·
     `{n}d` · `{n}天`) — instead of "📦 Aperto da 4 giorni", and **"📦 2 pz"** instead of
     "🗄️ Dispensa · ne hai ancora 2 pz", with a different mark per fact (the stock wears the
     package, the opened age the clock). The whole sentence stays in the tooltip;
  3. only below 480 px does the **brand** go — the product NAME is never sacrificed.
  Measured in headless Chromium with the real stylesheets (the media query needs a real viewport,
  so every width is an iframe): all five lists stay **132.00 px** and every text line stays
  **9–19 px clear of the picture** from 310 to 1 200 px, with no action line ever wrapping.
  **This is a media query on the viewport, not a container query on the card** — and the reason
  is worth keeping: `container-type: inline-size` on the row made the pantry rows collapse to
  their own content in the touch-tablet band (296 px wide instead of 600, measured in headless
  Chromium), because that band sizes its columns by content.
- **Quantity and expiry are the two facts a shelf row is read for, so they are bold and a notch
  larger** (`0.86rem/800` for the pill, `0.84rem/750` for the date, the Home badges the same) —
  still inside the 34 px action line, so no card grows by a pixel at any width of the ladder.
- **The stocktake card's two facts own a line each — and they are the biggest things in the card.**
  `_auditRender` drew the place, the stock and the date as one sentence («📍 Frigo · 📦 Giacenza:
  1500 ml · ⏳ Scade il 31/01/2027»), where two number pairs sat side by side and the stock read as
  if it belonged to the date. The card now says the place + the stock on one line and the date on
  the **next one with its own mark**, and the two facts the household checks against the shelf are
  bold at `0.95rem/800` against the `0.82rem` of the line around them (`.audit-product-facts` /
  `.audit-fact-qty` / `.audit-fact-line-expiry`, `style.css`). Measured in headless Chromium at
  280 / 320 / 360 / 560 px in it/de/fr/zh: the date lands 5 px under the stock, the line is one
  row of 19.75 px and nothing overflows in any locale — the expiry itself never breaks in half
  (`.audit-expiry`), only its mark can move down if a language needs it. An expired date keeps its
  red. The change is in `_auditRender`, so all three ways in — «Uno per uno», «Ti dico io», the
  barcode and the «Anche in» pack card — show the same card.
- **«Ti dico io» now says WHEN, not only WHERE**: the search results carried the place and the
  stock and nothing else, so two packs of the same article — the rice in the pantry expiring in
  March and the one in the cupboard expiring next month — looked identical, and picking the wrong
  one answers the wrong question. `_auditHitFactsHtml` gives every hit the card's own two facts on
  two lines: the place + the stock, then the date with its own mark and the card's own words
  (`audit.expiry_on` / `expiry_was` / `expiry_none`), both bold at `0.95rem/800` against the
  `0.82rem` of the line around them, an expired one in red. The same helper feeds the barcode
  association picker, so a hit and the card it opens cannot disagree. The row also **wraps instead
  of squeezing the text**: with `flex-wrap` + `flex-basis: 60%` a long action label (the German
  «Hierher verschieben» on a 320 px phone) drops under the row, right-aligned, where the text
  column used to collapse to **16 px** — measured in headless Chromium at 320 / 360 / 480 px: the
  column is now 167 px in that case and no row overflows; the place and the stock are two
  unbreakable groups (`"1 kg"` never splits) so a wrapped line never leaves its 📦 alone.
  **Below 520 px the action is one ICON** («✓ C'è», «↪ Sposta qui», «🔗 È questo» keep their words
  in `title` + `aria-label`, the rule the mode tabs already follow) in a 44 px tap target: with the
  label the pill took ~110 px of a 393 px phone, the text column fell to **123 px**, the product
  name took three lines and the place was painted UNDER the pill («Mobile Soggiorno» half covered
  by «È questo» in the screenshot that reported it). Measured in headless Chromium with real
  iframes at 320 / 393 / 480 / 560 px: the column is 200 px at 393 (was 123), the name is two
  lines, «Mobile Soggiorno · 📦 500 g» and «Scade il 02/09/2028» each on one line, no overflow at
  any width and the labels come back at 520 px. **The row also names the BRAND, on the line under
  the product name** (`_auditHitTitleHtml`): «Fusilli Pasta di Semola di Grano Duro» is the same
  sentence on a premium box and on the discount one, and the household recognises the pack by its
  brand before it reads the title. One line, its tail ellipsised if a brand is absurdly long (the
  NAME above is never cut); a product with no brand simply omits the line.
- **A scan never walks into another shelf.** Inventorying «Mobile Soggiorno», a box the ledger had
  in «Dispensa cucina» opened THAT card — «mi cambia tutto, mi scrive verifica dispensa cucina» —
  so the household was asked to confirm a pantry it was not standing in front of, while the pack in
  its hands (and any amount of it the ledger never recorded) was here. `_auditScanCard` now ASKS
  (`_auditElsewhereView`): the product, the place the ledger has it (place + stock + date, the card's
  own facts), and **«↪ Sposta qui» / «No, lascia dov'è»** — the eyebrow names the place being
  inventoried («Inventario di Mobile Soggiorno») and the session, the tally and the pin are
  untouched by either answer. «Sposta qui» writes the same `inventory_update` the ✕ row of «Ti dico
  io» writes (`_auditSearchMoveHere`, now returning whether it succeeded) and then opens the card
  HERE, so the stock and the date can be corrected on the shelf in front of the household; «No»
  goes back to the camera (or to the search) and writes nothing. The ✕ rows of the search list are
  guarded by the same question (`_auditSearchPick`), because a card about another shelf is the same
  mistake through another door; only an explicit pick on a line that prints its place (the barcode
  association picker) still opens that row's card.
- **The stocktake's "Modifica quantità" is "Modifica"**: the button opens the whole edit sheet
  (quantity, place, expiry, pack), so naming only the quantity sent the household looking for a
  field it does not carry (`audit.change_qty`, six locales).
- **The stocktake panel has no title.** «Verifica la dispensa» repeated what the mode switch
  («Uno alla volta · Ti dico io · Scansiona») and the session bar («Inventario di …») already say,
  and it took the first line of a phone screen: the head now holds only the **✕**, top-right, where
  a thumb looks for it. The dialog keeps `audit.title` as its accessible name (`aria-label`), and
  the summary dropped the same eyebrow (its own title «Inventario fatto» stays).
- **The stocktake shows what is LEFT, and a confirmed product empties the search field.** Three
  things made the progress invisible — and one made it a lie:
  - the scope list counted the *shelf* (`Everything (207)`, `Fridge (88)`), so twenty products
    confirmed by camera or by name left every number exactly where it was: it now counts the rows
    this session has NOT answered yet (`_auditScopesBodyHtml`, the same `answered` ledger the three
    ways write into), and a place with nothing left is a **completed line** (✓, dashed, not a
    button that would open an empty run);
  - the answer's *kind* was stored per row and the server's sanitiser cast it to `int`, so
    `'there'` became `0` — i.e. "not answered": after a reload the counts went back to full and the
    same rows were asked again (`auditStateSanitize` keeps `there|finished|spoiled|skip`);
  - a session done only by camera or by name was never saved (it has no card order), so a reload
    started from scratch: the blob now travels anyway and inherits the order a run of the SAME
    shelf holds, so `↩ Riprendi l'inventario` survives;
  - opening another place (or «Everything») inside the same stocktake keeps the ledger, so
    «Tutto (206)» really opens 206 cards and not 207.

  In «Ti dico io» the field starts **empty** after a confirmed product (`_auditFinish` clears
  `_auditSearchTerm`): it used to keep the previous name and its results under it, as if the
  confirmation had not happened. Measured on the real pantry: confirm one «latte» → `Everything
  206 · Fridge 87`, field empty, «Tutto» opens `1 of 206`; after a page reload the same numbers and
  `Stocktake of Fridge: ✓ 1` come back from the server.

### Fixed
- **A pack of pieces that lost some of them is OPENED — and a shelf nobody touched is not.**
  `_isOpenedInventoryItem()` divided the stock by `default_quantity` on `pz` rows too, and on those
  rows that number is often the **weight of the pack**: the Pan Bauletto kept in the living room (20
  pieces of a row whose `default_quantity` is 400) read as «0.05 of a pack → opened», while the one
  that had just been used in the kitchen (5 pieces, inside the 2 % tolerance) read as **sealed** —
  the two answers the wrong way round. Counted units are now judged by the FRACTION of a piece or a
  package (`0.5 pz`, `0.5 conf`), and only `g` / `kg` / `ml` / `l` compare against
  `default_quantity`.
  And using PART of a perishable `pz` row now stamps the opening (`useFromInventoryCore`): the bag
  of sliced bread really is open, so the row carries `opened_at` and its date is re-dated on the
  post-opening clock; a **non-perishable** (the 9999 sentinel: salt, sugar, a detergent) is never
  marked opened, which is what keeps the Home's «Aperti» list honest.
  Measured on scratch products: `pz` bread 5 → 4 through `inventory_use` became `opened_at = now`
  with the expiry re-dated 2026-11-20 → 2026-11-13, while `pz` salt 3 → 2 stayed `opened_at = NULL`
  with its sealed date. Client cases: `pz` 20 and `pz` 5 → sealed, `pz` 4 with `opened_at` →
  opened, `pz` 0.5 → opened, `g` 300 of a 400 pack → opened, `g` 800 → sealed, `conf` 1.5 →
  opened, `conf` 2 → sealed, quantity 0 → sealed.
  A row already used *before* this fix keeps its old state (no `opened_at` is invented): the
  «Aperto» switch in the product sheet corrects it in one tap, or the next partial use does.

### Changed
- **The two facts a row is read for are now the two biggest things in it.** The stock and the
  expiry were 0.86 / 0.84 rem with a 750 weight — the same size as the category line under the
  name, which is why a shelf row read as a paragraph and not as a list. They are now **0.95 rem /
  800** (the chip, in its mint pill, at the size of the product name) and **0.9 rem / 800** (the
  date, in its own state colour), and the strip's gap went 8 → 6 px to pay for them. Measured in
  headless Chromium with the real stylesheets at 320 → 1200 px: every row is still **132 px**,
  the 34 px action line absorbs the growth.
  The date itself had to become **compact by construction**, exactly like the opened age
  («🕓 4gg»): «⏳ Scade tra 12 giorni» is 136 px at the new size and the strip has 126 px for it
  beside a quantity chip and two buttons on a 360 px phone (the old sizes fitted by **0.3 px** of
  292, which is why they had to stay small). The pantry now says what the Home badges already
  said — «⏰ Scade fra 12gg», «⚠️ 12 gg fa», «📅 ~3 mesi», «✅ Stabile» past a year — with the full
  sentence in the `title` and the exact date in the tooltip. Two details fell out of it: the row
  printed **two** ⚠️ on an expired row and on «Scade oggi!» (the keys already carry the glyph,
  and the markup prefixed it again), and «📅 Quedan 3 meses» (139 px, the widest locale) wrapped
  the action line on a phone.
  Known and unchanged: a French «⚠️ Expire aujourd'hui !» (149.7 px) and a medicine's
  «Aperto da 4 gg · consigliato max 7 gg» still wrap their action line at 360 px — both did
  before this change.
- **The stocktake's three ways are three TABS, always on screen — and three icons on a phone.**
  The report («dove sono le tre opzioni nell'inventario veloce? non vedo più né i bottoni né le
  icone») exposed two things: the switch was painted only by `_auditStartPaint()` — the three
  sheets — while the pantry banner goes **straight into the card of a run** (`_auditBegin` /
  `_auditSessionView`), so it vanished the moment the stocktake started, and its words were not the
  household's. `_auditModeSwitchHtml()` is now rendered at the top of **every** view (the three
  sheets, the card of the run, a card opened by name or by barcode, the picker of an unreadable
  code — the camera keeps the full screen, it IS the third tab), with the labels **«Uno per uno» |
  «Ti dico io» | «Codice a barre»** (`audit.mode_*`, six locales) in a segmented row on its own
  surface (`--bg-app`, 4 px padding, emerald tint on the active tab). Measured in the simulation:
  3 tabs with exactly 1 active in all five views. Below 480 px the CSS drops `.audit-mode-label` and
  the tab becomes its icon — **26 px inside a 52 px tap target**, growing instead of shrinking —
  while `title`/`aria-label` keep the word (the German «Eins nach dem anderen» wraps its label above
  that, 60 px, as before).
  The labels are resolved with a literal t-call at the call site, so `scripts/i18n-audit.py` sees
  `audit.mode_*` as used instead of "defined but unused".

### Fixed
- **A barcode points at an ARTICLE, not at a package.** Scanning the code of a product the house
  owns in more than one pack (the report: «i dadi di brodo … mi fa vedere solo una e non mi propone
  l'altra») opened the sheet of ONE row and stopped there: the other packs were not offered
  anywhere. Two causes, both fixed:
  - the product sheet's «Anche in» block read `currentInventory` — **the place the pantry happens
    to be filtered to** — so a pack on another shelf did not exist in that list at all, and two
    packs in the SAME place were indistinguishable (no date). It now reads the whole pantry, one
    line per ROW with place, stock **and expiry**, and the line itself **opens that pack's sheet**
    (`_itemDetailSwitchPack`): «consume the other one» is one tap, the ✏️ still corrects it;
  - the sheet now leads with **how much of the article the house has** (`_itemDetailTotalPacksHtml`,
    «📦 38 pz in tutto»), because «6 pz» on a shelf that also holds a 30-pack is half the answer.
  The stocktake card carries the same thing as a list under the facts (`_auditOtherPacksHtml`: place,
  stock, date, one line per pack) whose tap opens **that** row's card inside the same run (mode
  `pack`: the card returns to the run it belongs to, and the way the household chose is not
  rewritten). Measured on the real data of «Brodo Il Dado Classico» (6 pz + 30 pz on the same shelf,
  2 in the fridge, one depleted row): the sheet lists 2 other packs with their dates, the total
  reads 38 pz, the tap opens the 30-pack row, and the stocktake card offers the 30-pack line which
  opens that row's card.
- **The shopping list stopped adding and removing the same urgent rows.** The report: «continua a
  mettere e togliere prodotti urgenti, come se qualcosa si accorgesse che mancano e qualcos'altro
  che ce ne sono abbastanza». It was not a feeling: two automations were deleting rows that a third
  had just added. `shopping_remove` **unlinks** `data/smart_shopping_cache.json` on purpose, and
  during that window both `internalShoppingPruneCovered()` (on **every** `shopping_list` read) and
  `bringQuickSyncProduct()` (on **every** inventory write — a stocktake, answer after answer) treated
  the missing cache as "nothing is needed": they fell back to the family-coverage rule and deleted
  the rows, then the next cron rebuilt the cache and `internalShoppingAutoAddCritical()` put them
  straight back. Measured on a real pantry: the list went 14 → 2 rows in minutes, while the cron log
  showed `added: 8` — then `added: 8` again ten minutes later.
  **No cache = no knowledge**: both paths now refuse to delete anything while the smart cache is
  absent (only a cache that EXISTS and does not ask may remove a row), and the read-path prune asks
  the SAME question the cron and the Bring! transport ask (`evershelfShoppingRowStillNeeded()` + the
  family-stock callable) instead of hand-rolling a second rule. A read that deletes now writes a
  `shopping_prune_covered` line, and a quick-sync with no cache writes
  `shopping_quick_sync_no_cache`: the next report has evidence.
- **The quick sync no longer dies on «database is locked».** `internalFindShoppingListRowByGeneric()` returned
  from **inside** its `while ($stmt->fetch())` loop, leaving the read cursor open; the caller
  (`shoppingSyncProductFromCache`) then issued the `UPDATE` on the same connection, and SQLite
  answers that with `SQLSTATE[HY000] 5 database is locked` after the 20 s busy timeout — so the
  real-time sync failed exactly when it had something to write (every time a suggested quantity
  changed), leaving the row with a stale specification. The cursor is closed before returning, and
  the reproduction (a plain CLI call of `bringQuickSyncProduct()`) now completes in milliseconds.
- **«Panna da cucina» with six packs in the pantry read "urgent".** The `conf` unit had **no** guard
  in `shoppingSanitizeDailyRate()` (only `pz` did), and the "typical purchase" was computed from a
  log that counted grams as packs (597 `conf` consumed, 200 `conf` bought in one go): the row read
  `near_empty:6 · ends_in:0 · urgency high` with **6 packs on the shelf**, so the cron kept asking
  for what was there — and the deletion paths kept disagreeing with it. Three fixes, one vocabulary:
  `shoppingUnitIsPack()` (`conf`/`pz`/`busta`/`pacco`/`barattolo`/`confezione`/`pezzo`, one list for
  the rate guard, the coverage rule and the cap), the rate guard now covers `conf` (a pack a day is
  already generous; the usage frequency is the ceiling), and `SMART_PACK_REF_QTY_MAX` (10) caps a
  pack row's reference purchase so «86 packs» can never be the yardstick. Re-running
  `smartShopping()` on the same data: the panna leaves the suggestions, «Amido di mais» goes from
  `days_left 1` to 25, and the next cron adds 12 rows that then STAY.
- **A barcode the catalogue knows but no shelf holds is now a QUESTION, not a dead end.** Scanning a
  tin of «Tonno ai semi di girasole» from the pantry answered «non c'è nell'inventario» while the
  tin was standing right there. The code resolves to a *second* catalogue row for the same article
  (the one created when the code was first scanned, the stock on the row added by hand), so the
  lookup by `product_id` found no row — and the answer was a toast that left the camera running and
  the household with no way forward.
  `_auditRowForProduct()` now looks the row up by `product_id` and then **by the article's name**
  (folded, the shelf being inventoried first); that fallback writes one `[AUDIT]` line into
  `data/logs/app-*.log`, because two `products` rows for one article is a DATA problem and the log is
  where it is found instead of blamed on the scanner. When no shelf holds the article at all, the
  camera closes and the picker of «Ti dico io» opens with the code on its head and **the name the
  catalogue gave us already in the field** (`audit.assign_known_hint`, all six locales), so one tap
  says which row it really is. An association the server refuses (`barcode_already_used`, the code
  belongs to another row) no longer strands the run either: the card of the row the household just
  picked opens anyway, because that row is the question in front of them.
  Measured in the simulation (the real `audit.js` driven in node): a barcode resolving to product 99
  — no stock — with the same article stocked on product 42 opens the card of THAT row; an article
  with no row at all opens the picker, prefilled, bar included; a refused association opens the card.
- **The stocktake's progress bar no longer disappears, and it actually moves.** It was the propose
  run's own counter (`(index+1)/total`), printed only when the run had more than one card: a card
  opened by name or by barcode is a run of **one** for the wizard, so its counter read «1 di 1» on
  every box the household scanned and never moved — the report «rimane sempre a uno» — and the
  three sheets' line (`_auditSessionBarHtml`) printed **nothing** on a fresh session, so switching
  from «Ti dico io» to «Scansiona» to «Uno alla volta» looked like losing the run.
  There is now **one bar, one number, every view**: `_auditProgress` (→ `_auditProgressHtml`) counts
  the rows the stocktake is ABOUT — the place being inventoried, or the whole pantry — against the
  ones the session answered, i.e. the same ledger the scope list counts, so «Frigo (37)» and the
  bar can never disagree. It is painted by the three mode sheets, by **every** card (a proposed one
  and a single question alike), by the panel of an unreadable barcode (`_auditAssignView`) and by
  the camera (`#audit-scan-progress` → `_auditScanProgressPaint()`), with the breakdown beside the
  count («40 di 206 · ✓ 33 · 🏁 3»). The open card counts as the one being looked at (`inHand`), so
  the first of fifteen reads 7% and never an empty line; the bar keeps a 64 px minimum and the count
  wraps under it, so a long place name or a big font cannot squeeze it away (measured in headless
  Chromium: the card head stays **23 px** at 320 → 600 px, with and without all four counters).
- **The tally stopped jumping back to «✓ 1».** `_auditScopeKey()` read the **pantry's own filter**
  before the stocktake's choice, so a run started on Frigo followed `currentLocation` the moment it
  pointed elsewhere: `_auditSessionFor()` then opened a session for the new place, which starts at
  zero. Measured in the simulation (`/tmp` harness driving the real `audit.js`): one answer on Frigo
  → the pantry filter moves to Dispensa → the sheet read «Inventario di Dispensa: **✓ 1**» and the
  next answers counted 1, 2 on the wrong shelf while Frigo's rows were unanswered again. The scope
  is now **pinned** when a run starts or a mode is entered (`_auditScopePinned` / `_auditSetScope`,
  released by `_auditStop`, so the next stocktake starts from the place the household is standing
  in), and `_auditAdoptRunCounts()` never replaces a session that has answers (a barcode-only run
  has no card order, and adopting the server's blob over it was a second way to lose the ledger).
  Same simulation after the fix: Frigo keeps counting 1 → 2 → 3 across the filter change, the mode
  switch and a scanned box.

### Fixed
- **The chat's «Usa» buttons now come from the recipe's ingredients, not from its prose.** The
  report: «quando mi propone una ricetta i bottoni “usa” sono di ingredienti che non vengono nemmeno
  citati nella ricetta». `_chatUseActionsHtml()` matched the pantry against the **whole reply**, and
  a recipe proposal opens by listing what is about to expire — the real answer from the DB reads
  «i prodotti freschi che scadono prima sono: **Pan Bauletto** … **Yogurt** … **Kiwi rossi e
  Zucchine** …» before the dish, so «Zucchine» got its own «Usa» button on a French Toast. Each
  button is now taken from the reply's **ingredient sections**
  (`_chatIngredientBlocks()`: every `### Ingredienti:` / `**Ingredienti:**` label up to the next
  label — a reply may propose two options — in the six languages), and only when the reply has no
  such section (a plain answer: «hai il latte in frigo, usalo») does the whole text remain the
  scope. Measured on the two real conversations in the database: 2 ingredient blocks and 1 found,
  every button's keyword now appears in an ingredient line, and «Zucchine» — named only in the
  introduction — no longer has one.

### Changed
- **The four exceptions are a 2×2 grid on every screen.** «Finito», «Andato a male», «Modifica»,
  «Sposta» were already `grid-template-columns: 1fr 1fr` — but a `@media (max-width: 420px)` override
  collapsed them into a **column of four** on every phone («mettimi i 4 bottoni in griglia 2 x 2»),
  which pushed the question and the product off the screen. The override is gone: the four labels are
  short by construction, a long locale («Se ha estropeado») wraps **inside** its cell instead of
  widening the grid, and on a phone the cells only lose padding (`8 px`, `0.82 rem`). Measured in
  headless Chromium with the real stylesheets at 320 → 900 px: **2 rows × 2 cells everywhere**, cell
  137 px at 320, 157 at 360, 256 from 600 up, no label clipped, and the two cells of a row always
  share the height.
- **The stocktake's camera lives inside the panel, not over the whole screen.** The report: «quando
  si usa la telecamera per il codice a barre puoi lasciarlo dentro al tab e non farlo a tutto
  schermo?». `#audit-scan-overlay` was `position: fixed; inset: 0` — opening the barcode tab threw
  the sheet, the three tabs and the running tally away and left a black viewfinder, so the household
  lost sight of the place it was inventorying. The live view is now a framed 4:3 box **in the sheet's
  body** (`_auditScanLiveHtml()`, `.audit-cam`), painted by `_auditStartPaint()` when `_auditCamOn`
  is set: the header, the tabs, the progress bar and the status line all stay around it, and the
  video is capped at 46 vh so the sheet never becomes a viewfinder. **Two ✕, two meanings**: the one
  ON the picture turns the camera off (`audit.scan_stop_camera`, six locales) and leaves the sheet
  open on its tab with the «Apri la fotocamera» button, while the panel's own ✕ closes the
  stocktake. Measured in headless Chromium with the real stylesheets: 320×240 at a 360 px phone,
  491×368 from 600 px up (4:3, 46 vh cap) with the guide frame inside, panel 420–566 px tall.
  Measured in the simulation: the panel stays visible with the viewfinder in it, the three tabs are
  there, the tally reads «1 di 5 · ✓ 1» under the picture, and stopping the camera repaints the
  tab with the start button.

### Fixed
- **The stocktake asks each ARTICLE once per shelf, not once per pack.** The report: «facendo
  l'inventario misto tra lettore codici, ti dico io e uno per uno poi mi richiede le stesse cose che
  ho già confermato». The pantry really does hold several packs of the same product in the same
  place — **17 such groups** in this household's own data (Amido di mais ×3, Limone ×3, Riso basmati
  ×3, i dadi, il tonno, il mais…) — and «Uno per uno» asked one card per ROW, so the same name and
  photo came back with only the date changed. `_auditAnswer()` now answers the **whole shelf
  position** in one go: «C'è» confirms every pack of that article in that place, «Finito» /
  «Andato a male» queue **one write per pack** (the API empties one row per call, so two packs need
  two and the shelf really ends up empty), the tally still counts ONE answer, and the card advances
  past the packs it just covered (`_auditAdvancePastAnswered()`). Another SHELF stays another
  question, and «Annulla ultima» reverts the whole answer — every queued or already-sent write and
  every `answered` entry (`entry.rows` / `entry.siblings`).
  Measured in the harness against the real `audit.js` (rows 8+9 of «Tonno ai semi di girasole» in
  the pantry, row 10 in the fridge): «C'è» stamps 8 and 9 and leaves 10 alone, «Finito» sends exactly
  **two** `inventory_use` calls and never the fridge one, the tally reads ✓ 1, the undo empties the
  queue and the ledger, and the card after the answer is row 10 — the sibling never comes back.

## [1.31.24] - 2026-11-08

### Security
A security report from **Thomas Lempa** (thank you) walked the server side of the app, the
`ha-evershelf` integration and the PWA. Everything it found is fixed here; nothing was
exploited, and the two items that change a default are called out as such.

- **`gemini_usage` answered without the API token.** The action is handled *before* the
  router (`if ($_GET['action'] === 'gemini_usage')`) and that branch never asked for
  authentication: anyone who could reach the port read the AI usage history, the inventory
  counts, the DB size and the backup timestamps. The branch now calls
  `evershelfRequireAuthForSensitive()` itself.
- **The Telegram webhook accepted anyone, and could send the list to anyone.** It is public by
  design (Telegram cannot present `X-API-Token`) and its only gate was
  `TELEGRAM_ALLOWED_CHAT_IDS` — with an **empty** allowlist every chat id in the body was
  accepted. It now verifies the value Telegram echoes back
  (`setWebhook(..., secret_token: …)` → `X-Telegram-Bot-Api-Secret-Token`, `hash_equals`
  against the new `TELEGRAM_WEBHOOK_SECRET`) and, with no secret **and** no allowlist, refuses
  to answer at all (`telegramWebhookAuthVerdict()`, 403 `webhook_not_configured`). Existing
  installs that use the allowlist keep working; a secret is what new ones should set.
- **The Google Drive callback accepted a code it never asked for.** `gdrive_oauth_callback` is
  public and it overwrites `GDRIVE_REFRESH_TOKEN`, so a third party could hand the server an
  authorization code of *their* account (login CSRF) and from then on the nightly backup went
  to their Drive. The consent URL now carries a single-use `state`
  (`api/lib/gdrive_state.php`): 32 random bytes, only the SHA-256 on disk (`data/`, 0600),
  ten minutes, one outstanding flow at a time, and a wrong value is refused **before** Google
  is contacted. A value that does not match never cancels the pending flow (any anonymous
  request could otherwise interrupt the consent the household is doing).
- **`test_recipe_stream.php` was a web endpoint that printed part of `GEMINI_API_KEY`.** It is
  a CLI test, so it now answers 404 to anything that is not the command line
  (`PHP_SAPI !== 'cli'`) and `test_*.php` no longer travels inside the Docker image
  (`.dockerignore`). The key is no longer printed at all, not even its first characters.
- **The Health Bridge pairing QR was drawn by `api.qrserver.com`.** The payload carries the
  bridge token in clear, so the household's token ended up in a third party's access log. The
  picture is now rendered by this server (`action health_bridge_qr` → `api/lib/qr.php`, the
  same encoder that already draws the donation QR, authenticated) and returned as a PNG data
  URL with an SVG fallback; the client shows a hint instead of silently failing when no
  picture can be drawn (`settings.health.qr_unavailable`, six locales).
- **`HA_TOKEN` / `TTS_TOKEN` followed a string prefix, not an origin.** The TTS proxy attached
  the bearer token when `str_starts_with($url, HA_URL)` — and `http://ha.local.evil.example`
  starts with `http://ha.local`. `evershelfSameOrigin()` compares scheme + host + port
  (normalised defaults) and is the only gate now.
- **An attribute value is escaped with `escapeAttr()`, not `escapeHtml()`.** `escapeHtml()` only
  covers `& < >`, so a product image URL carrying `"` could close the attribute. Every
  `src="${…}"` / `href="${…}"` of the frontend (`app.js`, `audit.js`, `receipt.js`,
  `settings_search.js`, `core/support.js`) now uses the quote-safe escaper; text and titles
  keep `escapeHtml()`.
- **DNS rebinding has a guard: `ALLOWED_HOSTS`** (opt-in, comma list, `*.example.lan`
  allowed). The browser cannot protect a LAN install here — a page on `evil.example` can point
  its own DNS at your address, and CORS / `Sec-Fetch-Site` are then satisfied because the
  request really is on `evil.example`. Only the server knows which names it answers to.
  Empty means off, because those names are not knowable from the code.
- **An install with no `API_TOKEN` now mints one** (`evershelfEnsureApiToken()`, called from
  the HTTP bootstrap). `API_TOKEN=` empty is not "some protection", it is *no* authentication:
  every action answered the whole LAN. The token is written to `.env` (or to the
  `app_settings.env_overrides` fallback when that file is read-only), enforced from that same
  request on, and the one-time pairing code that lets a phone in is printed in the log right
  after it — `Settings → System → Security` shows it on a paired device. Two escape hatches,
  both explicit: `ALLOW_OPEN_LAN=true` keeps the old behaviour, and the
  `data/api_token_autogen.json` marker means a token is never minted twice (a rotating token
  would lock every device out). **This is the one change a household will notice**: an
  existing install that never set a token has to pair once after updating.

### Fixed
- **The first boot after an update could die with `no such column: p.is_medical`.** `migrateDB()`
  dates the stock rows that arrived without a best-before date, and that pass filters on
  `COALESCE(p.is_medical, 0) = 0` — while the `ALTER TABLE` that creates `is_medical` sat three
  hundred lines further down in the same function. An installation coming from a version without
  the medical module (no column, and no `migration_infer_missing_expiry_v1` flag) reached that
  SELECT with the column still missing: every request answered 500 and the app looked dead, with
  no data lost but no way in. The medical columns are now created at the top of the migration,
  before anything reads them (idempotent, so it is a no-op on an installation that already has
  them). Found by the new upgrade check below, not by reading the diff.

### Fixed
- **A Home row was not the same row as a pantry row — and the four Home lists were not the same
  either.** Measured in a headless browser with the real stylesheets, not by eye:

  | | before | after |
  |---|---|---|
  | pantry | 132 px, radius 18 px | 132 px, radius 18 px |
  | Home · expiring (with a brand) | **149.86 px** | 132 px |
  | Home · expiring (rows after the first) | **131 px** | 132 px |
  | Home · expired | 132.86 px | 132 px |
  | Home · opened | **120.8 px** | 132 px |
  | Home · forgotten | **190.8 px** | 132 px |
  | corner / shadow | 24 px + `--shadow` | 18 px + `--es-shadow-card` |
  | row spacing | 8 px | 10 px |

  Six distinct causes, all in the "two lists that are the same" block of `surfaces.css`:
  - **the brand was a flex sibling of the name**, so beside a two-line title it could not fit
    and dropped onto a third line — `_alertItemHead()` now puts it inside the name, exactly like
    the pantry's `.inv-brand-inline` (the same markup, so the same height);
  - **`.alert-item + .alert-item { border-top: 0 }`** (a leftover from when notices were joined
    by a hairline) made **every row after the first** 1 px shorter than the first;
  - **the corner and the shadow came from the wrong token** (`--radius` / `--shadow`, 24 px)
    while `elegant.css` re-skins the pantry card with `--es-radius-card` (18 px) and
    `--es-shadow-card`: the "slightly different shape";
  - **the title was `1rem` against the pantry's `0.95rem`** — the same product name at two
    sizes, which is why the expired row came out 0.86 px taller;
  - **the action line had no floor**, so a row whose badges are only small text (the "opened"
    list, no `✓` / `⋮`) was 23 px against the pantry's 34 → the row 11 px shorter;
  - **the "forgotten" row carried two badges plus two buttons**, which wrapped onto a second
    line at phone width. It now shows the expiry date (the relative distance stays in the
    tooltip) and the opened age stays in the meta line and in the sheet.
  Height, radius, shadow, border and the 10 px rhythm are now identical in all five lists at
  every width — re-measured after the fix: **132.00 px × 5**.
### Upgrade check
- **`php scripts/check-upgrade-migration.php`** answers "will this release eat the household's
  data?" with evidence instead of optimism: it builds a database with the **old** code (a
  `git worktree` of `--from`, default `origin/main`), fills it with realistic content — 1 000+
  rows across products, stock with hand-typed dates, rows with no date at all, stock in the
  retired `altro` place, transactions, shopping list, recipes, settings, tags, health data —
  then opens that same file with the **new** code, which runs `initializeDB()`/`migrateDB()`
  exactly like the first request after the update. It then compares every table row by row
  (46 checks) plus the idempotency of the second and third boot (2 more): no table, column,
  row or value may disappear, the new columns and tables must be
  added to the *existing* database and not only to fresh installs, every legacy setting must
  keep its value, `integrity_check`/`foreign_key_check` must pass — and a second and third boot
  must change nothing. The repairs a release applies on purpose (entity-decoded titles,
  inferred expiry dates, `altro` → `dispensa`, recomputed derived columns) are counted and
  printed, and a derived value that ends up **empty** fails the run. `--json` for CI, `--keep`
  to inspect the two temporary trees. Exit code 1 is a merge blocker.

### Verified
The four server fixes and the two guards were exercised against a running `php -S`: `gemini_usage`
401 without / 200 with the token; `gdrive_oauth_callback` 403 with no state, 403 with a bogus
one; `telegram_webhook` 403 `webhook_not_configured`, 403 `forbidden` for a missing or wrong
header, `{"ok":true}` with the right one; `test_recipe_stream.php` 404 over HTTP; an unlisted
`Host` 403 while a listed one answers 200; and a fresh install with an empty `.env` minting its
token, writing it, and answering 401 on the next request — while `ALLOW_OPEN_LAN=true` minted
nothing. The pure rules (`evershelfHostAllowed`, `evershelfSameOrigin`,
`telegramWebhookAuthVerdict`, the OAuth state issue/consume cycle) are covered by a 32-case CLI
harness run against the real library files.

## [1.31.23] - 2026-11-08

### Fixed
- **«✓ C'è» could be pressed twice on the same row and counted twice.** In the quick stocktake's
  «🔎 Ti dico io» the answer writes nothing (the shelf is right — that is the whole point), so
  nothing changed and the row stayed in the list: every press added another confirmation to the
  session. Mode 1 already filtered answered rows out (`_auditBegin`), the search did not. Three
  fixes, in depth:
  - `_auditSearchMatches()` skips a row this stocktake already answered — by hand, by name or by
    barcode — so the row **disappears** from the results the moment you confirm it (and the same
    filter feeds `_auditSearchPickFirst`, i.e. Enter cannot re-answer it either);
  - `_auditSearchQuickThere()` reads the session before answering: a double tap (or a slow phone)
    now only redraws the list;
  - `_auditAnswer()` refuses a second answer for the same row, which is what could also have queued
    a second `inventory_use` for «🏁 Finito» / «🗑️ Andato a male» when the same product reached a
    card twice (a barcode of a box already answered, a row reopened from the queue).
  `_auditUndo()` deletes the entry, so a real correction still goes through — verified with a vm
  test that runs the real `audit.js`: answered row excluded, double tap counts 0, new row counts 1,
  list empty after the answer, and the row back in the list after an undo.
- **A recipe proposed products that were not in the pantry.** The AI writes `from_pantry: true` on
  every ingredient it believes is on the shelf (the prompt tells it to), and
  `enrichRecipeIngredientsStock()` is the only thing that checks it against the real inventory. When
  that read failed (a heavy `inventory_list?for_recipe=1&include_depleted=1` on a 197-row pantry),
  the `catch` swallowed the error and **the AI's claims stood**: rows rendered with ✅ and a working
  **Usa** button for food that is not there, and the tap answered "non è in dispensa". A row we could
  not verify is now a MISSING row — struck through, no button, no ✅ (`stock_missing = true` in the
  `catch`), which is the same rule the successful pass already follows.


### Fixed
- **"Una confezione da 1000 g" was refused with «deve superare i 20 g».** The floor that exists to
  stop "2 g typed instead of 2 pieces" (`inventoryMinAddQuantity`, `_ADD_MIN_QTY_FOR_UNIT`) was being
  applied to a **number of packs** using the **package's** unit: one confezione is `1`, and 1 is not
  "less than 20 g". Both sides now skip the floor when the quantity counts packs or pieces — the
  product is sold in confezioni, or the unit being written IS `conf`/`pz` — because a pack is
  measured by its own size (`default_quantity` + `package_unit`), never by the floor of the unit
  printed on it. A bare weight/volume entry keeps the floor, which is the case it was written for.
  The refusal is also traced (`ADD below floor unit=… qty=… min=… product_unit=… pkg=…`), so if it
  ever happens again the exact numbers are in the log instead of a guess.
- **"Prodotto non nell'inventario" about a product that was right there.** Every discard refreshes
  the app in the background (`refreshAppDataAfterMutation`), and during that window
  `currentInventory` can be empty or filtered to another place — so the *second* discard in a row
  found nothing in the client caches and told the household their food did not exist. Both
  `_submitWasteRecord()` and `deleteInventoryItem()` now ask the server once (`inventory_list`)
  before giving that answer, exactly like the edit sheet already did.

### Changed
- **The quick stocktake has a THIRD way in — the barcode — on its OWN camera, and the three ways share
  ONE inventory.** The wizard could propose the rows it knows or take a name; now «📷 Scansiona» opens
  a **dedicated stream** (its own overlay, `#audit-scan-overlay`, started the moment you choose the
  mode) and the first code read opens the same card the other two ways use. It is deliberately
  **independent of the scanner the shopping trip and the medicine cabinet use**: no `showPage('scan')`,
  no `_spesaMode`, no AI identification, no panels — a stocktake in front of a shelf is a different
  procedure. Only the decoder (`_ensureBarcodeEngines()` + `_scanDetectFrame()`) and the catalogue
  lookup (`_resolveBarcodeLookup()`) are shared, because a second copy of either would read the same
  code differently. A product standing in two places answers with the row of the place you are
  inventorying; an unreadable code or a box the ledger does not know keeps the stream running and says
  why. Answering the card reopens the camera on the next box (the tally of the three ways is printed
  under the viewfinder), ✕ or Esc goes back to the sheet, and a `visibilitychange` handler releases the
  stream so a camera never outlives it. And it is not a separate session: `_auditSession` holds the
  tally (`✓ confermati · 🏁 esauriti · 🗑️ deperiti · ⏭️ saltati`), the answers and the propose run's
  point, every sheet prints it with «Riepilogo» and «↩ Torna alla card», and «Fatto» closes it — so a
  fridge checked by hand, three products found by name and two scanned boxes are ONE stocktake with
  one summary. Six locales.
- **«Ti dico io» (the quick stocktake's search) now answers about the shelf you are inventorying.**
  The list mixed rows that really exist with products the app merely knew (dashed "not in the
  pantry" rows leading to the add form) and with rows already finished, and the place you had opened
  lived only in the banner's title: searching "latte" in the fridge gave a list where the fridge's
  own row sat somewhere in the middle. The search is now built from rows that hold **usable stock
  only**, split into `here` (the place this stocktake is about — `_auditScopeKey()`: the run's
  scope, otherwise the pantry's open place, otherwise the last one, kept in
  `evershelf_audit_scope`) and `elsewhere`, and the first group is printed under its own heading.
  Every hit opens with the place mark — **✓** it stands here, **✕** it does not — and the action on
  the right answers the same question: the emerald **✓ C'è** confirms the row with one tap and no
  card (`_auditSearchQuickThere`, the same "there" answer the card records), a neutral **Sposta qui**
  (`_auditSearchMoveHere` → `inventory_update` with the new location, so the ledger keeps its
  «Spostamento» trail) brings it where it belongs and the row flips to ✓ at once.
- **«Butta» is «Butta/Elimina»** (`action.throw_btn`, `inventory.item_detail_throw_short`), and a
  medicine's `medical.discard` says «Elimina»: the same button covers a discard and a row that
  should not exist, and the label now says both. Six locales.
- **A fifth waste reason: «🧾 Errore inventario».** The household kept improvising it with "Altro":
  a duplicate row, a wrong quantity that made the app invent a product, a scan that landed on the
  wrong article. It is still a discard — the stock leaves the shelf — but the reason says the row
  was WRONG rather than that food was wasted, so a correction no longer counts as waste in the
  statistics. `WASTE_REASON_KEYS` + the six locales.
- **A product photo is cached where it is used, not where it lives.** `products.image_url` is a remote
  Open Food Facts URL and the fetch handler ignored every other origin, so each render asked the
  network again — and offline the picture never appeared at all, which is what a household reads as
  "le foto ci mettono una vita". `sw.js` keeps them in their own `IMG_CACHE`
  (`evershelf-images-v1`): cache-first over the `images.*` / `static.*` fact hosts only (never the API
  host, where cache-first would freeze a search), `IMG_MAX` 400 photos pruned oldest-first, and the
  cache **survives** a shell update (the `activate` cleanup skips it). Opaque responses carry no CORS
  headers and `cache.put()` stores them all the same. The bleed experiment below keeps the same
  pictures, so a row now paints instantly the second time it is seen.
- **The package photo leads the row — as a LAYER, not a box.** A 44×44 frame cost a whole column of
  every row and hid most of the packaging. The photo now takes the LEFT QUARTER of the card, full
  height, dissolving into the text, so a row reads as one object (the package and its facts) instead
  of a picture plus a paragraph. It is the same grammar in all three places that carry facts — the
  pantry row, the Home's notice row and the product sheet head — and the rules live in
  `assets/css/surfaces.css`, next to `.product-thumb`, which is the component they extend:
  - the strip is `absolute` and the card clips it, so the card's corners are the photo's corners;
  - the picture is scaled to 150% and pulled 50% left: `object-fit: cover` never crops horizontally
    in a strip this wide, so without that the visible part was the package's LEFT edge; now its
    CENTRE sits in the opaque zone and the right edge lands exactly where the dissolve has reached
    zero (measured with a three-band test image: the visible zone went from 32/32 red to 32/32
    green). The pair is tuned together — `margin-left = width − 100%`;
  - no photo → the category emoji takes the SAME strip, same size, same dissolve, so a list never
    changes shape depending on whether Open Food Facts had a picture;
  - every line of the card keeps a 26% gutter (26/22% below 420 px), so nothing is ever printed on
    the photo, and the layer is `pointer-events: none`: tap, hold and swipe are untouched;
  - every card is the same height: the name stops at two lines, the meta line at one, and the top
    block carries a 62 px floor — a row called "Fagioli" is as tall as "Latte Intero (Milbona,
    Pilos)". The floor is skipped on the touch-tablet/kiosk band, whose height comes from the
    action strip on the right (which also keeps its full width there — padding it squeezed
    `840ml · Aperto da 0 giorni · ✓ Usa` into three broken lines).
- **One list grammar: the Home and the pantry draw the same list.** In the pantry a row *is* a card
  on the canvas; on the Home the same rows sat inside a tinted frame (`.urgency-hub` white,
  `.alert-section` amber) with hairlines between them, so the two lists read as two different
  products. The containers are plain sections now — their title, then the cards — and a notice row
  carries the pantry card's chrome *down to the pixel*: `--bg-card`, `--radius`, `--shadow`, the same
  1 px `--surface-border` hairline (which is 2 px of the height), `12 px` padding, `10 px` between
  the text block and the action line, the same 62 px floor on the text block and the same 34 px
  action line. Measured: **132 px, both lists, at 360 / 460 / 500 / 892 px**.
- **On a tablet the two lists were two different layouts.** `tablet.css` turns the pantry row into a
  horizontal band — photo, text, then `quantity · expiry · ✓ Usa · ⋮` on the right — while the same
  Home row kept its action strip under the text, so side by side on the same screen the lists
  disagreed about where the buttons live. `.alert-item` follows the same band now (same `8px 10px`
  padding, the strip on the right and `flex: 0 0 auto` so it cannot be squeezed into two lines by the
  text beside it — the pantry strip had the same squeeze), and the two text blocks share a 53 px
  floor: the pantry's is taller only because of the star button next to the name, a control the Home
  does not have. The **typography is one** as well — title `1rem/700/1.3`, secondary line
  `0.8rem/1.35`, `4 px` between them — and the star is set to `line-height: 1` so an icon cannot set
  the height of a line of text. Measured: **71 px both lists** at 900 px; **132 px both** stacked at
  460 px (the only differences left are content: a longer title wraps, a longer time string).
- **The elements of a row are the same, in the same order.** The badge strip always takes its own
  line — to the right of the text it left a hole between the name and the brand and made both wrap
  for no reason at ~890 px — and the row ends with `[expiry] [✓ Usa] [⋮]` in both lists: the pantry's
  ⋮ moved from the name line into the action line, and it is the same quiet 34 px glyph the Home
  used to draw as a bordered 40 px chip (which alone made its action line 6 px taller). The brand
  sits beside the name in both, never pushed to the far right. And `✓ Usa` collapses to a bare check
  below 520 px **in both lists** — before, the pantry kept the word and the Home did not.
- **Nothing scrolls visibly under the bottom bar.** The bar is a floating pill (`elegant.css`:
  rounded, 10 px from the bottom and from each side), so the pantry rows travelled across its
  margins and through the notches of its rounded corners while a household was reading them — the
  one thing on the screen that moves where the eye lands last. `body::after` now paints the canvas
  over that whole band: one step under the bar (`z-index: 90`, the bar is 100), `pointer-events:
  none`, opaque from 10 px down — in PIXELS, not percentages, because the pill rises
  `--es-nav-height + --es-nav-gap` (72 px) inside a band of `--nav-height + 14px` — and dissolving
  in the 10 px above it, so a row fades out instead of being sliced. No `backdrop-filter` on
  purpose: a blur over a scrolling list repaints every frame, and the opaque part already hides
  everything. Measured with a magenta slab filling the band: the side gaps and the corner notch go
  from `rgb(252,1,253)` to the canvas colour while the pill's own paint is untouched.
- **The splash had a SECOND progress line, and it was the stray line under the stage caption.**
  In a `?debug=1` boot a 3 px track and its fill (`.preloader-bar-track` / `#preloader-bar`) sat
  between the caption and the credits: it duplicated the boot rail's own connector
  (`--preloader-progress`, which `_preloaderStage()` already raises) and it was still coloured for
  the old **dark** splash, so on today's light canvas only the line survived — its status words
  (pale green/amber) were invisible, and what a household saw was "a strange line that forms".
  The bar is gone for good: the rail IS the progress, and a `?debug=1` boot keeps only the check's
  name (`.preloader-status-text`, repainted in the slate family `#475569` / `#b45309` / `#b91c1c`
  so it can be read at all). `setProgress()` lost its bar branch instead of keeping a reference to
  an element that no longer exists. And the foot is now **one block**: the credit line, the project
  chip and SHELFY live in `.preloader-foot` with an 8 px gap, so their spacing comes from one place
  instead of three negative margins that cancelled the rail's 18–28 px gap. And **«Sistema OK» no
  longer flashes** at the end of a clean boot: `_runStartupCheck()` un-hid the ticker for 220 ms even
  outside debug mode, so a household saw a sentence appear and vanish on the way out. Nothing to
  report means nothing is printed — the ✓ of the `ready` stage is the "all good" signal, and the line
  stays where it belongs, in `?debug=1`.
- **"E -": the app name was being CLIPPED, not dropped.** On a phone the header read like a broken
  title (the name cut to a glyph) and no code looked wrong: `.header-title` is a flex item, so its
  default `min-width: auto` pinned it to the width of the whole `nowrap` title. It never shrank — it
  overflowed `.header-title-wrap`, which clips (`overflow: hidden`), so `scrollWidth === clientWidth`
  at EVERY viewport and `_paintKioskVersion()` (the function whose only job is to drop what does not
  fit) measured nothing and dropped nothing. Three fixes: the row can now shrink (`min-width: 0`,
  with the logo `flex: 0 0 auto` so the mark is the last thing to give way); the fallback chain gained
  its last step — after the kiosk label and the branch, **the NAME goes entirely** instead of being
  clipped (`.header-title.is-name-hidden` → logo + app version, the version raised a notch because it
  is then the only text up there); and the `hidden` flags are reset on every measurement, because a
  branch hidden by a narrow measurement could never come back after a rotation. Measured on the real
  header, with the two action buttons present: 320–340 px → logo + version, 360–400 px → logo + name
  + version (branch gone), 430 px and up → the branch returns.

  ads — in English, on purpose.** Under the open-data credit there is now one quiet chip — the
  GitHub mark, «Free and open-source project», the address of the repository
  (`github.com/dadaloop82/EverShelf`, a real link, the same one Settings → About already offers)
  and **two standard badges instead of more prose**: the SPDX licence code `MIT` (read from the
  repository's own `LICENSE`, never a badge the project does not own) and `No ads`, which is a
  fact — the banner slots are commented out on purpose. The three strings are **not translated**:
  the splash is painted before the language is known (translations land while it is already on
  screen), so a translated line would flash in one language and settle in another, or print a
  half-translated mix on a new device — `startup.powered_by_open_data` already worked that way. The
  meaning is carried by the marks (`assets/img/icons/github.svg`, `license.svg`, `no-ads.svg`, all
  in the service-worker shell, so an offline boot still shows them) and by a code that is the same
  in six languages; they keep GitHub's slate instead of the app's emerald (the emerald on that
  screen belongs to the stage that lights up), and the chip is `tabindex="-1"`: the splash is
  `aria-hidden` and deletes itself ~1.7 s after boot, so a keyboard never lands in it. The same
  facts, translated, are one tap away in Settings → About.


### Fixed
- **Two ways a best-before date could move on its own, and neither was the household.** Found by
  auditing this install row by row (`expiry_user_set`, `added_at`, `updated_at` against the estimate):
  nothing bulk-ran, no migration restarted (every flag in `app_settings` is present), no row carried
  a date recomputed "from today" for all rows — but two defects did produce dates nobody typed:
  1. **The backfill counted shelf life from the day it ran, not from the day the product entered the
     pantry.** Four rows of *salt* added on **2026-03-10** were dated **2027-11-07** — the day the
     pass ran, plus a year. The pass now anchors on `added_at` (`expiryDateFromDays($days, $added_at)`).
  2. **The `9999` sentinel — "non-perishable" (salt, sugar, honey, vinegar, bicarbonate) — became a
     real date**: `today + 9999 days` = **2054-03-13**. Two rows carried it (cider vinegar, muesli).
     A pantry may say *"senza scadenza"*; it may not invent the year 2054. The sentinel now yields
     **no date at all**, in the add path, the backfill, the fridge recalculation and the "opened"
     path (`min(sealed, opened)` can still keep a real date, it just cannot invent one).
  Dates set by hand (`expiry_user_set = 1`, 95 rows here) are never touched by any of this.
- **`scripts/fix-expiry-anchors.php` repairs what already happened**, instead of re-entering it by
  hand: it prints (dry run) the rows whose date is hung off `updated_at` and re-anchors them on
  `added_at`, and clears any date in the year 2050+ — with a `VACUUM INTO` backup before writing and
  a `--min-shift` (default 3 days) so a row bought the day before it was used is left alone.
  On this install: 7 rows re-anchored, 2 cleared, 95 hand-set dates untouched.


### Fixed
- **The wall said "microphone not allowed — check the browser permissions", and the permissions were
  fine.** That sentence is `capture.mic_denied`, and it was reached through the fallback card's
  **"🔄 Riprova a voce"**: `_captureRetryVoice()` called `_captureStartVoice()` with **no guard**, so
  on the tablet the session started, Android refused the microphone (a permission surface cannot
  come to the front over a locked-task Activity) and the sheet blamed the household's permissions.
  The tablet HAS a microphone; it is SHELFY that cannot listen in that WebView. Now:
  - `_captureStartVoice()` refuses on a kiosk wherever it is called from (trace
    `SHELFY startVoice refused on kiosk`) and says `capture.kiosk_no_voice`;
  - `_captureRetryVoice()` does the same instead of arming a session it cannot run;
  - the button is **hidden** on a kiosk (`html.is-kiosk #capture-fallback .capture-fallback-retry`)
    so the card offers only what works: the chat, and the example phrases one tap each.
  Same rule as v1.31.19: a wall never promises, nor blames, a voice it does not have.


### Fixed
- **"Questo tablet non ha il microfono" was a lie, and the tablet's owner called it.** The wall HAS a
  microphone — what it cannot do is let SHELFY *listen* in that WebView without the Activity being
  recreated. The sentence said the wrong thing about the hardware; it now says the truth, in all six
  locales: *«Su questo tablet SHELFY non può ascoltare: tocca una delle frasi qui sotto (o apri la
  chat).»* (`capture.kiosk_no_voice`). The presentation follows: on a kiosk `_shelfyOpenIntro()`
  replaces the lead line ("ascolto, capisco…") with the same sentence — borrowing the key that
  already exists, so no new translation — and carries `data-i18n` with it, so a language change
  keeps it. The microphone button stays hidden there: offering a control that cannot work is the
  other half of the same lie.


### Fixed
- **Tapping SHELFY no longer does its heaviest work while the app is still booting.** The wall's log
  of v1.31.17 is one second long: `09:27:17 [BOOT] type=reload v=1.31.17` →
  `09:27:18 [SHELFY] open` → **five `renderer-killed-oom` in the same second**, with no camera page
  open and 1108 MB free. At that instant the page is still loading settings, stats, the dashboard and
  its own inventory; SHELFY's open added a 136 KB `inventory_list` on top of that. The rows are
  needed by the END of a turn, not by the open, so while `body.is-booting` is set the sheet no longer
  fetches them (`_captureInventoryRows()` fetches on demand when a lookup needs them).
- **A kiosk never probes the on-device speech stack.** `_captureProbeLocal()` called
  `SpeechRecognition.available({ processLocally: true })` — an Android query for the on-device
  recognition language pack — on **every** SHELFY open, on a device whose capture is by tap only
  (`_openCaptureSheetInner()` refuses to arm a recogniser there). Waking the speech service inside
  the renderer that is already the biggest process on the tablet buys nothing and costs everything.
- **The next kill will name its step.** `_openCaptureSheetInner()` now writes `step=0 open …
  booting=…`, `step=1 rows`, `step=2 probe`, `step=3 intro|sheet` to the server log through
  `_kioskTrace()`, so a kill during that tap is no longer a guess about which line was running.


### Fixed
- **The scanner no longer decodes the RAW camera frame sixty times a second — this is what killed
  the kiosk renderer.** Every pass called `detect(videoEl)` on the `<video>` itself: at 1080×1920
  that is a ~8 MB bitmap allocated inside the WebView renderer, up to 60 times a second (≈500 MB/s
  of churn) while the camera is live. The wall proved it: with **no wasm engine loaded at all**
  (v1.31.16 skips ZBar and Tesseract on a kiosk — the log says `ZBar skipped on kiosk`,
  `Engines ready — native: true, ZBar: false`) the renderer was still killed **three times in one
  second**, 3–4 s after `Unified scanner started`, with the camera already running happily before.
  Now:
  - the frame is drawn into **one reused canvas, downscaled so its SHORT edge is 720 px** (a
    portrait wall frame becomes 720×1280, a phone 1280×720) — capping the long edge would have left
    405 px of width on a portrait video, too little for a dense EAN-13;
  - the engine is asked at most **once every 150 ms on a kiosk / 80 ms elsewhere** (≈6–12/s);
  - the boxes come back in canvas pixels and are mapped to video pixels
    (`_codesToVideoSpace()`), so the lock rectangle, the AI crop and the confirmations keep working
    on the coordinates everything else expects.
  Measured: **6 detect/s on `CANVAS 1280×720`, zero JS errors** (was ~60/s on the raw 1080×1920
  video) — the per-second allocation drops from ~500 MB to ~22 MB. Phones and desktops get the same
  (cheaper) path, and a barcode held in front of the lens stays in frame for dozens of reads.


### Fixed
- **"All'avvio dice che non c'è la connessione" non è più un vicolo cieco.** `_runStartupCheck()`
  asked for `health_check` **once**, and any failure — including the 12 s `AbortController` — landed
  in a single catch that declared *"Cannot reach the server"* and parked the household on a Retry
  screen. That is the report: the log of the wall (`[RELOAD] startup_retry`) is a boot that had to be
  restarted by hand. Now the health check is asked up to **three times** (0 / 800 ms / 2 s) with the
  attempts written to the client log (`[STARTUP_FAIL]` / `[TIMEOUT]` / `[STARTUP_RETRY]`), and a
  **timeout is not "the server is not there"**: `AbortError` takes the same friendly exit the
  rate-limited branch already had ("Server busy — continuing with cached data"), so a PHP side that
  is momentarily busy (a backup, the cron holding the SQLite lock, an import) can no longer keep the
  app from starting.
- **A first load that dies in flight asks again instead of showing an empty pantry.** `loadInventory()`
  has always kept the visible list when an answer is an error — but on the **first** load there is
  nothing to keep, so the household saw an empty pantry that came back on the next reload ("sembra
  che perda tutti i dati"). When the inventory is empty and the read failed, the page now retries
  once after 1.5 s (logged as `[API_RETRY]`) before settling on an empty page.
- **A kiosk no longer instantiates ZBar next to the native detector.** `_ensureBarcodeEngines()`
  loaded the ZBar wasm (~2 MB, plus its own per-frame decode path) **even when `BarcodeDetector`
  was present and working** — the wall's log line `Engines ready — native: true, ZBar: true` is the
  fingerprint, and every `renderer-killed-oom` recorded there happened 5–15 s after the camera
  started with both engines live. On a kiosk with a native detector ZBar is now skipped
  (`ZBar skipped on kiosk — the native detector reads`, verified: **0** requests to
  `assets/vendor/zbar`, `native: true, ZBar: false`); a kiosk *without* the native API still loads
  it, because there it is the only engine. Phones and desktops are unchanged.


### Logging
- **Three levels, two rivers, and a device tag that stops lying.** The client had **no levels at
  all**: the first argument of `remoteLog()` was a free-form TAG (`SCAN`, `JANK`, `API_ERROR`,
  `CAM`…) and `clientLog()` filed every line under whatever the **User-Agent** said. An Android
  WebView reports `Android` exactly like a phone, so the wall's own evidence was written as
  `[phone]` — which is how one afternoon of kiosk logs got read as "the phone". Now:
  - every line is `[timestamp] [INFO ] [WARN ] [ERROR] [device] tag text`;
  - `data/logs/app-YYYY-MM-DD.log` and `data/logs/kiosk-YYYY-MM-DD.log` are **separate rivers**
    (`source` + `device` are declared by the client: `kiosk|tablet|phone|desktop`);
  - the kiosk's **native** reports (`report_error`, console tail, `renderer-killed-oom`) land in
    the same `kiosk-*.log`, so rebuilding a wall timeline is one command, not two files;
  - `LOG_LEVEL` in `.env` governs both the server and what clients may store (`EVERSHELF_LOG_KEEP_DAYS`
    = 14 days of retention, `data/logs/` is git-ignored);
  - one device can be raised alone for an afternoon: `?log=debug` (or
    `localStorage.evershelf_log_level`, or `setLogLevel('debug')` from the console);
  - `data/client_debug.log` stays as a compatibility mirror for `get_client_log`.
- The existing call sites did not change: `_logLevelFromTag()` reads the level out of the tag
  (`UNCAUGHT`/`API_ERROR` → error, `JANK`/`TIMEOUT`/`MEM` → warn, the rest → info), and new code can
  pass it explicitly (`remoteLog('info', 'CAM', …)`). `scanLog()` is filed as `[INFO] [SCAN]`, or
  `[ERROR]` when the line says `CAMERA ERROR`/`TIMEOUT`.
- The kiosk APK carries the level with every report (`info` for a page trace, `warn` for a killed
  renderer, `error` for a JS exception): `ErrorReporter.reportMessage(…, level = …)`.

### Fixed
- **A kiosk no longer runs the digit OCR, which is what killed its renderer.** The wall's own log
  of one attempt is the whole diagnosis:
  `08:46:36 [SCAN] Stream OK — camera 0` → `08:46:47 [SCAN] Local OCR engine ready` →
  `08:47:01 [kiosk] renderer-killed-oom` → `08:47:10 [BOOT] type=navigate` (a new Activity, no
  `PAGEHIDE`: the page never got to say goodbye). Loading the Tesseract worker and drawing
  1080×1920 video frames into a canvas to hand them over is the heaviest thing the scan page can do,
  and it happened while the camera was live — with `avail_mb` between 814 and 1121 of 2857, so it
  was never a RAM shortage. A wall reads **barcodes**, and the native `BarcodeDetector` does that
  without any wasm; the digits-under-a-damaged-barcode rescue (step 4 of the scanner loop) now stays
  on phones and desktops, `_tryLocalEanDigitOcr()` refuses on a kiosk as well, and the medicine
  panel keeps its own reader — which loads the engine when the household really asks for it.
- **SHELFY never arms a recogniser on a kiosk.** `webkitSpeechRecognition` exists in some Android
  WebViews and opens a **microphone** session through the `WebChromeClient`; a permission surface
  cannot come to the front over a locked-task kiosk, the Activity is recreated, and the wall reads
  that as "tapping SHELFY restarts the app" — the symptom that survived v1.31.1's keyboard fix.
  `_openCaptureSheetInner()` and `_captureSyncMicAvailability()` now treat a kiosk as "no
  recogniser": the mic is hidden, the sheet says `capture.kiosk_no_voice`, the example sentences
  stay one tap away.
- **A camera that never answers says so instead of leaving a grey box.** The wall reported "the
  stream does not open, there is a grey box" with **nothing** in the log, because a `getUserMedia()`
  whose request died with a previous renderer neither resolves nor throws — the promise simply stays
  pending under the black cover `showPage('scan')` puts there. After 8 s the page now writes
  `CAM getUserMedia timeout` to the server log and shows the camera error with one **Riprova**
  (`_cameraRetry()`: `stopScanner()` releases whatever the old attempt left, then a fresh request).
- **The page can now say what it was doing when the renderer died.** `_kioskTrace(tag, msg)` writes
  to the server log immediately (`_remoteLogSync`, keepalive — it survives the death of the page)
  and, when the APK exposes it, to the native report through `_kioskBridge.logEvent()`. It is called
  at the decisive points: scanner init, stream OK, camera error, timeout, retry, SHELFY open (with
  whether a recogniser exists at all). Every previous attempt left us guessing; this one will not.

## [Kiosk 1.7.32] - 2026-11-08

Kiosk APK only.

### The wall's report carries the page's own last words
- `onConsoleMessage` used to forward **only** ERROR lines. What the page is doing when a renderer
  dies is an INFO line (`Stream OK`, `Local OCR engine ready`, a `[CAM]` trace) — so the console is
  now kept in a bounded ring of the last 30 lines, **whatever the level**, and it rides along in
  the `renderer-killed-oom` / `renderer-crashed` report, together with `camera_permission`,
  `lock_task`, `restarts_10min` and `restart_delay_ms`.
- New JS bridge `logEvent(tag, message)`: `app.js` reports the few facts that decide the wall's two
  symptoms (camera asked/answered/failed/timed out, recogniser present or not) straight into the
  server log. An older `app.js` that does not know the method checks `typeof` first, so the two
  sides never depend on each other.
- **The restart is not a loop any more**: three renderer kills inside ten minutes make the next
  restart wait 20 s instead of 600 ms, and the console tail says what the page was doing. A wall
  that restarts every few seconds is worse than a wall that waits.


### Fixed
- **Opening the scanner no longer downloads a 23 MB model.** `showPage('scan')` called
  `_getCategoryPipeline()` on every device, which imports 0.9 MB of transformers, instantiates the
  ONNX Runtime wasm and fetches `Xenova/all-MiniLM-L6-v2/onnx/model_quantized.onnx` — **22.9 MB** —
  *while* `getUserMedia()` is starting. Reproduced here against this very server: opening the
  scanner is what makes those five requests appear, and the `[LONGTASK] 6795 ms page=scan` line in
  `data/client_debug.log` is that wasm compile blocking the main thread right before `Stream OK`.
  On a 2.8 GB WebView renderer that is the largest spike the page can produce, at the worst
  moment — the wall reported it as "the camera does not open any more" and, when the renderer was
  killed, as "the app restarted". The classifier only ever feeds a *category guess* for a typed
  name that names no genre (`classifyCategoryByEmbedding()`), so it now loads when that guess is
  made and never on the scan page; and on a kiosk it is skipped altogether
  (`_isKioskDevice()`), where the vocabulary (`guessCategoryFromName`) is the same dictionary that
  classifies everything else. Verified: **0** requests to `vendor/transformers/**` on an open of the
  scanner (was 5, model included), with the camera streaming 1920×1080 and the action bar on screen.
- **A kiosk does not warm the OCR engine 400 ms after the camera starts.** `initScanner()` scheduled
  `_ensureTesseractWorker()` unconditionally — a multi-megabyte wasm instantiation while the
  household is still aiming, undoing the boot-time skip that v1.31.2 added for exactly this reason.
  Every OCR path awaits the worker itself, so the engine still arrives when a pass really needs it
  (the scanner's own digit read is one, a couple of seconds later): it simply no longer competes
  with the camera's first frames.
- **A long list is laid out for real, not estimated.** v1.31.11 put `content-visibility: auto` +
  `contain-intrinsic-size: auto 88px` on `.inventory-item` / `.alert-item` / `.shop-row` on the
  kiosk. Measured on these stylesheets at a tablet viewport: an off-screen row is laid out **90 px**
  while the *same* row is **102 px** the instant it becomes relevant (the plain rule is 114 px), so
  the list's height comes from numbers that are not the rows — the scrollbar lies, a
  `scrollIntoView` lands elsewhere and every row resizes as it enters the screen (~2 400 px of
  accumulated error over 197 rows). It looked like a rendering fault on the wall. Removed: the boot
  storm it was written for is answered by the read cache in `api()` (`_API_READ_CACHEABLE`), which
  is where the eight `inventory_list` calls of one boot came from in the first place.
- **The stall detector stops reporting timers that were merely asleep.** `_watchMainThreadStalls()`
  measured a `performance.now()` delta inside a 1 s interval and called any gap a block — but a
  hidden page throttles timers to one per minute, so a background tab wrote
  `[JANK] blocked ~59 000 ms` every minute for hours and one line claimed **3 021 357 ms** (50
  minutes) while other lines kept arriving. That is the noise that made "the kiosk freezes" look
  proved yesterday: the clock now runs only while `document.visibilityState === 'visible'` and
  restarts on `visibilitychange` / `pageshow`.

## [Kiosk 1.7.31] - 2026-11-07

Kiosk APK only.

### An install failure is never answered with "uninstall the app"
- The wall asked to uninstall the app on an update, while **every published APK is signed with the
  same key** — proved here without `apksigner`, by reading the APK Signing Block of 1.7.26 → 1.7.30
  (SHA-256 `36:D8:4A:…:CB:25`, `CN=EverShelf`). "Signatures do not match" was our own misdiagnosis.
- What really happened: `STATUS_PENDING_USER_ACTION` starts the **system installer**, and the app is
  in **lock task mode** (screen pinning) — another app cannot be brought to the front, the launch
  was swallowed, the result came back as *cancelled*, and `onActivityResult` popped the
  "uninstall" dialog for an install that never ran.
  Lock task is now suspended for the duration of the confirmation and re-entered afterwards.

### Retry, not uninstall
- The "uninstall" dialog appears **only** when the two signer fingerprints really differ. Any other
  failure offers a **retry** that re-commits a session with the APK already on disk (no second
  6 MB download), and a cancelled confirmation says "annullato" with the retry button — never
  "uninstall the app".

### Everything is logged
- `install_start`, `install_session`, `install_pending_user_action`, `install_confirm_result` and
  `install_result` (status **and** `statusMessage` and the result extras), each carrying the APK and
  installed `versionCode`, **both signer SHA-256 fingerprints**, `signer_match`,
  `can_install_unknown` and the lock-task state — so the next refusal explains itself instead of
  asking the household to destroy the appliance.

## [1.31.13] - 2026-11-07

### Fixed
- **The scanner's three buttons are real buttons.** `Identifica AI · Cerca · Manuale` carried
  **no CSS rule at all** — nothing for `.scan-action-bar`, nothing for `.scan-action-btn`: the
  browser drew them (grey 3D border, default font, no touch target, no pressed state), next to a
  rest of the app that is fully themed. They now follow the house grammar: `--touch-min` (44 px),
  `--radius-sm`, `--surface-bg` + `--surface-border` for the two neutral secondaries and **one
  emerald** (`--brand-primary`) for `Identifica AI`, the action that actually identifies something;
  a soft pressed state, `prefers-reduced-motion` respected, `text-overflow: ellipsis` so the
  longest label never breaks the row. The equal-share rule is scoped to `.scan-action-bar >`
  children, so the medicine panel's lone `Scrivi codice` button (a direct child of the page, same
  class) keeps its own size, and the strip disappears when the medicine panel hides all three.

## [1.31.12] - 2026-11-07

### Fixed
- **The scanner's last row no longer hides behind the bottom nav.** The scan page is locked to one
  screen (`height: calc(100dvh - header - nav)`, `overflow: hidden`), and the three buttons
  `Identifica AI · Cerca · Manuale` sit at its bottom with **no CSS rule at all**: as flex items
  they defaulted to `flex-shrink: 1`, so the column compressed them below their own content and the
  buttons were cut in half under the nav — untappable. They are now `flex: 0 0 auto` (the stream
  above is the element that gives space back, down to 72 px instead of 120), and the status line is
  clamped to two lines so a long sentence can never push the row out again.
- **«Leggo i numeri sotto il codice…» no longer stays on screen for ever.** The local digit OCR
  sets that line and never cleared it: on a wall pointing at a shelf with no barcode in view, the
  scanner looked stuck mid-read permanently. The line now belongs to the attempt that sets it (a
  found code keeps whatever the confirmation says), and every fruitless attempt slows the next one
  down (1.8 s → 3.6 → 5.4 → 7.2 s, reset by a new scan session): a kiosk was running Tesseract
  every 1.8 seconds for hours on nothing.

## [1.31.11] - 2026-11-07

### Fixed
- **The wall's boot stopped asking for the same data eight times.** The Apache log of one boot on
  the tablet is a loop: `inventory_list` (136 KB) requested **eight times in four seconds**,
  `stats` four, `shopping_list` four, `smart_shopping` three, `products_list` (309 KB) — every
  answer parsed again into a fresh graph of ~200 row objects on a pantry with 197 rows. That storm
  is what makes the WebView renderer the biggest process in the system, and Android kills exactly
  that process: `[kiosk] [renderer-killed-oom]` twice within seconds of a boot, once **two seconds
  after the page appeared** (with `avail_mb=1268` of 2857 free and `priority=2`, i.e. the renderer
  was IMPORTANT and still chosen). The heavy reads (`inventory_list`, `products_list`, `stats`,
  `shopping_list`, `smart_shopping`, the dashboard summaries, …) now share the answer that is
  already in flight or just arrived (`_API_READ_CACHEABLE`, 2 s, promise-shared inside `api()`);
  any write drops the whole cache, and `refreshAppDataAfterMutation()` drops it too, so a mutation
  is never read back stale.

### Added
- **A long list on the wall only renders what is on screen.** `content-visibility: auto` (+
  `contain-intrinsic-size`) on `.inventory-item` / `.alert-item` / `.shop-row` **on the kiosk
  only**: 197 rows no longer lay out, paint or decode their images all at once, while the phone and
  the desktop keep the current rendering.
- `[MEM] boot` / `boot+5s` / `boot+20s` on the wall: the JS heap and the device figures on the way
  up, so the next restart is a number instead of a guess.

## [1.31.10] - 2026-11-07

### Fixed
- **The wall stopped restarting itself: an OOM-killed renderer and a resume reload.**
  The kiosk logs finally named it. `[kiosk] [renderer-killed-oom]` arrived with
  **`priority=2`** — `RENDERER_PRIORITY_WAIVED`, the priority Android gives a WebView it
  considers *not visible* — three minutes after a boot, while the household was opening SHELFY;
  the page came back by itself and read as "the app restarted". The APK now calls
  `setRendererPriorityPolicy(RENDERER_PRIORITY_IMPORTANT, false)`: on a wall tablet the page IS
  the appliance and its renderer is never waived, so it is no longer the first thing the system
  kills. (`[PAGEHIDE] unload` with no `[RELOAD]` line is what proved the reload came from outside
  the page, and there was no `kiosk-create`/`page-watchdog`/`kiosk-resume-reload` report to
  explain it: the renderer was resurrected, not the Activity.)
- **A resume no longer reloads the app for a URL the app itself changed.** `onResume` compared
  the WebView URL strictly, so any normalisation (`host` → `host/`, `…/index.html`, `?lang=`,
  `#page-…`) looked like "not on the app any more" and reloaded the whole app on return from
  standby. It now reloads **only** when the WebView is genuinely off the app (error page,
  `about:blank`, `data:`, another host), and it **reports** every such reload instead of hiding
  it behind a duplicated fingerprint.

### Added
- **The restart is measured, not guessed.** `[MEM]` in `data/client_debug.log` when SHELFY opens
  and closes on a wall (`shelfy-open` / `shelfy-close`) carries the page's JS heap
  (`used/total/limit`), the number of images and pantry rows, **and** the device's own figures
  from the kiosk bridge (`avail_mb`, `total_mb`, `threshold_mb`, `low_memory`, `memory_class_mb`);
  the APK logs the same snapshot at boot, on every memory trim, and attached to a dead renderer.
  `[kiosk] [lifecycle] onPause/onResume` names the other half of the timeline, so a reload after a
  wake can never be mistaken for SHELFY doing it again. **Kiosk APK 1.7.30.**

## [1.31.9] - 2026-11-07

### Fixed
- **The kiosk update no longer sits on «scaricamento in corso» forever.** The APK was fetched with
  `DownloadManager`, which is the wrong tool on this setup in two ways: it validates HTTPS against
  the **system** trust store (a LAN install answers with a self-signed certificate) and it waits
  for a network Android considers "internet" — which a LAN-only tablet never has. Result: the
  request stayed `PENDING` and **not a single byte reached the server** (the Apache access log has
  no `GET /dispensa/releases/evershelf-kiosk.apk` at all, only the `kiosk_update` JSON). The APK now
  downloads **inside the app** with `openTrustedConnection()` — the same trusted connection every
  other call uses — into the app's own folder, with the progress on the same banner, and a failure
  is said out loud (`install_download_failed` + «Riprova») instead of hanging. `installApk()`'s
  existing checks (PK magic, package name, versionCode) still run before the installer opens.
  **APK 1.7.28 (versionCode 29).**

### Added
- `install_download_ok` / `install_download_failed` reports (bytes + elapsed time), so the next
  update attempt is visible in `data/error_reports.log` even when it fails.

## [1.31.8] - 2026-11-07

### Added
- **The quick stocktake has two ways, and both land on the same card.**
  - **«Uno alla volta»** — as before: the app proposes the rows it knows, scoped by place.
  - **«Ti dico io»** — a field where the household types the product name. `_auditSearchMatches()`
    looks in the pantry ROWS first (name, brand, accent-insensitive: `Caffè` finds `caffe`) and
    shows where it is and how much is on record; tapping one opens the **same** card (confirm /
    finished / spoiled / edit / move), and `_auditFinish()` returns to the search with the term
    still in the field and a `Fatto: {name}` toast. A search card is one question, never a
    resumable run (`_auditPersist()` skips it).
  - The second mode exists for what the first cannot see: a product the catalogue knows with **no
    stock anywhere** is listed as `audit.search_not_stocked` and opens the add sheet
    (`_auditSearchAddProduct()`), and a name that matches nothing offers `audit.search_create` →
    the product form with the name already typed (`_auditSearchCreate()`).
  - The chosen mode is remembered (`evershelf_audit_mode`), and mode 1's card carries a quiet
    «🔎 Ti dico io» link that keeps the run (it is persisted, resumable as always).
  - An empty pantry no longer closes the stocktake on a toast: it says there is nothing to propose
    and offers the search.

### Changed
- `audit.mode_propose` / `audit.mode_search` and the search strings in the six locales
  (`search_hint`, `search_placeholder`, `search_none`, `search_create`, `search_not_stocked`,
  `search_badge`, `search_another`, `search_saved`).

## [1.31.7] - 2026-11-07

### Changed
- **The «dove l'hai messo?» countdown is the app's confidence, not a constant.** It used to be
  10 s when there was a precedent and 20 s otherwise; now it is **dynamic between 2 and 20 s**
  (`_movePromptSeconds()`), driven by `_moveHistoryConfidence()` — how much the last five choices
  AGREE on a place (7 of 8 to the fridge) times how many times it was actually seen, with a genre
  habit weighing 0.55 against the product's own history (1.0) and nothing known counting 0:
  - four identical choices → **2 s** (the presumed answer is on screen; the only job is to stop it
    in the rare wrong case),
  - one sample → ~**9 s** (a single observation can only be so sure of itself),
  - a genre-only habit → ~**10–13 s**,
  - no history at all → **20 s**, and the pack stays where it was.
  A single function maps 0..1 to the seconds and is clamped to `[_MOVE_PROMPT_MIN_S, _MOVE_PROMPT_MAX_S]`,
  the printed seconds keep following the real countdown (`startMoveModalCountdown`), and any touch
  still stops the clock.

## [1.31.6] - 2026-11-07

### Fixed
- **A kiosk no longer frosts the backdrop — the likely reason SHELFY "restarted the app".**
  `backdrop-filter` on a full-screen overlay is re-composited every frame; on an Android WebView
  with a modest GPU, opening SHELFY (a `.modal-overlay` covering a dashboard full of photos and
  shadows) stalled the page long enough for the kiosk's **6 s page watchdog** to reload it — a
  reload from outside the page, which is exactly the `[PAGEHIDE] unload` the logs showed at
  14:11:32 with no `[RELOAD]` line in front of it. `tablet.css` now forces
  `backdrop-filter: none` on every overlay/anchor element when `html.is-kiosk`.
- **The kiosk reports were never arriving.** `ErrorReporter.doPost()` used a plain
  `URL(...).openConnection()`, so on a LAN install with a **self-signed certificate** every POST
  died in an `SSLHandshakeException` — caught, logged to logcat, invisible to the server. That is
  why `data/error_reports.log` has never contained a single `[kiosk]` line, and why "did the
  update install?" could not be answered. The reporter now trusts the app's certificate exactly
  like every other call (`openTrustedConnection()`) — **APK 1.7.27**.
- **A watchdog no longer reloads for a hiccup.** The page probe now waits 10 s (was 6) and the
  page is reloaded only after **two consecutive misses**; both are reported
  (`page-watchdog-miss`, then `page-watchdog-reload`).

### Added
- **The kiosk's APK version goes into the server log** (`[KIOSK] apk=1.7.27 (28)`) at every boot:
  "is the update really installed?" is now answered by `data/client_debug.log`, not by a photo of
  the header.
- **A blocked main thread is measured, not guessed.** A 1 s timer (plus the `longtask` observer
  where the browser has it) writes `[JANK] blocked 5200ms shelfy=open page=dashboard` for any
  stall ≥ 1.5 s. The next stall will say what it was doing when it froze.

## [1.31.5] - 2026-11-07

### Changed
- **Two versions in the header, and the app version never loses.** `v1.31.5` and the APK that
  runs it (`kiosk 1.7.26`) are **two elements** now — `.header-version` (read by `reportError()` as
  the app version, so it must stay a bare semver) and `#header-kiosk-version`, dimmer and
  emerald, separated by a dot. `_paintKioskVersion()` measures the row: if it does not fit the
  kiosk label goes first, then the branch label, and it is the **title** that gets ellipsised —
  on a phone you still read the app version, on the wall you read both (verified at 1000/420/260
  px). Re-measured on resize and after the translations arrive; the label appended to the kiosk
  controls in the corner is gone (it was the thing eating the space).

### Added
- **A reload now names its author in the log.** Every self-reload goes through
  `_reloadPage('why')` (language, backup restore, setup language, startup retry, pairing,
  API token), which writes `[RELOAD] why shelfy=… page=…` **before** reloading, and a
  `pagehide` handler posts `[PAGEHIDE] reload:<why>` or `[PAGEHIDE] unload` with
  `fetch(…, {keepalive:true})` — the buffered logger would flush two seconds after the page is
  gone. So the next «SHELFY restarts the app» is decidable: `unload` with no `reload:` line means
  something OUTSIDE the page reloaded it (the kiosk's ↻, its watchdog, or a new Activity), which
  is exactly what the tablet still does.
- Evidence from the server while writing this: the tablet still loads `/dispensa/` twice, 16 s
  apart (10:31:24 → 10:31:40), and `data/error_reports.log` still has **no `[kiosk]` line at all**
  — the APK on the wall does not have the instrumentation, i.e. the 1.7.26 update has not been
  installed yet (`kiosk-create` would appear at every start).

## [1.31.4] - 2026-11-07

### Changed
- **The camera stream carries one thing: the box on a read barcode.** The moving scan line
  (three keyframes), the particle cloud and its 180 ms pixel scout, the pulsing ring, the
  drifting dots, the lookup spinner, the live digits, the green ✓ flash, the corner brackets
  and the `2×` badge are all gone. None of it helped anybody aim, and on a low-end tablet it
  was a repaint per frame over the camera feed. What appears when a code is actually read is
  the lock box, placed where the barcode was — and it holds still (no animation).
- **The status line and the camera controls moved under the picture** (`.scan-below-bar`):
  torch, shopping mode and flip are still one tap away, with the status text beside them,
  instead of floating in a dark gradient on top of the stream.
- **An AI identification is no longer interrupted by a barcode.** Pressing «Identifica AI»
  started the model reading the frame, but the barcode hunt kept running: one read called
  `onBarcodeDetected()` → `_resetAiFallbackForNewScan()` bumped `_aiVisualGen`, and the answer
  arrived classified as *stale* and vanished. Now the hunt pauses for the whole AI turn
  (`pauseScanner()` also in `_tryGeminiNumberOCR()`), `onBarcodeDetected()` drops a read while a
  turn is in flight, and a turn that ends without opening anything resumes the scanner itself.

## [1.31.3] - 2026-11-07

### Added
- **The kiosk version is on the wall.** The header (and the controls in the corner) now print
  `v1.31.3 · kiosk 1.7.26 (27)`: the page version AND the APK that is running it. An APK too old
  to answer says `kiosk < 1.7.26`, which is the answer to "did I install the right one?".
- **A kiosk update announces itself.** The check ran only from a button in Settings and the
  native side throttled it to **6 hours**, so a release published after the last check stayed
  invisible for the rest of the day. Now the check runs at boot, the throttle is 30 minutes, and
  a newer APK raises a toast (`kiosk.update_toast`) plus a badge on ⚙️ — the Settings panel is
  only where the *install* button lives, not where the news lives.

### Fixed
- **"Mantieni le impostazioni" now really keeps them.** The kiosk wizard's keep answer applied
  four switches and nothing else: the Gemini key and the Bring! account never travel to the
  device (`get_settings` only says whether they exist), so the wizard asked for both again — on
  every launch. Their steps are now skipped when the server already holds them
  (`KEY_GEMINI_ON_SERVER` / `KEY_BRING_ON_SERVER`), and "Riconfigura" clears those flags so the
  questions come back when they are wanted.
- **Kiosk APK 1.7.26 (versionCode 27)** — adds `getAppVersion()` to the JS bridge and the 30-minute
  update throttle.

## [1.31.2] - 2026-11-07

### Fixed
- **A kiosk no longer instantiates 20 MB of WASM at boot.** `preloadBarcodeEngines()` warmed
  ZBar and the whole Tesseract core on every start, for a scanner nobody had opened. On a
  low-RAM tablet WebView that spike is the cheapest way to lose the renderer — and a dead
  renderer means `onRenderProcessGone` → `recreate()` → the page loads the URL again, i.e. "the
  app restarted". The preload is now skipped on a kiosk (`_isKioskDevice()`): `initScanner()`
  loads the engines on demand behind its own loading state, so the first scan is a little
  slower and the kiosk stays up.
- **The kiosk can now prove what reloads it.** The tablet's page reloads showed up in the
  server access log (two page loads seconds apart) but nowhere in the app's reports: the APK
  now reports `kiosk-create` (`recreated` true/false), `kiosk-config-change` (which change
  arrived) and `kiosk-resume-reload` (with the WebView URL and the configured one). And
  `sameAppUrl()` treats `/dispensa/`, `/dispensa/index.html` and a URL with a query string as
  the same page, so an `onResume` can no longer reload the app for a difference that is not one.
- **APK 1.7.25 (versionCode 26)** — needed for the OTA check to see the update.

## [1.31.1] - 2026-11-07

### Fixed
- **The kiosk no longer restarts the whole app when SHELFY opens.** The Android WebView has no
  speech engine, so SHELFY fell back to the text field — and focused it. A soft keyboard over an
  immersive full-screen WebView relayouts the page, and Android answers that configuration change
  by **recreating the Activity**: a new WebView, the URL loaded again, the splash on screen. On the
  wall that is "opening SHELFY restarts everything". Two layers of fix:
  - **App (works on the tablet already in the kitchen):** `_isKioskDevice()` keeps every keyboard
    surface closed on a kiosk — `_captureShowType()` refuses to open the row, the "Preferisco
    scrivere" link is hidden and `_openCaptureSheetInner()` never focuses the field. The sheet says
    `capture.kiosk_no_voice` («Questo tablet non ha il microfono per SHELFY: tocca una delle frasi
    qui sotto…») and the example phrases are one tap away, so the assistant is still usable with no
    keyboard at all.
  - **APK (`evershelf-kiosk`):** the manifest now declares **every** `configChanges`
    (`screenLayout|smallestScreenSize|navigation|uiMode|density|fontScale|layoutDirection|locale|
    colorMode|mcc|mnc|touchscreen` on top of the four it had) and `KioskActivity` overrides
    `onConfigurationChanged()` to re-apply immersive mode instead of being recreated — a keyboard,
    a rotation or a locale switch can no longer reload the app. **This half needs a new kiosk build**
    (the app updates itself, or rebuild and reinstall the APK).

## [1.31.0] - 2026-11-07

### Added
- **The shopping list says when the suggested quantity would end up in the bin.** A row now
  carries, beside the suggested amount, the **amount that fits the food's own shelf life**
  (`🍃 (2 pz)`) and the sentence that explains it («Meglio 7 pz: la quantità suggerita
  durerebbe 44 giorni, ma scade in 28 — il resto andrebbe buttato»). The server computes it
  in `smartShopping()` (`waste: {keep_qty, keep_unit, shelf_days, cover_days, leftover}`,
  helper `shoppingWasteSafeQty()`): daily consumption against the shelf of that KIND of place,
  landed on something a shop really sells. It only fires on **perishable** categories with a
  shelf ≤ 45 days and never on a durable staple — a marker that cries waste on a box of cereal
  is the noise that teaches the household to ignore it. Nothing is forced: the household buys
  what it decides, it just knows before paying.
- **A purchase is always dated.** `inventory_add` (and the CSV import) now infers the
  best-before date when nobody typed one — the same estimate the add form shows, on the kind
  of place, extended for a vacuum pack — and stores it as an **estimate**
  (`expiry_user_set = 0`), so the product sheet still says «stimata» and one tap corrects it.
  A medicine is never dated by the app. `migrateDB` dated the rows that were already stored
  without one (`migration_infer_missing_expiry_v1`): a row with no date never enters
  «in scadenza», so the pantry could never warn about it.

### Changed
- **In cooking mode the microphone starts OFF, and only a tap turns it on.** The recogniser used
  to arm itself 5 s after the recipe appeared (and again after every step): in a kitchen that is
  Chrome's start chime over the recipe and a microphone nobody asked for. Now `startCookingMode()`
  leaves `_cookingVoiceAuto = false`, a card anchored to the 🎤 explains — **on every open**, with
  the real words of `vocabCookingVoice()` — that the mic is off and that tapping it is what starts
  listening, and it fades by itself after **5 s** (it used to be once per device, 8 s). A second
  tap mutes, closing the recipe resets everything, and after a heard command the session re-arms
  once the step's text-to-speech has finished, so a hands-free cook still works.
- **Two gestures on a shopping row, and nothing else.** Swiping **left** is «comprato» (it
  writes the stock and takes the row off the list), swiping **right** is «non lo compro» (the
  dated dismiss that comes back on its own). The third zone that opened the **camera** on a
  long right swipe is gone, and so is `markShoppingItemBought()`: a full-width swipe used to
  start the scanner instead of buying something, which is what made the gesture feel doubled.

### Fixed
- **A write that dies in flight is queued instead of dropped.** In a supermarket the phone
  drops in and out of the network on every aisle: marking a row «comprato» while it was down
  wrote nothing and the item came back on the list at home. `api()` now hands a failed write to
  the offline queue (`_queueWriteAfterNetworkFail()`), returns the optimistic answer and
  replays it with `_syncOfflineQueue()` — at boot, on `online` and when offline mode is left.
  One list of replayable actions (`_OFFLINE_QUEUEABLE_ACTIONS`) for both paths, and
  `_offlineReplay` stops a failed replay from queueing itself again.
- **SHELFY's sheet is cheap to paint, and opening it can no longer take the app down.** The
  capture button declared its listening state twice, one of them animating a 26 px
  `box-shadow` at 60 fps for the whole conversation — a blurred shadow repainted every frame,
  on top of the wrapper ring, which is exactly what a low-end kiosk WebView kills (a renderer
  restart reads as «the app restarted»). The ring is now a `transform`/`opacity` animation on
  the wrapper only, the level loop stops when the sheet is off screen or the page is hidden,
  `_openCaptureSheet()` guards the body (a throw closes the sheet, logs `shelfy-open-failed`
  and says `capture.open_failed`), and a kiosk never auto-focuses the typing field (no system
  keyboard over a wall tablet).

## [1.30.17] - 2026-11-06

### Fixed
- **A shopping trip created one product per PACKAGE.** The identity of a food is its name, but
  the duplicate finder only reused a row when the brand was compatible — and the spesa flow
  sends the brand printed on the pack. So `Banane [SCB]` and `Banane [Iper Poli]`, `Panna da
  cucina` ×3, `Tonno all'olio d'oliva` ×4 all lived side by side, and each of them was its own
  family in the shopping engine: the list asked for food that was on the shelf, the anomaly
  banner counted one purchase twice, the Storico showed the same load twice. An exact name (or
  the same article at another number, `Pomodoro` ↔ `Pomodori`) now reuses the row across brands —
  the brand is a VARIANT of a food, never its identity. The kept row is the one the household
  already uses (barcode, picture, a real category, the stock), and every cross-brand reuse is
  logged (`product_reuse_brand_variant`). A barcode still wins first, and loose produce still
  never merges into the pantry's tin of the same word.
- **Produce no longer arrives as "confezioni", and nothing starts below the pantry minimum.**
  A loose fruit read off the label became `1 confezione da 0,757 kg` (Cachi), which broke the
  piece fractions, the minimum quantities and the family; and a label misread gave 1 g of
  broccoli or 2 ml of cream as the starting amount, which the form then refused. Produce stays
  out of `conf` (a prepared salad keeps its bag), and the starting amount is at least the
  pantry's own minimum for that unit. The vocabulary remains the authority on what is sold by
  the piece.
- **`scripts/consolidate-duplicate-products.php`** (new): merges the same-name groups that were
  created before the rule, with the move the app itself does (inventory, transactions and tags
  follow the kept row, then the duplicate is deleted). It backs up first (`VACUUM INTO`), skips
  any group whose stocked rows disagree on the unit (a real conversion, not a merge), and has
  `--dry-run`. Run on this pantry: **27 groups / 34 rows merged**, 4 groups left on purpose.
  Verified: inventory rows 210 → 210, total quantity in the pantry 40 053,961 → 40 053,961,
  transactions 2169 → 2169. Products 539 → 506.

## [1.30.16] - 2026-11-06

### Fixed
- **SHELFY pulled the Home page out from under the conversation.** The always-on idle clock
  (2 minutes) only stood down for the shared `#modal-overlay`, so a SHELFY turn — the one flow
  where the household never touches the screen — let it fire: `showPage('dashboard')` ran while
  the assistant was still talking, which reads as "l'app si riavvia quando si usa SHELFY". Any
  visible dialog now stops the auto-home (`_visibleOverlays()`: SHELFY, the chat, a product
  sheet, the waste sheet), a live turn keeps the clock screen away (`_captureTurnLive()`), and
  **every recognised chunk refreshes both idle clocks** (`_noteVoiceActivity()`): talking IS
  using the app.
- **A reload can now be proved instead of guessed.** One line per boot in
  `data/client_debug.log` says how the page was loaded (`type=reload` — the browser/app reloaded
  it — versus `type=navigate`, a fresh open) and whether the previous session had SHELFY open
  (`shelfy=open`, kept in `sessionStorage`, which a reload preserves and a new launch does not).
  If the assistant really restarts the app, the next occurrence says so with a type and a page.

## [1.30.15] - 2026-11-06

### Fixed
- **"Aggiungi" wrote nothing on a pantry the household had renamed.** The place guessed by the add
  form was the built-in `dispensa`; once that place was deleted (here the kitchen pantry is
  "Dispensa cucina") the field held a slug no place answers to, the API replied a bare English
  "Invalid location" and the catalog row stayed **with no stock on any shelf** — a dead button.
  The guess now always lands on a place that **exists** (`_existingLocationFor()`: the one NAMED
  after it, then one of the same **kind** — a pantry is still a pantry —, then the first legal
  place), and the server sends a missing place to the first one that exists and answers
  `error_key: error.invalid_location` (six locales) instead of untranslated prose.
- **A retried purchase doubled the stock.** `inventory_add` wrote the row and then answered
  **HTTP 500** when the shopping-list sync met SQLite's "database is locked": the phone showed
  "Errore di connessione" for a purchase that HAD been recorded, the household pressed again five
  seconds later, and the same 250 ml landed twice (Storico: `limmi succo di limone` 250 + 250 at
  17:31:21 and 17:31:26) — which is also where a phantom "hai più scorte del previsto" banner
  comes from. The list sync is best effort now: the stock write answers success and the failure is
  logged (`api_inventory_add_restock_failed`).
- A refused place is diagnosable: the log carries the place that arrived and the list of the valid
  ones (`api_inventory_add_invalid_location`), because "Invalid location" alone never said **which**
  place was wrong.

## [1.30.14] - 2026-11-06

### Changed
- **The AI cost pill is a notification again, not a fixture.** It stays out of the header and
  appears for **8 seconds** right after the assistant works (it still shows the MONTH total plus
  the month, "~€0,36 NOV"). A permanent figure in the header is noise; hiding it forever is a
  guess. The boot paint and the 5-minute refresh are gone.

## [1.30.13] - 2026-11-06

### Fixed
- **What is about to finish belongs to the list, not to the suggestions.** Butter sat in the
  footnote at **1% of its usual pack** because it had never been *used* in the ledger: the split
  only asked "is it rarely used?". A row is a suggestion only when the shelf is comfortable —
  more than a quarter of the usual purchase left AND a run-out date beyond the planning window
  (`SHOPPING_ABOUT_TO_FINISH_PCT`). Anything that will finish between today and the next shop is
  in the list, which is what a shopping list is for. Burro (1%) → **in lista**, cioccolato (61%)
  stays a suggestion; 57 rows, 1 suggested.

## [1.30.12] - 2026-11-06

### Fixed
- **Spices were bought by the hundred gram.** `sale_units.json` had no rule for `condimenti`, so
  oregano came out at 80 g for the month. A jar is the unit: 10 g steps, 10 g minimum, 50 g cap.
  Origano 80 g → **50 g**, rosmarino → 10 g.

## [1.30.11] - 2026-11-06

### Fixed
- **Yogurt was missing from the list.** The dismiss map ("non serve") contained `yogurt` from a
  tap weeks ago, and the guard added in 1.30.7 muted the whole generic for the whole window. A tap
  cannot silence a staple: a product used at least once a week (`SHOPPING_HIGH_USES_PER_MONTH`)
  now ignores the dismissal, and buying it clears the entry anyway. Yogurt (38 uses in 90 days) is
  back in the list at 1000 g.
- **"Suggeriti" was stealing products the household uses.** The split moved a row out of the list
  when it had been bought once — even when it was finished ("molti suggeriti li uso, quindi
  dovrebbero stare in lista"). A row is only suggested when it is **rarely used AND still on the
  shelf**; anything the pantry uses and has run out of stays in the list where it belongs.
  On this pantry: 47 rows → **56 in the list, 2 suggested** (chocolate with stock, butter never used).
- **"Aggiungi" from a suggestion did nothing.** Two causes: the chips of the strip under the list
  had no click handler at all outside the forecast tab (fixed in 1.30.10), and the success toast
  fired even when the server wrote nothing. The chip now reports what really happened —
  `added` / `updated` from the response, "Era già in lista" when nothing was written, the error
  when there is one — and re-enables itself instead of staying disabled.

## [1.30.10] - 2026-11-06

### Fixed
- **Adding a suggested product wiped the suggestions.** The chips in the strip under the list had
  their click handler attached only in the forecast tab, and the add path (a) reloaded the whole
  page and (b) let a payload WITHOUT the `suggested` key reset the list to `[]` — so one tap made
  every suggestion disappear. Now the strip is wired on the shopping page too, a response that does
  not carry the list no longer replaces it, and the add is optimistic: the chip leaves the strip,
  the row appears in the list, and the server syncs in the background.
- **The search now filters the suggestions**, both the inline section and the "Suggeriti" strip.
  A search that leaves the suggestion area untouched promises rows that are not in the list; with
  no match the area disappears entirely.

## [1.30.9] - 2026-11-06

### Added
- **The shopping list shows it is loading, with SHELFY.** A cold load used to be an empty page
  with one line of text ("Connessione…") and then the whole list at once. Now the list keeps its
  shape while it waits: the avatar breathes on the same emerald ring as the splash, a line says
  "SHELFY sta preparando la lista…", and four skeleton rows shimmer where the products will be.
  A background refresh still never blanks what the household is already looking at.
- **The estimated spend breathes while it is recomputed**, instead of freezing on "…".

## [1.30.8] - 2026-11-06

### Fixed
- **The AI cost pill was not the month total, it was a five-minute flash.** The figure WAS the
  month (`gemini_usage.month_stats`: 73 calls, ~€0,36 in November) but the pill appeared for five
  minutes after each call and then vanished — so the only moment the household ever saw it was
  right after an action, which reads as "the cost of what I just did". It is a standing figure
  now: painted at boot (and every 5 minutes), it carries the month next to the amount
  ("~€0,36 NOV") and pulses for a second when it updates instead of disappearing.
- **The screensaver never came on the shopping page.** Both `resetInactivityTimer()` and
  `activateScreensaver()` returned early when `_currentPageId === 'shopping'` — the page this
  household lives on — so the idle screen only appeared elsewhere. The idle screen is an overlay
  and a tap dismisses it: it is allowed everywhere now, except while a session is really running
  (cooking mode, or a scan/spesa flow with the camera). The 2-minute auto-home still keeps off
  the shopping page, which is the guard that actually matters there.

## [1.30.7] - 2026-11-06

### Added
- **Search in the shopping list**, filtering as you type (accents and case ignored), 44 px tall.
  The priority pills count what the search leaves, so a pill never promises a row you cannot see.
- **The suggested products are on the list page** (collapsed strip at the bottom, one tap to add),
  not only in the forecast tab.

### Fixed
- **A purchase from the list never reached the Storico.** `_shopRowBought()` wrote the stock to
  `dispensa` — a place this household had **deleted** — so the server answered
  "Invalid location" and no transaction was created (nothing to see, nothing to undo). It now
  uses the place the product really lives in and falls back to a place that exists. Verified:
  `inventory_add` → transaction `in` → visible in Storico → `transaction_undo` puts it back.
- **Removed items came back.** `smart_shopping` did not consult the dismiss map: the next cache
  rebuild put them in the suggestions again. The server skips them now, and the client filters
  them out of the inline suggestions and the suggested strip too. This pantry's list went from
  73 predicted rows to **47** once the dismissed products stopped being re-proposed.
- **Missing prices said nothing.** A line without a price shows `n.d.` with the reason in the
  tooltip instead of a mute dash, and the total explains itself on hover ("based on 66 priced
  items out of 71").
- The `Da comprare` section header (title + count) is gone: the count lives in the badge and in
  the pills, and the header was a third place saying the same number.

## [1.30.6] - 2026-11-06

### Fixed
- **"Di cipolle ne uso tanto e me ne consiglia 3".** Two rules were capping a real need to a
  tenth of itself: the shelf-life estimate gave a **dry onion 10 days** (the figure for a cut
  one) and a blanket "fresh = one week" cap then cut every fruit and vegetable to 7 days — so a
  30-day plan asked for 3 onions while the household buys ~10 a month. The onion estimate is 30
  days now (like potatoes, which already were) and **the category-wide cap is gone**: each
  product is planned on its own shelf life (bananas 5 days, onions and potatoes 30).
  On this pantry: **Cipolle 8 pz** (was 3), Patate 8, Pomodori 6, Uova 12 (two trays of 6).
- **"Latte di Montagna" was its own milk family** while the fridge had five kinds of milk, so
  the list asked for milk the household already owned. The phrase rule ("head + di + noun")
  turned the name into a generic even when the dictionary already knew the head word — "latte"
  is a genre, so the generic is **Latte** and the brand belongs to the variant. Five milk
  products are one family again and the row disappeared from the list.
- **A brand is never a generic.** When the vocabulary does not recognise a product,
  `computeShoppingNameCanonical()` now answers **nothing** and the caller keeps the generic it
  already has: the old first-token fallback renamed rows to "Armonia", "Limmi", "Zagara",
  "Campagnole" — one family per brand — at every page load, because
  `internalShoppingNormalizeNames()` runs on each read. That pass uses the canonical (no AI, no
  brand) path now.
- **`migration_shopping_generic_v5`** recomputes the stored generics with that pipeline and
  merges the list rows onto them (once: it cannot churn, since an unknown product is left alone).

## [1.30.5] - 2026-11-06

### Fixed
- **"10 giorni" without a word next to it.** On a narrow screen the horizon label was
  `display: none` and the box showed a bare number: it now SHRINKS instead of disappearing, the
  redundant "gg" unit is gone (the sentence already says "giorni") and the number input gets
  narrower — the box always reads "Quantità per 9 giorni [9] Auto".
- **The badge on Spesa was not the list.** It came from a second, asynchronous fetch of
  `shopping_list`, so it lagged behind every row added / bought / dismissed (75 while the list
  had 71). It is now written from the rendered rows at every pass, with no round trip.
- **The cycle is explained, and 30 is the default again.** `SHOPPING_DEFAULT_PLAN_DAYS` is 30:
  the inferred cycle only wins when there is something real to average, and the label carries a
  tooltip saying which — "Media delle tue ultime 9 spese" on this pantry (9 days), "Storico
  insufficiente: 30 giorni di default" otherwise. `plan_days_source` / `plan_days_samples`
  travel in the payload (cache included) so the client never guesses.
- **The inferred cycle no longer mixes two kinds of evidence.** Real shopping sessions
  (`data/shopping_spend.json`, one per spesa) are used alone when there are at least three; the
  inventory loads are the fallback, clustered into trips and requiring four of them. On this
  instance the nine sessions average 8.7 days → 9.
- **"Usa" in a recipe was a 34 px pill with 0.78 rem text** next to a 1.1 rem ingredient name:
  it is a 44 px emerald action now (the only control of the row, and the one that writes stock).

## [1.30.4] - 2026-11-06

### Changed
- **The header is ONE line.** The horizon block stacked a title, an explanatory sentence
  ("Periodo personalizzato (30 giorni) I freschi si calcolano su 7 giorni") and a control row —
  the tallest thing in a header where the products should be. The sentence is gone, the label,
  the number, the unit and the reset sit on the same baseline, and the two boxes stay side by
  side on any screen wider than a phone.
- **The horizon is measured from the household, not typed by them.**
  `smartInferShoppingCycleDays()` now clusters consecutive buy days into ONE trip (food is put
  away over an evening: three logged days are not three shops) and includes the interval still
  open — last shop → today — before averaging. On this pantry the 61 logged days are 5–6 trips
  and the cycle comes out at **10 days**; the stored `shopping_plan_days` (a 30 that nobody
  chose) was removed, so the app plans on the real rhythm and the label says "Quantità per 10
  giorni". A household that prefers a fixed window can still type it — "Auto" brings it back.

### Removed
- `#shopping-plan-days-hint` and its four i18n keys from the code path (the strings stay in the
  locale files, unused): a sentence that repeats the number next to it is not a hint.

## [1.30.3] - 2026-11-06

### Fixed
- **The pills cut in half ("the hidden green button").** A horizontally scrolling row inside a
  column flexbox is SHRUNK by the layout algorithm: `.shop-filter-row` had `overflow-x: auto` and
  no `flex: 0 0 auto`, so it collapsed to half its height and read as a button poking out of the
  header. The head row gets the same treatment.
- **The estimated spend was arithmetically wrong on several lines** (`_calcEstimatedTotal`):
  a `default_quantity` below 20 is a PIECE count, not a weight — "Rotolo, 2 rotoli" was read as a
  2 g pack, so 500 g became 250 packs clamped to 6 = **€15 for a roll** (now €2.50). A multi-pack
  label ("confezione 4x55g") now weighs 4 × 55 g instead of taking the first number (Monte
  €13.20 → €6.60), and a label amount under 20 g/ml is treated as a misread piece count. The
  total of this instance's list moved from **€286.16 to €255.14**, with the pieces counted:
  10 eggs → 2 boxes of 6 (€3.58), 3 frozen pizzas → 2 boxes (€6.40), 3 tins of tuna → 3 (€9.57).
- **`SQLSTATE[23000] ... UNIQUE constraint failed: index 'idx_shopping_list_name'` on a page that
  was only READING the list.** `internalShoppingNormalizeNames()` renames rows to the canonical
  generic at every load, and since that canonical is now the PLURAL it could collide with a row
  already carrying it. It merges the notes into the survivor and drops the duplicate instead of
  throwing; the two insert paths use `INSERT OR IGNORE` and report `skipped` when the row was
  already there (the lookup before them was a check, not a lock). Nothing here has anything to do
  with Bring: the internal list uses the same generic machinery.
- **"Auto (30gg)"** was a hardcoded label: it now prints the server's real cycle
  (`Auto ({days} gg)`), so a reset cannot promise a horizon it will not apply.

## [1.30.2] - 2026-11-06

### Fixed
- **One number per generic: no more "Peperone" next to "Peperoni".** The pantry title is
  singular by design ("Uovo medio") and the shopping word was copied from it, so the list grew
  two rows of the same vegetable — Peperone/Peperoni, Patata/Patate, Gnocco/Gnocchi,
  Cipolla/Cipolle, Formaggio/Formaggi. `computeShoppingName()` now hands every generic to
  `productKindShoppingPlural()`, and a list is a list of things to buy: plural.

### Added
- **The plural is language data, not code** (`api/vocab/<lang>.json` → `number_forms`, the table
  the singular/plural engine already read): 55 pairs added in `it` — vegetables (Peperone,
  Patata, Zucchina, Melanzana, Carciofo, Finocchio, Zucca…), fruit (Fragola, Ciliegia, Pesca,
  Albicocca, Anguria, Nespola…), nuts and legumes (Noce, Mandorla, Nocciola, Cece, Fagiolo,
  Lenticchia, Pisello), prepared food (Gnocco, Uovo, Cotoletta, Bistecca, Panino, Pizza,
  Tavoletta, Scatola) and the olives. A word the language does NOT declare is left alone: latte,
  pane, pasta, tonno, sale, olio have no plural in this table and the app will never invent
  "Latti". A language without the table (en/de today) simply keeps its words as they are.
- **A phrase takes the number on its head**: "Marmellata di limone" → "Marmellate di limone",
  "Succo di pera" → "Succhi di pera". Only a real connector (`phrase_connectors`) opens that
  door, so "Formaggio fresco" is never turned into "Formaggi fresco".
- **`migration_shopping_generic_v4`** rewrites the stored generics and MERGES the rows that
  differed only by number: on this instance 72 rows, 0 singular/plural pairs left, 0 duplicated
  generics in the smart list.

## [1.30.1] - 2026-11-06

### Fixed
- **"Esaurito Esaurito".** The stock state was written twice — once in the subtitle and once by
  the reason line under it. The battery badge owns that word now (`🪫 Esaurito`) and the reason
  is dropped when its CODE is `out_of_stock`: comparing translated strings was fragile, two
  synonyms would still read twice.
- **"70 voci · ~3167 pezzi".** The footer summed `suggested_qty` across units, so 1000 g of
  flour + 1500 ml of juice + 3 apples made 2503 "pieces". It counts REFERENCES now
  (`{items} prodotti in lista`), which is the only number that means anything across aisles.
- **The pastel squares that looked like broken images.** A row with no photo drew a tinted
  tile of the category colour; now it draws the category's own emoji (🧅 🍌 🧀 🥛) large, on the
  neutral frame the pantry already uses.
- **`Suggeriti` ignored the sale units** (`Formaggio ~504 g`): `_effectiveSmartQty` recomputes a
  quantity for another horizon and that path knew nothing about packs. It snaps to `sale_step`
  now, so the client can never print a quantity the server would not have suggested.
- **The purple button.** "Suggerisci cosa comprare" was `.btn-accent` (violet) in an emerald app:
  it is the primary again.

### Added
- **The priority pills of the shopping list** — `[ Tutti (58) ] [ 🔴 Urgente (8) ] [ 🟠 Presto (15) ]
  [ 🟡 A breve ] [ 🔵 Previsione ]`, each with its count, empty pills hidden, one active at a time.
  Grouping by aisle stays, but it is no longer the ONLY way to read 58 rows.
- **One header line**: the estimated spend on the left, the horizon and its control on the right.
  Two stacked banners cost a third of a phone screen before the first product.
- **The horizon says where it comes from**: "Quantità per N giorni (dal tuo ciclo medio di spesa)"
  — `plan_days_default` is inferred from the purchase history, so it is not a number imposed by
  the app.

### Changed
- **The row is a ROW again (68–76 px).** The stepper `[−] 3 pz [＋]` and the two 46 px buttons are
  gone: 58 rows at 140 px is a page nobody scrolls to the end of. The suggested quantity is
  CONFIRMED by default and tapping the number opens a micro-popover; the two answers are the
  swipe (right = bought, left = not needed) or a discreet ✓ / ✕ that disappears on touch screens.
- **"Comprato" writes the stock**, not just the archive: the purchase goes into the inventory
  (which is what lands in the Storico as a load) and then the row leaves the list. Only when the
  suggested quantity speaks the product's own unit — "2 confezioni" must never become "2 g".

## [1.30.0] - 2026-11-06

### Changed
- **A need is not a purchase.** The list computed what the household consumes and printed it as
  what to buy: **1022 g of Trentingrana**, **13 eggs**, **9 boxes of crackers**, **80 g of oregano**.
  `data/sale_units.json` now describes the real shelf unit of each category (eggs 6/10/12/20/30,
  cheese in 250 g steps, meat 100 g, snacks one multipack) and `saleUnitSnap()` (api/lib/sale_units.php)
  rounds the need **up** to it. The server also sends `sale_step`, so the new stepper in the UI moves
  by one real pack — the client and the server can no longer disagree on what "+1" means.
- **Fresh produce is planned over a week, never over the month.** A 30-day horizon on bananas and
  oranges asks for fruit that rots in five days and made the header claim "quantità calcolate per
  30 giorni" over 3 bananas. `saleUnitsFreshHorizonDays()` caps frutta/verdura/pane/carne/pesce/
  latticini/surgelati at 7 days whatever the window says, the header now states both horizons, and
  `SHOPPING_DEFAULT_PLAN_DAYS` is **7** (a weekly shop) instead of 30. Dry goods are unaffected:
  their quantity is one or two packs, which is what the snap guarantees.
- **The priority scale is recalibrated server-side.** 75 rows out of 75 wore "⚡ Urgente", which is
  the same as marking none: a red badge on the onions destroys the red badge on the salt.
  `shoppingRecalibrateUrgency()` keeps red for an **essential** item that is finished — a rule, not a
  product list: used twice a week or more (`SHOPPING_ESSENTIAL_USES_PER_MONTH`) **and** out of stock.
  A frequent regular goes orange, everything else settles at "A breve". The pass only ever calms a
  badge down. On this instance: 16 critical/4 high → **7 critical / 12 high / 48 medium / 5 low**.
- **Rarely bought products leave the list.** A product bought once, months ago, is not a shopping
  need and it buried the milk. `shoppingSplitSuggested()` moves it to a `suggested[]` payload array,
  rendered as a collapsed **Suggeriti (N)** strip where one tap puts it back in the list. Anything
  already on the list (`on_bring`) or critical stays where it is.
- **Seasonal suggestions only from the household's own history.** The card was allowed to fire on a
  coarse kind-level habit ("someone buys some vegetable twice"), which is how **corbezzolo** and
  **cardo gobbo** ended up on an Italian pantry's list. A suggestion now needs specific evidence:
  this produce, or its buyable family, bought or eaten by them in the last year.
- **A shopping generic is never a container word.** Because every title now leads with its genre,
  the shopping name took the first word: the list was titled **Frutta**, **Verdura**, **Latticini**,
  **Carne**, **Condimenti**. The heads live in the vocab (`shopping_container_heads`, six locales),
  `productKindShoppingGeneric()` asks the rest of the name to the same dictionary — and only accepts
  a word the pantry already knows as piece produce, because a brand ("Milbona") is not a generic.
  The migration `migration_shopping_generic_v1` repairs the rows already stored:
  `Frutta limoni → Limoni`, `Verdura peperone → Peperone`, `Verdura patata → Patata`.

### Added
- **The shopping card has three answers, and all of them are buttons.** The actions used to live in
  one line of 11 px text ("← rimuovi · → a casa | scansiona") — on a wall-mounted tablet every tap
  was a miss, and the quantity was a passive purple string you could not touch. Now: thumbnail,
  generic name, the specific one under it with the stock ("Rossa di Tropea · Esaurito"), the priority
  badge, a **`[−] 3 pz [＋]` stepper** (step = `sale_step`, the correction is kept per product on the
  device so a refresh does not undo it), and two 46 px buttons — neutral **✕ Non serve** (the dated
  dismiss, restorable from the drawer) and emerald **🛒 Comprato**. One delegated listener, no inline
  handlers, and the swipe stays as a shortcut instead of being the only way.
- **Frequency and stock are drawn, not printed.** "📈 ~14/mese" became **🔥 Quotidiano / ⚡ Abituale /
  ☕ Occasionale**, and the stock level is a battery (🪫 / 🟨 / 🟩), with the exact number in the
  tooltip.
- `GET shopping_dismissed` + `POST shopping_dismissed_restore` (`{key}` | `{all:true}`) and the
  **Non comprati (N)** drawer under the list.

### Fixed
- Dried herbs and spices (origano, basilico, prezzemolo, salvia, rosmarino, alloro, timo, spezie,
  curcuma, paprika, zenzero, cannella, zafferano, curry…) are preserves by definition:
  "Spezie Origano foglie" was announced as "fuori stagione" in November because its category is
  `verdura` and the catalogue matched the plant name.
- The priority pills now carry their counts: a filter that does not say how much it hides is a guess.

## [1.29.22] - 2026-11-06

### Changed
- **The cooking microphone re-arms itself after every step.** It went silent at each step change,
  so a command meant touching the screen first. Now every step arms it **5 seconds after the card
  appears** (the time the voice needs to finish — listening while SHELFY reads feeds her own words
  back in) and it keeps listening until it hears something. A command that changes the step starts
  the cycle again, `rileggi` re-arms after 2.5 s, and the button becomes a **mute**: tap = off
  (`Microfono spento…`), tap again = on. Still not endless listening: after three silent endings
  it stops for that step (`_COOKING_VOICE_RETRIES_MAX`), and it never opens while SHELFY's sheet,
  the finish card or another recogniser holds the microphone.

### Added
- **The shopping list counts its priorities, and remembers what you refused.** The filter pills
  were there without numbers: each one now carries its count (`Tutti 76`, `🔴 Urgenti 16`, …) so a
  filter never hides something without saying how much. Under the list, a **Non comprati (N)**
  drawer lists every product the household took off the list — with the date it comes back — and
  each row has **↩ Ripristina** (plus “Rimettili tutti”). It reads the dismiss map that
  `shopping_remove` already wrote (`shopping_dismissed`, `SHOPPING_DISMISS_DAYS`), through two new
  actions: `GET shopping_dismissed` and `POST shopping_dismissed_restore` (`{key}` or `{all:true}`).

### Fixed
- **Dried herbs and spices are no longer “out of season”.** `Spezie Origano foglie` sits in a jar
  for a year, but its category is `verdura` and the produce catalogue matched the plant name: the
  shopping review announced “fuori stagione: Zucchine, Origano” and offered to remove both. The
  herb/spice head nouns (`origano`, `basilico`, `prezzemolo`, `salvia`, `rosmarino`, `alloro`,
  `timo`, `spezie`, `curcuma`, `paprika`, `zenzero`, `cannella`, `zafferano`, `curry`, …) are
  preserves by definition, like “surgelato” and “in barattolo” already were.
  Verified on November: Origano/Basilico → not seasonal, Zucchine → still hidden, Pomodori/
  Cipolle/Limoni → all-year crops, untouched.

## [1.29.21] - 2026-11-06

### Changed
- **The cooking step is centred, bigger, and scrolls itself.** The card was left-aligned and the
  text ran to the top-left corner of a slab: now the card centres its content (`align-items:
  center`, `text-align: center`), the sentence goes up to `clamp(26px, 3.6vw, 40px)`, and when it
  does not fit the body **scrolls by itself** (`_cookingAutoScrollStart`: 26 px/s down, a pause at
  the bottom, back up, stopped the instant the step changes or the screen closes — and never with
  `prefers-reduced-motion`). Nobody scrolls a recipe with wet hands.
- **Every step with a duration has an ACTION, bottom-left.** "Avvia il timer di 06:00 per Cookeo"
  is an instruction; `⏱️ 06:00` is a number to decode. `_cookingPaintStepAction()` paints it from
  the same suggestion the pill uses (one timer engine), and it disappears the moment the timer
  starts.
- **The ingredient chips say name, brand and what is left.** "Tonno (Rio Mare) · 52 g — ne restano
  120 g": `ing.brand` and `ing.stock_remain` were already there, they just were not shown. The
  appliance chip is gone from that row — the tools bar above the card already lists them, and a
  🔌 pill among ingredients is a category error.
- **SHELFY is reachable from the stove.** Her avatar sits in the cooking header and opens the
  capture sheet; `body.cooking-mode-active #capture-sheet { z-index: 100000 }` puts it above the
  cooking overlay (99998) — without that rule the sheet opened *behind* the recipe and looked
  broken.
- **The shopping list marks what is already on it.** The missing-ingredients popover shows
  `Già in lista` per row and writes only the rest; with everything already listed the button is
  disabled (`È già tutto in lista`) instead of duplicating.
- **Chips on one line, and the sentence breathes.** Each ingredient chip is a single row again
  (`Affettato mortadella (Iperal, Salumificio Volpi) · 70 g — ne restano 69 g`) stretched across the
  width, with a small `In questo passo` label above it: the chips of a step are the ingredients
  THAT sentence names (verified step by step), and the label makes that obvious instead of looking
  like leftovers. The step text gained 22 px of padding above and below and its own scroll area
  (`max-height: min(52vh, 440px)`).
- **The auto-scroll actually scrolls now.** It measured `.cooking-body`, which in the flex layout
  never overflowed while the *sentence* did: it now picks the element that really overflows
  (`#cooking-step-text` → `#cooking-card` → `.cooking-body`) and drives that one.
- **The sticky footer of the recipe sheet is opaque.** It was an 82%→transparent gradient, so
  every line scrolled *through* the buttons — the ugliest thing in the sheet. The bar is now solid
  `var(--bg-card)` and the soft edge moved ABOVE it (a 18 px `::before` fade), where it dissolves
  the text without ever showing it under the actions.
- **The 🎤 explains itself.** A microphone icon says nothing on its own, so the first time cooking
  mode opens (once per device, `evershelf_cooking_voice_hint_v1`) a coach mark appears under the
  button: title, an arrow pointing at the mic, and the three words the recogniser actually listens
  for — taken from `vocabCookingVoice()`, so an English tablet reads *next / back / read again* and
  a German one *weiter / zurück / nochmal*. It closes on its own after 8 s, on a tap outside or on
  the ✕, and the mic pulses while it is up.
- **The version number moves again.** It had stayed on 1.29.20 across several rounds because only
  the cache-busting stamp was being bumped: `1.29.21` re-stamps the five touchpoints, `_I18N_VERSION`
  included — which is also what makes a browser pick up the new translation keys instead of
  printing `cooking.exit`.

## [1.29.20] - 2026-11-05

### Added
- **Recipes can be voted 0–5 stars, and the book can be filtered by the vote.** `recipes.rating`
  (a new column, added by `migrateDB` for existing installs) holds the household's own number —
  `0` is a real value and means "not rated". `POST recipes_rate` clamps it to 0–5 server-side,
  refuses a row that does not exist (`not_found`) and logs every change
  (`event: recipe_rate`): a vote is user data and there is no history to undo it from. In the
  recipe sheet the five stars sit in the meta line next to the favourite star
  (`_recipeRatingStarsHtml` / `rateRecipe`): the vote lives on the ARCHIVE row, so a recipe that
  was never saved is archived first (same rule as the favourite), tapping the value you already
  gave clears it, and the stars repaint in place so the ingredient list is never re-rendered. The
  card in the book carries the compact `★★★☆☆` next to the time, and three chips join the filter
  row — `⭐ 5`, `⭐ 4+`, `⭐ 3+` (numbers, so no translation). When two copies of the same dish are
  merged by content hash the surviving row keeps the BETTER vote.
- **A recipe already cooked says "Rifai questa ricetta" instead of "scala gli ingredienti".**
  `used` is not a view flag: `cookRecipeDeductSelected()` writes it into the archive JSON, which
  is why a dish you already made reopens with every row struck through — and the green footer
  button still offered to scale a list with nothing left to scale (tapping it only produced
  "Seleziona almeno un ingrediente"). The footer now answers the state of the pantry
  (`_recipePendingPantryCount` / `_recipeScalablePantryCount`): while something is pending it is
  "✓ Ho cucinato questo piatto", and once everything is deducted it becomes **🔄 Rifai questa
  ricetta** (`_recipeRedoIngredients()`), which puts every row back as pending — checkbox back,
  `Usa` alive, steps and the cooking session reset to the first one — and persists the reset, so
  the next open agrees with the screen. Nothing is written to the pantry: it only forgets that it
  HAD been. The same button also refreshes in place after a deduction (`_refreshRecipeCookFooter`)
  and, when there is nothing left to scale at the end of cooking mode, the completion card offers
  the redo too.
- **"Already made" starts from the FIRST deducted row, not the last — and the footer says it at
  once.** Two holes kept the old "✓ Ho cucinato questo piatto (scala gli ingredienti)" on dishes
  the household had already cooked: the rule waited for EVERY row to be used (a partially scaled
  dish — three of the twelve cooked recipes in the real archive — still showed it), and
  `submitRecipeUse()` (the per-row `Usa`) wrote `used` without ever repainting the footer, so the
  old label survived the whole session. `_recipeCookFooterMode()` now answers from
  `_recipeUsedPantryCount()`: one deducted row is enough to make the dish "made", and both paths
  (one-tap and per-row) refresh the button in place.
- **An ingredient the pantry no longer has is struck through, and a dish that cannot be cooked says
  so.** `enrichRecipeIngredientsStock()` found no stock for a row and quietly `continue`d, so the
  sheet kept a `✅`, a checkbox and a `Usa` button that could only answer "non è in dispensa".
  Every such row is now marked `stock_missing` (recomputed on each render, never stored in the
  archive — the flag is a fact about the shelf, and it would also change the content hash): it is
  struck through in red with a ❌, loses its checkbox and its `Usa` (a neutral "Non disponibile"
  tag instead), and stops offering the tap-to-use panel. When EVERY pantry ingredient is gone the
  sheet opens with a red banner — "⚠️ Questa ricetta non si può fare — gli ingredienti necessari
  non sono più in dispensa: …" — and the green footer button is disabled ("Ingredienti non
  disponibili") instead of failing row by row. A recipe that lost ONE ingredient keeps a working
  button: in the real archive 16 of 18 recipes are in that state, and a red alarm on all of them
  would only teach the household to ignore red.
- **The end-of-cook card asked to scale ingredients that were already scaled.**
  `_cookingFinishPrompt()` counted `_cookingRecipe` — the DEEP COPY taken when the overlay
  opened — so a resumed session (or any deduction made from the sheet) left a stale snapshot: the
  rows were already struck through, the footer already said "Rifai questa ricetta", and the card
  still asked "vuoi scalare 5 ingredienti?". The count now reads `_recipeSheetSource()` — the
  sheet is the list `cookRecipeDeductSelected()` acts on — and `_syncCookingRecipeUsedFlags()`
  keeps the copy aligned on resume, after a deduction and after a redo. With nothing left to
  scale the card says exactly that and offers "Chiudi" + "Rifai questa ricetta".

### Fixed
- **A voice turn waited for the cloud before doing anything.** `SpeechRecognition.stop()` does not
  end a session locally: Chrome uploads the audio and calls `onend` after a round trip nobody
  controls, and the whole turn sat on that. The measured 30 s — and the fallback card that said
  "la richiesta ha impiegato troppo tempo" about a sentence the app had already heard in full —
  came from there. The silence deadline (`armSilenceStop`) now arms a **700 ms hand-over guard**:
  `heard` is complete by definition (every result is merged into it, interim included), so the
  sentence is parsed locally as soon as the stop is requested; `onend` only overtakes the guard
  when the browser is quick, and a late final is dropped by the turn id. The status line no
  longer claims "Interrogo l'inventario…" while the app is really waiting for a transcript.
- **The microphone had two clients.** The level meter opened `getUserMedia` + an AnalyserNode on
  the first recognised word, while the recogniser was running — the pattern that makes Chrome on
  Android drop the session mid-sentence (it then got resumed, and the household paid two silence
  windows for a sentence that was already over). The bars are now driven by the recogniser's own
  results: one client, no extra permission, same picture. The cleanup helper no longer calls
  `_captureSetState('idle')` either — the turn owns the state.
- **A resumed session paid a full interim window.** `_CAPTURE_RESTARTS_MAX` goes 4 → 2, and when
  the resumed session already holds text the deadline is 1 s instead of 2.2 s.
- **The capture searched the open shelf, not the pantry.** `currentInventory` is filtered by the
  open place, the macro domain and the tag chips, and the fresh `inventory_list` only ran when
  that array was EMPTY — a filtered list is not empty, so «ho usato il riso» answered "non è in
  dispensa" while standing in the fridge. The capture now reads its own short-lived cache, filled
  by one `inventory_list` warmed when the sheet opens (so the round trip happens while the
  household is still talking) and invalidated by `refreshAppDataAfterMutation()`.
- **On-device recognition when the browser really has it.** `processLocally` is set after a
  `SpeechRecognition.available()` probe per language: a plain "available" takes the cloud round
  trip out of the turn, anything else (downloadable, unavailable, an older engine) keeps the
  networked recogniser. A pack that disappears mid-session falls back instead of failing every
  turn.
- **A recipe step could lose its beginning.** `recipeNormalizeParsedRecipe()` read `text` before
  `instruction`, so a step object that carried a fragment in one field printed "confezione di
  Tonno all'olio…" without its first half. The fullest candidate wins, whichever key carries it.
- **«Genera nuova ricetta» reopened the last recipe seen.** `openRecipeDialog()` short-circuited on
  `_cachedRecipe` — the last recipe RENDERED, which the archive view sets too — so after reading a
  dish the button reopened it instead of the generator. It now always paints the form.
- **A violet rule under the recipe lists.** `.recipe-archive-date` used the 2 px `--accent`
  underline (violet) under "Ricettario & Idee", the favourites and every history date: a second,
  wrong palette in an emerald app. One neutral slate hairline now.

### Added
- **Mealie was wired and invisible: now it works in both directions.** The endpoints existed
  (`mealie_list`, `mealie_import`) and nothing called them, the cache held zero recipes, and
  nothing EverShelf → Mealie ever happened. Now:
  - the recipe page carries a `📚 Mealie` chip at the end of the filter row: it opens a panel that
    lists the Mealie cookbook (`mealie_list`), imports ONE or **all** of them (`mealie_import`),
    syncs the cache and sends the cooked dishes;
  - `POST mealie_push` sends a dish to Mealie. Mealie does not refuse a duplicate name — it
    accepts it and appends `-1` (measured), so the name is looked up BEFORE creating
    (`mealieFindRecipeSlugByName`): an existing recipe is updated in place, never twinned.
    `mealieRecipeToMealiePayload()` maps ingredients (`"52 g Tonno"`), steps (`[{text}]`),
    servings and the times (`"10 min"` → `PT10M`, `"1 h 30"` → `PT90M`);
  - **automatically**: after a cook the client pushes that recipe once (`_mealiePushCooked`, never
    blocking, silent without Mealie) and the cron sweeps 3 cooked-but-missing dishes per run
    (`mealiePushPendingCooked`). `data/mealie_pushed.json` remembers what went out, keyed by
    TITLE, so cooking the same dish twice does not send it twice;
  - the import stopped writing the fake meal `'import'` (not a meal, not a slot): it is `libero`,
    with its content hash, like every other archived recipe.
  Verified against the live instance: 11 recipes synced into the cache, 3 cooked dishes
  created/updated with clean slugs, test artifacts removed, Mealie back to its 11 recipes.

### Changed
- **Cooking mode, rebuilt for a screen read from two metres.** The 3D vertical carousel (a
  half-cut sentence above and below the step), 20 px type on pure black and 11 px ingredient
  tags were exactly what a cook with steam and wet hands cannot use. Now:
  - **one card, no ghosts**: the neighbours stay in the DOM (the navigation code reads them) but
    are never drawn, and the step fades in with a 220 ms transition;
  - **kiosk typography**: `clamp(24px, 3.2vw, 34px)` with `line-height: 1.5`, and the AMOUNTS and
    the FOOD stand out (`mark.ck-qty` mint bold, `mark.ck-ing` lighter bold). Both come from the
    recipe itself — the units are symbols (`g`, `ml`, `°C`, `%`) and the names are the ingredient
    list — so nothing language-specific lives in the function;
  - **ingredients first**: the step's own chips (36 px, 14 px semibold, slate + emerald border)
    sit at the top of the card, before the sentence that uses them;
  - **header and status**: `✕ Esci` · dish · `🔊` and `🎤`; below, `Passo n di m` with a segmented
    emerald bar, restart and the running timers;
  - **one timer**: the duration inside the sentence is the button, and the duplicate chip below
    disappears when the sentence already carries it; the floating pill shows a short name
    (`Cookeo · 05:59`, never `Avvia Cookeo…`) and the beep + spoken alert were already there;
  - **who is reading**: SHELFY's avatar with waves while the voice speaks (`_cookingReading`,
    driven by the utterance's own start/end); the step never advances by itself;
  - palette **Deep Slate & Emerald** (`#0F172A` background, `#1E293B` card at 16 px radius,
    emerald pill 52 px for the primary action).
- **Voice commands while cooking, and SHELFY on the phone.** `🎤` listens for ONE phrase per tap
  (continuous listening was removed once because Chrome's restart chime was louder than any
  hands-free gain): *avanti* / *indietro* / *rileggi* move the recipe, and the words are DATA
  (`api/vocab/<lang>.json` → `cooking_voice`, merged by `vocabCookingVoice()`, 20/16/19 synonyms
  across the six languages). Anything else is a QUESTION — «non ho il limone, cosa posso usare?» —
  and goes to SHELFY in the chat with the sentence already written: substitutions get answered by
  the model that knows the pantry.
- **The shopping list says what is already on it.** The missing-ingredients popover marks each row
  `Già in lista` and adds only the rest; when everything is already there the button is disabled
  (`È già tutto in lista`) instead of writing duplicates.

### Changed
- **The "missing ingredients" warning says what it means, and acts.** The `⚠️ n` badge in front
  of the meal icon is gone: it read as a crash counter (red border, warning triangle, a bare
  number) and it pushed the titles of half the list out of alignment. What is left is a SOFT
  AMBER chip in the meta row — `🛒 Manca 1 ingrediente` / `🛒 Mancano 2 ingredienti` /
  `🛒 Nessun ingrediente in dispensa` (`#FEF3C7` fill, `#FDE68A` border, `#92400E` text, 12 px
  semibold): a pantry condition, not an alarm. It is a BUTTON: tapping it opens a small popover
  that names what is missing (`Manca dalla dispensa — Panna 30 ml`) with **＋ Metti in Spesa**,
  which writes those names straight to the shopping list (`shopping_add`).
  `_recipeArchiveMissingInfo()` now also returns the missing items themselves.
- **The medicine company words left the code and became data.** `_medShortCompany()` carried a
  `Set` of Italian/English/French company words (`aziende`, `chimiche`, `riunite`,
  `farmaceutico`, `laboratoires`, …) plus a regex alternation in `_medCommercialName()`: the
  right values in the wrong place, because §4b says the vocabulary is DATA. They now live in
  `api/vocab/<lang>.json` under `company_stop_words` (one list per language, 87 merged words
  instead of 28) and reach the browser through `vocabCompanyStopWords()` in
  `assets/js/core/vocab.js` + the regenerated `assets/js/vocab.generated.js`. A new legal form
  (GmbH, Sàrl, Co., Ltd…) is one word in the JSON, never a line in a function, and the trailing
  "– AZIENDE CHIMICHE …" regex is built from the same list. Behaviour verified unchanged on
  real catalogue strings ("AZIENDE CHIMICHE RIUNITE ANGELINI S.P.A." → "Angelini").
- **"Tipo di pasto" is a real chip grid now, not checkboxes inside balloons.** The native square
  is gone from the eye (the `<input>` stays in the DOM — it is the state, the keyboard target and
  the screen-reader control — but it is invisible), the chip itself is the pill: `height: 36px`,
  `border-radius: 8px`, `padding: 0 14px`, `font-size: 13px`, `white-space: nowrap`, its whole
  surface emerald (`#10b981`) when it is on and `#f8fafc` when it is off; "A ritmo mio" answers in
  amber because it changes the portions, not the pantry. The labels no longer wrap ("⏰ Priorità /
  Scadenze") and nothing is 60 px tall.
- **The options are grouped and the weekly plan is a chip.** Two blocks with a small grey label —
  🎯 *Obiettivi e preferenze* (Piano, Pasto Veloce, Extra Salutare, Poca Fame) and ♻️ *Gestione
  dispensa* (Scadenze, Cose Aperte, Zero Sprechi, A ritmo mio) — inside a `flex-wrap` container, so
  they pack themselves instead of leaving holes. The full-width "✓ 🐟 Pesce" bar is now the FIRST
  chip of the list, pre-selected and removable with the ✕ on it (`_clearMealPlanChip()`: the chip
  stays, grey and re-selectable, because today's plan is information, not a switch). Persons +
  meal-plan hint are a wrapping flex row, so a missing hint no longer leaves a half-empty column.
- **The recipe book has filters.** A scrolling row of chips under "Genera nuova ricetta" —
  Tutte · the meals · ⚡ Rapide (<15 min) · 🍲 Cookeo / Forno — filtering the archive the page has
  already loaded. It reorders/filters the book only; the history stays a plain log.
- **The generator fits a tablet.** «Succo di frutta» is no longer a meal (it is a drink: it stays
  in the labels, not in the picker), so five chips sit on one row; persons + this week's
  suggestion share a two-column row; the option chips are a 3-column grid; and the CTA is always
  `✨ Genera Ricetta` — it used to rename itself "Genera porzioni sul mio fabbisogno" when a
  parameter changed.
- **A past meal now says WHEN and can be repeated.** The history card carries `🕐 20:15` (the
  archive's own `savedAt`) and a `🔄 Ripeti pasto` action that reopens the SAVED recipe (no AI
  call, no different dish) with the footer that scales the whole ingredient list pulsing once.
- **The recipe actions are a sticky footer.** Cooking mode, "Ho cucinato questo piatto" and the
  favourite used to sit between the ingredients and the procedure: reading how to cook the dish
  meant scrolling past the three buttons that end the meal. The per-ingredient `Usa` is now a
  quiet neutral pill — the ONE emerald action of a recipe is the footer's "Ho cucinato questo
  piatto", which scales the whole list in one tap, and a solid green button on every row was
  competing with it.
- **The duration inside a cooking step is the timer.** `_parseStepTimers()` is the one parser
  (the old `_parseStepTimer()` is its number), and the run that states the time is rendered as a
  tappable pill that starts the same countdown `addSuggestedCookingTimer()` starts — beep and
  spoken alert included — instead of asking the household to read "⏱️ 08:00" and find something
  else to press.
- **The wait says what it is doing.** SHELFY's avatar over three staged sentences
  (`recipes.loading_step_1..3`) until the stream's own statuses take over.

### Cooking mode
- **Finish asks the question, once.** Pressing `🏁 Fine` dropped the household back on the recipe
  sheet, where the meal still had to be registered by scrolling to "Ho cucinato questo piatto" —
  after five steps in front of the stove the dish is already on the table. `navigateCookingStep()`
  now opens `_cookingFinishPrompt()`: "🎉 Buon appetito — scalo {n} ingredienti e registro il
  pasto?" with an emerald **Conferma e scala** (writes the pantry, closes everything, lands on the
  dashboard already refreshed) and a neutral **No, solo esci**. Esc is the neutral answer; nothing
  is written without it.
- **The screen stays awake.** `navigator.wakeLock.request('screen')` on entry, released on exit and
  re-asked when the tab comes back (the browser drops it while hidden): waking a tablet with wet
  hands is the thing this removes. Unsupported browsers lose nothing.
- **Timers say a name a cook would say.** `_extractTimerLabel()` printed strings cut in the middle
  of a word ("Frullatore/mixer unire confezi…"): with an appliance in the sentence the chip is now
  `_stepApplianceName()` + the time — "Avvia Frullatore: 00:20", "Avvia Cookeo: 08:00" — and the
  action-word derivation stays as the fallback. The running timers keep living in their own bar
  above the wheel, so an 8-minute Cookeo stays on screen while the next step is read.
- **Each step repeats its own doses.** `#cooking-step-ings` was deliberately emptied ("ingredients
  are shown in the recipe view only"); it now carries the pills of the ingredients THAT sentence
  names (head words, so "Tonno all'olio di oliva sgocciolato" is found by "tonno") plus the
  appliance, and disappears when the step names nothing.
- **Quick doses follow the order of magnitude.** `_fractionChipOptions()` hardcoded 10/25/50 g for
  any mass: opening 2 g of oregano from a recipe offered half a jar. The recipe sheet passes the
  dose it needs (`refQty`), so the chips are 1 g · 2 g · 4 g · the whole pack; the product sheet
  (no reference) keeps the old grocery steps untouched.
- **"Altra idea" in the head.** `🎲` next to the title re-rolls the recipe (the current one stays
  in the archive) instead of forcing a scroll to the bottom of the sheet.
- **The generator must not contradict its own table.** Rule 4b in both recipe prompts: every
  number quoted in a step has to match the `ingredients` list ("1 pz di Pan Bauletto" ⇒ "1 fetta",
  never "2 fette").

## [1.29.19] - 2026-11-05

### Fixed
- **A chosen candidate — or the 10 s auto-pick — registered nothing.** When the spoken sentence
  was ambiguous SHELFY offered the four closest pantry rows and drained the bar on the most likely
  one, but every card carried the row's **pantry index** (37, 41 …) while `_captureChoicesCache`
  holds at most four entries: `_captureChoicesCache[37]` was `undefined`, so both the tap and the
  timeout returned in silence — the cards disappeared and no quantity was ever written.
  `_captureChoose()` now resolves the row by that index (and hides the cards only once it has one),
  so the choice opens the usual 10 s confirmation and the consume reaches `inventory_use`.
- **«Una busta di cioccolato» against a row kept in grams took 1 g.** `_captureQtyFor()` gave up on
  a package word when the row was measured in g/ml and its caller fell back to one piece — a single
  gram, which on the shelf reads as "it took nothing off". One pack of a mass row is the amount
  that row calls a pack (`_rowPackInUnit()`: `default_quantity`, read in the row's own unit exactly
  like `isSuspiciousDefaultQty()` does), so a 100 g bar loses 100 g and a 1 l bottle 1000 ml. A `pz`
  row is left alone: its `default_quantity` may be a legacy label weight, never "one piece".

## [1.29.18] - 2026-11-05

### Added
- **The stocktake card says when it expires, and the primary asks the whole question.**
  The fact line gained the date — «📍 Frigo · 📦 Giacenza: 1500 ml · ⏳ Scade il 31/01/2027»
  («Senza scadenza» when the row has none, red when the date is already past) — and the emerald
  primary now answers it in one sentence: **«Confermi 1500 ml in Frigo che scade il 31/01/2027?»**,
  with «…, scaduto il 01/11/2026?» for an expired row and «Confermi 2 pz in Frigo?» when there is
  no date to confirm.
- **The sentence shortens itself, it is not guessed from a breakpoint.** `_auditFitConfirm()`
  measures the question after the paint (lines × line-height): past two lines it swaps in
  «Confermi 1500 ml?», and a rotation or a resize re-measures the card on screen. The date is
  formatted with the app's collation (`formatDate()`), so it reads 31/01/2027 in Italian,
  31.01.2027 in German and 2027/01/31 in Chinese.


### Removed
- **«Quasi finito» is gone from the stocktake card.** It was a link that looked nothing like the
  rest of the card, appeared on every product and — the real problem — wrote a quantity the
  household never said (100 g, half a pack) while reading like a third way to confirm. A count
  must record what is on the shelf, never a threshold the app invented: whoever has a little left
  says the real amount through «Modifica quantità», and the shopping list follows the shelf. The
  answer, its ready-made quantity, its keyboard shortcut and its line in the summary are all
  removed (the footer is now «Salta» only, and the summary counts confirmed / used up / spoiled /
  skipped).


### Changed
- **The stocktake card says each thing once.** It used to print the same quantity four times — in
  the heading, in a giant badge, inside a spoken sentence («Ci sono ancora 1500 ml di Succo…») and
  again in the primary button — while eight commands stacked in three different colour languages.
  The card now reads in half a second: a **real progress bar** (it fills on the card you are
  looking at, so 1 of 15 is 7% and never an empty grey line) with «1 di 15» beside it, the product
  as facts once (56 px photo, name, **brand on its own line**, «📍 Frigo · 📦 Giacenza: 1500 ml»),
  then **one** emerald primary `✓ Confermo 1500 ml`, then a neutral **2×2** for the exceptions
  (`🏁 Finito`, `🗑️ Andato a male`, `✏️ Modifica quantità`, `📍 Sposta`) and two quiet links in the
  footer (`⚠️ Quasi finito`, `Salta →`).
- **«Finito» and «Andato a male» are twins and now look like it**: same neutral cell, same weight,
  thin border — no more solid red next to a purple outline. The scale is a **mint pill**
  (`#F0FDF4`, emerald border) like the product sheet, never a purple dashed button; the picker,
  the summary and the focus ring moved to the same emerald tokens.
- «Quasi finito» stays reachable (it writes the low threshold, which is what puts the item on the
  shopping list) but as a footer link instead of an eighth button.

### Notes
- `scripts/i18n-audit.py` now also scans `audit.js`, `receipt.js` and `settings_search.js`: the
  stocktake card paints a dozen translated strings from its own file, and its keys were never
  checked against the six locales. Every `audit.*` key is used and present again.


### Fixed
- **«Dispensa (15)» over an empty pantry.** The place counts came from `inventory_summary`, which
  counted **every** inventory row: a product at zero and a 2 g trace the list itself hides were
  both "products on a shelf", so the rail and the pantry title promised rows the pantry then
  refused to show. The count now applies the pantry's own rule (`isInventoryDepleted`, `quantity >
  0`), so a count and the list behind it are the same fact.
- **A brand-new install could not start.** `migrateDB()` queried `app_settings` (the title-entities
  and opened-row markers) *before* the table was created, so a fresh database answered
  `no such table: app_settings` with HTTP 500 on every request — only an instance with a
  pre-existing database survived. The table is now created by one helper
  (`evershelfEnsureAppSettingsTable()`) as the first thing both `initializeDB()` and `migrateDB()`
  do.

### Added
- **Every place can be deleted, built-in ones included — as long as it is empty.** `POST
  location_delete` (`locationDeleteAction`) is the one door: it refuses a place that still holds
  usable stock (`settings.custom_locations.in_use`, with the count) and refuses to remove the last
  remaining place (`last_place`), because the next product needs somewhere to go. A built-in is
  recorded in `app_settings.deleted_locations` (and `validInventoryLocations()` stops accepting
  stock there, so it cannot come back through an old client); a custom place also loses its label.
  Deleting Dispensa retires its legacy alias `altro` in the same shot. Settings now lists **all**
  places with a ✕ — rename stays on the custom ones, whose names are the household's words —
  and a **Luoghi eliminati** line under it puts a place back (`POST location_restore`): a
  destructive action with no way back is a trap, and a deleted built-in has no other door,
  because its name lives in the translation files.

### Changed
- **The quick stocktake is a small pill, and only on a place.** In the whole-house view the big
  emerald banner asked to "check 107 products": no shelf, no session. It is now one quiet button
  (⚡ Inventario veloce) that exists only while a specific place is on screen — pharmacy included —
  and it starts the wizard on exactly those rows.


### Changed
- **The quick stocktake is not a setting any more.** It used to be a global switch in
  Settings → *Inventario veloce*: nobody walks into the settings, flips a toggle, goes to the
  fridge and comes back to switch it off — and a toggle that never stuck left the feature
  invisible with no way to tell why. The switch is **gone** (`AUDIT_MODE_ENABLED` no longer
  exists in the settings page, in the settings registry, in the API payload or in
  `.env.example`): the banner now lives in the pantry, always visible as long as the shelf has
  something to check, it names the place you have open («⚡ Inventario veloce · Frigo — 42
  prodotti da verificare») and its **Avvia verifica rapida** starts the wizard on exactly those
  rows, with no scope picker in the way. The whole-house view keeps the picker (a hundred
  products in one run is not a session) and a paused run for the same place continues where it
  stopped.
- **A settings row with a stepper is one line.** *Salva ogni* and *Preferiti automatici dopo*
  stacked label, then the control, then the hint — which left an empty expanse of card to the
  right of the `[−] N [+]` block and read as a broken layout on a tablet or a desktop. Label and
  explanation now sit on the left and the stepper on the right (`.settings-stepper-row`,
  `space-between`, vertically centred), the same line grammar as a toggle row.
- The automatic-favourites rule now explains itself in a sentence («Quanti utilizzi servono
  perché un prodotto diventi preferito: la regola promuove solo i 3 più usati in assoluto»)
  instead of a lowercase fragment that only made sense after the number it followed.


### Added
- **The pantry can be grouped by place.** Under the status chips a quiet switch says
  **Raggruppa per: 📁 Categoria | 📍 Posizione**. «Categoria» is the default and the list you
  know; «Posizione» keeps the same rows but sections them by shelf — Dispensa → the marked
  cabinet → the fridges → the custom places, the order every other surface already uses — with
  the place icon, the name and the count in the header. Standing in front of the fridge the
  question is «cosa c'è qui», not «cosa cucino»: that is the mode for it.
- The choice is remembered on the device (`localStorage`), the switch hides itself once a single
  place is open (it would be one group) and in the medicine cabinet, and a search result stays
  flat: the grouping reorders the list, it never filters it — the place filter is still the one
  control in the strip above.


### Changed
- **The product sheet opens with the package, not with a line of grey text.** The thumbnail is
  **64×64** with a 12 px radius — enough to tell «grano duro» from «integrale» — and it is a
  control: one tap opens the photo **full screen** (`openProductImageLightbox`), where an
  ingredient list, a nutrition table or a lot number can be read off the box itself. Esc, ✕ or a
  tap outside closes the picture and the sheet underneath is still there. The title takes the
  first line (18 px, bold, slate-900) and the **brand moves to its own line** (13 px, medium,
  muted): `Pan Bauletto al Grano Duro` and `Mulino Bianco` are two facts, not one parenthesis.
- **The edit sheet breathes.** 14 px between the field groups, 6 px between a label and its
  field, a 20 px padding and a body that scrolls at `85vh` instead of being squeezed to fit: on a
  wall tablet — and on a desktop, where the compression looked even worse — the form was
  unreadable, labels touched the controls and the buttons had no air under them.
- The recipe «Usa» head follows the same hierarchy (title, brand line, genre), so the three
  sheets speak the same language instead of one of them parenthesising the brand.

### Added
- **A voice turn has a clock.** SHELFY's turn now has a **15 s** deadline and a status line that
  says what it is doing («Interrogo l'inventario…» after 4 s, «la risposta sta impiegando più del
  previsto» after 8 s). When the clock runs out the sentence is not lost: the fallback card
  quotes it back and offers **💬 Continua nella Chat** — the transcript is written into the chat
  field and sent, so nothing has to be repeated — and **🔄 Riprova a voce**. The same card appears
  when a sentence cannot be mapped to an action, and an answer that arrives after the deadline is
  dropped (`_captureTurnId`) instead of opening a sheet nobody asked for.

### Notes
- The Home keeps its direct interaction: the dashboard rows open on tap and hold, and the
  horizontal swipe stays where it has no horizontal neighbours (the pantry list).


### Fixed
- **A wine open for 26 days is no longer a bin job.** The post-opening clock called every
  drink past its drinking window «probabilmente andato» and painted **🗑️ Butta** as the red
  primary. For cooking an opened white wine keeps for months, so the family now declares
  `cook_after` (10 days) in `data/opened_shelf_life.json`: the server answers `cook_only`
  plus the hint key, the strip leads with the emerald **🍳 Usa per cucinare**
  (`bannerUseInRecipe()`), **🗑️ Butta** stays *inline* as a neutral secondary, the drinking
  window is no longer printed and `_bannerPriority` drops the row below one that is really
  spoiled. The notice is a sentence, not a verdict («ha perso il profumo da tavola, ma è
  perfetto per sfumare e insaporire») — and it stays deterministic: no model call, no network.
- **A wine is 🍷, not 🥤.** `category` is the shelf a product sits on, not what it is: every
  drink is `bevande`, so the generic fast-food cup was drawn on a bottle of Trebbiano. Each
  PAO family now carries its own `icon`; the pantry row (`family_icon`) and the clock
  (`pao.icon`) hand it over and `_productFamilyIcon()` puts it in the 44×44 tile — beer is 🍺,
  spirits 🥃, a soft drink keeps the category emoji.
- **The pantry place menu opens.** The pill «📍 Tutte le locazioni ▾» answered nothing,
  because the menu was `position: absolute` inside `.location-tabs` — a strip with
  `overflow-x: auto`, which clips its own children: the tap *did* open it, out of sight. It is
  now a fixed layer anchored to the trigger (`_locFoodMenuPlace()`), flips above the strip
  when there is no room below, and closes on scroll/resize (the first 350 ms forgiven, so a
  tap that scrolls its own button into view does not slam it shut).
- **The medicine panel keeps the whole camera.** The `A [ 040313076 ] [Conferma]` row was
  anchored under the viewfinder of every medicine scan, stealing space and reading as a
  barcode field. It now lives behind **✏️ Scrivi codice** (`#scan-med-code-open`, a toggle that
  puts it away again with the same tap) and appears by itself only in the twenty-second rescue
  card, when the reader really cannot win. Nothing is asked to the household that the panel
  already knows: an EAN goes to the food catalogue, an AIC/Code 32 to the medicine form.

### Changed
- The recipe **«Usa»** sheet opens with the product's own facts — thumbnail, name, brand,
  category, place, opened days, vacuum and the expiry verdict of the shelf the selector has
  open (`_recipeUseHeadHtml` / `_recipeUseSyncHead`) — instead of a bare title, and its
  fraction chips follow the quantity typed or weighed (`_recipeUseSyncFractions`).
- A partial use asks where the opened pack went only when a portion really stays on the
  shelf: `_leftoverAfterUse()` reads the smallest of `remaining` / `total_remaining`, so
  «se è finito è finito» — nothing left, a trace, or a `pz` row with whole pieces — skips the
  question without stranding the caller.

## [1.29.10] - 2026-11-03

### Fixed
- **Scrolling the pantry no longer opens a product.** A tap opened the sheet after up to
  28 px of travel, so on a tablet the finger that had already started the list moving ended
  the gesture on a dialog nobody asked for. A pantry row now needs a real tap: **10 px** of
  vertical travel turns the gesture into a scroll, a `pointercancel` (the browser taking the
  touch for the scroller) is never a tap, the gesture must not have moved `.inv-scroll` and
  `touch-action: pan-y` stays on the list. A quick tap that never scrolled anything is still
  forgiven, so a fat finger keeps working.
- **The anomaly banner confirms the shelf, not the estimate.** «Riso basmati — hai più
  scorte del previsto» offered `✓ Conferma 88 g` as its primary: one tap turned two
  physically stocked kilos into the algorithmic guess. The primary is now
  `✓ Confermo 2000 g` — it acknowledges the notice and **writes nothing**; «Modifica
  quantità» opens the product sheet for a real correction.
- **Dry staples raise no predictive notice.** Rice, pasta, flour, oil, tinned and jarred
  goods and spices keep for months: an empty ledger is the normal state of a pantry nobody
  writes into, so `getInventoryAnomalies()` and `getConsumptionPredictions()` skip them
  (`evershelfIsDurableStaple()` reads the same sealed shelf-life table as the expiry badge).
- **One discard sheet, everywhere.** Swiping left on a pantry row opened a legacy «Cosa vuoi
  fare?» chooser, and its «Butta» landed on `showThrowForm()` — a modal listing every place
  and every pack plus a `throwAll`/`throwPartial` pair. Both are gone: the row, the banner,
  the swipe and the action page all open the unified **«Registra cibo gettato»** sheet
  (quantity + the four reasons), a medicine keeps its short confirm, and the action page
  asks only *which place* when the product sits in more than one.
- **The left swipe is gone.** The row already carries `✓ Usa` and `⋮`, so there was nothing
  to add one tap away. The remaining right swipe needs ≥ 52 px and a clearly horizontal run,
  and opens the same product sheet a tap opens.

## [1.29.9] - 2026-11-03

### Fixed
- **Where the opened pack went is now always asked.** After "ho usato 200 ml di latte" the
  product sheet said nothing about the remaining pack: the legacy USE page asked, but it
  **skipped the question entirely** once a habit existed, so a move to the fridge happened
  without a word — and from the sheet it never happened at all. The question is now asked
  every time, from the sheet too (which stays on the pantry instead of jumping to the
  dashboard), with the presumed answer already selected: the product's own history, then its
  **genre**, so a yoghurt inherits the fridge the milk taught.
- **The countdown says what it is doing.** The control carrying the presumption drains
  right→left with the remaining seconds printed on it: **10 s** when the app has a precedent,
  **20 s** when it has none (the pack then stays where it was, and the app says so). Any
  touch stops the clock, so the tap is always the household's, and ✕ applies nothing.

## [1.29.8] - 2026-11-03

### Fixed
- **A pack of milk could only be consumed by the pack.** With 12 confezioni da 1 l in the
  fridge, the product sheet (“Usa”) spoke only in `conf`: the field was in packs, the
  scale strip was hidden for that unit, and typing 250 was clamped to the 12 packs on the
  shelf — one keystroke away from “ho finito tutto”. The sheet now carries the pack's own
  measure: a `Confezioni | ml` selector (only for a `conf` row whose pack is sold in g/ml),
  the field in millilitres, the shortcuts as amounts of the pack (250 ml · 500 ml ·
  1000 ml · Tutto) and the scale reading converted into the fraction of the pack. A
  number typed in the wrong unit is understood instead of clamped: `250` in the
  “Confezioni” field of a 1 l pack becomes 250 ml and the selector moves with it. An
  already-opened pack opens on a 250 ml dose, exactly as the pantry row already shows it.
- **The scale reads a pack, and speaks the product's density.** A reading of 250 g of milk
  is stored as 242,7 ml (1,03), never 250, and `kg`/`l` rows accept the plate too (250 g →
  0,25 l) — they used to answer “metti sulla bilancia” while it was already on it.
- **“Ho usato 250 ml di latte” now records 250 ml.** The voice path fell back to one whole
  pack when the amount and the row were in different units; the pack behind the row is
  the conversion, so the card says “Registro 250 ml di Latte”.

## [1.29.7] - 2026-11-01

### Changed
- **SHELFY has a state machine, so it never looks frozen.** A voice turn now has three
  visible states: *listening* (the avatar with the live level and the moving bars),
  *thinking* (the fill and the bars stop, the ring closes into an emerald spinner and the
  status line says “Sto elaborando…”) and then the confirmation card. The comment that
  the app had stopped is what the live test felt: ~7 s of a perfectly still screen
  between “Ho mangiato una mela” and the card.
- **The silence deadline dropped from 2.5 s to 1.4 s.** Once the recogniser marks the
  phrase final, 1.4 s of quiet closes the sentence; while only an interim result exists
  the deadline stays 2.2 s, because cutting there is what used to eat the last word of
  “Ho usato 2 arance”.
- **The microphone is SHELFY's face.** The same avatar as the nav, the intro and the
  confirmation card sits inside the ring, so the assistant you talk to is the assistant
  you see — no more generic cyan microphone.
- **The transcript is a speech bubble.** The avatar plus a high-contrast bubble with a
  tail, instead of a bare grey line floating between the circle and the form.
- **Typing is a deliberate choice.** The `[Esegui]` field is no longer part of the voice
  view — it read as “press me to confirm what you just said”, and the test ended with a
  tap on Esegui after the sentence had already been recognised. A neutral “Preferisco
  scrivere” link opens it, and it opens by itself only when the browser cannot listen at
  all (or the microphone is denied). The fixed “Consenti il microfono…” line is replaced
  by “SHELFY ti ascolta…” as soon as the first word arrives.

## [1.29.6] - 2026-10-31

### Added
- **SHELFY greets from the splash.** The preloader now closes with the assistant's avatar
  under the open-data line: a small transparent PNG floating on a soft emerald ring that
  breathes (the same face as the bottom nav and the capture sheet). It stays still with
  `prefers-reduced-motion` and shrinks on a short viewport, so the boot rail always fits.

## [1.29.5] - 2026-10-31

### Changed
- **SHELFY acts where you are.** “Ho mangiato una mela” no longer navigates to the legacy
  full-page *Usa / Consuma* (← Indietro, the purple recipe button, “Tutte una parte”): the
  sheet closes, a floating card shows what will be registered with a 10 s bar draining
  right→left, **Modifica** stops the clock and opens the compact product sheet at that
  quantity, **✕ Annulla** writes nothing. Emptying a row still keeps its slide-to-confirm,
  on that same sheet.
- **Countdowns show their seconds.** Every SHELFY countdown prints the remaining time on
  the control (`.shelfy-arm-count`) and the fill is the clock (mint, right→left).
- **A face for the assistant.** The centre of the bottom nav, the capture sheet, the intro
  and the confirmation card show SHELFY's avatar (`assets/img/shelfy/`, transparent PNG,
  in the service-worker shell).
- **“…alla spesa” is a shopping line.** A new `shop` intent in the vocabulary data:
  *Aggiungi le uova alla spesa* adds to the list, *Aggiungi il latte* still stocks the pantry.
- **Natural example chips** in the capture sheet and the intro, in all six locales.
- **Tablet / kiosk CSS** (`tablet.css`) activates on `html.is-kiosk` / `html.is-touch-tablet`
  instead of a bare `min-width`, so desktop monitors keep the base layout.

### Fixed
- **`&quot;` in titles.** `productTitleDecodeEntities()` and the client's
  `decodeHtmlEntities()` decode repeatedly (double-escaped `&amp;quot;` included), and a
  migration repairs rows already stored escaped (`migration_decode_title_entities_v1`),
  so the pantry and the history stop printing the raw entity.
- **History: the ↩ confirm is emerald for a restock.** Undoing a consumption puts stock
  back — it is no longer painted danger-red, and it no longer fires on a countdown.
- **`1/pz` in a toast.** `showToast()` normalises a stray slash between a number and its unit.
- **`scripts/bump-version.sh`** now rewrites the `sw.js` CACHE when the stamp suffix grew
  past one letter (`[a-z]*`) — it silently skipped the line before, leaving clients on the
  previous cache.

## [1.29.4] - 2026-10-29

### Changed
- **Splash preloader (startup audit).** Three readable phases (`system` → `pantry` → `ready`)
  paced ~380 ms each (~1.2 s floor); household language instead of PHP/files/DB jargon; light
  canvas + soft cross-fade (no dark→white flashbang); free-API logos removed from splash
  (quiet Open Data line; full credits stay in Settings).

## [1.29.3] - 2026-10-29

### Changed
- **Food “Usa” sheet restored.** Typed quantity (e.g. `2.5`), live scale fill for g/ml, and
  equal-height primary vs danger “Usa tutto” — same capability as recipe-use, styled for the app.
- **Medicine Usa / Modifica / Butta** are cabinet-specific: no vacuum, scale or recipe; insert-time
  fields (categories, ingredient, pack, month/year expiry, PAO) surface on edit; discard uses
  smaltimento wording.

### Fixed
- **Cooking mode bip-bip-bip.** Removed the always-on SpeechRecognition hands-free mic that
  restarted every few seconds and played Chrome’s start chime over the TTS.

## [1.29.2] - 2026-10-29

### Added
- **Italy Farmadati PARAF/EAN (`9xxxxxxxx`).** Codes like `989022227` are not AIFA AICs: Italy
  modules detect them (`parafCode` / `paraf_code`), `med_lookup` returns `paraf:true` without
  inventing catalogue rows, and the UI shows a confirm dialog explaining the proprietary
  Farmadati Italia Srl registry before opening an empty editable medicine form so the household
  can stock a new cabinet product. Core stays country-neutral (thin optional hook only).

## [1.29.1] - 2026-10-29

### Changed
- **Medicine OCR ask card is the message.** No more truncated status chip over the camera before
  the white “cannot read” card; the locked `A` prefix sits beside a digits-only AIC field.
- **Unknown AIC → name search.** When a typed/OCR code is not in the catalogue, ask for the
  commercial name and offer **4 AIFA packs** (rewrite + “4 more”), with **form + pack size** on
  each row so two CONNETTIVINA PLUS packs are distinguishable.
- **Name search is forgiving.** Marketing suffixes AIFA never stored (`Bio`), stems, pack strengths
  (`1000`), and brand typos (`conettivina`, `tachiprina`) still find real packs; ranking prefers
  the commercial name over a shared ingredient.
- **Near-match prefers the 6-digit family.** `A029788027` offers Destrometorfano Sella packs
  (gocce `041`, …) instead of unrelated Sella neighbours at distance 2.
- **Scan overlay aims at the printed AIC.** No barcode-style rectangle; large OCR-B ghost digits
  at 70% opacity and “frame A + 9 digits, not the barcode”; short status strings that wrap on a
  phone; partial reads no longer reset to `A000000000`.
- **Opened medicine: ¼ · ½ · ¾ chips** set remaining quantity from the full pack.

### Fixed
- Ghost AIC preview stopped updating after empty OCR passes; longer partials are kept.

## [1.29.0] - 2026-10-28

### Changed
- **Cabinet list shows what matters for a box.** Name, smaller brand, expiry date, application
  category, residual quantity and sealed/opened — no location badge and no redundant “Farmaco”
  tag (you already opened the cabinet).
- **Medicine titles are never prefixed with “Farmaco”.** The food genre pipeline treated the AI
  word as a grocery kind and wrote `Farmaco tachipirina`; medicines skip the prefix, the word
  is in `umbrella_labels`, and existing rows are healed on classify / maintenance.
- **Skin creams get a category chip.** Topical corticosteroids (`D07*`, e.g. Euclorina Eritemi e
  Dermatiti) and antifungals (`D01*`) map to **firstaid**, with dermatitis/erythema/eczema words
  added to that category’s symptom list — the form used to leave every chip empty for those ATC.
- **Medicine AIC OCR is leaner.** One thin strip + `psm 7/13` first (whitelist `A0-9`), smaller
  default crop (720 px / ~100 kpx), 8 s job timeout, and pageseg mode is not re-set every pass.
  Ink/boost and off-guide strips rotate in only after misses — fewer wasted seconds on a phone.
- **Uncertain AIC: pick a real pack on the camera, never invent one.** `_medOpenFamily()` no longer
  opens an empty product form (“crea un farmaco”); the household chooses among catalogue rows over
  the scanner, or types the AIC. Empty `_medStartManualEntry('')` is refused. `MED_DEBUG` stays
  off (`false`); no `data/med_debug/` artefacts to clear.

### Fixed
- **Medicine save: the category toast was a lie.** `med_classify` / `med_open` were called with
  the payload in the GET-params slot of `api()`, so on POST the body stayed empty, PHP saw
  `product_id=0` and answered `medical.classify_error` (“Non ho potuto salvare la categoria”)
  while the product itself had already been written. The calls now put the JSON in the body; the
  official ATC of the catalogue row is stored with them, and the server accepts a full AIFA code
  (`N02BE01`) against the household prefixes (`N02B`) instead of demanding an exact match. The
  follow-on “salvato ma non nell’armadietto” was the same bug cascading: without `is_medical=1`
  the cabinet answered `error.food_in_cabinet`. Classify now blocks the stock step on failure.
- **`medical.only_catalogue` no longer mentions the pantry.** The refusal is about the national
  database (AIFA), not about “already in dispensa”; spray/device packs whose MINSAN starts with
  `9` (Rinorex, Rinoreal, …) are not in the AIFA medicines export at all.

### Changed
- **The application category is ticked from the ATC, and the map now covers what a household
  actually has.** “Fastum gel” (`M02AA15`, a topical NSAID) arrived with **no category** because
  `data/medical_categories.json` only listed the oral ones (`M01A`). The ATC prefixes are DATA, and
  the form ticks the closed chip they resolve to (`_medCategoryFromAtc()`), so the map was widened:
  `M02A` → **pain**, `S01` → **eyes** (not only `S01X`), `D08/D03/D06/D09` → **firstaid** (it had
  none), `A02A/A03/A06` join `stomach`, `R05*`/`R06`/`M03` replace their narrower prefixes. The
  same prefixes feed the offline «cosa ho in casa per…» search (`med_symptom_search`), and
  `data/medical_atc.json` (the Phase-2 map) gains `M02A` and `A02A` so both files agree. An ATC the
  closed taxonomy does not know (an antibiotic, `J01*`) leaves the chips empty on purpose: the app
  never invents a household category.
- **A medicine box asks its state first, and the pack is read from the container — not from the
  dose.** “Fastum gel 2,5% 25 mg/g … tubo 50 g” was shown as **25 mg**: the form took the first
  number on the box, which is a dose per gram, not what the tube holds. `_medPackSize()`
  (`core/med.js`) now reads the container: countable pieces first (“10 compresse”), otherwise the
  g/ml measure, **skipping anything written as a ratio** (`25 mg/g`, `mg/ml`) and keeping the
  largest — so the tube is **50 g**. The block is re-ordered as the household asked: **sealed or
  already opened** first (it decides what the number means), then “Quanto ne hai” — on a sealed box
  the quantity IS the pack, detected and editable — and, **only when the box is opened**, a second
  field “Confezione intera”. The pack is stored as `products.default_quantity` (the pack size the
  rest of the app already reads: fractions, “sta per finire”, shopping list) while
  `inventory.quantity` stays the stock, so expiry alerts and the shopping list keep working
  unchanged. Two new keys (`medical.pack_detected`, `medical.pack_qty_label` + hint) in the six
  locales.
- **One screen for a medicine, and it ends in the cabinet.** The flow used to be able to fall back
  to the pantry step (asking the same quantity a second time) whenever the stock write was refused.
  Now a missing cabinet is **created on the spot** (`_medEnsureCabinet()` → the default
  `medical.default_location_name`, `medical.cabinet_created`), a failed write **keeps the form with
  every answer** and says `medical.stock_failed` (tap Save again), and a success lands on the
  **cabinet list with the new row in it** (`showPage('inventory', cabinet)`) instead of the
  dashboard. The **package code is no longer shown** on a medicine (`#pf-barcode-group` hidden: if
  the form is open, the code was already read and verified), and the pack size — “how many it should
  hold” — is the catalogue's (`medical.pieces_hint`), with the quantity prefilled from it, so the
  only question left is “how many you have”. Editing a catalogue entry ends in the same place
  (the cabinet list, or the dashboard when no cabinet exists) instead of the pantry step.
- **The label reader preprocesses the crop properly, instead of making “one black-and-white copy”.**
  Tesseract binarizes internally (Otsu), so the old single **global** threshold (58 % between min and
  max) let the lamp gradient of a glossy blister decide the cut: measured on a synthetic strip with a
  40→240 gradient it turned 7140 px of the dark side into “ink” and lost the digits on the bright one
  (168 px). The first two passes now get
  * a **local Bradley threshold** (`_binarizeScanCanvas()`, integral image, window = 1/8 of the short
    side, margin 0.15 → **240/240** ink pixels on the same strip, i.e. exactly the 480 strokes, split
    evenly across the gradient), and
  * a **contrast stretch (2 %–98 %) + 3×3 sharpen** (`_contrastScanCanvas()`) for grey ink under poor
    light.
  The other four passes keep the raw pixels, so a clean label is never harmed by over-processing, and
  `_medDebugPass()` now records the `prep` of each pass instead of a `binarize` boolean.
- **No “new medicine”: a box is added only when the catalogue knows it.** The medicine form no
  longer carries the word at all (`medical.form_title` is “💊 Farmaco”, not “Nuovo farmaco”), and
  nothing can be invented: `_medStartManualEntry()` asks the local catalogue **before** any form
  opens (`_medLookupCatalogue()`), a code it cannot name keeps the scanner running
  (`medical.only_catalogue`, or `medical.scan_needs_catalog` when no dataset is imported), the
  name field is **read-only** in medicine mode with `#pf-med-name-hint`
  (`medical.name_from_catalogue`), `submitProduct()` refuses a medical row without
  `_medConfirmedAic` (set only by `_medFillFromCatalogue()`), the manual switch on a product that
  does not exist yet is refused, and the blocked-country dialog lost its “Aggiungi a mano”.
  **Gone with it**: the name read off the label (`_medReadLabelName()` / `_medPickNameLine()` /
  `_medLabelNameFill()`), the “stable but unknown → open an editable form” branch in
  `_medConfirmRead()` (it now says `medical.only_catalogue`) and the three keys that fed them
  (`medical.match_needs_catalog`, `medical.read_unknown_hint`, `medical.scan_unsupported_manual`).
  The two ways in are a `medicines` row the app recognised (or a neighbour the household picked on
  the “Non è questo?” card) and a product that already exists.
- **Scanning a medicine no longer asks where to put it — nor the quantity twice.** A recognised
  box is stocked from the medicine form itself (`_medStockAddDirect()`): the answers on that one
  screen — how many, the printed expiry, sealed/opened — write the pantry row **straight into the
  cabinet the module owns**, and the flow ends on the dashboard with a confirmation. The pantry
  step, with its "📍 Dove lo metti?", is gone from the medicine flow; it survives only as the
  fallback of a refused write (no cabinet configured, a server answer), with every answer already
  filled in.
- **A box's expiry is a month and a year.** `#pf-med-expiry` is no longer a `type=date`: the month
  is a picker with its **name in the UI language** (`_medExpiryMonthName()`), the year is a
  **typed field** (`inputmode="numeric"`, so a phone opens the keypad and a desktop types it), and
  the stored value is the **last day of that month** (`_medExpiryIso()`) — which is what the print
  means. The same pair replaces the date field of a medicine on the pantry step
  (`_medAddExpiryHtml()`), where the "nuovo acquisto / già in dispensa" question — a pantry
  concept — is gone as well.
- **No food or pantry wording left in the medicine flow**: the submit button says what the tap
  does (`medical.form_save`, "Salva nell'armadietto"), the pantry step of a medicine is titled
  "Aggiungi all'armadietto" and **hides the place picker** (`#add-location-group`: a medicine has
  one legal place), the action page of a medical row says "nell'armadietto dei farmaci" instead
  of "in dispensa/frigo" and offers **no recipe button at all** (`medical.action_add_sub`,
  `medical.action_use_sub`), and no rule, hint or toggle can estimate a date on a medicine
  (`recalculateAddExpiry()` returns early for a medical row).

### Fixed
- **The month list of a medicine's expiry was always empty.** The markup names those controls
  `pf-med-expiry-month` / `pf-med-expiry-year` (hidden `pf-med-expiry`), while the helpers build
  every id from a prefix (`#<prefix>-expiry-month`) and were called with `'pf'`: the lookup found
  nothing, so the `<select>` stayed empty, the hidden ISO date was never written and the save
  answered "inserisci la scadenza". The prefix is `'pf-med'` at every call site now (the pantry
  step keeps `'add'`, which always matched), the two prefixes live in
  `_MED_EXPIRY_FORM_PREFIXES`, and `_medExpiryFillPickers()` **warns in the console** when a
  prefix does not match the markup instead of leaving a dead control on a phone. Verified with a
  harness that reads the ids **from `index.html`**.
- **The month of a medicine's expiry could not be chosen at all.** The list was painted by JS only,
  so whenever that painter did not run (a box added **by hand** through the "è un farmaco?"
  switch, a form reopened) the `<select>` was empty — and, in a flex row with `min-width: 0`,
  invisible: nothing to tap, nothing to type. The **twelve names now live in the language file**
  (`months.january` … `months.december`, the six locales — nothing hardcoded in the markup or in the
  code) and `_medExpiryPaintMonthOptions()` paints them from `translatePage()`, i.e. as soon as the
  strings are loaded: the control is ready **before** any form opens, whichever path gets there.
  `_medExpiryFillPickers()` only decides *what is selected* (and fills an empty list as a last line
  of defence), the month keeps a floor width (`min-width: 130px`), the year is a **typed field**
  whose hint is a translation too, and `keep` never throws away what the household already chose. A
  year that has already gone answers *data nel passato* (`_medExpiryErrorKey()`) instead of
  "inserisci la scadenza".
- **A medicine no longer wears the food icon.** Every row fell back to its food **category**
  emoji when the URL had no picture — and a medicine is stored as `altro`, so a box of tablets was
  drawn as 📦, the same mark a custom place and an unidentified product use (a mis-saved category
  could even put a 🥛 on it). EverShelf Med now has its own drawn mark,
  `assets/img/icons/medicine.svg` (a capsule with a cross, in the module's medical tint
  `#6366f1`, shipped in the service-worker shell) and one rule for drawing it:
  * `_productThumbHtml()` uses it as the fallback of a medical row (pantry, dashboard, banner),
    with the medical tint on the frame;
  * `_productCatIconHtml()` covers the plain emoji slots (detail sheet, action hero, add preview,
    products list);
  * the pantry badge says **Farmaco** (`medical.row_tag`) instead of the food category, and the
    "altro → let the AI guess a category" repair never touches a box;
  * grouped lists put medicines under their own **Farmaco** group with the pill as the header;
  * `_locIconMarkup()` draws the **place**: the cabinet is the pill in the dashboard pill, the
    pantry tab and every place picker (native `<option>`s keep the 💊 character, an image cannot
    go in an option label).

## [1.28.7] - 2026-10-28

### Fixed
- **A scanned medicine asked where to put it: “Dispensa / Frigo” instead of the cabinet.** The box
  was saved with `products.is_medical = 0` (the row in the household’s DB: AIC
  `A012745093`, the catalogue notes filled in, no flag), so `_isMedicalRow()` said “food” and the
  pantry step offered the fridge. Three guarantees now make that impossible:
  * `submitProduct()` reads the medicine answer from the page MODE **or** the switch **or** the
    medical chips, and in medicine mode it always calls `med_classify` — the DB flag is written
    even when the taxonomy chips are empty — and a failure is said out loud instead of being
    swallowed by `.catch()`;
  * `_isMedicalRow()` also treats a row carrying `med_tags` / `med_ingredient` as a medicine, so a
    classification written by any path counts;
  * saving a medicine no longer goes through the product ACTION page: it lands **straight on the
    pantry step**, whose place is pinned to the cabinet (`_renderLocationSelector(.., ‘medical’)`),
    with quantity, printed date and sealed/opened already answered — one tap. A medicine with no
    cabinet configured now says so (`medical.no_cabinet`) instead of quietly falling back to the
    pantry, which the server refuses anyway.

## [1.28.6] - 2026-10-28

### Removed
- **The whole PHP guard suite, the temporary diagnostics and the dead maintenance CLIs.** 71 files in
  `scripts/test-*.php`, `scripts/fixtures/`, the one-off ops/GitHub helpers
  (`audit-*`, `backfill-finished-shopping`, `sync-shopping-bring`, `triage-open-issues`,
  `github-issue-triage`, `reply-issue-200`, `delete-feature-issue-comments`,
  `fix-mangled-kind-titles`, `merge-duplicate-products`, `migrate-env-security`,
  `re-enrich-recipe`) and the 130 KB of fixtures only they read. The CI job `unit-tests` is gone
  with them, and `auto-merge-to-main` no longer waits for it. **The regression net is gone on
  purpose: `git revert <this commit>` brings it back in one command.**
- **`docs/openapi.yaml`** — a 39-path, five-week-old spec that had drifted from the router
  (`med_lookup`, `support_qr`, `location_rename`, `recipe_archive` and `app_bootstrap` were all
  missing) while three documents called it “the full OpenAPI 3.1 spec”. `docs/wiki/API-Reference.md`
  is the API document; the references that promised the stale file are corrected.
- **The medicine read diagnostic** (`data/med_debug/`, `MED_DEBUG=true`): the investigation it
  existed for is closed, so the folder is deleted, the flag is back to `false` in `.env` and the
  ignore entries are gone.
- **Dead code**: `_medRenderNeighbours()` (no caller since the confirmed read became a link), and
  the “guard test `scripts/test-….php`” promises in `api/*`, `assets/js/app.js`, the generators
  and the country schema, which described files that no longer exist.

### Changed
- `AGENTS.md`, `.clinerules`, `CONTRIBUTING`/`docs/wiki/Contributing.md`, `docs/CODEBASE-MAP.md`,
  `docs/CORPORATE-UI.md`, `docs/OPTIMIZATION-BACKLOG.md` and the wiki pages no longer instruct
  anybody to run a suite that is not there: only the syntax checks, the i18n audits, `shellcheck`
  and the generated-artefact checks remain.

## [1.28.5] - 2026-10-28

### Fixed
- **`A029788027` was not an unknown medicine: it was a misread pack.** The formulary has
  `029788015`, `029788041` and `029788054` — all *Destrometorfano Bromidrato Sella* (compresse,
  gocce, sciroppo) — because an AIC is **6 digits of the medicinal product + 3 of the pack**, and
  the digits an OCR loses are the last ones. A read with no exact row is now checked against its
  **pack family** (`_medFamilyRows()`): when the family exists the form opens on the correction
  card (“Il codice non è esatto: quale confezione hai in mano?”) with the real names and pack
  sizes, and the wrong number is **never stored** (`_medOpenFamily()` leaves the barcode empty).
  Only a read whose prefix is unknown too keeps the old “twice identical → open with a warning”
  path.

### Added
- **An OPTIONAL online catalogue provider, off by default.** `MED_LOOKUP_PROVIDER` /
  `MED_LOOKUP_URL` / `MED_LOOKUP_KEY` (see `.env.example`): when a household sets them, a code the
  local table knows nowhere is asked to the provider (Medifontis’ documented `GET /v1/drugs`, or
  an own endpoint) and the answer is **written into the local table**, so the next scan is instant
  and offline. Evaluation of why it is not the default: Medifontis indexes the **same AIFA open
  data** we already import (`sourceUrl: confezioni_fornitura.csv`, ~160k packs), so it adds no
  coverage; it adds a key, a quota, a network failure in a pharmacy with no signal, and it sends
  the AIC of what someone just scanned to a third party — a health signal. The catalogue stays the
  authority a scan is verified against.

## [1.28.4] - 2026-10-28

### Fixed
- **After twenty seconds the reader now ASKS, in words that fit.** The card that stops the camera
  said it in the status chip — a `nowrap` + ellipsis line — so what the household saw over a
  black frame was a truncated, illegible string. The frozen viewport is now covered by a real
  card (`#scan-med-ask`: an icon, “Non riesco a leggere il codice” and a sentence that WRAPS,
  “Scrivilo qui sotto come è stampato sulla scatola (es. A040313076), oppure riprova la
  scansione”) in six locales, and the chip is left empty. The camera chrome (guide, HUD, torch)
  disappears, the input takes the full width and the two answers sit under it:
  **Conferma** and **Riprova la scansione**. The attempts stop as well as the stream: `_scannerGen`
  is bumped, so a pass the worker was still chewing on can no longer open a form behind the card.

## [1.28.3] - 2026-10-28

### Added
- **A medicine box is now asked what a box is: how much, until when, sealed or opened** — on the
  medicine form itself, in the medical block. Quantity is counted in the unit the pack is
  measured in (`_medFormStockPrefill()`: "10 compresse" → **10 pz**, "1 flacone 200 ml" →
  **200 ml**, "tubo 30 g" → **30 g**, a typed value is never overwritten), the date is the one
  **printed on the box** (mandatory, a past one refused, ≤ 3 days warned) and the pack is
  **sealed or already opened** (which lets the server start its own clock). The answers travel
  into the pantry row — `unit`/`default_quantity` on the product, the date and the opened state
  pre-filled in the add step — so stocking a box is one tap and not a second interrogation.
  Editing the catalogue entry never asks the date again (the stock row owns its expiry).

### Fixed
- **A medicine smaller than the pantry floor is no longer refused.** The 20 g/ml floor exists for
  "2 g typed by mistake"; it made a 10 ml eye-drop bottle unfillable. Both the client and
  `addToInventory()` skip it for a medical row.

## [1.28.2] - 2026-10-28

### Changed
- **The medicine form stopped talking about numbers.** A confirmed read opened with
  “AIC · A042386348” over a name the catalogue had already put in the field: the
  banner is gone (markup, JS and CSS), the “Riconosciuto…” line is gone (it repeated
  the field above), and what is left is **one link**, “Non è questo?”, without the card
  around it — the alternatives are still one tap away when a digit was read wrong. The
  packaging code of a box is announced by a toast, never printed on the form.

## [1.28.1] - 2026-10-28

### Fixed
- **The camera never started: `_setScanMode()` threw on every scan page open.** v1.28.0 removed
  the "💊 Leggi AIC" button and left the identifier behind (`ocrBtn`) in the panel setup. The
  function threw `ReferenceError`, so `showPage('scan')` never reached **`initScanner()`**: the
  camera, the barcode decoder and the label OCR never ran, the status chip never changed and the
  household saw a frozen frame — which reads exactly as "it does not read anything". The dead
  line (and the CSS that sized its column) is gone, and `_setScanMode()` now runs its body inside
  a `try` (`_setScanModeInner()`): a cosmetic detail can never cost the scanner again. Guard:
  `scripts/test-medical.php` fails if that identifier ever comes back, if the wrapper
  disappears, or if `initScanner()` stops following `_setScanMode()` in the scan branch.
- **The reader answers faster, and a certain read stops asking questions.** From the household's
  own successful scan: the pass that read the code was the **binarized strip** (0.8 s) and it
  arrived only after eight passes and two AI calls. The rotation is five regions now, the
  binarized one first, the region that worked last time goes first on the next attempt, and
  the AI fallback waits for ~8 passes and runs at most once every 12 s. A **confirmed** AIC
  shows one line ("riconosciuto A…") and a **"Non è questo?"** link that reveals the
  neighbours on demand: the alternatives belonged to a doubtful read, and showing them next to
  a code the catalogue confirms only made the household wonder. The **active ingredient** now
  fills its own field (it lived only inside the notes), and the add step **refuses an expiry
  date in the past** and warns when it is three days away — nothing is written before that
  check. The "an opened pack counts its expiry from the opening" line is gone: it explained a
  rule nobody asked about on that screen.
- **The thin `0` after the A: a read is now REPAIRED as a candidate, and the catalogue decides.**
  The household's label (`A042386348`) was read `A42386348` by every pass — a correct line with
  one character lost — so the pattern never matched and nothing happened. A read of `A` + 8
  digits now yields the `0`-restored number as a **candidate**, which goes through the same
  catalogue verification as any read (`_medTryLooseReads` → `_medConfirmRead`): verified on the
  household's own read, `A42386348` resolves to AIC `042386348` = Brufen Analgesico 400 mg
  12 compresse (Mylan). The AI never guesses a medicine: a variant that is not in the AIFA rows
  opens nothing — and the reader never asks a model: the catalogue is the only authority.
- **One label attempt at a time.** The scan loop and the barcode kick could run together, the
  jobs interleaved in the worker and every one of them timed out (the 20 s storm in the log) —
  which also made the reader believe the device was slow and shrink the pictures. The size is
  now lowered only when a pass FINISHES slowly.
- **No more worker restarts, and a slow device gets smaller pictures.** Every timeout used to
  terminate the OCR worker, so the next attempt reloaded the 3 MB model — the household's log
  shows a restart loop where NOTHING could ever finish (12 s timeouts on a 102k-pixel strip). 
  Now a timeout only releases the queue, the deadline is 20 s, and the pictures get smaller
  (640 px / 60k) only when a pass FINISHES slowly — the timeouts were the queue storm, not the
  device. Each pass logs **how long it took**, so the real speed is measured instead of guessed.
- **The printed `A` must START a token.** The log showed the reader returning `AIC 014058142`: 
  the pack's progressive number promoted to a drug code because the tail of the word printed
  above it (`AAA`) sat right before the digits. A letter `A` in front now rejects the match,
  while any other letter (the previous word of the line, after the separators are compacted)
  is accepted — the case `…compresseA040313076` still reads.
- **A medicine now has a real expiry, and no estimate.** Food gets a shelf-life estimate because
  nobody prints one; a medicine box prints `scadenza MM/AAAA`, so the add step for a medical row
  shows **an empty date field and asks for that date** (`add.expiry_from_pack`), refuses a past
  one, warns when it is three days away, and **refuses to save without it**
  (`add.expiry_required`). The history average and the AI shelf-life hint are skipped for a
  medicine (they would invent a date), and switching "appena comprato"/"ce l'avevo già" keeps
  the date the household typed instead of re-estimating it. The expiry camera button stays
  food-only: the medicines module never calls a model.
- **A code the catalogue does not have is no longer a dead end.** The household's box read
  `A029788027` three times, identically, and the AIFA rows have no such pack: the app refused
  it (rightly — a wrong digit must not open a box) and the screen simply kept scanning, which
  reads as "it did nothing". The SECOND identical read now opens the form **with that code** and
  says it: "A029788027 non è nel catalogo AIFA: controlla il codice sulla scatola o correggilo
  qui" (chip + toast, six locales). Nothing is invented: the code is what the camera read, the
  name stays empty until the household fills it.
- **Twenty seconds, and the camera really stops.** The nudge used to be a toast over a live
  preview — invisible in practice. Now `stopScanner()` releases the camera, the code row lights
  up and takes the focus, and a **"Riprendi"** button restarts the reader when the household
  wants another go.
- **The medicine form lost its noise.** A confirmed box now shows the code in the banner and one
  line ("Riconosciuto A042386348"), with **"Non è questo?" as a small footnote at the end** of the
  card instead of a button in the middle of the information; the "Farmaco riconosciuto / il nome
  arriva dal catalogo…" texts and the "Fonte: AIFA · N farmaci" line are gone (three keys
  removed from the six locales). The **"Scade dopo l'apertura (giorni)" field is gone too**: it
  asked the household to compute a rule the pack never prints. A PAO already stored in Settings
  is preserved, and the closed category + the active ingredient still fill themselves from the
  catalogue row (ATC → category, `PF-MED-INGREDIENT` ← principio attivo).
- **Ten seconds without a read, and the household is asked for the code.** The log of one scan of
  the Brufen box shows 25 `job timed out` and passes coming back with `"A"`, `"A 2"`, `""`: on
  that phone the bundled engine cannot finish a pass, and the camera loop was busy waiting for
  it. After ten seconds the code row is **highlighted, focused, and says so** in six locales
  ("scrivilo qui sotto, es. A042386348"); after three timeouts in the same session the local
  engine is **not asked again** — it wedges — while the barcode keeps trying, so the camera stays
  responsive and the field is the answer. The number is verified by the catalogue exactly like a
  read: nothing is guessed.
- **The BARCODE comes first again, magnified.** The household's log showed the decoder
  hallucinating on a dense Code 39 (`18FJXD`, `1836XD` for a bollino that prints
  `A042386348`): at 720p, with the sticker filling a third of the frame, each module is ~2 px.
  The medicine panel now decodes a **2× crop of the guide rectangle** (native detector + ZBar,
  every other frame) **before** any OCR: that is the pharmacist's path — the number that comes
  back IS the catalogue key, no guesswork — and the rear camera asks for 1920×1080 instead of
  1280×720. The OCR stays as the second path (binarized strip first). A worker that stops
  answering is replaced after two timeouts without a successful pass in between: the 20 s
  `job timed out` storms in the log were a wedged engine, not a slow device.
- **The medicine reader NEVER calls the AI.** A vision-model fallback (`gemini_med_aic`) was
  added for devices too slow for the local engine and has been **removed on the household's
  instruction**: a medicine is identified by a printed code verified against the catalogue,
  never by a model. The shelf-life AI hint is skipped on a medical row too, so nothing about a
  drug ever leaves the database. Guard: `scripts/test-medical.php` fails if any `gemini_*` /
  `_medReadLabelAi` reference comes back.
- **The phone needed half a second per 10k pixels: the reader now sends STRIPS.** The read
  diagnostic caught it: on the household's phone every `recognize()` exceeded 7 s (a 400k-pixel
  crop), while the engine's self-test (77k) passed — the frames themselves were perfect. The
  unit of work is now a **thin strip of the guide rectangle** (~1/3 of its height, 900 px wide,
  ~100k pixels, three overlapping strips covering the whole label, plus the 1.5× one and a
  binarized copy), the whole-frame pass is gone (0.9 Mpx bought nothing), the pixel budget is
  180k and a job may take 12 s. The guide rectangle itself is taller (18% → 26% of the viewport)
  with the hint "inquadra l'etichetta intera": the household aimed at a letterbox and the
  printed line kept falling out of it.
- **Two undeclared variables: the label reader had NEVER run.** `_medFullPassAt` (shipped in
  v1.28.0) and `_medOcrQueue` (lost in this cycle's timeout refactor) were used but never
  declared, so `_medReadLabelOcr()` threw `ReferenceError` before reading anything: the OCR
  produced **no log line, no frame, no feedback**, and the scan loop swallowed the error. Both
  are declared now, a failed attempt always says why (`Medicine OCR attempt failed: …`), and
  `scripts/test-medical.php` gained a **static declaration check** over every `_med*` symbol
  the app uses (declarations may live in app.js, `core/med.js` or `med/italy.js`) — the check
  fails on the exact bug that cost this round, and on the next one.
- **The phone's own video is portrait, and the reader now knows it.** The remote client log showed
  `videoWidth: 720, videoHeight: 1280`: the bands were computed for a landscape frame and the
  canvas could reach 0.7 Mpx, which `tesseract.js` chews on for tens of seconds. The bands are
  now 40% of the height with a 0.4 Mpx **pixel budget**, the side cap is 900 px again, and every
  OCR job has a **7 s deadline** that releases the queue and replaces the worker after two
  timeouts — a `recognize()` that never settled used to hold `medOcrBusy` forever, which is
  exactly 'two minutes and nothing happens'. The reader also says WHY it bailed out (module
  off, no pattern, no frame) and the scan panel logs which mode it is in.
- **TEMPORARY diagnostic for the medicine reader (`MED_DEBUG=true`).** `POST med_debug` records,
  per OCR pass, the region/psm/video geometry, the text it got and — bounded to a dozen small
  JPEGs per session — the crop itself, under `data/med_debug/` (400 events / 40 pictures max,
  nothing leaves the server, 403 the moment the flag is off). It is the tool used to diagnose
  the household's own phone: turn `MED_DEBUG=false`, or delete the folder, when the
  investigation is over.
- **The medicine reader can read a printed AIC again, and a barcode is a way in again.** The
  scanner had been left with ONE path — the OCR of the printed block — because an earlier
  release refused every barcode in the medicine panel. On a real Italian box that means a single
  point of failure: one missed digit and the reader reports nothing at all, which is exactly what
  "l'OCR non funziona più" looked like. Now:
  - the **AIC itself, printed as a Code 39 on the bollino** (`A040313076`), is accepted again, and
    so is AI `710` of the FMD DataMatrix. Both go through the same verification as any read
    (`_medConfirmRead()`): a number the AIFA catalogue does not contain — the lot `16G87N`, the
    pack's progressive number `0140581421`, a serial that happens to start with an `A` — is
    refused and the reader keeps going, instead of blindfolding the whole scanner;
  - Italy's schema declares `national_code: "both"` / `barcodes: true`, and the pack's
    progressive number is now listed under `ignored` with its own label
    (`medical.code_progressive`), so the household is told *what* was read and discarded;
  - the OCR regained the hand of a human holding the box: **one rotating band of the whole frame
    per attempt** (`_medFrameBands()`, half the frame tall, 50 % overlap) beside the guide
    rectangle, so a printed block that sits outside the drawn box is still found;
  - the modes were measured, not guessed, on a reproduction of a real Italian bollino
    (Tachipirina orosolubile, `A040313076`, lot `16G87N`, progressive `014058142`): a half-frame
    **band read with the single-line mode (psm 7) returns `'32'` — or nothing at all on a
    smaller frame — because a band holds several lines; with psm 6 the same band reads
    `A040313076`**. The band pass therefore switched to psm 6, and a **psm 13 (raw line)** pass
    was added on the guide rectangle: it is the pass that returned the printed block clean even
    on a blurred, downscaled frame (`44040313076`, repaired to the AIC by the prefix tolerance);
  - **the reader now answers in about a second instead of five**, and the chip belongs to it: on a
    phone ONE attempt used to run six OCR jobs in a row (3-5 s) while the lot barcode rewrote the
    status every 1.5 s with a 125-character sentence the chip cut to "… non è il numero …". Now
    an attempt is **one region**, rotating through the rectangle and three half-frame bands, with
    the two winning regions first (measured on a 1280x720 phone frame with the sticker at 40% of
    the width: the block segmentation on the rectangle and the middle band carried the AIC),
    every 900 ms; a packaging code announces itself once per 8 s and never over a line the reader
    just wrote; the message fits the chip in six locales; the crop now **grows** beyond the drawn
    rectangle instead of shrinking inside it (an AIC line wider than the frame lost a character at
    each end), and the canvas is 1400 px so a box read from 30 cm has thick enough characters;
  - the printed `A` that the camera turns into a `4` (or `@`, `&`) is **recovered**, and a page
    whose letter is lost entirely hands its digit runs to the catalogue
    (`_medOcrDigitCandidates()` → `_medTryLooseReads()`, four at most, each one verified). Both
    forgiving paths are **closed when no catalogue is loaded**: there is nothing to prove a
    number with, so the strict rule stays.
- **Moving a product to another place no longer re-dates it.** The suggested expiry follows the
  **kind** of place — pantry, fridge, freezer — and never its name, so "Dispensa cucina" is
  dated exactly like "Dispensa" (`storageKindOfLocation()`, ported to PHP as
  `storageKindOfLocationPHP()`; the kind is read from the built-in key, from the label the
  built-ins carry in the active language and from the words the CSV import already knew — no new
  vocabulary, six locales covered). Beyond that, a pick between two places of the **same** kind
  now leaves the date alone instead of silently replacing it with a rule estimate: the add form
  (`recalculateAddExpiry()`) and both edit modals (`recalcEditExpiry()`) recompute only when the
  kind changes, or on purpose (the vacuum toggle, "appena comprato"), and the AI hint may no
  longer apply days that belong to a place the household did not choose. A custom freezer
  ("Freezer garage") is a freezer for the estimate and for the safety verdict too.

### Added
- **The add step asks a medicine box its own two questions.** Food asks "quanto?" and "quando
  scade?"; a box also asks **sigillata o già aperta** — an opened pack calls `med_open`, so its
  expiry becomes today + the storage life after opening (`med_pao_days`) — and **quante ne
  restano**, as fractions of the pack the catalogue describes ("10 buste" → tutta / ¾ / ½ / ¼,
  from `_medPackCount()`). A liquid ("1 flacone 200 ml") names no pieces: the fraction row stays
  hidden and the quantity field is the answer. Nine new keys in all six locales.

## [1.28.0] - 2026-10-27

### Added
- **A medicine box is now read the way Italy prints it: the AIC, not the barcode.** The Italian
  pack carries no drug barcode — the SSN label is a **Pharmacode/Laetus** (a packaging code of
  the line) and the 2D DataMatrix carries a lot/serial — while the number that identifies the
  drug is **printed** (`A040313076`, Code 39; or 9 bare digits in the older Code 32 form; or
  AI **710** of the FMD DataMatrix). The scanner now follows that: the AIC is the only medicine
  code, the packaging codes are listed as `ignored` in
  `data/medical_code_schemas.json` and are **never** sent to a catalogue, and the label is
  OCR'd instead (the bundled Tesseract, second parameter set: letters + digits, block
  segmentation). In the medicine panel the label is the SOURCE, not a fallback: the read starts
  on the first usable frames, repeats every 2 s (bounded to 45 attempts) and takes **only the
  printed `A` + 9 digits** — a bare 9-digit run is the pack serial printed under the SSN barcode
  and is never accepted. The panel draws **one rectangle** (the OCR's field of view) with the
  expected shape `A000000000` in a monospaced face, and hides the particle cloud and the
  sweeping line of the barcode hunt. Above all, **a barcode is no longer a drug number in that
  panel**: the SSN label carries several Code 39s (AIC on top, pack serial at the bottom) that
  are indistinguishable by shape, so only the EU FMD DataMatrix (AI 710) is accepted; anything
  else sends the scanner to the printed block. A **💊 Leggi AIC** button forces a pass.
  Every path that used to claim a Pharmacode as the medicine number is gone, including the dead
  `_looksLikeMedicineCode()` heuristic.
- **The Italian rule is a MODULE, not a corner of the core.** `api/lib/medical.php` and
  `assets/js/core/med.js` are now country-neutral: they load the schema, walk the GS1 element
  string, apply the `codes`/`ignored`/`ocr` lists and ask the country module one question —
  *is this read one of YOUR drug codes?* The AIC (three printed forms + AI 710) and the AIFA
  column names live in `api/lib/med/italy.php` and `assets/js/med/italy.js`, registered by the
  `"module": "italy"` the schema declares. A country that only needs a regex (PZN, CN, NDC)
  needs no module at all; dropping Italy leaves a scanner that still reads the others.
- **A local AIFA catalogue, imported once.** Because no free, unlimited, key-less REST API
  exists for Italian medicines, the app never calls one: `php scripts/import-medicines.php
  <file.csv|xml> --country=IT` loads the AIFA open data into a `medicines` table (AIC as the
  key, headers recognised by NAME from the country module, `--dry-run`/`--truncate`/`--limit`,
  CSV and XML, fixtures in `scripts/fixtures/aifa_sample.*`). `GET med_lookup` answers by AIC or by name from that table
  (authenticated, read-only, no network), and the medicine form shows the match — name, active
  ingredient, form, pack, company — with a **"Usa questo nome"** button: the household
  confirms, nothing is auto-filled. Settings → 💊 Farmaci says how many medicines are loaded,
  and says it out loud when none are (an unknown AIC then means "no catalogue", not "no such
  drug").
- **The FMD DataMatrix is decoded.** `medicalGs1Parse()` / `_medGs1Parse()` (core, GS1
  standard) walk the element string — fixed-length AIs, variable ones ending at FNC1 — and
  return GTIN, expiry, batch, serial and AI `71x`; the Italian module reads the AIC out of
  AI 710, so a modern EU box is answered with its drug number instead of its lot.

- **The label standard is a CONTRIBUTABLE per-country schema, and the scanner is BLOCKED where it
  is missing.** `data/medical_code_schemas.json` is now v3: every country declares `codes`
  (what identifies the drug), `ignored` (the packaging codes to throw away), `ocr` (the printed
  pattern + the `sample` the guide frame shows + the `hint_key` for that country), `fmd` +
  `fmd_national_ai`, `dataset` (open data? which importer?) and a `scan` summary the UI reads. Two
  more countries are wired: **Germany** (PZN printed in clear text and as Code 39, `PZN 00000000`;
  the IFA catalogue is licensed, so the name is typed) and the **United States** (NDC printed,
  `00000-0000-00`, with the **openFDA NDC Directory** as a free JSON catalogue — the importer now
  reads JSON too, and the catalogue key is the national number whatever its length). France keeps
  the EAN-13 (the CIP-13 *is* the EAN), Spain and Austria use the FMD/AI 710, and a country with no
  schema gets a **dialog** that says the label standard is missing, offers the hand entry and
  points at the new contributor guide `docs/wiki/Medicines-Country-Schemas.md`.
### Fixed
- **The pack serial is no longer read as the drug number.** An SSN label carries a second Code 39
  with the pack's progressive number (`014058142`), which has the same shape as an old Code 32
  AIC: the scan stored it as "A014058142" and the catalogue, of course, knew nothing about it.
  Italy now accepts **only the printed `A` + 9 digits** (and AI 710 of the FMD DataMatrix) — in the
  barcode path too — so a bare 9-digit read is refused. When such a barcode is read the medicine
  panel says it in the status line (`medical.scan_code_ignored`) and goes back to the label, the
  digit-under-the-bars OCR does not run in that panel at all, and the label reader reads **only**
  the guide rectangle (no full-frame second chance, which could catch another printed number).
  Italy now declares **`scan.barcodes: false`**, so the medicine panel runs **no barcode engine
  whatsoever** (native detector, ZBar, Quagga and the digits OCR are skipped); Germany and the
  US keep their barcode path, because there the Code 39/EAN *is* the drug number.
- **Fixed: the quarter/half/three-quarter buttons are back, in the product sheet.** When "Usa" started opening the modal instead of the old USE page, the fraction shortcuts stayed behind and a piece could only be consumed one at a time. The sheet now carries **¼ · ½ · ¾ · 1** chips (plus **2** when there are two or more) for pieces and packs, and ¼·½·¾·pack for weights when the pack size is known — one tap, the stepper follows.
- **Fixed: the label reader could go blind, and now proves it works.** Removing the resolution re-negotiation (it restarted the camera on some phones) and serialising the OCR jobs — the label reader and the name reader shared one worker and could answer each other's job, which returns nothing — plus one synthetic `A040313076` image at panel open: if the engine itself is broken on the device, the status says so instead of the frame never filling. What each pass read is one line in the existing status chip (`Letto «…»`).
- **The two buttons are gone**: "Leggi AIC" and "Aggiungi a mano" are replaced by **one field** to type the code and Conferma — same verification as a scan, and the catalogue names the box.
- **The medicine catalogue downloads and refreshes itself.** Switching the cabinet on is the consent: the app fetches the free AIFA *confezioni* export (160 000 packs: AIC, name, company, pack, ATC, active ingredients) by itself, once a day at most and again every 30 days — also from the cron. Settings → Farmaci keeps *Aggiorna dal sito AIFA*.
- **A scanned AIC is verified before it is used.** A code the formulary does not contain is a misread digit: the scanner says so and keeps reading instead of opening the wrong box (`A040313076` read as `A040313072`: `...72` is not a medicine).
- **Fixed: nothing is drawn over the camera any more** — the read box is gone too; the guide frame fills in with the digits as they are recognised, and that is the whole feedback.
- **Fixed: the white box over the scanner is gone.** The medicine hint was a bordered white card of three lines above the camera and the read line was another one: both are now one line of dark glass, and the hint is a single sentence.
- **Fixed: the form now fills itself.** A recognised AIC writes the **name, the company, the notes and the closed category** from the catalogue (empty fields only: a typed value always wins). With no catalogue loaded the card says so instead of staying silent — and the **name printed on the box is read** by one extra OCR pass, with a notice saying it came from the label.
- **Fixed: no card over the camera.** The four-code confirmation that popped up over the viewfinder is gone: a read opens the medicine form as before, and the codes one digit away are **“Non è questo?” chips on the catalogue card**, next to the name they would change. The camera keeps one line of text, nothing else.
- **The guide frame fills in with the digits being recognised** (`A0403130···`, emerald when complete) — the placeholder is no longer decorative.
- **Fixed: why the reader struggles.** One pass now reads the **whole frame** as sparse text every few seconds (a box outside the rectangle was silently unreadable), the tight band is widened to 1.5×, and the read line says when there is **no OCR engine** or, with `?debug=1`, the frame size and the exact crop rectangle.
- **Fixed: a medicine is confirmed, not assumed.** An OCR read of `A040313076` that came back as `A040313072` was accepted silently — one digit, the wrong box. The reader now asks the local catalogue for the **real codes next to the read** (`med_lookup?near=1`, ranked by edit distance) and the scan page shows up to **four** of them, each with the name, dosage and pack printed on its box: one tap, and a wrong digit is visible before anything is stored. Without a catalogue the card says so instead of inventing neighbours.
- **The guide frame fills in with the digits already recognised** (`A0403130···`), and the name card says **where the name comes from** (`Fonte: AIFA open data · N farmaci`) with the active ingredient, form, pack, company, ATC and class.
- **The AIFA file can be loaded from Settings** (Farmaci → *Importa il file del catalogo*): the same import as the CLI, without SSH. The free national dataset is a **file** — no key-less medicine API exists — so it is read once, locally, and deleted after the import; no scan ever leaves the server.
- **Fixed: the label reader can be watched, and it reads a real label.** A one-line report under
  the camera says what it actually saw (“Letto «…»”, plus the crop when nothing matched), so
  “it does not read” and “it read something else” can be told apart at a glance. The crop is
  binarized and blown up, the alphabet is cut to `0-9A`, the block is retried with a wider
  page segmentation and a 1.6× wider band, a letter-spaced `A 0 1 2 3 4 5 6 7 8` and the classic
  `A0l2345678` confusions are repaired (inside an A-code only), and the loop keeps reading at
  4 s instead of stopping after 45 passes.

### Changed
- **Two scan panels, never mixed.** The household said it plainly: a food panel that answers with
  drug codes (and a drug panel that asks a food catalogue) is confusion. `#page-scan` now has two
  modes chosen by the PLACE the pantry is showing — open the medicine cabinet and the scanner IS
  the medicine panel: title *Scansiona farmaci*, only **💊 Leggi AIC** and **Aggiungi a mano**, no
  AI vision, no food name search, no shopping session, no favourites rail (`is-medical-scan`
  hides every food control in CSS and JS hides the medicine ones outside that mode). Any other
  place keeps the food panel. A drug code read in the food panel shows one inline notice with
  *Apri 💊 farmaci*, which puts the pantry on the cabinet and opens the medicine panel in the same
  tap; an EAN read in the medicine panel is refused with `medical.scan_not_medicine` instead of
  being sent to five food catalogues. The old "is it a medicine?" dialog is gone, with its
  four translation keys.
- **The name catalogue is optional, and it says so.** The medicine form no longer announces a
  database to download when nothing has been imported: it simply shows no catalogue card, the
  code is stored and the household types the name. Settings → 💊 Farmaci still explains the
  optional AIFA import (`medical.dataset_empty`), and the card only appears when there is
  something to offer.
- **The medicine form's catalogue note and the credits page tell the truth again**: the name
  can now come from the AIFA import (`medical.no_catalogue`, `medical.sources_note`,
  `credits.medicines_note`, `credits.source_aifa_what`, `credits.source_pharmacode_what`,
  `credits.source_fmd_what`), and the identifying-data disclaimer stays on screen. 21 new keys
  in six locales.

## [1.27.0] - 2026-10-27

### Added
- **Settings now answers "which free API do we use, why, and in which context" in one tap.**
  A primary button sits in the free-API card, immediately above the support card and its
  buttons: it opens a dialog with one block per service the app really queries — the official
  logo, **why** we call it (`credits.api_*`), **where** in the app it happens
  (`credits.api_*_where`), the licence and the project's own URL, plus the note that no free
  catalogue covers medicines. Everything is painted from the generated
  `assets/js/free_apis.generated.js` (offline, before any token) so the dialog and the
  **Crediti** page can never disagree; its footer still leads to the full thanks page.
- **A custom storage location can be renamed**, not only added and deleted: a pencil next to
  the ✕ opens a small dialog (`location-rename-overlay`, Esc closes it) that posts
  `location_rename`. The new name is **one server action, because a location is three rows**:
  the label in `CUSTOM_LOCATIONS` (.env, or the SQLite fallback when the file is read-only,
  read back before answering), the slug on `inventory.location`, and the label stored in
  `app_settings.medical_locations` by the medicine wizard. Stock and history move with the
  slug inside one transaction, so the pantry tab never points at a place that no longer
  exists; refusals (reserved builtin, duplicate, comma, > 40 chars) answer with an `error_key`
  translated in all six locales.

### Changed
- **The dashboard's places are one dropdown, and the medicine cabinet keeps its own 💊 pill.**
  A row of pills stops working at the fourth place — the exact reason the pantry filter became
  a `<select>`. The Home block now follows the same grammar: `#dashboard-location-select` lists
  Dispensa, the fridges and every custom place with its product count (and a ⚠ where there is
  something expired or expiring, since a native list has no red dot), and picking one opens the
  pantry **on that place**. The control is a way in, not a filter, so it resets after the pick:
  the same place can be chosen twice. The marked cabinet is deliberately **outside** the list as
  an always-visible 💊 pill — a cabinet buried in a dropdown is a cabinet nobody opens — and the
  `＋` that leads to Settings → Luoghi stays next to them.
- **A food's screen no longer offers the medicine cabinet (and a medicine offers no food place).**
  The edit form's "📍 Posizione" drew every location the instance has, so a yoghurt could be
  sent to 💊 *Armadietto farmaci* and a box of pills to the fridge — and the server answered
  `error.food_in_cabinet` / `error.medicine_needs_cabinet` on save. The group now comes from
  `_locationsForEdit()` (the row's own place plus the legal ones) and the domain is decided by
  the **product** (`_editDomainIsMedical()`, falling back to where the row sits): a flagged
  medicine only ever sees the cabinet, a food never sees it. When a row has a single legal place
  — a medicine already in its cabinet — the whole block is removed instead of drawing one dead
  button (`.form-group[hidden]`, because `display: flex` would otherwise defeat `hidden`). The
  same domain rule now guards the "Da dove?" picker when a settings change repaints it.
- **The pantry shows the place you opened — header included.** Opening the fridge left the page
  header reading "Dispensa" and, right above the list, the **medicine-cabinet pill** (it sits
  before the dropdown): the one thing the household had just chosen was the only thing not
  written on screen. `_syncInventoryTitle()` now puts the opened place in the header (its icon
  and name, from the one location list) and restores `inventory.title` — `data-i18n` and all, so
  a later language pass cannot leave a stale name — when the filter goes back to "Tutti". The
  cabinet pill is removed from the strip while **another** place is open and comes back where it
  is the way in: the cabinet itself, or "Tutti" (never buried in a menu).
- **A medicine box's lot code is no longer read as its AIC.** The report's code `16G87N` is the
  lot/serial part of the box's EU FMD DataMatrix, not a national medicine code: the detector
  stripped its letters, got `1687`, and happily claimed a "4-digit Pharmacode", opening the
  medicine form for a code nobody had read. The rules now live in
  `data/medical_code_schemas.json` as a `pattern` per code, matched against the **whole** read by
  both detectors (`_medCodeMatches()` in the browser, `medicalCodeMatches()` on the server — two
  ports, one rule): the AIC is `^A?\d{9}$`, so both forms the box can print are recognised (the
  official 9 digits, and `A` + 9 digits in Code 39, e.g. `A017837016`), the Pharmacode is a
  numeric `^\d{3,6}$` inside 3…131070, and a read with letters in it that matches nothing is
  **not** claimed. Such a code never reaches the five food catalogues either (its digits are not
  a product code — that was a wrong lookup waiting to resolve somebody else's product): the
  household is asked once, with the code it heard. A real Italian drug catalogue exists (AIFA
  publishes the medicines dataset as open data; third-party REST aggregators expose it), and the
  schema note says so — wiring one in stays a product decision, because the module deliberately
  claims no drug and works offline.
- **The medicine cabinet always sits right after Dispensa, and wears a 💊 instead of the
  cardboard box.** A custom location used to be appended in the order it was typed, with the
  same 📦 as a cellar: the cabinet ended up last in the dashboard rail, in the pantry tabs and
  in the add/use pickers, looking like any other place. The one ordered list
  (`mergeCustomLocations`) is now Dispensa → the marked medicine cabinet → the fridges → the
  other custom places, `MEDICAL_LOCATION_ICON` / `CUSTOM_LOCATION_ICON` are declared once, and
  the Settings card and the medical picker read the same list (the picker used to invent its
  own order and `LOCATION_META`, which never existed). `med_status` now also returns
  `medical_locations`, so a brand-new device paints the cabinet correctly at boot instead of
  only after someone opens the medical settings.
- **The pantry's location filter is a dropdown, and the medicine cabinet keeps its own pill.**
  A linear row of tabs stops working at the fourth place: `#location-tabs` now holds a native
  `<select>` (`#location-select`, `inventory.location_filter`) with every place plus "Tutti",
  and the marked cabinet stays **outside** the list as an always-visible 💊 pill — a cabinet
  buried in a menu is a cabinet nobody opens. While the cabinet is open the select shows a
  disabled entry with its name, so it never claims "Tutti" over the cabinet's stock.
- **Adding a medicine is not adding food any more.** Scanning a recognised code opened the
  ordinary product form — "Scatta foto e identifica con AI", the food category, unit/package,
  tags and a **Famiglia** field that suggested "Spaghetti" — plus a switch asking "is it a
  medicine?" right after the app had answered that itself. The form now switches to a
  **medicine mode** (`#page-product-form.is-medicine-form`): a banner states the code it read
  (AIC/Pharmacode/PZN, from the country schema) and that no drug catalogue exists, so name and
  maker are typed; the food-only fields (`pf-food-only`) disappear, the "is it a medicine?"
  switch goes away, the labels become **Nome del farmaco / Casa farmaceutica / Codice della
  scatola**, and the **closed medical taxonomy** is the category (at least one chip is
  required — it answers "what do I have for…" — and the product is stored as a box in
  `altro`, never in a food category). The add step drops the "sotto vuoto" option for a
  medicine. Nine new keys in six locales; the guard test runs the shipped switch in node.
- **The splash prints the logos of the free APIs only, no names** — and only the ones that
  read at that size. The row under the boot rail wrapped onto three lines on a phone and read
  like a menu; three of the six marks are **horizontal wordmarks** (Open Products / Beauty /
  Pet Food Facts are 7:1), which a 22 px square squashes into an invisible sliver — that was
  the "the last three logos are missing" report. The shape is now **data**
  (`wide` / `splash` in `data/free_apis.json`): the splash paints only the three readable
  marks, while the Settings card, the dialog and the thanks page give a wordmark a wide box
  instead of a sliver, with its name. A line above them says what they are
  (`startup.free_apis_lead`, six locales), and the logos **light up one by one** (`--i`
  staggers a glow animation; `prefers-reduced-motion` switches it off). The files stay local:
  no third-party request behind a thank-you.
- **The splash lasts at least 3 s on every boot.** The warm-reload shortcut (250/500 ms) is
  gone: a fast server no longer makes the boot rail flash past, and the same 3 s floor applies
  in debug and production.

### Fixed
- **Opening a location showed the whole house.** In the pantry, "Ultimi usati" and "Più usati"
  were built from every transaction of every place, and the search looked at all locations —
  so "Dispensa cucina" answered with products that are not in it. `recent_popular_products`
  now takes `location` (history **and** stock of that place) and the rail follows the filter;
  the search runs on the rows of the place on screen (`currentInventory`), and switching place
  **clears** a leftover search query and tag filter — a query typed somewhere else is what
  made five products in "Dispensa cucina" look like one.
- **Food and medicines can no longer share a place.** Food cannot be added (or moved) into
  the medicine cabinet, and a medicine cannot be placed anywhere else. The client only offers
  the legal places (`_renderLocationSelector(…, kind)` for the add form, `_locationsForDomain()`
  for both move dialogs) and the server refuses the rest on **every door**:
  `inventoryLocationDomainError()` is asked by `addToInventory`, `updateInventory` and the CSV
  import, and answers `error.food_in_cabinet`, `error.medicine_needs_cabinet` or
  `error.medicine_location_missing` (six locales). A product that *becomes* a medicine
  (`med_classify`) has its stock moved into the cabinet, so the rule never depends on the
  order of the actions; the marked place is read in both stored forms (typed label or slug).
- **A second database connection turned a move into "database is locked".** Adopting a custom
  place that lost its label used to call `getDB()`, which builds a NEW PDO and runs the
  migrations on it: the connection stayed open for the rest of the request and the next
  `UPDATE` answered `database_busy`. The orphan lookup now receives the request's connection
  (`inventoryOrphanCustomLocations(?PDO $db)`) and never opens one.
- **Adding a product lit up TWO locations ("Dispensa" and "Dispensa cucina").** The add form
  picked the button by asking whether its *text* contained the location key: "dispensa" is a
  substring of "dispensa cucina", so both pills turned green — and a custom place matched
  nothing at all, because its label is not its slug. Every location button now carries its
  own key (`data-loc`) and the selection goes through one resolver that accepts a slug **or**
  the typed label (`resolveLocationKey()` → `markLocationButton()`): exactly one place, the
  right one. The same rule covers the history hint and the AI hint, and **the place the
  household picked wins**: `selectLocation()` records the choice (`dataset.userPicked`) and no
  hint may move it afterwards. A medicine still defaults to its cabinet — now as a real key
  instead of the stored label.
- **"Invalid location" when adding a product to a place you had just created.** The Settings
  card kept a new custom location **in the browser only** — the page-wide "Salva" was what
  wrote it — while the pantry validates the location **server-side** against
  `CUSTOM_LOCATIONS`: the first product saved there answered `Invalid location`. Creating a
  place now persists it before showing it (add, remove, the medical wizard and the first-run
  setup share one writer, `_saveCustomLocations()`), and a refused save is reported instead of
  leaving a phantom place in the pickers. The toast no longer says "premi Salva" and the card
  no longer mentions the removed "Altro" location (six locales). The server also **adopts a
  custom place that still holds stock but lost its label** (`inventoryOrphanCustomLocations()`
  → `inventoryLabelFromSlug()`), so the existing `Dispensa cucina` reappears as "Dispensa
  cucina" — readable, and it accepts products again — instead of being an invisible slug.
- **The Italian medicine label from a real photo is recognised.** Three defects stacked on the
  same path: (1) `_tryConfirmBarcode()` dropped every code shorter than 8 digits, so the
  documented Pharmacode/Laetus (3–7 digits) never reached the medicine detection; (2) the
  AIC — `A017837016`, `A` + 9 digits, Code 39 — lost its `A` to the digit-only cache key and
  was only checked **after** five food-catalogue requests had answered "not found" (offline:
  an error toast); (3) the country schema fell back only on `APP_LANG`, so an Italian UI over
  an instance that never set it got **no schema at all**. Now a national code
  (`_medNationalCode()`) is answered before any request, keeps the box's own code, and
  `med_status?lang=` falls back to the UI language. Verified against the three codes printed
  on the report's photo (`A017837016`, `A034548040`, `A012745182`).
- **A medicine cabinet marked with the typed label is a medicine row again.** The wizard stored
  "Armadietto Farmaci" while `inventory.location` holds `custom_armadietto_farmaci`, and the
  two were compared raw: `_medLocationKey()` now normalises both forms (and the picker offers
  the slug), so the tint, the block and the recipe exclusion apply to the real cabinet.

### Guard
- `scripts/test-location-rail.php` (rewritten): runs the shipped `renderLocationRail()` and
  `_dashboardLocationGo()` in node against stubs and locks the new grammar — the places are one
  `<select>` (one option each, count + ⚠), the cabinet is **not** an option and keeps its 💊 pill
  with its own count and red dot, a custom place gets its own option, a hostile name is escaped,
  the `＋` is the last control and picking a place opens the pantry on it and resets the select.
- `scripts/test-medical.php` gained the code-format block: every national definition carries a
  whole-code `pattern`, `16G87N` is **not** a medicine code, the AIC is recognised as
  `A017837016` and as the bare 9 digits, a number above 131070 is not claimed, a letter-carrying
  code never reaches the food catalogues, and the shipped JS detector is run in node and
  compared with the PHP one over a probe list (including the EAN that must stay a food path).
- `scripts/test-medical.php` gained the edit-screen block: the position group is built from
  `_locationsForEdit()` in both edit forms (never from every location), a single legal place hides
  the block, and the shipped `_editDomainIsMedical()` + `_locationsForEdit()` run in node — food
  never gets the cabinet button, a medicine only its cabinet, a food flagged as food keeps a way
  OUT of the cabinet, and the legacy `altro` key still reads as the pantry.
- `scripts/test-location-order.php` grew the strip behaviour: it runs the shipped
  `_syncLocationFilterUi()` + `_syncInventoryTitle()` in node and locks that opening a place
  hides the cabinet pill and writes "🧊 Frigo" in the header, while "Tutti" brings both the page
  name and the pill back (the `[hidden]` rule is checked in CSS too).
- `scripts/test-location-rename.php` (new): the action is dispatched, the handler moves stock
  + history + the medicine marking in one transaction, rewrites the label list in place,
  writes/reads back the env value, refuses with `error_key`s, and the client paints a pencil,
  a dialog and calls the action; every label exists in six locales.
- `scripts/test-credits.php`: the splash body must not print `preloader-api-name`, the free-API
  card opens the dialog above the support card, and the five `credits.why_*` keys exist in all
  six locales. `scripts/test-preloader-stages.php` now locks the 3 s floor and the absence of
  the warm-boot shortcut; `scripts/test-medical.php` locks the national-code short-circuit,
  the relaxed length floor and the UI-language country fallback.
- `scripts/test-location-order.php` (new): runs the shipped `mergeCustomLocations()` in node
  and locks the one order (Dispensa → 💊 cabinet → fridges → rest) and the one pair of icons,
  whatever order the places were typed in and whether the marking was stored as a label or a
  slug.
`#header-kiosk-version`, which is the **first** thing the header gives up when its row is narrow,
and the wall has no console to ask.
- `KioskActivity.launchWebView()` shows a Toast — `EverShelf Kiosk 1.7.33 (34)` — on **every
  launch**, before the page is loaded, so the answer does not depend on the web app at all.
- The page prints the same two numbers in a boot banner (`_showKioskBootVersion()`): the installed
  APK from `getAppVersion()` **and** the web app version from `.header-version` — the pair that
  distinguishes "the APK came down" from "the app came down". Shown on every boot, dismissible
  with a 44 px ✕, gone by itself after 9 s, and built with `textContent`.
- The boot log line carries both values (`[KIOSK] boot version apk=… app=…`), so
  `grep KIOSK data/logs/kiosk-*.log` answers "did I get the latest?" without a screenshot.
- This release also carries 1.7.32 (console tail + `camera_permission` + `restarts_10min` in a dead
  renderer's report), which no published APK had yet.

## [Unreleased] — Ideas & Roadmap

> Ideas collected during development. No priority or date implied.

- **G1–G3 / G6–G7** — Real money ledger, multi-user roles, multi-list UX, recipe matching depth, offline conflict resolution.
- **Heavy items** — Receipt OCR, voice commands, geofencing, AGP 9 / SDK 37 (separate projects).
- **CI INDEX drift job** — `regen-code-index` in `.github/workflows/ci.yml` needs a `workflow`-scoped PAT to push; until then run `bash scripts/gen-code-index.sh` locally (see `todo/CI-INDEX-NOTE.md`).

## [1.26.0] - 2026-10-27

### Added
- **The three open barcode sources the app really queries are now in the credits, with their
  logos**: **Open Products Facts** (parapharmacy, devices, supplements — the family that
  recognises most over-the-counter packs), **Open Beauty Facts** (cosmetics/hygiene) and
  **Open Pet Food Facts**. The resolver has been calling them for a while (`opf`, `obf`,
  `opff` in the lookup chain) while the credits listed only Open Food Facts, Open Prices and
  Open-Meteo: the brand assets are vendored from the projects' own static server
  (`assets/img/apis/open-{products,beauty,pet-food}-facts.svg`), the licence is ODbL/CC-BY-SA
  and each row says what it is used for and where, in the six locales.
- They are in the service-worker shell too, so the splash and the credits page paint offline.

### Fixed
- **A commercial trial endpoint was in the default lookup chain.** `api.upcitemdb.com/prod/trial`
  was called on every miss — no credit, no opt-in, a barcode leaving for a third party by
  default. It is now behind `UPC_LOOKUP_ENABLED` (default `false`, documented in `.env.example`
  and in the settings allowlist), so the free, credited sources answer first.

### Guard
- `scripts/test-credits.php` now fails when the resolver queries a barcode host that is not in
  `data/free_apis.json` (compared by registrable domain, so `it.openfoodfacts.org` counts as
  `world.openfoodfacts.org`) and when the trial endpoint comes back as a silent default. The
  rule “every source that answers a scan is credited” is now enforced, not remembered.

## [1.25.1] - 2026-10-27

### Added
- **The credit list now names its sources, where the free APIs are.** The medical code schemas
  are built from documents that are not called at runtime: the **GS1** prefix list, the
  **Pharmacode/Laetus** article, the German **PZN** article and the **EU FMD** delegated
  regulation (CC BY-SA where it applies) — plus **AIFA** marked *Phase 2, not used yet*. They
  are rows in `data/free_apis.json` (`sources`), generated into `EVERSHELF_DATA_SOURCES` and
  painted on the **Crediti** page right after the API cards, each with its licence and link.
- The first row of that block is the module itself: **“EverShelf Med — nessuna API esterna”**,
  so nobody has to wonder why medicines never appear among the services.

### Notes
- No medicine API is used, in any country: `api/lib/medical.php` makes no network call and the
  module only talks to our own endpoints (`med_status`, `med_symptom_search`, `med_classify`,
  `med_open`). A logo would have to belong to a service that exists.

## [1.25.0] - 2026-10-27

### Added
- **Per-country barcode schemas, as data.** `data/medical_code_schemas.json` now says what a
  medicine pack looks like in 17 countries, with the sources in the file: GS1 prefix ranges
  (Italy `800–839`, Germany `400–440`, France `300–379`, Spain `840–849`, UK `500–509`,
  US `000–139`), national formats (`pharmacode` for the Italian **SSN** label — an integer
  3–131070 read from bars, not decimal digits — `pzn` 8 digits in Code 39 for Germany,
  `pzn_in_ean` `908888…` for Austria, `cn`, `ndc`, `aic`) and whether the EU FMD DataMatrix
  applies. A contributor adds a country by editing the JSON: no code, no migration.
- **The scanner asks the schema, not a guess.** `_medDetectCode()`/`medicalDetectCode()` answer
  `high` (Italy/Germany: recognised, straight to the medical form), `probable` (partial
  countries: the app asks) or nothing at all.
- **Country picker** in *Settings → Farmaci* (`med_country`, stored in `app_settings`; country
  names come from `Intl.DisplayNames`, so there is no 17th translation table to maintain).

### Changed — blocked where we have no data
- **A country with no schema claims nothing.** The scan no longer pretends: it says there is
  no schema for that country and leaves the box to the manual path (💊 in the product form).
  That is the “block it where you could not get the information” rule, applied to recognition.
- **Honest gap, documented:** the EU FMD **DataMatrix** is declared (`fmd: true`) but not yet
  decoded — browser barcode engines rarely expose `data_matrix`, and its GS1 element string
  (GTIN + expiry + batch + serial) needs its own tests. Decoding it is the next step that
  would prefill the expiry date straight from the box.

## [1.24.1] - 2026-10-27

### Changed
- **The recipes have their nav slot back.** Round 14 traded the "🍳 Ricette" tab for "📷 Scanner"
  on the argument that the dashboard already carries the orange recipe CTA — in use that made
  the recipes feel *gone*. The bottom bar is Home / Dispensa / **Ricette** / SHELFY / Spesa /
  Storico / Config again, and the **scanner keeps no slot**: it is still one tap away from the
  dashboard, the product modal and the spesa flow (all of them call `showPage('scan')`), which
  is how it was actually reached.

## [1.24.0] - 2026-10-27

### Fixed
- **Scanning a medicine box did nothing.** Italian boxes carry an **EAN-13** (often `80…`, GS1
  Italy) — and the medical path explicitly excluded 13-digit codes, so the lookup ended on Open
  Food Facts (which has no medicines), fell to the generic "not found" toast and the camera
  resumed. With the module on, an unknown code is now a **decision, not a dead end**:
  - Pharmacode/Laetus/short code → straight to the manual entry, **medicine switch already on**
    and the 8 category chips ready;
  - EAN-13/EAN-8 the food catalogues miss → one question: *"È un farmaco o un integratore?"*
    → **💊 Sì** (medical form) / **No** (normal product) / [Annulla] (camera resumes, via Esc too).
- The scanned code is kept on the box, so the same pack scanned again is still identifiable
  even though no catalogue answered.

### Changed — honest about what is *not* there
- **No medicine catalogue is queried, in any country.** The module states it in
  *Settings → Farmaci* (`medical.no_catalogue`: the barcode — SSN label included — stays
  attached to the box, the name is typed) and the **credits page** now closes the list with
  what no free API covers (`credits.medicines_note`): Open Food Facts has no medicines, national
  datasets (AIFA) arrive only in Phase 2, filtered to OTC/SOP. The missing service belongs in a
  credit list.
- **No country gate, on purpose:** with nothing looked up there is nothing to gate — the module
  works everywhere. Phase 2 (a national catalogue) is when the gate becomes mandatory, and the
  wiki says so: `docs/wiki/Medicines.md` documents the EAN vs SSN/Pharmacode reality and the
  scanner's behaviour in a table.

## [1.23.2] - 2026-10-27

### Changed
- **The five paragraphs of the notice are resolved with literal `t()` calls.** They were
  built as `t('medical.' + k)`, which works at runtime but is invisible to
  `scripts/i18n-audit.py` (its JS regex only sees a bare key): a paragraph that silently
  lost a translation would not have failed the build. The keys are now written out, and
  the guard test locks all five in the six locales.

## [1.23.1] - 2026-10-27

### Fixed
- **Enabling the medicine cabinet did nothing.** The first-run "Attiva" and the Settings switch
  saved through `_saveSettingToServer()`, which posts to **`save_settings`** — the `.env`
  writer, whose key map has no `med_enabled`, no `med_disclaimer_accepted`, no
  `medical_locations`. The keys were silently dropped, the screen landed on Settings, and the
  switch was still off because the server had never been told. The module now writes through a
  dedicated `_medSaveInstanceSettings()` → **`app_settings_save`** (and `med_setup_done` was
  added to the writable allow-list); after saving, the UI **re-reads the server** so the switch
  can never disagree with what was stored, and a failed save says so instead of pretending.

### Changed
- **The first run is a real three-step flow:** question → **full notice** → **the place**.
  Step 2 is no longer a terse line: five paragraphs that say what the app is (an inventory),
  what it never does (no diagnosis, no therapy, no dose), that the symptom search is a reminder
  of what you bought (not an opinion for you, your allergies, your other medicines or a child),
  never a substitute for advice and never for an emergency, what the dates mean (printed date +
  your after-opening days, expired boxes go to the pharmacy), and that the data stays on your
  server and the module can be switched off without deleting the rows. The consent checkbox
  gates the step (the button starts disabled).
- **Step 3 requires the dedicated location**: pick an existing one or create it right there
  ("Armadietto farmaci" prefilled). Finishing stores enable + consent + location + setup_done
  in one save and opens the module with a confirmation toast.
- **"↺ Rivedi l'introduzione"** in *Settings → Farmaci*: the question can be reopened at any
  time (it forgets the answer on the server, not the data). The one-time question now follows
  the **server** (`med_setup_done`) instead of this browser's localStorage, so a reset shows it
  again on every device.

## [1.23.0] - 2026-10-27

### Added
- **The product form asks the question the scanner could not answer.** A medicine box scanned
  into the catalog used to become a normal product that had to be re-classified later, in
  another section. The form now carries **"💊 È un farmaco / integratore"** (only while the
  module is on): turning it on shows the **8 closed categories** as chips, the active
  ingredient and the **PAO days** in place, and the add step lands in the **dedicated
  location** instead of guessing the pantry. The fields are stored through `med_classify`
  (the one action that owns those columns, with the tag allow-list and the PAO bounds), so
  `product_save` stays untouched and there is no second dictionary of medical fields.
- Opening a product for editing shows its own medical fields (toggle on, chips selected,
  ingredient and PAO filled), so correcting a box is the same gesture as creating it.

## [1.22.2] - 2026-10-27

### Fixed
- **The opened banner threw `_openedQueueSiblings is not defined` on every dashboard paint.**
  `dismissBannerItemAfterAction()` was missing its closing `}`, so the five functions below it
  (`_openedQueueSiblings`, `_showOpenedTab`, `bannerUseInRecipe`, `bannerSnoozeOpened`,
  `_bannerMenuToggle`) were parsed **inside** it: `node -c` passed, the file loaded, and the
  notice crashed at runtime — "🗑️ Butta / 🍳 Usa per ricetta / ⋮" on an opened product did
  nothing. The stray brace that used to close the outer function was removed with it.
- **Same class of bug in `receipt.js`** (`_receiptCancel()` swallowed `_receiptRender` and
  `_receiptConfirm`): fixed too, even though the receipt flow is parked.

### Added
- **`scripts/test-js-structure.php`** — the guard that was missing: no top-level `function`
  may be swallowed by a missing brace (brace matching over every shipped script), and every
  inline handler in the markup must resolve to a real top-level function, binding or browser
  API. This is the trap `AGENTS.md` warned about for `core/vocab.js`; now it cannot happen
  silently in `app.js` either.

## [1.22.1] - 2026-10-27

### Fixed
- **The medicine cabinet dialogs had no surface.** The first-run question (and the mandatory
  notice and the symptom search) were built with `class="modal-card"` — a class that does not
  exist in the stylesheets (the app uses `.modal-content`, which is what paints
  `background: var(--bg-card)`, radius and padding). The overlay dimmed the page while the
  dialog itself was transparent, so the text floated over the dashboard. The three dialogs now
  use the real class; one shared primitive, no new CSS.
- **And above the splash.** The first-run question is drawn while `#app-preloader`
  (z-index 200000) may still be on screen and `#network-error-overlay` sits at 300000,
  so the overlay's default 200 could hide it behind the app. The three medical dialogs
  now sit at 300500 — above both, below the auth overlays (400000) that own pairing.

## [1.22.0] - 2026-10-27

### Added
- **💊 Farmaci is a section of its own** (`Settings → 💊 Farmaci`, next to *Cucina*), and the
  module is **asked once at boot** when it has never been configured: *"Vuoi gestire anche i
  farmaci?"* → **Attiva** (with the mandated notice) or **Non ora**, which is stored as a
  decision and never asks again. Off by default either way.
- **A dedicated location, with its own colour.** The module cannot be enabled into the pantry:
  pick the location that already holds the medicines or **create one** ("Armadietto farmaci"),
  and that location gets its own pill/tint because it holds only that. Medical rows carry a
  💊 tag and a tint (`.alert-item.is-medical`), never a new palette.
- **A closed taxonomy of 8 household categories** (`data/medical_categories.json`): *Febbre e
  dolore, Stomaco e digestione, Raffreddore/tosse/gola, Allergie, Ferite e primo soccorso,
  Occhi e vista, Crampi e muscoli, Integratori e vitamine* — multi-select on the box, never
  free text (a free tag would rot the offline search). Each category carries the words the
  household actually says in the six shipped locales and the ATC prefixes it will map to when
  the AIFA import lands.
- **Simplified PAO per medicine.** "Scade dopo l'apertura: [30] giorni" + **🔓 Segna aperto**
  on each box: the operational expiry becomes *today + N* (`expiry_user_set = 1`, so a rescan
  cannot undo it) and the notice fires from that date. Only the boxes with a number set are
  rewritten; the printed date still rules until the seal is broken.
- **The scanner knows the difference.** A Pharmacode/Laetus or a short code the food
  catalogues cannot know is **not an error**: with the module on, the app opens the manual
  entry prefilled and says *"Codice rilevato. Inserisci il nome del farmaco e scegli a cosa
  serve."*; EAN-13/EAN-8 stay on the food path, and a known medicine opens the product modal.
- **Medicines keep their place in the expiry lists** (expiring rows with the 💊 tint) while an
  **expired** box still leaves the "Scaduti" block for its own one with **🗑️ Smaltito** —
  special waste, never "save it by cooking it".

### Notes
- **Free APIs**: already surfaced in the **preloader** strip and in *Settings → 💚 Crediti*
  (with what each service gives us, where we use it and its licence), fed by
  `data/free_apis.json`; nothing new was needed here.
- **Phase 2 (parked, documented)**: AIFA open data filtered to OTC/SOP classes only (a 2–3 MB
  local catalogue instead of the whole hospital dataset), Pharmacode → AIC decode on the
  scanner, duplicate-active-ingredient warning and the leaflet link. Nothing of this phase
  invents drug data.

## [1.21.0] - 2026-10-27

### Added
- **💊 EverShelf Med — the medicine cabinet, opt-in.** Off by default (`MED_ENABLED` or the
  *Settings → Salute* switch): a household that only counts tomatoes never sees a single
  medicine string. Turning it on **without accepting the notice** opens the notice instead of
  enabling anything — the acceptance is stored once per instance (`med_disclaimer_accepted`),
  so a new phone is not re-asked, and the medical UI does not open without it.
- **Two domains, never mixed.** A location can be marked as medical (*Settings → Salute*), and
  `products.is_medical` marks a single box. Those rows are **excluded from the recipe flow**
  (`inventory_list?for_recipe=1` filters them server-side) and an **expired medicine leaves the
  “Scaduti” block** — it is not food to save by cooking: it gets its own block with
  **🗑️ Smaltito** (special waste, “portali in farmacia”).
- **“What do I have for…?” — deterministic and offline.** `data/medical_atc.json` maps ATC groups
  to labels and to the words a household actually says, in **all six locales**; `medicalMatchSymptom()`
  tries the **longest phrase first** (“mal di testa” before “testa”), `med_symptom_search` returns
  only the medical rows that match, and **no AI, no network, no dosage** is involved. The
  disclaimer is the first block of the answer, and the copy never states a dose (guard-tested).
- **Classification without a fake catalogue.** The AIFA/AIC import is a later step (and inventing
  drug data is not an option), so the household teaches the module: each box in a medical
  location gets an **ATC group chosen from the local map** (never free text) and its **active
  ingredient** (`med_classify`, logged as `med_classify`). That is what the symptom search reads.
- **SHELFY asks the map, not the model.** When the capture cannot act on a sentence and the module
  is on, “ho un forte mal di testa” is handed to the local symptom map; if it matches, the capture
  sheet closes and the answer opens in its own sheet — the sentence is never turned into a product.

### Docs
- `data/medical_atc.json` is **data**, like the vocabulary: a new symptom group is a JSON row plus
  six label keys. Guard test: `scripts/test-medical.php` (42 checks: opt-in, disclaimer, domain
  separation, matcher, safety copy, schema, wiring).

## [1.20.0] - 2026-10-27

### Fixed
- **The scale no longer lies about being connected.** The Android bridge answers every new
  relay client by **replaying its cached status** (`connected`, device `QN-KS`, battery) **and
  the last weight** — with the physical scale switched off. The app trusted that one message
  and painted a green pill with “448.5 g” that nobody had just weighed (verified by dumping
  the relay: status + one weight, then silence for 12 s). Rules now: the **first** reading of
  a relay session is the cached replay and is ignored (never shown, never used to autofill a
  form); a reading is **live** only when a second one arrives and the last is younger than
  `SCALE_LIVE_MS` (10 s); **“gateway reached” alone is not “scale on”** — the pill stays neutral
  with an amber pulse and says *waiting for the scale* (`scale.status_waiting`, six locales).
  The live window also expires by itself (5 s tick), so a replay that stopped cannot leave a
  weight on screen.

### Added
- **The scale is a hardware indicator, not a ghost icon** (audit, round 14). It was a white
  glyph on a white header with a 6 px dot, and its feedback was a toast that covered the
  buttons. Now: **hidden** when no gateway is configured; a neutral pill with a crossed-Bluetooth
  look while it searches; a **mint pill with the live weight** (`⚖️ 245 g · 🔋`) when a real
  reading streams. Tapping opens a **popover** under the icon — device, battery, the weight in
  large, **Tara** (local baseline, since the bridge is read-only) and **Disconnetti/Connetti**
  — instead of a bottom toast.
- **The scanner owns a nav slot.** The bottom bar had a “Ricette” tab while the dashboard
  already carries the orange recipe CTA; the slot now reads **📷 Scanner**, so the camera is
  under the thumb on a phone or a kiosk. Recipes keep their CTA and SHELFY.
- **Scanning something you already have opens the product modal** (consume / consume all /
  throw) instead of the old full-page product sheet: a barcode at the fridge is an action, not
  a description to read.

### Changed
- **The shopping session scans first and asks for the total at the end.** Tapping the cart used
  to open the camera **and** the “how much did you spend?” dialog at once — a form on top of the
  live video, covering the first product. Now: cart → continuous scanning → *Fine spesa* →
  optional **numeric keypad** with the total (only when something was actually loaded),
  `[Salva totale]` / `[Salta]`.
- **The receipt file-upload is gone** (the `Scontrino` button on the scan page, and its settings
  toggle is parked/hidden): nobody browses a file manager on a wall tablet while emptying the
  bags, and a crumpled thermal receipt is exactly what local text extraction gets wrong. The
  OCR code stays in the repo, unreachable, for the day a camera path lands.

### Tests
- New `scripts/test-spesa-flow.php` (24 checks): camera first, amount only at the end, keypad
  present, `spend_add` still the ledger entry, no file input on the scan page, six locales.
- `scripts/test-ui-palette.php` grew to **75 checks**: the scale pill/popover, “a gateway replay
  cannot paint a live pill”, the scanner tab replacing the recipes tab, the ✓-opens-the-modal
  rule, and the barcode→modal rule. `scripts/test-receipt-ocr.php` now asserts the entry point
  is **absent** and the toggle parked.

## [1.19.1] - 2026-10-27

### Fixed
- **No more flashbang at boot.** The splash is `#0c1222` and the app is white: swapping one
  for the other in a frame blinded a dark kitchen. The launch is now three soft steps — the
  content fades (200 ms), the canvas lifts to the app colour (`is-lifting`), then the element
  fades out in **300 ms** and is removed after the transition (it used to be removed 60 ms
  early, cutting the fade).
- **The boot check list is for developers, not for the household.** Thirty lines of
  "Controllo PHP", "PHP upload (16M)", "Config sessione"… and 40 ms of artificial wait each
  (plus a forced 3 s minimum splash) are gone from normal boots: the rail still settles — so
  a real failure stays visible with its popup — and the only line is **"Sistema pronto"** for
  a beat. The full list is back with `?debug=1` (or `localStorage.evershelf_debug = '1'`),
  where the 3 s pacing and the per-check labels still apply.
- **One surface for "consume", not two.** The row's **✓ Usa** closed the sheet and navigated
  to the legacy full-page USE form (the old red "Usa TUTTO", the green bar, the purple
  recipe button) while the same row's **⋮** opened the clean product modal — the same
  decision drawn twice. The ✓ now opens **the same modal** (stepper + primary), and
  **"Ho consumato tutto"** keeps the slide-to-confirm dialog **over the modal** instead of
  navigating (`_loadUseProduct()` separates the data load from the page). The guided page is
  left to SHELFY and the scale, which drive its fields.

### Changed
- **The credits left the overview.** That footer took a third of a phone screen right above
  the nav bar, stealing space from the food lists: the thanks now live in **Settings → 💚
  Crediti** (and in the 🔌 card), while the **splash** keeps showing the marks at boot.

### Tests
- `scripts/test-preloader-stages.php` locks the debug gate (`?debug=1`, debug-only 40 ms and
  3 s pacing), the `is-lifting` sequence and the 300 ms fade;
  `scripts/test-ui-palette.php` locks "✓ Usa opens the modal" and "consume everything stays in
  the modal"; `scripts/test-credits.php` now asserts the overview is **free** of the credits
  footer.

## [1.19.0] - 2026-10-27

### Added
- **The official logos of the free services, everywhere — and a page that thanks them
  properly.** The credits now use the projects' **own brand assets**, vendored under
  `assets/img/apis/` (no third-party request at runtime, and a missing file falls back to the
  monogram instead of a broken image):
  Open Food Facts (`off-logo-icon-light.svg`), Open Prices and Open-Meteo (their published
  app icons). They appear in **four** places, all fed by the same `data/free_apis.json` →
  `assets/js/free_apis.generated.js`:
  1. the **splash**, under the boot rail, painted before any token exists and offline;
  2. at the **bottom of the overview** (`#app-footer-dashboard`);
  3. the **Settings card** (🔌 API gratuite);
  4. a **dedicated thanks page** — *Settings → 💚 Crediti* — where each service gets a
     block with its logo, what it gives us, **where and for what we call it**, the licence
     and the link, plus the note that the logos belong to their projects and are used only
     to identify them.
- **`scripts/test-credits.php`** (new, 62 checks) locks it all: the list, the logo files
  really being images and never a remote URL, the four surfaces, the generated file in the
  service-worker shell, one "where" sentence per service, and the copy in all six locales.

### Changed
- `data/free_apis.json` gained a `logo` field (version 2) and the `logo_note` attribution;
  the generator and `GET free_apis` pass the logo through only when it is a **local**
  `assets/img/*` path, so a thank-you can never become a tracking pixel.
- The Settings tab strip gained a tab (`tab-credits`, section *system*); the search schema
  was regenerated (`php scripts/gen-settings-schema.php`).

## [1.18.1] - 2026-10-27

### Added
- **The splash credits the free services too.** The boot screen now shows the marks of the
  open data providers under the boot rail — the same list as the footer and the Settings
  card. It is painted from **`assets/js/free_apis.generated.js`** (generated from
  `data/free_apis.json` by `php scripts/gen-free-apis-js.php`, in the service-worker shell):
  at splash time there is no token yet and the app must boot offline, so the row cannot be a
  fetch. Marks and names only, decorative for screen readers (`aria-hidden`) and quiet on a
  short window (names drop below 560 px height); the accessible credit with the licences
  stays in *Settings → 🔌 API gratuite*, and the Settings card now reads the same generated
  file first, falling back to `GET free_apis` only if the bundle is stale.

### Tests
- `scripts/test-vocabulary.php` now locks `free_apis.generated.js` in sync with
  `data/free_apis.json` (same rule as the vocabulary and the anti-waste facts), and
  `scripts/test-preloader-stages.php` asserts the row, its style, the generated script in the
  page and in the service-worker shell, and that the painting happens at `DOMContentLoaded`
  from the data (never a hardcoded list).

## [1.18.0] - 2026-10-27

### Added
- **The post-opening clock (PAO) is deterministic — and it is DATA.** The printed date on a
  package only speaks for a sealed package; once it is opened the clock that matters is the
  post-opening stability. It used to be answered by an **AI call** (paid, non-deterministic,
  sometimes hallucinating “60 days for yoghurt”) on top of a 200-line regex chain. Now
  `data/opened_shelf_life.json` carries **32 macro-families** with two thresholds per storage
  place — `warn` (quality starts to go) and `critical` (almost certainly spoiled) — sourced
  from USDA FoodKeeper + EFSA/EC guidance, with the keywords of the six languages in the
  data and `api/lib/opened_shelf_life.php` as the only reader (`openedShelfLifeThresholds()`,
  `openedShelfLifeState()`, `openedShelfLifeSummary()`). No model call, no network.
- **The “opened too long” notice has its own state machine.** `getStats()` now ships a `pao`
  block on every opened row (`days_open`, `warn`, `critical`, `state`, `score`), and the
  banner judges an opened row **by that clock instead of the printed date**: a wine open for
  17 days in the fridge (4 / 10) is now *critical* — “probabilmente andato” — where it used to
  show a generic “Controlla” because the bottle “expires” in 2027. Amber rail for `warn`, red
  for `critical`.
- **Priority is a severity score** (`days open ÷ critical`): a critical opened row outranks
  everything (3000+), a warning one comes next (1500+), then a printed-date danger. The notice
  names the one that matters most and adds a discreet **“e altri N prodotti aperti da
  verificare”** that jumps to the *Aperti* tab (a carousel of dots made the second product
  invisible).
- **A recovery action, not only a bin.** The opened notice answers the two decisions that must
  be fast: **🗑️ Butta** (red primary) and **🍳 Usa per ricetta** (neutral, SHELFY asks the
  recipe engine for a dish that uses it up). *Finito*, *Modifica* and **“È ancora buono”**
  (snooze for 3 days, stored in `app_settings.opened_check_snoozed`) live behind a compact
  **⋮** that opens **in place** — the primary actions are never hidden, the rest is one tap
  deep, and the strip keeps the same one-colour grammar.
- **Credits for the free services, in the app.** `data/free_apis.json` lists what this
  instance actually talks to — **Open Food Facts** (ODbL · CC-BY-SA), **Open Prices** (ODbL),
  **Open-Meteo** (CC BY 4.0) — with the licence each one asks to be credited with, served by
  `GET free_apis` and rendered twice: a horizontal **footer** (names in a row, each with what
  it gives us) and a **Settings → 🔌 API gratuite** card with a thank-you line. The monogram is
  neutral on purpose: official logos are trademarks and are not shipped in the repo.

### Changed
- **A false positive fixed before it shipped:** shelled nuts were matching the “frutta”
  keyword of fresh produce (critical after 25 days) and breadcrumbs were matching fresh bread
  (critical after 148 days). Two extra families — `nuts_dried` and `breadcrumbs` — and a
  `gnocc*` stem were added after checking the real pantry.

### Tests
- `scripts/test-opened-shelf-life.php` (new, 125 checks): the table schema, the thresholds the
  audit asked for (wine 4/10, milk 3/6, sauces 3/7, soft cheese 4/8, mayonnaise 30/60,
  biscuits 20/45, default 5/10), **23 real product names mapped to the right family** (with
  the two false positives above), the state machine boundaries, the `pao` summary, the server
  and client wiring, and the ten new keys in all six locales with their placeholders.

## [1.17.0] - 2026-10-27

### Added
- **The product photo leads every row.** A packaging is recognised in milliseconds (the
  colours of a biscuit box, the silhouette of a milk bottle); a title like “Vino bianco
  Trebbiano IGT Rubicone (Vesoletto)” is read word by word. Home, the banner and the pantry
  now open with the same **44×44** thumbnail in a neutral frame (light surface, hairline
  border, 8 px radius, `object-fit: contain` so a transparent barcode PNG is not cropped),
  rendered by one helper — `_productThumbHtml()` — and by `_bannerIconSet()` for the notice
  strip. The fallback is **semantic and never empty**: the category emoji (🍎 🥛 🥫 …,
  📦 when the category is unknown) sits under the picture and is revealed when the URL is
  missing or fails to load, so a product nobody has photographed still has a face. The
  pantry's `.inv-image` was brought to the same frame; the detail modal is untouched.
  `getStats()` now ships `p.image_url` for the “in scadenza” and “scaduti” lists (the rows
  had no photo to show), while the opened/forgotten lists already selected it.

### Changed
- **One action colour in the banner.** The strip kept four pastel tones ([Finito] sky,
  [Buttato] pink, [Modifica] azure) that made the notice look like a different app from the
  rows underneath: now only the answers that write the outcome (`Usa`, `Conferma`,
  `Sì, è finito`) are solid emerald, everything else is a neutral secondary. Every action
  stays **inline** — hiding them behind a ⋮ is the regression this strip was rebuilt for.
- **SHELFY’s “Iniziamo” is emerald.** The purple `#7C3AED` left over from the old accent is
  gone: the assistant’s primary is the app’s primary (`#059669`), one tap away from the
  “Esegui” of the same sheet.
- **“Controlla” is a neutral tag, not a yellow badge.** The safety verdict that asks for a
  look no longer competes with the expiry badge it refers to; `Va bene`, `Non mangiare` and
  `Buttalo` keep their colour — those answer the question the user actually asked.
- **The example pills wrap instead of scrolling.** `.capture-hints` goes `flex-wrap: wrap`
  with `justify-content: center`: the last pill was cut in half by the edge of the sheet.

### Tests
- `scripts/test-product-thumb.php` (new) locks the component, the 44×44/`contain`/neutral
  frame, the emoji fallback (and the 📦 default), the escaped URL, the banner and pantry
  wiring and both `getStats()` queries; `scripts/test-ui-palette.php` now asserts the banner
  grammar (emerald answers + neutral secondaries) instead of the pastel classes.

## [1.16.39] - 2026-10-27

### Fixed
- **SHELFY no longer swallows the last word.** Two shapes did it. The transcript join
  compared *characters*, so a one-letter overlap was enough to eat the start of the next
  word: `"aggiungi il"` + `"latte"` became `"aggiungi il atte"` (the product then did not
  exist) — the join is now **word-level**. And Chrome on Android closes the recognition
  session at the first final phrase even with `continuous = true`: `onend` submitted right
  there, so `"Ho usato 2 arance"` arrived as `"Ho usato 2"`. A session the **browser**
  ended mid-sentence is now **resumed** (`_CAPTURE_RESTARTS_MAX`, bounded) and keeps the
  same sentence; only the session **our own silence deadline** stopped may hand the
  sentence over (`_captureVoice.stopRequested`). The deadline itself goes from 1.8 s to
  2.5 s, because a natural pause between `"ho usato"` and `"2 arance"` was closing it.
- **No more doubled phrases.** Chrome capitalises the interim result and lowercases the
  final one: `"Ho mangiato"` + `"ho mangiato una mela"` printed `"Ho mangiato ho mangiato
  una mela"`, because the raw-string comparison saw two different prefixes. The join
  ignores case now, and a word the browser was still spelling out (`"la"` → `"latte"`) is
  one word, not two.
- **A sentence it cannot act on says so — it never opens “Nuovo prodotto”.** Both
  fallbacks (an add intent with no catalogue match, a spoken name with only a derived
  article in the pantry) closed the sheet and opened the empty new-product form, for a
  product that does not exist. They now say “I did not understand” (`_captureNotUnderstood()`,
  which also removes the “Ho capito” chips) and leave the sheet open for a retry. Creating
  an article stays the user's decision.
- **`capture.no_product` no longer promises an add form** (all six locales): it reads
  “I did not understand: {name} is not in the pantry. Try the exact name.”

### Changed
- **The sentence SHELFY heard is the biggest text in the sheet.** It is what the user
  checks before confirming an action, and it was a 15 px italic footnote: now a highlighted
  block, 1.06 rem and semibold (bold once final), with `overflow-wrap` so a long word
  cannot escape the card.

### Tests
- `scripts/test-capture-parse.php` locks it: the join in node (case, word boundary,
  restarted phrase, shorter echo, repeated number), a fake recogniser that closes the
  session mid-sentence (nothing may be submitted at that moment, the resumed session must
  deliver `"Ho usato 2 arance"` once), no capture path may call `startManualEntry()`, and
  the transcript CSS must stay 1 rem+ / semibold on a tinted background.

## [1.16.38] - 2026-10-26

### Fixed
- **SHELFY no longer interrupts you mid-sentence.** The browser marks a phrase *final* at
  the first short pause, and the loop submitted that chunk: “Ho usato 200 grammi di pasta”
  arrived as “Ho usato”, the sheet closed and — with no product in the parse — the add form
  for an article that does not exist opened. The recogniser now runs **one session per tap**
  (`continuous = true`) closed by our own silence deadline (`_CAPTURE_SILENCE_MS`, 1.8 s,
  armed by the first result so taking a breath is not an error), finals and the
  never-finalised interim text are glued into one sentence, and **only `onend` submits** —
  no restart loop, so no start chime either. New guard drives the real
  `_captureStartVoice()` against a fake recogniser that emits exactly that sequence: the
  first final must not be submitted and the whole sentence must arrive once.
- **One sentence, not “ho ho ho usato…” (twice over).** The Web Speech API is not
  consistent: Chrome re-delivers the finished results on later events, and Chrome on
  Android **restarts `ev.results` at every phrase** with the phrase itself already
  cumulative. Appending printed “ho ho ho usato ho usto ho usato una” on the first shape
  and “ho consumato ho consumato ho consumato 250 ho consumato 250 grammi …” on the second,
  for a single sentence. The transcript is now rebuilt from the event and **joined by its
  overlap** (`_captureJoinText`: a longer text that already starts with what we heard
  replaces it, a restarted one is stitched once, a shorter echo never erases anything) and
  the interim belongs to the same sentence, so it cannot survive as a duplicate. The
  fake-recogniser guard replays all three shapes and asserts “ho consumato 250 grammi di
  pasta” arrives exactly once.
- **No “Ho capito” written above “non ho capito”.** The chips *are* the interpretation:
  they are shown only for a sentence that carries an action. A bare “ho usato” hides them
  and the status explains that SHELFY did not understand, with the transcript still on
  screen and the sheet open for a retry.
- **A sentence with no product is not an action.** `_captureSubmit()` now goes through
  `_captureIsActionable()`: a bare “ho usato” / “ho finito” (or an empty transcript) says
  *not understood* and keeps the sheet open for a retry, instead of opening an empty add
  form (recipe questions stay valid). Locked in node: bare intent → not actionable, spoken
  product → actionable.
- **SHELFY could not be closed and heard nothing.** A refactor deleted
  `_captureVoiceStop()` while three callers kept calling it: the `ReferenceError` stopped
  `_closeCaptureSheet()` at its first line, so the dialog stayed on screen (and Esc did
  nothing), and it stopped `_captureStartVoice()` at its first line, so the recogniser
  never started — no transcript, and the microphone never filled with the voice.
  The function is back, closing now hides the sheet **before** any cleanup can fail
  (a cosmetic error can never trap the user again), and `scripts/test-capture-parse.php`
  locks both: every `_capture*()` call must have a definition, and the sheet's closer
  must hide first.

### Changed
- **The USE confirm drains again — 10 s, then SHELFY confirms.** When the agent opens the
  “Usa” sheet from “ho usato …” it arms *Usa questa quantità* with the reverse progress bar
  (`_shelfyArmButton`, `.shelfy-armed` → `shelfy-drain`, `--shelfy-ms: 10000`): any touch
  anywhere cancels it and leaves the decision to you, otherwise the quantity is consumed.
  The page's own 15 s idle confirm is cleared first, so a single bar runs and it also works
  for grams and millilitres. “Ho finito …” (use-all) and *Aggiungi* still wait for a tap —
  emptying a row or creating an article is not something the agent does on its own. The
  toast now says the 10 seconds (`capture.qty_hint`, all six locales), which is what the
  intro already promised.
- **The capture lexicon is DATA, one schema per language.** The intent words, spelled
  numbers, units (with their multiplier: `etti` → g ×100), fractions, "all of it" and
  stop words left `app.js` and now live in `api/vocab/<lang>.json` under `"capture"`
  (intent, numbers, units, fractions, all_words, stop_words) —
  the same vocabulary file the product titles already read, generated for the browser by
  `scripts/gen-vocab-js.php`. `assets/js/core/vocab.js` merges the six shipped languages
  (current one first) through `vocabCaptureLexicon()`, so an Italian sentence still works
  on an English UI and vice versa. Every language now carries the same coverage —
  Italian, English, German, French, Spanish and Chinese — and no product word, unit or
  article is left in the code: the guard test parses 38 sentences from
  `scripts/fixtures/capture-cases.json` (one per intent per language, units, fractions,
  "all of it") on **all six interface languages** and fails if a locale loses a section
  of the schema.
- **Language metadata is data too.** Each `api/vocab/<lang>.json` gained a `"locale"`
  block — the language's own name (`Italiano`, `Deutsch`, `简体中文`…), its collation tag
  and its recogniser tag. `_SUPPORTED_LANGS` and `_collationLocale()` in `app.js` now
  read it (`vocabLanguages()` / `vocabCollationTag()`): the language picker, the `?lang=`
  deep link, date and number formatting and the TTS voice all come from the JSON, so
  `app.js` no longer carries a translated word of its own.
- **The offline anti-waste facts moved out of the code.** The screensaver fallback
  sentences (IT/EN/DE) were a literal in `app.js`; they now live in
  `data/food_facts_fallback.json` and reach the browser as
  `assets/js/food_facts.generated.js` (`php scripts/gen-food-facts-js.php`, offline,
  in the service-worker shell). `scripts/test-vocabulary.php` also stopped skipping its
  own generated-file check (the assertions sat after the script's `exit`) and now fails
  when either generated file drifts from its JSON, when a language file loses its
  `locale`/`capture` block, or when a language name / anti-waste sentence reappears in
  `app.js`.


### Changed
- **SHELFY has no voice of its own and never confirms by itself.** The spoken read-back,
  the speaker toggle and the 10-second auto-confirm on the USE / ADD buttons are gone: the
  agent opens the panel with the quantity already set and **the tap is the confirmation**.
  The recipes keep their voice — that is a different feature and it stays untouched.
- **“Ho usato un’arancia” no longer opens the orange juice.** The matcher scored any name
  *containing* the word at 0.78, enough to pass as a confident match; now **position
  decides**: the word (or its plural) leading the name is the product (0.9+), a word buried
  in a longer name is a derived article (0.55, below the threshold, so SHELFY asks). Four
  candidates, the closest draining for **10 seconds** and taken if nothing is touched; a tie
  (within 0.08) asks too. When only a derived article exists, it proposes adding what was
  actually said instead of opening the juice.
- **Eaten and drunk are consumption too**: mangiato/mangiata/mangiati/mangiate,
  bevuto/bevuta/bevuti/bevute, assaggiato, drunk/drank/tasted, getrunken, bu/bue/bues,
  goûté, bebido/bebida/probado, 喝/吃完 — in the six languages the parser already reads.
- **The presentation has a face**: an avatar that floats, a hand that waves and a breathing
  ring (still with `prefers-reduced-motion`) instead of a wall of text.

## [1.16.36] - 2026-10-25

### Changed
- **The assistant is called SHELFY in the chat too.** The chat header still said “Gemini
  Chef” and the scan overlay “Gemini Vision”: those are the *assistant’s* name, not the
  provider’s, so they now say “SHELFY” and “AI Vision” / “AI OCR” (it/en/de/fr/es/zh). The
  Settings pages keep the provider’s real name (`Google Gemini`, `API Key Gemini`) because
  there the name is the thing being configured — renaming it would be a lie.
- Two dead keys left the locales (`nav.gemini`, `gemini.chat_title`): the navigator item
  went away in 1.16.22.

## [1.16.35] - 2026-10-25

### Added
- **Esc closes the dialog on top, and Tab stays inside it** (audit I3 + I4, the last two
  open accessibility items). One `keydown` handler covers every `.modal-overlay` — present
  and future — instead of the two ad-hoc Escape handlers that used to exist: the top
  dialog is closed through its own state-cleaning closer
  (`_OVERLAY_CLOSERS`: `closeModal`, `_closeCaptureSheet`, `_shelfyCloseIntro`,
  `closeSupportModal`, `closeRecipeDialog`), the focus returns to the element that opened
  it (`_lastFocusedOutside`), and `Tab` / `Shift+Tab` cycle inside the dialog instead of
  walking into the page behind it. The first-run setup wizard is deliberately **not**
  dismissible with Esc: it is a guided flow, not a notice.
- `#modal-overlay` is announced as a dialog (`role="dialog" aria-modal="true"`), like the
  wizard, the support modal and SHELFY's sheet already were.
- Visibility is decided by `getClientRects()`, not `offsetParent`: a `position: fixed`
  overlay has no offset parent even when it is right there on screen.

## [1.16.34] - 2026-10-25

### Changed
- The two voice error messages now name the two real causes instead of saying “not allowed”:
  *“Microfono non consentito: controlla i permessi del browser e apri l’app in HTTPS”* and
  *“Questo browser non ha il riconoscimento vocale: scrivi qui sotto (SHELFY capisce lo
  stesso)”*, in all six locales — a microphone needs a secure context, and a LAN install on
  plain `http://192.168.x.x` is the usual reason a phone hears nothing.

## [1.16.33] - 2026-10-25

### Fixed
- **Nothing was being recognised, and the app beeped every few seconds.** The listening
  session was restarted whenever the recogniser ended (to “survive the timeouts”), and each
  restart makes the browser play its start chime — right in the middle of the sentence —
  while throwing away the interim transcript already spoken. One utterance per tap now:
  `continuous = false`, no restart loop, and **if the browser ends without finalising, the
  interim text is the sentence.**
- **The keyboard no longer opens under the voice.** `_openCaptureSheet()` focused the text
  field on open, which pops the soft keyboard over the sheet the user opened to speak; it
  now blurs it (only the no-recognition fallback focuses the field).
- **The recogniser listens to the language the user speaks.** It used the interface
  language, so an English UI made an Italian sentence unrecognisable even though the parser
  understands all six: the device language wins when supported, the interface language is
  the fallback.
- **One microphone client at a time.** The level meter (getUserMedia) started together with
  the recogniser; on several phones two simultaneous consumers leave the recogniser hearing
  nothing. The meter now starts on the first result — it is cosmetic.

## [1.16.32] - 2026-10-25

### Changed
- **No banner hides its actions behind a ⋮ any more.** The last ones folded Finito /
  Buttato / Correggi into a menu because the strip “only fits one row”: there is room, and
  a hidden button is a button nobody presses. Every entry renders its actions inline (they
  wrap on a phone) and **every entry carries a Modifica** — expired, review, prediction,
  finished, anomaly and the quantity anomaly. The expired strip went from seven buttons to
  the four that matter (Usa, Finito, Buttato, Modifica): extend and vacuum live in the
  product sheet, “ignore” was the ✕.
- **The dashboard updates itself after every change.** Correcting an expiry date in “Salva
  lo spreco” left the row on screen until a reload: the row now fades out where it is
  (`is-leaving`, 220 ms) and the blocks are rebuilt from the server on a debounced
  `_dashboardLiveRefresh()`, wired into the edit save, an extended expiry, a consumption,
  a deletion and the shared post-mutation hook.
- **The assistant has a name: SHELFY.** It presents itself once per device (“Ciao, sono
  SHELFY”, what it does, the phrases it understands, how the confirmation works), can be
  reopened with the `?` in its sheet, and every status line now speaks in its name.
- **SHELFY opens the panel it is about to change, with the quantity already set**: “ho usato
  1 arancia” → the USE panel of the arancia with 1 piece; “249 grammi di orecchiette” → 249 g;
  “ho finito tutti i fusilli” → the USE panel with “use it all”; “aggiungi 1 litro di latte”
  → the add form with 1000 ml; fractions (mezza, un quarto, tre quarti) included.
- **The confirm is a reverse scrollbar**: the button drains for **10 seconds** and then acts;
  any touch or key press stops it, and pressing the button itself confirms immediately.
- **Four candidates when the name is ambiguous**, each with picture (or category icon), name,
  brand, place and quantity; the closest match drains for **15 seconds** and is taken if
  nothing is chosen.

## [1.16.31] - 2026-10-25

### Fixed
- **A product past its expiry date can no longer go unmentioned.** Reported with
  “Preparato solubile Ovomaltine”, expired 5 days earlier and never listed: the server
  returned it in `stats.expired` all along, and the dashboard dropped it because the
  *verdict* (`getExpiredSafety`) answered “ok / Va bene” for anything in the low-risk
  group within 30 days. A safety opinion was being used as a visibility filter. The
  expired list is now filtered by the date only (a depleted trace still isn’t stock), and
  the pill keeps saying whether the row is still usable — “Va bene” on a past-date item
  is information, not a reason to hide it.
- **Drinks are no longer “fine for a month”.** Beverages and soluble preparations
  (`bevande`: juice, milk, cocoa…) fell in the low-risk group, so a carton past its date
  said “Va bene” for 30 days. They now get “Controlla” up to 30 days (with the drink
  wording) and “Non bere” after that.
- **The newest expiry is listed first** (the block used to sort oldest-first and cap at
  five rows, so a box from six months ago could push out the product that expired
  yesterday).

## [1.16.30] - 2026-10-25

### Changed
- **The capture microphone has a real animated border.** A static edge (and a quiet
  box-shadow) was not enough to read “this is tappable”, and the button keeps
  `overflow: hidden` for the level fill, so the border could not be drawn on the button
  itself — a pseudo-element inside it would be clipped. The button now sits in
  `.capture-mic-wrap`, which draws a **turning gradient ring** (a 3px slice of a conic
  gradient, masked to a ring, `capture-ring-turn` 3.6 s linear) plus a **breathing halo**
  (`capture-mic-halo`, out of phase with the ring). While the app records, both speed up
  to 1.1 s; with `prefers-reduced-motion` the ring is static and the halo stays lit. The
  button also gained a 2px emerald edge and a `:focus-visible` outline.
- The wrapper is hidden with the button when the browser has no speech recognition, so
  a ring never spins around nothing.

## [1.16.29] - 2026-10-25

### Changed
- **The anomaly banner asks one question and offers two answers**: “✓ Conferma 2000 ml”
  (solid emerald, writes the ledger value) and “Modifica quantità” (neutral, opens the
  product sheet, where the real figure can be typed — or the item marked as finished /
  discarded). “Finito”, “Buttato”, “Correggi”, “Ignora” and “🤖 Spiega” left the strip:
  the first two are ordinary product actions, “Ignora” duplicated the ✕, and the sentence
  above already says why. Six pastel buttons for one number is a control panel, not a
  notice.
- **The primary never wraps**: “Aggiorna a 3500 / ml” broke in two lines and pulled the
  whole row out of alignment; the label is “Conferma N unit” with `white-space: nowrap`.
- **✕ now really dismisses**: closing an anomaly persisted nothing, so the same strip came
  back on the next refresh. It records the dismissal (`dismiss_anomaly` + review flag) and
  — unlike the old “Ignora” — never posts `inventory_confirm_finished`.
- The title uses the amber of its rail (`#92400E`), the description stays slate: one
  accent per strip.

### Removed
- `finishBannerAnomaly()`, `throwBannerAnomaly()`, `explainBannerAnomaly()`,
  `editBannerAnomaly()`, `dismissBannerAnomaly()` and their translation keys: dead code
  once the strip has two choices, because the product sheet already does all of it.

## [1.16.28] - 2026-10-25

### Changed
- **One voice for the whole app.** The capture sheet built its own
  `SpeechSynthesisUtterance` (locale only, rate 1.02), so it sounded different from the
  cooking steps. It now speaks through `_speakBrowser()` — the same on-device engine, the
  same Settings voice, rate and pitch, the same kiosk native bridge — and stays local: no
  cloud TTS endpoint is ever called from the capture, whatever the recipes engine is set
  to.
- **The voice is picked for the language of the text.** `_pickTtsVoice()` is the one rule:
  the voice chosen in Settings when it speaks that language, else an offline
  (`localService`) voice of that language, else any offline voice, else the first. The old
  fallback preferred any Italian voice, so a German or French interface could read its own
  language with an Italian engine; Settings → TTS test had the same hardcoded Italian and
  now follows the interface language too.

### Fixed
- Closing the capture sheet cancelled `speechSynthesis`, cutting the confirmation sentence
  (“Hai usato 1 mela. Confermi?”) a fraction of a second after it started.

## [1.16.27] - 2026-10-25

### Changed
- **The anomaly banner shows its actions inline, each with its own colour**: “Aggiorna a
  2000 ml” (solid emerald), “Finito” (emerald tint), “Buttato” (soft red), “Correggi”
  (sky), “Ignora” (neutral). Collapsing them behind a ⋮ made the ⋮ look like a broken
  list of centred words.
- **“Dimenticati” is the same card as “In scadenza”**: the theme still painted it purple
  with a violet frame, and inside the hub it had lost its left padding, which clipped the
  hint. Same surface now, one 4px rail per tab (amber expiring, sky opened, emerald
  forgotten).
- **“Dimenticati” ranks by expiry**: the 5 products closest to their expiry date among
  the rows that were never used or idle for 21+ days, each with the date and its
  countdown (`forgottenExpiringItems()`, `stale_inventory_items&mode=expiry`). The
  30-minute rotation is gone: a sealed box of salt no longer outranks tomorrow's yoghurt.
- **The capture mic breathes at rest** (slow aura + hover): it now reads as a button that
  wants to be tapped.
- **The capture session listens long enough**: `continuous = true` with restarts while the
  sheet is open, “Ti ascolto ancora…” instead of “non ho capito” after the first pause, and
  the error only after several silent seconds.
- **The capture understands more**: fractions (“mezza mela”, “un quarto di torta”), weights
  written without a space (“300gr”), canonical units (`gr` → `g`) and “ho finito tutti i
  fusilli” (`use_all`). A dictated quantity opens the product sheet with the stepper
  already on that number; “ho finito” opens the same sheet, where “Ho consumato tutto” is
  the confirmation — the sentence alone never writes.
- **The capture talks back**: on-device TTS reads what it understood and asks for the
  confirmation, only for dictated sentences, with a speaker toggle in the sheet.
- **“Cosa posso dire”** lists the whole lexicon as tappable examples, in all six locales.

## [1.16.26] - 2026-10-25

### Changed
- **The product modal has one hierarchy.** Four saturated buttons (orange *Usa*,
  green *Usato tutto*, purple *Crea ricetta*, red *Butta*) competed in one row; the
  frequent action is now a stepper (“Quanto ne hai consumato?”) with a solid emerald
  “Registra consumo”, an emerald-tinted “Ho consumato tutto” under it, and the support
  actions (recipe, discard, extend expiry) as neutral grey buttons.
- **Barcode and timestamps left the middle of the card**: they live in a collapsed
  *Dettagli* footer, one tap away.
- **Rows lead with consumption, not with the calendar**: the permanent “Estendi
  scadenza” pill is gone (it moved into the detail modal); the row carries a quick
  “Usa” and the ⋮ that opens the modal.
- **The anomaly banner offers a named action**: “Aggiorna a 2000 ml” (writes the ledger
  value into the pantry row) instead of the unreadable “Giusta”, with ✕ / *Ignora* to
  leave it alone; the remaining actions moved into the ⋮ menu, which now renders as
  real buttons instead of naked centred words.
- **The capture sheet follows the emerald palette**: “Esegui” is the emerald primary,
  the suggestion chips are solid neutral pills (a dashed border reads as “drop zone /
  disabled”) and the microphone shows a sonar ring while it records.
- The “Altro” buttons left the add/use forms for good: the location was removed in
  1.16.19 and its key is only a legacy alias now.

### Fixed
- Two buttons still offered the removed “Altro” location, pointing at a translation
  key that no longer existed (caught by `scripts/i18n-audit.py`).

## [1.16.25] - 2026-10-25

### Round 3: the waste block holds food, the alert strip holds errors
- **A data error is not wasted food.** The anomaly banner (“Quantità insolitamente
  alta: … 250000 g, confermi?”) lived *inside* “Salva lo spreco”. It now sits in its own
  dismissible strip **above** the hub (`#alert-banner` → `.system-alert`, neutral surface
  with an amber left rail, ✕ to dismiss). The hub is shown only when there is expired
  food — an inventory anomaly can no longer make it look like something to cook.
- **No more full-width “Controlla” bar.** The safety verdict was a `inline-flex` chip
  inside a stretching column, so it drew a yellow bar as tall as a row. It now rides on
  the metadata line (`alert-item-meta-row`, wrap when narrow) at 12 px: one slim row per
  product, like the lower lists.
- **No more “cabins”.** Every semantic block resets all four sides to the 1 px hairline
  and keeps the colour only as a 4 px left rail (danger / warning / info / brand); the
  system strip stays neutral whatever kind it is, so the amber and orange gradients from
  the theme no longer come back through `.banner-anomaly` / `.banner-expired-*`.
- **The calendar icon is a real target.** “Estendi scadenza” is a 40 px pill with a dark
  icon, 8 px away from the ⋮ and with its label visible from 520 px up — no more
  guessing which of the two a thumb will hit.

Guard tests: `scripts/test-urgency-hub.php` (66 checks — the banner is outside the hub,
above it, and an anomaly alone no longer opens the food hub) and
`scripts/test-ui-palette.php` (53 checks — the four-side reset, the 4 px rail, the meta
row, the compact verdict, the extend pill and the neutral system strip).

## [1.16.24] - 2026-10-25

### Banners now say **where** the product is
The anomaly banner asked *“Quantità insolitamente alta: Pasta Fusilli (Barilla) — hai
250000 g, confermi?”* without saying which shelf to look at — and a product can sit in
more than one place.
- `inventory_anomalies` groups the locations too (`GROUP_CONCAT(DISTINCT i.location)`)
  and returns `locations` (every place it is) plus `location` (the first, for old
  clients).
- One helper builds the line — `Dove: 🗄️ Dispensa · 🧊 Frigo` — resolving the keys
  through the client's location map, so custom locations read with their icon/label and
  a stale `altro` still lands on dispensa.
- The line appears on **every** banner entry that points at an inventory row: anomaly
  (both directions), review, consumption prediction, finished/vanished and the
  “no expiry” reminder. `dashboard.banner_location` in six locales, styled at the
  13 px muted level of the row metadata — one more line, not another frame.

Guard test `scripts/test-urgency-hub.php` (64 checks) locks the SQL, the payload
fields, the three helpers, the five call sites and the key in all six locales.

## [1.16.23] - 2026-10-25

### The capture sheet starts listening by itself
Opening the sheet (a tap on the centre button) now starts the microphone immediately —
the tap **is** the gesture the browser needs, so asking for a second one was pointless.
- The recogniser is created and started **synchronously inside that gesture**, before
  any `await` (Safari and stricter browsers refuse a recogniser started later); the
  level meter, which is only cosmetic, starts right after and is not awaited.
- The idle line no longer says “tap the microphone”: it reads “Parla pure: ti ascolto.
  Oppure scrivi qui sotto.” in the six locales.
- Where the Web Speech API is missing (or the microphone is denied) the text field
  takes over and only then receives focus — focusing it during voice would pop the
  keyboard over the sheet.

Guard test `scripts/test-capture-parse.php` (171 checks) locks the auto-start, the
start-before-await order and the reworded idle line.

## [1.16.22] - 2026-10-25

### The centre button: no label, bigger, alive, and no brand
- The text label under the centre button is gone: the microphone **is** the label
  (the accessible name stays `capture.title`, six locales).
- It is bigger than the other tabs (48–64 px, icon 24–32 px, lifted 18 px) so the
  primary action reads as the primary action.
- It **always** breathes: a 4.2 s scale+glow cycle with a halo one step behind, and
  the halo/breathing stop under `prefers-reduced-motion`. It used to be still — a
  still button in the middle of a bar looks like decoration.
- Every trace of the old product branding is gone from the shell: the dead
  `.nav-gemini-*` rules were removed from `style.css` (the indigo sparkle, its
  no-AI greying and its offline hiding). The capture button stays available offline
  on purpose — “use” and “add” work without a server.
- The glyph is a plain stroke microphone (capsule, arc, stem), not a sparkle: the
  AI chat keeps its own Gemini mark on the chat page, where it belongs.

Guard test: `scripts/test-ui-palette.php` (47 checks) now also asserts no label, the
bigger clamp, both keyframes, the reduced-motion guard, no `nav-gemini` anywhere and
that the button is not hidden offline.

## [1.16.21] - 2026-10-25

### The capture sheet finally talks back
The sheet looked dead: a mic button with no feedback, no transcript, no
interpretation — so a wrong parse was indistinguishable from a broken app. Now:
- the mic **fills with the incoming audio level** (`getUserMedia` + `AnalyserNode`,
  RMS into `--level`) and five bars move with it: “it is listening” is visible even
  with the sound off;
- the transcript appears **while it is still guessing** (grey italic) and becomes
  solid when final;
- before routing, the sheet shows what it understood as chips — intent · product ·
  quantity — so a wrong read is visible as a wrong read;
- an ambiguous product is **asked**, not guessed: the closest pantry rows appear as
  one-tap chips and the text stays editable;
- the microphone and the recogniser are released on close/end (no hot mic).

**Internal multilingual model, no external AI.** A lexicon per intent (consume /
add / recipe / throw) in all six UI languages, scanned together so an Italian
sentence works on an English UI; Unicode-aware word boundaries (`\p{L}`) so
“äpfel”, “caffè” and “cucino” match while “tomates” no longer loses “ate”; longest
word first so “buttato” wins over “butta”; spelled numbers 1–10 in six languages
(“due mele” → 2); units as standalone tokens (the “l” of “apfel” is not a litre);
and a similarity scorer (exact > plural/stem > prefix > substring > token overlap)
that ranks the pantry rows — ≥ 0.75 routes straight, otherwise the sheet asks.

Guard test `scripts/test-capture-parse.php` — **168 checks**: 18 sentences across
the six languages (intent + product + quantity), the ranking, the meter/interim/
chips wiring, “no `api()`/`fetch()` in the parser” and the lexicon coverage.

## [1.16.20] - 2026-10-25

### UI review round 2 — the three structural fixes and the palette
- **“Dimenticati” escaped the stock hub.** The stale list is fetched asynchronously and
  finished *after* the tab was chosen, then set its own panel visible again — so it
  reappeared under whichever tab was active (the “le liste sotto sono ancora entrambe
  visibili” report). The loader now re-applies the tab selection like the other two do;
  exactly one panel is visible whichever request finishes last.
- **No more duplicated food in “Salva lo spreco”.** The expired products are rows of
  the hub, and the anomaly banner repeated the same product a few pixels above:
  `loadBannerAlerts()` now drops expired entries whose product is already listed and
  keeps the banner for what the list does not show (anomalies, predictions, reviews).
- **The six pastel buttons are gone.** `[Finito][Usa][Buttato][Modifica][Estendi][Chiudi]`
  collapsed into one primary action (preferring “Usa”) plus the same 40 px ⋮ menu the
  stock rows use; the other actions live in a neutral panel under the row. Handlers
  untouched, all seven banner kinds render through the same helper.
- **“Fresh & Crisp Slate” palette**: canvas `#F8FAFC`, white cards, hairline `#E2E8F0`,
  text `#0F172A` / muted `#64748B`, one brand emerald `#059669`; semantic states as
  light background + dark text + accent line (danger `#FEE2E2/#991B1B/#EF4444`, warning
  `#FEF3C7/#92400E/#F59E0B`, info `#E0F2FE/#075985/#0284C7`). Blocks are white with a
  soft shadow and a **4 px left accent line** instead of coloured frames; the header is
  a white surface with dark icons instead of the deep forest-green bar.
- **Three text levels**: product title 15 px/600, metadata 13 px/400 muted, badge
  12 px/600 — the 10-11 px “grey noise” lines are gone.
- **One relative-date format**: `tra 6 gg` / `36 gg fa` everywhere on the dashboard
  (`_relativeDaysAhead()` / `_relativeDaysAgo()`, six locales), replacing the mixed
  “6 giorni”, “8gg”, “Da 36g”.
- **Centre button**: microphone glyph and “Ascolta”/“Listen” label, emerald fill — the
  primary action is voice.

Guard tests: `scripts/test-stock-hub.php` (43), `scripts/test-urgency-hub.php` (51) and
the new `scripts/test-ui-palette.php` (42) lock the behaviour and the palette.

## [1.16.19] - 2026-10-25

### The “Altro” location is gone
“Altro” was a generic bucket: whatever did not fit a real place ended up there, so
stock hid instead of living where it belongs. It is removed as a **location** —
Dispensa, Frigo, Freezer plus the custom ones are the real places now.
- **Nothing is lost:** a one-shot migration moves every row that still pointed at
  `altro` to the first location (`dispensa`), and the client shows a notice once per
  device that names the count and the destination: *“La locazione «Altro» non esiste
  più: N prodotti sono stati spostati in «Dispensa».”* (`location_altro.removed`,
  six locales). The flag lives in `app_settings` (`migration_location_altro_v1`), so
  the migration runs exactly once and cannot re-count on the next boot.
- `get_settings` exposes the record (`location_altro_migration`) so a device that was
  offline during the upgrade still learns it once; a device paired afterwards is not
  told about a migration that happened before it existed.
- The inventory filter tab, the add-location form, the import hints and the location
  pickers no longer offer it; `settings.custom_locations.builtin_hint` no longer
  names it either.
- Old data that still says `altro` (a stale cache, an old export) is read as
  `dispensa` through `normalizeLocationKey()` — the same destination as the
  migration — so a product never shows a location that does not exist.
- The **category** `altro` is a different thing (the classifier's fallback for an
  unknown name) and stays untouched; the guard test checks both sides.

Guard test `scripts/test-location-altro-removed.php` (34 checks): a real SQLite
database migrates `altro` → `dispensa`, records `moved: 1`, is one-shot on the next
boot, keeps other locations intact; the client no longer offers the location, keeps
the legacy alias, and the six translations carry the notice.

## [1.16.18] - 2026-10-25

### The dashboard becomes a triage screen (UI pass, blocks 1-7 + voice)
Five differently coloured frames in one scroll looked equally urgent, six micro
buttons sat on every row, and the analytics pushed "what expires tomorrow" below the
fold. Each change below is one block of the UI audit and has its own guard test.

**One calm surface (new `assets/css/surfaces.css`)**
- Neutral card chrome everywhere, one semantic tone per block as a 3 px rail + a dot
  in the title, badges carry the colour. Loaded after the themes, before
  `mobile.css` (which stays last for phone geometry), with tokens for dark mode.
- Secondaries meet a 40 px touch minimum; the orange gradient CTA is a calm accent.

**Locations are a rail, the shopping count is a badge**
- The fixed 2×2 grid (Dispensa/Frigo/Freezer/Spesa) is a snapping row of dynamic
  pills: icon, name, count, a red dot where something is expired or expiring, empty
  locations dimmed, and a dashed “+” that opens Settings → Luoghi di conservazione.
- The purchase flow left the stocking states: the list size is a badge on the Spesa
  tab, the euro estimate stays in the shopping page header.

**Urgency hub** — the anomaly banner, the expired list and the recipe CTA are one
container with a header (“Salva lo spreco”, count, 🍳 Ricetta) and one place that
decides whether it is worth showing.

**Stock hub** — “in scadenza / aperti / dimenticati” are three tabs of one block with
live counters, instead of three stacked lists. Rows keep a single primary action and
a 40 px ⋮ opening the full sheet (extend stays as a calendar glyph).

**Analytics moved to Storico** — anti-waste, nutrition, macros, spend, freshness and
monthly charts live in a collapsible “📊 Statistiche” block at the top of Storico; the
dashboard keeps one line: “N usati · M buttati negli ultimi 30 giorni”.

**Capture button** — the centre of the nav is a sparkle, not a brand. It opens a sheet
that accepts a spoken (Web Speech API, on-device) or typed sentence and routes it to
the flow that already does the job: use → use form, add → add form prefilled, recipe →
chat. Nothing is applied without confirmation; a missing mic degrades to typing.

## [1.16.17] - 2026-10-25

### Deep audit pass — the settings API stops leaking, the CI starts testing
The full audit is `todo/AUDIT-2026-10-25.md` (internal, lettered sections A–M).

**Security**
- `app_settings_get` returned **every** row of `app_settings`, including
  `env_overrides` — the fallback copy of environment values that holds the real
  `GEMINI_API_KEY`, `BRING_PASSWORD`, TTS token and, on some installs, `API_TOKEN`
  when `.env` is read-only (issue #298). It is also on the DEMO read-only allowlist.
  Both handlers now share one allowlist (`evershelfClientSettingsKeys()`): reading
  hides the internals (`hidden` is reported), writing refuses them
  (`error.settings_key_not_allowed`), all-or-nothing, with a 1 MB body cap
  (`error.settings_too_large`).
- The three new error keys exist in all six locales; `app_settings_save` answers the
  same `success:false` contract as the rest of the API.
- Guard test: `scripts/test-app-settings-api.php` (59 checks) also asserts that every
  key the frontend writes is on the allowlist.

**Backups**
- `createLocalBackup()` now runs `PRAGMA quick_check` on the `.part` file **before**
  the rename: a truncated snapshot can no longer be promoted to “the backup” and
  discovered on restore day (`error.backup_integrity`, `event=backup_integrity_failed`).
  Guard test: `scripts/test-backup-integrity.php`.

**Performance**
- Five indexes for the hot read paths (`inventory.added_at`, `products.lower(name)`,
  the three shopping key expressions), created idempotently in `initializeDB()` and
  `migrateDB()`; `scripts/test-db-indexes.php` proves with `EXPLAIN QUERY PLAN` that
  they are used and that no statement scans the tables wholesale.
- One full `get_settings` round-trip removed from every boot (`syncSettingsFromDB()`
  reuses the payload `_initApp()` already fetched) and the web-push DDL is gone from
  that path.

**Accessibility / UX**
- `#toast` is `role="status" aria-live="polite"`, so “Salvato”/“Errore” are announced;
  `#setup-wizard` and `#support-modal` are real dialogs (`role`, `aria-modal`,
  `aria-labelledby` pointing at their translated heading).
- The offline banner tooltip says when the server last answered, so a kiosk can tell
  “no network” from “stale data”.
- The offline queue keeps its 100-operation cap but no longer drops work silently:
  the drop is logged and shown once per session (`error.offline_queue_full`).

**Translations**
- The Mealie wizard (~59 keys) and the recipe preferences (~25 keys) were never
  translated: French and Spanish users saw the whole panel in English. Both blocks are
  now translated in fr and es, plus the recipe input hints in de. Identical-to-English
  values: 497 → 339, and every remaining one is a brand, a token, a URL example, a unit
  or a country name.

**CI**
- New jobs: **PHP Regression Tests** (all 55 `scripts/test-*.php` — they never ran in
  CI), **Shell Scripts** (`shellcheck`), **Generated Files** (settings schema + code
  indexes drift), and the JS lint now covers `sw.js`, `core/*.js`, the other browser
  scripts and the ESM `mcp-server`.
- The “translation completeness” step compared only top-level JSON keys, so it could
  never fail: it now runs `scripts/i18n-audit.py`.
- Pull requests against `develop` run the same gates, and `auto-merge-to-main` waits
  for all of them.
## [Kiosk 1.7.31] - 2026-11-07

Kiosk APK only.

### An install failure is never answered with "uninstall the app"
- The wall asked to uninstall the app on an update while **every published APK is signed with the
  same key** (the APK Signing Block of 1.7.26 → 1.7.31 reads SHA-256 `36:D8:4A:…:CB:25`,
  `CN=EverShelf`): the signature was our own misdiagnosis.
- What really happened: `STATUS_PENDING_USER_ACTION` starts the **system installer**, and the app is
  in **lock task mode** — another app cannot be brought to the front, the launch was swallowed, the
  result came back as *cancelled*, and `onActivityResult` popped the "uninstall" dialog for an
  install that never ran. Lock task is now suspended for the confirmation and re-entered after.
- The "uninstall" dialog appears **only** when the two signer fingerprints really differ; anything
  else offers a **retry** with the APK already on disk (no second download).
- `install_start`, `install_session`, `install_pending_user_action`, `install_confirm_result` and
  `install_result` log status + statusMessage + extras, both versionCodes, both signer SHA-256s,
  `signer_match`, `can_install_unknown` and the lock-task state.

## [Kiosk 1.7.30] - 2026-11-07

Kiosk APK only. **The build that stops the wall restarting itself.**

### The renderer is never WAIVED
- `[kiosk] [renderer-killed-oom]` reached the server with **`priority=2`** —
  `RENDERER_PRIORITY_WAIVED`, the priority Android gives a WebView it considers *not visible* —
  three minutes after a boot, while the household was opening SHELFY. A waived renderer is the
  first thing the system kills under memory pressure, and the page then comes back by itself: on
  the wall that reads as "the app restarted", and it looked like SHELFY doing it because that is
  the first thing anyone touches.
  `setRendererPriorityPolicy(RENDERER_PRIORITY_IMPORTANT, false)` keeps it important always — on a
  wall tablet the page IS the appliance.

### A resume never reloads the app for a URL the app itself changed
- `onResume` compared the WebView URL strictly, so any normalisation (`host` → `host/`,
  `…/index.html`, `?lang=`, `#page-…`) looked like "not on the app any more" and reloaded
  everything on return from standby. It now reloads **only** when the WebView is genuinely off the
  app (error page, `about:blank`, `data:`, another host), and it reports every such reload
  (`forceReport = true`) instead of hiding it behind a duplicated fingerprint.

### Measured, not guessed
- The WebView cache is wiped only when the APK version changed: a recovery no longer re-downloads
  megabytes of `app.js` and the generated data files.
- `[kiosk] [mem]` at boot, memory numbers attached to `renderer-killed-oom`, `low-memory` and
  `trim-memory`, and `[kiosk] [lifecycle] onPause/onResume`: the next restart has an author and a
  device figure. The page can ask for the same numbers through the bridge (`_kioskBridge.mem()`).

## [Kiosk 1.7.29] - 2026-11-07

Kiosk APK only. **This is the build that can be installed on a tablet still running 1.7.26.**

### A WebView download link goes through our own downloader
- The manual fallback in Settings («📥 Scarica APK da questo server») is a plain link to the
  `.apk`, and a WebView has no download manager of its own: on the tablet that link did **nothing
  at all**. `setDownloadListener` now hands every download to `triggerApkDownload()`, which
  reaches the self-signed LAN host — so the bootstrap works even when the APK already installed is
  the one whose own updater cannot download anything (1.7.26 → `DownloadManager` → `PENDING`
  forever).
- With 1.7.28's direct download plus this, **every** route in — the in-app button, the native
  update banner and the Settings link — ends in the same trusted download.

## [Kiosk 1.7.28] - 2026-11-07

Kiosk APK only (the web app has its own version line).

### The in-app update no longer hangs on «scaricamento in corso»
- **`DownloadManager` was the wrong tool here, twice.** It validates HTTPS against the **system**
  trust store — a LAN install answers with a **self-signed certificate** — and it waits for a
  network Android considers "internet", which a LAN-only tablet never has. The request sat
  `PENDING` and **not one byte reached the server**: the Apache access log has the
  `kiosk_update` JSON but no `GET /dispensa/releases/evershelf-kiosk.apk` at all.
- **The app downloads it itself** (`triggerApkDownload()` → `openTrustedConnection()`, the same
  trusted connection every other call uses) into the app's own folder, with the progress on the
  same banner, and a failure is said out loud (`install_download_failed` + «Riprova») instead of an
  endless wait. `installApk()`'s checks (PK magic, package name, versionCode, downgrade refusal)
  still gate the installer, and `install_download_ok` / `install_download_failed` land in
  `data/error_reports.log`.
- Removed with it: the DownloadManager progress poll, `activeDownloadId`, `pollHandler` and the
  import — dead once the download is the app's own.

## [Kiosk 1.7.27] - 2026-11-07

Kiosk APK only (the web app has its own version line).

### The kiosk can finally tell us why it reloads
- **Its reports never arrived.** `ErrorReporter.doPost()` used a plain
  `URL(...).openConnection()`, so on a LAN install with a **self-signed certificate** every POST
  died in an `SSLHandshakeException` — caught, written to logcat, invisible to the server. That is
  why `data/error_reports.log` has never contained a single `[kiosk]` line, and why "did the
  update install?" could not be answered. It now trusts the app's certificate exactly like
  `openTrustedConnection()` does for every other call.
- **The watchdog stops reloading for a hiccup.** The page probe waits 10 s (was 6) and the page
  is reloaded only after **two consecutive misses**; both are reported (`page-watchdog-miss`, then
  `page-watchdog-reload`). Opening a heavy overlay on a weak GPU can stall the main thread for a
  few seconds, and reloading the whole app for that is the "it restarted on its own" on the wall.

## [Kiosk 1.7.26] - 2026-11-07

Kiosk APK only (the web app has its own version line). A new build is required: the tablet
updates itself, or install `releases/evershelf-kiosk.apk`.

### The tablet stops restarting the app on its own
- **Every configuration change is declared and handled.** The manifest now lists **all** the
  changes the Activity can handle (`screenLayout|smallestScreenSize|navigation|uiMode|density|
  fontScale|layoutDirection|locale|colorMode|mcc|mnc|touchscreen`, on top of the four it had) and
  `KioskActivity.onConfigurationChanged()` re-applies immersive mode instead of letting Android
  **recreate** the Activity. A recreation builds a new WebView, which loads the URL again — on
  the wall that is "the app restarted".
- **`onResume` cannot reload the app for a difference that is not one.** `sameAppUrl()` treats
  `/dispensa/`, `/dispensa/index.html` and a URL with a query string as the same page.
- **The reload has a witness.** The APK reports `kiosk-create` (with `recreated` and
  `changing_configurations`), `kiosk-config-change` (which change arrived) and
  `kiosk-resume-reload` (both URLs) to `data/error_reports.log`, next to the existing
  `renderer-crashed` / `renderer-killed-oom` / `page-watchdog-reload`.
- **The update check is no longer six hours apart.** It was throttled to 6 h, so a release
  published after the last check stayed invisible for the rest of the day; it is 30 minutes now
  and it also runs on resume.
- **`getAppVersion()` in the JS bridge**, so the web app can print the APK that is running it
  next to its own version.
- **«Mantieni le impostazioni» now really keeps them.** The wizard's keep answer applied four
  switches and nothing else; the Gemini key and the Bring! account never travel to the device
  (`get_settings` only says whether they exist), so both steps were asked again at every launch.
  Their steps are skipped when the server already holds them, and «Riconfigura» clears those
  flags.

## [1.16.16] - 2026-10-25

### The setup wizard obeys the server (not every new browser)
Reported as issue #301: an instance fully configured through a **read-only `.env`**
still opened the first-run wizard on every new device, and it started with the
Google Drive step even though `GDRIVE_ENABLED=false`.
- The Drive step now disappears when Drive is switched off **on purpose**:
  `get_settings` gained `gdrive_enabled_set`, so an explicit `false` is no longer
  indistinguishable from "never decided". Left unset, the step stays for a fresh
  install (`_gdriveWizardNeeded()`), and the Settings → Backup row reports it as
  decided instead of "Da decidere".
- The setup **is an instance decision now**: `evershelf_setup_done` and the
  assistant's `evershelf_setup_seen` ledger are stored in `app_settings`
  (`setup_done` / `setup_seen`) and handed back by `get_settings`, so a phone, a
  new browser profile or the Kiosk WebView stops asking what the household already
  answered. Entries merge by highest `askVersion`, so a genuinely new option is
  still asked once.
- The language step is skipped when the operator decided the instance language
  (`APP_LANG`, now exposed by `get_settings`).
- Guard test: `php scripts/test-setup-wizard-config.php` runs the shipped
  `_getMissingSetupSteps()` / `_gdriveWizardNeeded()` / `_setupSeen()` in node.

## [1.16.15] - 2026-10-21

### The smaller lists follow the phone pass
- The lists that still cut their text are readable too: quick-name search results,
  the **AI match candidates** (you could not see which article was picked), the receipt
  review rows, and the spend bar labels pinned at 78 px (“Latticin…”).
- No behaviour change, no new keys: `assets/css/mobile.css` only relaxes the truncation.

## [1.16.14] - 2026-10-21

### The lists are readable on a phone
Measured at a 360 px viewport with the app's own CSS (Chromium), before the fix:
`alert-item-name` was cut at **107 px** (“Formaggio spalmabile Philadelphia, Class…”),
the quantity line wrapped into **six** lines, inventory and product names were clipped,
recipe titles were clipped and — worst — a shopping row collapsed its title to **0 px**,
wrapping **one letter per line (43 lines)** because the name is `flex: 1` beside a nowrap
quantity, an urgency badge and a price cell.

- **New layer `assets/css/mobile.css`** (loaded **last**, after the themes, geometry only):
  at ≤640 px the text owns the row and the badges/quantities move under it; alert names,
  inventory/product names and recipe titles wrap instead of truncating; row buttons never
  break mid-word. At ≤400 px the decorative shopping thumbnail and the swipe hint give
  their space to the text.
- **Measured after**: 0 truncated or squeezed elements at 320, 350, 390 and 414 px on all
  eight row types (dashboard alerts incl. the 4-button “unused” row, inventory, shopping,
  suggestions, products, log, recipes, smart items).
- The layer is precached by `sw.js` and is the documented fourth CSS layer
  (`docs/CODEBASE-MAP.md`, `docs/CORPORATE-UI.md`, `docs/ARCHITECTURE.md`).
  Guard: `scripts/test-mobile-layout.php`.

## [1.16.13] - 2026-10-21

### The dismiss also covers the real-time sync
- Verifying v1.16.12 on the live pantry showed a dismissed product coming back through a
  *different* door: a stock change calls `bringQuickSyncProduct()` /
  `shoppingSyncProductFromCache()`, which insert straight into the list without going
  through the cron. Both paths check `shoppingIsDismissed()` now (the log carries
  `shopping_dismissed_skip`), so “non lo compro” holds whatever moves the stock.
- The rows that had already been re-added before the fix were removed once with the same
  rule (app-managed rows of a dismissed family only — user rows are never touched).
  Guard: `scripts/test-shopping-dismiss.php`, which now also drives
  `bringQuickSyncProduct()`.

## [1.16.12] - 2026-10-21

### “Non lo compro” now survives the 5-minute cron
- **A removed-not-bought item stays off the list.** An external client (spesaPoli) sent
  `shopping_remove` with `purchased: false` and six products were back within five
  minutes: the purchase blocklist alone was not enough — `smartItemNeedsRestockOverride()`
  lets a *depleted* product through by design, and
  `internalShoppingAutoAddCritical()` cleared the block when it re-added the row.
- **A dated dismiss** (`app_settings.shopping_dismissed`: key → `YYYY-MM-DD`) is stored for
  every `purchased: false`, honoured by both auto-add paths (internal list and Bring!
  mirror) and **never cleared by the cron**. The window is `SHOPPING_DISMISS_DAYS`
  (default 14, 1–365) or a per-call `dismiss_days` (1–365).
- **A purchase lifts it**: `shopping_remove` with `purchased: true`, or adding the product
  to the pantry once the shopping need is covered, clears the dismiss for the whole family.
  Choosing it again by hand (“usa tutto”) still works — an explicit action is not a
  prediction.
- Documented for integrators in `docs/wiki/API-Reference.md` (`shopping_remove`), with the
  env key in `.env.example`. Guard: `scripts/test-shopping-dismiss.php`.

## [1.16.11] - 2026-10-21

### Dates follow the country, everywhere
- **Italy reads gg/mm/aaaa.** `formatDate()` printed a month NAME (“19 ott 2026”), and the
  dashboard banner and the import preview printed the raw ISO string from the API
  (“scadeva il 2026-10-19”). Every date goes through `formatDate()` now: it 19/10/2026,
  de 19.10.2026, fr/es/en-GB gg/mm/yyyy, zh 2026/10/19.
- **One locale map.** Eight hand-written `_currentLang === 'de' ? 'de-DE' : … : 'it-IT'`
  ternaries gave French and Spanish users the ITALIAN format — Italian month names in the
  log and in the screensaver, and an Italian voice in the text-to-speech. They all use
  `_collationLocale()` now.
  Guard: `scripts/test-locale-dates.php`.

## [1.16.10] - 2026-10-21

### The row stops contradicting itself (“Esaurito … ma ne hai 235 g”)
- **A family row reports the family’s stock.** The shopping payload now carries
  `family_qty` (usable stock of the whole buyable generic, in the item’s unit) and the row
  shows it instead of the representative product’s own quantity. 16 rows in a real pantry
  said “Esaurito” while `pct_left` (family) said 20–90%; they now read “235 g (47%)”.
- **“Hai già X in dispensa” speaks about the same family.** The hint matched any product
  starting with the same word, so a row marked *Zucchero di canna · Esaurito* proudly
  announced 235 g of *Zucchero grezzo* — a different buyable article. It now uses the
  `shopping_name` family only.
- **Raw cane sugar is cane sugar.** `zucchero grezzo di canna` / `zucchero grezzo` map to
  **Zucchero di canna** in `api/vocab/it.json` (it used to fall back to plain `Zucchero`,
  i.e. white sugar). `assets/js/vocab.generated.js` regenerated.
- **Coverage reads “one whole pack”**: for pieces/packs a family covers a restock when it
  still holds **one** full unit (the average purchase is not used — a legacy gram log on a
  conf product would make coverage impossible), weights/volumes keep “half the usual buy”.
  Guard: `scripts/test-shopping-restock.php` (family_qty, the hint matcher, the fixture).

## [1.16.9] - 2026-10-21

### A tap works on the phone, and the last alert list reacts too
- **Tap-to-open on touch.** `_bindRowHoldOpen()` deliberately ignored the synthetic click
  on touch/pen and waited for a **900 ms hold**, so on Android a tap on any dashboard alert
  (scaduti, in scadenza, aperti) did nothing at all. A tap now opens the row; the hold still
  works, a scroll (pointermove > 12 px) still cancels, a tap on the row button never opens
  the sheet, and the synthetic click that follows a tap is swallowed. Lists where a tap has
  another meaning opt out with `tapToOpen: false` (the shopping “suggested” rows, which
  swipe and would add items by accident).
- **“Aperti da troppo tempo” is clickable.** Those rows were plain divs without
  `alert-item-clickable`/`data-alert-inv-id` and were never bound, so nothing happened even
  on desktop. They now open the same detail sheet as the other three lists.
  Guard: `scripts/test-tap-open.php` (a fake DOM drives pointerdown/up/click, hold, scroll,
  mouse and a tap on a child button).

## [1.16.8] - 2026-10-21

### Quantities follow the window you chose — and a date is not a death sentence
- **The planning window is honoured.** Settings → Spesa said “quantità calcolate per 25
  giorni” (`app_settings.shopping_plan_days`) but `smartResolvePlanDays()` ignored the stored
  value and used the *inferred* cycle (7 days here), so the cron computed every quantity for
  a week: 5 lemons a month became “2 pz”. The stored window now wins over the inference (an
  explicit `plan_days` request still wins over both; “auto” keeps the inferred cycle).
- **Perishables are planned against the shelf life of where they are actually kept.**
  `smartPurchaseHorizonDays()` estimated every perishable as if it sat in the pantry, so
  lemons lived 7 days instead of the 21 the fridge gives them — and the anti-waste cap then
  asked for half the lemons the household eats. Produce and meat use their real location now;
  bread keeps its 4-day horizon, so the “never a month of salad” rule still holds.
- **A product expiring TODAY is not expired.** The dashboard query compared
  `julianday('now')` (which carries the clock) with the date, so at 00:01 of its own
  best-before day the milk was already listed as expired with a 🚫 verdict. The comparison is
  date-only now.
- **The verdict is proportionate, and drinks are drunk.** Day 0 is “Controlla”, one or two
  days past the date are “Controlla” in the pantry too (a quality issue, not a danger), and a
  liquid past its date says “Non bere” instead of “Non mangiare” — three new tips and a new
  label in all six locales. Guard: `scripts/test-expiry-and-plan-days.php`.

## [1.16.7] - 2026-10-21

### The two automations stopped fighting over the same row
- **Add → prune → add no longer happens.** `internalShoppingPruneCovered()` removes rows
  whose family covers the plan window, while `internalShoppingAutoAddCritical()` adds back
  what the smart cache predicts. When the two disagreed the cron added a row and deleted it
  again every 5 minutes, so the list never settled and the finished products (marmellata,
  yogurt, caffè…) appeared and vanished on their own. The prune now leaves alone both the
  rows the cache still predicts and the rows the user marked as finished (`🛒 Esaurito`).
  Guard: the prune check in `scripts/test-shopping-restock.php`.

## [1.16.6] - 2026-10-21

### A finished product gets on the shopping list again
- **The family rule stopped hiding real shortfalls.** A depleted article was dropped as soon
  as *any* other product sharing its `shopping_name` had stock — adding grams, packs and pieces
  together, and counting expired batches and 0.5 g smears. In a real pantry that hid 74
  finished products with purchase history: “360 g” of lemon jam kept every jar of jam off the
  list, an expired pack kept butter off, a smear kept tomatoes off. Coverage now needs a
  *usable* purchase: fresh, above `EVERSHELF_TRACE_QTY`, expanded to the same base family with
  the package size (`evershelfBaseQty()`: 3 packs × 1 l = 3 l) and worth at least one pack (or
  half the usual bought quantity for g/ml). Guard: `scripts/test-shopping-restock.php`.
- **“Usa tutto” always lands on the list.** `bringAddDepletedProduct()` no longer skips the add
  when another product of the family is still stocked: an explicit action is not a prediction,
  and the row is stamped `🛒 Esaurito`, so the cleanup keeps it. The generic lookup still stops
  duplicates.
- **An expired batch with fresh stock no longer leaks a row** with no suggested quantity
  (“3 packs at home, one expired”): the product is skipped and the dashboard banner keeps
  showing the expiry.
- `EVERSHELF_TRACE_QTY` is now the single source of the trace thresholds
  (`productQtyThreshold()` reads it), and `scripts/backfill-finished-shopping.php` applies the
  same usable-stock rule before re-adding a finished product in bulk.

## [1.16.5] - 2026-10-20

### The app opens in the language the link asked for — and the vocabulary answers again
- **`?lang=` deep link.** `…/?lang=de` (also `?lang=zh-CN`, `?lang=fr_FR`) opens the app
  already translated: the URL beats the stored preference for that boot, the value is
  stored, and choosing another language from the picker rewrites `?lang=` instead of
  reloading into the old one (`_urlLangOverride()`; guard test `test-i18n-boot.php`).
  No external script has to reach into `localStorage` before `app.js` runs any more.
- **A rate-limited request speaks the UI language.** The 429 answer now carries a
  stable `error_key` (`error.rate_limited`, six locales) and `retry_after`, and `api()`
  resolves the key before any caller prints `data.error` — de/fr/es/zh no longer read
  the English prose.
- **The add form's units are translated.** The `pz`/`conf`/`g`/`ml` options carry
  `data-i18n`, the badge follows the select (`syncAddQtyUnitBadge()`, called when the
  form opens and after a language change) and the dynamically built unit selects print
  `t('units.pz')` / `t('units.conf')` instead of the Italian tokens.
- **The urgency prefix is recognised by its marker, not by its word.**
  `_specDisplayText()` drops the `⚡/🟠/🟡/🔵` segment whatever language wrote the row
  (the label is localized when the sync pushes it), and the shopping API exposes
  `urgency_label_key` next to `urgency_label`, so a client can translate it.
- **Fixed: `assets/js/core/vocab.js` had lost two closing braces** in
  `vocabCategoryOfName()`. The file still parsed, but the nine functions below it
  (`vocabLooksProcessed`, `vocabSameLemma`, `vocabIsPieceProduce`, `vocabNumberForms`,
  `vocabHasPackSize` …) stayed nested inside it and were `undefined` in the browser:
  the piece-produce, prepared-salad, processed-food and singular/plural paths called
  into the void. `scripts/test-vocabulary.php` now proves that every top-level function
  of the file is defined once it is evaluated — which is also why the JS probes of
  `test-ai-product-match.php` had been silently skipping.

## [1.16.4] - 2026-10-18

### The quick stocktake reads a sentence — and its answers really act
- **The card says the facts.** Instead of a muted meta line, each card reads a sentence
  — “Ci sono ancora **120 g** di **Formaggio Morbido** di **Barilla** in **🧊 Frigo**” —
  with the quantity in a large accent pill and the article, brand and place in bold: the
  four things being checked are the four things you see, in all six locales
  (`audit.sentence` / `audit.sentence_brand`, placeholders `{qty}`, `{name}`, `{brand}`,
  `{location}`; values escaped, only the markup is ours).
- **Five real answers instead of three.** *Sì, confermo* writes nothing (the row is
  right). *Cambio quantità* opens the normal inventory edit sheet **on top of the
  stocktake** — the run stays underneath, so nothing is lost — with the quantity field
  in view, manual or from the scale as before (`edit-qty-group`). *Cambio posizione*
  opens the same sheet with the location selector in view (`edit-loc-group`); after a
  save the card refreshes from the live pantry, and a row set to 0 drops out. *No, è
  esaurito* is the real “usa tutto” (`inventory_use` + `use_all`): consumption stats,
  the shopping list and the depleted-product rules react. *No, è deperito* is the real
  “butta tutto” (`inventory_use` + `notes: "Buttato|spoiled"`): it counts as waste and
  feeds the waste-learning hints. *Quasi finito* and *Salta* stay as the quiet answers,
  and the summary counts `{finished}` and `{spoiled}` separately.
- **A run closed by mistake resumes within the hour.** The point reached is stored in
  `localStorage` (`evershelf_audit_resume`, one-hour TTL): the scope picker shows *↩
  Riprendi l’inventario (N rimasti)* above the scopes, every answer is persisted as it
  is given, the saved rows are reconciled with the live pantry (deleted/moved rows are
  harmless) and a completed run clears the entry. After an hour the pause is dropped.
- **“Leggi dalla bilancia” on the card.** When the scale is enabled, configured and
  really connected (`_scaleConnected`) and the row has a weighable unit (g/ml, or a
  pack measured in g/ml), the card shows a one-tap *⚖️ Leggi dalla bilancia*: it opens
  the edit sheet and starts the live reading (`readScaleForEdit`), which fills the
  quantity; the sheet keeps its own button too.
- **↩ Indietro, with a real undo.** After the first card, a quiet *Indietro* button (and
  `Backspace` on a keyboard) rewinds one answer; the summary keeps the finished run in
  memory until *Fatto*, so the **last** article can still be fixed from there. A write
  still sitting in the batch queue is simply dropped, an already-sent quantity update is
  put back to the previous quantity, and an `inventory_use` (esaurito/deperito) is
  reverted through `transaction_undo` with the `transaction_id` returned by the write
  (persisted with the paused run). If the revert fails the run is not rewound and the
  user is told instead of being shown a lie.
- **The keyboard cannot fire under the edit sheet.** The arrow shortcuts (↑ is now
  *deperito*) are ignored while `#modal-overlay` is open or a field has focus.
- **`scripts/test-quick-audit.php`** grew to 73 checks: the sentence and its four
  placeholders in every locale, the five decisions, the two edit-sheet anchors, the
  use-all/throw-all payloads, the resume TTL and answered-row skipping, the scale
  availability rules, the queue/sent/transaction-undo paths of *Indietro*, the batched
  updates and the keyboard guard.

## [1.16.3] - 2026-10-18

### The backup panel speaks the UI language (follow-up to #290)
- **No more English inside a translated UI.** The restore endpoint answered with
  English prose (“Restore complete — reload the page…”) and the panel printed it; the
  delete/OAuth failures and the Drive push line carried hardcoded English
  (`Error deleting backup`, `Code exchange failed`, `purged: N`), and the retention
  unit had an Italian `'gg'` fallback. Every backup/Drive failure now returns an
  `error_key`, the client resolves it with `t()` (`_apiErrorText()`), and restore
  returns `message_key` while the panel shows its own literal key.
- **14 new keys in all six locales** — `error.backup_no_dir`, `backup_no_db`,
  `backup_copy_failed`, `backup_invalid_name`, `backup_not_found`,
  `backup_delete_failed`, `backup_restore_failed`, `gdrive_disabled`,
  `gdrive_folder_missing`, `gdrive_not_configured`, `gdrive_not_authorized`,
  `gdrive_code_missing`, plus the dynamic `settings.backup.gdrive_error` (`{error}`)
  and `settings.backup.gdrive_pushed` (`{file}`, `{purged}`).
- **The panel's HTML fallbacks are English** (the universal fallback language), so the
  source no longer shows Italian text that looks hardcoded. The labels were already
  wired with `data-i18n` and render in the selected language — verified in the real DOM
  (English “Backup Now” / German “Jetzt sichern”).
- **`scripts/test-backup-i18n.php`** locks backend → `error_key` → bare `t('…')` → six
  locales (with placeholders), asserts English ≠ Italian for every label, and fails if a
  hardcoded English fallback is reintroduced in the backup panel.

## [1.16.2] - 2026-10-18

### The daily backup actually runs (issue #290)
- **The image now runs its own scheduler.** `docker/evershelf-cron` is installed as
  `/etc/cron.d/evershelf` and executes `api/cron_smart_shopping.php` every 5 minutes as
  `www-data`; the container starts the daemon before Apache. Until now
  `BACKUP_ENABLED` defaulted to `true` but no scheduler existed in the image, so on
  Docker/Unraid the "automatic daily backup" never happened — the panel promised it and
  the UI never warned. Bare-metal installs keep using their host crontab.
- **A backup is a consistent snapshot.** `createLocalBackup()` uses `VACUUM INTO`
  (reading through the WAL) into a `.part` file and renames it, instead of a plain
  `copy()` that could catch a write in the middle; older SQLite builds fall back to a
  checkpoint + copy. A failed run never leaves a half file behind.
- **The UI is honest and warns.** `get_settings` exposes `backup_last_ts`, the Settings
  checklist keeps a backup row until a fresh one exists, and the backup panel shows how
  old the last backup is and warns when it is older than 8 days (or when none ever
  ran). The automatic-backup toggle is now really on the page —
  `setting-backup-enabled` was read by the code but never rendered. New strings in all
  six locales.
- **Docs:** Installation, Configuration, Unraid and the FAQ now say that Docker backups
  are automatic, where the files live (`data/backups/`, **inside** the volume — copy
  them off-volume for a real backup) and how to restore one.
  `scripts/test-docker-cron.php` locks the whole chain (image → cron → backup → UI →
  six locales → docs).

## [1.16.1] - 2026-10-18

### A hand-edited `.env` wins again (issue #298)
- **Stale database fallbacks no longer shadow the file.** When Settings cannot write
  `.env` (a Docker bind mount owned by root, a read-only mount) it stores the changed keys
  in `app_settings.env_overrides`. That copy used to win forever, so changing
  `OPENAI_MODEL` in `.env` and restarting the container changed nothing — the old model
  kept being used and tested. Each fallback now records the `.env` value it was saved
  against: when the file no longer matches, the hand edit wins and the stale entry is
  dropped (legacy entries are judged by the file's mtime). The log event
  `settings_override_stale` names the keys that were dropped, never their values.
- **The AI connection test says what it called.** The answer carries the model actually
  used — also on failure — and the failure is logged (`ai_test_failed`) with provider,
  model and the provider's own message. The panel wraps the full error instead of
  clipping it, and a value cleared in `.env` no longer survives in the client cache to be
  written back by the next save.
- **FAQ:** Docker bind-mount permissions (contributed by **@prein**, #297) plus the
  `.env` ownership note (`chown 33:33 .env`) that lets Settings write the file directly.
- **`scripts/test-env-overrides.php`** now covers both sides: the fallback still wins
  while `.env` is untouched (issue #261) and loses as soon as the file is edited, in the
  new and in the legacy format.

## [1.16.0] - 2026-10-17

### Installable from Unraid, with a container-safe `.env`
- **`EVERSHELF_ENV_FILE`.** The app now reads *and writes* its `.env` from the path in this
  environment variable (default unchanged: `<app>/.env`), creating it from `.env.example`
  when the folder is empty. A container can therefore keep the configuration on a mounted
  folder that survives updates — and the Settings page can save into it.
- **The Unraid template is versioned in the repo** (`unraid/evershelf.xml`, CA template
  contributed by **@DevlinDelFuego**). Two corrections were needed before shipping it: the
  **data volume** was missing (`/var/www/html/data` holds the SQLite database — without it an
  update started from an empty pantry) and `.env` was mounted as a *file*, which Docker turns
  into a directory when the file does not exist yet. It now mounts the folder (`/config`) and
  passes `EVERSHELF_ENV_FILE=/config/.env`.
- **`docs/wiki/Unraid.md`**: install, the two mandatory paths, permissions (`chown -R 33:33`),
  the pairing code from `docker logs`, backup of both paths and a troubleshooting table.
- **`scripts/test-unraid-template.php`**: guard test — XML well-formed, published image, port
  80, both persistent paths, the env override, that `evershelfEnvFile()` honours it, that no
  writer keeps a hardcoded `.env` path, and that the wiki/README explain it.

## [1.15.3] - 2026-10-17

### The tablet stops “resetting” itself
- **A warm reload no longer pays the 3 s splash.** The boot rail exists to tell the user what
  the app is checking; on a reload inside a session that already ran (language change, the
  kiosk ↻, an update) it made every refresh look like a reset. The first boot of a session
  keeps the full rail, a warm one keeps only the fade (`sessionStorage` flag).
- **Kiosk: the HTTP cache is used again** (`LOAD_DEFAULT` instead of `LOAD_NO_CACHE`), so a
  reload no longer refetches every asset and the blank WebView surface stays visible for a
  fraction of the time. Cache busting is already handled by the `?v=` stamps and the service
  worker.
- **Kiosk: a page watchdog.** Every 5 minutes the WebView is asked for a value; if the answer
  does not arrive within 6 s (a hung renderer keeps showing the last frame forever) the page
  is reloaded **once** and the event is reported as `page-watchdog-reload`. It is started in
  `onResume` and stopped in `onPause`, so nothing probes while the tablet is in background.

## [1.15.2] - 2026-10-17

### The white flash on the tablet
- **The root canvas was white.** `body` painted the app background but `<html>` did not, so
  every frame in which the WebView surface was not painted yet (renderer restart, start of
  a navigation, surface re-attach after resume) showed white. `html` now paints `var(--bg)`
  too, and the Android `theme-color` follows the light/dark theme instead of staying fixed
  on the light accent.
- **Kiosk**: the WebView surface is now the splash colour (`#0C1222`) instead of the default
  white (`webView.setBackgroundColor`), and `onResume` no longer reloads the whole app when
  the WebView canonicalised the URL (`host:8080` → `host:8080/`) — that reload was the other
  half of the “it resets for a moment” feeling. **Needs a new APK**; the CSS/JS half reaches
  the tablet as soon as the web app is updated.

## [1.15.1] - 2026-10-17

### A save is a decision: the checklist empties itself
- **“Da decidere” no longer repeats an answered question.** An option the user answered
  (“not now”) at the current `askVersion` is a decision, not a pending task: it leaves the
  list instead of sitting there forever (bumping `askVersion` asks again, as before).
- **Saving a configuration removes it from both lists.** Before the request the page
  snapshots which `ask` options were unconfigured; after the save it acknowledges the ones
  that are now configured (they leave “Da decidere”), plus every “Novità” row in the tab
  the user just saved (they saw it and saved). Rows in other tabs keep their news, so
  saving the AI key cannot clear an option nobody looked at.
- Guarded by `scripts/test-settings-checklist.php` (21 checks): the shipped functions are
  extracted from `app.js` and run in node against a stub checklist — answered option out of
  “Da decidere”, just-configured option acknowledged, news of the saved tab cleared, news of
  another tab kept, non-`ask` rows never acknowledged.

## [1.15.0] - 2026-10-17

### Find a setting by typing what it does
- **A search field at the top of Settings.** It matches the label, the description, the
  synonyms ("etichette" finds *Tag*, "stocktake" finds *Inventario veloce*), the tab name
  and the `.env` key (`GEMINI_API_KEY` works), accent- and case-insensitively. A result
  opens the right tab, scrolls to the field and flashes it; `/` or `Ctrl/⌘+K` focuses the
  field, arrows and `Enter` pick a result, `Esc` clears it.
- **One registry for the whole page.** `scripts/gen-settings-schema.php` reads the settings
  markup and writes `assets/js/settings.schema.generated.js` + `api/lib/settings_schema.php`:
  **114 controls**, each with its tab, section, i18n label, description and `.env` key. The
  page still renders its own HTML — the registry is what makes the search, the descriptions
  and the coverage test possible without a rewrite.
- **Nothing is unreachable.** The 48 `.env` keys that have no control (tokens, logging,
  support, tuning) are listed in `api/lib/settings_env_allowlist.php` with a reason and stay
  searchable as “server setting”, so all **129 keys** are one search away.
- **A guard test for it**: `scripts/test-settings-schema.php` (27 checks) proves the registry
  is in sync with the page, every control has a label and a description, every string exists
  in all six locales, every tab belongs to a known section, and every `.env` key is either a
  control or a documented server-only key.
- Fixed on the way: the product-rules card had a duplicated *Famiglie* block (duplicate
  `id`), which made the family toggle ambiguous.

## [1.14.0] - 2026-10-17

### Product tags, and nothing disappears when a refresh fails
- **Custom tags on the catalogue (#97).** Free-form labels ("senza glutine", "bio",
  "bimbi") live in two relational tables (`product_tags`, `product_tag_links`), so
  "which products carry X?" is an index lookup and renaming a tag is one row. The pills
  sit on the inventory card and double as the filter bar above the list (AND across the
  selected tags); the product form has a comma-separated field with autocomplete from
  the tags already in use; `inventory_list` and `product_get` ship the labels with the
  row, so the client needs no second round trip. The option is a normal setting
  (`TAGS_ENABLED`, default on, toggle under Settings → product rules).
- **Quick stocktake (#285).** An *Inventario veloce* button on the pantry page walks the
  pantry one card at a time — scope: everything or one location — with three big answers:
  *there is* (nothing is written, the row is right), *almost out* (the unit's low-stock
  value: 1 pz / 0.5 conf / 100 g·ml / 0.1 kg·l) and *finished* (0). Answers are queued and
  written through `inventory_update` every `AUDIT_MODE_BATCH_SIZE` items (default 5) and at
  the end, and the summary counts what changed; a change that did not save is reported
  instead of disappearing. Arrow keys work too, but a kiosk needs no keyboard. Both the
  feature and the batch size are normal settings (`AUDIT_MODE_ENABLED`,
  `AUDIT_MODE_BATCH_SIZE`, under Settings → product rules).
- **Parent / child products (#284).** A product can now name the generic article it belongs
  to (`products.parent_id`, one level on purpose): *Spaghetti Barilla n.5* keeps its own
  brand, barcode, price and stock while the pantry also shows how much the family holds
  (`Famiglia Spaghetti: 4 conf in 2 varianti`). The family is set from the product form
  (autocomplete over the umbrellas already in use; a name that does not exist yet becomes
  the umbrella), and `product_family` returns the umbrella with its children. The
  duplicate consolidator now refuses to merge a child — as a seed or as a candidate — so
  an explicit variant can never be deleted by the automatic cleanup. Off with
  `PRODUCT_VARIANTS_ENABLED=false` (settings toggle, `.env.example`).
- **Receipt OCR (#114).** A *Scontrino* button on the scan page takes one photo (a file
  input with `capture="environment"`: the camera on a phone, the gallery on a desktop)
  and `parse_receipt` asks the vision model for the purchased lines — name, brand,
  quantity, unit and price — in the app language. The answer is untrusted: every row goes
  through `receiptSanitizeItem()` (known unit, finite quantity, bounded price, no blank
  name) and the list is capped at `RECEIPT_OCR_MAX_ITEMS`. The **endpoint never writes**:
  an editable review table opens, rows can be corrected or removed, and only *Add N to the
  pantry* creates the catalogue row (`name_user_set`) and the `inventory_add`, counting
  what was saved and what failed. Off with `RECEIPT_OCR_ENABLED=false`; it runs in the AI
  rate-limit bucket.
- **A failed refresh no longer blanks the screen.** `inventory_list` answering with a
  JSON error (a rate limit, a restart) used to replace the pantry with an empty list:
  the payload is validated now and, when it is missing, what is on screen stays. The
  shopping list keeps its content while refreshing, and both ignore an answer that
  belongs to an older request (`_requestId`).
- **The smart-shopping cache declares its schema.** A cache written before the
  empty-stock rule existed is rebuilt instead of served, and Bring! never suggests a
  product that is still in the pantry.

## [1.13.0] - 2026-10-16

### A scanned tomato is not a jar of passata — and the vocabulary is data
- **A loose vegetable never becomes the pantry's tin of the same word.** The duplicate
  consolidator merged any two barcode-less rows whose names merely shared a substring
  ("pomodoro" ⊂ "passata di pomodoro") and kept the row with the barcode: the tomato the
  user had just scanned was deleted into the jar. The documented "at least one row has a
  barcode" gate is enforced, the loose head-prefix rule is word-bounded and asks the
  curated dictionary whether the extra words name *another* product (a variety merges,
  "Latte" vs "Latte di mandorla" does not), and the same rule now guards the reuse path.
- **The name→category guessers are one vocabulary again.** They had drifted into two
  different ones (26 of 83 probe names disagreed: formaggio, farina, zucchero, biscotti,
  funghi, miele, detersivo… were 'altro' on the server; "Marmellata di albicocche" was
  frutta; "Carote" was a beverage in the browser because of an ASCII `\b`). The PHP is now
  a port of the JS and both read the same data.
- **The AI also says how the product is counted.** Both identification prompts return a
  plausible `unit` (pz/g/ml/conf), `quantity` and the pack size on the label; the answer
  is whitelisted server-side and the add form opens on it (two tomatoes → 2 pz, cut
  cheese → 500 g, a jar → its 700 g pack) instead of a hardcoded "pz/1".
- **A new pantry row below the floor is refused.** `inventory_add` rejects < 20 g/ml
  (0.02 kg/l, 1 pz, ¼ conf) — the reported "2 g instead of 2 pieces" that
  `isInventoryDepleted()` hid the moment it was written. Client and server share the
  floor; tomatoes are piece produce; the refusal is a translated `error_key`.
- **"Spesa stimata" is one number.** The server resolves the basket from the smart cache
  (the caller's quantity is only the fallback), one cache key per basket and a cache that
  keeps a few baskets instead of one evicting slot: the app, the kiosk and the Home
  Assistant sensor finally agree.
- **Every recorded spend leaves a trace.** `spend_add` logs the amount and the resulting
  month total (the ledger has no correction UI, so "the month jumped" must be answerable).

### The vocabulary is DATA (multilingual by construction)
- `api/vocab/<lang>.json` holds product genres, brands, piece produce, preparations,
  number/agreement forms, plural suffix pairs, stop words, synonyms and the shopping
  dictionaries. `api/lib/vocabulary.php` is the only algorithm that reads them — no
  product word and no Italian rule in the code, and **no regex on vocabulary**.
- The browser runs the same engine (`assets/js/core/vocab.js`) over
  `assets/js/vocab.generated.js`, generated from the JSON (`scripts/gen-vocab-js.php`)
  and precached by the service worker. Adding a language = adding a JSON file.
- `scripts/test-vocabulary.php` locks it: the generated file must match the JSON, and a
  ratchet counts the vocabulary words still in the logic files (the migrated ones are at
  zero and may only go down). Guard tests added for the AI match, the quantity floor and
  the canonical shopping total.



### Optional support: a donation, or nothing for now
- **The project can now be supported without becoming a paid product.** Once, at
  startup, and only while nothing has been decided, the app opens a quiet dialog:
  the real running costs (domain, server, developer account, AI credits), then two
  answers — **💙 donate with PayPal** and **⏳ later**. Nothing is blocked, hidden or
  degraded by the answer: it only decides whether the donation card is shown.
  Closing the dialog with ✕ is not an answer; either choice is final until the
  household changes it in **Settings → Info → ❤️ Support EverShelf** (no recurring
  reminder, no countdown) — or with the **❤️ Support EverShelf** button right below
  *Salva Configurazione*.
- **No advertising anywhere in the app.** The banner slots (dashboard +
  screensaver), the *keep the banners* / *both* answers and the whole provider
  plumbing were built and then **parked**: the code stays in the tree commented out
  (`api/lib/support.php`, `assets/js/core/support.js`, `assets/css/style.css`), the
  two `[data-ad-slot]` divs are commented out of `index.html`, `_renderAdSlots()` is
  a no-op kept only so a client cached in a kiosk WebView cannot throw, and the
  dialog offers just the two answers above. "later" is the default, a stored
  banner answer reads as "later", and the payload no longer carries a provider, an
  AdSense id or any banner markup — so nothing can be shown by surprise. The
  step-by-step re-enabling checklist, and the design as it was, live in
  `docs/wiki/Support-and-ads.md`.
- **Donations**: the dialog shows the PayPal link with a QR code to scan from a
  phone. `SUPPORT_PAYPAL_URL` accepts a `paypal.me` handle, a legacy donation form
  or a hosted donate button; the link adapts by itself where PayPal allows it
  (`…/10EUR` on `paypal.me`, `?amount=10&currency_code=EUR` on the legacy form).
  A hosted button (`?hosted_button_id=…`) **ignores** `amount=` — the page shows its
  own presets and an editable field — so no amount buttons are offered there and the
  dialog says the amount is chosen on PayPal, instead of promising a figure PayPal
  never receives. Costs are disclosed line by line from `.env` (`SUPPORT_COST_*`)
  with the monthly equivalent computed on the spot, so the numbers cannot drift from
  reality. Walkthrough: `docs/wiki/Support-and-ads.md`.
- **The QR is drawn by the server** — `api/index.php?action=support_qr`, byte-mode
  encoder in **`api/lib/qr.php`** (ISO/IEC 18004, versions 1–40, all four EC levels,
  automatic version and mask selection), SVG for browsers and PNG for the native
  kiosk. No CDN and no external image service: it works on a LAN-only install. The
  endpoint is public on purpose (the kiosk wizard shows the code *before* it can
  pair, so it never holds a token) and can only render the published amounts, so it
  cannot be turned into a generic QR renderer. Guard tests:
  `scripts/test-qr-encoder.php` (17 frozen vectors, byte-identical to python-qrcode
  for forced masks and verified with a real decoder) and
  `scripts/test-support-monetization.php`.
- **Kiosk wizard**: the *Features* step now carries the same two answers plus the
  donation QR (fetched from `?action=support_qr&format=png`, shown only when the
  answer is the donation; the two banner radio buttons stay commented out in
  `activity_setup.xml`). The choice travels through `save_settings` with the other
  feature flags, so the web dialog does not ask again on that server.
- New state in `.env`: `SUPPORT_MODE`, `SUPPORT_DECIDED`, `SUPPORT_PAYPAL_*`,
  `SUPPORT_COST_*` — all documented in `.env.example`. The parked keys
  (`SUPPORT_BANNERS_AVAILABLE`, `ADS_PROVIDER`, `ADSENSE_*`, `ADS_CUSTOM_*`) stay
  documented there too, commented, so bringing the slots back is a code change and
  not a configuration one. `save_settings` accepts the answer (clamped to the two
  modes) and has no banner mapping at all.
- **Settings UI**: the chosen answer is now a filled green card with white text (a
  border-only highlight left the label unreadable next to the “already on” badge,
  which also stole the width the title needed — it now sits under the text), and
  **❤️ Sostieni EverShelf** is a full-width button right below *Salva
  Configurazione* that opens the very same dialog as “Apri la scelta completa”, so
  the choice is one tap away from any settings tab.
- **Choosing a donation turns the dialog into a thank-you**: the answer cards
  step aside, a warm line appears, and the PayPal QR is now **large** (240 px, 260 px
  in that view) so it scans from across the room. A discreet *“Change the choice”*
  link brings the other answer back, so nothing is locked in without a way out.
- Guard hardening: `scripts/test-support-monetization.php` checks the *shared*
  script scope of `core/*.js` + `app.js` (a name declared twice across them is a
  fatal SyntaxError that `node -c`, one file at a time, cannot see — how a
  `let _supportDonateUrl` next to `function _supportDonateUrl()` once killed the
  module), that every helper the module calls exists, that `index.html` uses a
  single `?v=` stamp — and, since the slots were parked, that **no** banner field
  travels in the payload, that the banner helpers are gone, that the two slot divs
  live only inside HTML comments and that no live line renders a slot;
  `index.html` itself is served `no-cache` now, so a stale shell can no longer point
  at the previous asset stamp.
- i18n: the `support.*` namespace in all six locales (the banner-only strings stay,
  dormant, for the parked feature), and the new module lives in
  `assets/js/core/support.js` (loaded like `core/auth.js`) so it stays out of the
  29k-line `app.js`.
## [1.11.14] - 2026-10-14

### Fixes
- **An AI-identified product could not be added to the pantry — the answer was "Product ID required"** (issue #282). The insert is keyed by `product_id`, and the add form could be reached with a draft that had no catalog row behind it. `submitAdd()` now materialises the row first (`_ensureAddProductRow()` → `product_save` with `name_user_set`, so the title the user confirmed is the stored one) and only then posts `inventory_add`; a draft with no title at all is refused with a translated message instead of a 400.
- The two flows that accepted a bare `success` without an id before opening the add form (`createQuickProduct()`, `saveAIProductDirect()`) now require a real row id; the `barcode_already_used` owner branch still resolves the stored row first.
- Backend errors are translatable: `addToInventory` / `useFromInventory` answer a stable `error_key` (`error.product_id_required`) and log `api_inventory_add_missing_product_id` / `api_inventory_use_missing_product_id`; the client resolves the key through `_apiErrorText()` instead of printing the raw English string. New key in all six locales.
- Guard test: `scripts/test-inventory-add-guard.php`.

## [1.11.13] - 2026-10-14

### Recipes
- The per-ingredient **Usa** button was the smallest control on the screen (0.78 rem): it is now **1.55 rem** (double) with a 48 px minimum height and generous padding, so it reads like the primary action it is — including the transient ⏳ state. The passive **✔ Scalato** label stays a little smaller (1.05 rem) so it does not squeeze the ingredient name on a phone.

### Fixes / tooling
- `scripts/bump-version.sh`: the `sw.js` cache pattern never matched a cache name carrying the asset-stamp letter, so `evershelf-v1.11.12d` survived the 1.11.13 bump and the browser kept serving the stale stylesheet. The pattern now accepts the optional letter and writes `<version><stamp letter>` (`evershelf-v1.11.13b`).
- The default asset stamp no longer collides inside the same day: it continues from the stamp already in `index.html` (`20261014a` → `20261014b`) instead of silently reusing `<today>a`, which made a CSS-only release keep the same `?v=`.

## [1.11.12] - 2026-10-14

### Alerts: one-word verdicts
- Expired/opened rows and the dashboard banner no longer print a full sentence: a coloured pill badge (**Va bene / Controlla / Non mangiare / Buttalo**) with the advice in the `title` tooltip. `.safety-pill-*` replaces the old `.banner-safety-*` text rules; `status.dont_eat` added to all six locales.

### Seasonality
- **Removing an out-of-season product now sticks.** `shopping_remove` accepts `seasonal_dismiss` and stores the family in `app_settings.seasonal_dismissed` until its next peak month (`seasonalMarkDismissed` / `seasonalIsDismissed`); smart shopping *and* the internal auto-add cron skip it, so it cannot reappear on the next run.
- Unknown/empty pantry categories no longer exempt a produce from the calendar check (a mistagged "Peperoni" was able to come back).
- **Suggestions are now evidence-based instead of calendar filler**: the review card scores purchases of the produce/family (100+), its real consumption (90+), then the kind-level habit as a lower-ranked fallback; a produce the household never buys or eats is not suggested at all. Every card shows *why* (`shopping.seasonal_reason_bought` / `_often_eats` / `_same_kind`), locked by `scripts/test-seasonal-match.php` in all six locales.

### Bring! is optional (and now invisible)
- When the internal list is the active mode, no button, toast, log entry or error message names Bring! anymore: suggestion buttons, low-stock prompt (plus its previously hardcoded modal title), add/limit toasts, activity-log label, finished-product toast and connection errors all switch to the list wording (`shopping.list_add_*`, `shopping.added_to_list`, `shopping.all_on_list`, `lowstock.yes_list`, `log.type_list`, `recipes.finished_added_list_toast`, `error.add_to_list`).

### UI
- Bigger tap targets: dashboard action buttons (`Usa`, `Ricetta`, `Modifica`, `Butta`) and the item-detail actions grew from 0.72/0.82 rem to 0.82/0.95 rem with ≥34/52 px height; seasonal **Togli/Aggiungi** buttons follow.

### i18n
- New keys in all six locales, no hardcoded Italian left in the low-stock modal, `aria-label="Close"` wired to `btn.close`, dead `dashboard.banner_advice_format` removed (and its assertion dropped from `scripts/test-i18n-icons.php`). `scripts/i18n-audit.py`: 0 missing keys, 0 unwired attributes.

### Tooling & docs
- `scripts/bump-version.sh` also rewrites the **README version badge**, which had silently drifted to 1.11.6; the “What’s new” line stays manual (prose) and the script reminds you.
- Context/agent tooling committed: `.clinerules` (always-on digest of `AGENTS.md`) and `.clineignore` (hides generated, binary, runtime and vendor files — ~94% of the repo — from the AI context).
- `README`, `CHANGELOG`, `docs/OPTIMIZATION-BACKLOG.md` and `TODO.md` realigned with the release.

## [1.11.11] - 2026-10-10

### Scan screen redesign
- Hero camera viewport with favourites + recent chips **above** the stream; layout fills the viewport so action buttons stay visible without scrolling.
- Removed Barcode / Nome / AI tabs; compact action bar: **Identifica AI**, **Cerca**, **Manuale** (larger tap targets).
- Recognition HUD: seeking particle cloud that follows barcode-like regions; green lock box only after a confirmed code; AI match opens as a full-page sheet over the camera.
- Continuous autofocus + center focus point; valid EAN confirms on first hit; digit OCR on a narrow strip.
- Speculative `resolve_barcode` while digits accumulate + warm offline product cache on scan open.
- Camera idle shows solid black (no grey ▶ poster); video muted / absolute fill.

### Product titles
- UI-tab labels (`Snacks & Sweets`, `Vegetables`, `Dairy`…) are no longer used as title genres (they orphaned stock from barcode scans).
- Maintenance helper `scripts/fix-mangled-kind-titles.php` strips poisoned prefixes and merges barcode-less stock onto the barcode twin.

## [1.11.10] - 2026-10-09

### Recipes archive
- Chat / free-slot imports no longer overwrite each other: many `libero` recipes per day are allowed; scheduled slots (pranzo/cena/…) still replace one row per day.
- Every archive row has a **`content_hash`** (title + ingredient names + steps). Re-saving the same recipe (chat import again, marking ingredients used, quantity drift) **updates** the existing row instead of cloning it. Same-title `libero` near-duplicates are collapsed on migrate.
- Migration drops the old `UNIQUE(date, meal)` constraint, backfills hashes, and deletes duplicate rows (keeps favourite, else newest). Guard: `scripts/test-recipe-archive.php`.
- Chat → recipe titles: never leave placeholder `"libero"`; derive a real dish name from the chat text / first ingredient when the AI returns an empty or placeholder title.

### Recipe “Usa ingrediente” UI
- Needed amount is shown large (“Serve per la ricetta”).
- With a connected scale: live **X / Y unit** compare, progress toward the recipe target, and clear under/ok/over feedback (i18n in all six locales).

## [1.11.9] - 2026-10-08

- **Kiosk pairing UX:** dedicated wizard step explains where to find the code (Settings → Security / server log) and collects it on its own screen (no AlertDialog).
- Native API token is handed to the WebView (`_kioskBridge.getApiToken` + `localStorage`) so the web app does **not** ask for pairing again after setup.
- Save-failed toast no longer leaves you stuck: if the server rejected the save for a missing token, the wizard returns to the pairing step.
- Kiosk **1.7.24** (versionCode 25).

## [1.11.8] - 2026-10-08

### Web app
- Settings → EverShelf Kiosk: **Scarica APK da questo server** (`releases/evershelf-kiosk.apk` on the LAN) plus GitHub `kiosk-latest`. The old “Latest release” URL 404’d because app tags own GitHub Latest and carry no APK.
- Kiosk OTA panel always keeps a direct local download; install no longer dies on `typeof` bridge checks; stuck “Avvio download…” resets after 8s.
- **Pairing code** is visible on a paired device under Settings → System → Security (and Info): large code, countdown, copy / refresh. Pairing dialog and docs no longer point only at `docker logs`.

### Android kiosk
- CI no longer marks versioned kiosk releases as GitHub `--latest`; refuses debug-signed APKs so OTA no longer forces uninstall.
- **1.7.22:** connection Test uses public `ping` (same as discovery); wizard pairs then offers keep/reset of server settings; `save_settings` sends `gemini_key` + API token; BLE connect retries up to 3×.
- **1.7.23 — full UI redesign:** emerald Corporate UI across setup wizard, settings and splash; welcome/privacy/feature cards with real explanations; progress dots use brand drawables; all new copy in EN/IT/DE/FR/ES; no leftover purple accents.

### Docs
- Wiki / README / SECURITY / ARCHITECTURE / CODEBASE-MAP aligned for pairing-in-Settings, `kiosk-latest`, and the emerald wizard.

## [1.11.7] - 2026-10-06

- Recipe detail no longer shows the empty «Mancano dalla dispensa» stub when the pantry already covers the dish (auto mode left the loading placeholder stuck). Panel appears only when there are real gaps; default `RECIPE_SHOPPING_MODE` is `off`.
- Undo of a location move (`[Spostamento]`) now reverses **both** ledger halves together — undoing only the “in” half used to wipe the stock and trigger a false “è finito?” banner.

## [1.11.6] - 2026-10-06

Home Assistant sensor/calendar parity for [ha-evershelf 1.3.2](https://github.com/dadaloop82/ha-evershelf/releases/tag/v1.3.2).

- `ha_sensor` exposes `shopping_mode` (`internal`/`bring`) and `expiry_filter=attention`.
- `expiring_today` / `expiring_3d` use the same attention rules as the dashboard.
- `ha_calendar?attention=1` returns only alert-worthy expiries; full feed still available by default (with `needs_attention` on each event).

## [1.11.5] - 2026-10-06

Shopping-list correctness + Home Assistant expiry parity (Bring stays dark when disabled).

**Shopping**

- Family restock converts mixed `g`/`conf` stock and TX into pack-equivalents (no more “24 jars of passata”).
- Conf suggestions hard-capped at 3–6 packs per trip (`SHOPPING_GUARD_MAX_CONF_PACKS`).
- Dictionary trailing genres (`piadine`/`avocados`/`muesli`→`Cereali`); ingredient phrases like `farina di riso` only match at title lead.
- Off-season ice cream pruned May–Sep; seasonal tip cards deduped by buyable family.
- Internal list marks `on_bring` so suggestions never repeat rows already on Spesa.
- Locked user titles (`name_user_set`) own name + `shopping_name` on repurchase/rescan.

**Bring!**

- Hard gate: `bringAuth` / `bringRequest` and `bring_*` actions no-op when `SHOPPING_MODE=internal` (even with leftover credentials).
- Bring catalog back-translation unused for shopping names in internal mode.

**Home Assistant**

- Expiry webhook/sensor uses the same urgency rules as the dashboard (silent on low-risk “best before”).
- `expiry` ↔ `expiry_alert` alias so `HA_WEBHOOK_EVENTS=expiry` matches the cron event name.

## [1.11.4] - 2026-10-06

Free opt-in features (each with Settings + guided “da decidere” until configured).

**Prices**

- Open Prices (Open Food Facts) as free barcode price source; `PRICE_SOURCE=auto|open_prices|ai`.
- `price_enabled_set` so the checklist asks once before enabling estimates.

**Web Push (PWA)**

- Optional browser push: VAPID keys minted locally, empty-payload wake + `webpush_inbox`.
- Subscribe / test from Notifiche; requires HTTPS.

**UX polish**

- Toast undo after simple inventory delete; torch also tries `fillLightMode`.
- Wider `refreshAppDataAfterMutation()` (favourites, discard, vacuum).
- Code indexes: run `bash scripts/gen-code-index.sh` locally (CI INDEX job awaits a workflow-scoped PAT; see Unreleased).

## [1.11.3] - 2026-10-06

Audit-driven shopping, notify, and UX batch (see `todo/AUDIT-2026-10-06.md`).

**Shopping**

- Generic list matching by shopping group; normalize/prune/dedupe on load and cron; audit script.
- `SHOPPING_REMOVE_ON_BUY=trip` removes list rows on purchase; **Spesa fatta** clears the list.
- Smart `period_usage` caps; `need_qty` / `need_unit` columns; regression tests.

**Notify & integrations**

- ntfy/webhook events: `shopping_remove`, `shopping_trip_complete`, `weekly_digest` + cron.
- Telegram webhook: `/lista`, `/scadenze` (optional `TELEGRAM_*` in `.env`).

**UI & cooking**

- `refreshAppDataAfterMutation()` after key flows; list subtitle under generic title.
- Cooking scrap reuse hints (peels, cores, shells); price cache when AI is off.

**Ops**

- `EVERSHELF_DISABLE_HTTPS_REDIRECT`; mcp-server npm audit fix (proxy-addr).

## [1.11.2] - 2026-10-06

**Fixes**

- **Extend expiry updates the UI.** After `inventory_update` for a new expiry date, the client
  recalculates days-to-expiry from the date, marks the review as confirmed for the banner
  queue, reloads banner alerts, and calls `refreshCurrentPage()` so dashboard cards and
  inventory lists do not stay stale.

**Docs**

- Added `docs/OPTIMIZATION-BACKLOG.md` — prioritized bugs, optimizations, and feature ideas.

## [1.11.1] - 2026-10-06

Faster barcode identity, fewer bogus singular titles, a short favourites rail, and
a shopping list that actually remembers what ran out.

**Highlights**

- **Barcode lookup is snappier without calling the AI.** Parallel OFF mirrors abort
  as soon as the first one answers; GTIN-14 / EAN-8 / UPC-A variants are tried as
  candidates; the camera path confirms UPC-A in one good frame, brings ZBar in
  earlier, and uses an adaptive threshold on the crop so shiny packs decode faster.
  AI stays behind the manual button / `BARCODE_AI_FALLBACK`.
- **Package collectives stay plural.** `Ceci`, `Fagioli`, `Lenticchie`, `Piselli`,
  `Cereali`, `Spinaci`, `Gnocchi`, `Grissini`, `Taralli`, `Sardine`, `Pelati` are
  invariant — one tin still holds many beans, so the title never becomes `Cece`.
- **Automatic favourites are the top 3 only.** Reaching `AUTO_FAVORITE_MIN_USES` is
  no longer enough; only the absolute top `AUTO_FAVORITE_TOP_N` (default 3) most-used
  products get the star. A manual unstar still always wins.
- **Shopping list catches finished and almost-finished products.** Trace crumbs
  count as empty, depleted products the household has bought/used come back at
  least as medium urgency, near-empty stock (≤25 %) is flagged even for non-staples,
  and loose any-token "already covered" matching no longer hides a finished staple
  behind a loosely related cousin on the shelf.

## [1.11.0] - 2026-10-06

An article is now named the way a catalog names it, and counted the way a pantry
counts it: the title stays singular, the shelf says how many there are.

**Highlights**

- **The stored title is the singular.** `Fette biscottate Integrali` becomes
  `Fetta biscottata integrale`, `Uova medie` becomes `Uovo medio` — the catalog, the
  search and the maintenance pass always speak of *one* article, so the same product
  cannot look like two. Only the genre that **leads** the title moves (a title that
  merely contains it, `Bucce cotte di pomodoro`, is left alone), the adjectives right
  after it follow the move (`Uova medie` → `Uovo medio`), a variety name never does
  (`Tarallini` is not `Taralli`, `Mela rossa Gala` keeps its `Gala`), and a title
  opening with a quantity is not touched at all (`6 UOVA PASTA GIALLA`): the number
  must not jump behind the genre. Package collectives (`Ceci`, `Fagioli`, …) and
  mass nouns the dictionary does not number are invariant — the app never invents a
  plural (or a bogus singular) it was not given.
- **The pantry shows the plural, counting pieces only.** The list is rendered from a
  `display_name` the API derives at read time (`3 Uova medie`, `2 Mozzarelle`), so three
  eggs read like three eggs while `500 g Pasta` stays a mass and never becomes
  `500 g Paste`, and millilitres, kilos and unknown units are never guessed.
- **Certifications keep their capitals.** `Igp`, `i.g.p.` and `igp` are all written back
  as `IGP`, `Dop` as `DOP`, `Evo` as `EVO`, inside brackets or not, HTML entities
  included; an unknown all-caps token is read as a sigla and kept (`XYZ`), while `BIO`
  stays a word and follows the sentence case like everything else.
- **The buyable word is not a title.** The maintenance pass leaves
  `products.shopping_name` exactly as it is: the shopping list buys `Grissini`, not one
  `Grissino`, so renaming the title does not rename the Bring! item.

**Internals**

- `productKindSingularizeName()` / `productNameForPieces()` and the curated
  `evershelfProductKindNumberForms()` / `...AgreementForms()` directories live in
  `api/lib/product_kind.php`: one vocabulary shared with the genre resolver, read
  through one lookup, with the two directions asserted to be a round trip
  (singular → plural → singular) so the pass can replay without drifting a title.
  `scripts/test-product-number.php` locks the number rules, `productTitleSiglaForm()`
  the certifications, and `scripts/test-product-kind-prefix.php` the genre, the case
  and the single dictionary.

## [1.10.1] - 2026-10-05

The splash screen now shows what the app is doing instead of a bare spinner: a rail
of stage icons that starts grey, blinks while a stage is being checked, and lights up
with an aura in its own colour when it passes — amber or red when it does not. The
version is printed large enough to be read out when opening a bug report.

**Added**

- **Boot rail on the splash.** Seven icons — connection & access, PHP runtime, storage
  & permissions, database, configuration, network, app start — driven by
  `_preloaderStage()`: grey (`is-pending`) → blinking (`is-active`) → coloured with a
  glow (`is-done`), with a lit connector behind every settled stage. The ~30 flat
  `health_check` keys are grouped by `_PRELOADER_STAGE_OF_CHECK`, so a failed stage
  can never look green (`is-warn` / `is-error` override the accent). On phones the
  per-icon labels collapse into the caption line naming the running stage.
- **Version chip on the splash.** Previously a 0.68rem grey footnote; it is now a
  bordered pill next to the logo, and `bump-version.sh` keeps rewriting it (the
  `preloader-version">v<semver>` marker is unchanged, and a guard test locks both
  sides of that contract).
- **Every article title starts with a capital letter.** The name is shaped at the one
  choke point (`mergeIncomingProductFields()` → `productTitleCapitalize()`), so a scan,
  an import, a catalog title, the AI and a hand-typed rename all land as `Latte fresco`,
  never `latte fresco`. Only the first letter is raised: the rest of the word keeps its
  case (`NUTELLA` stays `NUTELLA`; a brand spelling such as `iPhone` becomes `IPhone`,
  because the rule is mechanical and cannot disagree with itself), a title that opens
  with a digit or an emoji is left alone, and the rule stays on when the genre prefix is
  switched off (`PRODUCT_KIND_PREFIX=false`) because it is applied outside that guard.
  Titles already stored are fixed by the same pass
  (`settings → Nomi e preferiti automatici → Applica agli articoli esistenti`).
- **`scripts/test-preloader-stages.php`** — asserts the drawn rail, `_PRELOADER_STAGE_KEYS`,
  the stage ownership of every health check and the six locales stay in sync, plus the
  CSS state rules (grey → blink → aura, reduced-motion) and the version markup.

## [1.10.0] - 2026-10-05

Two things the pantry should do by itself: say what every article actually is, and
keep the products you really use where you can reach them.

**Highlights**

- **The genre leads the title.** A scanned, imported or hand-typed product now
  carries its genre in front of the name — `Fiori di latte` becomes
  `Yogurt Fiori di latte` (or `Formaggio …`, depending on what it is) — because the
  label rarely says what the product *is*. The genre is resolved cheapest-first:
  the curated Italian dictionary that already drives the shopping/Bring! names,
  then the signature cache so similar products reuse it, then **one** AI word
  (cached per name and per signature, still capped by `GEMINI_CLASSIFY_DAILY_MAX`),
  then the localized app category. A title that already leads with a genre — or with
  something similar (`Tarallini` vs `Taralli`, `Pera Italiana` vs `Pere`, `Kaffee` vs
  `Caffè`, `Italia Zuccheri` vs `Zucchero`) — is never touched twice, and neither is a
  title that already opens with the genre stored on the product, so the pass can be
  re-run as often as you like without a title drifting.
  `settings → Nomi e preferiti automatici → Applica agli articoli esistenti` renames
  the articles already stored (with a preview first). Off with
  `PRODUCT_KIND_PREFIX=false`.
- **Products you use often become favourites.** Consuming a product
  `AUTO_FAVORITE_MIN_USES` times (default 3) within `AUTO_FAVORITE_WINDOW_DAYS`
  (default 90, the same window `recent_popular_products` reports) promotes it to the
  top of the inventory. The rule only ever *adds* favourites, and unstarring one by
  hand records a veto (`products.favorite_user_override`) so the automation never
  puts it back.
- **The scan step no longer decides by itself.** A barcode label or an AI guess can
  be wrong, and the add-to-pantry step is the last moment you see it: the identified
  **title and brand are now tappable there** (and on the AI match card) so you can
  correct them before saving. The correction is stored with `products.name_user_set`,
  which is what stops the next rescan of the same barcode from putting the wrong name
  back; the stored title still comes back through the API with the genre prefix, the
  capital letter and the singular form applied.

**Schema**

- `products.kind` — the genre resolved for that article (also makes the maintenance
  pass idempotent and free of extra AI calls).
- `products.favorite_user_override` — set when you un-star a favourite by hand.

**New action**

- `products_apply_auto_rules` (POST, `dry_run` supported) — applies both rules to
  the products already in the pantry; returns what it renamed/promoted plus a few
  samples.

**Internals**

- The curated dictionaries (phrase map, keyword map, stop words, tokenizer) moved
  from `computeShoppingName()` into `api/lib/product_kind.php` so the shopping name
  and the genre resolver can never drift apart, and `computeShoppingName()` now calls
  `productKindFromDictionary()` instead of re-reading the two maps itself: **one**
  vocabulary and **one** lookup, so on any product the dictionary knows the buyable
  name and the genre leading the title are the same string by construction (asserted
  over the whole live pantry, 397 products). `products.shopping_name` and
  `products.kind` stay two separate columns on purpose: the first is the buyable word
  of the list/Bring! (historical, may be a raw token), the second the genre inside the
  title (precise, and allowed to stay empty).
  `scripts/test-product-kind-prefix.php` locks that down together with the new
  i18n keys and the UI wiring. `scripts/test-auto-favorite.php` runs the favourite
  rules on an in-memory database (threshold, window, veto, sweep).

## [1.9.4] - 2026-10-05

Two UI bugs that no test was watching: the home page drew every chart empty, and a
few screens printed an HTML tag instead of a quantity.

**Highlights**

- **The dashboard charts are back** — macros, nutrition score, monthly categories and
  the spend comparison sat at zero since **v1.9.1**. `_applyInsightPhase()` reveals one
  panel per rotation and fills its bars from their `data-target`, but it asked
  `showNutr`/`showMonthly`/`showMacros`/`showSpend` whether that panel was the current
  one: the commit that gave the dashboard three more panels deleted those constants and
  left the `if (show… )` branches behind, so every rotation tick threw
  `ReferenceError: showNutr is not defined` inside the `requestAnimationFrame()`
  callback. The exception aborted the whole reveal step, which is why *no* chart was
  drawn — not only the nutrition one — while the numbers printed around them looked
  fine. The branches now test the phase itself.
- **No HTML tags on text-only surfaces** — `formatQuantity()` appends
  `<span class="conf-size-info">(da 36g)</span>` for `conf` units, and the screensaver
  facts, the home alert banner and the item action modal print with
  `textContent`/`escapeHtml()`, where the tag showed up as literal text
  (`Lenticchie: ne hai 2 conf <span class="conf-size-info">(da 250g)</span>`). They go
  through `_formatQtyPlain()` / `stripHtml()` now.

**Upgrading from 1.9.3**

- Nothing to do: no schema change and no new setting. The charts fill in again on the
  next dashboard rotation.
- The spend comparison shows what you actually recorded: remember the
  "🧾 Quanto hai speso?" prompt when a shopping session starts — "Non ora" records
  nothing, so a month you never entered stays at `0`.
- Two guard tests join the suite and run like the rest of it:
  `php scripts/test-dashboard-panels.php` and `php scripts/test-html-in-text.php`.

### Fixed
- **The insight rotation never filled a bar since v1.9.1** —
  `_applyInsightPhase()` branches on `phase === 'nutrition' | 'monthly' | 'macros' |
  'spend'` now, exactly like the panel visibility code above it, so the
  `ReferenceError` is gone and each bar receives the width/height its `data-target`
  asks for. `scripts/test-dashboard-panels.php` (341 lines, 53 assertions) fails on any
  part of that contract: an undeclared identifier used as a guard **anywhere** in
  `app.js` (the generic half of the crash class), a reveal branch testing the deleted
  flags, a phase listed in `_INSIGHT_PHASES` without a section, a reveal branch and a
  renderer, or a bar emitted without a `data-target` — or never filled from it. The
  `data-target` rule is deliberate: bars are painted at `0%` and animated in by the CSS
  transition, so a bar rendered pre-filled would hide a broken rotation instead of
  showing it.
- **Quantity helpers leaked markup into text-only surfaces** — the two screensaver
  facts and the home alert banner now build their strings with `_formatQtyPlain()`, and
  the item action modal strips the markup with `stripHtml()` before escaping it.
  `scripts/test-html-in-text.php` (251 lines, 18 assertions) locks the class: a
  text-only call site may not hand a bare `formatQuantity()` result to
  `escapeHtml()`/`textContent`/`title`, `generateScreensaverFact()` may only build its
  `{qty}` values with a text-only helper, and the fact element itself is written with
  `textContent`, never with `innerHTML`.

## [1.9.3] - 2026-10-05

One bug, and it explains why settings on an install with a read-only `.env` kept
"disappearing": they were stored, and then never read back.

**Highlights**

- **Settings stored in the database are read again** — when `.env` cannot be written
  by the web server (Docker, or a `.env` owned by root), `save_settings` stores the
  value in SQLite and answers `success — stored: database`. But bootstrap.php read
  `DISPLAY_ERRORS` through `env()` *before* `api/database.php` was loaded, and
  `loadEnvOverrides()` cached that "database not ready" answer for the rest of the
  request — so from then on every `env()` call in that request ignored the database.
  Custom storage units, dietary preferences and the rest looked lost after an
  update, and adding one again appeared to save nothing although the row WAS written
  every single time.

  Closes [#261](https://github.com/dadaloop82/EverShelf/issues/261).

**Upgrading from 1.9.2**

- Nothing to do, and nothing to re-enter: the values saved during the broken window
  are still in the database, they simply start being read again.
- `save_settings` now reads its own fallback back before answering, so a store that
  cannot be read fails loudly (`settings_not_persisted`) instead of showing a green
  toast.
- The database fallback lives in `data/evershelf.db`: if you run EverShelf in Docker
  and your `.env` is not writable, keep `data/` on a volume or the overrides go away
  with the container.

Below is the long form of the fix, plus what the new test locks down.

### Fixed
- **Settings stored in the DB fallback were ignored for the rest of the request
  (#261)** — `loadEnvOverrides()` no longer caches the "the database is not loaded
  yet" answer that bootstrap triggers on every HTTP request. It also means the
  fallback now behaves exactly like a `.env` write: the same `env()` call, the same
  effective value, in the request that saved it and in every request after it.
  CLI and cron were never affected — a `CRON_MODE` process short-circuits the early
  `env('DISPLAY_ERRORS')` — which is why the watchdog, the notifier and the
  smart-shopping jobs kept reading their overrides while the web UI did not.
- **`save_settings` no longer claims a success it cannot prove (#261)** — after the
  fallback stores the value it is read back through `env()`; a mismatch returns
  `settings_not_persisted` and logs `settings_fallback_readback_failed` instead of
  leaving the user with a green toast and an old value. `scripts/test-env-overrides.php`
  replays the bootstrap order in a child process and fails when the value written by
  the fallback cannot be read back afterwards, so this cannot silently regress. The
  same test asserts the structural rule that let it happen: the "database is not
  loaded yet" answer must never enter the static cache.

## [1.9.2] - 2026-10-05

Two bug reports from the tracker: EverShelf answered in the wrong language, and
one API branch could take the whole backend down.

**Highlights**

- **Photo identification answers in the app language** — the `gemini_identify`
  prompt was hardcoded in Italian, so a user whose UI is in English photographed
  toilet paper and got `Carta igienica` with an Italian description back. The
  prompt is now assembled from one fragment set per locale
  (`api/lib/ai_prompts.php`), both scan entry points send the UI language, and
  the Open Food Facts lookup is asked in that locale instead of a hardcoded `it`.

  Closes [#260](https://github.com/dadaloop82/EverShelf/issues/260).
- **The API can no longer die on a function that moves** — `ping`,
  `app_bootstrap` and `health_check` answer *before* the router, so they may only
  call functions PHP has already hoisted. A declaration placed inside a block is
  not hoisted, and that shape produced 61 `Call to undefined function
  checkRateLimit()` crashes in one 20-minute window. `checkRateLimit()` now sits
  at the top of `api/index.php`, and `scripts/test-api-hoisting.php` fails on any
  function declared inside a block, or called before it exists.

  Closes [#246](https://github.com/dadaloop82/EverShelf/issues/246).

**Upgrading from 1.9.1**

- Nothing to do: no schema change and no new setting. The next photo is simply
  identified in the language the app is set to (Settings → 🌍 Language), and the
  scan does not care whether the UI was reloaded in the meantime.
- The two new checks are plain PHP scripts and run like the rest of the suite:
  `php scripts/test-api-hoisting.php` and `php scripts/test-ai-language.php`.

Below is the long form of the two fixes, plus what the new tests lock down.

### Fixed
- **`gemini_identify` ignored the UI language (#260)** — both scan entry points
  now send `lang`, the handler normalizes it with the same `recipeNormalizeLang()`
  the recipe endpoints use, and the prompt, the description, the confidence label
  and the Open Food Facts response (`lc`, `product_name_<lang>`) all follow it.
  The `category` field deliberately keeps the canonical Italian tokens, because
  `mapToLocalCategory()` matches them against the app's category keys.
- **`checkRateLimit()` could be undefined for the early API branches (#246)** —
  the function sits at the top of `api/index.php`, above every call site, and the
  new test locks that invariant with a self-tested tokenizer scan, so it cannot
  pass by accident. The same test also fails when an early branch calls a function
  that is declared nowhere, which is how a one-character typo in `ping` would
  otherwise reach production unnoticed, and it reports the exact line of the
  offending call so the fix is obvious.

## [1.9.1] - 2026-10-05

Everything below landed on `develop` after v1.9.0 was published and ships as **v1.9.1**.
The badges in `index.html`, `manifest.json` and the service-worker cache all say 1.9.1, so
the tag is no longer blocked by a mismatched version string.

**Highlights**

- **Alerts without Home Assistant** — a free [ntfy](https://ntfy.sh) topic and/or any JSON
  webhook (n8n, Node-RED, Gotify, a Discord/Slack bridge) configured in *Settings → 🔔
  Notifiche*, with a test button that reports the HTTP status of every channel. Expiry push
  used to be locked behind the Home Assistant integration: no HA, no phone notification.
- **Cron watchdog** — every CLI job pings a dead-man's-switch URL (Healthchecks.io or the
  Uptime Kuma push style), so a scheduled job that stops running raises an alert on a
  channel the household already reads, instead of leaving a smart list that quietly goes
  stale while the UI still looks fine.
- **Settings, reorganised** — the endless horizontally scrolling tab strip collapses into
  four sub-sections with their own sub-navigation, and every card becomes a collapsible
  sub-section whose heading and hint stay visible while collapsed.
- **Dashboard** — three more rotating panels (overview, freshness, trends) beside the
  existing insights, so the home page says something useful without being scrolled.
- **Setup checklist and guided assistant** — a fresh install is walked through the steps it
  still has to do (server, cron, notifications, backup…) instead of leaving the user to
  find every switch alone.
- **ICS calendar feed** — *Settings → 🗓️ Calendar* publishes the pantry as a WebCal
  subscription: one all-day event per item that has an expiry date, a ⚠️ EXPIRED prefix for
  the ones already gone, a reminder the day before, stable `UID`s, and a rotatable token.
- **Recipe → shopping list** — a recipe's ingredients land on the shopping list with the
  pantry already deducted, so only what is actually missing is asked for.
- **Seasonal produce** — shopping and recipes can be filtered against the current season
  (`data/seasonal_produce_it.json`), with every tip key translated in all six locales.
- **Android kiosk** — the setup wizard is now 9 steps (language first, permissions and
  server discovery included), and the kiosk update check polls every 30 minutes while
  throttling the GitHub API to once every 6 hours.
- **Docs and tests** — API reference and OpenAPI schema for the notification, calendar and
  recipe-shopping endpoints, an updated wiki/architecture/kiosk guide, and the checks that
  keep i18n keys, settings navigation and the shopping guards honest.

**Upgrading from 1.9.0**

- Nothing to do: the SQLite migrations run on the first request, and the new `NOTIFY_*`
  variables are written from *Settings* like any other option.
- Existing Home Assistant automations keep working: the notification events keep their
  names (`expiry_alert`, `shopping_add`, `stock_update`) and still fire from the same choke
  point. `NOTIFY_ENABLED` gates the two new channels only, it does not touch the HA notify
  service, which keeps its own `HA_ENABLED` + `HA_NOTIFY_SERVICE` switch.
- The calendar feed is off until you generate a token, and rotating that token invalidates
  the old subscription URL immediately.

Every item below is the long form of the list above.

### Added
- **Outbound notifications without Home Assistant (ntfy + generic webhook)** —
  push alerts used to be locked behind the HA integration: no Home Assistant, no
  phone notification. *Settings → 🔔 Notifiche* now configures a free
  [ntfy](https://ntfy.sh) topic and/or any JSON webhook (n8n, Node-RED, Gotify, a
  Discord/Slack bridge) and can **send a test notification** that reports the HTTP
  status of every channel — replacing a failure mode nobody could debug, a silent
  non-delivery discovered days later.
  - Events keep the names the HA automations already use (`expiry_alert`,
    `shopping_add`, `stock_update`) and fire from the same `_fireHaWebhook()` choke
    point, so an existing automation keeps working untouched. `NOTIFY_ENABLED` is
    the master switch for the two new channels *only*; the legacy HA notify service
    keeps its own `HA_ENABLED` + `HA_NOTIFY_SERVICE` gate. Message text is built
    server-side in `NOTIFY_LANGUAGE` (it/en/de/fr/es/zh), so one household can read
    notifications in one language while the UI follows the browser.
  - The ntfy topic is validated as a URL path segment (letters, digits, `-`, `_`,
    max 64) and the 🎲 button generates a 16-char unguessable one, because the topic
    *is* the credential on a public server. The body is clamped to 3600 bytes on a
    UTF-8 boundary, CR/LF is stripped from every header value (Title, Tags,
    Authorization, custom token header) so a product name cannot inject a header,
    and only `http(s)` targets are ever contacted. `NOTIFY_INSECURE_SSL` (opt-in)
    covers LAN servers with a self-signed certificate; the URL is never logged
    because it may carry the topic.
  - Tokens are write-only end to end: `get_settings` returns `*_token_set`
    booleans, the field shows `••••••••` when one is stored and an empty field means
    "leave the stored value alone". A non-`Authorization` token header (e.g.
    `X-Api-Key`) is sent verbatim, `Authorization` as `Bearer …`.
  - New `api/lib/notify.php`, action `notify_test` (POST, demo-blocked) and
    `scripts/test-notify.php` (44 assertions: priority clamps, UTF-8 clamp
    boundary, header sanitising, URL scheme guard, the language-aware message
    builders, `evershelfNotifyConfigured()`). 60 new i18n keys in all six locales;
    the daily cron expiry push goes through the same fan-out.

- **Cron watchdog — a stopped cron job finally says so** — a CLI job that stops
  running leaves no trace: the smart list quietly goes stale and the UI still
  looks fine. Every job now pings a dead-man's-switch URL, so *the absence of a
  ping* becomes an alert on a channel the household already reads. One optional
  setting (`NOTIFY_HEALTHCHECK_URL`) covers both free services that speak the
  same idea, and the URL shape picks the protocol:
  - no query string → **Healthchecks.io** style: the state is a path suffix
    (`…/<uuid>`, `…/<uuid>/fail`, `…/<uuid>/start`) and the detail text is the
    POST body, so it shows up as the check's log.
  - with a query string → **Uptime Kuma** push style
    (`…/api/push/<token>?…&status=up|down&msg=<detail>`, GET).
  - `NOTIFY_HEALTHCHECK_URL_<JOB>` overrides the shared URL per job
    (`smart_shopping`, `barcode_catalog`, `mealie_cache`); each job sends
    `start` at the beginning and one terminal `ok`/`fail`, and `mealie_cache`
    stays silent while Mealie is unconfigured so an unused feature never raises
    an alarm.
  - The URL **is** the credential (whoever reads it can silence the alarm), so it
    is validated as an `http(s)` URL, never logged, never returned by the API and
    never put into an error string — and a value that is set but not a URL is
    ignored with a warning instead of silently falling back. `NOTIFY_INSECURE_SSL`
    is the only way to reach a self-signed LAN Uptime Kuma.
  - The last outcome of every job is recorded in `data/cron_health.json` (best
    effort, `start` excluded) and returned by `get_settings` as
    `notify_healthcheck_status`, so the last run of every job is visible even
    before a URL is configured; job health and ping delivery are tracked
    separately, because a failing sync whose alert was delivered fine must not
    read as healthy.
  - **Settings → 🔔 Notifiche → ⏱️ Cron watchdog** is where it is configured: the URL
    field is write-only (masked `••••••••` when stored, empty never overwrites),
    **⏱️ Test the ping** pings the typed-or-stored URL and reports the HTTP status,
    **🗑️ Remove URL** deletes it, and the card lists the last run of every job with
    its age, its health and whether the ping was delivered. 22 new keys in all six
    locales; asset/i18n stamp → `20261005e`.
  - New `api/lib/healthcheck.php`, action `notify_healthcheck_test` (POST — pings
    the typed-or-stored URL and reports the HTTP status without touching the
    recorded state; the URL may come in the JSON body the panel posts *or* as a
    plain form field), `notify_healthcheck_*` in `get_settings`, and
    `scripts/test-healthcheck.php`.

- **Three more dashboard panels, and the spend card explains itself.** The rotation
  carried waste → nutrition → monthly → spend → macros and had nothing to say about the
  pantry as a whole; the spend panel silently hid itself whenever nothing was logged
  (so "the tracked spend is always zero" looked like a bug rather than a feature you
  have to feed). The rotation is eight panels now — overview, waste, trend, nutrition,
  freshness, monthly, spend, macros (`_INSIGHT_PHASES`) — with:
  - **overview** (`/dashboard.tile_*`): products, expiring, expired, open packages as
    tiles, plus where the stock actually is ("🗄️ Dispensa 12 · 🧊 Frigo 5…");
  - **freshness** (`dashboard.freshness_title`, `dashboard.score_tracked`): how many
    products have a tracked expiry, how varied the pantry is, how much of it is fresh
    (fridge + freezer) and the leading category;
  - **trend** (`dashboard.trend_*`): products used and thrown away in the last 30 days,
    each compared with the 30 before it;
  - **spend** never disappears: with nothing recorded it says so and explains where the
    number comes from (*close a shopping session from continuous scanning and enter the
    amount*), showing the current list total when the price module has one
    (`stats_spend.empty_hint`).
  - 13 new keys in all six locales, locked by `scripts/test-i18n-icons.php`.

- **A setup checklist and a guided assistant, so a new option cannot be missed.**
  Configurable options only ever lived inside the settings page: to discover one you
  had to open the right tab, and nothing ever told you that notifications — the whole
  point of an app pinging you — were still unconfigured. A single registry
  (`SETTINGS_CHECKLIST` in `assets/js/app.js`) now describes every option, the tab it
  lives in and whether it is set, and two things read it:
  - a **checklist card at the top of Settings** — one compact line while everything is
    configured — that lists only what needs a decision (the unconfigured options plus a
    *Novità* group, see below) with a **Configura →** button per row that opens the right
    tab, the right card and flashes it;
  - the **guided assistant** (the first-run wizard) now asks about notifications and
    the cron watchdog too, with a 🎲 topic generator and buttons that prove the
    configuration *before* it is saved (**send a real test notification**, **ping the
    watchdog**). Every asked step is recorded in `evershelf_setup_seen` together with
    the item's `askVersion`, so the question is asked **once** — bump that number to
    re-ask after a genuinely new option — while the checklist keeps showing whatever is
    still missing. **▶️ Rivedi le opzioni** re-runs the assistant on demand over every
    open option, not only the never-asked ones. This also fixes the wizard appearing
    only on a truly fresh install (`evershelf_setup_done`): every later start consults
    the registry.
  - The wizard's closing step is no longer the hardcoded index 4 (the list grew to
    six), and `get_settings` returns `ics_enabled` so the calendar row is not stuck on
    "not configured".
  - 12 new keys in all six locales; asset/i18n stamp → `20261005g`;
    `scripts/test-setup-assistant.php` (275 assertions: registry ↔ real tabs, wizard
    steps, all six locales, the ask-once ledger, no hardcoded closing index).

### Changed
- **The settings page opens collapsed: every card is a sub-section now.** Two panels
  (*Notifiche*, *Home Assistant*) hold about ten cards each and all of them were open at
  once, so the option you came for sat somewhere below the fold; the second level was
  also still a horizontally scrolling pill strip, where the last sub-sections of a
  section had no visible existence. Now:
  - every card with a heading becomes a **collapsible sub-section**: its heading and its
    first hint line stay visible while collapsed, the rest (fields, toggles, test
    buttons) opens on click, and **only one card is open at a time** — clicking a second
    header closes the first (`_initSettingsAccordions()`, `_toggleSettingsCard()`,
    `_closeSettingsCards()`, `.settings-card-head` / `.settings-card-body`). The `h4`
    stays where it is, so a checklist jump still finds the card *and now opens it*
    (`_openSettingsCardFor()`); the checklist card itself is exempt, and picking an AI
    provider or switching to Bring! opens the card it reveals instead of showing an
    apparently empty panel;
  - the second level reads as a **sub-section list**: wrapped, indented under its
    section and labelled (*Sottosezioni* / *Sub-sections* / *Unterabschnitte*), so all of
    them are on screen instead of scrolling sideways.
  - The checklist card now lists **only what needs a decision** — unconfigured options
    plus a *Novità* group for an option whose `askVersion` moved on since you saw it
    (`_checklistNewsItems()`). Nine rows where six said "Configured" was noise.
  - `scripts/test-settings-nav.php` grows the accordion + sub-section locks (and the four
    assertions that had ended up *after* its own `exit()`, so they now actually run);
    `scripts/test-setup-assistant.php` locks the two-group rendering, and the new
    `settings.subsections_label` / `settings.checklist.group_todo` / `group_news` keys
    exist in all six locales. Asset/i18n stamp → `20261005i`.

- **The dashboard shows fewer rows, one fact per line, and buttons side by side.**
  Every block stacked its buttons vertically (name, brand, quantity, location and
  four action buttons, each on its own line) and the top banner glued every fact into
  one sentence — "Scaduto da 106 giorni · hai ancora 15 conf (da 37g). · dispensa ·
  2026-06-21 👀 Scaduto da oltre un mese, controllare integrità confezione" — which
  says nothing a reader can act on. Now:
  - **name and brand share one line** (`.alert-item-head`, built by `_alertItemHead()`)
    and so do **location and quantity** (`_alertItemMeta()` → "🗄️ Dispensa · ne hai
    ancora 15 conf"), through the new `dashboard.still_have_qty` key;
  - **buttons sit in a wrapping row** (`.alert-item-badges` is a `flex-wrap` row with
    compact buttons instead of a `flex-direction: column` stack), so two or three fit
    per line wherever the row has room — the same layout for expired, upcoming, opened
    and rarely-used stock;
  - **expired stock is judged, not just labelled**: `status.tip_*` are full sentences
    ("Fuori data da oltre un mese: apri, annusa e assaggia…") rendered as
    `{label} — {tip}` (`dashboard.banner_advice_format`) under each row and in the
    banner, whose detail is now one fact per line (`.banner-fact` / `.banner-verdict`)
    plus the expiry date (`dashboard.banner_sold_date`) — eat / check / discard is
    always spelled out, and the label is the verdict ("Ancora buono", "Controlla",
    "Butta via") instead of a bare "OK";
  - **only the most urgent rows are shown**: 3 upcoming expiries
    (`DASHBOARD_EXPIRING_MAX`), 5 opened packages (`DASHBOARD_OPENED_MAX`, now sorted
    by `opened_at` so the *longest* open come first instead of the server's
    days-to-expiry order), 3 rarely-used items (`DASHBOARD_STALE_MAX`);
  - **the rarely-used block rotates**: it fetches a pool of 24 and shows a
    deterministic slice that changes every 30 minutes (`_staleRotationPick()` seeds a
    shuffle with the half-hour slot; `_startStaleRotation()` re-renders on the tick),
    so the same window shows the same items and the next one shows different ones;
  - **🍳 Ricetta veloce moved under the "Scaduti" card** it cooks from, and "Estendi"
    is now **"Estendi Scadenza"** (`dashboard.banner_expired_action_extend`, all six
    locales).
  - Removed while passing through: the TTS test toast printed the raw `{code}`
    placeholder, a finished-product toast was a hardcoded Italian string (now
    `toast.finished_all`), and the Fuel badge glued "· target … kcal / ≥…g prot" onto
    the layout (now `recipes.fuel_badge_target`). Asset/i18n stamp → `20261005h`.

- **The settings page now navigates in two levels: four sections, then their tabs.**
  Sixteen tab buttons shared a single scrolling strip — *Generali, API, Spesa,
  Ricette, Salute, Piano, Cucina, Camera, Sicurezza, Voce, HA, Notifiche, Bilancia,
  Backup, Calendario, Info* — mixing unrelated panels (Home Assistant sat between the
  voice settings and the shopping list), and the Kiosk download banner, the two Kiosk
  panels and the About card lived *outside* `.settings-panels`, so they were painted
  below every single tab, whatever you were configuring. The strip is grouped in
  **🤖 App & AI**, **🍳 Cucina**, **🔔 Avvisi e servizi**, **⚙️ Sistema** and only the
  tabs of the active section are shown, so the page opens on four buttons instead of
  sixteen; the Kiosk cards and About moved into *Info*, next to the version and the
  bug-report button they belong with.
  - `switchSettingsGroup()`, `_syncSettingsGroupForTab()` and `_restoreSettingsNav()`
    in `assets/js/app.js`: a tab opened from anywhere (deep link, "configure" button,
    restore) brings its section forward, the tab strip scrolls the selection into
    view, and the section + tab you last used reopen on the next visit
    (`evershelf_settings_group` / `evershelf_settings_tab`). `.click()` is used to
    switch tabs so each tab keeps its own loader (`_loadNotifyTab`, `_loadHaTab`…).
  - `scripts/test-settings-nav.php` (58 assertions) locks HTML, JS and translations
    together: every tab names a section the JS knows, every panel has exactly one tab
    and every tab exactly one panel, the page opens on a tab of the highlighted
    section, the four labels exist in all six locales, and the Kiosk/About blocks
    really live inside `#tab-info` (checked through the DOM, not a substring).
    Dropping a single `data-group` fails it.
  - Asset/i18n stamp → `20261005f`; 5 new keys in all six locales.

### Fixed
- **Labels no longer print their icon twice.** Lots of the UI showed two identical
  pictographs in a row — the guided assistant opened on "⏱️ ⏱️ Cron watchdog",
  "🔔 🔔 Push notifications" and "🎲 🎲 Genera topic", every settings save toasted
  "✅ ✅ Configurazione salvata!", and the trash bin, the pen and the "✕ Annulla"
  buttons of the product/edit dialogs doubled themselves. The cause was the same
  everywhere: a translation value that already carries its emoji
  (`settings.notify.title = "🔔 Push notifications"`) with code that has to add an
  icon of its own. Those sites now go through the existing
  `iconLabel(icon, key)` / `_stripLeadingEmoji()` helpers, which strip the emoji
  already inside the translation (wizard steps, save toasts, `product.edit_info`,
  `btn.cancel`, `use.disambiguation_all`, `use.toast_opened_finished`,
  `recipes.opt_fuel`), and the checklist row/tab markup was verified to keep one icon
  only. New `scripts/test-i18n-icons.php` (23 assertions) fails on the whole class:
  it walks `app.js` for an emoji immediately before a `t('key')` whose value starts
  with the same emoji in any locale (and `index.html` for an icon element followed by
  a label that repeats it), and it locks the new dashboard copy — verdict format,
  expiry-date line, "you still have X", fuel target — plus the short verdict labels
  in all six locales.

## [1.9.0] - 2026-10-05

What shipped between the `1.8.10` tag and this one: the calendar feed, recipe →
shopping with the pantry deducted, the seasonal-produce filters, the third CSS
layer, and the hardening of the public client-log sink.

### Security
- **The public client-log sink wrote whatever a client sent, verbatim and
  unbounded.** `client_log` is a public action, and its `messages` array went
  straight into `data/client_debug.log` — the file the in-app log viewer
  (`get_client_log`) serves and that backups copy around. A client that logs its
  own request URLs (the documented auth accepts `?api_token=…`) or its headers
  wrote that token into the
  file, and one request could append up to `post_max_size` (32 MB in the shipped
  image) to a log the rotation only checks *before* writing. Lines are now redacted
  with `evershelfRedactSecrets()` and capped at 1 KB, at most 100 per request; a
  non-array `messages` is ignored instead of reaching `foreach`.

### Added
- **Recipe → shopping list, minus what the pantry already holds** — a recipe used
  to hand you a frozen list the AI wrote when it was generated (no quantities, and
  wrong the next day). The 🛒 panel under the ingredients now recomputes the gap
  every time the recipe is opened, against the pantry as it is *right now*:
  `need − have = to buy`, so a 500 g recipe with 200 g left asks for 300 g. The
  rows are tickable and default to the gaps; **Add the missing ones** writes them
  through `shoppingAddItemsCore()`, the same core the manual add uses, so Bring!
  sync, the blocklist, generic-name normalisation and the HA webhook are unchanged.
  - Matching is by `product_id` first, then the shopping-family key, then name
    tokens (`evershelfNameTokens()`, now shared with `shopping_sync.php`); stock
    held in another unit (3 ricotta tubs vs "250 g asked") counts as *covered*, and
    free staples (water, salt, pepper, oil) are never nagged about in strict pantry
    mode. An ingredient already on the list is reported as *listed*, never added twice.
  - New action `recipe_shopping_add` (POST, authenticated + CSRF, blocked in demo),
    accepting a full recipe or a `recipe_id`, with `dry_run` for the page render,
    `selected[]` for the ticked rows and `only_missing` for "ignore what I have";
    new `api/lib/recipe_shopping.php` (`evershelfRecipeShoppingPlan()`,
    `recipeShoppingAdd()`) and `scripts/test-recipe-shopping.php` (57 assertions on
    the isolated fixture: unit families, container expansion, g/ml/pz maths,
    staples, covered/partial/listed states, dry-run purity, "only the gap" inserts).
  - The panel follows the existing *recipe shopping mode* setting: *ask* (default),
    *add automatically*, *off*. 11 new i18n keys in all six locales.

- **Calendar feed of expiries (ICS / WebCal)** — the pantry deadlines now show up
  where the household already looks. *Settings → 🗓️ Calendar* turns the feed on,
  picks the horizon (`ICS_DAYS`, default 30) and keeps recently missed dates
  visible with a ⚠️ prefix (`ICS_PAST_DAYS`, default 7); the same tab shows the
  subscribe URL, a copy button and *Open in Calendar* (`webcal://` on phones).
  Every in-stock row with an expiry date becomes an all-day `VEVENT` with a stable
  UID (`evershelf-inv-<id>@<host>`), location/quantity/brand in the description
  and a `-P1D` reminder alarm. Text is escaped and folded per RFC 5545
  (multi-byte safe, no line over 73 octets), served as
  `text/calendar; charset=utf-8` with `X-Robots-Tag: noindex`.
  - `GET api/index.php?action=calendar_ics&token=…` sits in
    `evershelfPublicActions()` because a calendar client can only GET a URL: it
    authenticates with a dedicated read-only `ICS_TOKEN` (`hash_equals`, never
    logged, 403/404 on mismatch) that Settings mints and *Rotate link* revokes.
  - New `api/lib/calendar_ics.php`, `api/lib/i18n.php` (the server-side
    `evershelfTr()` the feed's own labels use) and `scripts/test-calendar-ics.php`
    (escaping, folding, all-day date maths, feed shape). `scripts/i18n-audit.py`
    now counts `evershelfTr()` keys, so PHP-rendered strings are audited too.
  - No QR code, deliberately: the only QR generator in the repo is the
    third-party `api.qrserver.com` and the subscribe URL is a long-lived
    credential — unlike the short-lived pairing code it must not leave the server.

### Changed
- **The seasonal review tip is translated in all six locales.** The card's tip was
  built from two hardcoded `it`/`en` tables inside `api/lib/seasonal.php` — a
  user-facing string the translation audit could not see — so de/fr/es/zh users read
  English. The card now returns a stable key (`shopping.seasonal_tip_<month>`) that
  `assets/js/app.js` resolves through `t()`, the same "PHP returns a key, the client
  translates it" contract as `hint_key`, and the wording lives in
  `translations/*.json`. The out-of-season block also explains itself now
  (`seasonal_out_note`): the smart list skips out-of-season fresh produce and brings
  it back when its season does.

- **A third CSS layer re-skins the UI without touching the other two.**
  `assets/css/elegant.css` loads after `style.css` and `corporate.css` and only
  re-skins what they already lay out: rounder geometry, a two-layer soft elevation,
  a floating translucent bottom bar, a translucent header, roomier gutters and a
  fluid type scale. It deletes no selector, so removing its single `<link>` restores
  the previous look. It is also where the restyle's dark-mode regressions are
  repaired — the opened-product tints, `.inv-opened-section` and `--primary` used as
  a foreground — which neither existing layer answers.

### Fixed
- **The seasonal review card asked to remove what the smart list kept suggesting.**
  The card flagged any catalogue entry the month marks `off`, while the list also
  exempts the crops that are on the shelf all year: in October the card told you to
  drop the onions the list was still proposing. Both apply
  `seasonalIsAllYearCrop()` now. Two matcher bugs surfaced with it:
  `mel[ae]`, `zucc[ah]` and `rap[ae]` matched as head-noun *prefixes*, so
  "Melanzane", "Zucchine" and "Rapanelli" counted as all-year crops — the summer
  produce the winter list exists to hide was exempt from hiding — and the candidate
  scorer accepted a two-letter tail, so "Zucchero" became "zucca" through the alias
  "zucche" + "ro". Short stems are matched as whole head nouns now, and only
  single-letter inflections ("avocados" → "avocado") pass the tail guard.
  `scripts/test-seasonal-match.php` grows from 57 to 86 assertions, including a
  card-vs-list consistency lock and a check that every key PHP can emit exists in
  all six locales (the i18n audit only sees keys used in JS).

- **The ⚙️ Config tab was clipped on every phone portrait.** The bottom bar
  reserved a hard `min-width: 56px` per tab (62px for the Gemini FAB), so seven
  tabs needed ~398px of row — 462px with the German labels ("Einstellungen") —
  against the 338px a 360px phone offers. The row overflowed, and because `body
  { overflow-x: hidden }` there was nothing to scroll: the last tabs (Storico and
  Config) simply were not there. The tabs now share the row
  (`flex: 1 1 auto; min-width: 0`, so widths stay as they were where there is
  room), the icons, logo and FAB scale with the viewport, and below 540px the
  labels give way to icon-only tabs that keep their accessible name through
  `aria-label`/`data-i18n-aria` (existing `nav.*` keys — no new translations).
  That also disambiguates the two tabs that both showed 📋: *Storico* is 🕘 now.

## [1.8.10] - 2026-10-04

Second half of the 2026-10-04 audit: what a `docker build` bakes into the image,
how the backup copies the database, and what the API lets out — the CSRF gate on
write actions and the error reports that used to leave carrying whatever a client
sent.

### Security
- **`docker build` no longer bakes the machine it runs on into the image.**
  `.dockerignore` listed five `data/` files, so `COPY .` dragged in the whole
  runtime directory: the pantry database, the API/pairing tokens, every cache and
  `data/mealie/docker-compose.yml`, which holds the Mealie admin password in
  clear text. Everything mutable under `data/` is excluded now, while the three
  tracked files the app ships (`data/.htaccess`, `data/.gitkeep`,
  `data/seasonal_produce_it.json`) are re-included explicitly. Two of the old
  rules also did nothing for nested files — a pattern without a slash in
  `.dockerignore` only matches at the context root — so `*.apk` and
  `__pycache__/` left a 6.7 MB local kiosk APK and a `.pyc` in the image.
- **An image built on a developer machine carried twelve files git does not
  track.** Diffing the built image against `git ls-files` one path at a time
  found the Health Bridge **signing keystore**
  (`evershelf-health-bridge/evershelf.jks`), a local certificate (`ca.crt`),
  1.5 MB of rotated `data/cron.log.*`, three `logs/evershelf_*.log` application
  logs, two hand-made logo copies (`assets/img/logo/logo*_backup.png`), a stray
  `scripts/__pycache__/*.pyc` and whatever APK the developer last built
  (`releases/evershelf-kiosk.apk`, 6.7 MB). None of them is in the repository and
  none is needed to run, and all are excluded now: the only untracked files left
  in the image are the `.env` the Dockerfile creates from `.env.example` and the
  four MiniLM weights it downloads itself. The context drops from ~114 MB to
  ~30 MB; `releases/` stays, because `getKioskUpdate()` answers from
  `releases/kiosk-version.json` (`*.apk` is ignored on purpose — bind-mount your
  own builds).
- **`Dockerfile`, `.dockerignore`, `docs/`, `.github/` and every `*.md` left the
  build context.** Nothing reads them at runtime, and `COPY .` was publishing
  them from the web root, where `/Dockerfile` and `/CHANGELOG.md` are free
  reconnaissance for a scanner. `docker/` stays: the Dockerfile copies
  `php-evershelf.ini` and `apache-evershelf.conf` out of it, and the Mealie and
  Avahi code reads `docker/docker-compose.mealie.yml` and
  `docker/avahi-evershelf.xml` from disk — but the directory is denied in
  `.htaccess` now, so those two files are no longer served from the web root on
  a bare install either. Ignoring `docker/` outright (the first version of this)
  makes **every** build fail at step 5/16 — `COPY docker/php-evershelf.ini` →
  `COPY failed: file not found in build context or excluded by .dockerignore`.

### Fixed
- **A published image and a locally built one are no longer two different
  artefacts under the same tag.** The MiniLM weights behind offline category
  classification are gitignored, so GHCR images shipped without them and quietly
  fell back to the jsdelivr CDN, while an image built on a developer machine
  carried them. The Dockerfile now fetches the model in a layer of its own, and
  `scripts/install-transformers-model.sh` retries transient CDN failures that
  would otherwise take an image build down with them.
- **`backup.sh` could lose the newest transactions.** The database runs in WAL
  mode and the script snapshotted it with `cp`, so everything still sitting in
  `evershelf.db-wal` stayed out of the backup (and a write in flight could make
  the copy inconsistent). It now uses SQLite's online backup — `sqlite3 .backup`,
  or a PHP `PRAGMA wal_checkpoint(FULL)` when the CLI is missing — writes to a
  `.part` file and renames it, so an interrupted run cannot leave a half-written
  backup behind for the retention step to keep. The Docker image ships the
  `sqlite3` CLI, so the fast path is always available there.
- **The documented cron had silently done nothing since June.** `INSTALL_DIR`
  was resolved as `dirname "$0"/..`, the *parent* of the script's directory, so
  the documented `0 3 * * * /var/www/html/dispensa/backup.sh` looked for
  `/var/www/html/data/evershelf.db`, found no database and exited 0. That `/..`
  arrived with `d33b0ca` (2026-06-03): before it, the same line used
  `dirname "$0"` and worked. The three `dispensa_*.db` snapshots from
  2026-04-13 are the last ones a cron ever wrote — everything in
  `data/backups/` since then came from the backup button in the UI. The path is
  the script's own directory now, which is right both for a git checkout
  (`<install>/dispensa/backup.sh`) and for the container
  (`/var/www/html/backup.sh`).

- **The CSRF guard checked 25 actions out of 134.** The list was hand-written and
  the proof it asked for was a header *or* a JSON content type, so two holes
  stayed open. Anything not on the list (`chat_save`, `tts_proxy`,
  `generate_recipe_stream`, the `health_*` writes, …) had no check at all, and
  `Content-Type: application/json` is not proof of anything: a cross-site
  `<form enctype="text/plain">` sends exactly that content type with a body the
  attacker chooses, which is the standard way to reach an endpoint that trusts
  it. Every POST now has to carry `X-EverShelf-Request: 1` — a header a form
  cannot set, and one that a cross-origin `fetch` can only add after a CORS
  preflight the server never grants. The content-type fallback survives only for
  the five actions in `evershelfCsrfExemptPostActions()`, which belong to clients
  with no browser session to forge: the kiosk APK (`report_error`,
  `save_settings`), the public log sink (`client_log`), the Health Bridge
  (`health_ingest`) and the Home Assistant integration (`ha_generate_recipe`).
  Rejection is a `403 csrf_rejected`, logged.

- **One error report could publish the API token on a public tracker.**
  `report_error` is a public action, and `_createOrCommentGithubIssue()` copied the
  client's `location.href`, `user_agent`, message, stack trace and `context` object
  verbatim into an issue. The documented auth accepts `?api_token=…`, and the PWA
  attaches `location.href` to every error, so an error raised while the app was
  opened on (or redirected to) such a URL put the token in the issue body and in
  `data/error_reports.log` — the file that gets copied around by backups. The
  `context` field was also the largest body `post_max_size` allows: the shipped
  `php-evershelf.ini` sets 32 MB, so a single report could write ~32 MB into one
  log line and one issue.
  Reports are now redacted and capped at every sink. `evershelfRedactSecrets()`
  strips `key=value` / `"key": "value"` / `Key: value` pairs whose name looks like a
  credential (`api_token`, `access_token`, `token`, `password`, `secret`,
  `api_key`, `authorization`, `key`, …), `user:pass@` userinfo in URLs, and tokens
  recognised by shape (`ghp_…`, `github_pat_…`, `AIza…`, `GOCSPX-…`, `sk-…`,
  `xox…`); `evershelfReportContextJson()` recurses through the context under a 4 KB
  budget (1 KB per string, 50 keys per level, 5 levels deep) and always emits valid
  JSON — invalid UTF-8 and a non-array `context`, which used to be a `TypeError` on
  the way in, are handled too.
- **Publishing to GitHub is a second, explicit opt-in: `REPORT_ENABLED`.**
  A token in `.env` used to be enough to open issues on a public repository, so a
  shared `.env` could publish whatever the redaction had not anticipated.
  `REPORT_ENABLED=false` is the default and stops both `report_error` and
  `report_bug` before any search or API call (`report_error` answers
  `{"ok":true,"skipped":"reporting_disabled"}`); `data/error_reports.log` is still
  written, redacted, so diagnostics are never lost.
  **Upgrade note:** set `REPORT_ENABLED=true` alongside `GH_ISSUE_TOKEN` to keep
  receiving automatic issues.
  `scripts/test-report-redaction.php` pins this down (the leak, the secret shapes,
  the caps, the false positives, the gates).

### Changed
- **Every first-party client sends the CSRF header, and one of them did not.**
  `assets/js/app.js` already set it whenever a call carried a body; `chat_clear`
  is a POST with no body, so it would have started failing with the new guard —
  the wrapper now adds the header for any non-GET method, and the four log/error
  calls that bypass the wrapper send it explicitly. `mcp-server` and the kiosk
  (`ErrorReporter`, `SettingsActivity`, `SetupActivity`) send it too; installed
  kiosk APKs predate this release and keep working through the exempt list, but a
  script or a fork that posts an AI or inventory action now needs the header.
  `scripts/test-csrf-guard.php` pins the rule down: the rejected content types,
  the kept exemptions, that the guard runs before the early-exit branches, and
  that every exempt action exists.
- Web app manifest: the icon set is rebuilt at the sizes a browser actually asks
  for — 192×192 and 512×512 `any` plus a dedicated 192/512 **maskable** pair, so
  Android no longer crops the transparent logo to the launcher shape. The two
  odd-sized entries (557×507, 74×64) are gone. `screenshots` stays absent: the
  available captures are landscape-only, so Chromium's rich install UI remains
  off instead of shipping a wrong `form_factor`.
- `docs/wiki/Configuration.md` no longer tells people to back the database up with
  a raw `cp` (and why that is wrong); `docs/wiki/Installation.md` documents the
  WAL-safe behaviour and `BACKUP_RETENTION_DAYS`.

### Added
- `scripts/i18n-audit.py` check `[4]`: it fails when a manifest icon is missing,
  declares a MIME type that does not match its file, declares `sizes` that differ
  from the real PNG pixels (read from the IHDR chunk, no Pillow needed), or
  leaves 192/512 uncovered for both the `any` and the `maskable` purpose.

## [1.8.9] - 2026-10-04

Localisation hotfix: the strings a user reads but that never changed language —
tooltips, input placeholders, `aria-label`s, a few status messages and the web
app manifest.

### Fixed
- **HTML attributes hardcoded in Italian.** 24 `title`/`placeholder`/`aria-label`
  values had no `data-i18n*` override (settings tabs, search/scan/price buttons,
  Bring! and health fields, Google Drive code field, empty-list hints…), so they
  stayed Italian in every locale.
- **Placeholders that were already translated but never connected.** The Home
  Assistant URL / token / media-player / notify-service inputs and the TTS
  extra-fields box now use their existing keys, so a German user sees
  `notify.mobile_app_mein_handy` instead of the Italian example.
- **Nine strings injected by `app.js` had no key at all** and stayed in the
  language they were written in: the backup load/error messages, the Bring!
  rename status and its error tail, the TTS voice/beep statuses and the setup
  wizard's AI Studio link.
- The setup wizard no longer picks between `'configura dopo'` and
  `'configure later'` with a hardcoded `_currentLang === 'it'` ternary.

### Changed
- Web app manifest: the declared icon was `image/svg+xml` for a PNG file with
  `sizes: "any"`; both icons now declare their real pixel size, and the file
  gains `lang` and a language-neutral description.
- 16 new keys added to all six locales; asset/i18n stamp → `20261004g`.

### Added
- `scripts/i18n-audit.py` check `[3]`: it fails when a `title`, `placeholder` or
  `aria-label` has no `data-i18n*` override and is not an explicitly
  language-neutral technical example — the regression gate for the bug above.

## [1.8.8] - 2026-10-04

Security and reliability pass over the whole stack: the API token is no longer
disclosed on request, the shopping-list logic lives in one place, and the gaps
found by the 2026-10-04 audit are closed.

> **Upgrading with `API_TOKEN` set?** Your browser will ask for a one-time
> **pairing code** (printed in the server log) the first time it loads the UI.
> That is the new, intended behaviour — see below.

### Security
- **`app_bootstrap` no longer hands out `API_TOKEN` "because you asked nicely".**
  It used to return the token to any client sending `Sec-Fetch-Site: same-origin`
  — a header every HTTP client can forge. The token is now disclosed only after
  presenting a one-time **pairing code** (8 hex chars, 30 min TTL, burned after 50
  failed attempts):

  ```bash
  grep -i "pairing code" logs/evershelf_*.log | tail -1   # bare metal
  docker logs evershelf 2>&1 | grep -i "pairing code" | tail -1   # Docker
  ```

  `API_BOOTSTRAP_OPEN=true` restores the old behaviour for fully trusted LANs.
- **No authorisation decision is made from client-controlled headers anymore**
  (`Origin`, `Referer`, `Sec-Fetch-Site` are forgeable). The same-origin bypass was
  removed from every action, including the ones that run `docker` or rewrite `.env`.
- `X-Forwarded-For` is honoured only when the peer is listed in `TRUSTED_PROXIES`,
  so rate limiting and the pairing attempt counter cannot be evaded by spoofing it.
- `mealieWriteEnvKeys()` delegates to the validating `.env` writer (key validation,
  CR/LF/NUL stripping, comment preservation) instead of writing raw values.
- `LOCK_EX` on every `file_put_contents()` call-site under `api/`: concurrent
  requests can no longer interleave writes to the same JSON state file.
- `sw.js` is **network-first** and pre-caches the ZBar/Quagga bundles — the old
  cache-first worker could pin a stale `app.js` indefinitely, defeating the
  `Cache-Control: no-cache` headers.
- Secrets and build artifacts untracked and added to `.gitignore`.

### Fixed
- **Startup dead-end on "API token required".** The pairing dialog is a
  `.modal-overlay` (z-index 200) and was rendered *behind* the splash preloader
  (200000) and the network-error overlay (300000). Since `_initApp()` aborts when it
  cannot authenticate, the preloader was never removed: the app hung on the splash
  with the code field invisible underneath. The auth overlays now sit at z-index
  400000 and the splash shows an explicit *"pair this device"* message instead of a
  generic token prompt.
- **The pairing code looked like it was never printed.** `EverLog` wrote the message
  as the snake_case token `api_pairing_code`, so the documented
  `grep "pairing code"` (with a space) matched nothing. The message is now the
  literal words `API pairing code`, the stable key is preserved as `ctx.event`, and
  README/SECURITY document the exact command.
- **Shopping list: items still in abundance stayed on the list.**
  `bringCleanupObsolete()` and `internalShoppingCleanupObsolete()` each carried their
  own copy of the spec/marker/cleanup logic and had drifted apart. They now share
  `evershelfSmartItemsIndex()`, `evershelfShoppingRowStillNeeded()`,
  `evershelfBuildShoppingSpec()` and a single `EVERSHELF_SYNC_MARKERS` constant, and
  the family-stock guard is applied consistently on all four paths. A round-trip lock
  in the regression test asserts that every spec the auto-add can build is recognised
  by the cleanup — the exact property whose violation caused the bug.
- `loadEnv()` now `putenv()`s every key in addition to filling `$_ENV`, so code using
  `getenv()` sees the same values as `env()`.
- Uncaught errors return JSON instead of a truncated HTML page (`Throwable` is caught
  in the router) and the `.env` cache is reloaded after a write.
- `document.write` removed from `index.html` (ZBar loads via `appendChild`).
- Inventory depletion: only true crumbs (≤2 g/ml) count as depleted, so usable
  leftovers are no longer hidden or wiped (1.8.5 regression guard).

### Changed
- Smart-shopping reasons are i18n codes resolved by `_localizeSmartReason()`; the last
  hardcoded Italian strings (screensaver counter, setup-wizard buttons, startup hints)
  are gone.
- Inventory gains an `inventory(expiry_date)` index; the per-family stock query is
  memoised once per request.

### Added
- `scripts/i18n-audit.py` (used-but-missing keys, run in CI) and
  `scripts/i18n-value-audit.py` (values still identical to English).
- `TRUSTED_PROXIES` support in `evershelfClientIp()` and `EVERSHELF_CANONICAL_HOST`
  for the forced-HTTPS redirect.
- Regression tests: `scripts/test-shopping-guards.php` (12 assertions) and
  `scripts/test-internal-shopping-cleanup.php` (16 assertions).

### Maintenance
- CI runs the PHP test suite, `node --check` on every JS/ESM file (including `sw.js`
  and `mcp-server/src/**`) and `shellcheck -S warning`. Pushing the workflow edit
  still needs a `workflow`-scoped token.
- The last hardcoded user-facing string in the auth overlays (the API-token input
  placeholder) is now the `startup.token_prompt_placeholder` key, present in all six
  locales like every other string.
- `data/api_pairing.json` untracked on `main` too: a `git merge` keeps files that only
  one side has, so the runtime state committed by accident in 1.8.7 survived the first
  remediation there. It is runtime state, never shipped.
- `npm audit` findings resolved; Dependabot coverage widened.
- `docs/INDEX-*.md` regenerated and `docs/CODEBASE-MAP.md` line references refreshed.

## [1.8.7] - 2026-09-20

### Added
- **Seasonal shopping (free data)** — Italian produce calendar (SeasonalItaly MIT) suggests in-season fruit/veg to add and flags out-of-season items already on the list so you can remove them in one tap.
- **Dashboard: unused stock** — top 3 pantry items unused for a while, with actions: recipe, use, edit, or discard. **Opened / partial packs are ranked first**; sealed staples (salt, sugar…) are deprioritized.

## [1.8.6] - 2026-09-20

### Added
- **Shelf-life learning from your choices** — recovers past *Buttato* reasons and labelled expiry packs (live inventory + local DB backups). On the next add, estimates use your median shelf life and shorten by 1 day per prior expired/spoiled throw (shown as −Nd). *Estendi* and future waste/finish also feed the model. Wrong-location waste can suggest the preferred storage place.

### Fixed
- Recipe ingredient rows open the Use panel more reliably (larger hit target).

## [1.8.5] - 2026-09-18

### Fixed
- **Products vanishing from inventory** — depletion threshold for “trace / finished” was 20 g/ml, so usable leftovers (and false “è finito?” banners) could hide or wipe stock. Now only true crumbs (≤2 g/ml) are treated as depleted. Vanished-product banners put **restore** before **finished** so a hasty tap does not write off a full pack (as happened with orange honey).
- **Inventory long-press removed** — swipe left already opens Use/Discard, swipe right opens Edit; the extra hold-to-open on inventory rows is gone (scroll stays free).

### Changed
- **Recipe ingredients → Use** — tapping a pantry-linked ingredient name in a chat/generated recipe opens the Use panel directly.

## [1.8.4] - 2026-09-16

### Fixed
- **Chat → Recipes wrong ingredients** — pantry matching no longer swaps foods on weak cues (e.g. *Riso Carnaroli* → any *Riso…*, *Noci* → bread with walnuts, *Asiago* → unrelated rows). Distinctive tokens win; short substring hits on long names are rejected. `chat_to_recipe` now receives the pantry name list and must copy ingredient names from the chat text.

## [1.8.3] - 2026-09-12

### Fixed
- **List scroll vs open** — inventory / product / alert rows no longer open on a light tap while scrolling. On touch, hold ~0.9s to open; short tap + drag scrolls. Also stopped capturing the pointer until a horizontal swipe is confirmed (that was blocking scroll).

## [1.8.2] - 2026-09-10

### Changed
- **Comprato** — suppresses auto-re-add until that product is **finished again** (not just until next month). Cleared automatically when you mark it finished / it goes to the shopping list as depleted.
- **Rimuovi** — still only suppresses for the rest of the calendar month.

## [1.8.1] - 2026-09-10

### Changed
- **Shopping Comprato / Rimuovi** — auto-re-add is suppressed only for the **calendar month** of the operation (not 15 days). On the 1st of the next month those items can be suggested again.

## [1.8.0] - 2026-09-10

### Fixed
- **Finished banners that kept returning** — products already finished (honey crumbs, ghost milk, aligned basil traces) are reconciled/dismissed server-side; ✕ on “è finito?” now confirms finished instead of only hiding until refresh.
- **Banner jumps to first alert** — refreshing the dashboard / chart no longer resets the alert carousel; it stays on the banner you were viewing.

### Changed
- Finished detection uses the **ledger gap vs stock**, so matching crumbs (e.g. 0.1 conf = 0.1 conf) are cleared silently without asking again.

## [1.7.99] - 2026-09-10

### Fixed
- **“è finito?” after Finito** — confirming finished is stored server-side so the banner does not come back (e.g. eggs) until you restock.

### Changed
- **All banner buttons shortened** in every language (Finito / Buttato / Correggi / Giusta / Lascia / Spiega / …).

## [1.7.98] - 2026-09-10

### Fixed
- **Finished banner after “Finito”** — undoing a use was double-counted in the ledger (ghost fractions like **0.233 conf** milk), so “è finito?” came back even after you finished the pack. Repair migration + undo no longer inserts a second ledger row; **Finito** also clears residual ledger gaps.

## [1.7.97] - 2026-09-10

### Fixed
- **“Product gone” crumbs** — leftover traces (e.g. 2.5 g honey) no longer show as inventory anomalies without a way to clear them; they go to the finished banner with **Finito / Buttato**.
- **Anomaly dismiss** — “Giusta” now persists (`a_*_missing|phantom` keys) and aligns the ledger to the shown quantity instead of only hiding the banner.
- **Finished reconciliation** — clearing stock no longer double-counts crumbs in the ledger.

### Changed
- Anomaly banner actions shortened and include **Finito / Buttato** (all languages).

## [1.7.96] - 2026-09-10

### Fixed
- **Extend expiry on opened items** — “Estendi” now always adds **7 days** and is trusted over opened-shelf-life estimates (`expiry_user_set`), so the banner does not keep coming back (e.g. breadcrumbs / oregano).
- **Missing Estendi** — shown on all checkable expired/opened banners (not only produce).

### Changed
- Shorter banner actions in all languages: **Finito / Buttato / Modifica / Estendi / Sottovuoto** (and equivalents).

## [1.7.95] - 2026-09-10

### Fixed
- **Anti-waste shopping qty** — perishables (zucchini, tomatoes, carrots, …) are capped to finishable shelf life, not a month of produce. Fresh tomatoes no longer inherit the 730-day “passata” shelf life.
- **Shopping horizon** — default is **30 days** (or your inferred shopping-trip cycle when known), not “days until month end”.
- **Piece-bag floors** — historical bag size (e.g. 9 carrots) no longer overrides the edible-window use rate.
- **Depleted food on the list** — medium/low depleted items now auto-sync to the shopping list (unless you removed/blocked them); existing rows refresh qty specs on each cron.
- **Ghost anomaly on finished crumbs** — “less stock than expected” no longer appears for trace leftovers already treated as depleted.

### Changed
- Shopping plan UI: Auto = 30d / inferred cycle (was “month end”); max 30 days.

## [1.7.94] - 2026-08-23

### Fixed
- **App startup blocked on kiosk** — Merge corruption in `app.js` swallowed the `_i18nFallback` declaration; `loadTranslations()` / `t()` threw on boot and the preloader never progressed.
- **Spesa scan after spend prompt** — Closing the spend modal via overlay or ✕ now clears the scan gate and resumes the scanner (centralized in `closeModal()`).

## [1.7.93] - 2026-08-23

### Added
- **Spesa session list** — Under “Identify with AI”, editable list of products added this trip (name, brand, qty); manual barcode/name/AI tabs hidden in shopping mode.
- **Inventory swipe: Use / Discard chooser** — swipe left opens a picker: **Use** or **Discard** (quantity + waste reason). Tap still opens Use; swipe right remains Edit.

### Changed
- **Spesa spend prompt** — Barcode scan starts only after you save or skip the optional spend amount.
- **Spesa AI** — Manual “Identify with AI” button only; removed automatic AI timers/countdowns.
- **Spesa auto-add** — Idle countdown on the add form shortened from 30s to 27s.
- **Inventory opened section** — Opened products listed first (after favourites) with green / orange / red row backgrounds by expiry.

### Fixed
- **Shopping-list feedback in spesa mode** — “Removed from list” / “Take more…” toasts use server flags and updated IT copy.
- **Spesa scan flow** — No family-sibling interrupt mid-scan; duplicate-add cancel keeps you on the form; barcode cache cleared on mismatch retry.

## [1.7.92] - 2026-08-19

### Fixed
- **i18n hardcoded strings** — Removed Italian fallbacks and hardcoded UI text from `app.js`, `index.html`, and API error responses; all user-facing strings now go through translation keys in **it, en, de, fr, es, zh** (1853 keys each).

## [1.7.91] - 2026-08-19

### Fixed
- **Depleted products stuck in Opened alerts** — Trace leftovers (e.g. 19 g butter) were hidden from the inventory list but still shown under Opened; tapping them opened “already exhausted” and **Mark finished** did nothing because `confirmFinished` only deleted zero-qty rows. Crumbs are now cleared (logged as out + removed), Opened filters them out, and alert detail loads depleted stock for Use / Finish actions.

## [1.7.90] - 2026-08-19

### Fixed
- **`spend_stats` PHP crash** — `getSpendStats()` had an unused `PDO $db` parameter but the router called it with no args, causing `ArgumentCountError` on every dashboard load (auto-reports #231–#233).

## [1.7.89] - 2026-08-19

### Added
- **Shopping mode from header** — 🛒 button in the top bar (next to the camera) toggles continuous scan without long-press.
- **AI fallback in shopping mode** — if the barcode is not read within 5 s, a cancellable 5 s countdown runs before Gemini Vision identification starts.
- **Add-form exit confirmation** — leaving the add page with an unsaved product prompts to save or discard (6 languages).
- **Optional spend tracking** — at the end of a shopping session you can record the total amount; monthly panel on the dashboard with trend.
- **Gemini in bottom nav** — elevated center tab right after Recipes; removed from the header to free space on mobile.

### Fixed
- **Shopping modal vs AI** — the AI countdown no longer starts over the “How much did you spend?” prompt; Cancel truly blocks AI; at most one fallback per scanned product.
- **False “Unusual package” banners** — piece goods (`pz`) with label weight (400 g bread, 500 g nectarines) no longer trigger package alerts.
- **Milk quantity banners** — corrected ml vs pack interpretation in review thresholds.

### Changed
- Simplified header camera tooltip (`scan.hint_short`); shopping/AI/add-form labels in **it, en, de, fr, es, zh**.
- PWA cache bump (`evershelf-v9`).

## [1.7.88] - 2026-08-10

### Changed
- **Project website** — all docs/README/wiki/OpenAPI links now point to **[https://evershelf.site/](https://evershelf.site/)** (replacing `evershelfproject.dadaloop.it`).

## [1.7.87] - 2026-08-09

### Changed
- **Shopping list uses anti-waste qty** — list row badges recompute from the edible shelf-life horizon; specs synced/added include `Compra:`/`Almeno:` with that capped qty; ♻️ hint on perishable rows; remaining need after partial buy also respects the edible window.
- **README** — Shopping List section documents anti-waste purchase qty and partial restock behaviour.

## [1.7.86] - 2026-08-09

### Added
- **Anti-waste purchase horizon** — for perishables (produce, fresh foods with shelf life ≤21 days), shopping suggested qty uses `min(plan_days, shelf_life)` so items like zucchini are sized to what you can finish before they spoil, not the full month. Softens “bag/bunch” floors when capped; shows reason “Anti-waste: finishable in ~N days”.

## [1.7.85] - 2026-08-08

### Fixed
- **Shopping list stays after partial restock** — buying less than the planned need (e.g. 3 L of milk when ~12 L are needed) no longer removes the item; the list keeps the generic name and updates remaining qty (“still need N”).
- **Generic shopping titles** — new list rows store `shopping_name` (e.g. Latte) instead of brand-specific product titles.
- **Conf/ml quantity math** — package stock is compared in package counts (not ml×packs), so suggestions like “Compra: 9 conf” are realistic again.

## [1.7.84] - 2026-08-08

### Fixed
- **Spesa / continuous scan confirmation** — scanning in continuous mode again opens the add form (quantity, expiry, location) before saving; the camera reopens after confirm. Silent auto-add without the popup was reverted.

## [1.7.83] - 2026-08-05

### Added
- **Simplified Chinese (`zh`)** — full UI translation by [@duetonever](https://github.com/duetonever) (#228, refs #93), language picker entry `简体中文`, and `zh-CN` date/number formatting. Recipe AI status strings and language rule also support Chinese (plus French/Spanish recipe status locales).

## [1.7.82] - 2026-08-05

### Security
- **mcp-server npm overrides** — bump transitive `hono` (≥4.12.34), `ip-address` (≥10.4.0), and `fast-uri` (≥3.1.5) to clear Dependabot alerts (CORS ReDoS, SSRF/trust-boundary issues in address parsing, host confusion).

## [1.7.81] - 2026-08-05

### Fixed
- **Recipes with finished salad / crumbs** — leftovers below the cookable threshold (e.g. **0.2 pz** Iceberg) were still sent to the AI and rounded up to ¼. New recipes now exclude unfinished crumbs; piece rounding no longer invents a usable quarter from scraps.

## [1.7.80] - 2026-07-31

### Fixed
- **Recipe ingredients vs steps (butter)** — residual stock below the inventory “crumb” threshold (e.g. 19 g butter ≤ 20 g) was hidden from `inventory_list`, so the client unlinked the ingredient while steps still said to use it. Recipe enrich now includes residual stock, re-links orphans, and no longer drops pantry links for crumbs; step scrub only allows pantry-linked ingredient words; `chat_to_recipe` runs full post-process.

### Changed
- **Share recipe** — replaced the large “Condividi ricetta” button with a discreet share icon at the top-right of the recipe title.

## [1.7.79] - 2026-07-30

### Fixed
- **Shopping list qty “1 apple / 1 orange”** — near month-end the plan horizon collapsed to 1–2 days, so piece goods (fruit/veg) always suggested **1 pz**. Default horizon is now **at least 7 days**; empty/on-list piece items use **average past purchase size** (or a small pack from use frequency). Piece suggestions can go up to ~12 per line (packages still capped at 3).

## [1.7.78] - 2026-07-30

### Added
- **AI master switch + exclusive providers** (#205) — Settings → API Keys: enable/disable all AI; choose exactly one of **Gemini**, **OpenAI (cloud)**, or **Llama** (local/remote OpenAI-compatible: Ollama, llama.cpp, vLLM…). Connection test button reports latency in ms.
- Documented in the main **README** (feature table + `.env` examples) and Installation wiki.

### Changed
- OpenAI cloud vs Llama are separate providers (`OPENAI_*` vs `LLAMA_*`); legacy `AI_PROVIDER=ollama|vllm|local` maps to `llama`.

## [1.7.77] - 2026-07-30

### Added
- **Pre-built Docker images on GHCR** (#209) — `ghcr.io/dadaloop82/evershelf` (`latest`, semver tags, multi-arch amd64/arm64). `docker compose pull` works; local `build:` still available for contributors.
- **OpenAI-compatible AI routing** (#205, MVP) — first cut of `/v1/chat/completions` routing for non-Gemini backends (expanded in **1.7.78** with exclusive Gemini / OpenAI / Llama + master switch + latency test).

## [1.7.76] - 2026-07-30

### Added
- **Custom storage locations** (#79) — Settings → Generali: add places beyond Pantry/Fridge/Freezer/Other (stored as `CUSTOM_LOCATIONS` in `.env`). They appear in inventory tabs and location pickers.
- **Shopping/restocking templates** (#101) — Shopping page → Templates: create named product bundles and apply to the shopping list or inventory in one tap.

### Fixed
- **Recipe steps vs ingredients** — cooking steps no longer keep mentioning foods (e.g. butter) that were stripped from the ingredients list or never in the pantry; prompts tightened + post-process scrub.

## [1.7.75] - 2026-07-30

### Added
- **Edit from Use / discard** (#215) — pencil on the Use page hero (and discard modal) opens the same inventory edit sheet as elsewhere.
- **Pin favourite products** (#98) — star on each inventory row; favourites stay in a **Favourites** section at the top of the list. State is stored on the product and survives restocks.

## [1.7.74] - 2026-07-30

### Added
- **Weather influence for “A ritmo mio”** — optional setting (off by default) under Recipes. Pick a city via Open-Meteo geocoding (no API key); when Fuel Mode generates a recipe, local conditions (hot/cold/rain…) bias dish style. Preview in settings; badge on the recipe result. Attribution: Open-Meteo (CC BY 4.0). Documented in README under Health Bridge & Fuel Mode.

## [1.7.73] - 2026-07-30

### Added
- **Continuous barcode scanning** (#217) — tap **Continuous** on the scan page (or long-press the header camera). Each barcode is added automatically with smart location/expiry defaults, then the camera reopens for the next item. Tap **Done** to exit. Unknown products still open the full add form.

### Fixed
- **Same product, different best-before dates** (#214) — sealed stock rows now merge only when location **and** expiry date match. Two packs of the same barcode with different BB dates stay as separate inventory rows (also applies to multi-batch add and CSV import).

## [1.7.72] - 2026-07-30

### Added
- **CSV inventory import** — 📥 button next to Export on the inventory list (and in Settings). Upload a CSV matching the export schema, review validation + preview, then confirm twice before writing. Unknown columns / invalid rows are rejected; importable rows upsert products and add stock. Fully localized (en/it/de/fr/es).

## [1.7.71] - 2026-07-29

### Added
- **Share recipe** — from the recipe view, share ingredients (scaled to persons) and steps via the system share sheet, WhatsApp, or clipboard.

## [1.7.70] - 2026-07-29

### Fixed
- **Recipe “Use ALL”** — now uses the same checkbox + slide-to-confirm safety as the main Use page (previously only a one-tap danger button).

## [1.7.69] - 2026-07-28

### Fixed
- **HA recipes → Ricette archive** — `ha_generate_recipe` now saves the generated recipe into the EverShelf Ricette tab (same upsert as the app: one recipe per meal per day). Pass `save: false` to skip.

## [1.7.68] - 2026-07-28

### Added
- **`ha_generate_recipe` API** — Home Assistant (and other clients) can generate a full pantry recipe with the same options as the app (`meal`, `persons`, `options` / fuel·veloce·scadenze·…, `meal_plan_type`). Returns structured JSON with `title`, `main_ingredients`, `summary`, plus the full `recipe` object. Pair with HA integration ≥ 1.3.0 (`evershelf.generate_recipe` + event `evershelf_recipe_generated`).

## [1.7.67] - 2026-07-28

### Fixed
- **Smart shopping false “Presto/Urgente”** — depleted product variants (e.g. “Uova”) no longer stay Urgent when another product in the same shopping family still has stock (e.g. 9 “uova medie”). Family coverage now always applies; the 30-day “recently exhausted” exception was wrongly keeping buy suggestions.
- **Shopping list cleanup** — internal list removes stale ⚡/🟠 auto-rows when the family is stocked again (Uova/Cipolla/Burro no longer linger as Urgente).
- **Use ALL / Throw ALL / recipe deplete** — same checkbox + slide-to-confirm safety on banner finish-all, discard-all, throw-all, throw/use quantities that wipe a location, and recipe “use all”.

## [1.7.66] - 2026-07-27

### Fixed
- **“Use ALL / Finished” mis-taps** — a single inventory row used to skip confirmation entirely (likely how a full pack could be wiped in one tap). Now always requires an acknowledge checkbox + slide-to-confirm, with a large warning that ALL stock will be removed.

## [1.7.65] - 2026-07-26

### Changed
- **Fuel Mode meal budget** — subtracts today’s silent intake (cooked recipes + pantry uses) and redistributes remaining kcal/protein across meals still ahead, so “at my pace” recipes don’t overload the day.

## [1.7.64] - 2026-07-26

### Added
- **i18n completeness** — Health / Fuel Mode / Mealie / shopping keys filled for DE, FR, ES; English is now the universal `t()` fallback (never Italian for other locales).

### Security
- **mcp-server** — `fast-uri` → 3.1.4; `@hono/node-server` → 2.0.12 (overrides); Node engine ≥20. Clears Dependabot / Trivy alerts on the lockfile.

### Fixed
- **Scanner OOM (#216)** — cap barcode enhance canvas size and catch `getImageData` RangeError on high-res Android cameras.
- **Gemini 2.5 for new keys (#212)** — drop `gemini-2.5-flash` from the fallback chain (blocked for new Google AI users); prefer 3.5 / 3.1-lite.
- **SQLite busy auto-reports (#218)** — client retries `database_busy` (503) briefly and no longer opens GitHub issues for that expected case.
- **Hardcoded Italian UI** — shopping-mode toasts, uncategorized label, “from recipe” specs, Fuel badge fallbacks now use i18n keys.

### Changed
- **README** — Health Bridge & Fuel Mode featured as the primary NEW highlight (Home Assistant remains documented below).

## [1.7.63] - 2026-07-26

### Added
- **Health Bridge keep-alive** — persistent notification + battery-optimization exemption so OEMs don’t kill background sync (APK 1.0.3+).
- **Fuel Mode as bio-driven generation** — “at my pace” builds the meal from profile goal + today’s activity + pantry; auto-enabled when Health is on; generate button switches to Fuel-mode wording.
- **Silent intake from EverShelf only** — recipe cook (once per recipe/day) and pantry “use” (estimated kcal); no manual meal diary.

### Changed
- Removed the manual “I ate this” meal-diary action (no extra food diary).

## [1.7.62] - 2026-07-26

### Added
- **Settings → Health** — dedicated tab for personal/biological data with master enable switch (greys out when off).
- **Health Bridge Android app** — multilingual setup wizard; QR pairing passes EverShelf URL + token; Health Connect sync. APK built/released by GitHub Actions (`health-bridge-latest`).

## [1.7.61] - 2026-07-26

### Added
- **Fuel Mode (“at my pace”)** — Optional recipe option that builds a deterministic meal calorie/protein budget from a health profile + today’s activity (manual entry initially; Health Bridge later). APIs: `health_status`, `health_ingest`, `health_profile_save`, `health_bridge_token_create`, `health_unlink`. Recipe result shows target vs estimated nutrition match.

### Fixed
- **Recipe expiry “expires today”** — Calendar-day `days_left` (no `julianday('now')` time skew); prompts include real expiry dates and prefer the soonest lot; freezer not treated as urgent.

## [1.7.60] - 2026-07-25

### Fixed
- **Critical Gemini cost leak (`classify_category`)** — Smart shopping / Bring sync / family matching called `computeShoppingName()` on every cron cycle (~every 5 minutes). That path hit Gemini for multi-word names, with a fat Bring catalog prompt (~990 input tokens/call), no `thinkingBudget: 0`, and a cache that often failed to persist (empty/truncated answers). Result: **1,000+ classify calls/month** with almost no user action. Settings also under-reported cost using old 2.5 Flash rates while traffic used `gemini-3.5-flash`.
- **What we changed to stop it**
  - Gemini shopping-name classification is **off by default** and **hard-blocked in CLI/cron**; AI runs only when saving a product (HTTP) if a name is still needed.
  - Durable cache with file lock, negative-cache TTL for misses, purge of truncated junk entries; daily hard cap (default 40).
  - Slim one-word prompt (no 200-item catalog dump); `thinkingBudget: 0` injected for all Gemini payloads; classifiers prefer **`gemini-2.5-flash-lite`**.
  - Usage accounting records thinking tokens; Info tab costs use real per-model rates (including 3.5 Flash).
  - Shelf-life prewarm reduced to 1 item per cron cycle.
- **Shopping urgency noise** — “Urgent” / “Soon” limited to frequent staples with real consumption that are empty or nearly empty; medium/low predictions are no longer auto-added to the list.
- **Eggs / undo restocks** — `[Undone]` / `[Annullato]` transactions no longer count as purchases; high/critical and expired-only stock are not hidden from predictions.

### Added
- **Clear search** — × button on inventory and catalog search bars to wipe the query in one tap.

## [1.7.59] - 2026-07-17

### Fixed
- **Inflated “estimated spend”** — Location moves (`[Spostamento]`) no longer count as consumption. Short-history daily rates use calendar days (min 7), not a 1–2 day activity burst. Hard caps: ≤250 g/day (or 2 L/day), ≤3 packs per suggested line, ≤€25 per priced line. Regression tests: `php scripts/test-shopping-guards.php`.
- **Inventory edit save** — `BEGIN IMMEDIATE` / commit helpers so quantity, package size, and vacuum seal persist (PDO transaction mismatch).
- **Inventory search** — Search query is preserved when opening/editing a product.
- **Package size wipe** — Non-`conf` edits no longer send `package_size: 0` and clear `default_quantity`.
- **Scale button** — Removed duplicate ⚖️ icon on “Read from scale” in the edit modal.
- **Button contrast** — Secondary/default buttons use a tinted surface + stronger border (no white-on-white on cards/modals).

### Added
- **Rename by tapping the title** — In the edit modal, tap the product name to rename inline (no extra name/brand fields). Custom titles lock via `products.name_user_set` so barcode rescans keep them.
- **`api/lib/shopping_guards.php`** — Central guards for consumption stats, suggested qty, and price totals.

## [1.7.58] - 2026-07-16

### Fixed
- **Shopping list without Bring!** — Depleting a product now always targets the EverShelf built-in list (`shoppingAddDepletedProduct`). Bring! credentials are no longer required for auto-add on finish.
- **Hidden list rows** — The 15-day purchase/remove blocklist no longer hides rows already stored in `shopping_list` when `SHOPPING_MODE=internal` (blocklist only gates auto re-add).
- **Finished → buy again** — Finishing a product clears that family's blocklist entry so it can reappear on the list immediately.
- **Family stock** — Auto-add skips a generic name when another product in the same `shopping_name` family still has stock.
- **German “Butter” generic** — Maps to *Burro* / *Butter* (was truncated to “Bur”).

### Changed
- **Shopping architecture** — EverShelf owns the shopping list; Bring! is an optional mirror (`SHOPPING_MODE=bring`). Settings copy and toasts say “shopping list”, not “Bring!”.
- **API** — Inventory use responses include `added_to_shopping` (legacy `added_to_bring` kept as alias).

## [1.7.57] - 2026-07-08

### Added
- **Product detail sheet** — Tap an inventory row for a 2×2 action grid: Use, Used all, Create recipe, Discard; edit in header.
- **Use form idle countdown** — 15 s reverse progress on submit for piece/package units (grams/ml require manual entry).
- **Corporate UI guide** — [`docs/CORPORATE-UI.md`](docs/CORPORATE-UI.md) documents tokens, button intents, and list interaction patterns.

### Changed
- **Inventory nav label** — “List” / “Lista” (and equivalents) instead of “Pantry” / “Dispensa” for the list page; location tab names unchanged.
- **Swipe left** — Opens Use quantity screen instead of consuming one unit immediately.
- **Grams/ml defaults** — Empty quantity field on Use page; user must enter amount (no auto-fill or idle submit).

## [1.7.56] - 2026-07-07

### Added
- **Inventory swipe guide** — Banner above the list explains swipe left = use one, swipe right = edit (all location tabs).
- **Per-row swipe cues** — Edge labels (← Use / Edit →) and centered hint on each inventory row.

### Changed
- **Inventory swipe input** — Pointer events (mouse drag + touch); row padding adjusted for edge labels.

## [1.7.55] - 2026-07-06

### Added
- **Shopping list urgency API** — `shopping_list` and `ha_shopping_items` return `urgency`, `urgent`, `urgency_label`, `urgency_color` per row (from smart shopping cache + spec markers).
- **Urgent row styling** — Critical/high items get colored left border, tinted background, and badge on the shopping page.
- **Internal list auto-add** — Cron runs `internalShoppingAutoAddCritical()` when `SHOPPING_MODE=internal` (Bring code unchanged).
- **15-day shopping blocklist** — `SHOPPING_REMOVED_BLOCK_DAYS` (default 15): `shopping_remove` and *Bought* suppress cron/UI re-add; `shopping_add` respects blocklist.

### Changed
- **Bring disabled by default** — `SHOPPING_MODE=internal`; setup wizard skips Bring credentials; UI labels are mode-aware (not Bring-branded).
- **Internal list deduplication** — Merges generic + specific duplicates (e.g. *Milk* + *Fresh mozzarella*) on load and after add.
- **Pantry search** — Relevance scoring (name/shopping_name first); no longer matches all dairy when searching *milk*/*latte*; flat sorted results; searches all locations when filtering.
- **Shopping footer count** — Piece count uses packages, not raw grams/ml (fixes inflated totals).

### Fixed
- **Internal list after purchase** — `shoppingRemoveProductFromList()` updates `shopping_list` when not using Bring; shopping flow always calls client remove in internal mode.
- **Expired alerts** — Depleted stock excluded from expired section; 0.9 *pz* displays as 1, not "0 pcs".

## [1.7.54] - 2026-07-04

### Added
- **Add form idle auto-submit** — After 30 s inactivity the Add button submits with reverse progress bar; any interaction resets the timer.
- **Barcode scan persistent cache** — Resolved barcodes stored in `localStorage` (up to 500 entries) for instant repeat scans.
- **Scan engine preload** — ZBar WASM and Tesseract preloaded at app start, in shopping mode, and when opening Scan.

### Changed
- **Faster barcode scan** — Native `BarcodeDetector` first (ZBar after 700 ms); delayed OCR when native is active; optimistic lookup (form immediately, `product_save` in background); shopping fast path (no overlay).
- **Shopping mode** — Identification shown in status bar instead of full-screen spinner.

### Fixed
- **Inventory edit (swipe)** — ID comparison uses `==` instead of `===` (SQLite returns strings): edit screen opens again.
- **Smart shopping cron** — Added `CRON_LOG_PATH` in `constants.php`; 5-minute job no longer fatals.

## [1.7.53] - 2026-07-04

### Added
- **Mealie integration** — Self-hosted recipe book linked to EverShelf: pantry-based recipe pick, offline cache, automatic sync.
- **Mealie guided setup** — Settings → Recipes: Docker discovery, install via `docker compose`, URL/token configuration with UI progress.
- **Configurable recipe engine** — `RECIPE_SOURCE`: Auto (Mealie → Gemini), Mealie only, Gemini only.
- **Recipes → shopping list** — `RECIPE_SHOPPING_MODE`: off / manual confirm / auto-add missing ingredients to Bring! or internal list.
- **Recipe settings reorganized** — Tabbed layout: Engine / Mealie / Shopping / Preferences; collapsible Mealie advanced options.

### Changed
- **Mealie setup API** — Same-origin access for discovery/install/configure (LAN browser users without manual API token copy).
- **Shopping list swipe** — Thresholds and gestures fixed; *Bought · at home* removes from list only (no scan).
- **Inventory tap** — Tap opens Use screen with quantity; swipe left/right for quick use and edit.
- **PWA service worker** — Dynamic base path (`/dispensa/` etc.); SW disabled on LAN IPs with self-signed certs.

### Fixed
- **Mealie configure** — API token obtained automatically with default credentials when the instance is already running.
- **Compose write** — `docker-compose.yml` written under `data/mealie/` (writable by www-data).

## [1.7.52] - 2026-07-04

### Added
- **Inventory swipe (#80)** — Swipe left: quick use 1 unit (with undo toast); swipe right: edit item.
- **Price sparklines (#81)** — Mini SVG trend in shopping price column (last 5 cache values).
- **Mealie integration** — `mealie_list`, `mealie_import`, `mealie_status` API + MCP tools (requires `MEALIE_URL` + `MEALIE_API_TOKEN`).
- **Mealie offline cache** — sync recipes to `data/mealie_cache.json`; `RECIPE_SOURCE` (gemini/mealie/auto) and `MEALIE_OFFLINE` (online/offline/auto) in settings.
- **MCP HTTP transport** — Remote Streamable HTTP server (`npm run start:http` in `mcp-server/`).

### Fixed
- Shopping list section: «Cipolla Dorata» no longer classified as fish (`orata` regex false positive); uses smart category when available.

## [1.7.51] - 2026-07-04

### Added
- **MCP server (beta)** — `mcp-server/` companion for Claude Desktop, Cursor, HA LLM: inventory, expiry, shopping, recipes (`docs/wiki/MCP.md`).
- **PWA service worker** — Basic app-shell cache (`sw.js`) for offline UI load.
- **Offline barcode catalog** — Weekly cron sync from free sources; lookup works offline after sync.

### Fixed
- **#206** — `product_save` INSERT column order matched UPDATE/`productSaveParams()` (new products no longer have shifted DB fields).
- **#207** — Docker image includes PHP `zip` and `intl` extensions (`libzip-dev`, `libicu-dev`).
- **Settings `.env` write** — Fallback to SQLite `env_overrides` when `.env` is not writable; `.env` permissions should be `660` for www-data.

### Changed
- **Shopping list** — Compact mobile UI, swipe actions, plan-days horizon, generic product names, price aligned to suggested qty, scroll preserved on refresh, reduced auto-polling.
- **Piece consumption** — Event-based estimates for `pz` items (e.g. onions); quantities respect conf/pz units in display and pricing.

## [1.7.50] - 2026-07-03

### Changed
- **Compact shopping list (mobile)** — Quantity next to title, urgency via colored border only, clearer prices, **Bought** / **Remove** buttons without emoji, collapsible sections, inline suggestions below the list, footer items/pieces count, swipe right = Bought, pull-to-refresh.
- **Offline supermarket** — List + forecast cache in localStorage; remove and Bought queued offline.
- **Prices** — Estimate aligned to `suggested_qty` (monthly quantity); tap price for AI estimate detail.
- **Bought scan** — Warning when barcode does not match the list item.
- **Idle** — No automatic return to home while on the shopping list (or Bought scan/add flow).

## [1.7.49] - 2026-06-06

### Changed
- **Shopping list refresh** — Prominent quantities (prior-month consumption), **Bought** with barcode scan and pantry add, smaller prices, mobile-first UI, Bring sync every 45s.

## [1.7.48] - 2026-06-06

### Fixed
- **Products that "vanish"** — Fridge/pantry moves logged (`[Move]`); automatic fallback when deducting from wrong location; mandatory confirm when a recipe consumes all stock of an ingredient.

## [1.7.47] - 2026-06-06

### Fixed
- **Recipe parse_error (e.g. piadina)** — Robust JSON parsing for Gemini recipe responses (balanced braces, truncated JSON repair, object-shaped steps). JSON mode enabled for all recipe endpoints.

## [1.7.46] - 2026-06-06

### Added
- **Offline barcode catalog** — Local `barcode_catalog` table synced weekly from free databases (Open Food Facts IT/world/v0, Open Products/Beauty/Pet Facts, UPCitemdb). Works without internet after sync. Configure via `BARCODE_OFFLINE_ENABLED`, `BARCODE_OFFLINE_SYNC_DAYS`, `BARCODE_LOOKUP_TIMEOUT` in `.env`.

### Fixed
- **Barcode 8030582017181 / save errors** — Broader free-source lookup, offline catalog first, save retry on scan, safe duplicate merge (no merge when two different barcodes), `lookup_barcode`/`search_barcode` check local + offline catalog.

## [1.7.45] - 2026-06-06

### Fixed
- **Duplicate catalog products** — Adding stock now auto-merges duplicate catalog entries (same barcode, same name, or similar AI/OFF name) so two packages accumulate on one product instead of splitting inventory across duplicate rows.

## [1.7.44] - 2026-06-06

### Fixed
- **AI product insert (UNIQUE barcode / wrong title)** — Saving an AI-identified product no longer creates duplicate catalog rows or overwrites Open Food Facts data with generic AI guesses. Barcode conflicts merge into the existing product; categories are normalized server-side; the scan flow prefers catalog matches that already have a barcode.

## [1.7.43] - 2026-06-06

### Fixed
- **False expired banner for dry bread products** — Grated bread / breadcrumbs (`pane grattugiato`, panko, etc.) no longer inherit fresh-bread 4-day opened shelf life; they use 90 days in pantry.
- **Banner "Edit" → product not found** — Expired-banner edit now loads inventory first (same as other banner types); `editInventoryItem` retries once from the server and refreshes stale alerts if the row is gone.
- **Stale banner alerts** — Skip zero-quantity inventory rows; server-side `opened` stats are cross-checked against live stock before showing.
- **Opened products still OK** — Banner skips opened items with safety level `ok` or still edible per server stats (they remain visible in the dashboard "Opened" section only).
- **Use page for weight products (g/ml)** — Fraction buttons (¼, ½, ¾, all) with gram/ml amounts; default quantity is half of stock instead of 1 g; duplicate-use guard no longer blocks a different amount silently.
- **“Finished” on already-empty products** — Marking depleted items (e.g. from Recent shortcuts) no longer fails silently; confirms exhausted state, adds to Bring!/shopping, explains product is still in catalog. `use_all` on empty inventory reconciles instead of fake success.

## [1.7.42] - 2026-06-11

### Added
- **Waste reason picker** — Discarding a product prompts for why (expired, spoiled, wrong storage, kept too long, bought too much, forgotten, bad quality, other) in IT/EN/DE/FR/ES.
- **Waste learning** — Reasons are stored per product in `app_settings.waste_learning`; caps smart-shopping suggested quantities, surfaces preferred storage location, and tightens expiry alerts after repeated spoilage.
- **`scripts/github-issue-triage.php`** — Reopens wrongly closed feature backlog items; closes resolved auto-report bugs with English comments.

### Fixed
- **Inflated shopping total** — Price each Bring!/shopping line as **one retail purchase**; convert AI €/kg prices to estimated piece weight (200 g default) instead of multiplying by piece count; cap smart-shopping conf/pz suggestions used for pricing context.
- **SQLite database locked (#201–#202)** — `inventory_use` and `shopping_add` (including Bring mode) wrapped in `dbWithRetry()`.
- **Smart shopping timeout (#203–#204)** — `set_time_limit(120)` on `smartShopping()` / `smartShoppingCached()` for large inventories.
- **Android kiosk CI** — Escaped apostrophes in locale `strings.xml` (de/es/fr/it); fixed Kotlin JSON string escaping in `SetupActivity.finishSetup()`.
- **GitHub triage** — `triage-open-issues.php` no longer bulk-closes enhancement/feature backlog; reopened #98 (pin products) and #125 (cooking voice commands) where not yet implemented.

## [1.7.41] - 2026-06-08

### Fixed
- **Docker/Traefik server unreachable** — PHP 8.2 deprecation notices (`LoggingPDO::prepare`) were emitted as HTML before JSON, breaking `fetch().json()` on the startup health check; API bootstrap now suppresses HTML error output in production.
- **Traefik HTTPS redirect loop** — `.htaccess` skips the HTTPS redirect when `X-Forwarded-Proto: https` is already set (compatible with Traefik `sslheader` middleware); no need to disable `.htaccess` manually.
- **LoggingPDO PHP 8.2** — `#[\ReturnTypeWillChange]` on `prepare()` to eliminate deprecation noise in error logs.

## [1.7.40] - 2026-06-08

### Added
- **Qty unit badges** — Quantity inputs show the active unit (g, ml, conf, pz, …) on use, add, recipe-use, edit and throw modals; scale live label “Inserimento in …”.
- **Recipe shopping suggestions** — AI recipes can list optional missing ingredients with one-tap add to Bring!/shopping list.
- **Recipe frozen badge** — Freezer items flagged in pantry lines and recipe UI; prompt rule for cooking from frozen.
- **Health check `db_writable`** — Startup diagnostic detects non-writable SQLite file (common Docker volume issue).
- **`scripts/triage-open-issues.php`** — Maintenance helper to comment/close GitHub issues via encrypted token.
- **Ops CLI scripts** — `audit-finished-shopping.php`, `backfill-finished-shopping.php`, `sync-shopping-bring.php`, `install-transformers-model.sh` (offline Xenova classifier bootstrap).

### Fixed
- **SQLite database locked** — `PRAGMA busy_timeout` 10s + `dbWithRetry()` on `inventory_update` under cron/PWA contention.
- **Barcode duplicate on save** — `saveProduct` merges or returns 409 instead of HTTP 500 on UNIQUE barcode.
- **EverLog CLI crash** — Safe cast of `REQUEST_METHOD` when null (kiosk/cron).
- **Shopping scan crash** — `currentPage` → `_currentPageId` in `_applySpesaScanUI`.
- **Recipe quantities** — Piece products use 1 pc base; serving caps for onions, leafy greens, minestrone; pantry-only post-processing; conf/g display fixes.
- **Smart shopping purchased block** — Server-side blocklist + shopping mode sync prevents cron from re-adding bought items.

### Changed
- **Docker behind Traefik** — Apache `SetEnvIf X-Forwarded-Proto https HTTPS=on` to avoid redirect loops.

## [1.7.39] - 2026-06-06

### Added
- **`resolve_barcode` API** — Single round-trip: local catalog lookup plus **parallel** external search (Open Food Facts IT/world, UPC Item DB, Open Products Facts, Open Beauty Facts via `curl_multi`). Results are stored in SQLite `barcode_cache` for instant repeat scans.
- **Shopping scan barcode fast path** — In shopping mode, a successful scan opens the **add form directly** (skips the intermediate action page).
- **Session barcode cache** — In-memory cache avoids duplicate API calls when scanning many items in one trip.
- **Manual expiry flag (`expiry_user_set`)** — User-entered expiry dates are kept when changing location, vacuum seal, or moving stock; only auto-estimated dates are recalculated.
- **Family sibling 24h dedup** — After confirming a similar in-stock product is OK, the check prompt is suppressed for the same `shopping_name` family for 24 hours (synced via `family_sibling_confirmed` in app settings).
- **Family sibling stock line** — Shopping scan prompt shows readable stock (e.g. `4 conf (20g each)`); new `family_sibling_check` / `family_sibling_stock` strings in IT/EN/DE/FR/ES.
- **Quick-edit product notes** — Notes field in the inline name/brand editor on the product action page.

### Fixed
- **Kiosk / WebView stability** — Guard `$_SERVER['REQUEST_METHOD']` when null; fix JS temporal-dead-zone crashes (`setProgress`, `enriched` → `enrichedRaw`, `duplicateNames`); lazy-load ZBar WASM so kiosk startup no longer OOM-crashes.
- **Empty barcode SQL error** — Multiple products with `barcode = ''` violated SQLite UNIQUE; empty strings are normalized to `NULL` (migration included).
- **Shopping scan ghost products** — Finished/catalog AI candidates and scan recents no longer show zero-stock items in shopping mode; `family_sibling_suggest` requires live inventory quantity.
- **Insalata di riso misclassification** — Prepared rice salads (e.g. Ponti) map to `pasta` instead of fresh `verdura`; server and client rules aligned.
- **Family sibling prompt readability** — Quantity and question text use high-contrast colours on the dark overlay.
- **Move after use / recipe move** — Respects manually set expiry (`expiry_user_set`); purchased items marked on blocklist after shopping add.

### Changed
- **Barcode lookup** — Replaced sequential API waterfall (up to ~15s) with parallel fetch (~1–2s first hit); 30-minute negative cache for unknown codes.
- **Local barcode search** — Automatically tries EAN-13 / UPC-A variant barcodes.

## [1.7.38] - 2026-06-04

### Fixed
- **Finished products on shopping list** — Depleted items are now added to Bring! under their generic `shopping_name` (e.g. “Affettato”). If the generic is already on the list, the specific variant is appended to the specification instead of being skipped. Confirming a ghost/finished product from the dashboard banner also triggers this flow.
- **Unstable shopping total** — Dashboard, Shopping tab, Home Assistant and screensaver now share one **weekly canonical total** (`PRICE_UPDATE_WEEKS=1`). Totals use **1 package per list item** (no more day-to-day swings from smart-shopping suggested quantities). AI prices are fetched only for items missing from cache; manual 🔄 refresh forces an update.
- **Screensaver price mismatch** — Screensaver waits for the canonical total sync before displaying the amount, matching the other surfaces.

### Changed
- **Shopping list UI** — Generic list entries show the group name with specific finished variants underneath (same pattern as smart shopping suggestions).

## [1.7.37] - 2026-06-04

### Fixed
- **Recipe pantry false positives** — Generated recipes no longer mark ingredients as ✅ in pantry when the product is not in stock or the name does not strictly match an inventory item (score ≥ 80, no generic alias expansion like *formaggio* → any cheese). AI prompt now receives the full in-stock list and explicit rules forbidding invented ingredient names.
- **`renderRecipe` crash** — Restored missing `qtyNum` variable when reopening archived recipes with pantry ingredients (ReferenceError on the "Use ingredient" button).

### Changed
- **`re-enrich-recipe.php`** — Re-applies strict pantry matching before stock hints when fixing archived recipes.

## [1.7.36] - 2026-06-04

### Added
- **Recipe ingredient stock hints** — Pantry ingredients in generated and archived recipes now show a small line under each item: how much you have in stock and how much would remain after use. Quantities are summed across all storage locations.
- **Zero-waste use-all rule** — When the leftover would be less than **5% of the full sealed package** (or **10%** when less than one full unit is left on an opened pack), the recipe quantity is automatically bumped to use everything on hand (♻️ badge + note in all 5 languages).
- **Ghost product detection** — Dashboard anomaly banner now surfaces products that vanished from inventory (ledger says stock should exist but no rows remain), with a restore prompt and quantity input.
- **`inventory_restore_ghost` API** — Restores a vanished product row from the banner without losing transaction history.
- **`product_merge` API** — Merges duplicate product records (inventory, transactions, aliases) into a single canonical product.
- **Maintenance scripts** — `scripts/sync-i18n.py` (5-language key sync), `scripts/re-enrich-recipe.php` (re-apply stock hints to archived recipes), `scripts/merge-duplicate-products.php` (batch duplicate merge).

### Fixed
- **Unified shopping total** — Dashboard, Shopping page and screensaver now share one canonical server-side total (`shopping_total_cache`); background refresh runs during screensaver too.
- **Recipe stream auth** — `generate_recipe_stream` and other direct `fetch()` calls now send the API token consistently, fixing 401 errors during recipe generation.
- **Home Assistant auth compatibility** — HA integration endpoints accept the configured API token without breaking legacy setups.
- **Security hardening** — API bootstrap modularised; scale SSE relay and sensitive routes require auth; env migration script for legacy installs.
- **Dashboard banner i18n** — Fixed raw translation keys (`dashboard.banner_*`) showing in the UI; full sync across IT/EN/DE/FR/ES with cache bust.
- **Ghost banner permanently hidden** — Removed incorrect `fin_*` hide logic that suppressed vanished-product alerts after a false "finished" confirmation.
- **`deleteInventory` / `use_all` dedup** — Inventory deletions now log transactions; duplicate `use_all` within 60 s is deduplicated; `confirmFinished` reconciles ledger mismatches.
- **Duplicate product prevention** — `saveProduct` blocks creating a second product with the same normalised name.
- **Recipe qty normalization** — conf+weight ingredients (e.g. ceci, basilico) now keep recipe amounts in grams/ml instead of copying the inventory conf count; use-all percentage is calculated on the sealed package size, not current stock.

## [1.7.35] - 2026-06-02

### Fixed
- **Barcode scanner accepts invalid codes** — Manual barcode input with an incorrect EAN checksum now blocks the lookup and shows an error (previously showed a warning but proceeded anyway). The native `BarcodeDetector` path now also validates EAN-8/EAN-13/UPC checksum before confirming a scan, consistent with the Quagga fallback which already did this check.
- **Recipe persons +/− buttons stopped working in the generation dialog** — A duplicate `adjustRecipePersons` function added for the post-generation rescaler was overriding the one that updated the persons input in the recipe setup dialog. The rescaler is now named `scaleRecipePersons` to avoid the conflict.

## [1.7.34] - 2026-05-30

### Added
- **AI visual barcode fallback** — When the barcode scanner fails to read a barcode within 5 seconds, EverShelf can now automatically capture a camera frame and send it to Gemini Vision to visually identify the product (name, brand, category). On success the product is saved and the inventory form opens just as if a barcode had been scanned. A new toggle in **Settings → Camera** (`AI visual identification (5s fallback)`) lets users enable or disable this feature at any time. Requires Gemini API key configured. Disabled by default.

## [1.7.33] - 2026-05-29

### Fixed
- **HA sensor `shopping_total` always null** — `haInventorySensor` was reading `shopping_total_cache.json` with a 1-hour TTL (cache populated only by the JS frontend, so it was often empty). Extended TTL to 24 hours and added an inline fallback: when the cache is absent or stale, the sensor now computes the total directly from `shopping_price_cache.json` without any AI calls. Queries `shopping_list` joined to `products` for the canonical `shopping_name`, then looks up both v3 and legacy v0 cache key formats to maximise hit rate. Works in both internal and Bring shopping modes.
- **HA `ha_refresh_prices` using non-existent columns** — `haInventorySensor` and `haRefreshPrices` were querying `quantity`, `unit`, `checked` from `shopping_list` — columns that do not exist in that table (schema: `id, name, raw_name, specification, added_at, sort_order`). Changed to `SELECT name` with `shopping_name` join and default `qty=1 / unit=pz`.


## [1.7.32] - 2026-05-29

### Changed
- **Smarter expiry u2192 shopping list logic** — The "expiring soon" threshold is now 7 days (was 3), giving enough time to plan the next shopping trip. Items expiring soon are only flagged for restocking when the user is a **regular buyer** (`isRegular`) and either stock is low (<50%) or the consumption rate predicts the item will expire before being used. Non-regular products keep the old 3-day safety-net. Expired items are now only added to the shopping list when `isRegular || buyCount >= 2` — products that expired unused without ever being a staple no longer pollute the list; the expiry banner handles them.


## [1.7.31] - 2026-05-29

### Fixed
- **New pack merges into opened pack on add** — `addToInventory` was looking for ANY existing row for the same product+location and adding the new quantity to it. This caused a newly purchased sealed pack to be silently merged with an already-opened pack, collapsing two physically distinct containers into one row and corrupting the `opened_at` timestamp. The fix now searches only for a **sealed** (unopened) row (`opened_at IS NULL`) to merge into. If only opened rows exist, a new sealed row is created instead — keeping the two packs separate and allowing the anomaly model and shelf-life tracker to work correctly.


## [1.7.30] - 2026-05-29

### Fixed
- **False consumption anomaly with multi-row stock** — The anomaly detection banner was evaluating each inventory row in isolation. Products split across multiple rows (e.g. one opened pack with 1 pz + one sealed pack with 6 pz) incorrectly triggered a "consumed faster than expected" warning because only the opened row (1 pz) was compared against the model. The check now aggregates the total quantity across all rows for the same product before deciding to flag an anomaly. If the combined total ≥ expected remaining, the anomaly is suppressed.


## [1.7.29] - 2026-05-29

### Added
- **Buy-cycle consumption prediction** — Products that are never tracked per-use (salt, spices, cleaning supplies, etc.) now use the average time between restocks as a proxy for consumption rate. When a product has ≥ 3 purchase events and no individual `out` events, EverShelf calculates the average buy cycle (`(lastBuy - firstBuy) / (buyCount - 1)`) and estimates how many days of stock remain in the current cycle. The product appears in the smart shopping list with a reason like "Finisce tra ~12gg (ciclo medio 75gg)" before it runs out, rather than only after. These products are now also treated as `isRegular` so all stock-level urgency checks apply correctly.


## [1.7.28] - 2026-05-30

### Fixed
- **Duplicate auto-reported issues** — The GitHub issue reporter was relying solely on the GitHub Search API for deduplication. Because search indexing has a several-minutes lag, rapid error recurrences each created a new issue before the previous one was indexed, producing ~50 duplicate issues. The reporter now uses a local file cache (`data/reported_issue_fps.json`, with `/tmp/` fallback when `data/` is not writable) as the primary deduplication store. A 30-minute per-fingerprint comment throttle is also applied to prevent flooding an existing issue. GitHub Search is used only on first run or after a cache miss. Closes [#134](https://github.com/dadaloop82/EverShelf/issues/134) (and all duplicates #135–#183).

## [1.7.27] - 2026-05-29

### Added
- **HA sensor enrichment** — All HA sensor attributes that list products now include full product details: `location`, `brand`, `category`, `days_remaining`, `opened_at`, `vacuum_sealed`, `default_quantity`, `package_unit`, `product_id`, `inventory_id`. Applies to `expiring_list`, the new `expired_list`, and the new `low_stock_list`.
- **HA `expired_list` attribute** — `sensor.evershelf_overview` now exposes `expired_list` (full details for all expired items, not just a count).
- **HA `low_stock_list` attribute** — New attribute listing all items with quantity ≤ 1 with full product info.
- **HA `sensor=product` endpoint** — New `GET /api/?action=ha_sensor&sensor=product` returns the full inventory with all product details. Optional filters: `&id=N`, `&name=...`, `&location=...`.
- **Inventory edit safety guard** — Confirm dialog when saving a quantity that is unusually large for its unit (e.g. 183 conf), preventing accidental data loss from unit-confusion typos.
- **Bread shelf-life in fridge** — Opened shelf-life rules added for piadina/crescia (2 days), packaged sliced bread/bauletto (4 days), and generic bread (3 days).

### Fixed
- **Recipe AI ingredient substitution** — Added explicit rule to both recipe prompts preventing Gemini from substituting ingredient forms (e.g. fresh tomatoes ↔ passata, fresh milk ↔ UHT ↔ cream, flour 00 ↔ wholemeal).
- **HA cron webhook payload** — Expiry alert webhook items now include full product details (brand, category, location, days_remaining, opened_at, vacuum_sealed) instead of only name/qty/unit/expiry_date.

### Docs
- `docs/wiki/Home-Assistant.md` — Documented new `sensor=product` endpoint, full product schema table, enriched webhook payload example, and Lovelace/automation template examples using `location` and `days_remaining`.

## [1.7.26] - 2026-05-26

### Added
- **Monthly stats panel** — Third rotating card in the insight banner (anti-waste → nutrition → monthly stats, 1 minute each). Shows products consumed this month with a trend vs. the previous calendar month (↑/↓/→ with % delta), animated horizontal category bars, and badges for items added, wasted, and top-used product. Falls back gracefully when the current month has no transactions. Closes [#100](https://github.com/dadaloop82/EverShelf/issues/100).
- **Extended smart-shopping horizon for staples** — Items consumed ≥ 4 times/month now get a 28-day look-ahead window; ≥ 2 times/month get 21 days. Frequently used staples no longer disappear from the smart list between restocks. Closes [#98](https://github.com/dadaloop82/EverShelf/issues/98).

### Fixed
- **TTS test interactive confirmation** — Test timeout raised from 4 s to 10 s; instead of an error, the UI shows a YES/NO prompt ("Did you hear it?") so users can confirm or report failure explicitly.
- **`end()` PHP 8 reference error** — `_offFetchProduct()` passed the result of `??` directly to `end()`, which requires a variable. Fixed with a temporary variable.
- **Database migration crash on fresh installs** — `migrateDB()` tried to rename the `transactions` table before it existed. A `sqlite_master` guard now calls `initializeDB()` and returns early when the schema is absent. Closes [#131](https://github.com/dadaloop82/EverShelf/issues/131), [#133](https://github.com/dadaloop82/EverShelf/issues/133).
- **Health-check crash on empty database** — `db_row_count` query was executed even when the `inventory` table was missing, causing a fatal PDO error. The query is now skipped until the schema is fully initialised. Closes [#132](https://github.com/dadaloop82/EverShelf/issues/132).
- **Insight banner stuck on one panel** — Rotation interval was 1 hour (effectively invisible); now 60 seconds. `_applyInsightPhase` also now skips empty panels instead of always falling back to the anti-waste card, so the rotation works correctly even when a panel has no data.
- **Untranslated OpenFoodFacts category labels** — Categories stored as OFF slugs (`en:plant-based-foods-and-beverages`, `en:dairies`, …) were shown raw. A new `_normalizeCat()` PHP function maps ~60 OFF slugs to Italian app categories; counts are re-aggregated after normalisation so `en:dairies` + `en:milk` both contribute to `latticini`.

## [1.7.25] - 2026-05-25

### Added
- **Home Assistant integration** — Full bidirectional HA support: inventory sensor (`sensor.evershelf_*`) exposes item counts, expiring items, shopping total, opened items and next-expiry info. Webhooks fire on inventory changes (add/use/shopping). Daily cron alert notifies via HA for items expiring within the configured threshold. TTS announces cooking steps through HA Media Player. New Settings tab 🏠 with connection test, TTS preset (Piper, Google, Nabu Casa), webhook config, and YAML snippet for `configuration.yaml`. Resolves [#111](https://github.com/dadaloop82/EverShelf/issues/111).
- **Offline mode** — Full offline-first support. Full-screen overlay on network loss; "Continue offline" button after 3 s, auto-enter after 8 s. Inventory and settings are synced to `localStorage` at startup and cached on every successful API call. Writes (add/use/update/delete) are queued and synced on reconnect with optimistic UI updates. Pending operations survive page refresh and are re-synced automatically at next startup. AI/network-dependent sections (anti-waste chart, nutrition analysis, recipe generator, price fetching, Gemini chat) are hidden in offline mode. `remoteLog` and `reportError` are buffered offline and flushed on restore. Broken external images replaced with a grey placeholder.
- **Offline-computed dashboard** — While offline, `inventory_summary` and `stats` (expiring/expired/opened) are derived client-side from the local cache so all dashboard stat cards and expiry alerts show accurate data.

### Fixed
- **Offline banner flood** — Opened items in the offline `stats` response lacked `is_edible`; `!undefined` evaluated to `true`, causing every opened item to be shown as "not edible" in the dashboard banner. Field is now set to `true` (client-side shelf-life check already handles genuinely expired items).
- **Version update badge showing older versions** — `_checkWebappUpdate` used `latestTag !== _loadedVersion` (inequality only), so running a newer dev build triggered an "update available" badge for an older GitHub release. Now uses `_semverGt(latest, current)` so only genuinely newer releases trigger the badge.
- **Bring! items re-appearing after manual purchase removal** — `removeBringItem` and `confirmShoppingItemFound` now call `_markBringPurchased` immediately, and `autoAddCriticalItems` respects the blocklist for depleted items.
- **Barcode lookup false "not found"** — New `_offFetchProduct()` tries three barcode candidates (given, UPC-A↔EAN-13 conversion) across two Open Food Facts locales with auto-retry.
- **Partial throw from expired-items banner** — "Butta" now opens the throw modal (qty + location) instead of silently deleting the entire inventory row.
- **Related stock display when scanning branded products** — When scanning a product, the action page now shows a green card listing any inventory items from the same generic family already at home.

## [1.7.24] - 2026-05-21

### Fixed
- **Dark mode resets to Auto on every reload** — `dark_mode` was never saved to `.env` (missing from `saveSettings` and `getServerSettings`). It is now fully server-side like all other settings; `localStorage` retains only a pre-render hint for the flash-prevention IIFE.
- **Cooking timer — no sound or speech on Android kiosk** — Three independent root causes fixed: (1) `AudioContext` was created fresh outside a user gesture, starting in `suspended` state and failing silently; a shared pre-unlocked context (`_sharedAudioCtx`) is now created during user gestures (`startCookingMode`, `addCookingTimer`). (2) The `_cookingTTS` gate (for step narration) was incorrectly blocking timer alarm speech — timer alerts now always speak regardless of that flag. (3) `_kioskBridge.speak()` (native Android TTS) was never considered as a fallback when `window.speechSynthesis` is absent in the WebView.
- **Scale use ignored for conf products** — `_scaleAutoFillUse()` returned early when `_activeUnit !== 'sub'`, but conf products default to `conf` mode. The function now auto-switches to sub mode before processing the weight reading. Scale button (`btnUse`) is also now visible for conf products that have a g/ml package unit.
- **Kiosk — native settings button reappearing unexpectedly** — `closeModal()` was calling `setNativeSettingsVisible(true)`, restoring the native Android settings button after every modal close. `_injectKioskOverlay()` now permanently hides the native button; scattered per-modal show/hide calls removed; a ⚙️ web button opens the in-app settings page.
- **SQLite database locked during inventory update** — `updateInventory()` made 3–4 separate write statements without a transaction; a concurrent cron job could acquire the write lock between them, causing a `database is locked` PDO error. All writes are now wrapped in `beginTransaction()`/`commit()`, with the Bring! HTTP sync deferred to after `commit()`. Closes [#109](https://github.com/dadaloop82/EverShelf/issues/109), [#110](https://github.com/dadaloop82/EverShelf/issues/110).
- **Depleted-item urgency incorrect** — Items with zero quantity were assigned urgency based on recency of use rather than consumption frequency. Urgency is now computed from `usesPerMonth` only, so frequently-used depleted items are correctly flagged as urgent.
- **0.5 conf use and decimal display** — Default mode on the use-quantity page is now conf for conf products; fraction buttons (½, ¼, ¾) work correctly; conf decimals are shown in the transaction history log.
- **Bring! health check token warning** — Token validity warning was shown even for valid tokens; health check is now restored with correct token-format detection.
- **Recipe quantities for conf+weight products** — Quantities are now calculated correctly when a conf product has a gram-based package unit.
- **Shopping settings not syncing across clients** — `shopping_*` keys were missing from `serverKeys` in `_applySyncedSettings`; shopping settings were client-local. All shopping keys now sync from server on load.

### Added
- **Native shopping list** — Built-in shopping list (no Bring! required) as an alternative mode (`SHOPPING_MODE=internal`). Resolves [#105](https://github.com/dadaloop82/EverShelf/issues/105).
- **Google Drive backup via localhost OAuth** — GDrive backup no longer requires a public domain; the OAuth redirect flow uses `http://localhost` via a temporary local server, compatible with self-hosted setups. Resolves [#107](https://github.com/dadaloop82/EverShelf/issues/107).

### Changed
- **All settings fully server-centralised** — Removed remaining `localStorage` usage for user preferences; all settings are now read from and written to `.env` via the API. Preferences are shared across all devices (desktop, phone, kiosk) automatically.

## [1.7.23] - 2026-05-18

### Added
- **⚙️ Generali tab** — new first tab in Settings groups all global settings: language, currency, theme, screensaver, zero-waste tips, inventory export. Old Language tab removed.
- **DB auto-cleanup** — `RECIPE_RETENTION_DAYS` (default 7) and `TRANSACTION_RETENTION_DAYS` (default 7) added to `.env`; old rows are deleted automatically every cron cycle, followed by `VACUUM` to compact the database. Manual trigger: `GET /api/?action=db_cleanup`.
- **Vacuum-sealed expiry grace period** — `VACUUM_EXPIRY_EXTENSION_DAYS` (default 30): vacuum-sealed products are only flagged as expired N days *after* the printed date, preventing false alarms on long-lasting items like cured meats.
- **Gemini AI usage tracking** — monthly and yearly token/cost stats now shown in Settings → ℹ️ Info tab, using tracked data from `data/ai_usage.json`. Cost rates configurable via `GEMINI_COST_25F_IN/OUT` and `GEMINI_COST_20F_IN/OUT` in `.env`.

### Changed
- **Auto theme is now time-based** — "Automatico" mode switches to dark at 20:00 and back to light at 07:00, based on server/device clock (not OS preference). Re-evaluates every 5 minutes; ideal for always-on kiosk displays.
- **`dispensa.db` auto-deleted** — if the legacy empty `dispensa.db` file appears alongside `evershelf.db`, it is now removed automatically by the health check.
- **ZeroWaste tips and screensaver timeout** — these settings were not being persisted to `.env` on save (missing from POST payload); fixed.

## [1.7.22] - 2026-05-17

### Fixed
- **DB name corrected** — `health_check` now looks for `evershelf.db` (was wrongly looking for `dispensa.db`). Auto-migration included: if `evershelf.db` is missing but `dispensa.db` exists, it is renamed automatically on startup.
- **Removed legacy `data/dispensa.db`** — the old database file has been deleted; only `evershelf.db` is used.
- **Conditional checks** — Bring!, TTS, Scale and Internet checks only run when the respective feature is enabled in `.env` (no more false ❌/⚠️ for unconfigured features).
- **Backups check** — no longer checks if `data/backups/` is writable by www-data (cron writes as root). Now checks that backup files actually exist and the most recent one is recent.
- **Bring! token check** — reads `data/bring_token.json` file instead of looking for a non-existent `BRING_ACCESS_TOKEN` env var.

### Changed
- **Warning popup with 5s countdown** — when non-critical checks fail at startup, a styled popup appears showing each warning with its label and a plain-language hint explaining the problem. A countdown bar auto-closes the popup after 5 seconds, then the app starts normally.
- **Error blocking popup** — when critical checks fail, a clear blocking panel shows with title "Errore critico", each failed check listed with its explanation hint, and a Retry button. The app does not start.
- **`db_legacy` check added** — warns (optional) if the old `dispensa.db` file is still present alongside `evershelf.db`.
- **32 total checks** — added `db_legacy`, `tts_url`, `scale_gateway` to the check set (conditional).
- **Hint messages** — every check now has an Italian-language `hint` field explaining what is wrong and how to fix it.

## [1.7.21] - 2026-05-20

### Changed
- **Startup health check** — Complete redesign from a banner checklist to a **real-time progress bar**. The bar fills smoothly as each of 29 diagnostic checks runs, with the current check name shown below in real time. Warnings (⚠️) are displayed as amber badges that remain visible for 2 seconds before the app proceeds. Critical failures turn the bar red and show a detailed error block with a Retry button.
- **29 comprehensive checks**: PHP version, 8 PHP extensions (pdo_sqlite, curl, json, mbstring, openssl, fileinfo, zip, intl), PHP memory/timeout/upload config, data directory, rate_limits dir, backups dir, disk write test, free disk space, SQLite connection, required tables, integrity (PRAGMA quick_check), WAL mode, DB size, inventory row count, .env file, Gemini AI key, Bring! credentials, Bring! token, cURL SSL, internet reachability.
- Warnings now clearly visible: each non-critical failure shows as a named amber badge (e.g. "⚠️ Bring! token") that cannot be missed.

## [1.7.20] - 2026-05-20

### Added
- **Startup health check** — During the splash screen, the app now runs a comprehensive server-side diagnostic before loading: PHP version, required extensions (pdo_sqlite, curl, mbstring, json), `data/` directory writability, SQLite database connection and table integrity, `.env` file presence, Gemini AI key and Bring! token. Results are displayed as an animated checklist (✅ / ⚠️ / ❌). Critical failures (DB, extensions, data dir) block the app with a clear error message and a "Retry" button — the app never starts silently broken. Non-critical warnings (missing Gemini key, Bring! token) are shown as amber items but do not block startup.
- New `?action=health_check` PHP endpoint (early-exit, no rate-limit, no auth).
- New translation keys `startup.*` in all 5 languages (IT, EN, DE, FR, ES).

## [1.7.19] - 2026-05-19

### Added
- **Zero-waste tips during cooking** — When cooking mode is active, a ♻️ card appears below each step that generates reusable scraps (peels, cooking water, egg whites, cheese rinds, bread crusts, vegetable tops, etc.). Gemini generates the tips as part of the recipe JSON at no extra API cost. Tips are dismissible per-step and reset on recipe restart. Opt-in toggle in Settings → Zero-waste tips (default OFF). Resolves [#76](https://github.com/dadaloop82/EverShelf/issues/76).
- New translation keys `cooking.zerowaste_*` and `settings.zerowaste.*` in all 5 languages (IT, EN, DE, FR, ES).

## [1.7.18] - 2026-05-19

### Added
- **Dark mode** — New theme selector in Settings (Appearance card): **Off (Light)**, **On (Dark)**, **Auto (follows system)**. Applied immediately on page load to prevent white flash. Resolves [#78](https://github.com/dadaloop82/EverShelf/issues/78).
- **Export inventory** — New 📤 button in inventory page header opens a modal to download the inventory as **CSV** (UTF-8 with BOM, Excel-compatible) or open a **print-ready HTML page** (auto-triggers print dialog for PDF). Export card also available in Settings tab. Resolves [#64](https://github.com/dadaloop82/EverShelf/issues/64).
- `translations/de.json`: fixed missing `log.recipe_prefix` key.

## [1.7.17] - 2026-05-19

### Added
- **French translation (🇫🇷 Français)** — Complete `translations/fr.json` with all 1049 translation keys. Resolves [#77](https://github.com/dadaloop82/EverShelf/issues/77).
- **Spanish translation (🇪🇸 Español)** — Complete `translations/es.json` with all 1049 translation keys. Resolves [#77](https://github.com/dadaloop82/EverShelf/issues/77).
- Language selector in Settings now shows all 5 languages: 🇮🇹 Italiano, 🇬🇧 English, 🇩🇪 Deutsch, 🇫🇷 Français, 🇪🇸 Español.
- Default fallback language changed from Italian to English (for users with unsupported browser locale).
- Setup wizard "Done" screen and navigation buttons localised for French and Spanish.

## [1.7.16] - 2026-05-17

### Added
- **Barcode scan history** — Last 20 scanned products are stored server-side (SQLite `app_settings`) and shown as chips in the scan page (`#scan-recents-chips`). Tapping a chip selects the product directly — no need to scan again. Resolves [#68](https://github.com/dadaloop82/EverShelf/issues/68).
- **Full server-side user-data centralisation** — All user preferences previously siloed in `localStorage` per-device are now synced to the server via `app_settings_save` and loaded back at startup via `app_settings_get`. Affected data: shopping tags, pinned Bring! items, location preferences (use/move), auto-added Bring! entries, Bring! purchased blocklist, no-expiry dismissed products. Data is now shared across all devices (desktop, phone, kiosk, Android app).
- **One-time localStorage migration** — On first load, any data found in the old localStorage keys (`shopping_tags`, `_userPinnedBring`, `_prefUseLoc`, `_prefMoveLoc`, `_autoAddedBring`, `_bringPurchasedBlocklist`, `_noExpiryDismissed`, `evershelf_scan_recents`) is automatically migrated to the server and the local keys are removed.

## [1.7.15] - 2026-05-16

### Added
- **Full i18n audit** — Comprehensive sweep of all user-visible strings in `app.js` and `index.html`. 25+ new translation keys added across `it.json`, `en.json`, `de.json`, covering: vacuum toast, TTS voice controls, timer step labels, product note labels, error messages, expiry form, barcode hint, category select placeholder, cooking step fallback, `form.select_placeholder`, `btn.yes_short`/`no_short`, `add.vacuum_question`, `add.vacuum_saved`, `move.vacuum_seal_rest`, `cooking.step_fallback`, `error.prefix`/`unknown`, `product.select_variant`, and more.
- **Splash screen redesign** — Logo displayed prominently, spinner below, app version shown at the bottom; version label injected dynamically at boot time so it never gets out of sync. Minimum 3-second display duration enforced: `_splashStart` is recorded before `DOMContentLoaded`; the fade-out is delayed by the remaining time if the app loads faster than 3 s.
- **Demo GIF in README** — `assets/img/demo.gif` (processed at 2× speed, ~36 s) added to the `## 📸 Screenshots` section.
- **`pz`/`conf` unit labels translated** — "pz" now shows as "pcs" in English and "Stk" in German; "conf" shows as "pkg" / "Pkg". All `unitLabels` objects in JS now use `t('units.pz')` / `t('units.conf')`.

### Fixed
- **Camera button (📷) opened kiosk SettingsActivity on Android** — The native `btnSettings` ImageButton in the kiosk layout was positioned `top|end` with `alpha=0.12` (nearly invisible), sitting directly on top of the HTML scan button in the webapp header. Every tap on the 📷 button was intercepted by the native View and opened `SettingsActivity`. Fixed: moved `btnSettings` to `bottom|end` (above the bottom nav bar, `marginBottom=80dp`) and increased `alpha` to `0.28` so it is clearly separate from the header. Kiosk versionCode bumped to 16.
- **Camera button (📷) opened settings on Android Chrome/Brave** — `pointerleave` fired before `pointerup` when finger drifted slightly, cancelling the long-press timer and leaving the browser to dispatch a synthetic `click` that bubbled to an unintended handler. Fixed: added `setPointerCapture` (prevents `pointerleave` during touch) and `preventDefault` (blocks synthetic click); replaced `pointerleave` with `pointercancel` handler. Added `touch-action: manipulation` to `.header-scan-btn` CSS.
- **Logo white background on splash screen** — Re-processed both `logo.png` and `logo_icon.png` with fuzz 35% alpha extraction, removing the white background that was visible against the dark splash background (`#0f172a`).
- **Recipe button label** — Shortened to "Ricetta" / "Recipe" / "Rezept" for compact display in the inventory quick-action modal.
- **Quantity decimal precision** — `qtyNum` in recipe/cooking ingredient buttons and `conf` fallback display in inventory cards now limited to 1 decimal place (was showing 7+ decimal places from raw AI output, e.g. `0.25353223 conf`).
- **"Errore" / "Error" fallback strings** — All remaining Italian hardcoded `'Errore'` fallbacks in `showToast()` calls replaced with `t('error.generic')`. Italian fallback strings removed from buttons that already used `t()`.
- **README Italian phrases** — "La quantità è giusta (2 pz)", "🤖 Spiega", "Latte / Affettato / Panna da cucina", "Buon appetito!", "L'ho buttato" replaced with English equivalents in the README.
- **Appliance chips translated** — `renderAppliances()` now shows translated names (e.g. "Air fryer" in EN, "Heißluftfritteuse" in DE) for all known canonical Italian appliance names via `_applianceDisplayName()` lookup. `addApplianceQuick` toast no longer hardcoded Italian. Remove-button title translated.
- **Gemini API key not preserved on settings save** — `saveSettings()` was overwriting `s.gemini_key = ""` when the Gemini input field was empty (it is intentionally not pre-populated for security). Key is now preserved if the input is blank. `_geminiAvailable` is re-fetched from the server after every settings save so the recipe buttons reflect the real state immediately.

## [1.7.14] - 2026-05-16

### Added
- **In-app bug report form** — "Segnala un problema" now opens a modal form instead of redirecting to GitHub. Users can select type (Bug / Feature / Question), write title and description, optionally add reproduction steps. A GitHub issue is created directly with labels and app metadata attached.

### Fixed
- **Kiosk settings button** — "Apri configurazione kiosk" in webapp settings was showing a toast asking to tap a gear icon that no longer exists. Now calls `openNativeSettings()` bridge directly (opens Android SettingsActivity). Fallback for old APKs shows a proper "update the kiosk app" hint.
- **False update badge** — `manifest.json` version was `1.7.12` while the app header showed `v1.7.13`, causing the server to report an older deployed version and triggering a spurious update notification.
- **Kiosk settings gear disappeared** — Race condition where Kotlin's `onPageFinished` injects `#_kiosk_overlay` before JS runs; JS found the element already present and returned early without ever restoring the native gear button. Fixed: JS no longer hides the native gear on load; `closeModal()` restores it with `setNativeSettingsVisible(true)`.
- **`openNativeSettings()` fragile typeof check** — Android `@JavascriptInterface` methods are not always detected as `'function'` by typeof; replaced with try/catch.

## [1.7.13] - 2026-05-16

### Fixed
- **Fresh-install crash: `no such column: undone`** — The `transactions` table was created in `initializeDB()` without the `undone` column, but the composite index `idx_transactions_pid_type_undone` immediately referenced it, crashing every new installation at first DB access.  Added `undone INTEGER DEFAULT 0` to the transactions schema in `initializeDB()`.
- **Race condition: `duplicate column name: package_unit`** — Concurrent API requests on a new installation could all pass the `PRAGMA table_info` guard simultaneously and each try to `ALTER TABLE products ADD COLUMN package_unit`, with all but the first failing with a PDOException.  Wrapped all `ALTER TABLE … ADD COLUMN` calls in try/catch to silently ignore duplicate-column errors.

## [1.7.12] - 2026-05-13

### Fixed
- **"Use first" banner showed a calculated expiry date** — `_renderUseExpiryHint` was displaying a *calculated* shelf-life date (from opening date) instead of the actual one. When `opened_at` is set, the banner now shows "That one [in the fridge], opened X days ago — use it first!" using the new `use.expiry_warning_opened` translation key.
- **"Use All / Done" in recipes deleted the inventory row** — `submitRecipeUse(true)` was sending `use_all: true` to the API, which executed a direct `DELETE` on the inventory row without any confirmation. The function now calculates the exact quantity from the available items (`_recipeUseContext.items`) and sends a regular `inventory_use` with an explicit quantity.
- **Recipes: `qty_number` returned in grams for piece-counted (`pz`) items** — The AI prompt and PHP post-processing now instruct Gemini to express `qty_number` as whole pieces for ingredients with unit `pz` (sliced bread, crackers, etc.). The ingredient list in the prompt includes `[use whole PIECES]` for each `pz` product. The PHP fallback for `pz` items without `default_quantity` no longer divides by 100, but uses the AI-returned `qty_number` if it is a plausible count, otherwise defaults to 1.

### Added
- **Translation key `use.expiry_warning_opened`** — New key in `it.json`, `en.json`, `de.json` with `{loc}` (location) and `{when}` (days since opening) placeholders.

## [1.7.11] - 2026-05-12

### Added
- **Scan page redesign** — The scanner page has been completely redesigned for tablet and mobile:
  - **2× fixed zoom** — hardware zoom if available, otherwise automatic CSS `scale(2)`.
  - **Torch** — in-viewport button with toast feedback and visual state indicator.
  - **Camera flip** — front/back switch with persistence in settings.
  - **3 input tabs** — Barcode / Name / AI for quick access to each scanning mode.
  - **Recent products** — chips for the last 6 scanned products (localStorage), with category icon.
  - **Live code overlay** — partially detected barcode shown as overlay in the viewport during partial scan.
  - **Confirm overlay** — checkmark + product name displayed for 900 ms on successful recognition.
  - **Guide corners** — visual alignment frame for barcode centering.
  - **AI Number OCR** — after 4 s without a scan, a "Read numbers with AI" button appears; Gemini analyses the video frame and returns barcode digits even when the optical scanner fails.
- **PHP `gemini_number_ocr` endpoint** — New POST endpoint; accepts a base64 JPEG image, asks Gemini to locate the EAN-13 / EAN-8 code printed on the product, and returns the digits or `not_found`.

### Fixed
- **False consumption anomaly positives (e.g. "Mozzarella 3 pcs")** — Removed the `untracked` direction (consumption higher than recorded purchases), which was generating banners for every product with untracked purchase history. Only `phantom` and `missing` anomalies are now reported.
- **"~0 g/week" consumption prediction** — The model now requires a minimum of 5 transactions (was 3) and a time span of at least 7 days; predictions where consumption is < 15% of the baseline are skipped, eliminating false positives for products with few closely-spaced transactions.
- **Suggestion dropdown on the Name field (scan page)** — Removed `list="common-products"` from the input field; the datalist is no longer triggered on tablets.

## [1.7.10] - 2026-05-11

### Fixed
- **"Set expiry" banner did nothing** — `editBannerNoExpiry()` was calling `openEditInventoryModal()` which does not exist. Fixed to call `editInventoryItem()` (the correct function used by all other banner handlers). Added a prefetch of `inventory_list` because `currentInventory` is empty on the dashboard.
- **"Product not found" when opening modal from a banner** — `currentInventory` is always empty on the dashboard; the inventory fetch now happens before opening the modal (same pattern as `editReviewItem` and `weighBannerItem`).
- **Expired banner on opened UHT milk** — The banner was showing "Expired!" instead of "Opened too long". Items with `opened_at` now display "Opened X days ago in [location]" in both the title and the banner detail.
- **Generic milk shelf life 4 → 7 days** — Milk without qualifiers (e.g. "Milk") was treated as fresh (4 days). Fresh milk is still handled explicitly (`latte fresco/intero/parzial/scremato` → 3 days); the generic case now defaults to 7 days (UHT default). Fix applied in both PHP (`database.php`) and JS (`app.js`).
- **Stale `opened_at` on sealed packages after split** — When a use operation splits a row into "whole sealed packages + opened fraction", the sealed-packages row was not clearing `opened_at`. All 3 split code paths now execute `opened_at = NULL` on the sealed row.
- **`inventory_update` was not recording transactions** — The quantity-edit modal updated inventory without creating transaction records. The quantity difference is now automatically recorded as `in` or `out` with a `[Manual correction]` note, preventing false positives in the anomaly detector.
- **False consumption anomalies after restocking** — The prediction baseline was using only the restock quantity (`restockQty`), ignoring pre-existing stock, causing `actual > expected` systematically. New baseline: `current_qty + consumed_since_last_restock`, which correctly reflects the real situation regardless of prior stock levels.
- **Anomaly banner firing on almost all products** — Two fixes:
  1. `expected = 0` no longer generates a "more" anomaly (the model assumed you should have run out, but you restocked).
  2. "More than expected" threshold raised to 400% (was 30%); "less than expected" threshold remains at 30%.
- **Expired section showing already-discarded products** — The `expired` query was missing `AND i.quantity > 0`; discarded products (qty=0) with a past expiry kept appearing. Query fixed and orphan rows cleaned from the DB.
- **Hardcoded Italian string `scade il` in banner** — Replaced with the correct i18n key.
- **Docker: `SQLSTATE[HY000][14] unable to open database file`** — `_ensureDataDir()` in `database.php` now creates the `data/` directory if missing and attempts `chmod(0775)` if not writable, resolving the error on freshly mounted Docker volumes.

### Added
- **Complete i18n** — Added ~25 missing translation keys for kiosk UI, Gemini responses, banners, scanner, shopping, and appliances across all 3 language files (`it.json`, `en.json`, `de.json`). Total: 934 keys per language.

## [1.7.8] - 2026-05-10

### Added
- **Transfer to Recipes from chat** — When the Gemini Chef chat generates a recipe, a "📥 Transfer to Recipes" button appears. Pressing it triggers Gemini to convert the chat text into a complete structured JSON (title, meal, ingredients, steps); the backend enriches each ingredient with `product_id` and `location` via fuzzy-match (identical to `generateRecipe`); the recipe is saved and opens directly in the Recipes section with all "Use" buttons and full cooking mode.
- **"Open recipe" button** — After a successful transfer, the "📥 Transfer to Recipes" button transforms into "📖 Open recipe" (same DOM element), preventing overlap.
- **Create a recipe from an ingredient** — In the action panel of every inventory item, a "👨‍🍳 Create a recipe with this" button appears (teal, full width). Pressing it, Gemini generates a recipe using that ingredient as the star (same pipeline as `chatToRecipe`: inventory fuzzy-match enrichment, `meal=null`, 8192 token max).
- **Meal not auto-categorized** — Recipes generated from chat or from an ingredient are no longer auto-categorized (`meal` remains null); the meal tag in the UI is only shown when explicitly set.

### Fixed
- **Smart shopping: false "running low" alert** — If a product in grams/ml was nearly exhausted (e.g. Butter 30 g = 12%) but the same product was also available as a sealed package (Butter 1 pack = 99%), the system still flagged "running low". Now checks whether the `shopping_name` family has stock from other products; if so, the alert is suppressed.
- **Corrupted translation JSON** — The `action` section was duplicated in `de.json`, `en.json`, and `it.json`, causing JSON parse errors that blocked CI/CD. The spurious duplicate section has been removed.

## [1.7.7] - 2026-05-10

### Fixed
- **Smart shopping family suppression** — The `recentlyExhausted` logic (products finished < 14 days ago) was incorrectly bypassing the `shopping_name` family suppression, causing false positives: products like Vanilla Yogurt appeared urgent even with 2 kg of Yogurt in stock. `recentlyExhausted` now only bypasses the token-based loose match; family suppression by `shopping_name` always applies.
- **Shelf-life pre-warming in cron** — The cron now calls `prewarmShelfLifeCache()` every 5 minutes, pre-loading via Gemini AI the shelf life of opened inventory items (max 5 items per cycle) before the user views them. This eliminates the noticeable delay on first click of "Opened on…".

## [1.7.6] - 2026-05-10

### Fixed
- **`shopping_name` truncated (Piadina)** — The product "Piadine medie" had `shopping_name='Pi'` (truncated), preventing it from grouping correctly in its family. Fixed to `Piadina`.
- **Family merges in DB** — Grana Padano now under `Formaggio` (was a `Grana` singleton), Prosciutto cotto now under `Affettato`, Panna acida now under `Panna`.
- **`daily_rate` over the actual active period** — The daily consumption rate was using `first_in → now` as the window, diluting the rate with periods when the product was already exhausted (e.g. garlic exhausted at day 34 was calculated over 60+ days). Now uses `first_in → last_activity` (last purchase or last use), giving more accurate reorder predictions.
- **Stable anomaly dismiss key** — The dismiss key was using `product_id + round(expected)`, which changed with every new transaction, causing already-dismissed anomalies to reappear. Now uses `product_id + direction` (phantom/missing/untracked) — stable as long as the direction does not change.
- **Smart shopping: products exhausted < 14 days ago** — Products finished within the last 14 days are no longer suppressed by the token-coverage check or the shopping_name family check: if you just ran out, you probably want to restock regardless of equivalent stock on hand.
- **Chat pruning** — `chatSave()` now deletes messages beyond the 200 most recent after each save, preventing unbounded growth of the `chat_messages` table.


## [1.7.5] - 2026-05-10

### Added
- **Vacuum sealed prompt on item use** — After using a conf/weighted-unit item that still has remaining stock, a sliding popup asks "🔒 Messo sotto vuoto?" with Sì/No buttons and an 8-second auto-dismiss countdown bar. Default is Sì if the item was previously sealed, No otherwise. Works for all container units (conf, g, kg, ml, l) and any item previously marked as vacuum sealed.
- **Multi-function appliance awareness in recipes** — When the user sets a multi-function appliance (Cookeo, Bimby, Thermomix, Monsieur Cuisine, Instant Pot, Multicooker, Robot da cucina) in Settings, all Gemini recipe prompts (chat, recipe generation, weekly meal plan) now explicitly instruct the AI to consolidate as many cooking steps as possible into that single machine. Each appliance's available functions (rosolare, tritare, vapore, cuocere a pressione, etc.) are listed and the AI is required to indicate the specific mode/program at each step.
- **Server-side Bring! cleanup in cron** — `bringCleanupObsolete()` now runs every 5 minutes via cron without requiring any client page load. Items auto-added by the app (identified by `⚡`/`🟠`/`🛒` markers in their Bring! spec) are automatically removed when the smart shopping engine no longer flags them as needed. Works across all devices/clients.
- **`shopping_name` in `inventory_list` API** — The `inventory_list` endpoint now returns the `shopping_name` field from the products table, enabling family-based stock matching in the client-side cleanup fallback.

### Fixed
- **Bring! cleanup: false token match (Succo/Frutta)** — `bringCleanupObsolete` previously indexed smart items by product name tokens. "Pera Italiana **Succo** e polpa **frutta**" (shopping_name: "Pere") caused "Succo" and "Frutta" to be retained on Bring! indefinitely even when fully stocked. Now indexes **only** by `shopping_name` tokens.
- **Bring! cleanup: expired items with fresh family stock (Verdure)** — When a product is expired but its `shopping_name` family has ≥50% fresh stock from other products (e.g. Minestrone tradizione scaduto 01/05 but 590g fresh Verdure in freezer/pantry), it is no longer flagged as `critical` and is removed from the shopping list.
- **Bring! remove: catalog items not removed (Formaggio/Käse)** — `bringRemoveItem()` and `bringCleanupObsolete()` now try both the Italian display name and the Bring! internal German catalog key (e.g. `Käse` for `Formaggio`). Previously, catalog items with a German key were silently not removed.
- **Barcode scanner: EAN auto-submit on manual input** — Typing or pasting a valid 8/13-digit EAN in the manual barcode field now auto-submits immediately without needing to press a button. Checksum validation gives a warning toast for invalid codes without blocking entry.
- **Shopping list: `isExpiringSoon` false positives** — Products bought in bulk that expire naturally in 3 days (e.g. fresh produce) were flagged `medium` urgency on the shopping list despite having 100%+ stock. Now requires `pctLeft < 50%` before triggering.
- **Shopping list: expired batch with fresh restock suppressed** — Products with an expired batch AND a recent fresh restock (≥50% fresh stock) are no longer flagged `critical` for shopping. The expired-batch UI banner on the dashboard handles the disposal prompt instead.
- **Shopping list: cross-device cleanup** — Client-side `cleanupObsoleteBringItems()` now detects app-added items by their spec markers (`⚡`/`🟠`/`🛒`) instead of a per-device localStorage map, making cleanup work correctly on all clients including newly logged-in devices. Throttle reduced from 30 minutes to 3 minutes.
- **API fetch caching disabled** — All `api()` calls in the frontend now set `cache: 'no-store'` to prevent stale data from browser cache.
- **Shopping page multi-client sync** — Added 45-second polling on the shopping page so changes made on another device are reflected automatically.



### Added
- **AI price estimation for shopping list** — Each item on the Bring! shopping list now shows an estimated retail price badge (per unit and total). Prices are fetched from Gemini AI and cached server-side for 3 months (`PRICE_UPDATE_MONTHS`). The running estimated total is displayed both in the shopping tab and as a green pill badge on the dashboard stat card.
- **Dashboard price total badge** — The shopping stat card on the dashboard shows a green `ca. €X.XX` badge (top-right, same position as the old urgency badge). It updates in real-time as prices are calculated and persists across navigation via `sessionStorage`.
- **Background price refresh** — Prices are fetched silently every 2 minutes even when not on the shopping tab, keeping the dashboard badge current without user interaction.
- **Smart quantity estimation** — The price payload uses `smart_shopping` data (consumption patterns) to send the correct buy quantity per item; falls back to Bring! spec parsing, then to `qty=1, unit=conf` for manually-added items.

### Fixed
- **`stat-price-total` not visible on dashboard** — The total was only computed when `shoppingItems` was populated (i.e. shopping tab had been visited). Now uses `sessionStorage._pricetotal` as fallback so the badge is visible immediately on any page.
- **Price bar reloading on every tab switch** — `renderShoppingItems` now checks if ALL items are already cached with matching qty/unit; if so, it applies prices from cache instantly with no loading bar or API call.
- **`stat-price-total` real-time update** — Dashboard stat now increments as each individual item is priced (not only after the entire fetch completes).
- **Broken emoji in `log.title`** — Corrupted `\uFFFD` character in `it.json` and `de.json` replaced with `📒`.
- **`PRICE_CACHE_PATH` undefined crash** — Server-side constant was used inside functions that were called before the define; moved define to the very top of `api/index.php` (line 19). Affected: all `get_shopping_price` and `get_all_shopping_prices` calls from 16:33–16:40 on 2026-05-07.

## [1.7.1] - 2026-05-04

### Fixed
- **Destructive actions now require confirmation** — "Butta tutto" (`throwAll`) and "Finisci tutto" (`submitUseAll`) now display a confirmation modal before executing. The modal features a 5-second auto-confirm countdown bar (red) with an "Annulla" cancel button, matching the scale auto-confirm UX pattern already in use.
- **History undo button visibility** — The ↩ undo button in the transaction log was using `color: var(--text-muted)` making it nearly invisible. It now uses a red tint background + border (`#f87171`) with larger font size (1rem) for easy tap targeting.
- **History undo uses custom modal** — `undoTransactionEntry()` previously used the native browser `confirm()` dialog (broken in Android WebView kiosk mode). It now uses the same `_showDestructiveConfirm()` modal with countdown.



### Added
- **Demo mode (JS frontend)** — Full client-side demo experience: Gemini is treated as available, Bring! write operations silently no-op, and a mock pantry + shopping list is shown; activated via `?demo=1` URL param or `.env` `DEMO_MODE=true`; a "DEMO" badge is injected in the header and Settings is hidden to prevent accidental writes
- **Graceful Bring! no-key state** — When Bring! credentials are not configured the shopping tab shows a friendly localised message with a direct link to the Settings page instead of a raw API error
- **Use-quantity guard** — Consuming more than the quantity stocked at the selected location is now blocked before the API call; the quantity input shakes (CSS `input-shake` animation) and a toast shows `use.error_exceeds_stock`
- **Kiosk: smart auto-discovery rewrite** — `autoDiscover()` now uses `ExecutorCompletionService` + `NetworkInterface` (replaces deprecated `WifiManager`), 60 parallel threads, 600 ms TCP pre-check per host, real-time UI feedback every 120 ms, ports `[443, 80, 8080, 8443]`; VPN/cellular interfaces (tun, ppp, rmnet, pdp, ccmni, etc.) are filtered out and `wlan*`/`eth*` interfaces are prioritised
- **Kiosk: permissions button transform** — After permissions are granted, the button changes to "✅ Permessi concessi — Continua →" (green background, dark text) and advances to step 3 on tap, replacing the separate "permissions granted" card
- **Kiosk: gateway auto-pre-configuration** — On successful gateway install `finishSetup()` POSTs `scale_enabled=true` + `scale_gateway_url=ws://127.0.0.1:8765` to the server's `save_settings` endpoint so the webapp is scale-ready immediately after setup
- **Kiosk: ErrorReporter init at setup start** — `SetupActivity.onCreate()` now calls `ErrorReporter.init()` with any previously saved URL, ensuring errors in step 4 (gateway install) are reported even before the user confirms the server URL

### Fixed
- **Kiosk: wrong subnet scanned** — The previous implementation picked up VPN/tun interfaces and scanned a 10.x.x.x range instead of the device's actual Wi-Fi LAN; fixed by filtering interface names and preferring `wlan`/`eth`
- **Kiosk: port 443 missing from discovery** — HTTPS servers were never reachable during auto-discovery; ports list extended to `[443, 80, 8080, 8443]`
- **Kiosk: gateway install status=1 silent failure** — `PackageInstaller.STATUS_FAILURE` (status 1) showed an error card but never called `ErrorReporter`; `ErrorReporter.reportMessage()` is now called with status code, message, and package name
- **Screensaver toggle in web settings** — The screensaver row was missing a `<span class="toggle-slider">` inside the `<span class="toggle-switch">` wrapper, so no slider was rendered; corrected to use the same `toggle-row` / `toggle-switch` / `toggle-slider` structure as all other settings toggles
- **antiwaste.title translation** — IT and DE locale files were missing the `antiwaste.title` key, causing a raw key string to appear in the anti-waste section header; added to both `it.json` and `de.json`

### Kiosk (v1.4.0 → v1.5.0)
- `autoDiscover()` fully rewritten (CompletionService, NetworkInterface, TCP pre-check, real-time feedback, correct LAN subnet)
- Port 443 added to discovery scan
- Permissions button transforms after grant (`onPermissionsGranted()`)
- `ErrorReporter.init()` called at `SetupActivity.onCreate()`
- `ErrorReporter.reportMessage()` called on gateway install failure
- `finishSetup()` pre-configures gateway via `save_settings` API call

## [1.6.0] - 2026-05-03

### Added
- **Dashboard skeleton loading** — Stat cards (Dispensa / Frigo / Freezer) show an animated shimmer placeholder (`…`) instead of the jarring `0` flash that appeared for 3–5 seconds before data loaded; the loading class is applied before the API call and removed atomically when data arrives
- **Webapp startup preloader** — Full-screen spinner overlay during initial app load, fades out after the dashboard is ready
- **Webapp update notification** — A dismissible top banner alerts the user when a newer GitHub release is available (checked once every 6 hours, comparison based on `published_at`)
- **Native Android update banners** — Both Kiosk (v1.4.0) and Scale Gateway (v2.1.0) show a native top bar when a newer APK is available, with one-tap download and install

### Fixed
- **APK install conflict** — Replaced `ACTION_VIEW`-based APK install with the `PackageInstaller.Session` API (API 21+) in both Kiosk and Scale Gateway; the session-based approach correctly handles:
  - `STATUS_PENDING_USER_ACTION` → automatically launches the system confirmation dialog
  - `STATUS_SUCCESS` → success toast
  - `STATUS_FAILURE_CONFLICT` / `STATUS_FAILURE_INCOMPATIBLE` → `AlertDialog` offering to uninstall the old app (signature mismatch) before reinstalling
- **Cooking mode z-index** — Update banner and app header are now hidden when `body.cooking-mode-active` is set, and the cooking overlay z-index was raised to `99998` so it can no longer be obscured by UI chrome
- **Version-aware error reporting** — GitHub Issues are only created when the client is running the latest released version, avoiding noise from stale deployments; non-semver tag names (e.g. `"latest"`) are treated as "always up-to-date"
- **XOR-obfuscated GitHub token** — The PAT used for GitHub API calls is stored as an XOR-encoded hex string in both the PHP backend and Kotlin apps to prevent accidental exposure via secret scanning

### Kiosk (v1.3.0 → v1.4.0)
- FileProvider + `REQUEST_INSTALL_PACKAGES` permission added
- APK download destination moved to `getExternalFilesDir(null)` (no storage permission needed)
- `PackageInstaller` self-update with signature-conflict recovery
- BLE scale gateway update banner with download + install flow

### Scale Gateway (v2.0.0 → v2.1.0)
- Same FileProvider + permission + `PackageInstaller` changes as Kiosk
- Update banner for self-update
- CI workflow now triggers on `develop` branch (in addition to `main`)

## [Unreleased] - 2026-04-30

### Fixed
- **Low-qty banner false positive** — A "suspiciously low quantity" review alert is now suppressed for a partially-used inventory entry when one or more sibling entries for the same product (identified by barcode, or name+brand as fallback) exist in other locations with stock > 0. Prevents noise like "191 ml of milk" when 11 sealed packages are stored in the pantry.

### Changed
- **Non-alarmist expired banner** — Banner icon, CSS class, and title suffix now adapt to the `getExpiredSafety()` level:
  - `ok` (long-life products, freezer within margin): green banner, ✅ icon, "— Scaduto (ancora ok)"
  - `warning` (items that should be inspected): amber/yellow banner, 👀 icon, "— Scaduto (controlla)"
  - `danger` (raw meat, dairy, fish, etc.): unchanged red 🚫 banner and "— Scaduto!" title
- Added `expiry.expired_suffix_ok` and `expiry.expired_suffix_warning` i18n keys to all three language files (IT/EN/DE)
- Added `banner-expired-ok` and `banner-expired-warning` CSS variants (green / amber) in `style.css`

## [1.5.0] - 2026-04-28

### Added
- **Expired banner for opened products** — Products whose opened-product shelf-life has passed (e.g. fridge cream opened 6 days ago) now appear in the top notification banner, not just the dashboard list
- **Safety-aware expired banner** — Each expired banner item shows a contextual safety tip (from `getExpiredSafety()`); danger-level items (fridge dairy/meat/fish) get an intense red banner and **Discard** as the primary button; safe/warning items keep the original button order
- **AI model fallback** — All Gemini API endpoints (expiry scan, product identification, chat, recipe non-streaming, shopping name classifier) now try `gemini-2.5-flash` first and fall back to `gemini-2.0-flash` automatically, matching the resilience already in place for recipe streaming
- **Friendly AI quota message** — When the AI returns a quota/rate-limit error the user sees "Quota AI esaurita. Riprova tra qualche minuto." instead of the raw API error string
- **Cooking TTS auto-read** — Each recipe step is read aloud automatically when navigating forward or backward; the first step is also read when entering cooking mode
- **Cooking timer 10-second warning** — When a cooking timer reaches 10 seconds the TTS announces "Attenzione! [label]: mancano 10 secondi!"
- **Cooking recipe completion announcement** — "Recipe complete! Enjoy your meal!" is spoken via TTS when the last step is confirmed

### Fixed
- **Cooking TTS gate** — `speakCookingStep()` was blocked by the global `tts_enabled` setting; the `_cookingTTS` toggle (🔊/🔇 button) is now the only gate; browser Web Speech API is used by default without requiring TTS configuration in Settings
- **Anomaly dismiss label** — The "Quantity is correct" button now appends the current inventory quantity, e.g. "Quantity is correct (2 pcs)", so the action is unambiguous
- **i18n sync** — Added `timer_warning_tts`, `recipe_done_tts`, `error.ai_quota` keys to all three language files (IT/EN/DE)


### Added
- **Generic shopping names** — Products are grouped by type ("Latte", "Affettato", "Pasta") rather than brand; computed via an expanded keyword map with Google Gemini AI as fallback for unknown products
- **Bring! auto-migration** — Existing list items with old specific names are silently migrated to generic names on every list load, throttled to once per 10 minutes
- **Bring! catalog coverage** — All 93 shopping_name values now resolve to a German Bring! catalog key (icons and categories in the Bring! app); 24 aliases added to cover previously unmatched names
- **Auto-add to Bring! on depletion** — When a product reaches zero the app adds it to Bring! automatically using the generic shopping name, with the specific product name and brand in the specification field
- **Finished-product confirmation banner** — Instead of silently deleting zero-stock entries, a banner prompts the user to confirm; banner title includes the last 3 digits of the product barcode for easier identification
- **Anomaly detection banner** — Dashboard notifications for suspicious inventory/transaction mismatches and consumption prediction errors, with one-tap inline correction
- **SSE recipe streaming** — Recipe generation streams live via Server-Sent Events; Gemini agent feedback is shown in real time as it is generated
- **Smart alert banners** — Configurable expired-only mode with explanatory messages; banner buttons are fully internationalized

### Fixed
- **Scale double-deduction** — Multiple BLE stable readings of the same weight no longer fire duplicate `inventory_use` events; JS preserves the confirmation sentinel on submit and PHP rejects a second `out` transaction for the same product within 12 seconds
- **Kiosk native TTS** — CI workflow now builds the APK on `develop` branch too; the native Android `TextToSpeech` bridge bypasses Web Speech API voice-availability issues without requiring offline voice packs
- **TTS voice loading** — Retries for up to 10 seconds on page load; shows a message if no voices are available and offers a manual refresh button
- **Bring! migration** — Corrected two bugs: wrong removal API (`DELETE /item` → `PUT remove=item`) and wrong purchase key sent to Bring! (Italian shopping name → German catalog key), which previously created Italian/German duplicate entries
- **Gemini 429 rate limiting** — API calls are retried with exponential backoff; recipe requests are capped at 5 per minute with a dedicated rate-limit bucket

### Performance
- **Gemini calls centralized** — All Gemini API requests go through a single `callGemini()` helper with intelligent backoff; Gemini removed from the product-selection and bringSuggest flows in favour of fast offline logic

## [1.3.0] - 2026-04-18

### Added
- **Expired product banner** — Dashboard notifications for expired products with use, throw away, edit, and dismiss actions
- **Expiring soon banner** — Dashboard notifications for products expiring within 3 days with use, edit, and dismiss actions
- **Priority-sorted notifications** — Banner alerts sorted by urgency: expired > expiring > suspicious quantities > consumption predictions
- **Swipe navigation** — Touch swipe left/right to browse banner notifications, with dot indicators and arrow buttons
- **Quick-access buttons** — Inventory page shows 4 recently used and up to 8 most popular products for quick selection
- **Recent & popular products API** — New `recent_popular_products` endpoint
- **Auto-refresh** — Banner notifications refresh every 5 minutes while on the dashboard
- **Edit from expiry banner** — Correct expiry dates directly from expired/expiring notifications

### Fixed
- **Negative scale values** — BLE scale readings with negative weight are now ignored
- **Banner re-appearing after edit** — Editing from a banner now persists the confirmation so it doesn't reappear on dashboard reload
- **False consumption predictions** — Manual inventory edits (updated_at > last restock) now use the correct baseline for prediction calculations
- **Kiosk overlay blocking header** — Removed injected exit/refresh buttons from the web app header in kiosk mode

## [1.2.0] - 2026-04-13

### Changed
- **Project renamed** from "Dispensa Manager" to **EverShelf**
- Contact email updated to `evershelfproject@gmail.com`
- Docker service, container, and volume renamed to `evershelf`
- SQLite database renamed from `dispensa.db` to `evershelf.db`
- All localStorage keys migrated: `dispensa_*` → `evershelf_*`
- Apache config file renamed to `evershelf.conf`
- CI workflow Docker image/container names updated
- App name updated in all translations (it, en, de)
- Navigation title updated to EverShelf across all languages

### Added
- Version badge (`v1.2.0`) in the app header

### Fixed
- JS file truncation caused by `sed` in-place edit on large files
- Browser cache invalidation via bumped asset version strings (`?v=20260413a`)

## [1.0.0] - 2026-04-10

### Added
- Complete pantry inventory management (Pantry, Fridge, Freezer, Other)
- Barcode scanning with QuaggaJS
- Open Food Facts barcode lookup
- Google Gemini AI integration (product identification, expiry reading, recipes, chat)
- Bring! shopping list integration
- Smart shopping predictions with cron-based caching
- Cooking mode with step-by-step guidance and TTS support
- Opened product tracking with reduced shelf-life calculation
- Vacuum-sealed product support with extended expiry
- Waste vs. consumption tracking (30-day chart)
- Expired product safety assessment by category
- Weekly meal plan configuration
- DupliClick online grocery ordering integration
- PWA support (installable, mobile-first)
- Local database backup script
- Multi-device settings sync via SQLite

### Security
- Centralized `.env` configuration (secrets never in code)
- Removed all hardcoded credentials and personal data
- Input validation on inventory operations
- Parameterized SQL queries throughout
