// node scripts/check-scan-lookup-steps.mjs — no camera, browser or network needed.
//
// The status line says which step the household is waiting on (local catalogue → online
// catalogues → AI → older copy), and the steps must be the server's (`stage=`), one request
// each, stopping at the first answer. This locks that contract without a browser.
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const src = readFileSync(new URL('../assets/js/app.js', import.meta.url), 'utf8');
const names = ['_barcodeCacheKey', '_resolveBarcodeLookup'];
const functions = names.map(name => {
    const start = src.search(new RegExp('^(async )?function ' + name + '\\(', 'm'));
    assert.notEqual(start, -1, name);
    return src.slice(start, src.indexOf('\n}', start) + 2);
});

const noop = () => {};
let calls = [];
let script = () => ({ found: false });

const ctx = {
    AbortController, clearTimeout, setTimeout, _BARCODE_LOOKUP_TIMEOUT_MS: 30000,
    _barcodeSessionCache: new Map(), _barcodePersistGet: () => null,
    _barcodePersistSet: noop, _offlineMode: false, _networkFailCount: 0,
    _apiFetchJson: (action, params) => {
        assert.equal(action, 'resolve_barcode');
        calls.push(params.stage);
        return Promise.resolve(script(params));
    }
};
runInNewContext(functions.join('\n'), ctx);

const stagesOf = (op) => op.stages;
const run = async (code, answers) => {
    calls = [];
    const op = { code, stages: [], onStage: s => op.stages.push(s) };
    ctx._scanLookup = op;                       // the scan page's slot, as the app has it
    script = (params) => answers[params.stage] || { found: false, source: 'none' };
    const result = await ctx._resolveBarcodeLookup(code, op);
    return { calls: [...calls], stages: stagesOf(op), result };
};

// 1. The household's own product answers at once: one request, one label.
let r = await run('8001405015608', { local: { found: true, source: 'local', product: { id: 1 } } });
assert.deepEqual(r.calls, ['local']);
assert.deepEqual(r.stages, ['local']);
assert.equal(r.result.product.id, 1);

// 2. Not here, but a live catalogue knows it: the label moves on, nothing else is asked.
r = await run('8017596128997', {
    local: { found: false, source: 'none', stage: 'local', ai_fallback: true },
    online: { found: true, source: 'openfoodfacts', product: { name: 'Tarallini' } }
});
assert.deepEqual(r.calls, ['local', 'online']);
assert.deepEqual(r.stages, ['local', 'online']);

// 3. The household turned the AI on: the model is the third question, and only then.
r = await run('7002095020140', {
    local: { found: false, source: 'none', stage: 'local', ai_fallback: true },
    online: { found: false, source: 'none', stage: 'online' },
    ai: { found: true, source: 'gemini', product: { name: 'X' } }
});
assert.deepEqual(r.calls, ['local', 'online', 'ai']);
assert.deepEqual(r.stages, ['local', 'online', 'ai']);

// 4. Nobody knows it: the last step hands back the older copy (or records the miss).
r = await run('8030582016542', {
    local: { found: false, source: 'none', stage: 'local', ai_fallback: true },
    online: { found: false, source: 'none', stage: 'online' },
    ai: { found: false, source: 'none', stage: 'ai' },
    fallback: { found: false, source: 'none' }
});
assert.deepEqual(r.calls, ['local', 'online', 'ai', 'fallback']);
assert.equal(r.stages.includes('local'), true);

// 5. AI switched off: the step is skipped, not invented.
r = await run('8014741936476', {
    local: { found: false, source: 'none', stage: 'local', ai_fallback: false },
    online: { found: false, source: 'none', stage: 'online' },
    fallback: { found: true, source: 'openfoodfacts_it_old', product: { name: 'Vecchio' } }
});
assert.deepEqual(r.calls, ['local', 'online', 'fallback']);
assert.equal(r.stages.includes('ai'), false);
assert.equal(r.result.product.name, 'Vecchio');

// 6. An in-store number (200…) and the offline mirror have nothing to ask the world for.
r = await run('2000000000015', { local: { found: false, source: 'none', stage: 'local', ai_fallback: false } });
assert.deepEqual(r.calls, ['local']);
r = await run('2000000000016', { local: { found: false, source: 'offline' } });
assert.deepEqual(r.calls, ['local']);

// 7. A hit is remembered for this device; a miss is not.
ctx._barcodeSessionCache.clear();
let persisted = [];
ctx._barcodePersistSet = key => persisted.push(key);
await run('8001405015608', { local: { found: true, source: 'local', product: { id: 1 } } });
assert.deepEqual([...ctx._barcodeSessionCache.keys()], ['8001405015608']);
assert.deepEqual(persisted, ['8001405015608']);

console.log('Scan lookup step checks passed.');
