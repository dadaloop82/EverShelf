// node scripts/check-mealie-catalog-i18n.mjs — no browser or network needed.
//
// Reported: «il ricettario Mealie è inutilizzabile, tutto in inglese, non si capisce cosa
// bisogna fare… è scritto "1 away" ma non si capisce a cosa serve». The Mealie catalogue and
// recipe sheet painted their own UI with hardcoded English and `tr('key', 'fallback')` calls
// whose keys were missing from all six locales, and the catalogue opened on the «cookable»
// filter — an empty list for every pantry that could not cover a whole dish.
//
// This locks: no `tr()` fallback helper left (keys are literal `root.t('key')` calls the i18n
// audit reads), every key used exists in it/en/de/fr/es/zh, the catalogue opens on the whole
// library, and the recipes entry card is translated.
import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';

const files = ['assets/js/recipes/catalog.js', 'assets/js/recipes/detail.js'];
const locales = ['it', 'en', 'de', 'fr', 'es', 'zh', 'pt'];
const translations = {};
for (const lang of locales) {
    translations[lang] = JSON.parse(readFileSync(new URL(`../translations/${lang}.json`, import.meta.url), 'utf8'));
}
const lookup = (obj, key) => key.split('.').reduce(
    (cur, part) => (cur && typeof cur === 'object' && part in cur ? cur[part] : undefined),
    obj
);

const hardcodedTr = /(^|[^A-Za-z0-9_$])tr\s*\(/m;
for (const file of files) {
    const src = readFileSync(new URL(`../${file}`, import.meta.url), 'utf8');
    assert.equal(hardcodedTr.test(src), false,
        `${file}: a tr(key, fallback) helper is invisible to the i18n audit — use root.t('key')`);
    const keys = new Set();
    for (const m of src.matchAll(/root\.t\(\s*'([^']+)'/g)) {
        keys.add(m[1]);
    }
    assert.ok(keys.size >= 20, `${file}: expected the UI strings to go through root.t()`);
    for (const key of keys) {
        for (const lang of locales) {
            const value = lookup(translations[lang], key);
            assert.ok(typeof value === 'string' && value.length > 0,
                `${lang}: missing translation for ${key} (used in ${file})`);
        }
    }
}

const catalog = readFileSync(new URL('../assets/js/recipes/catalog.js', import.meta.url), 'utf8');
assert.match(catalog, /coverage: 'all',/, 'the catalogue opens on the whole library (sorted by best match)');

const html = readFileSync(new URL('../index.html', import.meta.url), 'utf8');
assert.match(html, /id="recipe-mealie-entry"[\s\S]{0,400}data-i18n="recipes\.mealie_entry_sub"/,
    'the recipes entry card subtitle is translated');

const audit = readFileSync(new URL('./i18n-audit.py', import.meta.url), 'utf8');
assert.match(audit, /assets\/js\/recipes/, 'the i18n audit reads the recipes modules');

console.log('Mealie catalogue i18n: all checks hold');
