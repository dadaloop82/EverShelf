// node scripts/check-startup-sound.mjs — no browser, no audio device, no network needed.
//
// EverShelf welcomes with three soft notes when the app opens. The notes are the same
// asset-free WebAudio notes as the cooking timer and the scale cues, and the switch that
// turns them off is the server setting STARTUP_SOUND_ENABLED (Settings → Aspetto). This locks:
//   1. the notes are audible (gain ≥ 0.09, ≥ 0.10 s) and rise (C5 → E5 → G5);
//   2. the chime sounds once per page load, is silent when the switch is off, and — when the
//      autoplay rule refuses a sound before the first gesture — is held for the first tap
//      for a short window only, then dropped;
//   3. «Prova il suono» plays the real chime from a tap, even with the switch off, and the
//      tap that lands on that button does not sound a second chime;
//   4. the wiring: control, env key, get_settings, save_settings, payload, seven locales.
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import assert from 'node:assert/strict';

const appSrc = readFileSync(new URL('../assets/js/app.js', import.meta.url), 'utf8');
const html = readFileSync(new URL('../index.html', import.meta.url), 'utf8');
const php = readFileSync(new URL('../api/index.php', import.meta.url), 'utf8');
const envExample = readFileSync(new URL('../.env.example', import.meta.url), 'utf8');

function extract(src, name) {
    const start = src.search(new RegExp('^(async )?function ' + name + '\\(', 'm'));
    assert.notEqual(start, -1, name);
    return src.slice(start, src.indexOf('\n}', start) + 2);
}

// The whole chime section: its consts (the notes, the gesture window) and its functions.
const chimeStart = appSrc.indexOf('// ===== STARTUP CHIME =====');
const chimeEnd = appSrc.indexOf('function _playCookingTimerSound(');
assert.ok(chimeStart !== -1 && chimeEnd > chimeStart, 'the startup chime section is still in app.js');
const chimeSrc = appSrc.slice(chimeStart, chimeEnd);

// ── 1. the notes are audible and rise ──────────────────────────────────────────────────────
{
    const notes = [...chimeSrc.matchAll(/\[\s*([\d.]+),\s*([\d.]+),\s*([\d.]+),\s*([\d.]+)\s*\]/g)]
        .map((m) => ({ f: parseFloat(m[1]), duration: parseFloat(m[2]), offset: parseFloat(m[3]), gain: parseFloat(m[4]) }));
    assert.ok(notes.length >= 3, 'the chime has its three notes');
    for (const n of notes) {
        assert.ok(n.gain >= 0.09, `a chime note at gain ${n.gain} is back in inaudible territory`);
        assert.ok(n.duration >= 0.10, `a chime note of ${n.duration}s is too short to hear`);
    }
    for (let i = 1; i < notes.length; i++) {
        assert.ok(notes[i].f > notes[i - 1].f, 'the chime rises: every note higher than the one before');
        assert.ok(notes[i].offset > notes[i - 1].offset, 'the notes play one after the other');
    }
}

// ── 2. behaviour: once per boot, gated by the switch, held for the first tap ───────────────
function makeChime(opts = {}) {
    const listeners = { pointerdown: [], keydown: [] };
    const starts = [];
    const audio = {
        state: opts.state || 'suspended',
        currentTime: 0,
        resume() {
            if (opts.resumeFails) return Promise.reject(new Error('blocked'));
            audio.state = 'running';
            return Promise.resolve();
        },
        createOscillator() {
            return { type: '', frequency: { value: 0 }, connect() {}, start(t) { starts.push(t); }, stop() {} };
        },
        createGain() {
            return { gain: { setValueAtTime() {}, exponentialRampToValueAtTime() {} }, connect() {} };
        },
        destination: {},
    };
    const timers = [];
    const sandbox = {
        window: { AudioContext: function () { return audio; } },
        _sharedAudioCtx: audio,
        _ensureAudioUnlocked: () => {},
        getSettings: () => ({ startup_sound_enabled: opts.enabled !== false }),
        document: {
            addEventListener: (t, fn) => { (listeners[t] ||= []).push(fn); },
            removeEventListener: (t, fn) => { listeners[t] = (listeners[t] || []).filter((f) => f !== fn); },
        },
        setTimeout: (fn, ms) => { timers.push({ fn, ms }); return 0; },
        Date: { now: () => sandbox._now },
        _now: 100000,
        console,
    };
    const context = createContext(sandbox);
    runInContext(chimeSrc, context);
    const fire = (type, ev) => {
        const fns = [...(listeners[type] || [])];
        assert.ok(fns.length > 0, `a ${type} listener is waiting for the tap`);
        fns.forEach((fn) => fn(ev || { target: { closest: () => null } }));
    };
    return { sandbox, audio, starts, listeners, timers, fire, context };
}

// 2a. the browser allows the sound right away: three notes, and never a second chime.
{
    const env = makeChime({ state: 'running' });
    runInContext('_maybeStartupChime()', env.context);
    assert.equal(env.starts.length, 3, 'a running AudioContext sounds the three notes at boot');
    runInContext('_maybeStartupChime()', env.context);
    assert.equal(env.starts.length, 3, 'the chime sounds once per page load');
}

// 2b. no gesture yet: silent now, waiting for the first tap, and that tap plays it.
{
    const env = makeChime({ state: 'suspended' });
    runInContext('_maybeStartupChime()', env.context);
    assert.equal(env.starts.length, 0, 'nothing sounds before the browser has seen a gesture');
    assert.equal(env.listeners.pointerdown.length, 1, 'the chime waits for the first tap');
    env.fire('pointerdown');
    await new Promise((r) => setTimeout(r, 0));   // resume() answers on the next tick
    assert.equal(env.starts.length, 3, 'the first tap plays the held chime');
    assert.equal(env.listeners.pointerdown.length, 0, 'the listener goes away after one tap');
    assert.equal(env.listeners.keydown.length, 0, 'the keyboard listener goes too');
}

// 2c. the window is short on purpose: a chime in the middle of a task is a surprise.
{
    const env = makeChime({ state: 'suspended' });
    runInContext('_maybeStartupChime()', env.context);
    env.sandbox._now += 60000;             // a minute later
    env.fire('pointerdown');
    assert.equal(env.starts.length, 0, 'after the window the chime is dropped, not played late');
}

// 2d. the switch is the server setting: off means off, and no listener is left behind.
{
    const env = makeChime({ state: 'running', enabled: false });
    runInContext('_maybeStartupChime()', env.context);
    assert.equal(env.starts.length, 0, 'a switched-off chime stays silent');
    assert.equal(env.listeners.pointerdown.length, 0, 'and nothing is armed for a later tap');
}

// 2e. a browser that refuses resume() is silent, not broken (no unhandled rejection).
{
    const env = makeChime({ state: 'suspended', resumeFails: true });
    runInContext('testStartupSound()', env.context);
    await new Promise((r) => setTimeout(r, 0));   // let a rejected promise surface
    assert.equal(env.starts.length, 0, 'a refused resume() stays silent');
}

// ── 3. «Prova il suono» ────────────────────────────────────────────────────────────────────
{
    const test = extract(appSrc, 'testStartupSound');
    assert.match(test, /_ensureAudioUnlocked\(\)/, 'the test tap unlocks the AudioContext');
    assert.match(test, /_playStartupChimeNow\(\)/, 'the test plays the real chime, not a copy');

    // With the switch off the test still sounds: you want to hear it before deciding.
    const env = makeChime({ state: 'running', enabled: false });
    runInContext('testStartupSound()', env.context);
    assert.equal(env.starts.length, 3, 'the test plays even with the switch off');

    // A boot that is still holding the chime hands it over cleanly: one sound, not two.
    const held = makeChime({ state: 'suspended' });
    runInContext('_maybeStartupChime()', held.context);
    assert.equal(held.listeners.pointerdown.length, 1, 'the boot chime is waiting');
    // The pointerdown that lands on the test button leaves the listener alone (the click plays).
    held.fire('pointerdown', { target: { closest: (sel) => (sel === '#btn-startup-sound-test' ? {} : null) } });
    assert.equal(held.starts.length, 0, 'the tap on «Prova» does not double the chime');
    runInContext('testStartupSound()', held.context);
    await new Promise((r) => setTimeout(r, 0));
    assert.equal(held.starts.length, 3, 'the click plays it once');
    assert.equal(held.listeners.pointerdown.length, 0, 'and the waiting listener is cancelled');
}

// ── 4. wiring ──────────────────────────────────────────────────────────────────────────────
assert.match(appSrc, /_maybeStartupChime\(\);/, 'the boot calls the chime');
{
    // It rides the moment the splash lifts, not the start of the boot.
    const init = extract(appSrc, '_initApp');
    const lift = init.indexOf("preloader.classList.add('is-lifting')");
    const call = init.indexOf('_maybeStartupChime();');
    assert.ok(lift !== -1 && call > lift, 'the chime is called after the splash starts lifting');
    assert.ok(init.slice(0, call).includes('is-revealing'), 'the chime waits for the reveal');
}
assert.match(appSrc, /if \(!_startupChimeEnabled\(\)\)/, 'the chime asks the switch (see _maybeStartupChime)');
assert.match(appSrc, /startup_sound_enabled !== false/, 'the chime reads the server setting');
assert.match(appSrc, /startup_sound_enabled: s\.startup_sound_enabled !== false/, 'the payload always carries the switch');
assert.match(appSrc, /const startupSoundEl = document\.getElementById\('setting-startup-sound-enabled'\)/, 'saveSettings reads the switch');
assert.match(appSrc, /startupSoundUiEl\.checked = s\.startup_sound_enabled !== false/, 'the settings page loads the switch');
assert.match(appSrc, /'startup_sound_enabled',/, 'the server value is merged into the local cache');

assert.match(html, /id="setting-startup-sound-enabled"/, 'the switch exists in Settings → Aspetto');
assert.match(html, /id="btn-startup-sound-test"/, 'the test button exists in Settings → Aspetto');
assert.match(html, /onclick="testStartupSound\(\)"/);
assert.match(html, /data-i18n="settings\.startup_sound\.label"/);
assert.match(html, /data-i18n="settings\.startup_sound\.card_title"/);
assert.match(html, /data-i18n="settings\.startup_sound\.hint"/);
assert.match(html, /data-i18n="settings\.startup_sound\.test"/);

assert.match(php, /'startup_sound_enabled' => env\('STARTUP_SOUND_ENABLED', 'true'\) === 'true'/, 'get_settings exposes the switch, default ON');
assert.match(php, /'startup_sound_enabled' => 'STARTUP_SOUND_ENABLED'/, 'save_settings writes it to .env');
assert.match(envExample, /^STARTUP_SOUND_ENABLED=true$/m);

for (const lang of ['it', 'en', 'de', 'fr', 'es', 'zh', 'pt']) {
    const tr = JSON.parse(readFileSync(new URL(`../translations/${lang}.json`, import.meta.url), 'utf8'));
    const ss = tr?.settings?.startup_sound || {};
    assert.ok(typeof ss.card_title === 'string' && ss.card_title.length > 3, `${lang}: settings.startup_sound.card_title`);
    assert.ok(typeof ss.card_hint === 'string' && ss.card_hint.length > 20, `${lang}: settings.startup_sound.card_hint`);
    assert.ok(typeof ss.label === 'string' && ss.label.length > 3, `${lang}: settings.startup_sound.label`);
    assert.ok(typeof ss.hint === 'string' && ss.hint.length > 20, `${lang}: settings.startup_sound.hint`);
    assert.ok(typeof ss.test === 'string' && ss.test.length > 3, `${lang}: settings.startup_sound.test`);
}

console.log('startup sound: OK (audible notes, once per boot, gated by STARTUP_SOUND_ENABLED, testable)');

