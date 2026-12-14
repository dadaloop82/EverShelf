// node scripts/check-audit-scan.mjs — no camera, browser or network needed.
//
// The stocktake's barcode mode calls the app's shared resolver (`_resolveBarcodeLookup`) WITHOUT
// an `op` — `op` is the scan page's cancellable lookup slot. That call used to crash on
// `op.controller` and be dropped by the `_scanLookup !== op` guard, so every code the stocktake
// scanned that was not already in this device's resolve table answered "non riconosciuto" (and
// only "worked" after the home scanner had cached the code). Regression from the cancellable
// lookup change. This locks: the audit path resolves a fresh code, a cache hit asks nothing, a
// superseded scan lookup is still dropped, the stocktake still opens the row card, and
// `_auditAssignPick` remembers a PRODUCT (`id` = the article), never the inventory row.
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const appSrc = readFileSync(new URL('../assets/js/app.js', import.meta.url), 'utf8');
const auditSrc = readFileSync(new URL('../assets/js/audit.js', import.meta.url), 'utf8');

function extract(src, names) {
    return names.map(name => {
        const start = src.search(new RegExp('^(async )?function ' + name + '\\(', 'm'));
        assert.notEqual(start, -1, name);
        return src.slice(start, src.indexOf('\n}', start) + 2);
    });
}

const noop = () => {};
const calls = [];
const persisted = [];
const cards = [];
const assigns = [];
const remembered = [];

let reply = { found: true, source: 'local', product: { id: 42, name: 'Latte' } };
let persistedHit = null;

const ctx = {
    AbortController, AbortSignal, clearTimeout, setTimeout,
    navigator: {},
    // resolve table (app.js)
    _barcodeSessionCache: new Map(),
    _scanLookup: null,
    _BARCODE_PERSIST_MAX: 500,
    _BARCODE_LOOKUP_TIMEOUT_MS: 30000,
    _barcodePersistGet: key => persistedHit && persistedHit.key === key ? persistedHit.result : null,
    _barcodePersistSet: key => persisted.push(key),
    _apiFetchJson: async (action, params, method, body, headers, timeout, controller) => {
        calls.push({ action, params, controller });
        return reply;
    },
    // stocktake state (audit.js)
    _auditScanGen: 0, _auditScanTimer: 0, _auditScanActive: true,
    _auditScanStatus: noop,
    _auditScanStop: () => { ctx._auditScanActive = false; },
    _auditScanCard: row => cards.push(row),
    _auditAssignView: (code, name) => assigns.push({ code, name }),
    _auditItems: () => [{ id: 7, product_id: 42, name: 'Latte', brand: 'Parmalat', location: 'dispensa', quantity: 1, unit: 'l' }],
    _auditScopeKey: () => 'dispensa',
    normalizeLocationKey: v => String(v || '').toLowerCase(),
    _auditFold: s => String(s || '').toLowerCase().trim(),
    t: k => k,
    showToast: noop,
    api: async () => ({ success: true }),
    _auditPendingCode: '',
    _barcodeRememberProduct: (code, product) => remembered.push({ code, product }),
    remoteLog: noop
};

runInNewContext([
    ...extract(appSrc, ['_barcodeCacheKey', '_resolveBarcodeLookup']),
    ...extract(auditSrc, ['_auditScanHit', '_auditRowForProduct', '_auditAssignPick'])
].join('\n'), ctx);

// 1. The stocktake's lookup: no `op` — the server answers, and the hit is cached.
const fresh = await ctx._resolveBarcodeLookup('8012345678901');
assert.equal(fresh.found, true);
assert.equal(calls.length, 1, 'one resolve request for a fresh code');
assert.equal(calls[0].action, 'resolve_barcode');
assert.equal(calls[0].params.barcode, '8012345678901');
assert.equal(calls[0].controller, null, 'a lookup without an op carries no abort controller');
assert.ok(ctx._barcodeSessionCache.has('8012345678901'));
assert.deepEqual(persisted, ['8012345678901']);

// 2. A cached hit answers without a request, and a persisted hit is adopted.
const again = await ctx._resolveBarcodeLookup('8012345678901');
assert.equal(again.product.id, 42);
assert.equal(calls.length, 1, 'a cached hit asks the server nothing');
persistedHit = { key: '8012345678909', result: { found: true, source: 'local', product: { id: 43, name: 'Pane' } } };
const fromStore = await ctx._resolveBarcodeLookup('8012345678909');
assert.equal(fromStore.product.id, 43);
assert.equal(calls.length, 1, 'a persisted hit asks the server nothing');

// 3. The scan page's cancellable slot is unchanged: a superseded op is dropped and caches nothing.
const staleOp = { controller: new AbortController() };
ctx._scanLookup = null;
const stale = await ctx._resolveBarcodeLookup('8012345678902', staleOp);
assert.equal(stale, null, 'a superseded scan lookup is still dropped');
assert.equal(ctx._barcodeSessionCache.has('8012345678902'), false, 'a dropped lookup caches nothing');
const liveOp = { controller: new AbortController() };
ctx._scanLookup = liveOp;
const live = await ctx._resolveBarcodeLookup('8012345678903', liveOp);
assert.equal(live.found, true);
assert.ok(ctx._barcodeSessionCache.has('8012345678903'));

// 4. The stocktake scan opens the row card of the article the code names — no assign picker.
ctx._auditScanActive = true;
ctx._auditScanGen = 0;
await ctx._auditScanHit('8012345678904');
assert.equal(cards.length, 1, 'the scan opens one card');
assert.equal(cards[0].id, 7, "the card is the product's pantry row");
assert.equal(assigns.length, 0, 'a known code never lands on the assign picker');

// 5. A code only an external catalogue names arrives with its name in the picker; an unknown one
//    has none.
reply = { found: true, source: 'external', product: { name: 'Biscotti al latte', brand: 'X' } };
ctx._auditScanActive = true;
await ctx._auditScanHit('8012345678905');
assert.deepEqual(assigns[0], { code: '8012345678905', name: 'Biscotti al latte' });
reply = { found: false, source: 'none' };
ctx._auditScanActive = true;
await ctx._auditScanHit('8012345678906');
assert.deepEqual(assigns[1], { code: '8012345678906', name: '' });

// 6. Associating a code remembers the ARTICLE, never the inventory row it was picked from.
ctx._auditPendingCode = '8012345678907';
await ctx._auditAssignPick(7);
assert.equal(remembered.length, 1);
assert.equal(remembered[0].code, '8012345678907');
assert.equal(remembered[0].product.id, 42, 'the remembered payload carries the product id, not the row id');
assert.equal(remembered[0].product.name, 'Latte');

// 7. The remember helper normalises an inventory row handed to it by an older caller.
const rememberCtx = {
    _barcodeSessionCache: new Map(),
    _barcodePersistSet: noop
};
runInNewContext(extract(appSrc, ['_barcodeCacheKey', '_barcodeRememberProduct']).join('\n'), rememberCtx);
rememberCtx._barcodeRememberProduct('8012345678908', { id: 7, product_id: 42, name: 'Latte' });
assert.equal(rememberCtx._barcodeSessionCache.get('8012345678908').product.id, 42);

console.log('Audit barcode scan checks passed.');
