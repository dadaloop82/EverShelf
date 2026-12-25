// node scripts/check-add-location.mjs — no browser or network needed.
//
// Reported: «se aggiungo un prodotto ma non seleziono dove lo metto mi dice che non esiste più».
// The household deleted the built-in `dispensa` and renamed its custom place «Dispensa cucina»;
// the AI shelf-life hint answered the WORD «dispensa», `resolveLocationKey()` invented the slug
// `custom_dispensa`, no button of the picker lit up and `inventory_add` answered
// `error.invalid_location` («Quel posto non esiste più» — read as «this product is gone»).
//
// Three contracts locked here:
//   1. a suggestion (AI hint / place history) resolves to a place the picker OFFERS;
//   2. `submitAdd()` refuses to write with nothing chosen, blinks the row and says so;
//   3. the message and the CSS pulse exist, in every locale.
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const appSrc = readFileSync(new URL('../assets/js/app.js', import.meta.url), 'utf8');
const cssSrc = readFileSync(new URL('../assets/css/style.css', import.meta.url), 'utf8');
const locales = ['it', 'en', 'de', 'fr', 'es', 'zh', 'pt'];
const trans = Object.fromEntries(locales.map(l => [l, JSON.parse(readFileSync(new URL(`../translations/${l}.json`, import.meta.url), 'utf8'))]));

function extract(src, name) {
    const start = src.search(new RegExp('^(async )?function ' + name + '\\(', 'm'));
    assert.notEqual(start, -1, name);
    return src.slice(start, src.indexOf('\n}', start) + 2);
}

// ── 1. The place a suggestion lands on ─────────────────────────────────────────
const ctx = {
    LEGACY_LOCATION_ALIASES: { altro: 'dispensa' },
    // The household of the report: built-in pantry deleted, custom «Dispensa cucina», a cabinet.
    LOCATIONS: {
        frigo: { icon: '🧊', label: 'Frigo' },
        freezer: { icon: '❄️', label: 'Freezer' },
        custom_dispensa_cucina: { icon: '📦', label: 'Dispensa cucina' },
        custom_armadietto_farmaci: { icon: '💊', label: 'Armadietto Farmaci' },
    },
    getSettings: () => ({
        medical_locations: ['Armadietto Farmaci'],
        custom_locations: ['Dispensa cucina', 'Armadietto Farmaci'],
    }),
};
for (const fn of ['normalizeLocationKey', 'slugifyCustomLocation', 'resolveLocationKey', '_medLocationKey',
    '_medicalLocationKeys', 'isMedicalLocation', 'storageKindOfLocation', '_existingLocationFor']) {
    runInNewContext(extract(appSrc, fn), ctx);
}

// The hazard itself: a word it does not know becomes an invented slug.
assert.equal(ctx.resolveLocationKey('dispensa'), 'custom_dispensa',
    'resolveLocationKey invents a slug for a place that no longer exists');

// …and the resolver every suggestion must use answers a place the picker offers.
assert.equal(ctx._existingLocationFor('dispensa'), 'custom_dispensa_cucina');
assert.equal(ctx._existingLocationFor('in dispensa'), 'custom_dispensa_cucina');
assert.equal(ctx._existingLocationFor('Dispensa cucina'), 'custom_dispensa_cucina');
assert.equal(ctx._existingLocationFor('freezer'), 'freezer');
assert.equal(ctx._existingLocationFor('congelatore'), 'freezer');
assert.equal(ctx._existingLocationFor('cantina'), 'custom_dispensa_cucina', 'unknown word → same KIND of place');
assert.equal(ctx._existingLocationFor('dispensa', true), 'custom_armadietto_farmaci', 'a medicine goes to the cabinet');
for (const word of ['dispensa', 'frigo', 'freezer', 'congelatore', 'cantina', 'ripiano', 'boh']) {
    const key = ctx._existingLocationFor(word);
    assert.ok(ctx.LOCATIONS[key], `«${word}» → ${key} must be a place the picker can light up`);
}

// The two writers that move the place must go through it (never the slug inventor).
const hint = extract(appSrc, '_applyAIProductHint');
assert.match(hint, /_existingLocationFor\(data\.location, _isMedicalRow\(currentProduct\)\)/);
assert.doesNotMatch(hint, /resolveLocationKey\(data\.location\)/);
const history = extract(appSrc, '_fetchExpiryHistoryAndUpdate');
assert.match(history, /_existingLocationFor\(data\.preferred_location, _isMedicalRow\(currentProduct\)\)/);
assert.doesNotMatch(history, /resolveLocationKey\(data\.preferred_location\)/);

// ── 2. submitAdd refuses to write with nothing chosen ───────────────────────────
const submit = extract(appSrc, 'submitAdd');
assert.match(submit, /locBtns\.some\(b => b\.classList\.contains\('active'\) && b\.dataset\.loc === locValue\)/,
    'an active button must carry the value that is about to be written');
assert.match(submit, /showToast\(t\('add\.location_required'\), 'error', 5000\)/);
assert.match(submit, /_blinkAddLocation\(\)/);
assert.match(submit, /if \(result && result\.error_key === 'error\.invalid_location'\) _blinkAddLocation\(\)/);
assert.match(extract(appSrc, '_blinkAddLocation'), /classList\.add\('loc-required'\)/);
// Tapping a place answers the question: the pulse stops.
assert.match(extract(appSrc, 'selectLocation'), /classList\.remove\('loc-required'\)/);
// A bare `t()` call, so scripts/i18n-audit.py can see the key.
assert.match(appSrc, /t\('add\.location_required'\)/);

// ── 3. The pulse and the sentence exist everywhere ─────────────────────────────
assert.match(cssSrc, /@keyframes locRequiredPulse/);
assert.match(cssSrc, /\.form-group\.loc-required\s*\{[^}]*animation: locRequiredPulse/);
const en = trans.en?.add?.location_required;
assert.ok(typeof en === 'string' && en.trim().length > 0, 'add.location_required missing in en');
for (const l of locales) {
    const value = trans[l]?.add?.location_required;
    assert.ok(typeof value === 'string' && value.trim().length > 0, `add.location_required missing in ${l}`);
    if (l !== 'en') assert.notEqual(value, en, `add.location_required is still English in ${l}`);
}

console.log('✓ check-add-location: suggestions land on a real place, an empty picker is refused and blinks (7 locales)');
