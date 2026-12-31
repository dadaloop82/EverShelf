// node scripts/check-native-back.mjs — verifies CloseWatcher native-back handling
// across scanner, scanned item action page, and item-detail modal over root page.
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const src = readFileSync(new URL('../assets/js/app.js', import.meta.url), 'utf8');

function extractFn(name) {
    const start = src.search(new RegExp(`^(async )?function ${name}\\(`, 'm'));
    assert.notEqual(start, -1, `Could not find ${name}() in app.js`);
    return src.slice(start, src.indexOf('\n}', start) + 2);
}

let created = 0;
let destroyed = 0;
class FakeCloseWatcher {
    constructor() {
        created++;
        this.destroyed = false;
        this._cb = null;
    }
    addEventListener(ev, cb) {
        if (ev === 'close') this._cb = cb;
    }
    destroy() {
        if (!this.destroyed) {
            this.destroyed = true;
            destroyed++;
        }
    }
    triggerClose() {
        if (this._cb) this._cb();
    }
}

let overlay = null;
let chatOpen = false;
let backCount = 0;
let closedOverlayCount = 0;

const ctx = {
    _scanCloseWatcher: null,
    _currentPageId: 'dashboard',
    _pageHistory: [{ pageId: 'dashboard', param: null }],
    _screensaverActive: false,
    _scanLookup: null,
    _medFamilyOpen: false,
    _isKioskDevice: () => false,
    _topOverlay: () => overlay,
    _closeTopOverlay: () => {
        if (!overlay) return false;
        overlay = null;
        closedOverlayCount++;
        return true;
    },
    _chatSheetIsOpen: () => chatOpen,
    _closeChatSheet: () => { chatOpen = false; },
    dismissScreensaver: () => { ctx._screensaverActive = false; },
    cancelScanLookup: () => { ctx._scanLookup = null; },
    _medHideFamilyPicker: () => { ctx._medFamilyOpen = false; },
    closeScanNameSearch: () => {},
    goBack: () => {
        backCount++;
        if (ctx._pageHistory.length > 1) {
            ctx._pageHistory.pop();
            ctx._currentPageId = ctx._pageHistory[ctx._pageHistory.length - 1].pageId;
        }
    },
    window: { CloseWatcher: FakeCloseWatcher },
    document: { getElementById: () => null },
};

runInNewContext([
    extractFn('_dismissTopSurface'), extractFn('_syncScanCloseWatcher'), extractFn('_syncCloseWatcher'),
].join('\n'), ctx);

// 1. At root dashboard with no overlay, no watcher should be armed (Back exits app).
ctx._syncCloseWatcher();
assert.equal(ctx._scanCloseWatcher, null, 'root dashboard must not arm CloseWatcher');

// 2. Scanned item NOT in pantry -> navigates to page-action (`_pageHistory = [dashboard, scan, action]`).
ctx._pageHistory = [{ pageId: 'dashboard' }, { pageId: 'scan' }, { pageId: 'action' }];
ctx._currentPageId = 'action';
ctx._syncCloseWatcher();
assert.ok(ctx._scanCloseWatcher, 'page-action must keep CloseWatcher armed');

// Native Back on page-action returns to scan, and watcher stays armed for scan.
ctx._scanCloseWatcher.triggerClose();
assert.equal(backCount, 1);
assert.equal(ctx._currentPageId, 'scan');
assert.ok(ctx._scanCloseWatcher, 'watcher must re-arm on scan');

// Native Back on scan returns to root dashboard and releases watcher.
ctx._scanCloseWatcher.triggerClose();
assert.equal(backCount, 2);
assert.equal(ctx._currentPageId, 'dashboard');
assert.equal(ctx._scanCloseWatcher, null, 'watcher must release at root dashboard');

// 3. Scanned item ALREADY in pantry -> _scanStepAside() pops scan back to dashboard (history length 1)
//    and showItemDetail() opens #modal-overlay on top of dashboard.
overlay = { id: 'modal-overlay' };
ctx._syncCloseWatcher();
assert.ok(ctx._scanCloseWatcher, 'modal-overlay over root page must arm CloseWatcher');

// Native Back closes #modal-overlay instead of kicking the user out of the app.
ctx._scanCloseWatcher.triggerClose();
assert.equal(closedOverlayCount, 1);
assert.equal(overlay, null);
assert.equal(ctx._scanCloseWatcher, null, 'watcher must release once modal closes over root page');

// 4. Closing modal manually (via X / backdrop) destroys the active watcher so root Back exits cleanly.
overlay = { id: 'modal-overlay' };
ctx._syncCloseWatcher();
assert.ok(ctx._scanCloseWatcher);
overlay = null;
ctx._syncCloseWatcher();
assert.equal(ctx._scanCloseWatcher, null);
assert.ok(destroyed >= 1, 'watcher should be explicitly destroyed when overlay closes');

// 5. Setup wizard must not arm a dismissible watcher at root.
overlay = { id: 'setup-wizard' };
ctx._syncCloseWatcher();
assert.equal(ctx._scanCloseWatcher, null, 'setup-wizard must not be dismissed by CloseWatcher');

assert.ok(created >= 4);

// 6. The standalone Android shell's hardware back button (window.__evershelfStandaloneBack)
//    asks the same cascade: 'true' when a surface was closed, 'false' at the root page so
//    the shell leaves the app.
overlay = null;
ctx._pageHistory = [{ pageId: 'dashboard', param: null }];
ctx._currentPageId = 'dashboard';
runInNewContext([
    extractFn('_dismissTopSurface'), extractFn('_standaloneBack'),
].join('\n'), ctx);
assert.equal(ctx._standaloneBack(), 'false', 'root dashboard with nothing open must let the shell exit');
overlay = { id: 'modal-overlay' };
assert.equal(ctx._standaloneBack(), 'true', 'an open dialog must be closed by the back button');
assert.equal(overlay, null);
assert.equal(ctx._standaloneBack(), 'false', 'after the dialog there is nothing left to dismiss');
ctx._pageHistory = [{ pageId: 'dashboard' }, { pageId: 'inventory' }];
ctx._currentPageId = 'inventory';
assert.equal(ctx._standaloneBack(), 'true', 'a sub-page goes back to the previous page');
assert.equal(ctx._currentPageId, 'dashboard');

console.log('PASS: all native-back CloseWatcher checks passed.');
