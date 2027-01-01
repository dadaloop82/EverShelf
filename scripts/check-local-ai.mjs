// node scripts/check-local-ai.mjs — no browser, no phone, no network needed.
//
// The on-device AI (v2.7.1): the standalone app can run a recipe model on the phone, and the
// WebView asks the shell about it through `_standaloneBridge`. Two languages meet there — Kotlin
// in `LocalAi.kt` / `StandaloneBridge.kt` and JavaScript in `assets/js/core/local_ai.js` — and
// nothing at runtime would notice a method renamed on one side only: the call throws inside a
// `try`, the dialog stays on its first state, and the household sees a button that does
// nothing. This check pins the contract:
//
//   1. every `localAi*` method the page calls exists as a `@JavascriptInterface` in the bridge;
//   2. the status JSON the bridge returns carries every field the page reads;
//   3. `activate(true)` writes the provider the payload already knows (`AI_PROVIDER=llama`,
//      `LLAMA_BASE_URL`, `LLAMA_MODEL`) — no PHP learns that the "llama server" is the phone;
//   4. the model is NOT in the APK, and the runtime is filtered to the one ABI we ship;
//   5. the page is wired: script tag, Settings card, boot offer, wizard block, CSS mirror;
//   6. every `local_ai.*` key the page asks for exists in all seven locales.
import { readFileSync, readdirSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const read = (p) => readFileSync(new URL('../' + p, import.meta.url), 'utf8');
const js = read('assets/js/core/local_ai.js');
const appJs = read('assets/js/app.js');
const html = read('index.html');
const css = read('assets/css/style.css');
const bridge = read('evershelf-standalone/app/src/main/kotlin/it/dadaloop/evershelf/standalone/StandaloneBridge.kt');
const localAi = read('evershelf-standalone/app/src/main/kotlin/it/dadaloop/evershelf/standalone/LocalAi.kt');
const gradle = read('evershelf-standalone/app/build.gradle.kts');

// 1 ── the bridge methods the page calls, one by one.
const called = new Set([...js.matchAll(/\bshell\.(localAi\w+)\(/g)].map((m) => m[1]));
assert.ok(called.size >= 5, 'the page calls the five shell methods (got ' + [...called].join(', ') + ')');
for (const name of called) {
    assert.match(bridge, new RegExp('@JavascriptInterface\\s+fun ' + name + '\\('),
        'StandaloneBridge answers ' + name + '()');
}

// 2 ── one snapshot, every field the page reads.
for (const f of ['supported', 'reason', 'installed', 'downloading', 'progress', 'active', 'error', 'sizeMb']) {
    assert.match(localAi, new RegExp('out\\.put\\("' + f + '"'), 'LocalAi.status() carries "' + f + '"');
}

// 3 ── activation = the payload's own llama provider, nothing new on the PHP side.
assert.match(localAi, /setEnvValue\("AI_PROVIDER",\s*"llama"\)/, 'activate(on) writes AI_PROVIDER=llama');
assert.match(localAi, /setEnvValue\("LLAMA_BASE_URL"/, 'activate(on) writes LLAMA_BASE_URL');
assert.match(localAi, /setEnvValue\("LLAMA_MODEL"/, 'activate(on) writes LLAMA_MODEL');
assert.match(localAi, /setEnvValue\("AI_PROVIDER",\s*"gemini"\)/, 'activate(false) goes back to Gemini');
assert.match(localAi, /LOOPBACK_PREFIX = "http:\/\/127\.0\.0\.1:"/, 'the endpoint is loopback only');
assert.match(localAi, /InetAddress\.getByName\("127\.0\.0\.1"\), 0\)\)/,
    'the server socket binds 127.0.0.1 on an ephemeral port');
assert.match(localAi, /method == "POST" && path\.startsWith\("\/v1\/chat\/completions"\)/,
    'it speaks the OpenAI chat-completions protocol');

// 4 ── the model is downloaded, never shipped.
assert.match(gradle, /abiFilters \+= "arm64-v8a"/, 'the AAR is filtered to the ABI the payload runs on');
// …but not when the P0-T2 probe staged an x86_64 libphp for the emulator: without
// that branch `gradle assembleDebug` ships no PHP and the emulator probe fails.
assert.match(gradle, /if \(file\("src\/main\/jniLibs\/x86_64"\)\.isDirectory\)[\s\S]*?abiFilters \+= "x86_64"/,
    'the emulator probe keeps its x86_64 ABI when it stages libphp there');
assert.match(gradle, /implementation\("com\.google\.mediapipe:tasks-genai:/, 'MediaPipe LLM Inference is the dependency');
assert.match(localAi, /SOURCES: List<Pair<String, String>>/, 'the model has a manifest of sources');
assert.match(localAi, /MIN_MODEL_BYTES = 100L \* 1024 \* 1024/, 'a truncated file is not «installed»');
const shipped = [];
for (const dir of ['assets', 'evershelf-standalone/app/src/main/assets']) {
    try { shipped.push(...readdirSync(new URL('../' + dir, import.meta.url), { recursive: true })); } catch (_) { }
}
assert.deepEqual(shipped.filter((f) => /\.(task|tflite|bin|gguf)$/i.test(String(f))), [],
    'no model weights are committed in the payload or the APK');

// 5 ── the page is wired (a card nobody paints is a feature nobody has).
assert.match(html, /<script src="assets\/js\/core\/local_ai\.js\?v=\d{8}[a-z]+"><\/script>/,
    'index.html loads the module with a cache-busting stamp');
assert.match(html, /id="local-ai-card"[^>]*data-standalone-only/, 'the Settings card exists and is app-only');
assert.match(html, /id="local-ai-card-body"/, 'the card has a host to paint into');
assert.match(css, /\[data-standalone-only\] \{ display: none !important; \}/, 'the mirror rule hides it in a browser');
assert.match(css, /html\.is-standalone \[data-standalone-only\] \{ display: block !important; \}/,
    'the mirror rule shows it in the app');
assert.match(appJs, /_localAiRenderCard\(\)/, 'the provider radios repaint the card');
assert.match(appJs, /localAiOfferOnBoot\(\)/, 'the boot offers the phone model');
assert.match(appJs, /\$\{_setupLocalAiBlock\(\)\}/, 'the wizard AI step leads with it');

// 6 ── the strings: every key the page asks for, in every locale, placeholders intact.
const keys = [...new Set([...js.matchAll(/t\('(local_ai\.\w+)'/g)].map((m) => m[1]))].sort();
assert.ok(keys.length >= 20, 'the module asks for its own keys (got ' + keys.length + ')');
const PLACEHOLDERS = {
    'local_ai.download': ['{mb}'],
    'local_ai.hint': ['{mb}'],
    'local_ai.size_note': ['{mb}'],
    'local_ai.downloading': ['{done}', '{total}'],
    'local_ai.error': ['{reason}'],
};
const locales = readdirSync(new URL('../translations', import.meta.url)).filter((f) => f.endsWith('.json')).sort();
assert.equal(locales.length, 7, 'seven locales');
for (const file of locales) {
    const dict = JSON.parse(read('translations/' + file));
    for (const key of keys) {
        const value = key.split('.').reduce((o, k) => (o ? o[k] : undefined), dict);
        assert.equal(typeof value, 'string', file + ' has ' + key);
        assert.ok(String(value).trim().length > 0, file + ': ' + key + ' is not empty');
        for (const ph of PLACEHOLDERS[key] || []) {
            assert.ok(String(value).includes(ph), file + ': ' + key + ' keeps ' + ph);
        }
    }
}

// 7 ── the state machine, run for real in a fake page (the logic, not the strings).
{
    const env = (status, { overlays = [], gemini = false } = {}) => {
        const els = {
            'local-ai-overlay': { id: 'local-ai-overlay', style: {}, innerHTML: '', getClientRects: () => [] },
            'local-ai-body': { id: 'local-ai-body', style: {}, innerHTML: '' },
        };
        const store = new Map();
        const ctx = {
            document: {
                getElementById: (id) => els[id] || null,
                createElement: () => ({ id: '', style: {}, innerHTML: '' }),
                body: { appendChild: (e) => { els[e.id] = e; } },
                querySelectorAll: () => overlays,
            },
            localStorage: {
                getItem: (k) => (store.has(k) ? store.get(k) : null),
                setItem: (k, v) => store.set(k, String(v)),
            },
            setInterval: () => 1, clearInterval: () => { },
            escapeHtml: (s) => String(s),
            t: (key, params) => key + Object.entries(params || {}).map(([n, v]) => ':' + n + '=' + v).join(''),
            showToast: () => { },
            _geminiAvailable: gemini,
            _standaloneBridge: {
                localAiStatus: () => JSON.stringify(status),
                localAiDownload: () => true, localAiCancel: () => true,
                localAiRemove: () => true, localAiActivate: () => true,
            },
            console,
        };
        runInNewContext(js, ctx);
        return { ctx, els, store };
    };
    const STATES = {
        offer: { supported: true, installed: false, downloading: false, sizeMb: 530 },
        downloading: { supported: true, installed: false, downloading: true, progress: 42, bytes: 2e8, totalBytes: 5e8 },
        installed: { supported: true, installed: true, active: false, sizeMb: 530 },
        active: { supported: true, installed: true, active: true, sizeMb: 530 },
        error: { supported: true, installed: false, downloading: false, error: 'gated', sizeMb: 530 },
        unsupported: { supported: false, reason: 'ram', installed: false, downloading: false },
    };
    for (const [name, st] of Object.entries(STATES)) {
        const { ctx, els } = env(st);
        assert.equal(ctx._localAiState(st), name, 'the status maps to the state "' + name + '"');
        ctx._localAiPaint(st);
        const painted = els['local-ai-body'].innerHTML;
        assert.match(painted, /local-ai-title/, name + ' paints a title');
        assert.match(painted, /<button/, name + ' offers an action');
        if (name === 'downloading') assert.match(painted, /width:42%/, 'the bar follows progress');
    }
    // the boot question: asked once, and never where it cannot keep its promise
    const first = env(STATES.offer);
    first.ctx.localAiOfferOnBoot();
    assert.equal(first.els['local-ai-overlay'].style.display, 'flex', 'the offer opens the dialog');
    assert.equal(first.store.get('evershelf_local_ai_offered'), '1', 'and remembers the answer');
    const second = env(STATES.offer);
    second.store.set('evershelf_local_ai_offered', '1');
    second.ctx.localAiOfferOnBoot();
    assert.notEqual(second.els['local-ai-overlay'].style.display, 'flex', 'not asked twice');
    const unsupported = env(STATES.unsupported);
    unsupported.ctx.localAiOfferOnBoot();
    assert.notEqual(unsupported.els['local-ai-overlay'].style.display, 'flex', 'never on a phone that cannot run it');
    const busy = env(STATES.offer, { overlays: [{ id: 'donation-overlay', getClientRects: () => [{}] }] });
    busy.ctx.localAiOfferOnBoot();
    assert.notEqual(busy.els['local-ai-overlay'].style.display, 'flex', 'never behind another modal');
    const gemini = env(STATES.offer, { gemini: true });
    gemini.ctx.localAiOfferOnBoot();
    assert.notEqual(gemini.els['local-ai-overlay'].style.display, 'flex', 'never when a provider already answers');
    // the wizard block exists only where there is a shell, and leads with the phone
    const wired = env(STATES.offer);
    assert.match(wired.ctx._setupLocalAiBlock(), /localAiDialogOpen\(\)/, 'the wizard step opens the dialog');
    const browser = env(STATES.offer);
    browser.ctx._standaloneBridge = undefined;
    assert.equal(browser.ctx._setupLocalAiBlock(), '', 'a browser gets no phone block');
    assert.equal(browser.ctx.localAiDialogOpen(), undefined, 'and the dialog is a no-op there');
}

console.log('check-local-ai: OK — ' + called.size + ' bridge methods, ' + keys.length + ' keys × '
    + locales.length + ' locales, 6 states');
