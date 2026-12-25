// node scripts/check-scale-cues.mjs — no browser, scale or network needed.
//
// While weighing a recipe ingredient the scale compare SOUNDS the approach like the parking
// sensors of a car: short low beeps that get FASTER as the dose gets closer, a steady low
// tone once the reading is on target, a low double thump when it is exceeded. The switch
// that turns them off is the server setting SCALE_CUES_ENABLED (Settings → Bilancia): a cue
// that was switched off stays off after a reload. This locks:
//   1. the proximity loop: beeps run while the plate MOVES, the pause shrinks with the
//      closeness (900 ms at the edge of the band → 200 ms at the tolerance), a still plate
//      and a quiet scale go silent, the tone is held and released, an over-dose repeats;
//   2. the zones `_updateRecipeUseScaleCompare()` computes (far / near / ok / over), the
//      closeness it hands to the cue and the stability bar pace (twice as slow far below /
//      over the target);
//   3. the wiring: control, env key, payload, seven locales;
//   4. the AudioContext: low frequencies, soft envelopes, gains in the timer-beep league
//      (never an alarm) and a «Prova i suoni» that plays the real pattern from a real tap.
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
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

// ── 1. the proximity loop ─────────────────────────────────────────────────────────────────
// The loop is a setTimeout chain, so the harness drives a fake clock and fake timers by hand.
function makeCueEnv(opts = {}) {
    const played = [];          // { kind: 'near'|'over'|'hold'|'hold-stop', at }
    let now = 1000000;
    let nextId = 1;
    const timers = new Map();
    const ctx = {
        setTimeout: (fn, ms) => { const id = nextId++; timers.set(id, { fn, at: now + ms }); return id; },
        clearTimeout: (id) => { timers.delete(id); },
        Date: { now: () => now },
        getSettings: () => ({ scale_cues_enabled: opts.enabled !== false }),
        _scaleCuePlay: (kind) => played.push({ kind, at: now }),
        _scaleCueHoldStart: () => {
            if (ctx.__cueState().hold) return;
            ctx.__cueState().hold = { osc: null };
            played.push({ kind: 'hold', at: now });
        },
    };
    const stateSrc = appSrc.match(/^let _scaleCueState = \{[\s\S]*?\n\};/m);
    assert.ok(stateSrc, 'the cue state is declared');
    const constSrc = [...appSrc.matchAll(/^const SCALE_CUE_[A-Z_]+ = .*$/gm)].map((m) => m[0]);
    assert.ok(constSrc.length >= 6, 'the cue timings are named constants');
    runInNewContext(
        [
            ...constSrc,
            stateSrc[0],
            extract(appSrc, '_scaleCuesEnabled'),
            extract(appSrc, '_scaleCueHoldStop'),
            extract(appSrc, '_scaleCueStop'),
            extract(appSrc, '_scaleCueReset'),
            extract(appSrc, '_scaleCueIntervalMs'),
            extract(appSrc, '_scaleCueCloseness'),
            extract(appSrc, '_scaleCueLive'),
            extract(appSrc, '_scaleCueLoop'),
            extract(appSrc, '_scaleCueHoldWatch'),
            extract(appSrc, '_scaleCueUpdate'),
            // `let` / `const` are lexical bindings, invisible on the sandbox: expose the state.
            'globalThis.__cueState = () => _scaleCueState;',
        ].join('\n'),
        ctx
    );
    // Record the release of the held tone too (the real function only fades it out).
    const holdStop = ctx._scaleCueHoldStop;
    ctx._scaleCueHoldStop = () => {
        if (ctx.__cueState().hold) played.push({ kind: 'hold-stop', at: now });
        holdStop();
    };
    const env = {
        ctx,
        played,
        now: () => now,
        state: () => ctx.__cueState(),
        kinds: () => played.map((p) => p.kind),
        update: (zone, closeness, value, key = '200|g') => ctx._scaleCueUpdate(key, zone, closeness, value),
        advance(ms) {
            const target = now + ms;
            for (;;) {
                let dueId = null;
                let dueAt = Infinity;
                for (const [id, t] of timers) {
                    if (t.at <= target && (t.at < dueAt || (t.at === dueAt && id < dueId))) { dueAt = t.at; dueId = id; }
                }
                if (dueId === null) break;
                const t = timers.get(dueId);
                timers.delete(dueId);
                now = dueAt;
                t.fn();
            }
            now = target;
        },
    };
    // A pour: `duration` ms of readings, one every `step` ms, the value rising start → end.
    env.pour = (key, zone, closeness, start, end, duration, step = 100) => {
        const steps = Math.round(duration / step);
        for (let i = 1; i <= steps; i++) {
            env.advance(step);
            env.update(zone, closeness, start + (end - start) * (i / steps), key);
        }
    };
    return env;
}

// 1a. Closeness → pause: the parking-sensor rate, 900 ms at the edge of the band down to
// 200 ms just before the dose.
{
    const env = makeCueEnv();
    assert.equal(env.ctx._scaleCueIntervalMs(0), 900, 'at the edge of the band one beep every 0.9 s');
    assert.equal(env.ctx._scaleCueIntervalMs(1), 200, 'just before the dose one beep every 0.2 s');
    assert.equal(env.ctx._scaleCueIntervalMs(0.5), 550, 'halfway: halfway between the two');
    assert.equal(env.ctx._scaleCueIntervalMs(-2), 900, 'out of range clamps to the slow end');
    assert.equal(env.ctx._scaleCueIntervalMs(5), 200, 'out of range clamps to the fast end');
    assert.equal(env.ctx._scaleCueCloseness(30, 6, 30), 0, 'at the edge of the band closeness is 0');
    assert.equal(env.ctx._scaleCueCloseness(6, 6, 30), 1, 'at the tolerance closeness is 1');
    assert.ok(Math.abs(env.ctx._scaleCueCloseness(18, 6, 30) - 0.5) < 1e-9, 'halfway up the band is 0.5');
    assert.equal(env.ctx._scaleCueCloseness(40, 6, 30), 0, 'above the band is 0, never negative');
    assert.equal(env.ctx._scaleCueCloseness(-1, 6, 30), 1, 'past the target stays 1');
}

// 1b. The pour: the first reading is the baseline and stays silent, then one beep per pause
// — and the pause is read from the closeness, so the end of the approach beeps faster.
{
    const env = makeCueEnv();
    env.update('far', 0, 10);                              // opening the sheet: silent
    assert.deepEqual(env.kinds(), [], 'the baseline reading never beeps');
    const t0 = env.now();
    env.pour('200|g', 'near', 0, 10, 190, 2500);           // 2.5 s at the edge of the band
    const edge = env.played.filter((p) => p.kind === 'near' && p.at <= t0 + 2500).map((p) => p.at);
    const edgeGaps = edge.slice(1).map((t, i) => t - edge[i]);
    assert.ok(edge.length >= 3, `pouring in the band beeps, got ${edge.length} beeps`);
    assert.ok(edgeGaps.every((g) => g === 900), `at the edge of the band the gaps are 900 ms, got ${edgeGaps}`);
    env.update('far', 0, 10, '100|g');                     // a new target: baseline again
    const tFast = env.now();
    env.pour('100|g', 'near', 1, 10, 95, 1000);            // 1 s just before the dose
    const fast = env.played.filter((p) => p.kind === 'near' && p.at > tFast && p.at <= tFast + 1000).map((p) => p.at);
    const fastGaps = fast.slice(1).map((t, i) => t - fast[i]);
    assert.ok(fast.length >= 4, `just before the dose the beeps are dense, got ${fast.length}`);
    assert.ok(fastGaps.every((g) => g === 200), `just before the dose the gaps are 200 ms, got ${fastGaps}`);
    // The plate stops: the loop dies by itself, no beep is left running.
    env.advance(4000);
    const stopped = env.kinds().length;
    env.advance(5000);
    assert.equal(env.kinds().length, stopped, 'a plate that stops moving is silent');
    assert.equal(env.state().timer, null, 'no timer is left running after the pour');
}

// 1c. Taking food back off: the loop stops when the reading leaves the band, and it comes
// back (slower) when the food goes back in — the cue is a distance, not a one-way ladder.
{
    const env = makeCueEnv();
    env.update('far', 0, 10);                              // baseline
    env.advance(100);
    env.update('near', 0.5, 170);
    assert.deepEqual(env.kinds(), ['near'], 'entering the band beeps at once');
    env.advance(100);
    env.update('far', 0, 120);                             // took the bowl off the scale
    const n = env.kinds().length;
    env.advance(3000);
    assert.equal(env.kinds().length, n, 'leaving the band silences the loop');
    assert.equal(env.state().timer, null, 'no timer is left running in «far»');
    env.advance(100);
    env.update('near', 0.2, 160);                          // back in the band, still pouring
    assert.deepEqual(env.kinds(), ['near', 'near'], 'the beeps come back when the food goes back in');
}

// 1d. On target: ONE steady tone (the «stop pouring» answer), not a beep and not restarted on
// every reading. It is released when the reading leaves the target, when the plate stops
// moving, when the scale goes quiet, or on reset.
{
    const env = makeCueEnv();
    env.update('far', 0, 10);                              // baseline
    env.advance(100);
    env.update('ok', 1, 198);
    assert.deepEqual(env.kinds(), ['hold'], 'on target a steady tone starts');
    env.advance(100);
    env.update('ok', 1, 199);
    env.advance(100);
    env.update('ok', 1, 200);
    assert.deepEqual(env.kinds(), ['hold'], 'the tone is not restarted on every reading');
    env.advance(100);
    env.update('near', 0.4, 190);                          // food taken off: back to the beeps
    assert.deepEqual(env.kinds(), ['hold', 'hold-stop', 'near'], 'leaving the target releases the tone');
    assert.equal(env.state().hold, null, 'the released tone is forgotten');
}
{
    // The scale goes quiet while the reading is on target: the watchdog releases the tone.
    const env = makeCueEnv();
    env.update('far', 0, 10);
    env.advance(100);
    env.update('ok', 1, 200);
    assert.deepEqual(env.kinds(), ['hold']);
    env.advance(2600);                                     // no more readings
    assert.deepEqual(env.kinds(), ['hold', 'hold-stop'], 'a quiet scale releases the tone');
    assert.equal(env.state().hold, null);
    assert.equal(env.state().timer, null, 'the watchdog stops with the tone');
}
{
    // The plate stops but the scale keeps reporting: readings that only jitter (under 1 unit)
    // are not a pour, so the tone stops and the loop stays silent.
    const env = makeCueEnv();
    env.update('far', 0, 10);
    env.advance(100);
    env.update('ok', 1, 200);
    for (let i = 0; i < 6; i++) {
        env.advance(500);
        env.update('ok', 1, 200.3);
    }
    assert.ok(env.kinds().includes('hold-stop'), 'readings that only jitter do not hold the tone');
    assert.equal(env.kinds().filter((k) => k === 'hold').length, 1, 'the tone never restarts on jitter');
    env.advance(2000);
    assert.equal(env.state().timer, null, 'the watchdog lets the scale be');
}

// 1e. Over the dose: the tone is released and a low warning repeats every 0.8 s.
{
    const env = makeCueEnv();
    env.update('far', 0, 10);
    env.advance(100);
    env.update('ok', 1, 200);
    env.advance(100);
    env.update('over', 1, 220);
    assert.deepEqual(env.kinds(), ['hold', 'hold-stop', 'over'], 'over releases the tone and warns');
    const tOver = env.now();
    env.pour('200|g', 'over', 1, 220, 260, 2000);
    const over = env.played.filter((p) => p.kind === 'over' && p.at > tOver && p.at <= tOver + 2000).map((p) => p.at);
    const gaps = over.slice(1).map((t, i) => t - over[i]);
    assert.ok(over.length >= 2, `an over-dose keeps warning while you pour, got ${over.length}`);
    assert.ok(gaps.every((g) => g === 800), `the over warning repeats every 800 ms, got ${gaps}`);
    env.update('ok', 1, 200, '200|g');                     // spooned some back: the tone again
    assert.equal(env.kinds().filter((k) => k === 'hold').length, 2, 'back on target the tone starts again');
}

// 1f. Switched off: nothing sounds in any band, and no timer is left behind.
{
    const env = makeCueEnv({ enabled: false });
    env.update('far', 0, 10);
    env.pour('200|g', 'near', 1, 10, 190, 1000);
    env.pour('200|g', 'ok', 1, 190, 200, 500);
    env.pour('200|g', 'over', 1, 200, 240, 1000);
    assert.deepEqual(env.kinds(), [], 'a switched-off cue stays silent through every band');
    assert.equal(env.state().timer, null, 'no timer runs while the cues are off');
}

// 1g. Reset (modal closed, reading cleared, cues switched off): the loop dies with the state,
// so the next weighing starts from its own baseline.
{
    const env = makeCueEnv();
    env.update('far', 0, 10);
    env.advance(100);
    env.update('near', 1, 170);
    assert.deepEqual(env.kinds(), ['near']);
    env.ctx._scaleCueReset();
    assert.equal(env.state().timer, null, 'reset clears the pending beep');
    assert.equal(env.state().key, '', 'reset forgets the weighing');
    env.advance(3000);
    assert.deepEqual(env.kinds(), ['near'], 'nothing sounds after a reset');
    env.update('near', 1, 190);                            // the next weighing: baseline again
    assert.deepEqual(env.kinds(), ['near'], 'the first reading after a reset is a baseline');
}


// ── 2. the zones and the closeness the compare computes ───────────────────────────────────
function makeCompareContext(target, unit) {
    const cues = [];
    const resets = [];
    const classes = new Set();
    const els = {};
    const el = (id) => (els[id] ||= {
        id, textContent: '', hidden: false, style: {},
        classList: {
            add: (c) => classes.add(c),
            remove: (...cs) => cs.forEach((c) => classes.delete(c)),
            contains: (c) => classes.has(c),
        },
    });
    const ctx = {
        _recipeUseContext: { targetQty: target, targetUnit: unit },
        _scaleCueUpdate: (key, zone, closeness, value) => cues.push([key, zone, closeness, value]),
        _scaleCueReset: () => resets.push(1),
        document: { getElementById: (id) => el(id) },
        t: (k) => k,
    };
    runInNewContext(
        [
            extract(appSrc, '_fmtRecipeUseQty'),
            extract(appSrc, '_recipeScaleBands'),
            extract(appSrc, '_scaleCueCloseness'),
            extract(appSrc, '_updateRecipeUseScaleCompare'),
        ].join('\n'),
        ctx
    );
    return { ctx, cues, resets, classes };
}

{
    const { ctx, cues, resets, classes } = makeCompareContext(200, 'g');
    ctx._updateRecipeUseScaleCompare(100);   // 100 g short → far
    ctx._updateRecipeUseScaleCompare(180);   // 20 g short → near (approach band is 15 % = 30 g)
    assert.equal(classes.has('is-over'), false);
    ctx._updateRecipeUseScaleCompare(200);   // on target
    assert.equal(classes.has('is-near'), true, 'the visual reached state is unchanged');
    ctx._updateRecipeUseScaleCompare(260);   // 60 g over
    assert.equal(classes.has('is-over'), true, 'the visual over state is unchanged');
    ctx._updateRecipeUseScaleCompare(null);  // reset
    assert.deepEqual(cues.map((c) => [c[0], c[1], c[3]]), [
        ['200|g', 'far', 100], ['200|g', 'near', 180], ['200|g', 'ok', 200], ['200|g', 'over', 260],
    ]);
    // The closeness travels with the reading — it is what makes the beeps speed up: 0 far,
    // ~0.42 at 20 g from the dose (band 30 g, tolerance 6 g), 1 on target and over.
    const nearClose = cues[1][2];
    assert.ok(nearClose > 0.40 && nearClose < 0.44, `closeness 20 g from the dose is ~0.42, got ${nearClose}`);
    assert.deepEqual([cues[0][2], cues[2][2], cues[3][2]], [0, 1, 1], 'closeness is 0 far, 1 on target and over');
    assert.equal(resets.length, 1, 'a null reading resets the cue state');
}
{
    // A tiny dose never "approaches" at the empty plate: the band is capped at half the target.
    const { ctx, cues } = makeCompareContext(4, 'g');
    ctx._updateRecipeUseScaleCompare(0.1);
    assert.equal(cues[0][1], 'far', '4 g target at 0 g is far, not near');
}

// ── 2b. the stability bar pace: twice as slow far below / over the target ────────────────
{
    const ctx = {
        _recipeUseContext: { targetQty: 200, targetUnit: 'g' },
        SCALE_STABILITY_MS: 5000,
        SCALE_STABILITY_FAR_MS: 10000,
    };
    runInNewContext(
        [extract(appSrc, '_recipeScaleBands'), extract(appSrc, '_scaleStabilityWaitMs')].join('\n'),
        ctx
    );
    assert.equal(ctx._scaleStabilityWaitMs(100), 10000, 'far below the dose → twice as slow');
    assert.equal(ctx._scaleStabilityWaitMs(180), 5000, 'approaching the dose → base pace');
    assert.equal(ctx._scaleStabilityWaitMs(200), 5000, 'on target → base pace');
    assert.equal(ctx._scaleStabilityWaitMs(205), 5000, 'inside the tolerance → base pace');
    assert.equal(ctx._scaleStabilityWaitMs(260), 10000, 'over the tolerance → twice as slow');
    ctx._recipeUseContext = null;
    assert.equal(ctx._scaleStabilityWaitMs(100), 5000, 'no recipe target → base pace');
}
{
    // The wait itself honours the duration it receives, and defaults to the base 5 s.
    let scheduled = null;
    const ctx = {
        SCALE_STABILITY_MS: 5000,
        _scaleStabilityTimer: null,
        _scaleStabilityRAF: null,
        performance: { now: () => 0 },
        requestAnimationFrame: () => 1,
        cancelAnimationFrame: () => {},
        setTimeout: (fn, ms) => { scheduled = ms; return 2; },
        document: { getElementById: () => null },
        _cancelScaleStabilityWait: () => {},
    };
    runInNewContext(extract(appSrc, '_startScaleStabilityWait'), ctx);
    ctx._startScaleStabilityWait(() => {}, 10000);
    assert.equal(scheduled, 10000, 'a custom duration reaches the timer');
    scheduled = null;
    ctx._startScaleStabilityWait(() => {});
    assert.equal(scheduled, 5000, 'no duration → the base 5 s');
}
{
    const recipeFill = extract(appSrc, '_scaleAutoFillRecipeUse');
    assert.equal((recipeFill.match(/_scaleStabilityWaitMs\(val\)/g) || []).length, 2,
        'both recipe stability waits ask the target pace');
    assert.match(extract(appSrc, '_startScaleStabilityWait'),
        /function _startScaleStabilityWait\(onStable, durationMs\)/, 'the wait takes a duration');
}

// ── 3. wiring ─────────────────────────────────────────────────────────────────────────────
assert.match(appSrc, /_scaleCueUpdate\(`\$\{target\}\|\$\{unit\}`, cueZone, cueCloseness, currentVal\);/,
    'the compare feeds the cue its zone, its closeness and the reading');
assert.match(appSrc, /scale_cues_enabled: s\.scale_cues_enabled !== false/, 'the payload always carries the switch');
assert.match(appSrc, /const scaleCuesEl = document\.getElementById\('setting-scale-cues-enabled'\)/, 'saveSettings reads the switch');
assert.match(appSrc, /scaleCuesUiEl\.checked = s\.scale_cues_enabled !== false/, 'the settings page loads the switch');
assert.match(appSrc, /'scale_cues_enabled',/, 'the server value is merged into the local cache');
assert.match(extract(appSrc, 'useRecipeIngredient'), /_ensureAudioUnlocked\(\)/, 'the tap that opens the sheet unlocks the audio');

assert.match(html, /id="setting-scale-cues-enabled"/, 'the switch exists in Settings → Bilancia');
assert.match(html, /onchange="onScaleCuesChange\(\)"/);
assert.match(html, /data-i18n="settings\.scale\.cues_enabled"/);
assert.match(html, /data-i18n="settings\.scale\.cues_hint"/);

assert.match(php, /'scale_cues_enabled' => env\('SCALE_CUES_ENABLED', 'true'\) === 'true'/, 'get_settings exposes the switch, default ON');
assert.match(php, /'scale_cues_enabled' => 'SCALE_CUES_ENABLED'/, 'save_settings writes it to .env');
assert.match(envExample, /^SCALE_CUES_ENABLED=true$/m);

// The household now reads «beeps that get faster as you get closer», not «three tones»: the
// hints (and the index.html fallbacks) have to describe the parking-sensor behaviour.
const staleHints = {
    it: /tre toni/i, en: /three notes/i, de: /drei Töne/i, fr: /trois notes/i,
    es: /tres tonos/i, zh: /三个/, pt: /três tons/i,
};
for (const lang of ['it', 'en', 'de', 'fr', 'es', 'zh', 'pt']) {
    const tr = JSON.parse(readFileSync(new URL(`../translations/${lang}.json`, import.meta.url), 'utf8'));
    const sc = tr?.settings?.scale || {};
    assert.ok(typeof sc.cues_enabled === 'string' && sc.cues_enabled.length > 3, `${lang}: settings.scale.cues_enabled`);
    assert.ok(typeof sc.cues_hint === 'string' && sc.cues_hint.length > 20, `${lang}: settings.scale.cues_hint`);
    assert.ok(typeof sc.cues_test === 'string' && sc.cues_test.length > 3, `${lang}: settings.scale.cues_test`);
    assert.ok(typeof sc.cues_test_hint === 'string' && sc.cues_test_hint.length > 20, `${lang}: settings.scale.cues_test_hint`);
    assert.doesNotMatch(sc.cues_test_hint, staleHints[lang], `${lang}: cues_test_hint still describes the old three notes`);
    assert.doesNotMatch(sc.cues_hint, staleHints[lang], `${lang}: cues_hint still describes the old three notes`);
}

// ── 3b. the cue follows the POUR, not only the settled reading ────────────────────────────
// The recipe-use sheet used to hear only a stable message, so the X / Y box froze while the
// food went in and the cue came seconds late — or never, on a scale that reports `stable`
// rarely. The live half (compare + hint + cue) now runs on EVERY reading; the auto-fill
// (input value, stability bar, auto-confirm) still needs a stable one.
{
    const handler = extract(appSrc, '_scaleOnMessage');
    assert.match(handler,
        /if \(liveMsg\.stable\) _scaleAutoFillRecipeUse\(liveMsg\);\s*\n\s*else _recipeUseLiveUpdate\(liveMsg\);/,
        'an unstable reading still updates the compare and the cue');
    assert.equal((handler.match(/_recipeUseLiveUpdate\(/g) || []).length, 1,
        'the message handler calls the live half in one place');

    const live = extract(appSrc, '_recipeUseLiveUpdate');
    assert.match(live, /_updateRecipeUseScaleCompare\(amount\.val\)/, 'the live half feeds the compare');
    assert.match(live, /return amount;/, 'the live half hands the amount to the auto-fill');
    assert.match(extract(appSrc, '_scaleAutoFillRecipeUse'), /const live = _recipeUseLiveUpdate\(msg\);/,
        'the auto-fill shares the live half: one conversion, one box, one cue');
    assert.match(extract(appSrc, '_recipeUseMsgAmount'), /return \{ val, unit, grams, srcUnit, hintExtra \};/,
        'the conversion answers the amount, its unit and the grams it came from');
}


// ── 3c. the notes are SOFT proximity, and the household can test them ─────────────────────
// Parking-sensor feedback, not a chime: one short low beep per pause while approaching, a
// held low tone on target, a low double thump over. Frequencies stay under 500 Hz (clear on a
// tablet speaker, never shrill), the envelope opens in 20-50 ms, the peak gain sits in the
// cooking-timer league (0.12) and never above it. Settings → Bilancia → «Prova i suoni»
// plays the real pattern from a real tap, which is also the user gesture that unlocks the
// AudioContext: silence during the test is the device (volume, iPhone side switch).
{
    const play = extract(appSrc, '_scaleCuePlay');
    const note = (m) => ({ freq: parseFloat(m[1]), dur: parseFloat(m[2]), gain: parseFloat(m[3]) });
    const near = play.match(/else \{\s*_scaleCueTone\(([\d.]+),\s*([\d.]+),\s*([\d.]+)\);/);
    const reached = play.match(/kind === 'reached'\) \{\s*_scaleCueTone\(([\d.]+),\s*([\d.]+),\s*([\d.]+)\);/);
    const over = [...play.matchAll(/_scaleCueTone\(([\d.]+),\s*([\d.]+),\s*([\d.]+),\s*([\d.]+)\);/g)]
        .map((m) => ({ ...note(m), offset: parseFloat(m[4]) }));
    assert.ok(near && reached && over.length === 2, 'near / reached / over have their notes');
    const nearNote = note(near);
    const reachedNote = note(reached);
    assert.ok(nearNote.freq >= 300 && nearNote.freq <= 500, `the approach beep is a low-mid tone, got ${nearNote.freq} Hz`);
    assert.ok(reachedNote.freq < nearNote.freq, 'on target the tone sits BELOW the approach beep');
    assert.ok(reachedNote.dur >= 0.4, `on target the tone is held, got ${reachedNote.dur}s`);
    assert.equal(over[0].offset, 0, 'the «too much» warning starts at once');
    assert.ok(over[1].offset > 0 && over[1].offset < 0.4, '«too much» is a double thump');
    assert.ok(over.every((n) => n.freq < nearNote.freq), '«too much» sits below the approach beep');
    assert.ok(over[1].freq < over[0].freq, 'and the thump falls');
    for (const n of [nearNote, reachedNote, ...over]) {
        assert.ok(n.freq >= 180 && n.freq <= 500, `a cue at ${n.freq} Hz is outside the low band 180-500`);
        assert.ok(n.gain >= 0.06 && n.gain <= 0.10, `a cue at gain ${n.gain} is outside the soft band 0.06-0.10`);
        assert.ok(n.dur >= 0.06 && n.dur <= 0.6, `a cue of ${n.dur}s is outside the short-envelope band`);
    }

    const tone = extract(appSrc, '_scaleCueTone');
    assert.match(tone, /osc\.type = 'sine'/, 'the notes are sine waves');
    assert.match(tone, /exponentialRampToValueAtTime\(gain, t0 \+ 0\.02\)/, 'a 20 ms attack keeps the note soft');
    assert.match(tone, /exponentialRampToValueAtTime\(0\.0001, t0 \+ dur\)/, 'the note fades out: no click');
    assert.match(tone, /ctx\.state === 'suspended'/, 'a suspended context is resumed before the note');
    const holdStart = extract(appSrc, '_scaleCueHoldStart');
    assert.match(holdStart, /frequency\.value = 330/, 'the held tone is E4');
    assert.match(holdStart, /exponentialRampToValueAtTime\(0\.08, t0 \+ 0\.05\)/, 'the held tone fades in over 50 ms');
    assert.match(extract(appSrc, '_scaleCueHoldStop'), /exponentialRampToValueAtTime\(0\.0001, t \+ 0\.12\)/,
        'the held tone is released softly, not cut');
    // One loop timer and one held tone: the state carries both, so nothing can pile up.
    assert.match(appSrc.match(/^let _scaleCueState = \{[\s\S]*?\n\};/m)[0], /timer: null, hold: null/,
        'the state owns the loop timer and the held tone');

    const test = extract(appSrc, 'testScaleCues');
    assert.match(test, /_ensureAudioUnlocked\(\)/, 'the test tap unlocks the AudioContext');
    assert.match(test, /_scaleCuePlay\(kind\)/, 'the test plays the real cues, not a copy');
    assert.match(test, /settings\.scale\.cues_test_hint/, 'the test says what silence means');
    const stepsSrc = test.match(/const steps = \[([\s\S]*?)\];/);
    assert.ok(stepsSrc, 'the test plays a scripted pour');
    const steps = [...stepsSrc[1].matchAll(/\[(\d+), '(\w+)'\]/g)].map((m) => ({ at: +m[1], kind: m[2] }));
    assert.deepEqual(steps.map((s) => s.kind), ['near', 'near', 'near', 'near', 'reached', 'over'],
        'the test sounds the approach, then the target, then the over-dose');
    assert.deepEqual(steps.slice(1, 4).map((s, i) => s.at - steps[i].at), [900, 350, 250],
        'the test beeps speed up like a pour');
    assert.ok(steps[4].at - steps[3].at < 350, 'the steady tone follows the last approach beep');
    assert.ok(steps[5].at > steps[4].at + 400, 'the over-dose comes after the held tone, not over it');

    assert.match(html, /id="btn-scale-cues-test"/, 'the test button exists in Settings → Bilancia');
    assert.match(html, /onclick="testScaleCues\(\)"/);
    assert.match(html, /data-i18n="settings\.scale\.cues_test"/);
    assert.match(html, /id="scale-cues-test-status"/);
}


// ── 3d. behaviour: an UNSTABLE reading drives the cue with its zone and closeness ─────────
// The whole point of the live half: the food is still going in, the scale says `stable:false`,
// and the approach must still be heard — the auto-fill can wait for the settle, the ear cannot.
{
    const levels = [];
    const els = {};
    const el = (id) => (els[id] ||= {
        id, textContent: '', hidden: false, style: {},
        classList: { add: () => {}, remove: () => {}, contains: () => false },
    });
    const ctx = {
        _recipeUseContext: { targetQty: 200, targetUnit: 'g' },
        _recipeUseNormalUnit: 'g',
        _recipeUseConfMode: null,
        currentProduct: { name: 'Rice' },
        _scaleDensityForProduct: () => 1,
        _scaleCueUpdate: (key, zone, closeness, value) => levels.push({ key, zone, closeness, value }),
        _scaleCueReset: () => {},
        document: { getElementById: (id) => el(id) },
        t: (k) => k,
    };
    runInNewContext([
        extract(appSrc, '_fmtRecipeUseQty'),
        extract(appSrc, '_recipeScaleBands'),
        extract(appSrc, '_scaleCueCloseness'),
        extract(appSrc, '_recipeUseMsgAmount'),
        extract(appSrc, '_recipeUseLiveUpdate'),
        extract(appSrc, '_updateRecipeUseScaleCompare'),
    ].join('\n'), ctx);

    const unstable = (v) => ({ value: v, unit: 'g', stable: false });
    ctx._recipeUseLiveUpdate(unstable(10));    // first reading of the weighing: baseline
    ctx._recipeUseLiveUpdate(unstable(180));   // near (the approach band is 15 % = 30 g)
    ctx._recipeUseLiveUpdate(unstable(200));   // reached
    assert.deepEqual(levels.map((l) => l.zone), ['far', 'near', 'ok'], 'the cue hears unstable readings too');
    assert.equal(levels[0].closeness, 0, 'far from the dose closeness is 0');
    assert.ok(levels[1].closeness > 0.40 && levels[1].closeness < 0.44,
        'approaching, the closeness grows as the dose goes in');
    assert.equal(levels[2].closeness, 1, 'on target closeness is 1');
    assert.deepEqual(levels.map((l) => l.value), [10, 180, 200], 'the reading travels with the cue');
    assert.equal(el('ruse-scale-now').textContent, '200', 'the X / Y box follows the pour');
}

// ── 4. the settings page reads the switch before the server merge uses it ─────────────────
// The scale controls used to be declared AFTER the `try` that repopulates the page from the
// server answer: a `const` in its temporal dead zone threw inside the `try`, the `catch`
// swallowed it and the whole re-population block was skipped. They live above it now.
{
    const loadSettings = extract(appSrc, 'loadSettingsUI');
    assert.equal((loadSettings.match(/const scaleEnabledUiEl/g) || []).length, 1, 'scaleEnabledUiEl is declared once');
    assert.equal((loadSettings.match(/const scaleUrlUiEl/g) || []).length, 1, 'scaleUrlUiEl is declared once');
    const decl = loadSettings.indexOf('const scaleEnabledUiEl');
    const merge = loadSettings.indexOf('Load server-side settings as primary source');
    assert.ok(decl !== -1 && merge !== -1 && decl < merge,
        'the scale controls are declared before the server-merge block reads them (no TDZ)');
}

console.log('Scale quantity cues: all checks hold');
