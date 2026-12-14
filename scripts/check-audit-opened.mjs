// node scripts/check-audit-opened.mjs — no camera, browser or network needed.
//
// The stocktake card now carries the «Aperto» flag (state + switch). Both it and the product sheet
// write through ONE helper (`_inventorySetOpened`, app.js): `opened_at` + the opened estimate only
// while the date was an estimate (`expiry_user_set` = 1 is never overwritten), sealing back clears
// the stamp and returns to the sealed estimate, and a medicine is refused (med_open owns its PAO).
// This locks the helper's wire payload and the card's toggle (patches the run's row, toasts,
// repaints, does nothing on a medicine).
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const appSrc = readFileSync(new URL('../assets/js/app.js', import.meta.url), 'utf8');
const auditSrc = readFileSync(new URL('../assets/js/audit.js', import.meta.url), 'utf8');

function extract(src, name) {
    const start = src.search(new RegExp('^(async )?function ' + name + '\\(', 'm'));
    assert.notEqual(start, -1, name);
    return src.slice(start, src.indexOf('\n}', start) + 2);
}

function expectedDate(days) {
    const d = new Date();
    d.setHours(12, 0, 0, 0);
    d.setDate(d.getDate() + days);
    return d.toISOString().slice(0, 10);
}

// ── 1. `_inventorySetOpened`: the one write rule ───────────────────────────────
const calls = [];
const patches = [];
let reply = { success: true };
const ctx = {
    _isMedicalRow: it => !!it.is_medical,
    estimateOpenedExpiryDays: () => 5,
    estimateExpiryDays: () => 30,
    api: async (action, params, method, body) => { calls.push({ action, method, body }); return reply; },
    _patchLiveInventoryItem: (id, patch) => patches.push({ id, patch })
};
runInNewContext(extract(appSrc, '_inventorySetOpened'), ctx);

const food = { id: 7, name: 'Latte', category: 'latticini', location: 'frigo', expiry_user_set: 0 };

let out = await ctx._inventorySetOpened(food, true);
assert.equal(out.ok, true);
assert.equal(calls.length, 1);
assert.equal(calls[0].action, 'inventory_update');
assert.match(calls[0].body.opened_at, /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/, 'opened_at is stamped');
assert.equal(calls[0].body.expiry_date, expectedDate(5), 'an estimated date follows the opened shelf life');
assert.equal(patches[0].patch.opened_at, calls[0].body.opened_at);
assert.equal(patches[0].patch.expiry_date, expectedDate(5));

calls.length = 0; patches.length = 0;
out = await ctx._inventorySetOpened({ ...food, expiry_user_set: 1 }, true);
assert.equal(out.ok, true);
assert.ok(calls[0].body.opened_at);
assert.equal('expiry_date' in calls[0].body, false, 'a typed expiry date is never overwritten');
assert.equal('expiry_date' in patches[0].patch, false);

calls.length = 0; patches.length = 0;
out = await ctx._inventorySetOpened(food, false);
assert.equal(out.ok, true);
assert.equal(calls[0].body.opened_at_clear, 1);
assert.equal('opened_at' in calls[0].body, false);
assert.equal(calls[0].body.expiry_date, expectedDate(30), 'sealing back returns to the sealed estimate');
assert.equal(patches[0].patch.opened_at, null);

calls.length = 0; patches.length = 0;
out = await ctx._inventorySetOpened({ ...food, is_medical: 1 }, true);
assert.equal(out.ok, false, 'a medicine is refused: med_open owns its PAO');
assert.equal(calls.length, 0);
assert.equal(patches.length, 0);

calls.length = 0; patches.length = 0;
reply = { success: false, error: 'boom' };
out = await ctx._inventorySetOpened(food, true);
assert.equal(out.ok, false);
assert.equal(patches.length, 0, 'a refused write patches nothing');

// ── 2. `_auditToggleOpened`: the card's switch ─────────────────────────────────
const toasts = [];
let renders = 0;
let writes = [];
let setResult = null;
let throws = false;
const ctx2 = {
    _audit: null,
    _auditOpenedBusy: false,
    _isMedicalRow: it => !!it.is_medical,
    _inventorySetOpened: async (item, opened) => {
        writes.push({ id: item.id, opened });
        if (throws) throw new Error('network');
        return setResult;
    },
    showToast: (text, type, opts) => toasts.push({ text, type, opts }),
    t: (k, a) => a && a.date ? `${k}|${a.date}` : k,
    formatDate: v => `D:${v}`,
    _auditRender: () => { renders++; }
};
runInNewContext(extract(auditSrc, '_auditToggleOpened'), ctx2);

const row = { id: 7, name: 'Latte', opened_at: null, expiry_date: '2026-12-20' };
ctx2._audit = { items: [row], index: 0, finished: false };

setResult = { ok: true, opened_at: '2026-12-14 10:00:00', expiry_date: '2026-12-19' };
await ctx2._auditToggleOpened(true);
assert.deepEqual(writes, [{ id: 7, opened: true }]);
assert.equal(row.opened_at, '2026-12-14 10:00:00', 'the run\'s row carries the new flag');
assert.equal(row.expiry_date, '2026-12-19', 'and the re-dated expiry');
assert.deepEqual(toasts[0], { text: 'audit.opened_done|D:2026-12-19', type: 'success', opts: undefined });
assert.equal(renders, 1, 'the card repaints');

setResult = { ok: true, opened_at: null, expiry_date: '2027-01-13' };
await ctx2._auditToggleOpened(false);
assert.equal(row.opened_at, null, 'sealing back clears the flag on the card');
assert.equal(row.expiry_date, '2027-01-13');
assert.equal(toasts[1].text, 'audit.opened_cleared');

setResult = { ok: false };
const before = { ...row };
await ctx2._auditToggleOpened(true);
assert.equal(toasts[2].text, 'audit.opened_error');
assert.equal(row.opened_at, before.opened_at, 'a refused write leaves the row alone');
assert.equal(renders, 3, 'the card repaints even on failure (switch goes back)');

writes = [];
ctx2._audit = { items: [{ id: 8, is_medical: 1, opened_at: null }], index: 0, finished: false };
await ctx2._auditToggleOpened(true);
assert.equal(writes.length, 0, 'a medicine keeps its own med_open door');

writes = [];
throws = true;
ctx2._audit = { items: [{ id: 9, opened_at: null }], index: 0, finished: false };
await ctx2._auditToggleOpened(true);
assert.equal(toasts[toasts.length - 1].text, 'audit.opened_error');
assert.equal(ctx2._auditOpenedBusy, false, 'the busy guard is always released');

console.log('Stocktake opened-flag checks passed.');
