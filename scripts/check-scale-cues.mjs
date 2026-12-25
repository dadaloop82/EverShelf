// node scripts/check-scale-cues.mjs — no browser, scale or network needed.
//
// While weighing a recipe ingredient the scale compare now SOUNDS three moments —
// approaching the dose, reached, exceeded — with soft WebAudio notes, and the switch that
// turns them off is the server setting SCALE_CUES_ENABLED (Settings → Bilancia): a cue that
// was switched off stays off after a reload. This locks:
//   1. the zone ladder: only forward steps sound, a band plays once, the cleared plate resets
//      it, taking food off is silent and a jittery reading is debounced then retried;
//   2. the zones `_updateRecipeUseScaleCompare()` computes (far / near / ok / over) and the
//      stability bar pace: twice as slow when the reading is far below the target or over
//      the tolerance;
//   3. the wiring: control, env key, payload, six locales;
//   4. the cue follows every reading (not only a settled one), is loud enough to hear and
//      can be tested from Settings → Bilancia («Prova i suoni»).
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

// ── 1. the zone ladder ────────────────────────────────────────────────────────────────────
function makeCueContext(opts = {}) {
    const played = [];
    const ctx = {
        _scaleCueState: { key: '', zone: 'far', played: {}, lastAt: 0 },
        _scaleCuePlay: (kind) => played.push(kind),
        getSettings: () => ({ scale_cues_enabled: opts.enabled !== false }),
        Date: { now: () => ctx._now },
        _now: 100000,
    };
    runInNewContext(
        [
            extract(appSrc, '_scaleCuesEnabled'),
            extract(appSrc, '_scaleCueReset'),
            extract(appSrc, '_scaleCueUpdate'),
        ].join('\n'),
        ctx
    );
    return { ctx, played };
}

{
    const { ctx, played } = makeCueContext();
    ctx._scaleCueUpdate('200|g', 'far');          // baseline reading: silent
    assert.deepEqual(played, [], 'the baseline reading never sounds');
    ctx._scaleCueUpdate('200|g', 'near');         // approaching
    assert.deepEqual(played, ['near'], 'approaching sounds once');
    ctx._scaleCueUpdate('200|g', 'near');
    assert.deepEqual(played, ['near'], 'the same band does not repeat');
    ctx._now += 600;
    ctx._scaleCueUpdate('200|g', 'ok');           // reached
    assert.deepEqual(played, ['near', 'reached'], 'reached sounds');
    ctx._now += 600;
    ctx._scaleCueUpdate('200|g', 'over');         // exceeded
    assert.deepEqual(played, ['near', 'reached', 'over'], 'exceeded sounds');
    ctx._now += 600;
    ctx._scaleCueUpdate('200|g', 'ok');           // took some off: backward, silent
    ctx._scaleCueUpdate('200|g', 'near');
    assert.deepEqual(played, ['near', 'reached', 'over'], 'taking food back off is silent');
    ctx._scaleCueUpdate('200|g', 'far');          // flat plate again: the ladder resets
    ctx._now += 600;
    ctx._scaleCueUpdate('200|g', 'near');
    assert.deepEqual(played, ['near', 'reached', 'over', 'near'], 'the cleared plate starts a new ladder');

    // Debounce: a forward step inside 500 ms is swallowed and retried by the next reading.
    const before = played.length;
    ctx._scaleCueUpdate('200|g', 'ok');
    assert.equal(played.length, before, 'a step 0 ms after the previous cue is debounced');
    ctx._now += 600;
    ctx._scaleCueUpdate('200|g', 'ok');
    assert.equal(played.length, before + 1, 'the next reading still plays the deferred cue');
    assert.equal(played[played.length - 1], 'reached');

    // A new target (the key) starts from its own baseline: silent.
    const beforeKey = played.length;
    ctx._scaleCueUpdate('100|g', 'near');
    assert.equal(played.length, beforeKey, 'a new target takes its first reading silently');
}

// Switched off: nothing sounds, and the switch being off is the only thing that matters.
{
    const { ctx, played } = makeCueContext({ enabled: false });
    ctx._scaleCueUpdate('200|g', 'far');
    ctx._now += 600; ctx._scaleCueUpdate('200|g', 'near');
    ctx._now += 600; ctx._scaleCueUpdate('200|g', 'ok');
    ctx._now += 600; ctx._scaleCueUpdate('200|g', 'over');
    assert.deepEqual(played, [], 'a switched-off cue stays silent through every band');
}

// ── 2. the zones the compare computes ─────────────────────────────────────────────────────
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
        _scaleCueUpdate: (key, zone) => cues.push([key, zone]),
        _scaleCueReset: () => resets.push(1),
        document: { getElementById: (id) => el(id) },
        t: (k) => k,
    };
    runInNewContext(
        [
            extract(appSrc, '_fmtRecipeUseQty'),
            extract(appSrc, '_recipeScaleBands'),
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
    assert.deepEqual(cues, [
        ['200|g', 'far'], ['200|g', 'near'], ['200|g', 'ok'], ['200|g', 'over'],
    ]);
    assert.equal(resets.length, 1, 'a null reading resets the cue ladder');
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
assert.match(appSrc, /_scaleCueUpdate\(`\$\{target\}\|\$\{unit\}`, cueZone\);/, 'the compare feeds the cue ladder');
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

for (const lang of ['it', 'en', 'de', 'fr', 'es', 'zh', 'pt']) {
    const tr = JSON.parse(readFileSync(new URL(`../translations/${lang}.json`, import.meta.url), 'utf8'));
    const sc = tr?.settings?.scale || {};
    assert.ok(typeof sc.cues_enabled === 'string' && sc.cues_enabled.length > 3, `${lang}: settings.scale.cues_enabled`);
    assert.ok(typeof sc.cues_hint === 'string' && sc.cues_hint.length > 20, `${lang}: settings.scale.cues_hint`);
    assert.ok(typeof sc.cues_test === 'string' && sc.cues_test.length > 3, `${lang}: settings.scale.cues_test`);
    assert.ok(typeof sc.cues_test_hint === 'string' && sc.cues_test_hint.length > 20, `${lang}: settings.scale.cues_test_hint`);
}

// ── 3b. the cue follows the POUR, not only the settled reading ────────────────────────────
// The recipe-use sheet used to hear only a stable message, so the X / Y box froze while the
// food went in and the «approaching» note came seconds late — or never, on a scale that
// reports `stable` rarely. The live half (compare + hint + cue ladder) now runs on EVERY
// reading; the auto-fill (input value, stability bar, auto-confirm) still needs a stable one.
{
    const handler = extract(appSrc, '_scaleOnMessage');
    assert.match(handler,
        /if \(liveMsg\.stable\) _scaleAutoFillRecipeUse\(liveMsg\);\s*\n\s*else _recipeUseLiveUpdate\(liveMsg\);/,
        'an unstable reading still updates the compare and the cue ladder');
    assert.equal((handler.match(/_recipeUseLiveUpdate\(/g) || []).length, 1,
        'the message handler calls the live half in one place');

    const live = extract(appSrc, '_recipeUseLiveUpdate');
    assert.match(live, /_updateRecipeUseScaleCompare\(amount\.val\)/, 'the live half feeds the compare');
    assert.match(live, /return amount;/, 'the live half hands the amount to the auto-fill');
    assert.match(extract(appSrc, '_scaleAutoFillRecipeUse'), /const live = _recipeUseLiveUpdate\(msg\);/,
        'the auto-fill shares the live half: one conversion, one box, one cue ladder');
    assert.match(extract(appSrc, '_recipeUseMsgAmount'), /return \{ val, unit, grams, srcUnit, hintExtra \};/,
        'the conversion answers the amount, its unit and the grams it came from');
}

// ── 3c. the cues are AUDIBLE and the household can test them ──────────────────────────────
// 0.05 peak gain for 80 ms was inaudible over a running tap: the notes now sit at 0.10-0.12
// and hold 0.12-0.20 s. Settings → Bilancia → «Prova i suoni» plays the three cues from a
// real tap, which is also the user gesture that unlocks the AudioContext: silence during the
// test is the device (volume, iPhone side switch), not the app.
{
    const pattern = extract(appSrc, '_scaleCuePlay').match(/const pattern =[\s\S]*?\n\s*const play/);
    assert.ok(pattern, 'the cue patterns are declared');
    const notes = [...pattern[0].matchAll(/\[\s*([\d.]+),\s*([\d.]+),\s*([\d.]+),\s*([\d.]+)\s*\]/g)]
        .map((m) => ({ duration: parseFloat(m[2]), gain: parseFloat(m[4]) }));
    assert.ok(notes.length >= 5, 'near / reached / over have their notes');
    for (const n of notes) {
        assert.ok(n.gain >= 0.09, `a cue note at gain ${n.gain} is back in inaudible territory`);
        assert.ok(n.duration >= 0.10, `a cue note of ${n.duration}s is too short to hear`);
    }

    const test = extract(appSrc, 'testScaleCues');
    assert.match(test, /_ensureAudioUnlocked\(\)/, 'the test tap unlocks the AudioContext');
    assert.match(test, /_scaleCuePlay\(kind\)/, 'the test plays the real cues, not a copy');
    assert.match(test, /settings\.scale\.cues_test_hint/, 'the test says what silence means');

    assert.match(html, /id="btn-scale-cues-test"/, 'the test button exists in Settings → Bilancia');
    assert.match(html, /onclick="testScaleCues\(\)"/);
    assert.match(html, /data-i18n="settings\.scale\.cues_test"/);
    assert.match(html, /id="scale-cues-test-status"/);
}

// ── 3d. behaviour: an UNSTABLE reading walks the ladder and sounds ───────────────────────
// The whole point of the live half: the food is still going in, the scale says `stable:false`,
// and «approaching» must still be heard — the auto-fill can wait for the settle, the ear cannot.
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
        _scaleCueUpdate: (key, zone) => levels.push(zone),
        _scaleCueReset: () => {},
        document: { getElementById: (id) => el(id) },
        t: (k) => k,
    };
    runInNewContext([
        extract(appSrc, '_fmtRecipeUseQty'),
        extract(appSrc, '_recipeScaleBands'),
        extract(appSrc, '_recipeUseMsgAmount'),
        extract(appSrc, '_recipeUseLiveUpdate'),
        extract(appSrc, '_updateRecipeUseScaleCompare'),
    ].join('\n'), ctx);

    const unstable = (v) => ({ value: v, unit: 'g', stable: false });
    ctx._recipeUseLiveUpdate(unstable(10));    // first reading of the weighing: baseline
    ctx._recipeUseLiveUpdate(unstable(180));   // near (the approach band is 15 % = 30 g)
    ctx._recipeUseLiveUpdate(unstable(200));   // reached
    assert.deepEqual(levels, ['far', 'near', 'ok'], 'the ladder sounds on unstable readings too');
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
