# EverShelf Standalone (Android)

The Android shell of the standalone app: the same EverShelf (same `api/`, same SQLite
schema) running **on the phone**, with a PHP runtime shipped inside the APK. Plan:
`todo/STANDALONE-APP-PLAN.md`.

**Right now this module holds only the P0-T2 probe** — the go/no-go question of decision D5:
can an Android app `exec()` the PHP binary that ships inside its own APK?

```
app/src/main/kotlin/it/dadaloop/evershelf/standalone/
  ProbeActivity.kt   the probe is the whole activity; it logs and finishes
  PhpProbe.kt        -v, -m, PDO writes SQLite, then `-S 127.0.0.1:<port>` answers HTTP
```

Everything is built in CI (D4 — no JDK/NDK on the dev box):

| what | where |
|---|---|
| the PHP runtime `libphp.so` | `.github/workflows/php-android.yml` → artifact `libphp-<abi>` |
| this module on an emulator | `.github/workflows/standalone-poc.yml` → `scripts/standalone-poc-emulator.sh` |

The APK ships `app/src/main/jniLibs/<abi>/libphp.so`, which is **a CI artifact, never
committed** (git-ignored). It is not a library: it is the PHP CLI with `lib/…/libphp.so` as
its file name, because `nativeLibraryDir` is the only place Android 10+ lets an app execute
(W^X) — and the installer only unpacks it there when the APK uses legacy jniLibs packaging.

Read the probe transcript on a device:

```
adb logcat -s EvershelfProbe:I
adb shell run-as it.dadaloop.evershelf.standalone.dev cat files/probe-result.txt
```

Toolchain: identical to `evershelf-kiosk/` (AGP 8.5.2, Kotlin 2.4.21, Gradle 8.14.x,
compileSdk 35, JDK 17), `minSdk 28` (D3), package `it.dadaloop.evershelf.standalone`
(debug builds get the `.dev` suffix so they can live next to the real app).

## Where the shell stands

The probe above is still the debug-only gate of P0-T2; the shipping app is one Activity over
the payload it carries (see `docs/ANDROID-STANDALONE-APP.md`):

```
app/src/main/kotlin/it/dadaloop/evershelf/standalone/
  StandaloneActivity.kt  the one screen: boot surface, WebView, PHP runtime, update flow
  PhpRuntime.kt          unpacks the payload, runs libphp.so -n -S 127.0.0.1:<port>, picks a port
  StandaloneBridge.kt    `_standaloneBridge`: version, language, local AI, logEvent, lastRestart
  LocalAi.kt             the phone's own recipe model (MediaPipe) behind an OpenAI-style endpoint;
                         the prompt is cut to MAX_PROMPT_CHARS = 2300 (head 900 + tail 1400),
                         which is why v2.8.0 gave SHELFY a TOOL loop instead of a printed
                         pantry: the shelves live behind a tool call, not in the middle of a
                         prompt the KV cache throws away (api/lib/chat_tools.php)
  RestartLedger.kt       why the last session ended (renderer / crash / system / background) —
                         v2.7.5: the app shows it as a strip, so a restart names its cause
  InstallResultReceiver.kt  the verdict of a self-update
```

Its own lifecycle is a diagnostic surface: `adb logcat -s EverShelfStandalone` prints
`create saved=…`, `destroy changingConfigurations=…`, `config-change …`,
`renderer crashed …`, `rebuild: …` and `previous session ended: {…}`.
