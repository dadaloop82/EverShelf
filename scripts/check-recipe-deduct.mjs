import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const src = fs.readFileSync(new URL('../assets/js/recipes/detail.js', import.meta.url), 'utf8');
const ctx = {
    window: {},
    document: { getElementById: () => null },
    console,
    Math,
    Number,
    String,
    Array,
    Map,
    Set,
    Date,
    parseFloat,
    isFinite: Number.isFinite,
};
ctx.globalThis = ctx;
vm.runInNewContext(src, ctx);

const planFn = ctx._rcPlanDeductions;
const hintFn = ctx._rcRowStatusHint;
assert.equal(typeof planFn, 'function', '_rcPlanDeductions should be exposed');
assert.equal(typeof hintFn, 'function', '_rcRowStatusHint should be exposed');

// 1. Over-stock single row -> upgrades to clearAll + overStock
{
    const rows = [{ uid: 'r1', product_id: 10, product_name: 'Flour', location: 'dispensa', unit: 'g', stock_qty: 200, amount: 350 }];
    const plans = planFn(rows);
    assert.equal(plans.length, 1);
    assert.equal(plans[0].clearAll, true);
    assert.equal(plans[0].overStock, true);
    assert.equal(plans[0].requestedQty, 350);
    const hint = hintFn(rows[0], rows);
    assert.equal(hint.warn, true);
    assert.match(hint.text, /Exceeds listed stock/);
}

// 2. Exact stock -> clearAll without overStock warning
{
    const rows = [{ uid: 'r1', product_id: 11, product_name: 'Milk', location: 'frigo', unit: 'ml', stock_qty: 250, amount: 250 }];
    const plans = planFn(rows);
    assert.equal(plans.length, 1);
    assert.equal(plans[0].clearAll, true);
    assert.equal(plans[0].overStock, false);
    const hint = hintFn(rows[0], rows);
    assert.equal(hint.warn, false);
    assert.match(hint.text, /Will clear all remaining stock/);
}

// 3. Fractional stock with All button (0.3333 rounded to 0.33) -> still clearAll so zero crumbs remain
{
    const rows = [{ uid: 'r1', product_id: 12, product_name: 'Cream', location: 'frigo', unit: 'l', stock_qty: 0.3333, amount: 0.33, clearAll: true }];
    const plans = planFn(rows);
    assert.equal(plans.length, 1);
    assert.equal(plans[0].clearAll, true);
    assert.equal(plans[0].overStock, false);
}

// 4. Two rows for same product_id whose combined total exceeds stock_qty -> 1 merged clearAll plan
{
    const rows = [
        { uid: 'r1', product_id: 20, product_name: 'Olive Oil', location: 'dispensa', unit: 'ml', stock_qty: 100, amount: 60 },
        { uid: 'r2', product_id: 20, product_name: 'Olive Oil', location: 'dispensa', unit: 'ml', stock_qty: 100, amount: 60 },
    ];
    const plans = planFn(rows);
    assert.equal(plans.length, 1);
    assert.equal(plans[0].requestedQty, 120);
    assert.equal(plans[0].overStock, true);
    assert.equal(plans[0].clearAll, true);
    assert.deepEqual([...plans[0].uids], ['r1', 'r2']);
    assert.equal(hintFn(rows[0], rows).warn, true);
    assert.equal(hintFn(rows[1], rows).warn, true);
}

// 5. Two rows for same product_id under stock_qty -> 1 merged partial plan
{
    const rows = [
        { uid: 'r1', product_id: 21, product_name: 'Butter', location: 'frigo', unit: 'g', stock_qty: 250, amount: 30 },
        { uid: 'r2', product_id: 21, product_name: 'Butter', location: 'frigo', unit: 'g', stock_qty: 250, amount: 20 },
    ];
    const plans = planFn(rows);
    assert.equal(plans.length, 1);
    assert.equal(plans[0].requestedQty, 50);
    assert.equal(plans[0].clearAll, false);
    assert.equal(plans[0].overStock, false);
}

// 6. Zero, negative, empty, non-numeric -> safely skipped; comma decimals parsed
{
    const rows = [
        { uid: 'r1', product_id: 30, unit: 'pz', stock_qty: 5, amount: 0 },
        { uid: 'r2', product_id: 31, unit: 'pz', stock_qty: 5, amount: -2 },
        { uid: 'r3', product_id: 32, unit: 'pz', stock_qty: 5, amount: '' },
        { uid: 'r4', product_id: 33, unit: 'pz', stock_qty: 5, amount: 'abc' },
        { uid: 'r5', product_id: 34, unit: 'kg', stock_qty: 5, amount: '1,5' },
    ];
    const plans = planFn(rows);
    assert.equal(plans.length, 1);
    assert.equal(plans[0].product_id, 34);
    assert.equal(plans[0].requestedQty, 1.5);
    assert.equal(hintFn(rows[1], rows).warn, true);
    assert.equal(hintFn(rows[3], rows).warn, true);
}

// 7. Unknown stock_qty (null) -> normal partial deduction
{
    const rows = [{ uid: 'r1', product_id: 40, unit: 'g', stock_qty: null, amount: 50 }];
    const plans = planFn(rows);
    assert.equal(plans.length, 1);
    assert.equal(plans[0].clearAll, false);
    assert.equal(plans[0].overStock, false);
}

console.log('PASS: all Finish & Deduct edge-case checks passed.');
