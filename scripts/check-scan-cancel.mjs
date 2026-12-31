// node scripts/check-scan-cancel.mjs — no camera, browser or network needed.
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const src = readFileSync(new URL('../assets/js/app.js', import.meta.url), 'utf8');
const html = readFileSync(new URL('../index.html', import.meta.url), 'utf8');
assert.match(html, /id="scan-lookup-cancel" onclick="cancelScanLookup\(\)"/);
const functions = [
    '_dismissTopSurface', '_syncScanCloseWatcher', '_apiFetchJson', '_scanNotFoundCooling', '_barcodeCacheKey',
    '_beginScanLookup', '_resolveBarcodeLookup', '_scanLookupPrompt', '_setScanLookupTitle',
    'cancelScanLookup', 'onBarcodeDetected', '_tryConfirmBarcode', '_scheduleSpeculativeBarcodePrefetch'
].map(name => {
    const start = src.search(new RegExp('^(async )?function ' + name + '\\(', 'm'));
    assert.notEqual(start, -1, name);
    return src.slice(start, src.indexOf('\n}', start) + 2);
});

const noop = () => {};
const panel = { style: {} };
const requests = [], opened = [], persisted = [];
let resumed = 0, left = 0, misses = 0, focused = false;
const ctx = {
    AbortController, AbortSignal, clearTimeout, setTimeout, navigator: {}, API_BASE: '/api',
    _speculativePrefetchTimer: null, _scanLookup: null, _scanCloseWatcher: null,
    _barcodeSessionCache: new Map(), _scanNotFoundEcho: {}, SCAN_NOT_FOUND_COOLDOWN_MS: 3000,
    _BARCODE_LOOKUP_TIMEOUT_MS: 30000, _currentPageId: 'scan', _currentLang: 'en', _pageHistory: [{}, {}],
    _offlineMode: false, _demoMode: false, _networkFailCount: 0, _networkDown: false,
    _barcodeVerifyTarget: null, _numOcrRunning: false, _aiBarcodeVisualRunning: false,
    _spesaAiFallbackModalOpen: false, _screensaverActive: false, _medFamilyOpen: false,
    _scanModeIsMedical: noop, _medOn: noop, _spesaScanUiBlocked: noop, _aiBarcodeWaiting: noop,
    _dismissFamilySiblingPrompt: noop, _resetAiFallbackForNewScan: noop, _clearSpesaAiFallbackTimers: noop,
    _isKioskDevice: noop, _topOverlay: noop, _chatSheetIsOpen: noop, _aiCostIsMeterAction: noop,
    _aiCostIsBillableAction: noop, _setScanHudState: noop, _setScanStatus: noop, t: k => k, scanLog: noop,
    _barcodePersistGet: noop, _barcodePersistSet: key => persisted.push(key),
    _scanClassifyPayload: raw => ({ raw, digits: raw, kind: 'digits' }),
    _handleBarcodeResolve: (r, key) => r.found && opened.push(key),
    _scanReportNotFound: () => misses++, resumeScanner: () => resumed++, goBack: () => left++,
    window: { CloseWatcher: class { addEventListener(_, cb) { this.close = cb; } } },
    document: { getElementById: id => id === 'scan-lookup' ? panel :
        id === 'scan-lookup-cancel' ? { focus() { focused = true; } } : null },
    fetch: (url, { signal }) => new Promise((resolve, reject) => {
        requests.push({ signal, reject, reply: () => resolve({ ok: true, json: async () => ({ found: true }) }) });
    })
};
runInNewContext(functions.join('\n'), ctx);
const a = '1234567890128', b = '1234567890135';
ctx._syncScanCloseWatcher();
ctx._beginScanLookup(a).promise.catch(noop);
const first = ctx.onBarcodeDetected(a);
assert.equal(requests.length, 1, 'adopt same-code prefetch');
assert.equal(panel.style.display, 'flex');
assert.ok(focused);
ctx._scanCloseWatcher.close();
assert.equal(left, 0);
assert.ok(requests[0].signal.aborted);
assert.equal(panel.style.display, 'none');
assert.equal(resumed, 1);
assert.equal(ctx._tryConfirmBarcode(a), false, 'skip cancelled pack before stopping decoder');
const next = ctx.onBarcodeDetected(b);
requests[0].reply();
await first;
assert.equal(panel.style.display, 'flex', 'late completion must not hide new prompt');
requests[1].reply();
await next;
assert.deepEqual(opened, [b]);
assert.deepEqual(persisted, [b]);
assert.equal(ctx._barcodeSessionCache.has(a), false);
ctx._scanCloseWatcher.close();
assert.equal(left, 1, 'normal Back after lookup');

const third = ctx.onBarcodeDetected('1234567890142');
ctx.cancelScanLookup();
ctx.cancelScanLookup();
requests[2].reject(new Error('aborted'));
await third;
assert.equal(resumed, 2);
assert.equal(ctx._networkFailCount, 0);
assert.equal(misses, 0);

ctx.AbortController = undefined;
const fourth = ctx.onBarcodeDetected('1234567890159');
ctx.cancelScanLookup(false);
requests[3].reply();
await fourth;
assert.equal(resumed, 2, 'leaving the page must not restart the camera');
assert.deepEqual(opened, [b]);
assert.deepEqual(persisted, [b]);
console.log('Scan cancellation checks passed.');
