// node scripts/check-shelfy-empty-pantry.mjs — no browser or network needed.
//
// A fresh install has an empty pantry, and with an empty pantry EVERY SHELFY command used to
// answer «il comando non è andato a buon fine» and stop there: «non ho capito: mela non è in
// dispensa, riprova con il nome esatto» is advice nobody can follow on a shelf with nothing
// on it. v2.7.0 gives the failure card the one door that makes sense — «➕ Aggiungi «mela»
// alla dispensa», opening the article form with the name already in it — and says «la
// dispensa è ancora vuota» when that is the truth.
//
// This check pins the contract:
//   1. the card shows the add button only when the sentence named a missing product;
//   2. «Aggiungi il latte» for an article nobody has offers «crea nuovo «latte»» instead of
//      a dead end, and the sheet stays open and SAYS it;
//   3. an empty pantry names itself as such;
//   4. the new sentences exist in all seven locales.
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const appSrc = readFileSync(new URL('../assets/js/app.js', import.meta.url), 'utf8');
const html = readFileSync(new URL('../index.html', import.meta.url), 'utf8');

function extract(src, name) {
    const start = src.search(new RegExp('^(async )?function ' + name + '\\(', 'm'));
    assert.notEqual(start, -1, name);
    return src.slice(start, src.indexOf('\n}', start) + 2);
}

// 1. The add door exists in the sheet, hidden until a name arrives.
assert.match(html, /id="capture-fallback-add"[^>]*\bhidden\b/, 'the add button starts hidden');
assert.match(html, /id="capture-fallback-add"[\s\S]{0,200}id="capture-fallback-add-text"/, 'the button carries its own text node');

// 2. `_captureNotUnderstood()` hands the missing name to the card for the two reasons only.
{
    const fnSrc = extract(appSrc, '_captureNotUnderstood');
    assert.match(fnSrc, /messageKey === 'capture\.no_product' \|\| messageKey === 'capture\.empty_pantry'/,
        'only the "missing product" reasons offer the add door');
    assert.match(fnSrc, /addName:/, 'the name travels to the card');
}
{
    const fnSrc = extract(appSrc, '_captureShowFallback');
    assert.match(fnSrc, /const addBtn = document\.getElementById\('capture-fallback-add'\)/);
    assert.match(fnSrc, /if \(addBtn\) addBtn\.hidden = !addName;/, 'no name → no button');
    assert.match(fnSrc, /t\('capture\.add_missing', \{ name: addName \}\)/, 'the label carries the name');
}

// A harness for `_captureShowFallback`: the card's doors and the element registry.
function fallbackHarness({ agent = false, recognizer = true } = {}) {
    const el = (id) => ({ id, hidden: true, textContent: '', html: '' });
    const nodes = {
        'capture-understood': el('capture-understood'),
        'capture-transcript': Object.assign(el('capture-transcript'), { textContent: 'ho usato una mela' }),
        'capture-fallback-lead': el('capture-fallback-lead'),
        'capture-fallback': el('capture-fallback'),
        'capture-fallback-add': el('capture-fallback-add'),
        'capture-fallback-add-text': el('capture-fallback-add-text'),
    };
    const queries = {
        '#capture-fallback .capture-fallback-chat': el('chat'),
        '#capture-fallback .capture-fallback-retry': el('retry'),
    };
    const ctx = {
        _chatAgentAvailable: () => agent,
        _captureRecognizerCtor: () => (recognizer ? function R() {} : null),
        _captureShowChoices: () => {},
        _captureStatusText: () => {},
        _captureFailureText: () => 'failed',
        t: (key, params) => `${key}:${(params && params.name) || ''}`,
        document: {
            getElementById: (id) => nodes[id] || null,
            querySelector: (sel) => queries[sel] || null,
        },
    };
    runInNewContext(extract(appSrc, '_captureShowFallback'), ctx);
    return { ctx, nodes, queries };
}

{
    // No product named: the add door stays out of the way.
    const { ctx, nodes } = fallbackHarness();
    ctx._captureShowFallback('not_understood', { keepStatus: true, reason: 'capture.not_understood' });
    assert.equal(nodes['capture-fallback-add'].hidden, true, 'nothing missing → no add button');
    assert.equal(nodes['capture-fallback'].hidden, false, 'the card is on screen');
}
{
    // A product the pantry does not have: the door is there, labelled with the name.
    const { ctx, nodes } = fallbackHarness();
    ctx._captureShowFallback('not_understood', { keepStatus: true, reason: 'capture.no_product', addName: 'mela' });
    assert.equal(nodes['capture-fallback-add'].hidden, false, 'a missing product → the add button');
    assert.equal(nodes['capture-fallback-add-text'].textContent, 'capture.add_missing:mela');
}

// 3. «Aggiungi il latte» on a pantry that never had it: the sheet stays and offers creation.
{
    const fnSrc = extract(appSrc, '_shelfyOpenAdd');
    assert.match(fnSrc, /_shelfyShowAddChoices\(\[\], name, true\)/, 'no match → the create card, not a dead end');
    assert.doesNotMatch(fnSrc, /_captureNotUnderstood\('capture\.no_product'/, 'the add intent does not end in no_product');
    const showSrc = extract(appSrc, '_shelfyShowAddChoices');
    assert.match(showSrc, /capture\.add_not_found/, 'it says it did not find the product');
}

// 4. An empty pantry is named as such, and the emptiness probe exists.
{
    const submitSrc = extract(appSrc, '_captureSubmit');
    assert.match(submitSrc, /capture\.empty_pantry/, 'an empty pantry says so');
    assert.match(appSrc, /async function _capturePantryIsEmpty\(/, 'the emptiness probe exists');
}

// 5. Every locale carries the three new sentences.
const KEYS = ['add_missing', 'empty_pantry', 'add_not_found'];
for (const lang of ['it', 'en', 'de', 'fr', 'es', 'zh', 'pt']) {
    const doc = JSON.parse(readFileSync(new URL(`../translations/${lang}.json`, import.meta.url), 'utf8'));
    for (const key of KEYS) {
        assert.ok(doc.capture && doc.capture[key], `${lang}: capture.${key} missing`);
    }
}

console.log('PASS — SHELFY says why, and opens the door (empty pantry, v2.7.0)');

